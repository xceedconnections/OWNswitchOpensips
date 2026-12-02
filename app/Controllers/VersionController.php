<?php

declare(strict_types=1);

namespace Ownswitch\Controllers;

use Ownswitch\Http\Request;
use Ownswitch\Http\Response;
use Ownswitch\Services\System\VersionService;

final class VersionController extends BaseController
{
    public function index(Request $r, array $p = []): Response
    {
        // Access gated by Admin Access → Update (menu.settings.version) via FeatureVisibilityMiddleware.
        $svc = new VersionService();
        return $this->view('settings/version', [
            'title' => 'Update',
            'status' => $svc->status(),
            'justUpdated' => (string) $r->query('updated', '') === '1',
        ]);
    }

    public function update(Request $r, array $p = []): Response
    {
        try {
            @set_time_limit(300);
            @ini_set('max_execution_time', '300');
            ignore_user_abort(true);
            $svc = new VersionService();
            $res = $svc->updateNow();
            try {
                $this->audit($r, 'system_update', 'system', null, null, ['ok' => $res['ok']]);
            } catch (\Throwable) {
            }
            $msg = $res['ok']
                ? (string) ($res['detail'] !== '' ? $res['detail'] : 'Update started. Wait 1–2 minutes, then click Check again.')
                : ('Update failed: ' . mb_substr($res['detail'], 0, 300));
            $path = $res['ok'] ? '/settings/version?updated=1' : '/settings/version';
            return $this->redirect($r, $path, $msg, $res['ok'] ? 'success' : 'danger');
        } catch (\Throwable $e) {
            error_log('[ownswitch] version update: ' . $e->getMessage());
            return $this->redirect($r, '/settings/version', 'Update failed: ' . mb_substr($e->getMessage(), 0, 300), 'danger');
        }
    }
}
