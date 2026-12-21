<?php
/**
 * @var array<string,mixed> $country
 * @var list<array<string,mixed>> $numbers
 * @var string $q @var ?string $balance @var bool $canBuy
 */
?>
<div class="os-page-head">
    <div>
        <a class="os-did-back" href="<?= e(url('/buy-numbers')) ?>">Back to countries</a>
        <h1 class="os-page-title"><?= e((string) $country['name']) ?> numbers</h1>
        <p class="os-page-sub">Buy a number from your account balance. Setup and the first month are charged now.</p>
    </div>
    <?php if ($balance !== null): ?>
        <div class="os-balance-chip"><span class="os-balance-label">Balance</span> <strong class="os-mono"><?= e(fmt_money($balance, 2)) ?> USD</strong></div>
    <?php endif; ?>
</div>

<div class="os-did-kpis">
    <div><span>Available</span><strong><?= count($numbers) ?></strong></div>
    <div><span>Balance</span><strong><?= $balance !== null ? e(fmt_money($balance, 2)) . ' USD' : '—' ?></strong></div>
</div>

<form method="get" action="<?= e(url('/buy-numbers/' . (int) $country['id'])) ?>" class="os-did-filters">
    <input class="form-control" type="search" name="q" value="<?= e($q) ?>" placeholder="Search number">
    <button class="btn btn-outline-secondary" type="submit">Search</button>
</form>

<div class="os-table-wrap os-list-card">
    <?php if ($numbers === []): ?>
        <div class="os-empty"><div class="os-empty-title">No numbers available in this country</div></div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table table-sm align-middle mb-0">
                <thead>
                    <tr>
                        <th>Number</th>
                        <th>Country</th>
                        <th>Setup</th>
                        <th>Monthly</th>
                        <th>Per minute</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($numbers as $n): ?>
                    <tr>
                        <td class="os-mono"><?= e((string) $n['number_e164']) ?></td>
                        <td><?= e((string) $n['country']) ?></td>
                        <td><?= e(fmt_money((string) $n['setup_fee'], 2)) ?> USD</td>
                        <td><?= e(fmt_money((string) $n['monthly_fee'], 2)) ?> USD</td>
                        <td><?= e(fmt_money((string) $n['per_minute'], 4)) ?> USD/min</td>
                        <td>
                            <?php if ($canBuy): ?>
                                <form method="post" action="<?= e(url('/buy-numbers/buy')) ?>">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="did_id" value="<?= (int) $n['id'] ?>">
                                    <button class="btn btn-primary btn-sm" type="submit">Buy</button>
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
