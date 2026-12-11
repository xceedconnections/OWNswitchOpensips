<?php

declare(strict_types=1);

namespace Ownswitch\Controllers;

use Ownswitch\Http\Request;
use Ownswitch\Http\Response;
use Ownswitch\Services\System\SslService;
use Ownswitch\Services\System\WebrtcService;
use Ownswitch\Support\CallerIp;
use Ownswitch\Support\Crypto;

/** Browser dialer for username/password SIP users. */
final class DialerController extends BaseController
{
    public const NO_ACCOUNT = 'You don\'t have a SIP username and password based connection. Please ask the administrator to create one if you want to use Online Web Dialer to make calls.';

    public function index(Request $r, array $p = []): Response
    {
        $accounts = $this->accounts($r);
        $webrtc = ['enabled' => false, 'listening' => false, 'helper' => false];
        try {
            $webrtc = (new WebrtcService())->status();
        } catch (\Throwable) {
        }
        $switchName = 'ON Switch';
        try {
            $sn = trim((string) (new \Ownswitch\Services\Settings\SettingsService($this->db()))->get('switch_name', ''));
            if ($sn !== '') {
                $switchName = preg_match('/^own[\s_-]*switch$/i', $sn) ? 'ON Switch' : $sn;
            }
        } catch (\Throwable) {
        }
        return $this->view('dialer/index', [
            'title' => 'Web-Dialer',
            'accounts' => $accounts,
            'error' => $accounts === [] ? self::NO_ACCOUNT : '',
            'webrtc' => $webrtc,
            'sipDomain' => $this->sipDomain($r),
            'switchName' => $switchName,
            'pageScripts' => $accounts === [] ? [] : ['js/jssip.min.js', 'js/dialer.js'],
        ]);
    }

    /**
     * Dial history / number suggest for the selected SIP account (from CDRs).
     * - Default: last 20 call rows for the Last dialed panel
     * - q=digits: unique destinations matching that prefix (live Number-field suggest)
     */
    public function history(Request $r, array $p = []): Response
    {
        $id = (int) $r->input('sip_account_id', 0);
        $row = $id > 0 ? $this->account($r, $id) : null;
        if ($row === null) {
            return $this->json(['ok' => false, 'error' => self::NO_ACCOUNT, 'rows' => []], 403);
        }
        $tz = \Ownswitch\Support\Timezone::fromUser($this->user($r));
        $q = preg_replace('/\D+/', '', (string) $r->input('q', '')) ?: '';
        $limit = (int) $r->input('limit', $q !== '' ? 30 : 20);
        if ($limit < 1) {
            $limit = 20;
        }
        if ($limit > 100) {
            $limit = 100;
        }
        try {
            if ($q !== '') {
                // Live suggest: distinct destinations that start with the typed prefix
                $st = $this->db()->prepare(
                    "SELECT dst_raw, dst_normalized, disposition, setup_at, duration_actual, sip_response
                     FROM cdrs
                     WHERE sip_account_id = ?
                       AND (
                         REPLACE(REPLACE(REPLACE(COALESCE(dst_raw,''),'+',''),' ',''),'-','') LIKE ?
                         OR REPLACE(REPLACE(REPLACE(COALESCE(dst_normalized,''),'+',''),' ',''),'-','') LIKE ?
                       )
                     ORDER BY setup_at DESC
                     LIMIT 200"
                );
                $like = $q . '%';
                $st->execute([(int) $row['id'], $like, $like]);
                $rows = [];
                $seen = [];
                foreach ($st->fetchAll(\PDO::FETCH_ASSOC) ?: [] as $c) {
                    $dst = preg_replace('/\D+/', '', (string) ($c['dst_raw'] ?? '')) ?: '';
                    if ($dst === '') {
                        $dst = preg_replace('/\D+/', '', (string) ($c['dst_normalized'] ?? '')) ?: '';
                    }
                    if ($dst === '' || !str_starts_with($dst, $q) || isset($seen[$dst])) {
                        continue;
                    }
                    $seen[$dst] = true;
                    $disp = strtoupper((string) ($c['disposition'] ?? 'FAILED'));
                    $connected = $disp === 'ANSWERED' && (int) ($c['duration_actual'] ?? 0) > 0;
                    $rows[] = [
                        'number' => $dst,
                        'disposition' => $disp,
                        'connected' => $connected,
                        'duration' => (int) ($c['duration_actual'] ?? 0),
                        'sip' => (int) ($c['sip_response'] ?? 0),
                        'at' => \Ownswitch\Support\Timezone::format((string) ($c['setup_at'] ?? ''), $tz),
                    ];
                    if (count($rows) >= $limit) {
                        break;
                    }
                }
                return $this->json(['ok' => true, 'rows' => $rows, 'q' => $q]);
            }

            $st = $this->db()->prepare(
                "SELECT dst_raw, dst_normalized, disposition, setup_at, duration_actual, sip_response
                 FROM cdrs
                 WHERE sip_account_id = ?
                 ORDER BY setup_at DESC
                 LIMIT " . (int) $limit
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
                $connected = $disp === 'ANSWERED' && (int) ($c['duration_actual'] ?? 0) > 0;
                $rows[] = [
                    'number' => $dst,
                    'disposition' => $disp,
                    'connected' => $connected,
                    'duration' => (int) ($c['duration_actual'] ?? 0),
                    'sip' => (int) ($c['sip_response'] ?? 0),
                    'at' => \Ownswitch\Support\Timezone::format((string) ($c['setup_at'] ?? ''), $tz),
                ];
            }
            return $this->json(['ok' => true, 'rows' => $rows]);
        } catch (\Throwable $e) {
            return $this->json(['ok' => false, 'error' => 'Could not load dial history', 'rows' => []], 500);
        }
    }

    public function credentials(Request $r, array $p = []): Response
    {
        $id = (int) $r->input('sip_account_id', 0);
        $row = $id > 0 ? $this->account($r, $id) : null;
        if ($row === null) {
            return $this->json(['ok' => false, 'error' => self::NO_ACCOUNT], 403);
        }
        $mode = strtolower(trim((string) ($row['connection_mode'] ?? 'dynamic')));
        if ($mode === '') {
            $mode = 'dynamic';
        }
        $host = strtolower(trim((string) ($row['sip_host'] ?? 'dynamic')));
        if ($host === '') {
            $host = 'dynamic';
        }
        if ($mode !== 'dynamic' || $host !== 'dynamic' || trim((string) ($row['password_enc'] ?? '')) === '') {
            return $this->json(['ok' => false, 'error' => self::NO_ACCOUNT], 403);
        }
        try {
            $password = Crypto::decrypt((string) $row['password_enc']);
        } catch (\Throwable) {
            $password = '';
        }
        if ($password === '') {
            return $this->json([
                'ok' => false,
                'error' => 'This SIP user has no saved password. Ask an administrator to set one, then try again.',
            ], 422);
        }
        $domain = $this->sipDomain($r);
        if ($domain === '') {
            return $this->json([
                'ok' => false,
                'error' => 'No SSL domain is set. Ask an administrator to install a certificate under Settings → SSL.',
            ], 422);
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
        return $this->json([
            'ok' => true,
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

    /** Address of the person who opened the dialer. Loopback is nginx, not the user. */
    private function browserIp(Request $r): string
    {
        $ip = CallerIp::usable($r->ip());
        if ($ip !== '') {
            return $ip;
        }
        if (!CallerIp::isLocalProxy($r->ip())) {
            return '';
        }
        foreach (['x-real-ip', 'cf-connecting-ip', 'x-forwarded-for'] as $name) {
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
            $st = $this->db()->prepare(
                'UPDATE sip_accounts SET web_client_ip = ?, web_client_ip_at = UTC_TIMESTAMP(3) WHERE id = ?'
            );
            $st->execute([$ip, $id]);
        } catch (\Throwable) {
        }
    }

    /** Prefer the Let's Encrypt domain from Settings → SSL so a domain change follows the new certificate. */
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
        $conf = '/etc/ownswitch/ssl.conf';
        if (is_readable($conf)) {
            $raw = (string) file_get_contents($conf);
            if (preg_match('/^SSL_DOMAIN=(.+)$/m', $raw, $m)) {
                $domain = strtolower(trim($m[1]));
                if ($domain !== '' && preg_match('/^[a-z0-9.-]+$/', $domain)) {
                    return $domain;
                }
            }
        }
        $host = strtolower(trim((string) $r->header('host')));
        $host = preg_replace('/:\d+$/', '', $host) ?? '';
        if ($host !== '' && preg_match('/^[a-z0-9.-]+$/', $host)) {
            return $host;
        }
        return '';
    }

    /** @return list<array{id:int,username:string}> */
    private function accounts(Request $r): array
    {
        $scope = $this->scope($r);
        [$w, $p] = $scope->where('owned', 's');
        try {
            $st = $this->db()->prepare(
                "SELECT s.id, s.username
                 FROM sip_accounts s
                 WHERE s.status = 'active'
                   AND COALESCE(s.is_admin_sip, 0) = 0
                   AND COALESCE(NULLIF(TRIM(s.connection_mode), ''), 'dynamic') = 'dynamic'
                   AND LOWER(TRIM(COALESCE(s.sip_host, 'dynamic'))) IN ('', 'dynamic')
                   AND s.password_enc IS NOT NULL
                   AND TRIM(s.password_enc) <> ''
                   AND ({$w})
                 ORDER BY s.username
                 LIMIT 200"
            );
            $st->execute($p);
            $rows = $st->fetchAll(\PDO::FETCH_ASSOC) ?: [];
        } catch (\Throwable) {
            return [];
        }
        $out = [];
        foreach ($rows as $row) {
            $out[] = ['id' => (int) $row['id'], 'username' => (string) $row['username']];
        }
        return $out;
    }

    /** @return array<string,mixed>|null */
    private function account(Request $r, int $id): ?array
    {
        $scope = $this->scope($r);
        [$w, $p] = $scope->where('owned', 's');
        $st = $this->db()->prepare(
            "SELECT s.* FROM sip_accounts s
             WHERE s.id = ? AND s.status = 'active' AND COALESCE(s.is_admin_sip, 0) = 0 AND ({$w})
             LIMIT 1"
        );
        $st->execute([$id, ...$p]);
        $row = $st->fetch(\PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    /** @param array<string,mixed> $data */
    private function json(array $data, int $status = 200): Response
    {
        return Response::json($data, $status)->withHeader('Cache-Control', 'no-store');
    }
}
