<?php

declare(strict_types=1);

/**
 * Expire ASR cool-downs and remove temporary SIP firewall denies.
 * When ASR cool-down is enabled, also score the last window_min of CDRs and trip users.
 * When disabled, skip the CDR scan.
 *
 * Cron (every minute):
 *   * * * * * root php /opt/ownswitch/current/bin/asr-cooldown-expire.php
 */

if (PHP_SAPI !== 'cli') {
    exit("CLI only\n");
}

require __DIR__ . '/../app/bootstrap.php';

use Ownswitch\App;
use Ownswitch\Services\Dial\AsrCooldownService;

$svc = new AsrCooldownService(App::db());
$r = $svc->expireBlocks();
$scan = $svc->scanRecentCdrs();
fwrite(STDOUT, sprintf(
    "asr_cooldown_expire expired=%d unblocked_fw=%d scan_enabled=%s scanned=%d tripped=%d window=%dm\n",
    (int) ($r['expired'] ?? 0),
    (int) ($r['unblocked_fw'] ?? 0),
    !empty($scan['enabled']) ? 'yes' : 'no',
    (int) ($scan['scanned'] ?? 0),
    (int) ($scan['tripped'] ?? 0),
    (int) ($scan['window_min'] ?? 0)
));
exit(0);
