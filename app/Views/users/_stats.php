<?php
/**
 * ConnexCS-style user Stats tab: SIP tabs + window KPIs + scrollable CDRs.
 *
 * @var list<array{id:int,username:string,status:string,connection_mode:string}> $userStatsSips
 * @var int $userStatsActiveSip
 * @var int $userStatsWindow
 * @var array<string,mixed>|null $userStatsPack
 * @var string $userStatsApiUrl
 */
$sips = is_array($userStatsSips ?? null) ? $userStatsSips : [];
$activeSip = (int) ($userStatsActiveSip ?? 0);
$window = \Ownswitch\Services\Customers\UserSipStatsService::normalizeMinutes((int) ($userStatsWindow ?? 5));
$pack = is_array($userStatsPack ?? null) ? $userStatsPack : null;
$apiUrl = (string) ($userStatsApiUrl ?? '');
$windows = [
    5 => 'Last 5 min',
    15 => 'Last 15 min',
    30 => 'Last 30 min',
    60 => 'Last 1 hour',
];
$acdFmt = static function (mixed $acd): string {
    $s = (int) round((float) $acd);
    if ($s < 60) {
        return $s . 's';
    }
    return intdiv($s, 60) . 'm ' . ($s % 60) . 's';
};
$winLabel = $windows[$window] ?? ('Last ' . $window . ' min');
$calls = is_array($pack['calls'] ?? null) ? $pack['calls'] : [];
$filterTrunks = is_array($pack['filter_trunks'] ?? null) ? $pack['filter_trunks'] : [];
$filtDisp = (string) (($pack['filters']['disposition'] ?? '') ?: '');
$filtTrunk = (int) ($pack['filters']['trunk_id'] ?? 0);
$attempts = (int) ($pack['attempts'] ?? 0);
$answered = (int) ($pack['answered'] ?? 0);
$failed = (int) ($pack['failed'] ?? max(0, $attempts - $answered));
$asr = (float) ($pack['asr'] ?? 0);
$asrTone = $attempts === 0 ? 'muted' : ($asr >= 60 ? 'good' : ($asr >= 30 ? 'mid' : 'bad'));
$dispositions = [
    '' => 'All dispositions',
    'ANSWERED' => 'ANSWERED',
    'FAILED' => 'FAILED',
    'BUSY' => 'BUSY',
    'NO_ANSWER' => 'NO_ANSWER',
    'CANCELLED' => 'CANCELLED',
];
?>
<div class="os-user-stats"
     data-os-user-stats
     data-url="<?= e(url($apiUrl)) ?>"
     data-active-sip="<?= e((string) $activeSip) ?>"
     data-window="<?= e((string) $window) ?>"
     data-disposition="<?= e($filtDisp) ?>"
     data-trunk-id="<?= e((string) $filtTrunk) ?>">
    <?php if ($sips === []): ?>
        <div class="os-empty py-4">
            <div class="os-empty-title">No SIP accounts</div>
            <div>Create a SIP user for this account under SIP Users to see live stats and recent calls.</div>
            <a class="btn btn-sm btn-outline-primary mt-2" href="<?= e(url('/sip-users')) ?>">Open SIP Users</a>
        </div>
    <?php else: ?>
        <div class="os-user-stats-toolbar">
            <div class="os-user-stats-sips" role="tablist" aria-label="SIP accounts">
                <?php foreach ($sips as $i => $sip):
                    $sid = (int) $sip['id'];
                    $on = $sid === $activeSip || ($activeSip <= 0 && $i === 0);
                    $mode = strtolower((string) ($sip['connection_mode'] ?? ''));
                    $modeLabel = $mode === 'ip' ? 'IP' : 'Dynamic';
                    ?>
                    <button type="button"
                            class="os-user-stats-sip<?= $on ? ' is-active' : '' ?>"
                            data-os-user-stats-sip="<?= e((string) $sid) ?>"
                            role="tab"
                            aria-selected="<?= $on ? 'true' : 'false' ?>">
                        <span class="os-user-stats-sip-name"><?= e((string) $sip['username']) ?></span>
                        <span class="os-user-stats-sip-meta"><?= e($modeLabel) ?><?= ($sip['status'] ?? '') === 'active' ? '' : ' · ' . e((string) ($sip['status'] ?? '')) ?></span>
                    </button>
                <?php endforeach; ?>
            </div>
            <div class="os-user-stats-windows" role="group" aria-label="Stats window">
                <?php foreach ($windows as $mins => $label): ?>
                    <button type="button"
                            class="os-user-stats-win<?= $mins === $window ? ' is-active' : '' ?>"
                            data-os-user-stats-window="<?= e((string) $mins) ?>"><?= e($label) ?></button>
                <?php endforeach; ?>
            </div>
        </div>

        <div class="os-user-stats-body" data-os-user-stats-body>
            <div class="os-user-stats-kpis">
                <div class="os-user-stats-kpi os-user-stats-kpi--<?= e($asrTone) ?>">
                    <div class="lbl">ASR · <span data-us-win-lbl><?= e($winLabel) ?></span></div>
                    <div class="val" data-us-asr><?= e((string) ($pack['asr'] ?? '0.00')) ?>%</div>
                    <div class="sub"><span data-us-answered><?= e((string) $answered) ?></span> / <span data-us-attempts><?= e((string) $attempts) ?></span> answered</div>
                </div>
                <div class="os-user-stats-kpi">
                    <div class="lbl">ACD</div>
                    <div class="val" data-us-acd><?= e($acdFmt($pack['acd'] ?? 0)) ?></div>
                    <div class="sub">Average call duration</div>
                </div>
                <div class="os-user-stats-kpi">
                    <div class="lbl">Charged</div>
                    <div class="val os-mono" data-us-charged><?= e(fmt_money((string) ($pack['charged'] ?? '0'), 4)) ?></div>
                    <div class="sub">Customer sell</div>
                </div>
                <div class="os-user-stats-kpi">
                    <div class="lbl">Profit</div>
                    <div class="val os-mono" data-us-profit><?= e(fmt_money((string) ($pack['profit'] ?? '0'), 4)) ?></div>
                    <div class="sub"><span data-us-failed><?= e((string) $failed) ?></span> failed · sell − buy</div>
                </div>
            </div>

            <div class="os-user-stats-calls-h">
                <div class="os-user-stats-calls-title">
                    <strong>Call detail records</strong>
                    <span class="text-muted small">up to 100 · <span data-us-sip-label><?= e((string) (($pack['sip']['username'] ?? '') ?: '')) ?></span></span>
                    <div class="os-user-stats-filters">
                        <select class="form-select form-select-sm" data-os-user-stats-disposition aria-label="Disposition">
                            <?php foreach ($dispositions as $val => $lab): ?>
                                <option value="<?= e($val) ?>"<?= $filtDisp === $val ? ' selected' : '' ?>><?= e($lab) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <select class="form-select form-select-sm" data-os-user-stats-trunk aria-label="Trunk">
                            <option value="0">All trunks</option>
                            <?php foreach ($filterTrunks as $t): ?>
                                <option value="<?= e((string) ($t['id'] ?? 0)) ?>"<?= $filtTrunk === (int) ($t['id'] ?? 0) ? ' selected' : '' ?>><?= e((string) ($t['label'] ?? '')) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
                <div class="os-user-stats-rows">
                    <span class="os-user-stats-pill" data-us-call-count><?= e((string) count($calls)) ?> rows</span>
                    <button type="button" class="os-user-stats-refresh" data-os-user-stats-refresh title="Refresh CDRs" aria-label="Refresh CDRs">
                        <i class="bi bi-arrow-clockwise" aria-hidden="true"></i>
                    </button>
                </div>
            </div>
            <div class="os-user-stats-calls" data-us-calls>
                <?php if ($calls === []): ?>
                    <div class="os-empty py-4">
                        <div class="os-empty-title">No CDRs in this window</div>
                        <div>Try a wider window or clear disposition / trunk filters.</div>
                    </div>
                <?php else: ?>
                    <table class="table table-sm mb-0 os-table os-user-stats-table">
                        <thead>
                        <tr>
                            <th class="text-center" style="width:2.2rem" title="SIP trace"></th>
                            <th>Time</th>
                            <th>CLI</th>
                            <th>PP</th>
                            <th>Destination</th>
                            <th>Trunk</th>
                            <th>Status</th>
                            <th>SIP / error</th>
                            <th class="os-num">Duration</th>
                            <th>SIP IP</th>
                        </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($calls as $c):
                            $disp = (string) ($c['disposition'] ?? '');
                            $ok = $disp === 'ANSWERED';
                            $cls = $ok ? 'is-ok' : 'is-fail';
                            $badge = $ok ? 'text-bg-success' : ($disp === 'BUSY' || $disp === 'NO_ANSWER' ? 'text-bg-warning' : 'text-bg-secondary');
                            $sipLabel = (string) ($c['sip_code_label'] ?? $c['sip_code_short'] ?? '—');
                            $err = (string) ($c['error'] ?? '');
                            $pp = trim((string) ($c['plan_prefix'] ?? ''));
                            $ip = trim((string) ($c['source_ip'] ?? ''));
                            $trunkName = trim((string) ($c['trunk_name'] ?? ''));
                            $cid = (int) ($c['id'] ?? 0);
                            $hasTrace = !empty($c['has_sip_trace']);
                            ?>
                            <tr class="<?= e($cls) ?>">
                                <td class="text-center">
                                    <a href="<?= e(url('/cdrs/' . $cid . '#sip-trace')) ?>" class="btn btn-link btn-sm p-0<?= $hasTrace ? '' : ' text-muted' ?>" title="<?= $hasTrace ? 'Open SIP trace' : 'Open CDR' ?>" aria-label="SIP trace">
                                        <i class="bi bi-diagram-3"></i>
                                    </a>
                                </td>
                                <td class="os-mono small"><?= e(fmt_local((string) ($c['setup_at'] ?? ''))) ?></td>
                                <td class="os-mono"><?= e((string) ($c['src'] ?? '')) ?></td>
                                <td class="os-mono"><?= $pp !== '' ? e($pp) : '<span class="text-muted">—</span>' ?></td>
                                <td class="os-mono"><?= e((string) ($c['dst'] ?? '')) ?></td>
                                <td class="small"><?= $trunkName !== '' ? e($trunkName) : '<span class="text-muted">—</span>' ?></td>
                                <td><span class="badge <?= e($badge) ?>"><?= e($disp !== '' ? $disp : '—') ?></span></td>
                                <td class="small">
                                    <div class="os-mono"><?= e($sipLabel) ?></div>
                                    <?php if (!$ok && $err !== '' && $err !== $sipLabel): ?>
                                        <div class="text-danger"><?= e($err) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td class="os-num os-mono"><?= e(fmt_talk($c['duration'] ?? 0, $c['duration_ms'] ?? null)) ?></td>
                                <td class="os-mono small"><?= $ip !== '' ? e($ip) : '<span class="text-muted">—</span>' ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php endif; ?>
            </div>
        </div>
    <?php endif; ?>
</div>
