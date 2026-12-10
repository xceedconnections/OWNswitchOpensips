<?php

declare(strict_types=1);

namespace Ownswitch\Services\System;

/**
 * Settings → System Tools (Disk Clean + Cron schedule + binlog info).
 */
final class SystemToolsService
{
    private const BIN = '/usr/local/sbin/ownswitch-system-tools';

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

    /** @return array{ok:bool,detail:string,helper:bool,jobs:list<array<string,string>>,binlog:array<string,string>,fields:array<string,string>} */
    public function cronStatus(): array
    {
        if (!is_file(self::BIN)) {
            $miss = $this->missingHelper('Cron');
            return $miss + ['jobs' => [], 'binlog' => []];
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
                $tz = 'Asia/Karachi';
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
            'next' => $this->formatSystemdTime((string) ($f['backup_next'] ?? '')),
            'last' => $this->formatSystemdTime((string) ($f['backup_last'] ?? '')),
            'editable' => '1',
        ];
        $jobs[] = [
            'id' => 'report_rollup',
            'name' => 'CDR → Reports rollup',
            'schedule' => 'Every 5 minutes',
            'timezone' => 'system',
            'time_hm' => '',
            'active' => is_file('/etc/cron.d/ownswitch-report-rollup') ? 'active' : ((string) ($f['scheduler_active'] ?? '') === 'active' ? 'active' : 'unknown'),
            'enabled' => '',
            'next' => '',
            'last' => '',
            'editable' => '0',
        ];
        $jobs[] = [
            'id' => 'scheduler',
            'name' => 'Portal scheduler',
            'schedule' => 'Every minute (runs report rollup when due)',
            'timezone' => 'UTC',
            'time_hm' => '',
            'active' => (string) ($f['scheduler_active'] ?? ''),
            'enabled' => '',
            'next' => $this->formatSystemdTime((string) ($f['scheduler_next'] ?? '')),
            'last' => '',
            'editable' => '0',
        ];
        $jobs[] = [
            'id' => 'autotune',
            'name' => 'Autotune',
            'schedule' => 'Timer-based',
            'timezone' => 'UTC',
            'time_hm' => '',
            'active' => (string) ($f['autotune_active'] ?? ''),
            'enabled' => '',
            'next' => '',
            'last' => '',
            'editable' => '0',
        ];
        $cronFiles = trim((string) ($f['cron_d_files'] ?? ''));
        if ($cronFiles !== '') {
            foreach (explode(',', $cronFiles) as $cf) {
                $cf = trim($cf);
                if ($cf === '') {
                    continue;
                }
                $jobs[] = [
                    'id' => 'cron_' . $cf,
                    'name' => 'cron.d/' . $cf,
                    'schedule' => 'See /etc/cron.d/' . $cf,
                    'timezone' => 'system',
                    'time_hm' => '',
                    'active' => 'file',
                    'enabled' => '',
                    'next' => '',
                    'last' => '',
                    'editable' => '0',
                ];
            }
        }

        $bf = $bin['fields'];
        $binlog = [
            'expire_seconds' => (string) ($bf['binlog_expire_seconds'] ?? ''),
            'expire_days' => (string) ($bf['binlog_expire_days'] ?? ''),
            'max_size' => (string) ($bf['binlog_max_size'] ?? ''),
            'file_count' => (string) ($bf['binlog_file_count'] ?? '0'),
        ];

        return [
            'ok' => $cron['ok'],
            'detail' => $cron['detail'],
            'helper' => true,
            'jobs' => $jobs,
            'binlog' => $binlog,
            'fields' => $f,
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
        // e.g. *-*-* 12:00:00  or  Mon *-*-* 02:30:00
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
        // Already human from systemctl show sometimes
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
