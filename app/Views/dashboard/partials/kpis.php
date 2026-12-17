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
<div class="os-banner<?= $flowing ? ' os-banner--flowing' : '' ?>">
    <div>
        <div class="os-banner-title">
            <span class="os-dot <?= $flowing ? 'os-dot-ok' : '' ?>" style="<?= $flowing ? '' : 'background:#c9a227' ?>"></span>
            <?= $flowing ? 'Calls flowing' : 'Quiet right now' ?>
        </div>
        <div class="small text-muted mt-1">
            <?= e(number_format((int) ($w['attempts'] ?? 0))) ?> attempts in 60 min ·
            <?= e((string) ($w['asr'] ?? '0')) ?>% answered ·
            <?= e(number_format((int) ($metrics['traffic_users'] ?? 0))) ?> users ·
            <?= e(number_format((int) ($metrics['traffic_sips'] ?? 0))) ?> SIP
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
<div class="os-attention-slider mb-3" data-os-attention-slider data-interval="6000" data-os-attn-snooze-ms="900000" role="region" aria-roledescription="carousel" aria-label="Attention needed">
    <button type="button" class="os-attention-nav os-attention-prev" data-os-attn-prev aria-label="Previous attention">
        <i class="bi bi-chevron-left" aria-hidden="true"></i>
    </button>
    <div class="os-attention-stage">
        <div class="os-attention-track">
            <?php foreach ($attention as $i => $item):
                $kind = (string) ($item['kind'] ?? 'alert');
                $entity = (string) ($item['entity_id'] ?? ($item['title'] ?? ''));
                $snoozeKey = $kind . '|' . $entity;
                ?>
                <div class="os-attention-slide<?= $i === 0 ? ' is-active' : '' ?>"
                     data-os-attn-slide
                     data-os-attn-key="<?= e($snoozeKey) ?>"
                     <?= $i === 0 ? ' aria-hidden="false"' : ' aria-hidden="true"' ?>>
                    <button type="button" class="os-attention-dismiss" data-os-attn-dismiss title="Hide for 15 minutes" aria-label="Hide this alert for 15 minutes">
                        <i class="bi bi-x-lg" aria-hidden="true"></i>
                    </button>
                    <div class="os-attention-slide-kicker">
                        <i class="bi bi-exclamation-triangle-fill" aria-hidden="true"></i>
                        Attention <span data-os-attn-pos><?= e((string) ($i + 1)) ?></span> / <span data-os-attn-total><?= e((string) count($attention)) ?></span>
                    </div>
                    <div class="os-attention-slide-title"><?= e((string) ($item['title'] ?? '')) ?></div>
                    <div class="os-attention-slide-body">
                        <?= e((string) ($item['body'] ?? '')) ?>
                        <?php if (($item['kind'] ?? '') === 'asr_cooldown_block' && isset($item['remaining_sec'])):
                            $attnRem = max(0, (int) $item['remaining_sec']);
                            ?>
                            <div class="mt-2 fw-semibold font-monospace">
                                Time left:
                                <span data-os-attn-remain
                                      data-remain-sec="<?= e((string) $attnRem) ?>"
                                      data-remain-at="<?= e((string) (int) floor(microtime(true) * 1000)) ?>"><?= e(sprintf('%02d:%02d', intdiv($attnRem, 60), $attnRem % 60)) ?></span>
                            </div>
                        <?php endif; ?>
                    </div>
                    <?php if (!empty($item['href'])): ?>
                        <a class="btn btn-sm btn-outline-danger mt-2" href="<?= e(url((string) $item['href'])) ?>">Open</a>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        </div>
        <?php if (count($attention) > 1): ?>
            <div class="os-attention-dots" data-os-attn-dots>
                <?php foreach ($attention as $i => $_): ?>
                    <button type="button" class="os-attention-dot<?= $i === 0 ? ' is-active' : '' ?>" data-os-attn-dot="<?= e((string) $i) ?>" aria-label="Show attention <?= e((string) ($i + 1)) ?>"></button>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
    <button type="button" class="os-attention-nav os-attention-next" data-os-attn-next aria-label="Next attention">
        <i class="bi bi-chevron-right" aria-hidden="true"></i>
    </button>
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
        <div class="sub">Today <?= e((string) ($t['asr'] ?? '0')) ?>% · ACD <?= e($acdFmt((string) ($w['acd'] ?? '0'))) ?></div>
    </div>
    <div class="os-kpi os-kpi--amber">
        <div class="lbl">Spend (60 min)</div>
        <div class="val os-mono"><?= e(fmt_money((string) ($w['spend'] ?? '0'), 2)) ?></div>
        <div class="sub"><?= e(fmt_money((string) ($t['spend'] ?? '0'), 2)) ?> today</div>
    </div>
    <div class="os-kpi os-kpi--green">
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
