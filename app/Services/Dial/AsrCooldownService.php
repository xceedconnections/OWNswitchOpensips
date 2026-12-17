<?php

declare(strict_types=1);

namespace Ownswitch\Services\Dial;

use PDO;

/**
 * Per-SIP-user ASR cool-down: when a user hits a single-trunk group with very low ASR,
 * refuse new INVITEs for a while so the box can recover (no ACC flood).
 *
 * Settings (system_settings; dedicated System Tools page — not Settings SCHEMA):
 *   asr_cooldown.enabled           0|1 (default 0)
 *   asr_cooldown.window_min        lookback minutes (default 5)
 *   asr_cooldown.max_asr_pct       cool down when ASR% <= this (default 20)
 *   asr_cooldown.block_min         cool-down length minutes (default 5)
 *   asr_cooldown.single_trunk_only 1 = only when TG has exactly 1 active trunk (default 1)
 *
 * Active blocks are stored in asr_cooldown_blocks (and DialHotCache) so the UI can
 * list every blocked SIP user with remaining time.
 */
final class AsrCooldownService
{
    public const SETTING_ENABLED = 'asr_cooldown.enabled';
    public const SETTING_WINDOW = 'asr_cooldown.window_min';
    public const SETTING_MAX_ASR = 'asr_cooldown.max_asr_pct';
    public const SETTING_BLOCK = 'asr_cooldown.block_min';
    public const SETTING_SINGLE = 'asr_cooldown.single_trunk_only';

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
     */
    public function shouldDeny(string $username, int $sipAccountId, int $routingPlanId): bool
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
            return true;
        }

        if ($cfg['single_trunk_only']) {
            if ($routingPlanId <= 0) {
                return false;
            }
            $trunks = $this->activeTrunkCount($routingPlanId);
            if ($trunks !== 1) {
                return false;
            }
        }

        $stats = $this->windowStats($sipAccountId, $cfg['window_min']);
        // No calls in the window → nothing to measure.
        if ($stats['attempts'] < 1) {
            return false;
        }
        $asr = (int) round(100.0 * $stats['answered'] / $stats['attempts']);
        if ($asr > $cfg['max_asr_pct']) {
            return false;
        }

        $this->trip($user, $cfg['block_min'], $asr, $stats['attempts'], $routingPlanId);
        return true;
    }

    public function isBlocked(string $username): bool
    {
        return $this->remainingSeconds($username) > 0;
    }

    /** Seconds remaining on cool-down, or 0. */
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
     * Active cool-downs for the System Tools panel / JSON poll.
     *
     * @return list<array{
     *   username:string,
     *   remaining_sec:int,
     *   until_unix:int,
     *   asr_pct:int,
     *   attempts:int,
     *   routing_plan_id:int,
     *   tripped_at:?string
     * }>
     */
    public function listActiveBlocks(): array
    {
        $this->ensureBlocksTable();
        $now = time();
        $out = [];
        try {
            $this->pdo->exec('DELETE FROM asr_cooldown_blocks WHERE until_unix <= ' . (int) $now);
            $st = $this->pdo->query(
                'SELECT username, until_unix, asr_pct, attempts, routing_plan_id, tripped_at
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
                $out[] = [
                    'username' => $user,
                    'remaining_sec' => $rem,
                    'until_unix' => $until,
                    'asr_pct' => (int) ($row['asr_pct'] ?? 0),
                    'attempts' => (int) ($row['attempts'] ?? 0),
                    'routing_plan_id' => (int) ($row['routing_plan_id'] ?? 0),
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
    public function windowStats(int $sipAccountId, int $windowMin): array
    {
        $cacheKey = 'asrcool:stats:' . $sipAccountId . ':' . $windowMin;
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
            $st = $this->pdo->prepare(
                "SELECT COUNT(*) AS n,
                        COALESCE(SUM(CASE WHEN disposition = 'ANSWERED' THEN 1 ELSE 0 END), 0) AS a
                 FROM cdrs
                 WHERE sip_account_id = ?
                   AND setup_at >= (UTC_TIMESTAMP() - INTERVAL ? MINUTE)"
            );
            $st->execute([$sipAccountId, max(1, $windowMin)]);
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

    private function trip(string $user, int $blockMin, int $asr, int $attempts, int $rplan): void
    {
        $ttl = max(60, $blockMin * 60);
        $until = time() + $ttl;
        DialHotCache::set($this->blockKey($user), $until, $ttl);
        $this->persistBlock($user, $until, $asr, $attempts, $rplan);
        error_log(sprintf(
            '[ownswitch] ASR cool-down user=%s asr=%d%% attempts=%d rplan=%d block=%ds',
            $user,
            $asr,
            $attempts,
            $rplan,
            $ttl
        ));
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
            $this->clearBlockRow($user);
            return null;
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
                $this->clearBlockRow($user);
                return null;
            }
            DialHotCache::set($this->blockKey($user), $until, max(1, $until - time()));
            return $until;
        } catch (\Throwable) {
            return null;
        }
    }

    private function persistBlock(string $user, int $until, int $asr, int $attempts, int $rplan): void
    {
        $this->ensureBlocksTable();
        try {
            $this->pdo->prepare(
                'INSERT INTO asr_cooldown_blocks
                    (username, until_unix, asr_pct, attempts, routing_plan_id, tripped_at)
                 VALUES (?,?,?,?,?,UTC_TIMESTAMP())
                 ON DUPLICATE KEY UPDATE
                    until_unix = VALUES(until_unix),
                    asr_pct = VALUES(asr_pct),
                    attempts = VALUES(attempts),
                    routing_plan_id = VALUES(routing_plan_id),
                    tripped_at = VALUES(tripped_at)'
            )->execute([$user, $until, $asr, $attempts, $rplan]);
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
                    tripped_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (username),
                    KEY ix_asrcool_until (until_unix)
                 ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
            );
            self::$schemaReady = true;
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
}
