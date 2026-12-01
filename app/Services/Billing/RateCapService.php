<?php

declare(strict_types=1);

namespace Ownswitch\Services\Billing;

use PDO;

/**
 * Two independent CAPs:
 * - SIP user CAP → compared to the customer's tariff (sell) Intra or Inter rate.
 * - Trunk CAP → compared to the provider (buy) Intra or Inter rate for that trunk.
 *
 * rate_cap_type: intra (default) or inter — chosen on the SIP user / trunk form.
 */
final class RateCapService
{
    public const TYPE_INTRA = 'intra';
    public const TYPE_INTER = 'inter';

    public function __construct(private PDO $pdo, private RateResolver $rates)
    {
    }

    /**
     * @return array{
     *   allow:bool,reason:string,
     *   sell_rate:?string,buy_rate:?string,
     *   user_cap:?string,trunk_cap:?string,
     *   user_cap_type:?string,trunk_cap_type:?string
     * }
     */
    public function authorize(?string $sipUsername, string $destination, int $trunkId): array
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
            $customerId = $this->customerIdForSip($sipUsername);
            if ($customerId === null) {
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
            $sell = $this->rates->customer($customerId, $dst);
            $sellRate = $sell !== null ? $this->pickRate($sell, $userType) : null;
            if ($sellRate === null) {
                return [
                    'allow' => false,
                    'reason' => 'User CAP set but no customer tariff for destination',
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
                    'reason' => 'User CAP exceeded (' . $label . ' tariff ' . $sellRate . ' > cap ' . $userCap . ')',
                    'sell_rate' => $sellRate,
                    'buy_rate' => null,
                    'user_cap' => $userCap,
                    'trunk_cap' => null,
                    'user_cap_type' => $userType,
                    'trunk_cap_type' => null,
                ];
            }
        }

        $trunkCapRow = $this->trunkCapRow($trunkId);
        $trunkCap = $trunkCapRow['cap'] ?? null;
        $trunkType = $trunkCapRow['type'] ?? self::TYPE_INTRA;
        $buy = $this->rates->carrier($trunkId, $dst);
        $buyRate = $buy !== null ? $this->pickRate($buy, $trunkType) : null;

        if ($trunkCap !== null && $buyRate !== null && bccomp($buyRate, $trunkCap, 8) === 1) {
            $label = $this->typeLabel($trunkType);
            return [
                'allow' => false,
                'reason' => 'Trunk CAP exceeded (' . $label . ' buy ' . $buyRate . ' > cap ' . $trunkCap . ')',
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
                'reason' => 'Trunk CAP set but no provider rate for destination',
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

    private function customerIdForSip(?string $sipUsername): ?int
    {
        $u = trim((string) $sipUsername);
        if ($u === '') {
            return null;
        }
        $st = $this->pdo->prepare(
            "SELECT customer_id FROM sip_accounts WHERE username = ? AND status = 'active' LIMIT 1"
        );
        $st->execute([$u]);
        $id = $st->fetchColumn();
        return ($id !== false && $id !== null) ? (int) $id : null;
    }

    /** @return array{cap:?string,type:string} */
    private function userCapRow(?string $sipUsername): array
    {
        $u = trim((string) $sipUsername);
        if ($u === '') {
            return ['cap' => null, 'type' => self::TYPE_INTRA];
        }
        try {
            $st = $this->pdo->prepare(
                "SELECT rate_cap, rate_cap_type FROM sip_accounts WHERE username = ? AND status = 'active' LIMIT 1"
            );
            $st->execute([$u]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
        } catch (\Throwable) {
            $st = $this->pdo->prepare(
                "SELECT rate_cap FROM sip_accounts WHERE username = ? AND status = 'active' LIMIT 1"
            );
            $st->execute([$u]);
            $row = ['rate_cap' => $st->fetchColumn(), 'rate_cap_type' => self::TYPE_INTRA];
        }
        if (!is_array($row)) {
            return ['cap' => null, 'type' => self::TYPE_INTRA];
        }
        return [
            'cap' => $this->capOrNull($row['rate_cap'] ?? null),
            'type' => self::normalizeType($row['rate_cap_type'] ?? self::TYPE_INTRA),
        ];
    }

    /** @return array{cap:?string,type:string} */
    private function trunkCapRow(int $trunkId): array
    {
        try {
            $st = $this->pdo->prepare('SELECT rate_cap, rate_cap_type FROM carrier_trunks WHERE id = ? LIMIT 1');
            $st->execute([$trunkId]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
        } catch (\Throwable) {
            $st = $this->pdo->prepare('SELECT rate_cap FROM carrier_trunks WHERE id = ? LIMIT 1');
            $st->execute([$trunkId]);
            $row = ['rate_cap' => $st->fetchColumn(), 'rate_cap_type' => self::TYPE_INTRA];
        }
        if (!is_array($row)) {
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
