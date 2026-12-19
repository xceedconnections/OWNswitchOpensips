<?php

declare(strict_types=1);

namespace Ownswitch\Services\Reports;

use Ownswitch\Services\Settings\SettingsService;
use PDO;

/**
 * Magnus-style CDR report summaries.
 *
 * Every CDR is applied into cdr_summary_* at most once (cdr_summary_applied).
 * Apply happens on the scheduled rollup and before CDR delete —
 * so deleting CDRs cannot erase report totals. Hangup ingest does not write summaries.
 * Open-day cron no longer wipes summaries from live CDRs.
 */
final class CallSummaryRollupService
{
    public function __construct(private PDO $pdo)
    {
    }

    /**
     * Lightweight cron path: only sync CDRs from the last N minutes that are not yet
     * in report summaries. Avoids full-table pending scans / day rebuilds so a 5‑min
     * schedule stays cheap on CPU.
     *
     * @return array{days:list<string>,wrote:int,skipped_frozen:int,tz:string,applied:int,already:int,cdrs_in_window:int,pending_left:int,window_min:int}
     */
    public function rollupRecent(int $windowMinutes = 10, int $limit = 5000): array
    {
        $this->ensureAppliedTable();
        $tzName = (new SettingsService($this->pdo))->get('system_timezone', 'UTC') ?: 'UTC';
        $tzName = \Ownswitch\Support\Timezone::normalize((string) $tzName);
        $windowMinutes = max(2, min(1440, $windowMinutes));
        // Cap per tick: interval is usually 5 min; a small batch is enough for catch-up.
        $limit = max(100, min(20000, $limit));
        $since = gmdate('Y-m-d H:i:s', time() - ($windowMinutes * 60));
        $inWindow = 0;
        $already = 0;
        try {
            $st = $this->pdo->prepare(
                'SELECT COUNT(*) FROM cdrs WHERE setup_at >= ?'
            );
            $st->execute([$since]);
            $inWindow = (int) $st->fetchColumn();
            $st = $this->pdo->prepare(
                "SELECT COUNT(*) FROM cdrs c
                 INNER JOIN cdr_summary_applied a ON a.cdr_id = c.id
                 WHERE c.setup_at >= ?"
            );
            $st->execute([$since]);
            $already = (int) $st->fetchColumn();
        } catch (\Throwable) {
        }

        $applied = 0;
        for ($i = 0; $i < 20; $i++) {
            $n = $this->applyPendingSince($windowMinutes, $limit);
            $applied += $n;
            if ($n < $limit) {
                break;
            }
        }
        $this->refreshHourlyLastTwoHours();

        // Lock yesterday so a later force-rebuild / empty CDR set cannot erase frozen totals.
        try {
            $yesterday = (new \DateTimeImmutable('now', new \DateTimeZone($tzName)))
                ->modify('-1 day')
                ->format('Y-m-d');
            $this->lockDay($yesterday);
        } catch (\Throwable) {
        }

        $this->setMeta('last_rollup_at', gmdate('Y-m-d H:i:s'));
        $this->setMeta('rollup_tz', $tzName);

        $pendingLeft = max(0, $inWindow - $already - $applied);

        return [
            'days' => [],
            'wrote' => 0,
            'skipped_frozen' => 0,
            'tz' => $tzName,
            'applied' => $applied,
            'already' => $already,
            'cdrs_in_window' => $inWindow,
            'pending_left' => $pendingLeft,
            'window_min' => $windowMinutes,
        ];
    }

    /**
     * @return array{days:list<string>,wrote:int,skipped_frozen:int,tz:string,applied:int,pending_left:int}
     */
    public function rollup(?\DateTimeImmutable $from = null, ?\DateTimeImmutable $to = null, bool $force = false): array
    {
        $this->ensureAppliedTable();
        $tzName = (new SettingsService($this->pdo))->get('system_timezone', 'UTC') ?: 'UTC';
        $tzName = \Ownswitch\Support\Timezone::normalize((string) $tzName);

        // Drain unapplied CDRs in batches (one click used to stop at 20k and leave today short).
        $applied = 0;
        for ($i = 0; $i < 25; $i++) {
            $n = $this->applyPending(20000);
            $applied += $n;
            if ($n < 20000) {
                break;
            }
        }

        $wrote = 0;
        $skipped = 0;
        $days = [];

        // Force: rebuild from live CDRs only when the day still has CDRs and is not locked.
        // Empty/locked days keep frozen summaries (Magnus-style) until admin Wipe Reports.
        if ($force && $from !== null && $to !== null) {
            $tz = new \DateTimeZone($tzName);
            $days = $this->enumerateDays($from->setTimezone($tz), $to->setTimezone($tz));
            // Cap accidental huge ranges (page sync should be days/weeks, not years).
            if (count($days) > 62) {
                $days = array_slice($days, 0, 62);
            }
            foreach ($days as $day) {
                if ($this->dayLocked($day)) {
                    $skipped++;
                    continue;
                }
                if ($this->rollupDay($day, $tzName)) {
                    $wrote++;
                    $this->markDayCdrsApplied($day, $tzName);
                    // Past calendar days stay frozen so a later empty rebuild cannot wipe them.
                    $today = (new \DateTimeImmutable('now', $tz))->format('Y-m-d');
                    if ($day < $today) {
                        $this->lockDay($day);
                    }
                } else {
                    $skipped++;
                }
            }
        }

        // Skip expensive full pending COUNT unless a force rebuild was requested.
        $pendingLeft = 0;
        if ($force) {
            try {
                $pendingLeft = (int) $this->pdo->query(
                    'SELECT COUNT(*) FROM cdrs c
                     LEFT JOIN cdr_summary_applied a ON a.cdr_id = c.id
                     WHERE a.cdr_id IS NULL'
                )->fetchColumn();
            } catch (\Throwable) {
                $pendingLeft = 0;
            }
        }

        $this->refreshHourlyLastTwoHours();

        $this->setMeta('last_rollup_at', gmdate('Y-m-d H:i:s'));
        $this->setMeta('rollup_tz', $tzName);

        return [
            'days' => $days,
            'wrote' => $wrote,
            'skipped_frozen' => $skipped,
            'tz' => $tzName,
            'applied' => $applied,
            'pending_left' => $pendingLeft,
        ];
    }

    /**
     * Window that covers the saved cron interval (plus overlap / missed ticks).
     */
    public function cronCatchupWindowMinutes(): int
    {
        $interval = 5;
        try {
            $interval = (new \Ownswitch\Services\System\SystemToolsService())->savedReportInterval();
        } catch (\Throwable) {
            $interval = 5;
        }
        $window = max(15, $interval * 2);
        $last = $this->lastRollupAt();
        if ($last !== '') {
            try {
                $lastTs = (new \DateTimeImmutable($last, new \DateTimeZone('UTC')))->getTimestamp();
                $ageMin = (int) ceil(max(0, time() - $lastTs) / 60);
                $window = max($window, $ageMin + 5);
            } catch (\Throwable) {
            }
        }
        return max(2, min(1440, $window));
    }

    /** Last successful rollup timestamp (UTC), or empty. */
    public function lastRollupAt(): string
    {
        try {
            $st = $this->pdo->prepare('SELECT v FROM cdr_summary_meta WHERE k = ? LIMIT 1');
            $st->execute(['last_rollup_at']);
            return (string) ($st->fetchColumn() ?: '');
        } catch (\Throwable) {
            return '';
        }
    }

    /**
     * Apply one CDR into report summaries immediately (ingest path).
     * Idempotent — safe to call on duplicates.
     */
    public function applyCdrId(int $cdrId): bool
    {
        if ($cdrId <= 0) {
            return false;
        }
        $this->ensureAppliedTable();
        return $this->applyCdrIds([$cdrId]) > 0;
    }

    /**
     * Apply many CDRs into summaries (delete-before-purge + cron).
     *
     * @param list<int> $cdrIds
     */
    public function applyCdrIds(array $cdrIds): int
    {
        $this->ensureAppliedTable();
        $cdrIds = array_values(array_unique(array_filter(array_map('intval', $cdrIds), static fn ($i) => $i > 0)));
        if ($cdrIds === []) {
            return 0;
        }
        $tzName = (new SettingsService($this->pdo))->get('system_timezone', 'UTC') ?: 'UTC';
        $tzName = \Ownswitch\Support\Timezone::normalize((string) $tzName);
        $tz = new \DateTimeZone($tzName);
        $n = 0;
        foreach (array_chunk($cdrIds, 200) as $chunk) {
            $ph = implode(',', array_fill(0, count($chunk), '?'));
            $st = $this->pdo->prepare(
                "SELECT c.* FROM cdrs c
                 LEFT JOIN cdr_summary_applied a ON a.cdr_id = c.id
                 WHERE c.id IN ({$ph}) AND a.cdr_id IS NULL"
            );
            $st->execute($chunk);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
                if ($this->applyRow($row, $tz)) {
                    $n++;
                }
            }
        }
        if ($n > 0) {
            $this->setMeta('last_rollup_at', gmdate('Y-m-d H:i:s'));
            $this->setMeta('rollup_tz', $tzName);
        }
        return $n;
    }

    /** Apply up to $limit CDRs that are still missing from report summaries. */
    public function applyPending(int $limit = 10000): int
    {
        $this->ensureAppliedTable();
        $limit = max(1, min(50000, $limit));
        $st = $this->pdo->query(
            "SELECT c.id FROM cdrs c
             LEFT JOIN cdr_summary_applied a ON a.cdr_id = c.id
             WHERE a.cdr_id IS NULL
             ORDER BY c.id ASC
             LIMIT " . (int) $limit
        );
        $ids = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN) ?: []);
        return $this->applyCdrIds($ids);
    }

    /**
     * Apply unapplied CDRs whose setup_at falls inside the recent window (UTC).
     * Uses setup_at filter so cron never walks the whole CDR table.
     */
    public function applyPendingSince(int $windowMinutes = 10, int $limit = 5000): int
    {
        $this->ensureAppliedTable();
        $windowMinutes = max(2, min(1440, $windowMinutes));
        $limit = max(1, min(50000, $limit));
        $since = gmdate('Y-m-d H:i:s', time() - ($windowMinutes * 60));
        $st = $this->pdo->prepare(
            "SELECT c.id FROM cdrs c
             LEFT JOIN cdr_summary_applied a ON a.cdr_id = c.id
             WHERE c.setup_at >= ? AND a.cdr_id IS NULL
             ORDER BY c.id ASC
             LIMIT " . (int) $limit
        );
        $st->execute([$since]);
        $ids = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN) ?: []);
        return $this->applyCdrIds($ids);
    }

    /**
     * Before CDR purge (Magnus-style, no double-count):
     * - CDRs already in cdr_summary_applied (cron/ingest did them) → skip counting again.
     * - Only CDRs missing from the ledger are applied once into cdr_summary_*.
     * - Then lock those calendar days so totals survive the delete.
     * - Never subtract from cdr_summary_* when Call History rows are removed.
     *
     * @param list<int> $cdrIds
     * @return array{wrote:int,locked:int,tz:string,applied:int}
     */
    public function freezeDaysForCdrIds(array $cdrIds): array
    {
        $cdrIds = array_values(array_unique(array_filter(array_map('intval', $cdrIds), static fn ($i) => $i > 0)));
        if ($cdrIds === []) {
            return ['wrote' => 0, 'locked' => 0, 'tz' => '', 'applied' => 0];
        }
        $tzName = (new SettingsService($this->pdo))->get('system_timezone', 'UTC') ?: 'UTC';
        $tzName = \Ownswitch\Support\Timezone::normalize((string) $tzName);
        $tz = new \DateTimeZone($tzName);

        // Idempotent: applyCdrIds only claims rows not yet in cdr_summary_applied.
        $applied = $this->applyCdrIds($cdrIds);

        $ph = implode(',', array_fill(0, count($cdrIds), '?'));
        // Prefer day from applied ledger (covers CDRs already applied earlier); fall back to live setup_at.
        $days = [];
        try {
            $st = $this->pdo->prepare("SELECT DISTINCT day FROM cdr_summary_applied WHERE cdr_id IN ({$ph})");
            $st->execute($cdrIds);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) ?: [] as $d) {
                $days[] = (string) $d;
            }
        } catch (\Throwable) {
        }
        $st = $this->pdo->prepare("SELECT setup_at FROM cdrs WHERE id IN ({$ph})");
        $st->execute($cdrIds);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) ?: [] as $setup) {
            try {
                $days[] = (new \DateTimeImmutable((string) $setup, new \DateTimeZone('UTC')))
                    ->setTimezone($tz)
                    ->format('Y-m-d');
            } catch (\Throwable) {
            }
        }
        $days = array_values(array_unique(array_filter($days)));
        foreach ($days as $day) {
            $this->lockDay($day);
        }
        if ($days !== []) {
            $this->setMeta('last_rollup_at', gmdate('Y-m-d H:i:s'));
            $this->setMeta('rollup_tz', $tzName);
        }
        return ['wrote' => 0, 'locked' => count($days), 'tz' => $tzName, 'applied' => $applied];
    }

    /**
     * @param list<string> $days
     * @return array{wrote:int,locked:int,tz:string}
     */
    public function freezeDaysBeforePurge(array $days): array
    {
        $tzName = (new SettingsService($this->pdo))->get('system_timezone', 'UTC') ?: 'UTC';
        $tzName = \Ownswitch\Support\Timezone::normalize((string) $tzName);
        $days = array_values(array_unique(array_filter(array_map(
            static fn ($d) => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $d) ? (string) $d : '',
            $days
        ))));
        // Apply any still-live CDRs for those days, then lock (do not wipe existing summaries).
        foreach ($days as $day) {
            [$fromUtc, $toUtc] = \Ownswitch\Support\Timezone::localDayRangeToUtc($day, $day, $tzName);
            $st = $this->pdo->prepare(
                "SELECT c.id FROM cdrs c
                 LEFT JOIN cdr_summary_applied a ON a.cdr_id = c.id
                 WHERE c.setup_at >= ? AND c.setup_at < ? AND a.cdr_id IS NULL"
            );
            $st->execute([$fromUtc, $toUtc]);
            $this->applyCdrIds(array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN) ?: []));
            $this->lockDay($day);
        }
        if ($days !== []) {
            $this->setMeta('last_rollup_at', gmdate('Y-m-d H:i:s'));
            $this->setMeta('rollup_tz', $tzName);
        }
        return ['wrote' => 0, 'locked' => count($days), 'tz' => $tzName];
    }

    /**
     * Wipe all report summary data (fresh switch look). Does not touch CDRs, recordings, billing, or audit.
     *
     * @return array{ok:bool,detail:string,cleared:array<string,int>}
     */
    public function wipeAllReports(): array
    {
        $this->ensureAppliedTable();
        $cleared = [];
        $tables = [
            'cdr_summary_day',
            'cdr_summary_day_user',
            'cdr_summary_day_trunk',
            'cdr_summary_day_destination',
            'cdr_summary_day_sip',
            'cdr_summary_hour',
            'cdr_summary_applied',
            'stats_hourly',
            'stats_daily',
        ];
        foreach ($tables as $t) {
            try {
                $n = (int) $this->pdo->query('SELECT COUNT(*) FROM `' . str_replace('`', '', $t) . '`')->fetchColumn();
                $this->pdo->exec('DELETE FROM `' . str_replace('`', '', $t) . '`');
                $cleared[$t] = $n;
            } catch (\Throwable) {
                $cleared[$t] = 0;
            }
        }
        try {
            $this->pdo->exec("DELETE FROM cdr_summary_meta WHERE k LIKE 'locked_day:%' OR k IN ('last_rollup_at','rollup_tz','hourly_backfill_done')");
        } catch (\Throwable) {
        }
        $this->setMeta('last_wipe_at', gmdate('Y-m-d H:i:s'));
        $total = array_sum($cleared);
        return [
            'ok' => true,
            'detail' => 'Reports wiped (' . $total . ' summary row(s)). CDRs and call logs were not deleted.',
            'cleared' => $cleared,
        ];
    }

    /** @return array{summary_days:int,applied:int,locked_days:int,last_rollup:string,last_wipe:string} */
    public function wipeStatus(): array
    {
        $this->ensureAppliedTable();
        $summaryDays = 0;
        $applied = 0;
        $locked = 0;
        try {
            $summaryDays = (int) $this->pdo->query('SELECT COUNT(*) FROM cdr_summary_day')->fetchColumn();
        } catch (\Throwable) {
        }
        try {
            $applied = (int) $this->pdo->query('SELECT COUNT(*) FROM cdr_summary_applied')->fetchColumn();
        } catch (\Throwable) {
        }
        try {
            $locked = (int) $this->pdo->query("SELECT COUNT(*) FROM cdr_summary_meta WHERE k LIKE 'locked_day:%' AND v = '1'")->fetchColumn();
        } catch (\Throwable) {
        }
        $lastWipe = '';
        try {
            $st = $this->pdo->prepare('SELECT v FROM cdr_summary_meta WHERE k = ? LIMIT 1');
            $st->execute(['last_wipe_at']);
            $lastWipe = (string) ($st->fetchColumn() ?: '');
        } catch (\Throwable) {
        }
        return [
            'summary_days' => $summaryDays,
            'applied' => $applied,
            'locked_days' => $locked,
            'last_rollup' => $this->lastRollupAt(),
            'last_wipe' => $lastWipe,
        ];
    }

    /** @param array<string,mixed> $row */
    private function applyRow(array $row, \DateTimeZone $tz): bool
    {
        $id = (int) ($row['id'] ?? 0);
        if ($id <= 0) {
            return false;
        }
        $setup = (string) ($row['setup_at'] ?? '');
        if ($setup === '') {
            return false;
        }
        try {
            $day = (new \DateTimeImmutable($setup, new \DateTimeZone('UTC')))->setTimezone($tz)->format('Y-m-d');
        } catch (\Throwable) {
            return false;
        }

        $claim = $this->pdo->prepare(
            'INSERT IGNORE INTO cdr_summary_applied (cdr_id, day) VALUES (?,?)'
        );
        $claim->execute([$id, $day]);
        if ($claim->rowCount() === 0) {
            return false; // already applied
        }

        $answered = ((string) ($row['disposition'] ?? '') === 'ANSWERED' && (int) ($row['duration_actual'] ?? 0) > 0) ? 1 : 0;
        $session = $answered ? (int) ($row['duration_actual'] ?? 0) : 0;
        $sell = (string) ($row['customer_charge'] ?? '0');
        $buy = (string) ($row['carrier_cost'] ?? '0');
        $profit = (string) ($row['gross_margin'] ?? '0');
        if ($profit === '' || $profit === '0') {
            try {
                $profit = bcsub($sell, $buy, 6);
            } catch (\Throwable) {
                $profit = '0';
            }
        }
        $pddMs = 0;
        $pddCount = 0;
        if ($answered && !empty($row['answer_at']) && !empty($row['setup_at'])) {
            try {
                $a = new \DateTimeImmutable((string) $row['answer_at'], new \DateTimeZone('UTC'));
                $s = new \DateTimeImmutable((string) $row['setup_at'], new \DateTimeZone('UTC'));
                $pddMs = max(0, (int) round(($a->getTimestamp() - $s->getTimestamp()) * 1000
                    + ((int) $a->format('v') - (int) $s->format('v'))));
                $pddCount = 1;
            } catch (\Throwable) {
                $pddMs = 0;
                $pddCount = 0;
            }
        }

        $this->pdo->prepare(
            'INSERT INTO cdr_summary_day
             (day, calls, answered, failed, session_time, sell, buy, profit, pdd_sum_ms, pdd_count, pdd_p50_ms, pdd_p95_ms)
             VALUES (?,?,?,?,?,?,?,?,?,?,0,0)
             ON DUPLICATE KEY UPDATE
               calls = calls + VALUES(calls),
               answered = answered + VALUES(answered),
               failed = failed + VALUES(failed),
               session_time = session_time + VALUES(session_time),
               sell = sell + VALUES(sell),
               buy = buy + VALUES(buy),
               profit = profit + VALUES(profit),
               pdd_sum_ms = pdd_sum_ms + VALUES(pdd_sum_ms),
               pdd_count = pdd_count + VALUES(pdd_count)'
        )->execute([
            $day, 1, $answered, 1 - $answered, $session, $sell, $buy, $profit, $pddMs, $pddCount,
        ]);

        $customerId = (int) ($row['customer_id'] ?? 0);
        $resellerId = (int) ($row['reseller_id'] ?? 0);
        $dimUser = $this->userLabel($row);
        $this->pdo->prepare(
            'INSERT INTO cdr_summary_day_user
             (day, customer_id, reseller_id, dim_label, calls, answered, failed, session_time, sell, buy, profit, pdd_sum_ms, pdd_count)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)
             ON DUPLICATE KEY UPDATE
               reseller_id = VALUES(reseller_id),
               dim_label = VALUES(dim_label),
               calls = calls + VALUES(calls),
               answered = answered + VALUES(answered),
               failed = failed + VALUES(failed),
               session_time = session_time + VALUES(session_time),
               sell = sell + VALUES(sell),
               buy = buy + VALUES(buy),
               profit = profit + VALUES(profit),
               pdd_sum_ms = pdd_sum_ms + VALUES(pdd_sum_ms),
               pdd_count = pdd_count + VALUES(pdd_count)'
        )->execute([
            $day, $customerId, $resellerId, $dimUser, 1, $answered, 1 - $answered, $session, $sell, $buy, $profit, $pddMs, $pddCount,
        ]);

        $trunkId = (int) ($row['carrier_trunk_id'] ?? 0);
        $dimTrunk = $this->trunkLabel($row);
        $this->pdo->prepare(
            'INSERT INTO cdr_summary_day_trunk
             (day, trunk_id, dim_label, calls, answered, failed, session_time, sell, buy, profit, pdd_sum_ms, pdd_count)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?)
             ON DUPLICATE KEY UPDATE
               dim_label = VALUES(dim_label),
               calls = calls + VALUES(calls),
               answered = answered + VALUES(answered),
               failed = failed + VALUES(failed),
               session_time = session_time + VALUES(session_time),
               sell = sell + VALUES(sell),
               buy = buy + VALUES(buy),
               profit = profit + VALUES(profit),
               pdd_sum_ms = pdd_sum_ms + VALUES(pdd_sum_ms),
               pdd_count = pdd_count + VALUES(pdd_count)'
        )->execute([
            $day, $trunkId, $dimTrunk, 1, $answered, 1 - $answered, $session, $sell, $buy, $profit, $pddMs, $pddCount,
        ]);

        $dstKey = mb_substr((string) ($row['dst_prefix'] ?? ''), 0, 32);
        $dimDst = $dstKey !== '' ? $dstKey : '(unknown)';
        try {
            if ($dstKey !== '') {
                $p = $this->pdo->prepare('SELECT destination FROM prefixes WHERE prefix = ? LIMIT 1');
                $p->execute([$dstKey]);
                $lab = trim((string) ($p->fetchColumn() ?: ''));
                if ($lab !== '') {
                    $dimDst = $lab;
                }
            }
        } catch (\Throwable) {
        }
        $this->pdo->prepare(
            'INSERT INTO cdr_summary_day_destination
             (day, customer_id, reseller_id, dst_key, dim_label, calls, answered, failed, session_time, sell, buy, profit)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?)
             ON DUPLICATE KEY UPDATE
               reseller_id = VALUES(reseller_id),
               dim_label = VALUES(dim_label),
               calls = calls + VALUES(calls),
               answered = answered + VALUES(answered),
               failed = failed + VALUES(failed),
               session_time = session_time + VALUES(session_time),
               sell = sell + VALUES(sell),
               buy = buy + VALUES(buy),
               profit = profit + VALUES(profit)'
        )->execute([
            $day, $customerId, $resellerId, $dstKey, mb_substr($dimDst, 0, 191),
            1, $answered, 1 - $answered, $session, $sell, $buy, $profit,
        ]);

        $sipCode = (int) ($row['sip_response'] ?? 0);
        $this->pdo->prepare(
            'INSERT INTO cdr_summary_day_sip (day, customer_id, reseller_id, sip_code, calls)
             VALUES (?,?,?,?,1)
             ON DUPLICATE KEY UPDATE calls = calls + 1'
        )->execute([$day, $customerId, $resellerId, $sipCode]);

        // Hourly Summary is incremental too — CDR delete must not rebuild it from leftover rows.
        try {
            $this->ensureHourTable();
            $hourStart = (new \DateTimeImmutable($setup, new \DateTimeZone('UTC')))
                ->setTimezone($tz)
                ->format('Y-m-d H:00:00');
            $this->pdo->prepare(
                'INSERT INTO cdr_summary_hour
                    (hour_start, customer_id, reseller_id, calls, answered, failed, session_time, sell, buy, profit)
                 VALUES (?,?,?,?,?,?,?,?,?,?)
                 ON DUPLICATE KEY UPDATE
                    reseller_id = VALUES(reseller_id),
                    calls = calls + VALUES(calls),
                    answered = answered + VALUES(answered),
                    failed = failed + VALUES(failed),
                    session_time = session_time + VALUES(session_time),
                    sell = sell + VALUES(sell),
                    buy = buy + VALUES(buy),
                    profit = profit + VALUES(profit)'
            )->execute([
                $hourStart, $customerId, $resellerId, 1, $answered, 1 - $answered, $session, $sell, $buy, $profit,
            ]);
        } catch (\Throwable $e) {
            error_log('[ownswitch] hourly summary apply: ' . $e->getMessage());
        }

        return true;
    }

    /** @param array<string,mixed> $row */
    private function userLabel(array $row): string
    {
        $cid = (int) ($row['customer_id'] ?? 0);
        if ($cid > 0) {
            try {
                $st = $this->pdo->prepare('SELECT name FROM customers WHERE id = ? LIMIT 1');
                $st->execute([$cid]);
                $n = trim((string) ($st->fetchColumn() ?: ''));
                if ($n !== '') {
                    return mb_substr($n, 0, 191);
                }
            } catch (\Throwable) {
            }
        }
        $sid = (int) ($row['sip_account_id'] ?? 0);
        if ($sid > 0) {
            try {
                $st = $this->pdo->prepare('SELECT username FROM sip_accounts WHERE id = ? LIMIT 1');
                $st->execute([$sid]);
                $n = trim((string) ($st->fetchColumn() ?: ''));
                if ($n !== '') {
                    return mb_substr($n, 0, 191);
                }
            } catch (\Throwable) {
            }
        }
        $src = trim((string) ($row['src'] ?? ''));
        if ($src !== '') {
            return mb_substr('SIP ' . $src, 0, 191);
        }
        return '(unattributed)';
    }

    /** @param array<string,mixed> $row */
    private function trunkLabel(array $row): string
    {
        $tid = (int) ($row['carrier_trunk_id'] ?? 0);
        if ($tid > 0) {
            try {
                $st = $this->pdo->prepare('SELECT name FROM carrier_trunks WHERE id = ? LIMIT 1');
                $st->execute([$tid]);
                $n = trim((string) ($st->fetchColumn() ?: ''));
                if ($n !== '') {
                    return mb_substr($n, 0, 191);
                }
            } catch (\Throwable) {
            }
            return 'Trunk #' . $tid;
        }
        return '(none)';
    }

    private function markDayCdrsApplied(string $day, string $tzName): void
    {
        [$fromUtc, $toUtc] = \Ownswitch\Support\Timezone::localDayRangeToUtc($day, $day, $tzName);
        $this->pdo->prepare(
            'INSERT IGNORE INTO cdr_summary_applied (cdr_id, day)
             SELECT id, ? FROM cdrs WHERE setup_at >= ? AND setup_at < ?'
        )->execute([$day, $fromUtc, $toUtc]);
    }

    /**
     * Keep Hourly Summary for the last 2 hours.
     * Totals are applied incrementally with each CDR (cron). Never rebuild from leftover live CDRs,
     * so deleting Call History after the cron cannot shrink the report.
     */
    public function refreshHourlyLastTwoHours(): int
    {
        $this->ensureHourTable();
        $tzName = (new SettingsService($this->pdo))->get('system_timezone', 'UTC') ?: 'UTC';
        $tzName = \Ownswitch\Support\Timezone::normalize((string) $tzName);
        try {
            $fromHour = (new \DateTimeImmutable('now', new \DateTimeZone($tzName)))
                ->modify('-1 hour')
                ->format('Y-m-d H:00:00');
            $this->pdo->prepare('DELETE FROM cdr_summary_hour WHERE hour_start < ?')->execute([$fromHour]);
            // One-time backfill only when the hour table is empty (fresh deploy). After that, applyRow owns totals.
            $n = (int) $this->pdo->query('SELECT COUNT(*) FROM cdr_summary_hour')->fetchColumn();
            if ($n === 0 && $this->meta('hourly_backfill_done') !== '1') {
                $this->backfillHourlyFromLiveCdrs($tzName);
                $this->setMeta('hourly_backfill_done', '1');
            }
            return 1;
        } catch (\Throwable $e) {
            error_log('[ownswitch] hourly summary refresh: ' . $e->getMessage());
            return 0;
        }
    }

    private function backfillHourlyFromLiveCdrs(string $tzName): void
    {
        $offset = \Ownswitch\Support\Timezone::offsetSeconds($tzName);
        $hourExpr = 'DATE_FORMAT(DATE_ADD(c.setup_at, INTERVAL ' . (int) $offset . ' SECOND), \'%Y-%m-%d %H:00:00\')';
        $sinceUtc = gmdate('Y-m-d H:i:s', time() - 2 * 3600);
        $answered = "(c.disposition = 'ANSWERED' AND c.duration_actual > 0)";
        $sql = "INSERT INTO cdr_summary_hour
                    (hour_start, customer_id, reseller_id, calls, answered, failed, session_time, sell, buy, profit)
                SELECT {$hourExpr} AS hour_start,
                       COALESCE(c.customer_id, 0),
                       COALESCE(MAX(c.reseller_id), 0),
                       COUNT(*),
                       COALESCE(SUM(CASE WHEN {$answered} THEN 1 ELSE 0 END), 0),
                       COALESCE(SUM(CASE WHEN {$answered} THEN 0 ELSE 1 END), 0),
                       COALESCE(SUM(CASE WHEN {$answered} THEN c.duration_actual ELSE 0 END), 0),
                       COALESCE(SUM(c.customer_charge), 0),
                       COALESCE(SUM(c.carrier_cost), 0),
                       COALESCE(SUM(c.gross_margin), 0)
                FROM cdrs c
                WHERE c.setup_at >= ?
                GROUP BY hour_start, COALESCE(c.customer_id, 0)
                ON DUPLICATE KEY UPDATE
                    reseller_id = VALUES(reseller_id),
                    calls = VALUES(calls),
                    answered = VALUES(answered),
                    failed = VALUES(failed),
                    session_time = VALUES(session_time),
                    sell = VALUES(sell),
                    buy = VALUES(buy),
                    profit = VALUES(profit)";
        $st = $this->pdo->prepare($sql);
        $st->execute([$sinceUtc]);
    }

    private function meta(string $key): string
    {
        try {
            $st = $this->pdo->prepare('SELECT v FROM cdr_summary_meta WHERE k = ? LIMIT 1');
            $st->execute([$key]);
            return (string) ($st->fetchColumn() ?: '');
        } catch (\Throwable) {
            return '';
        }
    }

    private function ensureHourTable(): void
    {
        static $ready = false;
        if ($ready) {
            return;
        }
        try {
            $this->pdo->exec(
                'CREATE TABLE IF NOT EXISTS cdr_summary_hour (
                    hour_start DATETIME NOT NULL,
                    customer_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
                    reseller_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
                    calls INT UNSIGNED NOT NULL DEFAULT 0,
                    answered INT UNSIGNED NOT NULL DEFAULT 0,
                    failed INT UNSIGNED NOT NULL DEFAULT 0,
                    session_time BIGINT UNSIGNED NOT NULL DEFAULT 0,
                    sell DECIMAL(18,6) NOT NULL DEFAULT 0,
                    buy DECIMAL(18,6) NOT NULL DEFAULT 0,
                    profit DECIMAL(18,6) NOT NULL DEFAULT 0,
                    updated_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
                    PRIMARY KEY (hour_start, customer_id),
                    KEY ix_csh_reseller_hour (reseller_id, hour_start)
                 ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
            );
            $ready = true;
        } catch (\Throwable $e) {
            error_log('[ownswitch] cdr_summary_hour ensure: ' . $e->getMessage());
        }
    }

    private function ensureAppliedTable(): void
    {
        static $ready = false;
        if ($ready) {
            return;
        }
        try {
            $this->pdo->exec(
                'CREATE TABLE IF NOT EXISTS cdr_summary_applied (
                    cdr_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
                    day DATE NOT NULL,
                    applied_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
                    KEY ix_csa_day (day)
                 ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
            );
            $ready = true;
        } catch (\Throwable $e) {
            error_log('[ownswitch] cdr_summary_applied ensure: ' . $e->getMessage());
        }
    }

    private function dayLocked(string $day): bool
    {
        try {
            $st = $this->pdo->prepare('SELECT 1 FROM cdr_summary_meta WHERE k = ? AND v = ? LIMIT 1');
            $st->execute(['locked_day:' . $day, '1']);
            return (bool) $st->fetchColumn();
        } catch (\Throwable) {
            return false;
        }
    }

    private function lockDay(string $day): void
    {
        $this->setMeta('locked_day:' . $day, '1');
    }

    /** @return list<string> */
    private function enumerateDays(\DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $out = [];
        $d = $from->setTime(0, 0, 0);
        $end = $to->setTime(0, 0, 0);
        if ($d > $end) {
            return [];
        }
        while ($d <= $end) {
            $out[] = $d->format('Y-m-d');
            $d = $d->modify('+1 day');
        }
        return $out;
    }

    private function rollupDay(string $day, string $tzName): bool
    {
        // Locked days are immutable until Wipe Reports.
        if ($this->dayLocked($day)) {
            return false;
        }

        [$fromUtc, $toUtc] = \Ownswitch\Support\Timezone::localDayRangeToUtc($day, $day, $tzName);

        $metrics = "COUNT(*) AS calls,
            SUM(CASE WHEN disposition = 'ANSWERED' AND duration_actual > 0 THEN 1 ELSE 0 END) AS answered,
            COALESCE(SUM(CASE WHEN disposition = 'ANSWERED' THEN duration_actual ELSE 0 END), 0) AS session_time,
            COALESCE(SUM(customer_charge), 0) AS sell,
            COALESCE(SUM(carrier_cost), 0) AS buy,
            COALESCE(SUM(gross_margin), 0) AS profit,
            COALESCE(SUM(CASE WHEN answer_at IS NOT NULL AND disposition = 'ANSWERED'
                THEN TIMESTAMPDIFF(MICROSECOND, setup_at, answer_at) / 1000 ELSE 0 END), 0) AS pdd_sum_ms,
            SUM(CASE WHEN answer_at IS NOT NULL AND disposition = 'ANSWERED' THEN 1 ELSE 0 END) AS pdd_count";

        $st = $this->pdo->prepare("SELECT {$metrics} FROM cdrs WHERE setup_at >= ? AND setup_at < ?");
        $st->execute([$fromUtc, $toUtc]);
        $tot = $st->fetch(PDO::FETCH_ASSOC) ?: [];
        $calls = (int) ($tot['calls'] ?? 0);
        // Critical Magnus rule: never wipe frozen summaries when live CDRs are gone.
        // (Previously DELETE ran before this check and erased report totals after CDR purge.)
        if ($calls === 0) {
            return false;
        }

        $p50 = 0.0;
        $p95 = 0.0;
        if ((int) ($tot['pdd_count'] ?? 0) > 0) {
            [$p50, $p95] = $this->pddPercentiles($fromUtc, $toUtc);
        }

        $this->pdo->prepare('DELETE FROM cdr_summary_day WHERE day = ?')->execute([$day]);
        $this->pdo->prepare('DELETE FROM cdr_summary_day_user WHERE day = ?')->execute([$day]);
        $this->pdo->prepare('DELETE FROM cdr_summary_day_trunk WHERE day = ?')->execute([$day]);
        $this->pdo->prepare('DELETE FROM cdr_summary_day_destination WHERE day = ?')->execute([$day]);
        $this->pdo->prepare('DELETE FROM cdr_summary_day_sip WHERE day = ?')->execute([$day]);
        $this->pdo->prepare('DELETE FROM cdr_summary_applied WHERE day = ?')->execute([$day]);

        $answered = (int) ($tot['answered'] ?? 0);
        $this->pdo->prepare(
            'INSERT INTO cdr_summary_day
             (day, calls, answered, failed, session_time, sell, buy, profit, pdd_sum_ms, pdd_count, pdd_p50_ms, pdd_p95_ms)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?)'
        )->execute([
            $day, $calls, $answered, max(0, $calls - $answered),
            (int) ($tot['session_time'] ?? 0),
            (string) ($tot['sell'] ?? '0'), (string) ($tot['buy'] ?? '0'), (string) ($tot['profit'] ?? '0'),
            (int) round((float) ($tot['pdd_sum_ms'] ?? 0)), (int) ($tot['pdd_count'] ?? 0), $p50, $p95,
        ]);

        $userSql = "SELECT COALESCE(customer_id, 0) AS customer_id,
                           COALESCE(MAX(reseller_id), 0) AS reseller_id,
                           MAX(COALESCE(NULLIF((SELECT name FROM customers cu WHERE cu.id = c.customer_id), ''),
                                        NULLIF((SELECT username FROM sip_accounts sa WHERE sa.id = c.sip_account_id), ''),
                                        CONCAT('SIP ', NULLIF(c.src, '')),
                                        '(unattributed)')) AS dim_label,
                           {$metrics}
                    FROM cdrs c WHERE setup_at >= ? AND setup_at < ?
                    GROUP BY COALESCE(customer_id, 0)";
        $ust = $this->pdo->prepare($userSql);
        $ust->execute([$fromUtc, $toUtc]);
        $uins = $this->pdo->prepare(
            'INSERT INTO cdr_summary_day_user
             (day, customer_id, reseller_id, dim_label, calls, answered, failed, session_time, sell, buy, profit, pdd_sum_ms, pdd_count)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)'
        );
        foreach ($ust->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $c = (int) $r['calls'];
            $a = (int) $r['answered'];
            $uins->execute([
                $day, (int) $r['customer_id'], (int) $r['reseller_id'], mb_substr((string) $r['dim_label'], 0, 191),
                $c, $a, max(0, $c - $a), (int) $r['session_time'],
                (string) $r['sell'], (string) $r['buy'], (string) $r['profit'],
                (int) round((float) $r['pdd_sum_ms']), (int) $r['pdd_count'],
            ]);
        }

        $trunkLabel = "COALESCE(
            NULLIF((SELECT name FROM carrier_trunks t WHERE t.id = c.carrier_trunk_id), ''),
            IF(c.carrier_trunk_id IS NULL, '(none)', CONCAT('Trunk #', c.carrier_trunk_id))
        )";
        $trunkSql = "SELECT COALESCE(carrier_trunk_id, 0) AS trunk_id, MAX({$trunkLabel}) AS dim_label, {$metrics}
                     FROM cdrs c WHERE setup_at >= ? AND setup_at < ?
                     GROUP BY COALESCE(carrier_trunk_id, 0)";
        $tst = $this->pdo->prepare($trunkSql);
        $tst->execute([$fromUtc, $toUtc]);
        $tins = $this->pdo->prepare(
            'INSERT INTO cdr_summary_day_trunk
             (day, trunk_id, dim_label, calls, answered, failed, session_time, sell, buy, profit, pdd_sum_ms, pdd_count)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?)'
        );
        foreach ($tst->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $c = (int) $r['calls'];
            $a = (int) $r['answered'];
            $tins->execute([
                $day, (int) $r['trunk_id'], mb_substr((string) $r['dim_label'], 0, 191),
                $c, $a, max(0, $c - $a), (int) $r['session_time'],
                (string) $r['sell'], (string) $r['buy'], (string) $r['profit'],
                (int) round((float) $r['pdd_sum_ms']), (int) $r['pdd_count'],
            ]);
        }

        $dstSql = "SELECT COALESCE(customer_id, 0) AS customer_id,
                          COALESCE(MAX(reseller_id), 0) AS reseller_id,
                          COALESCE(NULLIF(dst_prefix, ''), '') AS dst_key,
                          MAX(COALESCE(NULLIF((SELECT destination FROM prefixes p WHERE p.prefix = c.dst_prefix LIMIT 1), ''),
                                       NULLIF(dst_prefix, ''), '(unknown)')) AS dim_label,
                          {$metrics}
                   FROM cdrs c WHERE setup_at >= ? AND setup_at < ?
                   GROUP BY COALESCE(customer_id, 0), COALESCE(NULLIF(dst_prefix, ''), '')";
        $dst = $this->pdo->prepare($dstSql);
        $dst->execute([$fromUtc, $toUtc]);
        $dins = $this->pdo->prepare(
            'INSERT INTO cdr_summary_day_destination
             (day, customer_id, reseller_id, dst_key, dim_label, calls, answered, failed, session_time, sell, buy, profit)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?)'
        );
        foreach ($dst->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $c = (int) $r['calls'];
            $a = (int) $r['answered'];
            $dins->execute([
                $day, (int) $r['customer_id'], (int) $r['reseller_id'],
                mb_substr((string) $r['dst_key'], 0, 32), mb_substr((string) $r['dim_label'], 0, 191),
                $c, $a, max(0, $c - $a), (int) $r['session_time'],
                (string) $r['sell'], (string) $r['buy'], (string) $r['profit'],
            ]);
        }

        $sip = $this->pdo->prepare(
            "SELECT COALESCE(customer_id, 0) AS customer_id, COALESCE(reseller_id, 0) AS reseller_id,
                    COALESCE(sip_response, 0) AS sip_code, COUNT(*) AS calls
             FROM cdrs WHERE setup_at >= ? AND setup_at < ?
             GROUP BY customer_id, reseller_id, sip_code"
        );
        $sip->execute([$fromUtc, $toUtc]);
        $sins = $this->pdo->prepare(
            'INSERT INTO cdr_summary_day_sip (day, customer_id, reseller_id, sip_code, calls) VALUES (?,?,?,?,?)'
        );
        foreach ($sip->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $sins->execute([$day, (int) $r['customer_id'], (int) $r['reseller_id'], (int) $r['sip_code'], (int) $r['calls']]);
        }

        return true;
    }

    /** @return array{0:float,1:float} */
    private function pddPercentiles(string $fromUtc, string $toUtc): array
    {
        $st = $this->pdo->prepare(
            "SELECT TIMESTAMPDIFF(MICROSECOND, setup_at, answer_at) / 1000 AS pdd_ms
             FROM cdrs
             WHERE setup_at >= ? AND setup_at < ?
               AND answer_at IS NOT NULL AND disposition = 'ANSWERED'
             ORDER BY pdd_ms ASC LIMIT 20000"
        );
        $st->execute([$fromUtc, $toUtc]);
        $vals = array_map(static fn ($r) => (float) $r['pdd_ms'], $st->fetchAll(PDO::FETCH_ASSOC) ?: []);
        $n = count($vals);
        if ($n === 0) {
            return [0.0, 0.0];
        }
        return [
            round($vals[(int) floor(($n - 1) * 0.50)], 1),
            round($vals[(int) floor(($n - 1) * 0.95)], 1),
        ];
    }

    private function setMeta(string $k, string $v): void
    {
        $this->pdo->prepare(
            'INSERT INTO cdr_summary_meta (k, v) VALUES (?,?)
             ON DUPLICATE KEY UPDATE v = VALUES(v)'
        )->execute([$k, $v]);
    }
}
