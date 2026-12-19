<?php
/** Failed calls panel (60-min traffic bars removed). @var array $metrics */
$failed = $metrics['failed24'] ?? ['total' => 0, 'attempts' => 0, 'pct' => '0', 'reasons' => []];
?>
<?php if (feature_on('dash.admin.traffic')): ?>
<div class="os-dash-grid os-dash-mid mb-3">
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
            <div class="small text-muted">No failed calls in the report summaries for today and yesterday.</div>
        <?php endif; ?>
        <div class="mt-3"><a class="btn btn-outline-secondary btn-sm" href="<?= e(url('/cdrs')) ?>">View call history</a></div>
    </div>
</div>
<?php endif; ?>
