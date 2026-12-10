<?php

declare(strict_types=1);

namespace Ownswitch\Services\Payments;

/** Minimal JSON HTTP helper (no Composer deps). Never logs Authorization / secret headers. */
final class HttpJsonClient
{
    /**
     * @param array<string,string> $headers
     * @return array{status:int,body:string,json:?array}
     */
    public function request(string $method, string $url, array $headers = [], ?string $body = null, int $timeout = 30): array
    {
        $hdr = [];
        foreach ($headers as $k => $v) {
            $hdr[] = $k . ': ' . $v;
        }
        $ctx = stream_context_create([
            'http' => [
                'method' => strtoupper($method),
                'header' => implode("\r\n", $hdr),
                'content' => $body ?? '',
                'timeout' => $timeout,
                'ignore_errors' => true,
            ],
        ]);
        $raw = @file_get_contents($url, false, $ctx);
        $status = 0;
        if (isset($http_response_header) && is_array($http_response_header)) {
            foreach ($http_response_header as $line) {
                if (preg_match('#^HTTP/\S+\s+(\d+)#', (string) $line, $m)) {
                    $status = (int) $m[1];
                    break;
                }
            }
        }
        if ($raw === false) {
            throw new \RuntimeException('Payment gateway unreachable.');
        }
        $json = json_decode($raw, true);
        return [
            'status' => $status,
            'body' => $raw,
            'json' => is_array($json) ? $json : null,
        ];
    }
}
