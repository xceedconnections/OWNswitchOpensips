<?php

declare(strict_types=1);

namespace Ownswitch\Services\Sip;

/**
 * Cross-window spy offer handoff (Calls Online → spy webphone).
 * File-backed so BroadcastChannel/postMessage races cannot drop the offer.
 */
final class SpyOfferStore
{
    private const TTL_SEC = 120;

    private function dir(): string
    {
        foreach (['/var/lib/ownswitch/storage/spy-offers', '/dev/shm/ownswitch-spy-offers', sys_get_temp_dir() . '/ownswitch-spy-offers'] as $d) {
            if (is_dir($d) || @mkdir($d, 0777, true)) {
                @chmod($d, 0777);
                if (is_dir($d) && is_writable($d)) {
                    return $d;
                }
            }
        }
        return sys_get_temp_dir();
    }

    private function path(int $staffUserId, string $ext): string
    {
        $ext = strtolower(preg_replace('/[^a-zA-Z0-9._-]/', '', $ext) ?? '');
        return $this->dir() . '/u' . max(0, $staffUserId) . '_' . ($ext !== '' ? $ext : 'any') . '.json';
    }

    /**
     * @param array{sdp:string,call_id:string,to_tag:string,monitor_ext?:string} $offer
     */
    public function put(int $staffUserId, string $ext, array $offer): void
    {
        $ext = trim($ext);
        $payload = [
            'type' => 'os-spy-offer',
            'sdp' => (string) ($offer['sdp'] ?? ''),
            'call_id' => (string) ($offer['call_id'] ?? ''),
            'to_tag' => (string) ($offer['to_tag'] ?? ''),
            'monitor_ext' => $ext,
            'ts' => time(),
        ];
        if ($payload['sdp'] === '' || $payload['call_id'] === '' || $payload['to_tag'] === '') {
            return;
        }
        $json = json_encode($payload, JSON_THROW_ON_ERROR);
        @file_put_contents($this->path($staffUserId, $ext), $json, LOCK_EX);
        // Also write an "any" slot so spy phone can pick up before account select syncs.
        @file_put_contents($this->path($staffUserId, ''), $json, LOCK_EX);
    }

    /** @return array<string,mixed>|null */
    public function take(int $staffUserId, string $ext, bool $consume = true): ?array
    {
        $paths = [];
        $ext = trim($ext);
        if ($ext !== '') {
            $paths[] = $this->path($staffUserId, $ext);
        }
        $paths[] = $this->path($staffUserId, '');
        foreach ($paths as $path) {
            if (!is_file($path)) {
                continue;
            }
            $raw = @file_get_contents($path);
            if (!is_string($raw) || $raw === '') {
                continue;
            }
            $data = json_decode($raw, true);
            if (!is_array($data) || empty($data['sdp'])) {
                continue;
            }
            $ts = (int) ($data['ts'] ?? 0);
            if ($ts > 0 && (time() - $ts) > self::TTL_SEC) {
                @unlink($path);
                continue;
            }
            if ($consume) {
                @unlink($path);
                // Clear the twin slot too.
                if ($ext !== '') {
                    @unlink($this->path($staffUserId, ''));
                } else {
                    $mext = trim((string) ($data['monitor_ext'] ?? ''));
                    if ($mext !== '') {
                        @unlink($this->path($staffUserId, $mext));
                    }
                }
            }
            return $data;
        }
        return null;
    }
}
