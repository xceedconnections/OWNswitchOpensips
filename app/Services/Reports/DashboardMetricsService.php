<?php

declare(strict_types=1);

namespace Ownswitch\Services\Reports;

use Ownswitch\Support\TenantScope;
use PDO;

/** KPI pack for the Xceed-style admin/customer dashboards. Never throws on missing tables. */
final class DashboardMetricsService
{
    public function __construct(private PDO $pdo)
    {
    }

    /** Empty metrics when CDRs / schema are unavailable. */
    public static function empty(): array
    {
        $zero = AsrAcdService::compute(0, 0, 0) + ['spend' => '0', 'last_min' => 0];
        return [
            'window60' => $zero,
            'today' => $zero,
            'yesterday_pace' => '0',
            'asr7' => '0',
            'spend30' => '0',
            'peakPerMin' => 0,
            'lastCdrAt' => null,
            'traffic60' => [],
            'daily7' => [],
            'failed24' => ['total' => 0, 'attempts' => 0, 'pct' => '0', 'reasons' => []],
            'routes' => [],
            'trunk_groups' => 0,
            'traffic_users' => 0,
            'traffic_sips' => 0,
            'moneyToday' => ['buy' => '0', 'sell' => '0', 'profit' => '0'],
            'moneyWeek' => ['buy' => '0', 'sell' => '0', 'profit' => '0'],
            'moneyMonth' => ['buy' => '0', 'sell' => '0', 'profit' => '0'],
            'attention' => [],
        ];
    }

    /**
     * Full pack (customer dashboard). Prefer section builders on admin to spread CPU.
     *
     * @return array<string,mixed>
     */
    public function build(TenantScope $scope, string $tz = 'UTC'): array
    {
        try {
            return array_merge(
                self::empty(),
                $this->buildKpis($scope, $tz),
                $this->buildMoney($scope, $tz),
                $this->buildCharts($scope, $tz),
                $this->buildReports($scope, $tz),
            );
        } catch (\Throwable $e) {
            error_log('[ownswitch] dashboard metrics: ' . $e->getMessage());
            return self::empty();
        }
    }

    /**
     * Attempts / answered / ASR / spend / routing pill (no heavy route CDR scan).
     *
     * @return array<string,mixed>
     */
    public function buildKpis(TenantScope $scope, string $tz = 'UTC'): array
    {
        $out = [
            'window60' => self::empty()['window60'],
            'today' => self::empty()['today'],
            'trunk_groups' => $this->trunkGroupCount($scope),
            'attention' => [],
            'traffic_users' => 0,
            'traffic_sips' => 0,
        ];
        try {
            $tz = \Ownswitch\Support\Timezone::normalize($tz);
            // Today totals are report figures — read frozen summaries, not live CDRs.
            $out['today'] = $this->todayFromSummary($scope, $tz);
            if (!$this->tableExists('cdrs')) {
                $out['attention'] = $this->buildAttention($scope, []);
                return $out;
            }
            [$tw, $tp] = $scope->where('owned', 'c');
            $since60 = gmdate('Y-m-d H:i:s', time() - 3600);
            $window60 = $this->aggregate($tw, $tp, $since60);
            $window60['last_min'] = $this->countAttempts($tw, $tp, gmdate('Y-m-d H:i:s', time() - 60));
            $out['window60'] = $window60;
            $out['attention'] = $this->buildAttention($scope, $window60);
            $traffic = $this->trafficParticipants($tw, $tp, $since60);
            $out['traffic_users'] = $traffic['users'];
            $out['traffic_sips'] = $traffic['sips'];
        } catch (\Throwable $e) {
            error_log('[ownswitch] dashboard kpis: ' . $e->getMessage());
        }
        return $out;
    }

    /**
     * Distinct users / SIP peers that actually placed CDRs in the window (Calls flowing banner).
     *
     * @return array{users:int,sips:int}
     */
    private function trafficParticipants(string $tw, array $tp, string $sinceUtc): array
    {
        try {
            $st = $this->pdo->prepare(
                "SELECT COUNT(DISTINCT c.customer_id) AS users,
                        COUNT(DISTINCT c.sip_account_id) AS sips
                 FROM cdrs c
                 WHERE ({$tw}) AND c.setup_at >= ?
                   AND c.customer_id IS NOT NULL"
            );
            $st->execute([...$tp, $sinceUtc]);
            $r = $st->fetch(\PDO::FETCH_ASSOC) ?: [];
            return [
                'users' => (int) ($r['users'] ?? 0),
                'sips' => (int) ($r['sips'] ?? 0),
            ];
        } catch (\Throwable $e) {
            error_log('[ownswitch] traffic participants: ' . $e->getMessage());
            return ['users' => 0, 'sips' => 0];
        }
    }

    /**
     * Red attention items for the admin “Calls flowing” banner.
     * - Low ASR (last 1h) for any user with meaningful traffic
     * - Live caller whose available balance is under 10
     *
     * @param array<string,mixed> $window60
     * @return list<array{kind:string,level:string,title:string,body:string,href:string}>
     */
    public function buildAttention(TenantScope $scope, array $window60 = []): array
    {
        $items = [];
        $flags = new \Ownswitch\Services\Dashboard\AttentionAlertService($this->pdo);
        try {
            if ($flags->isEnabled('user_low_asr')) {
                foreach ($this->lowAsrUsers($scope) as $row) {
                    $items[] = [
                        'kind' => 'user_low_asr',
                        'level' => 'critical',
                        'title' => 'Low ASR for USER ' . $row['name'],
                        'body' => $row['asr'] . '% answered in the last hour ('
                            . $row['answered'] . '/' . $row['attempts'] . ' calls · ACD '
                            . $row['acd'] . 's). Check tariffs, CLI, and routing.',
                        'href' => '/reports/summary-day-user',
                        'entity_id' => (string) $row['id'],
                        'entity_label' => $row['name'],
                        'attempts' => $row['attempts'],
                        'answered' => $row['answered'],
                        'asr' => $row['asr'],
                        'acd' => $row['acd'],
                    ];
                }
            }
            if ($flags->isEnabled('asr_cooldown_block')) {
                foreach ($this->asrCooldownBlocks($scope) as $row) {
                    $blockMin = max(1, (int) ($row['block_min'] ?? 5));
                    $ip = (string) ($row['blocked_ip'] ?? '');
                    $items[] = [
                        'kind' => 'asr_cooldown_block',
                        'level' => 'critical',
                        'title' => 'ASR Cool-down: SIP ' . $row['username'],
                        'body' => 'Low ASR (' . $row['asr_pct'] . '% · ' . $row['attempts']
                            . ' attempts) — SIP user ' . $row['username'] . ' IP '
                            . ($ip !== '' ? $ip : 'unknown')
                            . ' is firewall-DENY’d for ' . $blockMin
                            . ' min (cool-down setting). IP unblocks automatically when the timer ends.',
                        'href' => '/settings/system-tools?tab=asr-cooldown',
                        'entity_id' => $row['username'],
                        'entity_label' => $row['username'],
                        'remaining_sec' => $row['remaining_sec'],
                        'until_unix' => $row['until_unix'],
                        'blocked_ip' => $ip,
                        'asr_pct' => $row['asr_pct'],
                        'block_min' => $blockMin,
                    ];
                }
            }
            if ($flags->isEnabled('user_low_acd')) {
                foreach ($this->lowAcdUsers($scope) as $row) {
                    $items[] = [
                        'kind' => 'user_low_acd',
                        'level' => 'critical',
                        'title' => 'Low ACD for USER ' . $row['name'],
                        'body' => 'Average talk ' . $row['acd'] . 's in the last hour ('
                            . $row['answered'] . ' answered · ASR ' . $row['asr']
                            . '%). Short connects often mean bad CLI, media, or destination quality.',
                        'href' => '/reports/summary-day-user',
                        'entity_id' => (string) $row['id'],
                        'entity_label' => $row['name'],
                        'attempts' => $row['attempts'],
                        'answered' => $row['answered'],
                        'asr' => $row['asr'],
                        'acd' => $row['acd'],
                    ];
                }
            }
            if ($flags->isEnabled('user_low_balance')) {
                foreach ($this->lowBalanceLiveCallers($scope) as $row) {
                    $items[] = [
                        'kind' => 'user_low_balance',
                        'level' => 'critical',
                        'title' => 'Low balance for USER ' . $row['name'],
                        'body' => 'On a live call with available balance '
                            . \Ownswitch\Services\Billing\RatingService::round($row['available'], 2)
                            . ' (under 10). Refill before calls are paused.',
                        'href' => '/billing/refill',
                    ];
                }
            }
            if ($flags->isEnabled('user_limit_drop')) {
                foreach ($this->userLimitDrops($scope) as $row) {
                    $items[] = [
                        'kind' => 'user_limit_drop',
                        'level' => 'critical',
                        'title' => 'Limit exceeded for USER ' . $row['name'],
                        'body' => $row['body'],
                        'href' => '/sip-users',
                    ];
                }
            }
            if ($flags->isEnabled('trunk_zero_asr')) {
                foreach ($this->zeroAsrTrunks($scope) as $row) {
                    $label = $row['name'];
                    $items[] = [
                        'kind' => 'trunk_zero_asr',
                        'level' => 'critical',
                        'title' => '0% ASR for Trunk ' . $label,
                        'body' => 'No answers in the last hour (' . $row['answered'] . '/' . $row['attempts']
                            . ' answered)' . ($row['carrier'] !== '' ? ' · carrier ' . $row['carrier'] : '')
                            . '. Check vendor / trunk health.',
                        'href' => '/trunks/' . $row['id'] . '/edit',
                        'entity_id' => (string) $row['id'],
                        'entity_label' => $label,
                        'attempts' => $row['attempts'],
                        'answered' => $row['answered'],
                        'asr' => '0.00',
                        'acd' => '0.0',
                    ];
                }
            }
            if ($flags->isEnabled('trunk_low_asr')) {
                foreach ($this->lowAsrTrunks($scope) as $row) {
                    $items[] = [
                        'kind' => 'trunk_low_asr',
                        'level' => 'critical',
                        'title' => 'Low ASR for Trunk ' . $row['name'],
                        'body' => $row['asr'] . '% answered in the last hour ('
                            . $row['answered'] . '/' . $row['attempts'] . ' calls · ACD '
                            . $row['acd'] . 's)'
                            . ($row['carrier'] !== '' ? ' · carrier ' . $row['carrier'] : '') . '.',
                        'href' => '/trunks/' . $row['id'] . '/edit',
                        'entity_id' => (string) $row['id'],
                        'entity_label' => $row['name'],
                        'attempts' => $row['attempts'],
                        'answered' => $row['answered'],
                        'asr' => $row['asr'],
                        'acd' => $row['acd'],
                    ];
                }
            }
            if ($flags->isEnabled('trunk_low_acd')) {
                foreach ($this->lowAcdTrunks($scope) as $row) {
                    $items[] = [
                        'kind' => 'trunk_low_acd',
                        'level' => 'critical',
                        'title' => 'Low ACD for Trunk ' . $row['name'],
                        'body' => 'Average talk ' . $row['acd'] . 's in the last hour ('
                            . $row['answered'] . ' answered · ASR ' . $row['asr'] . '%)'
                            . ($row['carrier'] !== '' ? ' · carrier ' . $row['carrier'] : '')
                            . '. Check vendor quality / media.',
                        'href' => '/trunks/' . $row['id'] . '/edit',
                        'entity_id' => (string) $row['id'],
                        'entity_label' => $row['name'],
                        'attempts' => $row['attempts'],
                        'answered' => $row['answered'],
                        'asr' => $row['asr'],
                        'acd' => $row['acd'],
                    ];
                }
            }
            if ($flags->isEnabled('trunk_limit_failover')) {
                foreach ($this->trunkLimitFailovers($scope) as $row) {
                    $items[] = [
                        'kind' => 'trunk_limit_failover',
                        'level' => 'warn',
                        'title' => 'Limit exceeded for Trunk ' . $row['name'],
                        'body' => $row['body'],
                        'href' => '/trunks/' . $row['id'] . '/edit',
                    ];
                }
            }
            if ($flags->isEnabled('trunk_priority')) {
                foreach ($this->trunkPriorityAttention($scope) as $row) {
                    $items[] = [
                        'kind' => 'trunk_priority',
                        'level' => 'warn',
                        'title' => 'Set priority for Trunk Group ' . $row['plan'],
                        'body' => $row['body'],
                        'href' => '/trunk-groups/' . $row['plan_id'] . '/edit',
                    ];
                }
            }
            if ($flags->isEnabled('sip_shared_ip')) {
                foreach ($this->sharedSipIpAttention($scope) as $row) {
                    $items[] = [
                        'kind' => 'sip_shared_ip',
                        'level' => 'warn',
                        'title' => 'Same IP on SIP users: ' . $row['ip'],
                        'body' => $row['body'],
                        'href' => '/sip-users',
                    ];
                }
            }
        } catch (\Throwable $e) {
            error_log('[ownswitch] dashboard attention: ' . $e->getMessage());
        }
        return array_slice($items, 0, 16);
    }

    /**
     * Active ASR cool-down firewall blocks (per SIP user).
     *
     * @return list<array{username:string,remaining_sec:int,until_unix:int,asr_pct:int,attempts:int,blocked_ip:?string,block_min:int}>
     */
    private function asrCooldownBlocks(TenantScope $scope): array
    {
        try {
            $cool = new \Ownswitch\Services\Dial\AsrCooldownService($this->pdo);
            $cfg = $cool->config();
            if (empty($cfg['enabled'])) {
                return [];
            }
            $blockMin = (int) ($cfg['block_min'] ?? 5);
            $blocks = $cool->listActiveBlocks();
            if ($blocks === []) {
                return [];
            }
            if (!$scope->isGlobal()) {
                [$sql, $params] = $scope->where('owned', 's');
                $st = $this->pdo->prepare(
                    "SELECT LOWER(username) AS u FROM sip_accounts s WHERE {$sql}"
                );
                $st->execute($params);
                $allowed = [];
                while ($u = $st->fetchColumn()) {
                    $allowed[strtolower((string) $u)] = true;
                }
                $blocks = array_values(array_filter(
                    $blocks,
                    static fn (array $b): bool => isset($allowed[strtolower((string) ($b['username'] ?? ''))])
                ));
            }
            $out = [];
            foreach ($blocks as $b) {
                $out[] = [
                    'username' => (string) ($b['username'] ?? ''),
                    'remaining_sec' => (int) ($b['remaining_sec'] ?? 0),
                    'until_unix' => (int) ($b['until_unix'] ?? 0),
                    'asr_pct' => (int) ($b['asr_pct'] ?? 0),
                    'attempts' => (int) ($b['attempts'] ?? 0),
                    'blocked_ip' => $b['blocked_ip'] ?? null,
                    'block_min' => $blockMin,
                ];
            }
            return $out;
        } catch (\Throwable $e) {
            error_log('[ownswitch] asrCooldownBlocks attention: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * IP-based SIP users that share the same Allowed IP.
     *
     * @return list<array{ip:string,body:string}>
     */
    private function sharedSipIpAttention(TenantScope $scope): array
    {
        try {
            $groups = (new \Ownswitch\Services\Sip\SharedSipIpService($this->pdo))->findShared($scope, 8);
        } catch (\Throwable) {
            return [];
        }
        $out = [];
        foreach ($groups as $g) {
            $users = array_slice($g['usernames'], 0, 6);
            $more = $g['count'] > count($users) ? (' +' . ($g['count'] - count($users)) . ' more') : '';
            $out[] = [
                'ip' => $g['ip'],
                'body' => 'IP ' . $g['ip'] . ' is used by ' . $g['count']
                    . ' SIP users (' . implode(', ', $users) . $more
                    . '). Dialled plan prefixes pick which account owns the call.',
            ];
        }
        return $out;
    }

    /**
     * Trunks with ASR under 30% (but above 0) in the last hour.
     *
     * @return list<array{id:int,name:string,carrier:string,attempts:int,answered:int,asr:string,acd:string}>
     */
    private function lowAsrTrunks(TenantScope $scope): array
    {
        if (!$scope->isGlobal() && !$scope->isStaff()) {
            return [];
        }
        if (!$this->tableExists('cdrs') || !$this->tableExists('carrier_trunks')) {
            return [];
        }
        $since = gmdate('Y-m-d H:i:s', time() - 3600);
        try {
            $hasCarriers = $this->tableExists('carriers');
            $sql = $hasCarriers
                ? "SELECT t.id, t.name, COALESCE(c.name, '') AS carrier,
                          COUNT(*) AS attempts,
                          SUM(CASE WHEN cdr.disposition = 'ANSWERED' AND cdr.duration_actual > 0 THEN 1 ELSE 0 END) AS answered,
                          COALESCE(SUM(CASE WHEN cdr.disposition = 'ANSWERED' AND cdr.duration_actual > 0 THEN cdr.duration_actual ELSE 0 END),0) AS seconds
                   FROM cdrs cdr
                   INNER JOIN carrier_trunks t ON t.id = cdr.carrier_trunk_id
                   LEFT JOIN carriers c ON c.id = t.carrier_id
                   WHERE cdr.setup_at >= ? AND cdr.carrier_trunk_id IS NOT NULL
                   GROUP BY t.id, t.name, c.name
                   HAVING attempts >= 5 AND answered > 0
                   ORDER BY answered / attempts ASC, attempts DESC
                   LIMIT 8"
                : "SELECT t.id, t.name, '' AS carrier,
                          COUNT(*) AS attempts,
                          SUM(CASE WHEN cdr.disposition = 'ANSWERED' AND cdr.duration_actual > 0 THEN 1 ELSE 0 END) AS answered,
                          COALESCE(SUM(CASE WHEN cdr.disposition = 'ANSWERED' AND cdr.duration_actual > 0 THEN cdr.duration_actual ELSE 0 END),0) AS seconds
                   FROM cdrs cdr
                   INNER JOIN carrier_trunks t ON t.id = cdr.carrier_trunk_id
                   WHERE cdr.setup_at >= ? AND cdr.carrier_trunk_id IS NOT NULL
                   GROUP BY t.id, t.name
                   HAVING attempts >= 5 AND answered > 0
                   ORDER BY answered / attempts ASC, attempts DESC
                   LIMIT 8";
            $st = $this->pdo->prepare($sql);
            $st->execute([$since]);
            $out = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
                $attempts = (int) ($r['attempts'] ?? 0);
                $answered = (int) ($r['answered'] ?? 0);
                $stats = AsrAcdService::compute($attempts, $answered, (int) ($r['seconds'] ?? 0));
                $asr = (float) $stats['asr'];
                if ($asr <= 0.0 || $asr >= 30.0) {
                    continue;
                }
                $out[] = [
                    'id' => (int) $r['id'],
                    'name' => (string) $r['name'],
                    'carrier' => trim((string) ($r['carrier'] ?? '')),
                    'attempts' => $attempts,
                    'answered' => $answered,
                    'asr' => $stats['asr'],
                    'acd' => $stats['acd'],
                ];
            }
            return $out;
        } catch (\Throwable $e) {
            error_log('[ownswitch] low ASR trunks: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * Trunks with answered ≥5 and ACD under 10s in the last hour.
     *
     * @return list<array{id:int,name:string,carrier:string,attempts:int,answered:int,asr:string,acd:string}>
     */
    private function lowAcdTrunks(TenantScope $scope): array
    {
        if (!$scope->isGlobal() && !$scope->isStaff()) {
            return [];
        }
        if (!$this->tableExists('cdrs') || !$this->tableExists('carrier_trunks')) {
            return [];
        }
        $since = gmdate('Y-m-d H:i:s', time() - 3600);
        try {
            $hasCarriers = $this->tableExists('carriers');
            $sql = $hasCarriers
                ? "SELECT t.id, t.name, COALESCE(c.name, '') AS carrier,
                          COUNT(*) AS attempts,
                          SUM(CASE WHEN cdr.disposition = 'ANSWERED' AND cdr.duration_actual > 0 THEN 1 ELSE 0 END) AS answered,
                          COALESCE(SUM(CASE WHEN cdr.disposition = 'ANSWERED' AND cdr.duration_actual > 0 THEN cdr.duration_actual ELSE 0 END),0) AS seconds
                   FROM cdrs cdr
                   INNER JOIN carrier_trunks t ON t.id = cdr.carrier_trunk_id
                   LEFT JOIN carriers c ON c.id = t.carrier_id
                   WHERE cdr.setup_at >= ? AND cdr.carrier_trunk_id IS NOT NULL
                   GROUP BY t.id, t.name, c.name
                   HAVING answered >= 5
                   ORDER BY (seconds / answered) ASC, answered DESC
                   LIMIT 8"
                : "SELECT t.id, t.name, '' AS carrier,
                          COUNT(*) AS attempts,
                          SUM(CASE WHEN cdr.disposition = 'ANSWERED' AND cdr.duration_actual > 0 THEN 1 ELSE 0 END) AS answered,
                          COALESCE(SUM(CASE WHEN cdr.disposition = 'ANSWERED' AND cdr.duration_actual > 0 THEN cdr.duration_actual ELSE 0 END),0) AS seconds
                   FROM cdrs cdr
                   INNER JOIN carrier_trunks t ON t.id = cdr.carrier_trunk_id
                   WHERE cdr.setup_at >= ? AND cdr.carrier_trunk_id IS NOT NULL
                   GROUP BY t.id, t.name
                   HAVING answered >= 5
                   ORDER BY (seconds / answered) ASC, answered DESC
                   LIMIT 8";
            $st = $this->pdo->prepare($sql);
            $st->execute([$since]);
            $out = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
                $attempts = (int) ($r['attempts'] ?? 0);
                $answered = (int) ($r['answered'] ?? 0);
                $stats = AsrAcdService::compute($attempts, $answered, (int) ($r['seconds'] ?? 0));
                if ((float) $stats['acd'] >= 10.0) {
                    continue;
                }
                $out[] = [
                    'id' => (int) $r['id'],
                    'name' => (string) $r['name'],
                    'carrier' => trim((string) ($r['carrier'] ?? '')),
                    'attempts' => $attempts,
                    'answered' => $answered,
                    'asr' => $stats['asr'],
                    'acd' => $stats['acd'],
                ];
            }
            return $out;
        } catch (\Throwable $e) {
            error_log('[ownswitch] low ACD trunks: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * Users / SIP accounts at or over CPS or concurrent limits (live).
     *
     * @return list<array{name:string,body:string}>
     */
    private function userLimitDrops(TenantScope $scope): array
    {
        if (!$scope->isGlobal() && !$scope->isStaff()) {
            return [];
        }
        if (!$this->tableExists('sip_accounts') || !$this->tableExists('customers')) {
            return [];
        }
        try {
            [$cw, $cp] = $scope->where('customer', 'cu');
            $st = $this->pdo->prepare(
                "SELECT s.username, cu.name AS user_name, s.max_channels, s.max_cps
                 FROM sip_accounts s
                 INNER JOIN customers cu ON cu.id = s.customer_id
                 WHERE s.status = 'active' AND ({$cw})
                 ORDER BY s.id DESC
                 LIMIT 80"
            );
            $st->execute($cp);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (\Throwable) {
            return [];
        }
        $limits = new \Ownswitch\Services\Dial\CallLimitService($this->pdo);
        $out = [];
        $seen = [];
        foreach ($rows as $r) {
            $username = strtolower(trim((string) ($r['username'] ?? '')));
            if ($username === '' || isset($seen[$username])) {
                continue;
            }
            $seen[$username] = true;
            $snap = $limits->snapshotSipUser($username);
            $parts = [];
            if (empty($snap['unlimited_cps']) && (int) $snap['max_cps'] >= 0 && (int) $snap['cps'] > (int) $snap['max_cps']) {
                $parts[] = 'CPS ' . (int) $snap['cps'] . '/' . (int) $snap['max_cps'];
            }
            if (empty($snap['unlimited_channels']) && (int) $snap['max_channels'] >= 0
                && (int) $snap['using'] >= (int) $snap['max_channels'] && (int) $snap['using'] > 0) {
                $parts[] = 'concurrent ' . (int) $snap['using'] . '/' . (int) $snap['max_channels'];
            }
            if ($parts === []) {
                continue;
            }
            $userName = trim((string) ($r['user_name'] ?? ''));
            if ($userName === '') {
                $userName = $username;
            }
            $out[] = [
                'name' => $userName,
                'body' => 'SIP ' . $username . ' exceeded ' . implode(' and ', $parts)
                    . ' — new calls may drop with congestion (503). Raise limits or reduce traffic.',
            ];
            if (count($out) >= 6) {
                break;
            }
        }
        return $out;
    }

    /**
     * Trunks at or over CPS / channel limits (live) — may trigger failover.
     *
     * @return list<array{id:int,name:string,body:string}>
     */
    private function trunkLimitFailovers(TenantScope $scope): array
    {
        if (!$scope->isGlobal() && !$scope->isStaff()) {
            return [];
        }
        if (!$this->tableExists('carrier_trunks')) {
            return [];
        }
        try {
            $rows = $this->pdo->query(
                "SELECT id, name, max_channels, max_cps FROM carrier_trunks
                 WHERE status = 'active' ORDER BY id DESC LIMIT 60"
            )->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (\Throwable) {
            return [];
        }
        $limits = new \Ownswitch\Services\Dial\CallLimitService($this->pdo);
        $out = [];
        foreach ($rows as $r) {
            $tid = (int) ($r['id'] ?? 0);
            if ($tid <= 0) {
                continue;
            }
            $snap = $limits->snapshotTrunk($tid);
            $parts = [];
            if (empty($snap['unlimited_cps']) && (int) $snap['max_cps'] >= 0 && (int) $snap['cps'] > (int) $snap['max_cps']) {
                $parts[] = 'CPS ' . (int) $snap['cps'] . '/' . (int) $snap['max_cps'];
            }
            if (empty($snap['unlimited_channels']) && (int) $snap['max_channels'] >= 0
                && (int) $snap['using'] >= (int) $snap['max_channels'] && (int) $snap['using'] > 0) {
                $parts[] = 'channels ' . (int) $snap['using'] . '/' . (int) $snap['max_channels'];
            }
            if ($parts === []) {
                continue;
            }
            $out[] = [
                'id' => $tid,
                'name' => (string) ($r['name'] ?? ('#' . $tid)),
                'body' => 'Exceeded ' . implode(' and ', $parts)
                    . ' — OpenSIPS may failover to the next trunk in the group. Raise trunk limits or reorder priority.',
            ];
            if (count($out) >= 6) {
                break;
            }
        }
        return $out;
    }

    /**
     * Active trunks with traffic but 0% ASR in the last hour.
     *
     * @return list<array{id:int,name:string,carrier:string,attempts:int,answered:int}>
     */
    private function zeroAsrTrunks(TenantScope $scope): array
    {
        if (!$scope->isGlobal() && !$scope->isStaff()) {
            return [];
        }
        if (!$this->tableExists('cdrs') || !$this->tableExists('carrier_trunks')) {
            return [];
        }
        $since = gmdate('Y-m-d H:i:s', time() - 3600);
        try {
            $hasCarriers = $this->tableExists('carriers');
            $sql = $hasCarriers
                ? "SELECT t.id, t.name, COALESCE(c.name, '') AS carrier,
                          COUNT(*) AS attempts,
                          SUM(CASE WHEN cdr.disposition = 'ANSWERED' AND cdr.duration_actual > 0 THEN 1 ELSE 0 END) AS answered
                   FROM cdrs cdr
                   INNER JOIN carrier_trunks t ON t.id = cdr.carrier_trunk_id
                   LEFT JOIN carriers c ON c.id = t.carrier_id
                   WHERE cdr.setup_at >= ? AND cdr.carrier_trunk_id IS NOT NULL
                   GROUP BY t.id, t.name, c.name
                   HAVING attempts >= 5 AND answered = 0
                   ORDER BY attempts DESC
                   LIMIT 8"
                : "SELECT t.id, t.name, '' AS carrier,
                          COUNT(*) AS attempts,
                          SUM(CASE WHEN cdr.disposition = 'ANSWERED' AND cdr.duration_actual > 0 THEN 1 ELSE 0 END) AS answered
                   FROM cdrs cdr
                   INNER JOIN carrier_trunks t ON t.id = cdr.carrier_trunk_id
                   WHERE cdr.setup_at >= ? AND cdr.carrier_trunk_id IS NOT NULL
                   GROUP BY t.id, t.name
                   HAVING attempts >= 5 AND answered = 0
                   ORDER BY attempts DESC
                   LIMIT 8";
            $st = $this->pdo->prepare($sql);
            $st->execute([$since]);
            $out = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
                $out[] = [
                    'id' => (int) $r['id'],
                    'name' => (string) $r['name'],
                    'carrier' => trim((string) ($r['carrier'] ?? '')),
                    'attempts' => (int) ($r['attempts'] ?? 0),
                    'answered' => (int) ($r['answered'] ?? 0),
                ];
            }
            return $out;
        } catch (\Throwable $e) {
            error_log('[ownswitch] zero ASR trunks: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * Trunk groups where a lower-priority trunk has clearly better ASR than an earlier one.
     *
     * @return list<array{plan_id:int,plan:string,body:string}>
     */
    private function trunkPriorityAttention(TenantScope $scope): array
    {
        if (!$scope->isGlobal() && !$scope->isStaff()) {
            return [];
        }
        if (!$this->tableExists('routing_plans') || !$this->tableExists('routing_rules') || !$this->tableExists('carrier_trunks')) {
            return [];
        }
        try {
            $plans = $this->pdo->query(
                "SELECT id, name FROM routing_plans ORDER BY name ASC LIMIT 40"
            )->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (\Throwable) {
            return [];
        }
        if ($plans === []) {
            return [];
        }
        $planIds = array_map(static fn ($p) => (int) $p['id'], $plans);
        $ph = implode(',', array_fill(0, count($planIds), '?'));
        try {
            $st = $this->pdo->prepare(
                "SELECT r.routing_plan_id, r.carrier_trunk_id, r.priority, t.name AS trunk_name
                 FROM routing_rules r
                 INNER JOIN carrier_trunks t ON t.id = r.carrier_trunk_id
                 WHERE r.routing_plan_id IN ({$ph}) AND r.prefix = '*' AND r.status = 'active'
                 ORDER BY r.routing_plan_id ASC, r.priority ASC, r.id ASC"
            );
            $st->execute($planIds);
            $members = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (\Throwable) {
            return [];
        }
        $byPlan = [];
        $trunkIds = [];
        foreach ($members as $m) {
            $pid = (int) $m['routing_plan_id'];
            $tid = (int) $m['carrier_trunk_id'];
            if ($tid <= 0) {
                continue;
            }
            $trunkIds[] = $tid;
            $byPlan[$pid][] = [
                'id' => $tid,
                'name' => (string) $m['trunk_name'],
            ];
        }
        $stats = [];
        try {
            $stats = (new \Ownswitch\Services\Routing\TrunkHourStatsService($this->pdo))
                ->window(60, $trunkIds === [] ? [] : array_values(array_unique($trunkIds)));
        } catch (\Throwable) {
            $stats = [];
        }
        $planName = [];
        foreach ($plans as $p) {
            $planName[(int) $p['id']] = (string) $p['name'];
        }
        $out = [];
        foreach ($byPlan as $pid => $steps) {
            if (count($steps) < 2) {
                continue;
            }
            $labeled = [];
            foreach ($steps as $i => $step) {
                $s = $stats[(string) $step['id']] ?? null;
                $attempts = is_array($s) ? (int) ($s['attempts'] ?? 0) : 0;
                $asr = is_array($s) ? (float) ($s['asr'] ?? 0) : 0.0;
                $labeled[] = [
                    'rank' => $i + 1,
                    'name' => $step['name'],
                    'attempts' => $attempts,
                    'asr' => $asr,
                ];
            }
            $usable = array_values(array_filter($labeled, static fn ($x) => $x['attempts'] >= 5));
            if (count($usable) < 2) {
                continue;
            }
            $worstFirst = null;
            foreach ($usable as $a) {
                foreach ($usable as $b) {
                    if ($b['rank'] <= $a['rank']) {
                        continue;
                    }
                    // Later trunk clearly outperforms an earlier one.
                    if (($b['asr'] - $a['asr']) >= 15.0) {
                        if ($worstFirst === null || $a['rank'] < $worstFirst['early']['rank']) {
                            $worstFirst = ['early' => $a, 'later' => $b];
                        }
                    }
                }
            }
            if ($worstFirst === null) {
                continue;
            }
            $bits = [];
            foreach ($labeled as $x) {
                $ord = match ($x['rank']) {
                    1 => '1st',
                    2 => '2nd',
                    3 => '3rd',
                    default => $x['rank'] . 'th',
                };
                $bits[] = $ord . ' ' . $x['name'] . ' '
                    . ($x['attempts'] > 0 ? (number_format($x['asr'], 0) . '% ASR') : 'no traffic');
            }
            $out[] = [
                'plan_id' => (int) $pid,
                'plan' => $planName[(int) $pid] ?? ('Group #' . $pid),
                'body' => implode(' · ', $bits)
                    . '. Later trunk outperforms earlier priority — review failover order.',
            ];
        }
        return array_slice($out, 0, 6);
    }

    /**
     * Users with ≥5 attempts in 60 min and ASR under 30%.
     *
     * @return list<array{id:int,name:string,attempts:int,answered:int,asr:string,acd:string}>
     */
    private function lowAsrUsers(TenantScope $scope): array
    {
        if (!$this->tableExists('cdrs') || !$this->tableExists('customers')) {
            return [];
        }
        [$cw, $cp] = $scope->where('customer', 'cu');
        $since = gmdate('Y-m-d H:i:s', time() - 3600);
        $sql = "SELECT cu.id, cu.name,
                       COUNT(*) AS attempts,
                       SUM(CASE WHEN c.disposition = 'ANSWERED' AND c.duration_actual > 0 THEN 1 ELSE 0 END) AS answered,
                       COALESCE(SUM(CASE WHEN c.disposition = 'ANSWERED' AND c.duration_actual > 0 THEN c.duration_actual ELSE 0 END),0) AS seconds
                FROM cdrs c
                INNER JOIN customers cu ON cu.id = c.customer_id
                WHERE c.setup_at >= ? AND c.customer_id IS NOT NULL AND ({$cw})
                GROUP BY cu.id, cu.name
                HAVING attempts >= 5
                ORDER BY answered / attempts ASC, attempts DESC
                LIMIT 12";
        $st = $this->pdo->prepare($sql);
        $st->execute(array_merge([$since], $cp));
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            $attempts = (int) ($r['attempts'] ?? 0);
            $answered = (int) ($r['answered'] ?? 0);
            $stats = AsrAcdService::compute($attempts, $answered, (int) ($r['seconds'] ?? 0));
            if ((float) $stats['asr'] >= 30.0) {
                continue;
            }
            $out[] = [
                'id' => (int) $r['id'],
                'name' => (string) $r['name'],
                'attempts' => $attempts,
                'answered' => $answered,
                'asr' => $stats['asr'],
                'acd' => $stats['acd'],
            ];
        }
        return $out;
    }

    /**
     * Users with answered ≥5 and ACD under 10s in the last hour.
     *
     * @return list<array{id:int,name:string,attempts:int,answered:int,asr:string,acd:string}>
     */
    private function lowAcdUsers(TenantScope $scope): array
    {
        if (!$this->tableExists('cdrs') || !$this->tableExists('customers')) {
            return [];
        }
        [$cw, $cp] = $scope->where('customer', 'cu');
        $since = gmdate('Y-m-d H:i:s', time() - 3600);
        $sql = "SELECT cu.id, cu.name,
                       COUNT(*) AS attempts,
                       SUM(CASE WHEN c.disposition = 'ANSWERED' AND c.duration_actual > 0 THEN 1 ELSE 0 END) AS answered,
                       COALESCE(SUM(CASE WHEN c.disposition = 'ANSWERED' AND c.duration_actual > 0 THEN c.duration_actual ELSE 0 END),0) AS seconds
                FROM cdrs c
                INNER JOIN customers cu ON cu.id = c.customer_id
                WHERE c.setup_at >= ? AND c.customer_id IS NOT NULL AND ({$cw})
                GROUP BY cu.id, cu.name
                HAVING answered >= 5
                ORDER BY (seconds / answered) ASC, answered DESC
                LIMIT 12";
        try {
            $st = $this->pdo->prepare($sql);
            $st->execute(array_merge([$since], $cp));
            $out = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
                $attempts = (int) ($r['attempts'] ?? 0);
                $answered = (int) ($r['answered'] ?? 0);
                $stats = AsrAcdService::compute($attempts, $answered, (int) ($r['seconds'] ?? 0));
                if ((float) $stats['acd'] >= 10.0) {
                    continue;
                }
                $out[] = [
                    'id' => (int) $r['id'],
                    'name' => (string) $r['name'],
                    'attempts' => $attempts,
                    'answered' => $answered,
                    'asr' => $stats['asr'],
                    'acd' => $stats['acd'],
                ];
            }
            return $out;
        } catch (\Throwable $e) {
            error_log('[ownswitch] low ACD users: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * Live dialog SIP users whose customer available credit is under 10 (prepaid).
     *
     * @return list<array{id:int,name:string,available:string}>
     */
    private function lowBalanceLiveCallers(TenantScope $scope): array
    {
        if (!$this->tableExists('sip_accounts') || !$this->tableExists('customers') || !$this->tableExists('balances')) {
            return [];
        }
        $usernames = $this->liveSipUsernames();
        if ($usernames === []) {
            return [];
        }
        $ph = implode(',', array_fill(0, count($usernames), '?'));
        [$cw, $cp] = $scope->where('customer', 'cu');
        $sql = "SELECT cu.id, cu.name, cu.billing_mode, cu.credit_limit, cu.reserve_balance,
                       COALESCE(b.balance, 0) AS balance, COALESCE(b.reserved, 0) AS reserved
                FROM sip_accounts s
                INNER JOIN customers cu ON cu.id = s.customer_id
                LEFT JOIN balances b ON b.customer_id = cu.id
                WHERE s.username IN ({$ph}) AND ({$cw})
                GROUP BY cu.id, cu.name, cu.billing_mode, cu.credit_limit, cu.reserve_balance, b.balance, b.reserved
                LIMIT 40";
        $st = $this->pdo->prepare($sql);
        $st->execute(array_merge($usernames, $cp));
        $out = [];
        $seen = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            $id = (int) $r['id'];
            if (isset($seen[$id])) {
                continue;
            }
            $mode = strtolower(trim((string) ($r['billing_mode'] ?? 'prepaid')));
            if ($mode === 'postpaid') {
                continue;
            }
            $avail = \Ownswitch\Services\Billing\LedgerService::computeAvailable(
                (string) ($r['balance'] ?? '0'),
                (string) ($r['reserved'] ?? '0'),
                (string) ($r['credit_limit'] ?? '0'),
                (string) ($r['reserve_balance'] ?? '0')
            );
            if (bccomp($avail, '10', 6) >= 0) {
                continue;
            }
            $seen[$id] = true;
            $out[] = [
                'id' => $id,
                'name' => (string) $r['name'],
                'available' => $avail,
            ];
        }
        return $out;
    }

    /** @return list<string> */
    private function liveSipUsernames(): array
    {
        try {
            $prov = \Ownswitch\Integrations\OpenSIPS\OpensipsProvisioner::fromConfig();
            if (!$prov->enabled()) {
                return [];
            }
            $names = [];
            foreach ($prov->listDialogs() as $d) {
                if (!is_array($d)) {
                    continue;
                }
                $u = $this->dialogSipUsername($d);
                if ($u !== '') {
                    $names[strtolower($u)] = $u;
                }
            }
            return array_values($names);
        } catch (\Throwable $e) {
            error_log('[ownswitch] live sip usernames: ' . $e->getMessage());
            return [];
        }
    }

    /** @param array<string,mixed> $d */
    private function dialogSipUsername(array $d): string
    {
        $vals = $d['values'] ?? $d['context']['values'] ?? null;
        if (is_array($vals)) {
            foreach ($vals as $item) {
                if (!is_array($item)) {
                    continue;
                }
                if (isset($item['os_src']) && is_scalar($item['os_src'])) {
                    $u = trim((string) $item['os_src']);
                    if ($u !== '' && !preg_match('/^[+]?[0-9]{8,30}$/', $u)) {
                        return $u;
                    }
                }
            }
        }
        foreach (['os_src', 'from_user', 'caller'] as $k) {
            if (!empty($d[$k]) && is_scalar($d[$k])) {
                $u = trim((string) $d[$k]);
                if ($u !== '' && !preg_match('/^[+]?[0-9]{8,30}$/', $u)) {
                    return $u;
                }
            }
        }
        $from = (string) ($d['from_uri'] ?? $d['From'] ?? $d['from'] ?? '');
        if ($from !== '' && preg_match('#sip:([^@;>/]+)#i', $from, $m)) {
            $u = trim($m[1]);
            if ($u !== '' && !preg_match('/^[+]?[0-9]{8,30}$/', $u)) {
                return $u;
            }
        }
        return '';
    }

    /**
     * Buying / selling / profit for today, week, month.
     *
     * @return array<string,mixed>
     */
    public function buildMoney(TenantScope $scope, string $tz = 'UTC'): array
    {
        $out = [
            'moneyToday' => ['buy' => '0', 'sell' => '0', 'profit' => '0'],
            'moneyWeek' => ['buy' => '0', 'sell' => '0', 'profit' => '0'],
            'moneyMonth' => ['buy' => '0', 'sell' => '0', 'profit' => '0'],
        ];
        try {
            $tz = \Ownswitch\Support\Timezone::normalize($tz);
            $todayYmd = \Ownswitch\Support\Timezone::today($tz);
            // Prefer report summaries so money survives CDR delete.
            [$t0, $t1] = $this->summaryDayRange($todayYmd, $todayYmd, $tz);
            $out['moneyToday'] = $this->moneyFromSummary($scope, $t0, $t1);
            $weekStartYmd = (new \DateTimeImmutable('now', new \DateTimeZone($tz)))
                ->modify('monday this week')->format('Y-m-d');
            [$w0, $w1] = $this->summaryDayRange($weekStartYmd, $todayYmd, $tz);
            $out['moneyWeek'] = $this->moneyFromSummary($scope, $w0, $w1);
            $monthStartYmd = (new \DateTimeImmutable('now', new \DateTimeZone($tz)))
                ->modify('first day of this month')->format('Y-m-d');
            [$m0, $m1] = $this->summaryDayRange($monthStartYmd, $todayYmd, $tz);
            $out['moneyMonth'] = $this->moneyFromSummary($scope, $m0, $m1);
            // Money widgets never fall back to live CDR scans.
        } catch (\Throwable $e) {
            error_log('[ownswitch] dashboard money pack: ' . $e->getMessage());
        }
        return $out;
    }

    /**
     * Traffic bars + failed-24h only (fast). Kept separate from heavy routing scan.
     *
     * @return array<string,mixed>
     */
    public function buildCharts(TenantScope $scope, string $tz = 'UTC'): array
    {
        $out = [
            'traffic60' => [],
            'failed24' => ['total' => 0, 'attempts' => 0, 'pct' => '0', 'reasons' => []],
            'peakPerMin' => 0,
        ];
        try {
            $out['failed24'] = $this->failedFromSummary($scope, $tz);
            // Last-60-minute bars are live traffic, same window as the Calls flowing banner.
            if (!$this->tableExists('cdrs')) {
                return $out;
            }
            [$tw, $tp] = $scope->where('owned', 'c');
            $since60 = gmdate('Y-m-d H:i:s', time() - 3600);
            $traffic60 = $this->trafficBuckets($tw, $tp, $since60);
            $peakPerMin = 0;
            foreach ($traffic60 as $b) {
                $peakPerMin = max($peakPerMin, (int) $b['answered'] + (int) $b['failed']);
            }
            $out['traffic60'] = $traffic60;
            $out['peakPerMin'] = $peakPerMin;
        } catch (\Throwable $e) {
            error_log('[ownswitch] dashboard charts: ' . $e->getMessage());
        }
        return $out;
    }

    /**
     * Routing detail, daily usage, pace.
     * Daily usage / ASR / spend prefer cdr_summary_* so totals survive CDR delete.
     *
     * @return array<string,mixed>
     */
    public function buildReports(TenantScope $scope, string $tz = 'UTC'): array
    {
        $out = [
            'yesterday_pace' => '0',
            'asr7' => '0',
            'spend30' => '0',
            'lastCdrAt' => null,
            'daily7' => [],
            'failed24' => ['total' => 0, 'attempts' => 0, 'pct' => '0', 'reasons' => []],
            'routes' => [],
            'today' => self::empty()['today'],
            'window60' => self::empty()['window60'],
        ];
        try {
            $tz = \Ownswitch\Support\Timezone::normalize($tz);
            $todayYmd = \Ownswitch\Support\Timezone::today($tz);
            $yYmd = \Ownswitch\Support\Timezone::daysAgo($tz, 1);
            $from7 = \Ownswitch\Support\Timezone::daysAgo($tz, 6);
            $from30 = \Ownswitch\Support\Timezone::daysAgo($tz, 29);
            [$storeFrom7, $storeTo7] = $this->summaryDayRange($from7, $todayYmd, $tz);
            [$storeFrom30, $storeTo30] = $this->summaryDayRange($from30, $todayYmd, $tz);
            [$storeY, $storeYTo] = $this->summaryDayRange($yYmd, $yYmd, $tz);

            // Prefer frozen report summaries (survive CDR purge). Always aim for 7 rows.
            $out['daily7'] = $this->buildDaily7($scope, $tz, $from7, $todayYmd);
            $sum7 = $this->summaryTotals($scope, $storeFrom7, $storeTo7);
            $out['asr7'] = (string) ($sum7['asr'] ?? '0');
            $out['spend30'] = $this->summaryTotals($scope, $storeFrom30, $storeTo30)['spend'];
            $out['yesterday_pace'] = $this->summaryTotals($scope, $storeY, $storeYTo)['spend'];

            $out['routes'] = $this->routeHealth($scope);
            $out['today'] = $this->todayFromSummary($scope, $tz);
            $out['failed24'] = $this->failedFromSummary($scope, $tz);

            // Last-CDR freshness is a live signal next to the 60-minute banner.
            if ($this->tableExists('cdrs')) {
                [$tw, $tp] = $scope->where('owned', 'c');
                $out['lastCdrAt'] = $this->lastCdrAt($tw, $tp);
            }
        } catch (\Throwable $e) {
            error_log('[ownswitch] dashboard reports: ' . $e->getMessage());
        }
        return $out;
    }

    /** @return array{attempts:int,answered:int,seconds:int,spend:string,asr:string,acd:string} */
    private function aggregate(string $tw, array $tp, string $from, ?string $to = null): array
    {
        $sql = "SELECT COUNT(*) AS attempts,
            SUM(CASE WHEN c.disposition = 'ANSWERED' AND c.duration_actual > 0 THEN 1 ELSE 0 END) AS answered,
            COALESCE(SUM(CASE WHEN c.disposition = 'ANSWERED' THEN c.duration_actual ELSE 0 END),0) AS seconds,
            COALESCE(SUM(c.customer_charge),0) AS spend
            FROM cdrs c WHERE ({$tw}) AND c.setup_at >= ?";
        $params = [...$tp, $from];
        if ($to !== null) {
            $sql .= ' AND c.setup_at < ?';
            $params[] = $to;
        }
        $st = $this->pdo->prepare($sql);
        $st->execute($params);
        $r = $st->fetch(PDO::FETCH_ASSOC) ?: [];
        $stats = AsrAcdService::compute((int) ($r['attempts'] ?? 0), (int) ($r['answered'] ?? 0), (int) ($r['seconds'] ?? 0));
        return $stats + ['spend' => (string) ($r['spend'] ?? '0')];
    }

    /** @return array{buy:string,sell:string,profit:string} */
    private function money(string $tw, array $tp, string $from, ?string $to = null): array
    {
        $zero = ['buy' => '0', 'sell' => '0', 'profit' => '0'];
        try {
            $sql = "SELECT COALESCE(SUM(c.carrier_cost),0) AS buy,
                    COALESCE(SUM(c.customer_charge),0) AS sell,
                    COALESCE(SUM(c.gross_margin),0) AS profit
                    FROM cdrs c WHERE ({$tw}) AND c.setup_at >= ?";
            $params = [...$tp, $from];
            if ($to !== null) {
                $sql .= ' AND c.setup_at < ?';
                $params[] = $to;
            }
            $st = $this->pdo->prepare($sql);
            $st->execute($params);
            $r = $st->fetch(PDO::FETCH_ASSOC) ?: [];
            return [
                'buy' => (string) ($r['buy'] ?? '0'),
                'sell' => (string) ($r['sell'] ?? '0'),
                'profit' => (string) ($r['profit'] ?? '0'),
            ];
        } catch (\Throwable $e) {
            error_log('[ownswitch] dashboard money: ' . $e->getMessage());
            return $zero;
        }
    }

    /** @return array{buy:string,sell:string,profit:string} */
    private function moneyFromSummary(TenantScope $scope, string $fromYmd, string $toYmd): array
    {
        $zero = ['buy' => '0', 'sell' => '0', 'profit' => '0'];
        try {
            [$table, $tenantSql, $tenantParams] = $this->summaryTable($scope);
            if (!$this->tableExists($table)) {
                return $zero;
            }
            $st = $this->pdo->prepare(
                "SELECT COALESCE(SUM(s.buy),0) AS buy,
                    COALESCE(SUM(s.sell),0) AS sell,
                    COALESCE(SUM(s.profit),0) AS profit
                 FROM {$table} s
                 WHERE ({$tenantSql}) AND s.day >= ? AND s.day <= ?"
            );
            $st->execute([...$tenantParams, $fromYmd, $toYmd]);
            $r = $st->fetch(PDO::FETCH_ASSOC) ?: [];
            return [
                'buy' => (string) ($r['buy'] ?? '0'),
                'sell' => (string) ($r['sell'] ?? '0'),
                'profit' => (string) ($r['profit'] ?? '0'),
            ];
        } catch (\Throwable $e) {
            error_log('[ownswitch] moneyFromSummary: ' . $e->getMessage());
            return $zero;
        }
    }

    private function countAttempts(string $tw, array $tp, string $from): int
    {
        $st = $this->pdo->prepare("SELECT COUNT(*) FROM cdrs c WHERE ({$tw}) AND c.setup_at >= ?");
        $st->execute([...$tp, $from]);
        return (int) $st->fetchColumn();
    }

    private function lastCdrAt(string $tw, array $tp): ?string
    {
        try {
            $st = $this->pdo->prepare("SELECT MAX(c.setup_at) FROM cdrs c WHERE ({$tw})");
            $st->execute($tp);
            $v = $st->fetchColumn();
            return $v ? (string) $v : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /** @return list<array{minute:string,answered:int,failed:int}> */
    private function trafficBuckets(string $tw, array $tp, string $from): array
    {
        try {
            $st = $this->pdo->prepare(
                "SELECT DATE_FORMAT(c.setup_at, '%Y-%m-%d %H:%i') AS bucket,
                    DATE_FORMAT(c.setup_at, '%H:%i') AS minute,
                    SUM(CASE WHEN c.disposition = 'ANSWERED' AND c.duration_actual > 0 THEN 1 ELSE 0 END) AS answered,
                    SUM(CASE WHEN NOT (c.disposition = 'ANSWERED' AND c.duration_actual > 0) THEN 1 ELSE 0 END) AS failed
                 FROM cdrs c WHERE ({$tw}) AND c.setup_at >= ?
                 GROUP BY bucket, minute
                 ORDER BY bucket ASC"
            );
            $st->execute([...$tp, $from]);
            $rows = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
                $rows[] = [
                    'minute' => (string) $r['minute'],
                    'answered' => (int) $r['answered'],
                    'failed' => (int) $r['failed'],
                ];
            }
            // Keep last 60 populated minutes (chart always has real activity when CDRs exist).
            if (count($rows) > 60) {
                $rows = array_slice($rows, -60);
            }
            return $rows;
        } catch (\Throwable $e) {
            error_log('[ownswitch] trafficBuckets: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * Build the dashboard “Daily usage · last 7 days” rows.
     *
     * 1) Prefer a 7-day calendar skeleton filled from report summaries + CDR backfill.
     * 2) If the calendar window only has ≤1 non-empty day (sparse/locked rollups after CDR
     *    purge), fall back to the latest up-to-7 days that already exist in cdr_summary_*.
     *
     * @return list<array{day:string,attempts:int,answered:int,minutes:float,cost:string,asr:string}>
     */
    private function buildDaily7(TenantScope $scope, string $viewerTz, string $fromYmd, string $toYmd): array
    {
        $calendar = $this->daily7Calendar($scope, $viewerTz, $fromYmd, $toYmd);
        $nonEmpty = 0;
        foreach ($calendar as $row) {
            if ((int) ($row['attempts'] ?? 0) > 0) {
                $nonEmpty++;
            }
        }
        if ($nonEmpty > 1) {
            return $calendar;
        }

        // Sparse calendar window — show the latest summary days that Reports already has.
        [$storeFrom, $storeTo] = $this->summaryDayRange($fromYmd, $toYmd, $viewerTz);
        // Look far enough back that purged-CDR frozen days still appear (Reports → Summary per Day).
        $lookbackFrom = (new \DateTimeImmutable($storeTo))->modify('-366 days')->format('Y-m-d');
        $hist = $this->dailyUsageFromSummary($scope, $lookbackFrom, $storeTo, 7);
        if ($hist !== []) {
            return $hist;
        }

        return $calendar;
    }

    /**
     * Seven local calendar days (newest first), filled from summaries then live CDRs.
     *
     * @return list<array{day:string,attempts:int,answered:int,minutes:float,cost:string,asr:string}>
     */
    private function daily7Calendar(TenantScope $scope, string $viewerTz, string $fromYmd, string $toYmd): array
    {
        $days = [];
        try {
            $zone = new \DateTimeZone(\Ownswitch\Support\Timezone::normalize($viewerTz));
            $cursor = \DateTimeImmutable::createFromFormat('!Y-m-d', $fromYmd, $zone)
                ?: new \DateTimeImmutable('today', $zone);
            $end = \DateTimeImmutable::createFromFormat('!Y-m-d', $toYmd, $zone) ?: $cursor;
            while ($cursor <= $end) {
                $ymd = $cursor->format('Y-m-d');
                $days[$ymd] = [
                    'day' => $ymd,
                    'attempts' => 0,
                    'answered' => 0,
                    'minutes' => 0.0,
                    'cost' => '0',
                    'asr' => '0',
                    'acd' => '0.0',
                ];
                $cursor = $cursor->modify('+1 day');
            }
        } catch (\Throwable) {
            return [];
        }

        [$storeFrom, $storeTo] = $this->summaryDayRange($fromYmd, $toYmd, $viewerTz);
        foreach ($this->dailyUsageFromSummary($scope, $storeFrom, $storeTo, 14) as $row) {
            $d = (string) ($row['day'] ?? '');
            if (isset($days[$d])) {
                $days[$d] = $row;
            }
        }

        // Empty days stay zero. Daily usage is report summary data, not a live CDR backfill.

        return array_values(array_reverse($days));
    }

    /**
     * Daily usage from frozen cdr_summary_* (same source as Reports → Summary per Day).
     *
     * @return list<array{day:string,attempts:int,answered:int,minutes:float,cost:string,asr:string}>
     */
    private function dailyUsageFromSummary(TenantScope $scope, string $fromYmd, string $toYmd, int $limit = 7): array
    {
        try {
            if (!$this->tableExists('cdr_summary_day') && !$this->tableExists('cdr_summary_day_user')) {
                return [];
            }
            [$table, $tenantSql, $tenantParams] = $this->summaryTable($scope);
            if (!$this->tableExists($table)) {
                return [];
            }
            $limit = max(1, min(31, $limit));
            $st = $this->pdo->prepare(
                "SELECT s.day AS day,
                    COALESCE(SUM(s.calls),0) AS attempts,
                    COALESCE(SUM(s.answered),0) AS answered,
                    COALESCE(SUM(s.session_time),0) AS session_s,
                    COALESCE(SUM(s.sell),0) AS cost
                 FROM {$table} s
                 WHERE ({$tenantSql}) AND s.day >= ? AND s.day <= ?
                 GROUP BY s.day
                 ORDER BY s.day DESC
                 LIMIT {$limit}"
            );
            $st->execute([...$tenantParams, $fromYmd, $toYmd]);
            $out = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
                $a = (int) $r['attempts'];
                $n = (int) $r['answered'];
                $stats = AsrAcdService::compute($a, $n, (int) $r['session_s']);
                $out[] = [
                    'day' => (string) $r['day'],
                    'attempts' => $a,
                    'answered' => $n,
                    'minutes' => round(((int) $r['session_s']) / 60, 1),
                    'cost' => (string) $r['cost'],
                    'asr' => $stats['asr'],
                    'acd' => $stats['acd'],
                ];
            }
            return $out;
        } catch (\Throwable $e) {
            error_log('[ownswitch] dailyUsageFromSummary: ' . $e->getMessage());
            return [];
        }
    }

    /** Map a viewer-local Y-m-d range onto cdr_summary_* day buckets (rollup TZ).
     * @return array{0:string,1:string}
     */
    private function summaryDayRange(string $fromYmd, string $toYmd, string $viewerTz): array
    {
        return \Ownswitch\Support\Timezone::overlappingYmdRange(
            $fromYmd,
            $toYmd,
            $viewerTz,
            $this->storageTimezone()
        );
    }

    private function storageTimezone(): string
    {
        try {
            $st = $this->pdo->prepare('SELECT v FROM cdr_summary_meta WHERE k = ? LIMIT 1');
            $st->execute(['rollup_tz']);
            $v = trim((string) ($st->fetchColumn() ?: ''));
            if ($v !== '') {
                return \Ownswitch\Support\Timezone::normalize($v);
            }
        } catch (\Throwable) {
        }
        return \Ownswitch\Support\Timezone::systemDefault();
    }

    /** @return array{attempts:int,answered:int,seconds:int,spend:string,asr:string,acd:string} */
    private function todayFromSummary(TenantScope $scope, string $tz): array
    {
        $todayYmd = \Ownswitch\Support\Timezone::today($tz);
        [$from, $to] = $this->summaryDayRange($todayYmd, $todayYmd, $tz);
        return $this->summaryTotals($scope, $from, $to);
    }

    /**
     * Failed totals from report summaries (today + yesterday storage days).
     * Reason rows come from cdr_summary_day_sip so this widget does not scan cdrs.
     *
     * @return array{total:int,attempts:int,pct:string,reasons:list<array{label:string,count:int,pct:float}>}
     */
    private function failedFromSummary(TenantScope $scope, string $tz): array
    {
        $empty = ['total' => 0, 'attempts' => 0, 'pct' => '0', 'reasons' => []];
        try {
            $tz = \Ownswitch\Support\Timezone::normalize($tz);
            $todayYmd = \Ownswitch\Support\Timezone::today($tz);
            $yYmd = \Ownswitch\Support\Timezone::daysAgo($tz, 1);
            [$from, $to] = $this->summaryDayRange($yYmd, $todayYmd, $tz);
            [$table, $tenantSql, $tenantParams] = $this->summaryTable($scope);
            if (!$this->tableExists($table)) {
                return $empty;
            }
            $st = $this->pdo->prepare(
                "SELECT COALESCE(SUM(s.calls),0) AS attempts,
                        COALESCE(SUM(s.failed),0) AS failed
                 FROM {$table} s
                 WHERE ({$tenantSql}) AND s.day >= ? AND s.day <= ?"
            );
            $st->execute([...$tenantParams, $from, $to]);
            $r = $st->fetch(PDO::FETCH_ASSOC) ?: [];
            $attempts = (int) ($r['attempts'] ?? 0);
            $failed = (int) ($r['failed'] ?? 0);
            $reasons = $this->failedReasonsFromSipSummary($scope, $from, $to, $failed);
            $failPct = $attempts > 0
                ? \Ownswitch\Services\Billing\RatingService::round(
                    bcdiv(bcmul((string) $failed, '100', 8), (string) $attempts, 8),
                    0
                )
                : '0';
            return [
                'total' => $failed,
                'attempts' => $attempts,
                'pct' => $failPct,
                'reasons' => $reasons,
            ];
        } catch (\Throwable $e) {
            error_log('[ownswitch] failedFromSummary: ' . $e->getMessage());
            return $empty;
        }
    }

    /**
     * @return list<array{label:string,count:int,pct:float}>
     */
    private function failedReasonsFromSipSummary(TenantScope $scope, string $from, string $to, int $failed): array
    {
        if (!$this->tableExists('cdr_summary_day_sip') || $failed <= 0) {
            return [];
        }
        try {
            [$tenantSql, $tenantParams] = $this->sipSummaryTenant($scope);
            $st = $this->pdo->prepare(
                "SELECT s.sip_code AS code, COALESCE(SUM(s.calls),0) AS cnt
                 FROM cdr_summary_day_sip s
                 WHERE ({$tenantSql}) AND s.day >= ? AND s.day <= ? AND s.sip_code <> 200
                 GROUP BY s.sip_code
                 ORDER BY cnt DESC
                 LIMIT 6"
            );
            $st->execute([...$tenantParams, $from, $to]);
            $reasons = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
                $code = (int) ($row['code'] ?? 0);
                $c = (int) ($row['cnt'] ?? 0);
                if ($c <= 0) {
                    continue;
                }
                $reasons[] = [
                    'label' => $this->sipFailLabel($code),
                    'count' => $c,
                    'pct' => round(100 * $c / $failed, 1),
                ];
            }
            return $reasons;
        } catch (\Throwable $e) {
            error_log('[ownswitch] failedReasonsFromSipSummary: ' . $e->getMessage());
            return [];
        }
    }

    /** @return array{0:string,1:list<mixed>} */
    private function sipSummaryTenant(TenantScope $scope): array
    {
        if ($scope->isGlobal()) {
            return ['1 = 1', []];
        }
        if ($scope->customerId !== null && ($scope->isCustomerRole() || $scope->role === 'reporter')) {
            return ['s.customer_id = ?', [$scope->customerId]];
        }
        if ($scope->resellerId !== null && ($scope->role === 'reseller' || $scope->role === 'reporter')) {
            return ['s.reseller_id = ?', [$scope->resellerId]];
        }
        return ['1 = 0', []];
    }

    private function sipFailLabel(int $code): string
    {
        return match ($code) {
            486, 600 => 'Busy',
            480, 408 => 'No answer',
            487 => 'Cancelled',
            404, 484 => 'Not found',
            503 => 'Unavailable',
            0 => 'Rejected before carrier',
            default => 'SIP ' . $code,
        };
    }

    /**
     * Aggregate attempts/ASR/spend from summary tables for a local Y-m-d range.
     *
     * @return array{attempts:int,answered:int,seconds:int,spend:string,asr:string,acd:string,last_min?:int}
     */
    private function summaryTotals(TenantScope $scope, string $fromYmd, string $toYmd): array
    {
        $empty = AsrAcdService::compute(0, 0, 0) + ['spend' => '0'];
        try {
            [$table, $tenantSql, $tenantParams] = $this->summaryTable($scope);
            if (!$this->tableExists($table)) {
                return $empty;
            }
            $st = $this->pdo->prepare(
                "SELECT COALESCE(SUM(s.calls),0) AS attempts,
                    COALESCE(SUM(s.answered),0) AS answered,
                    COALESCE(SUM(s.session_time),0) AS seconds,
                    COALESCE(SUM(s.sell),0) AS spend
                 FROM {$table} s
                 WHERE ({$tenantSql}) AND s.day >= ? AND s.day <= ?"
            );
            $st->execute([...$tenantParams, $fromYmd, $toYmd]);
            $r = $st->fetch(PDO::FETCH_ASSOC) ?: [];
            $stats = AsrAcdService::compute((int) ($r['attempts'] ?? 0), (int) ($r['answered'] ?? 0), (int) ($r['seconds'] ?? 0));
            return $stats + ['spend' => (string) ($r['spend'] ?? '0')];
        } catch (\Throwable $e) {
            error_log('[ownswitch] summaryTotals: ' . $e->getMessage());
            return $empty;
        }
    }

    /**
     * Staff/global → cdr_summary_day; tenants → cdr_summary_day_user with scope filter.
     *
     * @return array{0:string,1:string,2:list<mixed>}
     */
    private function summaryTable(TenantScope $scope): array
    {
        if ($scope->isGlobal()) {
            return ['cdr_summary_day', '1 = 1', []];
        }
        $p = 's.';
        if ($scope->customerId !== null && ($scope->isCustomerRole() || $scope->role === 'reporter')) {
            return ['cdr_summary_day_user', $p . 'customer_id = ?', [$scope->customerId]];
        }
        if ($scope->resellerId !== null && ($scope->role === 'reseller' || $scope->role === 'reporter')) {
            return ['cdr_summary_day_user', $p . 'reseller_id = ?', [$scope->resellerId]];
        }
        return ['cdr_summary_day_user', '1 = 0', []];
    }

    /** @return list<array{day:string,attempts:int,answered:int,minutes:float,cost:string,asr:string}> */
    private function dailyUsage(string $tw, array $tp, string $from, string $tz = 'UTC'): array
    {
        try {
            $offset = \Ownswitch\Support\Timezone::offsetSeconds($tz);
            $st = $this->pdo->prepare(
                "SELECT DATE(DATE_ADD(c.setup_at, INTERVAL {$offset} SECOND)) AS day, COUNT(*) AS attempts,
                    SUM(CASE WHEN c.disposition = 'ANSWERED' AND c.duration_actual > 0 THEN 1 ELSE 0 END) AS answered,
                    COALESCE(SUM(CASE WHEN c.disposition = 'ANSWERED' THEN c.duration_billable_customer ELSE 0 END),0) AS billable_s,
                    COALESCE(SUM(c.customer_charge),0) AS cost
                 FROM cdrs c WHERE ({$tw}) AND c.setup_at >= ?
                 GROUP BY DATE(DATE_ADD(c.setup_at, INTERVAL {$offset} SECOND)) ORDER BY day DESC LIMIT 7"
            );
            $st->execute([...$tp, $from]);
            $out = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
                $a = (int) $r['attempts'];
                $n = (int) $r['answered'];
                $billable = (int) $r['billable_s'];
                $stats = AsrAcdService::compute($a, $n, $billable);
                $out[] = [
                    'day' => (string) $r['day'],
                    'attempts' => $a,
                    'answered' => $n,
                    'minutes' => round($billable / 60, 1),
                    'cost' => (string) $r['cost'],
                    'asr' => $stats['asr'],
                    'acd' => $stats['acd'],
                ];
            }
            return $out;
        } catch (\Throwable $e) {
            error_log('[ownswitch] dailyUsage: ' . $e->getMessage());
            return [];
        }
    }

    /** @return array{total:int,attempts:int,pct:string,reasons:list<array{label:string,count:int,pct:float}>} */
    private function failedBreakdown(string $tw, array $tp, string $from): array
    {
        $empty = ['total' => 0, 'attempts' => 0, 'pct' => '0', 'reasons' => []];
        try {
            $st = $this->pdo->prepare(
                "SELECT COUNT(*) AS attempts,
                    SUM(CASE WHEN NOT (c.disposition = 'ANSWERED' AND c.duration_actual > 0) THEN 1 ELSE 0 END) AS failed
                 FROM cdrs c WHERE ({$tw}) AND c.setup_at >= ?"
            );
            $st->execute([...$tp, $from]);
            $tot = $st->fetch(PDO::FETCH_ASSOC) ?: [];
            $attempts = (int) ($tot['attempts'] ?? 0);
            $failed = (int) ($tot['failed'] ?? 0);

            $caseExpr = "CASE
                WHEN c.disposition = 'BUSY' OR c.hangup_cause LIKE '%BUSY%' THEN 'Busy'
                WHEN c.disposition = 'NO_ANSWER' OR c.hangup_cause LIKE '%NO_ANSWER%' OR c.hangup_cause LIKE '%NO_USER%' THEN 'No answer'
                WHEN c.disposition = 'CANCELLED' OR c.hangup_cause LIKE '%CANCEL%' THEN 'Cancelled'
                WHEN c.carrier_trunk_id IS NULL THEN 'Rejected before carrier'
                WHEN c.disposition = 'FAILED' THEN 'Failed at carrier'
                ELSE CONCAT('Other (', COALESCE(c.disposition, 'unknown'), ')')
             END";
            $st2 = $this->pdo->prepare(
                "SELECT {$caseExpr} AS label, COUNT(*) AS cnt
                 FROM cdrs c
                 WHERE ({$tw}) AND c.setup_at >= ?
                   AND NOT (c.disposition = 'ANSWERED' AND c.duration_actual > 0)
                 GROUP BY {$caseExpr}
                 ORDER BY cnt DESC LIMIT 6"
            );
            $st2->execute([...$tp, $from]);
            $reasons = [];
            foreach ($st2->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
                $c = (int) $r['cnt'];
                $reasons[] = [
                    'label' => (string) $r['label'],
                    'count' => $c,
                    'pct' => $failed > 0 ? round(100 * $c / $failed, 1) : 0.0,
                ];
            }
            $failPct = $attempts > 0
                ? \Ownswitch\Services\Billing\RatingService::round(
                    bcdiv(bcmul((string) $failed, '100', 8), (string) $attempts, 8),
                    0
                )
                : '0';

            return [
                'total' => $failed,
                'attempts' => $attempts,
                'pct' => $failPct,
                'reasons' => $reasons,
            ];
        } catch (\Throwable $e) {
            error_log('[ownswitch] failedBreakdown: ' . $e->getMessage());
            return $empty;
        }
    }

    /** @return list<array{name:string,role:string,status:string,share:float,asr:string,attempts:int,answered:int}> */
    private function routeHealth(TenantScope $scope): array
    {
        if (!$scope->isGlobal() && !$scope->isStaff()) {
            return [];
        }
        try {
            if (!$this->tableExists('routing_plans')) {
                return [];
            }
            $cols = $this->columns('routing_plans');
            $statusSel = in_array('status', $cols, true) ? 'status' : "'' AS status";
            $plans = $this->pdo->query(
                "SELECT id, name, {$statusSel} FROM routing_plans ORDER BY id ASC LIMIT 8"
            )->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (\Throwable) {
            return [];
        }
        if ($plans === []) {
            return [];
        }

        $statsByPlan = $this->planCallStats(array_map(static fn ($p) => (int) $p['id'], $plans));
        $totalAttempts = 0;
        foreach ($statsByPlan as $s) {
            $totalAttempts += (int) $s['attempts'];
        }

        $out = [];
        $i = 0;
        foreach ($plans as $p) {
            $pid = (int) $p['id'];
            $s = $statsByPlan[$pid] ?? AsrAcdService::compute(0, 0, 0);
            $attempts = (int) $s['attempts'];
            $share = $totalAttempts > 0 ? round(100 * $attempts / $totalAttempts, 1) : 0.0;
            $out[] = [
                'name' => (string) $p['name'],
                'role' => $i === 0 ? 'PRIMARY' : 'FALLBACK',
                'status' => (($p['status'] ?? '') === 'active' || ($p['status'] ?? '') === '') ? 'Available' : 'Disabled',
                'share' => $share,
                'asr' => (string) $s['asr'],
                'acd' => (string) $s['acd'],
                'attempts' => $attempts,
                'answered' => (int) $s['answered'],
            ];
            $i++;
        }
        return $out;
    }

    /**
     * Last-60-minute ASR per trunk group.
     * Calls that died before a trunk was chosen still count, via the SIP user's plan,
     * the matched tariff plan, or the only plan on the switch.
     *
     * @param list<int> $planIds
     * @return array<int,array{attempts:int,answered:int,seconds:int,asr:string,acd:string}>
     */
    private function planCallStats(array $planIds): array
    {
        $buckets = [];
        foreach ($planIds as $id) {
            $buckets[$id] = ['attempts' => 0, 'answered' => 0, 'seconds' => 0];
        }
        if (!$this->tableExists('cdr_summary_day_trunk')) {
            return $this->finishPlanStats($buckets);
        }
        try {
            $trunkPlan = [];
            if ($this->tableExists('routing_rules')) {
                foreach ($this->pdo->query(
                    "SELECT carrier_trunk_id, routing_plan_id FROM routing_rules WHERE status = 'active'"
                )->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
                    $trunkPlan[(int) $r['carrier_trunk_id']] = (int) $r['routing_plan_id'];
                }
            }
            $tz = $this->storageTimezone();
            $today = \Ownswitch\Support\Timezone::today($tz);
            $st = $this->pdo->prepare(
                'SELECT trunk_id, COALESCE(SUM(calls),0) AS attempts,
                        COALESCE(SUM(answered),0) AS answered,
                        COALESCE(SUM(session_time),0) AS seconds
                 FROM cdr_summary_day_trunk
                 WHERE day = ?
                 GROUP BY trunk_id'
            );
            $st->execute([$today]);
            $onlyPlan = count($planIds) === 1 ? $planIds[0] : 0;
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
                $trunk = (int) ($row['trunk_id'] ?? 0);
                $plan = $trunk > 0 ? ($trunkPlan[$trunk] ?? 0) : 0;
                if ($plan <= 0) {
                    $plan = $onlyPlan;
                }
                if ($plan <= 0 || !isset($buckets[$plan])) {
                    continue;
                }
                $buckets[$plan]['attempts'] += (int) ($row['attempts'] ?? 0);
                $buckets[$plan]['answered'] += (int) ($row['answered'] ?? 0);
                $buckets[$plan]['seconds'] += (int) ($row['seconds'] ?? 0);
            }
        } catch (\Throwable $e) {
            error_log('[ownswitch] routeHealth stats: ' . $e->getMessage());
        }
        return $this->finishPlanStats($buckets);
    }

    /** @param list<array<string,mixed>> $tariffs */
    private function tariffPlan(array $tariffs, int $customerId, string $dest): int
    {
        $bestLen = -1;
        $plan = 0;
        foreach ($tariffs as $t) {
            if ((int) ($t['customer_id'] ?? 0) !== $customerId) {
                continue;
            }
            $pfx = (string) ($t['prefix'] ?? '');
            if ($pfx !== '' && str_starts_with($dest, $pfx) && strlen($pfx) > $bestLen) {
                $bestLen = strlen($pfx);
                $plan = (int) $t['routing_plan_id'];
            }
        }
        return $plan;
    }

    /**
     * @param array<int,array{attempts:int,answered:int,seconds:int}> $buckets
     * @return array<int,array{attempts:int,answered:int,seconds:int,asr:string,acd:string}>
     */
    private function finishPlanStats(array $buckets): array
    {
        $out = [];
        foreach ($buckets as $id => $b) {
            $out[$id] = AsrAcdService::compute($b['attempts'], $b['answered'], $b['seconds']);
        }
        return $out;
    }

    private function trunkGroupCount(TenantScope $scope): int
    {
        try {
            if (($scope->isGlobal() || $scope->isStaff()) && $this->tableExists('routing_plans')) {
                return (int) $this->pdo->query('SELECT COUNT(*) FROM routing_plans')->fetchColumn();
            }
        } catch (\Throwable) {
        }
        return 0;
    }

    private function tableExists(string $table): bool
    {
        try {
            $st = $this->pdo->prepare(
                'SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ? LIMIT 1'
            );
            $st->execute([$table]);
            return (bool) $st->fetchColumn();
        } catch (\Throwable) {
            return false;
        }
    }

    /** @return list<string> */
    private function columns(string $table): array
    {
        try {
            $rows = $this->pdo->query('SHOW COLUMNS FROM `' . str_replace('`', '', $table) . '`')->fetchAll(PDO::FETCH_ASSOC) ?: [];
            return array_values(array_map(static fn ($r) => (string) $r['Field'], $rows));
        } catch (\Throwable) {
            return [];
        }
    }
}
