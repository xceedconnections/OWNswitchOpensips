<?php
/** @var array $metrics @var array $counts */
$w = $metrics['window60'] ?? [];
$t = $metrics['today'] ?? [];
$attention = is_array($metrics['attention'] ?? null) ? $metrics['attention'] : [];
$acdFmt = static function (string $acd): string {
    $s = (int) round((float) $acd);
    return sprintf('%d:%02d', intdiv($s, 60), $s % 60);
};
$flowing = ((int) ($w['attempts'] ?? 0)) > 0;
$needsAttention = $attention !== [];
$routeAsr = (float) ($w['asr'] ?? 0);
$routeAttempts = (int) ($w['attempts'] ?? 0);
if ($routeAttempts === 0) {
    $routePill = 'No recent calls';
} elseif ($routeAsr <= 0) {
    $routePill = 'No answers';
} elseif ($routeAsr < 30) {
    $routePill = 'Low ASR';
} else {
    $routePill = 'Healthy';
}
?>
<div class="os-banner<?= $needsAttention ? ' os-banner--attention' : ($flowing ? ' os-banner--flowing' : '') ?>">
    <div>
        <div class="os-banner-title">
            <?php if ($needsAttention): ?>
                <span class="os-dot os-dot-danger"></span>
                Attention needed
            <?php else: ?>
                <span class="os-dot <?= $flowing ? 'os-dot-ok' : '' ?>" style="<?= $flowing ? '' : 'background:#c9a227' ?>"></span>
                <?= $flowing ? 'Calls flowing' : 'Quiet right now' ?>
            <?php endif; ?>
        </div>
        <div class="small text-muted mt-1">
            <?= e(number_format((int) ($w['attempts'] ?? 0))) ?> attempts in 60 min ·
            <?= e((string) ($w['asr'] ?? '0')) ?>% answered ·
            <?= e(number_format((int) ($counts['customers'] ?? 0))) ?> users ·
            <?= e(number_format((int) ($counts['sip'] ?? 0))) ?> SIP
            <?php if (((int) ($counts['openFraud'] ?? 0)) > 0): ?>
                · <a href="<?= e(url('/fraud')) ?>"><?= e((string) $counts['openFraud']) ?> fraud open</a>
            <?php endif; ?>
        </div>
    </div>
    <?php
    $dashUser = function_exists('current_user') ? current_user() : null;
    if (is_array($dashUser) && \Ownswitch\Services\Access\FeatureVisibilityService::isVendorUser($dashUser)): ?>
        <a class="btn btn-outline-secondary btn-sm" href="<?= e(url('/system/status')) ?>">System status</a>
    <?php endif; ?>
</div>

<?php if ($needsAttention): ?>
<div class="os-attention-window mb-3" role="region" aria-label="Attention needed">
    <div class="os-attention-window-h">
        <span class="os-attention-window-title"><i class="bi bi-exclamation-triangle-fill me-1"></i>Attention needed</span>
        <span class="os-attention-window-count"><?= e((string) count($attention)) ?></span>
    </div>
    <div class="os-attention-window-list">
        <?php foreach ($attention as $item): ?>
            <div class="os-attention-item">
                <div class="os-attention-item-main">
                    <div class="os-attention-item-title"><?= e((string) ($item['title'] ?? '')) ?></div>
                    <div class="os-attention-item-body"><?= e((string) ($item['body'] ?? '')) ?></div>
                </div>
                <?php if (!empty($item['href'])): ?>
                    <a class="btn btn-sm btn-outline-danger" href="<?= e(url((string) $item['href'])) ?>">Open</a>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>
    </div>
</div>
<?php endif; ?>

<?php if (feature_on('dash.admin.kpis')): ?>
<div class="os-dash-grid os-dash-kpis mb-3">
    <div class="os-kpi os-kpi--teal">
        <div class="lbl">Attempts (60 min)</div>
        <div class="val"><?= e(number_format((int) ($w['attempts'] ?? 0))) ?></div>
        <div class="sub"><?= e(number_format((int) ($w['last_min'] ?? 0))) ?> in the last full minute</div>
    </div>
    <div class="os-kpi os-kpi--green">
        <div class="lbl">Answered (60 min)</div>
        <div class="val"><?= e(number_format((int) ($w['answered'] ?? 0))) ?></div>
        <div class="sub">Avg talk <?= e($acdFmt((string) ($w['acd'] ?? '0'))) ?></div>
    </div>
    <div class="os-kpi os-kpi--blue">
        <div class="lbl">Answer rate</div>
        <div class="val"><?= e((string) ($w['asr'] ?? '0')) ?>%</div>
        <div class="sub">Today <?= e((string) ($t['asr'] ?? '0')) ?>%</div>
    </div>
    <div class="os-kpi os-kpi--amber">
        <div class="lbl">Spend (60 min)</div>
        <div class="val os-mono"><?= e(fmt_money((string) ($w['spend'] ?? '0'), 2)) ?></div>
        <div class="sub"><?= e(fmt_money((string) ($t['spend'] ?? '0'), 2)) ?> today</div>
    </div>
    <div class="os-kpi os-kpi--violet">
        <div class="lbl">Users / SIP</div>
        <div class="val"><?= e(number_format((int) ($counts['customers'] ?? 0))) ?></div>
        <div class="sub"><?= e(number_format((int) ($counts['sip'] ?? 0))) ?> active SIP</div>
    </div>
    <div class="os-kpi os-kpi--slate">
        <div class="lbl">Routing</div>
        <div class="val" style="font-size:1.15rem"><?= e($routePill) ?></div>
        <div class="sub"><?= e((string) ($w['answered'] ?? 0)) ?> / <?= e((string) ($w['attempts'] ?? 0)) ?> answered · <?= e((string) ($metrics['trunk_groups'] ?? 0)) ?> groups</div>
    </div>
</div>
<?php endif; ?>
