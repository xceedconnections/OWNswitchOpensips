<?php

declare(strict_types=1);

/**
 * CDR ingest worker. Sources:
 *   1. table cdr_ingest_queue (status=pending, JSON payload)
 *   2. spool files storage/cdr_spool/*.json (one object or an array of objects)
 * Idempotent: retries/duplicates never double charge (unique external_cdr_key + ledger idempotency key).
 *
 * Commit batching: rate several CDRs then one MySQL transaction for CDR+ledger+prepaid+carrier.
 * Same maths as single ingest. Set system_settings cdr_ingest_commit_batch=1 to disable batching.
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

// 1 = legacy one-commit-per-CDR; 8 default; hard-capped for lock time safety.
$commitBatch = (int) ($settings->get('cdr_ingest_commit_batch', '8') ?: 8);
$commitBatch = max(1, min(32, $commitBatch));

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

/**
 * @param list<array{queue_id:?int,plan:array<string,mixed>}> $chunk
 */
$flushCommitChunk = static function (array $chunk) use ($ingest, $pdo): int {
    if ($chunk === []) {
        return 0;
    }
    $plans = [];
    foreach ($chunk as $item) {
        $plans[] = $item['plan'];
    }
    try {
        $ingest->commitPlans($plans);
        foreach ($chunk as $item) {
            if ($item['queue_id'] !== null) {
                $pdo->prepare('DELETE FROM cdr_ingest_queue WHERE id = ?')->execute([(int) $item['queue_id']]);
            }
        }
        return count($chunk);
    } catch (\Throwable $e) {
        fwrite(STDERR, 'commit batch (' . count($chunk) . ') failed, falling back one-by-one: ' . $e->getMessage() . "\n");
        $done = 0;
        foreach ($chunk as $item) {
            try {
                // Same prepared plan (same maths); one-commit path. Idempotent keys prevent double charge.
                $ingest->commitPlans([$item['plan']]);
                if ($item['queue_id'] !== null) {
                    $pdo->prepare('DELETE FROM cdr_ingest_queue WHERE id = ?')->execute([(int) $item['queue_id']]);
                }
                $done++;
            } catch (\Throwable $e2) {
                if ($item['queue_id'] !== null) {
                    $pdo->prepare("UPDATE cdr_ingest_queue SET status = IF(attempts >= 4, 'failed', 'pending'), attempts = attempts + 1, last_error = ? WHERE id = ?")
                        ->execute([mb_substr($e2->getMessage(), 0, 480), $item['queue_id']]);
                }
                fwrite(STDERR, 'queue #' . ($item['queue_id'] ?? '?') . ' error: ' . $e2->getMessage() . "\n");
            }
        }
        return $done;
    }
};

$cycle = static function (int $cycleNum) use ($pdo, $ingest, $prepaid, $limit, $spool, $accImporter, $commitBatch, $flushCommitChunk): int {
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
    /** @var list<array{queue_id:?int,plan:array<string,mixed>}> $chunk */
    $chunk = [];
    foreach ($rows as $row) {
        try {
            $payload = json_decode((string) $row['payload'], true, 16, JSON_THROW_ON_ERROR);
            $srcLabel = trim((string) ($row['source'] ?? 'worker'));
            if ($srcLabel === '') {
                $srcLabel = 'worker';
            }
            $prepared = $ingest->prepareIngest(is_array($payload) ? $payload : [], $srcLabel);
            if (($prepared['status'] ?? '') === 'invalid') {
                throw new \RuntimeException(implode('; ', $prepared['errors'] ?? ['invalid']));
            }
            if (($prepared['status'] ?? '') === 'duplicate') {
                // Already ingested — drop queue row (never double charge).
                $pdo->prepare('DELETE FROM cdr_ingest_queue WHERE id = ?')->execute([(int) $row['id']]);
                $done++;
                continue;
            }
            if (($prepared['status'] ?? '') !== 'ready' || !isset($prepared['plan']) || !is_array($prepared['plan'])) {
                throw new \RuntimeException('unexpected prepare status');
            }
            $chunk[] = ['queue_id' => (int) $row['id'], 'plan' => $prepared['plan']];
            if (count($chunk) >= $commitBatch) {
                $done += $flushCommitChunk($chunk);
                $chunk = [];
            }
        } catch (\Throwable $e) {
            $pdo->prepare("UPDATE cdr_ingest_queue SET status = IF(attempts >= 4, 'failed', 'pending'), attempts = attempts + 1, last_error = ? WHERE id = ?")
                ->execute([mb_substr($e->getMessage(), 0, 480), $row['id']]);
            fwrite(STDERR, "queue #{$row['id']} error: {$e->getMessage()}\n");
        }
    }
    if ($chunk !== []) {
        $done += $flushCommitChunk($chunk);
        $chunk = [];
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
            $spoolChunk = [];
            foreach ($list as $item) {
                $prepared = $ingest->prepareIngest(is_array($item) ? $item : [], 'worker');
                if (($prepared['status'] ?? '') === 'invalid') {
                    throw new \RuntimeException(implode('; ', $prepared['errors'] ?? ['invalid']));
                }
                if (($prepared['status'] ?? '') === 'duplicate') {
                    $done++;
                    continue;
                }
                if (($prepared['status'] ?? '') !== 'ready' || !isset($prepared['plan']) || !is_array($prepared['plan'])) {
                    throw new \RuntimeException('unexpected prepare status');
                }
                $spoolChunk[] = ['queue_id' => null, 'plan' => $prepared['plan']];
                if (count($spoolChunk) >= $commitBatch) {
                    $done += $flushCommitChunk($spoolChunk);
                    $spoolChunk = [];
                }
            }
            if ($spoolChunk !== []) {
                $done += $flushCommitChunk($spoolChunk);
            }
            rename($file, $spool . '/done/' . basename($file));
        } catch (\Throwable $e) {
            fwrite(STDERR, basename($file) . ' error: ' . $e->getMessage() . "\n");
            @rename($file, $spool . '/failed/' . basename($file));
        }
    }

    // Recordings are filesystem-discovered on the Recordings page / SIP media Record→Direct.
    // Worker must not scan CDRs or drain a recording link queue.

    return $done;
};

$cycleNum = 0;
do {
    $n = $cycle($cycleNum);
    echo gmdate('c') . " processed {$n} CDR(s) (commit_batch={$commitBatch})\n";
    $cycleNum++;
    if ($loop) {
        // Busy: short pause. Idle: longer sleep. Call flow unaffected (acc keeps writing).
        if ($n > 0) {
            usleep(80_000); // 80ms
        } else {
            usleep(1_500_000); // 1.5s
        }
    }
} while ($loop);
