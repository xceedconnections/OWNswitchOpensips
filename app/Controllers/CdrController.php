<?php

declare(strict_types=1);

namespace Ownswitch\Controllers;

use Ownswitch\Http\Request;
use Ownswitch\Http\Response;
use Ownswitch\Repositories\CustomerRepository;
use Ownswitch\Services\Cdr\CdrSearchService;

final class CdrController extends BaseController
{
    /** @return array<string,mixed> whitelisted string filters from query or POST */
    private function filters(Request $r, bool $requireDates = true): array
    {
        $f = ['tz' => $this->userTimezone($r)];
        if ($requireDates) {
            [$from, $to] = $this->dateRange($r, 1);
            $f['from'] = $from;
            $f['to'] = $to;
        }
        foreach (['customer_id', 'carrier_id', 'src', 'dst', 'disposition', 'min_duration', 'from', 'to'] as $k) {
            $v = $r->query($k);
            if (!is_string($v) || $v === '') {
                $v = $r->input($k, null);
            }
            if (is_string($v) && $v !== '') {
                if (($k === 'from' || $k === 'to') && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) {
                    continue;
                }
                $f[$k] = $v;
            }
        }
        if ($requireDates && empty($f['from'])) {
            [$from, $to] = $this->dateRange($r, 1);
            $f['from'] = $from;
            $f['to'] = $to;
        }
        $f['tz'] = $this->userTimezone($r);
        return $f;
    }

    public function index(Request $r, array $p = []): Response
    {
        $scope = $this->scope($r);
        $svc = new CdrSearchService($this->db());
        $f = $this->filters($r);
        $sort = is_string($r->query('sort')) ? (string) $r->query('sort') : 'setup_at';
        $dir = is_string($r->query('dir')) ? (string) $r->query('dir') : 'desc';
        $res = $svc->search($scope, $f, (int) $r->query('page', 1), 10, $sort, $dir);
        $customers = [];
        if (!$scope->isCustomerRole()) {
            foreach ((new CustomerRepository($this->db()))->all($scope, [], 500, 'name') as $c) {
                $customers[$c['id']] = $c['name'];
            }
        }
        $carriers = [];
        if ($scope->isGlobal()) {
            foreach ($this->db()->query('SELECT id, name FROM carriers ORDER BY name LIMIT 500')->fetchAll() as $c) {
                $carriers[$c['id']] = $c['name'];
            }
        }
        $query = $r->query;
        $query['sort'] = in_array($sort, CdrSearchService::SORTABLE, true) ? $sort : 'setup_at';
        $query['dir'] = strtolower($dir) === 'asc' ? 'asc' : 'desc';
        return $this->view('cdr/search', [
            'title' => 'Call history',
            'result' => $res, 'f' => $f, 'customers' => $customers, 'carriers' => $carriers,
            'dispositions' => CdrSearchService::DISPOSITION_FILTERS, 'showCost' => $scope->isStaff(), 'query' => $query,
            'canDelete' => $scope->isStaff() || $scope->isGlobal(),
        ]);
    }

    public function show(Request $r, array $p): Response
    {
        $row = (new CdrSearchService($this->db()))->find($this->scope($r), (int) $p['id']);
        if ($row === null) {
            return $this->notFound('CDR not found');
        }
        $legs = [];
        try {
            // Bind by tenant-scoped CDR id only (never by Call-ID alone — prevents cross-tenant leg leak).
            $st = $this->db()->prepare(
                'SELECT * FROM cdr_attempt_legs WHERE cdr_id = ? ORDER BY attempt_no ASC, id ASC'
            );
            $st->execute([(int) $row['id']]);
            $legs = $st->fetchAll(\PDO::FETCH_ASSOC) ?: [];
            foreach ($legs as &$leg) {
                $leg['sip_code_label'] = \Ownswitch\Support\SipCode::label((int) ($leg['sip_code'] ?? 0));
            }
            unset($leg);
        } catch (\Throwable) {
        }
        $webClientIp = '';
        $sipUser = trim((string) ($row['sip_username'] ?? ''));
        if ($sipUser !== '') {
            try {
                $stWeb = $this->db()->prepare(
                    'SELECT web_client_ip FROM sip_accounts WHERE username = ? LIMIT 1'
                );
                $stWeb->execute([$sipUser]);
                $webClientIp = \Ownswitch\Support\CallerIp::usable((string) ($stWeb->fetchColumn() ?: ''));
            } catch (\Throwable) {
                $webClientIp = '';
            }
        }
        return $this->view('cdr/show', [
            'title' => 'CDR #' . $row['id'],
            'cdr' => $row,
            'showCost' => $this->scope($r)->isStaff(),
            'legs' => $legs,
            'backUrl' => $this->safeCdrBackUrl($r),
            'webClientIp' => $webClientIp,
        ]);
    }

    /**
     * Latest CDR — most recent 100 CDRs with the same filters as /cdrs (dates optional).
     */
    public function later(Request $r, array $p = []): Response
    {
        $scope = $this->scope($r);
        $svc = new CdrSearchService($this->db());
        $perPage = 25;
        $cap = 100;
        $page = max(1, (int) $r->query('page', 1));
        $maxPage = (int) ceil($cap / $perPage);
        if ($page > $maxPage) {
            $page = $maxPage;
        }
        $f = $this->filters($r, false);
        $sort = is_string($r->query('sort')) ? (string) $r->query('sort') : 'setup_at';
        $dir = is_string($r->query('dir')) ? (string) $r->query('dir') : 'desc';
        $sort = in_array($sort, CdrSearchService::SORTABLE, true) ? $sort : 'setup_at';
        $dir = strtolower($dir) === 'asc' ? 'asc' : 'desc';
        $res = $svc->search($scope, $f, $page, $perPage, $sort, $dir);
        if ($res['total'] > $cap) {
            $res['total'] = $cap;
            $res['pages'] = $maxPage;
        } else {
            $res['pages'] = max(1, (int) ceil($res['total'] / $perPage));
        }
        // Keep page in result for pagination + return links.
        $res['page'] = $page;
        $res['perPage'] = $perPage;
        $customers = [];
        if (!$scope->isCustomerRole()) {
            foreach ((new CustomerRepository($this->db()))->all($scope, [], 500, 'name') as $c) {
                $customers[$c['id']] = $c['name'];
            }
        }
        $carriers = [];
        if ($scope->isGlobal()) {
            foreach ($this->db()->query('SELECT id, name FROM carriers ORDER BY name LIMIT 500')->fetchAll() as $c) {
                $carriers[$c['id']] = $c['name'];
            }
        }
        $query = $r->query;
        $query['sort'] = $sort;
        $query['dir'] = $dir;
        $query['page'] = (string) $page;
        return $this->view('cdr/search', [
            'title' => 'Latest CDR',
            'result' => $res,
            'f' => $f,
            'customers' => $customers,
            'carriers' => $carriers,
            'dispositions' => CdrSearchService::DISPOSITION_FILTERS,
            'showCost' => $scope->isStaff(),
            'query' => $query,
            'canDelete' => false,
            'laterCdr' => true,
            'listBase' => '/reports/latest-cdr',
        ]);
    }

    /** Allow Back from CDR detail to Latest CDR (with page) or filtered CDR search. */
    private function safeCdrBackUrl(Request $r): string
    {
        $ret = trim((string) $r->query('return', ''));
        if ($ret === '' || str_contains($ret, '://') || str_starts_with($ret, '//') || !str_starts_with($ret, '/')) {
            return '/cdrs';
        }
        if (!preg_match('#^/(cdrs|reports/latest-cdr|reports/later-cdr)(/|\?|$)#', $ret)) {
            return '/cdrs';
        }
        return $ret;
    }

    public function export(Request $r, array $p = []): Response
    {
        $scope = $this->scope($r);
        $filters = $this->filters($r);
        $svc = new CdrSearchService($this->db());
        $fmt = strtolower((string) $r->query('format', 'csv'));
        $this->audit($r, 'cdr_export', 'cdrs', null, null, $filters + ['format' => $fmt]);
        $filename = 'cdrs-' . gmdate('Ymd-His') . ($fmt === 'excel' || $fmt === 'xls' ? '.xls' : '.csv');
        $ctype = ($fmt === 'excel' || $fmt === 'xls')
            ? 'application/vnd.ms-excel; charset=UTF-8'
            : 'text/csv; charset=UTF-8';
        return Response::stream(
            static function () use ($svc, $scope, $filters): void {
                $svc->exportCsv($scope, $filters, static function (string $chunk): void {
                    echo $chunk;
                });
            },
            $ctype,
            ['Content-Disposition' => 'attachment; filename="' . $filename . '"']
        );
    }

    public function delete(Request $r, array $p = []): Response
    {
        $scope = $this->scope($r);
        if (!$scope->isStaff() && !$scope->isGlobal()) {
            return $this->forbidden();
        }
        $mode = (string) $r->input('mode', 'selected');
        $svc = new CdrSearchService($this->db());
        $n = 0;
        if ($mode === 'selected') {
            $raw = $r->input('ids', []);
            $ids = [];
            if (is_array($raw)) {
                $ids = $raw;
            } elseif (is_string($raw)) {
                $ids = preg_split('/[\s,]+/', $raw) ?: [];
            }
            $n = $svc->deleteByIds($scope, array_map('intval', $ids));
        } elseif ($mode === 'filtered') {
            $n = $svc->deleteFiltered($scope, $this->filters($r));
        } elseif ($mode === 'all') {
            $n = $svc->deleteFiltered($scope, ['from' => '2000-01-01', 'to' => gmdate('Y-m-d')]);
        }
        $this->audit($r, 'cdr_delete', 'cdrs', null, null, ['mode' => $mode, 'count' => $n]);
        $qs = http_build_query(array_filter($this->filters($r), 'is_string'));
        return $this->redirect($r, '/cdrs' . ($qs !== '' ? '?' . $qs : ''), "Deleted {$n} CDR(s).", $n > 0 ? 'success' : 'warning');
    }
}
