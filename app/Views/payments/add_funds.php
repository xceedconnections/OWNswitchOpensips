<?php
/**
 * @var array<string,string> $values @var list<string> $errors @var list<string> $providers
 * @var ?string $balance @var ?string $currency @var bool $hasCustomer
 * @var bool $paypalReady @var bool $stripeReady @var bool $bankReady
 * @var list<array<string,mixed>> $bankAccounts
 */
$provider = (string) ($values['provider'] ?? '');
if ($provider === '' && count($providers) === 1) {
    $provider = $providers[0];
}
$bankAccounts = is_array($bankAccounts ?? null) ? $bankAccounts : [];
$bankReady = !empty($bankReady);
$hasOnline = $providers !== [];
$hasAnyMethod = $hasOnline || $bankReady;
?>
<div class="os-page-head">
    <div>
        <h1 class="os-page-title">Add funds</h1>
        <p class="os-page-sub">Top up your prepaid balance with PayPal, Stripe, or bank transfer</p>
    </div>
    <a class="btn btn-outline-secondary btn-sm" href="<?= e(url('/payments')) ?>">Payment history</a>
</div>

<?php foreach ($errors as $err): ?><div class="alert alert-danger py-2"><?= e($err) ?></div><?php endforeach; ?>

<?php if (!$hasCustomer): ?>
    <div class="os-panel"><div class="os-empty"><div class="os-empty-title">No customer account</div><div>Online payments require a customer login.</div></div></div>
<?php elseif (!$hasAnyMethod): ?>
    <div class="os-panel"><div class="os-empty">
        <div class="os-empty-title">Payments unavailable</div>
        <div>No payment methods are enabled. Ask your administrator to configure PayPal, Stripe, or bank details under Settings → Payments, or redeem a voucher.</div>
        <a class="btn btn-outline-primary btn-sm mt-3" href="<?= e(url('/billing/redeem-voucher')) ?>">Redeem voucher</a>
    </div></div>
<?php else: ?>
    <?php if ($balance !== null): ?>
        <p class="mb-3">Current balance: <strong class="os-mono"><?= e(fmt_money($balance, 2)) ?></strong> <?= e((string) $currency) ?></p>
    <?php endif; ?>

    <?php if ($hasOnline): ?>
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

    <?php if ($bankReady): ?>
    <div class="os-panel col-12 col-lg-8 p-3 p-md-4 mb-4">
        <h2 class="h6 fw-semibold mb-2"><i class="bi bi-bank me-1"></i>Bank transfer</h2>
        <p class="small text-muted mb-3">Transfer funds using one of the accounts below, then share a payment screenshot with support so your balance can be credited.</p>
        <div class="row g-3">
            <?php foreach ($bankAccounts as $ba): ?>
                <?php
                $typeLabel = ((string) ($ba['account_type'] ?? '') === 'local') ? 'Local' : 'International';
                $acct = trim((string) ($ba['account_number'] ?? ''));
                $iban = trim((string) ($ba['iban'] ?? ''));
                ?>
                <div class="col-12 col-md-6">
                    <div class="border rounded p-3 h-100">
                        <div class="fw-semibold"><?= e((string) $ba['title']) ?></div>
                        <div class="small text-muted mb-2"><?= e($typeLabel) ?> · <?= e((string) $ba['bank_name']) ?></div>
                        <?php if ($acct !== ''): ?>
                            <div class="small">Account number</div>
                            <div class="os-mono mb-2"><?= e($acct) ?></div>
                        <?php endif; ?>
                        <?php if ($iban !== ''): ?>
                            <div class="small">IBAN</div>
                            <div class="os-mono"><?= e($iban) ?></div>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
    <?php endif; ?>
<?php endif; ?>
