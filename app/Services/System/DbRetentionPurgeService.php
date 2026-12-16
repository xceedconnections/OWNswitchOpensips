<?php

declare(strict_types=1);

namespace Ownswitch\Services\System;

use Ownswitch\App;
use Ownswitch\Integrations\OpenSIPS\OpensipsProvisioner;
use Ownswitch\Support\Timezone;
use PDO;

/**
 * Daily purge of old OpenSIPS ACC/missed_calls and unlinked CDR attempt legs.
 * Settings live under System Tools → Cron.
 */
final class DbRetentionPurgeService
{
    public const ACC_DAYS_MIN = 1;
    public const ACC_DAYS_MAX = 30;
    public const LEGS_DAYS_MIN = 1;
    public const LEGS_DAYS_MAX = 30;
    public const DEFAULT_ACC_DAYS = 3;
    public const DEFAULT_LEGS_DAYS = 3;
    public const DEFAULT_TIME_HM = '03:30';

    private const BATCH = 5000;
    private const MAX_BATCHES = 1200; // hard cap ~6M rows / run (batched with short pauses)

    public function __construct(private PDO $pdo)
    {
    }

    /**
     * @return array{
     *   enabled:bool,
     *   acc_days:int,
     *   legs_days:int,
     *   time_hm:string,
     *   timezone:string,
     *   last_run_at:?string,
     *   last_result:?string,
     *   last_deleted_acc:int,
     *   last_deleted_missed:int,
     *   last_deleted_legs:int,
     *   updated_at_utc:?string
     * }
     */
    public function config(): array
    {
        $cfg = $this->defaults();
        $path = $this->portalConfigPath();
        if (is_file($path)) {
            $raw = @file_get_contents($path);
            $j = is_string($raw) ? json_decode($raw, true) : null;
            if (is_array($j)) {
                $cfg = $this->normalizeConfig($j + $cfg);
            }
        }
        // Optional host conf (written by system-tools helper).
        $host = '/etc/ownswitch/db-retention.conf';
        if (is_file($host)) {
            $txt = (string) @file_get_contents($host);
            if (preg_match('/^ENABLED=([01])/m', $txt, $m)) {
                $cfg['enabled'] = $m[1] === '1';
            }
            if (preg_match('/^ACC_DAYS=(\d+)/m', $txt, $m)) {
                $cfg['acc_days'] = $this->clampDays((int) $m[1], self::DEFAULT_ACC_DAYS, self::ACC_DAYS_MIN, self::ACC_DAYS_MAX);
            }
            if (preg_match('/^LEGS_DAYS=(\d+)/m', $txt, $m)) {
                $cfg['legs_days'] = $this->clampDays((int) $m[1], self::DEFAULT_LEGS_DAYS, self::LEGS_DAYS_MIN, self::LEGS_DAYS_MAX);
            }
            if (preg_match('/^TIME_HM=([0-2]?\d:[0-5]\d)/m', $txt, $m)) {
                $cfg['time_hm'] = $this->normalizeHm($m[1]) ?: $cfg['time_hm'];
            }
            if (preg_match('/^TIMEZONE=([A-Za-z_\/]+)/m', $txt, $m)) {
                $cfg['timezone'] = Timezone::normalize($m[1]);
            }
        }
        return $cfg;
    }

    /**
     * @param array<string,mixed> $in
     * @return array{ok:bool,detail:string,config:array<string,mixed>}
     */
    public function save(array $in): array
    {
        $cfg = $this->normalizeConfig($in + $this->config());
        $cfg['updated_at_utc'] = gmdate('c');
        // Preserve last-run stats when only schedule/settings change.
        $prev = $this->config();
        foreach (['last_run_at', 'last_result', 'last_deleted_acc', 'last_deleted_missed', 'last_deleted_legs'] as $k) {
            if (!array_key_exists($k, $in) && isset($prev[$k])) {
                $cfg[$k] = $prev[$k];
            }
        }
        $path = $this->portalConfigPath();
        $dir = dirname($path);
        if (!is_dir($dir)) {
            @mkdir($dir, 0770, true);
        }
        $ok = @file_put_contents(
            $path,
            json_encode($cfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n",
            LOCK_EX
        );
        if ($ok === false) {
            return ['ok' => false, 'detail' => 'Could not save DB retention settings.', 'config' => $cfg];
        }
        return [
            'ok' => true,
            'detail' => sprintf(
                'DB retention saved: ACC/missed %d day(s), unlinked legs %d day(s), daily %s %s%s.',
                $cfg['acc_days'],
                $cfg['legs_days'],
                $cfg['time_hm'],
                $cfg['timezone'],
                $cfg['enabled'] ? '' : ' (disabled)'
            ),
            'config' => $cfg,
        ];
    }

    /**
     * @return array{
     *   ok:bool,
     *   detail:string,
     *   deleted_acc:int,
     *   deleted_missed:int,
     *   deleted_legs:int,
     *   skipped:bool
     * }
     */
    public function run(?array $override = null): array
    {
        @set_time_limit(0);
        $cfg = $this->normalizeConfig(($override ?? []) + $this->config());
        if (empty($cfg['enabled']) && $override === null) {
            $detail = 'DB retention purge skipped (disabled in System Tools → Cron).';
            $this->persistLastRun($cfg, $detail, 0, 0, 0);
            return [
                'ok' => true,
                'detail' => $detail,
                'deleted_acc' => 0,
                'deleted_missed' => 0,
                'deleted_legs' => 0,
                'skipped' => true,
            ];
        }

        $accCutoff = gmdate('Y-m-d H:i:s', time() - ((int) $cfg['acc_days'] * 86400));
        $legsCutoff = gmdate('Y-m-d H:i:s', time() - ((int) $cfg['legs_days'] * 86400));

        $deletedAcc = 0;
        $deletedMissed = 0;
        $deletedLegs = 0;
        $notes = [];

        try {
            $os = OpensipsProvisioner::fromConfig()->pdo();
            if ($os === null) {
                $notes[] = 'OpenSIPS DB unavailable — ACC/missed skipped';
            } else {
                $deletedAcc = $this->deleteBatched(
                    $os,
                    'DELETE FROM acc WHERE time < ? LIMIT ' . self::BATCH,
                    [$accCutoff]
                );
                $deletedMissed = $this->deleteBatched(
                    $os,
                    'DELETE FROM missed_calls WHERE time < ? LIMIT ' . self::BATCH,
                    [$accCutoff]
                );
            }
        } catch (\Throwable $e) {
            $notes[] = 'ACC/missed error: ' . mb_substr($e->getMessage(), 0, 120);
        }

        try {
            $deletedLegs = $this->deleteBatched(
                $this->pdo,
                'DELETE FROM cdr_attempt_legs WHERE cdr_id IS NULL AND created_at < ? LIMIT ' . self::BATCH,
                [$legsCutoff]
            );
        } catch (\Throwable $e) {
            $notes[] = 'legs error: ' . mb_substr($e->getMessage(), 0, 120);
        }

        $detail = sprintf(
            'DB retention purge: acc=%d missed=%d unlinked_legs=%d (keep ACC %dd, legs %dd).',
            $deletedAcc,
            $deletedMissed,
            $deletedLegs,
            (int) $cfg['acc_days'],
            (int) $cfg['legs_days']
        );
        if ($notes !== []) {
            $detail .= ' ' . implode('; ', $notes);
        }
        $this->persistLastRun($cfg, $detail, $deletedAcc, $deletedMissed, $deletedLegs);

        return [
            'ok' => true,
            'detail' => $detail,
            'deleted_acc' => $deletedAcc,
            'deleted_missed' => $deletedMissed,
            'deleted_legs' => $deletedLegs,
            'skipped' => false,
        ];
    }

    /** Next daily run instant formatted for the viewer timezone. */
    public function nextRunDisplay(string $viewerTz): string
    {
        $cfg = $this->config();
        if (!$cfg['enabled']) {
            return 'disabled';
        }
        try {
            $tz = new \DateTimeZone($cfg['timezone']);
            $now = new \DateTimeImmutable('now', $tz);
            [$h, $m] = array_map('intval', explode(':', $cfg['time_hm']));
            $next = $now->setTime($h, $m, 0);
            if ($next <= $now) {
                $next = $next->modify('+1 day');
            }
            return Timezone::formatAny($next->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'), $viewerTz);
        } catch (\Throwable) {
            return '';
        }
    }

    public function lastRunDisplay(string $viewerTz): string
    {
        $cfg = $this->config();
        $at = trim((string) ($cfg['last_run_at'] ?? ''));
        if ($at === '') {
            return '';
        }
        return Timezone::formatAny($at, $viewerTz);
    }

    /** @param array<string,mixed> $cfg */
    private function persistLastRun(array $cfg, string $detail, int $acc, int $missed, int $legs): void
    {
        $cfg = $this->normalizeConfig($cfg);
        $cfg['last_run_at'] = gmdate('c');
        $cfg['last_result'] = $detail;
        $cfg['last_deleted_acc'] = $acc;
        $cfg['last_deleted_missed'] = $missed;
        $cfg['last_deleted_legs'] = $legs;
        $cfg['updated_at_utc'] = $cfg['updated_at_utc'] ?? gmdate('c');
        $path = $this->portalConfigPath();
        $dir = dirname($path);
        if (!is_dir($dir)) {
            @mkdir($dir, 0770, true);
        }
        @file_put_contents(
            $path,
            json_encode($cfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n",
            LOCK_EX
        );
    }

    /** @param list<mixed> $params */
    private function deleteBatched(PDO $pdo, string $sql, array $params): int
    {
        $total = 0;
        $st = $pdo->prepare($sql);
        for ($i = 0; $i < self::MAX_BATCHES; $i++) {
            $st->execute($params);
            $n = $st->rowCount();
            if ($n <= 0) {
                break;
            }
            $total += $n;
            if ($n < self::BATCH) {
                break;
            }
            usleep(20000); // 20ms breath for live traffic
        }
        return $total;
    }

    /** @return array<string,mixed> */
    private function defaults(): array
    {
        return [
            'enabled' => true,
            'acc_days' => self::DEFAULT_ACC_DAYS,
            'legs_days' => self::DEFAULT_LEGS_DAYS,
            'time_hm' => self::DEFAULT_TIME_HM,
            'timezone' => Timezone::systemDefault() ?: 'Asia/Karachi',
            'last_run_at' => null,
            'last_result' => null,
            'last_deleted_acc' => 0,
            'last_deleted_missed' => 0,
            'last_deleted_legs' => 0,
            'updated_at_utc' => null,
        ];
    }

    /**
     * @param array<string,mixed> $in
     * @return array<string,mixed>
     */
    private function normalizeConfig(array $in): array
    {
        $cfg = $this->defaults();
        $en = $in['enabled'] ?? true;
        if (is_string($en)) {
            $en = in_array(strtolower($en), ['1', 'true', 'yes', 'on'], true);
        }
        $cfg['enabled'] = (bool) $en;
        $cfg['acc_days'] = $this->clampDays(
            (int) ($in['acc_days'] ?? self::DEFAULT_ACC_DAYS),
            self::DEFAULT_ACC_DAYS,
            self::ACC_DAYS_MIN,
            self::ACC_DAYS_MAX
        );
        $cfg['legs_days'] = $this->clampDays(
            (int) ($in['legs_days'] ?? self::DEFAULT_LEGS_DAYS),
            self::DEFAULT_LEGS_DAYS,
            self::LEGS_DAYS_MIN,
            self::LEGS_DAYS_MAX
        );
        $hm = $this->normalizeHm((string) ($in['time_hm'] ?? self::DEFAULT_TIME_HM));
        $cfg['time_hm'] = $hm !== '' ? $hm : self::DEFAULT_TIME_HM;
        $cfg['timezone'] = Timezone::normalize((string) ($in['timezone'] ?? $cfg['timezone']));
        $cfg['last_run_at'] = isset($in['last_run_at']) && is_string($in['last_run_at']) ? $in['last_run_at'] : null;
        $cfg['last_result'] = isset($in['last_result']) && is_string($in['last_result']) ? $in['last_result'] : null;
        $cfg['last_deleted_acc'] = (int) ($in['last_deleted_acc'] ?? 0);
        $cfg['last_deleted_missed'] = (int) ($in['last_deleted_missed'] ?? 0);
        $cfg['last_deleted_legs'] = (int) ($in['last_deleted_legs'] ?? 0);
        $cfg['updated_at_utc'] = isset($in['updated_at_utc']) && is_string($in['updated_at_utc']) ? $in['updated_at_utc'] : null;
        return $cfg;
    }

    private function clampDays(int $n, int $default, int $min, int $max): int
    {
        if ($n < $min || $n > $max) {
            return $default;
        }
        return $n;
    }

    private function normalizeHm(string $hm): string
    {
        $hm = trim($hm);
        if (!preg_match('/^([01]?\d|2[0-3]):([0-5]\d)$/', $hm, $m)) {
            return '';
        }
        return sprintf('%02d:%02d', (int) $m[1], (int) $m[2]);
    }

    private function portalConfigPath(): string
    {
        return App::basePath('storage/scheduler/db_retention.json');
    }
}
