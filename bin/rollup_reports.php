<?php

declare(strict_types=1);

/**
 * Magnus-style CDR report rollups (frozen daily summaries).
 *
 *   php bin/rollup_reports.php
 *   php bin/rollup_reports.php --from=2026-11-01 --to=2026-12-10
 *   php bin/rollup_reports.php --from=2026-11-01 --to=2026-12-10 --force
 *
 * Open days (today/yesterday) refresh from live CDRs. Older days freeze once written
 * so deleting CDRs does not wipe Summary / PDD / SIP reports.
 */

if (PHP_SAPI !== 'cli') {
    exit("CLI only\n");
}
require __DIR__ . '/../app/bootstrap.php';

use Ownswitch\App;
use Ownswitch\Services\Reports\CallSummaryRollupService;
use Ownswitch\Services\Reports\StatsRollupService;

$o = ['force' => false];
foreach (array_slice($argv, 1) as $a) {
    if ($a === '--force') {
        $o['force'] = true;
        continue;
    }
    if (preg_match('/^--(from|to)=(\d{4}-\d{2}-\d{2})$/', $a, $m)) {
        $o[$m[1]] = $m[2];
    }
}

$pdo = App::db();
$utc = new \DateTimeZone('UTC');
$from = isset($o['from']) ? new \DateTimeImmutable($o['from'], $utc) : null;
$to = isset($o['to']) ? new \DateTimeImmutable($o['to'], $utc) : null;
if (($from === null) xor ($to === null)) {
    fwrite(STDERR, "Provide both --from and --to, or neither\n");
    exit(2);
}
if ($from !== null && $to !== null && $from > $to) {
    fwrite(STDERR, "--from must not be after --to\n");
    exit(2);
}

try {
    $r = (new CallSummaryRollupService($pdo))->rollup($from, $to, (bool) $o['force']);
    echo sprintf(
        "CDR report summaries: applied=%d wrote=%d skipped_frozen=%d tz=%s days=%d\n",
        (int) ($r['applied'] ?? 0),
        $r['wrote'],
        $r['skipped_frozen'],
        $r['tz'],
        count($r['days'])
    );
} catch (\Throwable $e) {
    fwrite(STDERR, 'cdr summary rollup failed: ' . $e->getMessage() . "\n");
    exit(1);
}

// Keep legacy stats_hourly / stats_daily fresh for any older consumers.
try {
    $legacyFrom = $from ?? new \DateTimeImmutable('-1 day', $utc);
    $legacyTo = $to ?? new \DateTimeImmutable('now', $utc);
    $s = (new StatsRollupService($pdo))->rollup($legacyFrom, $legacyTo);
    echo sprintf("Legacy stats rollup: hourly=%d daily=%d\n", $s['hourly'], $s['daily']);
} catch (\Throwable $e) {
    fwrite(STDERR, 'legacy stats rollup: ' . $e->getMessage() . "\n");
}
