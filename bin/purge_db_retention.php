<?php

declare(strict_types=1);

/**
 * Purge old OpenSIPS ACC/missed_calls and unlinked cdr_attempt_legs.
 *
 * Cron (System Tools → Cron):
 *   php bin/purge_db_retention.php
 *
 * Force even if disabled:
 *   php bin/purge_db_retention.php --force
 *
 * Override days for one run:
 *   php bin/purge_db_retention.php --acc-days=3 --legs-days=7 --force
 */

if (PHP_SAPI !== 'cli') {
    exit("CLI only\n");
}
require __DIR__ . '/../app/bootstrap.php';

use Ownswitch\App;
use Ownswitch\Services\System\DbRetentionPurgeService;

$force = false;
$override = [];
foreach (array_slice($argv, 1) as $a) {
    if ($a === '--force') {
        $force = true;
        continue;
    }
    if (preg_match('/^--acc-days=(\d{1,2})$/', $a, $m)) {
        $override['acc_days'] = (int) $m[1];
        continue;
    }
    if (preg_match('/^--legs-days=(\d{1,2})$/', $a, $m)) {
        $override['legs_days'] = (int) $m[1];
        continue;
    }
}

$svc = new DbRetentionPurgeService(App::db());
if ($force) {
    $override['enabled'] = true;
}
$res = $svc->run($override === [] && !$force ? null : $override);
fwrite(STDOUT, ($res['detail'] ?? 'done') . "\n");
exit(!empty($res['ok']) ? 0 : 1);
