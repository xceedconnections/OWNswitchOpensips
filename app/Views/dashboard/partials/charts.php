<?php
/** Lightweight traffic + failed (no route CDR scan). @var array $metrics */
$failed = $metrics['failed24'] ?? ['total' => 0, 'attempts' => 0, 'pct' => '0', 'reasons' => []];
$traffic = $metrics['traffic60'] ?? [];
$maxBar = 1;
foreach ($traffic as $b) {
    $maxBar = max($maxBar, (int) ($b['answered'] ?? 0) + (int) ($b['failed'] ?? 0));
}
$stackPx = 140;
?>
<?php if (feature_on('dash.admin.traffic')): ?>
<div class="os-dash-grid os-dash-mid mb-3">
    <div class="os-widget">
        <div class="os-widget-h">
            <h2 class="os-widget-title">Traffic · completed calls, last 60 minutes</h2>
        </div>
        <?php if (!$traffic): ?>
            <div class="os-empty py-4"><div class="os-empty-title">No traffic yet</div><div>Bars appear as CDRs arrive.</div></div>
        <?php else: ?>
            <div class="os-bars" aria-hidden="true">
                <?php foreach ($traffic as $b):
                    $ans = (int) ($b['answered'] ?? 0);
                    $fail = (int) ($b['failed'] ?? 0);
                    $tot = $ans + $fail;
                    $hPx = $tot > 0 ? max(3, (int) round($stackPx * $tot / $maxBar)) : 0;
                    $aPx = $tot > 0 ? max(0, (int) round($hPx * $ans / $tot)) : 0;
                    $fPx = max(0, $hPx - $aPx);
                    ?>
                    <div class="os-bar-stack" title="<?= e(($b['minute'] ?? '') . ': ' . $ans . ' ans / ' . $fail . ' fail') ?>">
                        <div class="os-bar-f" style="height:<?= (int) $fPx ?>px;background:#c5ced8"></div>
                        <div class="os-bar-a" style="height:<?= (int) $aPx ?>px;background:#1a73e8"></div>
                    </div>
                <?php endforeach; ?>
            </div>
            <div class="os-legend">
                <span><i style="background:#1a73e8"></i>Answered</span>
                <span><i style="background:#c5ced8"></i>Not answered</span>
            </div>
        <?php endif; ?>
    </div>

    <div class="os-widget">
        <div class="os-widget-h">
            <h2 class="os-widget-title">Failed calls · 24 h</h2>
            <span class="small text-muted"><?= e((string) ($failed['pct'] ?? '0')) ?>%</span>
        </div>
        <div class="mb-2">
            <strong><?= e(number_format((int) ($failed['total'] ?? 0))) ?></strong>
            <span class="text-muted"> of <?= e(number_format((int) ($failed['attempts'] ?? 0))) ?></span>
        </div>
        <?php foreach (($failed['reasons'] ?? []) as $reason): ?>
            <div class="os-fail-row">
                <div class="meta"><span><?= e($reason['label']) ?> · <?= e((string) $reason['count']) ?></span><span><?= e((string) $reason['pct']) ?>%</span></div>
                <div class="os-fail-track"><div class="os-fail-fill" style="width:<?= e((string) min(100, $reason['pct'])) ?>%"></div></div>
            </div>
        <?php endforeach; ?>
        <?php if (empty($failed['reasons'])): ?>
            <div class="small text-muted">No failed calls in the last 24 hours.</div>
        <?php endif; ?>
        <div class="mt-3"><a class="btn btn-outline-secondary btn-sm" href="<?= e(url('/cdrs')) ?>">View call history</a></div>
    </div>
</div>
<?php endif; ?>
