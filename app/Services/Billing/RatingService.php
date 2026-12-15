<?php

declare(strict_types=1);

namespace Ownswitch\Services\Billing;

use InvalidArgumentException;
use Ownswitch\Support\RoundingMethod;

/**
 * CANONICAL billing formula (BILLING_RULES.md). Every preview, CDR settlement and test uses this class.
 *
 *   D_pad   = D > 0 ? D + additional_time : 0
 *   billable: D_pad == 0 -> 0 ; D_pad <= I -> I ; else I + ceil((D_pad - I) / S) * S
 *   Intra seconds = min(I, billable); Inter seconds = billable - Intra
 *   usage   = rate_intra * Intra/60 + rate_inter * Inter/60
 *   usage   then Exact (half-up 6dp) or Roundup (ceil 4dp → 0.00065 becomes 0.0007)
 *   total   = usage + connect_fee   (connect fee only when D > 0 unless charge_connect_on_zero)
 *
 * Rounding Method lives on SIP user (sell) and trunk (buy); tariff rates are not changed.
 * All money math uses bcmath on decimal STRINGS. Floats are rejected (strict_types) and never used.
 */
final class RatingService
{
    /** Scale of stored per-call amounts (DECIMAL(18,6)). */
    public const STORED_SCALE = 6;
    /** Intermediate precision (>= 8 per BILLING_RULES). */
    private const CALC_SCALE = 12;

    /**
     * Convert OpenSIPS ms_duration into connected seconds for I/S billing.
     * Any fractional second ceilings up (12.01s / 12.1s → 13) so a 12/6 plan bills 18.
     * Exact whole seconds stay exact (12000ms → 12).
     */
    public static function connectedSecondsFromMs(int $durationMs): int
    {
        if ($durationMs <= 0) {
            return 0;
        }
        return (int) ceil($durationMs / 1000);
    }

    /**
     * Prefer ms when present; otherwise use whole-second ACC duration.
     */
    public static function connectedSeconds(?int $durationSec, ?int $durationMs): int
    {
        $ms = (int) ($durationMs ?? 0);
        if ($ms > 0) {
            return self::connectedSecondsFromMs($ms);
        }
        return max(0, (int) ($durationSec ?? 0));
    }

    /**
     * Pad answered duration before I/S rounding (additional_time seconds).
     * Unanswered (D=0) stays 0.
     */
    public function paddedDuration(int $duration, int $additionalTime = 0): int
    {
        if ($duration < 0) {
            throw new InvalidArgumentException('Duration must be >= 0');
        }
        if ($additionalTime < 0) {
            throw new InvalidArgumentException('Additional time must be >= 0');
        }
        if ($duration === 0) {
            return 0;
        }
        return $duration + $additionalTime;
    }

    /**
     * @param int $duration  D, answered connected seconds (>= 0) — already padded if needed
     * @param int $initial   I (> 0)
     * @param int $subsequent S (> 0)
     * @param int $minBillable optional minimum billable seconds, applied only when D > 0
     */
    public function billableSeconds(int $duration, int $initial, int $subsequent, int $minBillable = 0): int
    {
        if ($duration < 0) {
            throw new InvalidArgumentException('Duration must be >= 0');
        }
        if ($initial <= 0 || $subsequent <= 0) {
            throw new InvalidArgumentException('Initial and subsequent increments must be > 0');
        }
        if ($minBillable < 0) {
            throw new InvalidArgumentException('Minimum billable seconds must be >= 0');
        }
        if ($duration === 0) {
            return 0;
        }
        $billable = $duration <= $initial
            ? $initial
            : $initial + intdiv($duration - $initial + $subsequent - 1, $subsequent) * $subsequent; // ceil((D-I)/S)*S
        return max($billable, $minBillable);
    }

    /**
     * Split billable into Intra (first I seconds) and Inter (remainder).
     *
     * @return array{0:int,1:int} [intra_seconds, inter_seconds]
     */
    public function splitIntraInter(int $billable, int $initial): array
    {
        if ($billable <= 0) {
            return [0, 0];
        }
        $intra = min(max(1, $initial), $billable);
        return [$intra, $billable - $intra];
    }

    /**
     * usage_charge = rate * billable / 60, then Exact / Roundup (SIP or trunk setting).
     *
     * @param string $ratePerMinute non-negative decimal string
     * @param string $roundingMethod exact|roundup
     */
    public function usageCharge(string $ratePerMinute, int $billableSeconds, string $roundingMethod = RoundingMethod::EXACT): string
    {
        self::assertDecimal($ratePerMinute, 'rate');
        if ($billableSeconds < 0) {
            throw new InvalidArgumentException('Billable seconds must be >= 0');
        }
        $raw = bcdiv(bcmul($ratePerMinute, (string) $billableSeconds, self::CALC_SCALE), '60', self::CALC_SCALE);
        return RoundingMethod::apply($raw, $roundingMethod, self::STORED_SCALE);
    }

    /**
     * Dual-rate usage: Intra for first I billable seconds, Inter for the rest.
     * Rounding is applied once on the combined raw usage (not per leg).
     *
     * @param string $rateIntra per-minute Intra (first block)
     * @param string $rateInter per-minute Inter (subsequent blocks); empty/null uses Intra
     * @param string $roundingMethod exact|roundup
     */
    public function usageChargeIntraInter(
        string $rateIntra,
        string $rateInter,
        int $billable,
        int $initial,
        string $roundingMethod = RoundingMethod::EXACT,
    ): string {
        self::assertDecimal($rateIntra, 'intra rate');
        $inter = trim($rateInter) !== '' ? $rateInter : $rateIntra;
        self::assertDecimal($inter, 'inter rate');
        [$intraSec, $interSec] = $this->splitIntraInter($billable, $initial);
        $raw1 = $intraSec > 0
            ? bcdiv(bcmul($rateIntra, (string) $intraSec, self::CALC_SCALE), '60', self::CALC_SCALE)
            : '0';
        $raw2 = $interSec > 0
            ? bcdiv(bcmul($inter, (string) $interSec, self::CALC_SCALE), '60', self::CALC_SCALE)
            : '0';
        $raw = bcadd($raw1, $raw2, self::CALC_SCALE);
        return RoundingMethod::apply($raw, $roundingMethod, self::STORED_SCALE);
    }

    /**
     * Full rating of one call leg.
     *
     * @return array{
     *   billable_seconds:int,usage_charge:string,connect_fee:string,total:string,answered:bool,
     *   duration_padded:int,intra_seconds:int,inter_seconds:int,rate_intra:string,rate_inter:string,additional_time:int,
     *   rounding_method:string
     * }
     */
    public function rate(
        string $ratePerMinute,
        int $initial,
        int $subsequent,
        int $duration,
        string $connectFee = '0',
        bool $chargeConnectOnZero = false,
        int $minBillable = 0,
        ?string $rateInter = null,
        int $additionalTime = 0,
        string $roundingMethod = RoundingMethod::EXACT,
    ): array {
        self::assertDecimal($ratePerMinute, 'rate');
        self::assertDecimal($connectFee, 'connect fee');
        $inter = ($rateInter !== null && trim($rateInter) !== '') ? $rateInter : $ratePerMinute;
        self::assertDecimal($inter, 'inter rate');
        $rounding = RoundingMethod::normalize($roundingMethod);

        $padded = $this->paddedDuration($duration, $additionalTime);
        $billable = $this->billableSeconds($padded, $initial, $subsequent, $minBillable);
        [$intraSec, $interSec] = $this->splitIntraInter($billable, $initial);
        $usage = $this->usageChargeIntraInter($ratePerMinute, $inter, $billable, $initial, $rounding);
        $fee = ($duration > 0 || $chargeConnectOnZero) ? self::round($connectFee, self::STORED_SCALE) : self::round('0', self::STORED_SCALE);
        return [
            'billable_seconds' => $billable,
            'usage_charge'     => $usage,
            'connect_fee'      => $fee,
            'total'            => bcadd($usage, $fee, self::STORED_SCALE),
            'answered'         => $duration > 0,
            'duration_padded'  => $padded,
            'intra_seconds'    => $intraSec,
            'inter_seconds'    => $interSec,
            'rate_intra'       => $ratePerMinute,
            'rate_inter'       => $inter,
            'additional_time'  => max(0, $additionalTime),
            'rounding_method'  => $rounding,
        ];
    }

    /** Margin = customer total - carrier total (scale 6). */
    public function margin(string $customerTotal, string $carrierTotal): string
    {
        return bcsub($customerTotal, $carrierTotal, self::STORED_SCALE);
    }

    /** Round half-up (away from zero) to $scale decimals using bcmath only. */
    public static function round(string $value, int $scale): string
    {
        $half = '0.' . str_repeat('0', $scale) . '5';
        return bccomp($value, '0', self::CALC_SCALE) < 0
            ? bcsub($value, $half, $scale)
            : bcadd($value, $half, $scale);
    }

    public static function assertDecimal(string $v, string $label): void
    {
        if (!preg_match('/^\d+(\.\d+)?$/', $v)) {
            throw new InvalidArgumentException("Invalid {$label}: must be a non-negative decimal string");
        }
    }
}
