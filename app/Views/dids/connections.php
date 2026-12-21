<?php
/**
 * @var list<array<string,mixed>> $rows
 * @var ?array<string,mixed> $setup
 * @var list<array{id:int,username:string,mode:string,host:string,port:string}> $sipChoices
 * @var bool $isCustomer
 */
$registerChoices = [];
$ipChoices = [];
foreach ($sipChoices as $sip) {
    if (($sip['mode'] ?? '') === 'ip') {
        $ipChoices[] = $sip;
    } else {
        $registerChoices[] = $sip;
    }
}
$currentMode = 'register';
if ($setup !== null && !empty($setup['sip_account_id'])) {
    $currentMode = ((string) ($setup['connection_mode'] ?? '')) === 'ip' ? 'ip' : 'register';
}
?>
<div class="os-page-head">
    <div>
        <h1 class="os-page-title">Did Connections</h1>
        <p class="os-page-sub"><?= $isCustomer
            ? 'Point a purchased number at a SIP username and password, an IP, or a connection you already have. You can change this later.'
            : 'Every customer DID connection is listed here, including the SIP username or IP the number rings.' ?></p>
    </div>
</div>

<?php if ($setup !== null): ?>
<form method="post" action="<?= e(url('/did-connections/' . (int) $setup['id'])) ?>" class="os-panel os-did-admin-card">
    <?= csrf_field() ?>
    <h2 class="h6">Connect <?= e((string) $setup['number_e164']) ?></h2>
    <p class="text-muted">Choose a new SIP login, a new IP, or an existing connection. You can change this after it is saved.</p>
    <div class="os-did-mode">
        <label><input type="radio" name="mode" value="register" data-did-mode<?= $currentMode === 'register' ? ' checked' : '' ?>> Create SIP username and password</label>
        <label><input type="radio" name="mode" value="ip" data-did-mode<?= $currentMode === 'ip' ? ' checked' : '' ?>> Add IP</label>
        <?php if ($registerChoices !== []): ?>
            <label><input type="radio" name="mode" value="existing" data-did-mode> Use existing SIP username</label>
        <?php endif; ?>
        <?php if ($ipChoices !== []): ?>
            <label><input type="radio" name="mode" value="existing_ip" data-did-mode> Use existing IP connection</label>
        <?php endif; ?>
    </div>
    <div class="row g-2" data-did-panel="register"<?= $currentMode === 'register' ? '' : ' hidden' ?>>
        <div class="col-md-4">
            <label class="form-label" for="did_user">SIP username</label>
            <input class="form-control" id="did_user" name="username" placeholder="Leave blank to create one" autocomplete="off">
        </div>
        <div class="col-md-4">
            <label class="form-label" for="did_pass">SIP password</label>
            <input class="form-control" id="did_pass" name="password" placeholder="Leave blank to generate" autocomplete="new-password">
        </div>
    </div>
    <div class="row g-2" data-did-panel="ip"<?= $currentMode === 'ip' ? '' : ' hidden' ?>>
        <div class="col-md-4">
            <label class="form-label" for="did_ip">IP address</label>
            <input class="form-control" id="did_ip" name="ip" value="<?= e(((string) ($setup['connection_mode'] ?? '')) === 'ip' && (string) ($setup['sip_host'] ?? '') !== 'dynamic' ? (string) $setup['sip_host'] : '') ?>" placeholder="203.0.113.10" autocomplete="off">
        </div>
        <div class="col-md-2">
            <label class="form-label" for="did_port">Port</label>
            <input class="form-control" id="did_port" name="port" value="<?= e((string) ($setup['sip_port'] ?? '5060')) ?>" inputmode="numeric">
        </div>
    </div>
    <?php if ($registerChoices !== []): ?>
    <div class="row g-2" data-did-panel="existing" hidden>
        <div class="col-md-5">
            <label class="form-label" for="did_sip">SIP username</label>
            <select class="form-select" id="did_sip" name="sip_account_id">
                <?php foreach ($registerChoices as $sip): ?>
                    <option value="<?= (int) $sip['id'] ?>"<?= (int) ($setup['sip_account_id'] ?? 0) === (int) $sip['id'] ? ' selected' : '' ?>><?= e($sip['username']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
    </div>
    <?php endif; ?>
    <?php if ($ipChoices !== []): ?>
    <div class="row g-2" data-did-panel="existing_ip" hidden>
        <div class="col-md-5">
            <label class="form-label" for="did_ip_sip">IP connection</label>
            <select class="form-select" id="did_ip_sip" name="sip_ip_id">
                <?php foreach ($ipChoices as $sip): ?>
                    <option value="<?= (int) $sip['id'] ?>"<?= (int) ($setup['sip_account_id'] ?? 0) === (int) $sip['id'] ? ' selected' : '' ?>><?= e($sip['username'] . ' · ' . $sip['host'] . ':' . $sip['port']) ?></option>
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
        <div class="os-empty"><div class="os-empty-title">No DID connections yet</div><div>Purchased numbers appear here so they can be pointed at a SIP login or an IP.</div></div>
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
                        <th>Bought</th>
                        <th>Expires</th>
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
                        if ($mode === 'ip' || (string) ($row['dest_type'] ?? '') === 'ip') {
                            $label = 'IP connection';
                            $dest = (string) ($row['sip_host'] ?: '—') . ':' . (string) ($row['sip_port'] ?? '5060');
                        } else {
                            $label = 'SIP username';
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
                        <td class="os-mono"><?= !empty($row['assigned_at']) ? e(fmt_local((string) $row['assigned_at'])) : '—' ?></td>
                        <td class="os-mono"><?= !empty($row['expires_at']) ? e(fmt_local((string) $row['expires_at'])) : '—' ?></td>
                        <td><a href="<?= e(url('/did-connections?setup=' . (int) $row['id'])) ?>">Change</a></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>
