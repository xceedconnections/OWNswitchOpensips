<?php

declare(strict_types=1);

/**
 * CDR ingest worker. Sources:
 *   1. table cdr_ingest_queue (status=pending, JSON payload)
 *   2. spool files storage/cdr_spool/*.json (one object or an array of objects)
 * Idempotent: retries/duplicates never double charge (unique external_cdr_key + ledger idempotency key).
 *
 *   php bin/worker_cdr.php            process once and exit (use Windows Task Scheduler / cron)
 *   php bin/worker_cdr.php --loop     poll every 2 seconds
 *   php bin/worker_cdr.php --limit=500
 */

if (PHP_SAPI !== 'cli') {
    exit("CLI only\n");
}
require __DIR__ . '/../app/bootstrap.php';

use Ownswitch\App;
use Ownswitch\Integrations\OpenSIPS\OpensipsProvisioner;
use Ownswitch\Repositories\CdrRepository;
use Ownswitch\Services\Billing\LedgerService;
use Ownswitch\Services\Billing\PrepaidService;
use Ownswitch\Services\Billing\RateResolver;
use Ownswitch\Services\Billing\RatingService;
use Ownswitch\Services\Cdr\CdrIngestService;
use Ownswitch\Services\Cdr\OpensipsAccImporter;
use Ownswitch\Services\Media\RecordingService;
use Ownswitch\Services\Settings\SettingsService;

$loop = in_array('--loop', $argv, true);
// Smaller batches smooth MySQL CPU (avoid 2s idle → huge ingest spike).
$limit = 80;
foreach ($argv as $a) {
    if (preg_match('/^--limit=(\d{1,5})$/', $a, $m)) {
        $limit = max(1, (int) $m[1]);
    }
}

$pdo = App::db();
$settings = new SettingsService($pdo);
$rating = new RatingService();
$ledger = new LedgerService($pdo);
$ingest = new CdrIngestService($pdo, $rating, new RateResolver($pdo, $settings), $ledger, new PrepaidService($pdo, $ledger, $rating), $settings, new CdrRepository($pdo));
$prepaid = new PrepaidService($pdo, $ledger, $rating);

$spool = App::basePath('storage/cdr_spool');
foreach ([$spool, "$spool/done", "$spool/failed"] as $d) {
    if (!is_dir($d)) {
        @mkdir($d, 0770, true);
    }
}

$opensips = null;
try {
    $opensips = OpensipsProvisioner::fromConfig();
} catch (\Throwable) {
    $opensips = null;
}
$accImporter = ($opensips !== null && $opensips->enabled())
    ? new OpensipsAccImporter($pdo, $opensips)
    : null;

$cycle = static function (int $cycleNum) use ($pdo, $ingest, $prepaid, $limit, $spool, $accImporter): int {
    $done = 0;
    // Reservations expire rarely — every ~15s in loop mode, not every tick.
    if ($cycleNum % 8 === 0) {
        $prepaid->expireStale();
    }

    // Import OpenSIPS accounting rows into the portal CDR queue when the opensips DB is configured.
    if ($accImporter !== null) {
        try {
            $pulled = $accImporter->import($limit);
            if ($pulled > 0) {
                echo gmdate('c') . " queued {$pulled} OpenSIPS acc row(s)\n";
            }
        } catch (\Throwable $e) {
            fwrite(STDERR, 'opensips acc import: ' . $e->getMessage() . "\n");
        }
    }

    $rows = $pdo->query("SELECT id, payload, source FROM cdr_ingest_queue WHERE status = 'pending' ORDER BY id LIMIT " . (int) $limit)->fetchAll();
    foreach ($rows as $row) {
        try {
            $payload = json_decode((string) $row['payload'], true, 16, JSON_THROW_ON_ERROR);
            $srcLabel = trim((string) ($row['source'] ?? 'worker'));
            if ($srcLabel === '') {
                $srcLabel = 'worker';
            }
            $res = $ingest->ingest(is_array($payload) ? $payload : [], $srcLabel);
            if ($res['status'] === 'invalid') {
                throw new \RuntimeException(implode('; ', $res['errors'] ?? []));
            }
            // Delete finished rows — keeping status=done forever blew MySQL to multi‑GB and high CPU.
            $pdo->prepare('DELETE FROM cdr_ingest_queue WHERE id = ?')->execute([(int) $row['id']]);
            $done++;
        } catch (\Throwable $e) {
            $pdo->prepare("UPDATE cdr_ingest_queue SET status = IF(attempts >= 4, 'failed', 'pending'), attempts = attempts + 1, last_error = ? WHERE id = ?")
                ->execute([mb_substr($e->getMessage(), 0, 480), $row['id']]);
            fwrite(STDERR, "queue #{$row['id']} error: {$e->getMessage()}\n");
        }
    }

    // Legacy done/failed purge — rare; empty DELETE every tick still burns InnoDB.
    if ($cycleNum % 30 === 0) {
        try {
            $purged = $pdo->exec(
                "DELETE FROM cdr_ingest_queue WHERE status IN ('done','failed') ORDER BY id ASC LIMIT 2000"
            );
            if (is_int($purged) && $purged > 0) {
                echo gmdate('c') . " purged {$purged} old queue row(s)\n";
            }
        } catch (\Throwable $e) {
            fwrite(STDERR, 'queue purge: ' . $e->getMessage() . "\n");
        }
    }

    foreach (array_slice(glob($spool . '/*.json') ?: [], 0, $limit) as $file) {
        try {
            $data = json_decode((string) file_get_contents($file), true, 16, JSON_THROW_ON_ERROR);
            $list = is_array($data) && array_is_list($data) ? $data : [$data];
            foreach ($list as $item) {
                $res = $ingest->ingest(is_array($item) ? $item : [], 'worker');
                if ($res['status'] === 'invalid') {
                    throw new \RuntimeException(implode('; ', $res['errors'] ?? []));
                }
                $done++;
            }
            rename($file, $spool . '/done/' . basename($file));
        } catch (\Throwable $e) {
            fwrite(STDERR, basename($file) . ' error: ' . $e->getMessage() . "\n");
            @rename($file, $spool . '/failed/' . basename($file));
        }
    }

    // Recordings — only when the tiny link-queue has work (scam-monitor "record a few calls" path).
    // Never scans all cdrs for recording_status=pending.
    if ($cycleNum % 3 === 0) {
        try {
            $rec = new RecordingService($pdo);
            if ($rec->hasLinkWork()) {
                $linked = $rec->processLinkQueue(min(40, $limit));
                if ($linked > 0) {
                    echo gmdate('c') . " linked {$linked} recording(s)\n";
                }
            }
        } catch (\Throwable $e) {
            fwrite(STDERR, 'recording sync: ' . $e->getMessage() . "\n");
        }
    }

    return $done;
};

$cycleNum = 0;
do {
    $n = $cycle($cycleNum);
    echo gmdate('c') . " processed {$n} CDR(s)\n";
    $cycleNum++;
    if ($loop) {
        // Busy: short pause (smooth CPU). Idle: longer sleep.
        if ($n > 0) {
            usleep(80_000); // 80ms
        } else {
            usleep(1_500_000); // 1.5s
        }
    }
} while ($loop);
