<?php
/** @var string $kind @var int $owner_id @var string $step @var ?string $flash @var ?string $token
 * @var list<string> $headers @var array $map @var list $sample @var int $row_count @var ?array $preview
 * @var array $owners @var list<string> $fields @var list<string> $required @var string|null $owner_name */
$isCarrier = $kind === 'carrier';
$ownerLabel = $isCarrier ? 'Provider' : 'Customer plan';
$ownerName = (string) ($owner_name ?? ($owners[$owner_id] ?? ''));
$hasOwner = $owner_id > 0 && isset($owners[$owner_id]);
$exportHref = $hasOwner
    ? url('/tariffs/export?kind=' . rawurlencode($kind) . '&owner_id=' . (int) $owner_id)
    : '#';
?>
<div class="os-page-head">
    <div>
        <h1 class="os-page-title"><?= $isCarrier ? 'Provider rate import / export' : 'Customer plan import / export' ?></h1>
        <p class="os-page-sub">Pick <?= $isCarrier ? 'a provider' : 'a customer rate plan' ?>, download the current CSV, or upload a new list</p>
    </div>
    <a class="btn btn-outline-secondary btn-sm" href="<?= e(url($isCarrier ? '/provider-rates' : '/tariffs')) ?>">Back</a>
</div>
<?php if (!empty($flash)): ?><div class="alert alert-info"><?= e($flash) ?></div><?php endif; ?>

<div class="os-panel p-3 mb-3">
    <div class="d-flex flex-wrap gap-2 mb-3" role="tablist" aria-label="Import type">
        <a class="btn btn-sm <?= !$isCarrier ? 'btn-primary' : 'btn-outline-secondary' ?>"
           href="<?= e(url('/tariffs/import?kind=customer' . ($hasOwner && !$isCarrier ? '&owner_id=' . (int) $owner_id : ''))) ?>">Customer plan</a>
        <a class="btn btn-sm <?= $isCarrier ? 'btn-primary' : 'btn-outline-secondary' ?>"
           href="<?= e(url('/tariffs/import?kind=carrier' . ($hasOwner && $isCarrier ? '&owner_id=' . (int) $owner_id : ''))) ?>">Provider</a>
    </div>

    <form method="get" action="<?= e(url('/tariffs/import')) ?>" class="row g-2 align-items-end">
        <input type="hidden" name="kind" value="<?= e($kind) ?>">
        <div class="col-md-6 col-lg-5">
            <label class="form-label fw-semibold mb-1" for="owner_id"><?= e($ownerLabel) ?> <span class="text-danger">*</span></label>
            <select name="owner_id" id="owner_id" class="form-select" data-autosubmit required>
                <option value="">— select <?= e(strtolower($ownerLabel)) ?> —</option>
                <?php if ($owners === []): ?>
                    <option value="" disabled>No <?= e(strtolower($ownerLabel)) ?>s found — create one first</option>
                <?php endif; ?>
                <?php foreach ($owners as $id => $name): ?>
                    <option value="<?= e((string) $id) ?>"<?= (int) $owner_id === (int) $id ? ' selected' : '' ?>><?= e($name) ?></option>
                <?php endforeach; ?>
            </select>
            <div class="form-text"><?= $isCarrier
                ? 'Provider rates (buy) are imported for the selected provider only.'
                : 'Customer tariffs (sell) are imported for the selected rate plan only.' ?></div>
        </div>
        <div class="col-auto">
            <?php if ($hasOwner): ?>
                <a class="btn btn-outline-secondary" href="<?= e($exportHref) ?>"><i class="bi bi-download me-1"></i>Download CSV</a>
            <?php else: ?>
                <button type="button" class="btn btn-outline-secondary" disabled title="Select <?= e(strtolower($ownerLabel)) ?> first"><i class="bi bi-download me-1"></i>Download CSV</button>
            <?php endif; ?>
        </div>
    </form>
</div>

<div class="alert alert-light border mb-3 small">
    <strong>NPA / NXX:</strong>
    With country code <span class="os-mono">1</span> already on the plan/provider, import rows like
    <span class="os-mono">1213</span> or <span class="os-mono">1416</span>. Longest-prefix match applies.
    Required columns: <span class="os-mono">prefix</span>, <span class="os-mono">rate</span>.
</div>

<?php if ($step === 'upload'): ?>
    <?php if (!$hasOwner): ?>
        <div class="os-panel p-4">
            <div class="os-empty">
                <div class="os-empty-title">Select <?= e(strtolower($ownerLabel)) ?> first</div>
                <div>Choose <?= $isCarrier ? 'a provider' : 'a customer rate plan' ?> above, then upload or download CSV for that target.</div>
            </div>
        </div>
    <?php else: ?>
        <form method="post" action="<?= e(url('/tariffs/import/upload')) ?>" enctype="multipart/form-data" class="os-panel p-3 p-md-4">
            <?= csrf_field() ?>
            <input type="hidden" name="kind" value="<?= e($kind) ?>">
            <input type="hidden" name="owner_id" value="<?= (int) $owner_id ?>">
            <p class="mb-3">Upload rates for <strong><?= e($ownerName) ?></strong>
                <span class="badge text-bg-<?= $isCarrier ? 'info' : 'primary' ?>"><?= e($ownerLabel) ?></span>
            </p>
            <div class="row g-3">
                <div class="col-md-8">
                    <label class="form-label fw-semibold">CSV or Excel (.xlsx)</label>
                    <input type="file" name="file" class="form-control" accept=".csv,.xlsx,text/csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" required>
                    <div class="form-text">Example: <span class="os-mono">1213,Los Angeles,0.005</span> · <span class="os-mono">1416,Toronto,0.006</span></div>
                </div>
                <div class="col-md-4 d-flex align-items-end">
                    <button class="btn btn-primary w-100" type="submit" data-once>Upload &amp; map columns</button>
                </div>
            </div>
        </form>
    <?php endif; ?>
<?php endif; ?>

<?php if (in_array($step, ['map', 'preview'], true) && $token): ?>
<form method="post" action="<?= e(url($step === 'preview' && !empty($preview['ok']) ? '/tariffs/import/commit' : '/tariffs/import/preview')) ?>" class="os-panel p-3 p-md-4 mb-3">
    <?= csrf_field() ?>
    <input type="hidden" name="kind" value="<?= e($kind) ?>">
    <input type="hidden" name="owner_id" value="<?= (int) $owner_id ?>">
    <input type="hidden" name="token" value="<?= e($token) ?>">
    <p class="small text-muted mb-3"><?= e((string) $row_count) ?> data row(s) · <?= e($ownerLabel) ?>
        <strong><?= e($ownerName !== '' ? $ownerName : ('#' . (int) $owner_id)) ?></strong>
        · map each Ownswitch field to a column from your file</p>
    <div class="row g-2">
        <?php foreach ($fields as $f): ?>
            <div class="col-md-6 col-lg-4">
                <label class="form-label small mb-0"><?= e($f) ?><?= in_array($f, $required, true) ? ' <span class="text-danger">*</span>' : '' ?></label>
                <select name="map_<?= e($f) ?>" class="form-select form-select-sm">
                    <option value="">— skip —</option>
                    <?php foreach ($headers as $h): ?>
                        <option value="<?= e($h) ?>"<?= (($map[$f] ?? '') === $h) ? ' selected' : '' ?>><?= e($h) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
        <?php endforeach; ?>
    </div>
    <?php if ($sample): ?>
        <p class="form-text mt-3 mb-1">Sample rows</p>
        <div class="table-responsive mb-3"><table class="table table-sm table-bordered mb-0"><thead><tr><?php foreach ($headers as $h): ?><th class="small"><?= e($h) ?></th><?php endforeach; ?></tr></thead>
            <tbody><?php foreach ($sample as $row): ?><tr><?php foreach ($headers as $i => $_): ?><td class="small os-mono"><?= e((string) ($row[$i] ?? '')) ?></td><?php endforeach; ?></tr><?php endforeach; ?></tbody></table></div>
    <?php endif; ?>
    <?php if ($step === 'preview' && is_array($preview)): ?>
        <?php if (!$preview['ok']): ?>
            <ul class="text-danger"><?php foreach ($preview['errors'] as $err): ?><li><?= e($err) ?></li><?php endforeach; ?></ul>
            <button class="btn btn-primary btn-sm" type="submit" formaction="<?= e(url('/tariffs/import/preview')) ?>">Re-validate</button>
        <?php else: ?>
            <p class="text-success">Ready to import <?= e((string) count($preview['rows'])) ?> row(s) into <?= e($ownerName !== '' ? $ownerName : $ownerLabel) ?>.</p>
            <?php foreach ($map as $f => $h): ?><input type="hidden" name="map_<?= e($f) ?>" value="<?= e($h) ?>"><?php endforeach; ?>
            <button class="btn btn-success btn-sm me-2" type="submit" data-once>Commit import</button>
            <button class="btn btn-outline-secondary btn-sm" type="submit" formaction="<?= e(url('/tariffs/import/preview')) ?>">Re-validate</button>
        <?php endif; ?>
        <?php if (!empty($preview['rows'])): ?>
            <div class="table-responsive mt-3"><table class="table table-sm table-striped"><thead><tr><?php foreach (['prefix','destination','rate','initial_increment','subsequent_increment','connect_fee','status'] as $h): ?><th><?= e($h) ?></th><?php endforeach; ?></tr></thead>
                <tbody><?php foreach (array_slice($preview['rows'], 0, 40) as $row): ?>
                    <tr><?php foreach (['prefix','destination','rate','initial_increment','subsequent_increment','connect_fee','status'] as $h): ?><td class="os-mono small"><?= e((string) ($row[$h] ?? '')) ?></td><?php endforeach; ?></tr>
                <?php endforeach; ?></tbody></table></div>
        <?php endif; ?>
    <?php else: ?>
        <button class="btn btn-primary btn-sm mt-3" type="submit">Validate</button>
        <a class="btn btn-outline-secondary btn-sm mt-3" href="<?= e(url('/tariffs/import?kind=' . rawurlencode($kind) . '&owner_id=' . (int) $owner_id)) ?>">Cancel</a>
    <?php endif; ?>
</form>
<?php endif; ?>
