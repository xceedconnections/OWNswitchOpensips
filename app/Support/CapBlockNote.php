<?php

declare(strict_types=1);

namespace Ownswitch\Support;

/**
 * Text stored on a CDR when a trunk/SIP-user rate CAP or wallet limit blocks a call.
 * CDR SIP-code / RESULT column uses N-B, R-R, UCAP, TCAP.
 */
final class CapBlockNote
{
    /**
     * @param list<array{id:int,name:string,buy:string,cap:string}> $skips
     */
    public static function encode(array $skips): string
    {
        $parts = [];
        foreach ($skips as $skip) {
            $name = str_replace(['^', '~'], ' ', (string) $skip['name']);
            $name = trim(preg_replace('/\s+/', ' ', $name) ?? $name);
            $parts[] = (int) $skip['id'] . '~' . $name . '~' . (string) $skip['buy'] . '~' . (string) $skip['cap'];
        }
        return implode('^', $parts);
    }

    /**
     * @return list<array{id:int,name:string,buy:string,cap:string}>
     */
    public static function decode(string $raw): array
    {
        $raw = trim($raw);
        if ($raw === '') {
            return [];
        }
        $out = [];
        foreach (explode('^', $raw) as $part) {
            $bits = explode('~', $part);
            if (count($bits) < 4) {
                continue;
            }
            $id = (int) $bits[0];
            if ($id <= 0) {
                continue;
            }
            $out[] = [
                'id' => $id,
                'name' => $bits[1] !== '' ? $bits[1] : ('trunk ' . $id),
                'buy' => $bits[2],
                'cap' => $bits[3],
            ];
        }
        return $out;
    }

    public static function trunkLine(string $name, string $buy, string $cap): string
    {
        $name = trim($name) !== '' ? trim($name) : 'trunk';
        if ($buy === '') {
            return 'Blocked by trunk CAP (' . $name . ', no provider rate, cap ' . $cap . ')';
        }
        return 'Blocked by trunk CAP (' . $name . ', buy ' . $buy . ' > cap ' . $cap . ')';
    }

    public static function userLine(string $sell, string $cap): string
    {
        return 'Blocked by user CAP (tariff ' . $sell . ' > cap ' . $cap . ')';
    }

    public static function noBalanceLine(): string
    {
        return 'No Balance';
    }

    public static function reserveRestrictedLine(): string
    {
        return 'Reserve Restricted';
    }

    /** @param list<array{id:int,name:string,buy:string,cap:string}> $skips */
    public static function summary(array $skips): string
    {
        $lines = [];
        foreach ($skips as $skip) {
            $lines[] = self::trunkLine((string) $skip['name'], (string) $skip['buy'], (string) $skip['cap']);
        }
        if ($lines === []) {
            return 'Blocked by trunk CAP';
        }
        if (count($lines) === 1) {
            return $lines[0];
        }
        $bits = [];
        foreach ($skips as $skip) {
            $name = trim((string) $skip['name']) !== '' ? trim((string) $skip['name']) : 'trunk';
            $buy = (string) $skip['buy'];
            $cap = (string) $skip['cap'];
            $bits[] = $buy === ''
                ? ($name . ' no provider rate, cap ' . $cap)
                : ($name . ' buy ' . $buy . ' > cap ' . $cap);
        }
        return mb_substr('Blocked by trunk CAP: ' . implode('; ', $bits), 0, 180);
    }

    public static function isReserveRestricted(string $reason): bool
    {
        $r = strtolower(trim($reason));
        if ($r === '') {
            return false;
        }
        return str_contains($r, 'reserve restricted')
            || str_contains($r, 'reserve-restricted')
            || $r === 'r-r'
            || $r === 'reserve_restricted'
            || str_starts_with($r, '402 reserve');
    }

    public static function isNoBalance(string $reason): bool
    {
        if (self::isReserveRestricted($reason)) {
            return false;
        }
        $r = strtolower(trim($reason));
        if ($r === '') {
            return false;
        }
        return str_contains($r, 'no balance')
            || str_contains($r, 'payment required')
            || $r === 'n-b'
            || $r === '402'
            || str_starts_with($r, '402 ');
    }

    public static function isTrunk(string $reason): bool
    {
        $r = trim($reason);
        $l = strtolower($r);
        return str_starts_with($r, 'Blocked by trunk CAP')
            || str_starts_with($r, 'Trunk Rate Cap')
            || str_contains($l, 'blocked by trunk cap')
            || preg_match('/\bT-C\b/i', $r) === 1
            || preg_match('/\bTCAP\b/i', $r) === 1;
    }

    public static function isUser(string $reason): bool
    {
        $r = trim($reason);
        $l = strtolower($r);
        return str_starts_with($r, 'Blocked by user CAP')
            || str_starts_with($r, 'User Rate Cap')
            || str_contains($l, 'blocked by user cap')
            || preg_match('/\bU-C\b/i', $r) === 1
            || preg_match('/\bUCAP\b/i', $r) === 1;
    }

    public static function isCap(string $reason): bool
    {
        return self::isTrunk($reason) || self::isUser($reason);
    }

    public static function isSuspended(string $reason): bool
    {
        $r = strtolower(trim($reason));
        if ($r === '') {
            return false;
        }
        return str_contains($r, 'account suspended')
            || $r === 'suspended'
            || $r === 'susp'
            || str_starts_with($r, '403 account suspended');
    }

    /** Closed accounts must not appear in portal CDR (OpenSIPS rejects without ACC). */
    public static function isAccountClosed(string $reason): bool
    {
        $r = strtolower(trim($reason));
        if ($r === '') {
            return false;
        }
        return str_contains($r, 'account closed')
            || $r === 'closed'
            || str_starts_with($r, '403 account closed');
    }

    /** CDR RESULT + SIP-code column: N-B / R-R / UCAP / TCAP / SUSP. */
    public static function code(string $reason): ?string
    {
        if (self::isSuspended($reason)) {
            return 'SUSP';
        }
        if (self::isReserveRestricted($reason)) {
            return 'R-R';
        }
        if (self::isNoBalance($reason)) {
            return 'N-B';
        }
        if (self::isUser($reason)) {
            return 'UCAP';
        }
        if (self::isTrunk($reason)) {
            return 'TCAP';
        }
        // Legacy generic ACC reason — treat as trunk CAP when failover path used that string.
        if (strcasecmp(trim($reason), 'Rate Cap Exceeded') === 0) {
            return 'TCAP';
        }
        return null;
    }

    /**
     * List RESULT column for wallet / CAP blocks.
     * N-B → "No Balance"; R-R → "Reserve Restricted"; UCAP / TCAP keep short codes.
     */
    public static function resultLabel(string $reason): string
    {
        $code = self::code($reason);
        if ($code === 'N-B') {
            return 'No Balance';
        }
        if ($code === 'R-R') {
            return 'Reserve Restricted';
        }
        if ($code === 'SUSP') {
            return 'Suspended';
        }
        return $code ?? '';
    }
}
