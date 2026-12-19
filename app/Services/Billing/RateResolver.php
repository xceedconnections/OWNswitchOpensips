<?php

declare(strict_types=1);

namespace Ownswitch\Services\Billing;

use Ownswitch\Services\Dial\DialHotCache;
use Ownswitch\Services\Dial\DialSnapshotCache;
use Ownswitch\Services\Settings\SettingsService;
use Ownswitch\Support\Destination;
use PDO;

/**
 * Resolves rate + increments with the precedence in BILLING_RULES section 3
 * (route-specific overrides are not implemented yet).
 *
 * Customer: tariff row (longest prefix) > customer override > rate-plan default > global default I/S.
 * Carrier:  carrier tariff (longest prefix) > trunk default.
 */
final class RateResolver
{
    public function __construct(private PDO $pdo, private SettingsService $settings)
    {
    }

    /**
     * @param bool $recoverStripped When true (CDR ingest/backfill), also try PP+dst for each plan prefix
     *        if ACC stored only the stripped destination. Invite-time rating must keep this false.
     * @return array{rate:string,initial:int,subsequent:int,connect_fee:string,min_billable:int,charge_connect_on_zero:bool,
     *   prefix:string,destination:?string,source:string,rate_plan_id:int,version_id:?int,currency:string,routing_plan_id:?int,
     *   dial_prefix:string,plan_prefix_name:string,plan_prefix_id:?int,routed_destination:string}|null
     */
    public function customer(int $customerId, string $dst, ?string $dialPrefixHint = null, bool $recoverStripped = false): ?array
    {
        $hint = preg_replace('/\D+/', '', (string) ($dialPrefixHint ?? '')) ?? '';
        $dstKey = preg_replace('/\D+/', '', $dst) ?? '';
        $useSnap = DialSnapshotCache::ensureReady($this->pdo);
        $cacheKey = 'rate:c:' . $customerId . ':' . $dstKey . ':' . $hint . ':' . ($recoverStripped ? '1' : '0');
        if (!$useSnap) {
            $cached = DialHotCache::get($cacheKey);
            if ($cached === false) {
                return null;
            }
            if (is_array($cached)) {
                return $cached;
            }
        }

        $hint = preg_replace('/\D+/', '', (string) ($dialPrefixHint ?? '')) ?? '';
        // ACC/CDR often store post-strip digits (tariff code). Re-attach PP so the same tariff row matches.
        if ($hint !== '' && $dst !== '' && !str_starts_with($dst, $hint)) {
            $withHint = $this->customerMatch($customerId, $hint . $dst);
            if ($withHint !== null) {
                if (!$useSnap) {
                    DialHotCache::set($cacheKey, $withHint, 12);
                }
                return $withHint;
            }
        }
        $direct = $this->customerMatch($customerId, $dst);
        if ($direct !== null) {
            if (!$useSnap) {
                DialHotCache::set($cacheKey, $direct, 12);
            }
            return $direct;
        }
        if (!$recoverStripped || $dst === '') {
            if (!$useSnap) {
                DialHotCache::set($cacheKey, false, 8);
            }
            return null;
        }
        // Older ACC rows with no pp column: try each non-blank plan prefix once.
        $via = $this->customerMatchViaPlanPrefixes($customerId, $dst);
        if (!$useSnap) {
            DialHotCache::set($cacheKey, $via ?? false, $via !== null ? 12 : 8);
        }
        return $via;
    }

    /**
     * @return array{rate:string,initial:int,subsequent:int,connect_fee:string,min_billable:int,charge_connect_on_zero:bool,
     *   prefix:string,destination:?string,source:string,rate_plan_id:int,version_id:?int,currency:string,routing_plan_id:?int,
     *   dial_prefix:string,plan_prefix_name:string,plan_prefix_id:?int,routed_destination:string}|null
     */
    private function customerMatch(int $customerId, string $dst): ?array
    {
        $plan = null;
        $planId = 0;
        if (DialSnapshotCache::ready()) {
            $cust = DialSnapshotCache::customer($customerId);
            $planId = (int) ($cust['rate_plan_id'] ?? 0);
            $cachedPlan = $planId > 0 ? DialSnapshotCache::plan($planId) : null;
            if (is_array($cachedPlan) && (string) ($cachedPlan['status'] ?? '') === 'active') {
                $plan = $cachedPlan;
            }
        }
        if ($plan === null) {
            $c = $this->pdo->prepare('SELECT rate_plan_id FROM customers WHERE id = ?');
            $c->execute([$customerId]);
            $planId = (int) $c->fetchColumn();
            if ($planId <= 0) {
                return null;
            }
            $p = $this->pdo->prepare("SELECT * FROM rate_plans WHERE id = ? AND status = 'active'");
            $p->execute([$planId]);
            $plan = $p->fetch(PDO::FETCH_ASSOC);
            if (!$plan) {
                return null;
            }
        }
        if ($planId <= 0) {
            return null;
        }
        $defs = DialSnapshotCache::ready() ? DialSnapshotCache::defaults() : null;
        $defI = $this->positive($plan['initial_increment'], $defs['customer_initial'] ?? $this->settings->int('default_customer_initial', 6));
        $defS = $this->positive($plan['subsequent_increment'], $defs['customer_subsequent'] ?? $this->settings->int('default_customer_subsequent', 6));
        $dial = $this->matchPlanPrefix((int) $planId, $dst);
        if ($dial !== null && $dial['remainder'] === '') {
            return null;
        }
        $now = gmdate('Y-m-d H:i:s');
        $versionId = $this->versionId((int) $planId);

        // Rating match order:
        // 1) Under matched plan prefix, against stripped remainder (tariffs like 21314 under PP=1)
        // 2) Under matched plan prefix, against full dialed digits (NPAXX CSVs like 121314 under PP=1)
        // 3) Base plan rows (plan_prefix_id NULL) against full dialed digits
        // Trunk routing still uses the stripped remainder when a plan prefix matched.
        $attempts = [];
        if ($dial !== null) {
            $attempts[] = ['lookup' => $dial['remainder'], 'sql' => ' AND plan_prefix_id = ?', 'params' => [$dial['id']]];
            if ($dial['remainder'] !== $dst) {
                $attempts[] = ['lookup' => $dst, 'sql' => ' AND plan_prefix_id = ?', 'params' => [$dial['id']]];
            }
        }
        if ($this->planPrefixColumn()) {
            $attempts[] = ['lookup' => $dst, 'sql' => ' AND plan_prefix_id IS NULL', 'params' => []];
        } elseif ($dial === null) {
            $attempts[] = ['lookup' => $dst, 'sql' => '', 'params' => []];
        }

        $row = null;
        $source = 'tariff';
        $lookup = $dial['remainder'] ?? $dst;
        foreach ($attempts as $attempt) {
            $cands = Destination::candidates((string) $attempt['lookup']);
            if ($cands === []) {
                continue;
            }
            $hit = null;
            if (DialSnapshotCache::ready()) {
                $ppKey = 0;
                if (str_contains((string) $attempt['sql'], 'plan_prefix_id =')) {
                    $ppKey = (int) ($attempt['params'][0] ?? 0);
                }
                foreach ($cands as $cand) {
                    $rowHit = DialSnapshotCache::tariff((int) $planId, $ppKey, $cand);
                    if ($rowHit !== null && DialSnapshotCache::rowEffective($rowHit, $now)) {
                        $hit = $rowHit;
                        break;
                    }
                }
            } else {
                $in = Destination::placeholders($cands);
                $hit = $this->longest(
                    "SELECT prefix, destination, rate, rate_inter, initial_increment, subsequent_increment, additional_time,
                            connect_fee, routing_plan_id, plan_prefix_id
                     FROM rate_plan_tariffs WHERE rate_plan_id = ? AND status = 'active' AND prefix IN ({$in})
                     {$attempt['sql']}
                     AND (effective_from IS NULL OR effective_from <= ?) AND (effective_to IS NULL OR effective_to > ?)",
                    [(int) $planId, ...$cands, ...$attempt['params'], $now, $now]
                );
            }
            if ($hit !== null) {
                $row = $hit;
                $lookup = (string) $attempt['lookup'];
                break;
            }
        }
        if ($row === null) {
            $cands = Destination::candidates($dst);
            if ($cands !== []) {
                if (DialSnapshotCache::ready()) {
                    foreach ($cands as $cand) {
                        $ov = DialSnapshotCache::override($customerId, $cand);
                        if ($ov !== null) {
                            $row = $ov;
                            break;
                        }
                    }
                } else {
                    $in = Destination::placeholders($cands);
                    $row = $this->longest(
                        "SELECT * FROM customer_rate_overrides WHERE customer_id = ? AND status = 'active' AND prefix IN ({$in})",
                        [$customerId, ...$cands]
                    );
                }
                if ($row !== null) {
                    $source = 'override';
                    $lookup = $dst;
                }
            }
        }
        if ($row === null) {
            if ($plan['default_rate'] === null || $dial !== null) {
                return null;
            }
            return $this->annotate(
                $this->shape((string) $plan['default_rate'], $defI, $defS, (string) $plan['connect_fee'], $plan, '', null, 'plan_default', $versionId, (string) $plan['default_rate'], 0),
                null,
                $dst
            );
        }
        $shaped = $this->shape(
            (string) $row['rate'],
            $this->positive($row['initial_increment'], $defI),
            $this->positive($row['subsequent_increment'], $defS),
            $row['connect_fee'] !== null ? (string) $row['connect_fee'] : (string) $plan['connect_fee'],
            $plan, (string) $row['prefix'], $row['destination'] ?? null, $source, $versionId,
            $this->rateInter($row),
            $this->additionalTime($row)
        );
        if ($source === 'tariff' && !empty($row['routing_plan_id'])) {
            $shaped['routing_plan_id'] = (int) $row['routing_plan_id'];
        }
        return $this->annotate($shaped, $dial, $lookup);
    }

    /**
     * When ACC stored only the stripped destination, try PP+dst for each plan prefix.
     *
     * @return array{rate:string,initial:int,subsequent:int,connect_fee:string,min_billable:int,charge_connect_on_zero:bool,
     *   prefix:string,destination:?string,source:string,rate_plan_id:int,version_id:?int,currency:string,routing_plan_id:?int,
     *   dial_prefix:string,plan_prefix_name:string,plan_prefix_id:?int,routed_destination:string}|null
     */
    private function customerMatchViaPlanPrefixes(int $customerId, string $dst): ?array
    {
        if (!$this->planPrefixColumn() || $customerId <= 0 || $dst === '') {
            return null;
        }
        try {
            $planId = 0;
            $prefixes = [];
            if (DialSnapshotCache::ready()) {
                $cust = DialSnapshotCache::customer($customerId);
                $planId = (int) ($cust['rate_plan_id'] ?? 0);
                foreach (DialSnapshotCache::planPrefixes($planId) as $pp) {
                    if ((string) ($pp['prefix'] ?? '') !== '') {
                        $prefixes[] = (string) $pp['prefix'];
                    }
                }
            } else {
                $c = $this->pdo->prepare('SELECT rate_plan_id FROM customers WHERE id = ?');
                $c->execute([$customerId]);
                $planId = (int) $c->fetchColumn();
                if ($planId <= 0) {
                    return null;
                }
                $st = $this->pdo->prepare(
                    "SELECT prefix FROM plan_prefixes
                     WHERE rate_plan_id = ? AND status = 'active' AND prefix <> ''
                     ORDER BY CHAR_LENGTH(prefix) DESC, id ASC"
                );
                $st->execute([$planId]);
                $prefixes = $st->fetchAll(PDO::FETCH_COLUMN) ?: [];
            }
            if ($planId <= 0) {
                return null;
            }
        } catch (\Throwable) {
            return null;
        }
        foreach ($prefixes as $prefix) {
            $pp = preg_replace('/\D+/', '', (string) $prefix) ?? '';
            if ($pp === '' || str_starts_with($dst, $pp)) {
                continue;
            }
            $hit = $this->customerMatch($customerId, $pp . $dst);
            if ($hit !== null) {
                return $hit;
            }
        }
        return null;
    }

    /**
     * Digits used for trunk matching after a plan prefix is removed.
     * Returns the original number when the plan has no matching dial prefix.
     */
    public function destinationAfterPlanPrefix(int $customerId, string $dst): string
    {
        if ($customerId <= 0 || $dst === '') {
            return $dst;
        }
        $planId = 0;
        if (DialSnapshotCache::ensureReady($this->pdo)) {
            $cust = DialSnapshotCache::customer($customerId);
            $planId = (int) ($cust['rate_plan_id'] ?? 0);
        }
        if ($planId <= 0) {
            try {
                $c = $this->pdo->prepare('SELECT rate_plan_id FROM customers WHERE id = ?');
                $c->execute([$customerId]);
                $planId = $c->fetchColumn();
            } catch (\Throwable) {
                return $dst;
            }
        }
        if (!$planId) {
            return $dst;
        }
        $dial = $this->matchPlanPrefix((int) $planId, $dst);
        if ($dial === null || $dial['remainder'] === '') {
            return $dst;
        }
        return $dial['remainder'];
    }

    /**
     * @return array{rate:string,initial:int,subsequent:int,connect_fee:string,prefix:string,source:string,carrier_id:int}|null
     */
    public function carrier(int $trunkId, string $dst): ?array
    {
        $dstKey = preg_replace('/\D+/', '', $dst) ?? '';
        $useSnap = DialSnapshotCache::ensureReady($this->pdo);
        $cacheKey = 'rate:v:' . $trunkId . ':' . $dstKey;
        if (!$useSnap) {
            $cached = DialHotCache::get($cacheKey);
            if ($cached === false) {
                return null;
            }
            if (is_array($cached)) {
                return $cached;
            }
        }

        $trunk = $useSnap ? DialSnapshotCache::trunk($trunkId) : null;
        if (!is_array($trunk)) {
            $t = $this->pdo->prepare(
                'SELECT id, carrier_id, initial_increment, subsequent_increment, default_rate, connect_fee
                 FROM carrier_trunks WHERE id = ? LIMIT 1'
            );
            $t->execute([$trunkId]);
            $trunk = $t->fetch(PDO::FETCH_ASSOC);
        }
        if (!$trunk) {
            if (!$useSnap) {
                DialHotCache::set($cacheKey, false, 8);
            }
            return null;
        }
        $defs = $useSnap ? DialSnapshotCache::defaults() : null;
        $defI = $this->positive($trunk['initial_increment'], $defs['carrier_initial'] ?? $this->settings->int('default_carrier_initial', 6));
        $defS = $this->positive($trunk['subsequent_increment'], $defs['carrier_subsequent'] ?? $this->settings->int('default_carrier_subsequent', 6));
        $cands = Destination::candidates($dst);
        $now = gmdate('Y-m-d H:i:s');
        $row = null;
        if ($cands !== [] && $useSnap) {
            foreach ($cands as $cand) {
                $hit = DialSnapshotCache::carrierTariff((int) $trunk['carrier_id'], $cand);
                if ($hit !== null && DialSnapshotCache::rowEffective($hit, $now)) {
                    $row = $hit;
                    break;
                }
            }
        } elseif ($cands !== []) {
            $in = Destination::placeholders($cands);
            $row = $this->longest(
                "SELECT prefix, rate, rate_inter, initial_increment, subsequent_increment, additional_time, connect_fee
                 FROM carrier_tariffs WHERE carrier_id = ? AND status = 'active' AND prefix IN ({$in})
                 AND (effective_from IS NULL OR effective_from <= ?) AND (effective_to IS NULL OR effective_to > ?)",
                [(int) $trunk['carrier_id'], ...$cands, $now, $now]
            );
        }
        if ($row !== null) {
            $intra = (string) $row['rate'];
            $out = [
                'rate' => $intra,
                'rate_inter' => $this->rateInter($row),
                'additional_time' => $this->additionalTime($row),
                'initial' => $this->positive($row['initial_increment'], $defI),
                'subsequent' => $this->positive($row['subsequent_increment'], $defS),
                'connect_fee' => $row['connect_fee'] !== null ? (string) $row['connect_fee'] : (string) $trunk['connect_fee'],
                'prefix' => (string) $row['prefix'], 'source' => 'carrier_tariff', 'carrier_id' => (int) $trunk['carrier_id'],
            ];
            if (!$useSnap) {
                DialHotCache::set($cacheKey, $out, 12);
            }
            return $out;
        }
        if ($trunk['default_rate'] !== null) {
            $intra = (string) $trunk['default_rate'];
            $out = [
                'rate' => $intra, 'rate_inter' => $intra, 'additional_time' => 0,
                'initial' => $defI, 'subsequent' => $defS,
                'connect_fee' => (string) $trunk['connect_fee'], 'prefix' => '', 'source' => 'trunk_default', 'carrier_id' => (int) $trunk['carrier_id'],
            ];
            if (!$useSnap) {
                DialHotCache::set($cacheKey, $out, 12);
            }
            return $out;
        }
        if (!$useSnap) {
            DialHotCache::set($cacheKey, false, 8);
        }
        return null;
    }

    /**
     * Longest active dial prefix on this plan that the number starts with.
     *
     * @return array{id:int,prefix:string,name:string,remainder:string}|null
     */
    private function matchPlanPrefix(int $planId, string $dst): ?array
    {
        if ($planId <= 0 || $dst === '' || !$this->planPrefixColumn()) {
            return null;
        }
        $rows = [];
        if (DialSnapshotCache::ready()) {
            $rows = DialSnapshotCache::planPrefixes($planId);
        } else {
            try {
                $st = $this->pdo->prepare(
                    "SELECT id, prefix, name FROM plan_prefixes
                     WHERE rate_plan_id = ? AND status = 'active'
                     ORDER BY CHAR_LENGTH(prefix) DESC, id ASC"
                );
                $st->execute([$planId]);
                $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
            } catch (\Throwable) {
                return null;
            }
        }
        $blank = null;
        foreach ($rows as $row) {
            $prefix = (string) ($row['prefix'] ?? '');
            if ($prefix === '') {
                $blank ??= $row;
                continue;
            }
            if (str_starts_with($dst, $prefix)) {
                return [
                    'id' => (int) $row['id'],
                    'prefix' => $prefix,
                    'name' => (string) ($row['name'] ?? ''),
                    'remainder' => substr($dst, strlen($prefix)),
                ];
            }
        }
        if ($blank !== null) {
            return [
                'id' => (int) $blank['id'],
                'prefix' => '',
                'name' => (string) ($blank['name'] ?? ''),
                'remainder' => $dst,
            ];
        }
        return null;
    }

    private function planPrefixColumn(): bool
    {
        static $ok = null;
        if ($ok !== null) {
            return $ok;
        }
        try {
            $this->pdo->query('SELECT plan_prefix_id FROM rate_plan_tariffs LIMIT 0');
            $ok = true;
        } catch (\Throwable) {
            $ok = false;
        }
        return $ok;
    }

    /**
     * @param array<string,mixed> $shaped
     * @param array{id:int,prefix:string,name:string,remainder:string}|null $dial
     * @return array<string,mixed>
     */
    private function annotate(array $shaped, ?array $dial, string $lookup): array
    {
        $shaped['dial_prefix'] = $dial['prefix'] ?? '';
        $shaped['plan_prefix_name'] = $dial['name'] ?? '';
        $shaped['plan_prefix_id'] = $dial['id'] ?? null;
        $shaped['routed_destination'] = $lookup;
        return $shaped;
    }

    /** Pick the longest-prefix row among query results. @param list<mixed> $params */
    private function longest(string $sql, array $params): ?array
    {
        $st = $this->pdo->prepare($sql);
        $st->execute($params);
        $best = null;
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if ($best === null || strlen((string) $r['prefix']) > strlen((string) $best['prefix'])) {
                $best = $r;
            }
        }
        return $best;
    }

    private function positive(mixed $v, int $fallback): int
    {
        return $v !== null && (int) $v > 0 ? (int) $v : max(1, $fallback);
    }

    private function versionId(int $planId): ?int
    {
        if (DialSnapshotCache::ready()) {
            return DialSnapshotCache::planVersion($planId);
        }
        $st = $this->pdo->prepare('SELECT id FROM rate_plan_versions WHERE rate_plan_id = ? ORDER BY version_no DESC LIMIT 1');
        $st->execute([$planId]);
        $v = $st->fetchColumn();
        return $v === false ? null : (int) $v;
    }

    /** @param array<string,mixed> $plan */
    private function shape(
        string $rate,
        int $i,
        int $s,
        string $fee,
        array $plan,
        string $prefix,
        ?string $dest,
        string $source,
        ?int $versionId,
        ?string $rateInter = null,
        int $additionalTime = 0
    ): array {
        $inter = ($rateInter !== null && $rateInter !== '') ? $rateInter : $rate;
        return [
            'rate' => $rate,
            'rate_inter' => $inter,
            'additional_time' => max(0, $additionalTime),
            'initial' => $i, 'subsequent' => $s, 'connect_fee' => $fee,
            'min_billable' => (int) $plan['min_billable_seconds'],
            'charge_connect_on_zero' => (bool) $plan['charge_connect_on_zero'] || (DialSnapshotCache::ready()
                ? DialSnapshotCache::defaults()['charge_connect_on_zero']
                : $this->settings->bool('charge_connect_on_zero')),
            'prefix' => $prefix, 'destination' => $dest, 'source' => $source,
            'rate_plan_id' => (int) $plan['id'], 'version_id' => $versionId, 'currency' => (string) $plan['currency'],
            'routing_plan_id' => null,
        ];
    }

    /** @param array<string,mixed> $row */
    private function rateInter(array $row): string
    {
        $inter = trim((string) ($row['rate_inter'] ?? ''));
        if ($inter !== '') {
            return $inter;
        }
        return (string) ($row['rate'] ?? '0');
    }

    /** @param array<string,mixed> $row */
    private function additionalTime(array $row): int
    {
        $n = (int) ($row['additional_time'] ?? 0);
        return max(0, min(3600, $n));
    }
}
