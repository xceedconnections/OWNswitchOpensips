<?php
/** @var list<array<string,mixed>> $users @var bool $canWrite @var bool $asVendor @var bool|null $elevated */
$asVendor = !empty($asVendor);
$elevated = !empty($elevated) || $asVendor;
?>
<div class="os-page-head">
    <div>
        <h1 class="os-page-title">User Access</h1>
        <p class="os-page-sub"><?= $elevated
            ? 'Change or delete admin, super-admin, and reseller logins. Sub-admins keep menu grants you assign.'
            : 'Create sub-admin users and choose which menus they can open. You can delete only users you created.' ?></p>
    </div>
    <?php if (!empty($canWrite)): ?>
        <a class="btn btn-primary btn-sm" href="<?= e(url('/settings/user-access/create')) ?>"><i class="bi bi-plus-lg me-1"></i>New sub-admin</a>
    <?php endif; ?>
</div>
<div class="os-table-wrap">
<?php if ($users === []): ?>
    <div class="os-empty">
        <div class="os-empty-title"><?= $elevated ? 'No other admin users yet' : 'No sub-admins yet' ?></div>
        <div><?= $elevated
            ? 'Create a sub-admin here, or seed the stock admin via migrations.'
            : 'Add a user, set a password, then tick the menus they are allowed to use.' ?></div>
    </div>
<?php else: ?>
    <div class="table-responsive">
        <table class="table table-sm table-hover mb-0 os-table" data-os-client-sort>
            <thead>
                <tr>
                    <th>Name</th>
                    <th>Email</th>
                    <?php if ($elevated): ?><th>Role</th><?php endif; ?>
                    <th>Status</th>
                    <th class="os-num">Menus</th>
                    <th>Last login</th>
                    <th data-os-no-sort></th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($users as $u): ?>
                <?php
                $edit = url('/settings/user-access/' . (int) $u['id'] . '/edit');
                $managed = (int) ($u['managed_by_user_id'] ?? 0) > 0;
                $roleLabel = $managed ? 'Sub-admin' : ((string) ($u['role'] ?? 'admin'));
                $canDel = !empty($u['can_delete']);
                ?>
                <tr>
                    <td><a href="<?= e($edit) ?>"><?= e((string) $u['name']) ?></a></td>
                    <td class="os-mono small"><?= e((string) $u['email']) ?></td>
                    <?php if ($elevated): ?>
                        <td class="small"><?= e($roleLabel) ?></td>
                    <?php endif; ?>
                    <td><span class="badge text-bg-<?= ($u['status'] ?? '') === 'active' ? 'success' : 'secondary' ?>"><?= ($u['status'] ?? '') === 'active' ? 'Active' : 'Inactive' ?></span></td>
                    <td class="os-num"><?= $managed ? e((string) ($u['grant_count'] ?? 0)) : '—' ?></td>
                    <td class="small text-muted"><?= e(!empty($u['last_login_at']) ? (string) $u['last_login_at'] : '—') ?></td>
                    <td class="text-end text-nowrap">
                        <a class="btn btn-outline-secondary btn-sm" href="<?= e($edit) ?>">Open</a>
                        <?php if (!empty($canWrite) && $canDel): ?>
                        <form method="post" action="<?= e(url('/settings/user-access/' . (int) $u['id'] . '/delete')) ?>" class="d-inline" data-confirm="Delete <?= e((string) $u['email']) ?>? This cannot be undone.">
                            <?= csrf_field() ?>
                            <button type="submit" class="btn btn-outline-danger btn-sm" data-once title="Delete"><i class="bi bi-trash"></i></button>
                        </form>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>
</div>
