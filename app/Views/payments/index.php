<?php
/** @var array $result @var array $customers @var string $customer_id @var bool $canWrite @var bool $isCustomer @var array $query */
$isCustomer = !empty($isCustomer);
$query = is_array($query ?? null) ? $query : [];
$sort = is_string($query['sort'] ?? null) ? (string) $query['sort'] : 'created_at';
$dir = strtolower((string) ($query['dir'] ?? 'desc')) === 'asc' ? 'asc' : 'desc';
$basePath = '/payments';
?>
<div class="os-list-suite" data-list-base="/payments" data-list-tone="billing">
<div class="os-page-head os-list-head">
    <div class="os-list-head-main">
        <span class="os-list-glyph" aria-hidden="true"><i class="bi bi-cash-stack"></i></span>
        <div>
            <h1 class="os-page-title">Payments <span class="os-count"><?= e((string) $result['total']) ?></span></h1>
            <p class="os-page-sub"><?= $isCustomer ? 'Credits added to your account' : 'Credits added to user accounts' ?></p>
        </div>
    </div>
    <div class="d-flex flex-wrap gap-2 os-list-actions">
        <?php if ($isCustomer): ?>
            <a class="btn btn-primary btn-sm" href="<?= e(url('/payments/add-funds')) ?>"><i class="bi bi-wallet2 me-1"></i>Add funds</a>
        <?php endif; ?>
        <?php if ($canWrite): ?>
            <a class="btn btn-primary btn-sm" href="<?= e(url('/payments/create')) ?>"><i class="bi bi-plus-lg me-1"></i>Add payment</a>
        <?php endif; ?>
    </div>
</div>

<?php if (!$isCustomer): ?>
<form method="get" class="os-toolbar os-list-toolbar row g-2 align-items-end mb-3" action="<?= e(url('/payments')) ?>">
    <input type="hidden" name="sort" value="<?= e($sort) ?>">
    <input type="hidden" name="dir" value="<?= e($dir) ?>">
    <div class="col-12 col-md-4">
        <label class="form-label small mb-1" for="customer_id">User</label>
        <select class="form-select form-select-sm" id="customer_id" name="customer_id" data-autosubmit>
            <option value="">All users</option>
            <?php foreach ($customers as $id => $label): ?>
                <option value="<?= e((string) $id) ?>"<?= $customer_id === (string) $id ? ' selected' : '' ?>><?= e($label) ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="col-auto"><button class="btn btn-outline-secondary btn-sm" type="submit">Filter</button></div>
</form>
<?php endif; ?>

<div class="os-table-wrap os-list-card os-report-card">
<?php if ($result['total'] === 0): ?>
    <div class="os-empty os-list-empty">
        <div class="os-list-empty-icon" aria-hidden="true"><i class="bi bi-cash-stack"></i></div>
        <div class="os-empty-title">No payments</div>
        <div><?= $isCustomer ? 'No credits have been added to your account yet.' : 'Add a payment to credit a user’s prepaid balance.' ?></div>
        <?php if ($isCustomer): ?><a class="btn btn-primary btn-sm mt-3" href="<?= e(url('/payments/add-funds')) ?>">Add funds</a>
        <?php elseif ($canWrite): ?><a class="btn btn-primary btn-sm mt-3" href="<?= e(url('/payments/create')) ?>">Add the first payment</a><?php endif; ?>
    </div>
<?php else: ?>
    <div class="os-table-scroll table-responsive"><table class="table table-sm table-hover mb-0 os-table">
        <thead><tr>
            <th><?= sort_link($basePath, $query, 'created_at', 'Time (UTC)', $sort, $dir) ?></th>
            <?php if (!$isCustomer): ?><th><?= sort_link($basePath, $query, 'customer_name', 'User', $sort, $dir) ?></th><?php endif; ?>
            <th><?= sort_link($basePath, $query, 'payment_method', 'Method', $sort, $dir) ?></th>
            <th><?= sort_link($basePath, $query, 'payment_reference', 'Reference', $sort, $dir) ?></th>
            <th><?= sort_link($basePath, $query, 'description', 'Description', $sort, $dir) ?></th>
            <th class="os-num"><?= sort_link($basePath, $query, 'amount', 'Amount', $sort, $dir) ?></th>
            <th class="text-end"></th>
        </tr></thead>
        <tbody>
        <?php foreach ($result['rows'] as $row): ?>
            <tr>
                <td class="os-mono"><?= e(substr((string) $row['created_at'], 0, 19)) ?></td>
                <?php if (!$isCustomer): ?>
                    <td><?= e((string) $row['customer_name']) ?></td>
                <?php endif; ?>
                <td><?php
                    $pm = (string) ($row['payment_method'] ?? '—');
                    echo e($pm);
                    if ($pm === 'bank' && !empty($row['bank_title'])) {
                        $bt = (string) $row['bank_title'];
                        $btype = ((string) ($row['bank_account_type'] ?? '') === 'local') ? 'Local' : 'International';
                        echo ' <span class="text-muted small">(' . e($bt) . ' · ' . e($btype) . ')</span>';
                    }
                ?></td>
                <td class="os-mono"><?= e((string) ($row['payment_reference'] ?? $row['external_ref'] ?? '—')) ?></td>
                <td class="small"><?= e((string) ($row['description'] ?? '—')) ?></td>
                <td class="os-num os-mono text-success fw-semibold">+<?= e((string) $row['amount']) ?> <?= e((string) ($row['currency'] ?? '')) ?></td>
                <td class="text-end text-nowrap">
                    <?php if (!empty($canDeleteLog)): ?>
                    <form method="post" action="<?= e(url('/payments/' . (int) $row['id'] . '/delete-log')) ?>" class="d-inline"
                          data-confirm="Delete this payment record from the log? The account balance will not change.">
                        <?= csrf_field() ?>
                        <input type="hidden" name="return_to" value="/payments">
                        <button type="submit" class="btn btn-outline-danger btn-sm" data-once title="Delete log only">Delete</button>
                    </form>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php include __DIR__ . '/../partials/pagination.php'; ?>
<?php endif; ?>
</div>
</div>
