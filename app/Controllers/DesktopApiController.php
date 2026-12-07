<?php

declare(strict_types=1);

namespace Ownswitch\Controllers;

use Ownswitch\App;
use Ownswitch\Http\Request;
use Ownswitch\Http\Response;
use Ownswitch\Repositories\UserRepository;
use Ownswitch\Services\Desktop\DesktopApiGate;
use Ownswitch\Services\Desktop\DesktopTokenService;
use Ownswitch\Services\System\SslService;
use Ownswitch\Services\System\WebrtcService;
use Ownswitch\Support\CallerIp;
use Ownswitch\Support\Crypto;
use Ownswitch\Support\Menu;
use Ownswitch\Support\TenantScope;
use Ownswitch\Support\Timezone;

/** JSON API for the Windows Softphone (Bearer token). */
final class DesktopApiController extends BaseController
{
    public function login(Request $r, array $p = []): Response
    {
        if (!(new DesktopApiGate($this->db()))->isEnabled()) {
            return $this->fail('Desktop Softphone API is disabled on this server (Settings → API).', 403);
        }
        $body = $this->jsonBody($r);
        $login = mb_substr(trim((string) ($body['login'] ?? $body['email'] ?? $body['username'] ?? '')), 0, 190);
        $pass = (string) ($body['password'] ?? '');
        if (strlen($pass) > 256) {
            $pass = substr($pass, 0, 256);
        }
        $domain = $this->normalizeDomain((string) ($body['domain'] ?? ''));
        if ($login === '' || $pass === '') {
            return $this->fail('Username and password are required.', 422);
        }
        if ($domain === '') {
            return $this->fail('Domain is required (e.g. opensips.vcdialler.com).', 422);
        }

        $auth = App::auth();
        $res = $auth->verifyCredentials($login, $pass, $r->ip());
        $user = ($res['ok'] && isset($res['user'])) ? $res['user'] : null;
        $preferredSipId = 0;
        if ($user === null) {
            $sip = $this->authenticateSipUser($login, $pass);
            if ($sip === null) {
                return $this->fail((string) ($res['error'] ?? 'Invalid username/email or password.'), 401);
            }
            $user = $sip['user'];
            $preferredSipId = (int) $sip['sip_account_id'];
        }

        $tokens = new DesktopTokenService($this->db());
        $token = $tokens->issue((int) $user['id'], $domain, 'softphone');
        $accounts = $this->sipAccounts(TenantScope::fromUser($user));
        if ($preferredSipId > 0) {
            usort($accounts, static function (array $a, array $b) use ($preferredSipId): int {
                if ((int) $a['id'] === $preferredSipId) {
                    return -1;
                }
                if ((int) $b['id'] === $preferredSipId) {
                    return 1;
                }
                return strcmp((string) $a['username'], (string) $b['username']);
            });
        }

        return $this->ok([
            'token' => $token,
            'expires_days' => DesktopTokenService::TTL_DAYS,
            'domain' => $domain,
            'user' => $this->publicUser($user),
            'menus' => $this->softphoneMenus((string) ($user['role'] ?? '')),
            'sip_accounts' => $accounts,
            'preferred_sip_account_id' => $preferredSipId > 0 ? $preferredSipId : null,
        ]);
    }

    public function logout(Request $r, array $p = []): Response
    {
        $tok = (string) $r->attr('desktop_token', '');
        if ($tok !== '') {
            (new DesktopTokenService($this->db()))->revoke($tok);
        }
        return $this->ok(['logged_out' => true]);
    }

    public function me(Request $r, array $p = []): Response
    {
        $user = $this->user($r);
        $scope = $this->scope($r);
        $balance = $this->balanceForScope($scope);
        return $this->ok([
            'user' => $this->publicUser($user),
            'menus' => $this->softphoneMenus((string) ($user['role'] ?? '')),
            'sip_accounts' => $this->sipAccounts($scope),
            'billing' => $balance,
            'domain' => (string) $r->attr('desktop_domain', ''),
        ]);
    }

    public function cdrs(Request $r, array $p = []): Response
    {
        $scope = $this->scope($r);
        $page = max(1, (int) $r->query('page', 1));
        $per = min(100, max(10, (int) $r->query('per_page', 25)));
        $offset = ($page - 1) * $per;
        [$w, $params] = $scope->where('owned', 'c');
        $tz = Timezone::fromUser($this->user($r));

        $countSt = $this->db()->prepare("SELECT COUNT(*) FROM cdrs c WHERE ({$w})");
        $countSt->execute($params);
        $total = (int) $countSt->fetchColumn();

        $st = $this->db()->prepare(
            "SELECT c.id, c.src, c.dst_raw, c.dst_normalized, c.disposition, c.sip_response,
                    c.duration_actual, c.customer_charge, c.currency, c.setup_at, c.source_ip, c.media_ip,
                    c.sip_username, c.failure_reason
             FROM cdrs c
             WHERE ({$w})
             ORDER BY c.setup_at DESC
             LIMIT {$per} OFFSET {$offset}"
        );
        $st->execute($params);
        $rows = [];
        foreach ($st->fetchAll(\PDO::FETCH_ASSOC) ?: [] as $row) {
            $rows[] = [
                'id' => (int) $row['id'],
                'src' => (string) ($row['src'] ?? ''),
                'dst' => (string) (($row['dst_raw'] ?? '') !== '' ? $row['dst_raw'] : ($row['dst_normalized'] ?? '')),
                'disposition' => (string) ($row['disposition'] ?? ''),
                'sip' => (int) ($row['sip_response'] ?? 0),
                'duration' => (int) ($row['duration_actual'] ?? 0),
                'charge' => (string) ($row['customer_charge'] ?? '0'),
                'currency' => (string) ($row['currency'] ?? ''),
                'setup_at' => Timezone::format((string) ($row['setup_at'] ?? ''), $tz),
                'sip_username' => (string) ($row['sip_username'] ?? ''),
                'source_ip' => (string) ($row['source_ip'] ?? ''),
                'media_ip' => (string) ($row['media_ip'] ?? ''),
                'failure_reason' => (string) ($row['failure_reason'] ?? ''),
            ];
        }
        return $this->ok([
            'page' => $page,
            'per_page' => $per,
            'total' => $total,
            'rows' => $rows,
        ]);
    }

    public function reportsSummary(Request $r, array $p = []): Response
    {
        $scope = $this->scope($r);
        [$w, $params] = $scope->where('owned', 'c');
        $tz = Timezone::fromUser($this->user($r));
        $today = Timezone::today($tz);
        // Convert local day bounds to UTC roughly via DATE(setup_at) in user TZ is hard in SQL;
        // use last 24h + calendar today count by setup_at >= start of today UTC-12 as soft window.
        $st = $this->db()->prepare(
            "SELECT
                COUNT(*) AS total,
                SUM(CASE WHEN c.disposition = 'ANSWERED' THEN 1 ELSE 0 END) AS answered,
                SUM(CASE WHEN c.disposition = 'ANSWERED' THEN c.duration_actual ELSE 0 END) AS talk,
                SUM(CASE WHEN c.disposition = 'ANSWERED' THEN c.customer_charge ELSE 0 END) AS charge
             FROM cdrs c
             WHERE ({$w}) AND c.setup_at >= (UTC_TIMESTAMP() - INTERVAL 1 DAY)"
        );
        $st->execute($params);
        $row = $st->fetch(\PDO::FETCH_ASSOC) ?: [];
        $total = (int) ($row['total'] ?? 0);
        $answered = (int) ($row['answered'] ?? 0);
        $talk = (int) ($row['talk'] ?? 0);
        $asr = $total > 0 ? round(100.0 * $answered / $total, 1) : 0.0;
        $acd = $answered > 0 ? (int) round($talk / $answered) : 0;
        return $this->ok([
            'window' => 'last_24h',
            'today_local' => $today,
            'total_calls' => $total,
            'answered' => $answered,
            'asr_pct' => $asr,
            'acd_sec' => $acd,
            'talk_sec' => $talk,
            'charge' => (string) ($row['charge'] ?? '0'),
        ]);
    }

    public function billing(Request $r, array $p = []): Response
    {
        $scope = $this->scope($r);
        $summary = $this->balanceForScope($scope);
        $payments = [];
        try {
            $cid = $scope->customerId;
            if ($cid !== null && $cid > 0) {
                $st = $this->db()->prepare(
                    'SELECT id, amount, method, reference, created_at
                     FROM payments
                     WHERE customer_id = ?
                     ORDER BY created_at DESC
                     LIMIT 50'
                );
                $st->execute([$cid]);
                $tz = Timezone::fromUser($this->user($r));
                foreach ($st->fetchAll(\PDO::FETCH_ASSOC) ?: [] as $pmt) {
                    $payments[] = [
                        'id' => (int) $pmt['id'],
                        'amount' => (string) ($pmt['amount'] ?? '0'),
                        'currency' => $summary['currency'],
                        'method' => (string) ($pmt['method'] ?? ''),
                        'note' => (string) ($pmt['reference'] ?? ''),
                        'at' => Timezone::format((string) ($pmt['created_at'] ?? ''), $tz),
                    ];
                }
            }
        } catch (\Throwable) {
        }
        return $this->ok([
            'balance' => $summary['balance'],
            'credit_limit' => $summary['credit_limit'],
            'currency' => $summary['currency'],
            'payments' => $payments,
        ]);
    }

    public function dialerCredentials(Request $r, array $p = []): Response
    {
        $body = $this->jsonBody($r);
        $id = (int) ($body['sip_account_id'] ?? $r->input('sip_account_id', 0));
        $scope = $this->scope($r);
        $row = $this->sipAccountRow($scope, $id);
        if ($row === null) {
            // If only one account, auto-pick.
            $list = $this->sipAccounts($scope);
            if (count($list) === 1) {
                $row = $this->sipAccountRow($scope, (int) $list[0]['id']);
            }
        }
        if ($row === null) {
            return $this->fail(DialerController::NO_ACCOUNT, 403);
        }
        $mode = strtolower(trim((string) ($row['connection_mode'] ?? 'dynamic')));
        $host = strtolower(trim((string) ($row['sip_host'] ?? 'dynamic')));
        if ($mode !== 'dynamic' || $host !== 'dynamic' || trim((string) ($row['password_enc'] ?? '')) === '') {
            return $this->fail(DialerController::NO_ACCOUNT, 403);
        }
        try {
            $password = Crypto::decrypt((string) $row['password_enc']);
        } catch (\Throwable) {
            $password = '';
        }
        if ($password === '') {
            return $this->fail('This SIP user has no saved password.', 422);
        }
        $domain = $this->sipDomain($r);
        if ($domain === '') {
            return $this->fail('No SSL domain is set on the switch.', 422);
        }
        $webrtc = (new WebrtcService())->status();
        $clientIp = $this->browserIp($r);
        $this->rememberWebIp((int) $row['id'], $clientIp);
        $cidMode = strtolower(trim((string) ($row['caller_id_mode'] ?? 'passthrough')));
        $cid = preg_replace('/[^0-9+]/', '', (string) ($row['caller_id'] ?? '')) ?? '';
        if ($cidMode === '' || $cidMode === 'auto') {
            $cidMode = $cid !== '' ? 'fixed' : 'passthrough';
        }
        if (!in_array($cidMode, ['passthrough', 'fixed', 'display_name'], true)) {
            $cidMode = 'passthrough';
        }
        $cliForced = $cidMode === 'fixed' && $cid !== '' && preg_match('/^[+0-9]{3,30}$/', $cid) === 1;
        return $this->ok([
            'sip_account_id' => (int) $row['id'],
            'username' => (string) $row['username'],
            'password' => $password,
            'domain' => $domain,
            'ws_url' => 'wss://' . $domain . '/sip-ws',
            'client_ip' => $clientIp,
            'webrtc_enabled' => !empty($webrtc['enabled']) && !empty($webrtc['listening']),
            'caller_id_mode' => $cidMode,
            'caller_id' => $cliForced ? $cid : '',
            'cli_forced' => $cliForced,
        ]);
    }

    public function dialerHistory(Request $r, array $p = []): Response
    {
        $body = $this->jsonBody($r);
        $id = (int) ($body['sip_account_id'] ?? $r->input('sip_account_id', 0));
        $scope = $this->scope($r);
        $row = $this->sipAccountRow($scope, $id);
        if ($row === null) {
            return $this->fail(DialerController::NO_ACCOUNT, 403);
        }
        $tz = Timezone::fromUser($this->user($r));
        $st = $this->db()->prepare(
            'SELECT dst_raw, dst_normalized, disposition, setup_at, duration_actual, sip_response
             FROM cdrs WHERE sip_account_id = ? ORDER BY setup_at DESC LIMIT 500'
        );
        $st->execute([(int) $row['id']]);
        $rows = [];
        foreach ($st->fetchAll(\PDO::FETCH_ASSOC) ?: [] as $c) {
            $dst = preg_replace('/\D+/', '', (string) ($c['dst_raw'] ?? '')) ?: '';
            if ($dst === '') {
                $dst = preg_replace('/\D+/', '', (string) ($c['dst_normalized'] ?? '')) ?: '';
            }
            if ($dst === '') {
                continue;
            }
            $disp = strtoupper((string) ($c['disposition'] ?? 'FAILED'));
            $rows[] = [
                'number' => $dst,
                'disposition' => $disp,
                'connected' => $disp === 'ANSWERED' && (int) ($c['duration_actual'] ?? 0) > 0,
                'duration' => (int) ($c['duration_actual'] ?? 0),
                'sip' => (int) ($c['sip_response'] ?? 0),
                'at' => Timezone::format((string) ($c['setup_at'] ?? ''), $tz),
            ];
        }
        return $this->ok(['rows' => $rows]);
    }

    /** Local HTML shell for the hidden WebRTC engine (served to WebView2). */
    public function dialerEngine(Request $r, array $p = []): Response
    {
        $html = <<<'HTML'
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8"/>
<meta name="viewport" content="width=device-width,initial-scale=1"/>
<title>Ownswitch Softphone Engine</title>
<style>html,body{margin:0;background:#0b1220;color:#9fb3c8;font:14px Segoe UI,sans-serif}#log{padding:8px;white-space:pre-wrap;font-size:11px;opacity:.7}</style>
</head>
<body>
<div id="log">Softphone engine ready</div>
<script src="/assets/js/jssip.min.js"></script>
<script src="/assets/js/softphone-engine.js"></script>
</body>
</html>
HTML;
        return Response::html($html)->withHeader('Cache-Control', 'no-store');
    }

    /** @return array{balance:string,credit_limit:string,currency:string} */
    private function balanceForScope(TenantScope $scope): array
    {
        $out = ['balance' => '0.000000', 'credit_limit' => '0.000000', 'currency' => 'USD'];
        $cid = $scope->customerId;
        if ($cid === null || $cid <= 0) {
            return $out;
        }
        try {
            $st = $this->db()->prepare('SELECT balance FROM balances WHERE customer_id = ? LIMIT 1');
            $st->execute([$cid]);
            $bal = $st->fetchColumn();
            if ($bal !== false) {
                $out['balance'] = (string) $bal;
            }
            $st2 = $this->db()->prepare('SELECT credit_limit, currency FROM customers WHERE id = ? LIMIT 1');
            $st2->execute([$cid]);
            $c = $st2->fetch(\PDO::FETCH_ASSOC);
            if (is_array($c)) {
                $out['credit_limit'] = (string) ($c['credit_limit'] ?? '0');
                if (trim((string) ($c['currency'] ?? '')) !== '') {
                    $out['currency'] = (string) $c['currency'];
                }
            }
        } catch (\Throwable) {
        }
        return $out;
    }

    /** @param array<string,mixed> $user */
    /**
     * Softphone agents often type SIP username + SIP password (not portal email).
     * Map a matching active Dynamic SIP account to its portal owner user.
     *
     * @return array{user:array<string,mixed>,sip_account_id:int}|null
     */
    private function authenticateSipUser(string $login, string $password): ?array
    {
        try {
            $st = $this->db()->prepare(
                "SELECT s.id, s.username, s.password_enc, s.customer_id, s.reseller_id, s.status,
                        s.connection_mode, s.sip_host
                 FROM sip_accounts s
                 WHERE LOWER(s.username) = LOWER(?)
                 LIMIT 5"
            );
            $st->execute([$login]);
            $rows = $st->fetchAll(\PDO::FETCH_ASSOC) ?: [];
        } catch (\Throwable) {
            return null;
        }
        foreach ($rows as $row) {
            if (strtolower((string) ($row['status'] ?? '')) !== 'active') {
                continue;
            }
            $mode = strtolower(trim((string) ($row['connection_mode'] ?? 'dynamic')));
            $host = strtolower(trim((string) ($row['sip_host'] ?? 'dynamic')));
            if ($mode !== 'dynamic' || !in_array($host, ['', 'dynamic'], true)) {
                continue;
            }
            $enc = trim((string) ($row['password_enc'] ?? ''));
            if ($enc === '') {
                continue;
            }
            try {
                $plain = Crypto::decrypt($enc);
            } catch (\Throwable) {
                $plain = '';
            }
            if ($plain === '' || !hash_equals($plain, $password)) {
                continue;
            }
            $portal = $this->portalUserForSip($row);
            if ($portal === null) {
                continue;
            }
            return [
                'user' => $portal,
                'sip_account_id' => (int) $row['id'],
            ];
        }
        return null;
    }

    /** @param array<string,mixed> $sip */
    private function portalUserForSip(array $sip): ?array
    {
        $users = new UserRepository($this->db());
        $customerId = (int) ($sip['customer_id'] ?? 0);
        $resellerId = (int) ($sip['reseller_id'] ?? 0);
        $sipUser = trim((string) ($sip['username'] ?? ''));

        if ($customerId > 0) {
            $u = $users->findPortalByCustomerId($customerId);
            if ($u !== null && strtolower((string) ($u['status'] ?? '')) === 'active') {
                unset($u['password_hash']);
                return $u;
            }
            // Many SIP-only customers have no portal login yet — create a binding so softphone tokens work.
            if ($resellerId <= 0) {
                try {
                    $st = $this->db()->prepare('SELECT reseller_id FROM customers WHERE id = ? LIMIT 1');
                    $st->execute([$customerId]);
                    $resellerId = (int) ($st->fetchColumn() ?: 0);
                } catch (\Throwable) {
                    $resellerId = 0;
                }
            }
            $safe = strtolower(preg_replace('/[^a-zA-Z0-9._-]+/', '', $sipUser) ?: ('sip' . $customerId));
            $email = $safe . '.c' . $customerId . '@softphone.local';
            $display = $sipUser !== '' ? $sipUser : ('SIP ' . $customerId);
            $tempPass = bin2hex(random_bytes(6)) . 'Aa1!';
            $created = $users->upsertCustomerPortal(
                $customerId,
                $email,
                $display,
                $tempPass,
                $resellerId > 0 ? $resellerId : null,
                'active'
            );
            if (!empty($created['ok']) && !empty($created['user_id'])) {
                $u = $users->findWithRole((int) $created['user_id']);
                if ($u !== null && strtolower((string) ($u['status'] ?? '')) === 'active') {
                    unset($u['password_hash']);
                    return $u;
                }
            }
        }

        if ($resellerId > 0) {
            try {
                $st = $this->db()->prepare(
                    "SELECT u.*, r.code AS role FROM users u
                     JOIN roles r ON r.id = u.role_id
                     WHERE u.reseller_id = ? AND r.code = 'reseller' AND u.status = 'active'
                     ORDER BY u.id ASC LIMIT 1"
                );
                $st->execute([$resellerId]);
                $u = $st->fetch(\PDO::FETCH_ASSOC);
                if ($u !== false) {
                    unset($u['password_hash']);
                    return $u;
                }
            } catch (\Throwable) {
            }
        }

        // Staff lab SIP with no customer: allow portal user whose name matches SIP username.
        if ($sipUser !== '') {
            $byName = $users->findByLogin($sipUser);
            if ($byName !== null && strtolower((string) ($byName['status'] ?? '')) === 'active') {
                unset($byName['password_hash']);
                return $byName;
            }
        }
        return null;
    }

    private function publicUser(array $user): array
    {
        return [
            'id' => (int) ($user['id'] ?? 0),
            'name' => (string) ($user['name'] ?? $user['email'] ?? ''),
            'email' => (string) ($user['email'] ?? ''),
            'username' => (string) ($user['username'] ?? $user['name'] ?? ''),
            'role' => (string) ($user['role'] ?? ''),
            'timezone' => (string) ($user['timezone'] ?? ''),
        ];
    }

    /** Softphone-facing menu (native app sections). */
    private function softphoneMenus(string $role): array
    {
        $items = [
            ['id' => 'dialer', 'label' => 'Dialer', 'roles' => Menu::SIP_USERS],
            ['id' => 'cdr', 'label' => 'CDR', 'roles' => Menu::ALL],
            ['id' => 'reports', 'label' => 'Reports', 'roles' => Menu::ALL],
            ['id' => 'billing', 'label' => 'Billing', 'roles' => Menu::FINANCE],
            ['id' => 'settings', 'label' => 'Settings', 'roles' => Menu::ALL],
        ];
        $out = [];
        foreach ($items as $it) {
            if (in_array($role, $it['roles'], true)) {
                $out[] = ['id' => $it['id'], 'label' => $it['label']];
            }
        }
        return $out;
    }

    /** @return list<array{id:int,username:string}> */
    private function sipAccounts(TenantScope $scope): array
    {
        [$w, $p] = $scope->where('owned', 's');
        try {
            $st = $this->db()->prepare(
                "SELECT s.id, s.username
                 FROM sip_accounts s
                 WHERE s.status = 'active'
                   AND COALESCE(NULLIF(TRIM(s.connection_mode), ''), 'dynamic') = 'dynamic'
                   AND LOWER(TRIM(COALESCE(s.sip_host, 'dynamic'))) IN ('', 'dynamic')
                   AND s.password_enc IS NOT NULL AND TRIM(s.password_enc) <> ''
                   AND ({$w})
                 ORDER BY s.username LIMIT 200"
            );
            $st->execute($p);
            $out = [];
            foreach ($st->fetchAll(\PDO::FETCH_ASSOC) ?: [] as $row) {
                $out[] = ['id' => (int) $row['id'], 'username' => (string) $row['username']];
            }
            return $out;
        } catch (\Throwable) {
            return [];
        }
    }

    /** @return array<string,mixed>|null */
    private function sipAccountRow(TenantScope $scope, int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        [$w, $p] = $scope->where('owned', 's');
        $st = $this->db()->prepare(
            "SELECT s.* FROM sip_accounts s WHERE s.id = ? AND s.status = 'active' AND ({$w}) LIMIT 1"
        );
        $st->execute([$id, ...$p]);
        $row = $st->fetch(\PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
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
        $fromToken = strtolower(trim((string) $r->attr('desktop_domain', '')));
        if ($fromToken !== '' && preg_match('/^[a-z0-9.-]+$/', $fromToken)) {
            return $fromToken;
        }
        return '';
    }

    private function browserIp(Request $r): string
    {
        $ip = CallerIp::usable($r->ip());
        if ($ip !== '') {
            return $ip;
        }
        foreach (['x-ownswitch-client-ip', 'x-real-ip', 'cf-connecting-ip', 'x-forwarded-for'] as $name) {
            foreach (explode(',', (string) $r->header($name)) as $part) {
                $ip = CallerIp::usable($part);
                if ($ip !== '') {
                    return $ip;
                }
            }
        }
        return '';
    }

    private function rememberWebIp(int $id, string $ip): void
    {
        if ($id <= 0 || $ip === '') {
            return;
        }
        try {
            $this->db()->prepare(
                'UPDATE sip_accounts SET web_client_ip = ?, web_client_ip_at = UTC_TIMESTAMP(3) WHERE id = ?'
            )->execute([$ip, $id]);
        } catch (\Throwable) {
        }
    }

    private function normalizeDomain(string $domain): string
    {
        $d = strtolower(trim($domain));
        $d = preg_replace('#^https?://#', '', $d) ?? $d;
        $d = explode('/', $d)[0] ?? $d;
        $d = preg_replace('/:\d+$/', '', $d) ?? $d;
        if ($d === '' || !preg_match('/^[a-z0-9.-]+$/', $d)) {
            return '';
        }
        return $d;
    }

    /** @return array<string,mixed> */
    private function jsonBody(Request $r): array
    {
        $ct = strtolower((string) ($r->header('content-type') ?? ''));
        if (str_contains($ct, 'application/json')) {
            $raw = file_get_contents('php://input');
            if (is_string($raw) && $raw !== '') {
                $j = json_decode($raw, true);
                if (is_array($j)) {
                    return $j;
                }
            }
        }
        return $r->post;
    }

    /** @param array<string,mixed> $data */
    private function ok(array $data): Response
    {
        return Response::json(['ok' => true] + $data)->withHeader('Cache-Control', 'no-store');
    }

    private function fail(string $error, int $status): Response
    {
        return Response::json(['ok' => false, 'error' => $error], $status)->withHeader('Cache-Control', 'no-store');
    }
}
