<?php
/**
 * Provider Stats: per-trunk KPIs for the selected window.
 *
 * @var list<array<string,mixed>> $providerTrunkStats
 * @var int $providerStatsWindow
 */
$stats = is_array($providerTrunkStats ?? null) ? $providerTrunkStats : [];
$window = (int) ($providerStatsWindow ?? 60);
$windows = [5 => 'Last 5 min', 15 => 'Last 15 min', 30 => 'Last 30 min', 60 => 'Last 1 hour'];
$winLabel = $windows[$window] ?? ('Last ' . $window . ' min');
$acdFmt = static function (mixed $acd): string {
    $s = (int) round((float) $acd);
    if ($s < 60) {
        return $s . 's';
    }
    return intdiv($s, 60) . 'm ' . ($s % 60) . 's';
};
$totalAttempts = 0;
$totalAnswered = 0;
foreach ($stats as $row) {
    $totalAttempts += (int) ($row['attempts'] ?? 0);
    $totalAnswered += (int) ($row['answered'] ?? 0);
}
$totalAsr = $totalAttempts > 0 ? round(100.0 * $totalAnswered / $totalAttempts, 2) : 0.0;
?>
<div class="os-cx-prov-stats">
    <div class="d-flex flex-wrap gap-2 align-items-center mb-3">
        <span class="text-muted small">Window:</span>
        <?php foreach ($windows as $mins => $lab): ?>
            <a class="btn btn-sm <?= $mins === $window ? 'btn-primary' : 'btn-outline-secondary' ?>"
               href="?tab=stats&window=<?= e((string) $mins) ?>"><?= e($lab) ?></a>
        <?php endforeach; ?>
    </div>
    <div class="os-user-stats-kpis mb-3">
        <div class="os-user-stats-kpi">
            <div class="lbl">ASR · <?= e($winLabel) ?></div>
            <div class="val"><?= e(number_format($totalAsr, 2)) ?>%</div>
            <div class="sub"><?= e((string) $totalAnswered) ?> / <?= e((string) $totalAttempts) ?> answered</div>
        </div>
        <div class="os-user-stats-kpi">
            <div class="lbl">Trunks</div>
            <div class="val"><?= e((string) count($stats)) ?></div>
            <div class="sub">With traffic in window</div>
        </div>
    </div>
    <div class="table-responsive">
        <table class="table table-sm os-cx-table mb-0">
            <thead>
            <tr>
                <th>Trunk</th>
                <th>Auth</th>
                <th class="os-num">Attempts</th>
                <th class="os-num">Answered</th>
                <th class="os-num">ASR</th>
                <th class="os-num">ACD</th>
                <th class="os-num">Cost</th>
            </tr>
            </thead>
            <tbody>
            <?php if ($stats === []): ?>
                <tr><td colspan="7" class="text-muted text-center py-4">No traffic in this window</td></tr>
            <?php else: foreach ($stats as $row):
                $asr = (float) ($row['asr'] ?? 0);
                $mode = strtolower((string) ($row['auth_mode'] ?? 'ip'));
                $modeLabel = match ($mode) {
                    'register' => 'REGISTER',
                    'invite' => 'Invite',
                    default => 'IP peer',
                };
                ?>
                <tr>
                    <td>
                        <a href="<?= e(url('/trunks/' . (int) ($row['trunk_id'] ?? 0) . '/edit')) ?>"><?= e((string) ($row['trunk_name'] ?? '—')) ?></a>
                    </td>
                    <td><span class="os-cx-chip"><?= e($modeLabel) ?></span></td>
                    <td class="os-num"><?= e((string) (int) ($row['attempts'] ?? 0)) ?></td>
                    <td class="os-num"><?= e((string) (int) ($row['answered'] ?? 0)) ?></td>
                    <td class="os-num os-mono"><?= e(number_format($asr, 2)) ?>%</td>
                    <td class="os-num os-mono"><?= e($acdFmt($row['acd'] ?? 0)) ?></td>
                    <td class="os-num os-mono"><?= e(fmt_money((string) ($row['cost'] ?? '0'), 4)) ?></td>
                </tr>
            <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
</div>
