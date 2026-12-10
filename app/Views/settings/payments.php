<?php
/**
 * @var array<string,string> $values
 * @var array<string,string> $errors
 * @var array<string,string> $bankErrors
 * @var array<string,mixed> $bankValues
 * @var list<array<string,mixed>> $bankAccounts
 * @var ?int $editingBankId
 * @var bool $paypalSecretSet @var bool $stripeSecretSet @var bool $stripeWebhookSet
 * @var bool $paypalReady @var bool $stripeReady @var bool $bankReady
 * @var string $webhookUrl @var bool $appUrlSet @var string $activeTab
 */
$v = $values;
$activeTab = in_array(($activeTab ?? 'paypal'), ['paypal', 'stripe', 'bank'], true) ? $activeTab : 'paypal';
$bankErrors = is_array($bankErrors ?? null) ? $bankErrors : [];
$bankValues = is_array($bankValues ?? null) ? $bankValues : [];
$bankAccounts = is_array($bankAccounts ?? null) ? $bankAccounts : [];
$editingBankId = isset($editingBankId) ? (int) $editingBankId : null;
$err = static fn (string $k): string => !empty($errors[$k])
    ? '<div class="invalid-feedback d-block">' . e($errors[$k]) . '</div>' : '';
$bankErr = static fn (string $k): string => !empty($bankErrors[$k])
    ? '<div class="invalid-feedback d-block">' . e($bankErrors[$k]) . '</div>' : '';
$bv = static fn (string $k, string $fallback = ''): string => e((string) ($bankValues[$k] ?? $fallback));
?>
<div class="os-page-head">
    <div>
        <h1 class="os-page-title">Payments</h1>
        <p class="os-page-sub">Enable and configure each payment method for customer Add funds top-ups</p>
    </div>
    <a class="btn btn-outline-secondary btn-sm" href="<?= e(url('/settings')) ?>"><i class="bi bi-gear me-1"></i>Settings</a>
</div>

<?php if (!$appUrlSet): ?>
    <div class="alert alert-warning">Set <code>APP_URL</code> in the portal env so PayPal/Stripe can return users and receive webhooks.</div>
<?php endif; ?>

<ul class="nav nav-tabs mb-0" role="tablist">
    <li class="nav-item" role="presentation">
        <button class="nav-link<?= $activeTab === 'paypal' ? ' active' : '' ?>" id="tab-paypal" type="button"
                data-bs-toggle="tab" data-bs-target="#pane-paypal" role="tab"
                aria-controls="pane-paypal" aria-selected="<?= $activeTab === 'paypal' ? 'true' : 'false' ?>"
                data-tab="paypal" data-payments-tab>
            PayPal
            <?php if ($paypalReady): ?><span class="badge text-bg-success ms-1">Ready</span><?php endif; ?>
        </button>
    </li>
    <li class="nav-item" role="presentation">
        <button class="nav-link<?= $activeTab === 'stripe' ? ' active' : '' ?>" id="tab-stripe" type="button"
                data-bs-toggle="tab" data-bs-target="#pane-stripe" role="tab"
                aria-controls="pane-stripe" aria-selected="<?= $activeTab === 'stripe' ? 'true' : 'false' ?>"
                data-tab="stripe" data-payments-tab>
            Stripe
            <?php if ($stripeReady): ?><span class="badge text-bg-success ms-1">Ready</span><?php endif; ?>
        </button>
    </li>
    <li class="nav-item" role="presentation">
        <button class="nav-link<?= $activeTab === 'bank' ? ' active' : '' ?>" id="tab-bank" type="button"
                data-bs-toggle="tab" data-bs-target="#pane-bank" role="tab"
                aria-controls="pane-bank" aria-selected="<?= $activeTab === 'bank' ? 'true' : 'false' ?>"
                data-tab="bank" data-payments-tab>
            Bank
            <?php if ($bankReady): ?><span class="badge text-bg-success ms-1">Ready</span><?php endif; ?>
        </button>
    </li>
</ul>

<div class="tab-content">
    <div class="tab-pane fade<?= $activeTab === 'paypal' ? ' show active' : '' ?>" id="pane-paypal" role="tabpanel" aria-labelledby="tab-paypal">
        <form method="post" action="<?= e(url('/settings/payments')) ?>" class="os-panel col-12 border-top-0 rounded-top-0" id="payment-settings-form-paypal" autocomplete="off">
            <div class="p-3 p-md-4">
                <?= csrf_field() ?>
                <input type="hidden" name="active_tab" value="paypal">
                <?php /* Preserve other method toggles when saving from this tab */ ?>
                <input type="hidden" name="stripe_enabled" value="<?= ($v['stripe_enabled'] ?? '') === '1' ? '1' : '0' ?>">
                <input type="hidden" name="bank_transfer_enabled" value="<?= ($v['bank_transfer_enabled'] ?? '') === '1' ? '1' : '0' ?>">
                <input type="hidden" name="stripe_publishable_key" value="<?= e($v['stripe_publishable_key'] ?? '') ?>">
                <div class="mb-3">
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" id="paypal_enabled" name="paypal_enabled" value="1"<?= ($v['paypal_enabled'] ?? '') === '1' ? ' checked' : '' ?>>
                        <label class="form-check-label" for="paypal_enabled">Enable PayPal <?= field_help('Users only see PayPal when this is on and Client ID + secret are set.') ?></label>
                    </div>
                    <?php if ($paypalReady): ?><div class="form-text text-success">Ready — shown on Add funds.</div>
                    <?php elseif (($v['paypal_enabled'] ?? '') === '1'): ?><div class="form-text text-warning">Enabled but not fully configured.</div><?php endif; ?>
                </div>
                <div class="row g-3">
                    <div class="col-12 col-md-4">
                        <label class="form-label" for="paypal_mode">Mode</label>
                        <select class="form-select<?= isset($errors['paypal_mode']) ? ' is-invalid' : '' ?>" id="paypal_mode" name="paypal_mode">
                            <option value="sandbox"<?= ($v['paypal_mode'] ?? '') !== 'live' ? ' selected' : '' ?>>Sandbox</option>
                            <option value="live"<?= ($v['paypal_mode'] ?? '') === 'live' ? ' selected' : '' ?>>Live</option>
                        </select>
                        <?= $err('paypal_mode') ?>
                    </div>
                    <div class="col-12 col-md-8">
                        <label class="form-label" for="paypal_client_id">Client ID</label>
                        <input class="form-control os-mono<?= isset($errors['paypal_client_id']) ? ' is-invalid' : '' ?>" type="text" id="paypal_client_id" name="paypal_client_id" value="<?= e($v['paypal_client_id'] ?? '') ?>" maxlength="190" autocomplete="off">
                        <?= $err('paypal_client_id') ?>
                    </div>
                    <div class="col-12">
                        <label class="form-label" for="paypal_client_secret">Client secret</label>
                        <input class="form-control<?= isset($errors['paypal_client_secret']) ? ' is-invalid' : '' ?>" type="password" id="paypal_client_secret" name="paypal_client_secret" value="" maxlength="255" autocomplete="new-password" placeholder="<?= $paypalSecretSet ? '•••••••• (leave blank to keep)' : '' ?>">
                        <?= $err('paypal_client_secret') ?>
                    </div>
                </div>
            </div>
            <div class="border-top px-3 px-md-4 py-3 d-flex flex-wrap gap-2 bg-light rounded-bottom">
                <button type="submit" class="btn btn-primary" data-once>Save PayPal settings</button>
                <a class="btn btn-outline-secondary" href="<?= e(url('/settings')) ?>">Cancel</a>
            </div>
        </form>
    </div>

    <div class="tab-pane fade<?= $activeTab === 'stripe' ? ' show active' : '' ?>" id="pane-stripe" role="tabpanel" aria-labelledby="tab-stripe">
        <form method="post" action="<?= e(url('/settings/payments')) ?>" class="os-panel col-12 border-top-0 rounded-top-0" autocomplete="off">
            <div class="p-3 p-md-4">
                <?= csrf_field() ?>
                <input type="hidden" name="active_tab" value="stripe">
                <input type="hidden" name="paypal_enabled" value="<?= ($v['paypal_enabled'] ?? '') === '1' ? '1' : '0' ?>">
                <input type="hidden" name="bank_transfer_enabled" value="<?= ($v['bank_transfer_enabled'] ?? '') === '1' ? '1' : '0' ?>">
                <input type="hidden" name="paypal_mode" value="<?= e($v['paypal_mode'] ?? 'sandbox') ?>">
                <input type="hidden" name="paypal_client_id" value="<?= e($v['paypal_client_id'] ?? '') ?>">
                <div class="mb-3">
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" id="stripe_enabled" name="stripe_enabled" value="1"<?= ($v['stripe_enabled'] ?? '') === '1' ? ' checked' : '' ?>>
                        <label class="form-check-label" for="stripe_enabled">Enable Stripe <?= field_help('Users only see Stripe when this is on and publishable + secret keys are set.') ?></label>
                    </div>
                    <?php if ($stripeReady): ?><div class="form-text text-success">Ready — shown on Add funds.</div>
                    <?php elseif (($v['stripe_enabled'] ?? '') === '1'): ?><div class="form-text text-warning">Enabled but not fully configured.</div><?php endif; ?>
                </div>
                <div class="row g-3">
                    <div class="col-12">
                        <label class="form-label" for="stripe_publishable_key">Publishable key</label>
                        <input class="form-control os-mono<?= isset($errors['stripe_publishable_key']) ? ' is-invalid' : '' ?>" type="text" id="stripe_publishable_key" name="stripe_publishable_key" value="<?= e($v['stripe_publishable_key'] ?? '') ?>" maxlength="190" autocomplete="off" placeholder="pk_live_… or pk_test_…">
                        <?= $err('stripe_publishable_key') ?>
                    </div>
                    <div class="col-12">
                        <label class="form-label" for="stripe_secret_key">Secret key</label>
                        <input class="form-control<?= isset($errors['stripe_secret_key']) ? ' is-invalid' : '' ?>" type="password" id="stripe_secret_key" name="stripe_secret_key" value="" maxlength="255" autocomplete="new-password" placeholder="<?= $stripeSecretSet ? '•••••••• (leave blank to keep)' : 'sk_live_… or sk_test_…' ?>">
                        <?= $err('stripe_secret_key') ?>
                    </div>
                    <div class="col-12">
                        <label class="form-label" for="stripe_webhook_secret">Webhook signing secret</label>
                        <input class="form-control<?= isset($errors['stripe_webhook_secret']) ? ' is-invalid' : '' ?>" type="password" id="stripe_webhook_secret" name="stripe_webhook_secret" value="" maxlength="255" autocomplete="new-password" placeholder="<?= $stripeWebhookSet ? '•••••••• (leave blank to keep)' : 'whsec_…' ?>">
                        <?= $err('stripe_webhook_secret') ?>
                        <?php if ($webhookUrl !== ''): ?>
                            <div class="form-text">Stripe webhook endpoint: <code class="os-mono"><?= e($webhookUrl) ?></code> (event: <code>checkout.session.completed</code>)</div>
                        <?php else: ?>
                            <div class="form-text">Webhook URL will appear here once <code>APP_URL</code> is set.</div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
            <div class="border-top px-3 px-md-4 py-3 d-flex flex-wrap gap-2 bg-light rounded-bottom">
                <button type="submit" class="btn btn-primary" data-once>Save Stripe settings</button>
                <a class="btn btn-outline-secondary" href="<?= e(url('/settings')) ?>">Cancel</a>
            </div>
        </form>
    </div>

    <div class="tab-pane fade<?= $activeTab === 'bank' ? ' show active' : '' ?>" id="pane-bank" role="tabpanel" aria-labelledby="tab-bank">
        <form method="post" action="<?= e(url('/settings/payments')) ?>" class="os-panel col-12 border-top-0 rounded-0 mb-0" autocomplete="off">
            <div class="p-3 p-md-4">
                <?= csrf_field() ?>
                <input type="hidden" name="active_tab" value="bank">
                <input type="hidden" name="paypal_enabled" value="<?= ($v['paypal_enabled'] ?? '') === '1' ? '1' : '0' ?>">
                <input type="hidden" name="stripe_enabled" value="<?= ($v['stripe_enabled'] ?? '') === '1' ? '1' : '0' ?>">
                <input type="hidden" name="paypal_mode" value="<?= e($v['paypal_mode'] ?? 'sandbox') ?>">
                <input type="hidden" name="paypal_client_id" value="<?= e($v['paypal_client_id'] ?? '') ?>">
                <input type="hidden" name="stripe_publishable_key" value="<?= e($v['stripe_publishable_key'] ?? '') ?>">
                <div class="mb-0">
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" id="bank_transfer_enabled" name="bank_transfer_enabled" value="1"<?= ($v['bank_transfer_enabled'] ?? '') === '1' ? ' checked' : '' ?>>
                        <label class="form-check-label" for="bank_transfer_enabled">Enable bank transfer <?= field_help('When on and at least one account below is enabled, users see bank details on Add funds and can transfer manually (share a screenshot with support).') ?></label>
                    </div>
                    <?php if ($bankReady): ?><div class="form-text text-success">Ready — shown on Add funds.</div>
                    <?php elseif (($v['bank_transfer_enabled'] ?? '') === '1'): ?><div class="form-text text-warning">Enabled but no active bank accounts — add one below.</div><?php endif; ?>
                </div>
            </div>
            <div class="border-top px-3 px-md-4 py-3 d-flex flex-wrap gap-2 bg-light">
                <button type="submit" class="btn btn-primary" data-once>Save bank enablement</button>
            </div>
        </form>

        <div class="os-panel col-12 border-top-0 rounded-top-0">
            <div class="p-3 p-md-4">
                <h2 class="h6 fw-semibold mb-3"><?= $editingBankId ? 'Edit bank account' : 'Add bank account' ?></h2>
                <?php if (!empty($bankErrors['_form'])): ?>
                    <div class="alert alert-danger py-2"><?= e($bankErrors['_form']) ?></div>
                <?php endif; ?>
                <form method="post" action="<?= e($editingBankId ? url('/settings/payments/banks/' . $editingBankId) : url('/settings/payments/banks')) ?>" autocomplete="off">
                    <?= csrf_field() ?>
                    <input type="hidden" name="active_tab" value="bank">
                    <div class="row g-3">
                        <div class="col-12 col-md-4">
                            <label class="form-label" for="account_type">Type <span class="text-danger">*</span></label>
                            <select class="form-select<?= isset($bankErrors['account_type']) ? ' is-invalid' : '' ?>" id="account_type" name="account_type" required>
                                <option value="international"<?= ($bankValues['account_type'] ?? '') === 'international' ? ' selected' : '' ?>>International</option>
                                <option value="local"<?= ($bankValues['account_type'] ?? '') === 'local' ? ' selected' : '' ?>>Local</option>
                            </select>
                            <?= $bankErr('account_type') ?>
                        </div>
                        <div class="col-12 col-md-8">
                            <label class="form-label" for="title">Bank title <span class="text-danger">*</span></label>
                            <input class="form-control<?= isset($bankErrors['title']) ? ' is-invalid' : '' ?>" type="text" id="title" name="title" value="<?= $bv('title') ?>" maxlength="120" required placeholder="Primary USD account">
                            <?= $bankErr('title') ?>
                        </div>
                        <div class="col-12 col-md-6">
                            <label class="form-label" for="bank_name">Bank name <span class="text-danger">*</span></label>
                            <input class="form-control<?= isset($bankErrors['bank_name']) ? ' is-invalid' : '' ?>" type="text" id="bank_name" name="bank_name" value="<?= $bv('bank_name') ?>" maxlength="120" required>
                            <?= $bankErr('bank_name') ?>
                        </div>
                        <div class="col-12 col-md-6">
                            <label class="form-label" for="account_number">Account number</label>
                            <input class="form-control os-mono<?= isset($bankErrors['account_number']) ? ' is-invalid' : '' ?>" type="text" id="account_number" name="account_number" value="<?= $bv('account_number') ?>" maxlength="64" placeholder="Required for Local">
                            <?= $bankErr('account_number') ?>
                        </div>
                        <div class="col-12 col-md-6">
                            <label class="form-label" for="iban">IBAN</label>
                            <input class="form-control os-mono<?= isset($bankErrors['iban']) ? ' is-invalid' : '' ?>" type="text" id="iban" name="iban" value="<?= $bv('iban') ?>" maxlength="64" placeholder="Required for International">
                            <?= $bankErr('iban') ?>
                        </div>
                        <div class="col-12 col-md-3">
                            <label class="form-label" for="sort_order">Sort order</label>
                            <input class="form-control" type="number" id="sort_order" name="sort_order" value="<?= $bv('sort_order', '0') ?>" step="1">
                        </div>
                        <div class="col-12 col-md-3 d-flex align-items-end">
                            <div class="form-check mb-2">
                                <input class="form-check-input" type="checkbox" id="bank_account_enabled" name="enabled" value="1"<?= !empty($bankValues['enabled']) ? ' checked' : '' ?>>
                                <label class="form-check-label" for="bank_account_enabled">Account enabled</label>
                            </div>
                        </div>
                    </div>
                    <div class="mt-3 d-flex flex-wrap gap-2">
                        <button type="submit" class="btn btn-primary" data-once><?= $editingBankId ? 'Update account' : 'Add account' ?></button>
                        <?php if ($editingBankId): ?>
                            <a class="btn btn-outline-secondary" href="<?= e(url('/settings/payments?tab=bank')) ?>">Cancel edit</a>
                        <?php endif; ?>
                    </div>
                </form>

                <hr class="my-4">
                <h2 class="h6 fw-semibold mb-3">Configured accounts <span class="os-count"><?= e((string) count($bankAccounts)) ?></span></h2>
                <?php if ($bankAccounts === []): ?>
                    <div class="os-empty py-3"><div class="os-empty-title">No bank accounts yet</div><div>Add an International or Local account so staff can select it on Refills and users can see transfer details.</div></div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-sm table-hover mb-0 os-table">
                            <thead><tr>
                                <th>Title</th>
                                <th>Type</th>
                                <th>Bank</th>
                                <th>Account / IBAN</th>
                                <th>Status</th>
                                <th></th>
                            </tr></thead>
                            <tbody>
                            <?php foreach ($bankAccounts as $ba): ?>
                                <?php
                                $id = (int) $ba['id'];
                                $typeLabel = ((string) $ba['account_type'] === 'local') ? 'Local' : 'International';
                                $acct = trim((string) ($ba['account_number'] ?? ''));
                                $iban = trim((string) ($ba['iban'] ?? ''));
                                $acctLine = $acct !== '' ? $acct : '—';
                                if ($iban !== '') {
                                    $acctLine .= ($acct !== '' ? ' / ' : '') . $iban;
                                }
                                ?>
                                <tr>
                                    <td class="fw-semibold"><?= e((string) $ba['title']) ?></td>
                                    <td><?= e($typeLabel) ?></td>
                                    <td><?= e((string) $ba['bank_name']) ?></td>
                                    <td class="os-mono small"><?= e($acctLine) ?></td>
                                    <td><?= !empty($ba['enabled']) ? '<span class="badge text-bg-success">Enabled</span>' : '<span class="badge text-bg-secondary">Disabled</span>' ?></td>
                                    <td class="text-end text-nowrap">
                                        <a class="btn btn-outline-secondary btn-sm" href="<?= e(url('/settings/payments?tab=bank&edit=' . $id)) ?>">Edit</a>
                                        <form method="post" action="<?= e(url('/settings/payments/banks/' . $id . '/delete')) ?>" class="d-inline" data-confirm="Remove this bank account? Existing payment records keep their history.">
                                            <?= csrf_field() ?>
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
        </div>
    </div>
</div>
<script>
(function () {
    document.querySelectorAll('[data-payments-tab]').forEach(function (btn) {
        btn.addEventListener('shown.bs.tab', function () {
            var tab = btn.getAttribute('data-tab') || 'paypal';
            try {
                var url = new URL(window.location.href);
                if (tab === 'paypal') { url.searchParams.delete('tab'); }
                else { url.searchParams.set('tab', tab); }
                url.searchParams.delete('edit');
                window.history.replaceState({}, '', url.pathname + url.search + url.hash);
            } catch (e) {}
        });
    });
})();
</script>
