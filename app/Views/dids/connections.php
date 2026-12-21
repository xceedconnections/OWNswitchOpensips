<?php
/**
 * @var list<array<string,mixed>> $rows
 * @var ?array<string,mixed> $setup
 * @var list<array{id:int,username:string}> $sipChoices
 * @var bool $isCustomer
 */
?>
<div class="os-page-head">
    <div>
        <h1 class="os-page-title">Did Connections</h1>
        <p class="os-page-sub">Redirect a purchased number to an IP, or register it with a SIP username and password.</p>
    </div>
</div>

<?php if ($setup !== null): ?>
<form method="post" action="<?= e(url('/did-connections/' . (int) $setup['id'])) ?>" class="os-panel os-did-admin-card">
    <?= csrf_field() ?>
    <h2 class="h6">Connect <?= e((string) $setup['number_e164']) ?></h2>
    <div class="os-did-mode">
        <label><input type="radio" name="mode" value="ip" checked data-did-mode> Redirect to IP</label>
        <label><input type="radio" name="mode" value="register" data-did-mode> SIP username and password</label>
        <?php if ($sipChoices !== []): ?>
            <label><input type="radio" name="mode" value="existing" data-did-mode> Use an existing SIP user</label>
        <?php endif; ?>
    </div>
    <div class="row g-2" data-did-panel="ip">
        <div class="col-md-4">
            <label class="form-label" for="did_ip">IP address</label>
            <input class="form-control" id="did_ip" name="ip" placeholder="203.0.113.10" autocomplete="off">
        </div>
        <div class="col-md-2">
            <label class="form-label" for="did_port">Port</label>
            <input class="form-control" id="did_port" name="port" value="5060" inputmode="numeric">
        </div>
    </div>
    <div class="row g-2" data-did-panel="register" hidden>
        <div class="col-md-4">
            <label class="form-label" for="did_user">SIP username</label>
            <input class="form-control" id="did_user" name="username" placeholder="Leave blank to create one" autocomplete="off">
        </div>
        <div class="col-md-4">
            <label class="form-label" for="did_pass">SIP password</label>
            <input class="form-control" id="did_pass" name="password" placeholder="Leave blank to generate" autocomplete="new-password">
        </div>
    </div>
    <?php if ($sipChoices !== []): ?>
    <div class="row g-2" data-did-panel="existing" hidden>
        <div class="col-md-4">
            <label class="form-label" for="did_sip">SIP user</label>
            <select class="form-select" id="did_sip" name="sip_account_id">
                <?php foreach ($sipChoices as $sip): ?>
                    <option value="<?= (int) $sip['id'] ?>"><?= e($sip['username']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
    </div>
    <?php endif; ?>
    <button class="btn btn-primary mt-3" type="submit">Save connection</button>
</form>
<?php endif; ?>

<div class="os-table-wrap os-list-card">
    <?php if ($rows === []): ?>
        <div class="os-empty"><div class="os-empty-title">No DID connections yet</div><div>Purchased numbers appear here so they can be pointed at an IP or a SIP login.</div></div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table table-sm align-middle mb-0">
                <thead>
                    <tr>
                        <th>Number</th>
                        <th>Country</th>
                        <?php if (!$isCustomer): ?><th>User</th><?php endif; ?>
                        <th>Connection</th>
                        <th>Destination</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($rows as $row): ?>
                    <?php
                    $mode = (string) ($row['connection_mode'] ?? '');
                    $label = 'Not connected';
                    $dest = '—';
                    if (!empty($row['sip_account_id'])) {
                        if ($mode === 'ip') {
                            $label = 'IP redirect';
                            $dest = (string) ($row['sip_host'] ?: '—') . ':' . (string) ($row['sip_port'] ?? '5060');
                        } else {
                            $label = 'SIP registration';
                            $dest = (string) ($row['username'] ?: $row['destination'] ?: '—');
                        }
                    }
                    ?>
                    <tr>
                        <td class="os-mono"><?= e((string) $row['number_e164']) ?></td>
                        <td><?= e((string) ($row['country'] ?: '—')) ?></td>
                        <?php if (!$isCustomer): ?><td><?= e((string) $row['customer_name']) ?></td><?php endif; ?>
                        <td><?= e($label) ?></td>
                        <td class="os-mono"><?= e($dest) ?></td>
                        <td><a href="<?= e(url('/did-connections?setup=' . (int) $row['id'])) ?>">Configure</a></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>
