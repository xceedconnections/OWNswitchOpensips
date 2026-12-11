<?php
/** @var array $customers @var array $providers @var array $values @var list<string> $errors @var bool $refillEmailsEnabled
 *  @var list<array<string,mixed>> $bankAccounts */
$refillEmailsEnabled = !empty($refillEmailsEnabled);
$sendEmail = (($values['send_email'] ?? '0') === '1');
$target = (($values['target'] ?? 'customer') === 'provider') ? 'provider' : 'customer';
$providers = is_array($providers ?? null) ? $providers : [];
$customers = is_array($customers ?? null) ? $customers : [];
$bankAccounts = is_array($bankAccounts ?? null) ? $bankAccounts : [];
$isProvider = $target === 'provider';
$method = (string) ($values['method'] ?? 'bank');
$bankAccountId = (string) ($values['bank_account_id'] ?? '');
?>
<div class="os-list-suite" data-list-base="/billing/refill" data-list-tone="billing">
<div class="os-page-head os-list-head">
    <div class="os-list-head-main">
        <span class="os-list-glyph" aria-hidden="true"><i class="bi bi-wallet2"></i></span>
        <div>
            <h1 class="os-page-title">Refills</h1>
            <p class="os-page-sub">Posts an append-only ledger entry — mistakes are fixed with a reversal</p>
        </div>
    </div>
</div>
<?php foreach ($errors as $err): ?><div class="alert alert-danger py-2"><?= e($err) ?></div><?php endforeach; ?>
<?php if ($customers === [] && $providers === []): ?>
    <div class="os-panel p-3"><div class="os-empty os-list-empty"><div class="os-list-empty-icon" aria-hidden="true"><i class="bi bi-wallet2"></i></div><div class="os-empty-title">Nothing to refill</div><div>Create a user or provider first.</div></div></div>
<?php else: ?>

<div class="os-refill-layout">
<div class="os-panel os-refill-side p-3 p-md-4 mb-3 mb-lg-0">
    <div class="os-refill-side-kicker">Step 1</div>
    <label class="form-label fw-semibold" for="refill-target">Refill type</label>
    <select class="form-select" id="refill-target" form="refill-form" name="target" data-refill-target>
        <option value="customer"<?= !$isProvider ? ' selected' : '' ?>>Refill customer</option>
        <option value="provider"<?= $isProvider ? ' selected' : '' ?>>Refill provider</option>
    </select>
    <div class="form-text<?= $isProvider ? ' d-none' : '' ?>" data-refill-hint="customer">Shows users only. Credits the customer ledger balance.</div>
    <div class="form-text<?= $isProvider ? '' : ' d-none' ?>" data-refill-hint="provider">Shows providers only. Provider balance is buy-side; zero/negative never blocks trunks.</div>
    <ul class="os-refill-tips">
        <li>Ledger entries are append-only.</li>
        <li>Use Adjustment for corrections (+/−).</li>
        <li>Bank method can attach a configured account.</li>
    </ul>
</div>

<form method="post" action="<?= e(url('/billing/refill')) ?>" class="os-panel os-refill-form p-3 p-md-4" id="refill-form"
      data-refill-form
      data-refill-emails="<?= $refillEmailsEnabled ? '1' : '0' ?>"
      novalidate>
    <?= csrf_field() ?>
    <input type="hidden" name="nonce" value="<?= e(bin2hex(random_bytes(8))) ?>">
    <?php /* target is posted via the select above (form="refill-form") */ ?>
    <div class="os-refill-side-kicker">Step 2</div>
    <h2 class="os-refill-form-title">Post ledger entry</h2>

    <div class="mb-3<?= $isProvider ? ' d-none' : '' ?>" data-refill-pane="customer">
        <label class="form-label fw-semibold" for="customer_id">User <span class="text-danger">*</span></label>
        <select class="form-select" id="customer_id" name="customer_id" data-refill-customer<?= $isProvider ? ' disabled' : ' required' ?>>
            <option value="">— select user —</option>
            <?php foreach ($customers as $id => $n): ?>
                <option value="<?= e((string) $id) ?>"<?= (string) ($values['customer_id'] ?? '') === (string) $id ? ' selected' : '' ?>><?= e($n) ?></option>
            <?php endforeach; ?>
        </select>
        <?php if ($customers === []): ?>
            <div class="form-text text-danger">No users available. Create one under Clients → Users.</div>
        <?php endif; ?>
    </div>

    <div class="mb-3<?= $isProvider ? '' : ' d-none' ?>" data-refill-pane="provider">
        <label class="form-label fw-semibold" for="carrier_id">Provider</label>
        <select class="form-select" id="carrier_id" name="carrier_id" data-refill-provider<?= $isProvider ? ' required' : ' disabled' ?>>
            <option value="">— select provider —</option>
            <?php foreach ($providers as $id => $n): ?>
                <option value="<?= e((string) $id) ?>"<?= (string) ($values['carrier_id'] ?? '') === (string) $id ? ' selected' : '' ?>><?= e($n) ?></option>
            <?php endforeach; ?>
        </select>
        <?php if ($providers === []): ?>
            <div class="form-text text-danger">No providers available. Create one under Routes → Providers.</div>
        <?php endif; ?>
    </div>

    <div class="mb-3">
        <label class="form-label fw-semibold" for="type">Type</label>
        <select class="form-select" id="type" name="type">
            <option value="topup"<?= ($values['type'] ?? '') === 'topup' ? ' selected' : '' ?>>Top-up (credit)</option>
            <option value="adjustment"<?= ($values['type'] ?? '') === 'adjustment' ? ' selected' : '' ?>>Adjustment (+/-)</option>
            <option value="refund"<?= ($values['type'] ?? '') === 'refund' ? ' selected' : '' ?>>Refund (debit)</option>
        </select>
    </div>
    <div class="row g-3 mb-3">
        <div class="col-12 col-md-6">
            <label class="form-label fw-semibold" for="amount">Amount <span class="text-danger">*</span></label>
            <input class="form-control" id="amount" name="amount" value="<?= e((string) ($values['amount'] ?? '')) ?>" inputmode="decimal" maxlength="20" required>
            <div class="form-text">Positive decimal, up to 6 places. Adjustments may be negative.</div>
        </div>
        <div class="col-12 col-md-6">
            <label class="form-label fw-semibold" for="method">Method</label>
            <select class="form-select" id="method" name="method" data-refill-method>
                <?php foreach (['bank' => 'Bank transfer', 'cash' => 'Cash', 'card' => 'Card', 'wallet' => 'Wallet', 'other' => 'Other'] as $k => $l): ?>
                    <option value="<?= e($k) ?>"<?= $method === $k ? ' selected' : '' ?>><?= e($l) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-12 col-md-6">
            <label class="form-label fw-semibold" for="reference">Reference</label>
            <input class="form-control" type="text" id="reference" name="reference" value="<?= e((string) ($values['reference'] ?? '')) ?>" maxlength="190" placeholder="Cheque / txn id">
        </div>
        <div class="col-12 col-md-6<?= $method === 'bank' && $bankAccounts !== [] ? '' : ' d-none' ?>" data-refill-bank-wrap>
            <label class="form-label fw-semibold" for="bank_account_id">Bank account</label>
            <select class="form-select" id="bank_account_id" name="bank_account_id" data-refill-bank>
                <option value="">— select bank —</option>
                <?php foreach ($bankAccounts as $ba): ?>
                    <?php
                    $bid = (string) $ba['id'];
                    $label = \Ownswitch\Services\Payments\BankAccountService::label($ba);
                    if (empty($ba['enabled'])) {
                        $label .= ' (disabled)';
                    }
                    ?>
                    <option value="<?= e($bid) ?>"<?= $bankAccountId === $bid ? ' selected' : '' ?>><?= e($label) ?></option>
                <?php endforeach; ?>
            </select>
            <div class="form-text">Configured under Settings → Payments → Bank.</div>
        </div>
        <div class="col-12">
            <label class="form-label fw-semibold" for="description">Description</label>
            <input class="form-control" type="text" id="description" name="description" value="<?= e((string) ($values['description'] ?? '')) ?>" maxlength="200" placeholder="Optional note">
        </div>
    </div>
    <div class="mb-3<?= $isProvider ? ' d-none' : '' ?>" id="refill-pane-email" data-refill-pane-email>
        <div class="form-check">
            <input class="form-check-input" type="checkbox" id="send_email" name="send_email" value="1" data-refill-email<?= $sendEmail ? ' checked' : '' ?><?= ($refillEmailsEnabled && !$isProvider) ? '' : ' disabled' ?>>
            <label class="form-check-label" for="send_email">Send email upon refill</label>
        </div>
        <?php if ($refillEmailsEnabled): ?>
            <div class="form-text">Sends only if the user has a valid email address and has not opted out on My profile.</div>
        <?php else: ?>
            <div class="form-text">Enable SMTP and “Allow refill emails” under Settings → Email first.</div>
        <?php endif; ?>
    </div>
    <button class="btn btn-primary" type="submit" data-once><i class="bi bi-wallet2 me-1"></i>Post entry</button>
</form>
</div>
<?php endif; ?>
</div>
