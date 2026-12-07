<?php
/** @var bool $enabled */
$enabled = !empty($enabled);
?>
<div class="os-page-head">
    <div>
        <h1 class="os-page-title">API</h1>
        <p class="os-page-sub">Windows Softphone / Desktop JSON API (<code>/api/desktop/*</code>)</p>
    </div>
    <a class="btn btn-outline-secondary btn-sm" href="<?= e(url('/settings')) ?>"><i class="bi bi-gear me-1"></i>Settings</a>
</div>

<div class="os-panel p-3 mb-3">
    <h2 class="h6">Status</h2>
    <?php if ($enabled): ?>
        <p class="mb-2"><span class="badge text-bg-success">Enabled</span> Softphones can sign in to this server.</p>
    <?php else: ?>
        <p class="mb-2"><span class="badge text-bg-secondary">Disabled</span> Softphones cannot connect. Login and Bearer tokens are rejected.</p>
    <?php endif; ?>
    <p class="small text-muted mb-3">
        Sign-in accepts the <strong>portal</strong> username/email + password, or a <strong>SIP user</strong> username + SIP password.
        Domain in the app must be this host (e.g. <code>opensips.vcdialler.com</code>).
    </p>
    <div class="d-flex flex-wrap gap-2">
        <?php if ($enabled): ?>
            <form method="post" action="<?= e(url('/settings/api/disable')) ?>" data-confirm="Disable the Desktop Softphone API? All softphone sessions will be signed out.">
                <?= csrf_field() ?>
                <button type="submit" class="btn btn-outline-danger" data-once>Disable API</button>
            </form>
        <?php else: ?>
            <form method="post" action="<?= e(url('/settings/api/enable')) ?>">
                <?= csrf_field() ?>
                <button type="submit" class="btn btn-primary" data-once>Enable API</button>
            </form>
        <?php endif; ?>
        <a class="btn btn-outline-secondary" href="<?= e(url('/docs/desktop-api')) ?>">API documentation</a>
    </div>
</div>

<div class="os-panel p-3">
    <h2 class="h6">Endpoints</h2>
    <ul class="mb-0 small">
        <li><code>POST /api/desktop/login</code> — obtain Bearer token</li>
        <li><code>GET /api/desktop/me</code> — profile, menus, SIP accounts</li>
        <li><code>GET /api/desktop/cdrs</code> · <code>/reports/summary</code> · <code>/billing</code></li>
        <li><code>POST /api/desktop/dialer/credentials</code> · <code>GET /api/desktop/dialer/engine</code></li>
    </ul>
    <p class="small text-muted mt-2 mb-0">Full reference: GitHub <code>docs/DESKTOP-API.md</code> and Settings → Documentation → Desktop Softphone API.</p>
</div>
