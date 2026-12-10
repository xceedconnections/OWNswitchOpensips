<?php

declare(strict_types=1);

namespace Ownswitch\Controllers;

use Ownswitch\Http\Request;
use Ownswitch\Http\Response;
use Ownswitch\Services\Desktop\DesktopApiGate;
use Ownswitch\Services\System\DiskCleanService;
use Ownswitch\Services\System\RestartService;
use Ownswitch\Services\System\SystemToolsService;

final class SystemToolsController extends BaseController
{
    private const TABS = ['disk', 'restart', 'api', 'cron'];

    public function index(Request $r, array $p = []): Response
    {
        $tab = strtolower(trim((string) $r->query('tab', 'disk')));
        if (!in_array($tab, self::TABS, true)) {
            $tab = 'disk';
        }
        $tools = new SystemToolsService();
        $diskSvc = new DiskCleanService();
        $cron = $tools->cronStatus();
        $restart = (new RestartService())->status();
        $apiEnabled = (new DesktopApiGate($this->db()))->isEnabled();

        return $this->view('settings/system_tools', [
            'title' => 'System Tools',
            'tab' => $tab,
            'helper' => $tools->helperInstalled(),
            'diskStatus' => $diskSvc->status(),
            'diskJustCleaned' => (string) $r->query('cleaned', '') === '1',
            'diskFreed' => (string) $r->query('freed', ''),
            'cron' => $cron,
            'reportIntervals' => SystemToolsService::REPORT_INTERVALS,
            'reportIntervalMin' => (int) ($cron['report_interval_min'] ?? 5),
            'restartStatus' => $restart,
            'apiEnabled' => $apiEnabled,
        ]);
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
        $tz = trim((string) $r->input('backup_timezone', 'Asia/Karachi'));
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
