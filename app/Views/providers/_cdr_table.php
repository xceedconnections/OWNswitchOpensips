<?php
/** @var list<array<string,mixed>> $cdrs @var string $currency */
$cdrs = is_array($cdrs ?? null) ? $cdrs : [];
$currency = (string) ($currency ?? 'USD');
$showSip = false;
foreach ($cdrs as $c) {
    if (trim((string) ($c['sip_username'] ?? '')) !== '') {
        $showSip = true;
        break;
    }
}
$cols = $showSip ? 9 : 8;
?>
<div class="table-responsive">
    <table class="table table-sm os-cx-table mb-0">
        <thead>
        <tr>
            <th class="text-center" style="width:2.25rem" title="SIP trace"></th>
            <th>Time</th>
            <?php if ($showSip): ?><th>SIP</th><?php endif; ?>
            <th>Src</th>
            <th>Dest</th>
            <th>Trunk</th>
            <th>Disposition</th>
            <th>Duration</th>
            <th>Cost</th>
        </tr>
        </thead>
        <tbody>
        <?php if ($cdrs === []): ?>
            <tr><td colspan="<?= (int) $cols ?>" class="text-muted text-center py-4">No Rows To Show</td></tr>
        <?php else: foreach ($cdrs as $c):
            $dest = (string) (($c['dst_normalized'] ?? '') !== '' ? $c['dst_normalized'] : ($c['dst_raw'] ?? ''));
            $dur = (string) ($c['duration_billable_carrier'] ?? $c['duration_actual'] ?? '0');
            $cost = (string) ($c['carrier_cost'] ?? '0');
            $cur = (string) (($c['currency'] ?? '') !== '' ? $c['currency'] : $currency);
            $n = is_numeric($cost) ? (float) $cost : 0.0;
            $trunk = trim((string) ($c['trunk_name'] ?? ''));
            $sip = trim((string) ($c['sip_username'] ?? ''));
            $cdrId = (int) ($c['id'] ?? 0);
            $hasTrace = !empty($c['has_sip_trace']);
            ?>
            <tr>
                <td class="text-center">
                    <?php if ($cdrId > 0): ?>
                        <a href="<?= e(url('/cdrs/' . $cdrId . '#sip-trace')) ?>" class="btn btn-link btn-sm p-0<?= $hasTrace ? '' : ' text-muted' ?>" title="<?= $hasTrace ? 'Open SIP trace' : 'Open CDR' ?>" aria-label="SIP trace">
                            <i class="bi bi-diagram-3"></i>
                        </a>
                    <?php else: ?>
                        <span class="text-muted">—</span>
                    <?php endif; ?>
                </td>
                <td><?= e(fmt_local(isset($c['setup_at']) ? (string) $c['setup_at'] : null)) ?></td>
                <?php if ($showSip): ?>
                    <td class="os-mono small"><?= $sip !== '' ? e($sip) : '<span class="text-muted">—</span>' ?></td>
                <?php endif; ?>
                <td class="os-mono"><?= e((string) ($c['src'] ?? '')) ?></td>
                <td class="os-mono"><?= e($dest) ?></td>
                <td class="small"><?= $trunk !== '' ? e($trunk) : '<span class="text-muted">—</span>' ?></td>
                <td><?= e((string) ($c['disposition'] ?? '')) ?></td>
                <td><?= e($dur) ?></td>
                <td><?= e('$' . number_format($n, 4, '.', ',') . ' ' . $cur) ?></td>
            </tr>
        <?php endforeach; endif; ?>
        </tbody>
    </table>
</div>
<div class="os-cx-table-foot">Total Rows: <?= count($cdrs) ?></div>
