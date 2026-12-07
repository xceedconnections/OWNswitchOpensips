<?php

declare(strict_types=1);

namespace Ownswitch\Controllers;

use Ownswitch\Http\Request;
use Ownswitch\Http\Response;
use Ownswitch\Services\Desktop\DesktopApiGate;

final class DesktopApiSettingsController extends BaseController
{
    public function index(Request $r, array $p = []): Response
    {
        $gate = new DesktopApiGate($this->db());
        return $this->view('settings/api', [
            'title' => 'API',
            'enabled' => $gate->isEnabled(),
        ]);
    }

    public function enable(Request $r, array $p = []): Response
    {
        $uid = (int) ($this->user($r)['id'] ?? 0) ?: null;
        (new DesktopApiGate($this->db()))->enable($uid);
        $this->audit($r, 'desktop_api_enable', 'system', null, null, ['enabled' => true]);
        return $this->redirect($r, '/settings/api', 'Desktop Softphone API enabled. Softphones can sign in again.', 'success');
    }

    public function disable(Request $r, array $p = []): Response
    {
        $uid = (int) ($this->user($r)['id'] ?? 0) ?: null;
        (new DesktopApiGate($this->db()))->disable($uid);
        $this->audit($r, 'desktop_api_disable', 'system', null, null, ['enabled' => false]);
        return $this->redirect($r, '/settings/api', 'Desktop Softphone API disabled. Softphones cannot connect; existing sessions were revoked.', 'success');
    }
}
