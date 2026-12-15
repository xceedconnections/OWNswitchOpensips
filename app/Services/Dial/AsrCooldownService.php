<?php

declare(strict_types=1);

namespace Ownswitch\Services\Dial;

use Ownswitch\Services\Settings\SettingsService;
use PDO;

/**
 * Per-SIP-user ASR cool-down: when a user hits a single-trunk group with very low ASR,
 * refuse new INVITEs for a while so the box can recover (no ACC flood).
 *
 * Settings (system_settings):
 *   asr_cooldown.enabled           0|1 (default 0)
 *   asr_cooldown.window_min        lookback minutes (default 5)
 *   asr_cooldown.min_attempts      min setups before evaluating (default 20)
 *   asr_cooldown.max_asr_pct       cool down when ASR% <= this (default 20)
 *   asr_cooldown.block_min         cool-down length minutes (default 5)
 *   asr_cooldown.single_trunk_only 1 = only when TG has exactly 1 active trunk (default 1)
 */
final class AsrCooldownService
{
    public const SETTING_ENABLED = 'asr_cooldown.enabled';
    public const SETTING_WINDOW = 'asr_cooldown.window_min';
    public const SETTING_MIN_ATTEMPTS = 'asr_cooldown.min_attempts';
    public const SETTING_MAX_ASR = 'asr_cooldown.max_asr_pct';
    public const SETTING_BLOCK = 'asr_cooldown.block_min';
    public const SETTING_SINGLE = 'asr_cooldown.single_trunk_only';

    public const DEFAULTS = [
        self::SETTING_ENABLED => '0',
        self::SETTING_WINDOW => '5',
        self::SETTING_MIN_ATTEMPTS => '20',
        self::SETTING_MAX_ASR => '20',
        self::SETTING_BLOCK => '5',
        self::SETTING_SINGLE => '1',
    ];

    public function __construct(private PDO $pdo)
    {
    }

    /** @return array{enabled:bool,window_min:int,min_attempts:int,max_asr_pct:int,block_min:int,single_trunk_only:bool} */
    public function config(): array
    {
        $s = new SettingsService($this->pdo);
        $en = trim((string) ($s->get(self::SETTING_ENABLED, self::DEFAULTS[self::SETTING_ENABLED]) ?? '0'));
        $window = max(1, min(60, (int) ($s->get(self::SETTING_WINDOW, self::DEFAULTS[self::SETTING_WINDOW]) ?? 5)));
        $minAtt = max(5, min(5000, (int) ($s->get(self::SETTING_MIN_ATTEMPTS, self::DEFAULTS[self::SETTING_MIN_ATTEMPTS]) ?? 20)));
        $maxAsr = max(0, min(100, (int) ($s->get(self::SETTING_MAX_ASR, self::DEFAULTS[self::SETTING_MAX_ASR]) ?? 20)));
        $block = max(1, min(120, (int) ($s->get(self::SETTING_BLOCK, self::DEFAULTS[self::SETTING_BLOCK]) ?? 5)));
        $single = trim((string) ($s->get(self::SETTING_SINGLE, self::DEFAULTS[self::SETTING_SINGLE]) ?? '1'));

        return [
            'enabled' => $en === '1' || strtolower($en) === 'true' || $en === 'yes',
            'window_min' => $window,
            'min_attempts' => $minAtt,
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
        $s = new SettingsService($this->pdo);
        $enabled = !empty($posted['enabled']) ? '1' : '0';
        $window = max(1, min(60, (int) ($posted['window_min'] ?? 5)));
        $minAtt = max(5, min(5000, (int) ($posted['min_attempts'] ?? 20)));
        $maxAsr = max(0, min(100, (int) ($posted['max_asr_pct'] ?? 20)));
        $block = max(1, min(120, (int) ($posted['block_min'] ?? 5)));
        $single = !empty($posted['single_trunk_only']) ? '1' : '0';
        $s->set(self::SETTING_ENABLED, $enabled, $userId);
        $s->set(self::SETTING_WINDOW, (string) $window, $userId);
        $s->set(self::SETTING_MIN_ATTEMPTS, (string) $minAtt, $userId);
        $s->set(self::SETTING_MAX_ASR, (string) $maxAsr, $userId);
        $s->set(self::SETTING_BLOCK, (string) $block, $userId);
        $s->set(self::SETTING_SINGLE, $single, $userId);
        DialHotCache::forget('asrcool:cfg');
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
        if ($stats['attempts'] < $cfg['min_attempts']) {
            return false;
        }
        $asr = $stats['attempts'] > 0
            ? (int) round(100.0 * $stats['answered'] / $stats['attempts'])
            : 100;
        if ($asr > $cfg['max_asr_pct']) {
            return false;
        }

        $this->trip($user, $cfg['block_min'], $asr, $stats['attempts'], $routingPlanId);
        return true;
    }

    public function isBlocked(string $username): bool
    {
        $user = strtolower(trim($username));
        if ($user === '') {
            return false;
        }
        $until = DialHotCache::get($this->blockKey($user));
        if (!is_numeric($until)) {
            return false;
        }
        if ((int) $until > time()) {
            return true;
        }
        DialHotCache::forget($this->blockKey($user));
        return false;
    }

    /** Seconds remaining on cool-down, or 0. */
    public function remainingSeconds(string $username): int
    {
        $user = strtolower(trim($username));
        $until = DialHotCache::get($this->blockKey($user));
        if (!is_numeric($until)) {
            return 0;
        }
        return max(0, (int) $until - time());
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
        // Short cache so dial CPS does not hammer MySQL; cool-down still reacts within ~20s.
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
        error_log(sprintf(
            '[ownswitch] ASR cool-down user=%s asr=%d%% attempts=%d rplan=%d block=%ds',
            $user,
            $asr,
            $attempts,
            $rplan,
            $ttl
        ));
    }

    /** @return array{enabled:bool,window_min:int,min_attempts:int,max_asr_pct:int,block_min:int,single_trunk_only:bool} */
    private function cachedConfig(): array
    {
        $cached = DialHotCache::get('asrcool:cfg');
        if (is_array($cached) && isset($cached['enabled'])) {
            return [
                'enabled' => !empty($cached['enabled']),
                'window_min' => (int) ($cached['window_min'] ?? 5),
                'min_attempts' => (int) ($cached['min_attempts'] ?? 20),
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
