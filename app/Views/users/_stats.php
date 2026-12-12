<?php
/**
 * ConnexCS-style user Stats tab: SIP tabs + 1h KPIs + scrollable last 100 calls.
 *
 * @var int $userStatsCustomerId
 * @var list<array{id:int,username:string,status:string,connection_mode:string}> $userStatsSips
 * @var int $userStatsActiveSip
 * @var array<string,mixed>|null $userStatsPack
 * @var string $userStatsApiUrl
 */
$sips = is_array($userStatsSips ?? null) ? $userStatsSips : [];
$activeSip = (int) ($userStatsActiveSip ?? 0);
$pack = is_array($userStatsPack ?? null) ? $userStatsPack : null;
$apiUrl = (string) ($userStatsApiUrl ?? '');
$acdFmt = static function (mixed $acd): string {
    $s = (int) round((float) $acd);
    if ($s < 60) {
        return $s . 's';
    }
    $m = intdiv($s, 60);
    $r = $s % 60;
    return $m . 'm ' . $r . 's';
};
$calls = is_array($pack['calls'] ?? null) ? $pack['calls'] : [];
?>
<div class="os-user-stats" data-os-user-stats data-url="<?= e(url($apiUrl)) ?>" data-active-sip="<?= e((string) $activeSip) ?>">
    <?php if ($sips === []): ?>
        <div class="os-empty py-4">
            <div class="os-empty-title">No SIP accounts</div>
            <div>Create a SIP user for this account under SIP Users to see last-hour stats and recent calls.</div>
            <a class="btn btn-sm btn-outline-primary mt-2" href="<?= e(url('/sip-users')) ?>">Open SIP Users</a>
        </div>
    <?php else: ?>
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

        <div class="os-user-stats-body" data-os-user-stats-body>
            <div class="os-user-stats-kpis">
                <div class="os-user-stats-kpi">
                    <div class="lbl">ASR · 1h</div>
                    <div class="val" data-us-asr><?= e((string) ($pack['asr'] ?? '0.00')) ?>%</div>
                    <div class="sub"><span data-us-answered><?= e((string) ($pack['answered'] ?? 0)) ?></span> / <span data-us-attempts><?= e((string) ($pack['attempts'] ?? 0)) ?></span> answered</div>
                </div>
                <div class="os-user-stats-kpi">
                    <div class="lbl">ACD · 1h</div>
                    <div class="val" data-us-acd><?= e($acdFmt($pack['acd'] ?? 0)) ?></div>
                    <div class="sub">Average call duration</div>
                </div>
                <div class="os-user-stats-kpi">
                    <div class="lbl">Charged · 1h</div>
                    <div class="val os-mono" data-us-charged><?= e(fmt_money((string) ($pack['charged'] ?? '0'), 4)) ?></div>
                    <div class="sub">Customer sell</div>
                </div>
                <div class="os-user-stats-kpi">
                    <div class="lbl">Profit · 1h</div>
                    <div class="val os-mono" data-us-profit><?= e(fmt_money((string) ($pack['profit'] ?? '0'), 4)) ?></div>
                    <div class="sub">Sell − buy</div>
                </div>
            </div>

            <div class="os-user-stats-calls-h">
                <strong>Last 100 calls</strong>
                <span class="text-muted small" data-us-sip-label><?= e((string) (($pack['sip']['username'] ?? '') ?: '')) ?></span>
            </div>
            <div class="os-user-stats-calls" data-us-calls>
                <?php if ($calls === []): ?>
                    <div class="os-empty py-3" data-us-empty>
                        <div class="os-empty-title">No recent calls</div>
                        <div>No CDRs for this SIP yet.</div>
                    </div>
                <?php else: ?>
                    <table class="table table-sm mb-0 os-table">
                        <thead>
                        <tr>
                            <th>Time</th>
                            <th>CLI</th>
                            <th>Destination</th>
                            <th>Status</th>
                            <th class="os-num">Talk</th>
                            <th class="os-num">Charged</th>
                            <th class="os-num">Profit</th>
                        </tr>
                        </thead>
                        <tbody data-us-calls-body>
                        <?php foreach ($calls as $c): ?>
                            <tr>
                                <td class="os-mono small"><?= e(fmt_local((string) ($c['setup_at'] ?? ''))) ?></td>
                                <td class="os-mono"><?= e((string) ($c['src'] ?? '')) ?></td>
                                <td class="os-mono"><?= e((string) ($c['dst'] ?? '')) ?></td>
                                <td>
                                    <?php
                                    $disp = (string) ($c['disposition'] ?? '');
                                    $cls = $disp === 'ANSWERED' ? 'text-bg-success' : ($disp === 'BUSY' || $disp === 'NO_ANSWER' ? 'text-bg-warning' : 'text-bg-secondary');
                                    ?>
                                    <span class="badge <?= e($cls) ?>"><?= e($disp !== '' ? $disp : '—') ?></span>
                                    <?php if (($c['sip_code'] ?? '') !== '' && ($c['sip_code'] ?? '') !== '0'): ?>
                                        <span class="small text-muted"><?= e((string) $c['sip_code']) ?></span>
                                    <?php endif; ?>
                                </td>
                                <td class="os-num os-mono"><?= e(fmt_talk($c['duration'] ?? 0, $c['duration_ms'] ?? null)) ?></td>
                                <td class="os-num os-mono"><?= e(fmt_money((string) ($c['charged'] ?? '0'), 4)) ?></td>
                                <td class="os-num os-mono"><?= e(fmt_money((string) ($c['profit'] ?? '0'), 4)) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php endif; ?>
            </div>
        </div>
    <?php endif; ?>
</div>
