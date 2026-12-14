<?php
/**
 * ConnexCS-style tabbed user edit (/users/{id}/edit only).
 *
 * @var string $title @var string $base @var string $singular @var list<array<string,mixed>> $fields
 * @var array $values @var array<string,string> $errors @var array $existing @var bool $canWrite
 * @var string $customerBalance @var string $customerReserved @var string $customerCurrency
 * @var array{allowed:int,using:int,label:string,unlimited:bool} $customerConcurrent
 * @var string $customerLiveUrl
 * @var list<array<string,mixed>> $sipUsers @var list<array<string,mixed>> $ipEndpoints
 * @var list<array<string,mixed>> $customerPayments @var list<array<string,mixed>> $customerCdrs
 * @var list<array<string,mixed>> $customerDids @var list<array<string,mixed>> $customerDialogs
 * @var ?string $customerDialogsError
 */
$action = $base . '/' . (int) $existing['id'];
$canWrite = $canWrite ?? true;
$viewOnly = !$canWrite;
$userName = (string) ($existing['name'] ?? $values['name'] ?? 'User');
$status = (string) ($values['status'] ?? $existing['status'] ?? 'active');
$statusLabel = match ($status) {
    'active' => 'Active',
    'suspended' => 'Inactive',
    'closed' => 'Closed',
    default => ucfirst($status),
};
$statusClass = $status === 'active' ? 'ok' : ($status === 'suspended' ? 'warn' : 'muted');
$currency = (string) ($customerCurrency ?? $existing['currency'] ?? 'USD');
$balance = (string) ($customerBalance ?? '0');
$reserved = (string) ($customerReserved ?? '0');
$cc = is_array($customerConcurrent ?? null) ? $customerConcurrent : ['using' => 0, 'allowed' => 0, 'label' => '0 / 0', 'unlimited' => false];
$liveUrl = (string) ($customerLiveUrl ?? '');
$sipUsers = is_array($sipUsers ?? null) ? $sipUsers : [];
$ipEndpoints = is_array($ipEndpoints ?? null) ? $ipEndpoints : [];
$payments = is_array($customerPayments ?? null) ? $customerPayments : [];
$cdrs = is_array($customerCdrs ?? null) ? $customerCdrs : [];
$dids = is_array($customerDids ?? null) ? $customerDids : [];
$dialogs = is_array($customerDialogs ?? null) ? $customerDialogs : [];
$dialogsError = isset($customerDialogsError) ? (string) $customerDialogsError : null;
$cid = (int) $existing['id'];

$sections = [];
foreach ($fields as $f) {
    if (!empty($f['list_only'])) {
        continue;
    }
    $sec = (string) ($f['section'] ?? 'General');
    $sections[$sec][] = $f;
}

$tabs = [
    ['id' => 'main', 'label' => 'Main', 'icon' => 'bi-grid'],
    ['id' => 'auth', 'label' => 'Auth', 'icon' => 'bi-lock'],
    ['id' => 'payment', 'label' => 'Payment', 'icon' => 'bi-credit-card'],
    ['id' => 'stats', 'label' => 'Stats', 'icon' => 'bi-graph-up'],
    ['id' => 'latest', 'label' => 'Latest Calls', 'icon' => 'bi-telephone'],
    ['id' => 'dialogs', 'label' => 'Dialogs', 'icon' => 'bi-chat-dots'],
    ['id' => 'did', 'label' => 'DID', 'icon' => 'bi-globe2'],
    ['id' => 'cdr', 'label' => 'CDR', 'icon' => 'bi-table'],
];

$fmtMoney = static function (string $amt, string $cur): string {
    $n = is_numeric($amt) ? (float) $amt : 0.0;
    return '$' . number_format($n, 2, '.', ',') . ' ' . $cur;
};
?>
<div class="os-cx" data-os-cx-user data-live-url="<?= e($liveUrl) ?>">
    <div class="os-cx-head">
        <div class="os-cx-head-main">
            <h1 class="os-cx-title"><?= e($userName) ?></h1>
            <div class="os-cx-pills">
                <span class="os-cx-pill os-cx-pill--<?= e($statusClass) ?>">Status: <?= e($statusLabel) ?></span>
                <span class="os-cx-pill os-cx-pill--balance" data-os-cx-balance><?= e($fmtMoney($balance, $currency)) ?></span>
                <span class="os-cx-pill os-cx-pill--reserve" data-os-cx-reserve>Reserve balance: <?= e($fmtMoney($reserved, $currency)) ?></span>
                <span class="os-cx-pill os-cx-pill--cc" data-os-cx-cc title="Live concurrent / account call limit">
                    Concurrent calls: <strong data-os-cx-cc-using><?= e((string) (int) ($cc['using'] ?? 0)) ?></strong>
                    / <?= !empty($cc['unlimited']) ? '∞' : e((string) (int) ($cc['allowed'] ?? 0)) ?>
                </span>
            </div>
        </div>
        <div class="os-cx-head-actions">
            <a class="btn btn-sm os-cx-btn-back" href="<?= e(url($base)) ?>"><i class="bi bi-arrow-left me-1"></i>Back</a>
            <button type="button" class="btn btn-sm btn-outline-secondary" data-os-cx-refresh title="Refresh"><i class="bi bi-arrow-clockwise"></i></button>
        </div>
    </div>

    <?php if (!empty($errors['_form'])): ?>
        <div class="alert alert-danger"><?= e($errors['_form']) ?></div>
    <?php endif; ?>

    <div class="os-cx-body">
        <nav class="os-cx-nav" aria-label="User sections">
            <?php foreach ($tabs as $i => $t): ?>
                <button type="button" class="os-cx-nav-item<?= $i === 0 ? ' is-active' : '' ?>" data-os-cx-tab="<?= e($t['id']) ?>" role="tab" aria-selected="<?= $i === 0 ? 'true' : 'false' ?>">
                    <i class="bi <?= e($t['icon']) ?>"></i><span><?= e($t['label']) ?></span>
                </button>
            <?php endforeach; ?>
        </nav>

        <div class="os-cx-panels">
            <!-- Main -->
            <section class="os-cx-panel is-active" data-os-cx-panel="main" role="tabpanel">
                <?php if ($viewOnly): ?>
                <div class="os-cx-card">
                <?php else: ?>
                <form method="post" action="<?= e(url($action)) ?>" class="os-cx-card" novalidate>
                    <?= csrf_field() ?>
                <?php endif; ?>
                    <div class="os-cx-card-head">
                        <h2 class="os-cx-card-title">Account</h2>
                        <?php if (!$viewOnly): ?>
                            <button type="submit" class="btn btn-primary btn-sm" data-once><i class="bi bi-check2 me-1"></i>Save</button>
                        <?php endif; ?>
                    </div>
                    <div class="os-cx-card-body">
                        <?php foreach ($sections as $sec => $secFields): ?>
                            <div class="os-cx-section">
                                <h3 class="os-cx-section-title"><?= e($sec) ?></h3>
                                <div class="row g-3">
                                    <?php foreach ($secFields as $f):
                                        $name = (string) $f['name'];
                                        $type = (string) ($f['type'] ?? 'text');
                                        if ($viewOnly && $type === 'password') {
                                            continue;
                                        }
                                        $readonly = $viewOnly || (!empty($f['readonly_on_edit']));
                                        $val = array_key_exists($name, $values) ? $values[$name] : ($f['default'] ?? '');
                                        $showCurrentPw = $type === 'password' && !empty($f['show_current']) && !$viewOnly;
                                        if ($type === 'password' && !$showCurrentPw) {
                                            $val = '';
                                        }
                                        $id = 'f_' . $name;
                                        $err = $errors[$name] ?? null;
                                        $cls = 'form-control' . ($err ? ' is-invalid' : '');
                                        $wide = in_array($type, ['textarea', 'password'], true) || !empty($f['wide']);
                                        ?>
                                        <div class="<?= $wide ? 'col-12' : 'col-12 col-md-6' ?>">
                                            <label class="form-label fw-semibold" for="<?= e($id) ?>"><?= e((string) $f['label']) ?><?= !empty($f['required']) ? ' <span class="text-danger">*</span>' : '' ?><?= !empty($f['help']) ? ' ' . field_help($f['help']) : '' ?></label>
                                            <?php if ($type === 'select'):
                                                $selectOpts = is_array($f['options'] ?? null) ? $f['options'] : [];
                                                if ((string) $val !== '' && !array_key_exists((string) $val, $selectOpts) && !array_key_exists($val, $selectOpts)) {
                                                    $selectOpts = [(string) $val => (string) $val] + $selectOpts;
                                                }
                                                ?>
                                                <select class="form-select<?= $err ? ' is-invalid' : '' ?>" id="<?= e($id) ?>" name="<?= e($name) ?>"<?= $readonly ? ' disabled' : '' ?>>
                                                    <?php if (empty($f['required']) && !isset($selectOpts[''])): ?><option value="">—</option><?php endif; ?>
                                                    <?php foreach ($selectOpts as $k => $label): ?>
                                                        <option value="<?= e((string) $k) ?>"<?= ((string) $val === (string) $k) ? ' selected' : '' ?>><?= e((string) $label) ?></option>
                                                    <?php endforeach; ?>
                                                </select>
                                                <?php if ($readonly): ?><input type="hidden" name="<?= e($name) ?>" value="<?= e((string) $val) ?>"><?php endif; ?>
                                            <?php elseif ($type === 'textarea'): ?>
                                                <textarea class="<?= e($cls) ?>" id="<?= e($id) ?>" name="<?= e($name) ?>" rows="<?= e((string) ($f['rows'] ?? 3)) ?>"<?= isset($f['max']) ? ' maxlength="' . (int) $f['max'] . '"' : '' ?>><?= e((string) $val) ?></textarea>
                                            <?php else:
                                                $htmlType = match (true) {
                                                    $type === 'email' => 'email',
                                                    $type === 'password' && $showCurrentPw => 'text',
                                                    $type === 'password' => 'password',
                                                    default => 'text',
                                                };
                                                $inputmode = in_array($type, ['int', 'prefix'], true) ? 'numeric' : ($type === 'number' ? 'decimal' : 'text');
                                                $pwPlaceholder = $type === 'password' && (string) $val === ''
                                                    ? (string) ($f['placeholder'] ?? 'Leave blank to keep current')
                                                    : (string) ($f['placeholder'] ?? '');
                                                ?>
                                                <input class="<?= e($cls) ?>" type="<?= e($htmlType) ?>" id="<?= e($id) ?>" name="<?= e($name) ?>" value="<?= e((string) $val) ?>"
                                                       inputmode="<?= e($inputmode) ?>" placeholder="<?= e($pwPlaceholder) ?>"<?= isset($f['max']) && !in_array($type, ['int', 'number'], true) ? ' maxlength="' . (int) $f['max'] . '"' : '' ?>
                                                       <?= $readonly ? ' readonly' : '' ?><?= $type === 'password' ? ' autocomplete="new-password"' : '' ?>>
                                            <?php endif; ?>
                                            <?php if ($err): ?><div class="invalid-feedback d-block"><?= e($err) ?></div><?php endif; ?>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                    <?php if (!$viewOnly): ?>
                        <div class="os-cx-card-foot">
                            <button type="submit" class="btn btn-primary" data-once><i class="bi bi-check2 me-1"></i>Save</button>
                            <a class="btn btn-outline-secondary" href="<?= e(url($base)) ?>">Cancel</a>
                        </div>
                    <?php endif; ?>
                <?php if ($viewOnly): ?></div><?php else: ?></form><?php endif; ?>
            </section>

            <!-- Auth -->
            <section class="os-cx-panel" data-os-cx-panel="auth" role="tabpanel" hidden>
                <div class="os-cx-auth-grid">
                    <div class="os-cx-card">
                        <div class="os-cx-card-head">
                            <h2 class="os-cx-card-title">IP Authentication</h2>
                            <a class="btn btn-primary btn-sm" href="<?= e(url('/ip-endpoints/create?customer_id=' . $cid)) ?>"><i class="bi bi-plus-lg"></i></a>
                        </div>
                        <div class="os-cx-card-body p-0">
                            <div class="table-responsive">
                                <table class="table table-sm os-cx-table mb-0">
                                    <thead><tr><th>Label</th><th>IP</th><th>Mask</th><th>Status</th><th></th></tr></thead>
                                    <tbody>
                                    <?php if ($ipEndpoints === []): ?>
                                        <tr><td colspan="5" class="text-muted text-center py-4">No Rows To Show</td></tr>
                                    <?php else: foreach ($ipEndpoints as $ip): ?>
                                        <tr>
                                            <td><?= e((string) ($ip['label'] ?? '')) ?></td>
                                            <td class="os-mono"><?= e((string) ($ip['ip_address'] ?? '')) ?></td>
                                            <td><?= e((string) ($ip['mask'] ?? '')) ?></td>
                                            <td><span class="os-cx-chip"><?= e((string) ($ip['status'] ?? '')) ?></span></td>
                                            <td class="text-end"><a class="btn btn-outline-secondary btn-sm" href="<?= e(url('/ip-endpoints/' . (int) $ip['id'] . '/edit')) ?>">Edit</a></td>
                                        </tr>
                                    <?php endforeach; endif; ?>
                                    </tbody>
                                </table>
                            </div>
                            <div class="os-cx-table-foot">Total Rows: <?= count($ipEndpoints) ?></div>
                        </div>
                    </div>
                    <div class="os-cx-card">
                        <div class="os-cx-card-head">
                            <h2 class="os-cx-card-title">SIP User Authentication</h2>
                            <a class="btn btn-primary btn-sm" href="<?= e(url('/sip-users/create?customer_id=' . $cid)) ?>"><i class="bi bi-plus-lg"></i></a>
                        </div>
                        <div class="os-cx-card-body p-0">
                            <div class="table-responsive">
                                <table class="table table-sm os-cx-table mb-0">
                                    <thead><tr><th>Username</th><th>Type</th><th>Channels</th><th>CPS</th><th>Status</th><th></th></tr></thead>
                                    <tbody>
                                    <?php if ($sipUsers === []): ?>
                                        <tr><td colspan="6" class="text-muted text-center py-4">No Rows To Show</td></tr>
                                    <?php else: foreach ($sipUsers as $su): ?>
                                        <tr class="os-cx-sip-row" data-os-cx-sip="<?= (int) $su['id'] ?>" tabindex="0">
                                            <td><a href="#sip-<?= (int) $su['id'] ?>" data-os-cx-sip-link="<?= (int) $su['id'] ?>"><?= e((string) ($su['username'] ?? '')) ?></a></td>
                                            <td><?= e((string) ($su['connection_mode'] ?? '')) ?></td>
                                            <td><?= e((string) ($su['max_channels'] ?? '')) ?></td>
                                            <td><?= e((string) ($su['max_cps'] ?? '')) ?></td>
                                            <td><span class="os-cx-chip"><?= e((string) ($su['status'] ?? '')) ?></span></td>
                                            <td class="text-end"><a class="btn btn-outline-secondary btn-sm" href="<?= e(url('/sip-users/' . (int) $su['id'] . '/edit')) ?>">Edit</a></td>
                                        </tr>
                                    <?php endforeach; endif; ?>
                                    </tbody>
                                </table>
                            </div>
                            <div class="os-cx-table-foot">Total Rows: <?= count($sipUsers) ?></div>
                        </div>
                    </div>
                </div>

                <?php foreach ($sipUsers as $su):
                    $sid = (int) $su['id'];
                    $mode = (string) ($su['connection_mode'] ?? 'dynamic');
                    ?>
                    <div class="os-cx-card os-cx-sip-detail mt-3" id="sip-<?= $sid ?>" data-os-cx-sip-detail="<?= $sid ?>" hidden>
                        <div class="os-cx-card-head">
                            <h2 class="os-cx-card-title">SIP · <?= e((string) ($su['username'] ?? '')) ?></h2>
                            <a class="btn btn-primary btn-sm" href="<?= e(url('/sip-users/' . $sid . '/edit')) ?>"><i class="bi bi-pencil me-1"></i>Full edit</a>
                        </div>
                        <div class="os-cx-sip-subtabs" data-os-cx-sip-subtabs="<?= $sid ?>">
                            <button type="button" class="is-active" data-sub="account">Account</button>
                            <button type="button" data-sub="cli">CLI &amp; dial</button>
                            <button type="button" data-sub="routing">Routing &amp; media</button>
                        </div>
                        <div class="os-cx-card-body">
                            <div data-subpanel="account">
                                <dl class="os-cx-dl">
                                    <div><dt>SIP user</dt><dd class="os-mono"><?= e((string) ($su['username'] ?? '')) ?></dd></div>
                                    <div><dt>Type</dt><dd><?= e($mode) ?></dd></div>
                                    <div><dt>Allowed IP(s)</dt><dd class="os-mono"><?= e((string) ($su['sip_host'] ?? '')) ?></dd></div>
                                    <div><dt>SIP port</dt><dd><?= e((string) ($su['sip_port'] ?? '')) ?></dd></div>
                                    <div><dt>Qualify</dt><dd><?= e((string) ($su['qualify'] ?? '')) ?></dd></div>
                                    <div><dt>Status</dt><dd><?= e((string) ($su['status'] ?? '')) ?></dd></div>
                                </dl>
                            </div>
                            <div data-subpanel="cli" hidden>
                                <dl class="os-cx-dl">
                                    <div><dt>CallerID</dt><dd><?= e((string) ($su['caller_id'] ?? '—')) ?></dd></div>
                                    <div><dt>CallerID mode</dt><dd><?= e((string) ($su['caller_id_mode'] ?? '')) ?></dd></div>
                                    <div><dt>Destination format</dt><dd><?= e((string) ($su['dst_format'] ?? '')) ?></dd></div>
                                </dl>
                            </div>
                            <div data-subpanel="routing" hidden>
                                <dl class="os-cx-dl">
                                    <div><dt>Trunk group</dt><dd><?= e((string) ($su['_trunk_group'] ?? '—')) ?></dd></div>
                                    <div><dt>Call limit (CC)</dt><dd><?= e((string) ($su['max_channels'] ?? '')) ?></dd></div>
                                    <div><dt>CPS</dt><dd><?= e((string) ($su['max_cps'] ?? '')) ?></dd></div>
                                    <div><dt>Media / record</dt><dd><?= e((string) (($su['media_policy'] ?? '') !== '' ? $su['media_policy'] : 'Default')) ?></dd></div>
                                    <div><dt>Codecs</dt><dd class="os-mono"><?= e((string) ($su['codecs'] ?? '—')) ?></dd></div>
                                </dl>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </section>

            <!-- Stats (existing per-SIP metrics from main) -->
            <section class="os-cx-panel" data-os-cx-panel="stats" role="tabpanel" hidden>
                <div class="os-cx-card">
                    <div class="os-cx-card-head">
                        <h2 class="os-cx-card-title">Stats</h2>
                    </div>
                    <div class="os-cx-card-body">
                        <?php if (!empty($showUserStats)): ?>
                            <?php require __DIR__ . '/_stats.php'; ?>
                        <?php else: ?>
                            <p class="text-muted mb-0">No stats available for this user.</p>
                        <?php endif; ?>
                    </div>
                </div>
            </section>

            <!-- Payment -->
            <section class="os-cx-panel" data-os-cx-panel="payment" role="tabpanel" hidden>
                <div class="os-cx-card">
                    <div class="os-cx-card-head">
                        <h2 class="os-cx-card-title">Payments</h2>
                        <div class="d-flex gap-2">
                            <a class="btn btn-outline-secondary btn-sm" href="<?= e(url('/payments?customer_id=' . $cid)) ?>">All payments</a>
                            <?php if ($canWrite): ?>
                                <a class="btn btn-primary btn-sm" href="<?= e(url('/payments/create?customer_id=' . $cid)) ?>"><i class="bi bi-plus-lg me-1"></i>Add</a>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="os-cx-card-body p-0">
                        <div class="table-responsive">
                            <table class="table table-sm os-cx-table mb-0">
                                <thead><tr><th>Description</th><th>Payment Date</th><th>Total</th><th>Type</th></tr></thead>
                                <tbody>
                                <?php if ($payments === []): ?>
                                    <tr><td colspan="4" class="text-muted text-center py-4">No Rows To Show</td></tr>
                                <?php else: foreach ($payments as $p): ?>
                                    <tr>
                                        <td><?= e((string) ($p['description'] ?? $p['payment_reference'] ?? '—')) ?></td>
                                        <td><?= e((string) ($p['created_at'] ?? '')) ?></td>
                                        <td><?= e($fmtMoney((string) ($p['amount'] ?? '0'), (string) ($p['currency'] ?? $currency))) ?></td>
                                        <td><span class="os-cx-chip"><?= e((string) ($p['entry_type'] ?? '')) ?></span></td>
                                    </tr>
                                <?php endforeach; endif; ?>
                                </tbody>
                            </table>
                        </div>
                        <div class="os-cx-table-foot">Total Rows: <?= count($payments) ?></div>
                    </div>
                </div>
            </section>

            <!-- Latest Calls -->
            <section class="os-cx-panel" data-os-cx-panel="latest" role="tabpanel" hidden>
                <div class="os-cx-card">
                    <div class="os-cx-card-head">
                        <h2 class="os-cx-card-title">Latest Calls</h2>
                        <a class="btn btn-outline-secondary btn-sm" href="<?= e(url('/reports/latest-cdr?customer_id=' . $cid)) ?>">Open report</a>
                    </div>
                    <div class="os-cx-card-body p-0">
                        <?php require __DIR__ . '/_cdr_table.php'; ?>
                    </div>
                </div>
            </section>

            <!-- Dialogs -->
            <section class="os-cx-panel" data-os-cx-panel="dialogs" role="tabpanel" hidden>
                <div class="os-cx-card">
                    <div class="os-cx-card-head">
                        <h2 class="os-cx-card-title">Dialogs</h2>
                        <button type="button" class="btn btn-outline-secondary btn-sm" data-os-cx-refresh><i class="bi bi-arrow-clockwise me-1"></i>Refresh</button>
                    </div>
                    <div class="os-cx-card-body p-0">
                        <?php if ($dialogsError): ?>
                            <p class="text-muted px-3 py-3 mb-0"><?= e($dialogsError) ?></p>
                        <?php endif; ?>
                        <div class="table-responsive">
                            <table class="table table-sm os-cx-table mb-0">
                                <thead><tr><th>SIP user</th><th>Destination</th><th>State</th><th>Duration</th><th>Call-ID</th></tr></thead>
                                <tbody>
                                <?php if ($dialogs === []): ?>
                                    <tr><td colspan="5" class="text-muted text-center py-4">No Rows To Show</td></tr>
                                <?php else: foreach ($dialogs as $d): ?>
                                    <tr>
                                        <td class="os-mono"><?= e((string) ($d['sip_user'] ?? $d['from_user'] ?? '')) ?></td>
                                        <td class="os-mono"><?= e((string) ($d['to_user'] ?? '')) ?></td>
                                        <td><?= e((string) ($d['state_label'] ?? $d['bucket'] ?? '')) ?></td>
                                        <td><?= e((string) ($d['duration'] ?? '')) ?>s</td>
                                        <td class="os-mono small"><?= e((string) ($d['callid'] ?? '')) ?></td>
                                    </tr>
                                <?php endforeach; endif; ?>
                                </tbody>
                            </table>
                        </div>
                        <div class="os-cx-table-foot">Total Rows: <?= count($dialogs) ?></div>
                    </div>
                </div>
            </section>

            <!-- DID -->
            <section class="os-cx-panel" data-os-cx-panel="did" role="tabpanel" hidden>
                <div class="os-cx-card">
                    <div class="os-cx-card-head">
                        <h2 class="os-cx-card-title">DID</h2>
                        <a class="btn btn-outline-secondary btn-sm" href="<?= e(url('/did-assignments?customer_id=' . $cid)) ?>">All assignments</a>
                    </div>
                    <div class="os-cx-card-body p-0">
                        <div class="table-responsive">
                            <table class="table table-sm os-cx-table mb-0">
                                <thead><tr><th>Number</th><th>Country</th><th>SIP user</th><th>Status</th></tr></thead>
                                <tbody>
                                <?php if ($dids === []): ?>
                                    <tr><td colspan="4" class="text-muted text-center py-4">No Rows To Show</td></tr>
                                <?php else: foreach ($dids as $d): ?>
                                    <tr>
                                        <td class="os-mono"><?= e((string) ($d['did_number'] ?? '')) ?></td>
                                        <td><?= e((string) ($d['country'] ?? '—')) ?></td>
                                        <td class="os-mono"><?= e((string) ($d['sip_username'] ?? '—')) ?></td>
                                        <td><span class="os-cx-chip"><?= e((string) ($d['status'] ?? '')) ?></span></td>
                                    </tr>
                                <?php endforeach; endif; ?>
                                </tbody>
                            </table>
                        </div>
                        <div class="os-cx-table-foot">Total Rows: <?= count($dids) ?></div>
                    </div>
                </div>
            </section>

            <!-- CDR -->
            <section class="os-cx-panel" data-os-cx-panel="cdr" role="tabpanel" hidden>
                <div class="os-cx-card">
                    <div class="os-cx-card-head">
                        <h2 class="os-cx-card-title">CDR</h2>
                        <a class="btn btn-outline-secondary btn-sm" href="<?= e(url('/cdrs?customer_id=' . $cid)) ?>">Full CDR</a>
                    </div>
                    <div class="os-cx-card-body p-0">
                        <?php require __DIR__ . '/_cdr_table.php'; ?>
                    </div>
                </div>
            </section>
        </div>
    </div>
</div>
