<?php

declare(strict_types=1);

namespace Ownswitch\Support;

/**
 * Settings → Failover SIP codes.
 * Numeric codes (408, …) continue to the next trunk after a vendor SIP reply.
 * TCAP / CAP = trunk rate CAP → try next trunk when listed.
 * UCAP = user rate CAP → try next trunk only when listed.
 */
final class FailoverSipCodes
{
    public const DEFAULT = '408,480,486,503,TCAP';

    /** @return list<string> uppercase tokens */
    public static function parse(?string $raw): array
    {
        $raw = strtoupper(trim((string) $raw));
        if ($raw === '') {
            $raw = self::DEFAULT;
        }
        $out = [];
        foreach (preg_split('/[,\s;|]+/', $raw) ?: [] as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }
            // Accept legacy T-C / U-C spellings from older settings.
            if ($part === 'T-C') {
                $part = 'TCAP';
            } elseif ($part === 'U-C') {
                $part = 'UCAP';
            }
            if (preg_match('/^\d{3}$/', $part) || in_array($part, ['UCAP', 'TCAP', 'CAP'], true)) {
                if (!in_array($part, $out, true)) {
                    $out[] = $part;
                }
            }
        }
        return $out !== [] ? $out : self::parse(self::DEFAULT);
    }

    /** @return list<string> 3-digit SIP codes only (OpenSIPS t_check_status) */
    public static function numeric(?string $raw): array
    {
        $nums = [];
        foreach (self::parse($raw) as $t) {
            if (preg_match('/^\d{3}$/', $t)) {
                $nums[] = $t;
            }
        }
        return $nums !== [] ? $nums : ['408', '480', '486', '503'];
    }

    /** Trunk buy-rate CAP may skip this trunk and try the next. */
    public static function allowsTrunkCap(?string $raw): bool
    {
        $tokens = self::parse($raw);
        $hasCapWord = false;
        foreach ($tokens as $t) {
            if ($t === 'TCAP' || $t === 'CAP') {
                return true;
            }
            if ($t === 'UCAP') {
                $hasCapWord = true;
            }
        }
        // Legacy lists (only 408,480,…) keep the old always-failover trunk CAP behaviour.
        return !$hasCapWord;
    }

    /** User sell-rate CAP continues to another trunk only when UCAP is listed. */
    public static function allowsUserCapFailover(?string $raw): bool
    {
        return in_array('UCAP', self::parse($raw), true);
    }

    public static function normalize(?string $raw): ?string
    {
        $parts = self::parse($raw);
        return $parts === [] ? null : implode(',', $parts);
    }
}
