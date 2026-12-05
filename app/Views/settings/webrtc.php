<?php
/** @var array $status */
$s = $status;
$ready = !empty($s['enabled']) && !empty($s['listening']);
$helperOk = !empty($s['helper']);
?>
<div class="os-page-head">
    <div>
        <h1 class="os-page-title">WebRTC</h1>
        <p class="os-page-sub">Browser dialer registration on this server</p>
    </div>
</div>

<div class="os-panel p-3">
    <?php if ($ready): ?>
        <p><span class="badge text-bg-success">Listening</span> SIP over WebSocket is on localhost port 5066. Browsers connect through <span class="os-mono">wss://this-host/sip-ws</span>.</p>
    <?php elseif (!empty($s['enabled'])): ?>
        <p><span class="badge text-bg-warning">Enabled</span> The proxy is configured. OpenSIPS is not listening on port 5066 yet. Click Enable to restart the SIP profile.</p>
    <?php else: ?>
        <p><span class="badge text-bg-secondary">Off</span> Fresh installs enable WebRTC when <span class="os-mono">proto_ws.so</span> is available (base opensips / <span class="os-mono">opensips-wss-module</span>). Click Enable if this host was upgraded without it.</p>
    <?php endif; ?>
    <p class="small text-muted">WebRTC opens <span class="os-mono">ws:127.0.0.1:5066</span> for the dialer (nginx <span class="os-mono">/sip-ws</span>). Restarting OpenSIPS drops current registrations for a few seconds. Calls still follow each SIP user’s CLI lists.</p>
    <?php if (!$helperOk): ?>
        <div class="alert alert-warning">
            The WebRTC helper is not installed on this server yet. As root run:
            <pre class="mb-0 mt-2 small">sudo bash /opt/ownswitch-src/deploy/install-ssl-webrtc-helpers.sh</pre>
            Or open Version and click Update now after the latest main is pulled, then reload this page.
        </div>
    <?php endif; ?>
    <div class="d-flex flex-wrap gap-2 align-items-center">
        <?php if ($ready): ?>
            <button class="btn btn-secondary" type="button" disabled title="WebRTC is already working">WebRTC enabled</button>
            <form method="post" action="<?= e(url('/settings/webrtc/stop')) ?>" class="d-inline" data-confirm="Stop WebRTC and restart the SIP profile? Browser dialer registrations will drop until you enable it again.">
                <?= csrf_field() ?>
                <button class="btn btn-outline-danger" type="submit" data-once<?= !$helperOk ? ' disabled' : '' ?>>Stop WebRTC</button>
            </form>
        <?php else: ?>
            <form method="post" action="<?= e(url('/settings/webrtc')) ?>" class="d-inline" data-confirm="Enable WebRTC and restart the SIP profile? Current registrations drop for a few seconds.">
                <?= csrf_field() ?>
                <button class="btn btn-primary" type="submit" data-once<?= !$helperOk ? ' disabled' : '' ?>>Enable WebRTC</button>
            </form>
            <?php if (!empty($s['enabled']) || !empty($s['listening'])): ?>
                <form method="post" action="<?= e(url('/settings/webrtc/stop')) ?>" class="d-inline" data-confirm="Stop WebRTC and restart the SIP profile?">
                    <?= csrf_field() ?>
                    <button class="btn btn-outline-danger" type="submit" data-once<?= !$helperOk ? ' disabled' : '' ?>>Stop WebRTC</button>
                </form>
            <?php endif; ?>
        <?php endif; ?>
        <a class="btn btn-outline-secondary" href="<?= e(url('/web-dialer')) ?>">Open Web-Dialer</a>
    </div>
</div>
