<?php

declare(strict_types=1);

/**
 * Magnus-style CDR report rollups (frozen daily summaries).
 *
 * Cron (default, low CPU):
 *   php bin/rollup_reports.php
 *   php bin/rollup_reports.php --recent=10
 *
 * Full catch-up / range rebuild (manual Sync):
 *   php bin/rollup_reports.php --full
 *   php bin/rollup_reports.php --from=2026-11-01 --to=2026-12-10 --force
 *   php bin/rollup_reports.php --legacy   (also refresh stats_hourly/daily)
 *
 * Default cron only applies CDRs from the last ~10 minutes that are not yet in
 * report summaries — past days are already locked via ingest / prior ticks.
 */

if (PHP_SAPI !== 'cli') {
    exit("CLI only\n");
}
require __DIR__ . '/../app/bootstrap.php';

use Ownswitch\App;
use Ownswitch\Services\Reports\CallSummaryRollupService;
use Ownswitch\Services\Reports\StatsRollupService;

$o = [
    'force' => false,
    'full' => false,
    'legacy' => false,
    'recent' => 10,
];
foreach (array_slice($argv, 1) as $a) {
    if ($a === '--force') {
        $o['force'] = true;
        continue;
    }
    if ($a === '--full') {
        $o['full'] = true;
        continue;
    }
    if ($a === '--legacy') {
        $o['legacy'] = true;
        continue;
    }
    if (preg_match('/^--recent=(\d{1,3})$/', $a, $m)) {
        $o['recent'] = max(2, min(120, (int) $m[1]));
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

$svc = new CallSummaryRollupService($pdo);
$light = !$o['full'] && !$o['force'] && $from === null && $to === null;

try {
    if ($light) {
        // Overlap the cron interval so a slightly late tick still catches missed rows.
        $window = max((int) $o['recent'], 10);
        $r = $svc->rollupRecent($window, 5000);
        $applied = (int) ($r['applied'] ?? 0);
        $already = (int) ($r['already'] ?? 0);
        $inWin = (int) ($r['cdrs_in_window'] ?? 0);
        // applied=0 is normal: CDRs are applied at ingest, so cron often has nothing pending.
        if ($applied === 0 && $inWin > 0) {
            echo sprintf(
                "CDR report summaries: up_to_date already=%d/%d newly_applied=0 tz=%s window=%dm (ingest already synced reports)\n",
                $already,
                $inWin,
                $r['tz'],
                (int) ($r['window_min'] ?? $window)
            );
        } else {
            echo sprintf(
                "CDR report summaries: newly_applied=%d already=%d/%d tz=%s window=%dm\n",
                $applied,
                $already,
                $inWin,
                $r['tz'],
                (int) ($r['window_min'] ?? $window)
            );
        }
    } else {
        $r = $svc->rollup($from, $to, (bool) $o['force']);
        echo sprintf(
            "CDR report summaries: applied=%d wrote=%d skipped_frozen=%d tz=%s days=%d\n",
            (int) ($r['applied'] ?? 0),
            $r['wrote'],
            $r['skipped_frozen'],
            $r['tz'],
            count($r['days'])
        );
    }
} catch (\Throwable $e) {
    fwrite(STDERR, 'cdr summary rollup failed: ' . $e->getMessage() . "\n");
    exit(1);
}

// Legacy stats tables: skip on the light cron path (major CPU). Opt in with --legacy / --full.
if ($o['legacy'] || $o['full'] || ($from !== null && $to !== null)) {
    try {
        $legacyFrom = $from ?? new \DateTimeImmutable('-2 hours', $utc);
        $legacyTo = $to ?? new \DateTimeImmutable('now', $utc);
        $s = (new StatsRollupService($pdo))->rollup($legacyFrom, $legacyTo);
        echo sprintf("Legacy stats rollup: hourly=%d daily=%d\n", $s['hourly'], $s['daily']);
    } catch (\Throwable $e) {
        fwrite(STDERR, 'legacy stats rollup: ' . $e->getMessage() . "\n");
    }
}
