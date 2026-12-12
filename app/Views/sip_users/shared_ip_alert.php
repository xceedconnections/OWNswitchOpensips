<?php
/** @var list<array{ip:string,usernames:list<string>,ids:list<int>,count:int}> $sharedSipIps */
$sharedSipIps = is_array($sharedSipIps ?? null) ? $sharedSipIps : [];
if ($sharedSipIps === []) {
    return;
}
?>
<div class="alert alert-warning d-flex align-items-start gap-2 mb-3" role="alert">
    <i class="bi bi-exclamation-triangle-fill flex-shrink-0 mt-1" aria-hidden="true"></i>
    <div class="flex-grow-1">
        <div class="fw-semibold mb-1">Same IP on multiple SIP users</div>
        <p class="small mb-2 mb-md-2">These Allowed IPs are assigned to more than one IP-based SIP user. Traffic is separated by plan prefix when dialling.</p>
        <ul class="small mb-0 ps-3">
            <?php foreach ($sharedSipIps as $g): ?>
                <li class="mb-1">
                    <span class="os-mono fw-semibold"><?= e((string) ($g['ip'] ?? '')) ?></span>
                    <span class="text-muted">·</span>
                    <?= e(implode(', ', array_map('strval', $g['usernames'] ?? []))) ?>
                    <span class="badge text-bg-warning text-dark ms-1"><?= e((string) (int) ($g['count'] ?? 0)) ?> users</span>
                </li>
            <?php endforeach; ?>
        </ul>
    </div>
</div>
