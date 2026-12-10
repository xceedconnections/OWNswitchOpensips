<?php
/** @var list<array<string,mixed>> $adminSip @var string $adminSipPlain @var string $adminSipUserShown */
$adminSip = is_array($adminSip ?? null) ? $adminSip : [];
$adminSipPlain = (string) ($adminSipPlain ?? '');
$adminSipUserShown = (string) ($adminSipUserShown ?? '');
?>
<div class="os-panel p-3 mb-3">
    <h2 class="h6 mb-2">Admin SIP</h2>
    <p class="small text-muted mb-3">
        Create a username/password SIP for staff spy listening — <strong>no portal user / customer required</strong>.
        Save that SIP on <a href="<?= e(url('/calls-online')) ?>">Calls Online</a>, open the spy webphone, then click Spy on a live call.
    </p>
    <?php if ($adminSipPlain !== ''): ?>
        <div class="alert alert-success">
            SIP <span class="os-mono"><?= e($adminSipUserShown !== '' ? $adminSipUserShown : '—') ?></span>
            password (shown once):
            <strong class="os-mono user-select-all"><?= e($adminSipPlain) ?></strong>
            — copy it now for the spy webphone / softphone.
        </div>
    <?php endif; ?>
    <form method="post" action="<?= e(url('/settings/system-tools/admin-sip/create')) ?>" class="row g-2 align-items-end" autocomplete="off">
        <?= csrf_field() ?>
        <div class="col-md-3">
            <label class="form-label small mb-0" for="admin_sip_user">SIP user</label>
            <input class="form-control form-control-sm os-mono" id="admin_sip_user" name="username" required maxlength="64" pattern="[A-Za-z0-9._\-]{3,64}" placeholder="e.g. spyadmin">
        </div>
        <div class="col-md-3">
            <label class="form-label small mb-0" for="admin_sip_pw">Password <span class="text-muted">(optional)</span></label>
            <input class="form-control form-control-sm os-mono" id="admin_sip_pw" name="password" maxlength="128" placeholder="Auto-generate if blank" autocomplete="new-password">
        </div>
        <div class="col-md-3">
            <label class="form-label small mb-0" for="admin_sip_notes">Notes</label>
            <input class="form-control form-control-sm" id="admin_sip_notes" name="notes" maxlength="255" placeholder="Ops spy phone">
        </div>
        <div class="col-auto">
            <button type="submit" class="btn btn-primary btn-sm" data-once><i class="bi bi-plus-lg me-1"></i>Create</button>
        </div>
    </form>
</div>

<div class="os-table-wrap">
    <?php if ($adminSip === []): ?>
        <div class="os-empty">
            <div class="os-empty-title">No Admin SIP yet</div>
            <div>Create one above, then use it on Calls Online → Spy.</div>
        </div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table table-sm mb-0 os-table">
                <thead>
                <tr>
                    <th>SIP user</th>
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
                    ?>
                    <tr>
                        <td class="os-mono"><?= e($user) ?></td>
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
