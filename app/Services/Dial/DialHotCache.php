<?php

declare(strict_types=1);

namespace Ownswitch\Services\Dial;

/**
 * Short-TTL hot cache for dial helpers (process-local + optional Redis).
 * Keeps INVITE CPS from re-hitting MySQL for the same SIP account / trunk / rate.
 */
final class DialHotCache
{
    /** @var array<string,array{v:mixed,exp:int}> */
    private static array $local = [];

    private static ?\Redis $redis = null;
    private static bool $redisTried = false;

    public static function get(string $key): mixed
    {
        $now = time();
        $localKey = self::localKey($key);
        if (isset(self::$local[$localKey]) && self::$local[$localKey]['exp'] >= $now) {
            return self::$local[$localKey]['v'];
        }
        unset(self::$local[$localKey]);

        $r = self::redis();
        if ($r === null) {
            return null;
        }
        try {
            $raw = $r->get(self::redisKey($key));
            if (!is_string($raw) || $raw === '') {
                return null;
            }
            $decoded = unserialize($raw, ['allowed_classes' => false]);
            if ($decoded === false && $raw !== serialize(false)) {
                return null;
            }
            self::$local[$localKey] = ['v' => $decoded, 'exp' => $now + 2];
            return $decoded;
        } catch (\Throwable) {
            return null;
        }
    }

    public static function set(string $key, mixed $value, int $ttlSeconds): void
    {
        $ttl = max(1, $ttlSeconds);
        self::$local[self::localKey($key)] = ['v' => $value, 'exp' => time() + $ttl];
        if (count(self::$local) > 5000) {
            self::evictLocal();
        }
        $r = self::redis();
        if ($r === null) {
            return;
        }
        try {
            $r->setex(self::redisKey($key), $ttl, serialize($value));
        } catch (\Throwable) {
            // ignore cache write failures
        }
    }

    public static function forget(string $key): void
    {
        unset(self::$local[self::localKey($key)], self::$local[$key]);
        $r = self::redis();
        if ($r === null) {
            return;
        }
        try {
            $r->del(self::redisKey($key));
            $r->del('osdial:' . $key);
        } catch (\Throwable) {
            // ignore
        }
    }

    /** Drop process-local entries (e.g. after PDO reconnect). Redis keys keep their TTL. */
    public static function clearLocal(): void
    {
        self::$local = [];
    }

    private static function evictLocal(): void
    {
        $now = time();
        foreach (self::$local as $k => $row) {
            if ($row['exp'] < $now) {
                unset(self::$local[$k]);
            }
        }
        if (count(self::$local) > 5000) {
            self::$local = array_slice(self::$local, -2500, null, true);
        }
    }

    private static function localKey(string $key): string
    {
        $gen = 0;
        try {
            $gen = DialSnapshotCache::generation();
        } catch (\Throwable) {
            $gen = 0;
        }
        return $gen . ':' . $key;
    }

    private static function redisKey(string $key): string
    {
        $gen = 0;
        try {
            $gen = DialSnapshotCache::generation();
        } catch (\Throwable) {
            $gen = 0;
        }
        return 'osdial:g' . $gen . ':' . $key;
    }

    private static function redis(): ?\Redis
    {
        if (self::$redisTried) {
            return self::$redis;
        }
        self::$redisTried = true;
        if (!class_exists(\Redis::class)) {
            return null;
        }
        try {
            $cfg = (array) \Ownswitch\App::config('app.integrations.redis', []);
            if ($cfg === []) {
                $cfg = (array) \Ownswitch\App::config('app.redis', []);
            }
            $host = (string) ($cfg['host'] ?? '127.0.0.1');
            $port = (int) ($cfg['port'] ?? 6379);
            $pass = (string) ($cfg['password'] ?? '');
            $r = new \Redis();
            if (!$r->connect($host, $port, 0.15)) {
                return null;
            }
            if ($pass !== '') {
                $r->auth($pass);
            }
            // Use db 2 for dial hot cache (DNC often uses 1).
            try {
                $r->select(2);
            } catch (\Throwable) {
                // keep default db
            }
            self::$redis = $r;
            return self::$redis;
        } catch (\Throwable) {
            self::$redis = null;
            return null;
        }
    }
}
