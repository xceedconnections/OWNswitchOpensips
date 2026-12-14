<?php
/** @var list<array> $calls @var ?string $error @var int $count @var array $stats @var array $users @var array $trunks @var string $filterUser @var string $filterTrunk @var bool $canHangup @var bool $canMonitor @var string $monitorExt @var list<array> $adminSipAccounts @var int $refresh */
$canMonitor = !empty($canMonitor);
$monitorExt = (string) ($monitorExt ?? '');
$adminSipAccounts = is_array($adminSipAccounts ?? null) ? $adminSipAccounts : [];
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
        <?php if ($canMonitor):
            $spyPhoneHref = url('/calls-online/spy-phone' . ($monitorExt !== '' ? ('?ext=' . rawurlencode($monitorExt)) : ''));
            $spyIconTitle = $monitorExt !== '' ? ('Spy · ' . $monitorExt) : 'Spy · select Admin SIP';
            ?>
            <button type="button"
                    class="btn btn-outline-primary btn-sm"
                    id="os-spy-open-modal"
                    data-bs-toggle="modal"
                    data-bs-target="#os-spy-modal"
                    title="<?= e($spyIconTitle) ?>"
                    aria-label="Spy Admin SIP">
                <i class="bi bi-headphones" aria-hidden="true"></i>
                <?php if ($monitorExt !== ''): ?>
                    <span class="os-mono small ms-1 d-none d-md-inline"><?= e($monitorExt) ?></span>
                <?php endif; ?>
            </button>
        <?php endif; ?>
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
<div class="modal fade" id="os-spy-modal" tabindex="-1" aria-labelledby="os-spy-modal-title" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header py-2">
                <h5 class="modal-title" id="os-spy-modal-title"><i class="bi bi-headphones me-2" aria-hidden="true"></i>Spy</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form method="post" action="<?= e(url('/calls-online/monitor-ext')) ?>" id="os-spy-ext-form">
                <?= csrf_field() ?>
                <div class="modal-body">
                    <label class="form-label small mb-1" for="monitor_ext">Admin SIP</label>
                    <?php if ($adminSipAccounts !== []): ?>
                        <select class="form-select form-select-sm os-mono" id="monitor_ext" name="monitor_ext">
                            <option value="">— select Admin SIP —</option>
                            <?php foreach ($adminSipAccounts as $a):
                                $uname = (string) ($a['username'] ?? '');
                                $ptype = \Ownswitch\Services\Sip\AdminSipService::normalizePhoneType((string) ($a['admin_phone_type'] ?? 'webphone'));
                                $ptypeLabel = $ptype === 'udp' ? 'UDP softphone' : 'Webphone';
                                ?>
                                <option value="<?= e($uname) ?>"
                                        data-phone-type="<?= e($ptype) ?>"
                                    <?= $monitorExt === $uname ? ' selected' : '' ?>>
                                    <?= e($uname) ?> (<?= e($ptypeLabel) ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    <?php else: ?>
                        <input type="text" class="form-control form-control-sm os-mono" id="monitor_ext" name="monitor_ext" value="<?= e($monitorExt) ?>" placeholder="Create Admin SIP first" maxlength="64">
                        <p class="small text-muted mt-2 mb-0">Create one under System Tools → Admin SIP.</p>
                    <?php endif; ?>
                    <p class="small text-muted mt-2 mb-0" id="os-spy-hint"></p>
                </div>
                <div class="modal-footer flex-wrap gap-2 py-2">
                    <button class="btn btn-outline-secondary btn-sm" type="submit">Save</button>
                    <a class="btn btn-primary btn-sm" id="os-spy-open-phone" href="<?= e($spyPhoneHref) ?>"
                       target="ownswitch_spy_phone" rel="noopener">
                        <i class="bi bi-headset me-1" aria-hidden="true"></i>Open WebRTC
                    </a>
                </div>
            </form>
        </div>
    </div>
</div>
<div id="os-spy-toast" class="alert alert-info py-2 px-3 mb-3" hidden style="position:fixed;right:1rem;bottom:1rem;z-index:1080;max-width:28rem;box-shadow:0 8px 24px rgba(0,0,0,.18);"></div>
<audio id="os-spy-inline-audio" autoplay playsinline style="display:none"></audio>
<div id="os-spy-inline-bar" class="alert alert-secondary py-2 px-3 mb-3 d-none">
    <strong>Spy listening</strong>
    <span class="ms-2 small" id="os-spy-inline-status">connecting…</span>
    <button type="button" class="btn btn-sm btn-outline-danger ms-2" id="os-spy-inline-stop">Stop</button>
</div>
<?php endif; ?>

<?php if ($error): ?>
    <div class="alert alert-warning"><?= e($error) ?></div>
<?php endif; ?>

<div class="os-dash-grid os-dash-kpis os-calls-kpis mb-3">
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
            // Prefer presented CallerID (os_cli / display_name / webphone), not SIP username in From
            $cli = trim((string) ($c['caller_id'] ?? ''));
            $fu = (string) (($c['from_user'] !== '' ? $c['from_user'] : $c['from']) ?? '');
            if ($cli !== '' && preg_match('/^[+0-9]{3,30}$/', $cli)) {
                $fromDisp = $cli;
            } elseif ($fu !== '' && preg_match('/^[+0-9]{3,30}$/', $fu)) {
                $fromDisp = $fu;
            } else {
                $fromDisp = $cli !== '' ? $cli : $fu;
            }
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
                        ?>
                    <form method="post" action="<?= e(url('/calls-online/monitor')) ?>" class="d-inline os-spy-form">
                        <?= csrf_field() ?>
                        <input type="hidden" name="callid" value="<?= e($callId) ?>">
                        <input type="hidden" name="uuid" value="<?= e($uuid) ?>">
                        <?php if ($monitorExt !== ''): ?>
                        <input type="hidden" name="monitor_ext" value="<?= e($monitorExt) ?>">
                        <?php endif; ?>
                        <button type="submit"
                                class="btn btn-outline-secondary btn-sm os-spy-btn"
                                title="Spy (listen) — rings X-Lite / attaches webphone audio"
                                data-uuid="<?= e($uuid) ?>"
                                data-callid="<?= e($callId) ?>"
                                data-monitor-ext="<?= e($monitorExt) ?>">
                            <i class="bi bi-ear me-1"></i>Spy
                        </button>
                    </form>
                    <?php endif; ?>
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
  var spyPhoneBase = <?= json_encode(url('/calls-online/spy-phone'), JSON_THROW_ON_ERROR) ?>;
  var monitorUrl = <?= json_encode(url('/calls-online/monitor'), JSON_THROW_ON_ERROR) ?>;
  var spyAnswerUrl = <?= json_encode(url('/calls-online/spy-answer'), JSON_THROW_ON_ERROR) ?>;
  var csrf = <?= json_encode(csrf_token(), JSON_THROW_ON_ERROR) ?>;
  var refreshMs = <?= (int) $refresh * 1000 ?>;
  var timer = window.setTimeout(function () { window.location.href = url; }, refreshMs);
  var refreshPaused = false;
  var inlinePc = null;
  function pauseRefresh(ms) {
    refreshPaused = true;
    window.clearTimeout(timer);
    window.setTimeout(function () {
      refreshPaused = false;
      timer = window.setTimeout(function () { window.location.href = url; }, refreshMs);
    }, ms || 60000);
  }
  function setInlineStatus(text, show) {
    var bar = document.getElementById('os-spy-inline-bar');
    var st = document.getElementById('os-spy-inline-status');
    if (st) st.textContent = text || '';
    if (bar) {
      if (show) bar.classList.remove('d-none');
      else bar.classList.add('d-none');
    }
  }
  function stopInlineSpy() {
    if (inlinePc) {
      try { inlinePc.close(); } catch (e) { /* ignore */ }
      inlinePc = null;
    }
    var aud = document.getElementById('os-spy-inline-audio');
    if (aud) {
      try { aud.srcObject = null; } catch (e2) { /* ignore */ }
    }
    setInlineStatus('', false);
  }
  function startInlineSpy(offer) {
    if (!offer || !offer.sdp || !spyAnswerUrl) {
      showToast('Missing spy offer for inline listen', false);
      return;
    }
    stopInlineSpy();
    pauseRefresh(180000);
    setInlineStatus('attaching audio…', true);
    showToast('Spy: listening on this page (webphone does not SIP-ring)…', true);
    var aud = document.getElementById('os-spy-inline-audio');
    inlinePc = new RTCPeerConnection({ iceServers: [{ urls: 'stun:stun.l.google.com:19302' }] });
    try { inlinePc.addTransceiver('audio', { direction: 'recvonly' }); } catch (e) { /* ignore */ }
    inlinePc.addEventListener('track', function (ev) {
      if (!aud) return;
      if (ev.streams && ev.streams[0]) aud.srcObject = ev.streams[0];
      else aud.srcObject = new MediaStream([ev.track]);
      try { aud.play(); } catch (e2) { /* ignore */ }
    });
    inlinePc.addEventListener('connectionstatechange', function () {
      if (!inlinePc) return;
      if (inlinePc.connectionState === 'connected') {
        setInlineStatus('Listening (this page)', true);
        showToast('Spy listening on this page — you should hear the call.', true);
      } else if (inlinePc.connectionState === 'failed' || inlinePc.connectionState === 'disconnected') {
        setInlineStatus('media ' + inlinePc.connectionState, true);
        showToast('Spy media ' + inlinePc.connectionState, false);
      }
    });
    var remoteSdp = String(offer.sdp).replace(/\r\n/g, '\n').replace(/\n/g, '\r\n');
    inlinePc.setRemoteDescription({ type: 'offer', sdp: remoteSdp })
      .then(function () { return inlinePc.createAnswer(); })
      .then(function (answer) { return inlinePc.setLocalDescription(answer).then(function () { return answer; }); })
      .then(function (answer) {
        return new Promise(function (resolve) {
          if (inlinePc.iceGatheringState === 'complete') {
            resolve(inlinePc.localDescription || answer);
            return;
          }
          var done = false;
          var finish = function () {
            if (done) return;
            done = true;
            resolve(inlinePc.localDescription || answer);
          };
          inlinePc.addEventListener('icegatheringstatechange', function () {
            if (inlinePc.iceGatheringState === 'complete') finish();
          });
          window.setTimeout(finish, 1500);
        });
      })
      .then(function (local) {
        var body = new FormData();
        body.append('_csrf', csrf);
        body.append('call_id', offer.call_id || '');
        body.append('to_tag', offer.to_tag || '');
        body.append('sdp', local && local.sdp ? local.sdp : '');
        return fetch(spyAnswerUrl, {
          method: 'POST',
          body: body,
          credentials: 'same-origin',
          headers: { 'Accept': 'application/json' }
        }).then(function (res) {
          return res.text().then(function (text) {
            var data = null;
            try { data = text ? JSON.parse(text) : null; } catch (e) { data = null; }
            return { data: data, text: text, status: res.status };
          });
        });
      })
      .then(function (pack) {
        var data = pack.data || {};
        if (!pack.data || !data.ok) {
          var err = (data && (data.error || data.detail)) || (pack.text && pack.text.slice(0, 160)) || ('Spy answer failed HTTP ' + pack.status);
          setInlineStatus(err, true);
          showToast(err, false);
          stopInlineSpy();
          return;
        }
        setInlineStatus('Listening (this page)', true);
        showToast('Spy listening — audio plays on this Calls Online page.', true);
        try { if (aud) aud.play(); } catch (e3) { /* ignore */ }
      })
      .catch(function (err) {
        var msg = 'Spy listen failed: ' + (err && err.message ? err.message : 'error');
        setInlineStatus(msg, true);
        showToast(msg, false);
        stopInlineSpy();
      });
  }
  var stopBtn = document.getElementById('os-spy-inline-stop');
  if (stopBtn) stopBtn.addEventListener('click', function () { stopInlineSpy(); showToast('Spy stopped.', true); });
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

  var spyWin = null;
  var toast = document.getElementById('os-spy-toast');
  var spyChannel = null;
  try { spyChannel = new BroadcastChannel('ownswitch-spy'); } catch (e) { spyChannel = null; }
  function showToast(msg, ok) {
    if (!toast) {
      try { window.alert(msg); } catch (e) { /* ignore */ }
      return;
    }
    toast.hidden = false;
    toast.className = 'alert py-2 px-3 mb-3 ' + (ok ? 'alert-success' : 'alert-danger');
    toast.textContent = msg;
    try { toast.scrollIntoView({ block: 'nearest', behavior: 'smooth' }); } catch (e2) { /* ignore */ }
  }
  function spyPhoneUrl(ext) {
    ext = String(ext || '').trim();
    return spyPhoneBase + (ext ? ('?ext=' + encodeURIComponent(ext)) : '');
  }
  function publishSpyOffer(payload) {
    try { localStorage.setItem('os_spy_offer', JSON.stringify(payload)); } catch (e) { /* ignore */ }
    try { sessionStorage.setItem('os_spy_offer', JSON.stringify(payload)); } catch (e2) { /* ignore */ }
    if (spyChannel) {
      try { spyChannel.postMessage(payload); } catch (e3) { /* ignore */ }
    }
    if (spyWin && !spyWin.closed) {
      try { spyWin.postMessage(payload, window.location.origin); } catch (e4) { /* ignore */ }
    }
  }
  /** Reuse named spy window without forcing a reload (reload drops registration). */
  function ensureSpyPhone(ext) {
    var href = spyPhoneUrl(ext);
    var openBtn = document.getElementById('os-spy-open-phone');
    if (openBtn) openBtn.setAttribute('href', href);
    var w = null;
    try { w = window.open('', 'ownswitch_spy_phone'); } catch (e) { w = null; }
    if (w && !w.closed) {
      spyWin = w;
      var needNav = false;
      try {
        var loc = String(w.location.href || '');
        if (!loc || loc === 'about:blank' || loc.indexOf('/calls-online/spy-phone') === -1) {
          needNav = true;
        }
      } catch (e2) {
        needNav = true;
      }
      if (needNav) {
        try { w.location.href = href; } catch (e3) {
          spyWin = window.open(href, 'ownswitch_spy_phone');
        }
      } else {
        try { w.focus(); } catch (e4) { /* ignore */ }
      }
      return spyWin;
    }
    spyWin = window.open(href, 'ownswitch_spy_phone');
    if (!spyWin) {
      showToast('Popup blocked — allow popups, then use Open WebRTC.', false);
    }
    return spyWin;
  }
  var openBtn = document.getElementById('os-spy-open-phone');
  var extSel = document.getElementById('monitor_ext');
  var spyHint = document.getElementById('os-spy-hint');
  function selectedPhoneType() {
    if (!extSel || extSel.tagName !== 'SELECT') return 'webphone';
    var opt = extSel.options[extSel.selectedIndex];
    if (!opt) return 'webphone';
    return String(opt.getAttribute('data-phone-type') || 'webphone');
  }
  function syncSpyLink() {
    if (!openBtn) return;
    var ext = extSel ? String(extSel.value || '').trim() : '';
    var ptype = selectedPhoneType();
    openBtn.setAttribute('href', spyPhoneUrl(ext));
    var iconBtn = document.getElementById('os-spy-open-modal');
    if (iconBtn) {
      iconBtn.setAttribute('title', ext ? ('Spy · ' + ext) : 'Spy · select Admin SIP');
    }
    if (ptype === 'udp') {
      openBtn.classList.add('d-none');
      if (spyHint) {
        spyHint.textContent = 'UDP softphone — register in Eyebeam/X-Lite, Save, then Spy on a live call.';
      }
    } else {
      openBtn.classList.remove('d-none');
      if (spyHint) {
        spyHint.textContent = ext
          ? 'Open WebRTC, Connect, then Spy on a live call row.'
          : 'Select an Admin SIP, Save, then Open WebRTC.';
      }
    }
  }
  if (extSel) {
    extSel.addEventListener('change', syncSpyLink);
    syncSpyLink();
  }
  if (openBtn) {
    openBtn.addEventListener('click', function (ev) {
      var ext = extSel ? String(extSel.value || '').trim() : '';
      if (selectedPhoneType() === 'udp') {
        ev.preventDefault();
        showToast('This Admin SIP is UDP softphone — register it in Eyebeam/X-Lite instead of the browser phone.', false);
        return;
      }
      ev.preventDefault();
      ensureSpyPhone(ext);
      try {
        var modalEl = document.getElementById('os-spy-modal');
        if (modalEl && window.bootstrap && bootstrap.Modal) {
          var inst = bootstrap.Modal.getInstance(modalEl);
          if (inst) inst.hide();
        }
      } catch (eHide) { /* ignore */ }
    });
  }
  function runSpy(btn) {
    var ext = (extSel && extSel.value) ? String(extSel.value).trim() : (btn.getAttribute('data-monitor-ext') || '');
    if (!ext) {
      showToast('Select an Admin SIP first (headphones icon).', false);
      try {
        var modalEl = document.getElementById('os-spy-modal');
        if (modalEl && window.bootstrap && bootstrap.Modal) {
          bootstrap.Modal.getOrCreateInstance(modalEl).show();
        }
      } catch (eShow) { /* ignore */ }
      return;
    }
    pauseRefresh(120000);
    var ptype = selectedPhoneType();
    showToast(ptype === 'udp' ? 'Spy: contacting X-Lite…' : 'Spy: preparing audio offer…', true);
    var body = new FormData();
    body.append('_csrf', csrf);
    body.append('ajax', '1');
    body.append('mode', 'spy');
    body.append('uuid', btn.getAttribute('data-uuid') || '');
    body.append('callid', btn.getAttribute('data-callid') || '');
    body.append('monitor_ext', ext);
    btn.disabled = true;
    var ctrl = typeof AbortController !== 'undefined' ? new AbortController() : null;
    var abortTimer = window.setTimeout(function () {
      try { if (ctrl) ctrl.abort(); } catch (e) { /* ignore */ }
    }, 45000);
    fetch(monitorUrl, {
      method: 'POST',
      body: body,
      credentials: 'same-origin',
      headers: { 'Accept': 'application/json' },
      signal: ctrl ? ctrl.signal : undefined
    }).then(function (res) {
      return res.text().then(function (text) {
        var data = null;
        try { data = text ? JSON.parse(text) : null; } catch (e) { data = null; }
        return { res: res, data: data, text: text };
      });
    }).then(function (pack) {
        window.clearTimeout(abortTimer);
        btn.disabled = false;
        var data = pack.data || {};
        if (!pack.data) {
          showToast((pack.text && String(pack.text).replace(/<[^>]+>/g, ' ').slice(0, 180)) || ('Spy failed (HTTP ' + pack.res.status + ')'), false);
          return;
        }
        if (data.ok && data.webrtc && data.sdp) {
          var payload = {
            type: 'os-spy-offer',
            sdp: data.sdp,
            call_id: data.call_id || '',
            to_tag: data.to_tag || '',
            ts: Date.now()
          };
          // Webphone spy listens on THIS page only. Do not also push the offer to the
          // spy-phone popup — dual subscribe-answer races and breaks audio.
          startInlineSpy(payload);
        } else if (data.ok) {
          showToast(data.detail || 'Spy INVITE sent to softphone — answer/auto-answer on X-Lite.', true);
        } else {
          showToast(data.error || data.detail || 'Spy failed', false);
        }
      })
      .catch(function (err) {
        window.clearTimeout(abortTimer);
        btn.disabled = false;
        var msg = (err && err.name === 'AbortError')
          ? 'Spy timed out waiting for the softphone. Re-register X-Lite and try again.'
          : ('Spy request failed: ' + (err && err.message ? err.message : 'network error'));
        showToast(msg, false);
      });
  }
  // Prefer AJAX; if JS fails, the Spy <form> still POSTs /calls-online/monitor.
  document.addEventListener('submit', function (ev) {
    var form = ev.target && ev.target.closest ? ev.target.closest('form.os-spy-form') : null;
    if (!form) return;
    ev.preventDefault();
    var btn = form.querySelector('.os-spy-btn');
    // Prefer live dropdown value over the hidden field baked at page render.
    if (extSel && extSel.value && form.querySelector('input[name="monitor_ext"]')) {
      form.querySelector('input[name="monitor_ext"]').value = String(extSel.value).trim();
    }
    runSpy(btn || form);
  });
  window.osRunSpy = runSpy;
  window.addEventListener('message', function (ev) {
    if (ev.origin !== window.location.origin) return;
    var msg = ev.data || {};
    if (msg.type === 'os-spy-ready') {
      try {
        var raw = localStorage.getItem('os_spy_offer') || sessionStorage.getItem('os_spy_offer');
        if (!raw) return;
        var payload = JSON.parse(raw);
        publishSpyOffer(payload);
      } catch (e) { /* ignore */ }
    }
    if (msg.type === 'os-spy-status') {
      showToast(String(msg.text || 'Spy phone update'), !!msg.ok);
    }
  });
  if (spyChannel) {
    spyChannel.addEventListener('message', function (ev) {
      var msg = ev && ev.data ? ev.data : {};
      if (msg.type === 'os-spy-status') {
        showToast(String(msg.text || 'Spy phone update'), !!msg.ok);
      }
      if (msg.type === 'os-spy-ready') {
        try {
          var raw = localStorage.getItem('os_spy_offer') || sessionStorage.getItem('os_spy_offer');
          if (!raw) return;
          publishSpyOffer(JSON.parse(raw));
        } catch (e) { /* ignore */ }
      }
    });
  }
})();
</script>
