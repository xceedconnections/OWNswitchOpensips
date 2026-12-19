<?php
/** Failed + routing + daily + platform. @var array $metrics @var array $counts */
$t = $metrics['today'] ?? [];
$failed = $metrics['failed24'] ?? ['total' => 0, 'attempts' => 0, 'pct' => '0', 'reasons' => []];
$daily = $metrics['daily7'] ?? [];
$routes = $metrics['routes'] ?? [];
$w = $metrics['window60'] ?? [];
$maxMin = 1.0;
foreach ($daily as $d) {
    $maxMin = max($maxMin, (float) ($d['minutes'] ?? 0));
}
$routeAsr = (float) ($w['asr'] ?? 0);
$routeAttempts = (int) ($w['attempts'] ?? 0);
if ($routeAttempts === 0) {
    $routePill = 'No recent calls';
    $routePillClass = 'os-pill';
} elseif ($routeAsr <= 0) {
    $routePill = 'No answers';
    $routePillClass = 'os-pill os-pill-warn';
} elseif ($routeAsr < 30) {
    $routePill = 'Low ASR';
    $routePillClass = 'os-pill os-pill-warn';
} else {
    $routePill = 'Healthy';
    $routePillClass = 'os-pill os-pill-ok';
}
if ($routeAttempts === 0 && $routes !== []) {
    $anyAttempts = 0;
    $anyAnswered = 0;
    foreach ($routes as $route) {
        $anyAttempts += (int) ($route['attempts'] ?? 0);
        $anyAnswered += (int) ($route['answered'] ?? 0);
    }
    if ($anyAttempts > 0) {
        $routeAsr = round(100 * $anyAnswered / $anyAttempts, 1);
        $routeAttempts = $anyAttempts;
        if ($routeAsr <= 0) {
            $routePill = 'No answers';
            $routePillClass = 'os-pill os-pill-warn';
        } elseif ($routeAsr < 30) {
            $routePill = 'Low ASR';
            $routePillClass = 'os-pill os-pill-warn';
        } else {
            $routePill = 'Healthy';
            $routePillClass = 'os-pill os-pill-ok';
        }
    }
}
$showFailed = feature_on('dash.admin.traffic');
$showRouting = feature_on('dash.admin.routing');
?>
<?php if ($showFailed || $showRouting): ?>
<div class="os-dash-grid os-dash-pair mb-3">
    <?php if ($showFailed): ?>
    <div class="os-widget">
        <div class="os-widget-h">
            <h2 class="os-widget-title">Failed calls · summaries</h2>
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
    <?php endif; ?>

    <?php if ($showRouting): ?>
    <div class="os-widget">
        <div class="os-widget-h">
            <h2 class="os-widget-title">Routing</h2>
            <span class="<?= e($routePillClass) ?>"><?= e($routePill) ?></span>
        </div>
        <?php if (!$routes): ?>
            <div class="small text-muted mb-2">No trunk groups yet.</div>
            <a href="<?= e(url('/trunk-groups')) ?>">Create trunk group</a>
        <?php else: ?>
            <?php foreach ($routes as $route): ?>
                <div class="os-route-row">
                    <div>
                        <strong><?= e($route['name']) ?></strong>
                        <span class="badge text-bg-light ms-1"><?= e($route['role']) ?></span>
                        <div class="small text-muted"><?= e($route['status']) ?></div>
                    </div>
                    <div class="text-end small">
                        <div><?= (int) ($route['attempts'] ?? 0) > 0
                            ? e((string) $route['asr']) . '% ASR · ' . e((string) ($route['acd'] ?? '0.0')) . 's ACD'
                            : '— ASR / ACD' ?></div>
                        <div class="text-muted"><?= e((string) ($route['answered'] ?? 0)) ?> / <?= e((string) ($route['attempts'] ?? 0)) ?> answered</div>
                    </div>
                </div>
            <?php endforeach; ?>
            <div class="mt-2"><a href="<?= e(url('/trunk-groups')) ?>">Manage routing</a></div>
        <?php endif; ?>
    </div>
    <?php endif; ?>
</div>
<?php endif; ?>

<?php if (feature_on('dash.admin.traffic') || feature_on('dash.admin.shortcuts')): ?>
<div class="os-dash-grid os-dash-bottom">
    <?php if (feature_on('dash.admin.traffic')): ?>
    <div class="os-widget">
        <div class="os-widget-h">
            <h2 class="os-widget-title">Daily usage · last 7 days</h2>
            <div class="d-flex gap-2">
                <a class="small" href="<?= e(url('/reports/summary-day')) ?>">All usage</a>
                <a class="small" href="<?= e(url('/reports/summary-day-user')) ?>">By user</a>
            </div>
        </div>
        <?php if (!$daily): ?>
            <div class="os-empty py-3"><div class="os-empty-title">No usage yet</div></div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table table-sm mb-0 os-table">
                    <thead>
                    <tr>
                        <th>Day</th>
                        <th class="os-num">Billed</th>
                        <th class="os-num">Attempted</th>
                        <th class="os-num">Failed</th>
                        <th class="os-num">Answer %</th>
                        <th class="os-num">ACD</th>
                        <th>Duration/Min</th>
                        <th class="os-num">Selling</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($daily as $d): ?>
                        <tr>
                            <td class="os-mono"><?= e($d['day']) ?></td>
                            <td class="os-num"><?= e(number_format($d['answered'])) ?></td>
                            <td class="os-num"><?= e(number_format($d['attempts'])) ?></td>
                            <td class="os-num"><?= e(number_format(max(0, $d['attempts'] - $d['answered']))) ?></td>
                            <td class="os-num"><?= e($d['asr']) ?></td>
                            <td class="os-num os-mono"><?= e((string) ($d['acd'] ?? '0.0')) ?>s</td>
                            <td>
                                <div class="d-flex align-items-center gap-2">
                                    <span class="os-mono"><?= e((string) $d['minutes']) ?></span>
                                    <div class="os-usage-bar flex-grow-1"><span style="width:<?= e((string) round(100 * $d['minutes'] / $maxMin)) ?>%"></span></div>
                                </div>
                            </td>
                            <td class="os-num os-mono"><?= e(fmt_money($d['cost'], 2)) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <?php if (feature_on('dash.admin.shortcuts')): ?>
    <div class="os-widget">
        <div class="os-widget-h">
            <h2 class="os-widget-title">Platform</h2>
        </div>
        <div class="row g-3">
            <div class="col-6">
                <div class="lbl small text-muted text-uppercase fw-bold" style="letter-spacing:.06em">Users</div>
                <div class="fs-4 fw-bold"><a href="<?= e(url('/users')) ?>"><?= e(number_format((int) ($counts['customers'] ?? 0))) ?></a></div>
            </div>
            <div class="col-6">
                <div class="lbl small text-muted text-uppercase fw-bold" style="letter-spacing:.06em">Providers</div>
                <div class="fs-4 fw-bold"><a href="<?= e(url('/providers')) ?>"><?= e(number_format((int) ($counts['carriers'] ?? 0))) ?></a></div>
            </div>
            <div class="col-6">
                <div class="lbl small text-muted text-uppercase fw-bold" style="letter-spacing:.06em">Today sell</div>
                <div class="fs-5 fw-bold os-mono"><?= e(fmt_money((string) ($t['spend'] ?? '0'), 2)) ?></div>
            </div>
            <div class="col-6">
                <div class="lbl small text-muted text-uppercase fw-bold" style="letter-spacing:.06em">Yday by now</div>
                <div class="fs-5 fw-bold os-mono"><?= e(fmt_money((string) ($metrics['yesterday_pace'] ?? '0'), 2)) ?></div>
            </div>
        </div>
        <div class="mt-3 d-flex flex-wrap gap-2">
            <a class="btn btn-primary btn-sm" href="<?= e(url('/billing/refill')) ?>">Refill</a>
            <a class="btn btn-outline-secondary btn-sm" href="<?= e(url('/reports/financial')) ?>">Financial</a>
            <a class="btn btn-outline-secondary btn-sm" href="<?= e(url('/settings')) ?>">Settings</a>
        </div>
    </div>
    <?php endif; ?>
</div>
<?php endif; ?>
