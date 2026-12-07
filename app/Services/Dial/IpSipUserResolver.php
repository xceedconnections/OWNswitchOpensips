<?php

declare(strict_types=1);

namespace Ownswitch\Services\Dial;

use Ownswitch\Support\SipHosts;
use PDO;

/**
 * Map a signalling source IP (+ dialled number) to an IP-based SIP username.
 *
 * Same Vicidial IP may be shared by multiple SIP users / customers; disambiguate
 * by which customer's plan prefix (e.g. 65 vs 66) the dialled digits start with.
 */
final class IpSipUserResolver
{
    public function __construct(private PDO $pdo)
    {
    }

    /**
     * @return array{user:string,reason:string,candidates:int,prefix:string}|null
     */
    public function resolve(string $ip, string $dialed = ''): ?array
    {
        $ip = trim($ip);
        if ($ip === '' || !filter_var($ip, FILTER_VALIDATE_IP)) {
            return null;
        }
        $digits = preg_replace('/\D+/', '', $dialed) ?? '';
        $peers = $this->ipPeers($ip);
        if ($peers === []) {
            return null;
        }
        if (count($peers) === 1) {
            $u = (string) $peers[0]['username'];
            return ['user' => $u, 'reason' => 'sole', 'candidates' => 1, 'prefix' => ''];
        }

        $bestUser = '';
        $bestPfx = '';
        $bestLen = -1;
        $bestId = PHP_INT_MAX;
        foreach ($peers as $p) {
            $cid = (int) ($p['customer_id'] ?? 0);
            if ($cid <= 0) {
                continue;
            }
            foreach ($this->planPrefixes($cid) as $pfx) {
                if ($pfx === '' || $digits === '' || !str_starts_with($digits, $pfx)) {
                    continue;
                }
                $len = strlen($pfx);
                $id = (int) ($p['id'] ?? 0);
                if ($len > $bestLen || ($len === $bestLen && $id < $bestId)) {
                    $bestLen = $len;
                    $bestId = $id;
                    $bestUser = (string) $p['username'];
                    $bestPfx = $pfx;
                }
            }
        }
        if ($bestUser !== '') {
            return [
                'user' => $bestUser,
                'reason' => 'plan_prefix',
                'candidates' => count($peers),
                'prefix' => $bestPfx,
            ];
        }

        // No PP match among shared-IP peers — leave unresolved (caller may keep address ctx).
        return [
            'user' => '',
            'reason' => 'ambiguous',
            'candidates' => count($peers),
            'prefix' => '',
        ];
    }

    /** @return list<array{id:int,username:string,customer_id:int,sip_host:string}> */
    private function ipPeers(string $ip): array
    {
        try {
            $rows = $this->pdo->query(
                "SELECT id, username, customer_id, sip_host, connection_mode
                 FROM sip_accounts
                 WHERE status = 'active'
                   AND (
                     LOWER(TRIM(COALESCE(connection_mode,''))) = 'ip'
                     OR (
                       LOWER(TRIM(COALESCE(sip_host,'dynamic'))) NOT IN ('', 'dynamic')
                     )
                   )
                 ORDER BY id ASC
                 LIMIT 2000"
            )->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (\Throwable) {
            return [];
        }
        $out = [];
        foreach ($rows as $r) {
            if (!SipHosts::matches((string) ($r['sip_host'] ?? ''), $ip)) {
                continue;
            }
            $out[] = [
                'id' => (int) ($r['id'] ?? 0),
                'username' => (string) ($r['username'] ?? ''),
                'customer_id' => (int) ($r['customer_id'] ?? 0),
                'sip_host' => (string) ($r['sip_host'] ?? ''),
            ];
        }
        return $out;
    }

    /** @return list<string> longest-first plan prefixes for this customer's rate plan */
    private function planPrefixes(int $customerId): array
    {
        static $cache = [];
        if (isset($cache[$customerId])) {
            return $cache[$customerId];
        }
        try {
            $st = $this->pdo->prepare(
                "SELECT pp.prefix
                 FROM customers c
                 JOIN plan_prefixes pp ON pp.rate_plan_id = c.rate_plan_id AND pp.status = 'active'
                 WHERE c.id = ? AND pp.prefix <> ''
                 ORDER BY CHAR_LENGTH(pp.prefix) DESC, pp.id ASC"
            );
            $st->execute([$customerId]);
            $out = [];
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) ?: [] as $p) {
                $d = preg_replace('/\D+/', '', (string) $p) ?? '';
                if ($d !== '') {
                    $out[] = $d;
                }
            }
            return $cache[$customerId] = $out;
        } catch (\Throwable) {
            return $cache[$customerId] = [];
        }
    }
}
