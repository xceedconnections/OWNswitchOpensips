<?php

declare(strict_types=1);

namespace Ownswitch\Services\Dashboard;

use PDO;

/**
 * Catalog of dashboard attention alerts + admin enable/disable flags.
 * Flags are stored as settings keys attention.enable.{kind} (default on).
 */
final class AttentionAlertService
{
    public const CATALOG = [
        'user_low_asr' => [
            'label' => 'Low ASR for User',
            'help' => 'User has ≥5 attempts in the last hour with answer rate under 30%.',
            'default' => true,
        ],
        'asr_cooldown_block' => [
            'label' => 'ASR Cool-down firewall block',
            'help' => 'A SIP user’s source IP is temporarily DENY’d because ASR cool-down tripped (low ASR). Shows username, IP, and time left until auto-unblock.',
            'default' => true,
        ],
        'user_low_acd' => [
            'label' => 'Low ACD for User',
            'help' => 'User has ≥5 answered calls in the last hour with average call duration under 10 seconds.',
            'default' => true,
        ],
        'user_low_balance' => [
            'label' => 'Low balance on live call',
            'help' => 'User is on a live call with available balance under 10.',
            'default' => true,
        ],
        'user_limit_drop' => [
            'label' => 'User CPS / concurrent limit (call drop)',
            'help' => 'User is at or over SIP CPS or concurrent-call limit (calls may be dropped with congestion).',
            'default' => true,
        ],
        'trunk_zero_asr' => [
            'label' => '0% ASR for Trunk',
            'help' => 'Trunk has ≥5 attempts in the last hour with zero answers.',
            'default' => true,
        ],
        'trunk_low_asr' => [
            'label' => 'Low ASR for Trunk',
            'help' => 'Trunk has ≥5 attempts in the last hour with answer rate under 30% (but not zero).',
            'default' => true,
        ],
        'trunk_low_acd' => [
            'label' => 'Low ACD for Trunk',
            'help' => 'Trunk has ≥5 answered calls in the last hour with average call duration under 10 seconds.',
            'default' => true,
        ],
        'trunk_limit_failover' => [
            'label' => 'Trunk CPS / concurrent limit (failover)',
            'help' => 'Trunk is at or over CPS or channel limit — routing may failover to the next trunk.',
            'default' => true,
        ],
        'trunk_priority' => [
            'label' => 'Trunk group priority vs ASR',
            'help' => 'A later trunk in a group clearly outperforms an earlier priority trunk on ASR.',
            'default' => true,
        ],
        'sip_shared_ip' => [
            'label' => 'Same IP on multiple SIP users',
            'help' => 'Two or more IP-based SIP users share the same Allowed IP (common for multi-customer dialers; plan prefix separates traffic).',
            'default' => true,
        ],
    ];

    public function __construct(private PDO $pdo)
    {
    }

    /** @return array<string,array{label:string,help:string,default:bool,enabled:bool}> */
    public function catalogWithState(): array
    {
        $out = [];
        foreach (self::CATALOG as $kind => $meta) {
            $out[$kind] = [
                'label' => $meta['label'],
                'help' => $meta['help'],
                'default' => (bool) $meta['default'],
                'enabled' => $this->isEnabled($kind),
            ];
        }
        return $out;
    }

    public function isEnabled(string $kind): bool
    {
        if (!isset(self::CATALOG[$kind])) {
            return false;
        }
        $raw = $this->rawGet($this->settingKey($kind));
        if ($raw === null || $raw === '') {
            return (bool) self::CATALOG[$kind]['default'];
        }
        return in_array(strtolower(trim($raw)), ['1', 'true', 'yes', 'on'], true);
    }

    /** @param array<string,mixed> $posted kind => '1'|'' */
    public function saveEnabledMap(array $posted, ?int $userId): void
    {
        foreach (self::CATALOG as $kind => $_) {
            $on = !empty($posted[$kind]) && (string) $posted[$kind] !== '0';
            $this->rawSet($this->settingKey($kind), $on ? '1' : '0', $userId);
        }
    }

    public function settingKey(string $kind): string
    {
        return 'attention.enable.' . $kind;
    }

    private function rawGet(string $key): ?string
    {
        try {
            $st = $this->pdo->prepare('SELECT setting_value FROM system_settings WHERE setting_key = ? LIMIT 1');
            $st->execute([$key]);
            $v = $st->fetchColumn();
            return $v === false ? null : (string) $v;
        } catch (\Throwable) {
            return null;
        }
    }

    private function rawSet(string $key, string $value, ?int $userId): void
    {
        $this->pdo->prepare(
            'INSERT INTO system_settings (setting_key, setting_value, updated_by) VALUES (?,?,?)
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_by = VALUES(updated_by)'
        )->execute([$key, $value, $userId]);
    }
}
