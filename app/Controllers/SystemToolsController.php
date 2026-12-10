<?php

declare(strict_types=1);

namespace Ownswitch\Controllers;

use Ownswitch\Http\Request;
use Ownswitch\Http\Response;
use Ownswitch\Services\Access\FeatureVisibilityService;
use Ownswitch\Services\Desktop\DesktopApiGate;
use Ownswitch\Services\System\DiskCleanService;
use Ownswitch\Services\System\RestartService;
use Ownswitch\Services\System\SystemToolsService;

final class SystemToolsController extends BaseController
{
    private const TABS = ['disk', 'restart', 'api', 'cron', 'firewall', 'wipe'];

    public function index(Request $r, array $p = []): Response
    {
        $features = new FeatureVisibilityService($this->db());
        $user = $this->user($r);
        $allowedTabs = $features->allowedSystemToolsTabs($user);
        if ($allowedTabs === []) {
            return $this->forbidden('403 Forbidden — System Tools is disabled for your account.');
        }

        $tab = strtolower(trim((string) $r->query('tab', '')));
        if ($tab === '' || !in_array($tab, self::TABS, true) || !in_array($tab, $allowedTabs, true)) {
            $fallback = $allowedTabs[0];
            if ($tab !== '' && $tab !== $fallback) {
                return $this->redirect(
                    $r,
                    '/settings/system-tools?tab=' . rawurlencode($fallback),
                    'That System Tools tab is not available for your account.',
                    'warning'
                );
            }
            $tab = $fallback;
        }

        $tools = new SystemToolsService();
        $diskSvc = new DiskCleanService();
        $viewerTz = $this->userTimezone($r);
        $cron = $tools->cronStatus($viewerTz);
        $restart = (new RestartService())->status();
        $apiEnabled = (new DesktopApiGate($this->db()))->isEnabled();
        $wipeStatus = [];
        if ($tab === 'wipe') {
            try {
                $wipeStatus = (new \Ownswitch\Services\Reports\CallSummaryRollupService($this->db()))->wipeStatus();
            } catch (\Throwable) {
                $wipeStatus = [];
            }
        }
        $firewall = [];
        if ($tab === 'firewall') {
            $firewall = (new FirewallController())->tabData($r);
        }

        return $this->view('settings/system_tools', [
            'title' => 'System Tools',
            'tab' => $tab,
            'allowedTabs' => $allowedTabs,
            'helper' => $tools->helperInstalled(),
            'diskStatus' => $diskSvc->status(),
            'diskJustCleaned' => (string) $r->query('cleaned', '') === '1',
            'diskFreed' => (string) $r->query('freed', ''),
            'cron' => $cron,
            'reportIntervals' => SystemToolsService::REPORT_INTERVALS,
            'reportIntervalMin' => (int) ($cron['report_interval_min'] ?? 5),
            'viewerTimezone' => $viewerTz,
            'restartStatus' => $restart,
            'apiEnabled' => $apiEnabled,
            'wipeStatus' => $wipeStatus,
            'wipeJustDone' => (string) $r->query('wiped', '') === '1',
            'firewall' => $firewall,
        ]);
    }

    public function wipeReports(Request $r, array $p = []): Response
    {
        $confirm = trim((string) $r->input('confirm', ''));
        if (strtoupper($confirm) !== 'WIPE') {
            return $this->redirect(
                $r,
                '/settings/system-tools?tab=wipe',
                'Type WIPE in the confirmation box to clear report summaries.',
                'danger'
            );
        }
        try {
            @set_time_limit(0);
            $res = (new \Ownswitch\Services\Reports\CallSummaryRollupService($this->db()))->wipeAllReports();
            try {
                $this->audit($r, 'system_tools_wipe_reports', 'cdr_summary', null, null, $res['cleared'] ?? []);
            } catch (\Throwable) {
            }
            return $this->redirect(
                $r,
                '/settings/system-tools?tab=wipe&wiped=1',
                $res['detail'],
                'success'
            );
        } catch (\Throwable $e) {
            error_log('[ownswitch] wipe reports: ' . $e->getMessage());
            return $this->redirect(
                $r,
                '/settings/system-tools?tab=wipe',
                'Wipe failed: ' . mb_substr($e->getMessage(), 0, 300),
                'danger'
            );
        }
    }

    public function diskClean(Request $r, array $p = []): Response
    {
        try {
            $res = (new DiskCleanService())->clean();
            try {
                $this->audit($r, 'system_tools_disk_clean', 'system', null, null, [
                    'ok' => $res['ok'],
                    'freed_h' => $res['freed_h'] ?? '',
                ]);
            } catch (\Throwable) {
            }
            if ($res['ok']) {
                $freed = rawurlencode((string) ($res['freed_h'] ?? ''));
                return $this->redirect(
                    $r,
                    '/settings/system-tools?tab=disk&cleaned=1&freed=' . $freed,
                    $res['detail'],
                    'success'
                );
            }
            return $this->redirect($r, '/settings/system-tools?tab=disk', $res['detail'], 'danger');
        } catch (\Throwable $e) {
            error_log('[ownswitch] system tools disk clean: ' . $e->getMessage());
            return $this->redirect(
                $r,
                '/settings/system-tools?tab=disk',
                'Disk clean failed: ' . mb_substr($e->getMessage(), 0, 300),
                'danger'
            );
        }
    }

    public function saveCron(Request $r, array $p = []): Response
    {
        $job = strtolower(trim((string) $r->input('job', 'backup')));
        $tools = new SystemToolsService();
        if ($job === 'report' || $job === 'report_rollup') {
            $mins = (int) $r->input('report_interval_min', 5);
            $res = $tools->setReportSchedule($mins);
            try {
                $this->audit($r, 'system_tools_cron_save', 'system', null, null, [
                    'job' => 'report',
                    'ok' => $res['ok'],
                    'interval_min' => $mins,
                ]);
            } catch (\Throwable) {
            }
            return $this->redirect(
                $r,
                '/settings/system-tools?tab=cron',
                $res['detail'],
                $res['ok'] ? 'success' : 'danger'
            );
        }

        $hm = trim((string) $r->input('backup_time', ''));
        // Prefer posted TZ; otherwise the admin's profile timezone (Karachi / London / US…).
        $tz = trim((string) $r->input('backup_timezone', ''));
        if ($tz === '') {
            $tz = $this->userTimezone($r);
        }
        $res = $tools->setBackupSchedule($hm, $tz);
        try {
            $this->audit($r, 'system_tools_cron_save', 'system', null, null, [
                'job' => 'backup',
                'ok' => $res['ok'],
                'time' => $hm,
                'timezone' => $tz,
            ]);
        } catch (\Throwable) {
        }
        return $this->redirect(
            $r,
            '/settings/system-tools?tab=cron',
            $res['detail'],
            $res['ok'] ? 'success' : 'danger'
        );
    }

    public function runCron(Request $r, array $p = []): Response
    {
        $job = strtolower(trim((string) $r->input('job', '')));
        $tools = new SystemToolsService();
        if ($job === 'backup') {
            $res = $tools->runBackupNow();
            try {
                $this->audit($r, 'system_tools_cron_run', 'system', null, null, [
                    'job' => 'backup',
                    'ok' => $res['ok'],
                ]);
            } catch (\Throwable) {
            }
            return $this->redirect(
                $r,
                '/settings/system-tools?tab=cron',
                $res['detail'],
                $res['ok'] ? 'success' : 'danger'
            );
        }
        if ($job === 'report' || $job === 'report_rollup') {
            $res = $tools->runReportNow();
            try {
                $this->audit($r, 'system_tools_cron_run', 'system', null, null, [
                    'job' => 'report',
                    'ok' => $res['ok'],
                ]);
            } catch (\Throwable) {
            }
            return $this->redirect(
                $r,
                '/settings/system-tools?tab=cron',
                $res['detail'],
                $res['ok'] ? 'success' : 'danger'
            );
        }
        return $this->redirect($r, '/settings/system-tools?tab=cron', 'Unknown cron job.', 'danger');
    }
}
