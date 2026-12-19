<?php

declare(strict_types=1);

/**
 * Dial/rating snapshot cache.
 *
 *   php bin/dial_cache.php --rebuild
 *   php bin/dial_cache.php --clear --rebuild
 *   php bin/dial_cache.php --status
 */

if (PHP_SAPI !== 'cli') {
    exit("CLI only\n");
}
require __DIR__ . '/../app/bootstrap.php';

use Ownswitch\App;
use Ownswitch\Services\Dial\DialSnapshotCache;

$clear = in_array('--clear', $argv, true);
$rebuild = in_array('--rebuild', $argv, true) || $clear;
$statusOnly = in_array('--status', $argv, true) && !$rebuild;

if ($statusOnly) {
    echo json_encode(DialSnapshotCache::status(), JSON_UNESCAPED_SLASHES) . "\n";
    exit(DialSnapshotCache::ready() ? 0 : 1);
}

if (!$rebuild) {
    fwrite(STDERR, "Usage: php bin/dial_cache.php --rebuild | --clear --rebuild | --status\n");
    exit(2);
}

$reason = $clear ? 'cron-clear' : 'cron-rebuild';
$res = $clear
    ? DialSnapshotCache::clearAndRebuild(App::db(), $reason)
    : DialSnapshotCache::rebuild(App::db(), $reason);

$line = sprintf(
    'Dial cache %s gen=%d seconds=%s %s',
    !empty($res['ok']) ? 'ok' : 'failed',
    (int) ($res['generation'] ?? 0),
    (string) ($res['seconds'] ?? ''),
    (string) ($res['detail'] ?? '')
);
echo $line . "\n";
if (!empty($res['counts']) && is_array($res['counts'])) {
    echo json_encode($res['counts'], JSON_UNESCAPED_SLASHES) . "\n";
}
exit(!empty($res['ok']) ? 0 : 1);
