<?php
/**
 * @var string $title @var string $base @var string $singular @var string $plural
 * @var list<array<string,mixed>> $fields @var array $result @var string $q @var array $filters @var bool $canWrite @var string $emptyHint @var array $query
$canAdd = $canAdd ?? $canWrite;
$canEdit = $canEdit ?? $canWrite;
$canDelete = $canDelete ?? $canWrite;
 * @var string $sort @var string $dir
 */
$cols = array_values(array_filter($fields, static fn ($f) => !empty($f['list'])));
$sort = is_string($sort ?? null) ? (string) $sort : (is_string($query['sort'] ?? null) ? (string) $query['sort'] : 'id');
$dir = strtolower((string) ($dir ?? ($query['dir'] ?? 'desc'))) === 'asc' ? 'asc' : 'desc';
$cell = static function (array $f, mixed $v): string {
    if ($v === null || $v === '') {
        return '<span class="text-muted">—</span>';
    }
    if (($f['type'] ?? '') === 'select' && isset($f['options'][$v])) {
        $label = (string) ($f['list_options'][$v] ?? $f['options'][$v]);
        if ($f['name'] === 'status') {
            $cls = ['active' => 'success', 'suspended' => 'danger', 'disabled' => 'secondary', 'closed' => 'dark', 'unused' => 'success', 'used' => 'primary'][$v] ?? 'secondary';
            return '<span class="badge text-bg-' . e($cls) . '">' . e($label) . '</span>';
        }
        return e($label);
    }
    if (($f['type'] ?? '') === 'multiselect' && is_string($v)) {
        return e($v);
    }
    if (($f['name'] ?? '') === 'trunks') {
        // Trunk Groups list: compact waterfall (1st → 2nd → …) with last-hour ASR.
        if (!is_array($v) || $v === []) {
            return '<span class="text-muted">—</span>';
        }
        $ordinal = static function (int $n): string {
            $suf = ['th', 'st', 'nd', 'rd', 'th', 'th', 'th', 'th', 'th', 'th'];
            $mod = $n % 100;
            if ($mod >= 11 && $mod <= 13) {
                return $n . 'th';
            }
            return $n . ($suf[$n % 10] ?? 'th');
        };
        $parts = [];
        $rank = 0;
        foreach ($v as $step) {
            if (!is_array($step)) {
                continue;
            }
            $name = trim((string) ($step['name'] ?? ''));
            if ($name === '') {
                continue;
            }
            $carrier = trim((string) ($step['carrier'] ?? ''));
            // Avoid "Peer / Peer" when carrier and trunk share the same label.
            if ($carrier === '' || strcasecmp($carrier, $name) === 0) {
                $label = e($name);
            } else {
                $label = e($carrier) . ' / ' . e($name);
            }
            $on = !empty($step['on']);
            $attempts = (int) ($step['attempts'] ?? 0);
            $answered = (int) ($step['answered'] ?? 0);
            $asrRaw = $step['asr'] ?? null;
            $asr = is_numeric($asrRaw) ? (float) $asrRaw : null;
            $acdRaw = $step['acd'] ?? null;
            $acd = is_numeric($acdRaw) ? (float) $acdRaw : null;
            $hasAsr = $on && $attempts > 0 && $asr !== null;
            $asrCls = 'is-none';
            if ($hasAsr) {
                $asrCls = $asr >= 70.0 ? 'is-good' : ($asr >= 40.0 ? 'is-mid' : 'is-low');
            }
            $asrText = $hasAsr ? (number_format($asr, 0) . '%') : ($on ? '—' : '');
            $acdText = ($hasAsr && $answered > 0 && $acd !== null) ? (number_format($acd, 0) . 's') : '';
            $tip = $on
                ? ('Route #' . ($rank + 1) . ($hasAsr
                    ? (' · last 1h ASR ' . number_format($asr, 1) . '% · ACD '
                        . ($acd !== null ? number_format($acd, 1) . 's' : '—')
                        . ' (' . $answered . '/' . $attempts . ')')
                    : ' · last 1h: no attempts'))
                : 'In group but not used';
            $meter = '';
            if ($on) {
                $w = $hasAsr ? max(0, min(100, $asr)) : 0;
                $meter = '<span class="os-tg-asr ' . e($asrCls) . '" title="' . e($tip) . '">'
                    . '<span class="os-tg-asr-bar"><span style="width:' . e((string) $w) . '%"></span></span>'
                    . '<span class="os-tg-asr-val">' . e($asrText !== '' ? $asrText : '—') . '</span>'
                    . ($acdText !== '' ? '<span class="os-tg-acd-val">' . e($acdText) . '</span>' : '')
                    . '<span class="os-tg-asr-lbl">1h</span>'
                    . '</span>';
            }
            if ($on) {
                $rank++;
                $parts[] = '<span class="os-tg-step" title="' . e($tip) . '">'
                    . '<span class="os-tg-rank">' . e($ordinal($rank)) . '</span>'
                    . '<span class="os-tg-body">'
                    . '<span class="os-tg-name">' . $label . '</span>'
                    . $meter
                    . '</span>'
                    . '</span>';
            } else {
                $parts[] = '<span class="os-tg-step is-off" title="' . e($tip) . '">'
                    . '<span class="os-tg-rank">Off</span>'
                    . '<span class="os-tg-body"><span class="os-tg-name">' . $label . '</span></span>'
                    . '</span>';
            }
        }
        if ($parts === []) {
            return '<span class="text-muted">—</span>';
        }
        return '<div class="os-tg-waterfall" aria-label="Failover waterfall, last 1 hour ASR and ACD">'
            . implode('<span class="os-tg-arrow" aria-hidden="true"><i class="bi bi-chevron-right"></i></span>', $parts)
            . '</div>';
    }
    if (($f['name'] ?? '') === 'media_policy') {
        $key = ($v === null || $v === '') ? '' : (string) $v;
        // Empty/default → show effective Settings policy (e.g. Default (Direct)).
        if ($key === '' || $key === 'default' || $key === 'inherit') {
            $eff = \Ownswitch\Support\MediaPolicy::defaultLabel();
            return e('Default (' . $eff . ')');
        }
        $labels = $f['list_options'] ?? [
            '' => 'Default',
            'direct' => 'Direct',
            'relay' => 'Relay',
            'record' => 'Record',
        ];
        return e((string) ($labels[$key] ?? ($f['options'][$key] ?? $key)));
    }
    if (($f['name'] ?? '') === 'balance') {
        return '<span class="os-mono">' . e(function_exists('fmt_money') ? fmt_money((string) $v, 2) : (string) $v) . '</span>';
    }
    if (($f['type'] ?? '') === 'number') {
        return '<span class="os-mono">' . e($v) . '</span>';
    }
    if (in_array(($f['name'] ?? ''), ['max_concurrent_calls', 'max_channels', 'max_cps'], true)) {
        if ((string) $v === '-1') {
            return '<span class="badge text-bg-secondary">Unlimited</span>';
        }
        return '<span class="os-mono">' . e((string) $v) . '</span>';
    }
    if (($f['name'] ?? '') === 'max_call_duration') {
        if ($v === null || $v === '' || (int) $v <= 0) {
            return '<span class="text-muted">Default</span>';
        }
        return '<span class="os-mono">' . e((string) (int) $v) . 's</span>';
    }
    if (($f['name'] ?? '') === 'presence') {
        $online = false;
        $ms = null;
        $state = '';
        $peers = [];
        $fwBlocked = false;
        if (is_array($v)) {
            $online = !empty($v['online']);
            $ms = isset($v['ms']) && is_numeric($v['ms']) ? (int) $v['ms'] : null;
            $state = trim((string) ($v['state'] ?? ''));
            $peers = is_array($v['peers'] ?? null) ? $v['peers'] : [];
            $fwBlocked = !empty($v['asr_fw_blocked']) || strcasecmp($state, 'ASR blocked') === 0;
        } elseif (is_string($v)) {
            $online = in_array($v, ['registered', 'online', 'Active', 'reachable', 'REGED'], true);
            $state = $online ? 'REGED' : '';
        }
        $dot = $fwBlocked
            ? '<span class="os-presence-dot os-presence-dot--off" data-os-sip-live-dot title="ASR cool-down firewall DENY" aria-label="Blocked"></span>'
            : ($online
                ? '<span class="os-presence-dot os-presence-dot--on" data-os-sip-live-dot title="' . e($state !== '' ? $state : 'Online') . '" aria-label="Online"></span>'
                : '<span class="os-presence-dot os-presence-dot--off" data-os-sip-live-dot title="' . e($state !== '' ? $state : 'Offline') . '" aria-label="Offline"></span>');
        $hint = '';
        if (!$fwBlocked && count($peers) > 1) {
            $lines = [];
            foreach ($peers as $p) {
                if (!is_array($p)) {
                    continue;
                }
                $ip = trim((string) ($p['ip'] ?? ''));
                if ($ip === '') {
                    continue;
                }
                $port = (int) ($p['port'] ?? 5060);
                $pOnline = !empty($p['online']);
                $pMs = isset($p['ms']) && is_numeric($p['ms']) ? (int) $p['ms'] : null;
                $pState = trim((string) ($p['state'] ?? ($pOnline ? 'IP AUTH' : 'offline')));
                $msLbl = ($pOnline && $pMs !== null && $pMs > 0) ? ($pMs . ' ms') : ($pOnline ? $pState : 'offline');
                $lines[] = '<div class="os-live-hint-row"><span class="os-mono">' . e($ip . ($port > 0 ? ':' . $port : '')) . '</span><span class="os-mono">' . e($msLbl) . '</span></div>';
            }
            if ($lines !== []) {
                $hint = '<span class="os-live-hint" data-os-sip-live-hint tabindex="0" title="All peer IPs"><span class="os-live-hint-badge">+' . e((string) count($lines)) . '</span><span class="os-live-hint-box" data-os-sip-live-hint-box>' . implode('', $lines) . '</span></span>';
            }
        }
        if ($fwBlocked) {
            return '<span class="os-presence" data-os-sip-live-cell>' . $dot . ' <span class="small text-danger" data-os-sip-live-ms title="SIP IP blocked by ASR cool-down">blocked</span></span>';
        }
        if ($online && $ms !== null && $ms > 0) {
            $cls = $ms < 80 ? 'success' : ($ms < 200 ? 'warning' : 'danger');
            return '<span class="os-presence" data-os-sip-live-cell>' . $dot . ' <span class="os-mono text-' . $cls . '" data-os-sip-live-ms>' . e((string) $ms) . ' ms</span>' . $hint . '</span>';
        }
        if ($online) {
            $lbl = $state !== '' ? $state : 'REGED';
            return '<span class="os-presence" data-os-sip-live-cell>' . $dot . ' <span class="small text-muted" data-os-sip-live-ms>' . e($lbl) . '</span>' . $hint . '</span>';
        }
        return '<span class="os-presence" data-os-sip-live-cell>' . $dot . ' <span class="small text-muted" data-os-sip-live-ms>offline</span>' . $hint . '</span>';
    }
    if (($f['name'] ?? '') === 'latency_ms') {
        if (is_array($v)) {
            $online = !empty($v['online']);
            $ms = isset($v['ms']) && is_numeric($v['ms']) ? (int) $v['ms'] : null;
            $state = trim((string) ($v['state'] ?? ''));
            $fwBlocked = !empty($v['asr_fw_blocked']) || strcasecmp($state, 'ASR blocked') === 0;
            if ($fwBlocked) {
                return '<span class="os-presence"><span class="os-presence-dot os-presence-dot--off" title="ASR cool-down firewall DENY"></span> <span class="small text-danger">blocked</span></span>';
            }
            $dot = $online
                ? '<span class="os-presence-dot os-presence-dot--on" title="' . e($state !== '' ? $state : 'Online') . '"></span>'
                : '<span class="os-presence-dot os-presence-dot--off" title="' . e($state !== '' ? $state : 'Offline') . '"></span>';
            if ($online && $ms !== null && $ms > 0) {
                $cls = $ms < 80 ? 'success' : ($ms < 200 ? 'warning' : 'danger');
                return '<span class="os-presence">' . $dot . ' <span class="os-mono text-' . $cls . '">' . e((string) $ms) . ' ms</span></span>';
            }
            if ($online) {
                $lbl = $state !== '' ? $state : 'ok';
                return '<span class="os-presence">' . $dot . ' <span class="small text-muted">' . e($lbl) . '</span></span>';
            }
            $lbl = $state !== '' ? $state : 'offline';
            return '<span class="os-presence">' . $dot . ' <span class="small text-muted">' . e($lbl) . '</span></span>';
        }
        if ($v === null || $v === '' || $v === '—') {
            return '<span class="text-muted">—</span>';
        }
        if ($v === 'n/a' || $v === 'offline') {
            return '<span class="text-muted">' . e((string) $v) . '</span>';
        }
        $n = is_numeric($v) ? (int) $v : null;
        if ($n !== null) {
            $cls = $n < 80 ? 'success' : ($n < 200 ? 'warning' : 'danger');
            return '<span class="os-mono text-' . $cls . '">' . e((string) $n) . ' ms</span>';
        }
        return '<span class="os-mono">' . e((string) $v) . '</span>';
    }
    if (($f['name'] ?? '') === 'reg_status') {
        $online = ($v === 'registered' || $v === 'online' || $v === 'Active' || $v === 'reachable');
        $dot = $online
            ? '<span class="os-presence-dot os-presence-dot--on" title="Online"></span>'
            : '<span class="os-presence-dot os-presence-dot--off" title="Offline"></span>';
        return '<span class="os-presence">' . $dot . '</span>';
    }
    return e((string) $v);
};
$statusField = null;
foreach ($fields as $f) {
    if ($f['name'] === 'status' && ($f['type'] ?? '') === 'select') {
        $statusField = $f;
    }
}
$hideIdColumn = !empty($hideIdColumn);
$colCount = ($hideIdColumn ? 0 : 1) + count($cols) + 1;
$listIcons = [
    '/trunks' => 'hdd-network',
    '/providers' => 'building',
    '/trunk-groups' => 'diagram-3',
    '/rate-plans' => 'journal-text',
    '/plan-prefixes' => 'signpost-split',
    '/tariffs' => 'currency-exchange',
    '/provider-rates' => 'tags',
    '/prefixes' => 'hash',
    '/area-codes' => 'geo-alt',
    '/users' => 'people',
    '/sip-users' => 'telephone-outbound',
];
$listIcon = $listIcons[$base] ?? 'table';
// Portal blue accent for all list hubs (trunks / users / rates).
$listTone = match ($base) {
    '/trunks', '/providers', '/trunk-groups',
    '/rate-plans', '/plan-prefixes', '/tariffs', '/provider-rates', '/prefixes', '/area-codes',
    '/users', '/sip-users' => 'billing',
    default => 'default',
};
?>
<div class="os-list-suite" data-list-base="<?= e((string) $base) ?>" data-list-tone="<?= e($listTone) ?>">
<div class="os-page-head os-list-head">
    <div class="os-list-head-main">
        <span class="os-list-glyph" aria-hidden="true"><i class="bi bi-<?= e($listIcon) ?>"></i></span>
        <div>
            <h1 class="os-page-title"><?= e($plural) ?> <span class="os-count"><?= e($result['total']) ?></span></h1>
            <p class="os-page-sub"><?= e((int) $result['total'] === 0 && $emptyHint !== '' ? $emptyHint : ('Manage ' . strtolower($plural))) ?></p>
        </div>
    </div>
    <div class="d-flex flex-wrap gap-2 os-list-actions">
        <?php foreach (($headerLinks ?? []) as $link): ?>
            <a class="btn <?= e((string) ($link['class'] ?? 'btn-outline-secondary')) ?> btn-sm" href="<?= e(url((string) $link['href'])) ?>">
                <?php if (!empty($link['icon'])): ?><i class="bi bi-<?= e((string) $link['icon']) ?> me-1"></i><?php endif; ?>
                <?= e((string) $link['label']) ?>
            </a>
        <?php endforeach; ?>
        <?php if ($canAdd): ?>
            <a class="btn btn-primary btn-sm" href="<?= e(url($base . '/create')) ?>"><i class="bi bi-plus-lg me-1"></i>New <?= e(strtolower($singular)) ?></a>
        <?php endif; ?>
    </div>
</div>

<?php if (!empty($listTopPartial) && preg_match('#^[a-z0-9_/\-]+$#i', (string) $listTopPartial)) {
    require __DIR__ . '/../' . $listTopPartial . '.php';
} ?>

<?php
$bulkDelete = !empty($bulkDelete);
$bulkRateUpdate = !empty($bulkRateUpdate);
$bulkPrefixUpdate = !empty($bulkPrefixUpdate);
$showBulk = ($bulkDelete && $canDelete) || (($bulkRateUpdate || $bulkPrefixUpdate) && $canEdit);
$ownerFilter = $ownerFilter ?? null;
?>
<form method="get" class="os-toolbar os-list-toolbar row g-2 align-items-end" action="<?= e(url($base)) ?>" id="os-list-filters">
    <input type="hidden" name="sort" value="<?= e($sort) ?>">
    <input type="hidden" name="dir" value="<?= e($dir) ?>">
    <div class="col-12 col-md-4">
        <label class="form-label small mb-1" for="q">Search</label>
        <div class="input-group input-group-sm os-search-group">
            <span class="input-group-text"><i class="bi bi-search"></i></span>
            <input type="search" class="form-control" id="q" name="q" value="<?= e($q) ?>" placeholder="Search…" maxlength="100" aria-label="Search">
        </div>
    </div>
    <?php if (is_array($ownerFilter) && !empty($ownerFilter['options'])): ?>
        <div class="col-6 col-md-3 col-lg-2">
            <label class="form-label small mb-1" for="<?= e($ownerFilter['name']) ?>"><?= e($ownerFilter['label']) ?></label>
            <select name="<?= e($ownerFilter['name']) ?>" id="<?= e($ownerFilter['name']) ?>" class="form-select form-select-sm" data-autosubmit aria-label="<?= e($ownerFilter['label']) ?>">
                <?php foreach ($ownerFilter['options'] as $k => $label): ?>
                    <option value="<?= e((string) $k) ?>"<?= (($filters[$ownerFilter['name']] ?? '') === (string) $k) ? ' selected' : '' ?>><?= e($label) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
    <?php endif; ?>
    <?php if ($statusField): ?>
        <div class="col-6 col-md-3 col-lg-2">
            <label class="form-label small mb-1" for="status">Status</label>
            <select name="status" id="status" class="form-select form-select-sm" data-autosubmit aria-label="Status">
                <option value="">All statuses</option>
                <?php foreach ($statusField['options'] as $k => $label): ?>
                    <option value="<?= e($k) ?>"<?= (($filters['status'] ?? '') === (string) $k) ? ' selected' : '' ?>><?= e($label) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
    <?php endif; ?>
    <div class="col-auto"><button class="btn btn-outline-secondary btn-sm" type="submit">Filter</button></div>
</form>

<div class="os-table-wrap os-list-card">
    <?php if ($result['total'] === 0): ?>
        <div class="os-empty os-list-empty">
            <div class="os-list-empty-icon" aria-hidden="true"><i class="bi bi-<?= e($listIcon) ?>"></i></div>
            <div class="os-empty-title">No <?= e(strtolower($plural)) ?> found</div>
            <div><?= e($q !== '' || $filters ? 'Nothing matches the current filters.' : $emptyHint) ?></div>
            <?php if ($canAdd && $q === '' && !$filters): ?>
                <a class="btn btn-primary btn-sm mt-3" href="<?= e(url($base . '/create')) ?>">Create the first <?= e(strtolower($singular)) ?></a>
            <?php endif; ?>
        </div>
    <?php else: ?>
        <?php if ($showBulk): ?>
            <form method="post" action="<?= e(url($base . '/bulk-delete')) ?>" id="os-bulk-form" data-submitter-confirm>
                <?= csrf_field() ?>
                <input type="hidden" name="mode" id="os-bulk-mode" value="selected">
                <input type="hidden" name="q" value="<?= e($q) ?>">
                <?php foreach ($filters as $fk => $fv): ?>
                    <input type="hidden" name="<?= e((string) $fk) ?>" value="<?= e((string) $fv) ?>">
                <?php endforeach; ?>
                <div class="os-bulk-bar d-flex flex-wrap gap-2 align-items-center">
                    <?php if ($bulkDelete): ?>
                    <button type="submit" class="btn btn-outline-danger btn-sm" data-bulk-mode="selected" data-confirm="Delete selected <?= e(strtolower($plural)) ?>? This cannot be undone.">
                        <i class="bi bi-trash me-1"></i>Delete selected
                    </button>
                    <button type="submit" class="btn btn-outline-danger btn-sm" data-bulk-mode="filtered" data-confirm="Delete ALL <?= e((string) $result['total']) ?> <?= e(strtolower($plural)) ?> matching this search/filter (not only this page)? This cannot be undone.">
                        <i class="bi bi-funnel me-1"></i>Delete matching filter (<?= e((string) $result['total']) ?>)
                    </button>
                    <?php endif; ?>
                    <?php if ($bulkRateUpdate): ?>
                    <button type="button" class="btn btn-outline-primary btn-sm" data-bs-toggle="modal" data-bs-target="#os-batch-rate-modal">
                        <i class="bi bi-pencil-square me-1"></i>Batch edit
                    </button>
                    <?php endif; ?>
                    <?php if ($bulkPrefixUpdate): ?>
                    <button type="button" class="btn btn-outline-primary btn-sm" data-bs-toggle="modal" data-bs-target="#os-batch-prefix-modal">
                        <i class="bi bi-geo-alt me-1"></i>Rename destination
                    </button>
                    <?php endif; ?>
                    <span class="small text-muted"><?php if ($bulkRateUpdate): ?>Batch edit: tick rows, or match a prefix (e.g. set destination USA on all 1…).<?php elseif ($bulkPrefixUpdate): ?>Tick rows or enter dial codes, then Rename destination.<?php endif; ?><?= $bulkDelete ? ' Delete uses the red buttons.' : '' ?></span>
                </div>
        <?php endif; ?>
        <?php
        $sipLivePollUrl = is_string($sipLivePollUrl ?? null) ? (string) $sipLivePollUrl : '';
        $sipLiveEnabled = $sipLivePollUrl !== '' && ($base ?? '') === '/sip-users';
        ?>
        <?php
        $virtualListColumns = is_array($virtualListColumns ?? null) ? $virtualListColumns : ['presence', 'latency_ms', 'reg_status', 'trunks', 'shared_ips'];
        $headerFilterCols = is_array($headerFilterCols ?? null) ? $headerFilterCols : [];
        $headerFilterSet = array_fill_keys($headerFilterCols, true);
        // Avoid duplicate names with toolbar selects (same GET form).
        $toolbarFilterNames = ['status'];
        if (is_array($ownerFilter) && !empty($ownerFilter['name'])) {
            $toolbarFilterNames[] = (string) $ownerFilter['name'];
        }
        ?>
        <div class="os-table-scroll"<?= $sipLiveEnabled ? ' data-os-sip-live data-url="' . e($sipLivePollUrl) . '" data-interval="10000"' : '' ?>>
            <table class="os-table os-list-data-table">
                <colgroup>
                    <?php if ($showBulk): ?><col style="width:2.25rem"><?php endif; ?>
                    <?php if (!$hideIdColumn): ?><col class="os-col-id"><?php endif; ?>
                    <?php foreach ($cols as $_): ?><col><?php endforeach; ?>
                    <col class="os-col-actions">
                </colgroup>
                <thead>
                    <tr>
                        <?php if ($showBulk): ?>
                            <th scope="col"><input type="checkbox" class="form-check-input" id="os-bulk-all" aria-label="Select all"></th>
                        <?php endif; ?>
                        <?php if (!$hideIdColumn): ?><th scope="col" class="os-col-id"><?= sort_link($base, $query, 'id', 'ID', $sort, $dir) ?></th><?php endif; ?>
                        <?php foreach ($cols as $c):
                            $cname = (string) ($c['name'] ?? '');
                            $clabel = (string) ($c['label'] ?? $cname);
                            if ($cname !== '' && !in_array($cname, $virtualListColumns, true) && empty($c['no_sort'])) {
                                echo '<th scope="col">' . sort_link($base, $query, $cname, $clabel, $sort, $dir) . '</th>';
                            } else {
                                echo '<th scope="col">' . e($clabel) . '</th>';
                            }
                        endforeach; ?>
                        <th scope="col" class="os-col-actions">Actions</th>
                    </tr>
                    <tr class="os-col-filters">
                        <?php if ($showBulk): ?><th class="os-col-filter" aria-hidden="true"></th><?php endif; ?>
                        <?php if (!$hideIdColumn): ?>
                            <th class="os-col-filter os-col-id">
                                <?php if (!empty($headerFilterSet['id'])): ?>
                                    <input type="search" class="form-control form-control-sm os-col-filter-input os-mono" name="id" form="os-list-filters" value="<?= e((string) ($filters['id'] ?? '')) ?>" placeholder="Filter" maxlength="20" data-os-col-filter aria-label="Filter ID">
                                <?php endif; ?>
                            </th>
                        <?php endif; ?>
                        <?php foreach ($cols as $c):
                            $cname = (string) ($c['name'] ?? '');
                            $clabel = (string) ($c['label'] ?? $cname);
                            $canFilter = $cname !== '' && !empty($headerFilterSet[$cname]) && !in_array($cname, $toolbarFilterNames, true);
                            ?>
                            <th class="os-col-filter">
                                <?php if ($canFilter): ?>
                                    <?php if (($c['type'] ?? '') === 'select' && is_array($c['options'] ?? null)): ?>
                                        <select class="form-select form-select-sm os-col-filter-input" name="<?= e($cname) ?>" form="os-list-filters" data-os-col-filter data-autosubmit aria-label="Filter <?= e($clabel) ?>">
                                            <option value="">All</option>
                                            <?php foreach ($c['options'] as $ok => $olabel): ?>
                                                <option value="<?= e((string) $ok) ?>"<?= ((string) ($filters[$cname] ?? '') === (string) $ok) ? ' selected' : '' ?>><?= e((string) $olabel) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    <?php else: ?>
                                        <input type="search" class="form-control form-control-sm os-col-filter-input" name="<?= e($cname) ?>" form="os-list-filters" value="<?= e((string) ($filters[$cname] ?? '')) ?>" placeholder="Filter" maxlength="100" data-os-col-filter aria-label="Filter <?= e($clabel) ?>">
                                    <?php endif; ?>
                                <?php endif; ?>
                            </th>
                        <?php endforeach; ?>
                        <th class="os-col-filter os-col-actions" aria-hidden="true"></th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($result['rows'] as $row): ?>
                    <tr<?= $sipLiveEnabled ? ' data-os-sip-live-row data-id="' . e((string) (int) ($row['id'] ?? 0)) . '"' : '' ?>>
                        <?php if ($showBulk): ?>
                            <td><input type="checkbox" class="form-check-input os-bulk-id" name="ids[]" value="<?= e((string) $row['id']) ?>" form="os-bulk-form" aria-label="Select <?= e((string) $row['id']) ?>"></td>
                        <?php endif; ?>
                        <?php if (!$hideIdColumn): ?><td class="os-mono os-col-id"><?= e($row['id']) ?></td><?php endif; ?>
                        <?php foreach ($cols as $c): ?>
                            <?php
                            $cellVal = $row[$c['name']] ?? null;
                            // CAP rate type only applies when a CAP is set
                            if (($c['name'] ?? '') === 'rate_cap_type') {
                                $capRaw = $row['rate_cap'] ?? null;
                                if ($capRaw === null || $capRaw === '' || (is_numeric($capRaw) && (float) $capRaw <= 0)) {
                                    $cellVal = null;
                                }
                            }
                            $sharedIps = is_array($row['shared_ips'] ?? null) ? $row['shared_ips'] : [];
                            $showSharedIp = ($c['name'] ?? '') === 'sip_host' && $sharedIps !== [];
                            ?>
                            <td><?= $cell($c, $cellVal) ?><?php if ($showSharedIp): ?>
                                <span class="badge text-bg-warning text-dark ms-1" title="Also used by other SIP users: <?= e(implode(', ', array_map('strval', $sharedIps))) ?>">Same IP</span>
                            <?php endif; ?></td>
                        <?php endforeach; ?>
                        <td class="os-col-actions">
                            <div class="os-actions-inner">
                                <?php if (($base ?? '') === '/users' || ($base ?? '') === '/providers'): ?>
                                    <a class="btn btn-outline-primary btn-sm" href="<?= e(url($base . '/' . (int) $row['id'] . '/edit?tab=stats')) ?>" title="Stats">
                                        <i class="bi bi-graph-up" aria-hidden="true"></i> Stats
                                    </a>
                                <?php endif; ?>
                                <a class="btn btn-outline-secondary btn-sm" href="<?= e(url($base . '/' . (int) $row['id'] . '/edit')) ?>">
                                    <i class="bi bi-<?= $canEdit ? 'pencil' : 'eye' ?>"></i> <?= $canEdit ? 'Edit' : 'View' ?>
                                </a>
                                <?php if ($canDelete): ?>
                                    <form method="post" action="<?= e(url($base . '/' . (int) $row['id'] . '/delete')) ?>" data-confirm="Delete this <?= e(strtolower($singular)) ?>? This cannot be undone.">
                                        <?= csrf_field() ?>
                                        <button type="submit" class="btn btn-outline-danger btn-sm" aria-label="Delete"><i class="bi bi-trash"></i></button>
                                    </form>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php if ($showBulk): ?></form>
            <?php if ($bulkRateUpdate):
                $batchPriceLabel = (string) ($batchPriceLabel ?? 'Sell Intra-R1');
                $batchInterPriceLabel = (string) ($batchInterPriceLabel ?? 'Sell Inter-R2');
                $batchTrunkGroups = $batchTrunkGroups ?? null;
                $batchPlanPrefixes = $batchPlanPrefixes ?? null;
                $batchAllowDestination = !empty($batchAllowDestination);
                $filterTotal = (int) ($result['total'] ?? 0);
            ?>
            <div class="modal fade" id="os-batch-rate-modal" tabindex="-1" aria-labelledby="os-batch-rate-title" aria-hidden="true">
                <div class="modal-dialog modal-lg">
                    <form method="post" action="<?= e(url($base . '/bulk-rate-update')) ?>" class="modal-content" id="os-batch-rate-form">
                        <?= csrf_field() ?>
                        <input type="hidden" name="selection_mode" id="os-batch-selection-mode" value="selected">
                        <input type="hidden" name="q" value="<?= e($q) ?>">
                        <?php foreach ($filters as $fk => $fv): ?>
                            <input type="hidden" name="<?= e((string) $fk) ?>" value="<?= e((string) $fv) ?>">
                        <?php endforeach; ?>
                        <div id="os-batch-rate-ids"></div>
                        <div class="modal-header">
                            <h5 class="modal-title" id="os-batch-rate-title">Batch edit</h5>
                            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                        </div>
                        <div class="modal-body">
                            <p class="small mb-3">Fill only the fields you want to change. Then choose which rows to update.</p>

                            <?php if ($batchAllowDestination): ?>
                            <div class="mb-3">
                                <label class="form-label" for="batch_destination">Destination name</label>
                                <input type="text" class="form-control form-control-sm" name="destination" id="batch_destination" placeholder="e.g. USA" maxlength="120" autocomplete="off">
                            </div>
                            <div class="row g-2 mb-3">
                                <div class="col-md-6">
                                    <label class="form-label" for="batch_status">Status</label>
                                    <select name="status" id="batch_status" class="form-select form-select-sm">
                                        <option value="">Leave unchanged</option>
                                        <option value="active">Active</option>
                                        <option value="disabled">Disabled</option>
                                    </select>
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label" for="batch_connect_fee">Connect fee</label>
                                    <input type="text" class="form-control form-control-sm os-mono" name="connect_fee" id="batch_connect_fee" placeholder="Leave blank = unchanged" inputmode="decimal">
                                </div>
                            </div>
                            <?php endif; ?>

                            <?php if (is_array($batchTrunkGroups)): ?>
                            <div class="mb-3">
                                <label class="form-label" for="batch_routing_plan_id">Trunk groups</label>
                                <select name="routing_plan_id" id="batch_routing_plan_id" class="form-select form-select-sm">
                                    <?php foreach ($batchTrunkGroups as $k => $label): ?>
                                        <option value="<?= e((string) $k) ?>"><?= e((string) $label) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <?php endif; ?>
                            <?php if (is_array($batchPlanPrefixes)): ?>
                            <div class="mb-3">
                                <label class="form-label" for="batch_plan_prefix_id">Plan prefix</label>
                                <select name="plan_prefix_id" id="batch_plan_prefix_id" class="form-select form-select-sm">
                                    <?php foreach ($batchPlanPrefixes as $k => $label): ?>
                                        <option value="<?= e((string) $k) ?>"><?= e((string) $label) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <?php endif; ?>

                            <div class="row g-2 mb-3">
                                <div class="col-md-6">
                                    <label class="form-label" for="rate_mode"><?= e($batchPriceLabel) ?></label>
                                    <select name="rate_mode" id="rate_mode" class="form-select form-select-sm">
                                        <option value="percent">Percent change (10 = +10%, -5 = −5%)</option>
                                        <option value="absolute">Replace with this price</option>
                                    </select>
                                    <input type="text" class="form-control form-control-sm os-mono mt-1" name="rate_value" id="rate_value" placeholder="Leave blank = unchanged" inputmode="decimal">
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label" for="rate_inter_mode"><?= e($batchInterPriceLabel) ?></label>
                                    <select name="rate_inter_mode" id="rate_inter_mode" class="form-select form-select-sm">
                                        <option value="percent">Percent change (10 = +10%, -5 = −5%)</option>
                                        <option value="absolute">Replace with this price</option>
                                    </select>
                                    <input type="text" class="form-control form-control-sm os-mono mt-1" name="rate_inter_value" id="rate_inter_value" placeholder="Leave blank = unchanged" inputmode="decimal">
                                </div>
                            </div>
                            <div class="row g-2 mb-3">
                                <div class="col-md-4">
                                    <label class="form-label" for="batch_initial_increment">Initial block</label>
                                    <input type="text" class="form-control form-control-sm os-mono" name="initial_increment" id="batch_initial_increment" placeholder="Seconds" inputmode="numeric" maxlength="5">
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label" for="batch_subsequent_increment">Billing block</label>
                                    <input type="text" class="form-control form-control-sm os-mono" name="subsequent_increment" id="batch_subsequent_increment" placeholder="Seconds" inputmode="numeric" maxlength="5">
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label" for="batch_additional_time">Additional time (sec)</label>
                                    <input type="text" class="form-control form-control-sm os-mono" name="additional_time" id="batch_additional_time" placeholder="Leave blank = unchanged" inputmode="numeric" maxlength="4">
                                </div>
                            </div>

                            <div class="os-batch-scope mb-0">
                                <div class="form-label mb-2">Which rows?</div>
                                <div class="form-check mb-2">
                                    <input class="form-check-input" type="radio" name="batch_scope_ui" id="batch_scope_selected" value="selected" checked>
                                    <label class="form-check-label" for="batch_scope_selected">
                                        Checked rows on this page <span class="text-muted" id="os-batch-checked-count">(0 checked)</span>
                                    </label>
                                </div>
                                <div class="form-check mb-2">
                                    <input class="form-check-input" type="radio" name="batch_scope_ui" id="batch_scope_prefix" value="prefix">
                                    <label class="form-check-label" for="batch_scope_prefix" style="width:100%">
                                        All rows with this prefix
                                        <div class="row g-2 mt-1">
                                            <div class="col-md-7">
                                                <input type="text" class="form-control form-control-sm os-mono" name="prefix_filter" id="prefix_filter" placeholder="e.g. 1 or 1213" maxlength="32" autocomplete="off">
                                            </div>
                                            <div class="col-md-5">
                                                <select name="prefix_mode" id="prefix_mode" class="form-select form-select-sm">
                                                    <option value="starts">Starts with</option>
                                                    <option value="exact">Exact only</option>
                                                </select>
                                            </div>
                                        </div>
                                    </label>
                                </div>
                                <div class="form-check">
                                    <input class="form-check-input" type="radio" name="batch_scope_ui" id="batch_scope_filtered" value="filtered"<?= ($q === '' && $filters === []) ? ' disabled' : '' ?>>
                                    <label class="form-check-label" for="batch_scope_filtered">
                                        All <?= e((string) $filterTotal) ?> rows in the current list search/filter
                                        <?php if ($q === '' && $filters === []): ?>
                                            <span class="d-block small text-muted">Use the page search/filter first to enable this.</span>
                                        <?php endif; ?>
                                    </label>
                                </div>
                            </div>
                        </div>
                        <div class="modal-footer flex-wrap gap-2">
                            <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                            <button type="submit" class="btn btn-primary btn-sm" id="os-batch-apply" data-once>
                                <i class="bi bi-check2 me-1"></i>Apply changes
                            </button>
                        </div>
                    </form>
                </div>
            </div>
            <?php endif; ?>
            <?php if ($bulkPrefixUpdate): ?>
            <div class="modal fade" id="os-batch-prefix-modal" tabindex="-1" aria-labelledby="os-batch-prefix-title" aria-hidden="true">
                <div class="modal-dialog">
                    <form method="post" action="<?= e(url($base . '/bulk-destination-update')) ?>" class="modal-content" id="os-batch-prefix-form">
                        <?= csrf_field() ?>
                        <input type="hidden" name="q" value="<?= e($q) ?>">
                        <div id="os-batch-prefix-ids"></div>
                        <div class="modal-header">
                            <h5 class="modal-title" id="os-batch-prefix-title">Bulk update destination</h5>
                            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                        </div>
                        <div class="modal-body">
                            <p class="small text-muted mb-3">Set the destination name on selected rows, or match dial codes (e.g. <span class="os-mono">1,1213</span>) and update every matching prefix.</p>
                            <div class="mb-3">
                                <label class="form-label" for="prefix_destination">New destination</label>
                                <input type="text" class="form-control form-control-sm" name="destination" id="prefix_destination" required maxlength="120" placeholder="United States">
                            </div>
                            <div class="mb-3">
                                <label class="form-label" for="prefix_match">Match prefixes (optional)</label>
                                <input type="text" class="form-control form-control-sm os-mono" name="prefix_match" id="prefix_match" placeholder="1, 1213, 44" maxlength="500">
                                <div class="form-text">Comma-separated. When set, selected checkboxes are ignored and all matching prefixes are updated.</div>
                            </div>
                            <div class="mb-0">
                                <label class="form-label" for="bulk_prefix_mode">Prefix match</label>
                                <select name="prefix_mode" id="bulk_prefix_mode" class="form-select form-select-sm">
                                    <option value="starts">Starts with (1 matches 1, 12, 1213…)</option>
                                    <option value="exact">Exact codes only</option>
                                </select>
                            </div>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                            <button type="submit" class="btn btn-primary btn-sm">Update</button>
                        </div>
                    </form>
                </div>
            </div>
            <?php endif; ?>
        <?php endif; ?>
        <?php include __DIR__ . '/../partials/pagination.php'; ?>
    <?php endif; ?>
</div>
</div>
<?php unset($colCount); ?>
