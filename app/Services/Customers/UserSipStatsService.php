<?php

declare(strict_types=1);

namespace Ownswitch\Services\Customers;

use Ownswitch\Services\Reports\AsrAcdService;
use Ownswitch\Support\TenantScope;
use PDO;

/**
 * Per-SIP last-hour quality/money stats + recent CDRs for a customer (ConnexCS-style user Stats).
 */
final class UserSipStatsService
{
    public function __construct(private PDO $pdo)
    {
    }

    /**
     * SIP accounts belonging to the customer (tenant-scoped via customer row).
     *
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
     * Last-hour KPIs + last 100 CDRs for one SIP under the customer.
     *
     * @return array{
     *   sip:array{id:int,username:string,status:string,connection_mode:string}|null,
     *   window_minutes:int,
     *   attempts:int,answered:int,asr:string,acd:string,
     *   charged:string,profit:string,
     *   calls:list<array<string,mixed>>
     * }
     */
    public function forSip(int $customerId, int $sipAccountId, TenantScope $scope, int $windowMinutes = 60, int $callLimit = 100): array
    {
        $empty = [
            'sip' => null,
            'window_minutes' => $windowMinutes,
            'attempts' => 0,
            'answered' => 0,
            'asr' => '0.00',
            'acd' => '0.0',
            'charged' => '0.000000',
            'profit' => '0.000000',
            'calls' => [],
        ];
        if ($customerId <= 0 || $sipAccountId <= 0 || !$this->customerVisible($customerId, $scope)) {
            return $empty;
        }
        $sip = $this->sipOwned($customerId, $sipAccountId);
        if ($sip === null) {
            return $empty;
        }
        $since = gmdate('Y-m-d H:i:s', time() - max(5, $windowMinutes) * 60);
        $metrics = $this->hourMetrics($sipAccountId, $customerId, $since);
        $calls = $this->recentCalls($sipAccountId, $customerId, max(1, min(200, $callLimit)));
        return [
            'sip' => $sip,
            'window_minutes' => $windowMinutes,
            'attempts' => $metrics['attempts'],
            'answered' => $metrics['answered'],
            'asr' => $metrics['asr'],
            'acd' => $metrics['acd'],
            'charged' => $metrics['charged'],
            'profit' => $metrics['profit'],
            'calls' => $calls,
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
     * @return array{attempts:int,answered:int,asr:string,acd:string,charged:string,profit:string}
     */
    private function hourMetrics(int $sipAccountId, int $customerId, string $sinceUtc): array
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
                'asr' => $stats['asr'],
                'acd' => $stats['acd'],
                'charged' => \Ownswitch\Services\Billing\RatingService::round((string) ($r['charged'] ?? '0'), 6),
                'profit' => \Ownswitch\Services\Billing\RatingService::round((string) ($r['profit'] ?? '0'), 6),
            ];
        } catch (\Throwable $e) {
            error_log('[ownswitch] user sip hour metrics: ' . $e->getMessage());
            return [
                'attempts' => 0,
                'answered' => 0,
                'asr' => '0.00',
                'acd' => '0.0',
                'charged' => '0.000000',
                'profit' => '0.000000',
            ];
        }
    }

    /** @return list<array<string,mixed>> */
    private function recentCalls(int $sipAccountId, int $customerId, int $limit): array
    {
        try {
            $st = $this->pdo->prepare(
                "SELECT id, setup_at, src, dst_normalized, dst_raw, disposition, sip_code,
                        duration_actual, duration_ms, customer_charge, carrier_cost
                 FROM cdrs
                 WHERE sip_account_id = ? AND customer_id = ?
                 ORDER BY setup_at DESC, id DESC
                 LIMIT {$limit}"
            );
            $st->execute([$sipAccountId, $customerId]);
            $out = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
                $sell = (string) ($r['customer_charge'] ?? '0');
                $buy = (string) ($r['carrier_cost'] ?? '0');
                $out[] = [
                    'id' => (int) ($r['id'] ?? 0),
                    'setup_at' => (string) ($r['setup_at'] ?? ''),
                    'src' => (string) ($r['src'] ?? ''),
                    'dst' => (string) (($r['dst_normalized'] ?? '') !== '' ? $r['dst_normalized'] : ($r['dst_raw'] ?? '')),
                    'disposition' => (string) ($r['disposition'] ?? ''),
                    'sip_code' => (string) ($r['sip_code'] ?? ''),
                    'duration' => (int) ($r['duration_actual'] ?? 0),
                    'duration_ms' => isset($r['duration_ms']) && $r['duration_ms'] !== null ? (int) $r['duration_ms'] : null,
                    'charged' => $sell,
                    'profit' => \Ownswitch\Services\Billing\RatingService::round(bcsub($sell, $buy, 10), 6),
                ];
            }
            return $out;
        } catch (\Throwable $e) {
            error_log('[ownswitch] user sip recent calls: ' . $e->getMessage());
            return [];
        }
    }
}
