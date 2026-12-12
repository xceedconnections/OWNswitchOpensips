<?php

declare(strict_types=1);

namespace Ownswitch\Services\Sip;

use Ownswitch\Support\SipHosts;
use Ownswitch\Support\TenantScope;
use PDO;

/**
 * Find IP-based SIP accounts that share the same Allowed IP.
 * Shared IPs are supported for dialling (plan-prefix disambiguation) but need operator visibility.
 */
final class SharedSipIpService
{
    public function __construct(private PDO $pdo)
    {
    }

    /**
     * @return list<array{ip:string,usernames:list<string>,ids:list<int>,count:int}>
     */
    public function findShared(TenantScope $scope, int $limit = 50): array
    {
        try {
            [$scopeSql, $scopeParams] = $scope->where('owned', 's');
            $st = $this->pdo->prepare(
                "SELECT s.id, s.username, s.sip_host, s.connection_mode
                 FROM sip_accounts s
                 WHERE s.status = 'active'
                   AND COALESCE(s.is_admin_sip, 0) = 0
                   AND ({$scopeSql})
                   AND (
                     LOWER(TRIM(COALESCE(s.connection_mode,''))) = 'ip'
                     OR LOWER(TRIM(COALESCE(s.sip_host,'dynamic'))) NOT IN ('', 'dynamic')
                   )
                 ORDER BY s.id ASC
                 LIMIT 5000"
            );
            $st->execute($scopeParams);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (\Throwable) {
            return [];
        }

        /** @var array<string,array{ids:list<int>,usernames:list<string>}> $byIp */
        $byIp = [];
        foreach ($rows as $r) {
            $id = (int) ($r['id'] ?? 0);
            $user = trim((string) ($r['username'] ?? ''));
            if ($id <= 0 || $user === '') {
                continue;
            }
            foreach (SipHosts::parse((string) ($r['sip_host'] ?? '')) as $ip) {
                if (!isset($byIp[$ip])) {
                    $byIp[$ip] = ['ids' => [], 'usernames' => []];
                }
                if (!in_array($id, $byIp[$ip]['ids'], true)) {
                    $byIp[$ip]['ids'][] = $id;
                    $byIp[$ip]['usernames'][] = $user;
                }
            }
        }

        $out = [];
        foreach ($byIp as $ip => $g) {
            if (count($g['ids']) < 2) {
                continue;
            }
            $out[] = [
                'ip' => $ip,
                'usernames' => $g['usernames'],
                'ids' => $g['ids'],
                'count' => count($g['ids']),
            ];
        }
        usort($out, static fn (array $a, array $b): int => $b['count'] <=> $a['count'] ?: strcmp($a['ip'], $b['ip']));
        return array_slice($out, 0, max(1, $limit));
    }

    /**
     * Map SIP account id → list of shared IPs on that account (empty if none shared).
     *
     * @param list<int> $accountIds
     * @return array<int,list<string>>
     */
    public function sharedIpsForAccounts(TenantScope $scope, array $accountIds): array
    {
        $accountIds = array_values(array_unique(array_filter(array_map('intval', $accountIds))));
        if ($accountIds === []) {
            return [];
        }
        $groups = $this->findShared($scope, 200);
        $out = [];
        foreach ($groups as $g) {
            foreach ($g['ids'] as $id) {
                if (!in_array($id, $accountIds, true)) {
                    continue;
                }
                $out[$id][] = $g['ip'];
            }
        }
        return $out;
    }
}
