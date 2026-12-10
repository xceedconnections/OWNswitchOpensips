<?php
/** @var string $monitorExt @var list<array<string,mixed>> $accounts @var array $webrtc @var string $sipDomain */
$accounts = is_array($accounts ?? null) ? $accounts : [];
$monitorExt = (string) ($monitorExt ?? '');
$webAccounts = [];
foreach ($accounts as $a) {
    $ptype = \Ownswitch\Services\Sip\AdminSipService::normalizePhoneType((string) ($a['admin_phone_type'] ?? 'webphone'));
    if ($ptype !== 'udp') {
        $webAccounts[] = $a;
    }
}
$selectedId = 0;
foreach ($webAccounts as $a) {
    if ((string) ($a['username'] ?? '') === $monitorExt) {
        $selectedId = (int) ($a['id'] ?? 0);
        break;
    }
}
if ($selectedId === 0 && $webAccounts !== []) {
    $selectedId = (int) ($webAccounts[0]['id'] ?? 0);
}
?>
<div class="os-spy-dock" id="os-spy-phone"
     data-cred="<?= e(url('/calls-online/spy-credentials')) ?>"
     data-answer="<?= e(url('/calls-online/spy-answer')) ?>"
     data-pending="<?= e(url('/calls-online/spy-pending')) ?>"
     data-domain="<?= e((string) ($sipDomain ?? '')) ?>">
    <?= csrf_field() ?>
    <div class="os-spy-card" id="os-spy-card">
        <div class="os-spy-head">
            <div>
                <div class="os-spy-title">Spy phone</div>
                <div class="os-spy-link small" id="os-spy-link" data-state="offline">Disconnected</div>
            </div>
            <div class="d-flex gap-1">
                <button type="button" class="btn btn-outline-light btn-sm" id="os-spy-min" title="Minimize">_</button>
                <button type="button" class="btn btn-outline-light btn-sm" id="os-spy-close" title="Close">×</button>
            </div>
        </div>
        <div class="os-spy-body">
            <?php if ($webAccounts === []): ?>
                <div class="alert alert-warning mb-0 py-2 small">
                    Create a <strong>WebRTC webphone</strong> Admin SIP under
                    <a class="alert-link" href="<?= e(url('/settings/system-tools?tab=admin-sip')) ?>" target="_blank">System Tools → Admin SIP</a>
                    (UDP softphones register in Eyebeam/X-Lite, not here).
                </div>
            <?php else: ?>
                <?php if (empty($webrtc['enabled']) || empty($webrtc['listening'])): ?>
                    <div class="alert alert-warning py-2 small">WebRTC is not ready. Enable it under Settings → WebRTC.</div>
                <?php endif; ?>
                <div class="os-spy-status" id="os-spy-status">Not registered</div>
                <div class="os-spy-timer" id="os-spy-timer" hidden>00:00</div>
                <label class="form-label small mb-1" for="os-spy-account">Admin SIP (webphone)</label>
                <select class="form-select form-select-sm mb-2 os-mono" id="os-spy-account">
                    <?php foreach ($webAccounts as $a): ?>
                        <option value="<?= e((string) $a['id']) ?>"<?= (int) $a['id'] === $selectedId ? ' selected' : '' ?>>
                            <?= e((string) $a['username']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <audio id="os-spy-remote" autoplay playsinline></audio>
                <div class="os-spy-actions">
                    <button type="button" class="btn btn-primary btn-sm" id="os-spy-connect">Connect</button>
                    <button type="button" class="btn btn-outline-danger btn-sm" id="os-spy-hangup" disabled>Stop listen</button>
                </div>
                <p class="small text-muted mt-2 mb-0">Browser WebRTC listen only. For Eyebeam/X-Lite, set Admin SIP type to UDP softphone and register there instead.</p>
            <?php endif; ?>
        </div>
    </div>
</div>
