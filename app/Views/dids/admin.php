<?php
/**
 * @var list<array<string,mixed>> $rows
 * @var list<array{id:int,name:string,dial_code:?string}> $countries
 * @var list<array<string,mixed>> $providers
 * @var string $q @var string $country @var string $status @var bool $canWrite
 */
$money = static function (mixed $v, int $scale = 4): string {
    return fmt_money((string) ($v ?? '0'), $scale);
};
?>
<div class="os-page-head">
    <div>
        <h1 class="os-page-title">DIDs</h1>
        <p class="os-page-sub">Add numbers in bulk, keep buy and sell prices, and reuse a country once it has been entered.</p>
    </div>
</div>

<?php if ($canWrite): ?>
<form method="post" action="<?= e(url('/dids/bulk-add')) ?>" class="os-panel os-did-admin-card">
    <?= csrf_field() ?>
    <h2 class="h6 mb-3">Add DIDs</h2>
    <div class="row g-2">
        <div class="col-md-4">
            <label class="form-label" for="did_country">Country</label>
            <input class="form-control" id="did_country" name="country" list="did-country-list" data-did-country data-did-country-url="<?= e(url('/dids/countries')) ?>" required maxlength="80" autocomplete="off" placeholder="Type U for United States">
            <datalist id="did-country-list">
                <?php foreach ($countries as $c): ?>
                    <option value="<?= e($c['name']) ?>"></option>
                <?php endforeach; ?>
            </datalist>
        </div>
        <div class="col-md-2">
            <label class="form-label" for="did_dial">Country code</label>
            <input class="form-control" id="did_dial" name="dial_code" maxlength="8" placeholder="1" autocomplete="off">
        </div>
        <div class="col-md-3">
            <label class="form-label" for="did_provider">DID provider</label>
            <select class="form-select" id="did_provider" name="did_provider_id">
                <option value="">Optional</option>
                <?php foreach ($providers as $p): ?>
                    <option value="<?= (int) $p['id'] ?>"><?= e((string) $p['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-md-3">
            <label class="form-label" for="did_currency">Currency</label>
            <input class="form-control" id="did_currency" name="currency" value="USD" maxlength="3">
        </div>
        <div class="col-md-3">
            <label class="form-label" for="did_type">Type</label>
            <select class="form-select" id="did_type" name="number_type" required>
                <option value="local">Local / DID</option>
                <option value="tollfree">Toll-free</option>
            </select>
        </div>
        <div class="col-md-3">
            <label class="form-label" for="did_cap">Calls / texting</label>
            <select class="form-select" id="did_cap" name="capability" required>
                <option value="calls">Calls only</option>
                <option value="both">Calls and texting</option>
                <option value="texts">Texting only</option>
            </select>
        </div>
        <div class="col-md-3">
            <label class="form-label" for="did_kyc">KYC</label>
            <select class="form-select" id="did_kyc" name="kyc_required" required>
                <option value="0">Not required</option>
                <option value="1">Required</option>
            </select>
        </div>
        <div class="col-md-2"><label class="form-label" for="buy_setup">Buy setup</label><input class="form-control" id="buy_setup" name="buy_setup" value="0" inputmode="decimal"></div>
        <div class="col-md-2"><label class="form-label" for="buy_monthly">Buy monthly</label><input class="form-control" id="buy_monthly" name="buy_monthly" value="0" inputmode="decimal"></div>
        <div class="col-md-2"><label class="form-label" for="buy_minute">Buy per minute</label><input class="form-control" id="buy_minute" name="buy_per_minute" value="0" inputmode="decimal"></div>
        <div class="col-md-2"><label class="form-label" for="sell_setup">Sell setup</label><input class="form-control" id="sell_setup" name="setup_fee" value="0" inputmode="decimal"></div>
        <div class="col-md-2"><label class="form-label" for="sell_monthly">Sell monthly</label><input class="form-control" id="sell_monthly" name="monthly_fee" value="0" inputmode="decimal"></div>
        <div class="col-md-2"><label class="form-label" for="sell_minute">Sell per minute</label><input class="form-control" id="sell_minute" name="per_minute" value="0" inputmode="decimal"></div>
        <div class="col-md-2"><label class="form-label" for="did_retention">DID retention (days)</label><input class="form-control" id="did_retention" name="retention_days" value="30" inputmode="numeric" required></div>
        <div class="col-12">
            <label class="form-label" for="did_numbers">Numbers</label>
            <textarea class="form-control os-mono" id="did_numbers" name="numbers" rows="4" required placeholder="One number per line"></textarea>
        </div>
    </div>
    <button class="btn btn-primary mt-3" type="submit">Add DIDs</button>
</form>
<?php endif; ?>

<form method="get" action="<?= e(url('/dids')) ?>" class="os-did-filters">
    <input class="form-control" type="search" name="q" value="<?= e($q) ?>" placeholder="Search number or country">
    <select class="form-select" name="country">
        <option value="">All countries</option>
        <?php foreach ($countries as $c): ?>
            <option value="<?= e($c['name']) ?>"<?= $country === $c['name'] ? ' selected' : '' ?>><?= e($c['name']) ?></option>
        <?php endforeach; ?>
    </select>
    <select class="form-select" name="status">
        <option value="">All statuses</option>
        <?php foreach (['available' => 'Available', 'assigned' => 'Assigned', 'reserved' => 'Reserved', 'disabled' => 'Disabled'] as $k => $label): ?>
            <option value="<?= e($k) ?>"<?= $status === $k ? ' selected' : '' ?>><?= e($label) ?></option>
        <?php endforeach; ?>
    </select>
    <button class="btn btn-outline-secondary" type="submit">Filter</button>
</form>

<?php if ($canWrite): ?>
<form method="post" action="<?= e(url('/dids/bulk-update')) ?>" id="did-bulk-form" class="os-panel os-did-admin-card">
    <?= csrf_field() ?>
    <div class="os-did-bulk-bar">
        <strong>Bulk edit selected</strong>
        <input class="form-control" name="country" data-did-country data-did-country-url="<?= e(url('/dids/countries')) ?>" maxlength="80" placeholder="Country" autocomplete="off">
        <input class="form-control" name="buy_monthly" placeholder="Buy monthly" inputmode="decimal">
        <input class="form-control" name="monthly_fee" placeholder="Sell monthly" inputmode="decimal">
        <input class="form-control" name="buy_setup" placeholder="Buy setup" inputmode="decimal">
        <input class="form-control" name="setup_fee" placeholder="Sell setup" inputmode="decimal">
        <input class="form-control" name="buy_per_minute" placeholder="Buy / min" inputmode="decimal">
        <input class="form-control" name="per_minute" placeholder="Sell / min" inputmode="decimal">
        <input class="form-control" name="retention_days" placeholder="Retention days" inputmode="numeric">
        <select class="form-select" name="number_type">
            <option value="">Type</option>
            <option value="local">Local / DID</option>
            <option value="tollfree">Toll-free</option>
        </select>
        <select class="form-select" name="capability">
            <option value="">Calls / texting</option>
            <option value="calls">Calls only</option>
            <option value="both">Calls and texting</option>
            <option value="texts">Texting only</option>
        </select>
        <select class="form-select" name="kyc_required">
            <option value="">KYC</option>
            <option value="0">Not required</option>
            <option value="1">Required</option>
        </select>
        <select class="form-select" name="status">
            <option value="">Status</option>
            <option value="available">Available</option>
            <option value="reserved">Reserved</option>
            <option value="disabled">Disabled</option>
        </select>
        <button class="btn btn-outline-primary" type="submit">Update selected</button>
        <button class="btn btn-outline-danger" type="submit" formaction="<?= e(url('/dids/bulk-delete')) ?>" data-confirm="Delete selected DIDs that are not assigned?">Delete selected</button>
    </div>
<?php endif; ?>

<div class="os-table-wrap os-list-card">
    <?php if ($rows === []): ?>
        <div class="os-empty"><div class="os-empty-title">No DIDs found</div></div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table table-sm align-middle mb-0">
                <thead>
                    <tr>
                        <?php if ($canWrite): ?><th><input type="checkbox" data-did-check-all aria-label="Select all"></th><?php endif; ?>
                        <th>Number</th>
                        <th>Country</th>
                        <th>Type</th>
                        <th>Calls / texting</th>
                        <th>KYC</th>
                        <th>Provider</th>
                        <th>Buy setup</th>
                        <th>Buy monthly</th>
                        <th>Buy / min</th>
                        <th>Sell setup</th>
                        <th>Sell monthly</th>
                        <th>Sell / min</th>
                        <th>Retention</th>
                        <th>Status</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($rows as $row): ?>
                    <tr>
                        <?php if ($canWrite): ?>
                            <td><input type="checkbox" name="ids[]" value="<?= (int) $row['id'] ?>" form="did-bulk-form"></td>
                        <?php endif; ?>
                        <td class="os-mono"><?= e((string) $row['number_e164']) ?></td>
                        <td><?= e((string) ($row['country'] ?: '—')) ?></td>
                        <td><?= ((string) ($row['number_type'] ?? 'local')) === 'tollfree' ? 'Toll-free' : 'Local / DID' ?></td>
                        <td><?php
                            $cap = (string) ($row['capability'] ?? 'calls');
                            echo e($cap === 'both' ? 'Calls and texting' : ($cap === 'texts' ? 'Texting only' : 'Calls only'));
                        ?></td>
                        <td><?= ((int) ($row['kyc_required'] ?? 0) === 1) ? 'Required' : 'Not required' ?></td>
                        <td><?= e((string) ($row['provider_name'] ?: '—')) ?></td>
                        <td><?= e($money($row['buy_setup'] ?? 0)) ?></td>
                        <td><?= e($money($row['buy_monthly'] ?? 0)) ?></td>
                        <td><?= e($money($row['buy_per_minute'] ?? 0, 6)) ?></td>
                        <td><?= e($money($row['setup_fee'] ?? 0)) ?></td>
                        <td><?= e($money($row['monthly_fee'] ?? 0)) ?></td>
                        <td><?= e($money($row['per_minute'] ?? 0, 6)) ?></td>
                        <td><?= (int) ($row['retention_days'] ?? 30) ?> days</td>
                        <td><?= e((string) $row['status']) ?></td>
                        <td><a href="<?= e(url('/dids/' . (int) $row['id'] . '/edit')) ?>">Edit</a></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>
<?php if ($canWrite): ?>
</form>
<?php endif; ?>
