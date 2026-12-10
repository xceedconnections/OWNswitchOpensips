<?php
/**
 * @var array<string,string> $values @var list<string> $errors @var list<string> $providers
 * @var ?string $balance @var ?string $currency @var bool $hasCustomer
 * @var bool $paypalReady @var bool $stripeReady
 */
$provider = (string) ($values['provider'] ?? '');
if ($provider === '' && count($providers) === 1) {
    $provider = $providers[0];
}
?>
<div class="os-page-head">
    <div>
        <h1 class="os-page-title">Add funds</h1>
        <p class="os-page-sub">Top up your prepaid balance with PayPal or Stripe</p>
    </div>
    <a class="btn btn-outline-secondary btn-sm" href="<?= e(url('/payments')) ?>">Payment history</a>
</div>

<?php foreach ($errors as $err): ?><div class="alert alert-danger py-2"><?= e($err) ?></div><?php endforeach; ?>

<?php if (!$hasCustomer): ?>
    <div class="os-panel"><div class="os-empty"><div class="os-empty-title">No customer account</div><div>Online payments require a customer login.</div></div></div>
<?php elseif ($providers === []): ?>
    <div class="os-panel"><div class="os-empty">
        <div class="os-empty-title">Online payments unavailable</div>
        <div>No payment methods are enabled. Ask your administrator to configure PayPal or Stripe under Settings → Payments, or redeem a voucher.</div>
        <a class="btn btn-outline-primary btn-sm mt-3" href="<?= e(url('/billing/redeem-voucher')) ?>">Redeem voucher</a>
    </div></div>
<?php else: ?>
    <?php if ($balance !== null): ?>
        <p class="mb-3">Current balance: <strong class="os-mono"><?= e(fmt_money($balance, 2)) ?></strong> <?= e((string) $currency) ?></p>
    <?php endif; ?>

    <form method="post" action="<?= e(url('/payments/add-funds')) ?>" class="os-panel col-12 col-lg-6 p-3 p-md-4 mb-4">
        <?= csrf_field() ?>
        <div class="mb-3">
            <label class="form-label fw-semibold" for="amount">Amount <?= e((string) $currency) ?> <span class="text-danger">*</span></label>
            <input class="form-control os-mono" type="text" id="amount" name="amount" value="<?= e((string) ($values['amount'] ?? '')) ?>" inputmode="decimal" required placeholder="25.00">
            <div class="form-text">Minimum 1.00 <?= e((string) $currency) ?>. You will be redirected to complete payment.</div>
        </div>
        <fieldset class="mb-3">
            <legend class="form-label fw-semibold">Payment method</legend>
            <div class="d-flex flex-column gap-2">
                <?php if ($paypalReady): ?>
                    <div class="form-check">
                        <input class="form-check-input" type="radio" name="provider" id="provider_paypal" value="paypal"<?= $provider === 'paypal' ? ' checked' : '' ?> required>
                        <label class="form-check-label" for="provider_paypal"><i class="bi bi-paypal me-1"></i>PayPal</label>
                    </div>
                <?php endif; ?>
                <?php if ($stripeReady): ?>
                    <div class="form-check">
                        <input class="form-check-input" type="radio" name="provider" id="provider_stripe" value="stripe"<?= $provider === 'stripe' ? ' checked' : '' ?> required>
                        <label class="form-check-label" for="provider_stripe"><i class="bi bi-credit-card me-1"></i>Card (Stripe)</label>
                    </div>
                <?php endif; ?>
            </div>
        </fieldset>
        <button class="btn btn-primary" type="submit" data-once><i class="bi bi-wallet2 me-1"></i>Continue to payment</button>
    </form>
<?php endif; ?>
