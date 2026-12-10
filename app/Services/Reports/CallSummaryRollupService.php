<?php

declare(strict_types=1);

namespace Ownswitch\Services\Reports;

use Ownswitch\Services\Settings\SettingsService;
use PDO;

/**
 * Magnus-style frozen daily CDR summaries.
 *
 * Open days (today + yesterday in system TZ) are recomputed from live cdrs.
 * Older days are written once and left alone so deleting CDRs does not wipe reports.
 */
final class CallSummaryRollupService
{
    public function __construct(private PDO $pdo)
    {
    }

    /** @return array{days:list<string>,wrote:int,skipped_frozen:int,tz:string} */
    public function rollup(?\DateTimeImmutable $from = null, ?\DateTimeImmutable $to = null, bool $force = false): array
    {
        $tzName = (new SettingsService($this->pdo))->get('system_timezone', 'UTC') ?: 'UTC';
        $tzName = \Ownswitch\Support\Timezone::normalize((string) $tzName);
        $tz = new \DateTimeZone($tzName);
        $nowLocal = new \DateTimeImmutable('now', $tz);
        $openDays = [
            $nowLocal->format('Y-m-d'),
            $nowLocal->modify('-1 day')->format('Y-m-d'),
        ];

        if ($from === null || $to === null) {
            // Default: refresh open days + backfill any missing historical days that still have CDRs.
            $days = $this->daysNeedingWork($tz, $openDays);
        } else {
            $days = $this->enumerateDays($from->setTimezone($tz), $to->setTimezone($tz));
        }

        $wrote = 0;
        $skipped = 0;
        foreach ($days as $day) {
            $isOpen = in_array($day, $openDays, true);
            // Locked days (frozen before CDR purge) never recompute from live CDRs.
            if (!$force && $this->dayLocked($day)) {
                $skipped++;
                continue;
            }
            if (!$force && !$isOpen && $this->dayFrozen($day)) {
                $skipped++;
                continue;
            }
            if ($this->rollupDay($day, $tzName)) {
                $wrote++;
            }
        }

        $this->setMeta('last_rollup_at', gmdate('Y-m-d H:i:s'));
        $this->setMeta('rollup_tz', $tzName);

        return ['days' => $days, 'wrote' => $wrote, 'skipped_frozen' => $skipped, 'tz' => $tzName];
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
     * Snapshot local days into report summaries, then lock them so a later open-day
     * refresh cannot wipe totals after CDRs are deleted.
     *
     * @param list<string> $days Y-m-d in system timezone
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
        sort($days);
        $wrote = 0;
        foreach ($days as $day) {
            if ($this->rollupDay($day, $tzName)) {
                $wrote++;
            }
            $this->lockDay($day);
        }
        if ($days !== []) {
            $this->setMeta('last_rollup_at', gmdate('Y-m-d H:i:s'));
            $this->setMeta('rollup_tz', $tzName);
        }
        return ['wrote' => $wrote, 'locked' => count($days), 'tz' => $tzName];
    }

    /** @param list<int> $cdrIds */
    public function freezeDaysForCdrIds(array $cdrIds): array
    {
        $cdrIds = array_values(array_unique(array_filter(array_map('intval', $cdrIds), static fn ($i) => $i > 0)));
        if ($cdrIds === []) {
            return ['wrote' => 0, 'locked' => 0, 'tz' => ''];
        }
        $tzName = (new SettingsService($this->pdo))->get('system_timezone', 'UTC') ?: 'UTC';
        $tzName = \Ownswitch\Support\Timezone::normalize((string) $tzName);
        $ph = implode(',', array_fill(0, count($cdrIds), '?'));
        $st = $this->pdo->prepare("SELECT setup_at FROM cdrs WHERE id IN ({$ph})");
        $st->execute($cdrIds);
        $days = [];
        $tz = new \DateTimeZone($tzName);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) ?: [] as $setup) {
            try {
                $days[] = (new \DateTimeImmutable((string) $setup, new \DateTimeZone('UTC')))
                    ->setTimezone($tz)
                    ->format('Y-m-d');
            } catch (\Throwable) {
            }
        }
        return $this->freezeDaysBeforePurge($days);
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

    /** @param list<string> $openDays @return list<string> */
    private function daysNeedingWork(\DateTimeZone $tz, array $openDays): array
    {
        $days = $openDays;
        // Backfill any historical local days that still have CDRs and are not frozen yet.
        $range = $this->pdo->query('SELECT MIN(setup_at) AS a, MAX(setup_at) AS b FROM cdrs')->fetch(PDO::FETCH_ASSOC) ?: [];
        if (!empty($range['a']) && !empty($range['b'])) {
            $from = (new \DateTimeImmutable((string) $range['a'], new \DateTimeZone('UTC')))->setTimezone($tz);
            $to = (new \DateTimeImmutable((string) $range['b'], new \DateTimeZone('UTC')))->setTimezone($tz);
            foreach ($this->enumerateDays($from, $to) as $d) {
                if (!$this->dayFrozen($d) || in_array($d, $openDays, true)) {
                    $days[] = $d;
                }
            }
        }
        $days = array_values(array_unique($days));
        sort($days);
        return $days;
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

    private function dayFrozen(string $day): bool
    {
        $st = $this->pdo->prepare('SELECT 1 FROM cdr_summary_day WHERE day = ? LIMIT 1');
        $st->execute([$day]);
        return (bool) $st->fetchColumn();
    }

    private function rollupDay(string $day, string $tzName): bool
    {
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

        // Totals
        $st = $this->pdo->prepare(
            "SELECT {$metrics} FROM cdrs WHERE setup_at >= ? AND setup_at < ?"
        );
        $st->execute([$fromUtc, $toUtc]);
        $tot = $st->fetch(PDO::FETCH_ASSOC) ?: [];
        $calls = (int) ($tot['calls'] ?? 0);
        // If open/forced day has zero CDRs, still upsert zeros only when forcing open-day refresh;
        // for historical backfill with no rows, skip creating empty frozen day.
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

        if ($calls === 0) {
            // Keep empty open-day placeholder so UI can show zeros; historical empty = no row.
            return false;
        }

        $answered = (int) ($tot['answered'] ?? 0);
        $this->pdo->prepare(
            'INSERT INTO cdr_summary_day
             (day, calls, answered, failed, session_time, sell, buy, profit, pdd_sum_ms, pdd_count, pdd_p50_ms, pdd_p95_ms)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?)'
        )->execute([
            $day,
            $calls,
            $answered,
            max(0, $calls - $answered),
            (int) ($tot['session_time'] ?? 0),
            (string) ($tot['sell'] ?? '0'),
            (string) ($tot['buy'] ?? '0'),
            (string) ($tot['profit'] ?? '0'),
            (int) round((float) ($tot['pdd_sum_ms'] ?? 0)),
            (int) ($tot['pdd_count'] ?? 0),
            $p50,
            $p95,
        ]);

        // Per user (freeze label)
        $userSql = "SELECT COALESCE(customer_id, 0) AS customer_id,
                           COALESCE(MAX(reseller_id), 0) AS reseller_id,
                           MAX(COALESCE(NULLIF((SELECT name FROM customers cu WHERE cu.id = c.customer_id), ''),
                                        NULLIF((SELECT username FROM sip_accounts sa WHERE sa.id = c.sip_account_id), ''),
                                        CONCAT('SIP ', NULLIF(c.src, '')),
                                        '(unattributed)')) AS dim_label,
                           {$metrics}
                    FROM cdrs c
                    WHERE setup_at >= ? AND setup_at < ?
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
                $day,
                (int) $r['customer_id'],
                (int) $r['reseller_id'],
                mb_substr((string) $r['dim_label'], 0, 191),
                $c,
                $a,
                max(0, $c - $a),
                (int) $r['session_time'],
                (string) $r['sell'],
                (string) $r['buy'],
                (string) $r['profit'],
                (int) round((float) $r['pdd_sum_ms']),
                (int) $r['pdd_count'],
            ]);
        }

        // Per trunk (freeze label)
        $trunkLabel = "COALESCE(
            NULLIF((SELECT name FROM carrier_trunks t WHERE t.id = c.carrier_trunk_id), ''),
            (SELECT ct.name FROM carrier_trunks ct
              WHERE c.sip_trace LIKE CONCAT('%OpenSIPS drouting gateway/gw-', ct.id, '/%')
              ORDER BY ct.id ASC LIMIT 1),
            IF(c.carrier_trunk_id IS NULL, '(none)', CONCAT('Trunk #', c.carrier_trunk_id))
        )";
        $trunkSql = "SELECT COALESCE(carrier_trunk_id, 0) AS trunk_id,
                            MAX({$trunkLabel}) AS dim_label,
                            {$metrics}
                     FROM cdrs c
                     WHERE setup_at >= ? AND setup_at < ?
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
                $day,
                (int) $r['trunk_id'],
                mb_substr((string) $r['dim_label'], 0, 191),
                $c,
                $a,
                max(0, $c - $a),
                (int) $r['session_time'],
                (string) $r['sell'],
                (string) $r['buy'],
                (string) $r['profit'],
                (int) round((float) $r['pdd_sum_ms']),
                (int) $r['pdd_count'],
            ]);
        }

        // Per destination (+ customer for tenancy)
        $dstSql = "SELECT COALESCE(customer_id, 0) AS customer_id,
                          COALESCE(MAX(reseller_id), 0) AS reseller_id,
                          COALESCE(NULLIF(dst_prefix, ''), '') AS dst_key,
                          MAX(COALESCE(NULLIF((SELECT destination FROM prefixes p WHERE p.prefix = c.dst_prefix LIMIT 1), ''),
                                       NULLIF(dst_prefix, ''),
                                       '(unknown)')) AS dim_label,
                          {$metrics}
                   FROM cdrs c
                   WHERE setup_at >= ? AND setup_at < ?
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
                $day,
                (int) $r['customer_id'],
                (int) $r['reseller_id'],
                mb_substr((string) $r['dst_key'], 0, 32),
                mb_substr((string) $r['dim_label'], 0, 191),
                $c,
                $a,
                max(0, $c - $a),
                (int) $r['session_time'],
                (string) $r['sell'],
                (string) $r['buy'],
                (string) $r['profit'],
            ]);
        }

        // SIP codes
        $sip = $this->pdo->prepare(
            "SELECT COALESCE(customer_id, 0) AS customer_id,
                    COALESCE(reseller_id, 0) AS reseller_id,
                    COALESCE(sip_response, 0) AS sip_code,
                    COUNT(*) AS calls
             FROM cdrs
             WHERE setup_at >= ? AND setup_at < ?
             GROUP BY customer_id, reseller_id, sip_code"
        );
        $sip->execute([$fromUtc, $toUtc]);
        $sins = $this->pdo->prepare(
            'INSERT INTO cdr_summary_day_sip (day, customer_id, reseller_id, sip_code, calls) VALUES (?,?,?,?,?)'
        );
        foreach ($sip->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $sins->execute([
                $day,
                (int) $r['customer_id'],
                (int) $r['reseller_id'],
                (int) $r['sip_code'],
                (int) $r['calls'],
            ]);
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
             ORDER BY pdd_ms ASC
             LIMIT 20000"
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
