<?php

declare(strict_types=1);

namespace Ownswitch\Services\Dial;

use Ownswitch\Services\System\AsrCooldownFirewallService;
use Ownswitch\Support\SipHosts;
use PDO;

/**
 * Per-SIP-user ASR cool-down: when a user hits a single-trunk group with very low ASR,
 * refuse new INVITEs for a while so the box can recover (no ACC flood).
 *
 * On trip, every known SIP source IP for that user is temporarily DENY'd at the firewall
 * (SIP:5060) so OpenSIPS/diald stop burning CPU on the INVITE flood. When the feature is
 * first enabled, after a cool-down ends, or an admin unblocks, a fresh observation window
 * starts — ASR is not evaluated until window_min minutes have elapsed, and only CDRs after
 * that start count, so older low-ASR history cannot trip immediately.
 */
final class AsrCooldownService
{
    public const SETTING_ENABLED = 'asr_cooldown.enabled';
    public const SETTING_WINDOW = 'asr_cooldown.window_min';
    public const SETTING_MAX_ASR = 'asr_cooldown.max_asr_pct';
    public const SETTING_BLOCK = 'asr_cooldown.block_min';
    public const SETTING_SINGLE = 'asr_cooldown.single_trunk_only';
    /** Unix time when the feature was last turned on (fresh lookback before any trip). */
    public const SETTING_OBSERVE_SINCE = 'asr_cooldown.observe_since';

    public const DEFAULTS = [
        self::SETTING_ENABLED => '0',
        self::SETTING_WINDOW => '5',
        self::SETTING_MAX_ASR => '20',
        self::SETTING_BLOCK => '5',
        self::SETTING_SINGLE => '1',
    ];

    private static bool $schemaReady = false;

    public function __construct(private PDO $pdo)
    {
    }

    /** @return array{enabled:bool,window_min:int,max_asr_pct:int,block_min:int,single_trunk_only:bool} */
    public function config(): array
    {
        $en = trim((string) ($this->rawGet(self::SETTING_ENABLED) ?? self::DEFAULTS[self::SETTING_ENABLED]));
        $window = max(1, min(60, (int) ($this->rawGet(self::SETTING_WINDOW) ?? self::DEFAULTS[self::SETTING_WINDOW])));
        $maxAsr = max(0, min(100, (int) ($this->rawGet(self::SETTING_MAX_ASR) ?? self::DEFAULTS[self::SETTING_MAX_ASR])));
        $block = max(1, min(120, (int) ($this->rawGet(self::SETTING_BLOCK) ?? self::DEFAULTS[self::SETTING_BLOCK])));
        $single = trim((string) ($this->rawGet(self::SETTING_SINGLE) ?? self::DEFAULTS[self::SETTING_SINGLE]));

        return [
            'enabled' => $en === '1' || strtolower($en) === 'true' || $en === 'yes',
            'window_min' => $window,
            'max_asr_pct' => $maxAsr,
            'block_min' => $block,
            'single_trunk_only' => !($single === '0' || strtolower($single) === 'false' || $single === 'no'),
        ];
    }

    /**
     * @param array<string,mixed> $posted
     */
    public function saveConfig(array $posted, ?int $userId): void
    {
        $wasEnabled = $this->config()['enabled'];
        $enabled = !empty($posted['enabled']) ? '1' : '0';
        $window = max(1, min(60, (int) ($posted['window_min'] ?? 5)));
        $maxAsr = max(0, min(100, (int) ($posted['max_asr_pct'] ?? 20)));
        $block = max(1, min(120, (int) ($posted['block_min'] ?? 5)));
        $single = !empty($posted['single_trunk_only']) ? '1' : '0';
        $this->rawSet(self::SETTING_ENABLED, $enabled, $userId);
        $this->rawSet(self::SETTING_WINDOW, (string) $window, $userId);
        $this->rawSet(self::SETTING_MAX_ASR, (string) $maxAsr, $userId);
        $this->rawSet(self::SETTING_BLOCK, (string) $block, $userId);
        $this->rawSet(self::SETTING_SINGLE, $single, $userId);
        DialHotCache::forget('asrcool:cfg');
        // Turning ON: start a fresh lookback — do not trip on pre-enable CDRs.
        if (!$wasEnabled && $enabled === '1') {
            $this->clearAllBlocks();
            $this->markFeatureObserveStart($userId);
        }
        // Turning OFF: lift every temporary SIP IP deny immediately.
        if ($wasEnabled && $enabled === '0') {
            $this->clearAllBlocks();
            $this->clearFeatureObserve($userId);
        }
    }

    /**
     * Instantly clear one cool-down (DB + firewall DENY). Admin unblock.
     *
     * @return array{ok:bool,unblocked_fw:bool,detail:string}
     */
    public function clearBlock(string $username): array
    {
        $user = strtolower(trim($username));
        if ($user === '' || !preg_match('/^[a-z0-9_.\-]+$/', $user)) {
            return ['ok' => false, 'unblocked_fw' => false, 'detail' => 'invalid username'];
        }
        $this->ensureBlocksTable();
        $ip = '';
        try {
            $st = $this->pdo->prepare(
                'SELECT blocked_ip FROM asr_cooldown_blocks WHERE username = ? LIMIT 1'
            );
            $st->execute([$user]);
            $ip = trim((string) ($st->fetchColumn() ?: ''));
        } catch (\Throwable) {
            // continue — still try firewall + cache clear
        }
        DialHotCache::forget($this->blockKey($user));
        $fw = new AsrCooldownFirewallService();
        $res = $fw->unblock($user);
        foreach ($this->parseIpList($ip) as $one) {
            if (!$this->otherActiveShareIp($one, $user, time())) {
                $fw->unblockIp($one);
            }
        }
        $this->clearBlockRow($user);
        // Start a fresh ASR observation window so old CDRs cannot re-trip immediately.
        $this->markObserveStart($user);
        return [
            'ok' => true,
            'unblocked_fw' => !empty($res['ok']),
            'detail' => (string) ($res['detail'] ?? ''),
        ];
    }

    /**
     * Clear every active cool-down and remove firewall DENYs.
     *
     * @return array{cleared:int,unblocked_fw:int}
     */
    public function clearAllBlocks(): array
    {
        $this->ensureBlocksTable();
        $cleared = 0;
        $unblockedFw = 0;
        $fw = new AsrCooldownFirewallService();
        try {
            $st = $this->pdo->query(
                'SELECT username, blocked_ip, fw_applied FROM asr_cooldown_blocks'
            );
            $rows = $st ? $st->fetchAll(PDO::FETCH_ASSOC) : [];
            foreach ($rows as $row) {
                $user = strtolower(trim((string) ($row['username'] ?? '')));
                if ($user === '') {
                    continue;
                }
                DialHotCache::forget($this->blockKey($user));
                $ip = trim((string) ($row['blocked_ip'] ?? ''));
                $res = $fw->unblock($user);
                if ($res['ok']) {
                    $unblockedFw++;
                }
                foreach ($this->parseIpList($ip) as $one) {
                    $fw->unblockIp($one);
                }
                $this->clearBlockRow($user);
                $this->markObserveStart($user);
                $cleared++;
            }
        } catch (\Throwable $e) {
            error_log('[ownswitch] asr_cooldown clearAllBlocks: ' . $e->getMessage());
        }
        return ['cleared' => $cleared, 'unblocked_fw' => $unblockedFw];
    }

    /**
     * @return array<string,array{username:string,remaining_sec:int,until_unix:int,asr_pct:int,attempts:int,blocked_ip:?string,fw_applied:bool}>
     */
    public function activeBlocksByUsername(): array
    {
        $map = [];
        foreach ($this->listActiveBlocks() as $b) {
            $u = strtolower((string) ($b['username'] ?? ''));
            if ($u === '') {
                continue;
            }
            $map[$u] = $b;
        }
        return $map;
    }

    private function rawGet(string $key): ?string
    {
        try {
            $st = $this->pdo->prepare('SELECT setting_value FROM system_settings WHERE setting_key = ? LIMIT 1');
            $st->execute([$key]);
            $v = $st->fetchColumn();
            return $v === false ? null : (string) $v;
        } catch (\Throwable) {
            return null;
        }
    }

    private function rawSet(string $key, string $value, ?int $userId): void
    {
        $this->pdo->prepare(
            'INSERT INTO system_settings (setting_key, setting_value, updated_by) VALUES (?,?,?)
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_by = VALUES(updated_by)'
        )->execute([$key, $value, $userId]);
    }

    /**
     * True → dial path should DENY asr_cooldown (OpenSIPS rejects without ACC).
     * Also applies a temporary firewall DENY on the SIP source IP when possible.
     */
    public function shouldDeny(string $username, int $sipAccountId, int $routingPlanId, ?string $sourceIp = null): bool
    {
        $cfg = $this->cachedConfig();
        if (!$cfg['enabled']) {
            return false;
        }
        $user = strtolower(trim($username));
        if ($user === '' || $sipAccountId <= 0) {
            return false;
        }

        if ($this->isBlocked($user)) {
            // Refresh firewall if IP became known after the first trip.
            $this->ensureFirewallForActive($user, $sipAccountId, $sourceIp);
            return true;
        }

        // ASR is scored by cron from the last window_min of CDRs. Dial only honours an active block.
        unset($sipAccountId, $routingPlanId, $sourceIp);
        return false;
    }

    /**
     * Cron: if ASR cool-down is off, do not scan CDRs.
     * If on, score each SIP user from the last window_min minutes of CDRs and trip if needed.
     *
     * @return array{enabled:bool,scanned:int,tripped:int,window_min:int}
     */
    public function scanRecentCdrs(): array
    {
        $cfg = $this->config();
        if (!$cfg['enabled']) {
            return ['enabled' => false, 'scanned' => 0, 'tripped' => 0, 'window_min' => (int) $cfg['window_min']];
        }
        $window = max(1, (int) $cfg['window_min']);
        $featReset = $this->featureObserveResetUnix();
        if ($featReset > 0 && time() < ($featReset + $window * 60)) {
            return ['enabled' => true, 'scanned' => 0, 'tripped' => 0, 'window_min' => $window];
        }

        $rows = [];
        try {
            $st = $this->pdo->prepare(
                "SELECT c.sip_account_id,
                        s.username,
                        s.routing_plan_id,
                        COUNT(*) AS attempts,
                        COALESCE(SUM(CASE WHEN c.disposition = 'ANSWERED' THEN 1 ELSE 0 END), 0) AS answered,
                        MAX(c.source_ip) AS source_ip
                 FROM cdrs c
                 INNER JOIN sip_accounts s ON s.id = c.sip_account_id
                 WHERE c.setup_at >= (UTC_TIMESTAMP() - INTERVAL ? MINUTE)
                   AND c.sip_account_id IS NOT NULL
                 GROUP BY c.sip_account_id, s.username, s.routing_plan_id"
            );
            $st->execute([$window]);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (\Throwable $e) {
            error_log('[ownswitch] asr_cooldown scan: ' . $e->getMessage());
            return ['enabled' => true, 'scanned' => 0, 'tripped' => 0, 'window_min' => $window];
        }

        $scanned = 0;
        $tripped = 0;
        foreach ($rows as $row) {
            $sipAccountId = (int) ($row['sip_account_id'] ?? 0);
            $user = strtolower(trim((string) ($row['username'] ?? '')));
            $rplan = (int) ($row['routing_plan_id'] ?? 0);
            $attempts = (int) ($row['attempts'] ?? 0);
            $answered = (int) ($row['answered'] ?? 0);
            $sourceIp = trim((string) ($row['source_ip'] ?? ''));
            if ($sipAccountId <= 0 || $user === '' || $attempts < 1) {
                continue;
            }
            $scanned++;
            if ($this->isBlocked($user)) {
                continue;
            }
            $userReset = $this->observeResetUnix($user);
            $resetAt = max($userReset, $featReset);
            if ($resetAt > 0) {
                if (time() < ($resetAt + $window * 60)) {
                    continue;
                }
                if ($userReset > 0) {
                    $this->clearObserve($user);
                }
                $stats = $this->windowStats($sipAccountId, $window, $resetAt);
                $attempts = (int) $stats['attempts'];
                $answered = (int) $stats['answered'];
                if ($attempts < 1) {
                    continue;
                }
            }
            if ($cfg['single_trunk_only']) {
                if ($rplan <= 0 || $this->activeTrunkCount($rplan) !== 1) {
                    continue;
                }
            }
            $asr = (int) round(100.0 * $answered / $attempts);
            if ($asr > $cfg['max_asr_pct']) {
                continue;
            }
            $this->trip($user, $sipAccountId, $cfg['block_min'], $asr, $attempts, $rplan, $sourceIp !== '' ? $sourceIp : null);
            $tripped++;
        }

        return ['enabled' => true, 'scanned' => $scanned, 'tripped' => $tripped, 'window_min' => $window];
    }

    public function isBlocked(string $username): bool
    {
        return $this->remainingSeconds($username) > 0;
    }

    public function remainingSeconds(string $username): int
    {
        $user = strtolower(trim($username));
        if ($user === '') {
            return 0;
        }
        $until = $this->blockUntil($user);
        if ($until === null) {
            return 0;
        }
        return max(0, $until - time());
    }

    /**
     * Unblock expired cool-downs (firewall + DB). Safe to run every minute.
     *
     * @return array{expired:int,unblocked_fw:int}
     */
    public function expireBlocks(): array
    {
        $this->ensureBlocksTable();
        $now = time();
        $expired = 0;
        $unblockedFw = 0;
        try {
            $st = $this->pdo->query(
                'SELECT username, blocked_ip, fw_applied FROM asr_cooldown_blocks
                 WHERE until_unix <= ' . (int) $now
            );
            $rows = $st ? $st->fetchAll(PDO::FETCH_ASSOC) : [];
            $fw = new AsrCooldownFirewallService();
            foreach ($rows as $row) {
                $user = strtolower(trim((string) ($row['username'] ?? '')));
                if ($user === '') {
                    continue;
                }
                $ip = trim((string) ($row['blocked_ip'] ?? ''));
                DialHotCache::forget($this->blockKey($user));
                // Always lift this user's firewall DENY / state file when the timer ends.
                $ips = $this->parseIpList($ip);
                $res = $fw->unblock($user);
                if ($res['ok']) {
                    $unblockedFw++;
                } else {
                    error_log('[ownswitch] asr fw unblock fail user=' . $user . ' ' . $res['detail']);
                }
                // Only sweep by-IP when no other active cool-down still needs that IP.
                foreach ($ips as $one) {
                    if (!$this->otherActiveShareIp($one, $user, $now)) {
                        $fw->unblockIp($one);
                    }
                }
                $this->clearBlockRow($user);
                // Fresh ASR window after auto-unblock — do not re-trip on pre-block CDRs.
                $this->markObserveStart($user);
                $expired++;
            }
        } catch (\Throwable $e) {
            error_log('[ownswitch] asr_cooldown expireBlocks: ' . $e->getMessage());
        }
        // Keep iptables DROPs present if ufw/netfilter was reloaded.
        try {
            (new AsrCooldownFirewallService())->reapply();
        } catch (\Throwable) {
            // ignore
        }
        return ['expired' => $expired, 'unblocked_fw' => $unblockedFw];
    }

    /**
     * @return list<array{
     *   username:string,
     *   remaining_sec:int,
     *   until_unix:int,
     *   asr_pct:int,
     *   attempts:int,
     *   routing_plan_id:int,
     *   blocked_ip:?string,
     *   fw_applied:bool,
     *   tripped_at:?string
     * }>
     */
    public function listActiveBlocks(): array
    {
        $this->expireBlocks();
        $this->ensureBlocksTable();
        $now = time();
        $out = [];
        try {
            $st = $this->pdo->query(
                'SELECT username, until_unix, asr_pct, attempts, routing_plan_id, blocked_ip, fw_applied, tripped_at
                 FROM asr_cooldown_blocks
                 WHERE until_unix > ' . (int) $now . '
                 ORDER BY until_unix ASC, username ASC'
            );
            while ($row = $st->fetch(PDO::FETCH_ASSOC)) {
                $user = strtolower(trim((string) ($row['username'] ?? '')));
                $until = (int) ($row['until_unix'] ?? 0);
                if ($user === '' || $until <= $now) {
                    continue;
                }
                $rem = $until - $now;
                DialHotCache::set($this->blockKey($user), $until, max(1, $rem));
                $ip = trim((string) ($row['blocked_ip'] ?? ''));
                $fwOk = (int) ($row['fw_applied'] ?? 0) === 1;
                $ipList = $this->parseIpList($ip);
                // Heal dial-only rows: if we know the IP(s), apply iptables DENY now.
                if (!$fwOk && $ipList !== []) {
                    $safe = array_values(array_filter($ipList, fn (string $x): bool => !$this->isProtectedIp($x)));
                    if ($safe !== []) {
                        try {
                            $csv = implode(',', $safe);
                            $res = (new AsrCooldownFirewallService())->block($user, $csv);
                            if (!empty($res['ok'])) {
                                $fwOk = true;
                                $ip = $csv;
                                $this->pdo->prepare(
                                    'UPDATE asr_cooldown_blocks SET fw_applied = 1, blocked_ip = ? WHERE username = ?'
                                )->execute([$csv, $user]);
                            }
                        } catch (\Throwable) {
                            // keep dial-only
                        }
                    }
                }
                $out[] = [
                    'username' => $user,
                    'remaining_sec' => $rem,
                    'until_unix' => $until,
                    'asr_pct' => (int) ($row['asr_pct'] ?? 0),
                    'attempts' => (int) ($row['attempts'] ?? 0),
                    'routing_plan_id' => (int) ($row['routing_plan_id'] ?? 0),
                    'blocked_ip' => $ip !== '' ? $ip : null,
                    'fw_applied' => $fwOk,
                    'tripped_at' => isset($row['tripped_at']) ? (string) $row['tripped_at'] : null,
                ];
            }
        } catch (\Throwable $e) {
            error_log('[ownswitch] asr_cooldown listActiveBlocks: ' . $e->getMessage());
        }
        return $out;
    }

    /**
     * @return array{attempts:int,answered:int,asr_pct:int}
     */
    public function windowStats(int $sipAccountId, int $windowMin, ?int $notBeforeUnix = null): array
    {
        $since = ($notBeforeUnix !== null && $notBeforeUnix > 0) ? (int) $notBeforeUnix : 0;
        $cacheKey = 'asrcool:stats:' . $sipAccountId . ':' . $windowMin . ':' . $since;
        $cached = DialHotCache::get($cacheKey);
        if (is_array($cached) && isset($cached['attempts'], $cached['answered'])) {
            return [
                'attempts' => (int) $cached['attempts'],
                'answered' => (int) $cached['answered'],
                'asr_pct' => (int) ($cached['asr_pct'] ?? 0),
            ];
        }
        $attempts = 0;
        $answered = 0;
        try {
            if ($since > 0) {
                $st = $this->pdo->prepare(
                    "SELECT COUNT(*) AS n,
                            COALESCE(SUM(CASE WHEN disposition = 'ANSWERED' THEN 1 ELSE 0 END), 0) AS a
                     FROM cdrs
                     WHERE sip_account_id = ?
                       AND setup_at >= (UTC_TIMESTAMP() - INTERVAL ? MINUTE)
                       AND setup_at >= FROM_UNIXTIME(?)"
                );
                $st->execute([$sipAccountId, max(1, $windowMin), $since]);
            } else {
                $st = $this->pdo->prepare(
                    "SELECT COUNT(*) AS n,
                            COALESCE(SUM(CASE WHEN disposition = 'ANSWERED' THEN 1 ELSE 0 END), 0) AS a
                     FROM cdrs
                     WHERE sip_account_id = ?
                       AND setup_at >= (UTC_TIMESTAMP() - INTERVAL ? MINUTE)"
                );
                $st->execute([$sipAccountId, max(1, $windowMin)]);
            }
            $row = $st->fetch(PDO::FETCH_ASSOC) ?: [];
            $attempts = (int) ($row['n'] ?? 0);
            $answered = (int) ($row['a'] ?? 0);
        } catch (\Throwable) {
            return ['attempts' => 0, 'answered' => 0, 'asr_pct' => 100];
        }
        $asr = $attempts > 0 ? (int) round(100.0 * $answered / $attempts) : 100;
        $out = ['attempts' => $attempts, 'answered' => $answered, 'asr_pct' => $asr];
        DialHotCache::set($cacheKey, $out, 20);
        return $out;
    }

    public function activeTrunkCount(int $routingPlanId): int
    {
        if ($routingPlanId <= 0) {
            return 0;
        }
        $cacheKey = 'asrcool:tg:' . $routingPlanId;
        $cached = DialHotCache::get($cacheKey);
        if (is_numeric($cached)) {
            return (int) $cached;
        }
        $n = 0;
        try {
            $st = $this->pdo->prepare(
                "SELECT COUNT(DISTINCT carrier_trunk_id) FROM routing_rules
                 WHERE routing_plan_id = ? AND status = 'active' AND carrier_trunk_id > 0"
            );
            $st->execute([$routingPlanId]);
            $n = (int) $st->fetchColumn();
        } catch (\Throwable) {
            $n = 0;
        }
        DialHotCache::set($cacheKey, $n, 60);
        return $n;
    }

    private function trip(
        string $user,
        int $sipAccountId,
        int $blockMin,
        int $asr,
        int $attempts,
        int $rplan,
        ?string $sourceIp
    ): void {
        $ttl = max(60, $blockMin * 60);
        $until = time() + $ttl;
        DialHotCache::set($this->blockKey($user), $until, $ttl);
        $this->clearObserve($user);
        $ips = $this->resolveSourceIps($sipAccountId, $sourceIp);
        $safe = array_values(array_filter($ips, fn (string $x): bool => !$this->isProtectedIp($x)));
        $fwOk = false;
        $ipCsv = $safe !== [] ? implode(',', $safe) : null;
        if ($safe !== []) {
            $fw = new AsrCooldownFirewallService();
            $res = $fw->block($user, $ipCsv);
            $fwOk = $res['ok'];
            if (!$fwOk) {
                error_log('[ownswitch] asr fw block fail user=' . $user . ' ip=' . $ipCsv . ' ' . $res['detail']);
            }
        } elseif ($ips !== []) {
            error_log('[ownswitch] ASR cool-down skip fw protected ips user=' . $user . ' ips=' . implode(',', $ips));
        } else {
            error_log('[ownswitch] ASR cool-down user=' . $user . ' no source IP for firewall block');
        }
        $this->persistBlock($user, $until, $asr, $attempts, $rplan, $ipCsv, $fwOk);
        error_log(sprintf(
            '[ownswitch] ASR cool-down user=%s asr=%d%% attempts=%d rplan=%d block=%ds ip=%s fw=%s',
            $user,
            $asr,
            $attempts,
            $rplan,
            $ttl,
            $ipCsv ?? '-',
            $fwOk ? 'yes' : 'no'
        ));
    }

    private function ensureFirewallForActive(string $user, int $sipAccountId, ?string $sourceIp): void
    {
        $this->ensureBlocksTable();
        try {
            $st = $this->pdo->prepare(
                'SELECT blocked_ip, fw_applied, until_unix FROM asr_cooldown_blocks WHERE username = ? LIMIT 1'
            );
            $st->execute([$user]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                return;
            }
            $until = (int) ($row['until_unix'] ?? 0);
            if ($until <= time()) {
                return;
            }
            $existing = $this->parseIpList((string) ($row['blocked_ip'] ?? ''));
            $resolved = $this->resolveSourceIps($sipAccountId, $sourceIp);
            $merged = [];
            foreach (array_merge($existing, $resolved) as $ip) {
                if ($this->isProtectedIp($ip)) {
                    continue;
                }
                $merged[$ip] = true;
            }
            $safe = array_keys($merged);
            if ($safe === []) {
                return;
            }
            $csv = implode(',', $safe);
            $fwApplied = (int) ($row['fw_applied'] ?? 0) === 1;
            $sameSet = count($existing) === count($safe)
                && count(array_diff($existing, $safe)) === 0;
            if ($fwApplied && $sameSet) {
                return;
            }
            $fw = new AsrCooldownFirewallService();
            $res = $fw->block($user, $csv);
            if ($res['ok']) {
                $this->pdo->prepare(
                    'UPDATE asr_cooldown_blocks SET blocked_ip = ?, fw_applied = 1 WHERE username = ?'
                )->execute([$csv, $user]);
            }
        } catch (\Throwable) {
            // ignore
        }
    }

    /**
     * All known SIP source IPs for this account: INVITE hint, sip_host peers, recent CDR sources.
     *
     * @return list<string>
     */
    private function resolveSourceIps(int $sipAccountId, ?string $hint): array
    {
        $out = [];
        $hint = trim((string) $hint);
        if ($hint !== '' && filter_var($hint, FILTER_VALIDATE_IP)) {
            $out[$hint] = true;
        }
        if ($sipAccountId > 0) {
            try {
                $st = $this->pdo->prepare('SELECT sip_host FROM sip_accounts WHERE id = ? LIMIT 1');
                $st->execute([$sipAccountId]);
                foreach (SipHosts::parse((string) ($st->fetchColumn() ?: '')) as $ip) {
                    $out[$ip] = true;
                }
            } catch (\Throwable) {
                // ignore
            }
            try {
                $st = $this->pdo->prepare(
                    "SELECT DISTINCT source_ip FROM cdrs
                     WHERE sip_account_id = ?
                       AND source_ip IS NOT NULL AND source_ip <> ''
                       AND setup_at >= (UTC_TIMESTAMP() - INTERVAL 60 MINUTE)"
                );
                $st->execute([$sipAccountId]);
                while ($ip = $st->fetchColumn()) {
                    $ip = trim((string) $ip);
                    if ($ip !== '' && filter_var($ip, FILTER_VALIDATE_IP)) {
                        $out[$ip] = true;
                    }
                }
            } catch (\Throwable) {
                // ignore
            }
        }
        return array_keys($out);
    }

    /** Never firewall-block carrier trunks / localhost / this host. */
    private function isProtectedIp(string $ip): bool
    {
        if (!filter_var($ip, FILTER_VALIDATE_IP)) {
            return true;
        }
        if ($ip === '127.0.0.1' || $ip === '::1') {
            return true;
        }
        try {
            $st = $this->pdo->prepare(
                "SELECT 1 FROM carrier_trunks
                 WHERE status = 'active'
                   AND (
                     signalling_ip = ? OR host = ? OR ip = ?
                     OR FIND_IN_SET(?, REPLACE(COALESCE(extra_ips,''), ' ', '')) > 0
                   )
                 LIMIT 1"
            );
            $st->execute([$ip, $ip, $ip, $ip]);
            if ($st->fetchColumn()) {
                return true;
            }
        } catch (\Throwable) {
            // Column names vary — best-effort below.
            try {
                $st = $this->pdo->query('SHOW COLUMNS FROM carrier_trunks');
                $cols = [];
                while ($r = $st->fetch(PDO::FETCH_ASSOC)) {
                    $cols[strtolower((string) ($r['Field'] ?? ''))] = true;
                }
                foreach (['signalling_ip', 'host', 'ip', 'sip_ip', 'peer_ip'] as $col) {
                    if (!isset($cols[$col])) {
                        continue;
                    }
                    $q = $this->pdo->prepare("SELECT 1 FROM carrier_trunks WHERE {$col} = ? LIMIT 1");
                    $q->execute([$ip]);
                    if ($q->fetchColumn()) {
                        return true;
                    }
                }
            } catch (\Throwable) {
                // ignore
            }
        }
        return false;
    }

    private function otherActiveShareIp(string $ip, string $exceptUser, int $now): bool
    {
        try {
            $st = $this->pdo->prepare(
                "SELECT 1 FROM asr_cooldown_blocks
                 WHERE username <> ? AND until_unix > ? AND fw_applied = 1
                   AND (
                     blocked_ip = ?
                     OR FIND_IN_SET(?, REPLACE(COALESCE(blocked_ip,''), ' ', '')) > 0
                   )
                 LIMIT 1"
            );
            $st->execute([$exceptUser, $now, $ip, $ip]);
            return (bool) $st->fetchColumn();
        } catch (\Throwable) {
            return false;
        }
    }

    /** @return list<string> */
    private function parseIpList(string $raw): array
    {
        $out = [];
        foreach (preg_split('/[\s,;|]+/', trim($raw)) ?: [] as $p) {
            $p = trim((string) $p);
            if ($p !== '' && filter_var($p, FILTER_VALIDATE_IP)) {
                $out[$p] = true;
            }
        }
        return array_keys($out);
    }

    /** Record start of post-unblock ASR observation (full window_min before re-trip). */
    private function markObserveStart(string $user): void
    {
        $user = strtolower(trim($user));
        if ($user === '') {
            return;
        }
        $now = time();
        DialHotCache::set($this->observeKey($user), $now, 7200);
        $this->ensureObserveTable();
        try {
            $this->pdo->prepare(
                'INSERT INTO asr_cooldown_observe (username, reset_unix)
                 VALUES (?,?)
                 ON DUPLICATE KEY UPDATE reset_unix = VALUES(reset_unix)'
            )->execute([$user, $now]);
        } catch (\Throwable $e) {
            error_log('[ownswitch] asr_cooldown markObserveStart: ' . $e->getMessage());
        }
    }

    /** Global observation start when the feature is turned on. */
    private function markFeatureObserveStart(?int $userId): void
    {
        $now = time();
        $this->rawSet(self::SETTING_OBSERVE_SINCE, (string) $now, $userId);
        DialHotCache::forget('asrcool:feat_obs');
        DialHotCache::set('asrcool:feat_obs', $now, 7200);
        DialHotCache::forget('asrcool:cfg');
    }

    private function clearFeatureObserve(?int $userId): void
    {
        $this->rawSet(self::SETTING_OBSERVE_SINCE, '0', $userId);
        DialHotCache::forget('asrcool:feat_obs');
        DialHotCache::forget('asrcool:cfg');
    }

    private function featureObserveResetUnix(): int
    {
        $cached = DialHotCache::get('asrcool:feat_obs');
        if (is_numeric($cached)) {
            return max(0, (int) $cached);
        }
        $v = max(0, (int) ($this->rawGet(self::SETTING_OBSERVE_SINCE) ?? 0));
        DialHotCache::set('asrcool:feat_obs', $v, 30);
        return $v;
    }

    private function observeResetUnix(string $user): int
    {
        $user = strtolower(trim($user));
        if ($user === '') {
            return 0;
        }
        $cached = DialHotCache::get($this->observeKey($user));
        if (is_numeric($cached) && (int) $cached > 0) {
            return (int) $cached;
        }
        $this->ensureObserveTable();
        try {
            $st = $this->pdo->prepare(
                'SELECT reset_unix FROM asr_cooldown_observe WHERE username = ? LIMIT 1'
            );
            $st->execute([$user]);
            $v = $st->fetchColumn();
            if ($v !== false && is_numeric($v) && (int) $v > 0) {
                $reset = (int) $v;
                DialHotCache::set($this->observeKey($user), $reset, 7200);
                return $reset;
            }
        } catch (\Throwable) {
            // ignore
        }
        return 0;
    }

    private function clearObserve(string $user): void
    {
        $user = strtolower(trim($user));
        if ($user === '') {
            return;
        }
        DialHotCache::forget($this->observeKey($user));
        try {
            $this->pdo->prepare('DELETE FROM asr_cooldown_observe WHERE username = ?')->execute([$user]);
        } catch (\Throwable) {
            // ignore
        }
    }

    private function ensureObserveTable(): void
    {
        try {
            $this->pdo->exec(
                'CREATE TABLE IF NOT EXISTS asr_cooldown_observe (
                    username VARCHAR(64) NOT NULL,
                    reset_unix INT UNSIGNED NOT NULL,
                    PRIMARY KEY (username),
                    KEY ix_asrcool_obs_reset (reset_unix)
                 ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
            );
        } catch (\Throwable $e) {
            error_log('[ownswitch] asr_cooldown_observe ensure: ' . $e->getMessage());
        }
    }

    private function blockUntil(string $user): ?int
    {
        $cached = DialHotCache::get($this->blockKey($user));
        if (is_numeric($cached)) {
            $until = (int) $cached;
            if ($until > time()) {
                return $until;
            }
            DialHotCache::forget($this->blockKey($user));
        }

        $this->ensureBlocksTable();
        try {
            $st = $this->pdo->prepare(
                'SELECT until_unix FROM asr_cooldown_blocks WHERE username = ? LIMIT 1'
            );
            $st->execute([$user]);
            $until = $st->fetchColumn();
            if ($until === false || !is_numeric($until)) {
                return null;
            }
            $until = (int) $until;
            if ($until <= time()) {
                $this->expireBlocks();
                return null;
            }
            DialHotCache::set($this->blockKey($user), $until, max(1, $until - time()));
            return $until;
        } catch (\Throwable) {
            return null;
        }
    }

    private function persistBlock(
        string $user,
        int $until,
        int $asr,
        int $attempts,
        int $rplan,
        ?string $ip,
        bool $fwOk
    ): void {
        $this->ensureBlocksTable();
        try {
            $this->pdo->prepare(
                'INSERT INTO asr_cooldown_blocks
                    (username, until_unix, asr_pct, attempts, routing_plan_id, blocked_ip, fw_applied, tripped_at)
                 VALUES (?,?,?,?,?,?,?,UTC_TIMESTAMP())
                 ON DUPLICATE KEY UPDATE
                    until_unix = VALUES(until_unix),
                    asr_pct = VALUES(asr_pct),
                    attempts = VALUES(attempts),
                    routing_plan_id = VALUES(routing_plan_id),
                    blocked_ip = VALUES(blocked_ip),
                    fw_applied = VALUES(fw_applied),
                    tripped_at = VALUES(tripped_at)'
            )->execute([
                $user,
                $until,
                $asr,
                $attempts,
                $rplan,
                $ip,
                $fwOk ? 1 : 0,
            ]);
        } catch (\Throwable $e) {
            error_log('[ownswitch] asr_cooldown persistBlock: ' . $e->getMessage());
        }
    }

    private function clearBlockRow(string $user): void
    {
        try {
            $this->pdo->prepare('DELETE FROM asr_cooldown_blocks WHERE username = ?')->execute([$user]);
        } catch (\Throwable) {
            // ignore
        }
    }

    private function ensureBlocksTable(): void
    {
        if (self::$schemaReady) {
            return;
        }
        try {
            $this->pdo->exec(
                'CREATE TABLE IF NOT EXISTS asr_cooldown_blocks (
                    username VARCHAR(64) NOT NULL,
                    until_unix INT UNSIGNED NOT NULL,
                    asr_pct SMALLINT UNSIGNED NOT NULL DEFAULT 0,
                    attempts INT UNSIGNED NOT NULL DEFAULT 0,
                    routing_plan_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
                    blocked_ip VARCHAR(512) NULL,
                    fw_applied TINYINT UNSIGNED NOT NULL DEFAULT 0,
                    tripped_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (username),
                    KEY ix_asrcool_until (until_unix),
                    KEY ix_asrcool_ip (blocked_ip)
                 ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
            );
            // Migrate older installs missing IP columns.
            try {
                $cols = [];
                $st = $this->pdo->query('SHOW COLUMNS FROM asr_cooldown_blocks');
                while ($r = $st->fetch(PDO::FETCH_ASSOC)) {
                    $cols[strtolower((string) ($r['Field'] ?? ''))] = true;
                }
                if (!isset($cols['blocked_ip'])) {
                    $this->pdo->exec('ALTER TABLE asr_cooldown_blocks ADD COLUMN blocked_ip VARCHAR(512) NULL AFTER routing_plan_id');
                } else {
                    // Widen for multi-IP CSV (older installs used VARCHAR(45)).
                    try {
                        $this->pdo->exec('ALTER TABLE asr_cooldown_blocks MODIFY COLUMN blocked_ip VARCHAR(512) NULL');
                    } catch (\Throwable) {
                        // ignore
                    }
                }
                if (!isset($cols['fw_applied'])) {
                    $this->pdo->exec('ALTER TABLE asr_cooldown_blocks ADD COLUMN fw_applied TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER blocked_ip');
                }
            } catch (\Throwable) {
                // ignore migrate races
            }
            self::$schemaReady = true;
            $this->ensureObserveTable();
        } catch (\Throwable $e) {
            error_log('[ownswitch] asr_cooldown_blocks ensure: ' . $e->getMessage());
        }
    }

    /** @return array{enabled:bool,window_min:int,max_asr_pct:int,block_min:int,single_trunk_only:bool} */
    private function cachedConfig(): array
    {
        $cached = DialHotCache::get('asrcool:cfg');
        if (is_array($cached) && isset($cached['enabled'])) {
            return [
                'enabled' => !empty($cached['enabled']),
                'window_min' => (int) ($cached['window_min'] ?? 5),
                'max_asr_pct' => (int) ($cached['max_asr_pct'] ?? 20),
                'block_min' => (int) ($cached['block_min'] ?? 5),
                'single_trunk_only' => !isset($cached['single_trunk_only']) || !empty($cached['single_trunk_only']),
            ];
        }
        $cfg = $this->config();
        DialHotCache::set('asrcool:cfg', $cfg, 15);
        return $cfg;
    }

    private function blockKey(string $user): string
    {
        return 'asrcool:block:' . $user;
    }

    private function observeKey(string $user): string
    {
        return 'asrcool:observe:' . $user;
    }
}
