<?php

declare(strict_types=1);

/**
 * Charge DID monthly rent that is due today.
 *
 * Cron:
 *   php bin/did_monthly.php
 */

if (PHP_SAPI !== 'cli') {
    exit("CLI only\n");
}
require __DIR__ . '/../app/bootstrap.php';

$result = (new Ownswitch\Services\Did\DidCatalogService(Ownswitch\App::db()))->chargeDueMonthly();
echo 'charged=' . $result['charged'] . ' skipped=' . $result['skipped'] . "\n";
