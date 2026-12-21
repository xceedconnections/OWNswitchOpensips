<?php
/**
 * @var array<string,mixed> $did
 * @var string $balance
 * @var bool $canPay
 * @var int $retentionDays
 * @var string $rent
 * @var string $total
 * @var string $expiresAt
 */

$type = ((string) ($did['number_type'] ?? 'local')) === 'tollfree' ? 'Toll-free' : 'Local / DID';
$cap = (string) ($did['capability'] ?? 'calls');
$kyc = (int) ($did['kyc_required'] ?? 0) === 1;
$setup = fmt_money((string) $did['setup_fee'], 2);
$monthly = fmt_money((string) $did['monthly_fee'], 2);
$rentShow = fmt_money($rent, 2);
$totalShow = fmt_money($total, 2);
$months = rtrim(rtrim(bcdiv((string) $retentionDays, '30', 2), '0'), '.');
$minute = fmt_money((string) $did['per_minute'], 2);
$back = url('/buy-numbers/' . (int) $did['country_id']);
$callBadge = $cap === 'texts' ? 'No incoming calls' : 'Incoming calls';
$textBadge = match ($cap) {
    'both' => 'Calls and texting',
    'texts' => 'Texting only',
    default => 'No texts',
};
?>
<div class="os-did-buy-scrim">
    <div class="os-did-buy-dialog" role="dialog" aria-labelledby="did-buy-title">
        <div class="os-did-buy-head">
            <div>
                <h1 class="os-page-title" id="did-buy-title">Buy number</h1>
                <p class="os-page-sub">Check the number and what you pay, then confirm.</p>
            </div>
            <a class="os-did-buy-close" href="<?= e($back) ?>" aria-label="Close">&times;</a>
        </div>

        <div class="os-did-buy-number">
            <div class="os-did-buy-digits"><?= e((string) $did['number_e164']) ?></div>
            <div class="os-did-buy-meta"><?= e($type) ?> · <?= e((string) $did['country']) ?></div>
            <div class="os-did-buy-badges">
                <span class="os-did-pill<?= $cap === 'texts' ? '' : ' os-did-pill--ok' ?>"><?= e($callBadge) ?></span>
                <span class="os-did-pill"><?= e($textBadge) ?></span>
                <span class="os-did-pill<?= $kyc ? ' os-did-pill--warn' : ' os-did-pill--ok' ?>"><?= $kyc ? 'ID needed' : 'No ID needed' ?></span>
            </div>
        </div>

        <h2 class="os-did-buy-label">Pay now</h2>
        <div class="os-did-buy-card">
            <div class="os-did-buy-row">
                <div><strong>Setup fee</strong><span>One time</span></div>
                <strong><?= e($setup) ?> USD</strong>
            </div>
            <div class="os-did-buy-row">
                <div><strong>DID rent</strong><span><?= (int) $retentionDays ?> days<?= $months !== '' ? ' · ' . e($months) . ' month' . ($months === '1' ? '' : 's') : '' ?></span></div>
                <strong><?= e($rentShow) ?> USD</strong>
            </div>
            <div class="os-did-buy-row os-did-buy-row--total">
                <strong>Total today</strong>
                <strong><?= e($totalShow) ?> USD</strong>
            </div>
        </div>

        <h2 class="os-did-buy-label">After you buy</h2>
        <div class="os-did-buy-card">
            <div class="os-did-buy-row">
                <div><strong>Expires</strong><span>Renew from 7 days before this time. Setup is not charged again.</span></div>
                <strong><?= e(fmt_local($expiresAt)) ?></strong>
            </div>
            <div class="os-did-buy-row">
                <div><strong>Monthly rate</strong><span>Used to price the <?= (int) $retentionDays ?>-day rent</span></div>
                <strong><?= e($monthly) ?> USD <span class="os-did-buy-unit">/month</span></strong>
            </div>
            <div class="os-did-buy-row">
                <div><strong>Incoming calls</strong><span>Per minute, from your balance</span></div>
                <strong><?= e($minute) ?> USD<span class="os-did-buy-unit">/min</span></strong>
            </div>
            <div class="os-did-buy-row">
                <div><strong>Ready</strong></div>
                <span>Active as soon as you pay.</span>
            </div>
        </div>

        <h2 class="os-did-buy-label">Your balance</h2>
        <div class="os-did-buy-card">
            <div class="os-did-buy-row">
                <span>Balance now</span>
                <strong><?= e(fmt_money($balance, 2)) ?> USD</strong>
            </div>
        </div>
        <p class="os-did-buy-note"><?= e($totalShow) ?> USD is taken from your balance now: setup once, plus rent for <?= (int) $retentionDays ?> days.</p>
        <?php if (!$canPay): ?>
            <p class="os-did-buy-short">Not enough balance to buy this number. <a href="<?= e(url('/payments/add-funds')) ?>">Add funds</a>.</p>
        <?php endif; ?>

        <div class="os-did-buy-actions">
            <a class="btn btn-outline-secondary" href="<?= e($back) ?>">Cancel</a>
            <?php if ($canPay): ?>
                <form method="post" action="<?= e(url('/buy-numbers/buy')) ?>">
                    <?= csrf_field() ?>
                    <input type="hidden" name="did_id" value="<?= (int) $did['id'] ?>">
                    <button class="btn btn-light os-did-pay" type="submit">Pay <?= e($totalShow) ?> USD</button>
                </form>
            <?php else: ?>
                <a class="btn btn-light os-did-pay" href="<?= e(url('/payments/add-funds')) ?>">Add funds</a>
            <?php endif; ?>
        </div>
    </div>
</div>
