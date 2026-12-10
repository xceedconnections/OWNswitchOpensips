<?php
/**
 * @var array<string,string> $values
 * @var array<string,string> $errors
 * @var bool $paypalSecretSet @var bool $stripeSecretSet @var bool $stripeWebhookSet
 * @var bool $paypalReady @var bool $stripeReady @var string $webhookUrl @var bool $appUrlSet
 */
$v = $values;
$err = static fn (string $k): string => !empty($errors[$k])
    ? '<div class="invalid-feedback d-block">' . e($errors[$k]) . '</div>' : '';
?>
<div class="os-page-head">
    <div>
        <h1 class="os-page-title">Payments</h1>
        <p class="os-page-sub">Enable PayPal and Stripe for customer Add funds top-ups</p>
    </div>
    <a class="btn btn-outline-secondary btn-sm" href="<?= e(url('/settings')) ?>"><i class="bi bi-gear me-1"></i>Settings</a>
</div>

<?php if (!$appUrlSet): ?>
    <div class="alert alert-warning">Set <code>APP_URL</code> in the portal env so PayPal/Stripe can return users and receive webhooks.</div>
<?php endif; ?>

<form method="post" action="<?= e(url('/settings/payments')) ?>" class="os-panel col-12" autocomplete="off">
    <div class="p-3 p-md-4">
        <?= csrf_field() ?>

        <h2 class="h6 fw-semibold mb-3">PayPal</h2>
        <div class="mb-3">
            <div class="form-check">
                <input class="form-check-input" type="checkbox" id="paypal_enabled" name="paypal_enabled" value="1"<?= ($v['paypal_enabled'] ?? '') === '1' ? ' checked' : '' ?>>
                <label class="form-check-label" for="paypal_enabled">Enable PayPal <?= field_help('Users only see PayPal when this is on and Client ID + secret are set.') ?></label>
            </div>
            <?php if ($paypalReady): ?><div class="form-text text-success">Ready — shown on Add funds.</div>
            <?php elseif (($v['paypal_enabled'] ?? '') === '1'): ?><div class="form-text text-warning">Enabled but not fully configured.</div><?php endif; ?>
        </div>
        <div class="row g-3 mb-4">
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

        <hr class="my-4">

        <h2 class="h6 fw-semibold mb-3">Stripe</h2>
        <div class="mb-3">
            <div class="form-check">
                <input class="form-check-input" type="checkbox" id="stripe_enabled" name="stripe_enabled" value="1"<?= ($v['stripe_enabled'] ?? '') === '1' ? ' checked' : '' ?>>
                <label class="form-check-label" for="stripe_enabled">Enable Stripe <?= field_help('Users only see Stripe when this is on and publishable + secret keys are set.') ?></label>
            </div>
            <?php if ($stripeReady): ?><div class="form-text text-success">Ready — shown on Add funds.</div>
            <?php elseif (($v['stripe_enabled'] ?? '') === '1'): ?><div class="form-text text-warning">Enabled but not fully configured.</div><?php endif; ?>
        </div>
        <div class="row g-3 mb-3">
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
        <button type="submit" class="btn btn-primary" data-once>Save payment settings</button>
        <a class="btn btn-outline-secondary" href="<?= e(url('/settings')) ?>">Cancel</a>
    </div>
</form>
