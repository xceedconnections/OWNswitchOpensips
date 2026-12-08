<?php

declare(strict_types=1);

namespace Ownswitch\Support;

use PDO;

/**
 * Trunk Delayed Bye / MCD helpers.
 *
 * Extension after the real hangup:
 *   max(0, MCD − actual) + Delayed Bye
 * so the carrier leg is held until about max(actual, MCD) + Delayed Bye.
 *
 * Example: actual 10s, MCD 12, Delayed Bye 0 → hold 2s → carrier ≈ 12s.
 *
 * Customer charges always use actual talk time. When hold applies on a call,
 * carrier buy cost uses the extended (held) duration.
 */
final class DelayedBye
{
    public const MAX_SECONDS = 3600;

    /** Seconds to hold the carrier leg after the real hangup. */
    public static function extensionSeconds(int $actual, int $mcd, int $delayedBye): int
    {
        $actual = max(0, $actual);
        $mcd = max(0, min(self::MAX_SECONDS, $mcd));
        $delayedBye = max(0, min(self::MAX_SECONDS, $delayedBye));
        return max(0, $mcd - $actual) + $delayedBye;
    }

    /** MCD portion of the hold: max(0, MCD − actual). */
    public static function mcdHoldSeconds(int $actual, int $mcd): int
    {
        $actual = max(0, $actual);
        $mcd = max(0, min(self::MAX_SECONDS, $mcd));
        return max(0, $mcd - $actual);
    }

    /**
     * Connected seconds to use for carrier / buy rating.
     * When hold would apply (extension > 0), buy always uses the extended duration.
     * $countBuying is kept for callers/docs; hold>0 forces buy extension.
     */
    public static function carrierDuration(int $actual, int $mcd, int $delayedBye, bool $countBuying = true): int
    {
        $actual = max(0, $actual);
        $hold = self::extensionSeconds($actual, $mcd, $delayedBye);
        if ($hold > 0) {
            return $actual + $hold;
        }
        if (!$countBuying) {
            return $actual;
        }
        return $actual;
    }

    public static function enabled(int $mcd, int $delayedBye): bool
    {
        return $mcd > 0 || $delayedBye > 0;
    }

    public static function clampSeconds(mixed $raw): int
    {
        $n = (int) $raw;
        if ($n < 0) {
            return 0;
        }
        if ($n > self::MAX_SECONDS) {
            return self::MAX_SECONDS;
        }
        return $n;
    }

    /**
     * Per-call Delay BYE / MCD breakdown for SIP trace and billing.
     *
     * @param array{delay_bye?:mixed,delay_mcd?:mixed,actual?:mixed,duration_carrier?:mixed,sip_trace?:mixed} $in
     * @return array{
     *   delay_bye:int,
     *   delay_mcd:int,
     *   actual:int,
     *   mcd_hold:int,
     *   bye_hold:int,
     *   hold:int,
     *   applied:bool,
     *   carrier_seconds:int,
     *   from_trace:bool
     * }
     */
    public static function summarizeCall(array $in): array
    {
        $trace = trim((string) ($in['sip_trace'] ?? ''));
        $fromTrace = false;
        $bye = null;
        $mcd = null;
        $holdFromTrace = null;

        if ($trace !== '') {
            if (preg_match('/delay\s*bye\s*[:=]\s*(\d+)/i', $trace, $m)) {
                $bye = self::clampSeconds($m[1]);
                $fromTrace = true;
            }
            if (preg_match('/delay\s*mcd\s*[:=]\s*(\d+)/i', $trace, $m)) {
                $mcd = self::clampSeconds($m[1]);
                $fromTrace = true;
            }
            if (preg_match('/hold\s*added\s*[:=]\s*(\d+)/i', $trace, $m)) {
                $holdFromTrace = self::clampSeconds($m[1]);
                $fromTrace = true;
            }
            if (($bye === null || $mcd === null)
                && preg_match('/delayed_bye\b.*?\bmcd=(\d+).*?\bextra=(\d+)/is', $trace, $m)) {
                if ($mcd === null) {
                    $mcd = self::clampSeconds($m[1]);
                }
                if ($bye === null) {
                    $bye = self::clampSeconds($m[2]);
                }
                $fromTrace = true;
            }
        }

        if ($bye === null && array_key_exists('delay_bye', $in) && $in['delay_bye'] !== null && $in['delay_bye'] !== '') {
            $bye = self::clampSeconds($in['delay_bye']);
        }
        if ($mcd === null && array_key_exists('delay_mcd', $in) && $in['delay_mcd'] !== null && $in['delay_mcd'] !== '') {
            $mcd = self::clampSeconds($in['delay_mcd']);
        }
        $bye = $bye ?? 0;
        $mcd = $mcd ?? 0;

        $actual = max(0, (int) ($in['actual'] ?? 0));
        $mcdHold = self::mcdHoldSeconds($actual, $mcd);
        $byeHold = self::clampSeconds($bye);
        $hold = $holdFromTrace !== null ? $holdFromTrace : ($mcdHold + $byeHold);
        // Cap matches OpenSIPS delayed_bye_hold (600s).
        if ($hold > 600) {
            $hold = 600;
        }
        $applied = $hold > 0 && $actual > 0;
        $carrierFromAcc = isset($in['duration_carrier']) && is_numeric($in['duration_carrier'])
            ? max(0, (int) $in['duration_carrier'])
            : null;
        if ($carrierFromAcc !== null && $carrierFromAcc > $actual) {
            $carrier = $carrierFromAcc;
            $hold = max($hold, $carrier - $actual);
            $applied = true;
        } else {
            $carrier = $applied ? ($actual + $hold) : $actual;
        }

        return [
            'delay_bye' => $bye,
            'delay_mcd' => $mcd,
            'actual' => $actual,
            'mcd_hold' => $mcdHold,
            'bye_hold' => $byeHold,
            'hold' => $hold,
            'applied' => $applied,
            'carrier_seconds' => $carrier,
            'from_trace' => $fromTrace,
        ];
    }

    /** Lines appended to sip_trace so CDR detail keeps per-call delay facts. */
    public static function traceAnnotation(int $actual, int $mcd, int $delayedBye): string
    {
        $sum = self::summarizeCall([
            'delay_bye' => $delayedBye,
            'delay_mcd' => $mcd,
            'actual' => $actual,
        ]);
        $lines = [
            'Delay BYE: ' . $sum['delay_bye'] . 's',
            'Delay MCD: ' . $sum['delay_mcd'] . 's',
            'Hold added: ' . $sum['hold'] . 's (actual ' . $sum['actual'] . 's → carrier ' . $sum['carrier_seconds'] . 's)',
            'Delay applied: ' . ($sum['applied'] ? 'yes' : 'no'),
        ];
        return implode("\n", $lines);
    }

    /** Idempotent ALTER when migrate was skipped. */
    public static function ensureColumns(PDO $pdo): void
    {
        static $done = false;
        if ($done) {
            return;
        }
        $cols = [
            'delayed_bye' => 'INT UNSIGNED NOT NULL DEFAULT 0',
            'delayed_bye_mcd' => 'INT UNSIGNED NOT NULL DEFAULT 0',
            'delayed_bye_count_buying' => 'TINYINT(1) NOT NULL DEFAULT 0',
        ];
        foreach ($cols as $col => $def) {
            try {
                $st = $pdo->query(
                    "SELECT COUNT(*) FROM information_schema.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'carrier_trunks'
                       AND COLUMN_NAME = " . $pdo->quote($col)
                );
                if ((int) $st->fetchColumn() === 0) {
                    $pdo->exec("ALTER TABLE carrier_trunks ADD COLUMN `{$col}` {$def}");
                }
            } catch (\Throwable $e) {
                error_log('[ownswitch] delayed_bye ensure ' . $col . ': ' . $e->getMessage());
            }
        }
        $done = true;
    }
}
