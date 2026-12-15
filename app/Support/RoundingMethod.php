<?php

declare(strict_types=1);

namespace Ownswitch\Support;

/**
 * Per-SIP / per-trunk money rounding for call charges.
 *
 * Tariff rates stay unchanged. Only the computed usage amount is adjusted:
 * - exact   → keep calculated charge (half-up to stored scale, e.g. 0.000650)
 * - roundup → ceil to 4 decimals (e.g. 0.00065 → 0.0007), then store at scale 6
 */
final class RoundingMethod
{
    public const EXACT = 'exact';
    public const ROUNDUP = 'roundup';

    /** Round-up money scale (Connex-style 4dp: 0.00065 → 0.0007). */
    public const ROUNDUP_SCALE = 4;

    public static function normalize(?string $raw): string
    {
        $v = strtolower(trim((string) $raw));
        return match ($v) {
            self::ROUNDUP, 'round_up', 'round-up', 'ceil', 'up' => self::ROUNDUP,
            default => self::EXACT,
        };
    }

    public static function label(?string $raw): string
    {
        return self::normalize($raw) === self::ROUNDUP ? 'Roundup' : 'Exact';
    }

    public static function short(?string $raw): string
    {
        return self::normalize($raw) === self::ROUNDUP ? 'Up' : 'Exact';
    }

    public static function options(): array
    {
        return [
            self::EXACT => 'Exact',
            self::ROUNDUP => 'Roundup',
        ];
    }

    /**
     * Apply method to a non-negative money amount already computed at high precision.
     * Returns a string at $storedScale decimals.
     */
    public static function apply(string $amount, ?string $method, int $storedScale = 6): string
    {
        $m = self::normalize($method);
        if ($m === self::ROUNDUP) {
            $ceiled = self::ceilDecimal($amount, self::ROUNDUP_SCALE);
            return bcadd($ceiled, '0', $storedScale);
        }
        // Exact: half-up to stored scale (existing RatingService behaviour).
        $half = '0.' . str_repeat('0', $storedScale) . '5';
        return bcadd($amount, $half, $storedScale);
    }

    /** Ceiling of a non-negative decimal to $scale places (bcmath only). */
    public static function ceilDecimal(string $value, int $scale): string
    {
        if ($scale < 0) {
            $scale = 0;
        }
        if (!preg_match('/^\d+(\.\d+)?$/', $value)) {
            return bcadd('0', '0', $scale);
        }
        $truncated = bcadd($value, '0', $scale);
        if (bccomp($value, $truncated, 12) <= 0) {
            return $truncated;
        }
        $unit = $scale === 0 ? '1' : ('0.' . str_repeat('0', $scale - 1) . '1');
        return bcadd($truncated, $unit, $scale);
    }
}
