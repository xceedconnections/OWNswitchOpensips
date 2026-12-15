<?php
/** @var array $cdr @var bool $showCost @var list<array> $legs @var string|null $backUrl */
$legs = $legs ?? [];
$backUrl = is_string($backUrl ?? null) && $backUrl !== '' ? (string) $backUrl : '/cdrs';
$code = (int) ($cdr['sip_response'] ?? 0);
$codeLabel = \Ownswitch\Support\SipCode::label($code);
$mediaPolicy = strtolower((string) ($cdr['media_policy_actual'] ?? $cdr['media_policy_requested'] ?? ''));
$sigIp = trim((string) ($cdr['source_ip'] ?? ''));
$mediaIp = trim((string) ($cdr['media_ip'] ?? ''));
$webIp = \Ownswitch\Support\CallerIp::usable((string) ($webClientIp ?? ''));
$pubIp = trim((string) \Ownswitch\App::config('app.integrations.opensips.public_ip', ''));
// Web dialer: nginx makes signalling look like 127.0.0.1 — show the portal browser IP instead.
if (\Ownswitch\Support\CallerIp::isLocalProxy($sigIp) && $webIp !== '') {
    $sigIp = $webIp;
}
if ($mediaIp === '' || \Ownswitch\Support\CallerIp::isLoopback($mediaIp) || ($pubIp !== '' && $mediaIp === $pubIp && $webIp !== '')) {
    if ($webIp !== '' || $mediaPolicy === 'direct') {
        $userMedia = \Ownswitch\Support\CallerIp::usable($mediaIp);
        if ($userMedia === '' || ($pubIp !== '' && $userMedia === $pubIp)) {
            $userMedia = \Ownswitch\Support\CallerIp::usable($sigIp);
        }
        if ($userMedia === '' || ($pubIp !== '' && $userMedia === $pubIp)) {
            $userMedia = $webIp;
        }
        $mediaIp = $userMedia !== '' ? $userMedia : '—';
    } elseif (in_array($mediaPolicy, ['relay', 'record'], true)) {
        $mediaIp = $pubIp !== '' ? $pubIp . ' (RTPengine relay)' : 'switch RTPengine';
    } else {
        $mediaIp = '—';
    }
}
$dirLabel = match ((string) ($cdr['direction'] ?? '')) {
    'inbound-did', 'inbound' => 'Inbound DID',
    'outbound' => 'Outbound',
    default => ($cdr['direction'] ?? '') !== '' ? (string) $cdr['direction'] : '—',
};
$billed = fmt_duration($cdr['duration_billable_customer'] ?? 0);
$tz = user_timezone();
$disp = strtoupper(trim((string) ($cdr['disposition'] ?? '')));
$dispTone = $disp === 'ANSWERED' ? 'ok' : ($disp === 'BUSY' || $disp === 'NO_ANSWER' ? 'warn' : ($disp !== '' ? 'bad' : 'muted'));
$custRate = trim((string) ($cdr['customer_rate'] ?? '-')) . ' / ' . trim((string) ($cdr['customer_rate_inter'] ?? $cdr['customer_rate'] ?? '-'));
$carrRate = trim((string) ($cdr['carrier_rate'] ?? '-')) . ' / ' . trim((string) ($cdr['carrier_rate_inter'] ?? $cdr['carrier_rate'] ?? '-'));
$providerTrunk = trim(($cdr['carrier_name'] ?? '') . (($cdr['trunk_name'] ?? '') !== '' ? ' / ' . $cdr['trunk_name'] : '')) ?: '-';
$customerSip = trim(($cdr['customer_name'] ?? '-') . ' / ' . ($cdr['sip_username'] ?? '-'));
$sipCodeShow = (($capCode = \Ownswitch\Support\CapBlockNote::code(trim((string) ($cdr['failure_reason'] ?? '')))) !== null
    ? $capCode
    : $codeLabel);
$actualDur = fmt_talk($cdr['duration_actual'] ?? 0, $cdr['duration_ms'] ?? null)
    . (!empty($cdr['duration_ms']) ? ' s (' . (int) $cdr['duration_ms'] . ' ms)' : ' s');
$codecShow = trim((string) ($cdr['codec'] ?? '')) !== ''
    ? \Ownswitch\Support\SipCodecs::displayShort((string) $cdr['codec'])
    : '—';
if ($codecShow === '') {
    $codecShow = '—';
}

$cell = static function (string $label, mixed $value): array {
    $v = $value === null || $value === '' ? '-' : $value;
    return ['label' => $label, 'value' => is_scalar($v) ? (string) $v : '-'];
};

/** @var list<array{title:string,tone:string,icon:string,pairs:list<list<array{label:string,value:string}>>}> $sections */
$sections = [];

$sections[] = [
    'title' => 'Parties & destination',
    'tone' => 'blue',
    'icon' => 'bi-telephone-outbound',
    'pairs' => [
        [$cell('Destination (raw)', $cdr['dst_raw'] ?? '-'), $cell('Destination (normalised)', $cdr['dst_normalized'] ?? '-')],
        [$cell('Provider / Trunk', $showCost ? $providerTrunk : ($cdr['trunk_name'] ?? '-')), $cell('Customer / SIP', $customerSip)],
        [$cell('CallerID', $cdr['src'] ?? '-'), $cell('Direction', $dirLabel)],
        [$cell('Plan prefix (PP)', $cdr['plan_prefix'] ?? '—'), $cell('Description', $cdr['area_description'] ?? '—')],
        [$cell('Matched tariff code', $cdr['dst_prefix'] ?? '-')],
    ],
];

$sections[] = [
    'title' => 'Timing',
    'tone' => 'amber',
    'icon' => 'bi-clock-history',
    'pairs' => array_values(array_filter([
        [$cell('Setup (' . $tz . ')', fmt_local(isset($cdr['setup_at']) ? (string) $cdr['setup_at'] : null)), $cell('End (' . $tz . ')', fmt_local(isset($cdr['end_at']) ? (string) $cdr['end_at'] : null))],
        [$cell('Answer (' . $tz . ')', fmt_local(isset($cdr['answer_at']) ? (string) $cdr['answer_at'] : null)), $cell('Disposition', $disp !== '' ? $disp : '—')],
        $showCost
            ? [$cell('Billed duration (s)', $cdr['duration_billable_customer'] ?? '-'), $cell('Billable customer (s)', $cdr['duration_billable_customer'] ?? '-')]
            : [$cell('Duration', $billed)],
        $showCost
            ? [$cell('Actual duration', $actualDur), $cell('Billable carrier (s)', $cdr['duration_billable_carrier'] ?? '-')]
            : [],
    ])),
];

$ratePairs = [
    $showCost
        ? [$cell('Customer Intra-R1 / Inter-R2', $custRate), $cell('Carrier Intra-R1 / Inter-R2', $carrRate)]
        : [$cell('Customer Intra-R1 / Inter-R2', $custRate)],
    [$cell('Customer I/S', ($cdr['customer_initial'] ?? '-') . '/' . ($cdr['customer_subsequent'] ?? '-')), $cell('Additional time (sec)', $cdr['customer_additional_time'] ?? '0')],
    [$cell('Connection fee', $cdr['customer_connect_fee'] ?? '-'), $cell('Charge (total)', trim(($cdr['customer_charge'] ?? '-') . ' ' . ($cdr['currency'] ?? '')))],
];
if ($showCost) {
    $ratePairs[] = [$cell('Carrier I/S', ($cdr['carrier_initial'] ?? '-') . '/' . ($cdr['carrier_subsequent'] ?? '-')), $cell('Carrier additional time', $cdr['carrier_additional_time'] ?? '0')];
    $ratePairs[] = [$cell('Carrier cost (total)', $cdr['carrier_cost'] ?? '-'), $cell('Gross margin', $cdr['gross_margin'] ?? '-')];
}
$sections[] = [
    'title' => 'Rates & billing',
    'tone' => 'green',
    'icon' => 'bi-currency-dollar',
    'pairs' => $ratePairs,
];

$hangupSideLabel = \Ownswitch\Support\HangupSide::label(isset($cdr['hangup_initiator']) ? (string) $cdr['hangup_initiator'] : null);
$techPairs = [
    [$cell('Hangup initiator', $hangupSideLabel), $cell('Hangup cause', $cdr['hangup_cause'] ?? $cdr['failure_reason'] ?? '—')],
    [$cell('Failure reason', $cdr['failure_reason'] ?? '-'), $showCost ? $cell('SIP code', $sipCodeShow) : $cell('Codec', $codecShow)],
    [$cell('Caller IP', $sigIp !== '' ? $sigIp : '—'), $cell('Signalling IP', $sigIp !== '' ? $sigIp : '—')],
    [$cell('Media IP', $mediaIp), $cell('Codec', $codecShow)],
    [$cell('Recording', $cdr['recording_status'] ?? '-')],
];
if ($showCost) {
    $techPairs[] = [$cell('Media policy (requested / actual)', ($cdr['media_policy_requested'] ?? '-') . ' / ' . ($cdr['media_policy_actual'] ?? '-')), $cell('Rating discrepancy', !empty($cdr['rating_discrepancy']) ? 'YES - investigate' : 'no')];
    $techPairs[] = [$cell('CGRateS cost', $cdr['cgrates_cost'] ?? '-'), $cell('Settlement', $cdr['settlement_status'] ?? '-')];
    $techPairs[] = [$cell('Trunk', $cdr['trunk_name'] ?? '-'), $cell('Carrier', $cdr['carrier_name'] ?? '-')];
}
$techPairs[] = [$cell('Rate plan version', $cdr['customer_rate_plan_version_id'] ?? '-'), $cell('Rating source', $cdr['rating_source'] ?? '-')];
$techPairs[] = [$cell('UUID', $cdr['uuid'] ?? '-'), $cell('External key', $cdr['external_cdr_key'] ?? '-')];
$techPairs[] = [$cell('SIP Call-ID', $cdr['sip_call_id'] ?? '-')];
$sections[] = [
    'title' => 'SIP & technical',
    'tone' => 'slate',
    'icon' => 'bi-hdd-network',
    'pairs' => $techPairs,
];
?>
<div class="os-page-head">
    <div>
        <h1 class="os-page-title">CDR #<?= e($cdr['id']) ?><?= !empty($cdr['is_demo']) ? ' <span class="badge text-bg-warning">DEMO</span>' : '' ?></h1>
        <p class="os-page-sub">Full call detail record</p>
    </div>
    <div class="d-flex gap-2 align-items-center flex-wrap">
        <span class="os-cdr-disp os-cdr-disp--<?= e($dispTone) ?>"><?= e($disp !== '' ? $disp : '—') ?></span>
        <?php if (!empty($cdr['recording_id'])):
            $playUrl = url('/recordings/' . (int) $cdr['recording_id'] . '/play');
            $dlUrl = url('/recordings/' . (int) $cdr['recording_id'] . '/play?download=1');
            $playLabel = trim((string) ($cdr['src'] ?? '')) . ' → ' . trim((string) ($cdr['dst_normalized'] ?? ''));
            ?>
            <button type="button" class="btn btn-outline-primary btn-sm" title="Play recording"
                data-os-play data-src="<?= e($playUrl) ?>" data-download="<?= e($dlUrl) ?>" data-label="<?= e($playLabel) ?>">
                <i class="bi bi-play-circle me-1"></i>Play
            </button>
            <a class="btn btn-outline-secondary btn-sm" href="<?= e($dlUrl) ?>" title="Download recording"><i class="bi bi-download"></i></a>
        <?php endif; ?>
        <a class="btn btn-outline-secondary btn-sm" href="<?= e(url($backUrl)) ?>"><i class="bi bi-arrow-left me-1"></i>Back</a>
    </div>
</div>

<div class="os-cdr-detail">
    <?php foreach ($sections as $sec): ?>
        <section class="os-cdr-sec os-cdr-sec--<?= e($sec['tone']) ?>">
            <header class="os-cdr-sec-h">
                <i class="bi <?= e($sec['icon']) ?>" aria-hidden="true"></i>
                <span><?= e($sec['title']) ?></span>
            </header>
            <div class="os-cdr-grid">
                <?php foreach ($sec['pairs'] as $pair): ?>
                    <?php foreach ($pair as $item): ?>
                        <div class="os-cdr-cell">
                            <div class="os-cdr-cell-lbl"><?= e($item['label']) ?></div>
                            <div class="os-cdr-cell-val os-mono"><?= e($item['value']) ?></div>
                        </div>
                    <?php endforeach; ?>
                    <?php if (count($pair) === 1): ?>
                        <div class="os-cdr-cell os-cdr-cell--spacer" aria-hidden="true"></div>
                    <?php endif; ?>
                <?php endforeach; ?>
            </div>
        </section>
    <?php endforeach; ?>
</div>

<?php
$sipTrace = trim((string) ($cdr['sip_trace'] ?? ''));
$actualTalk = (int) ($cdr['duration_actual'] ?? 0);
$delaySummary = null;
if ($showCost) {
    // Trunk Delayed Bye / MCD settings are authoritative — never infer hold from I/S billable carrier.
    $delaySummary = \Ownswitch\Support\DelayedBye::summarizeCall([
        'sip_trace' => $sipTrace,
        'delay_bye' => $cdr['trunk_delayed_bye'] ?? null,
        'delay_mcd' => $cdr['trunk_delayed_bye_mcd'] ?? null,
        'count_buying' => !empty($cdr['trunk_delayed_bye_count_buying']),
        'actual' => $actualTalk,
    ]);
    // Staff always see Delay BYE / MCD (including 0s → not applied).
    $showDelayMetrics = array_key_exists('trunk_delayed_bye', $cdr)
        || array_key_exists('trunk_delayed_bye_mcd', $cdr)
        || !empty($delaySummary['from_trace'])
        || $sipTrace !== '';
} else {
    $showDelayMetrics = false;
}
$sipTraceView = is_array($sipTraceView ?? null) ? $sipTraceView : \Ownswitch\Support\SipTracePresenter::present($sipTrace, isset($cdr['codec']) ? (string) $cdr['codec'] : null);
$vendorDial = trim((string) ($vendorDial ?? ''));
$usedCodec = isset($usedCodec) ? $usedCodec : ($sipTraceView['codec'] ?? null);
if (($usedCodec === null || $usedCodec === '') && trim((string) ($cdr['codec'] ?? '')) !== '') {
    $usedCodec = \Ownswitch\Support\SipTracePresenter::normalizeCodec((string) $cdr['codec']);
}
if (($usedCodec === null || $usedCodec === '') && !empty($sipTraceView['codec'])) {
    $usedCodec = $sipTraceView['codec'];
}
$usedCodecLabel = '';
$usedCodecDisplay = '';
if ($usedCodec !== null && $usedCodec !== '') {
    $usedCodecLabel = (string) ($sipTraceView['codec_label'] ?? $usedCodec);
    $usedCodecDisplay = \Ownswitch\Support\SipCodecs::displayShort((string) $usedCodec);
    if ($usedCodecDisplay === '') {
        $usedCodecDisplay = (string) $usedCodec;
    }
}
$hangupChip = \Ownswitch\Support\HangupSide::label(isset($cdr['hangup_initiator']) ? (string) $cdr['hangup_initiator'] : null);
if ($hangupChip === '—' && !empty($sipTraceView['delay']['hangup'])) {
    $hangupChip = \Ownswitch\Support\HangupSide::label((string) $sipTraceView['delay']['hangup']);
}
$callPathLinesEarly = is_array($callPathLines ?? null) ? $callPathLines : [];
if ($sipTrace !== '' || $legs !== [] || $showDelayMetrics || $usedCodec || $vendorDial !== '' || $hangupChip !== '—' || $callPathLinesEarly !== []):
?>
<div class="os-panel os-siptrace col-12 overflow-hidden mt-3" id="sip-trace">
    <div class="os-siptrace-head">
        <div class="os-siptrace-head-main">
            <div class="os-siptrace-title"><i class="bi bi-diagram-3" aria-hidden="true"></i> SIP trace</div>
            <p class="os-siptrace-sub mb-0">Call signalling summary, codec, hangup side, and trunk attempts</p>
        </div>
        <div class="os-siptrace-codec" title="Negotiated audio codec from answer SDP (PCMU=ulaw, PCMA=alaw)">
            <span class="os-siptrace-codec-lbl">Codec used</span>
            <strong class="os-siptrace-codec-val os-mono"><?= e($usedCodecDisplay !== '' ? $usedCodecDisplay : '—') ?></strong>
            <?php if ($usedCodecDisplay !== '' && $usedCodecLabel !== '' && $usedCodecLabel !== $usedCodecDisplay && $usedCodecLabel !== $usedCodec): ?>
                <span class="os-siptrace-codec-desc"><?= e($usedCodecLabel) ?></span>
            <?php elseif ($usedCodecDisplay !== '' && strcasecmp($usedCodecDisplay, (string) $usedCodec) !== 0): ?>
                <span class="os-siptrace-codec-desc"><?= e((string) $usedCodec) ?></span>
            <?php endif; ?>
        </div>
    </div>

    <?php
    $capWhy = trim((string) ($cdr['failure_reason'] ?? ''));
    if (\Ownswitch\Support\CapBlockNote::isTrunk($capWhy)):
    ?>
        <div class="os-siptrace-alert is-danger">Vendor error: <?= e($capWhy) ?></div>
    <?php elseif (\Ownswitch\Support\CapBlockNote::isUser($capWhy)): ?>
        <div class="os-siptrace-alert is-danger"><?= e($capWhy) ?></div>
    <?php endif; ?>

    <?php
    $callPathLines = is_array($callPathLines ?? null) ? $callPathLines : [];
    if ($callPathLines === [] && ($legs !== [] || trim((string) ($cdr['trunk_name'] ?? $cdr['carrier_trunk_id'] ?? '')) !== '')) {
        $callPathLines = \Ownswitch\Support\SipCallPathSummary::lines($cdr, $legs);
    }
    if ($callPathLines !== []):
    ?>
        <div class="os-siptrace-section os-siptrace-path">
            <div class="os-siptrace-section-title">Call path</div>
            <div class="os-siptrace-path-list">
                <?php foreach ($callPathLines as $path):
                    $tone = (string) ($path['tone'] ?? '');
                    $toneCls = $tone === 'ok' ? 'is-ok' : ($tone === 'warn' ? 'is-warn' : ($tone === 'bad' ? 'is-bad' : ''));
                    ?>
                    <div class="os-siptrace-path-row <?= e($toneCls) ?>">
                        <span class="os-siptrace-path-role"><?= e((string) ($path['role'] ?? 'Attempt')) ?></span>
                        <p class="os-siptrace-path-text os-mono mb-0"><?= e((string) ($path['text'] ?? '')) ?></p>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    <?php endif; ?>

    <div class="os-siptrace-chips">
        <div class="os-siptrace-chip os-siptrace-chip--wide" title="Request-URI user sent to the carrier trunk (after strip/add prefix)">
            <span class="k">Sent to vendor</span>
            <span class="v os-mono"><?= e($vendorDial !== '' ? $vendorDial : '—') ?></span>
        </div>
        <div class="os-siptrace-chip" title="Negotiated from answer SDP — PCMU=ulaw, PCMA=alaw">
            <span class="k">Codec used</span>
            <span class="v os-mono"><?= e($usedCodecDisplay !== '' ? $usedCodecDisplay : '—') ?></span>
        </div>
        <div class="os-siptrace-chip">
            <span class="k">Dialled</span>
            <span class="v os-mono"><?= e(trim((string) ($cdr['dst_normalized'] ?? $cdr['dst_raw'] ?? '')) !== '' ? (string) ($cdr['dst_normalized'] ?? $cdr['dst_raw']) : '—') ?></span>
        </div>
        <div class="os-siptrace-chip">
            <span class="k">Media</span>
            <span class="v"><?= e($mediaPolicy !== '' ? $mediaPolicy : '—') ?></span>
        </div>
        <div class="os-siptrace-chip">
            <span class="k">Media IP</span>
            <span class="v os-mono"><?= e($mediaIp !== '' ? $mediaIp : '—') ?></span>
        </div>
        <div class="os-siptrace-chip" title="Who sent BYE/CANCEL: SIP user vs carrier trunk ($DLG_dir)">
            <span class="k">Hangup</span>
            <span class="v"><?= e($hangupChip) ?></span>
        </div>
        <?php if ($showDelayMetrics && is_array($delaySummary)): ?>
            <div class="os-siptrace-chip">
                <span class="k">Delay BYE</span>
                <span class="v os-mono"><?= e((string) $delaySummary['delay_bye']) ?>s</span>
            </div>
            <div class="os-siptrace-chip">
                <span class="k">Delay MCD</span>
                <span class="v os-mono"><?= e((string) $delaySummary['delay_mcd']) ?>s</span>
            </div>
            <div class="os-siptrace-chip">
                <span class="k">Hold applied</span>
                <span class="v os-mono"><?= !empty($delaySummary['applied']) ? 'yes' : 'no' ?></span>
            </div>
        <?php endif; ?>
    </div>

    <?php if ($showDelayMetrics && is_array($delaySummary)): ?>
        <div class="os-siptrace-delay">
            <div class="os-siptrace-delay-row">
                <span>Actual talk <strong class="os-mono"><?= e((string) $delaySummary['actual']) ?>s</strong></span>
                <span>Hold added <strong class="os-mono"><?= e((string) $delaySummary['hold']) ?>s</strong><?php
                    if ((int) $delaySummary['hold'] > 0):
                        $parts = [];
                        if ((int) ($delaySummary['mcd_hold'] ?? 0) > 0) {
                            $parts[] = 'MCD ' . (int) $delaySummary['mcd_hold'] . 's';
                        }
                        if ((int) ($delaySummary['bye_hold'] ?? 0) > 0) {
                            $parts[] = 'BYE ' . (int) $delaySummary['bye_hold'] . 's';
                        }
                        if ($parts !== []):
                            ?> <span class="os-mono text-muted">(<?= e(implode(' + ', $parts)) ?>)</span><?php
                        endif;
                    endif;
                ?></span>
                <span>Carrier (delay) <strong class="os-mono"><?= e((string) $delaySummary['carrier_seconds']) ?>s</strong></span>
            </div>
            <?php
                $buyConnected = !empty($delaySummary['buy_uses_hold'])
                    ? (int) $delaySummary['carrier_seconds']
                    : (int) $delaySummary['actual'];
                $buyBillable = isset($cdr['duration_billable_carrier']) ? (int) $cdr['duration_billable_carrier'] : null;
                $buyI = isset($cdr['carrier_initial']) ? (int) $cdr['carrier_initial'] : 0;
                $buyS = isset($cdr['carrier_subsequent']) ? (int) $cdr['carrier_subsequent'] : 0;
                $buyIs = ($buyI > 0 && $buyS > 0) ? ($buyI . '/' . $buyS) : '';
            ?>
            <div class="os-siptrace-delay-note">
                <?php if (!empty($delaySummary['buy_uses_hold'])): ?>
                    Buy connected <span class="os-mono"><?= e((string) $buyConnected) ?>s</span><?php
                        if ($buyBillable !== null): ?> → billable <span class="os-mono"><?= e((string) $buyBillable) ?>s</span><?php endif;
                        if ($buyIs !== ''): ?> at <span class="os-mono"><?= e($buyIs) ?></span><?php endif; ?>
                <?php elseif (!empty($delaySummary['applied']) && empty($delaySummary['count_buying'])): ?>
                    Hold on SIP; buy uses actual (Count in Buying off)<?php
                        if ($buyBillable !== null && $buyIs !== ''): ?> — billable <span class="os-mono"><?= e((string) $buyBillable) ?>s</span> at <span class="os-mono"><?= e($buyIs) ?></span><?php endif; ?>
                <?php else: ?>
                    Buy uses actual talk<?php
                        if ($buyBillable !== null && $buyIs !== ''): ?> — billable <span class="os-mono"><?= e((string) $buyBillable) ?>s</span> at <span class="os-mono"><?= e($buyIs) ?></span><?php endif; ?>
                <?php endif; ?>
            </div>
        </div>
    <?php endif; ?>

    <?php if ($legs !== []): ?>
        <div class="os-siptrace-section">
            <div class="os-siptrace-section-title">Trunk attempts</div>
            <div class="os-siptrace-legs">
                <?php foreach ($legs as $i => $leg):
                    $legWhy = trim((string) ($leg['sip_reason'] ?? ''));
                    $legCap = \Ownswitch\Support\CapBlockNote::code($legWhy);
                    $legIsCap = ($leg['disposition'] ?? '') === 'CAP' || $legCap !== null;
                    $disp = $legIsCap ? 'CAP' : (string) ($leg['disposition'] ?? '—');
                    $codeShow = $legIsCap
                        ? ($legCap ?? 'TCAP')
                        : \Ownswitch\Support\SipCallPathSummary::responseText(
                            (int) ($leg['sip_code'] ?? 0),
                            $legWhy,
                            (string) ($leg['disposition'] ?? '')
                        );
                    $dispClass = match (strtoupper($disp)) {
                        'ANSWERED' => 'is-ok',
                        'BUSY', 'NO_ANSWER', 'CANCELLED' => 'is-warn',
                        'CAP', 'FAILED', 'SUSPENDED' => 'is-bad',
                        default => '',
                    };
                    $attemptNo = (int) ($leg['attempt_no'] ?? ($i + 1));
                    $role = $attemptNo <= 1 ? 'Primary' : ('Failover #' . ($attemptNo - 1));
                    $endpoint = \Ownswitch\Support\SipCallPathSummary::endpoint(
                        (string) ($leg['trunk_host'] ?? ''),
                        (int) ($leg['trunk_port'] ?? 0)
                    );
                    $legNumber = trim((string) ($leg['vendor_dial'] ?? ''));
                    if ($legNumber === '') {
                        $legNumber = trim((string) ($vendorDial !== '' ? $vendorDial : ($cdr['dst_normalized'] ?? $cdr['dst_raw'] ?? '')));
                    }
                    $pathText = \Ownswitch\Support\SipCallPathSummary::sentence(
                        trim((string) ($cdr['src'] ?? '')),
                        $legNumber,
                        (string) ($leg['trunk_name'] ?? ('#' . ($leg['carrier_trunk_id'] ?? '—'))),
                        (string) ($leg['trunk_host'] ?? ''),
                        (int) ($leg['trunk_port'] ?? 0),
                        $codeShow
                    );
                    ?>
                    <div class="os-siptrace-leg <?= e($dispClass) ?>">
                        <div class="os-siptrace-leg-num os-mono">#<?= e((string) $attemptNo) ?></div>
                        <div class="os-siptrace-leg-body">
                            <div class="os-siptrace-leg-top">
                                <strong><?= e($role) ?> · <?= e($leg['trunk_name'] ?? ('#' . ($leg['carrier_trunk_id'] ?? '—'))) ?></strong>
                                <span class="os-siptrace-pill"><?= e($disp) ?></span>
                                <?php if ($showCost): ?><span class="os-siptrace-pill is-muted"><?= e((string) $codeShow) ?></span><?php endif; ?>
                            </div>
                            <div class="os-siptrace-leg-reason os-mono"><?= e($pathText) ?></div>
                            <?php if ($endpoint !== ''): ?>
                                <div class="os-siptrace-leg-meta os-mono">trunk <?= e($endpoint) ?><?php if ($showCost): ?> · media <?= e($mediaIp !== '' ? $mediaIp : '—') ?><?php endif; ?></div>
                            <?php elseif ($showCost): ?>
                                <div class="os-siptrace-leg-meta os-mono">media <?= e($mediaIp !== '' ? $mediaIp : '—') ?></div>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    <?php endif; ?>

    <?php
    $frames = $sipTraceView['frames'] ?? [];
    $showRaw = $sipTrace !== '';
    ?>
    <?php if ($showRaw): ?>
        <div class="os-siptrace-section">
            <div class="os-siptrace-section-title">
                <?= !empty($sipTraceView['has_sdp']) || count($frames) > 1 ? 'Signalling frames' : 'Trace log' ?>
            </div>
            <?php if ($frames !== []): ?>
                <div class="os-siptrace-frames">
                    <?php foreach ($frames as $i => $fr):
                        $dir = (string) ($fr['dir'] ?? 'msg');
                        $cls = match ($dir) {
                            'invite' => 'is-invite',
                            'reply-final' => 'is-ok',
                            'reply-provisional' => 'is-warn',
                            'request' => 'is-req',
                            'log' => 'is-log',
                            default => '',
                        };
                        ?>
                        <details class="os-siptrace-frame <?= e($cls) ?>" <?= $i === 0 ? 'open' : '' ?>>
                            <summary>
                                <span class="os-siptrace-frame-badge"><?= e(strtoupper($dir === 'reply-final' ? '200+' : ($dir === 'reply-provisional' ? '1xx' : $dir))) ?></span>
                                <span class="os-mono"><?= e((string) ($fr['start'] ?? '')) ?></span>
                            </summary>
                            <pre class="os-siptrace-pre os-mono"><?= e((string) ($fr['body'] ?? '')) ?></pre>
                        </details>
                    <?php endforeach; ?>
                </div>
            <?php else: ?>
                <pre class="os-siptrace-pre os-mono"><?= e($sipTrace) ?></pre>
            <?php endif; ?>
        </div>
    <?php endif; ?>
</div>
<?php endif; ?>

