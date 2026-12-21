<?php
/**
 * @var list<array<string,mixed>> $countries
 * @var string $q @var ?string $balance @var bool $canBuy
 */
?>
<div class="os-page-head">
    <div>
        <h1 class="os-page-title">Buy Numbers</h1>
        <p class="os-page-sub">Pick a country to see its numbers and prices.</p>
    </div>
    <?php if ($balance !== null): ?>
        <div class="os-balance-chip"><span class="os-balance-label">Balance</span> <strong class="os-mono"><?= e(fmt_money($balance, 2)) ?> USD</strong></div>
    <?php endif; ?>
</div>

<form method="get" action="<?= e(url('/buy-numbers')) ?>" class="os-did-filters">
    <input class="form-control" type="search" name="q" value="<?= e($q) ?>" placeholder="Search country or code, e.g. Israel or +972">
    <button class="btn btn-outline-secondary" type="submit">Search</button>
</form>

<?php if ($countries === []): ?>
    <div class="os-empty"><div class="os-empty-title">No numbers are available yet</div><div>Countries appear here after numbers are added.</div></div>
<?php else: ?>
    <div class="os-did-country-grid">
        <?php foreach ($countries as $c): ?>
            <a class="os-did-country-card" href="<?= e(url('/buy-numbers/' . (int) $c['id'])) ?>">
                <div class="os-did-country-top">
                    <strong><?= e((string) $c['name']) ?></strong>
                    <?php if (!empty($c['dial_code'])): ?><span>+<?= e((string) $c['dial_code']) ?></span><?php endif; ?>
                </div>
                <div class="os-did-country-price">From <?= e(fmt_money((string) $c['from_monthly'], 2)) ?> USD a month</div>
                <div class="os-did-country-meta"><?= (int) $c['available_count'] ?> available</div>
                <span class="os-did-ready">Ready now</span>
            </a>
        <?php endforeach; ?>
    </div>
<?php endif; ?>
<?php if (!$canBuy): ?>
    <p class="text-muted mt-3">Customer accounts buy numbers from this page. Prices shown are the selling rates.</p>
<?php endif; ?>
