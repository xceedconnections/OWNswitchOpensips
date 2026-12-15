<?php
/**
 * ConnexCS-style tabbed provider edit (/providers/{id}/edit only).
 *
 * @var string $title @var string $base @var string $singular @var list<array<string,mixed>> $fields
 * @var array $values @var array<string,string> $errors @var array $existing @var bool $canWrite
 * @var string $providerBalance @var string $providerCurrency
 * @var list<array<string,mixed>> $providerTrunks
 * @var list<array<string,mixed>> $providerRates
 * @var list<array<string,mixed>> $providerPayments
 * @var list<array<string,mixed>> $providerCdrs
 * @var list<array<string,mixed>> $providerDialogs
 * @var ?string $providerDialogsError
 * @var list<array<string,mixed>> $providerTrunkStats
 * @var int $providerStatsWindow
 * @var int $providerLiveCalls
 * @var bool $providerCapActive @var string $providerCapLabel
 * @var bool $providerAddPrefix @var string $providerAddPrefixLabel
 * @var int $providerCcUsing @var int $providerCcAllowed @var bool $providerCcUnlimited
 * @var int $providerCpsUsing @var int $providerCpsAllowed @var bool $providerCpsUnlimited
 */
$action = $base . '/' . (int) $existing['id'];
$canWrite = $canWrite ?? true;
$viewOnly = !$canWrite;
$providerName = (string) ($existing['name'] ?? $values['name'] ?? 'Provider');
$status = (string) ($values['status'] ?? $existing['status'] ?? 'active');
$statusLabel = $status === 'active' ? 'Active' : ($status === 'disabled' ? 'Disabled' : ucfirst($status));
$statusClass = $status === 'active' ? 'ok' : 'muted';
$currency = (string) ($providerCurrency ?? 'USD');
$balance = (string) ($providerBalance ?? '0');
$trunks = is_array($providerTrunks ?? null) ? $providerTrunks : [];
$rates = is_array($providerRates ?? null) ? $providerRates : [];
$payments = is_array($providerPayments ?? null) ? $providerPayments : [];
$cdrs = is_array($providerCdrs ?? null) ? $providerCdrs : [];
$dialogs = is_array($providerDialogs ?? null) ? $providerDialogs : [];
$dialogsError = isset($providerDialogsError) ? (string) $providerDialogsError : null;
$liveCalls = (int) ($providerLiveCalls ?? 0);
$capActive = !empty($providerCapActive);
$capLabel = trim((string) ($providerCapLabel ?? ''));
$addPrefixOn = !empty($providerAddPrefix);
$addPrefixLabel = trim((string) ($providerAddPrefixLabel ?? ''));
$ccUsing = (int) ($providerCcUsing ?? $liveCalls);
$ccAllowed = (int) ($providerCcAllowed ?? 0);
$ccUnlimited = !empty($providerCcUnlimited);
$cpsUsing = (int) ($providerCpsUsing ?? 0);
$cpsAllowed = (int) ($providerCpsAllowed ?? 0);
$cpsUnlimited = !empty($providerCpsUnlimited);
$pid = (int) $existing['id'];
$returnTo = '/providers/' . $pid . '/edit';

$fmtLimit = static function (int $using, int $max, bool $unlimited): string {
    $right = ($unlimited || $max < 0) ? '∞' : (string) $max;
    return $using . '/' . $right;
};

$ipTrunks = [];
$authTrunks = [];
foreach ($trunks as $tr) {
    $mode = strtolower(trim((string) ($tr['auth_mode'] ?? 'ip')));
    if ($mode === 'ip' || $mode === '') {
        $ipTrunks[] = $tr;
    } else {
        $authTrunks[] = $tr;
    }
}

$tabs = [
    ['id' => 'main', 'label' => 'Main', 'short' => 'Main', 'icon' => 'bi-grid'],
    ['id' => 'auth', 'label' => 'Trunks', 'short' => 'Trunks', 'icon' => 'bi-hdd-network'],
    ['id' => 'rates', 'label' => 'Rates', 'short' => 'Rates', 'icon' => 'bi-currency-dollar'],
    ['id' => 'payment', 'label' => 'Payment', 'short' => 'Pay', 'icon' => 'bi-credit-card'],
    ['id' => 'stats', 'label' => 'Stats', 'short' => 'Stats', 'icon' => 'bi-graph-up'],
    ['id' => 'latest', 'label' => 'Latest Calls', 'short' => 'Calls', 'icon' => 'bi-telephone'],
    ['id' => 'dialogs', 'label' => 'Dialogs', 'short' => 'Dialogs', 'icon' => 'bi-chat-dots'],
];

$fmtMoney = static function (string $amt, string $cur): string {
    $n = is_numeric($amt) ? (float) $amt : 0.0;
    return '$' . number_format($n, 2, '.', ',') . ' ' . $cur;
};

$initialTab = 'main';
$tabIds = array_column($tabs, 'id');
$tabQ = strtolower(trim((string) ($_GET['tab'] ?? '')));
if ($tabQ !== '' && in_array($tabQ, $tabIds, true)) {
    $initialTab = $tabQ;
}

$authModeLabel = static function (string $mode): string {
    return match (strtolower($mode)) {
        'register' => 'REGISTER',
        'invite' => 'Invite digest',
        default => 'IP peer',
    };
};
$presenceHtml = static function (array $tr): string {
    $lat = $tr['latency_ms'] ?? null;
    if (!is_array($lat)) {
        return '<span class="text-muted">—</span>';
    }
    $online = !empty($lat['online']);
    $ms = isset($lat['ms']) && is_numeric($lat['ms']) ? (int) $lat['ms'] : null;
    $state = trim((string) ($lat['state'] ?? ''));
    $dot = $online
        ? '<span class="os-presence-dot os-presence-dot--on" title="' . e($state !== '' ? $state : 'Online') . '"></span>'
        : '<span class="os-presence-dot os-presence-dot--off" title="' . e($state !== '' ? $state : 'Offline') . '"></span>';
    if ($online && $ms !== null && $ms > 0) {
        $cls = $ms < 80 ? 'success' : ($ms < 200 ? 'warning' : 'danger');
        return '<span class="os-presence">' . $dot . ' <span class="os-mono text-' . e($cls) . '">' . e((string) $ms) . ' ms</span></span>';
    }
    if ($online) {
        $lbl = $state !== '' ? $state : 'online';
        return '<span class="os-presence">' . $dot . ' <span class="small text-muted">' . e($lbl) . '</span></span>';
    }
    return '<span class="os-presence">' . $dot . ' <span class="small text-muted">offline</span></span>';
};
$capCell = static function (array $tr): string {
    $cap = trim((string) ($tr['rate_cap'] ?? ''));
    if ($cap === '' || !is_numeric($cap) || (float) $cap <= 0) {
        return '<span class="text-muted">—</span>';
    }
    $fmt = rtrim(rtrim(number_format((float) $cap, 8, '.', ''), '0'), '.');
    $type = strtolower(trim((string) ($tr['rate_cap_type'] ?? '')));
    $typeLbl = $type === 'inter' ? ' Inter' : ($type === 'intra' ? ' Intra' : '');
    return '<span class="badge text-bg-warning text-dark" title="Trunk CAP active">CAP ' . e($fmt) . e($typeLbl) . '</span>';
};
$rndCell = static function (array $tr): string {
    $lbl = \Ownswitch\Support\RoundingMethod::label($tr['rounding_method'] ?? null);
    $up = \Ownswitch\Support\RoundingMethod::normalize($tr['rounding_method'] ?? null) === \Ownswitch\Support\RoundingMethod::ROUNDUP;
    $cls = $up ? 'text-bg-warning text-dark' : 'text-bg-secondary';
    return '<span class="badge ' . e($cls) . '" title="Buy cost rounding">' . e($lbl) . '</span>';
};
?>
<div class="os-cx" data-os-cx-provider data-os-cx-initial-tab="<?= e($initialTab) ?>">
    <div class="os-cx-head">
        <div class="os-cx-head-main">
            <h1 class="os-cx-title"><?= e($providerName) ?></h1>
            <div class="os-cx-pills">
                <span class="os-cx-pill os-cx-pill--<?= e($statusClass) ?>">Status: <?= e($statusLabel) ?></span>
                <span class="os-cx-pill os-cx-pill--balance"><?= e($fmtMoney($balance, $currency)) ?></span>
                <span class="os-cx-pill os-cx-pill--muted" title="Trunks under this provider">
                    Trunks: <strong><?= e((string) count($trunks)) ?></strong>
                </span>
                <span class="os-cx-pill os-cx-pill--cc" title="Live concurrent across trunks / sum of channel limits (∞ if any trunk is unlimited)">
                    Total CC: <strong><?= e((string) $ccUsing) ?></strong>
                    / <?= $ccUnlimited ? '∞' : e((string) $ccAllowed) ?>
                </span>
                <span class="os-cx-pill os-cx-pill--cps" title="Live CPS across trunks / highest trunk CPS (∞ if any trunk is unlimited)">
                    Total CPS: <strong><?= e((string) $cpsUsing) ?></strong>
                    / <?= $cpsUnlimited ? '∞' : e((string) $cpsAllowed) ?>
                </span>
            </div>
            <?php if ($trunks !== []): ?>
            <div class="os-cx-entity-strip" aria-label="Per trunk limits">
                <?php foreach ($trunks as $tr):
                    $tid = (int) ($tr['id'] ?? 0);
                    $tname = (string) ($tr['name'] ?? '');
                    $mode = strtolower(trim((string) ($tr['auth_mode'] ?? 'ip')));
                    $modeLbl = $mode === 'register' ? 'REGISTER' : ($mode === 'invite' ? 'Invite' : 'IP peer');
                    $ccLbl = $fmtLimit((int) ($tr['_live_cc'] ?? 0), (int) ($tr['max_channels'] ?? 0), !empty($tr['_unlimited_cc']));
                    $cpsLbl = $fmtLimit((int) ($tr['_live_cps'] ?? 0), (int) ($tr['max_cps'] ?? 0), !empty($tr['_unlimited_cps']));
                    $capRaw = trim((string) ($tr['rate_cap'] ?? ''));
                    $hasCap = $capRaw !== '' && is_numeric($capRaw) && (float) $capRaw > 0;
                    $capFmt = $hasCap ? rtrim(rtrim(number_format((float) $capRaw, 8, '.', ''), '0'), '.') : '';
                    $capType = strtolower(trim((string) ($tr['rate_cap_type'] ?? '')));
                    $capTypeLbl = $capType === 'inter' ? ' Inter' : ($capType === 'intra' ? ' Intra' : '');
                    $ap = trim((string) ($tr['add_prefix'] ?? ''));
                    $trStatus = (string) ($tr['status'] ?? '');
                    $editUrl = $tid > 0
                        ? url('/trunks/' . $tid . '/edit?' . http_build_query(['return_to' => $returnTo]))
                        : '#';
                    ?>
                    <a class="os-cx-entity-chip<?= $trStatus !== 'active' ? ' is-off' : '' ?>" href="<?= e($editUrl) ?>" title="Open trunk <?= e($tname) ?>">
                        <span class="os-cx-entity-chip-name">
                            <span><?= e($tname !== '' ? $tname : '—') ?></span>
                            <span class="os-cx-entity-chip-mode"><?= e($modeLbl) ?></span>
                        </span>
                        <span class="os-cx-entity-chip-metrics">
                            <span class="os-cx-entity-m os-cx-entity-m--cc" title="Concurrent live / max"><em>CC</em> <?= e($ccLbl) ?></span>
                            <span class="os-cx-entity-m os-cx-entity-m--cps" title="CPS live / max"><em>CPS</em> <?= e($cpsLbl) ?></span>
                            <?php if ($hasCap): ?>
                                <span class="os-cx-entity-m os-cx-entity-m--cap" title="Trunk CAP active"><em>CAP</em> <?= e($capFmt . $capTypeLbl) ?></span>
                            <?php else: ?>
                                <span class="os-cx-entity-m os-cx-entity-m--off" title="No CAP on this trunk"><em>CAP</em> off</span>
                            <?php endif; ?>
                            <?php
                                $rndLbl = \Ownswitch\Support\RoundingMethod::short($tr['rounding_method'] ?? null);
                                $rndFull = \Ownswitch\Support\RoundingMethod::label($tr['rounding_method'] ?? null);
                            ?>
                            <span class="os-cx-entity-m<?= \Ownswitch\Support\RoundingMethod::normalize($tr['rounding_method'] ?? null) === \Ownswitch\Support\RoundingMethod::ROUNDUP ? ' os-cx-entity-m--cap' : ' os-cx-entity-m--off' ?>" title="Buy cost rounding: <?= e($rndFull) ?>"><em>Rnd</em> <?= e($rndLbl) ?></span>
                            <?php if ($ap !== ''): ?>
                                <span class="os-cx-entity-m os-cx-entity-m--cap" title="Add prefix"><em>Prefix</em> <?= e($ap) ?></span>
                            <?php else: ?>
                                <span class="os-cx-entity-m os-cx-entity-m--off" title="No add-prefix"><em>Prefix</em> —</span>
                            <?php endif; ?>
                        </span>
                    </a>
                <?php endforeach; ?>
            </div>
            <?php else: ?>
            <div class="os-cx-entity-strip os-cx-entity-strip--empty">
                <span class="text-muted small">No trunks yet — add one under Trunks.</span>
            </div>
            <?php endif; ?>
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
        <div class="os-cx-nav-mobile">
            <label class="visually-hidden" for="os-cx-prov-nav-select">Section</label>
            <select id="os-cx-prov-nav-select" class="form-select form-select-sm os-cx-nav-select" data-os-cx-nav-select aria-label="Provider sections">
                <?php foreach ($tabs as $i => $t): ?>
                    <option value="<?= e($t['id']) ?>"<?= $i === 0 ? ' selected' : '' ?>><?= e($t['label']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <nav class="os-cx-nav" aria-label="Provider sections">
            <?php foreach ($tabs as $i => $t): ?>
                <button type="button" class="os-cx-nav-item<?= $i === 0 ? ' is-active' : '' ?>" data-os-cx-tab="<?= e($t['id']) ?>" role="tab" aria-selected="<?= $i === 0 ? 'true' : 'false' ?>">
                    <i class="bi <?= e($t['icon']) ?>" aria-hidden="true"></i>
                    <span class="os-cx-nav-label-full"><?= e($t['label']) ?></span>
                    <span class="os-cx-nav-label-short"><?= e((string) ($t['short'] ?? $t['label'])) ?></span>
                </button>
            <?php endforeach; ?>
        </nav>

        <div class="os-cx-panels">
            <?php if (!$viewOnly): ?>
            <form method="post" action="<?= e(url($action)) ?>" id="os-cx-provider-form" class="os-cx-user-form" novalidate>
                <?= csrf_field() ?>
                <input type="hidden" name="return_to" value="<?= e($returnTo . '?tab=main') ?>">
            <?php endif; ?>

            <section class="os-cx-panel is-active" data-os-cx-panel="main" role="tabpanel">
                <div class="os-cx-card">
                    <div class="os-cx-card-head">
                        <h2 class="os-cx-card-title">Provider</h2>
                        <?php if (!$viewOnly): ?>
                            <button type="submit" class="btn btn-primary btn-sm" data-once><i class="bi bi-check2 me-1"></i>Save</button>
                        <?php endif; ?>
                    </div>
                    <div class="os-cx-card-body">
                        <?php
                        $sectionNames = ['General'];
                        require __DIR__ . '/_fields.php';
                        ?>
                    </div>
                    <?php if (!$viewOnly): ?>
                        <div class="os-cx-card-foot">
                            <button type="submit" class="btn btn-primary" data-once><i class="bi bi-check2 me-1"></i>Save</button>
                            <a class="btn btn-outline-secondary" href="<?= e(url($base)) ?>">Cancel</a>
                        </div>
                    <?php endif; ?>
                </div>
            </section>

            <?php if (!$viewOnly): ?></form><?php endif; ?>

            <!-- Trunks: IP peer vs REGISTER/Invite -->
            <section class="os-cx-panel" data-os-cx-panel="auth" role="tabpanel" hidden>
                <div class="os-cx-auth-grid">
                    <div class="os-cx-card">
                        <div class="os-cx-card-head">
                            <h2 class="os-cx-card-title">IP peer trunks</h2>
                            <?php if ($canWrite):
                                $addIpUrl = url('/trunks/create?' . http_build_query([
                                    'carrier_id' => (string) $pid,
                                    'auth_mode' => 'ip',
                                    'return_to' => $returnTo . '?tab=auth',
                                ]));
                                ?>
                                <a class="btn btn-primary btn-sm" href="<?= e($addIpUrl) ?>" title="Add IP peer trunk"><i class="bi bi-plus-lg me-1"></i>Add IP trunk</a>
                            <?php endif; ?>
                        </div>
                        <div class="os-cx-card-body p-0">
                            <div class="table-responsive">
                                <table class="table table-sm os-cx-table mb-0">
                                    <thead><tr><th>Name</th><th>Host / IP</th><th>Port</th><th class="os-num" title="Live concurrent / channel limit">CC</th><th class="os-num" title="Live CPS / CPS limit">CPS</th><th>CAP</th><th>Rounding</th><th>Prefix</th><th>Live</th><th>Status</th><th></th></tr></thead>
                                    <tbody>
                                    <?php if ($ipTrunks === []): ?>
                                        <tr><td colspan="11" class="text-muted text-center py-4">No IP peer trunks for this provider</td></tr>
                                    <?php else: foreach ($ipTrunks as $tr):
                                        $tid = (int) ($tr['id'] ?? 0);
                                        $editUrl = url('/trunks/' . $tid . '/edit?' . http_build_query(['return_to' => $returnTo . '?tab=auth']));
                                        $ap = trim((string) ($tr['add_prefix'] ?? ''));
                                        $ccLbl = $fmtLimit((int) ($tr['_live_cc'] ?? 0), (int) ($tr['max_channels'] ?? 0), !empty($tr['_unlimited_cc']));
                                        $cpsLbl = $fmtLimit((int) ($tr['_live_cps'] ?? 0), (int) ($tr['max_cps'] ?? 0), !empty($tr['_unlimited_cps']));
                                        ?>
                                        <tr>
                                            <td><a href="<?= e($editUrl) ?>"><?= e((string) ($tr['name'] ?? '')) ?></a></td>
                                            <td class="os-mono small"><?= e((string) ($tr['host'] ?? '')) ?></td>
                                            <td><?= e((string) ($tr['port'] ?? '')) ?></td>
                                            <td class="os-num os-mono os-cx-limit" title="Concurrent live / max"><?= e($ccLbl) ?></td>
                                            <td class="os-num os-mono os-cx-limit" title="CPS live / max"><?= e($cpsLbl) ?></td>
                                            <td><?= $capCell($tr) ?></td>
                                            <td><?= $rndCell($tr) ?></td>
                                            <td class="os-mono small"><?= $ap !== '' ? e($ap) : '<span class="text-muted">—</span>' ?></td>
                                            <td><?= $presenceHtml($tr) ?></td>
                                            <td><span class="os-cx-chip"><?= e((string) ($tr['status'] ?? '')) ?></span></td>
                                            <td class="text-end">
                                                <a class="btn btn-outline-secondary btn-sm py-0 px-1" href="<?= e($editUrl) ?>" title="Edit"><i class="bi bi-pencil" aria-hidden="true"></i></a>
                                            </td>
                                        </tr>
                                    <?php endforeach; endif; ?>
                                    </tbody>
                                </table>
                            </div>
                            <div class="os-cx-table-foot">Total Rows: <?= count($ipTrunks) ?> · Media follows the SIP user (not the trunk)</div>
                        </div>
                    </div>
                    <div class="os-cx-card">
                        <div class="os-cx-card-head">
                            <h2 class="os-cx-card-title">Username / password trunks</h2>
                            <?php if ($canWrite):
                                $addAuthUrl = url('/trunks/create?' . http_build_query([
                                    'carrier_id' => (string) $pid,
                                    'auth_mode' => 'register',
                                    'return_to' => $returnTo . '?tab=auth',
                                ]));
                                ?>
                                <a class="btn btn-primary btn-sm" href="<?= e($addAuthUrl) ?>" title="Add REGISTER / Invite trunk"><i class="bi bi-plus-lg"></i></a>
                            <?php endif; ?>
                        </div>
                        <div class="os-cx-card-body p-0">
                            <div class="table-responsive">
                                <table class="table table-sm os-cx-table mb-0">
                                    <thead><tr><th>Name</th><th>Auth</th><th>Username</th><th>Host</th><th class="os-num" title="Live concurrent / channel limit">CC</th><th class="os-num" title="Live CPS / CPS limit">CPS</th><th>CAP</th><th>Rounding</th><th>Prefix</th><th>Live</th><th>Status</th><th></th></tr></thead>
                                    <tbody>
                                    <?php if ($authTrunks === []): ?>
                                        <tr><td colspan="12" class="text-muted text-center py-4">No username/password trunks for this provider</td></tr>
                                    <?php else: foreach ($authTrunks as $tr):
                                        $tid = (int) ($tr['id'] ?? 0);
                                        $editUrl = url('/trunks/' . $tid . '/edit?' . http_build_query(['return_to' => $returnTo . '?tab=auth']));
                                        $mode = (string) ($tr['auth_mode'] ?? '');
                                        $ap = trim((string) ($tr['add_prefix'] ?? ''));
                                        $ccLbl = $fmtLimit((int) ($tr['_live_cc'] ?? 0), (int) ($tr['max_channels'] ?? 0), !empty($tr['_unlimited_cc']));
                                        $cpsLbl = $fmtLimit((int) ($tr['_live_cps'] ?? 0), (int) ($tr['max_cps'] ?? 0), !empty($tr['_unlimited_cps']));
                                        ?>
                                        <tr>
                                            <td><a href="<?= e($editUrl) ?>"><?= e((string) ($tr['name'] ?? '')) ?></a></td>
                                            <td><span class="os-cx-chip"><?= e($authModeLabel($mode)) ?></span></td>
                                            <td class="os-mono"><?= e((string) ($tr['auth_username'] ?? '—')) ?></td>
                                            <td class="os-mono small"><?= e((string) ($tr['host'] ?? '')) ?></td>
                                            <td class="os-num os-mono os-cx-limit" title="Concurrent live / max"><?= e($ccLbl) ?></td>
                                            <td class="os-num os-mono os-cx-limit" title="CPS live / max"><?= e($cpsLbl) ?></td>
                                            <td><?= $capCell($tr) ?></td>
                                            <td><?= $rndCell($tr) ?></td>
                                            <td class="os-mono small"><?= $ap !== '' ? e($ap) : '<span class="text-muted">—</span>' ?></td>
                                            <td><?= $presenceHtml($tr) ?></td>
                                            <td><span class="os-cx-chip"><?= e((string) ($tr['status'] ?? '')) ?></span></td>
                                            <td class="text-end">
                                                <a class="btn btn-outline-secondary btn-sm py-0 px-1" href="<?= e($editUrl) ?>" title="Edit"><i class="bi bi-pencil" aria-hidden="true"></i></a>
                                            </td>
                                        </tr>
                                    <?php endforeach; endif; ?>
                                    </tbody>
                                </table>
                            </div>
                            <div class="os-cx-table-foot">Total Rows: <?= count($authTrunks) ?> · Media follows the SIP user (not the trunk)</div>
                        </div>
                    </div>
                </div>
            </section>

            <!-- Rates -->
            <section class="os-cx-panel" data-os-cx-panel="rates" role="tabpanel" hidden>
                <div class="os-cx-card">
                    <div class="os-cx-card-head">
                        <h2 class="os-cx-card-title">Buy rates</h2>
                        <div class="d-flex gap-2">
                            <a class="btn btn-outline-secondary btn-sm" href="<?= e(url('/provider-rates?carrier_id=' . $pid)) ?>">Open rates</a>
                            <?php if ($canWrite): ?>
                                <a class="btn btn-primary btn-sm" href="<?= e(url('/provider-rates/create?' . http_build_query([
                                    'carrier_id' => (string) $pid,
                                    'return_to' => $returnTo . '?tab=rates',
                                ]))) ?>"><i class="bi bi-plus-lg me-1"></i>Add</a>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="os-cx-card-body p-0">
                        <?php if ($rates === []): ?>
                            <p class="text-muted text-center py-4 mb-0">No buy rates for this provider.</p>
                        <?php else: ?>
                            <div class="os-cx-rates-scroll">
                                <table class="table table-sm os-cx-table os-cx-rates-table mb-0">
                                    <thead>
                                    <tr>
                                        <th scope="col">Prefix</th>
                                        <th scope="col">Destination</th>
                                        <th scope="col" class="os-num">R1</th>
                                        <th scope="col" class="os-num">R2</th>
                                        <th scope="col" class="os-num">Inc</th>
                                        <th scope="col" class="os-cx-rates-act"></th>
                                    </tr>
                                    </thead>
                                    <tbody>
                                    <?php foreach ($rates as $row):
                                        $r1 = (string) ($row['rate'] ?? '');
                                        $r2 = trim((string) ($row['rate_inter'] ?? ''));
                                        if ($r2 === '') {
                                            $r2 = $r1;
                                        }
                                        $ini = (string) ($row['initial_increment'] ?? '');
                                        $sub = (string) ($row['subsequent_increment'] ?? '');
                                        $inc = ($ini !== '' || $sub !== '') ? ($ini . '/' . $sub) : '—';
                                        $tariffId = (int) ($row['id'] ?? 0);
                                        ?>
                                        <tr>
                                            <td class="os-mono"><?= e((string) ($row['prefix'] ?? '')) ?></td>
                                            <td class="small"><?= e((string) ($row['destination'] ?? '—')) ?></td>
                                            <td class="os-num os-mono os-cx-rates-rate"><?= e($r1) ?></td>
                                            <td class="os-num os-mono os-cx-rates-rate"><?= e($r2) ?></td>
                                            <td class="os-num os-mono os-cx-rates-inc"><?= e($inc) ?></td>
                                            <td class="os-cx-rates-act">
                                                <?php if ($tariffId > 0 && $canWrite):
                                                    $tariffEditUrl = url('/provider-rates/' . $tariffId . '/edit?' . http_build_query([
                                                        'return_to' => $returnTo . '?tab=rates',
                                                    ]));
                                                    ?>
                                                    <a class="btn btn-outline-secondary btn-sm py-0 px-1" href="<?= e($tariffEditUrl) ?>" title="Edit rate"><i class="bi bi-pencil"></i></a>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                            <div class="os-cx-table-foot">Total Rows: <?= count($rates) ?> · Inc = initial/billing block</div>
                        <?php endif; ?>
                    </div>
                </div>
            </section>

            <!-- Payment: provider refills only -->
            <section class="os-cx-panel" data-os-cx-panel="payment" role="tabpanel" hidden>
                <div class="os-cx-card">
                    <div class="os-cx-card-head">
                        <h2 class="os-cx-card-title">Provider refills</h2>
                        <div class="d-flex gap-2">
                            <?php if ($canWrite): ?>
                                <a class="btn btn-primary btn-sm" href="<?= e(url('/billing/refill?' . http_build_query([
                                    'target' => 'provider',
                                    'carrier_id' => (string) $pid,
                                    'return_to' => $returnTo . '?tab=payment',
                                ]))) ?>"><i class="bi bi-plus-lg me-1"></i>Add refill</a>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="os-cx-card-body p-0">
                        <div class="table-responsive">
                            <table class="table table-sm os-cx-table mb-0">
                                <thead><tr><th>Description</th><th>Date</th><th>Amount</th><th>Type</th></tr></thead>
                                <tbody>
                                <?php if ($payments === []): ?>
                                    <tr><td colspan="4" class="text-muted text-center py-4">No provider refills yet</td></tr>
                                <?php else: foreach ($payments as $p):
                                    $etype = (string) ($p['entry_type'] ?? '');
                                    $typeLabel = match ($etype) {
                                        'topup' => 'Refill',
                                        'adjustment' => 'Adjustment',
                                        'refund' => 'Refund',
                                        default => $etype,
                                    };
                                    ?>
                                    <tr>
                                        <td><?= e((string) ($p['description'] ?? $p['external_ref'] ?? 'Provider refill')) ?></td>
                                        <td><?= e(fmt_local(isset($p['created_at']) ? (string) $p['created_at'] : null)) ?></td>
                                        <td><?= e($fmtMoney((string) ($p['amount'] ?? '0'), (string) ($p['currency'] ?? $currency))) ?></td>
                                        <td><span class="os-cx-chip"><?= e($typeLabel) ?></span></td>
                                    </tr>
                                <?php endforeach; endif; ?>
                                </tbody>
                            </table>
                        </div>
                        <div class="os-cx-table-foot">Total Rows: <?= count($payments) ?> · Refills / adjustments / refunds only (call buy charges excluded)</div>
                    </div>
                </div>
            </section>

            <!-- Stats -->
            <section class="os-cx-panel" data-os-cx-panel="stats" role="tabpanel" hidden>
                <div class="os-cx-card">
                    <div class="os-cx-card-head">
                        <h2 class="os-cx-card-title">Stats</h2>
                    </div>
                    <div class="os-cx-card-body">
                        <?php require __DIR__ . '/_stats.php'; ?>
                    </div>
                </div>
            </section>

            <!-- Latest Calls -->
            <section class="os-cx-panel" data-os-cx-panel="latest" role="tabpanel" hidden>
                <div class="os-cx-card">
                    <div class="os-cx-card-head">
                        <h2 class="os-cx-card-title">Latest Calls</h2>
                        <a class="btn btn-outline-secondary btn-sm" href="<?= e(url('/cdrs?carrier_id=' . $pid)) ?>">Open CDRs</a>
                    </div>
                    <?php
                    $latestTrunkId = (int) ($providerLatestTrunkId ?? 0);
                    $latestDisposition = (string) ($providerLatestDisposition ?? '');
                    $dispOptions = [
                        '' => 'All dispositions',
                        'ANSWERED' => 'ANSWERED',
                        'FAILED' => 'FAILED',
                        'BUSY' => 'BUSY',
                        'NO_ANSWER' => 'NO_ANSWER',
                        'CANCELLED' => 'CANCELLED',
                    ];
                    ?>
                    <div class="os-cx-card-body border-bottom py-2 px-3">
                        <form method="get" action="<?= e(url($base . '/' . $pid . '/edit')) ?>" class="os-cx-latest-filters">
                            <input type="hidden" name="tab" value="latest">
                            <label class="os-cx-latest-filter">
                                <span>Trunk</span>
                                <select name="trunk_id" class="form-select form-select-sm">
                                    <option value="0">All trunks</option>
                                    <?php foreach ($trunks as $tr):
                                        $tid = (int) ($tr['id'] ?? 0);
                                        if ($tid <= 0) {
                                            continue;
                                        }
                                        $tname = trim((string) ($tr['name'] ?? ('#' . $tid)));
                                        ?>
                                        <option value="<?= e((string) $tid) ?>"<?= $latestTrunkId === $tid ? ' selected' : '' ?>><?= e($tname) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </label>
                            <label class="os-cx-latest-filter">
                                <span>Disposition</span>
                                <select name="disposition" class="form-select form-select-sm">
                                    <?php foreach ($dispOptions as $val => $lbl): ?>
                                        <option value="<?= e((string) $val) ?>"<?= $latestDisposition === (string) $val ? ' selected' : '' ?>><?= e($lbl) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </label>
                            <button type="submit" class="btn btn-sm btn-primary">Apply</button>
                            <?php if ($latestTrunkId > 0 || $latestDisposition !== ''): ?>
                                <a class="btn btn-sm btn-outline-secondary" href="<?= e(url($base . '/' . $pid . '/edit?tab=latest')) ?>">Clear</a>
                            <?php endif; ?>
                        </form>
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
                                <thead><tr><th>SIP user</th><th>Destination</th><th>Trunk</th><th>State</th><th>Duration</th><th>Call-ID</th></tr></thead>
                                <tbody>
                                <?php if ($dialogs === []): ?>
                                    <tr><td colspan="6" class="text-muted text-center py-4">No Rows To Show</td></tr>
                                <?php else: foreach ($dialogs as $d): ?>
                                    <tr>
                                        <td class="os-mono"><?= e((string) ($d['sip_user'] ?? $d['from_user'] ?? '')) ?></td>
                                        <td class="os-mono"><?= e((string) ($d['to_user'] ?? '')) ?></td>
                                        <td class="small"><?= e((string) ($d['trunk_name'] ?? '—')) ?></td>
                                        <td><?= e((string) ($d['state'] ?? $d['state_label'] ?? $d['bucket'] ?? '')) ?></td>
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

        </div>
    </div>
</div>
