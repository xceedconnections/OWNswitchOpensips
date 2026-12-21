<?php
/** @var array $result @var array $f @var array $customers @var array $carriers @var list<string> $dispositions @var bool $showCost @var array $query @var bool $canDelete @var bool|null $laterCdr @var string|null $listBase @var bool|null $showSipTrace */
$canDelete = !empty($canDelete);
$showSipTrace = !isset($showSipTrace) || $showSipTrace;
$laterCdr = !empty($laterCdr);
$listBase = is_string($listBase ?? null) && $listBase !== '' ? (string) $listBase : '/cdrs';
$staff = !empty($showCost);
$sort = is_string($query['sort'] ?? null) ? (string) $query['sort'] : 'setup_at';
$dir = strtolower((string) ($query['dir'] ?? 'desc')) === 'asc' ? 'asc' : 'desc';
$selectedDispositions = [];
if (!empty($f['dispositions']) && is_array($f['dispositions'])) {
    foreach ($f['dispositions'] as $d) {
        if (is_string($d) || is_int($d)) {
            $selectedDispositions[] = (string) $d;
        }
    }
} elseif (!empty($f['disposition']) && is_string($f['disposition'])) {
    foreach (preg_split('/\s*,\s*/', (string) $f['disposition']) ?: [] as $part) {
        $part = trim((string) $part);
        if ($part !== '') {
            $selectedDispositions[] = $part;
        }
    }
}
$exportBase = [];
foreach ($f as $ek => $ev) {
    if ($ek === 'dispositions' && is_array($ev)) {
        $exportBase['disposition'] = $ev;
        continue;
    }
    if ($ek === 'disposition' && is_string($ev) && str_contains($ev, ',')) {
        $exportBase['disposition'] = array_values(array_filter(array_map('trim', explode(',', $ev))));
        continue;
    }
    if (is_string($ev) || is_int($ev)) {
        $exportBase[$ek] = $ev;
    }
}
$exportBase['sort'] = $sort;
$exportBase['dir'] = $dir;
$csvQs = http_build_query($exportBase);
$xlsQs = http_build_query($exportBase + ['format' => 'excel']);
if ($selectedDispositions === [] && (string) ($query['disp'] ?? '') === '1') {
    $exportBase['disp'] = '1';
}
$sortQuery = $exportBase + ['sort' => $sort, 'dir' => $dir];
$pageNum = max(1, (int) ($query['page'] ?? $result['page'] ?? 1));
$listReturnParams = array_filter($sortQuery + ['page' => $pageNum > 1 ? (string) $pageNum : null], static fn ($v) => $v !== null && $v !== '');
$listReturn = $listBase . ($listReturnParams !== [] ? '?' . http_build_query($listReturnParams) : '');
$cdrDetailUrl = static function (int $id) use ($listReturn): string {
    return url('/cdrs/' . $id . '?return=' . rawurlencode($listReturn));
};
$toLines = static function (mixed $raw): string {
    $s = trim((string) ($raw ?? ''));
    if ($s === '') {
        return '';
    }
    $parts = preg_split('/[\s,;|]+/', $s) ?: [];
    $parts = array_values(array_filter(array_map('trim', $parts), static fn ($x) => $x !== ''));
    return implode("\n", $parts);
};
$srcLines = $toLines($f['src'] ?? '');
$dstLines = $toLines($f['dst'] ?? '');
$answeredN = (int) ($result['answered'] ?? 0);
$failedN = (int) ($result['failed'] ?? 0);
?>
<div class="os-page-head">
    <div>
        <h1 class="os-page-title"><?= $laterCdr ? 'Latest CDR' : 'Call history' ?> <span class="os-count"><?= e($result['total']) ?></span></h1>
        <p class="os-page-sub"><?= $laterCdr
            ? 'Most recent 100 CDRs · filters match Call history · 25 per page · times in ' . e(tz_label())
            : 'Search multiple CallerIDs or destinations · flexible number formats · times in ' . e(tz_label()) ?></p>
    </div>
    <?php if (!$laterCdr): ?>
    <div class="d-flex flex-wrap gap-2">
        <a class="btn btn-outline-secondary btn-sm" href="<?= e(url('/cdrs/export' . ($csvQs !== '' ? '?' . $csvQs : ''))) ?>"><i class="bi bi-download me-1"></i>CSV</a>
        <a class="btn btn-outline-secondary btn-sm" href="<?= e(url('/cdrs/export?' . $xlsQs)) ?>"><i class="bi bi-file-earmark-excel me-1"></i>Excel</a>
    </div>
    <?php else: ?>
    <a class="btn btn-outline-secondary btn-sm" href="<?= e(url('/cdrs')) ?>"><i class="bi bi-search me-1"></i>Full CDR search</a>
    <?php endif; ?>
</div>

<div class="os-report-page">
<?php
$periodLabel = trim((string) (($f['from'] ?? '') . (($f['from'] ?? '') !== '' || ($f['to'] ?? '') !== '' ? ' → ' : '') . ($f['to'] ?? '')));
if ($laterCdr && $periodLabel === '') {
    $periodLabel = 'Last 100';
}
?>
<div class="os-report-hero mb-3">
    <div class="os-report-hero-stat"><span class="lbl">Results</span><span class="val"><?= e(number_format((int) $result['total'])) ?></span></div>
    <div class="os-report-hero-stat"><span class="lbl"><?= $laterCdr ? 'Window' : 'Period' ?></span><span class="val" style="font-size:1rem"><?= e($periodLabel !== '' ? $periodLabel : '—') ?></span></div>
    <div class="os-report-hero-stat"><span class="lbl">Answered</span><span class="val"><?= e(number_format($answeredN)) ?></span></div>
    <div class="os-report-hero-stat"><span class="lbl">Failed</span><span class="val"><?= e(number_format($failedN)) ?></span></div>
</div>

<form method="get" action="<?= e(url($listBase)) ?>" class="os-report-filters mb-3">
    <input type="hidden" name="sort" value="<?= e($sort) ?>">
    <input type="hidden" name="dir" value="<?= e($dir) ?>">
    <input type="hidden" name="disp" value="1">
    <div class="os-report-filters-head">
        <div class="os-form-section-kicker">Filters</div>
        <p class="os-form-section-lead mb-0"><?= $laterCdr
            ? 'Same filters as Call history. Leave dates blank to show the most recent 100 CDRs.'
            : 'Paste one number per line. Formats like <span class="os-mono">+1…</span>, <span class="os-mono">0…</span>, or partial prefixes all match.' ?></p>
    </div>
    <div class="os-cdr-filter-grid">
        <div>
            <label class="form-label small mb-1" for="from">From</label>
            <input type="date" class="form-control form-control-sm" id="from" name="from" value="<?= e($f['from'] ?? '') ?>">
        </div>
        <div>
            <label class="form-label small mb-1" for="to">To</label>
            <input type="date" class="form-control form-control-sm" id="to" name="to" value="<?= e($f['to'] ?? '') ?>">
        </div>
        <?php if ($customers): ?>
            <div>
                <label class="form-label small mb-1" for="customer_id">Customer</label>
                <select class="form-select form-select-sm" id="customer_id" name="customer_id"><option value="">All</option>
                    <?php foreach ($customers as $id => $n): ?><option value="<?= e($id) ?>"<?= (string) ($f['customer_id'] ?? '') === (string) $id ? ' selected' : '' ?>><?= e($n) ?></option><?php endforeach; ?>
                </select>
            </div>
        <?php endif; ?>
        <?php if ($carriers): ?>
            <div>
                <label class="form-label small mb-1" for="carrier_id">Carrier</label>
                <select class="form-select form-select-sm" id="carrier_id" name="carrier_id"><option value="">All</option>
                    <?php foreach ($carriers as $id => $n): ?><option value="<?= e($id) ?>"<?= (string) ($f['carrier_id'] ?? '') === (string) $id ? ' selected' : '' ?>><?= e($n) ?></option><?php endforeach; ?>
                </select>
            </div>
        <?php endif; ?>
        <div>
            <label class="form-label small mb-1" for="min_duration">Min duration (s)</label>
            <input class="form-control form-control-sm" id="min_duration" name="min_duration" value="<?= e($f['min_duration'] ?? '') ?>" inputmode="numeric" maxlength="7">
        </div>
    </div>
    <div class="os-cdr-disp-row">
        <label class="form-label small mb-1" for="disposition">Disposition</label>
        <select class="form-select form-select-sm os-cdr-disp-select" id="disposition" name="disposition[]" multiple size="6"
                title="Ctrl/Cmd+click or Shift+click to select multiple">
            <?php foreach ($dispositions as $dVal => $dLabel):
                $optVal = is_int($dVal) ? (string) $dLabel : (string) $dVal;
                $optLabel = is_int($dVal) ? (string) $dLabel : (string) $dLabel;
                ?>
                <option value="<?= e($optVal) ?>"<?= in_array($optVal, $selectedDispositions, true) ? ' selected' : '' ?>><?= e($optLabel) ?></option>
            <?php endforeach; ?>
        </select>
        <div class="form-text small mb-0">Answered is selected by default. Ctrl/Cmd or Shift to multi-select. Clear the list to show every result.</div>
    </div>
    <div class="row g-3 mt-1">
        <div class="col-12 col-lg-6">
            <div class="os-report-number-box">
                <label class="form-label mb-1" for="src">CallerID(s)</label>
                <textarea class="form-control" id="src" name="src" rows="8" maxlength="8000" placeholder="2138007447&#10;+12138007447&#10;1213800"><?= e($srcLines) ?></textarea>
                <p class="os-report-number-hint mb-0">One CallerID per line</p>
            </div>
        </div>
        <div class="col-12 col-lg-6">
            <div class="os-report-number-box">
                <label class="form-label mb-1" for="dst">Dialed number(s)</label>
                <textarea class="form-control" id="dst" name="dst" rows="8" maxlength="8000" placeholder="02138007447&#10;12138007447&#10;1213800"><?= e($dstLines) ?></textarea>
                <p class="os-report-number-hint mb-0">One dialed number per line</p>
            </div>
        </div>
    </div>
    <div class="os-cdr-filter-actions">
        <button class="btn btn-primary btn-sm" type="submit"><i class="bi bi-funnel me-1"></i>Search</button>
    </div>
</form>

<div class="os-table-wrap os-report-card">
<?php if ($result['total'] === 0): ?>
    <div class="os-empty"><div class="os-empty-title">No calls match</div><div><?= $laterCdr ? 'No CDRs match these filters (or none yet).' : 'No CDRs in this period for the selected filters.' ?></div></div>
<?php else: ?>
    <?php
    // Snapshot of filters that produced this result set (for Delete filtered).
    // Avoid stuffing multiline src/dst into HTML attributes — use JSON data attr.
    $deleteFilterSnapshot = [];
    foreach (['from', 'to', 'tz', 'customer_id', 'carrier_id', 'src', 'dst', 'min_duration'] as $fk) {
        if (!array_key_exists($fk, $f)) {
            continue;
        }
        $fv = $f[$fk];
        if (is_string($fv) || is_int($fv)) {
            $deleteFilterSnapshot[$fk] = (string) $fv;
        }
    }
    if ($selectedDispositions !== []) {
        $deleteFilterSnapshot['disposition'] = $selectedDispositions;
    } else {
        $deleteFilterSnapshot['disp'] = '1';
    }
    ?>
    <form method="post" action="<?= e(url('/cdrs/delete')) ?>" id="cdr-bulk-form"
          data-cdr-delete-progress
          data-progress-url="<?= e(url('/cdrs/delete-progress')) ?>"
          data-cdr-filters="<?= e(json_encode($deleteFilterSnapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}') ?>"
          data-confirm-selected="Delete the selected CDRs? Click again to confirm."
          data-confirm-filtered="This will delete all filtered results. Click again to confirm."
          data-confirm-all="This will delete ALL CDR records. Click again to confirm."
          data-confirm-all-2="Final confirm: permanently delete ALL CDR records now?">
        <?= csrf_field() ?>
        <?php foreach ($deleteFilterSnapshot as $fk => $fv): ?>
            <?php if (is_array($fv)): ?>
                <?php foreach ($fv as $item): ?>
                    <input type="hidden" name="<?= e((string) $fk) ?>[]" value="<?= e((string) $item) ?>">
                <?php endforeach; ?>
            <?php else: ?>
                <input type="hidden" name="<?= e((string) $fk) ?>" value="<?= e((string) $fv) ?>">
            <?php endif; ?>
        <?php endforeach; ?>
        <input type="hidden" name="sort" value="<?= e($sort) ?>">
        <input type="hidden" name="dir" value="<?= e($dir) ?>">
        <?php if ($canDelete): ?>
        <div class="d-flex flex-wrap gap-2 align-items-center px-3 py-2 border-bottom os-cdr-toolbar">
            <button type="submit" name="mode" value="selected" class="btn btn-outline-danger btn-sm" data-cdr-del-btn>Delete selected</button>
            <button type="submit" name="mode" value="filtered" class="btn btn-outline-danger btn-sm" data-cdr-del-btn>Delete filtered</button>
            <button type="submit" name="mode" value="all" class="btn btn-danger btn-sm" data-cdr-del-btn>Delete all</button>
            <span class="small text-muted ms-auto">Delete does not change reports · wipe reports separately</span>
        </div>
        <?php endif; ?>
    <div class="table-responsive">
    <table class="table table-sm table-hover mb-0 os-table os-cdr-table">
        <thead><tr>
            <?php if ($canDelete): ?><th style="width:2rem"><input type="checkbox" id="cdr-check-all" aria-label="Select all"></th><?php endif; ?>
            <?php if ($showSipTrace): ?><th class="text-center" style="width:3rem" title="SIP trace">Trace</th><?php endif; ?>
            <th><?= sort_link($listBase, $sortQuery, 'setup_at', 'Time (' . user_timezone() . ')', $sort, $dir) ?></th>
            <?php if ($customers): ?><th><?= sort_link($listBase, $sortQuery, 'customer_id', 'Customer', $sort, $dir) ?></th><?php endif; ?>
            <th>SIP</th><?php if ($staff): ?><th>Dir</th><?php endif; ?>
            <th><?= sort_link($listBase, $sortQuery, 'src', 'CallerID', $sort, $dir) ?></th>
            <th>PP</th>
            <th><?= sort_link($listBase, $sortQuery, 'dst_normalized', 'Destination', $sort, $dir) ?></th>
            <th>Description</th>
            <th><?= sort_link($listBase, $sortQuery, 'disposition', 'Result', $sort, $dir) ?></th>
            <?php if ($staff): ?><th>SIP code</th><?php endif; ?>
            <?php if ($staff): ?>
                <th class="os-num"><?= sort_link($listBase, $sortQuery, 'duration_actual', 'Duration', $sort, $dir) ?></th>
                <th class="os-num">Billed</th>
            <?php else: ?>
                <th class="os-num"><?= sort_link($listBase, $sortQuery, 'duration_actual', 'Duration', $sort, $dir) ?></th>
            <?php endif; ?>
            <th>Hangup</th><?php if ($staff): ?><th>IP</th><?php endif; ?><th>I/S</th>
            <th class="os-num"><?= sort_link($listBase, $sortQuery, 'customer_charge', 'Charge', $sort, $dir) ?></th>
            <?php if ($showCost): ?>
                <th>Provider / Trunk</th>
                <th class="os-num"><?= sort_link($listBase, $sortQuery, 'carrier_cost', 'Cost', $sort, $dir) ?></th>
                <th class="os-num">Margin</th>
            <?php endif; ?>
        </tr></thead>
        <tbody>
        <?php foreach ($result['rows'] as $c):
            $disp = (string) ($c['disposition'] ?? '');
            $why = trim((string) ($c['failure_reason'] ?? ''));
            $sipCode = (int) ($c['sip_response'] ?? 0);
            $blockCode = \Ownswitch\Support\CapBlockNote::code($why);
            if ($blockCode === null && $sipCode === 402) {
                $blockCode = \Ownswitch\Support\CapBlockNote::isReserveRestricted($why) ? 'R-R' : 'N-B';
            }
            if ($disp === 'SUSPENDED' || $blockCode === 'SUSP' || stripos($why, 'Account Suspended') !== false) {
                $resultText = 'Suspended';
            } elseif ($blockCode !== null) {
                $resultText = ($c['result_label'] ?? '') !== ''
                    ? (string) $c['result_label']
                    : ($blockCode === 'N-B' ? 'No Balance' : ($blockCode === 'R-R' ? 'Reserve Restricted' : ($blockCode === 'SUSP' ? 'Suspended' : $blockCode)));
            } elseif ($why === 'CLI restricted' || stripos($why, 'CLI restricted') !== false) {
                $resultText = 'CLI restricted';
            } elseif (stripos($why, 'CC-CPS') !== false || strcasecmp($disp, 'CC-CPS limited') === 0) {
                $resultText = 'CC-CPS limited';
            } elseif (stripos($why, 'Congestion') !== false) {
                $resultText = 'Congestion';
            } elseif (stripos($why, 'Account Unavailable') !== false || stripos($why, 'no_customer') !== false) {
                $resultText = 'Account Unavailable';
            } elseif (stripos($why, 'Unrated Destination') !== false) {
                $resultText = 'Unrated Destination';
            } else {
                $resultText = $disp !== '' ? $disp : '—';
            }
            $dispCls = match ($resultText) {
                'ANSWERED' => 'success',
                'BUSY' => 'warning',
                'NO_ANSWER' => 'info',
                'CANCELLED' => 'secondary',
                'Suspended', 'No Balance', 'N-B', 'Reserve Restricted', 'R-R', 'UCAP', 'TCAP', 'U-C', 'T-C', 'CLI restricted', 'Congestion', 'CC-CPS limited', 'Unrated Destination', 'Account Unavailable' => 'danger',
                default => 'danger',
            };
            $rowCls = $disp === 'ANSWERED' ? 'os-cdr-row--answered' : (in_array($disp, ['FAILED', 'BUSY', 'NO_ANSWER', 'CANCELLED', 'SUSPENDED', 'CC-CPS limited'], true) ? 'os-cdr-row--failed' : '');
            ?>
            <tr class="<?= e($rowCls) ?>">
                <?php if ($canDelete): ?>
                <td><input type="checkbox" form="cdr-bulk-form" name="ids[]" value="<?= e((string) $c['id']) ?>" class="cdr-row-check"></td>
                <?php endif; ?>
                <?php if ($showSipTrace): ?>
                <td class="text-nowrap text-center">
                    <a href="<?= e($cdrDetailUrl((int) $c['id'])) ?>#sip-trace" class="btn btn-link btn-sm p-0 align-baseline text-decoration-none<?= empty($c['has_sip_trace']) ? ' text-muted' : '' ?>" title="<?= !empty($c['has_sip_trace']) ? 'Open SIP trace' : 'Open CDR detail' ?>" aria-label="SIP trace">
                        <i class="bi bi-diagram-3"></i>
                    </a>
                    <?php if (!empty($c['is_demo'])): ?> <span class="badge text-bg-warning">DEMO</span><?php endif; ?>
                </td>
                <?php endif; ?>
                <td class="os-mono"><a href="<?= e($cdrDetailUrl((int) $c['id'])) ?>"><?= e(fmt_local((string) $c['setup_at'])) ?></a><?php if (!$showSipTrace && !empty($c['is_demo'])): ?> <span class="badge text-bg-warning">DEMO</span><?php endif; ?></td>
                <?php if ($customers): ?><td><?= e($c['customer_name'] ?? '—') ?></td><?php endif; ?>
                <td class="os-mono"><?= e($c['sip_username'] ?? '—') ?></td>
                <?php if ($staff): ?>
                <td class="small"><?php
                    $dirCol = (string) ($c['direction'] ?? '');
                    echo e($dirCol === 'inbound-did' || $dirCol === 'inbound' ? 'In' : ($dirCol === 'outbound' ? 'Out' : ($dirCol !== '' ? $dirCol : '—')));
                ?></td>
                <?php endif; ?>
                <td class="os-mono"><?= e($c['src'] ?? '—') ?></td>
                <td class="os-mono"><?php
                    $pp = trim((string) ($c['plan_prefix'] ?? ''));
                    echo $pp !== '' ? e($pp) : '<span class="text-muted">—</span>';
                ?></td>
                <td class="os-mono"><?= e($c['dst_normalized']) ?></td>
                <td><?php if (!empty($c['area_description'])): ?><span class="os-area-tag"><?= e((string) $c['area_description']) ?></span><?php else: ?><span class="text-muted">—</span><?php endif; ?></td>
                <td><span class="badge text-bg-<?= e($dispCls) ?>" title="<?= e($why !== '' ? $why : $resultText) ?>"><?= e($resultText) ?></span></td>
                <?php if ($staff): ?>
                <td class="small" title="<?= e($c['sip_code_label'] ?? '') ?>"><?= e($c['sip_code_short'] ?? ($c['sip_response'] ?? '—')) ?></td>
                <td class="os-num" title="<?= !empty($c['duration_ms']) ? e((string) (int) $c['duration_ms'] . ' ms') : '' ?>"><?= e(fmt_talk($c['duration_actual'] ?? 0, $c['duration_ms'] ?? null)) ?></td>
                <td class="os-num"><?= e($c['duration_billable_customer']) ?></td>
                <?php else: ?>
                <td class="os-num os-mono"><?= e(fmt_duration($c['duration_billable_customer'] ?? 0)) ?></td>
                <?php endif; ?>
                <td class="small"><?= e(\Ownswitch\Support\HangupSide::label(isset($c['hangup_initiator']) ? (string) $c['hangup_initiator'] : null)) ?></td>
                <?php if ($staff): ?><td class="os-mono small"><?= e($c['source_ip'] ?? '—') ?></td><?php endif; ?>
                <td class="os-mono"><?= e($c['customer_initial'] ?? '—') ?>/<?= e($c['customer_subsequent'] ?? '—') ?></td>
                <td class="os-num os-mono"><?= e($c['customer_charge']) ?></td>
                <?php if ($showCost): ?>
                    <td><?php
                        $prov = trim((string) ($c['carrier_name'] ?? ''));
                        $trk = trim((string) ($c['trunk_name'] ?? ''));
                        echo e($prov !== '' && $trk !== '' ? $prov . ' / ' . $trk : ($trk !== '' ? $trk : ($prov !== '' ? $prov : '—')));
                    ?></td>
                    <td class="os-num os-mono"><?= e($c['carrier_cost']) ?></td>
                    <td class="os-num os-mono"><?= e($c['gross_margin']) ?></td>
                <?php endif; ?>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    </form>
    <?php include __DIR__ . '/../partials/pagination.php'; ?>
<?php endif; ?>
</div>
</div>
