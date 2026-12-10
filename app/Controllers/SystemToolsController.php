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
        $hm = trim((string) $r->input('backup_time', ''));
        $tz = trim((string) $r->input('backup_timezone', 'Asia/Karachi'));
        $res = (new SystemToolsService())->setBackupSchedule($hm, $tz);
        try {
            $this->audit($r, 'system_tools_cron_save', 'system', null, null, [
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
}
