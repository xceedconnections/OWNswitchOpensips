<?php

declare(strict_types=1);

namespace Ownswitch\Controllers;

use Ownswitch\Http\Request;
use Ownswitch\Http\Response;
use Ownswitch\Integrations\OpenSIPS\OpensipsProvisioner;
use Ownswitch\Repositories\CustomerRepository;
use Ownswitch\Services\Dial\CallLimitService;
use Ownswitch\Services\Dial\LabDialogService;
use Ownswitch\Services\Sip\AdminSipService;
use Ownswitch\Services\Sip\SpyOfferStore;
use Ownswitch\Services\System\SslService;
use Ownswitch\Services\System\WebrtcService;
use Ownswitch\Support\CallerIp;
use Ownswitch\Support\Crypto;

/** Live calls from OpenSIPS dialogs — stats, user filter, VICIdial-style colors. */
final class CallsOnlineController extends BaseController
{
    public function index(Request $r, array $p = []): Response
    {
        $filterUser = trim((string) $r->query('user', ''));
        $filterTrunk = trim((string) $r->query('trunk', ''));
        $filterTrunkId = ctype_digit($filterTrunk) ? (int) $filterTrunk : 0;
        [$calls, $error] = $this->loadCalls(
            $r,
            $filterUser !== '' ? $filterUser : null,
            $filterTrunkId > 0 ? $filterTrunkId : null
        );
        $stats = [
            'total' => count($calls),
            'trying' => 0,
            'ringing' => 0,
            'connected' => 0,
            'other' => 0,
            'cps' => 0,
        ];
        foreach ($calls as $c) {
            $bucket = (string) ($c['bucket'] ?? 'other');
            if (isset($stats[$bucket])) {
                $stats[$bucket]++;
            } else {
                $stats['other']++;
            }
        }
        // CPS is a Redis/file peek only (no dlg_list) — free vs re-polling dial-stats.
        try {
            $limits = new CallLimitService($this->db());
            if (str_starts_with($filterUser, 'sip:')) {
                $stats['cps'] = $limits->peekCpsLive('sip:' . strtolower(substr($filterUser, 4)));
            } else {
                $stats['cps'] = $limits->peekCpsLive('global');
            }
        } catch (\Throwable) {
            $stats['cps'] = 0;
        }
        $users = [];
        $trunks = [];
        if ($this->scope($r)->isGlobal() || $this->scope($r)->isStaff()) {
            foreach ((new CustomerRepository($this->db()))->all($this->scope($r), [], 500, 'name') as $c) {
                $users[(string) $c['id']] = (string) $c['name'];
            }
            // Also offer SIP usernames
            try {
                (new AdminSipService($this->db()))->ensureSchema();
                foreach ($this->db()->query(
                    "SELECT username FROM sip_accounts
                     WHERE status = 'active' AND COALESCE(is_admin_sip, 0) = 0
                     ORDER BY username LIMIT 500"
                )->fetchAll(\PDO::FETCH_COLUMN) ?: [] as $u) {
                    $users['sip:' . $u] = 'SIP ' . $u;
                }
            } catch (\Throwable) {
            }
            $trunks = $this->trunkOptions();
        } else {
            // Customers/resellers: still allow trunk filter on their visible calls
            $trunks = $this->trunkOptions();
        }
        $role = (string) ($this->user($r)['role'] ?? '');
        $isAdmin = in_array($role, ['super_admin', 'admin'], true);
        $refresh = (int) $r->query('refresh', 10);
        $allowedRefresh = $isAdmin ? [4, 10, 15, 30] : [10, 15, 30];
        if (!in_array($refresh, $allowedRefresh, true)) {
            $refresh = 10;
        }
        $canMonitor = $isAdmin;
        $monitorExt = '';
        $adminSipAccounts = [];
        if ($canMonitor) {
            $monitorExt = trim((string) ($_SESSION['monitor_extension'] ?? ''));
            if ($monitorExt === '') {
                $monitorExt = trim((string) $r->query('monitor_ext', ''));
            }
            try {
                $adminSipAccounts = (new AdminSipService($this->db()))->list();
            } catch (\Throwable) {
                $adminSipAccounts = [];
            }
        }
        return $this->view('calls/online', [
            'title' => 'Calls Online',
            'calls' => $calls,
            'error' => $error,
            'count' => count($calls),
            'stats' => $stats,
            'users' => $users,
            'trunks' => $trunks,
            'filterUser' => $filterUser,
            'filterTrunk' => $filterTrunkId > 0 ? (string) $filterTrunkId : '',
            'canHangup' => true,
            'canMonitor' => $canMonitor,
            'monitorExt' => $monitorExt,
            'adminSipAccounts' => $adminSipAccounts,
            'refresh' => $refresh,
        ]);
    }

    /** Persist preferred Admin SIP for spy listening. */
    public function saveMonitorExt(Request $r, array $p = []): Response
    {
        $role = (string) ($this->user($r)['role'] ?? '');
        if (!in_array($role, ['super_admin', 'admin'], true)) {
            return $this->forbidden();
        }
        $ext = trim((string) $r->input('monitor_ext', ''));
        if ($ext !== '' && !preg_match('/^[0-9A-Za-z_@.\-\/]+$/', $ext)) {
            return $this->redirect($r, '/calls-online', 'Invalid Admin SIP.', 'danger');
        }
        if ($ext !== '') {
            $svc = new AdminSipService($this->db());
            $row = $svc->findByUsername($ext);
            if ($row === null || (string) ($row['status'] ?? '') !== 'active') {
                return $this->redirect(
                    $r,
                    '/calls-online',
                    'Create an Admin SIP under System Tools → Admin SIP first.',
                    'danger'
                );
            }
            $_SESSION['monitor_sip_id'] = (int) $row['id'];
        } else {
            unset($_SESSION['monitor_sip_id']);
        }
        $_SESSION['monitor_extension'] = $ext;
        $msg = 'Spy SIP cleared.';
        if ($ext !== '') {
            $ptype = AdminSipService::normalizePhoneType((string) ($row['admin_phone_type'] ?? 'webphone'));
            $msg = $ptype === 'udp'
                ? "Spy SIP {$ext} saved (UDP). Keep X-Lite Registered, then click Spy on a live call row."
                : "Spy SIP {$ext} saved (webphone). Open webphone → Connect, then click Spy on a live call row.";
        }
        return $this->redirect($r, '/calls-online', $msg);
    }

    /** Minimizable spy webphone popup (registers Admin SIP, auto-answers listen INVITEs). */
    public function spyPhone(Request $r, array $p = []): Response
    {
        $role = (string) ($this->user($r)['role'] ?? '');
        if (!in_array($role, ['super_admin', 'admin'], true)) {
            return $this->forbidden();
        }
        $svc = new AdminSipService($this->db());
        $svc->ensureSchema();
        $ext = trim((string) $r->query('ext', ''));
        if ($ext === '') {
            $ext = trim((string) ($_SESSION['monitor_extension'] ?? ''));
        }
        if ($ext !== '' && preg_match('/^[0-9A-Za-z_@.\-\/]+$/', $ext)) {
            $row = $svc->findByUsername($ext);
            if ($row !== null) {
                $_SESSION['monitor_extension'] = (string) $row['username'];
                $_SESSION['monitor_sip_id'] = (int) $row['id'];
                $ext = (string) $row['username'];
            }
        }
        $accounts = $svc->list();
        $webrtc = ['enabled' => false, 'listening' => false];
        try {
            $webrtc = (new WebrtcService())->status();
        } catch (\Throwable) {
        }
        return $this->view('calls/spy_phone', [
            'title' => 'Spy phone',
            'monitorExt' => $ext,
            'accounts' => $accounts,
            'webrtc' => $webrtc,
            'sipDomain' => $this->sipDomain($r),
            '_layout' => 'blank',
            'pageScripts' => ['js/jssip.min.js', 'js/spy-phone.js'],
        ]);
    }

    /** Credentials for the spy webphone (Admin SIP only). */
    public function spyCredentials(Request $r, array $p = []): Response
    {
        $role = (string) ($this->user($r)['role'] ?? '');
        if (!in_array($role, ['super_admin', 'admin'], true)) {
            return Response::json(['ok' => false, 'error' => 'Forbidden'], 403);
        }
        $id = (int) $r->input('sip_account_id', 0);
        $svc = new AdminSipService($this->db());
        $row = $id > 0 ? $svc->find($id) : null;
        if ($row === null) {
            $ext = trim((string) $r->input('monitor_ext', ''));
            if ($ext === '') {
                $ext = trim((string) ($_SESSION['monitor_extension'] ?? ''));
            }
            if ($ext !== '') {
                $row = $svc->findByUsername($ext);
            }
        }
        if ($row === null || (string) ($row['status'] ?? '') !== 'active') {
            return Response::json([
                'ok' => false,
                'error' => 'Select an Admin SIP under System Tools → Admin SIP, then save it on Calls Online.',
            ], 422);
        }
        try {
            $password = Crypto::decrypt((string) ($row['password_enc'] ?? ''));
        } catch (\Throwable) {
            $password = '';
        }
        if ($password === '') {
            return Response::json([
                'ok' => false,
                'error' => 'This Admin SIP has no saved password. Reset it under System Tools → Admin SIP.',
            ], 422);
        }
        $domain = $this->sipDomain($r);
        if ($domain === '') {
            return Response::json([
                'ok' => false,
                'error' => 'No SSL domain is set. Install a certificate under Settings → SSL.',
            ], 422);
        }
        $webrtc = (new WebrtcService())->status();
        $_SESSION['monitor_extension'] = (string) $row['username'];
        $_SESSION['monitor_sip_id'] = (int) $row['id'];
        return Response::json([
            'ok' => true,
            'username' => (string) $row['username'],
            'password' => $password,
            'domain' => $domain,
            'ws_url' => 'wss://' . $domain . '/sip-ws',
            'client_ip' => CallerIp::usable($r->ip()),
            'webrtc_enabled' => !empty($webrtc['enabled']) && !empty($webrtc['listening']),
        ])->withHeader('Cache-Control', 'no-store');
    }

    /** Admin Spy via RTPengine media subscribe + INVITE to Admin SIP (JSON or redirect). */
    public function monitor(Request $r, array $p = []): Response
    {
        $role = (string) ($this->user($r)['role'] ?? '');
        $wantJson = $r->wantsJson() || (string) $r->input('ajax', '') === '1';
        if (!in_array($role, ['super_admin', 'admin'], true)) {
            return $wantJson ? Response::json(['ok' => false, 'error' => 'Forbidden'], 403) : $this->forbidden();
        }
        $mode = 'spy';
        $callId = trim((string) $r->input('callid', ''));
        $dialogId = trim((string) $r->input('uuid', ''));
        if ($callId === '') {
            $callId = trim((string) $r->input('dialog_id', ''));
        }
        if (strlen($callId) > 256 || ($callId !== '' && !preg_match('/^[\x21-\x7E]+$/', $callId))) {
            return $wantJson
                ? Response::json(['ok' => false, 'error' => 'Invalid Call-ID.'], 422)
                : $this->redirect($r, '/calls-online', 'Invalid Call-ID.', 'danger');
        }
        $ext = trim((string) $r->input('monitor_ext', ''));
        if ($ext === '') {
            $ext = trim((string) ($_SESSION['monitor_extension'] ?? ''));
        }
        if ($ext === '' || !preg_match('/^[0-9A-Za-z_@.\-\/]+$/', $ext)) {
            return $wantJson
                ? Response::json(['ok' => false, 'error' => 'Save an Admin SIP on Calls Online first.'], 422)
                : $this->redirect($r, '/calls-online', 'Save an Admin SIP on Calls Online first.', 'danger');
        }
        $admin = (new AdminSipService($this->db()))->findByUsername($ext);
        if ($admin === null) {
            return $wantJson
                ? Response::json(['ok' => false, 'error' => 'Spy SIP must be an Admin SIP (System Tools → Admin SIP).'], 422)
                : $this->redirect($r, '/calls-online', 'Spy SIP must be an Admin SIP (System Tools → Admin SIP).', 'danger');
        }
        $_SESSION['monitor_extension'] = $ext;
        $_SESSION['monitor_sip_id'] = (int) $admin['id'];

        $prov = OpensipsProvisioner::fromConfig();
        if (!$prov->enabled()) {
            return $wantJson
                ? Response::json(['ok' => false, 'error' => 'OpenSIPS is not configured.'], 503)
                : $this->redirect($r, '/calls-online', 'OpenSIPS is not configured.', 'danger');
        }
        if ($callId === '' && $dialogId !== '') {
            [$calls] = $this->loadCalls($r, null);
            foreach ($calls as $c) {
                if ((string) ($c['dialog'] ?? '') === $dialogId || (string) ($c['callid'] ?? '') === $dialogId) {
                    $callId = (string) ($c['callid'] ?? '');
                    break;
                }
            }
        }
        if ($callId === '') {
            return $wantJson
                ? Response::json(['ok' => false, 'error' => 'Missing Call-ID for spy.'], 422)
                : $this->redirect($r, '/calls-online', 'Missing Call-ID for spy.', 'danger');
        }
        $preferredType = AdminSipService::normalizePhoneType((string) ($admin['admin_phone_type'] ?? 'webphone'));
        $res = $prov->monitorCall($callId, $ext, $mode, $preferredType);
        if ($wantJson) {
            $payload = [
                'ok' => !empty($res['ok']),
                'detail' => (string) ($res['detail'] ?? ''),
                'error' => empty($res['ok']) ? (string) ($res['detail'] ?? 'Spy failed') : null,
                'monitor_ext' => $ext,
                'phone_type' => (string) ($res['phone_type'] ?? $preferredType),
            ];
            if (!empty($res['webrtc'])) {
                $payload['webrtc'] = true;
                $payload['sdp'] = (string) ($res['sdp'] ?? '');
                $payload['call_id'] = (string) ($res['call_id'] ?? $callId);
                $payload['to_tag'] = (string) ($res['to_tag'] ?? '');
                // Offer is answered inline on Calls Online. Do not queue it for the
                // spy-phone popup — a second subscribe-answer races and kills audio.
            }
            return Response::json($payload, !empty($res['ok']) ? 200 : 422)->withHeader('Cache-Control', 'no-store');
        }
        if (!empty($res['ok']) && !empty($res['webrtc'])) {
            return $this->redirect(
                $r,
                '/calls-online/spy-phone?ext=' . rawurlencode($ext),
                'Spy offer ready — keep this spy phone open and click Spy again from Calls Online.',
                'warning'
            );
        }
        return $this->redirect(
            $r,
            '/calls-online',
            $res['ok'] ? $res['detail'] : ('Spy failed: ' . $res['detail']),
            $res['ok'] ? 'success' : 'danger'
        );
    }

    /** Browser answers the RTPengine subscribe SDP for WebRTC spy listening. */
    public function spyAnswer(Request $r, array $p = []): Response
    {
        $role = (string) ($this->user($r)['role'] ?? '');
        if (!in_array($role, ['super_admin', 'admin'], true)) {
            return Response::json(['ok' => false, 'error' => 'Forbidden'], 403);
        }
        $callId = trim((string) $r->input('call_id', ''));
        $toTag = trim((string) $r->input('to_tag', ''));
        $sdp = trim((string) $r->input('sdp', ''));
        if ($callId === '' || $toTag === '' || $sdp === '') {
            return Response::json(['ok' => false, 'error' => 'Missing spy answer fields'], 422);
        }
        if (strlen($callId) > 256 || strlen($toTag) > 256 || strlen($sdp) > 20000) {
            return Response::json(['ok' => false, 'error' => 'Spy answer too large'], 422);
        }
        $prov = OpensipsProvisioner::fromConfig();
        if (!$prov->enabled()) {
            return Response::json(['ok' => false, 'error' => 'OpenSIPS is not configured'], 503);
        }
        $res = $prov->monitorAnswer($callId, $toTag, $sdp);
        return Response::json([
            'ok' => !empty($res['ok']),
            'detail' => (string) ($res['detail'] ?? ''),
            'error' => empty($res['ok']) ? (string) ($res['detail'] ?? 'Spy answer failed') : null,
        ], !empty($res['ok']) ? 200 : 422)->withHeader('Cache-Control', 'no-store');
    }

    /** Spy webphone polls for a pending WebRTC subscribe offer. */
    public function spyPending(Request $r, array $p = []): Response
    {
        $role = (string) ($this->user($r)['role'] ?? '');
        if (!in_array($role, ['super_admin', 'admin'], true)) {
            return Response::json(['ok' => false, 'error' => 'Forbidden'], 403);
        }
        $ext = trim((string) $r->input('monitor_ext', ''));
        if ($ext === '') {
            $ext = trim((string) $r->query('monitor_ext', ''));
        }
        if ($ext === '') {
            $ext = trim((string) ($_SESSION['monitor_extension'] ?? ''));
        }
        $uid = (int) ($this->user($r)['id'] ?? 0);
        $offer = (new SpyOfferStore())->take($uid, $ext, true);
        if ($offer === null) {
            return Response::json(['ok' => true, 'pending' => false])->withHeader('Cache-Control', 'no-store');
        }
        return Response::json([
            'ok' => true,
            'pending' => true,
            'type' => 'os-spy-offer',
            'sdp' => (string) ($offer['sdp'] ?? ''),
            'call_id' => (string) ($offer['call_id'] ?? ''),
            'to_tag' => (string) ($offer['to_tag'] ?? ''),
            'monitor_ext' => (string) ($offer['monitor_ext'] ?? $ext),
            'ts' => (int) ($offer['ts'] ?? 0),
        ])->withHeader('Cache-Control', 'no-store');
    }

    private function sipDomain(Request $r): string
    {
        try {
            $ssl = (new SslService())->status();
            $domain = strtolower(trim((string) ($ssl['domain'] ?? '')));
            if ($domain !== '' && preg_match('/^[a-z0-9.-]+$/', $domain)) {
                return $domain;
            }
        } catch (\Throwable) {
        }
        $host = strtolower(trim((string) $r->header('host')));
        $host = preg_replace('/:\d+$/', '', $host) ?? '';
        if ($host !== '' && preg_match('/^[a-z0-9.-]+$/', $host)) {
            return $host;
        }
        return '';
    }

    public function hangup(Request $r, array $p = []): Response
    {
        $callId = trim((string) $r->input('callid', ''));
        $fromTag = trim((string) $r->input('from_tag', ''));
        $dialogId = trim((string) $r->input('dialog_id', ''));
        // Bound length / charset — never pass raw attacker blobs to MI.
        if (strlen($callId) > 256 || strlen($fromTag) > 128 || strlen($dialogId) > 64) {
            return $this->redirect($r, '/calls-online', 'Invalid call reference.', 'danger');
        }
        if ($callId !== '' && !preg_match('/^[\x21-\x7E]+$/', $callId)) {
            return $this->redirect($r, '/calls-online', 'Invalid Call-ID.', 'danger');
        }
        if ($dialogId !== '' && !preg_match('/^[A-Za-z0-9._:@-]+$/', $dialogId)) {
            return $this->redirect($r, '/calls-online', 'Invalid dialog id.', 'danger');
        }
        if ($callId === '' && $dialogId === '') {
            return $this->redirect($r, '/calls-online', 'Missing Call-ID.', 'danger');
        }
        [$calls] = $this->loadCalls($r, null);
        $allowed = false;
        foreach ($calls as $c) {
            if (($callId !== '' && strcasecmp((string) ($c['callid'] ?? ''), $callId) === 0)
                || ($dialogId !== '' && (string) ($c['dialog'] ?? '') === $dialogId)) {
                $allowed = true;
                // Prefer live internal ID from current list (required by dlg_end_dlg)
                if (trim((string) ($c['dialog'] ?? '')) !== '') {
                    $dialogId = trim((string) $c['dialog']);
                }
                if ($fromTag === '' && trim((string) ($c['from_tag'] ?? '')) !== '') {
                    $fromTag = trim((string) $c['from_tag']);
                }
                if ($callId === '' && trim((string) ($c['callid'] ?? '')) !== '') {
                    $callId = trim((string) $c['callid']);
                }
                break;
            }
        }
        // Staff/global may hang up even if the row raced off the list (refresh vs click)
        if (!$allowed && !$this->scope($r)->isGlobal() && !$this->scope($r)->isStaff()) {
            return $this->redirect($r, '/calls-online', 'You can only hang up your own calls.', 'danger');
        }
        // Dial Lab dummy calls (no OpenSIPS dialog)
        if (str_starts_with($callId, 'lab-') || str_starts_with($dialogId, 'lab:')) {
            $ok = (new LabDialogService($this->db()))->endByCallid($callId);
            return $this->redirect(
                $r,
                '/calls-online',
                $ok ? 'Lab call ended.' : 'Lab call not found.',
                $ok ? 'success' : 'warning'
            );
        }
        $prov = OpensipsProvisioner::fromConfig();
        if (!$prov->enabled()) {
            return $this->redirect($r, '/calls-online', 'OpenSIPS is not configured.', 'danger');
        }
        $res = $prov->endDialog(
            $callId,
            $fromTag !== '' ? $fromTag : null,
            $dialogId !== '' ? $dialogId : null
        );
        return $this->redirect(
            $r,
            '/calls-online',
            $res['ok'] ? $res['detail'] : ('Hangup failed: ' . $res['detail']),
            $res['ok'] ? 'success' : 'danger'
        );
    }

    /**
     * Hang up selected calls, all visible (filtered) calls, or every live call (staff).
     * POST scope=selected|filtered|all ; selected uses callids[] / dialog_ids[].
     */
    public function hangupBulk(Request $r, array $p = []): Response
    {
        $scope = strtolower(trim((string) $r->input('scope', 'selected')));
        if (!in_array($scope, ['selected', 'filtered', 'all'], true)) {
            $scope = 'selected';
        }
        $filterUser = trim((string) $r->input('user', $r->query('user', '')));
        $filterTrunk = trim((string) $r->input('trunk', $r->query('trunk', '')));
        $filterTrunkId = ctype_digit($filterTrunk) ? (int) $filterTrunk : 0;
        $role = (string) ($this->user($r)['role'] ?? '');
        $isAdmin = in_array($role, ['super_admin', 'admin'], true);
        $refresh = (int) $r->input('refresh', $r->query('refresh', 10));
        $allowedRefresh = $isAdmin ? [4, 10, 15, 30] : [10, 15, 30];
        if (!in_array($refresh, $allowedRefresh, true)) {
            $refresh = 10;
        }
        $redirectQs = http_build_query(array_filter([
            'user' => $filterUser !== '' ? $filterUser : null,
            'trunk' => $filterTrunkId > 0 ? (string) $filterTrunkId : null,
            'refresh' => (string) $refresh,
        ]));
        $redirectTo = '/calls-online' . ($redirectQs !== '' ? '?' . $redirectQs : '');

        $isStaff = $this->scope($r)->isGlobal() || $this->scope($r)->isStaff();
        if ($scope === 'all' && !$isStaff) {
            return $this->redirect($r, $redirectTo, 'Only staff can hang up all calls.', 'danger');
        }

        $loadFilter = $scope === 'all' ? null : ($filterUser !== '' ? $filterUser : null);
        $loadTrunk = $scope === 'all' ? null : ($filterTrunkId > 0 ? $filterTrunkId : null);
        [$calls] = $this->loadCalls($r, $loadFilter, $loadTrunk);

        if ($scope === 'selected') {
            $wantCallIds = [];
            $rawIds = $r->input('callids', []);
            if (!is_array($rawIds)) {
                $rawIds = $rawIds !== '' && $rawIds !== null ? [(string) $rawIds] : [];
            }
            foreach ($rawIds as $id) {
                $id = trim((string) $id);
                if ($id !== '' && strlen($id) <= 256 && preg_match('/^[\x21-\x7E]+$/', $id)) {
                    $wantCallIds[strtolower($id)] = $id;
                }
            }
            $wantDialogs = [];
            $rawDlg = $r->input('dialog_ids', []);
            if (!is_array($rawDlg)) {
                $rawDlg = $rawDlg !== '' && $rawDlg !== null ? [(string) $rawDlg] : [];
            }
            foreach ($rawDlg as $id) {
                $id = trim((string) $id);
                if ($id !== '' && preg_match('/^[A-Za-z0-9._:@-]+$/', $id)) {
                    $wantDialogs[$id] = true;
                }
            }
            if ($wantCallIds === [] && $wantDialogs === []) {
                return $this->redirect($r, $redirectTo, 'Select at least one call to hang up.', 'warning');
            }
            $calls = array_values(array_filter($calls, static function (array $c) use ($wantCallIds, $wantDialogs): bool {
                $cid = strtolower(trim((string) ($c['callid'] ?? '')));
                $did = trim((string) ($c['dialog'] ?? ''));
                return ($cid !== '' && isset($wantCallIds[$cid])) || ($did !== '' && isset($wantDialogs[$did]));
            }));
        }

        if ($calls === []) {
            return $this->redirect($r, $redirectTo, 'No matching live calls to hang up.', 'warning');
        }

        $prov = OpensipsProvisioner::fromConfig();
        $ok = 0;
        $fail = 0;
        $lab = new LabDialogService($this->db());
        foreach ($calls as $c) {
            $callId = trim((string) ($c['callid'] ?? ''));
            $dialogId = trim((string) ($c['dialog'] ?? ''));
            $fromTag = trim((string) ($c['from_tag'] ?? ''));
            if (str_starts_with($callId, 'lab-') || str_starts_with($dialogId, 'lab:')) {
                if ($lab->endByCallid($callId)) {
                    $ok++;
                } else {
                    $fail++;
                }
                continue;
            }
            if (!$prov->enabled()) {
                $fail++;
                continue;
            }
            $res = $prov->endDialog(
                $callId,
                $fromTag !== '' ? $fromTag : null,
                $dialogId !== '' ? $dialogId : null
            );
            if (!empty($res['ok'])) {
                $ok++;
            } else {
                $fail++;
            }
        }

        $who = $scope === 'all'
            ? 'all calls'
            : ($scope === 'filtered'
                ? (($filterUser !== '' || $filterTrunkId > 0) ? 'filtered calls' : 'all listed calls')
                : 'selected calls');
        $msg = "Hung up {$ok} {$who}.";
        if ($fail > 0) {
            $msg .= " {$fail} failed.";
        }
        return $this->redirect($r, $redirectTo, $msg, $fail > 0 && $ok === 0 ? 'danger' : ($fail > 0 ? 'warning' : 'success'));
    }

    /** @return array{0:list<array<string,mixed>>,1:?string} */
    private function loadCalls(Request $r, ?string $filterUser, ?int $filterTrunkId = null): array
    {
        $prov = OpensipsProvisioner::fromConfig();
        $error = null;
        $calls = [];
        $mine = $this->mySipUsernames($r);
        $filterTokens = $this->filterTokens($filterUser);
        if (!$prov->enabled()) {
            $hint = $prov->initError() !== '' ? $prov->initError() : 'OPENSIPS_DB_* missing in /etc/ownswitch/ownswitch.env';
            $error = 'OpenSIPS is not configured: ' . $hint . ' — lab calls still listed below if any.';
        } else {
            try {
                foreach ($prov->listDialogs() as $d) {
                    if (!is_array($d)) {
                        continue;
                    }
                    // Drop deleted/teardown dialogs immediately (OpenSIPS state 5 lingers in MI)
                    if (self::isDeadDialog($d)) {
                        continue;
                    }
                    $n = self::normalize($d);
                    // Belt-and-suspenders: never paint Ending / state-5 leftovers as Connected
                    if (self::isDeadNormalized($n, $d)) {
                        continue;
                    }
                    if ($n['callid'] === '') {
                        continue;
                    }
                    // Never show Ending / deleted rows on the live board
                    if (($n['bucket'] ?? '') === 'other' && strcasecmp((string) ($n['state'] ?? ''), 'Ending') === 0) {
                        continue;
                    }
                    // ViciDial: From/os_src often = CallerID digits — map signalling IP → SIP username
                    $sip = trim((string) ($n['sip_user'] ?? ''));
                    if ($sip === '' || preg_match('/^[+]?[0-9]{8,30}$/', $sip)) {
                        $ip = self::callerSignallingIp($d);
                        if ($ip !== null) {
                            $byIp = $prov->usernameBySourceIp($ip);
                            if ($byIp !== null && $byIp !== '') {
                                $n['sip_user'] = $byIp;
                            }
                        }
                    }
                    if ($mine !== null) {
                        if (!$this->matchesUsers($n, $mine)) {
                            continue;
                        }
                    }
                    if ($filterTokens !== null && !$this->matchesUsers($n, $filterTokens)) {
                        continue;
                    }
                    $calls[] = $n;
                }
            } catch (\Throwable $e) {
                $error = 'Failed to query live dialogs: ' . $e->getMessage();
            }
        }
        // Dial Lab dummy Connected rows (no trunk) — same board / duration UX
        try {
            foreach ((new LabDialogService($this->db()))->listNormalized() as $n) {
                if ($mine !== null && !$this->matchesUsers($n, $mine)) {
                    continue;
                }
                if ($filterTokens !== null && !$this->matchesUsers($n, $filterTokens)) {
                    continue;
                }
                // Lab rows have no carrier trunk — hide when a trunk filter is active
                if ($filterTrunkId !== null && $filterTrunkId > 0) {
                    continue;
                }
                $calls[] = $n;
            }
        } catch (\Throwable) {
        }
        $calls = $this->attachTrunkNames($calls);
        if ($filterTrunkId !== null && $filterTrunkId > 0) {
            $calls = array_values(array_filter(
                $calls,
                static fn (array $c): bool => (int) ($c['trunk_id'] ?? 0) === $filterTrunkId
            ));
        }
        usort($calls, static fn ($a, $b) => ($b['duration'] ?? 0) <=> ($a['duration'] ?? 0));
        return [$calls, $error];
    }

    /** @return array<string,string> id => label */
    private function trunkOptions(): array
    {
        try {
            $rows = $this->db()->query(
                "SELECT id, name, status FROM carrier_trunks ORDER BY name ASC, id ASC LIMIT 500"
            )->fetchAll(\PDO::FETCH_ASSOC) ?: [];
        } catch (\Throwable) {
            return [];
        }
        $out = [];
        foreach ($rows as $row) {
            $id = (int) ($row['id'] ?? 0);
            if ($id <= 0) {
                continue;
            }
            $name = trim((string) ($row['name'] ?? ''));
            if ($name === '') {
                $name = 'Trunk #' . $id;
            }
            $status = strtolower(trim((string) ($row['status'] ?? '')));
            if ($status !== '' && $status !== 'active') {
                $name .= ' (' . $status . ')';
            }
            $out[(string) $id] = $name;
        }
        return $out;
    }

    /**
     * Resolve carrier_trunks.name for dialog tid (dlg_val tid / ACC gw).
     *
     * @param list<array<string,mixed>> $calls
     * @return list<array<string,mixed>>
     */
    private function attachTrunkNames(array $calls): array
    {
        $ids = [];
        foreach ($calls as $c) {
            if (!empty($c['is_lab'])) {
                continue;
            }
            $tid = (int) ($c['trunk_id'] ?? 0);
            if ($tid > 0) {
                $ids[$tid] = true;
            }
        }
        $map = [];
        if ($ids !== []) {
            try {
                $ph = implode(',', array_fill(0, count($ids), '?'));
                $st = $this->db()->prepare(
                    "SELECT id, name FROM carrier_trunks WHERE id IN ({$ph})"
                );
                $st->execute(array_keys($ids));
                foreach ($st->fetchAll(\PDO::FETCH_ASSOC) ?: [] as $row) {
                    $map[(int) $row['id']] = trim((string) ($row['name'] ?? ''));
                }
            } catch (\Throwable) {
                $map = [];
            }
        }
        foreach ($calls as &$c) {
            if (!empty($c['is_lab'])) {
                $c['trunk_name'] = 'Dial Lab';
                continue;
            }
            $tid = (int) ($c['trunk_id'] ?? 0);
            $name = $tid > 0 ? ($map[$tid] ?? '') : '';
            if ($name === '' && $tid > 0) {
                $name = 'Trunk #' . $tid;
            }
            $c['trunk_name'] = $name;
        }
        unset($c);
        return $calls;
    }

    /** @return list<string>|null */
    private function filterTokens(?string $filterUser): ?array
    {
        if ($filterUser === null || $filterUser === '') {
            return null;
        }
        if (str_starts_with($filterUser, 'sip:')) {
            return [strtolower(substr($filterUser, 4))];
        }
        if (ctype_digit($filterUser)) {
            $st = $this->db()->prepare('SELECT username FROM sip_accounts WHERE customer_id = ?');
            $st->execute([(int) $filterUser]);
            $list = array_map(static fn ($u) => strtolower((string) $u), $st->fetchAll(\PDO::FETCH_COLUMN) ?: []);
            // Also match customer name tokens lightly via sip usernames only
            return $list !== [] ? $list : ['__none__'];
        }
        return [strtolower($filterUser)];
    }

    /** @return list<string>|null null = no filter (staff) */
    private function mySipUsernames(Request $r): ?array
    {
        $scope = $this->scope($r);
        if ($scope->isGlobal() || $scope->isStaff()) {
            return null;
        }
        if ($scope->customerId !== null) {
            $st = $this->db()->prepare('SELECT username FROM sip_accounts WHERE customer_id = ?');
            $st->execute([$scope->customerId]);
        } elseif ($scope->resellerId !== null) {
            $st = $this->db()->prepare(
                'SELECT s.username FROM sip_accounts s
                 INNER JOIN customers c ON c.id = s.customer_id
                 WHERE c.reseller_id = ?'
            );
            $st->execute([$scope->resellerId]);
        } else {
            return [];
        }
        return array_map(static fn ($u) => strtolower((string) $u), $st->fetchAll(\PDO::FETCH_COLUMN) ?: []);
    }

    /**
     * Exact SIP username ownership only — never substring-match URIs (prevents cross-tenant hangup).
     *
     * @param array<string,mixed> $n
     * @param list<string> $users
     */
    private function matchesUsers(array $n, array $users): bool
    {
        $sip = strtolower(trim((string) ($n['sip_user'] ?? '')));
        $fu = strtolower(trim((string) ($n['from_user'] ?? '')));
        $tu = strtolower(trim((string) ($n['to_user'] ?? '')));
        foreach ($users as $u) {
            $u = strtolower(trim((string) $u));
            if ($u === '' || $u === '__none__') {
                continue;
            }
            if ($sip === $u || $fu === $u || $tu === $u) {
                return true;
            }
        }
        return false;
    }

    /** @param array<string,mixed> $d */
    private static function normalize(array $d): array
    {
        $from = (string) ($d['from_uri'] ?? $d['caller'] ?? $d['From'] ?? $d['from'] ?? $d['caller_uri'] ?? $d['fromuri'] ?? '');
        $to = (string) ($d['to_uri'] ?? $d['callee'] ?? $d['To'] ?? $d['to'] ?? $d['callee_uri'] ?? $d['touri'] ?? '');
        $sipUser = self::dlgVal($d, 'os_src');
        $dstDial = self::dlgVal($d, 'os_dst');
        if ($to === '' && $dstDial !== '') {
            $to = $dstDial;
        }
        $stateRaw = $d['state'] ?? $d['State'] ?? $d['dialog_state'] ?? $d['dlg_state'] ?? $d['status'] ?? $d['dlgstate'] ?? '';
        $start = (int) ($d['start_time'] ?? $d['timestart'] ?? $d['start'] ?? $d['start_ts'] ?? $d['starttime'] ?? 0);
        if ($start <= 0 && isset($d['start_time']) && is_string($d['start_time']) && strtotime($d['start_time']) !== false) {
            $start = (int) strtotime($d['start_time']);
        }
        $age = $start > 1_000_000_000 ? max(0, time() - $start) : 0;
        // talk_seconds may be set by the dialog source. 0 while ringing is correct.
        if (array_key_exists('talk_seconds', $d)) {
            $dur = max(0, (int) $d['talk_seconds']);
        } else {
            $dur = (int) ($d['duration'] ?? $d['calltime'] ?? $d['Duration'] ?? $d['lifetime'] ?? 0);
            if ($dur <= 0 && $age > 0) {
                $dur = $age;
            }
        }
        [$bucket, $stateLabel] = self::classifyState($stateRaw, $dur);
        // OpenSIPS final-trunk 401 hold sets os_try + 183 so the dialog stays early;
        // surface that as Trying (not Ringing) on Live Calls.
        if (self::dlgVal($d, 'os_try') === '1' && $bucket !== 'connected') {
            $bucket = 'trying';
            $stateLabel = 'Trying';
        }
        $color = self::vicidialColor($bucket, $bucket === 'connected' ? $dur : $age);
        $fromUser = self::userPart($from);
        $toUser = self::userPart($to);
        if ($sipUser === '') {
            $sipUser = $fromUser;
        }
        // Presented CallerID from OpenSIPS $dlg_val(os_cli) (webphone X-Ownswitch-Cli / display_name)
        $callerId = self::dlgVal($d, 'os_cli');
        if ($callerId === '') {
            $callerId = trim((string) ($d['caller_id'] ?? $d['cli'] ?? ''));
        }
        if ($callerId === '' || strcasecmp($callerId, $sipUser) === 0 || !preg_match('/^[+0-9]{3,30}$/', $callerId)) {
            // Fall back to From user only when it looks like a phone number
            if (preg_match('/^[+0-9]{3,30}$/', $fromUser) && strcasecmp($fromUser, $sipUser) !== 0) {
                $callerId = $fromUser;
            } elseif ($callerId !== '' && !preg_match('/^[+0-9]{3,30}$/', $callerId)) {
                $callerId = '';
            }
        }
        // Live Calls "From" column should show CLI digits, not the SIP auth username
        if ($callerId !== '' && preg_match('/^[+0-9]{3,30}$/', $callerId)) {
            $fromUser = $callerId;
        }
        $dlg = OpensipsProvisioner::extractDialogId($d);
        $fromTag = (string) ($d['from_tag'] ?? $d['caller_tag'] ?? $d['ftag'] ?? $d['fromtag'] ?? '');
        $callid = (string) ($d['callid'] ?? $d['Call-ID'] ?? $d['call_id'] ?? $d['CallId'] ?? $d['ci'] ?? '');
        $trunkId = 0;
        foreach (['tid', 'os_tid'] as $tk) {
            $rawTid = self::dlgVal($d, $tk);
            if ($rawTid !== '' && ctype_digit($rawTid)) {
                $trunkId = (int) $rawTid;
                break;
            }
        }
        if ($trunkId <= 0) {
            // drouting gateway id T{n} sometimes appears in attrs / gw fields
            foreach (['gateway', 'gw', 'gwid', 'destination'] as $gk) {
                $gv = trim((string) ($d[$gk] ?? ''));
                if ($gv !== '' && preg_match('/(?:^|[^\d])T?(\d{1,10})\b/', $gv, $m)) {
                    $trunkId = (int) $m[1];
                    break;
                }
            }
        }
        return [
            'from' => $from !== '' ? $from : ($sipUser !== '' ? $sipUser : $fromUser),
            'to' => $to !== '' ? $to : $toUser,
            'from_user' => $fromUser,
            'to_user' => $toUser,
            'sip_user' => $sipUser,
            'state' => $stateLabel,
            'state_raw' => (string) $stateRaw,
            'bucket' => $bucket,
            'color' => $color,
            'duration' => $dur,
            'caller_id' => $callerId,
            'trunk_id' => $trunkId,
            'trunk_name' => '',
            'callid' => $callid,
            'from_tag' => $fromTag,
            'dialog' => $dlg,
        ];
    }

    /** True when OpenSIPS has already marked the dialog deleted / ending. */
    private static function isDeadDialog(array $d): bool
    {
        $stateRaw = $d['state'] ?? $d['State'] ?? $d['dialog_state'] ?? $d['dlg_state'] ?? $d['status'] ?? $d['dlgstate'] ?? '';
        if (is_int($stateRaw) || (is_string($stateRaw) && ctype_digit(trim($stateRaw)))) {
            $n = (int) $stateRaw;
            // 5=deleted; also drop unknown high states
            if ($n === 5 || $n > 5) {
                return true;
            }
        }
        // timeout=0 after terminate (delete_delay read-only leftovers)
        if (array_key_exists('timeout', $d) && is_numeric($d['timeout']) && (int) $d['timeout'] === 0
            && array_key_exists('state', $d) && is_numeric($d['state']) && (int) $d['state'] === 5) {
            return true;
        }
        $s = strtoupper(trim((string) $stateRaw));
        if ($s === '') {
            return false;
        }
        if (preg_match('/\b5\b/', $s) && (str_contains($s, 'DELETE') || str_contains($s, 'END') || preg_match('/^5\b/', $s))) {
            return true;
        }
        return str_contains($s, 'DELETE') || str_contains($s, 'DEAD')
            || preg_match('/\bENDING\b/', $s) || preg_match('/\bENDED\b/', $s);
    }

    /**
     * Extra filters after normalize — Vicidial BYE tag-mismatch leaves state-5 / empty-callee ghosts.
     *
     * @param array<string,mixed> $n
     * @param array<string,mixed> $d
     */
    private static function isDeadNormalized(array $n, array $d): bool
    {
        if (($n['bucket'] ?? '') === 'other' && strcasecmp((string) ($n['state'] ?? ''), 'Ending') === 0) {
            return true;
        }
        $raw = $n['state_raw'] ?? '';
        if (is_numeric($raw) && (int) $raw === 5) {
            return true;
        }
        // Confirmed-looking row but no callee contact and no to-tag → never answered / already torn down
        $callees = $d['CALLEES'] ?? $d['callees'] ?? null;
        $calleeContact = '';
        if (is_array($callees) && $callees !== []) {
            $first = $callees[0] ?? null;
            if (is_array($first)) {
                $calleeContact = trim((string) ($first['callee_contact'] ?? $first['contact'] ?? ''));
            }
        }
        $toTag = trim((string) ($d['to_tag'] ?? $d['callee_tag'] ?? ''));
        if ($calleeContact === '' && $toTag === '' && ($n['bucket'] ?? '') === 'connected' && (int) ($n['duration'] ?? 0) > 30) {
            return true;
        }
        return false;
    }

    /** Best-effort caller signalling IP from dialog MI / DB shapes. */
    private static function callerSignallingIp(array $d): ?string
    {
        foreach ([
            'caller_contact', 'caller_bind_addr', 'contact', 'from_contact',
            'leg1_contact', 'caller_socket', 'from_sock', 'bind_addr',
        ] as $k) {
            $v = $d[$k] ?? null;
            if (!is_string($v) || $v === '') {
                continue;
            }
            if (preg_match('#(\d{1,3}(?:\.\d{1,3}){3})#', $v, $m) && filter_var($m[1], FILTER_VALIDATE_IP)) {
                return $m[1];
            }
        }
        return null;
    }

    /**
     * Read dialog context value (os_src / os_dst / tid) from MI dlg_list_ctx shapes.
     * OpenSIPS 3.x: context.values = [{"tid":"4"},{"os_src":"test2"}, ...]
     */
    private static function dlgVal(array $d, string $key): string
    {
        $bags = [];
        foreach (['values', 'Values', 'dlg_vals', 'context', 'vars'] as $bag) {
            if (!isset($d[$bag]) || !is_array($d[$bag])) {
                continue;
            }
            $bags[] = $d[$bag];
            // Nested: {"context":{"values":[...]}}
            if ($bag === 'context') {
                foreach (['values', 'Values'] as $inner) {
                    if (isset($d[$bag][$inner]) && is_array($d[$bag][$inner])) {
                        $bags[] = $d[$bag][$inner];
                    }
                }
            }
        }
        foreach ($bags as $vals) {
            if (isset($vals[$key]) && (is_string($vals[$key]) || is_numeric($vals[$key]))) {
                return trim((string) $vals[$key]);
            }
            if (!array_is_list($vals)) {
                continue;
            }
            foreach ($vals as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $n = (string) ($row['name'] ?? $row['Name'] ?? $row['key'] ?? '');
                if ($n === $key) {
                    return trim((string) ($row['value'] ?? $row['Value'] ?? ''));
                }
                // Single-key objects from dlg_list_ctx: {"tid":"4"}
                if (array_key_exists($key, $row) && (is_string($row[$key]) || is_numeric($row[$key]))) {
                    return trim((string) $row[$key]);
                }
            }
        }
        if (isset($d[$key]) && (is_string($d[$key]) || is_numeric($d[$key]))) {
            return trim((string) $d[$key]);
        }
        return '';
    }

    /** @return array{0:string,1:string} bucket, label */
    private static function classifyState(mixed $stateRaw, int $dur): array
    {
        // OpenSIPS dlg states: 1=unconfirmed, 2=early(180/183), 3=confirmed(no ACK), 4=confirmed, 5=deleted
        if (is_int($stateRaw) || (is_string($stateRaw) && ctype_digit(trim($stateRaw)))) {
            $n = (int) $stateRaw;
            return match (true) {
                $n === 1 => ['trying', 'Trying'],
                $n === 2 => ['ringing', 'Ringing'],
                $n === 3, $n === 4 => ['connected', 'Connected'],
                $n === 5 => ['other', 'Ending'],
                default => ['other', 'State ' . $n],
            };
        }
        $s = strtoupper(trim((string) $stateRaw));
        // MI sometimes returns "2: EARLY" / "4: CONFIRMED"
        if (preg_match('/\b([1-5])\b/', $s, $m)) {
            return self::classifyState((int) $m[1], $dur);
        }
        if ($s === '') {
            // No state — never invent "Connected" (ghost rows after BYE mismatch looked live)
            return ['trying', 'Trying'];
        }
        if (str_contains($s, 'CONFIRM') || str_contains($s, 'CONNECT') || $s === 'INCALL' || $s === 'ANSWERED') {
            return ['connected', 'Connected'];
        }
        if (str_contains($s, 'EARLY') || str_contains($s, 'RING') || str_contains($s, 'PROGRESS') || str_contains($s, '183') || str_contains($s, '180')) {
            return ['ringing', 'Ringing'];
        }
        if (str_contains($s, 'TRY') || str_contains($s, 'UNCONFIRM') || str_contains($s, '100') || str_contains($s, 'INIT')) {
            return ['trying', 'Trying'];
        }
        if (str_contains($s, 'DEAD') || str_contains($s, 'DELETE') || str_contains($s, 'END')) {
            return ['other', 'Ending'];
        }
        return ['other', $s];
    }

    /** VICIdial-style row background class. */
    private static function vicidialColor(string $bucket, int $dur): string
    {
        if ($bucket === 'connected') {
            if ($dur >= 600) {
                return 'os-rt-green'; // >10 min light green
            }
            if ($dur >= 60) {
                return 'os-rt-pink'; // >1 min pink
            }
            if ($dur >= 10) {
                return 'os-rt-pink-soft';
            }
            return 'os-rt-white';
        }
        if ($bucket === 'ringing') {
            if ($dur >= 300) {
                return 'os-rt-blue-dark';
            }
            if ($dur >= 60) {
                return 'os-rt-blue';
            }
            return 'os-rt-blue-light';
        }
        if ($bucket === 'trying') {
            return 'os-rt-blue-light';
        }
        if ($bucket === 'other') {
            return 'os-rt-black';
        }
        return 'os-rt-white';
    }

    private static function userPart(string $uri): string
    {
        if (preg_match('/sip:([^@;>]+)/i', $uri, $m)) {
            return $m[1];
        }
        return $uri;
    }
}
