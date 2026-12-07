<?php
/** @var list<array> $calls @var ?string $error @var int $count @var array $stats @var array $users @var array $trunks @var string $filterUser @var string $filterTrunk @var bool $canHangup @var bool $canMonitor @var string $monitorExt @var int $refresh */
$canMonitor = !empty($canMonitor);
$monitorExt = (string) ($monitorExt ?? '');
$canHangup = !empty($canHangup);
$filterTrunk = (string) ($filterTrunk ?? '');
$trunks = is_array($trunks ?? null) ? $trunks : [];
$cu = function_exists('current_user') ? current_user() : null;
$isAdmin = is_array($cu) && in_array((string) ($cu['role'] ?? ''), ['super_admin', 'admin'], true);
$refreshOpts = $isAdmin ? [4, 10, 15, 30] : [10, 15, 30];
$refresh = in_array((int) ($refresh ?? 10), $refreshOpts, true) ? (int) $refresh : 10;
$hasFilter = $filterUser !== '' || $filterTrunk !== '';
$filterQs = http_build_query(array_filter([
    'user' => $filterUser !== '' ? $filterUser : null,
    'trunk' => $filterTrunk !== '' ? $filterTrunk : null,
    'refresh' => (string) $refresh,
]));
?>
<div class="os-page-head">
    <div>
        <h1 class="os-page-title">Calls Online <span class="os-count"><?= e((string) $count) ?></span></h1>
        <p class="os-page-sub">Live dialogs · talk time starts when the call is answered · auto-refresh <?= e((string) $refresh) ?>s<?= $hasFilter ? ' · filtered' : '' ?></p>
    </div>
    <div class="d-flex gap-2 align-items-center flex-wrap">
        <?php if ($isAdmin): ?>
            <a class="btn btn-outline-primary btn-sm" href="<?= e(url('/dial-lab')) ?>" title="Dummy CC/CPS test without trunk"><i class="bi bi-flask me-1"></i>Dial Lab</a>
        <?php endif; ?>
        <form method="get" action="<?= e(url('/calls-online')) ?>" class="d-flex gap-2 align-items-center">
            <?php if ($filterUser !== ''): ?><input type="hidden" name="user" value="<?= e($filterUser) ?>"><?php endif; ?>
            <?php if ($filterTrunk !== ''): ?><input type="hidden" name="trunk" value="<?= e($filterTrunk) ?>"><?php endif; ?>
            <label class="small text-muted mb-0" for="refresh">Refresh</label>
            <select class="form-select form-select-sm" id="refresh" name="refresh" style="width:7rem" onchange="this.form.submit()" title="<?= $isAdmin ? 'Admin can use 4 sec; default 10 sec' : 'Default 10 sec' ?>">
                <?php foreach ($refreshOpts as $sec): ?>
                    <option value="<?= e((string) $sec) ?>"<?= $refresh === $sec ? ' selected' : '' ?>><?= e((string) $sec) ?> sec</option>
                <?php endforeach; ?>
            </select>
            <a class="btn btn-outline-secondary btn-sm" href="<?= e(url('/calls-online' . ($filterQs !== '' ? '?' . $filterQs : ''))) ?>"><i class="bi bi-arrow-clockwise me-1"></i>Refresh</a>
        </form>
    </div>
</div>

<?php if ($canMonitor): ?>
<form method="post" action="<?= e(url('/calls-online/monitor-ext')) ?>" class="os-toolbar mb-3">
    <?= csrf_field() ?>
    <div class="row g-2 align-items-end">
        <div class="col-md-4">
            <label class="form-label small mb-0" for="monitor_ext">Monitor extension (Spy / Whisper / Barge)</label>
            <input type="text" class="form-control form-control-sm os-mono" id="monitor_ext" name="monitor_ext" value="<?= e($monitorExt) ?>" placeholder="e.g. 1001 or user/1001" maxlength="64">
        </div>
        <div class="col-auto"><button class="btn btn-outline-primary btn-sm" type="submit">Save</button></div>
        <div class="col-auto small text-muted">Admin only · Spy listens · Whisper coaches caller · Barge talks to both (call must use media relay/record)</div>
    </div>
</form>
<?php endif; ?>

<?php if ($error): ?>
    <div class="alert alert-warning"><?= e($error) ?></div>
<?php endif; ?>

<div class="os-dash-grid os-dash-kpis mb-3">
    <div class="os-kpi"><div class="lbl">Total</div><div class="val"><?= e((string) ($stats['total'] ?? 0)) ?></div><div class="sub">active dialogs</div></div>
    <div class="os-kpi"><div class="lbl">Trying</div><div class="val"><?= e((string) ($stats['trying'] ?? 0)) ?></div><div class="sub">100 Trying</div></div>
    <div class="os-kpi"><div class="lbl">Ringing</div><div class="val"><?= e((string) ($stats['ringing'] ?? 0)) ?></div><div class="sub">180 / 183 Progress</div></div>
    <div class="os-kpi"><div class="lbl">Connected</div><div class="val"><?= e((string) ($stats['connected'] ?? 0)) ?></div><div class="sub">answered / confirmed</div></div>
    <div class="os-kpi"><div class="lbl">Live CPS</div><div class="val"><?= e((string) ($stats['cps'] ?? 0)) ?></div><div class="sub">calls this second</div></div>
</div>

<?php if ($users !== [] || $trunks !== []): ?>
<form method="get" action="<?= e(url('/calls-online')) ?>" class="os-toolbar mb-3">
    <input type="hidden" name="refresh" value="<?= e((string) $refresh) ?>">
    <div class="row g-2 align-items-end">
        <?php if ($users !== []): ?>
        <div class="col-md-4 col-lg-3">
            <label class="form-label small mb-0" for="user">Filter by user / SIP</label>
            <select class="form-select form-select-sm" id="user" name="user">
                <option value="">All users</option>
                <?php foreach ($users as $id => $label): ?>
                    <option value="<?= e((string) $id) ?>"<?= (string) $filterUser === (string) $id ? ' selected' : '' ?>><?= e($label) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <?php endif; ?>
        <?php if ($trunks !== []): ?>
        <div class="col-md-4 col-lg-3">
            <label class="form-label small mb-0" for="trunk">Filter by trunk</label>
            <select class="form-select form-select-sm" id="trunk" name="trunk">
                <option value="">All trunks</option>
                <?php foreach ($trunks as $id => $label): ?>
                    <option value="<?= e((string) $id) ?>"<?= (string) $filterTrunk === (string) $id ? ' selected' : '' ?>><?= e($label) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <?php endif; ?>
        <div class="col-auto"><button class="btn btn-primary btn-sm" type="submit">Show calls</button></div>
        <?php if ($hasFilter): ?>
            <div class="col-auto"><a class="btn btn-outline-secondary btn-sm" href="<?= e(url('/calls-online?refresh=' . $refresh)) ?>">Clear filters</a></div>
        <?php endif; ?>
    </div>
</form>
<?php endif; ?>

<div class="os-rt-legend mb-2 small text-muted">
    <span class="os-rt-swatch os-rt-blue-light"></span> Waiting / trying
    <span class="os-rt-swatch os-rt-blue"></span> Waiting &gt;1m
    <span class="os-rt-swatch os-rt-blue-dark"></span> Waiting &gt;5m
    <span class="os-rt-swatch os-rt-pink-soft"></span> On call &gt;10s
    <span class="os-rt-swatch os-rt-pink"></span> On call &gt;1m
    <span class="os-rt-swatch os-rt-green"></span> On call &gt;10m
    <span class="os-rt-swatch os-rt-black"></span> Dead / ending
</div>

<div class="os-table-wrap">
<?php if ($calls === []): ?>
    <div class="os-empty"><div class="os-empty-title">No active calls</div><div><?= $hasFilter ? 'No live calls for this user / trunk filter.' : 'Trying, ringing (180/183) and connected dialogs appear here.' ?></div></div>
<?php else: ?>
    <?php if ($canHangup): ?>
    <form method="post" action="<?= e(url('/calls-online/hangup-bulk')) ?>" id="os-calls-bulk" data-os-hangup data-submitter-confirm>
        <?= csrf_field() ?>
        <input type="hidden" name="user" value="<?= e($filterUser) ?>">
        <input type="hidden" name="trunk" value="<?= e($filterTrunk) ?>">
        <input type="hidden" name="refresh" value="<?= e((string) $refresh) ?>">
        <input type="hidden" name="scope" id="os-hangup-scope" value="selected">
        <div class="d-flex flex-wrap gap-2 align-items-center px-2 py-2 border-bottom bg-light">
            <button type="submit" class="btn btn-outline-danger btn-sm" data-confirm="Hang up the selected calls? OpenSIPS will send BYE on both legs." onclick="document.getElementById('os-hangup-scope').value='selected'">
                <i class="bi bi-telephone-x me-1"></i>Hang up selected
            </button>
            <?php if ($hasFilter): ?>
            <button type="submit" class="btn btn-outline-danger btn-sm" data-confirm="Hang up ALL <?= e((string) $count) ?> live calls for this filter? This cannot be undone." onclick="document.getElementById('os-hangup-scope').value='filtered'">
                <i class="bi bi-funnel me-1"></i>Hang up filtered (<?= e((string) $count) ?>)
            </button>
            <?php else: ?>
            <button type="submit" class="btn btn-outline-danger btn-sm" data-confirm="Hang up ALL <?= e((string) $count) ?> listed live calls? This cannot be undone." onclick="document.getElementById('os-hangup-scope').value='filtered'">
                <i class="bi bi-list-check me-1"></i>Hang up listed (<?= e((string) $count) ?>)
            </button>
            <?php endif; ?>
            <?php if ($isAdmin): ?>
            <button type="submit" class="btn btn-danger btn-sm" data-confirm="Hang up EVERY live call on this switch (all users)? This cannot be undone." onclick="document.getElementById('os-hangup-scope').value='all'">
                <i class="bi bi-exclamation-triangle me-1"></i>Hang up all calls
            </button>
            <?php endif; ?>
            <span class="small text-muted">Select rows below, or hang up the current filter / entire switch.</span>
        </div>
    <?php endif; ?>
    <div class="table-responsive"><table class="table table-sm mb-0 os-table os-rt-table">
        <thead><tr>
            <?php if ($canHangup): ?><th scope="col" style="width:2.25rem"><input type="checkbox" class="form-check-input" id="os-calls-all" aria-label="Select all" form="os-calls-bulk"></th><?php endif; ?>
            <th>SIP</th><th>From</th><th>To</th><th>Status</th><th class="os-num">MM:SS</th><th>Trunk</th><?php if ($canMonitor || $canHangup): ?><th></th><?php endif; ?>
        </tr></thead>
        <tbody>
        <?php foreach ($calls as $c):
            $sip = (string) ($c['sip_user'] ?? '');
            $fromDisp = (string) (($c['from_user'] !== '' ? $c['from_user'] : $c['from']) ?? '');
            $toDisp = (string) (($c['to_user'] !== '' ? $c['to_user'] : $c['to']) ?? '');
            $isLab = !empty($c['is_lab']);
            $callId = (string) ($c['callid'] ?? '');
            $dialogId = (string) ($c['dialog'] ?? '');
            $trunkDisp = trim((string) ($c['trunk_name'] ?? ''));
            ?>
            <tr class="<?= e((string) ($c['color'] ?? '')) ?>"<?= $isLab ? ' data-lab-started="' . e((string) (time() - (int) ($c['duration'] ?? 0))) . '"' : '' ?>>
                <?php if ($canHangup): ?>
                <td>
                    <input type="checkbox" class="form-check-input os-call-pick" name="callids[]" value="<?= e($callId) ?>" form="os-calls-bulk" aria-label="Select call"<?= $dialogId !== '' ? ' data-dialog="' . e($dialogId) . '"' : '' ?>>
                </td>
                <?php endif; ?>
                <td class="os-mono"><?php if ($isLab): ?><span class="badge text-bg-secondary me-1">LAB</span><?php endif; ?><?= e($sip !== '' ? $sip : '—') ?></td>
                <td class="os-mono"><?= e($fromDisp !== '' ? $fromDisp : '—') ?></td>
                <td class="os-mono"><?= e($toDisp !== '' ? $toDisp : '—') ?></td>
                <td><strong><?= e((string) ($c['state'] ?? '')) ?></strong></td>
                <td class="os-num os-mono"<?= $isLab ? ' data-lab-dur' : '' ?>><?= e(fmt_duration((int) ($c['duration'] ?? 0))) ?></td>
                <td><?= e($trunkDisp !== '' ? $trunkDisp : '—') ?></td>
                <?php if ($canMonitor || $canHangup): ?>
                <td class="text-end text-nowrap">
                    <?php if ($canMonitor):
                        $uuid = (string) ($c['dialog'] ?? $c['uuid'] ?? '');
                        foreach (['spy' => 'Spy', 'whisper' => 'Whisper', 'barge' => 'Barge'] as $m => $lbl): ?>
                    <form method="post" action="<?= e(url('/calls-online/monitor')) ?>" class="d-inline" data-os-hangup data-confirm="<?= e($lbl) ?> this call? Your extension <?= e($monitorExt !== '' ? $monitorExt : '(set above)') ?> will ring.">
                        <?= csrf_field() ?>
                        <input type="hidden" name="mode" value="<?= e($m) ?>">
                        <input type="hidden" name="uuid" value="<?= e($uuid) ?>">
                        <input type="hidden" name="callid" value="<?= e($callId) ?>">
                        <input type="hidden" name="monitor_ext" value="<?= e($monitorExt) ?>">
                        <button type="submit" class="btn btn-outline-secondary btn-sm" title="<?= e($lbl) ?>" data-once><?= e($lbl) ?></button>
                    </form>
                    <?php endforeach; endif; ?>
                    <?php if ($canHangup): ?>
                    <form method="post" action="<?= e(url('/calls-online/hangup')) ?>" class="d-inline" data-os-hangup data-confirm="Hang up this call? OpenSIPS will send BYE to both sides.">
                        <?= csrf_field() ?>
                        <input type="hidden" name="callid" value="<?= e($callId) ?>">
                        <input type="hidden" name="from_tag" value="<?= e((string) ($c['from_tag'] ?? '')) ?>">
                        <input type="hidden" name="dialog_id" value="<?= e($dialogId) ?>">
                        <button type="submit" class="btn btn-outline-danger btn-sm" title="Hang up" data-once><i class="bi bi-telephone-x"></i></button>
                    </form>
                    <?php endif; ?>
                </td>
                <?php endif; ?>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php if ($canHangup): ?></form><?php endif; ?>
<?php endif; ?>
</div>
<?php
$refreshUrl = url('/calls-online?' . http_build_query(array_filter([
    'user' => $filterUser !== '' ? $filterUser : null,
    'trunk' => $filterTrunk !== '' ? $filterTrunk : null,
    'refresh' => (string) $refresh,
])));
?>
<script>
(function () {
  var url = <?= json_encode($refreshUrl, JSON_THROW_ON_ERROR) ?>;
  var timer = window.setTimeout(function () { window.location.href = url; }, <?= (int) $refresh * 1000 ?>);
  document.querySelectorAll('form[data-os-hangup]').forEach(function (f) {
    f.addEventListener('submit', function () { window.clearTimeout(timer); });
  });
  var all = document.getElementById('os-calls-all');
  if (all) {
    all.addEventListener('change', function () {
      document.querySelectorAll('.os-call-pick').forEach(function (cb) { cb.checked = all.checked; });
    });
  }
  function fmt(sec) {
    sec = Math.max(0, Math.floor(sec));
    var m = Math.floor(sec / 60), s = sec % 60;
    return (m < 10 ? '0' : '') + m + ':' + (s < 10 ? '0' : '') + s;
  }
  function tickLab() {
    var now = Math.floor(Date.now() / 1000);
    document.querySelectorAll('[data-lab-started]').forEach(function (tr) {
      var started = parseInt(tr.getAttribute('data-lab-started') || '0', 10);
      var cell = tr.querySelector('[data-lab-dur]');
      if (cell && started > 0) { cell.textContent = fmt(now - started); }
    });
  }
  tickLab();
  window.setInterval(tickLab, 1000);
})();
</script>
