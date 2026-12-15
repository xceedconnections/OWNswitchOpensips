<?php

declare(strict_types=1);

namespace Ownswitch\Support;

/**
 * Map ACC/CDR hangup initiator codes to SIP-trace labels (user vs trunk).
 */
final class HangupSide
{
    public static function normalize(?string $raw): ?string
    {
        $v = strtolower(trim((string) $raw));
        if ($v === '' || $v === 'null' || $v === '-') {
            return null;
        }
        return match ($v) {
            'user', 'caller', 'customer', 'sip', 'ua', 'a-leg', 'aleg',
            'user side', 'user-side', 'sip user', 'sip side' => 'user',
            'trunk', 'callee', 'carrier', 'vendor', 'gw', 'b-leg', 'bleg',
            'trunk side', 'trunk-side', 'vendor side', 'carrier side' => 'trunk',
            'timeout', 'system', 'ping', 'dialog', 'expired' => 'timeout',
            'unknown' => 'unknown',
            default => mb_substr($v, 0, 32),
        };
    }

    public static function label(?string $raw): string
    {
        return match (self::normalize($raw)) {
            'user' => 'User side',
            'trunk' => 'Trunk side',
            'timeout' => 'Timeout',
            'unknown' => 'Unknown',
            default => '—',
        };
    }

    public static function traceLine(?string $raw): ?string
    {
        $n = self::normalize($raw);
        if ($n === null) {
            return null;
        }
        return 'Hangup: ' . self::label($n);
    }
}
