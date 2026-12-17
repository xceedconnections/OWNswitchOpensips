<?php

declare(strict_types=1);

/**
 * Expire ASR cool-downs and remove temporary SIP firewall denies.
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
fwrite(STDOUT, sprintf(
    "asr_cooldown_expire expired=%d unblocked_fw=%d\n",
    (int) ($r['expired'] ?? 0),
    (int) ($r['unblocked_fw'] ?? 0)
));
exit(0);
