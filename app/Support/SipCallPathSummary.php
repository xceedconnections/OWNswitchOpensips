<?php

declare(strict_types=1);

namespace Ownswitch\Support;

/**
 * Human-readable SIP call path lines for CDR SIP trace
 * (callerid → number → trunk @ ip:port → response), including failovers.
 */
final class SipCallPathSummary
{
    /**
     * @param array<string,mixed> $cdr
     * @param list<array<string,mixed>> $legs Enriched with trunk_host / trunk_port / vendor_dial when possible
     * @return list<array{role:string,attempt_no:int,text:string,tone:string}>
     */
    public static function lines(array $cdr, array $legs): array
    {
        $callerId = self::digitsOrToken((string) ($cdr['src'] ?? ''));
        $dialled = self::digitsOrToken((string) ($cdr['dst_normalized'] ?? ''));
        if ($dialled === '') {
            $dialled = self::digitsOrToken((string) ($cdr['dst_raw'] ?? ''));
        }

        $out = [];
        if ($legs !== []) {
            // Legs must already be chronological (failed trunk first, then answer).
            $trunkIds = [];
            foreach ($legs as $leg) {
                $tid = (int) ($leg['carrier_trunk_id'] ?? 0);
                if ($tid > 0) {
                    $trunkIds[$tid] = true;
                }
            }
            $multiTrunk = count($trunkIds) > 1;
            foreach (array_values($legs) as $i => $leg) {
                $n = $i + 1;
                if (!$multiTrunk) {
                    $role = $n <= 1 ? 'Primary' : ('Attempt #' . $n);
                } else {
                    $role = $n <= 1 ? 'Primary' : ('Failover #' . ($n - 1));
                }
                $trunk = trim((string) ($leg['trunk_name'] ?? ''));
                if ($trunk === '') {
                    $tid = (int) ($leg['carrier_trunk_id'] ?? 0);
                    $trunk = $tid > 0 ? ('Trunk #' . $tid) : 'trunk';
                }
                $number = self::digitsOrToken((string) ($leg['vendor_dial'] ?? ''));
                if ($number === '') {
                    $number = $dialled;
                }
                $host = trim((string) ($leg['trunk_host'] ?? ''));
                $port = (int) ($leg['trunk_port'] ?? 0);
                $code = (int) ($leg['sip_code'] ?? 0);
                $reason = trim((string) ($leg['sip_reason'] ?? ''));
                $disp = strtoupper(trim((string) ($leg['disposition'] ?? '')));
                $response = self::responseText($code, $reason, $disp);
                $out[] = [
                    'role' => $role,
                    'attempt_no' => $n,
                    'text' => self::sentence($callerId, $number, $trunk, $host, $port, $response),
                    'tone' => self::tone($disp, $code),
                ];
            }
            return $out;
        }

        // No attempt legs: still narrate the final CDR trunk / response.
        $trunk = trim((string) ($cdr['trunk_name'] ?? ''));
        if ($trunk === '') {
            $trunk = trim((string) ($cdr['carrier_name'] ?? ''));
        }
        if ($trunk === '') {
            $tid = (int) ($cdr['carrier_trunk_id'] ?? 0);
            $trunk = $tid > 0 ? ('Trunk #' . $tid) : 'trunk';
        }
        $number = self::digitsOrToken((string) ($cdr['vendor_dial'] ?? ''));
        if ($number === '') {
            $number = $dialled;
        }
        $host = trim((string) ($cdr['trunk_host'] ?? ''));
        $port = (int) ($cdr['trunk_port'] ?? 0);
        $code = (int) ($cdr['sip_response'] ?? 0);
        $reason = trim((string) ($cdr['failure_reason'] ?? ''));
        $disp = strtoupper(trim((string) ($cdr['disposition'] ?? '')));
        $out[] = [
            'role' => 'Primary',
            'attempt_no' => 1,
            'text' => self::sentence(
                $callerId,
                $number,
                $trunk,
                $host,
                $port,
                self::responseText($code, $reason, $disp)
            ),
            'tone' => self::tone($disp, $code),
        ];
        return $out;
    }

    public static function sentence(
        string $callerId,
        string $number,
        string $trunk,
        string $host,
        int $port,
        string $response
    ): string {
        $cid = $callerId !== '' ? $callerId : '—';
        $num = $number !== '' ? $number : '—';
        $name = $trunk !== '' ? $trunk : 'trunk';
        $endpoint = self::endpoint($host, $port);
        $resp = $response !== '' ? $response : '—';
        if ($endpoint !== '') {
            return 'callerid used ' . $cid . ', number ' . $num
                . ' sent to trunk: ' . $name . ' at ' . $endpoint
                . ' and response was: ' . $resp;
        }
        return 'callerid used ' . $cid . ', number ' . $num
            . ' sent to trunk: ' . $name
            . ' and response was: ' . $resp;
    }

    public static function endpoint(string $host, int $port): string
    {
        $host = trim($host);
        if ($host === '') {
            return '';
        }
        // Strip accidental scheme / path
        $host = preg_replace('#^sip:#i', '', $host) ?? $host;
        $host = explode('/', $host, 2)[0];
        if (str_contains($host, ':') && !str_contains($host, ']')) {
            // Already host:port (or IPv6 without brackets) — leave as stored if port embedded
            if (preg_match('/^(\d{1,3}(?:\.\d{1,3}){3}):(\d+)$/', $host, $m)) {
                return $m[1] . ':' . $m[2];
            }
        }
        if ($port > 0) {
            return $host . ':' . $port;
        }
        return $host . ':5060';
    }

    public static function responseText(int $code, string $reason, string $disposition = ''): string
    {
        $reason = trim($reason);
        $cap = CapBlockNote::code($reason);
        if ($cap !== null) {
            $label = CapBlockNote::resultLabel($reason);
            return $cap . ($label !== '' && $label !== $cap ? (' ' . $label) : '')
                . ($reason !== '' ? (' — ' . $reason) : '');
        }
        if ($code > 0) {
            $name = self::sipPhrase($code);
            if ($reason !== '' && !preg_match('/^\d{3}\b/', $reason)) {
                // Prefer mapped phrase; append distinct reason if useful
                if (strcasecmp($reason, $name) !== 0 && stripos($name, $reason) === false) {
                    return $code . ' ' . $name . ' — ' . $reason;
                }
            }
            return $code . ' ' . $name;
        }
        if ($reason !== '') {
            return $reason;
        }
        $disp = strtoupper(trim($disposition));
        if ($disp === 'ANSWERED') {
            return '200 OK';
        }
        if ($disp !== '') {
            return $disp;
        }
        return '—';
    }

    private static function sipPhrase(int $code): string
    {
        $map = [
            100 => 'Trying',
            180 => 'Ringing',
            183 => 'Session Progress',
            200 => 'OK',
            400 => 'Bad Request',
            401 => 'Unauthorized',
            403 => 'Forbidden',
            404 => 'Not Found',
            408 => 'Request Timeout',
            480 => 'Temporarily Unavailable',
            486 => 'Busy Here',
            487 => 'Request Terminated',
            488 => 'Not Acceptable Here',
            500 => 'Server Internal Error',
            502 => 'Bad Gateway',
            503 => 'Service Unavailable',
            504 => 'Server Time-out',
            600 => 'Busy Everywhere',
            603 => 'Decline',
        ];
        return $map[$code] ?? 'SIP';
    }

    private static function tone(string $disposition, int $code): string
    {
        $d = strtoupper(trim($disposition));
        if ($d === 'ANSWERED' || $code === 200) {
            return 'ok';
        }
        if (in_array($d, ['BUSY', 'NO_ANSWER', 'CANCELLED'], true) || ($code >= 400 && $code < 500)) {
            return 'warn';
        }
        if ($d === 'FAILED' || $d === 'CAP' || $d === 'SUSPENDED' || $code >= 500) {
            return 'bad';
        }
        return '';
    }

    private static function digitsOrToken(string $raw): string
    {
        $t = trim($raw);
        if ($t === '' || $t === '-') {
            return '';
        }
        $digits = preg_replace('/[^\d+]/', '', $t) ?? '';
        return $digits !== '' ? $digits : $t;
    }
}
