<?php
/** @var array $status @var bool $available @var string $helperPath @var string $q @var array $result @var array $query */
/** @var list<string> $allowList @var bool $embedded @var string $firewallBase */
/** @var list<array<string,mixed>> $asrCooldownBlocks */
$s = $status ?? [];
$available = !empty($available);
$q = (string) ($q ?? '');
$result = $result ?? ['total' => 0, 'page' => 1, 'pages' => 1, 'perPage' => 10];
$query = $query ?? [];
$allowList = is_array($allowList ?? null) ? $allowList : [];
$asrCooldownBlocks = is_array($asrCooldownBlocks ?? null) ? $asrCooldownBlocks : [];
$embedded = !empty($embedded);
$firewallBase = (string) ($firewallBase ?? url('/settings/system-tools?tab=firewall'));
$jails = $s['jails'] ?? [];
$sip = $jails['opensips-auth'] ?? [
    'label' => 'SIP auth', 'enabled' => !empty($s['enabled']), 'maxretry' => $s['maxretry'] ?? '5',
    'findtime' => $s['findtime'] ?? '10m', 'bantime' => $s['bantime'] ?? '1h',
    'jail_enabled' => $s['jail_enabled'] ?? 'true', 'sip_port' => $s['sip_port'] ?? '5060',
    'currently_banned' => 0,
];
$portal = $jails['ownswitch-portal'] ?? [
    'label' => 'Portal login', 'enabled' => false, 'maxretry' => '5',
    'findtime' => '10m', 'bantime' => '1h', 'jail_enabled' => 'true', 'currently_banned' => 0,
];
$entries = $s['ban_entries'] ?? [];
$details = $s['ban_details'] ?? [];
$bannedTotal = (int) ($result['total'] ?? count($entries));
$refreshQs = $query !== [] ? ('?' . http_build_query($query)) : '?tab=firewall';
$listUrl = url('/settings/system-tools' . $refreshQs);
?>
<?php if (!$embedded): ?>
<div class="os-page-head">
    <div>
        <h1 class="os-page-title">Firewall</h1>
        <p class="os-page-sub">Blocks unauthorized SIP on port <?= e((string) ($sip['sip_port'] ?? '5060')) ?> and portal login floods. Import/export ban lists; bans auto-expire after the duration.</p>
    </div>
    <div class="d-flex flex-wrap gap-2">
        <?php if ($available): ?>
            <a class="btn btn-outline-secondary btn-sm" href="<?= e(url('/settings/firewall/export')) ?>"><i class="bi bi-download me-1"></i>Export bans</a>
        <?php endif; ?>
        <a class="btn btn-outline-secondary btn-sm" href="<?= e(url('/settings')) ?>"><i class="bi bi-gear me-1"></i>Settings</a>
    </div>
</div>
<?php else: ?>
<div class="d-flex flex-wrap gap-2 justify-content-between align-items-center mb-3">
    <p class="small text-muted mb-0">
        Blocks unauthorized SIP on port <?= e((string) ($sip['sip_port'] ?? '5060')) ?> and portal login floods.
        Wrong passwords ban per the thresholds below. Permanent allow IPs are never auto-banned until removed.
    </p>
    <?php if ($available): ?>
        <a class="btn btn-outline-secondary btn-sm" href="<?= e(url('/settings/firewall/export')) ?>"><i class="bi bi-download me-1"></i>Export bans</a>
    <?php endif; ?>
</div>
<?php endif; ?>

<?php if (empty($s['ok'])): ?>
    <div class="alert alert-warning">
        <?= e((string) ($s['detail'] ?? 'fail2ban not available')) ?>
        <div class="small mt-1">On the server: <code>sudo bash /opt/ownswitch-src/deploy/fix-portal-firewall.sh</code></div>
    </div>
<?php else: ?>
    <div class="os-dash-grid os-dash-kpis mb-3">
        <div class="os-kpi os-kpi--teal"><div class="lbl">SIP jail</div><div class="val"><?= !empty($sip['enabled']) ? 'On' : 'Off' ?></div><div class="sub">OpenSIPS · UDP/TCP <?= e((string) ($sip['sip_port'] ?? '5060')) ?></div></div>
        <div class="os-kpi os-kpi--blue"><div class="lbl">Portal jail</div><div class="val"><?= !empty($portal['enabled']) ? 'On' : 'Off' ?></div><div class="sub">ownswitch-portal · HTTP/S</div></div>
        <div class="os-kpi os-kpi--amber"><div class="lbl">Banned now</div><div class="val"><?= e((string) ($s['currently_banned'] ?? count($entries))) ?></div><div class="sub">active blocks</div></div>
        <div class="os-kpi os-kpi--violet"><div class="lbl">Permanent allow</div><div class="val"><?= e((string) count($allowList)) ?></div><div class="sub">never auto-banned</div></div>
    </div>
<?php endif; ?>

<div class="row g-3">
    <div class="col-lg-4">
        <?php foreach ([['key' => 'opensips-auth', 'cfg' => $sip, 'title' => 'SIP auth thresholds', 'hint' => 'Unknown users and wrong SIP passwords on 5060 are rejected, then banned'], ['key' => 'ownswitch-portal', 'cfg' => $portal, 'title' => 'Portal login thresholds', 'hint' => 'Wrong password or CAPTCHA on web login']] as $block):
            $cfg = $block['cfg'];
            $jid = preg_replace('/[^a-z0-9]/', '', $block['key']);
            ?>
            <div class="os-panel p-3 mb-3">
                <h2 class="h6 mb-1"><?= e($block['title']) ?></h2>
                <p class="small text-muted mb-3"><?= e($block['hint']) ?></p>
                <form method="post" action="<?= e(url('/settings/firewall/config')) ?>">
                    <?= csrf_field() ?>
                    <input type="hidden" name="jail" value="<?= e($block['key']) ?>">
                    <div class="form-check mb-3">
                        <input class="form-check-input" type="checkbox" name="jail_enabled" id="en_<?= e($jid) ?>" value="1"<?= (($cfg['jail_enabled'] ?? 'true') === 'true' || ($cfg['jail_enabled'] ?? '') === '1') ? ' checked' : '' ?><?= !$available ? ' disabled' : '' ?>>
                        <label class="form-check-label" for="en_<?= e($jid) ?>">Enable jail</label>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="mr_<?= e($jid) ?>">Wrong attempts before ban</label>
                        <input class="form-control form-control-sm" type="number" min="1" max="100" id="mr_<?= e($jid) ?>" name="maxretry" value="<?= e((string) ($cfg['maxretry'] ?? '5')) ?>" required<?= !$available ? ' disabled' : '' ?>>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="ft_<?= e($jid) ?>">Window (findtime)</label>
                        <input class="form-control form-control-sm" id="ft_<?= e($jid) ?>" name="findtime" value="<?= e((string) ($cfg['findtime'] ?? '10m')) ?>" required<?= !$available ? ' disabled' : '' ?>>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="bt_<?= e($jid) ?>">Ban duration</label>
                        <input class="form-control form-control-sm" id="bt_<?= e($jid) ?>" name="bantime" value="<?= e((string) ($cfg['bantime'] ?? '1h')) ?>" required<?= !$available ? ' disabled' : '' ?>>
                        <div class="form-text">IP auto-unbans after this time (not permanent bans).</div>
                    </div>
                    <button type="submit" class="btn btn-primary btn-sm" data-once<?= !$available ? ' disabled' : '' ?>>Save</button>
                </form>
            </div>
        <?php endforeach; ?>

        <?php $asrUnblockUrl = (string) ($asrUnblockUrl ?? url('/settings/system-tools/asr-cooldown/unblock')); ?>
        <div class="os-panel p-3 mb-3" id="asr-fw-blocks-panel"
             data-unblock-url="<?= e($asrUnblockUrl) ?>"
             data-blocks-url="<?= e(url('/settings/system-tools/asr-cooldown/blocks')) ?>">
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                <div>
                    <h2 class="h6 mb-0">ASR Cool-down blocked IPs</h2>
                    <p class="small text-muted mb-0">Temporary SIP:5060 DROP while low-ASR cool-down is active. Live timer + instant Unblock.</p>
                </div>
                <a class="btn btn-outline-secondary btn-sm" href="<?= e(url('/settings/system-tools?tab=asr-cooldown')) ?>">ASR settings</a>
            </div>
            <?php if ($asrCooldownBlocks === []): ?>
                <div class="small text-muted" id="asr-fw-empty">No ASR cool-down IP blocks right now.</div>
                <div class="table-responsive d-none" id="asr-fw-table-wrap">
                    <table class="table table-sm align-middle mb-0">
                        <thead>
                        <tr>
                            <th>SIP user</th>
                            <th>IP</th>
                            <th>Firewall</th>
                            <th>Time left</th>
                            <th></th>
                        </tr>
                        </thead>
                        <tbody id="asr-fw-blocks-body"></tbody>
                    </table>
                </div>
            <?php else: ?>
                <div class="small text-muted d-none" id="asr-fw-empty">No ASR cool-down IP blocks right now.</div>
                <div class="table-responsive" id="asr-fw-table-wrap">
                    <table class="table table-sm align-middle mb-0">
                        <thead>
                        <tr>
                            <th>SIP user</th>
                            <th>IP</th>
                            <th>Firewall</th>
                            <th>Time left</th>
                            <th></th>
                        </tr>
                        </thead>
                        <tbody id="asr-fw-blocks-body">
                        <?php foreach ($asrCooldownBlocks as $b):
                            $rem = (int) ($b['remaining_sec'] ?? 0);
                            $until = (int) ($b['until_unix'] ?? 0);
                            $ip = (string) ($b['blocked_ip'] ?? '');
                            $user = (string) ($b['username'] ?? '');
                            ?>
                            <tr data-user="<?= e($user) ?>" data-until="<?= e((string) $until) ?>" data-remain-sec="<?= e((string) $rem) ?>" data-remain-at="0">
                                <td><code><?= e($user) ?></code></td>
                                <td><?= $ip !== '' ? '<code>' . e($ip) . '</code>' : '—' ?></td>
                                <td><?= !empty($b['fw_applied']) ? '<span class="badge text-bg-danger">DENY</span>' : '<span class="badge text-bg-secondary">pending</span>' ?></td>
                                <td class="asr-fw-remain fw-semibold font-monospace"><?= e(sprintf('%02d:%02d', intdiv($rem, 60), $rem % 60)) ?></td>
                                <td class="text-end">
                                    <button type="button" class="btn btn-outline-danger btn-sm py-0 px-2" data-asr-unblock="<?= e($user) ?>">Unblock</button>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
            <input type="hidden" id="asr-fw-unblock-csrf" value="<?= e(csrf_token()) ?>">
            <script>
            (function () {
                var panel = document.getElementById('asr-fw-blocks-panel');
                if (!panel) return;
                var body = document.getElementById('asr-fw-blocks-body');
                var emptyEl = document.getElementById('asr-fw-empty');
                var wrap = document.getElementById('asr-fw-table-wrap');
                var unblockUrl = panel.getAttribute('data-unblock-url') || '';
                var blocksUrl = panel.getAttribute('data-blocks-url') || '';
                var csrfEl = document.getElementById('asr-fw-unblock-csrf');
                if (!body) return;
                var skewMs = 0;
                function fmt(sec) {
                    sec = Math.max(0, sec | 0);
                    var m = Math.floor(sec / 60), s = sec % 60;
                    return (m < 10 ? '0' : '') + m + ':' + (s < 10 ? '0' : '') + s;
                }
                function esc(s) {
                    return String(s || '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/"/g, '&quot;');
                }
                function remFor(tr) {
                    var until = parseInt(tr.getAttribute('data-until') || '0', 10) || 0;
                    if (until > 0) {
                        return Math.max(0, until - Math.floor((Date.now() - skewMs) / 1000));
                    }
                    var base = parseInt(tr.getAttribute('data-remain-sec') || '0', 10) || 0;
                    var at = parseInt(tr.getAttribute('data-remain-at') || '0', 10) || 0;
                    if (!at) { at = Date.now(); tr.setAttribute('data-remain-at', String(at)); }
                    return Math.max(0, base - Math.floor((Date.now() - at) / 1000));
                }
                function syncEmpty() {
                    var n = body.querySelectorAll('tr[data-remain-sec]').length;
                    if (wrap) wrap.classList.toggle('d-none', n === 0);
                    if (emptyEl) emptyEl.classList.toggle('d-none', n > 0);
                }
                function tick() {
                    body.querySelectorAll('tr[data-remain-sec]').forEach(function (tr) {
                        if (!parseInt(tr.getAttribute('data-remain-at') || '0', 10)) {
                            tr.setAttribute('data-remain-at', String(Date.now()));
                        }
                        var rem = remFor(tr);
                        var cell = tr.querySelector('.asr-fw-remain');
                        if (cell) cell.textContent = fmt(rem);
                        if (rem <= 0) tr.remove();
                    });
                    syncEmpty();
                }
                function render(blocks) {
                    blocks = Array.isArray(blocks) ? blocks : [];
                    var stamp = Date.now();
                    var html = '';
                    blocks.forEach(function (b) {
                        var user = String(b.username || '');
                        var until = parseInt(b.until_unix || 0, 10) || 0;
                        var rem = until > 0
                            ? Math.max(0, until - Math.floor((stamp - skewMs) / 1000))
                            : Math.max(0, parseInt(b.remaining_sec || 0, 10) || 0);
                        var ip = String(b.blocked_ip || '');
                        var fw = !!b.fw_applied;
                        html += '<tr data-user="' + esc(user).replace(/"/g, '') + '" data-until="' + until + '" data-remain-sec="' + rem + '" data-remain-at="' + stamp + '">'
                            + '<td><code>' + esc(user) + '</code></td>'
                            + '<td>' + (ip ? ('<code>' + esc(ip) + '</code>') : '—') + '</td>'
                            + '<td>' + (fw ? '<span class="badge text-bg-danger">DENY</span>' : '<span class="badge text-bg-secondary">pending</span>') + '</td>'
                            + '<td class="asr-fw-remain fw-semibold font-monospace">' + fmt(rem) + '</td>'
                            + '<td class="text-end"><button type="button" class="btn btn-outline-danger btn-sm py-0 px-2" data-asr-unblock="' + esc(user).replace(/"/g, '') + '">Unblock</button></td>'
                            + '</tr>';
                    });
                    body.innerHTML = html;
                    syncEmpty();
                }
                function refresh() {
                    if (!blocksUrl) return;
                    fetch(blocksUrl, { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
                        .then(function (r) { return r.ok ? r.json() : null; })
                        .then(function (data) {
                            if (!data || !data.ok) return;
                            if (data.server_unix) skewMs = Date.now() - (parseInt(data.server_unix, 10) * 1000);
                            render(data.blocks || []);
                        })
                        .catch(function () {});
                }
                body.addEventListener('click', function (ev) {
                    var btn = ev.target && ev.target.closest ? ev.target.closest('[data-asr-unblock]') : null;
                    if (!btn || !unblockUrl) return;
                    var user = btn.getAttribute('data-asr-unblock') || '';
                    if (!user) return;
                    if (!window.confirm('Unblock ' + user + ' now? Cool-down and firewall DENY will be cleared.')) return;
                    btn.disabled = true; btn.textContent = '…';
                    var fd = new FormData();
                    fd.append('username', user);
                    fd.append('ajax', '1');
                    fd.append('return_tab', 'firewall');
                    if (csrfEl && csrfEl.value) fd.append('_csrf', csrfEl.value);
                    fetch(unblockUrl, { method: 'POST', credentials: 'same-origin', headers: { 'Accept': 'application/json' }, body: fd })
                        .then(function (r) { return r.json().catch(function () { return null; }); })
                        .then(function (data) {
                            if (!data || !data.ok) {
                                btn.disabled = false; btn.textContent = 'Unblock';
                                window.alert('Unblock failed' + (data && data.error ? (': ' + data.error) : ''));
                                return;
                            }
                            var row = body.querySelector('tr[data-user="' + user.replace(/"/g, '') + '"]');
                            if (row) row.remove();
                            tick();
                            refresh();
                        })
                        .catch(function () {
                            btn.disabled = false; btn.textContent = 'Unblock';
                            window.alert('Unblock failed');
                        });
                });
                tick();
                setInterval(tick, 1000);
                setInterval(refresh, 8000);
            })();
            </script>
        </div>

        <div class="os-panel p-3 mb-3">
            <h2 class="h6 mb-1">Permanent allow IPs</h2>
            <p class="small text-muted mb-3">
                These IPs stay allowed forever (fail2ban ignore). Remove to restore normal ban behavior for SIP 5060 and portal login.
            </p>
            <form method="post" action="<?= e(url('/settings/firewall/allow-add')) ?>" class="row g-2 align-items-end mb-3">
                <?= csrf_field() ?>
                <div class="col">
                    <label class="form-label" for="allow_ip">Add IP</label>
                    <input class="form-control form-control-sm" id="allow_ip" name="ip" placeholder="1.2.3.4" required pattern="^[0-9a-fA-F:.]+$"<?= !$available ? ' disabled' : '' ?>>
                </div>
                <div class="col-auto">
                    <button type="submit" class="btn btn-outline-success btn-sm" data-once<?= !$available ? ' disabled' : '' ?>>Add permanent</button>
                </div>
            </form>
            <?php if ($allowList === []): ?>
                <div class="small text-muted">No permanent allow IPs yet.</div>
            <?php else: ?>
                <ul class="list-group list-group-flush">
                    <?php foreach ($allowList as $aip): ?>
                        <li class="list-group-item px-0 d-flex justify-content-between align-items-center">
                            <span class="os-mono"><?= e((string) $aip) ?></span>
                            <form method="post" action="<?= e(url('/settings/firewall/allow-remove')) ?>" data-confirm="Remove <?= e((string) $aip) ?> from permanent allow? Normal bans will apply again.">
                                <?= csrf_field() ?>
                                <input type="hidden" name="ip" value="<?= e((string) $aip) ?>">
                                <button type="submit" class="btn btn-outline-danger btn-sm" data-once>Remove</button>
                            </form>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </div>

        <div class="os-panel p-3 mb-3">
            <h2 class="h6 mb-1">Manual ban</h2>
            <p class="small text-muted mb-3">SIP auth bans drop unauthorized traffic to switch port <?= e((string) ($sip['sip_port'] ?? '5060')) ?> (UDP/TCP).</p>
            <form method="post" action="<?= e(url('/settings/firewall/ban')) ?>" class="row g-2 align-items-end">
                <?= csrf_field() ?>
                <div class="col-12">
                    <label class="form-label" for="ban_ip">IP address <?= field_help('IPv4 or IPv6 to block immediately. SIP jail blocks port 5060; Portal jail blocks HTTP/S login.') ?></label>
                    <input class="form-control form-control-sm" id="ban_ip" name="ip" placeholder="1.2.3.4" required pattern="^[0-9a-fA-F:.]+$"<?= !$available ? ' disabled' : '' ?>>
                </div>
                <div class="col">
                    <label class="form-label" for="ban_jail">Jail <?= field_help('SIP auth = OpenSIPS port 5060 (recommended for scanners). Portal login = web UI only.') ?></label>
                    <select class="form-select form-select-sm" id="ban_jail" name="jail"<?= !$available ? ' disabled' : '' ?>>
                        <option value="opensips-auth">SIP auth (port 5060)</option>
                        <option value="ownswitch-portal">Portal login</option>
                    </select>
                </div>
                <div class="col-auto">
                    <button type="submit" class="btn btn-outline-danger btn-sm" data-confirm="Ban this IP on the selected jail?" data-once<?= !$available ? ' disabled' : '' ?>>Ban</button>
                </div>
            </form>
        </div>

        <div class="os-panel p-3">
            <div class="d-flex flex-wrap gap-2 justify-content-between align-items-center mb-2">
                <h2 class="h6 mb-0">Import / Export</h2>
                <a class="btn btn-outline-secondary btn-sm<?= !$available ? ' disabled' : '' ?>" href="<?= e(url('/settings/firewall/export')) ?>"<?= !$available ? ' tabindex="-1" aria-disabled="true"' : '' ?>>
                    <i class="bi bi-download me-1"></i>Export banned
                </a>
            </div>
            <p class="small text-muted mb-3">One IP per line (or <code>ip|jail</code>). Upload a .txt/.csv or paste. Max 500 IPs. Ban adds blocks; Unban removes them.</p>

            <form method="post" action="<?= e(url('/settings/firewall/import-ban')) ?>" enctype="multipart/form-data" class="mb-4">
                <?= csrf_field() ?>
                <label class="form-label" for="import_ban_ips">Import → Ban <?= field_help('Adds each IP to fail2ban. Default jail SIP auth drops traffic to UDP/TCP 5060 so unauthorized SIP is blocked.') ?></label>
                <textarea class="form-control form-control-sm os-mono mb-2" id="import_ban_ips" name="ips" rows="4" placeholder="1.2.3.4&#10;5.6.7.8|opensips-auth&#10;# comments ok"<?= !$available ? ' disabled' : '' ?>></textarea>
                <div class="row g-2 align-items-end">
                    <div class="col-12">
                        <input class="form-control form-control-sm" type="file" name="file" accept=".txt,.csv,.list,text/plain"<?= !$available ? ' disabled' : '' ?>>
                    </div>
                    <div class="col">
                        <label class="form-label small mb-0" for="import_ban_jail">Default jail</label>
                        <select class="form-select form-select-sm" id="import_ban_jail" name="jail"<?= !$available ? ' disabled' : '' ?>>
                            <option value="opensips-auth" selected>SIP auth (port 5060)</option>
                            <option value="ownswitch-portal">Portal login</option>
                        </select>
                    </div>
                    <div class="col-auto">
                        <button type="submit" class="btn btn-danger btn-sm" data-confirm="Ban all listed IPs?" data-once<?= !$available ? ' disabled' : '' ?>>Import ban</button>
                    </div>
                </div>
            </form>

            <form method="post" action="<?= e(url('/settings/firewall/import-unban')) ?>" enctype="multipart/form-data">
                <?= csrf_field() ?>
                <label class="form-label" for="import_unban_ips">Import → Unban <?= field_help('Removes each IP from fail2ban (all jails unless you pick one). Use an export file or paste a list.') ?></label>
                <textarea class="form-control form-control-sm os-mono mb-2" id="import_unban_ips" name="ips" rows="4" placeholder="1.2.3.4&#10;5.6.7.8"<?= !$available ? ' disabled' : '' ?>></textarea>
                <div class="row g-2 align-items-end">
                    <div class="col-12">
                        <input class="form-control form-control-sm" type="file" name="file" accept=".txt,.csv,.list,text/plain"<?= !$available ? ' disabled' : '' ?>>
                    </div>
                    <div class="col">
                        <label class="form-label small mb-0" for="import_unban_jail">Jail (optional)</label>
                        <select class="form-select form-select-sm" id="import_unban_jail" name="jail"<?= !$available ? ' disabled' : '' ?>>
                            <option value="" selected>All jails</option>
                            <option value="opensips-auth">SIP auth only</option>
                            <option value="ownswitch-portal">Portal only</option>
                        </select>
                    </div>
                    <div class="col-auto">
                        <button type="submit" class="btn btn-outline-primary btn-sm" data-confirm="Unban all listed IPs?" data-once<?= !$available ? ' disabled' : '' ?>>Import unban</button>
                    </div>
                </div>
            </form>
        </div>
    </div>

    <div class="col-lg-8">
        <div class="os-panel overflow-hidden">
            <div class="px-3 py-2 border-bottom">
                <div class="d-flex flex-wrap gap-2 justify-content-between align-items-center mb-2">
                    <span class="fw-semibold">Currently banned <span class="text-muted fw-normal">(<?= e((string) $bannedTotal) ?>)</span></span>
                    <a class="btn btn-outline-secondary btn-sm" href="<?= e($listUrl) ?>"><i class="bi bi-arrow-clockwise"></i></a>
                </div>
                <form method="get" action="<?= e(url('/settings/system-tools')) ?>" class="row g-2 align-items-end">
                    <input type="hidden" name="tab" value="firewall">
                    <div class="col">
                        <label class="form-label small mb-0" for="ban_q">Search IP</label>
                        <input class="form-control form-control-sm" type="search" id="ban_q" name="q" value="<?= e($q) ?>" placeholder="e.g. 1.2.3.4" autocomplete="off">
                    </div>
                    <div class="col-auto">
                        <button type="submit" class="btn btn-outline-secondary btn-sm">Search</button>
                        <?php if ($q !== ''): ?>
                            <a class="btn btn-link btn-sm" href="<?= e(url('/settings/system-tools?tab=firewall')) ?>">Clear</a>
                        <?php endif; ?>
                    </div>
                </form>
            </div>
            <?php if ($bannedTotal === 0): ?>
                <div class="os-empty py-4">
                    <div class="os-empty-title"><?= $q !== '' ? 'No matching bans' : 'No banned IPs' ?></div>
                    <div><?= $q !== '' ? 'Try another IP fragment or clear the search.' : 'SIP wrong-password attacks and portal login floods appear here automatically.' ?></div>
                </div>
            <?php else: ?>
                <div class="list-group list-group-flush">
                    <?php foreach ($entries as $i => $e):
                        $ip = (string) $e['ip'];
                        $jail = (string) ($e['jail'] ?? 'opensips-auth');
                        $d = $details[$ip . '|' . $jail] ?? $details[$ip] ?? ['country' => '—', 'city' => '', 'isp' => '', 'reason' => '—', 'attempts' => []];
                        $cid = 'ban-detail-' . preg_replace('/[^a-zA-Z0-9]/', '', $ip . $jail) . '-' . $i;
                        $attempts = $d['attempts'] ?? [];
                        $badge = $jail === 'ownswitch-portal' ? 'bg-primary' : 'bg-secondary';
                        ?>
                        <div class="list-group-item px-3 py-3">
                            <div class="d-flex flex-wrap gap-2 justify-content-between align-items-start">
                                <div class="me-auto" style="min-width:12rem">
                                    <div class="d-flex flex-wrap align-items-center gap-2">
                                        <span class="os-mono fw-semibold"><?= e($ip) ?></span>
                                        <span class="badge <?= e($badge) ?>"><?= e((string) ($e['label'] ?? $jail)) ?></span>
                                    </div>
                                    <?php if (($d['isp'] ?? '') !== ''): ?>
                                        <div class="small text-muted"><?= e((string) $d['isp']) ?></div>
                                    <?php endif; ?>
                                    <div class="small mt-1">
                                        <?= e((string) ($d['country'] ?? '—')) ?>
                                        <?php if (($d['city'] ?? '') !== ''): ?>
                                            <span class="text-muted">· <?= e((string) $d['city']) ?></span>
                                        <?php endif; ?>
                                    </div>
                                    <div class="mt-1"><?= e((string) ($d['reason'] ?? '—')) ?></div>
                                    <?php if ($attempts !== []): ?>
                                        <button class="btn btn-link btn-sm px-0 mt-1" type="button" data-bs-toggle="collapse" data-bs-target="#<?= e($cid) ?>" aria-expanded="false">
                                            Show more details
                                        </button>
                                    <?php else: ?>
                                        <div class="small text-muted mt-1">No journal lines captured</div>
                                    <?php endif; ?>
                                </div>
                                <form method="post" action="<?= e(url('/settings/firewall/unban')) ?>" class="flex-shrink-0" data-confirm="Unban <?= e($ip) ?>?">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="ip" value="<?= e($ip) ?>">
                                    <input type="hidden" name="jail" value="<?= e($jail) ?>">
                                    <?php if ($q !== ''): ?><input type="hidden" name="return_q" value="<?= e($q) ?>"><?php endif; ?>
                                    <?php if ((int) ($result['page'] ?? 1) > 1): ?><input type="hidden" name="return_page" value="<?= e((string) $result['page']) ?>"><?php endif; ?>
                                    <button type="submit" class="btn btn-outline-primary btn-sm" data-once>Unban</button>
                                </form>
                            </div>
                            <?php if ($attempts !== []): ?>
                                <div class="collapse mt-2" id="<?= e($cid) ?>">
                                    <div class="border rounded bg-light p-2">
                                        <div class="small text-muted mb-1">Recent failures</div>
                                        <ul class="mb-0 ps-3" style="max-height:10rem;overflow:auto">
                                            <?php foreach ($attempts as $line): ?>
                                                <li class="os-mono" style="font-size:.72rem;word-break:break-all"><?= e($line) ?></li>
                                            <?php endforeach; ?>
                                        </ul>
                                    </div>
                                </div>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
                <?php
                $listBase = '/settings/system-tools';
                include __DIR__ . '/../partials/pagination.php';
                ?>
            <?php endif; ?>
        </div>
        <p class="small text-muted mt-2 mb-0">Helper: <code><?= e($helperPath) ?></code> · CAPTCHA + fail2ban protect portal login; SIP digest failures ban on 5060</p>
    </div>
</div>
