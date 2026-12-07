<?php

declare(strict_types=1);

namespace Ownswitch\Services\Desktop;

use PDO;

final class DesktopTokenService
{
    public const TTL_DAYS = 30;

    public function __construct(private PDO $pdo)
    {
        $this->ensureTable();
    }

    public function issue(int $userId, string $domain, string $label = 'softphone'): string
    {
        $plain = bin2hex(random_bytes(32));
        $hash = hash('sha256', $plain);
        $expires = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))
            ->modify('+' . self::TTL_DAYS . ' days')
            ->format('Y-m-d H:i:s.v');
        $st = $this->pdo->prepare(
            'INSERT INTO desktop_api_tokens (user_id, token_hash, domain, label, expires_at)
             VALUES (?, ?, ?, ?, ?)'
        );
        $st->execute([$userId, $hash, mb_substr(strtolower(trim($domain)), 0, 190), mb_substr($label, 0, 64), $expires]);
        return $plain;
    }

    /** @return array{user_id:int,domain:string}|null */
    public function resolve(string $plainToken): ?array
    {
        $plainToken = trim($plainToken);
        if ($plainToken === '' || strlen($plainToken) < 32) {
            return null;
        }
        $hash = hash('sha256', $plainToken);
        $st = $this->pdo->prepare(
            'SELECT id, user_id, domain, expires_at
             FROM desktop_api_tokens
             WHERE token_hash = ?
             LIMIT 1'
        );
        $st->execute([$hash]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        $exp = strtotime((string) $row['expires_at'] . ' UTC');
        if ($exp !== false && $exp < time()) {
            $this->pdo->prepare('DELETE FROM desktop_api_tokens WHERE id = ?')->execute([(int) $row['id']]);
            return null;
        }
        $this->pdo->prepare('UPDATE desktop_api_tokens SET last_used_at = UTC_TIMESTAMP(3) WHERE id = ?')
            ->execute([(int) $row['id']]);
        return [
            'user_id' => (int) $row['user_id'],
            'domain' => (string) $row['domain'],
        ];
    }

    public function revoke(string $plainToken): void
    {
        $plainToken = trim($plainToken);
        if ($plainToken === '') {
            return;
        }
        $this->pdo->prepare('DELETE FROM desktop_api_tokens WHERE token_hash = ?')
            ->execute([hash('sha256', $plainToken)]);
    }

    public function revokeAllForUser(int $userId): void
    {
        $this->pdo->prepare('DELETE FROM desktop_api_tokens WHERE user_id = ?')->execute([$userId]);
    }

    public function revokeAll(): void
    {
        try {
            $this->pdo->exec('DELETE FROM desktop_api_tokens');
        } catch (\Throwable) {
        }
    }

    private function ensureTable(): void
    {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;
        try {
            $this->pdo->exec(
                'CREATE TABLE IF NOT EXISTS desktop_api_tokens (
                    id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                    user_id       BIGINT UNSIGNED NOT NULL,
                    token_hash    CHAR(64) NOT NULL,
                    domain        VARCHAR(190) NOT NULL DEFAULT \'\',
                    label         VARCHAR(64) NULL,
                    expires_at    DATETIME(3) NOT NULL,
                    last_used_at  DATETIME(3) NULL,
                    created_at    DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
                    UNIQUE KEY uq_desktop_token_hash (token_hash),
                    KEY idx_desktop_token_user (user_id),
                    KEY idx_desktop_token_expires (expires_at)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
            );
        } catch (\Throwable) {
        }
    }
}
