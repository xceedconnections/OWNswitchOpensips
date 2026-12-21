<?php
/**
 * @var list<array<string,mixed>> $rows
 * @var bool $isCustomer
 * @var bool $canRenew
 * @var bool $canRelease
 */
?>
<div class="os-page-head">
    <div>
        <h1 class="os-page-title"><?= $isCustomer ? 'My DIDs' : 'DID Assignments' ?></h1>
        <p class="os-page-sub">Buying date, expiry, and where each number rings. Renewal opens 7 days before expiry and adds the retention days onto the current expiry. Release returns the number to inventory. An IP or SIP username stays while another DID still uses it, and is removed when the last DID on that connection is released. Charges already taken are not refunded.</p>
    </div>
</div>

<div class="os-table-wrap os-list-card">
    <?php if ($rows === []): ?>
        <div class="os-empty"><div class="os-empty-title">No DIDs yet</div></div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table table-sm align-middle mb-0">
                <thead>
                    <tr>
                        <th>Number</th>
                        <th>Country</th>
                        <?php if (!$isCustomer): ?><th>User</th><?php endif; ?>
                        <th>Connection</th>
                        <th>Destination</th>
                        <th>Bought</th>
                        <th>Expires</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($rows as $row): ?>
                    <?php
                    $mode = (string) ($row['connection_mode'] ?? '');
                    $label = 'Not connected';
                    $dest = '—';
                    if (!empty($row['sip_account_id'])) {
                        if ($mode === 'ip' || (string) ($row['dest_type'] ?? '') === 'ip') {
                            $label = 'IP connection';
                            $host = (string) ($row['sip_host'] ?: $row['destination'] ?: '—');
                            $dest = $host . ':' . (string) ($row['sip_port'] ?? '5060');
                        } else {
                            $label = 'SIP username';
                            $dest = (string) ($row['username'] ?: $row['destination'] ?: '—');
                        }
                    }
                    $expires = (string) ($row['expires_at'] ?? '');
                    $expired = $expires !== '' && strtotime($expires . ' UTC') < time();
                    $renewOpen = $canRenew && \Ownswitch\Services\Did\DidCatalogService::canRenew($expires !== '' ? $expires : null);
                    ?>
                    <tr>
                        <td class="os-mono"><?= e((string) $row['number_e164']) ?></td>
                        <td><?= e((string) ($row['country'] ?: '—')) ?></td>
                        <?php if (!$isCustomer): ?><td><?= e((string) $row['customer_name']) ?></td><?php endif; ?>
                        <td><?= e($label) ?></td>
                        <td class="os-mono"><?= e($dest) ?></td>
                        <td class="os-mono"><?= !empty($row['assigned_at']) ? e(fmt_local((string) $row['assigned_at'])) : '—' ?></td>
                        <td class="os-mono"><?= $expires !== '' ? e(fmt_local($expires)) : '—' ?><?php if ($expired): ?> <span class="os-did-pill os-did-pill--warn">Expired</span><?php endif; ?></td>
                        <td class="text-end">
                            <div class="os-did-assign-actions">
                            <?php if ($renewOpen): ?>
                                <form method="post" action="<?= e(url('/did-assignments/' . (int) $row['id'] . '/renew')) ?>">
                                    <?= csrf_field() ?>
                                    <button class="btn btn-primary btn-sm" type="submit">Renew</button>
                                </form>
                            <?php endif; ?>
                            <?php if (!empty($canRelease)): ?>
                                <form method="post" action="<?= e(url('/did-assignments/' . (int) $row['id'] . '/release')) ?>" data-confirm="Release <?= e((string) $row['number_e164']) ?>? Incoming calls will stop and the number can be sold again. The IP or SIP username stays if another DID still uses it. Charges already taken are not refunded.">
                                    <?= csrf_field() ?>
                                    <input class="form-control form-control-sm os-did-release-reason" type="text" name="reason" required minlength="3" maxlength="500" placeholder="Reason" aria-label="Release reason for <?= e((string) $row['number_e164']) ?>">
                                    <button class="btn btn-outline-danger btn-sm" type="submit">Release</button>
                                </form>
                            <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>
