<?php

declare(strict_types=1);

namespace Ownswitch\Services\Cdr;

use Ownswitch\Support\CapBlockNote;
use Ownswitch\Support\SipCode;
use Ownswitch\Repositories\AreaCodeRepository;
use Ownswitch\Support\Destination;
use Ownswitch\Support\NumberSearch;
use Ownswitch\Support\TenantScope;
use PDO;

/** Tenant-scoped, injection-safe CDR search with CSV export. */
final class CdrSearchService
{
    public const SORTABLE = ['id', 'setup_at', 'duration_actual', 'customer_charge', 'carrier_cost', 'disposition', 'dst_normalized', 'src', 'customer_id'];
    /** Classic ACC dispositions stored on cdrs.disposition. */
    public const DISPOSITIONS = ['ANSWERED', 'NO_ANSWER', 'BUSY', 'FAILED', 'CANCELLED', 'SUSPENDED'];
    /**
     * CDR filter dropdown: classic dispositions + wallet/CAP/CLI result codes.
     * Specials filter on failure_reason (Result column), not disposition alone.
     *
     * @var array<string,string> filter value => label
     */
    public const DISPOSITION_FILTERS = [
        'ANSWERED' => 'ANSWERED',
        'NO_ANSWER' => 'NO_ANSWER',
        'BUSY' => 'BUSY',
        'FAILED' => 'FAILED',
        'CANCELLED' => 'CANCELLED',
        'SUSPENDED' => 'Suspended',
        'N-B' => 'No Balance',
        'R-R' => 'Reserve Restricted',
        'UCAP' => 'User CAP',
        'TCAP' => 'Trunk CAP',
        'CLI' => 'CLI restricted',
        'CONGESTION' => 'Congestion',
        'CC-CPS' => 'CC-CPS limited',
        'UNRATED' => 'Unrated Destination',
        'NO_ACCT' => 'Account Unavailable',
    ];

    public function __construct(private PDO $pdo)
    {
        (new CdrIdentityService($pdo))->ensureColumns();
    }

    /**
     * @param array<string,mixed> $f from,to (Y-m-d), customer_id, carrier_id, src, dst, disposition, min_duration, q
     * @return array{0:string,1:list<mixed>}
     */
    public function where(TenantScope $scope, array $f): array
    {
        [$sql, $params] = $scope->where('owned', 'c');
        $w = ["({$sql})"];
        $from = $this->date($f['from'] ?? null);
        $to = $this->date($f['to'] ?? null);
        $tz = \Ownswitch\Support\Timezone::normalize(is_string($f['tz'] ?? null) ? (string) $f['tz'] : 'UTC');
        if ($from && $to) {
            [$fromUtc, $toUtc] = \Ownswitch\Support\Timezone::localDayRangeToUtc($from, $to, $tz);
            $w[] = 'c.setup_at >= ?';
            $params[] = $fromUtc;
            $w[] = 'c.setup_at < ?';
            $params[] = $toUtc;
        } elseif ($from) {
            [$fromUtc] = \Ownswitch\Support\Timezone::localDayRangeToUtc($from, $from, $tz);
            $w[] = 'c.setup_at >= ?';
            $params[] = $fromUtc;
        } elseif ($to) {
            [, $toUtc] = \Ownswitch\Support\Timezone::localDayRangeToUtc($to, $to, $tz);
            $w[] = 'c.setup_at < ?';
            $params[] = $toUtc;
        }
        foreach (['customer_id', 'carrier_id', 'reseller_id'] as $k) {
            if (isset($f[$k]) && $f[$k] !== '' && ctype_digit((string) $f[$k])) {
                if ($k === 'carrier_id' && !$scope->isGlobal()) {
                    continue;   // customers must not probe carrier-side data
                }
                $w[] = "c.{$k} = ?";
                $params[] = (int) $f[$k];
            }
        }
        if (!empty($f['src']) && is_string($f['src'])) {
            [$srcSql, $srcParams] = NumberSearch::matchClause(
                ['c.src'],
                $f['src']
            );
            if ($srcSql !== null) {
                $w[] = $srcSql;
                array_push($params, ...$srcParams);
            }
        }
        if (!empty($f['dst']) && is_string($f['dst'])) {
            [$dstSql, $dstParams] = NumberSearch::matchClause(
                [
                    'c.dst_normalized',
                    'c.dst_raw',
                ],
                $f['dst']
            );
            if ($dstSql !== null) {
                $w[] = $dstSql;
                array_push($params, ...$dstParams);
            }
        }
        $dispList = [];
        if (!empty($f['dispositions']) && is_array($f['dispositions'])) {
            foreach ($f['dispositions'] as $d) {
                if (is_string($d) || is_int($d)) {
                    $dv = trim((string) $d);
                    if ($dv !== '' && isset(self::DISPOSITION_FILTERS[$dv])) {
                        $dispList[$dv] = $dv;
                    }
                }
            }
        } elseif (!empty($f['disposition']) && is_string($f['disposition'])) {
            foreach (preg_split('/\s*,\s*/', (string) $f['disposition']) ?: [] as $part) {
                $dv = trim((string) $part);
                if ($dv !== '' && isset(self::DISPOSITION_FILTERS[$dv])) {
                    $dispList[$dv] = $dv;
                }
            }
        }
        if ($dispList !== []) {
            $or = [];
            $orParams = [];
            foreach (array_values($dispList) as $disp) {
                if (in_array($disp, self::DISPOSITIONS, true)) {
                    $or[] = 'c.disposition = ?';
                    $orParams[] = $disp;
                } else {
                    // Wallet / CAP / CLI blocks are stored as FAILED + failure_reason text.
                    [$reasonSql, $reasonParams] = $this->dispositionReasonClause($disp);
                    if ($reasonSql !== null) {
                        $or[] = '(' . $reasonSql . ')';
                        array_push($orParams, ...$reasonParams);
                    }
                }
            }
            if ($or !== []) {
                $w[] = '(' . implode(' OR ', $or) . ')';
                array_push($params, ...$orParams);
            }
        }
        if (isset($f['min_duration']) && ctype_digit((string) $f['min_duration']) && $f['min_duration'] !== '') {
            $w[] = 'c.duration_actual >= ?';
            $params[] = (int) $f['min_duration'];
        }
        return [implode(' AND ', $w), $params];
    }

    /**
     * Pick a stable index so date-range CDR list / count / delete do not skip-scan a useless customer_id index.
     *
     * @param array<string,mixed> $f
     */
    private function cdrFrom(array $f): string
    {
        $dst = trim((string) ($f['dst'] ?? ''));
        $src = trim((string) ($f['src'] ?? ''));
        if ($dst !== '') {
            return 'cdrs c FORCE INDEX (ix_cdr_dst_time)';
        }
        if ($src !== '') {
            return 'cdrs c FORCE INDEX (ix_cdr_src_time)';
        }
        return 'cdrs c FORCE INDEX (ix_cdr_setup_id)';
    }

    /**
     * SQL for Result-column filters (N-B / UCAP / TCAP / CLI) via failure_reason.
     *
     * @return array{0:?string,1:list<string>}
     */
    private function dispositionReasonClause(string $code): array
    {
        $fr = 'COALESCE(c.failure_reason, \'\')';
        return match ($code) {
            'N-B' => [
                "((c.sip_response = 402 OR {$fr} LIKE ? OR {$fr} LIKE ? OR {$fr} LIKE ? OR {$fr} = ? OR {$fr} LIKE ?) AND {$fr} NOT LIKE ? AND {$fr} NOT LIKE ? AND {$fr} <> ?)",
                ['%No Balance%', '%no balance%', '%Payment Required%', 'N-B', '402%', '%Reserve Restricted%', '%reserve restricted%', 'R-R'],
            ],
            'R-R' => [
                "({$fr} LIKE ? OR {$fr} LIKE ? OR {$fr} LIKE ? OR {$fr} = ? OR {$fr} = ?)",
                ['%Reserve Restricted%', '%reserve restricted%', '%reserve-restricted%', 'R-R', '402 Reserve Restricted'],
            ],
            'UCAP', 'U-C' => [
                "({$fr} LIKE ? OR {$fr} LIKE ? OR {$fr} LIKE ? OR {$fr} LIKE ? OR {$fr} = ? OR {$fr} = ?)",
                ['%Blocked by user CAP%', '%User Rate Cap%', '%user cap%', '%UCAP%', 'UCAP', 'U-C'],
            ],
            'TCAP', 'T-C' => [
                "({$fr} LIKE ? OR {$fr} LIKE ? OR {$fr} LIKE ? OR {$fr} LIKE ? OR {$fr} = ? OR {$fr} = ? OR {$fr} = ?)",
                ['%Blocked by trunk CAP%', '%Trunk Rate Cap%', '%trunk cap%', '%TCAP%', 'TCAP', 'T-C', 'Rate Cap Exceeded'],
            ],
            'CLI' => [
                "({$fr} LIKE ? OR {$fr} = ?)",
                ['%CLI restricted%', 'CLI restricted'],
            ],
            'CONGESTION' => [
                "({$fr} LIKE ? OR {$fr} = ? OR (c.sip_response = 503 AND {$fr} LIKE ?))",
                ['%Congestion%', 'Congestion', '%Congestion%'],
            ],
            'CC-CPS' => [
                "(c.disposition = ? OR {$fr} LIKE ? OR {$fr} = ?)",
                ['CC-CPS limited', '%CC-CPS%', 'CC-CPS limited'],
            ],
            'UNRATED' => [
                "({$fr} LIKE ? OR {$fr} = ?)",
                ['%Unrated Destination%', 'Unrated Destination'],
            ],
            'NO_ACCT' => [
                "({$fr} LIKE ? OR {$fr} = ? OR {$fr} LIKE ?)",
                ['%Account Unavailable%', 'Account Unavailable', '%no_customer%'],
            ],
            default => [null, []],
        };
    }

    /**
     * @return array{
     *   rows:list<array<string,mixed>>,total:int,page:int,perPage:int,pages:int,
     *   answered:int,failed:int
     * }
     */
    public function search(TenantScope $scope, array $filters, int $page = 1, int $perPage = 50, string $sort = 'setup_at', string $dir = 'desc'): array
    {
        $page = max(1, $page);
        $perPage = min(500, max(1, $perPage));
        [$where, $params] = $this->where($scope, $filters);
        $from = $this->cdrFrom($filters);
        $sort = \Ownswitch\Support\Sql::ident($sort, self::SORTABLE, 'setup_at');
        $dir = \Ownswitch\Support\Sql::dir($dir);

        // Totals for the full filtered set (hero stats update as soon as filters are applied).
        $cnt = $this->pdo->prepare(
            "SELECT COUNT(*) AS total,
                    COALESCE(SUM(CASE WHEN c.disposition = 'ANSWERED' THEN 1 ELSE 0 END), 0) AS answered,
                    COALESCE(SUM(CASE WHEN c.disposition IN ('FAILED','BUSY','NO_ANSWER','CANCELLED','CC-CPS limited') THEN 1 ELSE 0 END), 0) AS failed
             FROM {$from} WHERE {$where}"
        );
        $cnt->execute($params);
        $agg = $cnt->fetch(PDO::FETCH_ASSOC) ?: [];
        $total = (int) ($agg['total'] ?? 0);
        $answered = (int) ($agg['answered'] ?? 0);
        $failed = (int) ($agg['failed'] ?? 0);

        $sql = "SELECT c.*,
                       COALESCE(NULLIF(cu.name, ''), NULLIF(c.customer_name, '')) AS customer_name,
                       COALESCE(NULLIF(ca.name, ''), NULLIF(c.carrier_name, '')) AS carrier_name,
                       COALESCE(NULLIF(t.name, ''), NULLIF(ca.name, ''), NULLIF(c.trunk_name, ''), NULLIF(c.carrier_name, '')) AS trunk_name,
                       COALESCE(NULLIF(sa.username, ''), NULLIF(c.sip_username, '')) AS sip_username
                FROM {$from}
                LEFT JOIN customers cu ON cu.id = c.customer_id
                LEFT JOIN carriers ca ON ca.id = c.carrier_id
                LEFT JOIN carrier_trunks t ON t.id = c.carrier_trunk_id
                LEFT JOIN sip_accounts sa ON sa.id = c.sip_account_id
                WHERE {$where} ORDER BY c.`{$sort}` {$dir}, c.id DESC LIMIT ? OFFSET ?";
        $st = $this->pdo->prepare($sql);
        $i = 1;
        foreach ($params as $p) {
            $st->bindValue($i++, $p, is_int($p) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $st->bindValue($i++, $perPage, PDO::PARAM_INT);
        $st->bindValue($i, ($page - 1) * $perPage, PDO::PARAM_INT);
        $st->execute();
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        $cdrIds = [];
        $dsts = [];
        foreach ($rows as &$r) {
            $r = self::normalizeRowDisplay($r);
            $cdrIds[] = (int) ($r['id'] ?? 0);
            $dsts[] = (string) ($r['dst_normalized'] ?? '');
            if (!empty($r['dst_raw'])) {
                $dsts[] = (string) $r['dst_raw'];
            }
        }
        unset($r);
        $areaNames = $this->areaNames($dsts);
        $legsByCdr = $this->legsByCdrIds($cdrIds);
        foreach ($rows as &$r) {
            $id = (int) ($r['id'] ?? 0);
            $r['attempt_legs'] = $legsByCdr[$id] ?? [];
            $r['has_sip_trace'] = trim((string) ($r['sip_trace'] ?? '')) !== '' || $r['attempt_legs'] !== [];
            $dn = Destination::normalize((string) ($r['dst_normalized'] ?? ''));
            $rawDn = Destination::normalize((string) ($r['dst_raw'] ?? ''));
            $r['area_description'] = $areaNames[$dn] ?? $areaNames[$rawDn] ?? null;
            if ($r['area_description'] === null && ($dn !== '' || $rawDn !== '')) {
                $r['area_description'] = $this->areaNameOne($dn !== '' ? $dn : $rawDn);
            }
        }
        unset($r);

        // Customers must never see carrier-side cost/margin.
        if (!$scope->isStaff()) {
            foreach ($rows as &$r) {
                foreach (['carrier_cost', 'carrier_rate', 'carrier_connect_fee', 'gross_margin', 'carrier_id', 'carrier_name', 'carrier_trunk_id', 'carrier_initial', 'carrier_subsequent', 'duration_billable_carrier', 'trunk_name'] as $k) {
                    unset($r[$k]);
                }
            }
            unset($r);
        }
        return [
            'rows' => $rows,
            'total' => $total,
            'answered' => $answered,
            'failed' => $failed,
            'page' => $page,
            'perPage' => $perPage,
            'pages' => max(1, (int) ceil($total / $perPage)),
        ];
    }

    /** Count CDRs matching filters (for delete progress). */
    public function countMatching(TenantScope $scope, array $filters): int
    {
        [$where, $params] = $this->where($scope, $filters);
        $from = $this->cdrFrom($filters);
        $st = $this->pdo->prepare("SELECT COUNT(*) FROM {$from} WHERE {$where}");
        $st->execute($params);
        return (int) $st->fetchColumn();
    }

    /**
     * Delete one chunk (default 10k rows) and report progress. Call repeatedly until done=true.
     *
     * @param list<int> $ids used when mode=selected
     * @return array{ok:bool,detail:string,deleted:int,remaining:int,done:bool,batch:int,next_ids?:list<int>,estimate_remaining?:bool}
     */
    public function deleteChunk(TenantScope $scope, string $mode, array $filters, array $ids = [], int $batch = 10000): array
    {
        // One HTTP request = one chunk of up to 10k (keeps under proxy/PHP timeouts).
        $batch = max(500, min(10000, $batch));
        $mode = strtolower(trim($mode));
        if ($mode === 'selected') {
            $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn ($i) => $i > 0)));
            if ($ids === []) {
                return ['ok' => true, 'detail' => 'Nothing selected.', 'deleted' => 0, 'remaining' => 0, 'done' => true, 'batch' => $batch];
            }
            $chunk = array_slice($ids, 0, $batch);
            $n = $this->deleteByIds($scope, $chunk);
            $left = max(0, count($ids) - count($chunk));
            return [
                'ok' => true,
                'detail' => "Deleted {$n}.",
                'deleted' => $n,
                'remaining' => $left,
                'done' => $left === 0,
                'batch' => $batch,
                'next_ids' => array_slice($ids, count($chunk)),
            ];
        }

        if ($mode === 'all') {
            $filters = ['from' => '2000-01-01', 'to' => gmdate('Y-m-d'), 'tz' => $filters['tz'] ?? 'UTC'];
        } elseif ($mode === 'filtered') {
            // Hard guard: filtered delete must always be date-bounded (same as the CDR search UI).
            $from = $this->date($filters['from'] ?? null);
            $to = $this->date($filters['to'] ?? null);
            if ($from === null || $to === null) {
                return [
                    'ok' => false,
                    'detail' => 'Delete filtered requires valid From/To dates.',
                    'deleted' => 0,
                    'remaining' => 0,
                    'done' => true,
                    'batch' => $batch,
                ];
            }
            $filters['from'] = $from;
            $filters['to'] = $to;
        } else {
            return ['ok' => false, 'detail' => 'Unknown delete mode.', 'deleted' => 0, 'remaining' => 0, 'done' => true, 'batch' => $batch];
        }

        [$where, $params] = $this->where($scope, $filters);
        $from = $this->cdrFrom($filters);
        // No ORDER BY — delete does not need sorted ids and sorting large matches is expensive.
        $st = $this->pdo->prepare("SELECT c.id FROM {$from} WHERE {$where} LIMIT " . (int) $batch);
        $st->execute($params);
        $chunk = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN) ?: []);
        if ($chunk === []) {
            return ['ok' => true, 'detail' => 'Nothing left to delete.', 'deleted' => 0, 'remaining' => 0, 'done' => true, 'batch' => $batch];
        }
        // IDs already tenant-scoped by SELECT — skip the heavy scoped subquery on DELETE.
        $deleted = $this->deleteIdsRaw($chunk);
        $shortBatch = count($chunk) < $batch;
        // After each chunk, drop legs whose parent CDR is already gone.
        $this->deleteDanglingAttemptLegs($batch);
        if ($shortBatch) {
            // Final pass: wipe attempt legs left behind for this delete.
            // Report summaries (cdr_summary_day*) are never modified.
            if ($mode === 'all') {
                $this->deleteOrphanAttemptLegs($batch);
            } else {
                $this->deleteAttemptLegsForDateFilters($filters, $batch);
            }
            $this->deleteDanglingAttemptLegs($batch);
        }
        return [
            'ok' => true,
            'detail' => "Deleted {$deleted}.",
            'deleted' => $deleted,
            'remaining' => $shortBatch ? 0 : 1,
            'done' => $shortBatch,
            'batch' => $batch,
            'estimate_remaining' => true,
        ];
    }

    public function find(TenantScope $scope, int $id): ?array
    {
        [$sql, $params] = $scope->where('owned', 'c');
        \Ownswitch\Support\DelayedBye::ensureColumns($this->pdo);
        $st = $this->pdo->prepare("SELECT c.*,
                       COALESCE(NULLIF(cu.name, ''), NULLIF(c.customer_name, '')) AS customer_name,
                       COALESCE(NULLIF(ca.name, ''), NULLIF(c.carrier_name, '')) AS carrier_name,
                       COALESCE(NULLIF(t.name, ''), NULLIF(ca.name, ''), NULLIF(c.trunk_name, ''), NULLIF(c.carrier_name, '')) AS trunk_name,
                       t.delayed_bye AS trunk_delayed_bye,
                       t.delayed_bye_mcd AS trunk_delayed_bye_mcd,
                       t.delayed_bye_count_buying AS trunk_delayed_bye_count_buying,
                       COALESCE(NULLIF(sa.username, ''), NULLIF(c.sip_username, '')) AS sip_username
            FROM cdrs c
            LEFT JOIN customers cu ON cu.id = c.customer_id
            LEFT JOIN carriers ca ON ca.id = c.carrier_id
            LEFT JOIN carrier_trunks t ON t.id = c.carrier_trunk_id
            LEFT JOIN sip_accounts sa ON sa.id = c.sip_account_id
            WHERE c.id = ? AND ({$sql}) LIMIT 1");
        $st->execute([$id, ...$params]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        $row = self::normalizeRowDisplay($row);
        $dn = Destination::normalize((string) ($row['dst_normalized'] ?? ''));
        $rawDn = Destination::normalize((string) ($row['dst_raw'] ?? ''));
        $names = $this->areaNames(array_values(array_filter([$dn, $rawDn])));
        $row['area_description'] = $names[$dn] ?? $names[$rawDn] ?? null;
        if ($row['area_description'] === null && ($dn !== '' || $rawDn !== '')) {
            $row['area_description'] = $this->areaNameOne($dn !== '' ? $dn : $rawDn);
        }
        if (!$scope->isStaff()) {
            foreach (['carrier_cost', 'carrier_rate', 'carrier_connect_fee', 'gross_margin', 'carrier_id', 'carrier_name', 'carrier_trunk_id', 'carrier_initial', 'carrier_subsequent', 'duration_billable_carrier', 'cgrates_cost', 'rating_discrepancy', 'trunk_name', 'trunk_delayed_bye', 'trunk_delayed_bye_mcd', 'trunk_delayed_bye_count_buying'] as $k) {
                unset($row[$k]);
            }
        }
        return $row;
    }

    /** @param list<string> $destinations @return array<string,string> */
    private function areaNames(array $destinations): array
    {
        try {
            return (new AreaCodeRepository($this->pdo))->namesForNumbers($destinations);
        } catch (\Throwable $e) {
            error_log('[ownswitch] CDR areaNames: ' . $e->getMessage());
            return [];
        }
    }

    private function areaNameOne(string $destination): ?string
    {
        try {
            return (new AreaCodeRepository($this->pdo))->nameForNumber($destination);
        } catch (\Throwable $e) {
            error_log('[ownswitch] CDR areaNameOne: ' . $e->getMessage());
            return null;
        }
    }

    /** @param array<string,mixed> $r @return array<string,mixed> */
    public static function normalizeRowDisplay(array $r): array
    {
        if (isset($r['src']) && is_string($r['src'])) {
            $r['src'] = OpensipsAccImporter::cleanCallerId($r['src']) ?: OpensipsAccImporter::cleanToken($r['src']);
        }
        if (isset($r['dst_normalized']) && is_string($r['dst_normalized'])) {
            $r['dst_normalized'] = OpensipsAccImporter::cleanCallerId($r['dst_normalized']) ?: $r['dst_normalized'];
        }
        $code = isset($r['sip_response']) ? (int) $r['sip_response'] : 0;
        $reason = trim((string) ($r['failure_reason'] ?? ''));
        $capCode = CapBlockNote::code($reason);
        if ($capCode !== null) {
            $r['result_label'] = CapBlockNote::resultLabel($reason);
            // SIP CODE: N-B / R-R / UCAP / TCAP. RESULT uses result_label.
            $r['sip_code_label'] = $capCode . ' — ' . $reason;
            $r['sip_code_short'] = $capCode;
        } else {
            $r['sip_code_label'] = SipCode::label($code);
            $r['sip_code_short'] = SipCode::short($code);
        }
        return $r;
    }

    /**
     * Attempt legs keyed by tenant-scoped CDR id.
     * Also resolves Call-ID matches so failover attempts (UNO then Peer) show on the answered CDR.
     *
     * @param list<int> $cdrIds
     * @return array<int,list<array<string,mixed>>>
     */
    private function legsByCdrIds(array $cdrIds): array
    {
        $cdrIds = array_values(array_unique(array_filter(array_map('intval', $cdrIds), static fn ($i) => $i > 0)));
        if ($cdrIds === []) {
            return [];
        }
        try {
            $ph = implode(',', array_fill(0, count($cdrIds), '?'));
            $meta = $this->pdo->prepare(
                "SELECT id, sip_call_id, disposition FROM cdrs WHERE id IN ({$ph})"
            );
            $meta->execute($cdrIds);
            $byId = [];
            $callIds = [];
            foreach ($meta->fetchAll(PDO::FETCH_ASSOC) ?: [] as $c) {
                $id = (int) ($c['id'] ?? 0);
                $cid = trim((string) ($c['sip_call_id'] ?? ''));
                $byId[$id] = ['sip_call_id' => $cid, 'disposition' => (string) ($c['disposition'] ?? '')];
                if ($cid !== '') {
                    $callIds[$cid] = true;
                }
            }
            $legs = [];
            $st = $this->pdo->prepare(
                "SELECT * FROM cdr_attempt_legs WHERE cdr_id IN ({$ph})
                 ORDER BY COALESCE(occurred_at, created_at) ASC,
                   CASE
                     WHEN IFNULL(sip_code,0) >= 400 THEN 0
                     WHEN UPPER(IFNULL(disposition,'')) IN ('FAILED','NO_ANSWER','BUSY','CANCELLED','CAP') THEN 0
                     WHEN IFNULL(sip_code,0) = 200 OR UPPER(IFNULL(disposition,'')) = 'ANSWERED' THEN 2
                     ELSE 1 END ASC, id ASC"
            );
            $st->execute($cdrIds);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $leg) {
                $legs[] = $leg;
            }
            if ($callIds !== []) {
                $cph = implode(',', array_fill(0, count($callIds), '?'));
                $st2 = $this->pdo->prepare(
                    "SELECT * FROM cdr_attempt_legs WHERE sip_call_id IN ({$cph})
                     ORDER BY COALESCE(occurred_at, created_at) ASC,
                       CASE
                         WHEN IFNULL(sip_code,0) >= 400 THEN 0
                         WHEN UPPER(IFNULL(disposition,'')) IN ('FAILED','NO_ANSWER','BUSY','CANCELLED','CAP') THEN 0
                         WHEN IFNULL(sip_code,0) = 200 OR UPPER(IFNULL(disposition,'')) = 'ANSWERED' THEN 2
                         ELSE 1 END ASC, id ASC"
                );
                $st2->execute(array_keys($callIds));
                foreach ($st2->fetchAll(PDO::FETCH_ASSOC) ?: [] as $leg) {
                    $legs[] = $leg;
                }
            }
            $out = [];
            $seenByCdr = [];
            foreach ($legs as $leg) {
                $cap = CapBlockNote::code(trim((string) ($leg['sip_reason'] ?? '')));
                $legCode = (int) ($leg['sip_code'] ?? 0);
                $leg['sip_code_label'] = $cap ?? SipCode::label($legCode);
                $legCid = trim((string) ($leg['sip_call_id'] ?? ''));
                $legCdr = (int) ($leg['cdr_id'] ?? 0);
                foreach ($byId as $cdrId => $info) {
                    $match = ($legCdr === $cdrId)
                        || ($legCid !== '' && $legCid === $info['sip_call_id']);
                    if (!$match) {
                        continue;
                    }
                    $lid = (int) ($leg['id'] ?? 0);
                    $key = $lid > 0
                        ? ('id:' . $lid)
                        : ('k:' . $legCid . ':' . (int) ($leg['carrier_trunk_id'] ?? 0) . ':' . $legCode);
                    if (isset($seenByCdr[$cdrId][$key])) {
                        continue;
                    }
                    $seenByCdr[$cdrId][$key] = true;
                    $out[$cdrId][] = $leg;
                }
            }
            foreach ($out as $cdrId => $list) {
                $n = 0;
                foreach ($list as $i => $leg) {
                    $n++;
                    $out[$cdrId][$i]['attempt_no'] = $n;
                }
            }
            return $out;
        } catch (\Throwable) {
            return [];
        }
    }

    /** @param list<int> $ids @return int */
    public function deleteByIds(TenantScope $scope, array $ids): int
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn ($i) => $i > 0)));
        if ($ids === []) {
            return 0;
        }
        // Freeze before purge: already-summarized CDRs are not counted again; only missing ones apply once.
        $this->freezeSummariesBeforeDelete($ids);
        [$where, $params] = $this->where($scope, []);
        $ph = implode(',', array_fill(0, count($ids), '?'));
        // Resolve scoped ids first so dependents (SIP trace / ACC) can be wiped before parent rows.
        $scoped = $this->pdo->prepare("SELECT c.id FROM cdrs c WHERE {$where} AND c.id IN ({$ph})");
        $scoped->execute([...$params, ...$ids]);
        $ids = array_values(array_unique(array_map('intval', $scoped->fetchAll(PDO::FETCH_COLUMN) ?: [])));
        if ($ids === []) {
            return 0;
        }
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $this->deleteCdrDependents($ids, $ph);
        $st = $this->pdo->prepare("DELETE FROM cdrs WHERE id IN ({$ph})");
        $st->execute($ids);
        $n = $st->rowCount();
        $this->deleteDanglingAttemptLegs();
        return $n > 0 ? $n : count($ids);
    }

    /**
     * Fast path for ids already selected under tenant scope (filtered/all chunk deletes).
     *
     * @param list<int> $ids
     */
    private function deleteIdsRaw(array $ids): int
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn ($i) => $i > 0)));
        if ($ids === []) {
            return 0;
        }
        $this->freezeSummariesBeforeDelete($ids);
        $ph = implode(',', array_fill(0, count($ids), '?'));
        // Dependents first, then parent rows — no nested scope scan.
        $this->deleteCdrDependents($ids, $ph);
        $st = $this->pdo->prepare("DELETE FROM cdrs WHERE id IN ({$ph})");
        $st->execute($ids);
        $n = $st->rowCount();
        return $n > 0 ? $n : count($ids);
    }

    /**
     * Lock summary days before CDR rows disappear.
     * Does not double-count: cron-applied CDRs already have cdr_summary_applied rows and are skipped.
     */
    private function freezeSummariesBeforeDelete(array $ids): void
    {
        try {
            (new \Ownswitch\Services\Reports\CallSummaryRollupService($this->pdo))
                ->freezeDaysForCdrIds($ids);
        } catch (\Throwable $e) {
            error_log('[ownswitch] freeze summaries before CDR delete: ' . $e->getMessage());
        }
    }

    /** @param list<int> $ids */
    private function deleteCdrDependents(array $ids, string $ph): void
    {
        // Collect Call-IDs while CDR rows still exist — SIP Trace UI + OpenSIPS ACC are keyed by these.
        $callIds = $this->sipCallIdsForCdrIds($ids, $ph);

        try {
            $this->pdo->prepare("DELETE FROM cdr_attempt_legs WHERE cdr_id IN ({$ph})")->execute($ids);
        } catch (\Throwable) {
        }
        // Also wipe unlinked legs for the same Call-IDs (failed attempts never attached to a CDR).
        $this->deleteAttemptLegsByCallIds($callIds);

        // Drop apply ledger rows for deleted CDRs so a later --force rebuild cannot double-count.
        // Report totals in cdr_summary_* (day / hour / user / trunk / dest / sip) are never decremented.
        try {
            $this->pdo->prepare("DELETE FROM cdr_summary_applied WHERE cdr_id IN ({$ph})")->execute($ids);
        } catch (\Throwable) {
        }

        // Recording queue rows for these CDRs (WAV files stay on disk until Recordings purge).
        try {
            $this->pdo->prepare("DELETE FROM recording_link_queue WHERE cdr_id IN ({$ph})")->execute($ids);
        } catch (\Throwable) {
        }
        try {
            $this->pdo->prepare("DELETE FROM recordings WHERE cdr_id IN ({$ph})")->execute($ids);
        } catch (\Throwable) {
        }

        // Portal SIP Trace text lives on cdrs.sip_trace (removed with the CDR row).
        // Also drop OpenSIPS ACC / missed_calls rows for these Call-IDs so signalling
        // for deleted numbers cannot linger or re-import into a new CDR.
        $this->deleteOpensipsAccByCallIds($callIds);

        // Pending ingest queue payloads for these Call-IDs (if any) should not revive the CDR.
        $this->deleteIngestQueueByCallIds($callIds);
        $this->deleteIngestQueueByCdrIds($ids, $ph);
    }

    /**
     * Remove attempt legs with no surviving parent CDR (cdr_id NULL or missing).
     * Does not touch report summary tables.
     */
    private function deleteOrphanAttemptLegs(int $batch = 5000): void
    {
        $batch = max(500, min(10000, $batch));
        try {
            for ($i = 0; $i < 100; $i++) {
                $st = $this->pdo->query(
                    "SELECT l.id FROM cdr_attempt_legs l
                     LEFT JOIN cdrs c ON c.id = l.cdr_id
                     WHERE c.id IS NULL
                     LIMIT " . (int) $batch
                );
                $ids = array_map('intval', $st ? ($st->fetchAll(PDO::FETCH_COLUMN) ?: []) : []);
                if ($ids === []) {
                    return;
                }
                $ph = implode(',', array_fill(0, count($ids), '?'));
                $this->pdo->prepare("DELETE FROM cdr_attempt_legs WHERE id IN ({$ph})")->execute($ids);
                if (count($ids) < $batch) {
                    return;
                }
            }
        } catch (\Throwable $e) {
            error_log('[ownswitch] CDR orphan leg cleanup: ' . $e->getMessage());
        }
    }

    /**
     * Remove cdr_attempt_legs whose cdr_id points at a deleted/missing CDR.
     * Does not touch report summary tables.
     */
    private function deleteDanglingAttemptLegs(int $batch = 5000): void
    {
        $batch = max(500, min(10000, $batch));
        try {
            // Repeat a few rounds so large orphan backlogs clear within one request.
            for ($i = 0; $i < 20; $i++) {
                $st = $this->pdo->query(
                    "SELECT l.id FROM cdr_attempt_legs l
                     WHERE l.cdr_id IS NOT NULL
                       AND NOT EXISTS (SELECT 1 FROM cdrs c WHERE c.id = l.cdr_id)
                     LIMIT " . (int) $batch
                );
                $ids = array_map('intval', $st ? ($st->fetchAll(PDO::FETCH_COLUMN) ?: []) : []);
                if ($ids === []) {
                    return;
                }
                $ph = implode(',', array_fill(0, count($ids), '?'));
                $this->pdo->prepare("DELETE FROM cdr_attempt_legs WHERE id IN ({$ph})")->execute($ids);
                if (count($ids) < $batch) {
                    return;
                }
            }
        } catch (\Throwable $e) {
            error_log('[ownswitch] CDR dangling leg cleanup: ' . $e->getMessage());
        }
    }

    /**
     * After a date-filtered CDR delete finishes, also remove attempt legs in that
     * same setup window that have no surviving parent CDR (orphans / unlinked).
     * Report summaries (cdr_summary_day*) are never modified here.
     *
     * @param array<string,mixed> $filters
     */
    private function deleteAttemptLegsForDateFilters(array $filters, int $batch = 5000): void
    {
        $from = $this->date($filters['from'] ?? null);
        $to = $this->date($filters['to'] ?? null);
        if ($from === null || $to === null) {
            return;
        }
        $tz = \Ownswitch\Support\Timezone::normalize(
            is_string($filters['tz'] ?? null) ? (string) $filters['tz'] : 'UTC'
        );
        [$fromUtc, $toUtc] = \Ownswitch\Support\Timezone::localDayRangeToUtc($from, $to, $tz);
        $batch = max(500, min(10000, $batch));
        $legTime = 'COALESCE(l.occurred_at, l.created_at)';
        try {
            $this->pdo->query('SELECT occurred_at FROM cdr_attempt_legs LIMIT 0');
        } catch (\Throwable) {
            $legTime = 'l.created_at';
        }
        try {
            for ($i = 0; $i < 50; $i++) {
                $st = $this->pdo->prepare(
                    "SELECT l.id FROM cdr_attempt_legs l
                     LEFT JOIN cdrs c ON c.id = l.cdr_id
                     WHERE c.id IS NULL
                       AND {$legTime} >= ? AND {$legTime} < ?
                     LIMIT " . (int) $batch
                );
                $st->execute([$fromUtc, $toUtc]);
                $ids = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN) ?: []);
                if ($ids === []) {
                    return;
                }
                $ph = implode(',', array_fill(0, count($ids), '?'));
                $this->pdo->prepare("DELETE FROM cdr_attempt_legs WHERE id IN ({$ph})")->execute($ids);
                if (count($ids) < $batch) {
                    return;
                }
            }
        } catch (\Throwable $e) {
            error_log('[ownswitch] CDR date-range leg cleanup: ' . $e->getMessage());
        }
    }

    /**
     * @param list<int> $ids
     * @return list<string>
     */
    private function sipCallIdsForCdrIds(array $ids, string $ph): array
    {
        if ($ids === []) {
            return [];
        }
        try {
            $st = $this->pdo->prepare(
                "SELECT DISTINCT sip_call_id FROM cdrs WHERE id IN ({$ph}) AND sip_call_id IS NOT NULL AND sip_call_id != ''"
            );
            $st->execute($ids);
            $out = [];
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) ?: [] as $cid) {
                $cid = trim((string) $cid);
                if ($cid !== '') {
                    $out[$cid] = $cid;
                }
            }
            // Failover / SIP-trace legs can carry the same Call-ID; include them so ACC rows are not left behind.
            try {
                $leg = $this->pdo->prepare(
                    "SELECT DISTINCT sip_call_id FROM cdr_attempt_legs WHERE cdr_id IN ({$ph}) AND sip_call_id IS NOT NULL AND sip_call_id != ''"
                );
                $leg->execute($ids);
                foreach ($leg->fetchAll(PDO::FETCH_COLUMN) ?: [] as $cid) {
                    $cid = trim((string) $cid);
                    if ($cid !== '') {
                        $out[$cid] = $cid;
                    }
                }
            } catch (\Throwable) {
            }
            return array_values($out);
        } catch (\Throwable) {
            return [];
        }
    }

    /** @param list<string> $callIds */
    private function deleteAttemptLegsByCallIds(array $callIds): void
    {
        if ($callIds === []) {
            return;
        }
        try {
            foreach (array_chunk($callIds, 200) as $chunk) {
                $ph = implode(',', array_fill(0, count($chunk), '?'));
                $this->pdo->prepare("DELETE FROM cdr_attempt_legs WHERE sip_call_id IN ({$ph})")->execute($chunk);
            }
        } catch (\Throwable) {
        }
    }

    /** @param list<string> $callIds */
    private function deleteOpensipsAccByCallIds(array $callIds): void
    {
        if ($callIds === []) {
            return;
        }
        try {
            $os = \Ownswitch\Integrations\OpenSIPS\OpensipsProvisioner::fromConfig()->pdo();
            if ($os === null) {
                $os = $this->opensipsPdoFallback();
            }
            if ($os === null) {
                error_log('[ownswitch] CDR delete OpenSIPS ACC cleanup: no OpenSIPS DB connection');
                return;
            }
            foreach (array_chunk($callIds, 200) as $chunk) {
                $ph = implode(',', array_fill(0, count($chunk), '?'));
                try {
                    $os->prepare("DELETE FROM acc WHERE callid IN ({$ph})")->execute($chunk);
                } catch (\Throwable $e) {
                    error_log('[ownswitch] CDR delete ACC cleanup: ' . $e->getMessage());
                }
                try {
                    $os->prepare("DELETE FROM missed_calls WHERE callid IN ({$ph})")->execute($chunk);
                } catch (\Throwable $e) {
                    error_log('[ownswitch] CDR delete missed_calls cleanup: ' . $e->getMessage());
                }
            }
        } catch (\Throwable $e) {
            error_log('[ownswitch] CDR delete OpenSIPS ACC cleanup: ' . $e->getMessage());
        }
    }

    private function opensipsPdoFallback(): ?PDO
    {
        try {
            $cfg = \Ownswitch\App::config('app.integrations.opensips') ?: [];
            $host = (string) ($cfg['db_host'] ?? getenv('OPENSIPS_DB_HOST') ?: '127.0.0.1');
            $name = (string) ($cfg['db_name'] ?? getenv('OPENSIPS_DB_DATABASE') ?: getenv('OPENSIPS_DB_NAME') ?: 'opensips');
            $user = (string) ($cfg['db_user'] ?? getenv('OPENSIPS_DB_USER') ?: 'opensips');
            $pass = (string) ($cfg['db_pass'] ?? $cfg['db_password'] ?? getenv('OPENSIPS_DB_PASSWORD') ?: '');
            if ($user === '' || $name === '') {
                return null;
            }
            return new PDO(
                "mysql:host={$host};dbname={$name};charset=utf8mb4",
                $user,
                $pass,
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
            );
        } catch (\Throwable) {
            return null;
        }
    }

    /** @param list<string> $callIds */
    private function deleteIngestQueueByCallIds(array $callIds): void
    {
        if ($callIds === []) {
            return;
        }
        try {
            foreach (array_chunk($callIds, 200) as $chunk) {
                $ph = implode(',', array_fill(0, count($chunk), '?'));
                $this->pdo->prepare(
                    "DELETE FROM cdr_ingest_queue
                     WHERE JSON_UNQUOTE(JSON_EXTRACT(payload, '$.sip_call_id')) IN ({$ph})"
                )->execute($chunk);
            }
        } catch (\Throwable) {
            // Older MySQL / non-JSON payload — skip; queue is already purged on success path.
        }
    }

    /** @param list<int> $ids */
    private function deleteIngestQueueByCdrIds(array $ids, string $ph): void
    {
        if ($ids === []) {
            return;
        }
        try {
            $this->pdo->prepare("DELETE FROM cdr_ingest_queue WHERE cdr_id IN ({$ph})")->execute($ids);
        } catch (\Throwable) {
        }
    }

    /** Delete all CDRs matching filters (max 50k). Requires a date-bounded filter set. */
    public function deleteFiltered(TenantScope $scope, array $filters, int $max = 50000): int
    {
        if ($this->date($filters['from'] ?? null) === null || $this->date($filters['to'] ?? null) === null) {
            return 0;
        }
        [$where, $params] = $this->where($scope, $filters);
        $from = $this->cdrFrom($filters);
        $st = $this->pdo->prepare("SELECT c.id FROM {$from} WHERE {$where} ORDER BY c.id DESC LIMIT " . (int) $max);
        $st->execute($params);
        $ids = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN) ?: []);
        return $this->deleteByIds($scope, $ids);
    }

    /** Stream CSV in chunks (keyset on id) so large exports do not exhaust memory. Max 200k rows. */
    public function exportCsv(TenantScope $scope, array $filters, callable $write): void
    {
        $tz = \Ownswitch\Support\Timezone::normalize(is_string($filters['tz'] ?? null) ? (string) $filters['tz'] : 'UTC');
        $staff = $scope->isStaff();
        $hdr = $staff
            ? ['id', 'setup_at_' . $tz, 'src', 'pp', 'dst', 'disposition', 'sip_code', 'sip_code_label', 'duration_s', 'billable_s', 'rate', 'increment', 'charge', 'currency']
            : ['id', 'setup_at_' . $tz, 'src', 'pp', 'dst', 'disposition', 'duration', 'rate', 'increment', 'charge', 'currency'];
        if ($staff) {
            array_push($hdr, 'carrier', 'carrier_cost', 'margin');
        }
        $write(\Ownswitch\Support\Csv::line($hdr));
        [$where, $params] = $this->where($scope, $filters);
        $from = $this->cdrFrom($filters);
        $last = PHP_INT_MAX;
        $sent = 0;
        while ($sent < 200000) {
            $st = $this->pdo->prepare("SELECT c.*, COALESCE(NULLIF(ca.name, ''), NULLIF(c.carrier_name, '')) AS carrier_name FROM {$from} LEFT JOIN carriers ca ON ca.id = c.carrier_id
                WHERE {$where} AND c.id < ? ORDER BY c.id DESC LIMIT 1000");
            $st->execute([...$params, $last]);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC);
            if (!$rows) {
                break;
            }
            foreach ($rows as $r) {
                $code = (int) ($r['sip_response'] ?? 0);
                $setupLocal = \Ownswitch\Support\Timezone::format(isset($r['setup_at']) ? (string) $r['setup_at'] : null, $tz);
                $pp = (string) ($r['plan_prefix'] ?? '');
                $why = trim((string) ($r['failure_reason'] ?? ''));
                $block = CapBlockNote::code($why);
                $dispOut = $block !== null
                    ? CapBlockNote::resultLabel($why)
                    : (($why === 'CLI restricted' || stripos($why, 'CLI restricted') !== false)
                        ? 'CLI restricted'
                        : ((stripos($why, 'CC-CPS') !== false || strcasecmp((string) ($r['disposition'] ?? ''), 'CC-CPS limited') === 0)
                            ? 'CC-CPS limited'
                            : (string) ($r['disposition'] ?? '')));
                if ($block !== null) {
                    $sipOut = $block;
                    $sipLabel = $block . ' — ' . $why;
                } else {
                    $sipOut = $code > 0 ? (string) $code : '';
                    $sipLabel = SipCode::label($code);
                }
                $line = $staff
                    ? [$r['id'], $setupLocal, $r['src'], $pp, $r['dst_normalized'], $dispOut, $sipOut,
                        $sipLabel, fmt_talk($r['duration_actual'] ?? 0, $r['duration_ms'] ?? null),
                        $r['duration_billable_customer'], $r['customer_rate'], ($r['customer_initial'] ?? '') . '/' . ($r['customer_subsequent'] ?? ''), $r['customer_charge'], $r['currency']]
                    : [$r['id'], $setupLocal, $r['src'], $pp, $r['dst_normalized'], $dispOut,
                        fmt_duration($r['duration_billable_customer'] ?? 0), $r['customer_rate'], ($r['customer_initial'] ?? '') . '/' . ($r['customer_subsequent'] ?? ''), $r['customer_charge'], $r['currency']];
                if ($staff) {
                    array_push($line, $r['carrier_name'], $r['carrier_cost'], $r['gross_margin']);
                }
                $write(\Ownswitch\Support\Csv::line($line));
                $last = (int) $r['id'];
                $sent++;
            }
        }
    }

    private function date(mixed $v): ?string
    {
        if (!is_string($v) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) {
            return null;
        }
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $v);
        return $d && $d->format('Y-m-d') === $v ? $v : null;
    }
}
