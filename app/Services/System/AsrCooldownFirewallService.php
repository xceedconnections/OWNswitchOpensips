<?php

declare(strict_types=1);

namespace Ownswitch\Services\System;

/**
 * Temporary SIP:5060 DROP for ASR cool-down (via ownswitch-asr-fw helper).
 */
final class AsrCooldownFirewallService
{
    private const HELPER = '/usr/local/sbin/ownswitch-asr-fw';

    public function available(): bool
    {
        return is_file(self::HELPER) && is_executable(self::HELPER);
    }

    /** @return array{ok:bool,detail:string} */
    public function block(string $username, string $ip): array
    {
        $username = trim($username);
        $ip = trim($ip);
        if ($username === '') {
            return ['ok' => false, 'detail' => 'Invalid username or IP'];
        }
        // Accept one IP or comma-separated list (multi-IP SIP peers).
        $parts = preg_split('/[\s,;|]+/', $ip) ?: [];
        $valid = [];
        foreach ($parts as $p) {
            $p = trim((string) $p);
            if ($p !== '' && filter_var($p, FILTER_VALIDATE_IP)) {
                $valid[$p] = true;
            }
        }
        if ($valid === []) {
            return ['ok' => false, 'detail' => 'Invalid username or IP'];
        }
        return $this->run(['block', $username, implode(',', array_keys($valid))]);
    }

    /** @return array{ok:bool,detail:string} */
    public function unblock(string $username): array
    {
        $username = trim($username);
        if ($username === '') {
            return ['ok' => false, 'detail' => 'Invalid username'];
        }
        return $this->run(['unblock', $username]);
    }

    /** @return array{ok:bool,detail:string} */
    public function unblockIp(string $ip): array
    {
        $ip = trim($ip);
        if (!filter_var($ip, FILTER_VALIDATE_IP)) {
            return ['ok' => false, 'detail' => 'Invalid IP'];
        }
        return $this->run(['unblock-ip', $ip]);
    }

    /** Re-insert DROP rules from helper state (e.g. after ufw reload). */
    public function reapply(): array
    {
        return $this->run(['reapply']);
    }

    /**
     * @param list<string> $args
     * @return array{ok:bool,detail:string}
     */
    private function run(array $args): array
    {
        if (!$this->available()) {
            return ['ok' => false, 'detail' => 'ASR firewall helper missing'];
        }
        $cmd = 'sudo -n ' . escapeshellarg(self::HELPER);
        foreach ($args as $a) {
            $cmd .= ' ' . escapeshellarg($a);
        }
        $cmd .= ' 2>&1';
        $out = [];
        $code = 0;
        exec($cmd, $out, $code);
        $text = trim(implode("\n", $out));
        return ['ok' => $code === 0, 'detail' => $text !== '' ? $text : ($code === 0 ? 'ok' : 'asr fw failed')];
    }
}
