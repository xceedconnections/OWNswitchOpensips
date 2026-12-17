<?php

declare(strict_types=1);

namespace Ownswitch\Controllers;

use Ownswitch\Http\Request;
use Ownswitch\Http\Response;
use Ownswitch\Services\System\Fail2banService;

/** Settings → System Tools → Firewall: SIP + portal fail2ban bans + permanent allowlist. */
final class FirewallController extends BaseController
{
    private const PER_PAGE = 10;
    private const BASE = '/settings/system-tools?tab=firewall';

    public function index(Request $r, array $p = []): Response
    {
        // Firewall lives under System Tools as a tab.
        $qs = [];
        $q = trim((string) $r->query('q', ''));
        $page = (int) $r->query('page', 1);
        if ($q !== '') {
            $qs['q'] = $q;
        }
        if ($page > 1) {
            $qs['page'] = (string) $page;
        }
        $url = self::BASE . ($qs !== [] ? '&' . http_build_query($qs) : '');
        return $this->redirect($r, $url);
    }

    /**
     * Data payload for System Tools → Firewall tab (and legacy embeds).
     *
     * @return array<string,mixed>
     */
    public function tabData(Request $r): array
    {
        $svc = new Fail2banService();
        $status = $svc->status(false);
        $q = trim((string) $r->query('q', ''));
        $entries = $status['ban_entries'] ?? [];
        if ($entries === [] && !empty($status['banned'])) {
            foreach ($status['banned'] as $ip) {
                $entries[] = ['ip' => (string) $ip, 'jail' => Fail2banService::JAIL_SIP, 'label' => 'SIP auth'];
            }
        }
        if ($q !== '') {
            $needle = strtolower($q);
            $entries = array_values(array_filter(
                $entries,
                static fn (array $e): bool => str_contains(strtolower((string) $e['ip']), $needle)
                    || str_contains(strtolower((string) ($e['label'] ?? '')), $needle)
                    || str_contains(strtolower((string) ($e['jail'] ?? '')), $needle)
            ));
        }
        $total = count($entries);
        $pages = max(1, (int) ceil($total / self::PER_PAGE));
        $page = max(1, min($pages, (int) $r->query('page', 1)));
        $slice = array_slice($entries, ($page - 1) * self::PER_PAGE, self::PER_PAGE);
        $details = [];
        foreach ($slice as $e) {
            $ip = (string) $e['ip'];
            $jail = (string) ($e['jail'] ?? Fail2banService::JAIL_SIP);
            $details[$ip . '|' . $jail] = $svc->banDetail($ip, $jail);
        }
        $status['ban_entries'] = $slice;
        $status['ban_details'] = $details;

        $query = ['tab' => 'firewall'];
        if ($q !== '') {
            $query['q'] = $q;
        }

        $asrBlocks = [];
        try {
            $asrBlocks = (new \Ownswitch\Services\Dial\AsrCooldownService($this->db()))->listActiveBlocks();
        } catch (\Throwable) {
            $asrBlocks = [];
        }

        return [
            'title' => 'System Tools',
            'status' => $status,
            'available' => $svc->available(),
            'helperPath' => '/usr/local/sbin/ownswitch-fail2ban',
            'q' => $q,
            'query' => $query,
            'allowList' => $svc->allowList(),
            'asrCooldownBlocks' => $asrBlocks,
            'asrUnblockUrl' => url('/settings/system-tools/asr-cooldown/unblock'),
            'result' => [
                'rows' => $slice,
                'total' => $total,
                'page' => $page,
                'perPage' => self::PER_PAGE,
                'pages' => $pages,
            ],
            'firewallBase' => self::BASE,
            'embedded' => true,
        ];
    }

    public function unban(Request $r, array $p = []): Response
    {
        $ip = trim((string) $r->input('ip', ''));
        $jail = trim((string) $r->input('jail', ''));
        $res = (new Fail2banService())->unban($ip, $jail !== '' ? $jail : null);
        $this->audit($r, 'firewall_unban', 'firewall', null, null, ['ip' => $ip, 'jail' => $jail, 'ok' => $res['ok']]);
        return $this->redirect($r, $this->firewallReturnPath($r), $res['detail'], $res['ok'] ? 'success' : 'danger');
    }

    public function ban(Request $r, array $p = []): Response
    {
        $ip = trim((string) $r->input('ip', ''));
        $jail = trim((string) $r->input('jail', Fail2banService::JAIL_SIP));
        $res = (new Fail2banService())->ban($ip, $jail);
        $this->audit($r, 'firewall_ban', 'firewall', null, null, ['ip' => $ip, 'jail' => $jail, 'ok' => $res['ok']]);
        return $this->redirect($r, self::BASE, $res['detail'], $res['ok'] ? 'success' : 'danger');
    }

    public function allowAdd(Request $r, array $p = []): Response
    {
        $ip = trim((string) $r->input('ip', ''));
        $res = (new Fail2banService())->allowAdd($ip);
        $this->audit($r, 'firewall_allow_add', 'firewall', null, null, ['ip' => $ip, 'ok' => $res['ok']]);
        return $this->redirect($r, self::BASE, $res['detail'], $res['ok'] ? 'success' : 'danger');
    }

    public function allowRemove(Request $r, array $p = []): Response
    {
        $ip = trim((string) $r->input('ip', ''));
        $res = (new Fail2banService())->allowRemove($ip);
        $this->audit($r, 'firewall_allow_remove', 'firewall', null, null, ['ip' => $ip, 'ok' => $res['ok']]);
        return $this->redirect($r, self::BASE, $res['detail'], $res['ok'] ? 'success' : 'danger');
    }

    public function export(Request $r, array $p = []): Response
    {
        $body = (new Fail2banService())->exportList();
        $name = 'ownswitch-firewall-bans-' . gmdate('Ymd-His') . '.txt';
        return new Response($body, 200, [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="' . $name . '"',
            'Cache-Control' => 'no-store',
        ]);
    }

    public function importBan(Request $r, array $p = []): Response
    {
        $svc = new Fail2banService();
        $raw = $this->importRawText($r);
        [$ips, $jailByIp] = $svc->parseIpList($raw);
        $jail = trim((string) $r->input('jail', Fail2banService::JAIL_SIP));
        if (!in_array($jail, [Fail2banService::JAIL_SIP, Fail2banService::JAIL_PORTAL], true)) {
            $jail = Fail2banService::JAIL_SIP;
        }
        $res = $svc->banMany($ips, $jail, $jailByIp);
        $this->audit($r, 'firewall_import_ban', 'firewall', null, null, [
            'count' => count($ips),
            'jail' => $jail,
            'banned' => $res['banned'],
            'failed' => $res['failed'],
            'ok' => $res['ok'],
        ]);
        return $this->redirect($r, self::BASE, $res['detail'], $res['ok'] ? 'success' : 'danger');
    }

    public function importUnban(Request $r, array $p = []): Response
    {
        $svc = new Fail2banService();
        $raw = $this->importRawText($r);
        [$ips] = $svc->parseIpList($raw);
        $jailRaw = trim((string) $r->input('jail', ''));
        $jail = in_array($jailRaw, [Fail2banService::JAIL_SIP, Fail2banService::JAIL_PORTAL], true) ? $jailRaw : null;
        $res = $svc->unbanMany($ips, $jail);
        $this->audit($r, 'firewall_import_unban', 'firewall', null, null, [
            'count' => count($ips),
            'jail' => $jail,
            'unbanned' => $res['unbanned'],
            'skipped' => $res['skipped'],
            'ok' => $res['ok'],
        ]);
        return $this->redirect($r, self::BASE, $res['detail'], $res['ok'] ? 'success' : 'danger');
    }

    public function saveConfig(Request $r, array $p = []): Response
    {
        $jail = trim((string) $r->input('jail', Fail2banService::JAIL_SIP));
        $cfg = [
            'jail' => $jail,
            'maxretry' => trim((string) $r->input('maxretry', '')),
            'findtime' => trim((string) $r->input('findtime', '')),
            'bantime' => trim((string) $r->input('bantime', '')),
            'enabled' => $r->input('jail_enabled') ? 'true' : 'false',
        ];
        $res = (new Fail2banService())->setConfig($cfg);
        $this->audit($r, 'firewall_config', 'firewall', null, null, $cfg + ['ok' => $res['ok']]);
        return $this->redirect($r, self::BASE, $res['detail'] !== '' ? $res['detail'] : ($res['ok'] ? 'Saved.' : 'Save failed'), $res['ok'] ? 'success' : 'danger');
    }

    private function firewallReturnPath(Request $r): string
    {
        $q = ['tab' => 'firewall'];
        $search = trim((string) $r->input('return_q', $r->query('q', '')));
        $page = (int) $r->input('return_page', $r->query('page', 1));
        if ($search !== '') {
            $q['q'] = $search;
        }
        if ($page > 1) {
            $q['page'] = (string) $page;
        }
        return '/settings/system-tools?' . http_build_query($q);
    }

    /** Prefer uploaded .txt/.csv; fall back to textarea body. */
    private function importRawText(Request $r): string
    {
        $file = $r->files['file'] ?? null;
        if (is_array($file) && (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
            $tmp = (string) ($file['tmp_name'] ?? '');
            $name = strtolower((string) ($file['name'] ?? ''));
            $size = (int) ($file['size'] ?? 0);
            if ($tmp !== '' && is_uploaded_file($tmp) && $size > 0 && $size <= 512_000) {
                if ($name === '' || preg_match('/\.(txt|csv|list)$/', $name) || str_contains((string) ($file['type'] ?? ''), 'text')) {
                    $body = (string) file_get_contents($tmp);
                    if ($body !== '') {
                        return $body;
                    }
                }
            }
        }
        return (string) $r->input('ips', '');
    }
}
