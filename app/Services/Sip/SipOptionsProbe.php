<?php

declare(strict_types=1);

namespace Ownswitch\Services\Sip;

/**
 * VoIP signalling latency via SIP OPTIONS RTT (Magnus-style Live ms).
 * No ICMP — ping latency is not SIP latency.
 */
final class SipOptionsProbe
{
    /** @var array<string, array{ms:?int, at:float}> */
    private static array $cache = [];

    /** Success replies stay fresh briefly; failures must cool down longer so dead peers cannot stack FPM workers. */
    private const CACHE_OK_SEC = 8.0;
    private const CACHE_FAIL_SEC = 25.0;

    /**
     * @return int|null Round-trip milliseconds from a SIP reply, or null if no SIP response
     */
    public static function rttMs(string $host, int $port = 5060, float $timeoutSec = 0.7, ?string $user = null): ?int
    {
        $host = trim($host);
        $port = $port > 0 && $port <= 65535 ? $port : 5060;
        if ($host === '') {
            return null;
        }
        if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
            $host = substr($host, 1, -1);
        }
        // Cap hard — nginx 504s were caused by multi-IP OPTIONS stacks exceeding FPM capacity.
        $timeoutSec = max(0.2, min(0.8, $timeoutSec));
        $user = $user !== null ? trim($user) : '';
        $key = strtolower($host) . ':' . $port . ':' . strtolower($user);
        $now = microtime(true);
        if (isset(self::$cache[$key])) {
            $ttl = self::$cache[$key]['ms'] !== null ? self::CACHE_OK_SEC : self::CACHE_FAIL_SEC;
            if (($now - self::$cache[$key]['at']) < $ttl) {
                return self::$cache[$key]['ms'];
            }
        }

        $targets = self::resolveSipTargets($host, $port);
        if ($targets === []) {
            self::$cache[$key] = ['ms' => null, 'at' => $now];
            return null;
        }

        // At most two candidates; one R-URI attempt each (no username+anonymous double wait).
        $ms = null;
        foreach (array_slice($targets, 0, 2) as $t) {
            $ms = self::sipOptionsRtt(
                $t['ip'],
                $t['host'],
                $t['port'],
                $timeoutSec,
                $user !== '' ? $user : null
            );
            if ($ms !== null && $ms > 0) {
                break;
            }
        }
        self::$cache[$key] = ['ms' => $ms, 'at' => $now];
        return $ms;
    }

    /**
     * Resolve SIP host → IP(+port) candidates. A/AAAA first, then RFC 3263 SRV
     * (_sip._udp / _sip._tcp) — required for Infobip FQDNs that have SRV but no A record.
     *
     * @return list<array{ip:string,host:string,port:int}>
     */
    public static function resolveSipTargets(string $host, int $port = 5060): array
    {
        $host = trim($host);
        $port = $port > 0 && $port <= 65535 ? $port : 5060;
        if ($host === '') {
            return [];
        }
        if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
            $host = substr($host, 1, -1);
        }
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return [['ip' => $host, 'host' => $host, 'port' => $port]];
        }

        $out = [];
        $seen = [];
        $add = static function (string $ip, string $name, int $p) use (&$out, &$seen): void {
            $ip = trim($ip);
            if ($ip === '' || !filter_var($ip, FILTER_VALIDATE_IP)) {
                return;
            }
            $key = strtolower($ip) . ':' . $p;
            if (isset($seen[$key])) {
                return;
            }
            $seen[$key] = true;
            $out[] = ['ip' => $ip, 'host' => $name, 'port' => $p];
        };

        foreach (self::lookupA($host) as $ip) {
            $add($ip, $host, $port);
        }

        // SRV when A/AAAA missing or as additional failover targets (Infobip, etc.)
        foreach (['_sip._udp.', '_sip._tcp.'] as $prefix) {
            $srv = self::lookupSrv($prefix . $host);
            foreach ($srv as $rec) {
                $targetHost = rtrim((string) ($rec['target'] ?? ''), '.');
                $srvPort = (int) ($rec['port'] ?? $port);
                if ($srvPort <= 0) {
                    $srvPort = $port;
                }
                if ($targetHost === '') {
                    continue;
                }
                foreach (self::lookupA($targetHost) as $ip) {
                    $add($ip, $targetHost, $srvPort);
                }
            }
            if ($out !== []) {
                break; // prefer UDP SRV when present
            }
        }

        return $out;
    }

    /** @return list<string> */
    private static function lookupA(string $host): array
    {
        $host = rtrim(trim($host), '.');
        if ($host === '') {
            return [];
        }
        $ips = [];
        if (function_exists('dns_get_record')) {
            foreach (['A', 'AAAA'] as $type) {
                $rows = @dns_get_record($host, $type === 'A' ? DNS_A : DNS_AAAA);
                if (!is_array($rows)) {
                    continue;
                }
                foreach ($rows as $row) {
                    $ip = (string) ($row['ip'] ?? $row['ipv6'] ?? '');
                    if ($ip !== '' && filter_var($ip, FILTER_VALIDATE_IP)) {
                        $ips[] = $ip;
                    }
                }
            }
        }
        if ($ips === []) {
            $resolved = @gethostbyname($host);
            if (is_string($resolved) && $resolved !== '' && $resolved !== $host && filter_var($resolved, FILTER_VALIDATE_IP)) {
                $ips[] = $resolved;
            }
        }
        return array_values(array_unique($ips));
    }

    /**
     * @return list<array{priority:int,weight:int,port:int,target:string}>
     */
    private static function lookupSrv(string $name): array
    {
        $name = rtrim(trim($name), '.');
        if ($name === '' || !function_exists('dns_get_record')) {
            return [];
        }
        $rows = @dns_get_record($name, DNS_SRV);
        if (!is_array($rows) || $rows === []) {
            return [];
        }
        $out = [];
        foreach ($rows as $row) {
            $target = rtrim((string) ($row['target'] ?? ''), '.');
            if ($target === '' || strtolower($target) === '.') {
                continue;
            }
            $out[] = [
                'priority' => (int) ($row['pri'] ?? $row['priority'] ?? 0),
                'weight' => (int) ($row['weight'] ?? 0),
                'port' => (int) ($row['port'] ?? 5060),
                'target' => $target,
            ];
        }
        usort($out, static function (array $a, array $b): int {
            if ($a['priority'] !== $b['priority']) {
                return $a['priority'] <=> $b['priority'];
            }
            return $b['weight'] <=> $a['weight'];
        });
        return $out;
    }

    private static function sipOptionsRtt(string $ip, string $host, int $port, float $timeoutSec, ?string $user): ?int
    {
        $timeoutSec = max(0.2, min(0.8, $timeoutSec));
        $target = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ? "[{$ip}]" : $ip;
        $sock = @stream_socket_client(
            'udp://' . $target . ':' . $port,
            $errno,
            $errstr,
            $timeoutSec
        );
        if ($sock === false) {
            return null;
        }
        stream_set_blocking($sock, false);

        $branch = 'z9hG4bK' . bin2hex(random_bytes(6));
        $callId = bin2hex(random_bytes(8)) . '@ownswitch';
        $tag = bin2hex(random_bytes(4));
        // Via/Contact must be OUR public IP (not the peer). Wrong Via breaks many Asterisk replies.
        $fromHost = self::localSipHost($ip);
        $ruriUser = ($user !== null && $user !== '' && preg_match('/^[A-Za-z0-9._\-+=]+$/', $user))
            ? $user
            : 'options';
        $msg = "OPTIONS sip:{$ruriUser}@{$host}:{$port} SIP/2.0\r\n"
            . "Via: SIP/2.0/UDP {$fromHost}:5060;branch={$branch};rport\r\n"
            . "Max-Forwards: 70\r\n"
            . "From: <sip:options@{$fromHost}>;tag={$tag}\r\n"
            . "To: <sip:{$ruriUser}@{$host}:{$port}>\r\n"
            . "Call-ID: {$callId}\r\n"
            . "CSeq: 1 OPTIONS\r\n"
            . "Contact: <sip:options@{$fromHost}:5060>\r\n"
            . "User-Agent: Ownswitch\r\n"
            . "Accept: application/sdp\r\n"
            . "Content-Length: 0\r\n"
            . "\r\n";

        $t0 = hrtime(true);
        @fwrite($sock, $msg);
        // Hard wall-clock wait — stream_set_timeout alone can hang on UDP (skb_wait_for_more_packets).
        $deadline = microtime(true) + $timeoutSec;
        $resp = '';
        while (microtime(true) < $deadline) {
            $read = [$sock];
            $write = null;
            $except = null;
            $sec = 0;
            $usec = (int) max(50000, min(200000, (int) round(($deadline - microtime(true)) * 1_000_000)));
            $n = @stream_select($read, $write, $except, $sec, $usec);
            if ($n === false) {
                break;
            }
            if ($n > 0) {
                $chunk = @fread($sock, 4096);
                if (is_string($chunk) && $chunk !== '') {
                    $resp = $chunk;
                    break;
                }
            }
        }
        $elapsedMs = (int) max(1, (int) round((hrtime(true) - $t0) / 1_000_000));
        fclose($sock);

        // Any SIP reply counts (200/404/405/480/501) — that RTT is VoIP signalling latency
        if ($resp !== '' && str_starts_with($resp, 'SIP/2.0')) {
            return min(9999, $elapsedMs);
        }
        return null;
    }

    /**
     * Parse host + port (+ optional user) from a SIP Contact / received URI.
     *
     * @return array{host:string,port:int,user:string}|null
     */
    public static function endpointFromUri(string $uri): ?array
    {
        $uri = trim($uri);
        if ($uri === '') {
            return null;
        }
        if (preg_match('#(?:sip:)?(?:([^@;>\s]+)@)?(\[[0-9a-fA-F:]+\]|[^:;>\s]+)(?::(\d+))?#', $uri, $m)) {
            $host = $m[2];
            $port = isset($m[3]) && $m[3] !== '' ? (int) $m[3] : 5060;
            $user = isset($m[1]) ? trim((string) $m[1]) : '';
            return ['host' => $host, 'port' => $port, 'user' => $user];
        }
        return null;
    }

    public static function format(?int $ms, bool $online = true): string
    {
        if (!$online) {
            return '—';
        }
        if ($ms === null) {
            return 'n/a';
        }
        return $ms . ' ms';
    }

    /** Prefer configured SIP public IP for Via/Contact; fall back to peer only as last resort. */
    private static function localSipHost(string $fallbackPeerIp): string
    {
        try {
            $pub = trim((string) \Ownswitch\App::config('app.integrations.opensips.public_ip', ''));
            if ($pub !== '' && filter_var($pub, FILTER_VALIDATE_IP)) {
                return $pub;
            }
            $dom = trim((string) \Ownswitch\App::config('app.integrations.opensips.sip_domain', ''));
            if ($dom !== '' && filter_var($dom, FILTER_VALIDATE_IP)) {
                return $dom;
            }
            if ($dom !== '') {
                $resolved = @gethostbyname($dom);
                if (is_string($resolved) && $resolved !== '' && filter_var($resolved, FILTER_VALIDATE_IP)) {
                    return $resolved;
                }
            }
        } catch (\Throwable) {
        }
        return $fallbackPeerIp;
    }
}
