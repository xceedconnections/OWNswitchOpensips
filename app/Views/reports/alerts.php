<?php
/** @var list<array<string,mixed>> $items */
/** @var array<string,array{label:string,help:string,default:bool,enabled:bool}> $catalog */
$items = is_array($items ?? null) ? $items : [];
$catalog = is_array($catalog ?? null) ? $catalog : [];
?>
<div class="os-page">
    <div class="os-page-h d-flex flex-wrap justify-content-between align-items-start gap-2 mb-3">
        <div>
            <h1 class="os-page-title mb-1">Alerts</h1>
            <p class="os-page-sub mb-0">Live attention items for users and trunks · last-hour ASR &amp; ACD where applicable</p>
        </div>
        <a class="btn btn-outline-secondary btn-sm" href="<?= e(url('/settings/system-tools?tab=attention')) ?>">Alert settings</a>
    </div>

    <?php if ($items === []): ?>
        <div class="os-empty">
            <div class="os-empty-title">No active alerts</div>
            <div>ASR, ACD, balance, and limit checks look clear right now.</div>
        </div>
    <?php else: ?>
        <div class="os-table-wrap os-report-card">
            <div class="table-responsive">
                <table class="table table-sm table-hover mb-0 os-table">
                    <thead>
                    <tr>
                        <th>Level</th>
                        <th>Type</th>
                        <th>Alert</th>
                        <th class="os-num">Attempts</th>
                        <th class="os-num">Answered</th>
                        <th class="os-num">ASR</th>
                        <th class="os-num">ACD</th>
                        <th></th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($items as $item):
                        $kind = (string) ($item['kind'] ?? '');
                        $label = (string) ($catalog[$kind]['label'] ?? $kind);
                        $level = (string) ($item['level'] ?? 'warn');
                        $hasMetrics = array_key_exists('asr', $item) || array_key_exists('acd', $item);
                        ?>
                        <tr class="<?= $level === 'critical' ? 'os-report-row--bad' : '' ?>">
                            <td>
                                <span class="badge <?= $level === 'critical' ? 'text-bg-danger' : 'text-bg-warning' ?>">
                                    <?= e(strtoupper($level)) ?>
                                </span>
                            </td>
                            <td class="small text-muted"><?= e($label) ?></td>
                            <td>
                                <div class="fw-semibold"><?= e((string) ($item['title'] ?? '')) ?></div>
                                <div class="small text-muted"><?= e((string) ($item['body'] ?? '')) ?></div>
                            </td>
                            <td class="os-num"><?= $hasMetrics ? e((string) ($item['attempts'] ?? '—')) : '—' ?></td>
                            <td class="os-num"><?= $hasMetrics ? e((string) ($item['answered'] ?? '—')) : '—' ?></td>
                            <td class="os-num"><?= $hasMetrics ? asr_pill($item['asr'] ?? 0) : '—' ?></td>
                            <td class="os-num"><?= $hasMetrics ? acd_pill($item['acd'] ?? 0) : '—' ?></td>
                            <td class="text-end">
                                <?php if (!empty($item['href'])): ?>
                                    <a class="btn btn-sm btn-outline-secondary" href="<?= e(url((string) $item['href'])) ?>">Open</a>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    <?php endif; ?>
</div>
