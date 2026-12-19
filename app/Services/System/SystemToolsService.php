<?php

declare(strict_types=1);

namespace Ownswitch\Services\System;

use Ownswitch\App;
use Ownswitch\Services\Reports\CallSummaryRollupService;
use Ownswitch\Support\Timezone;

/**
 * Settings → System Tools (Disk Clean + Cron schedule + binlog info).
 */
final class SystemToolsService
{
    private const BIN = '/usr/local/sbin/ownswitch-system-tools';

    /** Allowed report rollup intervals (minutes). */
    public const REPORT_INTERVALS = [
        5 => 'Every 5 minutes',
        10 => 'Every 10 minutes',
        15 => 'Every 15 minutes',
        60 => 'Every 60 minutes',
        120 => 'Every 2 hours',
        360 => 'Every 6 hours',
        720 => 'Every 12 hours',
    ];

    public function helperInstalled(): bool
    {
        return is_file(self::BIN);
    }

    /** @return array{ok:bool,detail:string,helper:bool,fields:array<string,string>} */
    public function diskStatus(): array
    {
        if (!is_file(self::BIN)) {
            return $this->missingHelper('Disk status');
        }
        $res = SudoHelper::run(self::BIN, ['disk-status']);
        return [
            'ok' => $res['ok'],
            'detail' => $res['detail'],
            'helper' => true,
            'fields' => $res['fields'],
        ];
    }

    /** @return array{ok:bool,detail:string,helper:bool,fields:array<string,string>} */
    public function diskClean(): array
    {
        if (!is_file(self::BIN)) {
            return $this->missingHelper('Disk clean');
        }
        @set_time_limit(0);
        $res = SudoHelper::run(self::BIN, ['disk-clean']);
        return [
            'ok' => $res['ok'],
            'detail' => $res['detail'],
            'helper' => true,
            'fields' => $res['fields'],
        ];
    }

    /**
     * @return array{
     *   ok:bool,detail:string,helper:bool,
     *   jobs:list<array<string,string>>,
     *   binlog:array<string,string>,
     *   fields:array<string,string>,
     *   report_interval_min:int
     * }
     */
    /**
     * @param string|null $viewerTz Admin profile timezone for Last/Next display (falls back to system).
     */
    public function cronStatus(?string $viewerTz = null): array
    {
        $viewerTz = Timezone::normalize($viewerTz ?: Timezone::systemDefault());
        $reportMin = $this->savedReportInterval();
        if (!is_file(self::BIN)) {
            $miss = $this->missingHelper('Cron');
            return $miss + [
                'jobs' => $this->fallbackJobs($reportMin, $viewerTz),
                'binlog' => [],
                'report_interval_min' => $reportMin,
                'db_retention' => (new DbRetentionPurgeService(App::db()))->config(),
                'dial_cache' => $this->dialCacheConfig(),
                'viewer_timezone' => $viewerTz,
            ];
        }
        $cron = SudoHelper::run(self::BIN, ['cron-list']);
        $bin = SudoHelper::run(self::BIN, ['binlog-status']);
        $f = $cron['fields'];
        $cal = (string) ($f['backup_on_calendar'] ?? '');
        $tz = trim((string) ($f['backup_timezone'] ?? ''));
        if ($tz === '' || $tz === 'UTC') {
            if (preg_match('#([A-Za-z]+/[A-Za-z_]+)#', $cal, $mTz)) {
                $tz = $mTz[1];
            } else {
                $tz = $viewerTz !== '' ? $viewerTz : 'Asia/Karachi';
            }
        }
        if (isset($f['report_interval_min']) && ctype_digit((string) $f['report_interval_min'])) {
            $fromHelper = (int) $f['report_interval_min'];
            if (isset(self::REPORT_INTERVALS[$fromHelper])) {
                $reportMin = $fromHelper;
            }
        }

        $jobs = [];
        $jobs[] = [
            'id' => 'backup',
            'name' => 'Daily backup',
            'schedule' => $this->humanBackupSchedule($f + ['backup_timezone' => $tz]),
            'timezone' => $tz,
            'time_hm' => $this->extractHm($cal),
            'active' => (string) ($f['backup_timer_active'] ?? ''),
            'enabled' => (string) ($f['backup_timer_enabled'] ?? ''),
            'next' => Timezone::formatAny((string) ($f['backup_next'] ?? ''), $viewerTz),
            'last' => Timezone::formatAny((string) ($f['backup_last'] ?? ''), $viewerTz),
            'editable' => '1',
            'runnable' => '1',
        ];
        $reportLast = $this->reportLastRollupDisplay($viewerTz);
        $reportNext = $this->reportNextRunDisplay($reportMin, $viewerTz);
        $logLine = trim((string) ($f['report_last_line'] ?? ''));
        if ($reportLast === '' && $logLine !== '') {
            $reportLast = $logLine;
        }
        $jobs[] = [
            'id' => 'report_rollup',
            'name' => 'CDR → Reports rollup',
            'schedule' => self::REPORT_INTERVALS[$reportMin] ?? ('Every ' . $reportMin . ' minutes'),
            'timezone' => $viewerTz,
            'time_hm' => '',
            'interval_min' => (string) $reportMin,
            'active' => (string) ($f['report_cron_active'] ?? (is_file('/etc/cron.d/ownswitch-report-rollup') ? 'active' : 'unknown')),
            'enabled' => '',
            'next' => $reportNext,
            'last' => $reportLast,
            'editable' => '1',
            'runnable' => '1',
        ];
        $jobs[] = $this->dbRetentionJob($viewerTz, $f);
        $jobs[] = $this->dialCacheJob($viewerTz, $f);
        $jobs[] = [
            'id' => 'scheduler',
            'name' => 'Portal scheduler',
            'schedule' => 'Every minute (honors report interval)',
            'timezone' => $viewerTz,
            'time_hm' => '',
            'active' => (string) ($f['scheduler_active'] ?? ''),
            'enabled' => '',
            'next' => Timezone::formatAny((string) ($f['scheduler_next'] ?? ''), $viewerTz),
            'last' => '',
            'editable' => '0',
            'runnable' => '0',
        ];
        $jobs[] = [
            'id' => 'autotune',
            'name' => 'Autotune',
            'schedule' => 'Timer-based',
            'timezone' => $viewerTz,
            'time_hm' => '',
            'active' => (string) ($f['autotune_active'] ?? ''),
            'enabled' => '',
            'next' => '',
            'last' => '',
            'editable' => '0',
            'runnable' => '0',
        ];
        $cronFiles = trim((string) ($f['cron_d_files'] ?? ''));
        if ($cronFiles !== '') {
            foreach (explode(',', $cronFiles) as $cf) {
                $cf = trim($cf);
                if ($cf === '' || $cf === 'ownswitch-report-rollup' || $cf === 'ownswitch-db-retention' || $cf === 'ownswitch-dial-cache') {
                    continue; // already shown as dedicated jobs
                }
                $jobs[] = [
                    'id' => 'cron_' . $cf,
                    'name' => 'cron.d/' . $cf,
                    'schedule' => 'See /etc/cron.d/' . $cf,
                    'timezone' => $viewerTz,
                    'time_hm' => '',
                    'active' => 'file',
                    'enabled' => '',
                    'next' => '',
                    'last' => '',
                    'editable' => '0',
                    'runnable' => '0',
                ];
            }
        }

        $bf = $bin['fields'];
        $binlog = [
            'expire_seconds' => (string) ($bf['binlog_expire_seconds'] ?? ''),
            'expire_days' => (string) ($bf['binlog_expire_days'] ?? ''),
            'max_size' => (string) ($bf['binlog_max_size'] ?? ''),
            'file_count' => (string) ($bf['binlog_file_count'] ?? '0'),
            'total_bytes' => (string) ($bf['binlog_total_bytes'] ?? ''),
            'oldest' => (string) ($bf['binlog_oldest'] ?? ''),
            'newest' => (string) ($bf['binlog_newest'] ?? ''),
            'pruned' => (string) ($bf['binlog_pruned'] ?? ''),
        ];

        return [
            'ok' => $cron['ok'],
            'detail' => $cron['detail'],
            'helper' => true,
            'jobs' => $jobs,
            'binlog' => $binlog,
            'fields' => $f,
            'report_interval_min' => $reportMin,
            'db_retention' => (new DbRetentionPurgeService(App::db()))->config(),
            'dial_cache' => $this->dialCacheConfig($f),
            'viewer_timezone' => $viewerTz,
        ];
    }

    /** @return array{ok:bool,detail:string} */
    public function setBackupSchedule(string $hm, string $timezone = 'Asia/Karachi'): array
    {
        if (!is_file(self::BIN)) {
            $m = $this->missingHelper('Cron');
            return ['ok' => false, 'detail' => $m['detail']];
        }
        $hm = trim($hm);
        $timezone = trim($timezone) !== '' ? trim($timezone) : 'Asia/Karachi';
        if (!preg_match('/^([01]?\d|2[0-3]):([0-5]\d)$/', $hm)) {
            return ['ok' => false, 'detail' => 'Invalid time. Use HH:MM (24-hour), e.g. 12:00 for 12:00 PM Pakistan time.'];
        }
        $res = SudoHelper::run(self::BIN, ['cron-set-backup', $hm, $timezone]);
        return ['ok' => $res['ok'], 'detail' => $res['detail']];
    }

    /** @return array{ok:bool,detail:string} */
    public function setReportSchedule(int $minutes): array
    {
        if (!isset(self::REPORT_INTERVALS[$minutes])) {
            return ['ok' => false, 'detail' => 'Invalid report interval. Choose 5, 10, 15, 60, 120, 360, or 720 minutes.'];
        }
        $this->persistReportInterval($minutes);
        if (!is_file(self::BIN)) {
            return [
                'ok' => true,
                'detail' => 'Saved interval in portal settings (' . self::REPORT_INTERVALS[$minutes] . '). Install System Tools helper so cron.d is updated on the server.',
            ];
        }
        $res = SudoHelper::run(self::BIN, ['cron-set-report', (string) $minutes]);
        if ($res['ok']) {
            return ['ok' => true, 'detail' => $res['detail']];
        }
        return [
            'ok' => false,
            'detail' => $res['detail'] . ' (portal setting was still saved as ' . self::REPORT_INTERVALS[$minutes] . ' for the scheduler.)',
        ];
    }

    /** @return array{ok:bool,detail:string} */
    public function runBackupNow(): array
    {
        @set_time_limit(0);
        $r = (new BackupRestoreService())->create();
        return ['ok' => $r['ok'], 'detail' => $r['detail']];
    }

    /** @return array{ok:bool,detail:string} */
    public function runReportNow(): array
    {
        @set_time_limit(0);
        if (is_file(self::BIN)) {
            $res = SudoHelper::run(self::BIN, ['cron-run-report']);
            if ($res['ok']) {
                return ['ok' => true, 'detail' => $res['detail']];
            }
            // Fall through to in-process rollup if helper is outdated.
        }
        try {
            $pdo = App::db();
            // Same path as cron: apply pending CDRs into summaries + refresh last-2h hourly.
            $svc = new CallSummaryRollupService($pdo);
            $window = $svc->cronCatchupWindowMinutes();
            $r = $svc->rollupRecent($window, 5000);
            $applied = (int) ($r['applied'] ?? 0);
            $already = (int) ($r['already'] ?? 0);
            $inWin = (int) ($r['cdrs_in_window'] ?? 0);
            $win = (int) ($r['window_min'] ?? $window);
            if ($applied === 0 && $inWin > 0) {
                $detail = sprintf(
                    'Reports already up to date. Last %dm: %d/%d CDR(s) already in summaries. Hourly Summary refreshed for the last 2 hours.',
                    $win,
                    $already,
                    $inWin
                );
            } elseif ($applied === 0) {
                $detail = sprintf(
                    'Report rollup finished. No CDRs in the last %dm window. Hourly Summary refreshed for the last 2 hours.',
                    $win
                );
            } else {
                $detail = sprintf(
                    'Report rollup finished: newly applied %d CDR(s); %d/%d already in summaries (last %dm). Hourly Summary refreshed for the last 2 hours.',
                    $applied,
                    $already,
                    $inWin,
                    $win
                );
            }
            return ['ok' => true, 'detail' => $detail];
        } catch (\Throwable $e) {
            return ['ok' => false, 'detail' => 'Report rollup failed: ' . mb_substr($e->getMessage(), 0, 300)];
        }
    }

    /**
     * @param array<string,mixed> $in
     * @return array{ok:bool,detail:string}
     */
    public function setDbRetentionSchedule(array $in): array
    {
        $svc = new DbRetentionPurgeService(App::db());
        $saved = $svc->save($in);
        if (!$saved['ok']) {
            return ['ok' => false, 'detail' => $saved['detail']];
        }
        $cfg = $saved['config'];
        if (!is_file(self::BIN)) {
            return [
                'ok' => true,
                'detail' => $saved['detail'] . ' Install System Tools helper so /etc/cron.d is updated on the server.',
            ];
        }
        $res = SudoHelper::run(self::BIN, [
            'cron-set-db-retention',
            !empty($cfg['enabled']) ? '1' : '0',
            (string) (int) $cfg['acc_days'],
            (string) (int) $cfg['legs_days'],
            (string) $cfg['time_hm'],
            (string) $cfg['timezone'],
        ]);
        if ($res['ok']) {
            return ['ok' => true, 'detail' => $res['detail'] !== '' ? $res['detail'] : $saved['detail']];
        }
        return [
            'ok' => false,
            'detail' => $res['detail'] . ' (portal setting was still saved.)',
        ];
    }

    /** @return array{ok:bool,detail:string} */
    public function runDbRetentionNow(): array
    {
        @set_time_limit(0);
        if (is_file(self::BIN)) {
            $res = SudoHelper::run(self::BIN, ['cron-run-db-retention']);
            if ($res['ok']) {
                return ['ok' => true, 'detail' => $res['detail']];
            }
            // Fall through if helper is outdated.
        }
        try {
            $r = (new DbRetentionPurgeService(App::db()))->run(['enabled' => true]);
            return ['ok' => !empty($r['ok']), 'detail' => (string) ($r['detail'] ?? 'Done')];
        } catch (\Throwable $e) {
            return ['ok' => false, 'detail' => 'DB retention purge failed: ' . mb_substr($e->getMessage(), 0, 300)];
        }
    }

    /**
     * @param array<string,string> $helperFields
     * @return array<string,string>
     */
    private function dbRetentionJob(string $viewerTz, array $helperFields = []): array
    {
        $svc = new DbRetentionPurgeService(App::db());
        $cfg = $svc->config();
        $hm = (string) ($cfg['time_hm'] ?? DbRetentionPurgeService::DEFAULT_TIME_HM);
        $tz = (string) ($cfg['timezone'] ?? $viewerTz);
        $enabled = !empty($cfg['enabled']);
        $schedule = sprintf(
            'Daily %s %s — ACC/missed %dd, unlinked legs %dd',
            $hm,
            $tz,
            (int) $cfg['acc_days'],
            (int) $cfg['legs_days']
        );
        $active = (string) ($helperFields['db_retention_cron_active'] ?? '');
        if ($active === '') {
            $active = is_file('/etc/cron.d/ownswitch-db-retention') ? 'active' : ($enabled ? 'pending' : 'disabled');
        }
        if (!$enabled) {
            $active = 'disabled';
        }
        $last = $svc->lastRunDisplay($viewerTz);
        if ($last === '' && trim((string) ($helperFields['db_retention_last_line'] ?? '')) !== '') {
            $last = trim((string) $helperFields['db_retention_last_line']);
        }
        return [
            'id' => 'db_retention',
            'name' => 'DB retention (ACC / legs)',
            'schedule' => $schedule,
            'timezone' => $tz,
            'time_hm' => $hm,
            'active' => $active,
            'enabled' => $enabled ? '1' : '0',
            'next' => $svc->nextRunDisplay($viewerTz),
            'last' => $last,
            'editable' => '1',
            'runnable' => '1',
            'acc_days' => (string) (int) $cfg['acc_days'],
            'legs_days' => (string) (int) $cfg['legs_days'],
            'last_result' => (string) ($cfg['last_result'] ?? ''),
        ];
    }

    /**
     * @param array<string,string> $helperFields
     * @return array<string,mixed>
     */
    public function dialCacheConfig(array $helperFields = []): array
    {
        $enabled = true;
        $hm = '04:15';
        $tz = 'Asia/Karachi';
        $file = App::basePath('storage/scheduler/dial_cache.json');
        if (is_file($file)) {
            $raw = json_decode((string) file_get_contents($file), true);
            if (is_array($raw)) {
                $enabled = !empty($raw['enabled']);
                $hm = (string) ($raw['time_hm'] ?? $hm);
                $tz = (string) ($raw['timezone'] ?? $tz);
            }
        }
        if (($helperFields['dial_cache_time_hm'] ?? '') !== '') {
            $hm = (string) $helperFields['dial_cache_time_hm'];
        }
        if (($helperFields['dial_cache_timezone'] ?? '') !== '') {
            $tz = (string) $helperFields['dial_cache_timezone'];
        }
        if (isset($helperFields['dial_cache_enabled'])) {
            $enabled = (string) $helperFields['dial_cache_enabled'] === '1';
        }
        $status = [];
        try {
            $status = \Ownswitch\Services\Dial\DialSnapshotCache::status();
        } catch (\Throwable) {
            $status = [];
        }
        return [
            'enabled' => $enabled,
            'time_hm' => $hm,
            'timezone' => $tz,
            'status' => $status,
            'cron_active' => (string) ($helperFields['dial_cache_cron_active'] ?? ''),
            'last_line' => (string) ($helperFields['dial_cache_last_line'] ?? ''),
        ];
    }

    /**
     * @param array<string,string> $helperFields
     * @return array<string,string>
     */
    private function dialCacheJob(string $viewerTz, array $helperFields = []): array
    {
        $cfg = $this->dialCacheConfig($helperFields);
        $enabled = !empty($cfg['enabled']);
        $hm = (string) $cfg['time_hm'];
        $tz = (string) $cfg['timezone'];
        $active = (string) ($cfg['cron_active'] ?? '');
        if ($active === '') {
            $active = is_file('/etc/cron.d/ownswitch-dial-cache') ? 'active' : ($enabled ? 'pending' : 'disabled');
        }
        if (!$enabled) {
            $active = 'disabled';
        }
        $status = is_array($cfg['status'] ?? null) ? $cfg['status'] : [];
        $last = (string) ($status['built_at'] ?? '');
        if ($last !== '') {
            $last = Timezone::formatAny($last, $viewerTz);
        } elseif (trim((string) ($cfg['last_line'] ?? '')) !== '') {
            $last = trim((string) $cfg['last_line']);
        }
        return [
            'id' => 'dial_cache',
            'name' => 'Dial cache (clear + rebuild)',
            'schedule' => $enabled ? ('Daily ' . $hm . ' ' . $tz) : 'Daily rebuild off',
            'timezone' => $tz,
            'time_hm' => $hm,
            'active' => $active,
            'enabled' => $enabled ? '1' : '0',
            'next' => '',
            'last' => $last,
            'editable' => '1',
            'runnable' => '1',
        ];
    }

    /**
     * @param array{enabled?:bool,time_hm?:string,timezone?:string} $in
     * @return array{ok:bool,detail:string}
     */
    public function setDialCacheSchedule(array $in): array
    {
        $enabled = !empty($in['enabled']);
        $hm = trim((string) ($in['time_hm'] ?? '04:15'));
        $tz = trim((string) ($in['timezone'] ?? 'Asia/Karachi'));
        if (!preg_match('/^([01]?[0-9]|2[0-3]):([0-5][0-9])$/', $hm)) {
            return ['ok' => false, 'detail' => 'Invalid time. Use HH:MM (24-hour).'];
        }
        $parts = explode(':', $hm);
        $hm = sprintf('%02d:%02d', (int) $parts[0], (int) $parts[1]);
        $tz = Timezone::normalize($tz);
        $path = App::basePath('storage/scheduler/dial_cache.json');
        $dir = dirname($path);
        if (!is_dir($dir)) {
            @mkdir($dir, 0770, true);
        }
        @file_put_contents($path, json_encode([
            'enabled' => $enabled,
            'time_hm' => $hm,
            'timezone' => $tz,
            'updated_at_utc' => gmdate('c'),
        ], JSON_PRETTY_PRINT) . "\n", LOCK_EX);

        if (!is_file(self::BIN)) {
            return [
                'ok' => true,
                'detail' => 'Dial cache schedule saved in the portal. Install System Tools helper so cron.d is updated.',
            ];
        }
        $res = SudoHelper::run(self::BIN, [
            'cron-set-dial-cache',
            $enabled ? '1' : '0',
            $hm,
            $tz,
        ]);
        return [
            'ok' => !empty($res['ok']),
            'detail' => (string) ($res['detail'] ?? ($enabled ? 'Dial cache schedule saved.' : 'Dial cache daily rebuild disabled.')),
        ];
    }

    /** @return array{ok:bool,detail:string} */
    public function runDialCacheNow(): array
    {
        @set_time_limit(0);
        if (is_file(self::BIN)) {
            $res = SudoHelper::run(self::BIN, ['cron-run-dial-cache']);
            if (!empty($res['ok'])) {
                return ['ok' => true, 'detail' => (string) $res['detail']];
            }
        }
        try {
            $built = \Ownswitch\Services\Dial\DialSnapshotCache::clearAndRebuild(App::db(), 'manual');
            return ['ok' => !empty($built['ok']), 'detail' => (string) ($built['detail'] ?? 'Dial cache rebuild finished.')];
        } catch (\Throwable $e) {
            return ['ok' => false, 'detail' => 'Dial cache rebuild failed: ' . mb_substr($e->getMessage(), 0, 240)];
        }
    }

    /** Last successful CDR→Reports rollup, shown in the admin's profile timezone. */
    private function reportLastRollupDisplay(string $viewerTz): string
    {
        try {
            $at = (new CallSummaryRollupService(App::db()))->lastRollupAt();
            if ($at === '') {
                return '';
            }
            return Timezone::formatAny($at, $viewerTz);
        } catch (\Throwable) {
            return '';
        }
    }

    /** Next every-N-minute cron slot, shown in the admin's profile timezone. */
    private function reportNextRunDisplay(int $intervalMin, string $viewerTz): string
    {
        $intervalMin = max(1, $intervalMin);
        try {
            // cron.d */N is wall-clock in the server timezone; Ownswitch servers run cron in UTC.
            $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
            $mins = ((int) $now->format('H')) * 60 + (int) $now->format('i');
            $mod = $mins % $intervalMin;
            $add = $mod === 0 && (int) $now->format('s') === 0 ? 0 : ($intervalMin - $mod);
            if ($add === 0) {
                $add = $intervalMin;
            }
            $nextUtc = $now->setTime((int) $now->format('H'), (int) $now->format('i'), 0)
                ->modify('+' . $add . ' minutes');
            return Timezone::formatAny($nextUtc->format('Y-m-d H:i:s'), $viewerTz);
        } catch (\Throwable) {
            return '';
        }
    }

    public function savedReportInterval(): int
    {
        foreach ([$this->portalIntervalFile(), '/etc/ownswitch/report-rollup.conf'] as $conf) {
            if (!is_file($conf)) {
                continue;
            }
            $raw = @file_get_contents($conf);
            if (!is_string($raw)) {
                continue;
            }
            if (preg_match('/^INTERVAL_MIN=(\d+)/m', $raw, $m) || preg_match('/"interval_min"\s*:\s*(\d+)/', $raw, $m)) {
                $n = (int) $m[1];
                if (isset(self::REPORT_INTERVALS[$n])) {
                    return $n;
                }
            }
        }
        return 5;
    }

    private function persistReportInterval(int $minutes): void
    {
        $path = $this->portalIntervalFile();
        $dir = dirname($path);
        if (!is_dir($dir)) {
            @mkdir($dir, 0770, true);
        }
        @file_put_contents(
            $path,
            json_encode(['interval_min' => $minutes, 'updated_at_utc' => gmdate('c')], JSON_PRETTY_PRINT) . "\n",
            LOCK_EX
        );
    }

    private function portalIntervalFile(): string
    {
        return App::basePath('storage/scheduler/report_interval.json');
    }

    /** @return list<array<string,string>> */
    private function fallbackJobs(int $reportMin, string $viewerTz = 'UTC'): array
    {
        $viewerTz = Timezone::normalize($viewerTz);
        return [
            [
                'id' => 'backup',
                'name' => 'Daily backup',
                'schedule' => 'Install helper to read timer',
                'timezone' => $viewerTz,
                'time_hm' => '12:00',
                'active' => 'unknown',
                'enabled' => '',
                'next' => '',
                'last' => '',
                'editable' => '1',
                'runnable' => '1',
            ],
            [
                'id' => 'report_rollup',
                'name' => 'CDR → Reports rollup',
                'schedule' => self::REPORT_INTERVALS[$reportMin] ?? 'Every 5 minutes',
                'timezone' => $viewerTz,
                'time_hm' => '',
                'interval_min' => (string) $reportMin,
                'active' => 'unknown',
                'enabled' => '',
                'next' => $this->reportNextRunDisplay($reportMin, $viewerTz),
                'last' => $this->reportLastRollupDisplay($viewerTz),
                'editable' => '1',
                'runnable' => '1',
            ],
            $this->dbRetentionJob($viewerTz),
            $this->dialCacheJob($viewerTz),
        ];
    }

    /** @return array{ok:bool,detail:string,helper:bool,fields:array<string,string>} */
    private function missingHelper(string $label): array
    {
        return [
            'ok' => false,
            'detail' => $label . ' helper is not installed. As root run: sudo bash /opt/ownswitch-src/deploy/install-system-tools-helper.sh (or Settings → Update).',
            'helper' => false,
            'fields' => [],
        ];
    }

    /** @param array<string,string> $f */
    private function humanBackupSchedule(array $f): string
    {
        $cal = trim((string) ($f['backup_on_calendar'] ?? ''));
        $tz = trim((string) ($f['backup_timezone'] ?? 'Asia/Karachi'));
        if ($tz === '' || $tz === 'UTC') {
            if (preg_match('#([A-Za-z]+/[A-Za-z_]+)#', $cal, $mTz)) {
                $tz = $mTz[1];
            } else {
                $tz = 'Asia/Karachi';
            }
        }
        $hm = $this->extractHm($cal);
        if ($hm === '') {
            return $cal !== '' ? $cal : 'Not configured';
        }
        [$h, $m] = array_map('intval', explode(':', $hm));
        $ampm = $h >= 12 ? 'PM' : 'AM';
        $h12 = $h % 12;
        if ($h12 === 0) {
            $h12 = 12;
        }
        $label = sprintf('%d:%02d %s', $h12, $m, $ampm);
        if (stripos($tz, 'Karachi') !== false) {
            return $label . ' Pakistan (' . $tz . ')';
        }
        if (stripos($tz, 'Los_Angeles') !== false || stripos($tz, 'Pacific') !== false) {
            return $label . ' PST/PDT (' . $tz . ')';
        }
        return $label . ' ' . $tz;
    }

    private function extractHm(string $calendar): string
    {
        if (preg_match('/\b(\d{1,2}):(\d{2})(?::\d{2})?\b/', $calendar, $m)) {
            return sprintf('%02d:%02d', (int) $m[1], (int) $m[2]);
        }
        return '';
    }

    private function formatSystemdTime(string $raw): string
    {
        $raw = trim($raw);
        if ($raw === '' || $raw === 'n/a' || $raw === '0') {
            return '';
        }
        if (preg_match('/^\d+$/', $raw)) {
            $ts = (int) substr($raw, 0, 10);
            return $ts > 0 ? gmdate('Y-m-d H:i:s', $ts) . ' UTC' : $raw;
        }
        return $raw;
    }

    public static function formatBytes(int $n): string
    {
        if ($n < 1024) {
            return $n . ' B';
        }
        if ($n < 1048576) {
            return number_format($n / 1024, 1) . ' KB';
        }
        if ($n < 1073741824) {
            return number_format($n / 1048576, 1) . ' MB';
        }
        return number_format($n / 1073741824, 2) . ' GB';
    }
}
