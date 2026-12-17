<?php
/**
 * ConnexCS-style tabbed user edit (/users/{id}/edit only).
 *
 * @var string $title @var string $base @var string $singular @var list<array<string,mixed>> $fields
 * @var array $values @var array<string,string> $errors @var array $existing @var bool $canWrite
 * @var string $customerBalance @var string $customerReserved @var string $customerCurrency
 * @var array{allowed:int,using:int,label:string,unlimited:bool,cps_using?:int,cps_allowed?:int,cps_unlimited?:bool} $customerConcurrent
 * @var string $customerLiveUrl
 * @var list<array<string,mixed>> $sipUsers @var list<array<string,mixed>> $ipEndpoints
 * @var list<array<string,mixed>> $customerPayments @var list<array<string,mixed>> $customerCdrs
 * @var list<array<string,mixed>> $customerDids @var list<array<string,mixed>> $customerDialogs
 * @var ?string $customerDialogsError
 * @var bool $userCapActive @var string $userCapLabel
 * @var bool $userPpActive @var string $userPpLabel
 */
$action = $base . '/' . (int) $existing['id'];
$canWrite = $canWrite ?? true;
$viewOnly = !$canWrite;
$userName = (string) ($existing['name'] ?? $values['name'] ?? 'User');
$status = \Ownswitch\Support\CustomerAccountStatus::normalize(
    (string) ($values['status'] ?? $existing['status'] ?? 'active')
);
$statusLabel = \Ownswitch\Support\CustomerAccountStatus::label($status);
$statusClass = $status === 'active' ? 'ok' : ($status === 'suspended' ? 'danger' : 'muted');
$currency = (string) ($customerCurrency ?? $existing['currency'] ?? 'USD');
$balance = (string) ($customerBalance ?? '0');
$reserved = (string) ($customerReserved ?? '0');
$cc = is_array($customerConcurrent ?? null) ? $customerConcurrent : [
    'using' => 0,
    'allowed' => 0,
    'label' => '0 / 0',
    'unlimited' => false,
    'cps_using' => 0,
    'cps_allowed' => 0,
    'cps_unlimited' => false,
];
$liveUrl = (string) ($customerLiveUrl ?? '');
$sipUsers = is_array($sipUsers ?? null) ? $sipUsers : [];
$sipLivePollUrl = is_string($sipLivePollUrl ?? null) ? (string) $sipLivePollUrl : '';
$ipEndpoints = is_array($ipEndpoints ?? null) ? $ipEndpoints : [];
$payments = is_array($customerPayments ?? null) ? $customerPayments : [];
$ratePlan = is_array($customerRatePlan ?? null) ? $customerRatePlan : null;
$rates = is_array($customerRates ?? null) ? $customerRates : [];
$cdrs = is_array($customerCdrs ?? null) ? $customerCdrs : [];
$dids = is_array($customerDids ?? null) ? $customerDids : [];
$dialogs = is_array($customerDialogs ?? null) ? $customerDialogs : [];
$dialogsError = isset($customerDialogsError) ? (string) $customerDialogsError : null;
$cid = (int) $existing['id'];
$capActive = !empty($userCapActive);
$capLabel = trim((string) ($userCapLabel ?? ''));
$ppActive = !empty($userPpActive);
$ppLabel = trim((string) ($userPpLabel ?? ''));

$fmtLimit = static function (int $using, int $max, bool $unlimited): string {
    $right = ($unlimited || $max < 0) ? '∞' : (string) $max;
    return $using . '/' . $right;
};
$capCell = static function (array $su): string {
    $cap = trim((string) ($su['rate_cap'] ?? ''));
    if ($cap === '' || !is_numeric($cap) || (float) $cap <= 0) {
        return '<span class="text-muted">—</span>';
    }
    $fmt = rtrim(rtrim(number_format((float) $cap, 8, '.', ''), '0'), '.');
    $type = strtolower(trim((string) ($su['rate_cap_type'] ?? '')));
    $typeLbl = $type === 'inter' ? ' Inter' : ($type === 'intra' ? ' Intra' : '');
    return '<span class="badge text-bg-warning text-dark" title="SIP CAP active">CAP ' . e($fmt) . e($typeLbl) . '</span>';
};
$rndCell = static function (array $su): string {
    $lbl = \Ownswitch\Support\RoundingMethod::label($su['rounding_method'] ?? null);
    $up = \Ownswitch\Support\RoundingMethod::normalize($su['rounding_method'] ?? null) === \Ownswitch\Support\RoundingMethod::ROUNDUP;
    $cls = $up ? 'text-bg-warning text-dark' : 'text-bg-secondary';
    return '<span class="badge ' . e($cls) . '" title="Sell charge rounding">' . e($lbl) . '</span>';
};
$mediaLabel = static function (array $su): string {
    $raw = isset($su['media_policy']) ? (string) $su['media_policy'] : '';
    $eff = \Ownswitch\Support\MediaPolicy::resolve($raw !== '' ? $raw : null);
    if ($raw === '' || strtolower($raw) === 'default' || strtolower($raw) === 'inherit') {
        return 'Default (' . match ($eff) {
            'direct' => 'Direct',
            'record' => 'Record',
            default => 'Relay',
        } . ')';
    }
    return match ($eff) {
        'direct' => 'Direct',
        'record' => 'Record',
        default => 'Relay',
    };
};

$sipIpUsers = [];
$sipDynamicUsers = [];
// Header Total CC / CPS from SIP accounts (not customers.max_concurrent_calls).
$sipCcUsing = 0;
$sipCcAllowed = 0;
$sipCcUnlimited = false;
$sipCpsUsing = 0;
$sipCpsAllowed = 0;
$sipCpsUnlimited = false;
foreach ($sipUsers as $su) {
    $mode = strtolower(trim((string) ($su['connection_mode'] ?? '')));
    if ($mode !== 'ip' && $mode !== 'dynamic') {
        // Legacy rows: infer from Allowed IP(s) when connection_mode is empty/unknown.
        $mode = \Ownswitch\Support\SipHosts::parse((string) ($su['sip_host'] ?? '')) !== [] ? 'ip' : 'dynamic';
    }
    if ($mode === 'ip') {
        $sipIpUsers[] = $su;
    } else {
        $sipDynamicUsers[] = $su;
    }
    if (($su['status'] ?? '') !== 'active') {
        continue;
    }
    $sipCcUsing += (int) ($su['_live_cc'] ?? 0);
    $sipCpsUsing += (int) ($su['_live_cps'] ?? 0);
    $ch = (int) ($su['max_channels'] ?? 0);
    if ($ch < 0 || !empty($su['_unlimited_cc'])) {
        $sipCcUnlimited = true;
    } else {
        $sipCcAllowed += $ch;
    }
    $cps = (int) ($su['max_cps'] ?? 0);
    if ($cps < 0 || !empty($su['_unlimited_cps'])) {
        $sipCpsUnlimited = true;
    } elseif ($cps === 0) {
        if (1 > $sipCpsAllowed) {
            $sipCpsAllowed = 1;
        }
    } elseif ($cps > $sipCpsAllowed) {
        $sipCpsAllowed = $cps;
    }
}

$tabs = [
    ['id' => 'main', 'label' => 'Main', 'short' => 'Main', 'icon' => 'bi-grid'],
    ['id' => 'billing', 'label' => 'Billing plan', 'short' => 'Billing', 'icon' => 'bi-receipt'],
    ['id' => 'rates', 'label' => 'Rates', 'short' => 'Rates', 'icon' => 'bi-currency-dollar'],
    ['id' => 'auth', 'label' => 'Auth', 'short' => 'Auth', 'icon' => 'bi-lock'],
    ['id' => 'payment', 'label' => 'Payment', 'short' => 'Pay', 'icon' => 'bi-credit-card'],
    ['id' => 'stats', 'label' => 'Stats', 'short' => 'Stats', 'icon' => 'bi-graph-up'],
    ['id' => 'latest', 'label' => 'Latest Calls', 'short' => 'Calls', 'icon' => 'bi-telephone'],
    ['id' => 'dialogs', 'label' => 'Dialogs', 'short' => 'Dialogs', 'icon' => 'bi-chat-dots'],
    ['id' => 'did', 'label' => 'DID', 'short' => 'DID', 'icon' => 'bi-globe2'],
];

$fmtMoney = static function (string $amt, string $cur): string {
    $n = is_numeric($amt) ? (float) $amt : 0.0;
    return '$' . number_format($n, 2, '.', ',') . ' ' . $cur;
};

$billingFieldNames = [];
foreach ($fields as $f) {
    if ((string) ($f['section'] ?? '') === 'Billing' && empty($f['list_only'])) {
        $billingFieldNames[] = (string) $f['name'];
    }
}
$openBilling = false;
foreach ($billingFieldNames as $bf) {
    if (!empty($errors[$bf])) {
        $openBilling = true;
        break;
    }
}
$initialTab = $openBilling ? 'billing' : 'main';
$tabIds = array_column($tabs, 'id');
$tabQ = strtolower(trim((string) ($_GET['tab'] ?? '')));
if ($tabQ !== '' && in_array($tabQ, $tabIds, true)) {
    $initialTab = $tabQ;
}
?>
<div class="os-cx" data-os-cx-user data-live-url="<?= e($liveUrl) ?>" data-os-cx-initial-tab="<?= e($initialTab) ?>">
    <div class="os-cx-head">
        <div class="os-cx-head-main">
            <h1 class="os-cx-title"><?= e($userName) ?></h1>
            <div class="os-cx-pills">
                <span class="os-cx-pill os-cx-pill--<?= e($statusClass) ?>">Status: <?= e($statusLabel) ?></span>
                <span class="os-cx-pill os-cx-pill--balance" data-os-cx-balance><?= e($fmtMoney($balance, $currency)) ?></span>
                <span class="os-cx-pill os-cx-pill--reserve" data-os-cx-reserve>Reserve balance: <?= e($fmtMoney($reserved, $currency)) ?></span>
                <span class="os-cx-pill os-cx-pill--cc" data-os-cx-cc title="Live concurrent across SIP users / sum of SIP channel limits (∞ if any SIP is unlimited)">
                    Total CC: <strong data-os-cx-cc-using><?= e((string) $sipCcUsing) ?></strong>
                    / <?= $sipCcUnlimited ? '∞' : e((string) $sipCcAllowed) ?>
                </span>
                <span class="os-cx-pill os-cx-pill--cps" data-os-cx-cps title="Live CPS across SIP users / highest SIP CPS (∞ if any SIP is unlimited)">
                    Total CPS: <strong data-os-cx-cps-using><?= e((string) $sipCpsUsing) ?></strong>
                    / <?= $sipCpsUnlimited ? '∞' : e((string) $sipCpsAllowed) ?>
                </span>
                <span class="os-cx-pill os-cx-pill--muted" title="SIP accounts under this user">
                    SIPs: <strong><?= e((string) count($sipUsers)) ?></strong>
                </span>
                <?php if ($ppActive): ?>
                    <span class="os-cx-pill os-cx-pill--warn" title="Plan prefixes (PP) on this user’s rate plan — shared by all SIPs">PP: <?= e($ppLabel) ?></span>
                <?php else: ?>
                    <span class="os-cx-pill os-cx-pill--muted" title="No plan prefixes on this user’s rate plan">PP: none</span>
                <?php endif; ?>
            </div>
            <?php if ($sipUsers !== []): ?>
            <div class="os-cx-entity-strip" aria-label="Per SIP user limits">
                <?php foreach ($sipUsers as $su):
                    $sid = (int) ($su['id'] ?? 0);
                    $uname = (string) ($su['username'] ?? '');
                    $mode = strtolower(trim((string) ($su['connection_mode'] ?? '')));
                    if ($mode !== 'ip' && $mode !== 'dynamic') {
                        $mode = \Ownswitch\Support\SipHosts::parse((string) ($su['sip_host'] ?? '')) !== [] ? 'ip' : 'dynamic';
                    }
                    $modeLbl = $mode === 'ip' ? 'IP' : 'User/pass';
                    $ccLbl = $fmtLimit((int) ($su['_live_cc'] ?? 0), (int) ($su['max_channels'] ?? 0), !empty($su['_unlimited_cc']));
                    $cpsLbl = $fmtLimit((int) ($su['_live_cps'] ?? 0), (int) ($su['max_cps'] ?? 0), !empty($su['_unlimited_cps']));
                    $capRaw = trim((string) ($su['rate_cap'] ?? ''));
                    $hasCap = $capRaw !== '' && is_numeric($capRaw) && (float) $capRaw > 0;
                    $capFmt = $hasCap ? rtrim(rtrim(number_format((float) $capRaw, 8, '.', ''), '0'), '.') : '';
                    $capType = strtolower(trim((string) ($su['rate_cap_type'] ?? '')));
                    $capTypeLbl = $capType === 'inter' ? ' Inter' : ($capType === 'intra' ? ' Intra' : '');
                    $suStatus = (string) ($su['status'] ?? '');
                    $mediaLbl = $mediaLabel($su);
                    $editUrl = $sid > 0 ? url('/sip-users/' . $sid . '/edit') : '#';
                    $asrCool = is_array($su['_asr_cooldown'] ?? null) ? $su['_asr_cooldown'] : null;
                    $asrRem = $asrCool ? max(0, (int) ($asrCool['remaining_sec'] ?? 0)) : 0;
                    $asrUntil = $asrCool ? (int) ($asrCool['until_unix'] ?? 0) : 0;
                    if ($asrRem <= 0 && $asrUntil > time()) {
                        $asrRem = $asrUntil - time();
                    }
                    $asrActive = $asrCool !== null && $asrRem > 0;
                    $asrTitle = $asrActive
                        ? ('ASR cool-down active'
                            . (!empty($asrCool['blocked_ip']) ? ' · IP ' . $asrCool['blocked_ip'] : '')
                            . ' · INVITEs dropped at firewall until timer ends')
                        : ('Open SIP ' . ($uname !== '' ? $uname : ''));
                    ?>
                    <a class="os-cx-entity-chip<?= $suStatus !== 'active' ? ' is-off' : '' ?><?= $asrActive ? ' is-asr-cool' : '' ?>" href="<?= e($editUrl) ?>" title="<?= e($asrTitle) ?>">
                        <span class="os-cx-entity-chip-name">
                            <span class="os-mono"><?= e($uname !== '' ? $uname : '—') ?></span>
                            <span class="os-cx-entity-chip-mode"><?= e($modeLbl) ?></span>
                        </span>
                        <span class="os-cx-entity-chip-metrics">
                            <span class="os-cx-entity-m os-cx-entity-m--cc" title="Concurrent live / max"><em>CC</em> <?= e($ccLbl) ?></span>
                            <span class="os-cx-entity-m os-cx-entity-m--cps" title="CPS live / max"><em>CPS</em> <?= e($cpsLbl) ?></span>
                            <?php if ($hasCap): ?>
                                <span class="os-cx-entity-m os-cx-entity-m--cap" title="SIP CAP active"><em>CAP</em> <?= e($capFmt . $capTypeLbl) ?></span>
                            <?php else: ?>
                                <span class="os-cx-entity-m os-cx-entity-m--off" title="No CAP on this SIP"><em>CAP</em> off</span>
                            <?php endif; ?>
                            <?php
                                $rndLbl = \Ownswitch\Support\RoundingMethod::short($su['rounding_method'] ?? null);
                                $rndFull = \Ownswitch\Support\RoundingMethod::label($su['rounding_method'] ?? null);
                            ?>
                            <span class="os-cx-entity-m<?= \Ownswitch\Support\RoundingMethod::normalize($su['rounding_method'] ?? null) === \Ownswitch\Support\RoundingMethod::ROUNDUP ? ' os-cx-entity-m--cap' : ' os-cx-entity-m--off' ?>" title="Sell charge rounding: <?= e($rndFull) ?>"><em>Rnd</em> <?= e($rndLbl) ?></span>
                            <span class="os-cx-entity-m os-cx-entity-m--media" title="Media policy"><?= e($mediaLbl) ?></span>
                            <?php if ($asrActive): ?>
                                <span class="os-cx-entity-m os-cx-entity-m--asr" title="<?= e($asrTitle) ?>">
                                    <em>ASR</em>
                                    <span class="font-monospace"
                                          data-os-attn-remain
                                          data-remain-sec="<?= e((string) $asrRem) ?>"
                                          data-remain-at="<?= e((string) (int) floor(microtime(true) * 1000)) ?>"><?= e(sprintf('%02d:%02d', intdiv($asrRem, 60), $asrRem % 60)) ?></span>
                                </span>
                            <?php endif; ?>
                        </span>
                    </a>
                <?php endforeach; ?>
            </div>
            <?php else: ?>
            <div class="os-cx-entity-strip os-cx-entity-strip--empty">
                <span class="text-muted small">No SIP users yet — add one under Auth.</span>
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
            <label class="visually-hidden" for="os-cx-nav-select">Section</label>
            <select id="os-cx-nav-select" class="form-select form-select-sm os-cx-nav-select" data-os-cx-nav-select aria-label="User sections">
                <?php foreach ($tabs as $i => $t): ?>
                    <option value="<?= e($t['id']) ?>"<?= $i === 0 ? ' selected' : '' ?>><?= e($t['label']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <nav class="os-cx-nav" aria-label="User sections">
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
            <form method="post" action="<?= e(url($action)) ?>" id="os-cx-user-form" class="os-cx-user-form" novalidate>
                <?= csrf_field() ?>
            <?php endif; ?>

            <!-- Main (Account + Personal — Billing moved to Billing plan) -->
            <section class="os-cx-panel is-active" data-os-cx-panel="main" role="tabpanel">
                <div class="os-cx-card">
                    <div class="os-cx-card-head">
                        <h2 class="os-cx-card-title">Account</h2>
                        <?php if (!$viewOnly): ?>
                            <button type="submit" class="btn btn-primary btn-sm" data-once><i class="bi bi-check2 me-1"></i>Save</button>
                        <?php endif; ?>
                    </div>
                    <div class="os-cx-card-body">
                        <?php
                        $sectionNames = ['Account', 'Personal information'];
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

            <!-- Billing plan (above Rates). Hidden panel fields still submit with this form. -->
            <section class="os-cx-panel" data-os-cx-panel="billing" role="tabpanel" hidden>
                <div class="os-cx-card">
                    <div class="os-cx-card-head">
                        <h2 class="os-cx-card-title">Billing plan</h2>
                        <?php if (!$viewOnly): ?>
                            <button type="submit" class="btn btn-primary btn-sm" data-once><i class="bi bi-check2 me-1"></i>Save</button>
                        <?php endif; ?>
                    </div>
                    <div class="os-cx-card-body">
                        <?php
                        $sectionNames = ['Billing'];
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

            <!-- Rates: plan tariffs (PP, prefix, trunk group, R1/R2, 12/6) -->
            <section class="os-cx-panel" data-os-cx-panel="rates" role="tabpanel" hidden>
                <div class="os-cx-card">
                    <div class="os-cx-card-head">
                        <h2 class="os-cx-card-title">Rates<?php
                            $planLabel = trim((string) ($ratePlan['plan_name'] ?? ''));
                            if ($planLabel !== '') {
                                echo ' · <span class="text-muted fw-normal">' . e($planLabel) . '</span>';
                            }
                        ?></h2>
                        <?php $ratesPlanId = (int) ($ratePlan['rate_plan_id'] ?? 0); if ($ratesPlanId > 0 && $canWrite): ?>
                            <a class="btn btn-outline-secondary btn-sm" href="<?= e(url('/tariffs?rate_plan_id=' . $ratesPlanId)) ?>">Open tariffs</a>
                        <?php endif; ?>
                    </div>
                    <div class="os-cx-card-body p-0">
                        <?php if ($rates === []): ?>
                            <p class="text-muted text-center py-4 mb-0">No rates on this user’s plan.</p>
                        <?php else: ?>
                            <div class="os-cx-rates-scroll">
                                <table class="table table-sm os-cx-table os-cx-rates-table mb-0">
                                    <colgroup>
                                        <col class="os-cx-rates-col-pp">
                                        <col class="os-cx-rates-col-prefix">
                                        <col class="os-cx-rates-col-tg">
                                        <col class="os-cx-rates-col-r">
                                        <col class="os-cx-rates-col-r">
                                        <col class="os-cx-rates-col-inc">
                                        <col class="os-cx-rates-col-act">
                                    </colgroup>
                                    <thead>
                                        <tr>
                                            <th scope="col">PP</th>
                                            <th scope="col">Prefix</th>
                                            <th scope="col">Trunk Group</th>
                                            <th scope="col" class="os-num">R1</th>
                                            <th scope="col" class="os-num">R2</th>
                                            <th scope="col" class="os-num">Inc</th>
                                            <th scope="col" class="os-cx-rates-act"></th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                    <?php foreach ($rates as $row):
                                        $pp = trim((string) ($row['plan_prefix'] ?? ''));
                                        $ppName = trim((string) ($row['plan_prefix_name'] ?? ''));
                                        $ppLabel = $pp !== '' ? $pp : '—';
                                        if ($pp !== '' && $ppName !== '') {
                                            $ppLabel = $pp . ' · ' . $ppName;
                                        }
                                        $r1 = (string) ($row['rate'] ?? '');
                                        $r2 = trim((string) ($row['rate_inter'] ?? ''));
                                        if ($r2 === '') {
                                            $r2 = $r1;
                                        }
                                        $ini = (string) ($row['initial_increment'] ?? '');
                                        $sub = (string) ($row['subsequent_increment'] ?? '');
                                        $inc = ($ini !== '' || $sub !== '') ? ($ini . '/' . $sub) : '—';
                                        $tgId = (int) ($row['routing_plan_id'] ?? 0);
                                        $tg = trim((string) ($row['trunk_group'] ?? ''));
                                        $tariffId = (int) ($row['id'] ?? 0);
                                        ?>
                                        <tr>
                                            <td class="os-mono small" title="<?= e($ppLabel) ?>"><?= e($ppLabel) ?></td>
                                            <td class="os-mono"><?= e((string) ($row['prefix'] ?? '')) ?></td>
                                            <td class="small"><?php
                                                if ($tgId > 0 && $tg !== '') {
                                                    $tgEditUrl = url('/trunk-groups/' . $tgId . '/edit?' . http_build_query([
                                                        'return_to' => '/users/' . $cid . '/edit?tab=rates',
                                                    ]));
                                                    echo '<a class="os-cx-rates-tg-link" href="' . e($tgEditUrl) . '" title="Open trunk group (linked)">' . e($tg) . '</a>';
                                                } elseif ($tg !== '') {
                                                    echo e($tg);
                                                } else {
                                                    echo '<span class="text-muted">— user TG —</span>';
                                                }
                                            ?></td>
                                            <td class="os-num os-mono os-cx-rates-rate"><?= e($r1) ?></td>
                                            <td class="os-num os-mono os-cx-rates-rate"><?= e($r2) ?></td>
                                            <td class="os-num os-mono os-cx-rates-inc"><?= e($inc) ?></td>
                                            <td class="os-cx-rates-act">
                                                <?php if ($tariffId > 0 && $canWrite):
                                                    $tariffEditUrl = url('/tariffs/' . $tariffId . '/edit?' . http_build_query([
                                                        'return_to' => '/users/' . $cid . '/edit?tab=rates',
                                                    ]));
                                                    ?>
                                                    <a class="btn btn-outline-secondary btn-sm py-0 px-1" href="<?= e($tariffEditUrl) ?>" title="Edit tariff"><i class="bi bi-pencil"></i></a>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                            <div class="os-cx-table-foot">Total Rows: <?= count($rates) ?> · Inc = initial/billing block (e.g. 12/6)</div>
                        <?php endif; ?>
                    </div>
                </div>
            </section>

            <!-- Auth: IP-based SIP vs username/password SIP -->
            <section class="os-cx-panel" data-os-cx-panel="auth" role="tabpanel" hidden>
                <div class="os-cx-auth-grid"<?= $sipLivePollUrl !== '' ? ' data-os-sip-live data-url="' . e($sipLivePollUrl) . '" data-interval="10000"' : '' ?>>
                    <div class="os-cx-card">
                        <div class="os-cx-card-head">
                            <h2 class="os-cx-card-title">IP Authentication</h2>
                            <?php if ($canWrite):
                                $addIpSipUrl = url('/sip-users/create?' . http_build_query([
                                    'customer_id' => (string) $cid,
                                    'connection_mode' => 'ip',
                                ]));
                                ?>
                                <a class="btn btn-primary btn-sm" href="<?= e($addIpSipUrl) ?>" title="Create IP-based SIP auth"><i class="bi bi-plus-lg me-1"></i>Add IP SIP</a>
                            <?php endif; ?>
                        </div>
                        <div class="os-cx-card-body p-0">
                            <div class="table-responsive">
                                <table class="table table-sm os-cx-table mb-0">
                                    <thead><tr><th>SIP user</th><th>Allowed IP(s)</th><th>Port</th><th class="os-num" title="Live concurrent / call limit">CC</th><th class="os-num" title="Live CPS / CPS limit">CPS</th><th>CAP</th><th>Rounding</th><th>Media</th><th>Live</th><th>Status</th><th></th></tr></thead>
                                    <tbody>
                                    <?php if ($sipIpUsers === []): ?>
                                        <tr><td colspan="11" class="text-muted text-center py-4">No Rows To Show</td></tr>
                                    <?php else: foreach ($sipIpUsers as $su):
                                        $sid = (int) $su['id'];
                                        $editUrl = url('/sip-users/' . $sid . '/edit');
                                        $hostDisp = (string) ($su['_sip_host_display'] ?? $su['sip_host'] ?? '');
                                        $presence = is_array($su['_presence'] ?? null) ? $su['_presence'] : [];
                                        $ccLbl = $fmtLimit((int) ($su['_live_cc'] ?? 0), (int) ($su['max_channels'] ?? 0), !empty($su['_unlimited_cc']));
                                        $cpsLbl = $fmtLimit((int) ($su['_live_cps'] ?? 0), (int) ($su['max_cps'] ?? 0), !empty($su['_unlimited_cps']));
                                        $mediaLbl = $mediaLabel($su);
                                        $asrCool = is_array($su['_asr_cooldown'] ?? null) ? $su['_asr_cooldown'] : null;
                                        $asrRem = $asrCool ? (int) ($asrCool['remaining_sec'] ?? 0) : 0;
                                        ?>
                                        <tr data-os-sip-live-row data-id="<?= e((string) $sid) ?>">
                                            <td>
                                                <a class="os-mono" href="<?= e($editUrl) ?>"><?= e((string) ($su['username'] ?? '')) ?></a>
                                                <?php if ($asrCool): ?>
                                                    <span class="badge text-bg-danger ms-1"
                                                          title="ASR cool-down active<?= !empty($asrCool['blocked_ip']) ? ' · IP ' . $asrCool['blocked_ip'] : '' ?> · INVITEs dropped at firewall until timer ends">
                                                        ASR cool-down
                                                        <span class="font-monospace"
                                                              data-os-attn-remain
                                                              data-remain-sec="<?= e((string) $asrRem) ?>"
                                                              data-remain-at="<?= e((string) (int) floor(microtime(true) * 1000)) ?>"><?= e(sprintf('%02d:%02d', intdiv($asrRem, 60), $asrRem % 60)) ?></span>
                                                    </span>
                                                <?php endif; ?>
                                            </td>
                                            <td class="os-mono small"><?= e($hostDisp) ?></td>
                                            <td><?= e((string) ($su['sip_port'] ?? '')) ?></td>
                                            <td class="os-num os-mono os-cx-limit" title="Concurrent live / max"><?= e($ccLbl) ?></td>
                                            <td class="os-num os-mono os-cx-limit" title="CPS live / max"><?= e($cpsLbl) ?></td>
                                            <td><?= $capCell($su) ?></td>
                                            <td><?= $rndCell($su) ?></td>
                                            <td><span class="os-cx-chip"><?= e($mediaLbl) ?></span></td>
                                            <td><?php require __DIR__ . '/../partials/sip_live_cell.php'; ?></td>
                                            <td><span class="os-cx-chip"><?= e((string) ($su['status'] ?? '')) ?></span></td>
                                            <td class="text-end">
                                                <a class="btn btn-outline-secondary btn-sm py-0 px-1" href="<?= e($editUrl) ?>" title="Edit"><i class="bi bi-pencil" aria-hidden="true"></i></a>
                                            </td>
                                        </tr>
                                    <?php endforeach; endif; ?>
                                    </tbody>
                                </table>
                            </div>
                            <div class="os-cx-table-foot">Total Rows: <?= count($sipIpUsers) ?> · Media = Direct / Relay / Record</div>
                        </div>
                    </div>
                    <div class="os-cx-card">
                        <div class="os-cx-card-head">
                            <h2 class="os-cx-card-title">SIP User Authentication</h2>
                            <?php if ($canWrite): ?>
                                <a class="btn btn-primary btn-sm" href="<?= e(url('/sip-users/create?customer_id=' . $cid . '&connection_mode=dynamic')) ?>" title="Add username/password SIP user"><i class="bi bi-plus-lg"></i></a>
                            <?php endif; ?>
                        </div>
                        <div class="os-cx-card-body p-0">
                            <div class="table-responsive">
                                <table class="table table-sm os-cx-table mb-0">
                                    <thead><tr><th>Username</th><th class="os-num" title="Live concurrent / call limit">CC</th><th class="os-num" title="Live CPS / CPS limit">CPS</th><th>CAP</th><th>Rounding</th><th>Media</th><th>Live</th><th>Status</th><th></th></tr></thead>
                                    <tbody>
                                    <?php if ($sipDynamicUsers === []): ?>
                                        <tr><td colspan="9" class="text-muted text-center py-4">No Rows To Show</td></tr>
                                    <?php else: foreach ($sipDynamicUsers as $su):
                                        $sid = (int) $su['id'];
                                        $editUrl = url('/sip-users/' . $sid . '/edit');
                                        $presence = is_array($su['_presence'] ?? null) ? $su['_presence'] : [];
                                        $ccLbl = $fmtLimit((int) ($su['_live_cc'] ?? 0), (int) ($su['max_channels'] ?? 0), !empty($su['_unlimited_cc']));
                                        $cpsLbl = $fmtLimit((int) ($su['_live_cps'] ?? 0), (int) ($su['max_cps'] ?? 0), !empty($su['_unlimited_cps']));
                                        $mediaLbl = $mediaLabel($su);
                                        $asrCool = is_array($su['_asr_cooldown'] ?? null) ? $su['_asr_cooldown'] : null;
                                        $asrRem = $asrCool ? (int) ($asrCool['remaining_sec'] ?? 0) : 0;
                                        ?>
                                        <tr data-os-sip-live-row data-id="<?= e((string) $sid) ?>">
                                            <td>
                                                <a class="os-mono" href="<?= e($editUrl) ?>"><?= e((string) ($su['username'] ?? '')) ?></a>
                                                <?php if ($asrCool): ?>
                                                    <span class="badge text-bg-danger ms-1"
                                                          title="ASR cool-down active<?= !empty($asrCool['blocked_ip']) ? ' · IP ' . $asrCool['blocked_ip'] : '' ?> · INVITEs dropped at firewall until timer ends">
                                                        ASR cool-down
                                                        <span class="font-monospace"
                                                              data-os-attn-remain
                                                              data-remain-sec="<?= e((string) $asrRem) ?>"
                                                              data-remain-at="<?= e((string) (int) floor(microtime(true) * 1000)) ?>"><?= e(sprintf('%02d:%02d', intdiv($asrRem, 60), $asrRem % 60)) ?></span>
                                                    </span>
                                                <?php endif; ?>
                                            </td>
                                            <td class="os-num os-mono os-cx-limit" title="Concurrent live / max"><?= e($ccLbl) ?></td>
                                            <td class="os-num os-mono os-cx-limit" title="CPS live / max"><?= e($cpsLbl) ?></td>
                                            <td><?= $capCell($su) ?></td>
                                            <td><?= $rndCell($su) ?></td>
                                            <td><span class="os-cx-chip"><?= e($mediaLbl) ?></span></td>
                                            <td><?php require __DIR__ . '/../partials/sip_live_cell.php'; ?></td>
                                            <td><span class="os-cx-chip"><?= e((string) ($su['status'] ?? '')) ?></span></td>
                                            <td class="text-end">
                                                <a class="btn btn-outline-secondary btn-sm py-0 px-1" href="<?= e($editUrl) ?>" title="Edit"><i class="bi bi-pencil" aria-hidden="true"></i></a>
                                            </td>
                                        </tr>
                                    <?php endforeach; endif; ?>
                                    </tbody>
                                </table>
                            </div>
                            <div class="os-cx-table-foot">Total Rows: <?= count($sipDynamicUsers) ?> · Media = Direct / Relay / Record</div>
                        </div>
                    </div>
                </div>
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
                                <thead><tr><th>Description</th><th>Payment Date</th><th>Total</th><th>Type</th><th></th></tr></thead>
                                <tbody>
                                <?php if ($payments === []): ?>
                                    <tr><td colspan="5" class="text-muted text-center py-4">No Rows To Show</td></tr>
                                <?php else: foreach ($payments as $p): ?>
                                    <tr>
                                        <td><?= e((string) ($p['description'] ?? $p['payment_reference'] ?? '—')) ?></td>
                                        <td><?= e((string) ($p['created_at'] ?? '')) ?></td>
                                        <td><?= e($fmtMoney((string) ($p['amount'] ?? '0'), (string) ($p['currency'] ?? $currency))) ?></td>
                                        <td><span class="os-cx-chip"><?= e((string) ($p['entry_type'] ?? '')) ?></span></td>
                                        <td class="text-end text-nowrap">
                                            <?php if ($canWrite): ?>
                                            <form method="post" action="<?= e(url('/payments/' . (int) $p['id'] . '/delete-log')) ?>" class="d-inline"
                                                  data-confirm="Delete this payment record from the log? The account balance will not change.">
                                                <?= csrf_field() ?>
                                                <input type="hidden" name="return_to" value="<?= e('/users/' . $cid . '/edit?tab=payment') ?>">
                                                <button type="submit" class="btn btn-outline-danger btn-sm" data-once title="Delete log only">Delete</button>
                                            </form>
                                            <?php endif; ?>
                                        </td>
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
                    <?php
                    $latestSipId = (int) ($customerLatestSipId ?? 0);
                    $latestTrunkId = (int) ($customerLatestTrunkId ?? 0);
                    $latestDisposition = (string) ($customerLatestDisposition ?? '');
                    $latestTrunkOptions = is_array($customerLatestTrunkOptions ?? null) ? $customerLatestTrunkOptions : [];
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
                        <form method="get" action="<?= e(url($base . '/' . $cid . '/edit')) ?>" class="os-cx-latest-filters">
                            <input type="hidden" name="tab" value="latest">
                            <label class="os-cx-latest-filter">
                                <span>SIP</span>
                                <select name="sip" class="form-select form-select-sm">
                                    <option value="0">All SIP users</option>
                                    <?php foreach ($sipUsers as $su):
                                        $sid = (int) ($su['id'] ?? 0);
                                        if ($sid <= 0) {
                                            continue;
                                        }
                                        ?>
                                        <option value="<?= e((string) $sid) ?>"<?= $latestSipId === $sid ? ' selected' : '' ?>><?= e((string) ($su['username'] ?? ('#' . $sid))) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </label>
                            <label class="os-cx-latest-filter">
                                <span>Trunk</span>
                                <select name="trunk_id" class="form-select form-select-sm">
                                    <option value="0">All trunks</option>
                                    <?php foreach ($latestTrunkOptions as $opt):
                                        $tid = (int) ($opt['id'] ?? 0);
                                        if ($tid <= 0) {
                                            continue;
                                        }
                                        $tname = trim((string) ($opt['name'] ?? ('#' . $tid)));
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
                            <?php if ($latestSipId > 0 || $latestTrunkId > 0 || $latestDisposition !== ''): ?>
                                <a class="btn btn-sm btn-outline-secondary" href="<?= e(url($base . '/' . $cid . '/edit?tab=latest')) ?>">Clear</a>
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

        </div>
    </div>
</div>
