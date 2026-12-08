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
 * Feature is off when both Delayed Bye and MCD are 0 — no hold, no “applied”.
 * Customer charges always use actual talk time. Carrier buy uses the extended
 * duration only when the trunk “Count Delayed duration in Buying” flag is on
 * (or ACC already stored a SIP-held carrier duration while the feature is on).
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
        if (!self::enabled($mcd, $delayedBye)) {
            return 0;
        }
        return max(0, $mcd - $actual) + $delayedBye;
    }

    /** MCD portion of the hold: max(0, MCD − actual). 0 when feature off. */
    public static function mcdHoldSeconds(int $actual, int $mcd, int $delayedBye = 0): int
    {
        if (!self::enabled($mcd, $delayedBye)) {
            return 0;
        }
        $actual = max(0, $actual);
        $mcd = max(0, min(self::MAX_SECONDS, $mcd));
        return max(0, $mcd - $actual);
    }

    /**
     * Connected seconds to use for carrier / buy rating.
     * Extended duration only when the feature is on and $countBuying is true.
     */
    public static function carrierDuration(int $actual, int $mcd, int $delayedBye, bool $countBuying): int
    {
        $actual = max(0, $actual);
        if (!$countBuying || !self::enabled($mcd, $delayedBye)) {
            return $actual;
        }
        return $actual + self::extensionSeconds($actual, $mcd, $delayedBye);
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
     * Hold/applied are only non-zero when the trunk feature is enabled.
     *
     * @param array{
     *   delay_bye?:mixed,
     *   delay_mcd?:mixed,
     *   count_buying?:mixed,
     *   actual?:mixed,
     *   duration_carrier?:mixed,
     *   sip_trace?:mixed
     * } $in
     * @return array{
     *   delay_bye:int,
     *   delay_mcd:int,
     *   count_buying:bool,
     *   actual:int,
     *   mcd_hold:int,
     *   bye_hold:int,
     *   hold:int,
     *   applied:bool,
     *   buy_uses_hold:bool,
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

        // Trunk settings win when present (authoritative for “is feature on?”).
        if (array_key_exists('delay_bye', $in) && $in['delay_bye'] !== null && $in['delay_bye'] !== '') {
            $bye = self::clampSeconds($in['delay_bye']);
        }
        if (array_key_exists('delay_mcd', $in) && $in['delay_mcd'] !== null && $in['delay_mcd'] !== '') {
            $mcd = self::clampSeconds($in['delay_mcd']);
        }

        if ($trace !== '') {
            if ($bye === null && preg_match('/delay\s*bye\s*[:=]\s*(\d+)/i', $trace, $m)) {
                $bye = self::clampSeconds($m[1]);
                $fromTrace = true;
            }
            if ($mcd === null && preg_match('/delay\s*mcd\s*[:=]\s*(\d+)/i', $trace, $m)) {
                $mcd = self::clampSeconds($m[1]);
                $fromTrace = true;
            }
            if (($bye === null || $mcd === null)
                && preg_match('/delayed_bye\b.*?\bmcd=(\d+).*?\bextra=(\d+)/is', $trace, $m)) {
                if ($mcd === null) {
                    $mcd = self::clampSeconds($m[1]);
                    $fromTrace = true;
                }
                if ($bye === null) {
                    $bye = self::clampSeconds($m[2]);
                    $fromTrace = true;
                }
            }
        }

        $bye = $bye ?? 0;
        $mcd = $mcd ?? 0;
        $countBuying = !empty($in['count_buying']);
        $actual = max(0, (int) ($in['actual'] ?? 0));
        $featureOn = self::enabled($mcd, $bye);

        if (!$featureOn) {
            return [
                'delay_bye' => 0,
                'delay_mcd' => 0,
                'count_buying' => $countBuying,
                'actual' => $actual,
                'mcd_hold' => 0,
                'bye_hold' => 0,
                'hold' => 0,
                'applied' => false,
                'buy_uses_hold' => false,
                'carrier_seconds' => $actual,
                'from_trace' => $fromTrace,
            ];
        }

        $mcdHold = self::mcdHoldSeconds($actual, $mcd, $bye);
        $byeHold = self::clampSeconds($bye);
        $hold = $mcdHold + $byeHold;
        if ($hold > 600) {
            $hold = 600;
        }
        $applied = $hold > 0 && $actual > 0;

        // ACC SIP-held duration only counts when the feature is on (never confuse with I/S billable).
        $carrierFromAcc = isset($in['duration_carrier']) && is_numeric($in['duration_carrier'])
            ? max(0, (int) $in['duration_carrier'])
            : null;
        if ($carrierFromAcc !== null && $carrierFromAcc > $actual) {
            $hold = max($hold, min(600, $carrierFromAcc - $actual));
            $applied = $hold > 0;
            $carrier = $carrierFromAcc;
        } else {
            $carrier = $applied ? ($actual + $hold) : $actual;
        }

        // Buy extension needs the buying checkbox (SIP-held ACC still counts as buy hold).
        $buyUsesHold = $applied && ($countBuying || ($carrierFromAcc !== null && $carrierFromAcc > $actual));

        return [
            'delay_bye' => $bye,
            'delay_mcd' => $mcd,
            'count_buying' => $countBuying,
            'actual' => $actual,
            'mcd_hold' => $mcdHold,
            'bye_hold' => $byeHold,
            'hold' => $applied ? $hold : 0,
            'applied' => $applied,
            'buy_uses_hold' => $buyUsesHold,
            // SIP/carrier connected estimate when hold applies (independent of buy checkbox).
            'carrier_seconds' => $applied ? $carrier : $actual,
            'from_trace' => $fromTrace,
        ];
    }

    /** Lines appended to sip_trace so CDR detail keeps per-call delay facts. */
    public static function traceAnnotation(int $actual, int $mcd, int $delayedBye, bool $countBuying = false): string
    {
        $sum = self::summarizeCall([
            'delay_bye' => $delayedBye,
            'delay_mcd' => $mcd,
            'actual' => $actual,
            'count_buying' => $countBuying,
        ]);
        $lines = [
            'Delay BYE: ' . $sum['delay_bye'] . 's',
            'Delay MCD: ' . $sum['delay_mcd'] . 's',
            'Hold added: ' . $sum['hold'] . 's (actual ' . $sum['actual'] . 's → carrier ' . $sum['carrier_seconds'] . 's)',
            'Delay applied: ' . ($sum['applied'] ? 'yes' : 'no'),
            'Buy uses hold: ' . ($sum['buy_uses_hold'] ? 'yes' : 'no'),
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
