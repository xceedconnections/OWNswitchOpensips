<?php

declare(strict_types=1);

namespace Ownswitch\Services\Customers;

use Ownswitch\Services\Reports\AsrAcdService;
use Ownswitch\Support\SipCode;
use Ownswitch\Support\TenantScope;
use PDO;

/**
 * Per-SIP window quality/money stats + recent CDRs for a customer (ConnexCS-style user Stats).
 */
final class UserSipStatsService
{
    public const WINDOWS = [5, 15, 30, 60];

    public function __construct(private PDO $pdo)
    {
        (new \Ownswitch\Services\Cdr\CdrIdentityService($pdo))->ensureColumns();
    }

    public static function normalizeMinutes(int $minutes): int
    {
        return in_array($minutes, self::WINDOWS, true) ? $minutes : 5;
    }

    /**
     * @return list<array{id:int,username:string,status:string,connection_mode:string}>
     */
    public function sipAccounts(int $customerId, TenantScope $scope): array
    {
        if ($customerId <= 0 || !$this->customerVisible($customerId, $scope)) {
            return [];
        }
        try {
            $st = $this->pdo->prepare(
                "SELECT id, username, status, COALESCE(connection_mode, 'dynamic') AS connection_mode
                 FROM sip_accounts
                 WHERE customer_id = ?
                 ORDER BY username ASC, id ASC
                 LIMIT 40"
            );
            $st->execute([$customerId]);
            $out = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
                $out[] = [
                    'id' => (int) $r['id'],
                    'username' => (string) $r['username'],
                    'status' => (string) ($r['status'] ?? ''),
                    'connection_mode' => (string) ($r['connection_mode'] ?? 'dynamic'),
                ];
            }
            return $out;
        } catch (\Throwable $e) {
            error_log('[ownswitch] user sip list: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * @return array{
     *   sip:array{id:int,username:string,status:string,connection_mode:string}|null,
     *   window_minutes:int,
     *   attempts:int,answered:int,failed:int,asr:string,acd:string,
     *   charged:string,profit:string,
     *   calls:list<array<string,mixed>>
     * }
     */
    /**
     * @param array{disposition?:string,trunk_id?:int} $filters
     */
    public function forSip(
        int $customerId,
        int $sipAccountId,
        TenantScope $scope,
        int $windowMinutes = 5,
        int $callLimit = 100,
        array $filters = []
    ): array {
        $windowMinutes = self::normalizeMinutes($windowMinutes);
        $empty = [
            'sip' => null,
            'window_minutes' => $windowMinutes,
            'attempts' => 0,
            'answered' => 0,
            'failed' => 0,
            'asr' => '0.00',
            'acd' => '0.0',
            'charged' => '0.000000',
            'profit' => '0.000000',
            'calls' => [],
            'filter_trunks' => [],
            'filters' => ['disposition' => '', 'trunk_id' => 0],
        ];
        if ($customerId <= 0 || $sipAccountId <= 0 || !$this->customerVisible($customerId, $scope)) {
            return $empty;
        }
        $sip = $this->sipOwned($customerId, $sipAccountId);
        if ($sip === null) {
            return $empty;
        }
        $since = gmdate('Y-m-d H:i:s', time() - $windowMinutes * 60);
        $disposition = strtoupper(trim((string) ($filters['disposition'] ?? '')));
        $allowedDisp = ['ANSWERED', 'FAILED', 'BUSY', 'NO_ANSWER', 'CANCELLED'];
        if (!in_array($disposition, $allowedDisp, true)) {
            $disposition = '';
        }
        $trunkId = (int) ($filters['trunk_id'] ?? 0);
        if ($trunkId < 0) {
            $trunkId = 0;
        }
        $metrics = $this->windowMetrics($sipAccountId, $customerId, $since);
        $calls = $this->recentCalls(
            $sipAccountId,
            $customerId,
            $since,
            max(1, min(200, $callLimit)),
            $disposition,
            $trunkId
        );
        return [
            'sip' => $sip,
            'window_minutes' => $windowMinutes,
            'attempts' => $metrics['attempts'],
            'answered' => $metrics['answered'],
            'failed' => $metrics['failed'],
            'asr' => $metrics['asr'],
            'acd' => $metrics['acd'],
            'charged' => $metrics['charged'],
            'profit' => $metrics['profit'],
            'calls' => $calls,
            'filter_trunks' => $this->trunkOptions($sipAccountId, $customerId, $since),
            'filters' => ['disposition' => $disposition, 'trunk_id' => $trunkId],
        ];
    }

    private function customerVisible(int $customerId, TenantScope $scope): bool
    {
        try {
            [$cw, $cp] = $scope->where('customer', 'c');
            $st = $this->pdo->prepare("SELECT c.id FROM customers c WHERE c.id = ? AND ({$cw}) LIMIT 1");
            $st->execute(array_merge([$customerId], $cp));
            return (bool) $st->fetchColumn();
        } catch (\Throwable) {
            return false;
        }
    }

    /** @return array{id:int,username:string,status:string,connection_mode:string}|null */
    private function sipOwned(int $customerId, int $sipAccountId): ?array
    {
        try {
            $st = $this->pdo->prepare(
                "SELECT id, username, status, COALESCE(connection_mode, 'dynamic') AS connection_mode
                 FROM sip_accounts WHERE id = ? AND customer_id = ? LIMIT 1"
            );
            $st->execute([$sipAccountId, $customerId]);
            $r = $st->fetch(PDO::FETCH_ASSOC);
            if (!$r) {
                return null;
            }
            return [
                'id' => (int) $r['id'],
                'username' => (string) $r['username'],
                'status' => (string) ($r['status'] ?? ''),
                'connection_mode' => (string) ($r['connection_mode'] ?? 'dynamic'),
            ];
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @return array{attempts:int,answered:int,failed:int,asr:string,acd:string,charged:string,profit:string}
     */
    private function windowMetrics(int $sipAccountId, int $customerId, string $sinceUtc): array
    {
        try {
            $st = $this->pdo->prepare(
                "SELECT COUNT(*) AS attempts,
                        SUM(CASE WHEN disposition = 'ANSWERED' AND duration_actual > 0 THEN 1 ELSE 0 END) AS answered,
                        COALESCE(SUM(CASE WHEN disposition = 'ANSWERED' AND duration_actual > 0 THEN duration_actual ELSE 0 END),0) AS seconds,
                        COALESCE(SUM(customer_charge),0) AS charged,
                        COALESCE(SUM(customer_charge - carrier_cost),0) AS profit
                 FROM cdrs
                 WHERE sip_account_id = ? AND customer_id = ? AND setup_at >= ?"
            );
            $st->execute([$sipAccountId, $customerId, $sinceUtc]);
            $r = $st->fetch(PDO::FETCH_ASSOC) ?: [];
            $attempts = (int) ($r['attempts'] ?? 0);
            $answered = (int) ($r['answered'] ?? 0);
            $stats = AsrAcdService::compute($attempts, $answered, (int) ($r['seconds'] ?? 0));
            return [
                'attempts' => $attempts,
                'answered' => $answered,
                'failed' => max(0, $attempts - $answered),
                'asr' => $stats['asr'],
                'acd' => $stats['acd'],
                'charged' => \Ownswitch\Services\Billing\RatingService::round((string) ($r['charged'] ?? '0'), 6),
                'profit' => \Ownswitch\Services\Billing\RatingService::round((string) ($r['profit'] ?? '0'), 6),
            ];
        } catch (\Throwable $e) {
            error_log('[ownswitch] user sip window metrics: ' . $e->getMessage());
            return [
                'attempts' => 0,
                'answered' => 0,
                'failed' => 0,
                'asr' => '0.00',
                'acd' => '0.0',
                'charged' => '0.000000',
                'profit' => '0.000000',
            ];
        }
    }

    /** @return list<array{id:int,label:string}> */
    private function trunkOptions(int $sipAccountId, int $customerId, string $sinceUtc): array
    {
        try {
            $st = $this->pdo->prepare(
                "SELECT t.id, COALESCE(NULLIF(t.name, ''), CONCAT('Trunk #', t.id)) AS label
                 FROM cdrs c
                 INNER JOIN carrier_trunks t ON t.id = c.carrier_trunk_id
                 WHERE c.sip_account_id = ? AND c.customer_id = ? AND c.setup_at >= ?
                   AND c.carrier_trunk_id IS NOT NULL
                 GROUP BY t.id, t.name
                 ORDER BY label ASC
                 LIMIT 40"
            );
            $st->execute([$sipAccountId, $customerId, $sinceUtc]);
            $out = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
                $out[] = ['id' => (int) $r['id'], 'label' => (string) $r['label']];
            }
            return $out;
        } catch (\Throwable) {
            return [];
        }
    }

    /** @return list<array<string,mixed>> */
    private function recentCalls(
        int $sipAccountId,
        int $customerId,
        string $sinceUtc,
        int $limit,
        string $disposition = '',
        int $trunkId = 0
    ): array {
        try {
            $w = 'c.sip_account_id = ? AND c.customer_id = ? AND c.setup_at >= ?';
            $params = [$sipAccountId, $customerId, $sinceUtc];
            if ($disposition !== '') {
                $w .= ' AND c.disposition = ?';
                $params[] = $disposition;
            }
            if ($trunkId > 0) {
                $w .= ' AND c.carrier_trunk_id = ?';
                $params[] = $trunkId;
            }
            $st = $this->pdo->prepare(
                "SELECT c.id, c.setup_at, c.src, c.dst_normalized, c.dst_raw, c.disposition, c.sip_response,
                        c.failure_reason, c.hangup_cause, c.duration_actual, c.duration_ms,
                        c.plan_prefix, c.source_ip, c.sip_trace, c.carrier_trunk_id,
                        COALESCE(NULLIF(t.name, ''), NULLIF(c.trunk_name, ''), '') AS trunk_name
                 FROM cdrs c
                 LEFT JOIN carrier_trunks t ON t.id = c.carrier_trunk_id
                 WHERE {$w}
                 ORDER BY c.setup_at DESC, c.id DESC
                 LIMIT {$limit}"
            );
            $st->execute($params);
            $out = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
                $code = (int) ($r['sip_response'] ?? 0);
                $reason = trim((string) ($r['failure_reason'] ?? ''));
                if ($reason === '') {
                    $reason = trim((string) ($r['hangup_cause'] ?? ''));
                }
                $disp = (string) ($r['disposition'] ?? '');
                $trace = trim((string) ($r['sip_trace'] ?? ''));
                $out[] = [
                    'id' => (int) ($r['id'] ?? 0),
                    'setup_at' => (string) ($r['setup_at'] ?? ''),
                    'src' => (string) ($r['src'] ?? ''),
                    'dst' => (string) (($r['dst_normalized'] ?? '') !== '' ? $r['dst_normalized'] : ($r['dst_raw'] ?? '')),
                    'plan_prefix' => trim((string) ($r['plan_prefix'] ?? '')),
                    'source_ip' => trim((string) ($r['source_ip'] ?? '')),
                    'trunk_id' => (int) ($r['carrier_trunk_id'] ?? 0),
                    'trunk_name' => trim((string) ($r['trunk_name'] ?? '')),
                    'has_sip_trace' => $trace !== '',
                    'disposition' => $disp,
                    'sip_code' => $code > 0 ? (string) $code : '',
                    'sip_code_label' => $code > 0 ? SipCode::label($code) : ($reason !== '' ? $reason : '—'),
                    'sip_code_short' => $code > 0 ? SipCode::short($code) : '—',
                    'error' => $disp === 'ANSWERED' ? '' : ($reason !== '' ? $reason : ($code > 0 ? SipCode::short($code) : '')),
                    'duration' => (int) ($r['duration_actual'] ?? 0),
                    'duration_ms' => isset($r['duration_ms']) && $r['duration_ms'] !== null ? (int) $r['duration_ms'] : null,
                ];
            }
            return $out;
        } catch (\Throwable $e) {
            error_log('[ownswitch] user sip recent calls: ' . $e->getMessage());
            return [];
        }
    }
}
