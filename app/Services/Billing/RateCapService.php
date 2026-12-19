<?php

declare(strict_types=1);

namespace Ownswitch\Services\Billing;

use PDO;

/**
 * Two independent CAPs:
 * - SIP user CAP → compared to the customer's tariff (sell) Intra or Inter rate.
 * - Trunk CAP → compared to the provider (buy) Intra or Inter rate for that trunk.
 *
 * rate_cap_type: blank when no CAP; otherwise intra or inter on the SIP user / trunk form.
 *
 * Hot path: at most one sip_accounts row and one carrier_trunks row (caller may
 * preload the trunk row to avoid a second trunk SELECT in DialTrunkGateService).
 */
final class RateCapService
{
    public const TYPE_INTRA = 'intra';
    public const TYPE_INTER = 'inter';

    public function __construct(private PDO $pdo, private RateResolver $rates)
    {
    }

    /**
     * @param array<string,mixed>|null $trunkRow Optional preloaded trunk (id, rate_cap, rate_cap_type, …)
     * @return array{
     *   allow:bool,reason:string,
     *   sell_rate:?string,buy_rate:?string,
     *   user_cap:?string,trunk_cap:?string,
     *   user_cap_type:?string,trunk_cap_type:?string
     * }
     */
    public function authorize(?string $sipUsername, string $destination, int $trunkId, ?array $trunkRow = null): array
    {
        $dst = preg_replace('/\D+/', '', $destination) ?? '';
        if ($dst === '' || $trunkId <= 0) {
            return [
                'allow' => true,
                'reason' => 'skip',
                'sell_rate' => null,
                'buy_rate' => null,
                'user_cap' => null,
                'trunk_cap' => null,
                'user_cap_type' => null,
                'trunk_cap_type' => null,
            ];
        }

        $userCapRow = $this->userCapRow($sipUsername);
        $userCap = $userCapRow['cap'] ?? null;
        $userType = $userCapRow['type'] ?? self::TYPE_INTRA;
        $sellRate = null;
        if ($userCap !== null) {
            $customerId = $userCapRow['customer_id'] ?? null;
            if ($customerId === null || $customerId <= 0) {
                return [
                    'allow' => false,
                    'reason' => 'User CAP set but SIP account has no customer',
                    'sell_rate' => null,
                    'buy_rate' => null,
                    'user_cap' => $userCap,
                    'trunk_cap' => null,
                    'user_cap_type' => $userType,
                    'trunk_cap_type' => null,
                ];
            }
            $sell = $this->resolveSellRate((int) $customerId, $dst);
            $sellRate = $sell !== null ? $this->pickRate($sell, $userType) : null;
            if ($sellRate === null) {
                return [
                    'allow' => false,
                    'reason' => 'Blocked by user CAP (no customer tariff, cap ' . $userCap . ')',
                    'sell_rate' => null,
                    'buy_rate' => null,
                    'user_cap' => $userCap,
                    'trunk_cap' => null,
                    'user_cap_type' => $userType,
                    'trunk_cap_type' => null,
                ];
            }
            if (bccomp($sellRate, $userCap, 8) === 1) {
                $label = $this->typeLabel($userType);
                return [
                    'allow' => false,
                    'reason' => 'Blocked by user CAP (' . $label . ' tariff ' . $sellRate . ' > cap ' . $userCap . ')',
                    'sell_rate' => $sellRate,
                    'buy_rate' => null,
                    'user_cap' => $userCap,
                    'trunk_cap' => null,
                    'user_cap_type' => $userType,
                    'trunk_cap_type' => null,
                ];
            }
        }

        $trunkCapRow = $trunkRow !== null
            ? $this->capFromTrunkRow($trunkRow)
            : $this->trunkCapRow($trunkId);
        $trunkCap = $trunkCapRow['cap'] ?? null;
        $trunkType = $trunkCapRow['type'] ?? self::TYPE_INTRA;
        // Skip provider-rate resolve when trunk CAP is not set (hot path at high CPS).
        $buyRate = null;
        if ($trunkCap !== null) {
            // OpenSIPS trunk-gate often passes PP+digits (customer dial form). Provider
            // tariffs are stored on the post-strip route digits — try both.
            $customerId = $userCapRow['customer_id'] ?? null;
            $buy = $this->resolveBuyRate($trunkId, $dst, $customerId);
            $buyRate = $buy !== null ? $this->pickRate($buy, $trunkType) : null;
        }

        if ($trunkCap !== null && $buyRate !== null && bccomp($buyRate, $trunkCap, 8) === 1) {
            $label = $this->typeLabel($trunkType);
            return [
                'allow' => false,
                'reason' => 'Blocked by trunk CAP (' . $label . ' buy ' . $buyRate . ' > cap ' . $trunkCap . ')',
                'sell_rate' => $sellRate,
                'buy_rate' => $buyRate,
                'user_cap' => $userCap,
                'trunk_cap' => $trunkCap,
                'user_cap_type' => $userType,
                'trunk_cap_type' => $trunkType,
            ];
        }
        if ($trunkCap !== null && $buyRate === null) {
            return [
                'allow' => false,
                'reason' => 'Blocked by trunk CAP (no provider rate, cap ' . $trunkCap . ')',
                'sell_rate' => $sellRate,
                'buy_rate' => null,
                'user_cap' => $userCap,
                'trunk_cap' => $trunkCap,
                'user_cap_type' => $userType,
                'trunk_cap_type' => $trunkType,
            ];
        }

        return [
            'allow' => true,
            'reason' => 'ok',
            'sell_rate' => $sellRate,
            'buy_rate' => $buyRate,
            'user_cap' => $userCap,
            'trunk_cap' => $trunkCap,
            'user_cap_type' => $userCap !== null ? $userType : null,
            'trunk_cap_type' => $trunkCap !== null ? $trunkType : null,
        ];
    }

    /**
     * Customer (sell) rate for user CAP. Tries dialed digits and plan-prefix variants.
     *
     * @return array<string,mixed>|null
     */
    private function resolveSellRate(int $customerId, string $dst): ?array
    {
        $sell = $this->rates->customer($customerId, $dst);
        if ($sell !== null) {
            return $sell;
        }
        $stripped = $this->rates->destinationAfterPlanPrefix($customerId, $dst);
        $stripped = preg_replace('/\D+/', '', (string) $stripped) ?? '';
        if ($stripped !== '' && $stripped !== $dst) {
            $sell = $this->rates->customer($customerId, $stripped);
            if ($sell !== null) {
                return $sell;
            }
        }
        return null;
    }

    /**
     * Provider (buy) rate for trunk CAP. Tries dialed digits, then plan-prefix-stripped
     * route digits (carrier tariffs usually match the post-PP form).
     *
     * @return array<string,mixed>|null
     */
    private function resolveBuyRate(int $trunkId, string $dst, ?int $customerId): ?array
    {
        $buy = $this->rates->carrier($trunkId, $dst);
        if ($buy !== null) {
            return $buy;
        }
        if ($customerId !== null && $customerId > 0) {
            $stripped = $this->rates->destinationAfterPlanPrefix($customerId, $dst);
            $stripped = preg_replace('/\D+/', '', (string) $stripped) ?? '';
            if ($stripped !== '' && $stripped !== $dst) {
                $buy = $this->rates->carrier($trunkId, $stripped);
                if ($buy !== null) {
                    return $buy;
                }
            }
        }
        return null;
    }

    /** @param array<string,mixed> $row */
    private function pickRate(array $row, string $type): ?string
    {
        if ($type === self::TYPE_INTER) {
            $inter = trim((string) ($row['rate_inter'] ?? ''));
            if ($inter !== '' && is_numeric($inter)) {
                return number_format((float) $inter, 8, '.', '');
            }
        }
        $intra = trim((string) ($row['rate'] ?? ''));
        if ($intra === '' || !is_numeric($intra)) {
            return null;
        }
        return number_format((float) $intra, 8, '.', '');
    }

    private function typeLabel(string $type): string
    {
        return $type === self::TYPE_INTER ? 'Inter-R2' : 'Intra-R1';
    }

    public static function normalizeType(mixed $raw): string
    {
        $t = strtolower(trim((string) $raw));
        return $t === self::TYPE_INTER ? self::TYPE_INTER : self::TYPE_INTRA;
    }

    /**
     * One sip_accounts hit: CAP fields + customer_id (avoids a second SELECT on the dial path).
     *
     * @return array{cap:?string,type:string,customer_id:?int}
     */
    private function userCapRow(?string $sipUsername): array
    {
        $u = trim((string) $sipUsername);
        if ($u === '') {
            return ['cap' => null, 'type' => self::TYPE_INTRA, 'customer_id' => null];
        }
        $snap = \Ownswitch\Services\Dial\DialSnapshotCache::sipByUsername($u);
        if (is_array($snap) && (string) ($snap['status'] ?? '') === 'active') {
            $cid = $snap['customer_id'] ?? null;
            return [
                'cap' => $this->capOrNull($snap['rate_cap'] ?? null),
                'type' => self::normalizeType($snap['rate_cap_type'] ?? self::TYPE_INTRA),
                'customer_id' => ($cid !== null && $cid !== '' && (int) $cid > 0) ? (int) $cid : null,
            ];
        }
        try {
            $st = $this->pdo->prepare(
                "SELECT rate_cap, rate_cap_type, customer_id FROM sip_accounts WHERE username = ? AND status = 'active' LIMIT 1"
            );
            $st->execute([$u]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
        } catch (\Throwable) {
            $st = $this->pdo->prepare(
                "SELECT rate_cap, customer_id FROM sip_accounts WHERE username = ? AND status = 'active' LIMIT 1"
            );
            $st->execute([$u]);
            $row = $st->fetch(PDO::FETCH_ASSOC) ?: null;
            if (is_array($row)) {
                $row['rate_cap_type'] = self::TYPE_INTRA;
            }
        }
        if (!is_array($row)) {
            return ['cap' => null, 'type' => self::TYPE_INTRA, 'customer_id' => null];
        }
        $cid = $row['customer_id'] ?? null;
        return [
            'cap' => $this->capOrNull($row['rate_cap'] ?? null),
            'type' => self::normalizeType($row['rate_cap_type'] ?? self::TYPE_INTRA),
            'customer_id' => ($cid !== null && $cid !== '' && (int) $cid > 0) ? (int) $cid : null,
        ];
    }

    /** @return array{cap:?string,type:string} */
    private function trunkCapRow(int $trunkId): array
    {
        $snap = \Ownswitch\Services\Dial\DialSnapshotCache::trunk($trunkId);
        if (is_array($snap)) {
            return $this->capFromTrunkRow($snap);
        }
        try {
            $st = $this->pdo->prepare('SELECT rate_cap, rate_cap_type FROM carrier_trunks WHERE id = ? LIMIT 1');
            $st->execute([$trunkId]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
        } catch (\Throwable) {
            $st = $this->pdo->prepare('SELECT rate_cap FROM carrier_trunks WHERE id = ? LIMIT 1');
            $st->execute([$trunkId]);
            $row = ['rate_cap' => $st->fetchColumn(), 'rate_cap_type' => self::TYPE_INTRA];
        }
        return $this->capFromTrunkRow(is_array($row) ? $row : []);
    }

    /**
     * @param array<string,mixed> $row
     * @return array{cap:?string,type:string}
     */
    private function capFromTrunkRow(array $row): array
    {
        if ($row === []) {
            return ['cap' => null, 'type' => self::TYPE_INTRA];
        }
        return [
            'cap' => $this->capOrNull($row['rate_cap'] ?? null),
            'type' => self::normalizeType($row['rate_cap_type'] ?? self::TYPE_INTRA),
        ];
    }

    private function capOrNull(mixed $v): ?string
    {
        if ($v === false || $v === null || $v === '') {
            return null;
        }
        $s = trim((string) $v);
        if ($s === '' || !is_numeric($s) || (float) $s <= 0) {
            return null;
        }
        return number_format((float) $s, 8, '.', '');
    }
}
