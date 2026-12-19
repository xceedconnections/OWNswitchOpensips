<?php

declare(strict_types=1);

namespace Ownswitch\Controllers;

use Ownswitch\Http\Request;
use Ownswitch\Http\Response;
use Ownswitch\Services\Reports\CallSummaryService;
use Ownswitch\Services\Reports\DashboardMetricsService;
use Ownswitch\Support\SipCode;
use Ownswitch\Services\Reports\FinancialReportService;
use Ownswitch\Support\Menu;

final class ReportController extends BaseController
{
    /** Live attention alerts across users and trunks (ASR, ACD, limits, etc.). */
    public function alerts(Request $r, array $p = []): Response
    {
        $scope = $this->scope($r);
        $role = (string) ($this->user($r)['role'] ?? '');
        if (!in_array($role, Menu::STAFF, true) && !$scope->isGlobal()) {
            return $this->forbidden();
        }
        $svc = new DashboardMetricsService($this->db());
        $items = [];
        try {
            $items = $svc->buildAttention($scope, []);
        } catch (\Throwable $e) {
            error_log('[ownswitch] reports alerts: ' . $e->getMessage());
        }
        $catalog = [];
        try {
            $catalog = (new \Ownswitch\Services\Dashboard\AttentionAlertService($this->db()))->catalogWithState();
        } catch (\Throwable) {
            $catalog = [];
        }
        return $this->view('reports/alerts', [
            'title' => 'Alerts',
            'items' => $items,
            'catalog' => $catalog,
        ]);
    }

    /** Magnus-style call summary (day / month / user / trunk / destination). */
    public function callSummary(Request $r, array $p = []): Response
    {
        $slug = (string) ($p['slug'] ?? 'summary-day');
        if (!isset(CallSummaryService::REPORTS[$slug])) {
            return $this->notFound();
        }
        $meta = CallSummaryService::REPORTS[$slug];
        $scope = $this->scope($r);
        $role = (string) ($this->user($r)['role'] ?? '');
        if ($meta['staff_only'] && !in_array($role, Menu::STAFF, true) && !$scope->isGlobal()) {
            return $this->forbidden();
        }

        [$from, $to] = $this->dateRange($r, $meta['bucket'] === 'month' ? 90 : 7);
        // Hourly Summary reload applies pending CDRs into report summaries, then reads summaries only.
        if ($slug === 'summary-hour') {
            try {
                @set_time_limit(0);
                $rollup = new \Ownswitch\Services\Reports\CallSummaryRollupService($this->db());
                $rollup->rollupRecent($rollup->cronCatchupWindowMinutes(), 5000);
            } catch (\Throwable $e) {
                error_log('[ownswitch] hourly summary rollup: ' . $e->getMessage());
            }
        }
        $res = (new CallSummaryService($this->db()))->run($slug, $scope, $from, $to, $this->userTimezone($r));
        $sortable = ['bucket', 'dim_label', 'calls', 'failed', 'answered', 'asr', 'acd', 'session_time', 'duration_min', 'sell', 'buy', 'profit'];
        [$res, $result, $query] = $this->paginateRows($res, $r, 10, ['from' => $from, 'to' => $to], $sortable);

        $reportLinks = [];
        foreach (CallSummaryService::REPORTS as $key => $rep) {
            if ($rep['staff_only'] && !in_array($role, Menu::STAFF, true) && !$scope->isGlobal()) {
                continue;
            }
            $reportLinks[] = ['label' => $rep['title'], 'path' => '/reports/' . $key];
        }

        $lastRollup = '';
        try {
            $lastRollup = (new \Ownswitch\Services\Reports\CallSummaryRollupService($this->db()))->lastRollupAt();
        } catch (\Throwable) {
        }

        return $this->view('reports/call_summary', [
            'title' => $meta['title'],
            'slug' => $slug,
            'from' => $from,
            'to' => $to,
            'res' => $res,
            'reportLinks' => $reportLinks,
            'result' => $result,
            'query' => $query,
            'sort' => (string) ($query['sort'] ?? ''),
            'dir' => (string) ($query['dir'] ?? 'desc'),
            'lastRollupAt' => $lastRollup,
            'canRollup' => in_array($role, Menu::STAFF, true) || $scope->isGlobal(),
        ]);
    }

    /** Staff: rebuild report summaries from live CDRs for the page date range. */
    public function rollupNow(Request $r, array $p = []): Response
    {
        $scope = $this->scope($r);
        $role = (string) ($this->user($r)['role'] ?? '');
        if (!in_array($role, Menu::STAFF, true) && !$scope->isGlobal()) {
            return $this->forbidden();
        }
        $back = (string) $r->input('back', '/reports/summary-day');
        if ($back === '' || !str_starts_with($back, '/reports/')) {
            $back = '/reports/summary-day';
        }
        try {
            @set_time_limit(0);
            if ((string) $r->input('hourly_sync', '') === '1') {
                $svc = new \Ownswitch\Services\Reports\CallSummaryRollupService($this->db());
                $window = $svc->cronCatchupWindowMinutes();
                $res = $svc->rollupRecent($window, 5000);
                try {
                    $this->audit($r, 'report_rollup_hourly', 'cdr_summary', null, null, $res);
                } catch (\Throwable) {
                }
                $msg = sprintf(
                    'Hourly summaries synced. Applied %d pending CDR(s) into report summaries. Hourly Summary reads those summaries, not live Call History.',
                    (int) ($res['applied'] ?? 0)
                );
                return $this->redirect($r, $back, $msg, 'success');
            }
            $okDate = static fn ($v) => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) === 1;
            $fromRaw = $r->input('from', $r->query('from'));
            $toRaw = $r->input('to', $r->query('to'));
            // Prefer posted range (same as the report filters the admin is viewing).
            if (!$okDate($fromRaw) || !$okDate($toRaw)) {
                [$fromRaw, $toRaw] = $this->dateRange($r, 1);
            }
            $from = new \DateTimeImmutable((string) $fromRaw . ' 00:00:00');
            $to = new \DateTimeImmutable((string) $toRaw . ' 00:00:00');
            if ($from > $to) {
                [$from, $to] = [$to, $from];
            }
            $res = (new \Ownswitch\Services\Reports\CallSummaryRollupService($this->db()))
                ->rollup($from, $to, true);
            try {
                $this->audit($r, 'report_rollup', 'cdr_summary', null, null, $res);
            } catch (\Throwable) {
            }
            $msg = sprintf(
                'Reports sync for %s → %s: %d day(s) rewritten from live CDRs, %d skipped (locked or no CDRs — frozen totals kept), %d CDR(s) applied. Pending left: %d.',
                $from->format('Y-m-d'),
                $to->format('Y-m-d'),
                (int) ($res['wrote'] ?? 0),
                (int) ($res['skipped_frozen'] ?? 0),
                (int) ($res['applied'] ?? 0),
                (int) ($res['pending_left'] ?? 0)
            );
            return $this->redirect($r, $back, $msg, 'success');
        } catch (\Throwable $e) {
            error_log('[ownswitch] report rollup: ' . $e->getMessage());
            return $this->redirect(
                $r,
                $back,
                'Report rollup failed: ' . mb_substr($e->getMessage(), 0, 240),
                'danger'
            );
        }
    }

    /** @deprecated kept for old bookmarks — redirects into call summary */
    public function asrAcd(Request $r, array $p = []): Response
    {
        return $this->callSummary($r, ['slug' => 'summary-day']);
    }

    public function financial(Request $r, array $p = []): Response
    {
        [$from, $to] = $this->dateRange($r, 30);
        $group = is_string($r->query('group')) ? (string) $r->query('group') : 'day';
        $res = (new FinancialReportService($this->db()))->summary($this->scope($r), $from, $to, $group, $this->userTimezone($r));
        $sortable = ['label', 'currency', 'calls', 'failed', 'answered', 'asr', 'acd', 'talk_seconds', 'duration_min', 'revenue', 'cost', 'margin', 'margin_pct'];
        [$res, $result, $query] = $this->paginateRows($res, $r, 10, ['from' => $from, 'to' => $to, 'group' => $group], $sortable);
        return $this->view('reports/financial', [
            'title' => 'Financial Report',
            'res' => $res,
            'from' => $from,
            'to' => $to,
            'group' => $group,
            'canCarrier' => $this->scope($r)->isStaff(),
            'result' => $result,
            'query' => $query,
            'sort' => (string) ($query['sort'] ?? ''),
            'dir' => (string) ($query['dir'] ?? 'desc'),
        ]);
    }

    /** Old "CDR Failed" bookmark. Call history is the single CDR list. */
    public function cdrFailed(Request $r, array $p = []): Response
    {
        $q = $r->query;
        unset($q['disposition'], $q['failed_only']);
        $qs = http_build_query($q);
        return Response::redirect(url('/cdrs' . ($qs !== '' ? '?' . $qs : '')));
    }

    /** Post-dial delay from frozen daily summaries (survives CDR purge). */
    public function pdd(Request $r, array $p = []): Response
    {
        [$from, $to] = $this->dateRange($r, 7);
        $scope = $this->scope($r);
        $res = [
            'attempts' => 0,
            'failed' => 0,
            'answered' => 0,
            'asr' => '0.00',
            'acd' => '0.0',
            'duration_min' => '0.00',
            'avg_pdd_ms' => '0',
            'p50_ms' => '0',
            'p95_ms' => '0',
            'rows' => [],
        ];
        try {
            if ($scope->isGlobal()) {
                $st = $this->db()->prepare(
                    'SELECT COALESCE(SUM(calls),0) AS attempts,
                            COALESCE(SUM(answered),0) AS answered,
                            COALESCE(SUM(failed),0) AS failed,
                            COALESCE(SUM(session_time),0) AS seconds,
                            COALESCE(SUM(pdd_sum_ms),0) AS pdd_sum_ms,
                            COALESCE(SUM(pdd_count),0) AS pdd_count,
                            COALESCE(AVG(NULLIF(pdd_p50_ms,0)),0) AS p50_ms,
                            COALESCE(AVG(NULLIF(pdd_p95_ms,0)),0) AS p95_ms
                     FROM cdr_summary_day WHERE day >= ? AND day <= ?'
                );
                $st->execute([$from, $to]);
            } else {
                $cid = (int) ($scope->customerId ?? 0);
                $rid = (int) ($scope->resellerId ?? 0);
                $st = $this->db()->prepare(
                    'SELECT COALESCE(SUM(calls),0) AS attempts,
                            COALESCE(SUM(answered),0) AS answered,
                            COALESCE(SUM(failed),0) AS failed,
                            COALESCE(SUM(session_time),0) AS seconds,
                            COALESCE(SUM(pdd_sum_ms),0) AS pdd_sum_ms,
                            COALESCE(SUM(pdd_count),0) AS pdd_count,
                            0 AS p50_ms, 0 AS p95_ms
                     FROM cdr_summary_day_user
                     WHERE day >= ? AND day <= ?
                       AND (' . ($cid > 0 ? 'customer_id = ?' : 'reseller_id = ?') . ')'
                );
                $st->execute([$from, $to, $cid > 0 ? $cid : $rid]);
            }
            $agg = $st->fetch(\PDO::FETCH_ASSOC) ?: [];
            $attempts = (int) ($agg['attempts'] ?? 0);
            $answeredAll = (int) ($agg['answered'] ?? 0);
            $seconds = (int) ($agg['seconds'] ?? 0);
            $pddCount = (int) ($agg['pdd_count'] ?? 0);
            $stats = \Ownswitch\Services\Reports\AsrAcdService::compute($attempts, $answeredAll, $seconds);
            $res['attempts'] = $attempts;
            $res['answered'] = $answeredAll;
            $res['failed'] = (int) ($agg['failed'] ?? max(0, $attempts - $answeredAll));
            $res['asr'] = $stats['asr'];
            $res['acd'] = $stats['acd'];
            $res['duration_min'] = number_format($seconds / 60, 2, '.', '');
            $res['talk_seconds'] = $seconds;
            $res['avg_pdd_ms'] = $pddCount > 0
                ? (string) round(((float) ($agg['pdd_sum_ms'] ?? 0)) / $pddCount, 1)
                : '0';
            $res['p50_ms'] = (string) round((float) ($agg['p50_ms'] ?? 0), 1);
            $res['p95_ms'] = (string) round((float) ($agg['p95_ms'] ?? 0), 1);

            if ($scope->isStaff()) {
                $byTrunk = $this->db()->prepare(
                    "SELECT MAX(dim_label) AS label,
                            COALESCE(SUM(pdd_count),0) AS answered,
                            CASE WHEN SUM(pdd_count) > 0
                                 THEN ROUND(SUM(pdd_sum_ms) / SUM(pdd_count), 1) ELSE 0 END AS avg_pdd_ms
                     FROM cdr_summary_day_trunk
                     WHERE day >= ? AND day <= ?
                     GROUP BY trunk_id
                     HAVING answered > 0
                     ORDER BY answered DESC
                     LIMIT 50"
                );
                $byTrunk->execute([$from, $to]);
                $res['rows'] = $byTrunk->fetchAll(\PDO::FETCH_ASSOC) ?: [];
            }
        } catch (\Throwable $e) {
            error_log('[ownswitch] pdd report: ' . $e->getMessage());
        }
        $sortable = ['label', 'answered', 'avg_pdd_ms'];
        [$res, $result, $query] = $this->paginateRows($res, $r, 50, ['from' => $from, 'to' => $to], $sortable);
        return $this->view('reports/pdd', [
            'title' => 'PDD Report',
            'res' => $res,
            'from' => $from,
            'to' => $to,
            'staff' => $scope->isStaff(),
            'result' => $result,
            'query' => $query,
            'sort' => (string) ($query['sort'] ?? ''),
            'dir' => (string) ($query['dir'] ?? 'desc'),
        ]);
    }

    /** SIP response code counts for a time frame. */
    public function sipResponse(Request $r, array $p = []): Response
    {
        $window = is_string($r->query('window')) ? (string) $r->query('window') : '24h';
        if (!in_array($window, ['1h', '3h', '6h', '12h', '24h', 'today', 'custom'], true)) {
            $window = '24h';
        }
        [$from, $to] = $this->dateRange($r, 0);
        $tz = new \DateTimeZone('UTC');
        $now = new \DateTimeImmutable('now', $tz);
        if ($window === 'today') {
            $userTz = new \DateTimeZone($this->userTimezone($r));
            $startLocal = new \DateTimeImmutable('today', $userTz);
            $endLocal = $startLocal->modify('+1 day');
            $fromUtc = $startLocal->setTimezone($tz)->format('Y-m-d H:i:s');
            $toUtc = $endLocal->setTimezone($tz)->format('Y-m-d H:i:s');
            $label = 'Today';
        } elseif ($window === 'custom') {
            [$from, $to, $fromUtc, $toUtc] = $this->dateRangeUtc($r, 0);
            $label = $from . ' to ' . $to;
        } else {
            $hours = (int) $window;
            $fromUtc = $now->modify('-' . $hours . ' hours')->format('Y-m-d H:i:s');
            $toUtc = $now->modify('+1 minute')->format('Y-m-d H:i:s');
            $label = 'Last ' . $hours . ' hour' . ($hours === 1 ? '' : 's');
        }
        $scope = $this->scope($r);
        $rows = [];
        $total = 0;
        try {
            // Map UTC window onto summary calendar days (system rollup TZ ≈ report days).
            $dayFrom = substr($fromUtc, 0, 10);
            $dayTo = substr($toUtc, 0, 10);
            if ($window !== 'custom' && $window !== 'today') {
                $dayFrom = (new \DateTimeImmutable($fromUtc, new \DateTimeZone('UTC')))->format('Y-m-d');
                $dayTo = (new \DateTimeImmutable($toUtc, new \DateTimeZone('UTC')))->format('Y-m-d');
            }
            $params = [$dayFrom, $dayTo];
            $tenant = '1 = 1';
            if (!$scope->isGlobal()) {
                if ($scope->customerId !== null) {
                    $tenant = 'customer_id = ?';
                    $params[] = $scope->customerId;
                } elseif ($scope->resellerId !== null) {
                    $tenant = 'reseller_id = ?';
                    $params[] = $scope->resellerId;
                } else {
                    $tenant = '1 = 0';
                }
            }
            $st = $this->db()->prepare(
                "SELECT sip_code AS code, COALESCE(SUM(calls),0) AS calls
                 FROM cdr_summary_day_sip
                 WHERE day >= ? AND day <= ? AND ({$tenant})
                 GROUP BY sip_code
                 ORDER BY calls DESC, sip_code ASC"
            );
            $st->execute($params);
            $raw = $st->fetchAll(\PDO::FETCH_ASSOC) ?: [];
            foreach ($raw as $row) {
                $total += (int) $row['calls'];
            }
            foreach ($raw as $row) {
                $code = (int) $row['code'];
                $calls = (int) $row['calls'];
                $rows[] = [
                    'code' => $code > 0 ? (string) $code : '—',
                    'label' => $code > 0 ? SipCode::label($code) : 'No SIP code',
                    'calls' => $calls,
                    'share' => $total > 0 ? number_format($calls * 100 / $total, 1, '.', '') : '0.0',
                ];
            }
        } catch (\Throwable $e) {
            error_log('[ownswitch] sip response report: ' . $e->getMessage());
        }
        $sort = is_string($r->query('sort')) ? (string) $r->query('sort') : 'calls';
        $dir = strtolower((string) ($r->query('dir') ?? 'desc')) === 'asc' ? 'asc' : 'desc';
        $sortable = ['code', 'label', 'calls', 'share'];
        if (!in_array($sort, $sortable, true)) {
            $sort = 'calls';
        }
        usort($rows, static function (array $a, array $b) use ($sort, $dir): int {
            $va = $a[$sort] ?? '';
            $vb = $b[$sort] ?? '';
            if ($sort === 'code') {
                $cmp = ((int) (is_numeric($va) ? $va : 0)) <=> ((int) (is_numeric($vb) ? $vb : 0));
            } elseif (is_numeric($va) && is_numeric($vb)) {
                $cmp = ((float) $va <=> (float) $vb);
            } else {
                $cmp = strnatcasecmp((string) $va, (string) $vb);
            }
            return $dir === 'asc' ? $cmp : -$cmp;
        });
        $query = ['window' => $window, 'from' => $from, 'to' => $to, 'sort' => $sort, 'dir' => $dir];
        return $this->view('reports/sip_response', [
            'title' => 'SIP Response Breakdown',
            'rows' => $rows,
            'total' => $total,
            'window' => $window,
            'from' => $from,
            'to' => $to,
            'label' => $label,
            'query' => $query,
            'sort' => $sort,
            'dir' => $dir,
        ]);
    }

    /** Unrated / unattributed / rating-discrepancy CDRs. */
    public function cdrReconciliation(Request $r, array $p = []): Response
    {
        [$from, $to, $fromTs, $toTs] = $this->dateRangeUtc($r, 7);
        $focus = is_string($r->query('focus')) ? (string) $r->query('focus') : 'all';
        if (!in_array($focus, ['all', 'unrated', 'unattributed', 'discrepancy'], true)) {
            $focus = 'all';
        }
        $scope = $this->scope($r);
        [$tw, $tp] = $scope->where('owned', 'c');
        $page = max(1, (int) $r->query('page', 1));
        $per = 10;
        $issue = "(c.settlement_status IN ('unrated','unattributed') OR c.rating_discrepancy = 1)";
        $focusSql = match ($focus) {
            'unrated' => "c.settlement_status = 'unrated'",
            'unattributed' => "c.settlement_status = 'unattributed'",
            'discrepancy' => 'c.rating_discrepancy = 1',
            default => $issue,
        };
        $counts = ['unrated' => 0, 'unattributed' => 0, 'discrepancy' => 0];
        $total = 0;
        $rows = [];
        $sortable = ['id', 'setup_at', 'disposition', 'settlement_status', 'customer_charge', 'carrier_cost'];
        $sort = \Ownswitch\Support\Sql::ident(
            is_string($r->query('sort')) ? (string) $r->query('sort') : 'setup_at',
            $sortable,
            'setup_at'
        );
        $dir = \Ownswitch\Support\Sql::dir(is_string($r->query('dir')) ? (string) $r->query('dir') : 'desc');
        try {
            $cst = $this->db()->prepare(
                "SELECT
                    SUM(CASE WHEN c.settlement_status = 'unrated' THEN 1 ELSE 0 END) AS unrated,
                    SUM(CASE WHEN c.settlement_status = 'unattributed' THEN 1 ELSE 0 END) AS unattributed,
                    SUM(CASE WHEN c.rating_discrepancy = 1 THEN 1 ELSE 0 END) AS discrepancy
                 FROM cdrs c WHERE ({$tw}) AND c.setup_at >= ? AND c.setup_at < ? AND {$issue}"
            );
            $cst->execute([...$tp, $fromTs, $toTs]);
            $c = $cst->fetch(\PDO::FETCH_ASSOC) ?: [];
            $counts = [
                'unrated' => (int) ($c['unrated'] ?? 0),
                'unattributed' => (int) ($c['unattributed'] ?? 0),
                'discrepancy' => (int) ($c['discrepancy'] ?? 0),
            ];
            $stc = $this->db()->prepare(
                "SELECT COUNT(*) FROM cdrs c WHERE ({$tw}) AND c.setup_at >= ? AND c.setup_at < ? AND {$focusSql}"
            );
            $stc->execute([...$tp, $fromTs, $toTs]);
            $total = (int) $stc->fetchColumn();
            $st = $this->db()->prepare(
                "SELECT c.id, c.setup_at, c.disposition, c.settlement_status, c.rating_discrepancy,
                        c.customer_charge, c.carrier_cost
                 FROM cdrs c
                 WHERE ({$tw}) AND c.setup_at >= ? AND c.setup_at < ? AND {$focusSql}
                 ORDER BY c.`{$sort}` {$dir}, c.id DESC
                 LIMIT {$per} OFFSET " . (($page - 1) * $per)
            );
            $st->execute([...$tp, $fromTs, $toTs]);
            $rows = $st->fetchAll(\PDO::FETCH_ASSOC) ?: [];
        } catch (\Throwable $e) {
            error_log('[ownswitch] cdr reconciliation: ' . $e->getMessage());
        }
        $query = is_array($r->query) ? $r->query : [];
        $query['from'] = $from;
        $query['to'] = $to;
        $query['focus'] = $focus;
        $query['sort'] = $sort;
        $query['dir'] = strtolower($dir) === 'asc' ? 'asc' : 'desc';
        return $this->view('reports/cdr_reconciliation', [
            'title' => 'CDR Reconciliation',
            'result' => ['rows' => $rows, 'total' => $total, 'page' => $page, 'perPage' => $per, 'pages' => max(1, (int) ceil(max(0, $total) / $per))],
            'from' => $from,
            'to' => $to,
            'focus' => $focus,
            'counts' => $counts,
            'query' => $query,
            'showCost' => $scope->isStaff(),
            'sort' => (string) $query['sort'],
            'dir' => (string) $query['dir'],
        ]);
    }

    /**
     * Slice in-memory report rows for pagination; totals stay for the full set.
     *
     * @param array<string,mixed> $res
     * @param array<string,string> $keepQuery
     * @param list<string> $sortable
     * @return array{0:array<string,mixed>,1:array{rows:list<array<string,mixed>>,total:int,page:int,perPage:int,pages:int},2:array<string,string>}
     */
    private function paginateRows(array $res, Request $r, int $perPage, array $keepQuery, array $sortable = []): array
    {
        $all = array_values($res['rows'] ?? []);
        $sort = is_string($r->query('sort')) ? (string) $r->query('sort') : '';
        $dir = strtolower((string) ($r->query('dir') ?? 'desc')) === 'asc' ? 'asc' : 'desc';
        if ($sortable !== [] && $sort !== '' && in_array($sort, $sortable, true)) {
            usort($all, static function (array $a, array $b) use ($sort, $dir): int {
                $va = $a[$sort] ?? '';
                $vb = $b[$sort] ?? '';
                if (is_numeric($va) && is_numeric($vb)) {
                    $cmp = ((float) $va <=> (float) $vb);
                } else {
                    $cmp = strnatcasecmp((string) $va, (string) $vb);
                }
                return $dir === 'asc' ? $cmp : -$cmp;
            });
        } elseif ($sortable !== []) {
            $sort = '';
        }
        $total = count($all);
        $pages = max(1, (int) ceil($total / $perPage));
        $page = max(1, min($pages, (int) $r->query('page', 1)));
        $slice = array_slice($all, ($page - 1) * $perPage, $perPage);
        $res['rows'] = $slice;
        $query = $keepQuery;
        foreach ($r->query as $k => $v) {
            if (is_string($k) && is_string($v) && $k !== 'page' && !array_key_exists($k, $query)) {
                $query[$k] = $v;
            }
        }
        if ($sortable !== []) {
            if ($sort !== '') {
                $query['sort'] = $sort;
                $query['dir'] = $dir;
            } else {
                unset($query['sort'], $query['dir']);
            }
        }
        $result = [
            'rows' => $slice,
            'total' => $total,
            'page' => $page,
            'perPage' => $perPage,
            'pages' => $pages,
        ];
        return [$res, $result, $query];
    }
}
