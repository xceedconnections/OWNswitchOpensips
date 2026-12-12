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
if ($showCost) {
    $rows = [
        'UUID' => $cdr['uuid'], 'External key' => $cdr['external_cdr_key'], 'SIP Call-ID' => $cdr['sip_call_id'],
        'Customer' => $cdr['customer_name'] ?? '-', 'SIP user' => $cdr['sip_username'] ?? '-', 'CallerID' => $cdr['src'],
        'Direction' => $dirLabel,
        'Plan prefix (PP)' => $cdr['plan_prefix'] ?? '—',
        'Destination (raw)' => $cdr['dst_raw'], 'Destination (normalised)' => $cdr['dst_normalized'],
        'Description' => $cdr['area_description'] ?? '—',
        'Matched tariff code' => $cdr['dst_prefix'],
        'Setup (' . user_timezone() . ')' => fmt_local(isset($cdr['setup_at']) ? (string) $cdr['setup_at'] : null),
        'Answer (' . user_timezone() . ')' => fmt_local(isset($cdr['answer_at']) ? (string) $cdr['answer_at'] : null),
        'End (' . user_timezone() . ')' => fmt_local(isset($cdr['end_at']) ? (string) $cdr['end_at'] : null),
        'Disposition' => $cdr['disposition'], 'SIP code' => (($capCode = \Ownswitch\Support\CapBlockNote::code(trim((string) ($cdr['failure_reason'] ?? '')))) !== null
            ? $capCode
            : $codeLabel),
        'Hangup initiator' => $cdr['hangup_initiator'] ?? '—',
        'Hangup cause' => $cdr['hangup_cause'] ?? $cdr['failure_reason'] ?? '—',
        'Failure reason' => $cdr['failure_reason'],
        'Caller IP' => $sigIp !== '' ? $sigIp : '—',
        'Signalling IP' => $sigIp !== '' ? $sigIp : '—',
        'Media IP' => $mediaIp,
        'Actual duration' => fmt_talk($cdr['duration_actual'] ?? 0, $cdr['duration_ms'] ?? null)
            . (!empty($cdr['duration_ms']) ? ' s (' . (int) $cdr['duration_ms'] . ' ms)' : ' s'),
        'Billed duration (s)' => $cdr['duration_billable_customer'],
        'Billable customer (s)' => $cdr['duration_billable_customer'],
        'Customer Intra-R1 / Inter-R2' => trim((string) ($cdr['customer_rate'] ?? '-')) . ' / ' . trim((string) ($cdr['customer_rate_inter'] ?? $cdr['customer_rate'] ?? '-')),
        'Customer I/S' => ($cdr['customer_initial'] ?? '-') . '/' . ($cdr['customer_subsequent'] ?? '-'),
        'Additional time (sec)' => $cdr['customer_additional_time'] ?? '0',
        'Connection fee' => $cdr['customer_connect_fee'], 'Charge (total)' => $cdr['customer_charge'] . ' ' . $cdr['currency'],
        'Rate plan version' => $cdr['customer_rate_plan_version_id'], 'Rating source' => $cdr['rating_source'], 'Settlement' => $cdr['settlement_status'],
        'Media policy (requested / actual)' => ($cdr['media_policy_requested'] ?? '-') . ' / ' . ($cdr['media_policy_actual'] ?? '-'), 'Recording' => $cdr['recording_status'],
    ];
} else {
    $rows = [
        'UUID' => $cdr['uuid'], 'External key' => $cdr['external_cdr_key'], 'SIP Call-ID' => $cdr['sip_call_id'],
        'Customer' => $cdr['customer_name'] ?? '-', 'SIP user' => $cdr['sip_username'] ?? '-', 'CallerID' => $cdr['src'],
        'Plan prefix (PP)' => $cdr['plan_prefix'] ?? '—',
        'Destination (raw)' => $cdr['dst_raw'], 'Destination (normalised)' => $cdr['dst_normalized'],
        'Description' => $cdr['area_description'] ?? '—',
        'Matched tariff code' => $cdr['dst_prefix'],
        'Setup (' . user_timezone() . ')' => fmt_local(isset($cdr['setup_at']) ? (string) $cdr['setup_at'] : null),
        'Answer (' . user_timezone() . ')' => fmt_local(isset($cdr['answer_at']) ? (string) $cdr['answer_at'] : null),
        'End (' . user_timezone() . ')' => fmt_local(isset($cdr['end_at']) ? (string) $cdr['end_at'] : null),
        'Disposition' => $cdr['disposition'],
        'Hangup initiator' => $cdr['hangup_initiator'] ?? '—',
        'Hangup cause' => $cdr['hangup_cause'] ?? $cdr['failure_reason'] ?? '—',
        'Failure reason' => $cdr['failure_reason'],
        'Duration' => $billed,
        'Customer Intra-R1 / Inter-R2' => trim((string) ($cdr['customer_rate'] ?? '-')) . ' / ' . trim((string) ($cdr['customer_rate_inter'] ?? $cdr['customer_rate'] ?? '-')),
        'Customer I/S' => ($cdr['customer_initial'] ?? '-') . '/' . ($cdr['customer_subsequent'] ?? '-'),
        'Additional time (sec)' => $cdr['customer_additional_time'] ?? '0',
        'Connection fee' => $cdr['customer_connect_fee'], 'Charge (total)' => $cdr['customer_charge'] . ' ' . $cdr['currency'],
        'Rate plan version' => $cdr['customer_rate_plan_version_id'], 'Rating source' => $cdr['rating_source'], 'Settlement' => $cdr['settlement_status'],
        'Recording' => $cdr['recording_status'],
    ];
}
if ($showCost) {
    $rows += [
        'Provider / Trunk' => trim(($cdr['carrier_name'] ?? '') . (($cdr['trunk_name'] ?? '') !== '' ? ' / ' . $cdr['trunk_name'] : '')) ?: '-',
        'Trunk' => $cdr['trunk_name'] ?? '-', 'Carrier' => $cdr['carrier_name'] ?? '-',
        'Carrier Intra-R1 / Inter-R2' => trim((string) ($cdr['carrier_rate'] ?? '-')) . ' / ' . trim((string) ($cdr['carrier_rate_inter'] ?? $cdr['carrier_rate'] ?? '-')),
        'Carrier I/S' => ($cdr['carrier_initial'] ?? '-') . '/' . ($cdr['carrier_subsequent'] ?? '-'),
        'Carrier additional time' => $cdr['carrier_additional_time'] ?? '0',
        'Billable carrier (s)' => $cdr['duration_billable_carrier'],
        'Carrier cost (total)' => $cdr['carrier_cost'],
        'Gross margin' => $cdr['gross_margin'],
        'CGRateS cost' => $cdr['cgrates_cost'], 'Rating discrepancy' => !empty($cdr['rating_discrepancy']) ? 'YES - investigate' : 'no',
    ];
}
?>
<div class="os-page-head">
    <div>
        <h1 class="os-page-title">CDR #<?= e($cdr['id']) ?><?= !empty($cdr['is_demo']) ? ' <span class="badge text-bg-warning">DEMO</span>' : '' ?></h1>
        <p class="os-page-sub">Full call detail record</p>
    </div>
    <div class="d-flex gap-2">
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
<div class="os-panel col-12 overflow-hidden"><table class="table table-sm mb-0 os-table">
    <?php foreach ($rows as $k => $v): ?>
        <tr><th class="w-50 fw-normal text-muted"><?= e($k) ?></th><td class="os-mono"><?= e($v === null || $v === '' ? '-' : $v) ?></td></tr>
    <?php endforeach; ?>
</table></div>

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
if ($sipTrace !== '' || $legs !== [] || $showDelayMetrics):
?>
<div class="os-panel col-12 overflow-hidden mt-3" id="sip-trace">
    <div class="px-3 py-2 border-bottom fw-semibold"><i class="bi bi-diagram-3 me-1"></i>SIP trace</div>
    <?php
    $capWhy = trim((string) ($cdr['failure_reason'] ?? ''));
    if (\Ownswitch\Support\CapBlockNote::isTrunk($capWhy)):
    ?>
        <div class="px-3 py-2 border-bottom text-danger fw-semibold">Vendor error: <?= e($capWhy) ?></div>
    <?php elseif (\Ownswitch\Support\CapBlockNote::isUser($capWhy)): ?>
        <div class="px-3 py-2 border-bottom text-danger fw-semibold"><?= e($capWhy) ?></div>
    <?php endif; ?>
    <?php if ($showDelayMetrics && is_array($delaySummary)): ?>
        <div class="px-3 py-2 border-bottom small">
            <div class="d-flex flex-wrap gap-3 align-items-baseline mb-1">
                <span><span class="text-muted">Delay BYE</span> <span class="os-mono"><?= e((string) $delaySummary['delay_bye']) ?>s</span></span>
                <span><span class="text-muted">Delay MCD</span> <span class="os-mono"><?= e((string) $delaySummary['delay_mcd']) ?>s</span></span>
                <span><span class="text-muted">Applied</span> <span class="os-mono"><?= $delaySummary['applied'] ? 'yes' : 'no' ?></span></span>
            </div>
            <div class="d-flex flex-wrap gap-3 align-items-baseline text-muted">
                <span>Actual talk <span class="os-mono text-body"><?= e((string) $delaySummary['actual']) ?>s</span></span>
                <span>Hold added <span class="os-mono text-body"><?= e((string) $delaySummary['hold']) ?>s</span><?php
                    if ($delaySummary['hold'] > 0):
                        $parts = [];
                        if ($delaySummary['mcd_hold'] > 0) {
                            $parts[] = 'MCD ' . $delaySummary['mcd_hold'] . 's';
                        }
                        if ($delaySummary['bye_hold'] > 0) {
                            $parts[] = 'BYE ' . $delaySummary['bye_hold'] . 's';
                        }
                        if ($parts !== []):
                            ?> <span class="os-mono">(<?= e(implode(' + ', $parts)) ?>)</span><?php
                        endif;
                    endif;
                ?></span>
                <span>Carrier (delay) <span class="os-mono text-body"><?= e((string) $delaySummary['carrier_seconds']) ?>s</span></span>
                <?php
                    $buyConnected = !empty($delaySummary['buy_uses_hold'])
                        ? (int) $delaySummary['carrier_seconds']
                        : (int) $delaySummary['actual'];
                    $buyBillable = isset($cdr['duration_billable_carrier']) ? (int) $cdr['duration_billable_carrier'] : null;
                    $buyI = isset($cdr['carrier_initial']) ? (int) $cdr['carrier_initial'] : 0;
                    $buyS = isset($cdr['carrier_subsequent']) ? (int) $cdr['carrier_subsequent'] : 0;
                    $buyIs = ($buyI > 0 && $buyS > 0) ? ($buyI . '/' . $buyS) : '';
                ?>
                <?php if (!empty($delaySummary['buy_uses_hold'])): ?>
                    <span class="text-body">Buy connected <span class="os-mono"><?= e((string) $buyConnected) ?>s</span><?php
                        if ($buyBillable !== null):
                            ?> → billable <span class="os-mono"><?= e((string) $buyBillable) ?>s</span><?php
                        endif;
                        if ($buyIs !== ''):
                            ?> at <span class="os-mono"><?= e($buyIs) ?></span><?php
                        endif;
                    ?></span>
                <?php elseif ($delaySummary['applied'] && empty($delaySummary['count_buying'])): ?>
                    <span>Hold on SIP; buy uses actual (Count in Buying off)<?php
                        if ($buyBillable !== null && $buyIs !== ''):
                            ?> — billable <span class="os-mono"><?= e((string) $buyBillable) ?>s</span> at <span class="os-mono"><?= e($buyIs) ?></span><?php
                        endif;
                    ?></span>
                <?php else: ?>
                    <span>Buy uses actual talk<?php
                        if ($buyBillable !== null && $buyIs !== ''):
                            ?> — billable <span class="os-mono"><?= e((string) $buyBillable) ?>s</span> at <span class="os-mono"><?= e($buyIs) ?></span><?php
                        endif;
                    ?></span>
                <?php endif; ?>
            </div>
        </div>
    <?php endif; ?>
    <?php if ($sipTrace !== ''): ?>
        <pre class="mb-0 px-3 py-2 small os-mono" style="white-space:pre-wrap;max-height:28rem;overflow:auto"><?= e($sipTrace) ?></pre>
    <?php endif; ?>
    <?php if ($legs !== []): ?>
    <table class="table table-sm mb-0 os-table">
        <thead><tr><th>#</th><th>Trunk</th><?php if ($showCost): ?><th>Code</th><?php endif; ?><th>Disposition</th><th>Reason</th><?php if ($showCost): ?><th>Media</th><?php endif; ?></tr></thead>
        <tbody>
        <?php foreach ($legs as $leg): ?>
            <tr>
                <td class="os-mono"><?= e((string) ($leg['attempt_no'] ?? '')) ?></td>
                <td><?= e($leg['trunk_name'] ?? ('#' . ($leg['carrier_trunk_id'] ?? '—'))) ?></td>
                <?php
                    $legWhy = trim((string) ($leg['sip_reason'] ?? ''));
                    $legCap = \Ownswitch\Support\CapBlockNote::code($legWhy);
                    $legIsCap = ($leg['disposition'] ?? '') === 'CAP' || $legCap !== null;
                ?>
                <?php if ($showCost): ?><td><?= e($legIsCap ? ($legCap ?? 'TCAP') : ($leg['sip_code_label'] ?? (string) ($leg['sip_code'] ?? '—'))) ?></td><?php endif; ?>
                <td><?= e($legIsCap ? 'CAP' : (string) ($leg['disposition'] ?? '—')) ?></td>
                <td class="small text-muted"><?= e((string) ($leg['sip_reason'] ?? '')) ?></td>
                <?php if ($showCost): ?><td class="os-mono small"><?= e($mediaIp) ?></td><?php endif; ?>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?php endif; ?>
</div>
<?php endif; ?>

