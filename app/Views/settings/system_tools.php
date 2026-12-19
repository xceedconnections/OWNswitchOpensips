<?php
/** @var string $tab @var bool $helper @var array $diskStatus @var bool $diskJustCleaned @var string $diskFreed @var array $cron @var array $restartStatus @var bool $apiEnabled */
$tab = in_array(($tab ?? 'disk'), ['disk', 'restart', 'api', 'cron', 'firewall', 'wipe', 'admin-sip', 'attention', 'asr-cooldown'], true) ? $tab : 'disk';
$attentionCatalog = is_array($attentionCatalog ?? null) ? $attentionCatalog : [];
$attentionSaved = !empty($attentionSaved);
$asrCooldown = is_array($asrCooldown ?? null) ? $asrCooldown : [];
$asrCooldownSaved = !empty($asrCooldownSaved);
$firewall = is_array($firewall ?? null) ? $firewall : [];
$wipeStatus = is_array($wipeStatus ?? null) ? $wipeStatus : [];
$wipeJustDone = !empty($wipeJustDone);
$s = is_array($diskStatus ?? null) ? $diskStatus : [];
$diskJustCleaned = !empty($diskJustCleaned);
$diskFreed = (string) ($diskFreed ?? '');
$diskHelper = !empty($s['helper']);
$jobs = is_array($cron['jobs'] ?? null) ? $cron['jobs'] : [];
$binlog = is_array($cron['binlog'] ?? null) ? $cron['binlog'] : [];
$rs = is_array($restartStatus ?? null) ? $restartStatus : [];
$restartHelper = !empty($rs['helper']);
$opensipsActive = !empty($rs['opensips_active']);
$opensipsState = (string) ($rs['opensips_state'] ?? 'unknown');
$uptime = (string) ($rs['host_uptime'] ?? '');
$backupJob = null;
$reportJob = null;
$retentionJob = null;
foreach ($jobs as $j) {
    if (($j['id'] ?? '') === 'backup') {
        $backupJob = $j;
    }
    if (($j['id'] ?? '') === 'report_rollup') {
        $reportJob = $j;
    }
    if (($j['id'] ?? '') === 'db_retention') {
        $retentionJob = $j;
    }
}
$dbRetention = is_array($dbRetention ?? null) ? $dbRetention : [];
if ($dbRetention === [] && is_array($retentionJob)) {
    $dbRetention = [
        'enabled' => (($retentionJob['enabled'] ?? '') === '1'),
        'acc_days' => (int) ($retentionJob['acc_days'] ?? 3),
        'legs_days' => (int) ($retentionJob['legs_days'] ?? 3),
        'time_hm' => (string) ($retentionJob['time_hm'] ?? '03:30'),
        'timezone' => (string) ($retentionJob['timezone'] ?? ''),
        'last_result' => (string) ($retentionJob['last_result'] ?? ''),
    ];
}
$retEnabled = !empty($dbRetention['enabled']);
$retAccDays = max(1, min(30, (int) ($dbRetention['acc_days'] ?? 3)));
$retLegsDays = max(1, min(30, (int) ($dbRetention['legs_days'] ?? 3)));
$retHm = (string) ($dbRetention['time_hm'] ?? '03:30');
if ($retHm === '') {
    $retHm = '03:30';
}
$retTz = (string) ($dbRetention['timezone'] ?? '');
$viewerTimezone = \Ownswitch\Support\Timezone::normalize((string) ($viewerTimezone ?? user_timezone()));
$backupHm = (string) ($backupJob['time_hm'] ?? '12:00');
$backupTz = (string) ($backupJob['timezone'] ?? '');
if ($backupHm === '') {
    $backupHm = '12:00';
}
// Default backup schedule timezone to this admin's profile (System → Karachi, or London/US…).
if ($backupTz === '' || !isset(\Ownswitch\Support\Timezone::OPTIONS[$backupTz])) {
    $backupTz = $viewerTimezone;
}
$reportIntervals = is_array($reportIntervals ?? null) ? $reportIntervals : \Ownswitch\Services\System\SystemToolsService::REPORT_INTERVALS;
$reportIntervalMin = (int) ($reportIntervalMin ?? ($reportJob['interval_min'] ?? 5));
if (!isset($reportIntervals[$reportIntervalMin])) {
    $reportIntervalMin = 5;
}
?>
<div class="os-page-head">
    <div>
        <h1 class="os-page-title">System Tools</h1>
        <p class="os-page-sub">Disk cleanup, restarts, API gate, cron, firewall, Admin SIP, attention alerts, ASR cool-down, and scheduled jobs</p>
    </div>
    <a class="btn btn-outline-secondary btn-sm" href="<?= e(url('/settings')) ?>"><i class="bi bi-gear me-1"></i>Settings</a>
</div>

<?php if (!$helper && !$diskHelper && !$restartHelper): ?>
    <div class="alert alert-warning">
        System helpers are not installed yet. As root run:
        <pre class="mb-0 mt-2 small">sudo bash /opt/ownswitch-src/deploy/install-system-tools-helper.sh
sudo bash /opt/ownswitch-src/deploy/install-disk-clean-helper.sh</pre>
        Or open <a href="<?= e(url('/settings/version')) ?>">Update</a> after pulling latest main.
    </div>
<?php endif; ?>

<ul class="nav nav-tabs mb-3" role="tablist">
    <?php
    $tabs = [
        'disk' => ['Disk Clean', 'bi-trash'],
        'restart' => ['Restart', 'bi-arrow-repeat'],
        'api' => ['API', 'bi-plugin'],
        'cron' => ['Cron', 'bi-clock-history'],
        'firewall' => ['Firewall', 'bi-bricks'],
        'wipe' => ['Wipe Reports', 'bi-eraser'],
        'admin-sip' => ['Admin SIP', 'bi-headset'],
        'attention' => ['Attention', 'bi-exclamation-triangle'],
        'asr-cooldown' => ['ASR Cool-down', 'bi-thermometer-half'],
    ];
    $allowedTabs = is_array($allowedTabs ?? null) ? $allowedTabs : array_keys($tabs);
    foreach ($tabs as $id => [$label, $icon]):
        if (!in_array($id, $allowedTabs, true)) {
            continue;
        }
        $active = $tab === $id;
        ?>
        <li class="nav-item" role="presentation">
            <a class="nav-link<?= $active ? ' active' : '' ?>" href="<?= e(url('/settings/system-tools?tab=' . $id)) ?>">
                <i class="bi <?= e($icon) ?> me-1"></i><?= e($label) ?>
            </a>
        </li>
    <?php endforeach; ?>
</ul>

<?php if ($tab === 'disk'): ?>
    <?php if ($diskJustCleaned): ?>
        <div class="alert alert-success">
            Safe clean finished<?= $diskFreed !== '' ? ' — freed <strong>' . e($diskFreed) . '</strong>' : '' ?>.
        </div>
    <?php endif; ?>

    <?php if (($s['detail'] ?? '') !== '' && empty($s['ok']) && empty($diskJustCleaned)): ?>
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
        <form method="post" action="<?= e(url('/settings/system-tools/disk-clean')) ?>" data-confirm="Run safe Disk Clean now? This frees journal/syslog/apt/old releases only — not CDRs or billing tables.">
            <?= csrf_field() ?>
            <button type="submit" class="btn btn-primary" data-once<?= !$diskHelper ? ' disabled' : '' ?>>
                <i class="bi bi-trash3 me-1"></i>Clean safe space now
            </button>
            <a class="btn btn-outline-secondary" href="<?= e(url('/settings/system-tools?tab=disk')) ?>"><i class="bi bi-arrow-clockwise me-1"></i>Refresh</a>
            <a class="btn btn-outline-secondary" href="<?= e(url('/settings/backup')) ?>">Manage backups</a>
        </form>
        <?php if (!$diskHelper): ?>
            <div class="alert alert-warning mt-3 mb-0">
                The Disk Clean helper is not installed yet. As root run:
                <pre class="mb-0 mt-2 small">sudo bash /opt/ownswitch-src/deploy/install-disk-clean-helper.sh</pre>
            </div>
        <?php endif; ?>
        <p class="small text-muted mt-3 mb-0">
            Safe reclaim only — does not delete CDRs, ACC, billing data, or current release.
            Binlog retention is shown under the Cron tab.
        </p>
    </div>

<?php elseif ($tab === 'restart'): ?>
    <div class="row g-3">
        <div class="col-lg-6">
            <div class="os-panel p-3 h-100">
                <h2 class="h6 mb-1">OpenSIPS</h2>
                <p class="small text-muted mb-3">Restarts the SIP proxy only. Active calls and registrations may drop for a few seconds.</p>
                <p class="mb-3">
                    <?php if ($opensipsActive): ?>
                        <span class="badge text-bg-success">Active</span>
                    <?php else: ?>
                        <span class="badge text-bg-secondary"><?= e($opensipsState !== '' ? $opensipsState : 'unknown') ?></span>
                    <?php endif; ?>
                    <span class="small text-muted ms-1">service state: <?= e($opensipsState !== '' ? $opensipsState : 'unknown') ?></span>
                </p>
                <form method="post" action="<?= e(url('/settings/restart/opensips')) ?>" data-confirm="Restart OpenSIPS now? Active calls and SIP registrations may drop briefly.">
                    <?= csrf_field() ?>
                    <button type="submit" class="btn btn-primary" data-once<?= !$restartHelper ? ' disabled' : '' ?>>
                        <i class="bi bi-arrow-repeat me-1"></i>Restart OpenSIPS
                    </button>
                </form>
            </div>
        </div>
        <div class="col-lg-6">
            <div class="os-panel p-3 h-100">
                <h2 class="h6 mb-1">Server</h2>
                <p class="small text-muted mb-3">Reboots the whole host (OS, portal, OpenSIPS, and all services). Use only when needed.</p>
                <?php if ($uptime !== ''): ?>
                    <p class="mb-3 small text-muted">Host <?= e($uptime) ?></p>
                <?php else: ?>
                    <p class="mb-3 small text-muted">Host uptime is unavailable until the restart helper is installed.</p>
                <?php endif; ?>
                <form method="post" action="<?= e(url('/settings/restart/server')) ?>" data-confirm="Reboot this entire server now? The portal will go offline until the host finishes restarting.">
                    <?= csrf_field() ?>
                    <button type="submit" class="btn btn-outline-danger" data-once<?= !$restartHelper ? ' disabled' : '' ?>>
                        <i class="bi bi-power me-1"></i>Restart server
                    </button>
                </form>
            </div>
        </div>
    </div>

<?php elseif ($tab === 'api'): ?>
    <div class="os-panel p-3 mb-3">
        <h2 class="h6">Desktop Softphone API</h2>
        <?php if (!empty($apiEnabled)): ?>
            <p class="mb-2"><span class="badge text-bg-success">Enabled</span> Softphones can sign in to this server.</p>
        <?php else: ?>
            <p class="mb-2"><span class="badge text-bg-secondary">Disabled</span> Softphones cannot connect. Login and Bearer tokens are rejected.</p>
        <?php endif; ?>
        <p class="small text-muted mb-3">
            Sign-in accepts the <strong>portal</strong> username/email + password, or a <strong>SIP user</strong> username + SIP password.
            Domain in the app must be this host (e.g. <code>opensips.vcdialler.com</code>).
        </p>
        <div class="d-flex flex-wrap gap-2">
            <?php if (!empty($apiEnabled)): ?>
                <form method="post" action="<?= e(url('/settings/api/disable')) ?>" data-confirm="Disable the Desktop Softphone API? All softphone sessions will be signed out.">
                    <?= csrf_field() ?>
                    <button type="submit" class="btn btn-outline-danger" data-once>Disable API</button>
                </form>
            <?php else: ?>
                <form method="post" action="<?= e(url('/settings/api/enable')) ?>">
                    <?= csrf_field() ?>
                    <button type="submit" class="btn btn-primary" data-once>Enable API</button>
                </form>
            <?php endif; ?>
            <a class="btn btn-outline-secondary" href="<?= e(url('/docs/desktop-api')) ?>">API documentation</a>
        </div>
    </div>
    <div class="os-panel p-3">
        <h2 class="h6">Endpoints</h2>
        <ul class="mb-0 small">
            <li><code>POST /api/desktop/login</code> — obtain Bearer token</li>
            <li><code>GET /api/desktop/me</code> — profile, menus, SIP accounts</li>
            <li><code>GET /api/desktop/cdrs</code> · <code>/reports/summary</code> · <code>/billing</code></li>
            <li><code>POST /api/desktop/dialer/credentials</code> · <code>GET /api/desktop/dialer/engine</code></li>
        </ul>
    </div>

<?php elseif ($tab === 'cron'): ?>
    <div class="os-panel p-0 mb-3">
            <div class="p-3 border-bottom d-flex flex-wrap justify-content-between align-items-center gap-2">
            <h2 class="h6 mb-0">Scheduled jobs</h2>
            <span class="small text-muted">Times shown in <?= e(tz_label($viewerTimezone)) ?></span>
        </div>
        <div class="table-responsive">
            <table class="table table-sm mb-0 os-table align-middle">
                <thead>
                <tr>
                    <th>Job</th>
                    <th>Schedule</th>
                    <th>Status</th>
                    <th>Next / last</th>
                    <th class="text-end">Run</th>
                </tr>
                </thead>
                <tbody>
                <?php if ($jobs === []): ?>
                    <tr><td colspan="5" class="text-muted p-3">No job data yet. Install the System Tools helper.</td></tr>
                <?php else: ?>
                    <?php foreach ($jobs as $j): ?>
                        <tr>
                            <td class="fw-semibold"><?= e((string) ($j['name'] ?? '')) ?></td>
                            <td class="os-mono small"><?= e((string) ($j['schedule'] ?? '')) ?></td>
                            <td>
                                <?php
                                $st = (string) ($j['active'] ?? '');
                                $cls = $st === 'active' ? 'success' : ($st === 'file' ? 'secondary' : 'warning');
                                ?>
                                <span class="badge text-bg-<?= e($cls) ?>"><?= e($st !== '' ? $st : '—') ?></span>
                            </td>
                            <td class="small text-muted">
                                <?php if (($j['next'] ?? '') !== ''): ?>Next: <?= e((string) $j['next']) ?><br><?php endif; ?>
                                <?php if (($j['last'] ?? '') !== ''): ?>Last: <?= e((string) $j['last']) ?><?php endif; ?>
                                <?php if (($j['next'] ?? '') === '' && ($j['last'] ?? '') === ''): ?>—<?php endif; ?>
                            </td>
                            <td class="text-end">
                                <?php if (!empty($j['runnable'])): ?>
                                    <?php
                                    $runJob = (string) ($j['id'] ?? '');
                                    if ($runJob === 'report_rollup') {
                                        $runJob = 'report';
                                    }
                                    $runConfirm = match ($runJob) {
                                        'backup' => 'Create a full backup now?',
                                        'db_retention' => 'Purge old ACC/missed and unlinked attempt legs now?',
                                        'dial_cache' => 'Clear the dial cache and build it again now?',
                                        default => 'Pull CDRs into report summaries now?',
                                    };
                                    ?>
                                    <form method="post" action="<?= e(url('/settings/system-tools/cron/run')) ?>" class="d-inline">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="job" value="<?= e($runJob) ?>">
                                        <button type="submit" class="btn btn-sm btn-outline-primary" title="Run now"
                                                data-once
                                                data-confirm="<?= e($runConfirm) ?>">
                                            <i class="bi bi-play-fill"></i>
                                        </button>
                                    </form>
                                <?php else: ?>
                                    <span class="text-muted">—</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <div class="row g-3 mb-3">
        <div class="col-lg-6">
            <div class="os-panel p-3 h-100">
                <div class="d-flex justify-content-between align-items-start gap-2 mb-2">
                    <h2 class="h6 mb-0">Report rollup (CDR → Reports)</h2>
                    <form method="post" action="<?= e(url('/settings/system-tools/cron/run')) ?>" class="d-inline">
                        <?= csrf_field() ?>
                        <input type="hidden" name="job" value="report">
                        <button type="submit" class="btn btn-sm btn-outline-primary" title="Run now" data-once
                                data-confirm="Pull CDRs into report summaries now?">
                            <i class="bi bi-play-fill me-1"></i>Run now
                        </button>
                    </form>
                </div>
                <p class="small text-muted mb-3">
                    Applies new CDRs into Summary / Hourly / PDD / SIP tables on this interval.
                    Hangup does not update reports — only this cron (or Run now) does.
                </p>
                <?php if ($reportJob): ?>
                    <p class="small mb-3">
                        <?php if (($reportJob['last'] ?? '') !== ''): ?>
                            <span class="text-muted">Last run:</span> <span class="os-mono"><?= e((string) $reportJob['last']) ?></span>
                            <br>
                        <?php endif; ?>
                        <?php if (($reportJob['next'] ?? '') !== ''): ?>
                            <span class="text-muted">Next run:</span> <span class="os-mono"><?= e((string) $reportJob['next']) ?></span>
                        <?php endif; ?>
                    </p>
                <?php endif; ?>
                <form method="post" action="<?= e(url('/settings/system-tools/cron')) ?>">
                    <?= csrf_field() ?>
                    <input type="hidden" name="job" value="report">
                    <div class="row g-2 align-items-end">
                        <div class="col-sm-8">
                            <label class="form-label small mb-1" for="report_interval_min">Interval</label>
                            <select class="form-select" id="report_interval_min" name="report_interval_min">
                                <?php foreach ($reportIntervals as $mins => $label): ?>
                                    <option value="<?= (int) $mins ?>"<?= $reportIntervalMin === (int) $mins ? ' selected' : '' ?>><?= e($label) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-sm-4">
                            <button type="submit" class="btn btn-primary w-100" data-once>Save</button>
                        </div>
                    </div>
                </form>
            </div>
        </div>
        <div class="col-lg-6">
            <div class="os-panel p-3 h-100">
                <div class="d-flex justify-content-between align-items-start gap-2 mb-2">
                    <h2 class="h6 mb-0">Backup schedule</h2>
                    <form method="post" action="<?= e(url('/settings/system-tools/cron/run')) ?>" class="d-inline">
                        <?= csrf_field() ?>
                        <input type="hidden" name="job" value="backup">
                        <button type="submit" class="btn btn-sm btn-outline-primary" title="Run now" data-once
                                data-confirm="Create a full backup now? Large databases can take a few minutes.">
                            <i class="bi bi-play-fill me-1"></i>Run now
                        </button>
                    </form>
                </div>
                <p class="small text-muted mb-3">
                    Daily at the time below in the timezone you choose (defaults to your profile:
                    <strong><?= e(tz_label($viewerTimezone)) ?></strong>).
                    Saved on <span class="os-mono">ownswitch-backup.timer</span>.
                </p>
                <form method="post" action="<?= e(url('/settings/system-tools/cron')) ?>">
                    <?= csrf_field() ?>
                    <input type="hidden" name="job" value="backup">
                    <div class="row g-2 align-items-end">
                        <div class="col-sm-4">
                            <label class="form-label small mb-1" for="backup_time">Time (24h)</label>
                            <input class="form-control" type="time" id="backup_time" name="backup_time" value="<?= e($backupHm) ?>" required<?= !$helper ? ' disabled' : '' ?>>
                        </div>
                        <div class="col-sm-5">
                            <label class="form-label small mb-1" for="backup_timezone">Timezone</label>
                            <select class="form-select" id="backup_timezone" name="backup_timezone"<?= !$helper ? ' disabled' : '' ?>>
                                <?php foreach (\Ownswitch\Support\Timezone::GROUPS as $group => $opts): ?>
                                    <optgroup label="<?= e((string) $group) ?>">
                                        <?php foreach ($opts as $k => $label): ?>
                                            <option value="<?= e((string) $k) ?>"<?= $backupTz === $k ? ' selected' : '' ?>><?= e((string) $label) ?></option>
                                        <?php endforeach; ?>
                                    </optgroup>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-sm-3">
                            <button type="submit" class="btn btn-primary w-100" data-once<?= !$helper ? ' disabled' : '' ?>>Save</button>
                        </div>
                    </div>
                </form>
                <?php if (!$helper): ?>
                    <div class="alert alert-warning mt-3 mb-0 small">
                        Install System Tools helper to change backup timer:
                        <span class="os-mono">sudo bash /opt/ownswitch-src/deploy/install-system-tools-helper.sh</span>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <div class="os-panel p-3 mb-3">
        <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-2">
            <div>
                <h2 class="h6 mb-1">DB retention (ACC / unlinked legs)</h2>
                <p class="small text-muted mb-0">
                    Daily purge of old OpenSIPS <span class="os-mono">acc</span> / <span class="os-mono">missed_calls</span>
                    and unlinked <span class="os-mono">cdr_attempt_legs</span> (<span class="os-mono">cdr_id IS NULL</span>).
                    Keeps MySQL CPU lower as tables grow.
                </p>
            </div>
            <form method="post" action="<?= e(url('/settings/system-tools/cron/run')) ?>" class="d-inline">
                <?= csrf_field() ?>
                <input type="hidden" name="job" value="db_retention">
                <button type="submit" class="btn btn-sm btn-outline-primary" title="Run now" data-once
                        data-confirm="Purge old ACC/missed and unlinked attempt legs now?">
                    <i class="bi bi-play-fill me-1"></i>Run now
                </button>
            </form>
        </div>
        <?php if ($retentionJob): ?>
            <p class="small mb-3">
                <?php if (($retentionJob['last'] ?? '') !== ''): ?>
                    <span class="text-muted">Last run:</span> <span class="os-mono"><?= e((string) $retentionJob['last']) ?></span>
                    <br>
                <?php endif; ?>
                <?php if (($retentionJob['next'] ?? '') !== ''): ?>
                    <span class="text-muted">Next run:</span> <span class="os-mono"><?= e((string) $retentionJob['next']) ?></span>
                <?php endif; ?>
                <?php if (($dbRetention['last_result'] ?? '') !== ''): ?>
                    <br><span class="text-muted">Last result:</span> <span class="small"><?= e((string) $dbRetention['last_result']) ?></span>
                <?php endif; ?>
            </p>
        <?php endif; ?>
        <?php
        if ($retTz === '' || !isset(\Ownswitch\Support\Timezone::OPTIONS[$retTz])) {
            $retTz = $viewerTimezone;
        }
        ?>
        <form method="post" action="<?= e(url('/settings/system-tools/cron')) ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="job" value="db_retention">
            <div class="row g-2 align-items-end">
                <div class="col-sm-2">
                    <div class="form-check mt-4">
                        <input class="form-check-input" type="checkbox" value="1" id="db_retention_enabled"
                               name="db_retention_enabled"<?= $retEnabled ? ' checked' : '' ?>>
                        <label class="form-check-label small" for="db_retention_enabled">Enabled</label>
                    </div>
                </div>
                <div class="col-sm-2">
                    <label class="form-label small mb-1" for="db_retention_acc_days">ACC keep (days)</label>
                    <input class="form-control" type="number" min="1" max="30" id="db_retention_acc_days"
                           name="db_retention_acc_days" value="<?= (int) $retAccDays ?>" required>
                </div>
                <div class="col-sm-2">
                    <label class="form-label small mb-1" for="db_retention_legs_days">Unlinked legs (days)</label>
                    <input class="form-control" type="number" min="1" max="30" id="db_retention_legs_days"
                           name="db_retention_legs_days" value="<?= (int) $retLegsDays ?>" required>
                </div>
                <div class="col-sm-2">
                    <label class="form-label small mb-1" for="db_retention_time">Time (24h)</label>
                    <input class="form-control" type="time" id="db_retention_time" name="db_retention_time"
                           value="<?= e($retHm) ?>" required>
                </div>
                <div class="col-sm-2">
                    <label class="form-label small mb-1" for="db_retention_timezone">Timezone</label>
                    <select class="form-select" id="db_retention_timezone" name="db_retention_timezone">
                        <?php foreach (\Ownswitch\Support\Timezone::GROUPS as $group => $opts): ?>
                            <optgroup label="<?= e((string) $group) ?>">
                                <?php foreach ($opts as $k => $label): ?>
                                    <option value="<?= e((string) $k) ?>"<?= $retTz === $k ? ' selected' : '' ?>><?= e((string) $label) ?></option>
                                <?php endforeach; ?>
                            </optgroup>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-sm-2">
                    <button type="submit" class="btn btn-primary w-100" data-once>Save</button>
                </div>
            </div>
        </form>
    </div>

    <?php
    $dialCache = is_array($dialCache ?? null) ? $dialCache : [];
    $dcEnabled = !empty($dialCache['enabled']);
    $dcHm = (string) ($dialCache['time_hm'] ?? '04:15');
    if ($dcHm === '') {
        $dcHm = '04:15';
    }
    $dcTz = (string) ($dialCache['timezone'] ?? '');
    if ($dcTz === '' || !isset(\Ownswitch\Support\Timezone::OPTIONS[$dcTz])) {
        $dcTz = $viewerTimezone;
    }
    $dcStatus = is_array($dialCache['status'] ?? null) ? $dialCache['status'] : [];
    $dcCounts = is_array($dcStatus['counts'] ?? null) ? $dcStatus['counts'] : [];
    ?>
    <div class="os-panel p-3 mb-3">
        <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-2">
            <div>
                <h2 class="h6 mb-1">Dial cache</h2>
                <p class="small text-muted mb-0">
                    Calls read plans, prefixes, tariffs, SIP users, trunks, CAP, DNC, and CLI from this cache.
                    Saving those settings rebuilds it. Moving a trunk in a trunk group does not.
                    Daily run clears the old cache and builds it again.
                </p>
            </div>
            <form method="post" action="<?= e(url('/settings/system-tools/cron/run')) ?>" class="d-inline">
                <?= csrf_field() ?>
                <input type="hidden" name="job" value="dial_cache">
                <button type="submit" class="btn btn-sm btn-outline-primary" title="Clear and rebuild" data-once
                        data-confirm="Clear the dial cache and build it again now?">
                    <i class="bi bi-play-fill me-1"></i>Clear and rebuild
                </button>
            </form>
        </div>
        <p class="small mb-3">
            <?php if (!empty($dcStatus['ready'])): ?>
                <span class="badge text-bg-success">Ready</span>
            <?php else: ?>
                <span class="badge text-bg-warning">Not built</span>
            <?php endif; ?>
            Generation <?= (int) ($dcStatus['generation'] ?? 0) ?>
            <?php if (($dcStatus['built_at'] ?? '') !== ''): ?>
                · built <?= e(\Ownswitch\Support\Timezone::formatAny((string) $dcStatus['built_at'], $viewerTimezone)) ?>
            <?php endif; ?>
            <?php if (($dcStatus['reason'] ?? '') !== ''): ?>
                · <?= e((string) $dcStatus['reason']) ?>
            <?php endif; ?>
            <?php if ($dcCounts !== []): ?>
                <br><span class="text-muted">
                    Plans <?= (int) ($dcCounts['plans'] ?? 0) ?>,
                    prefixes <?= (int) ($dcCounts['plan_prefixes'] ?? 0) ?>,
                    tariffs <?= (int) ($dcCounts['tariffs'] ?? 0) ?>,
                    provider rates <?= (int) ($dcCounts['carrier_tariffs'] ?? 0) ?>,
                    SIP users <?= (int) ($dcCounts['sip_accounts'] ?? 0) ?>,
                    trunks <?= (int) ($dcCounts['trunks'] ?? 0) ?>
                </span>
            <?php endif; ?>
        </p>
        <form method="post" action="<?= e(url('/settings/system-tools/cron')) ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="job" value="dial_cache">
            <div class="row g-2 align-items-end">
                <div class="col-sm-2">
                    <div class="form-check mt-4">
                        <input class="form-check-input" type="checkbox" value="1" id="dial_cache_enabled"
                               name="dial_cache_enabled"<?= $dcEnabled ? ' checked' : '' ?>>
                        <label class="form-check-label small" for="dial_cache_enabled">Daily rebuild</label>
                    </div>
                </div>
                <div class="col-sm-3">
                    <label class="form-label small mb-1" for="dial_cache_time">Time (24h)</label>
                    <input class="form-control" type="time" id="dial_cache_time" name="dial_cache_time"
                           value="<?= e($dcHm) ?>" required>
                </div>
                <div class="col-sm-4">
                    <label class="form-label small mb-1" for="dial_cache_timezone">Timezone</label>
                    <select class="form-select" id="dial_cache_timezone" name="dial_cache_timezone">
                        <?php foreach (\Ownswitch\Support\Timezone::GROUPS as $group => $opts): ?>
                            <optgroup label="<?= e((string) $group) ?>">
                                <?php foreach ($opts as $k => $label): ?>
                                    <option value="<?= e((string) $k) ?>"<?= $dcTz === $k ? ' selected' : '' ?>><?= e((string) $label) ?></option>
                                <?php endforeach; ?>
                            </optgroup>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-sm-3">
                    <button type="submit" class="btn btn-primary w-100" data-once>Save</button>
                </div>
            </div>
        </form>
    </div>

    <div class="os-panel p-3">
        <h2 class="h6 mb-2">MySQL binary log (binlog)</h2>
        <p class="small text-muted mb-3">
            Kept for ~1 day after each daily backup (not packed inside backup archives).
            File count rises with write volume: each file rotates at max size (≈256&nbsp;MB), so a busy day can show many files while still inside the 1‑day window. Older than 1 day are purged automatically (and on Disk Clean).
        </p>
        <table class="table table-sm mb-0 os-table" style="max-width:32rem">
            <tr>
                <td class="text-muted">Expire after</td>
                <td class="fw-semibold">
                    <?php if (($binlog['expire_days'] ?? '') !== ''): ?>
                        <?= e((string) $binlog['expire_days']) ?> days
                        <span class="small text-muted">(<?= e((string) $binlog['expire_seconds']) ?>s)</span>
                    <?php else: ?>
                        —
                    <?php endif; ?>
                </td>
            </tr>
            <tr>
                <td class="text-muted">Max binlog size</td>
                <td class="os-mono"><?= e(($binlog['max_size'] ?? '') !== '' ? (string) $binlog['max_size'] : '—') ?></td>
            </tr>
            <tr>
                <td class="text-muted">Files on disk</td>
                <td class="os-mono"><?= e((string) ($binlog['file_count'] ?? '0')) ?></td>
            </tr>
            <?php if (($binlog['total_bytes'] ?? '') !== '' && (string) $binlog['total_bytes'] !== '0'): ?>
                <tr>
                    <td class="text-muted">Total size</td>
                    <td class="os-mono"><?= e(\Ownswitch\Services\System\SystemToolsService::formatBytes((int) $binlog['total_bytes'])) ?></td>
                </tr>
            <?php endif; ?>
            <?php if (($binlog['oldest'] ?? '') !== '' || ($binlog['newest'] ?? '') !== ''): ?>
                <tr>
                    <td class="text-muted">Oldest → newest</td>
                    <td class="os-mono small"><?= e((string) ($binlog['oldest'] ?: '—')) ?> → <?= e((string) ($binlog['newest'] ?: '—')) ?></td>
                </tr>
            <?php endif; ?>
            <?php if (($binlog['pruned'] ?? '') !== '' && (int) $binlog['pruned'] > 0): ?>
                <tr>
                    <td class="text-muted">Just pruned</td>
                    <td class="fw-semibold text-success"><?= e((string) $binlog['pruned']) ?> old file(s)</td>
                </tr>
            <?php endif; ?>
        </table>
    </div>

<?php elseif ($tab === 'firewall'): ?>
    <?php
    $status = $firewall['status'] ?? [];
    $available = !empty($firewall['available']);
    $helperPath = (string) ($firewall['helperPath'] ?? '/usr/local/sbin/ownswitch-fail2ban');
    $q = (string) ($firewall['q'] ?? '');
    $query = is_array($firewall['query'] ?? null) ? $firewall['query'] : ['tab' => 'firewall'];
    $result = is_array($firewall['result'] ?? null) ? $firewall['result'] : ['total' => 0, 'page' => 1, 'pages' => 1, 'perPage' => 10];
    $allowList = is_array($firewall['allowList'] ?? null) ? $firewall['allowList'] : [];
    $asrCooldownBlocks = is_array($firewall['asrCooldownBlocks'] ?? null) ? $firewall['asrCooldownBlocks'] : [];
    $embedded = true;
    $firewallBase = '/settings/system-tools?tab=firewall';
    include __DIR__ . '/firewall.php';
    ?>

<?php elseif ($tab === 'wipe'): ?>
    <?php if ($wipeJustDone): ?>
        <div class="alert alert-success">Report summaries were wiped. Call History (CDRs) and recordings are unchanged.</div>
    <?php endif; ?>
    <div class="row g-3 mb-3">
        <div class="col-md-4">
            <div class="os-panel p-3 h-100">
                <div class="small text-muted">Summary days</div>
                <div class="fs-5 fw-semibold"><?= e(number_format((int) ($wipeStatus['summary_days'] ?? 0))) ?></div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="os-panel p-3 h-100">
                <div class="small text-muted">CDRs applied to reports</div>
                <div class="fs-5 fw-semibold"><?= e(number_format((int) ($wipeStatus['applied'] ?? 0))) ?></div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="os-panel p-3 h-100">
                <div class="small text-muted">Locked report days</div>
                <div class="fs-5 fw-semibold"><?= e(number_format((int) ($wipeStatus['locked_days'] ?? 0))) ?></div>
            </div>
        </div>
    </div>
    <div class="os-panel p-3">
        <h2 class="h6 mb-2">Wipe all reports</h2>
        <p class="small text-muted mb-3">
            Clears Summary / PDD / SIP report totals (and legacy stats) so the switch looks like no calls were ever reported.
            <strong>Does not delete CDRs, Call History, recordings, billing ledger, or audit logs.</strong>
            New calls fill reports again on the next Cron rollup (not after every hangup).
        </p>
        <?php if (($wipeStatus['last_rollup'] ?? '') !== ''): ?>
            <p class="small text-muted mb-2">Last report sync: <span class="os-mono"><?= e(fmt_local((string) $wipeStatus['last_rollup'])) ?></span></p>
        <?php endif; ?>
        <?php if (($wipeStatus['last_wipe'] ?? '') !== ''): ?>
            <p class="small text-muted mb-3">Last wipe: <span class="os-mono"><?= e(fmt_local((string) $wipeStatus['last_wipe'])) ?></span></p>
        <?php endif; ?>
        <form method="post" action="<?= e(url('/settings/system-tools/wipe-reports')) ?>"
              data-confirm="Wipe ALL report summaries? CDRs will stay. Type WIPE to confirm on the form.">
            <?= csrf_field() ?>
            <div class="row g-2 align-items-end" style="max-width:28rem">
                <div class="col-sm-7">
                    <label class="form-label small mb-1" for="confirm_wipe">Type <strong>WIPE</strong> to confirm</label>
                    <input class="form-control" type="text" id="confirm_wipe" name="confirm" autocomplete="off" required placeholder="WIPE">
                </div>
                <div class="col-sm-5">
                    <button type="submit" class="btn btn-outline-danger w-100" data-once>
                        <i class="bi bi-eraser me-1"></i>Wipe reports
                    </button>
                </div>
            </div>
        </form>
    </div>
<?php elseif ($tab === 'admin-sip'): ?>
    <?php
    $adminSip = is_array($adminSip ?? null) ? $adminSip : [];
    $adminSipPlain = (string) ($adminSipPlain ?? '');
    $adminSipUserShown = (string) ($adminSipUserShown ?? '');
    $adminSipPhoneType = (string) ($adminSipPhoneType ?? 'webphone');
    $adminSipHost = (string) ($adminSipHost ?? '');
    include __DIR__ . '/admin_sip.php';
    ?>
<?php elseif ($tab === 'attention'): ?>
    <?php if ($attentionSaved): ?>
        <div class="alert alert-success py-2">Attention alerts saved. Dashboard slider uses these toggles.</div>
    <?php endif; ?>
    <div class="os-panel p-3 p-md-4">
        <h2 class="h5 mb-1">Dashboard attention alerts</h2>
        <p class="text-muted small mb-3">
            Enable or disable which alerts appear in the red attention slider on the admin dashboard.
            Disabled alerts stay off until you turn them back on.
        </p>
        <form method="post" action="<?= e(url('/settings/system-tools/attention')) ?>">
            <?= csrf_field() ?>
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-3 os-table">
                    <thead>
                    <tr>
                        <th style="width:4rem">On</th>
                        <th>Alert</th>
                        <th>When it fires</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($attentionCatalog as $kind => $meta): ?>
                        <tr>
                            <td>
                                <div class="form-check form-switch m-0">
                                    <input class="form-check-input" type="checkbox" role="switch"
                                           id="attn_<?= e((string) $kind) ?>"
                                           name="attention[<?= e((string) $kind) ?>]" value="1"
                                        <?= !empty($meta['enabled']) ? ' checked' : '' ?>>
                                </div>
                            </td>
                            <td>
                                <label class="fw-semibold mb-0" for="attn_<?= e((string) $kind) ?>"><?= e((string) ($meta['label'] ?? $kind)) ?></label>
                                <div class="small text-muted os-mono"><?= e((string) $kind) ?></div>
                            </td>
                            <td class="small text-muted"><?= e((string) ($meta['help'] ?? '')) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if ($attentionCatalog === []): ?>
                        <tr><td colspan="3" class="text-muted">No attention types registered.</td></tr>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
            <button type="submit" class="btn btn-primary btn-sm" data-once>
                <i class="bi bi-check2 me-1"></i>Save attention alerts
            </button>
        </form>
    </div>
<?php elseif ($tab === 'asr-cooldown'): ?>
    <?php if ($asrCooldownSaved): ?>
        <div class="alert alert-success py-2">ASR Cool-down settings saved.</div>
    <?php endif; ?>
    <?php
        $acEn = !empty($asrCooldown['enabled']);
        $acWin = (int) ($asrCooldown['window_min'] ?? 5);
        $acAsr = (int) ($asrCooldown['max_asr_pct'] ?? 20);
        $acBlock = (int) ($asrCooldown['block_min'] ?? 5);
        $acSingle = !isset($asrCooldown['single_trunk_only']) || !empty($asrCooldown['single_trunk_only']);
        $asrBlocked = is_array($asrBlocked ?? null) ? $asrBlocked : [];
        $asrBlocksUrl = (string) ($asrBlocksUrl ?? url('/settings/system-tools/asr-cooldown/blocks'));
        $viewerTz = (string) ($viewerTimezone ?? 'UTC');
        try {
            $tzObj = new DateTimeZone($viewerTz !== '' ? $viewerTz : 'UTC');
        } catch (Throwable) {
            $tzObj = new DateTimeZone('UTC');
            $viewerTz = 'UTC';
        }
    ?>
    <div class="os-panel p-3 p-md-4">
        <h2 class="h5 mb-1">ASR Cool-down</h2>
        <p class="text-muted small mb-3">
            Per SIP user: after you turn this on (and again after each unblock), Ownswitch waits a full lookback window of
            fresh dialing, then calculates that user’s ASR from CDRs in that window only. If ASR is at or below the max,
            all known SIP source IPs for that user are DENY’d on the firewall (SIP 5060) so INVITEs never reach OpenSIPS
            (saves CPU; no ACC / no CDR). Pre-enable / pre-unblock CDRs cannot trip a block. Other SIP users keep dialing.
            Optional: only when the trunk group has exactly one trunk (no failover).
        </p>
        <form method="post" action="<?= e(url('/settings/system-tools/asr-cooldown')) ?>" class="row g-3">
            <?= csrf_field() ?>
            <div class="col-12">
                <div class="form-check form-switch">
                    <input class="form-check-input" type="checkbox" role="switch" id="asr_en"
                           name="asr_cooldown[enabled]" value="1"<?= $acEn ? ' checked' : '' ?>>
                    <label class="form-check-label fw-semibold" for="asr_en">Enable ASR Cool-down</label>
                </div>
            </div>
            <div class="col-md-4">
                <label class="form-label" for="asr_win">Lookback window (minutes)</label>
                <input type="number" min="1" max="60" class="form-control form-control-sm" id="asr_win"
                       name="asr_cooldown[window_min]" value="<?= e((string) $acWin) ?>">
                <div class="form-text">e.g. last 5 minutes of that user’s calls.</div>
            </div>
            <div class="col-md-4">
                <label class="form-label" for="asr_pct">Max ASR % (cool-down at or below)</label>
                <input type="number" min="0" max="100" class="form-control form-control-sm" id="asr_pct"
                       name="asr_cooldown[max_asr_pct]" value="<?= e((string) $acAsr) ?>">
                <div class="form-text">e.g. 20 = cool down when ASR ≤ 20%.</div>
            </div>
            <div class="col-md-4">
                <label class="form-label" for="asr_block">Cool-down duration (minutes)</label>
                <input type="number" min="1" max="120" class="form-control form-control-sm" id="asr_block"
                       name="asr_cooldown[block_min]" value="<?= e((string) $acBlock) ?>">
                <div class="form-text">How long to refuse INVITEs; after unblock, wait another lookback window before re-checking ASR.</div>
            </div>
            <div class="col-md-8 d-flex align-items-end">
                <div class="form-check form-switch mb-2">
                    <input class="form-check-input" type="checkbox" role="switch" id="asr_single"
                           name="asr_cooldown[single_trunk_only]" value="1"<?= $acSingle ? ' checked' : '' ?>>
                    <label class="form-check-label" for="asr_single">
                        Only when trunk group has exactly 1 trunk (no failover)
                    </label>
                </div>
            </div>
            <div class="col-12">
                <button type="submit" class="btn btn-primary btn-sm" data-once>
                    <i class="bi bi-check2 me-1"></i>Save ASR Cool-down
                </button>
            </div>
        </form>
    </div>

    <?php $asrUnblockUrl = (string) ($asrUnblockUrl ?? url('/settings/system-tools/asr-cooldown/unblock')); ?>
    <div class="os-panel p-3 p-md-4 mt-3" id="asr-blocked-panel"
         data-os-asr-panel
         data-blocks-url="<?= e($asrBlocksUrl) ?>"
         data-unblock-url="<?= e($asrUnblockUrl) ?>"
         data-return-tab="asr-cooldown"
         data-remain-class="asr-remain"
         data-empty-cols="8"
         data-tz="<?= e($viewerTz) ?>">
        <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-2">
            <div>
                <h2 class="h5 mb-0">Blocked SIP users</h2>
                <p class="text-muted small mb-0">Live 1-second timers. Use Unblock to clear cool-down + firewall DENY immediately.</p>
            </div>
            <span class="badge text-bg-secondary" data-os-asr-count><?= count($asrBlocked) ?> blocked</span>
        </div>
        <div class="table-responsive" data-os-asr-wrap>
            <table class="table table-sm align-middle mb-0" id="asr-blocked-table">
                <thead>
                <tr>
                    <th>SIP user</th>
                    <th>Blocked IP</th>
                    <th>Firewall</th>
                    <th>ASR when tripped</th>
                    <th>Attempts</th>
                    <th>Time left</th>
                    <th>Allows again at</th>
                    <th></th>
                </tr>
                </thead>
                <tbody data-os-asr-body id="asr-blocked-body">
                <?php if ($asrBlocked === []): ?>
                    <tr class="asr-empty"><td colspan="8" class="text-muted small">No SIP users are in cool-down right now.</td></tr>
                <?php else: ?>
                    <?php foreach ($asrBlocked as $b): ?>
                        <?php
                            $u = (string) ($b['username'] ?? '');
                            $rem = (int) ($b['remaining_sec'] ?? 0);
                            $until = (int) ($b['until_unix'] ?? 0);
                            $bip = (string) ($b['blocked_ip'] ?? '');
                            $fw = !empty($b['fw_applied']);
                            $untilLocal = '';
                            if ($until > 0) {
                                $untilLocal = (new DateTimeImmutable('@' . $until))->setTimezone($tzObj)->format('Y-m-d H:i:s T');
                            }
                        ?>
                        <tr data-user="<?= e($u) ?>" data-until="<?= e((string) $until) ?>"
                            data-remain-sec="<?= e((string) $rem) ?>">
                            <td><code><?= e($u) ?></code></td>
                            <td><?= $bip !== '' ? '<code>' . e($bip) . '</code>' : '<span class="text-muted">—</span>' ?></td>
                            <td><?= $fw ? '<span class="badge text-bg-danger">DENY</span>' : '<span class="badge text-bg-secondary">dial-only</span>' ?></td>
                            <td><?= e((string) ((int) ($b['asr_pct'] ?? 0))) ?>%</td>
                            <td><?= e((string) ((int) ($b['attempts'] ?? 0))) ?></td>
                            <td class="asr-remain fw-semibold font-monospace" data-os-asr-remain><?= e(sprintf('%02d:%02d', intdiv($rem, 60), $rem % 60)) ?></td>
                            <td class="asr-until small text-muted"><?= e($untilLocal) ?></td>
                            <td class="text-end">
                                <button type="button" class="btn btn-outline-danger btn-sm py-0 px-2" data-asr-unblock="<?= e($u) ?>">Unblock</button>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
        <input type="hidden" data-os-asr-csrf value="<?= e(csrf_token()) ?>">
    </div>
<?php endif; ?>
