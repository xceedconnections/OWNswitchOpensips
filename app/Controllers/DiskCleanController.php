<?php

declare(strict_types=1);

namespace Ownswitch\Controllers;

use Ownswitch\Http\Request;
use Ownswitch\Http\Response;
use Ownswitch\Services\System\DiskCleanService;

final class DiskCleanController extends BaseController
{
    public function index(Request $r, array $p = []): Response
    {
        $svc = new DiskCleanService();
        return $this->view('settings/disk-clean', [
            'title' => 'Disk Clean',
            'status' => $svc->status(),
            'justCleaned' => (string) $r->query('cleaned', '') === '1',
            'freed' => (string) $r->query('freed', ''),
        ]);
    }

    public function clean(Request $r, array $p = []): Response
    {
        try {
            $svc = new DiskCleanService();
            $res = $svc->clean();
            try {
                $this->audit($r, 'disk_clean', 'system', null, null, [
                    'ok' => $res['ok'],
                    'freed_h' => $res['freed_h'] ?? '',
                ]);
            } catch (\Throwable) {
            }
            if ($res['ok']) {
                $freed = rawurlencode((string) ($res['freed_h'] ?? ''));
                return $this->redirect(
                    $r,
                    '/settings/disk-clean?cleaned=1&freed=' . $freed,
                    $res['detail'],
                    'success'
                );
            }
            return $this->redirect($r, '/settings/disk-clean', $res['detail'], 'danger');
        } catch (\Throwable $e) {
            error_log('[ownswitch] disk clean: ' . $e->getMessage());
            return $this->redirect(
                $r,
                '/settings/disk-clean',
                'Disk clean failed: ' . mb_substr($e->getMessage(), 0, 300),
                'danger'
            );
        }
    }
}
