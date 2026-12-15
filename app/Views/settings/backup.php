<?php
/** @var array $status @var list<array> $backups */
$helper = !empty($status['helper']);
$fmtBytes = static function (int $n): string {
    if ($n < 1024) {
        return $n . ' B';
    }
    if ($n < 1048576) {
        return number_format($n / 1024, 1) . ' KB';
    }
    if ($n < 1073741824) {
        return number_format($n / 1048576, 1) . ' MB';
    }
    return number_format($n / 1073741824, 2) . ' GB';
};
?>
<div class="os-page-head">
    <div>
        <h1 class="os-page-title">Backup / Restore</h1>
        <p class="os-page-sub">Full switch snapshot (DB + admin settings) — daily at 12:00&nbsp;PM Pakistan time, or Backup now</p>
    </div>
    <a class="btn btn-outline-secondary btn-sm" href="<?= e(url('/settings')) ?>"><i class="bi bi-gear me-1"></i>Settings</a>
</div>

<?php if (!$helper): ?>
    <div class="alert alert-warning">
        The backup helper is not installed on this server yet. As root run:
        <pre class="mb-0 mt-2 small">sudo bash /opt/ownswitch-src/deploy/install-backup-helper.sh</pre>
        Or open <a href="<?= e(url('/settings/version')) ?>">Update</a> and click Update now after the latest main is pulled, then reload this page.
        You can still delete existing archives below if the backup directory is writable.
    </div>
<?php else: ?>
    <div class="alert alert-light border small mb-3">
        Automatic schedule: every day at <strong>12:00&nbsp;PM Asia/Karachi</strong> via <span class="os-mono">ownswitch-backup.timer</span>
        (change under <a href="<?= e(url('/settings/system-tools?tab=cron')) ?>">System Tools → Cron</a>).
        Stored under <span class="os-mono"><?= e((string) ($status['backup_dir'] ?? '/var/lib/ownswitch/backups')) ?></span>
        · <?= e((string) ($status['count'] ?? count($backups))) ?> kept on disk (older than 14 days pruned).
        Each backup includes portal MySQL, OpenSIPS MySQL (when configured), <span class="os-mono">/etc/ownswitch</span>,
        OpenSIPS config, nginx vhost, backup cron schedule, and related admin settings — so a new server can restore the switch as configured.
        After each daily backup, MySQL binary logs older than 1 day are purged automatically to reclaim disk.
    </div>
<?php endif; ?>

<div class="row g-3 mb-3">
    <div class="col-lg-6">
        <div class="os-panel p-3 h-100">
            <h2 class="h6 mb-1">Create backup</h2>
            <p class="small text-muted mb-3">Takes a dated snapshot now (in addition to the daily noon Pakistan-time run). Older automatic files stay listed until pruned or deleted.</p>
            <form method="post" action="<?= e(url('/settings/backup/create')) ?>" data-confirm="Create a full SQL backup now? Large CDR tables can take a few minutes.">
                <?= csrf_field() ?>
                <button type="submit" class="btn btn-primary" data-once<?= !$helper ? ' disabled' : '' ?>>
                    <i class="bi bi-hdd me-1"></i>Backup now
                </button>
            </form>
        </div>
    </div>
    <div class="col-lg-6">
        <div class="os-panel p-3 h-100">
            <h2 class="h6 mb-1">Upload backup</h2>
            <p class="small text-muted mb-3">On a new install, upload a previously downloaded <span class="os-mono">.tar.gz</span>, then restore it from the list below.</p>
            <form method="post" action="<?= e(url('/settings/backup/upload')) ?>" enctype="multipart/form-data">
                <?= csrf_field() ?>
                <div class="input-group input-group-sm">
                    <input type="file" class="form-control" name="backup" accept=".gz,.tar.gz,application/gzip" required<?= !$helper ? ' disabled' : '' ?>>
                    <button type="submit" class="btn btn-outline-secondary" data-once<?= !$helper ? ' disabled' : '' ?>>Upload</button>
                </div>
            </form>
        </div>
    </div>
</div>

<div class="os-panel p-0">
    <div class="p-3 border-bottom d-flex flex-wrap gap-2 align-items-center justify-content-between">
        <h2 class="h6 mb-0">Available backups</h2>
        <?php if ($backups !== []): ?>
            <span class="small text-muted"><?= e((string) count($backups)) ?> archive(s) on disk</span>
        <?php endif; ?>
    </div>
    <?php if ($backups === []): ?>
        <div class="p-4 text-muted small">No backups yet. Click <strong>Backup now</strong> to create the first archive.</div>
    <?php else: ?>
        <div class="d-flex flex-wrap gap-2 align-items-center px-3 py-2 border-bottom">
            <button type="button" class="btn btn-outline-secondary btn-sm" id="backup-select-all-btn">Select all</button>
            <form method="post" action="<?= e(url('/settings/backup/delete')) ?>" id="backup-bulk-form" class="d-inline">
                <?= csrf_field() ?>
                <div id="backup-bulk-files"></div>
                <button type="submit" class="btn btn-outline-danger btn-sm" id="backup-delete-selected" data-bulk="1" data-once disabled
                    data-confirm="Permanently delete the selected backup file(s) from the server?">Delete selected</button>
            </form>
            <span class="small text-muted">Removes archive files from disk (cannot be undone)</span>
        </div>
        <div class="table-responsive">
            <table class="table table-sm mb-0 os-table align-middle">
                <thead>
                <tr>
                    <th style="width:2rem"><input type="checkbox" id="backup-check-all" aria-label="Select all"></th>
                    <th>Date / time</th>
                    <th>File</th>
                    <th class="os-num">Size</th>
                    <th></th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($backups as $b): ?>
                    <tr>
                        <td>
                            <input type="checkbox" class="backup-row-check" value="<?= e((string) $b['file']) ?>">
                        </td>
                        <td class="os-mono"><?= e((string) ($b['label'] ?? '')) ?></td>
                        <td class="os-mono small"><?= e((string) ($b['file'] ?? '')) ?></td>
                        <td class="os-num"><?= e($fmtBytes((int) ($b['bytes'] ?? 0))) ?></td>
                        <td class="text-end text-nowrap">
                            <a class="btn btn-outline-secondary btn-sm" href="<?= e(url('/settings/backup/download?file=' . rawurlencode((string) $b['file']))) ?>">
                                <i class="bi bi-download"></i> Download
                            </a>
                            <form method="post" action="<?= e(url('/settings/backup/delete')) ?>" class="d-inline" data-confirm="Permanently delete this backup file from the server?">
                                <?= csrf_field() ?>
                                <input type="hidden" name="file" value="<?= e((string) $b['file']) ?>">
                                <button type="submit" class="btn btn-outline-danger btn-sm" data-once>Delete</button>
                            </form>
                            <form method="post" action="<?= e(url('/settings/backup/restore')) ?>" class="d-inline" data-confirm="Restore will OVERWRITE portal + OpenSIPS MySQL from this archive. Type RESTORE in the next prompt field. Continue?">
                                <?= csrf_field() ?>
                                <input type="hidden" name="file" value="<?= e((string) $b['file']) ?>">
                                <input type="text" name="confirm" class="form-control form-control-sm d-inline-block" style="width:6.5rem" placeholder="RESTORE" autocomplete="off" aria-label="Type RESTORE"<?= !$helper ? ' disabled' : '' ?>>
                                <button type="submit" class="btn btn-warning btn-sm" data-once<?= !$helper ? ' disabled' : '' ?>>Restore</button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>

<div class="small text-muted mt-3">
    Restore on a new host: install Ownswitch → install backup helper → upload this archive → Restore.
    After restore, verify <span class="os-mono">/etc/ownswitch/ownswitch.env</span> hostnames/IPs for the new machine, then reload php-fpm, nginx, and OpenSIPS.
    Backup schedule is under <a href="<?= e(url('/settings/system-tools?tab=cron')) ?>">Settings → System Tools → Cron</a>.
</div>
