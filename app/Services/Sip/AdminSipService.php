<?php

declare(strict_types=1);

namespace Ownswitch\Services\Sip;

use Ownswitch\App;
use Ownswitch\Controllers\SipUserController;
use Ownswitch\Integrations\OpenSIPS\OpensipsProvisioner;
use Ownswitch\Support\Crypto;
use Ownswitch\Support\MediaPolicy;
use PDO;

/**
 * Staff-only SIP accounts used for Calls Online spy (no billing customer / portal user).
 */
final class AdminSipService
{
    public function __construct(private PDO $db)
    {
    }

    private static bool $schemaReady = false;

    public function ensureSchema(): void
    {
        if (self::$schemaReady) {
            return;
        }
        try {
            $st = $this->db->query(
                "SELECT COUNT(*) FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sip_accounts' AND COLUMN_NAME = 'is_admin_sip'"
            );
            if ((int) $st->fetchColumn() === 0) {
                $this->db->exec(
                    'ALTER TABLE sip_accounts ADD COLUMN is_admin_sip TINYINT(1) NOT NULL DEFAULT 0 AFTER customer_id, ADD KEY idx_sip_admin (is_admin_sip)'
                );
            }
        } catch (\Throwable $e) {
            error_log('[ownswitch] admin sip is_admin_sip: ' . $e->getMessage());
        }
        try {
            $st = $this->db->query(
                "SELECT IS_NULLABLE FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sip_accounts' AND COLUMN_NAME = 'customer_id' LIMIT 1"
            );
            $nullable = strtoupper((string) ($st->fetchColumn() ?: ''));
            if ($nullable === 'NO') {
                // Allow customer_id NULL for admin-only SIPs (no portal user).
                $this->db->exec('ALTER TABLE sip_accounts MODIFY customer_id BIGINT UNSIGNED NULL');
            }
        } catch (\Throwable $e) {
            error_log('[ownswitch] admin sip customer_id null: ' . $e->getMessage());
        }
        try {
            $st = $this->db->query(
                "SELECT COUNT(*) FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sip_accounts' AND COLUMN_NAME = 'admin_phone_type'"
            );
            if ((int) $st->fetchColumn() === 0) {
                $this->db->exec(
                    "ALTER TABLE sip_accounts ADD COLUMN admin_phone_type VARCHAR(16) NOT NULL DEFAULT 'webphone'
                     COMMENT 'webphone|udp' AFTER is_admin_sip"
                );
            }
        } catch (\Throwable $e) {
            error_log('[ownswitch] admin sip admin_phone_type: ' . $e->getMessage());
        }
        self::$schemaReady = true;
    }

    public static function normalizePhoneType(string $type): string
    {
        $type = strtolower(trim($type));
        return $type === 'udp' ? 'udp' : 'webphone';
    }

    /** @return list<array<string,mixed>> */
    public function list(): array
    {
        $this->ensureSchema();
        try {
            $st = $this->db->query(
                "SELECT id, username, domain, status, notes, max_channels, created_at, updated_at,
                        COALESCE(NULLIF(TRIM(admin_phone_type), ''), 'webphone') AS admin_phone_type,
                        CASE WHEN password_enc IS NOT NULL AND TRIM(password_enc) <> '' THEN 1 ELSE 0 END AS has_password
                 FROM sip_accounts
                 WHERE COALESCE(is_admin_sip, 0) = 1
                 ORDER BY username
                 LIMIT 200"
            );
            return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (\Throwable) {
            return [];
        }
    }

    /** @return array<string,mixed>|null */
    public function find(int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        $this->ensureSchema();
        $st = $this->db->prepare(
            'SELECT * FROM sip_accounts WHERE id = ? AND COALESCE(is_admin_sip, 0) = 1 LIMIT 1'
        );
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    /** @return array<string,mixed>|null */
    public function findByUsername(string $username): ?array
    {
        $username = trim($username);
        if ($username === '') {
            return null;
        }
        $this->ensureSchema();
        $st = $this->db->prepare(
            'SELECT * FROM sip_accounts WHERE username = ? AND COALESCE(is_admin_sip, 0) = 1 LIMIT 1'
        );
        $st->execute([$username]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    /**
     * @return array{ok:true,id:int,username:string,password:string,phone_type:string}|array{ok:false,error:string}
     */
    public function create(string $username, string $password = '', string $notes = '', string $phoneType = 'webphone'): array
    {
        $this->ensureSchema();
        $username = trim($username);
        if (!preg_match('/^[A-Za-z0-9._-]{3,64}$/', $username)) {
            return ['ok' => false, 'error' => 'SIP user must be 3–64 letters, digits, dot, underscore, or hyphen.'];
        }
        $phoneType = self::normalizePhoneType($phoneType);
        $st = $this->db->prepare('SELECT id FROM sip_accounts WHERE username = ? LIMIT 1');
        $st->execute([$username]);
        if ($st->fetchColumn()) {
            return ['ok' => false, 'error' => 'That SIP username is already used.'];
        }
        $password = trim($password);
        if ($password === '') {
            $password = SipUserController::generatePassword();
        }
        if (strlen($password) < 8) {
            return ['ok' => false, 'error' => 'Password must be at least 8 characters.'];
        }
        $domain = (string) App::config('app.integrations.opensips.sip_domain', 'sip.example.test');
        [$ha1, $ha1b] = OpensipsProvisioner::ha1($username, $domain, $password);
        try {
            $enc = Crypto::encrypt($password);
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => 'Could not store password: ' . $e->getMessage()];
        }
        try {
            $st = $this->db->prepare(
                "INSERT INTO sip_accounts
                    (reseller_id, customer_id, is_admin_sip, admin_phone_type, username, domain, ha1, ha1b, password_enc,
                     connection_mode, sip_host, sip_port, media_policy, max_channels, max_cps, status, notes, password_changed_at)
                 VALUES
                    (NULL, NULL, 1, ?, ?, ?, ?, ?, ?,
                     'dynamic', 'dynamic', 5060, 'relay', 1, 1, 'active', ?, UTC_TIMESTAMP())"
            );
            $st->execute([
                $phoneType,
                $username,
                $domain,
                $ha1,
                $ha1b,
                $enc,
                mb_substr(trim($notes), 0, 255),
            ]);
            $id = (int) $this->db->lastInsertId();
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => 'Could not create Admin SIP: ' . mb_substr($e->getMessage(), 0, 200)];
        }
        $row = $this->find($id);
        if ($row === null) {
            return ['ok' => false, 'error' => 'Created but could not reload the account.'];
        }
        $out = [
            'ok' => true,
            'id' => $id,
            'username' => $username,
            'password' => $password,
            'phone_type' => $phoneType,
        ];
        $provMsg = $this->provision($row, $password);
        if ($provMsg !== null) {
            $out['warning'] = $provMsg;
        }
        return $out;
    }

    /**
     * @return array{ok:true,phone_type:string}|array{ok:false,error:string}
     */
    public function setPhoneType(int $id, string $phoneType): array
    {
        $row = $this->find($id);
        if ($row === null) {
            return ['ok' => false, 'error' => 'Admin SIP not found.'];
        }
        $phoneType = self::normalizePhoneType($phoneType);
        $st = $this->db->prepare(
            'UPDATE sip_accounts SET admin_phone_type = ? WHERE id = ? AND COALESCE(is_admin_sip, 0) = 1'
        );
        $st->execute([$phoneType, $id]);
        return ['ok' => true, 'phone_type' => $phoneType];
    }

    /**
     * @return array{ok:true,password:string}|array{ok:false,error:string}
     */
    public function resetPassword(int $id, string $password = ''): array
    {
        $row = $this->find($id);
        if ($row === null) {
            return ['ok' => false, 'error' => 'Admin SIP not found.'];
        }
        $password = trim($password);
        if ($password === '') {
            $password = SipUserController::generatePassword();
        }
        if (strlen($password) < 8) {
            return ['ok' => false, 'error' => 'Password must be at least 8 characters.'];
        }
        $domain = (string) ($row['domain'] ?? App::config('app.integrations.opensips.sip_domain', 'sip.example.test'));
        [$ha1, $ha1b] = OpensipsProvisioner::ha1((string) $row['username'], $domain, $password);
        try {
            $enc = Crypto::encrypt($password);
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => 'Could not store password: ' . $e->getMessage()];
        }
        $st = $this->db->prepare(
            "UPDATE sip_accounts
             SET ha1 = ?, ha1b = ?, password_enc = ?, domain = ?, password_changed_at = UTC_TIMESTAMP(), status = 'active'
             WHERE id = ? AND COALESCE(is_admin_sip, 0) = 1"
        );
        $st->execute([$ha1, $ha1b, $enc, $domain, $id]);
        $row = $this->find($id);
        if ($row === null) {
            return ['ok' => false, 'error' => 'Update failed.'];
        }
        $provMsg = $this->provision($row, $password);
        if ($provMsg !== null) {
            return ['ok' => true, 'password' => $password, 'warning' => $provMsg];
        }
        return ['ok' => true, 'password' => $password];
    }

    /** @return array{ok:true}|array{ok:false,error:string} */
    public function delete(int $id): array
    {
        $row = $this->find($id);
        if ($row === null) {
            return ['ok' => false, 'error' => 'Admin SIP not found.'];
        }
        $prov = OpensipsProvisioner::fromConfig();
        if ($prov->enabled()) {
            try {
                $prov->removeSubscriber((string) $row['username'], (string) $row['domain']);
                $prov->removeSipPeerProfile((string) $row['username']);
                $prov->reloadAddresses();
            } catch (\Throwable $e) {
                error_log('[ownswitch] admin sip deprovision: ' . $e->getMessage());
            }
        }
        (new \Ownswitch\Services\Cdr\CdrIdentityService($this->db))->rememberSipAccount(
            $id,
            (string) ($row['username'] ?? ''),
            isset($row['customer_id']) ? (int) $row['customer_id'] : null,
            null
        );
        $st = $this->db->prepare('DELETE FROM sip_accounts WHERE id = ? AND COALESCE(is_admin_sip, 0) = 1');
        $st->execute([$id]);
        return ['ok' => true];
    }

    /** @param array<string,mixed> $row */
    private function provision(array $row, string $plainPassword): ?string
    {
        $prov = OpensipsProvisioner::fromConfig();
        if (!$prov->enabled()) {
            return 'Saved in portal, but OpenSIPS is not available'
                . ($prov->initError() !== '' ? (': ' . $prov->initError()) : '');
        }
        try {
            $row['_plain_password'] = $plainPassword;
            $row['_effective_media'] = MediaPolicy::resolve(
                isset($row['media_policy']) ? (string) $row['media_policy'] : null,
                $this->db
            );
            $prov->upsertSubscriber(
                (string) $row['username'],
                (string) $row['domain'],
                (string) $row['ha1'],
                (string) $row['ha1b'],
                $row
            );
            $prov->syncSipPeerProfile(
                (string) $row['username'],
                'relay',
                1,
                $row
            );
            $prov->reloadAddresses();
            return null;
        } catch (\Throwable $e) {
            error_log('[ownswitch] admin sip provision: ' . $e->getMessage());
            return 'Saved, but OpenSIPS provisioning failed: ' . mb_substr($e->getMessage(), 0, 200);
        }
    }
}
