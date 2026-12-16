<?php

declare(strict_types=1);

namespace Ownswitch\Support;

use Ownswitch\Services\Settings\SettingsService;
use PDO;

/**
 * Resolve effective media policy. Trunk/customer value of null / '' / 'default'
 * always follows Settings → Default media policy (live — no per-row copy).
 */
final class MediaPolicy
{
    public const CHOICES = ['direct', 'relay', 'record'];

    public static function isDefault(?string $stored): bool
    {
        $v = strtolower(trim((string) $stored));
        return $v === '' || $v === 'default' || $v === 'inherit';
    }

    public static function normalizeStored(?string $raw): ?string
    {
        $v = strtolower(trim((string) $raw));
        if ($v === '' || $v === 'default' || $v === 'inherit') {
            return null; // NULL = follow Settings default
        }
        return in_array($v, self::CHOICES, true) ? $v : null;
    }

    public static function resolve(?string $stored, ?PDO $pdo = null): string
    {
        if (!self::isDefault($stored)) {
            $v = strtolower(trim((string) $stored));
            if (in_array($v, self::CHOICES, true)) {
                return $v;
            }
        }
        // Always prefer Settings → Default media policy (SIP "Default" inherits this).
        if ($pdo === null) {
            try {
                $pdo = \Ownswitch\App::db();
            } catch (\Throwable) {
                $pdo = null;
            }
        }
        if ($pdo !== null) {
            $cacheKey = 'set:default_media_policy';
            $cached = \Ownswitch\Services\Dial\DialHotCache::get($cacheKey);
            if (is_string($cached) && in_array($cached, self::CHOICES, true)) {
                return $cached;
            }
            $fromSettings = (new SettingsService($pdo))->get('default_media_policy', 'direct');
            if (in_array((string) $fromSettings, self::CHOICES, true)) {
                \Ownswitch\Services\Dial\DialHotCache::set($cacheKey, (string) $fromSettings, 60);
                return (string) $fromSettings;
            }
        }
        $cfg = \Ownswitch\App::config('app.defaults.media_policy', 'direct');
        $cfg = is_string($cfg) ? $cfg : 'direct';
        return in_array($cfg, self::CHOICES, true) ? $cfg : 'direct';
    }

    /** Short label for the Settings default (e.g. Direct) — for SIP user "Default" UI. */
    public static function defaultLabel(?PDO $pdo = null): string
    {
        return match (self::resolve(null, $pdo)) {
            'direct' => 'Direct',
            'record' => 'Record',
            default => 'Relay',
        };
    }
}
