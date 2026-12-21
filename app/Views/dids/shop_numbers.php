<?php
/**
 * @var array<string,mixed> $country
 * @var list<array<string,mixed>> $numbers
 * @var string $q
 * @var bool $textOnly
 * @var int $availableCount
 * @var int $textCount
 * @var ?string $balance
 * @var bool $canBuy
 */
$typeLabel = static function (string $type): string {
    return $type === 'tollfree' ? 'Toll-free' : 'Local / DID';
};
$capLabel = static function (string $cap): string {
    return match ($cap) {
        'both' => 'Calls and texting',
        'texts' => 'Texting only',
        default => 'Calls only',
    };
};
$countryId = (int) $country['id'];
$listUrl = url('/buy-numbers/' . $countryId);
?>
<div class="os-page-head">
    <div>
        <a class="os-did-back" href="<?= e(url('/buy-numbers')) ?>">Back to countries</a>
        <h1 class="os-page-title"><?= e((string) $country['name']) ?> numbers</h1>
        <p class="os-page-sub">Browse available DID and toll-free numbers and buy in one click.</p>
    </div>
    <a class="btn btn-outline-secondary" href="<?= e(url('/did-connections')) ?>">My numbers</a>
</div>

<div class="os-did-kpis">
    <div><span>Available</span><strong><?= (int) $availableCount ?></strong></div>
    <div><span>Can text</span><strong><?= (int) $textCount ?></strong></div>
    <div><span>Balance</span><strong><?= $balance !== null ? e(fmt_money($balance, 2)) . ' USD' : '—' ?></strong></div>
</div>

<form method="get" action="<?= e($listUrl) ?>" class="os-did-shop-bar">
    <label class="os-did-search">
        <i class="bi bi-search" aria-hidden="true"></i>
        <input class="form-control" type="search" name="q" value="<?= e($q) ?>" placeholder="Search number / city...">
    </label>
    <label class="os-did-text-only">
        <input class="form-check-input" type="checkbox" name="text" value="1"<?= $textOnly ? ' checked' : '' ?>>
        Only numbers that can text
    </label>
    <div class="os-did-shop-tools">
        <a class="btn btn-outline-secondary btn-sm" href="<?= e($listUrl) ?>"><i class="bi bi-arrow-clockwise"></i> Refresh</a>
        <details class="os-did-columns">
            <summary class="btn btn-outline-secondary btn-sm"><i class="bi bi-layout-three-columns"></i> Columns</summary>
            <div class="os-did-columns-menu">
                <?php foreach ([
                    'type' => 'Type',
                    'country' => 'Country',
                    'setup' => 'Setup',
                    'monthly' => 'Monthly',
                    'minute' => 'Per minute',
                    'texting' => 'Texting',
                    'kyc' => 'KYC',
                    'delivery' => 'Delivery',
                ] as $col => $label): ?>
                    <label><input type="checkbox" data-did-col-toggle="<?= e($col) ?>" checked> <?= e($label) ?></label>
                <?php endforeach; ?>
            </div>
        </details>
        <button class="btn btn-outline-secondary btn-sm" type="submit">Search</button>
    </div>
</form>

<div class="os-table-wrap os-list-card">
    <?php if ($numbers === []): ?>
        <div class="os-empty"><div class="os-empty-title">No numbers available in this country</div></div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table table-sm align-middle mb-0 os-did-shop-table" data-did-shop-table>
                <thead>
                    <tr>
                        <th>Number</th>
                        <th data-did-col="type">Type</th>
                        <th data-did-col="country">Country</th>
                        <th data-did-col="setup">Setup</th>
                        <th data-did-col="monthly">Monthly</th>
                        <th data-did-col="minute">Per minute</th>
                        <th data-did-col="texting">Texting</th>
                        <th data-did-col="kyc">KYC</th>
                        <th data-did-col="delivery">Delivery</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($numbers as $n): ?>
                    <?php
                    $cap = (string) ($n['capability'] ?? 'calls');
                    $kyc = (int) ($n['kyc_required'] ?? 0) === 1;
                    ?>
                    <tr>
                        <td class="os-mono os-did-num"><?= e((string) $n['number_e164']) ?></td>
                        <td data-did-col="type"><?= e($typeLabel((string) ($n['number_type'] ?? 'local'))) ?></td>
                        <td data-did-col="country"><?= e((string) $n['country']) ?></td>
                        <td data-did-col="setup"><?= e(fmt_money((string) $n['setup_fee'], 2)) ?> USD</td>
                        <td data-did-col="monthly"><?= e(fmt_money((string) $n['monthly_fee'], 2)) ?> USD</td>
                        <td data-did-col="minute"><?= e(fmt_money((string) $n['per_minute'], 2)) ?> USD/min</td>
                        <td data-did-col="texting" class="<?= $cap === 'calls' ? 'text-muted' : '' ?>"><?= e($capLabel($cap)) ?></td>
                        <td data-did-col="kyc"><span class="os-did-pill<?= $kyc ? ' os-did-pill--warn' : ' os-did-pill--ok' ?>"><?= $kyc ? 'Required' : 'Not required' ?></span></td>
                        <td data-did-col="delivery"><span class="os-did-pill os-did-pill--ok">Ready now</span></td>
                        <td class="text-end">
                            <?php if ($canBuy): ?>
                                <a class="btn btn-light btn-sm os-did-buy" href="<?= e(url('/buy-numbers/confirm/' . (int) $n['id'])) ?>">Buy</a>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <div class="os-did-shop-foot">1 – <?= count($numbers) ?> of <?= count($numbers) ?></div>
    <?php endif; ?>
</div>
<?php if (!$canBuy): ?>
    <p class="text-muted mt-3">Customer accounts buy numbers from this page. Prices shown are the selling rates.</p>
<?php endif; ?>
