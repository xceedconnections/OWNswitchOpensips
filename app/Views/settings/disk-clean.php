<?php
/** @var array $status @var bool $justCleaned @var string $freed */
$s = $status;
$justCleaned = !empty($justCleaned);
$freed = (string) ($freed ?? '');
$can = !empty($s['helper']);
?>
<div class="os-page-head">
    <div>
        <h1 class="os-page-title">Disk Clean</h1>
        <p class="os-page-sub">Safe reclaim of journal logs, syslog, apt cache, and old portal releases (~4.5–5.5&nbsp;GB typical). Does not delete CDRs, ACC, binlogs, or billing data.</p>
    </div>
    <a class="btn btn-outline-secondary btn-sm" href="<?= e(url('/settings')) ?>"><i class="bi bi-gear me-1"></i>Settings</a>
</div>

<?php if ($justCleaned): ?>
    <div class="alert alert-success">
        Safe clean finished<?= $freed !== '' ? ' — freed <strong>' . e($freed) . '</strong>' : '' ?>.
    </div>
<?php endif; ?>

<?php if (($s['detail'] ?? '') !== '' && empty($s['ok']) && empty($justCleaned)): ?>
    <div class="alert alert-warning"><?= e((string) $s['detail']) ?></div>
<?php endif; ?>

<div class="row g-3 mb-3">
    <div class="col-md-4">
        <div class="os-panel p-3 h-100">
            <h2 class="h6 text-muted">Root disk</h2>
            <div class="fs-5 mb-1"><?= e((string) ($s['root_use_percent'] ?? '—')) ?>% used</div>
            <div class="small text-muted">
                <?= e((string) ($s['root_used_h'] ?? '—')) ?> used ·
                <?= e((string) ($s['root_avail_h'] ?? '—')) ?> free ·
                <?= e((string) ($s['root_size_h'] ?? '—')) ?> total
            </div>
        </div>
    </div>
    <div class="col-md-4">
        <div class="os-panel p-3 h-100">
            <h2 class="h6 text-muted">Estimated safe reclaim</h2>
            <div class="fs-5 mb-1"><?= e((string) ($s['estimate_h'] ?? '—')) ?></div>
            <div class="small text-muted">Journal + syslog + apt + old UI releases</div>
        </div>
    </div>
    <div class="col-md-4">
        <div class="os-panel p-3 h-100">
            <h2 class="h6 text-muted">Current release</h2>
            <div class="os-mono small text-break"><?= e((string) (($s['current_release'] ?? '') !== '' ? $s['current_release'] : '—')) ?></div>
            <div class="small text-muted mt-2"><?= e((string) ($s['releases_count'] ?? '0')) ?> UI release folders</div>
        </div>
    </div>
</div>

<div class="os-panel p-3 mb-3">
    <h2 class="h6">What will be cleaned</h2>
    <div class="table-responsive">
        <table class="table table-sm align-middle mb-0">
            <thead>
                <tr>
                    <th>Target</th>
                    <th>Size now</th>
                    <th>Action</th>
                </tr>
            </thead>
            <tbody>
                <tr>
                    <td>journald (<code>/var/log/journal</code>)</td>
                    <td><?= e((string) ($s['journal_h'] ?? '—')) ?></td>
                    <td class="small text-muted">Vacuum to 500&nbsp;MB and cap growth</td>
                </tr>
                <tr>
                    <td>syslog (<code>/var/log/syslog*</code>)</td>
                    <td><?= e((string) ($s['syslog_h'] ?? '—')) ?></td>
                    <td class="small text-muted">Truncate active + remove rotated copies</td>
                </tr>
                <tr>
                    <td>apt cache (<code>/var/cache/apt</code>)</td>
                    <td><?= e((string) ($s['apt_h'] ?? '—')) ?></td>
                    <td class="small text-muted"><code>apt-get clean</code></td>
                </tr>
                <tr>
                    <td>Old portal releases (<code>/opt/ownswitch/releases</code>)</td>
                    <td><?= e((string) ($s['releases_h'] ?? '—')) ?></td>
                    <td class="small text-muted">Keep current + 3 newest UI builds</td>
                </tr>
            </tbody>
        </table>
    </div>
</div>

<div class="os-panel p-3">
    <form method="post" action="<?= e(url('/settings/disk-clean/clean')) ?>" data-confirm="Run safe Disk Clean now? This frees journal/syslog/apt/old releases only — not CDRs or billing tables.">
        <?= csrf_field() ?>
        <button type="submit" class="btn btn-primary" data-once<?= !$can ? ' disabled' : '' ?>>
            <i class="bi bi-trash3 me-1"></i>Clean safe space now
        </button>
        <a class="btn btn-outline-secondary" href="<?= e(url('/settings/disk-clean')) ?>"><i class="bi bi-arrow-clockwise me-1"></i>Refresh</a>
    </form>

    <?php if (!$can): ?>
        <div class="alert alert-warning mt-3 mb-0">
            The Disk Clean helper is not installed yet. As root run:
            <pre class="mb-0 mt-2 small">sudo bash /opt/ownswitch-src/deploy/install-disk-clean-helper.sh</pre>
            Or open <a href="<?= e(url('/settings/version')) ?>">Update</a> and click Update / Redeploy once (after this change is on the server), then reload this page.
        </div>
    <?php endif; ?>

    <p class="small text-muted mt-3 mb-0">
        MySQL binlogs are kept ~1 day (daily Settings → Backup dumps replace long PITR). Purge older binlogs after a successful noon backup if disk is still tight.
        Also not included: <code>cdr_ingest_queue</code>.
    </p>
</div>
