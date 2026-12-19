<?php

declare(strict_types=1);

namespace Ownswitch\Services\Dial;

use Ownswitch\App;
use Ownswitch\Services\Dnc\DncService;
use Ownswitch\Services\Settings\SettingsService;
use PDO;

/**
 * Durable dial/rating snapshot in Redis.
 *
 * Calls read this until a plan, prefix, tariff, rate, SIP user, trunk, provider,
 * CAP, DNC, CLI, or other call-flow setting changes. A change builds a new
 * generation and publishes it, so the previous snapshot is replaced.
 * Trunk-group membership is not stored here and does not trigger a rebuild.
 */
final class DialSnapshotCache
{
    private const PREFIX = 'osnap:';

    /** @var list<string> */
    public const WATCH_TABLES = [
        'sip_accounts',
        'customers',
        'carriers',
        'carrier_trunks',
        'rate_plans',
        'plan_prefixes',
        'rate_plan_tariffs',
        'carrier_tariffs',
        'prefixes',
        'customer_rate_overrides',
        'routing_rules',
        'destination_policies',
        'callerid_groups',
        'ip_endpoints',
        'dids',
        'did_providers',
        'did_assignments',
        'cli_restrictions',
        'dnc_groups',
    ];

    private static ?\Redis $redis = null;
    private static bool $redisTried = false;
    private static ?int $genLocal = null;
    private static int $genLocalAt = 0;

    /** @var array<string,mixed> */
    private static array $memo = [];

    public static function watchesTable(string $table): bool
    {
        return in_array($table, self::WATCH_TABLES, true);
    }

    public static function generation(): int
    {
        $now = time();
        if (self::$genLocal !== null && self::$genLocalAt === $now) {
            return self::$genLocal;
        }
        $r = self::redis();
        $gen = 0;
        if ($r !== null) {
            try {
                $gen = (int) $r->get(self::PREFIX . 'gen');
            } catch (\Throwable) {
                $gen = 0;
            }
        }
        self::$genLocal = max(0, $gen);
        self::$genLocalAt = $now;
        return self::$genLocal;
    }

    public static function ready(): bool
    {
        $gen = self::generation();
        if ($gen <= 0) {
            return false;
        }
        $meta = self::getJson(self::key($gen, 'meta'));
        return is_array($meta) && !empty($meta['ready']);
    }

    /** Build the snapshot if it is missing. Safe on the dial path. */
    public static function ensureReady(?PDO $pdo = null): bool
    {
        if (self::ready()) {
            return true;
        }
        try {
            $res = self::rebuild($pdo ?? App::db(), 'ensure');
            return !empty($res['ok']);
        } catch (\Throwable $e) {
            error_log('[ownswitch] dial cache ensure: ' . $e->getMessage());
            return false;
        }
    }

    public static function rebuildQuiet(string $reason): void
    {
        try {
            self::rebuild(App::db(), $reason);
        } catch (\Throwable $e) {
            error_log('[ownswitch] dial cache rebuild (' . $reason . '): ' . $e->getMessage());
        }
    }

    /**
     * @return array{ok:bool,detail:string,generation:int,counts:array<string,int>,built_at:string,seconds:float}
     */
    public static function rebuild(PDO $pdo, string $reason = 'manual'): array
    {
        @set_time_limit(0);
        $started = microtime(true);
        $early = self::redis();
        if ($early !== null) {
            try {
                $early->set(self::PREFIX . 'dirty', '1');
            } catch (\Throwable) {
            }
        }
        $lock = self::lock();
        if ($lock === null) {
            return [
                'ok' => false,
                'detail' => 'Dial cache rebuild is already running.',
                'generation' => self::generation(),
                'counts' => [],
                'built_at' => '',
                'seconds' => 0.0,
            ];
        }
        try {
            $r = self::redis();
            if ($r === null) {
                return [
                    'ok' => false,
                    'detail' => 'Redis is not available, so the dial cache was not built. Calls keep using MySQL.',
                    'generation' => 0,
                    'counts' => [],
                    'built_at' => '',
                    'seconds' => round(microtime(true) - $started, 3),
                ];
            }

            $oldGen = (int) $r->get(self::PREFIX . 'gen');
            $passes = 0;
            $counts = [];
            $newGen = $oldGen;
            do {
                $passes++;
                try {
                    $r->set(self::PREFIX . 'dirty', '0');
                } catch (\Throwable) {
                }
                $newGen = $oldGen + $passes;
                $counts = self::writeGeneration($pdo, $r, $newGen, $reason);
                $builtAt = gmdate('Y-m-d H:i:s');
                $meta = [
                    'ready' => 1,
                    'generation' => $newGen,
                    'built_at' => $builtAt,
                    'reason' => $reason,
                    'counts' => $counts,
                    'seconds' => round(microtime(true) - $started, 3),
                ];
                $r->set(self::key($newGen, 'meta'), json_encode($meta, JSON_UNESCAPED_SLASHES));
                $r->set(self::PREFIX . 'gen', (string) $newGen);
                self::$genLocal = $newGen;
                self::$genLocalAt = time();
                self::$memo = [];
                DialHotCache::clearLocal();
                $dirty = (string) $r->get(self::PREFIX . 'dirty');
            } while ($dirty === '1' && $passes < 3);

            if ($oldGen > 0 && $oldGen !== $newGen) {
                self::dropGeneration($r, $oldGen);
            }
            if ($passes > 1) {
                for ($g = $oldGen + 1; $g < $newGen; $g++) {
                    self::dropGeneration($r, $g);
                }
            }

            try {
                (new DncService($pdo))->rebuildGroupCache(null);
            } catch (\Throwable $e) {
                error_log('[ownswitch] dial cache DNC rebuild: ' . $e->getMessage());
            }

            $seconds = round(microtime(true) - $started, 3);
            self::writeStatusFile([
                'ready' => 1,
                'generation' => $newGen,
                'built_at' => gmdate('Y-m-d H:i:s'),
                'reason' => $reason,
                'counts' => $counts,
                'seconds' => $seconds,
            ]);

            return [
                'ok' => true,
                'detail' => 'Dial cache rebuilt (generation ' . $newGen . ') in ' . $seconds . 's.',
                'generation' => $newGen,
                'counts' => $counts,
                'built_at' => gmdate('Y-m-d H:i:s'),
                'seconds' => $seconds,
            ];
        } catch (\Throwable $e) {
            error_log('[ownswitch] dial cache rebuild: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
            return [
                'ok' => false,
                'detail' => 'Dial cache rebuild failed: ' . mb_substr($e->getMessage() . ' @' . $e->getLine(), 0, 240),
                'generation' => self::generation(),
                'counts' => [],
                'built_at' => '',
                'seconds' => round(microtime(true) - $started, 3),
            ];
        } finally {
            self::unlock($lock);
        }
    }

    /**
     * Drop the published snapshot, then build it again so calls do not stay on MySQL.
     *
     * @return array{ok:bool,detail:string,generation:int,counts:array<string,int>,built_at:string,seconds:float}
     */
    public static function clearAndRebuild(PDO $pdo, string $reason = 'clear'): array
    {
        $r = self::redis();
        $old = self::generation();
        if ($r !== null && $old > 0) {
            try {
                $r->del(self::PREFIX . 'gen');
                self::dropGeneration($r, $old);
            } catch (\Throwable) {
            }
            self::$genLocal = 0;
            self::$memo = [];
            DialHotCache::clearLocal();
        }
        return self::rebuild($pdo, $reason);
    }

    /** @return array<string,mixed> */
    public static function status(): array
    {
        $gen = self::generation();
        $meta = $gen > 0 ? self::getJson(self::key($gen, 'meta')) : null;
        if (!is_array($meta)) {
            $file = self::readStatusFile();
            $meta = is_array($file) ? $file : [];
        }
        return [
            'ready' => self::ready(),
            'generation' => $gen,
            'built_at' => (string) ($meta['built_at'] ?? ''),
            'reason' => (string) ($meta['reason'] ?? ''),
            'counts' => is_array($meta['counts'] ?? null) ? $meta['counts'] : [],
            'seconds' => (string) ($meta['seconds'] ?? ''),
            'redis' => self::redis() !== null,
        ];
    }

    /** @return array<string,mixed>|null */
    public static function customer(int $customerId): ?array
    {
        if ($customerId <= 0 || !self::ensureReady()) {
            return null;
        }
        $row = self::getJson(self::key(self::generation(), 'cust:' . $customerId));
        return is_array($row) ? $row : null;
    }

    /** @return array<string,mixed>|null */
    public static function plan(int $planId): ?array
    {
        if ($planId <= 0 || !self::ready()) {
            return null;
        }
        $row = self::getJson(self::key(self::generation(), 'plan:' . $planId));
        return is_array($row) ? $row : null;
    }

    /**
     * @return list<array{id:int,prefix:string,name:string}>
     */
    public static function planPrefixes(int $planId): array
    {
        if ($planId <= 0 || !self::ready()) {
            return [];
        }
        $rows = self::getJson(self::key(self::generation(), 'pp:' . $planId));
        return is_array($rows) ? $rows : [];
    }

    public static function planVersion(int $planId): ?int
    {
        if ($planId <= 0 || !self::ready()) {
            return null;
        }
        $r = self::redis();
        if ($r === null) {
            return null;
        }
        try {
            $v = $r->get(self::key(self::generation(), 'ver:' . $planId));
            return ($v === false || $v === null || $v === '') ? null : (int) $v;
        } catch (\Throwable) {
            return null;
        }
    }

    /** @return array<string,mixed>|null */
    public static function tariff(int $planId, int $planPrefixKey, string $prefix): ?array
    {
        return self::hashRow(self::key(self::generation(), 't:' . $planId . ':' . $planPrefixKey), $prefix);
    }

    /** @return array<string,mixed>|null */
    public static function override(int $customerId, string $prefix): ?array
    {
        return self::hashRow(self::key(self::generation(), 'ov:' . $customerId), $prefix);
    }

    /** @return array<string,mixed>|null */
    public static function trunk(int $trunkId): ?array
    {
        if ($trunkId <= 0 || !self::ensureReady()) {
            return null;
        }
        $row = self::getJson(self::key(self::generation(), 'trunk:' . $trunkId));
        return is_array($row) ? $row : null;
    }

    /** @return array<string,mixed>|null */
    public static function carrierTariff(int $carrierId, string $prefix): ?array
    {
        return self::hashRow(self::key(self::generation(), 'ct:' . $carrierId), $prefix);
    }

    /** @return array<string,mixed>|null */
    public static function sipByUsername(string $username): ?array
    {
        $username = strtolower(trim($username));
        if ($username === '' || !self::ensureReady()) {
            return null;
        }
        $row = self::getJson(self::key(self::generation(), 'sipu:' . $username));
        return is_array($row) ? $row : null;
    }

    public static function cliRestricted(int $sipId, string $cliDigits): ?bool
    {
        if ($sipId <= 0 || !self::ensureReady()) {
            return null;
        }
        $r = self::redis();
        if ($r === null) {
            return null;
        }
        try {
            return (bool) $r->sIsMember(self::key(self::generation(), 'cli:' . $sipId), $cliDigits);
        } catch (\Throwable) {
            return null;
        }
    }

    public static function hasCliRestriction(int $sipId): ?bool
    {
        if ($sipId <= 0 || !self::ensureReady()) {
            return null;
        }
        $r = self::redis();
        if ($r === null) {
            return null;
        }
        try {
            $n = (int) $r->sCard(self::key(self::generation(), 'cli:' . $sipId));
            return $n > 0;
        } catch (\Throwable) {
            return null;
        }
    }

    /** @return array{customer_initial:int,customer_subsequent:int,carrier_initial:int,carrier_subsequent:int,charge_connect_on_zero:bool} */
    public static function defaults(): array
    {
        $fallback = [
            'customer_initial' => 6,
            'customer_subsequent' => 6,
            'carrier_initial' => 6,
            'carrier_subsequent' => 6,
            'charge_connect_on_zero' => false,
        ];
        if (!self::ready()) {
            return $fallback;
        }
        $row = self::getJson(self::key(self::generation(), 'defaults'));
        if (!is_array($row)) {
            return $fallback;
        }
        return [
            'customer_initial' => max(1, (int) ($row['customer_initial'] ?? 6)),
            'customer_subsequent' => max(1, (int) ($row['customer_subsequent'] ?? 6)),
            'carrier_initial' => max(1, (int) ($row['carrier_initial'] ?? 6)),
            'carrier_subsequent' => max(1, (int) ($row['carrier_subsequent'] ?? 6)),
            'charge_connect_on_zero' => !empty($row['charge_connect_on_zero']),
        ];
    }

    public static function rowEffective(array $row, string $now): bool
    {
        $from = trim((string) ($row['effective_from'] ?? ''));
        $to = trim((string) ($row['effective_to'] ?? ''));
        if ($from !== '' && $from > $now) {
            return false;
        }
        if ($to !== '' && $to <= $now) {
            return false;
        }
        return true;
    }

    private static function key(int $gen, string $name): string
    {
        return self::PREFIX . $gen . ':' . $name;
    }

    /** @return array<string,int> */
    private static function writeGeneration(PDO $pdo, \Redis $r, int $gen, string $reason): array
    {
        $counts = [
            'customers' => 0,
            'plans' => 0,
            'plan_prefixes' => 0,
            'tariffs' => 0,
            'overrides' => 0,
            'trunks' => 0,
            'carrier_tariffs' => 0,
            'sip_accounts' => 0,
            'cli_links' => 0,
        ];

        $settings = new SettingsService($pdo);
        $defaults = [
            'customer_initial' => $settings->int('default_customer_initial', 6),
            'customer_subsequent' => $settings->int('default_customer_subsequent', 6),
            'carrier_initial' => $settings->int('default_carrier_initial', 6),
            'carrier_subsequent' => $settings->int('default_carrier_subsequent', 6),
            'charge_connect_on_zero' => $settings->bool('charge_connect_on_zero'),
        ];
        $r->set(self::key($gen, 'defaults'), json_encode($defaults));

        $customerSql = 'SELECT id, rate_plan_id, status, billing_mode, credit_limit, reserve_balance FROM customers';
        try {
            $pdo->query('SELECT reserve_balance FROM customers LIMIT 0');
        } catch (\Throwable) {
            $customerSql = 'SELECT id, rate_plan_id, status, billing_mode, credit_limit FROM customers';
        }
        $customerRows = self::rows($pdo, $customerSql);
        foreach ($customerRows as $row) {
            $id = (int) $row['id'];
            $r->set(self::key($gen, 'cust:' . $id), json_encode([
                'id' => $id,
                'rate_plan_id' => (int) ($row['rate_plan_id'] ?? 0),
                'status' => (string) ($row['status'] ?? ''),
                'billing_mode' => (string) ($row['billing_mode'] ?? 'prepaid'),
                'credit_limit' => (string) ($row['credit_limit'] ?? '0'),
                'reserve_balance' => (string) ($row['reserve_balance'] ?? '0'),
            ]));
            $counts['customers']++;
        }

        foreach (self::rows($pdo, 'SELECT * FROM rate_plans') as $row) {
            $id = (int) $row['id'];
            $r->set(self::key($gen, 'plan:' . $id), json_encode($row));
            $counts['plans']++;
        }

        try {
            $vers = $pdo->query(
                'SELECT v.rate_plan_id, v.id
                 FROM rate_plan_versions v
                 INNER JOIN (
                    SELECT rate_plan_id, MAX(version_no) AS version_no
                    FROM rate_plan_versions GROUP BY rate_plan_id
                 ) x ON x.rate_plan_id = v.rate_plan_id AND x.version_no = v.version_no'
            );
            if ($vers !== false) {
                foreach ($vers->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    $r->set(self::key($gen, 'ver:' . (int) $row['rate_plan_id']), (string) (int) $row['id']);
                }
            }
        } catch (\Throwable) {
        }

        $byPlan = [];
        try {
            foreach (self::rows($pdo, "SELECT id, rate_plan_id, prefix, name FROM plan_prefixes WHERE status = 'active' ORDER BY CHAR_LENGTH(prefix) DESC, id ASC") as $row) {
                $pid = (int) $row['rate_plan_id'];
                $byPlan[$pid][] = [
                    'id' => (int) $row['id'],
                    'prefix' => (string) $row['prefix'],
                    'name' => (string) $row['name'],
                ];
                $counts['plan_prefixes']++;
            }
        } catch (\Throwable) {
            $byPlan = [];
        }
        foreach ($byPlan as $pid => $list) {
            $r->set(self::key($gen, 'pp:' . $pid), json_encode($list));
        }

        $tariffSql = "SELECT rate_plan_id, plan_prefix_id, prefix, destination, rate, rate_inter,
                             initial_increment, subsequent_increment, additional_time, connect_fee,
                             routing_plan_id, effective_from, effective_to
                      FROM rate_plan_tariffs WHERE status = 'active'";
        try {
            $counts['tariffs'] = self::hashRows($r, $pdo, $tariffSql, static function (array $row) use ($gen): array {
                $pp = (int) ($row['plan_prefix_id'] ?? 0);
                return [self::key($gen, 't:' . (int) $row['rate_plan_id'] . ':' . $pp), (string) $row['prefix'], $row];
            });
        } catch (\Throwable) {
            $counts['tariffs'] = self::hashRows(
                $r,
                $pdo,
                "SELECT rate_plan_id, prefix, destination, rate, initial_increment, subsequent_increment, connect_fee, effective_from, effective_to
                 FROM rate_plan_tariffs WHERE status = 'active'",
                static function (array $row) use ($gen): array {
                    $row['plan_prefix_id'] = null;
                    return [self::key($gen, 't:' . (int) $row['rate_plan_id'] . ':0'), (string) $row['prefix'], $row];
                }
            );
        }

        try {
            $counts['overrides'] = self::hashRows(
                $r,
                $pdo,
                "SELECT customer_id, prefix, rate, initial_increment, subsequent_increment, connect_fee
                 FROM customer_rate_overrides WHERE status = 'active'",
                static function (array $row) use ($gen): array {
                    return [self::key($gen, 'ov:' . (int) $row['customer_id']), (string) $row['prefix'], $row];
                }
            );
        } catch (\Throwable) {
        }

        try {
            foreach (self::rows($pdo, 'SELECT * FROM carrier_trunks') as $row) {
                $r->set(self::key($gen, 'trunk:' . (int) $row['id']), json_encode($row));
                $counts['trunks']++;
            }
        } catch (\Throwable) {
        }

        $carrierSql = "SELECT carrier_id, prefix, rate, rate_inter, initial_increment, subsequent_increment,
                              additional_time, connect_fee, effective_from, effective_to
                       FROM carrier_tariffs WHERE status = 'active'";
        try {
            $counts['carrier_tariffs'] = self::hashRows($r, $pdo, $carrierSql, static function (array $row) use ($gen): array {
                return [self::key($gen, 'ct:' . (int) $row['carrier_id']), (string) $row['prefix'], $row];
            });
        } catch (\Throwable) {
            $counts['carrier_tariffs'] = self::hashRows(
                $r,
                $pdo,
                "SELECT carrier_id, prefix, rate, initial_increment, subsequent_increment, connect_fee, effective_from, effective_to
                 FROM carrier_tariffs WHERE status = 'active'",
                static function (array $row) use ($gen): array {
                    return [self::key($gen, 'ct:' . (int) $row['carrier_id']), (string) $row['prefix'], $row];
                }
            );
        }

        $sipSql = "SELECT s.id, s.customer_id, s.username, s.routing_plan_id, s.dnc_group_id, s.caller_id_mode, s.caller_id,
                          s.media_policy, s.dtmf_pass, s.cid_min_len, s.cid_max_len, s.dst_format, s.dst_prefix_map,
                          s.callerid_group_id, s.max_channels, s.max_cps, s.rate_cap, s.rate_cap_type, s.status,
                          c.status AS customer_status, c.billing_mode, c.credit_limit, c.reserve_balance
                   FROM sip_accounts s
                   LEFT JOIN customers c ON c.id = s.customer_id";
        try {
            $pdo->query('SELECT s.rate_cap_type, c.reserve_balance FROM sip_accounts s LEFT JOIN customers c ON c.id = s.customer_id LIMIT 0');
        } catch (\Throwable) {
            $sipSql = "SELECT s.id, s.customer_id, s.username, s.routing_plan_id, s.dnc_group_id, s.caller_id_mode, s.caller_id,
                              s.media_policy, s.dtmf_pass, s.cid_min_len, s.cid_max_len, s.dst_format, s.dst_prefix_map,
                              s.callerid_group_id, s.max_channels, s.max_cps, s.rate_cap, s.status,
                              c.status AS customer_status, c.billing_mode, c.credit_limit
                       FROM sip_accounts s
                       LEFT JOIN customers c ON c.id = s.customer_id";
        }
        $sipRows = self::rows($pdo, $sipSql);
        foreach ($sipRows as $row) {
            $row['reserve_balance'] = (string) ($row['reserve_balance'] ?? '0');
            $row['rate_cap_type'] = (string) ($row['rate_cap_type'] ?? 'intra');
            $json = json_encode($row);
            $r->set(self::key($gen, 'sipu:' . strtolower((string) $row['username'])), $json);
            $r->set(self::key($gen, 'sipid:' . (int) $row['id']), $json);
            $counts['sip_accounts']++;
        }

        try {
            $cli = $pdo->query(
                "SELECT a.sip_account_id, n.cli_digits
                 FROM sip_account_cli_restrictions a
                 INNER JOIN cli_restrictions g ON g.id = a.cli_restriction_id AND g.status = 'active'
                 INNER JOIN cli_restriction_numbers n ON n.cli_restriction_id = a.cli_restriction_id"
            );
            if ($cli !== false) {
                $pipe = $r->multi(\Redis::PIPELINE);
                $batch = 0;
                foreach ($cli->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    $digits = preg_replace('/\D+/', '', (string) ($row['cli_digits'] ?? '')) ?? '';
                    if ($digits === '') {
                        continue;
                    }
                    $pipe->sAdd(self::key($gen, 'cli:' . (int) $row['sip_account_id']), $digits);
                    $counts['cli_links']++;
                    $batch++;
                    if ($batch >= 500) {
                        $pipe->exec();
                        $pipe = $r->multi(\Redis::PIPELINE);
                        $batch = 0;
                    }
                }
                $pipe->exec();
            }
        } catch (\Throwable) {
            try {
                $r->discard();
            } catch (\Throwable) {
            }
        }

        unset($reason);
        return $counts;
    }

    /**
     * @param callable(array<string,mixed>):array{0:string,1:string,2:array<string,mixed>} $map
     */
    private static function hashRows(\Redis $r, PDO $pdo, string $sql, callable $map): int
    {
        $n = 0;
        $pipe = $r->multi(\Redis::PIPELINE);
        $batch = 0;
        foreach (self::rows($pdo, $sql) as $row) {
            [$key, $field, $payload] = $map($row);
            if ($field === '') {
                continue;
            }
            $pipe->hSet($key, $field, json_encode($payload));
            $n++;
            $batch++;
            if ($batch >= 400) {
                $pipe->exec();
                $pipe = $r->multi(\Redis::PIPELINE);
                $batch = 0;
            }
        }
        $pipe->exec();
        return $n;
    }

    /** @return \Generator<int,array<string,mixed>> */
    private static function rows(PDO $pdo, string $sql): \Generator
    {
        $st = $pdo->query($sql);
        if ($st === false) {
            return;
        }
        while ($row = $st->fetch(PDO::FETCH_ASSOC)) {
            yield $row;
        }
    }

    /** @return array<string,mixed>|null */
    private static function hashRow(string $key, string $field): ?array
    {
        if ($field === '' || !self::ready()) {
            return null;
        }
        $memoKey = $key . '|' . $field;
        if (array_key_exists($memoKey, self::$memo)) {
            $hit = self::$memo[$memoKey];
            return is_array($hit) ? $hit : null;
        }
        $r = self::redis();
        if ($r === null) {
            return null;
        }
        try {
            $raw = $r->hGet($key, $field);
        } catch (\Throwable) {
            return null;
        }
        if (!is_string($raw) || $raw === '') {
            self::$memo[$memoKey] = false;
            return null;
        }
        $row = json_decode($raw, true);
        self::$memo[$memoKey] = is_array($row) ? $row : false;
        if (count(self::$memo) > 4000) {
            self::$memo = [];
        }
        return is_array($row) ? $row : null;
    }

    /** @return array<string,mixed>|null */
    private static function getJson(string $key): ?array
    {
        if (array_key_exists($key, self::$memo)) {
            $hit = self::$memo[$key];
            return is_array($hit) ? $hit : null;
        }
        $r = self::redis();
        if ($r === null) {
            return null;
        }
        try {
            $raw = $r->get($key);
        } catch (\Throwable) {
            return null;
        }
        if (!is_string($raw) || $raw === '') {
            self::$memo[$key] = false;
            return null;
        }
        $row = json_decode($raw, true);
        self::$memo[$key] = is_array($row) ? $row : false;
        return is_array($row) ? $row : null;
    }

    private static function dropGeneration(\Redis $r, int $gen): void
    {
        if ($gen <= 0) {
            return;
        }
        $pattern = self::PREFIX . $gen . ':*';
        try {
            $r->setOption(\Redis::OPT_SCAN, \Redis::SCAN_RETRY);
            $it = null;
            while ($keys = $r->scan($it, $pattern, 400)) {
                if (is_array($keys) && $keys !== []) {
                    $r->del($keys);
                }
            }
        } catch (\Throwable) {
            // Old generation keys are unused after the new generation is published.
        }
    }

    /** @return resource|null */
    private static function lock()
    {
        $path = sys_get_temp_dir() . '/ownswitch-dial-cache.lock';
        $fh = @fopen($path, 'c');
        if ($fh === false) {
            return null;
        }
        $deadline = time() + 120;
        while (!flock($fh, LOCK_EX | LOCK_NB)) {
            if (time() >= $deadline) {
                fclose($fh);
                return null;
            }
            usleep(150000);
        }
        return $fh;
    }

    /** @param resource $fh */
    private static function unlock($fh): void
    {
        try {
            flock($fh, LOCK_UN);
        } catch (\Throwable) {
        }
        fclose($fh);
    }

    private static function redis(): ?\Redis
    {
        if (self::$redisTried) {
            return self::$redis;
        }
        self::$redisTried = true;
        if (!class_exists(\Redis::class)) {
            return null;
        }
        try {
            $cfg = (array) App::config('app.integrations.redis', []);
            if ($cfg === []) {
                $cfg = (array) App::config('app.redis', []);
            }
            $host = (string) ($cfg['host'] ?? '127.0.0.1');
            $port = (int) ($cfg['port'] ?? 6379);
            $pass = (string) ($cfg['password'] ?? '');
            $r = new \Redis();
            if (!$r->connect($host, $port, 0.4)) {
                return null;
            }
            if ($pass !== '') {
                $r->auth($pass);
            }
            try {
                $r->select(2);
            } catch (\Throwable) {
            }
            self::$redis = $r;
            return self::$redis;
        } catch (\Throwable) {
            self::$redis = null;
            return null;
        }
    }

    /** @param array<string,mixed> $status */
    private static function writeStatusFile(array $status): void
    {
        try {
            $path = App::basePath('storage/dial-cache-status.json');
            $dir = dirname($path);
            if (!is_dir($dir)) {
                @mkdir($dir, 0770, true);
            }
            @file_put_contents($path, json_encode($status, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n", LOCK_EX);
        } catch (\Throwable) {
        }
    }

    /** @return array<string,mixed>|null */
    private static function readStatusFile(): ?array
    {
        try {
            $path = App::basePath('storage/dial-cache-status.json');
            if (!is_file($path)) {
                return null;
            }
            $raw = file_get_contents($path);
            $row = is_string($raw) ? json_decode($raw, true) : null;
            return is_array($row) ? $row : null;
        } catch (\Throwable) {
            return null;
        }
    }
}
