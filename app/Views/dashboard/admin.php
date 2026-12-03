<?php
/** @var array $metrics @var bool $showDemo @var bool $isGlobal @var bool $isStaff @var array $counts */
$showMoney = !empty($isStaff) && feature_on('dash.admin.money');
$showKpis = feature_on('dash.admin.kpis');
$showCharts = feature_on('dash.admin.traffic');
$showReports = feature_on('dash.admin.traffic') || feature_on('dash.admin.routing') || feature_on('dash.admin.shortcuts');
$spinner = static function (string $label): string {
    return '<div class="os-dash-loading text-center text-muted py-4">'
        . '<div class="spinner-border spinner-border-sm me-2" role="status" aria-hidden="true"></div>'
        . e($label)
        . '</div>';
};
?>
<div class="os-page-head">
    <div>
        <h1 class="os-page-title">Dashboard</h1>
        <p class="os-page-sub">Live traffic · spend · routing · <?= e(tz_label()) ?></p>
    </div>
    <div class="d-flex flex-wrap gap-2">
        <a class="btn btn-outline-secondary btn-sm" href="<?= e(url('/cdrs')) ?>">CDR</a>
        <a class="btn btn-primary btn-sm" href="<?= e(url('/users')) ?>">Users</a>
    </div>
</div>

<?php if ($showDemo): ?>
    <div class="alert alert-warning">Demo data is present (seeded DEMO rows).</div>
<?php endif; ?>

<div data-os-dash-lazy data-url="<?= e(url('/api/dashboard/section')) ?>">
<?php if (feature_on('dash.admin.host')): ?>
<div class="os-host-grid" data-os-host data-url="<?= e(url('/api/live/host')) ?>">
    <div class="os-kpi os-kpi--amber">
        <div class="lbl">CPU</div>
        <div class="val"><span data-h="cpu_pct">—</span>%</div>
        <div class="sub"><span data-h="cpu_cores">—</span> cores · load <span data-h="load1">—</span></div>
        <div class="os-host-meter" data-h-meter="cpu_pct"><span style="width:0%"></span></div>
    </div>
    <div class="os-kpi os-kpi--blue">
        <div class="lbl">RAM</div>
        <div class="val"><span data-h="ram_pct">—</span>%</div>
        <div class="sub"><span data-h="ram_used_mb">—</span> / <span data-h="ram_total_mb">—</span> MB</div>
        <div class="os-host-meter" data-h-meter="ram_pct"><span style="width:0%"></span></div>
    </div>
    <div class="os-kpi os-kpi--violet">
        <div class="lbl">Disk</div>
        <div class="val"><span data-h="disk_free_gb">—</span> GB</div>
        <div class="sub">free of <span data-h="disk_total_gb">—</span> GB (<span data-h="disk_pct">—</span>% used)</div>
        <div class="os-host-meter" data-h-meter="disk_pct"><span style="width:0%"></span></div>
    </div>
    <div class="os-kpi os-kpi--teal">
        <div class="lbl">Network ↓</div>
        <div class="val"><span data-h="net_rx_mbps">—</span></div>
        <div class="sub">Mbps down · <span data-h="net_iface">—</span></div>
    </div>
    <div class="os-kpi os-kpi--green">
        <div class="lbl">Network ↑</div>
        <div class="val"><span data-h="net_tx_mbps">—</span></div>
        <div class="sub">Mbps up · live sample</div>
    </div>
    <div class="os-kpi os-kpi--slate">
        <div class="lbl">Host</div>
        <div class="val" style="font-size:1rem"><span data-h="hostname">—</span></div>
        <div class="sub" data-h="sampled_at">—</div>
    </div>
</div>
<?php endif; ?>

<?php if ($showKpis): ?>
<div class="mb-3" data-dash-section="kpis"><?= $spinner('Loading traffic KPIs…') ?></div>
<?php endif; ?>

<?php if ($showMoney): ?>
<div class="mb-3" data-dash-section="money"><?= $spinner('Loading buying / selling / profit…') ?></div>
<?php endif; ?>

<?php if ($showCharts): ?>
<div class="mb-3" data-dash-section="charts"><?= $spinner('Loading traffic chart…') ?></div>
<?php endif; ?>

<?php if ($showReports): ?>
<div data-dash-section="reports"><?= $spinner('Loading routing and daily reports…') ?></div>
<?php endif; ?>
</div>
