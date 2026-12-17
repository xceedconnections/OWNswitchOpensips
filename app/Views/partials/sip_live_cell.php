<?php
/**
 * Live presence cell (dot + ms + multi-IP hint) — same style as SIP Users list.
 *
 * @var array{online?:bool,ms?:?int,state?:string,peers?:list<array{ip?:string,port?:int,online?:bool,ms?:?int,state?:string}>}|null $presence
 */
$presence = is_array($presence ?? null) ? $presence : [];
$online = !empty($presence['online']);
$ms = isset($presence['ms']) && is_numeric($presence['ms']) ? (int) $presence['ms'] : null;
$state = trim((string) ($presence['state'] ?? ''));
$fwBlocked = !empty($presence['asr_fw_blocked']) || strcasecmp($state, 'ASR blocked') === 0;
$peers = is_array($presence['peers'] ?? null) ? $presence['peers'] : [];
$dot = $fwBlocked
    ? '<span class="os-presence-dot os-presence-dot--off" data-os-sip-live-dot title="ASR cool-down firewall DENY" aria-label="Blocked"></span>'
    : ($online
        ? '<span class="os-presence-dot os-presence-dot--on" data-os-sip-live-dot title="' . e($state !== '' ? $state : 'Online') . '" aria-label="Online"></span>'
        : '<span class="os-presence-dot os-presence-dot--off" data-os-sip-live-dot title="' . e($state !== '' ? $state : 'Offline') . '" aria-label="Offline"></span>');
$hint = '';
if (!$fwBlocked && count($peers) > 1) {
    $lines = [];
    foreach ($peers as $p) {
        if (!is_array($p)) {
            continue;
        }
        $ip = trim((string) ($p['ip'] ?? ''));
        if ($ip === '') {
            continue;
        }
        $port = (int) ($p['port'] ?? 5060);
        $pOnline = !empty($p['online']);
        $pMs = isset($p['ms']) && is_numeric($p['ms']) ? (int) $p['ms'] : null;
        $pState = trim((string) ($p['state'] ?? ($pOnline ? 'IP AUTH' : 'offline')));
        $msLbl = ($pOnline && $pMs !== null && $pMs > 0) ? ($pMs . ' ms') : ($pOnline ? $pState : 'offline');
        $lines[] = '<div class="os-live-hint-row"><span class="os-mono">' . e($ip . ($port > 0 ? ':' . $port : '')) . '</span><span class="os-mono">' . e($msLbl) . '</span></div>';
    }
    if ($lines !== []) {
        $hint = '<span class="os-live-hint" data-os-sip-live-hint tabindex="0" title="All peer IPs"><span class="os-live-hint-badge">+' . e((string) count($lines)) . '</span><span class="os-live-hint-box" data-os-sip-live-hint-box>' . implode('', $lines) . '</span></span>';
    }
}
if ($fwBlocked) {
    echo '<span class="os-presence" data-os-sip-live-cell>' . $dot . ' <span class="small text-danger" data-os-sip-live-ms title="SIP IP blocked by ASR cool-down">blocked</span></span>';
} elseif ($online && $ms !== null && $ms > 0) {
    $cls = $ms < 80 ? 'success' : ($ms < 200 ? 'warning' : 'danger');
    echo '<span class="os-presence" data-os-sip-live-cell>' . $dot . ' <span class="os-mono text-' . $cls . '" data-os-sip-live-ms>' . e((string) $ms) . ' ms</span>' . $hint . '</span>';
} elseif ($online) {
    $lbl = $state !== '' ? $state : 'REGED';
    echo '<span class="os-presence" data-os-sip-live-cell>' . $dot . ' <span class="small text-muted" data-os-sip-live-ms>' . e($lbl) . '</span>' . $hint . '</span>';
} else {
    echo '<span class="os-presence" data-os-sip-live-cell>' . $dot . ' <span class="small text-muted" data-os-sip-live-ms>offline</span>' . $hint . '</span>';
}
