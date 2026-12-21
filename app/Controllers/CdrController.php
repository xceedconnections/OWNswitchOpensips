<?php

declare(strict_types=1);

namespace Ownswitch\Controllers;

use Ownswitch\Http\Request;
use Ownswitch\Http\Response;
use Ownswitch\Repositories\CustomerRepository;
use Ownswitch\Services\Cdr\CdrSearchService;

final class CdrController extends BaseController
{
    /**
     * Whitelisted filters from query or POST.
     *
     * @param bool $requireDates when true, fill from/to via dateRange if missing (list/export)
     * @param bool $postFirst prefer POST body over query (delete-progress AJAX)
     * @return array<string,mixed>
     */
    private function filters(Request $r, bool $requireDates = true, bool $postFirst = false): array
    {
        $f = ['tz' => $this->userTimezone($r)];
        if ($requireDates) {
            [$from, $to] = $this->dateRange($r, 1);
            $f['from'] = $from;
            $f['to'] = $to;
        }
        foreach (['customer_id', 'carrier_id', 'src', 'dst', 'min_duration', 'from', 'to'] as $k) {
            $v = $postFirst ? $r->input($k, null) : $r->query($k);
            if (!is_string($v) || $v === '') {
                $v = $postFirst ? $r->query($k) : $r->input($k, null);
            }
            if (is_string($v) && $v !== '') {
                if (($k === 'from' || $k === 'to') && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) {
                    continue;
                }
                $f[$k] = $v;
            }
        }
        $dispositions = $this->parseDispositions($r, $postFirst);
        // First visit shows answered calls. disp=1 means the filter form was submitted with none selected (show all).
        if ($dispositions === [] && !$this->dispositionShowAll($r, $postFirst)) {
            $dispositions = ['ANSWERED'];
        }
        if ($dispositions !== []) {
            $f['dispositions'] = $dispositions;
            // Keep legacy single key for older export/UI links (comma-joined).
            $f['disposition'] = implode(',', $dispositions);
        }
        if ($requireDates && empty($f['from'])) {
            [$from, $to] = $this->dateRange($r, 1);
            $f['from'] = $from;
            $f['to'] = $to;
        }
        $f['tz'] = $this->userTimezone($r);
        return $f;
    }

    /**
     * Multi-select disposition from disposition[] / disposition (comma list).
     *
     * @return list<string>
     */
    private function parseDispositions(Request $r, bool $postFirst): array
    {
        $raw = $postFirst ? $r->input('disposition', null) : $r->query('disposition', null);
        if ($raw === null || $raw === '') {
            $raw = $postFirst ? $r->query('disposition', null) : $r->input('disposition', null);
        }
        $out = [];
        $add = static function (string $v) use (&$out): void {
            $v = trim($v);
            if ($v === '' || !isset(CdrSearchService::DISPOSITION_FILTERS[$v])) {
                return;
            }
            $out[$v] = $v;
        };
        if (is_array($raw)) {
            foreach ($raw as $item) {
                if (is_string($item) || is_int($item)) {
                    $add((string) $item);
                }
            }
        } elseif (is_string($raw) && $raw !== '') {
            foreach (preg_split('/\s*,\s*/', $raw) ?: [] as $part) {
                $add((string) $part);
            }
        }
        return array_values($out);
    }

    private function dispositionShowAll(Request $r, bool $postFirst): bool
    {
        $raw = $postFirst ? $r->input('disp', null) : $r->query('disp', null);
        if ($raw === null || $raw === '') {
            $raw = $postFirst ? $r->query('disp', null) : $r->input('disp', null);
        }
        return is_string($raw) && $raw === '1';
    }

    /** @param array<string,mixed> $query @param array<string,mixed> $f @return array<string,mixed> */
    private function withDispositionQuery(array $query, array $f, Request $r): array
    {
        if (!empty($f['dispositions']) && is_array($f['dispositions'])) {
            $query['disposition'] = array_values($f['dispositions']);
            unset($query['disp']);
        } elseif ($this->dispositionShowAll($r, false)) {
            $query['disp'] = '1';
            unset($query['disposition']);
        }
        return $query;
    }

    /**
     * Filters for Delete filtered — must use the posted search snapshot, never widen to all-time.
     *
     * @return array<string,mixed>|null null when from/to are missing (refuse full wipe)
     */
    private function filtersForFilteredDelete(Request $r): ?array
    {
        // Do not default dates — missing from/to would otherwise delete far more than the UI shows.
        $f = $this->filters($r, false, true);
        $from = is_string($f['from'] ?? null) ? (string) $f['from'] : '';
        $to = is_string($f['to'] ?? null) ? (string) $f['to'] : '';
        if ($from === '' || $to === ''
            || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)
            || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) {
            return null;
        }
        if ($from > $to) {
            [$from, $to] = [$to, $from];
        }
        $f['from'] = $from;
        $f['to'] = $to;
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
        $query = $this->withDispositionQuery($r->query, $f, $r);
        $query['sort'] = in_array($sort, CdrSearchService::SORTABLE, true) ? $sort : 'setup_at';
        $query['dir'] = strtolower($dir) === 'asc' ? 'asc' : 'desc';
        return $this->view('cdr/search', [
            'title' => 'Call history',
            'result' => $res, 'f' => $f, 'customers' => $customers, 'carriers' => $carriers,
            'dispositions' => CdrSearchService::DISPOSITION_FILTERS, 'showCost' => $scope->isStaff(), 'query' => $query,
            'canDelete' => $scope->isStaff() || $scope->isGlobal(),
            'showSipTrace' => !$scope->isCustomerRole(),
        ]);
    }

    public function show(Request $r, array $p): Response
    {
        $row = (new CdrSearchService($this->db()))->find($this->scope($r), (int) $p['id']);
        if ($row === null) {
            return $this->notFound('CDR not found');
        }
        $legs = [];
        $showSipTrace = !$this->scope($r)->isCustomerRole();
        if ($showSipTrace) {
            try {
                $legs = $this->loadAttemptLegs($row);
            } catch (\Throwable) {
                $legs = [];
            }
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
        $vendorDial = '';
        $trunkCodecs = '';
        $trunkHost = '';
        $trunkPort = 5060;
        $trunkById = [];
        $trunkIds = [];
        foreach ($legs as $leg) {
            $tid = (int) ($leg['carrier_trunk_id'] ?? 0);
            if ($tid > 0) {
                $trunkIds[$tid] = true;
            }
        }
        $trunkId = (int) ($row['carrier_trunk_id'] ?? 0);
        if ($trunkId > 0) {
            $trunkIds[$trunkId] = true;
        }
        if ($trunkIds !== []) {
            try {
                $ph = implode(',', array_fill(0, count($trunkIds), '?'));
                $stTrunks = $this->db()->prepare(
                    "SELECT id, name, host, port, add_prefix, remove_prefix, dst_format, codecs
                     FROM carrier_trunks WHERE id IN ({$ph})"
                );
                $stTrunks->execute(array_map('intval', array_keys($trunkIds)));
                foreach ($stTrunks->fetchAll(\PDO::FETCH_ASSOC) ?: [] as $t) {
                    $trunkById[(int) $t['id']] = $t;
                }
            } catch (\Throwable) {
                $trunkById = [];
            }
        }
        $baseDst = trim((string) ($row['dst_normalized'] ?? ''));
        if ($baseDst === '') {
            $baseDst = trim((string) ($row['dst_raw'] ?? ''));
        }
        if ($trunkId > 0 && isset($trunkById[$trunkId])) {
            $trunk = $trunkById[$trunkId];
            $trunkCodecs = trim((string) ($trunk['codecs'] ?? ''));
            $trunkHost = trim((string) ($trunk['host'] ?? ''));
            $trunkPort = (int) ($trunk['port'] ?? 5060);
            if ($trunkPort <= 0) {
                $trunkPort = 5060;
            }
            $vendorDial = \Ownswitch\Support\TrunkDial::toVendor($baseDst, $trunk);
        }
        // Prefer explicit annotation if present in sip_trace
        if (preg_match('/(?:^|\n)\s*Vendor dial\s*:\s*([^\r\n]+)/i', (string) ($row['sip_trace'] ?? ''), $vm)) {
            $annotated = trim($vm[1]);
            if ($annotated !== '') {
                $vendorDial = $annotated;
            }
        }
        foreach ($legs as &$leg) {
            $leg['sip_code_label'] = \Ownswitch\Support\SipCode::label((int) ($leg['sip_code'] ?? 0));
            $tid = (int) ($leg['carrier_trunk_id'] ?? 0);
            $t = $tid > 0 ? ($trunkById[$tid] ?? null) : null;
            if (is_array($t)) {
                if (trim((string) ($leg['trunk_name'] ?? '')) === '' && trim((string) ($t['name'] ?? '')) !== '') {
                    $leg['trunk_name'] = (string) $t['name'];
                }
                $leg['trunk_host'] = trim((string) ($t['host'] ?? ''));
                $p = (int) ($t['port'] ?? 5060);
                $leg['trunk_port'] = $p > 0 ? $p : 5060;
                $leg['vendor_dial'] = \Ownswitch\Support\TrunkDial::toVendor($baseDst, $t);
            } else {
                $leg['trunk_host'] = '';
                $leg['trunk_port'] = 5060;
                $leg['vendor_dial'] = $vendorDial;
            }
        }
        unset($leg);
        $row['trunk_host'] = $trunkHost;
        $row['trunk_port'] = $trunkPort;
        $row['vendor_dial'] = $vendorDial;

        $codecHint = isset($row['codec']) ? (string) $row['codec'] : null;
        $sipTraceView = \Ownswitch\Support\SipTracePresenter::present(
            trim((string) ($row['sip_trace'] ?? '')),
            $codecHint
        );
        $usedCodec = $sipTraceView['codec'] ?? null;
        if (($usedCodec === null || $usedCodec === '') && trim((string) ($codecHint ?? '')) !== '') {
            $usedCodec = \Ownswitch\Support\SipTracePresenter::normalizeCodec((string) $codecHint);
        }
        // Answered calls with no ACC codec yet: use first non-DTMF from trunk, then SIP account.
        if (($usedCodec === null || $usedCodec === '')
            && strtoupper((string) ($row['disposition'] ?? '')) === 'ANSWERED'
        ) {
            $usedCodec = $this->firstAudioCodec($trunkCodecs);
            if ($usedCodec === null && $sipUser !== '') {
                try {
                    $stCod = $this->db()->prepare('SELECT codecs FROM sip_accounts WHERE username = ? LIMIT 1');
                    $stCod->execute([$sipUser]);
                    $usedCodec = $this->firstAudioCodec((string) ($stCod->fetchColumn() ?: ''));
                } catch (\Throwable) {
                    $usedCodec = null;
                }
            }
        }
        if ($usedCodec !== null && $usedCodec !== '') {
            $sipTraceView['codec'] = $usedCodec;
            $friendly = \Ownswitch\Support\SipCodecs::displayShort($usedCodec);
            $sipTraceView['codec_label'] = $friendly !== '' ? $friendly : $usedCodec;
        }

        // Recording chip comes from sip_trace stamp saved at ingest — no recordings/CDR re-scan.
        return $this->view('cdr/show', [
            'title' => 'CDR #' . $row['id'],
            'cdr' => $row,
            'showCost' => $this->scope($r)->isStaff(),
            'showSipTrace' => $showSipTrace,
            'legs' => $legs,
            'backUrl' => $this->safeCdrBackUrl($r),
            'webClientIp' => $webClientIp,
            'sipTraceView' => $sipTraceView,
            'vendorDial' => $vendorDial,
            'usedCodec' => $usedCodec,
        ]);
    }

    /** First non-DTMF codec token from a stored codecs list. */
    /**
     * Failover legs for SIP call path. Prefer cdr_id; also match Call-ID from this
     * tenant-scoped CDR so UNO→Peer attempts appear even when legs were stored first.
     *
     * @param array<string,mixed> $row
     * @return list<array<string,mixed>>
     */
    private function loadAttemptLegs(array $row): array
    {
        $cdrId = (int) ($row['id'] ?? 0);
        $callId = trim((string) ($row['sip_call_id'] ?? ''));
        if ($cdrId <= 0 && $callId === '') {
            return [];
        }
        $sql = 'SELECT * FROM cdr_attempt_legs WHERE ';
        $params = [];
        if ($cdrId > 0 && $callId !== '') {
            $sql .= 'cdr_id = ? OR sip_call_id = ?';
            $params = [$cdrId, $callId];
        } elseif ($cdrId > 0) {
            $sql .= 'cdr_id = ?';
            $params = [$cdrId];
        } else {
            $sql .= 'sip_call_id = ?';
            $params = [$callId];
        }
        // Chronological first; on ties put failures before the answered winner
        // so UNO 401 → Peer 200 shows as Primary / Failover.
        $sql .= ' ORDER BY COALESCE(occurred_at, created_at) ASC,'
            . ' CASE'
            . '   WHEN IFNULL(sip_code,0) >= 400 THEN 0'
            . "   WHEN UPPER(IFNULL(disposition,'')) IN ('FAILED','NO_ANSWER','BUSY','CANCELLED','CAP') THEN 0"
            . "   WHEN IFNULL(sip_code,0) = 200 OR UPPER(IFNULL(disposition,'')) = 'ANSWERED' THEN 2"
            . '   ELSE 1 END ASC, id ASC';
        $st = $this->db()->prepare($sql);
        $st->execute($params);
        $legs = $st->fetchAll(\PDO::FETCH_ASSOC) ?: [];
        if ($legs === []) {
            return [];
        }
        // Deduplicate by id, renumber attempts chronologically for display.
        $seen = [];
        $out = [];
        $n = 0;
        foreach ($legs as $leg) {
            $id = (int) ($leg['id'] ?? 0);
            if ($id > 0 && isset($seen[$id])) {
                continue;
            }
            if ($id > 0) {
                $seen[$id] = true;
            }
            $n++;
            $leg['attempt_no'] = $n;
            $out[] = $leg;
        }
        // Bind orphan legs to the answered CDR so list views see them too.
        if ($cdrId > 0 && $callId !== '' && strtoupper((string) ($row['disposition'] ?? '')) === 'ANSWERED') {
            try {
                $this->db()->prepare(
                    'UPDATE cdr_attempt_legs SET cdr_id = ? WHERE sip_call_id = ? AND (cdr_id IS NULL OR cdr_id = 0)'
                )->execute([$cdrId, $callId]);
                if ($out !== []) {
                    $this->db()->prepare('UPDATE cdr_attempt_legs SET cdr_id = ? WHERE sip_call_id = ?')
                        ->execute([$cdrId, $callId]);
                }
            } catch (\Throwable) {
            }
        }
        return $out;
    }

    private function firstAudioCodec(string $raw): ?string
    {
        foreach (\Ownswitch\Support\SipCodecs::normalizeList($raw) as $code) {
            if (strcasecmp($code, 'telephone-event') === 0) {
                continue;
            }
            return $code;
        }
        return null;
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
        $query = $this->withDispositionQuery($r->query, $f, $r);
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
            'showSipTrace' => !$scope->isCustomerRole(),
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
        $mode = strtolower(trim((string) $r->input('mode', 'selected')));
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
            $filt = $this->filtersForFilteredDelete($r);
            if ($filt === null) {
                return $this->redirect($r, '/cdrs', 'Delete filtered needs From/To dates matching your search.', 'warning');
            }
            $n = $svc->deleteFiltered($scope, $filt);
        } elseif ($mode === 'all') {
            $n = $svc->deleteFiltered($scope, ['from' => '2000-01-01', 'to' => gmdate('Y-m-d'), 'tz' => $this->userTimezone($r)]);
        }
        $this->audit($r, 'cdr_delete', 'cdrs', null, null, ['mode' => $mode, 'count' => $n]);
        $qs = http_build_query(array_filter(
            $mode === 'filtered' ? ($this->filtersForFilteredDelete($r) ?? $this->filters($r)) : $this->filters($r),
            'is_string'
        ));
        return $this->redirect($r, '/cdrs' . ($qs !== '' ? '?' . $qs : ''), "Deleted {$n} CDR(s).", $n > 0 ? 'success' : 'warning');
    }

    /** Chunked delete with JSON progress (progress modal). */
    public function deleteProgress(Request $r, array $p = []): Response
    {
        $scope = $this->scope($r);
        if (!$scope->isStaff() && !$scope->isGlobal()) {
            return Response::json(['ok' => false, 'detail' => 'Forbidden'], 403);
        }
        $mode = strtolower(trim((string) $r->input('mode', 'selected')));
        $phase = strtolower(trim((string) $r->input('phase', 'delete')));
        $svc = new CdrSearchService($this->db());
        if ($mode === 'all') {
            $filters = ['from' => '2000-01-01', 'to' => gmdate('Y-m-d'), 'tz' => $this->userTimezone($r)];
        } elseif ($mode === 'filtered') {
            $filters = $this->filtersForFilteredDelete($r);
            if ($filters === null) {
                return Response::json([
                    'ok' => false,
                    'detail' => 'Delete filtered requires From/To dates from the current search. Apply a date range and try again.',
                ], 400);
            }
        } else {
            $filters = $this->filters($r, true, true);
        }

        if ($phase === 'count') {
            try {
                if ($mode === 'selected') {
                    $raw = $r->input('ids', []);
                    $ids = is_array($raw) ? $raw : (is_string($raw) ? (preg_split('/[\s,]+/', $raw) ?: []) : []);
                    $total = count(array_unique(array_filter(array_map('intval', $ids), static fn ($i) => $i > 0)));
                } else {
                    $total = $svc->countMatching($scope, $filters);
                }
            } catch (\Throwable $e) {
                return Response::json([
                    'ok' => false,
                    'detail' => 'Count failed: ' . $e->getMessage(),
                ], 500);
            }
            $rangeNote = ($mode === 'filtered' && isset($filters['from'], $filters['to']))
                ? " ({$filters['from']} → {$filters['to']})"
                : '';
            return Response::json([
                'ok' => true,
                'phase' => 'count',
                'total' => $total,
                'remaining' => $total,
                'deleted' => 0,
                'done' => $total === 0,
                'percent' => $total === 0 ? 100 : 0,
                'filters' => $mode === 'filtered' ? [
                    'from' => $filters['from'] ?? null,
                    'to' => $filters['to'] ?? null,
                ] : null,
                'detail' => $total === 0
                    ? 'Nothing to delete.'
                    : ("Found {$total} CDR(s) to delete{$rangeNote}."),
            ]);
        }

        // One chunk per request (10k) — short enough for proxy/PHP limits.
        if (\function_exists('set_time_limit')) {
            @set_time_limit(120);
        }
        $raw = $r->input('ids', []);
        $ids = is_array($raw) ? $raw : (is_string($raw) ? (preg_split('/[\s,]+/', $raw) ?: []) : []);
        $batch = (int) $r->input('batch', 10000);
        if ($batch > 10000) {
            $batch = 10000;
        }
        try {
            $res = $svc->deleteChunk($scope, $mode, $filters, array_map('intval', $ids), $batch);
        } catch (\Throwable $e) {
            return Response::json([
                'ok' => false,
                'detail' => 'Delete chunk failed: ' . $e->getMessage(),
            ], 500);
        }
        $totalHint = max(0, (int) $r->input('total', 0));
        $chunkDeleted = max(0, (int) ($res['deleted'] ?? 0));
        $priorDeleted = max(0, (int) $r->input('deleted_so_far', 0));
        $estimate = !empty($res['estimate_remaining']);
        $done = !empty($res['done']);

        // Accumulate deleted; for filtered/all skip COUNT and derive remaining from total − deleted.
        $deletedSoFar = $priorDeleted + $chunkDeleted;
        if ($mode === 'filtered' || $mode === 'all') {
            if ($totalHint > 0) {
                $deletedSoFar = min($totalHint, $deletedSoFar);
            }
            if ($done) {
                if ($totalHint > 0) {
                    $deletedSoFar = $totalHint;
                }
                $remaining = 0;
            } elseif ($estimate || $totalHint > 0) {
                $remaining = $totalHint > 0 ? max(0, $totalHint - $deletedSoFar) : max(0, (int) ($res['remaining'] ?? 0));
                $done = $remaining === 0;
            } else {
                $remaining = max(0, (int) ($res['remaining'] ?? 0));
                $done = $done || $remaining === 0;
            }
        } else {
            $remaining = max(0, (int) ($res['remaining'] ?? 0));
            if ($totalHint <= 0) {
                $totalHint = $deletedSoFar + $remaining;
            }
            $deletedSoFar = $totalHint > 0 ? min($totalHint, $deletedSoFar) : $deletedSoFar;
            $done = $done || $remaining === 0;
        }

        $percent = $done
            ? 100
            : ($totalHint > 0
                ? (int) min(99, max(0, (int) floor(($deletedSoFar / $totalHint) * 100)))
                : 0);

        try {
            $this->audit($r, 'cdr_delete_chunk', 'cdrs', null, null, [
                'mode' => $mode,
                'deleted' => $chunkDeleted,
                'remaining' => $remaining,
                'done' => $done,
            ]);
        } catch (\Throwable) {
        }
        return Response::json([
            'ok' => (bool) ($res['ok'] ?? false),
            'phase' => 'delete',
            'detail' => (string) ($res['detail'] ?? ''),
            'deleted' => $chunkDeleted,
            'deleted_so_far' => $deletedSoFar,
            'remaining' => $remaining,
            'total' => $totalHint,
            'percent' => $percent,
            'done' => $done,
            'next_ids' => $res['next_ids'] ?? [],
            'batch' => (int) ($res['batch'] ?? $batch),
            'filters' => ($mode === 'filtered') ? [
                'from' => $filters['from'] ?? null,
                'to' => $filters['to'] ?? null,
            ] : null,
        ]);
    }
}
