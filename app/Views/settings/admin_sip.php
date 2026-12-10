<?php
/** @var list<array<string,mixed>> $adminSip @var string $adminSipPlain @var string $adminSipUserShown @var string $adminSipPhoneType @var string $adminSipHost */
$adminSip = is_array($adminSip ?? null) ? $adminSip : [];
$adminSipPlain = (string) ($adminSipPlain ?? '');
$adminSipUserShown = (string) ($adminSipUserShown ?? '');
$adminSipPhoneType = \Ownswitch\Services\Sip\AdminSipService::normalizePhoneType((string) ($adminSipPhoneType ?? 'webphone'));
$adminSipHost = trim((string) ($adminSipHost ?? ''));
?>
<div class="os-panel p-3 mb-3">
    <h2 class="h6 mb-2">Admin SIP</h2>
    <p class="small text-muted mb-3">
        Staff spy accounts — <strong>no portal user / customer required</strong>.
        Choose <strong>WebRTC webphone</strong> (browser spy phone) or <strong>UDP softphone</strong> (Eyebeam / X-Lite / Zoiper).
        Save the SIP on <a href="<?= e(url('/calls-online')) ?>">Calls Online</a>, then Spy uses that phone type automatically.
    </p>
    <?php if ($adminSipPlain !== ''): ?>
        <div class="alert alert-success">
            SIP <span class="os-mono"><?= e($adminSipUserShown !== '' ? $adminSipUserShown : '—') ?></span>
            password (shown once):
            <strong class="os-mono user-select-all"><?= e($adminSipPlain) ?></strong>
            <?php if ($adminSipPhoneType === 'udp'): ?>
                — use these settings in Eyebeam / X-Lite:
                <ul class="mb-0 mt-2 small">
                    <li>SIP server / Domain: <strong class="os-mono user-select-all"><?= e($adminSipHost !== '' ? $adminSipHost : '(set SSL domain)') ?></strong></li>
                    <li>Port: <strong class="os-mono">5060</strong> · Transport: <strong>UDP</strong></li>
                    <li>Username / Auth: <strong class="os-mono user-select-all"><?= e($adminSipUserShown) ?></strong></li>
                    <li>Password: same as above</li>
                    <li>Enable <strong>SIP keep-alives</strong> / re-register every 60–120s so Spy can reach you behind NAT</li>
                    <li>Enable <strong>auto-answer</strong> (or answer the spy call when it rings)</li>
                </ul>
            <?php else: ?>
                — open <a href="<?= e(url('/calls-online')) ?>">Calls Online</a> → <em>Open spy phone</em> and Connect.
            <?php endif; ?>
        </div>
    <?php endif; ?>
    <form method="post" action="<?= e(url('/settings/system-tools/admin-sip/create')) ?>" class="row g-2 align-items-end" autocomplete="off">
        <?= csrf_field() ?>
        <div class="col-md-2">
            <label class="form-label small mb-0" for="admin_sip_user">SIP user</label>
            <input class="form-control form-control-sm os-mono" id="admin_sip_user" name="username" required maxlength="64" pattern="[A-Za-z0-9._\-]{3,64}" placeholder="e.g. spyadmin">
        </div>
        <div class="col-md-2">
            <label class="form-label small mb-0" for="admin_sip_pw">Password <span class="text-muted">(optional)</span></label>
            <input class="form-control form-control-sm os-mono" id="admin_sip_pw" name="password" maxlength="128" placeholder="Auto-generate if blank" autocomplete="new-password">
        </div>
        <div class="col-md-3">
            <label class="form-label small mb-0" for="admin_sip_type">Phone type</label>
            <select class="form-select form-select-sm" id="admin_sip_type" name="phone_type">
                <option value="webphone">WebRTC webphone (browser)</option>
                <option value="udp">UDP softphone (Eyebeam / X-Lite)</option>
            </select>
        </div>
        <div class="col-md-3">
            <label class="form-label small mb-0" for="admin_sip_notes">Notes</label>
            <input class="form-control form-control-sm" id="admin_sip_notes" name="notes" maxlength="255" placeholder="Ops spy phone">
        </div>
        <div class="col-auto">
            <button type="submit" class="btn btn-primary btn-sm" data-once><i class="bi bi-plus-lg me-1"></i>Create</button>
        </div>
    </form>
    <?php if ($adminSipHost !== ''): ?>
        <p class="small text-muted mt-2 mb-0">
            Softphone SIP server: <span class="os-mono"><?= e($adminSipHost) ?></span> · port <span class="os-mono">5060</span> UDP
        </p>
    <?php endif; ?>
</div>

<div class="os-table-wrap">
    <?php if ($adminSip === []): ?>
        <div class="os-empty">
            <div class="os-empty-title">No Admin SIP yet</div>
            <div>Create a webphone or UDP softphone above, then use it on Calls Online → Spy.</div>
        </div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table table-sm mb-0 os-table">
                <thead>
                <tr>
                    <th>SIP user</th>
                    <th>Type</th>
                    <th>Domain</th>
                    <th>Status</th>
                    <th>Notes</th>
                    <th></th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($adminSip as $row):
                    $id = (int) ($row['id'] ?? 0);
                    $user = (string) ($row['username'] ?? '');
                    $ptype = \Ownswitch\Services\Sip\AdminSipService::normalizePhoneType((string) ($row['admin_phone_type'] ?? 'webphone'));
                    ?>
                    <tr>
                        <td class="os-mono"><?= e($user) ?></td>
                        <td>
                            <form method="post" action="<?= e(url('/settings/system-tools/admin-sip/type')) ?>" class="d-inline-flex align-items-center gap-1">
                                <?= csrf_field() ?>
                                <input type="hidden" name="id" value="<?= e((string) $id) ?>">
                                <select class="form-select form-select-sm" name="phone_type" onchange="this.form.submit()">
                                    <option value="webphone"<?= $ptype === 'webphone' ? ' selected' : '' ?>>Webphone</option>
                                    <option value="udp"<?= $ptype === 'udp' ? ' selected' : '' ?>>UDP softphone</option>
                                </select>
                            </form>
                        </td>
                        <td class="os-mono small text-muted"><?= e((string) ($row['domain'] ?? '')) ?></td>
                        <td><?= e((string) ($row['status'] ?? '')) ?></td>
                        <td class="small"><?= e((string) ($row['notes'] ?? '') !== '' ? (string) $row['notes'] : '—') ?></td>
                        <td class="text-end text-nowrap">
                            <form method="post" action="<?= e(url('/settings/system-tools/admin-sip/reset')) ?>" class="d-inline" data-confirm="Reset password for <?= e($user) ?>?">
                                <?= csrf_field() ?>
                                <input type="hidden" name="id" value="<?= e((string) $id) ?>">
                                <button type="submit" class="btn btn-outline-secondary btn-sm" data-once>Reset password</button>
                            </form>
                            <form method="post" action="<?= e(url('/settings/system-tools/admin-sip/delete')) ?>" class="d-inline" data-confirm="Delete Admin SIP <?= e($user) ?>?">
                                <?= csrf_field() ?>
                                <input type="hidden" name="id" value="<?= e((string) $id) ?>">
                                <button type="submit" class="btn btn-outline-danger btn-sm" data-once>Delete</button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>
