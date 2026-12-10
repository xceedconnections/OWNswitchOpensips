<?php

declare(strict_types=1);

namespace Ownswitch\Services\Reports;

use Ownswitch\Support\TenantScope;
use PDO;

/**
 * MagnusBilling-style call summaries from frozen cdr_summary_* tables
 * (filled by CallSummaryRollupService / bin/rollup_reports.php).
 */
final class CallSummaryService
{
    /**
     * Report catalog keyed by URL slug.
     *
     * @var array<string, array{title:string,bucket:?string,dim:?string,staff_only:bool,blurb:string}>
     */
    public const REPORTS = [
        'summary-day' => [
            'title' => 'Summary per Day',
            'bucket' => 'day',
            'dim' => null,
            'staff_only' => false,
            'blurb' => 'Attempts, failed, answered, ASR, ACD and duration by day',
        ],
        'summary-day-user' => [
            'title' => 'Summary Day User',
            'bucket' => 'day',
            'dim' => 'customer',
            'staff_only' => false,
            'blurb' => 'Per day and per user',
        ],
        'summary-day-trunk' => [
            'title' => 'Summary Day Trunk',
            'bucket' => 'day',
            'dim' => 'trunk',
            'staff_only' => true,
            'blurb' => 'Per day and per trunk',
        ],
        'summary-month' => [
            'title' => 'Summary per Month',
            'bucket' => 'month',
            'dim' => null,
            'staff_only' => false,
            'blurb' => 'Monthly totals',
        ],
        'summary-month-user' => [
            'title' => 'Summary Month User',
            'bucket' => 'month',
            'dim' => 'customer',
            'staff_only' => false,
            'blurb' => 'Per month and per user',
        ],
        'summary-month-trunk' => [
            'title' => 'Summary Month Trunk',
            'bucket' => 'month',
            'dim' => 'trunk',
            'staff_only' => true,
            'blurb' => 'Per month and per trunk',
        ],
        'summary-user' => [
            'title' => 'Summary per User',
            'bucket' => null,
            'dim' => 'customer',
            'staff_only' => false,
            'blurb' => 'Totals by user for the selected period',
        ],
        'summary-trunk' => [
            'title' => 'Summary per Trunk',
            'bucket' => null,
            'dim' => 'trunk',
            'staff_only' => true,
            'blurb' => 'Totals by trunk for the selected period',
        ],
        'summary-destination' => [
            'title' => 'Summary per Destination',
            'bucket' => null,
            'dim' => 'destination',
            'staff_only' => false,
            'blurb' => 'Totals by destination prefix',
        ],
        'summary-month-destination' => [
            'title' => 'Summary Month Destination',
            'bucket' => 'month',
            'dim' => 'destination',
            'staff_only' => false,
            'blurb' => 'Per month and destination prefix (Magnus Summary Month DID style)',
        ],
    ];

    public function __construct(private PDO $pdo)
    {
    }

    /**
     * @return array{rows:list<array<string,mixed>>,totals:array<string,mixed>,show_cost:bool,columns:list<string>}
     */
    public function run(string $slug, TenantScope $scope, string $from, string $to, string $tz = 'UTC'): array
    {
        $meta = self::REPORTS[$slug] ?? self::REPORTS['summary-day'];
        if (($meta['staff_only'] || $meta['dim'] === 'trunk') && !$scope->isGlobal()) {
            if ($meta['dim'] === 'trunk') {
                $meta['dim'] = 'customer';
            }
            $meta['staff_only'] = false;
        }

        $showCost = $scope->isStaff();
        $columns = [];
        $select = [];
        $group = [];

        if ($meta['bucket'] === 'day') {
            $select[] = 's.day AS bucket';
            $group[] = 's.day';
            $columns[] = 'Day';
        } elseif ($meta['bucket'] === 'month') {
            $select[] = "DATE_FORMAT(s.day, '%Y-%m') AS bucket";
            $group[] = "DATE_FORMAT(s.day, '%Y-%m')";
            $columns[] = 'Month';
        }

        $table = 'cdr_summary_day';
        $tenantSql = '1 = 1';
        $tenantParams = [];

        if ($meta['dim'] === 'customer') {
            $table = 'cdr_summary_day_user';
            $select[] = 'MAX(s.dim_label) AS dim_label';
            $group[] = 's.customer_id';
            $columns[] = 'User';
            [$tenantSql, $tenantParams] = $this->tenantWhere($scope, 's');
        } elseif ($meta['dim'] === 'trunk') {
            $table = 'cdr_summary_day_trunk';
            $select[] = 'MAX(s.dim_label) AS dim_label';
            $group[] = 's.trunk_id';
            $columns[] = 'Trunk';
        } elseif ($meta['dim'] === 'destination') {
            $table = 'cdr_summary_day_destination';
            $select[] = 'MAX(s.dim_label) AS dim_label';
            $group[] = 's.dst_key';
            $columns[] = 'Destination';
            [$tenantSql, $tenantParams] = $this->tenantWhere($scope, 's');
        } else {
            // Totals: staff use global day table; tenants sum their user rows.
            if (!$scope->isGlobal()) {
                $table = 'cdr_summary_day_user';
                [$tenantSql, $tenantParams] = $this->tenantWhere($scope, 's');
            }
        }

        if ($select === []) {
            $select[] = "'Total' AS bucket";
            $columns[] = 'Period';
        }

        $metrics = 'COALESCE(SUM(s.calls),0) AS calls,
            COALESCE(SUM(s.answered),0) AS answered,
            COALESCE(SUM(s.failed),0) AS failed,
            COALESCE(SUM(s.session_time),0) AS session_time,
            COALESCE(SUM(s.sell),0) AS sell,
            COALESCE(SUM(s.buy),0) AS buy,
            COALESCE(SUM(s.profit),0) AS profit';

        $groupSql = $group !== [] ? ' GROUP BY ' . implode(', ', $group) : '';
        $orderParts = [];
        if ($meta['bucket'] === 'day' || $meta['bucket'] === 'month') {
            $orderParts[] = 'bucket DESC';
        }
        if ($meta['dim'] !== null) {
            $orderParts[] = 'dim_label ASC';
        }
        if ($orderParts === []) {
            $orderParts[] = 'session_time DESC';
        }
        $order = ' ORDER BY ' . implode(', ', $orderParts);

        $sql = 'SELECT ' . implode(', ', $select) . ', ' . $metrics
            . ' FROM ' . $table . ' s'
            . " WHERE ({$tenantSql}) AND s.day >= ? AND s.day <= ?"
            . $groupSql . $order . ' LIMIT 2000';

        $st = $this->pdo->prepare($sql);
        $st->execute([...$tenantParams, $from, $to]);
        $rows = [];
        $tot = ['calls' => 0, 'failed' => 0, 'answered' => 0, 'session_time' => 0, 'duration_min' => '0.00', 'sell' => '0', 'buy' => '0', 'profit' => '0'];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $calls = (int) $r['calls'];
            $answered = (int) $r['answered'];
            $failed = (int) ($r['failed'] ?? max(0, $calls - $answered));
            $session = (int) $r['session_time'];
            $stats = AsrAcdService::compute($calls, $answered, $session);
            $row = [
                'bucket' => (string) ($r['bucket'] ?? ''),
                'dim_label' => (string) ($r['dim_label'] ?? ''),
                'calls' => $calls,
                'failed' => $failed,
                'answered' => $answered,
                'session_time' => $session,
                'duration_min' => number_format($session / 60, 2, '.', ''),
                'asr' => $stats['asr'],
                'acd' => $stats['acd'],
                'sell' => (string) $r['sell'],
                'buy' => (string) $r['buy'],
                'profit' => (string) $r['profit'],
            ];
            if (!$showCost) {
                unset($row['buy'], $row['profit']);
            }
            $rows[] = $row;
            $tot['calls'] += $calls;
            $tot['failed'] += $failed;
            $tot['answered'] += $answered;
            $tot['session_time'] += $session;
            $tot['sell'] = bcadd($tot['sell'], (string) $r['sell'], 6);
            $tot['buy'] = bcadd($tot['buy'], (string) $r['buy'], 6);
            $tot['profit'] = bcadd($tot['profit'], (string) $r['profit'], 6);
        }
        $totStats = AsrAcdService::compute($tot['calls'], $tot['answered'], $tot['session_time']);
        $tot['asr'] = $totStats['asr'];
        $tot['acd'] = $totStats['acd'];
        $tot['duration_min'] = number_format(((int) $tot['session_time']) / 60, 2, '.', '');
        if (!$showCost) {
            unset($tot['buy'], $tot['profit']);
        }

        return [
            'rows' => $rows,
            'totals' => $tot,
            'show_cost' => $showCost,
            'columns' => $columns,
            'meta' => $meta,
            'source' => 'cdr_summary',
        ];
    }

    /** @return array{0:string,1:list<mixed>} */
    private function tenantWhere(TenantScope $scope, string $alias): array
    {
        $p = $alias . '.';
        if ($scope->isGlobal()) {
            return ['1 = 1', []];
        }
        if ($scope->customerId !== null && ($scope->isCustomerRole() || $scope->role === 'reporter')) {
            return [$p . 'customer_id = ?', [$scope->customerId]];
        }
        if ($scope->resellerId !== null && ($scope->role === 'reseller' || $scope->role === 'reporter')) {
            return [$p . 'reseller_id = ?', [$scope->resellerId]];
        }
        return ['1 = 0', []];
    }
}
