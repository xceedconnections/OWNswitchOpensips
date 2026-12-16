<?php
/** @var array $result @var bool $canDelete @var array $query @var string $q */
$canDelete = !empty($canDelete);
$query = $query ?? [];
$q = (string) ($q ?? ($query['q'] ?? ''));
$page = (int) ($result['page'] ?? 1);
$sort = is_string($query['sort'] ?? null) ? (string) $query['sort'] : 'id';
$dir = strtolower((string) ($query['dir'] ?? 'desc')) === 'asc' ? 'asc' : 'desc';
$basePath = '/recordings';
?>
<div class="os-page-head">
    <div>
        <h1 class="os-page-title">Recordings <span class="os-count"><?= e($result['total']) ?></span></h1>
        <p class="os-page-sub">Calls recorded while SIP media is Record — play/download here (CDR stays log-only)</p>
    </div>
</div>

<form method="get" action="<?= e(url($basePath)) ?>" class="os-report-filters mb-3">
    <?php if ($sort !== 'id'): ?><input type="hidden" name="sort" value="<?= e($sort) ?>"><?php endif; ?>
    <?php if ($dir !== 'desc'): ?><input type="hidden" name="dir" value="<?= e($dir) ?>"><?php endif; ?>
    <div class="os-report-filters-head">
        <div class="fw-semibold">Search</div>
        <div class="small text-muted">SIP user, CallerID, or dialed number</div>
    </div>
    <div class="row g-2 align-items-end">
        <div class="col-md-6 col-lg-4">
            <label class="form-label" for="rec-q">User / CallerID / Dialed</label>
            <input type="search" class="form-control" id="rec-q" name="q" value="<?= e($q) ?>"
                   placeholder="e.g. 13232567660 or 19012084697" maxlength="64" autocomplete="off">
        </div>
        <div class="col-auto d-flex gap-2">
            <button type="submit" class="btn btn-primary btn-sm">Search</button>
            <?php if ($q !== ''): ?>
                <a class="btn btn-outline-secondary btn-sm" href="<?= e(url($basePath)) ?>">Clear</a>
            <?php endif; ?>
        </div>
    </div>
</form>

<div class="os-table-wrap">
<?php if ($result['total'] === 0): ?>
    <div class="os-empty"><div class="os-empty-title">No recordings</div>
        <div><?php if ($q !== ''): ?>
            No recordings match <strong><?= e($q) ?></strong>.
        <?php else: ?>
            Set the SIP user media policy to <strong>Record</strong>. After calls end (or when you switch back to Direct), files show up here. Access is audited.
        <?php endif; ?></div></div>
<?php else: ?>
    <?php if ($canDelete): ?>
    <div class="d-flex flex-wrap gap-2 align-items-center px-3 py-2 border-bottom">
        <button type="button" class="btn btn-outline-secondary btn-sm" id="rec-select-all-btn">Select all on page</button>
        <form method="post" action="<?= e(url('/recordings/delete')) ?>" id="rec-bulk-form" class="d-inline">
            <?= csrf_field() ?>
            <input type="hidden" name="page" value="<?= e((string) $page) ?>">
            <?php if ($q !== ''): ?><input type="hidden" name="q" value="<?= e($q) ?>"><?php endif; ?>
            <div id="rec-bulk-ids"></div>
            <button type="submit" class="btn btn-outline-danger btn-sm" id="rec-delete-selected" data-bulk="1" data-once disabled
                data-confirm="Delete the selected recordings and their audio files permanently?">Delete selected</button>
        </form>
        <span class="small text-muted" id="rec-selected-hint">Select rows, then delete — removes DB rows and WAV/pcap files</span>
    </div>
    <?php endif; ?>
    <div class="table-responsive"><table class="table table-sm table-hover mb-0 os-table">
        <thead><tr>
            <?php if ($canDelete): ?><th style="width:2rem"><input type="checkbox" id="rec-check-all" aria-label="Select all"></th><?php endif; ?>
            <th><?= sort_link($basePath, $query, 'id', 'ID', $sort, $dir) ?></th>
            <th><?= sort_link($basePath, $query, 'created_at', 'Created (UTC)', $sort, $dir) ?></th>
            <th><?= sort_link($basePath, $query, 'sip_username', 'SIP user', $sort, $dir) ?></th>
            <th><?= sort_link($basePath, $query, 'src', 'CallerID', $sort, $dir) ?></th>
            <th><?= sort_link($basePath, $query, 'dst_normalized', 'Called number', $sort, $dir) ?></th>
            <th><?= sort_link($basePath, $query, 'cdr_id', 'CDR', $sort, $dir) ?></th>
            <th class="os-num"><?= sort_link($basePath, $query, 'duration_sec', 'Duration', $sort, $dir) ?></th>
            <th class="os-num"><?= sort_link($basePath, $query, 'size_bytes', 'Size', $sort, $dir) ?></th>
            <th><?= sort_link($basePath, $query, 'status', 'Status', $sort, $dir) ?></th>
            <th></th>
        </tr></thead>
        <tbody><?php foreach ($result['rows'] as $r):
            $playUrl = url('/recordings/' . (int) $r['id'] . '/play');
            $dlUrl = url('/recordings/' . (int) $r['id'] . '/play?download=1');
            $playLabel = trim((string) ($r['src'] ?? '')) . ' → ' . trim((string) ($r['dst_normalized'] ?? ''));
            ?>
            <tr>
                <?php if ($canDelete): ?>
                <td><input type="checkbox" class="rec-row-check" value="<?= e((string) $r['id']) ?>" aria-label="Select recording <?= e((string) $r['id']) ?>"></td>
                <?php endif; ?>
                <td class="os-mono"><?= e($r['id']) ?></td>
                <td class="os-mono"><?= e(substr((string) $r['created_at'], 0, 19)) ?></td>
                <td class="os-mono"><?= e((string) ($r['sip_username'] ?? '') !== '' ? $r['sip_username'] : '—') ?></td>
                <td class="os-mono"><?= e((string) ($r['src'] ?? '') !== '' ? $r['src'] : '—') ?></td>
                <td class="os-mono"><?= e((string) ($r['dst_normalized'] ?? '') !== '' ? $r['dst_normalized'] : '—') ?></td>
                <td><?php if ($r['cdr_id']): ?><a href="<?= e(url('/cdrs/' . (int) $r['cdr_id'])) ?>" class="os-mono"><?= e($r['cdr_id']) ?></a><?php else: ?>—<?php endif; ?></td>
                <td class="os-num os-mono"><?= e(fmt_duration($r['duration_sec'] ?? 0)) ?></td>
                <td class="os-num"><?= e(number_format((int) $r['size_bytes'] / 1024, 1)) ?> KB</td>
                <td><span class="badge text-bg-<?= $r['status'] === 'available' ? 'success' : ($r['status'] === 'pending' ? 'warning' : 'secondary') ?>"><?= e($r['status']) ?></span></td>
                <td class="text-end text-nowrap">
                    <?php if ($r['status'] === 'available'): ?>
                        <button type="button" class="btn btn-outline-secondary btn-sm" title="Play"
                            data-os-play data-src="<?= e($playUrl) ?>" data-download="<?= e($dlUrl) ?>" data-label="<?= e($playLabel) ?>">
                            <i class="bi bi-play-circle"></i>
                        </button>
                        <a class="btn btn-outline-secondary btn-sm" href="<?= e($dlUrl) ?>" title="Download"><i class="bi bi-download"></i></a>
                    <?php endif; ?>
                    <?php if ($canDelete): ?>
                        <form method="post" action="<?= e(url('/recordings/' . (int) $r['id'] . '/delete')) ?>" class="d-inline"
                            data-confirm="Delete this recording and its file?">
                            <?= csrf_field() ?>
                            <?php if ($q !== ''): ?><input type="hidden" name="q" value="<?= e($q) ?>"><?php endif; ?>
                            <button type="submit" class="btn btn-outline-danger btn-sm" data-once>Delete</button>
                        </form>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?></tbody>
    </table></div>
    <?php include __DIR__ . '/../partials/pagination.php'; ?>
<?php endif; ?>
</div>
