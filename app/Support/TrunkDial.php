<?php

declare(strict_types=1);

namespace Ownswitch\Support;

/**
 * Mirror OpenSIPS trunk dial rewrite: remove_prefix → add_prefix → dst_format.
 * Used for SIP-trace “number sent to vendor”.
 */
final class TrunkDial
{
    /**
     * @param array<string,mixed> $trunk Row with add_prefix / remove_prefix / dst_format
     */
    public static function toVendor(string $dialled, array $trunk): string
    {
        $dial = preg_replace('/\D+/', '', $dialled) ?? '';
        if ($dial === '') {
            $dial = trim($dialled);
        }
        if ($dial === '') {
            return '';
        }

        $rawRem = (string) ($trunk['remove_prefix'] ?? '');
        $remList = [];
        foreach (preg_split('/[\s,;|]+/', $rawRem) ?: [] as $p) {
            $p = preg_replace('/\D+/', '', (string) $p) ?? '';
            if ($p !== '') {
                $remList[] = $p;
            }
        }
        usort($remList, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        foreach ($remList as $rem) {
            if ($rem !== '' && str_starts_with($dial, $rem)) {
                $dial = substr($dial, strlen($rem));
                break;
            }
        }

        $add = preg_replace('/\D+/', '', (string) ($trunk['add_prefix'] ?? '')) ?? '';
        if ($add !== '') {
            $dial = $add . $dial;
        }

        return self::applyDstFormat($dial, (string) ($trunk['dst_format'] ?? DstFormat::AS_IS));
    }

    public static function applyDstFormat(string $dial, string $format): string
    {
        $format = DstFormat::normalize($format);
        $d = trim($dial);
        return match ($format) {
            DstFormat::E164_PLUS => str_starts_with($d, '+') ? $d : ('+' . ltrim($d, '+')),
            DstFormat::E164_DIGITS => ltrim($d, '+'),
            default => $d,
        };
    }
}
