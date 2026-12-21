<?php

declare(strict_types=1);

namespace Ownswitch\Services\Cdr;

use PDO;

/** Snapshot customer, SIP, provider, and trunk names onto CDRs before those records are deleted. */
final class CdrIdentityService
{
    private static bool $ready = false;

    public function __construct(private PDO $pdo)
    {
    }

    public function ensureColumns(): void
    {
        if (self::$ready) {
            return;
        }
        $cols = [
            'customer_name' => 'ALTER TABLE cdrs ADD COLUMN customer_name VARCHAR(120) NULL AFTER customer_id',
            'sip_username' => 'ALTER TABLE cdrs ADD COLUMN sip_username VARCHAR(64) NULL AFTER sip_account_id',
            'carrier_name' => 'ALTER TABLE cdrs ADD COLUMN carrier_name VARCHAR(120) NULL AFTER carrier_id',
            'trunk_name' => 'ALTER TABLE cdrs ADD COLUMN trunk_name VARCHAR(120) NULL AFTER carrier_trunk_id',
        ];
        foreach ($cols as $name => $ddl) {
            try {
                $this->pdo->query('SELECT `' . $name . '` FROM cdrs LIMIT 0');
            } catch (\Throwable) {
                try {
                    $this->pdo->exec($ddl);
                } catch (\Throwable) {
                }
            }
        }
        self::$ready = true;
    }

    /** @param array<string,mixed> $row @return array<string,mixed> */
    public function attach(array $row): array
    {
        $this->ensureColumns();
        $customerId = (int) ($row['customer_id'] ?? 0);
        if ($customerId > 0 && trim((string) ($row['customer_name'] ?? '')) === '') {
            $row['customer_name'] = $this->lookup('SELECT name FROM customers WHERE id = ? LIMIT 1', $customerId);
        }
        $sipId = (int) ($row['sip_account_id'] ?? 0);
        if ($sipId > 0 && trim((string) ($row['sip_username'] ?? '')) === '') {
            $row['sip_username'] = $this->lookup('SELECT username FROM sip_accounts WHERE id = ? LIMIT 1', $sipId);
        }
        $carrierId = (int) ($row['carrier_id'] ?? 0);
        if ($carrierId > 0 && trim((string) ($row['carrier_name'] ?? '')) === '') {
            $row['carrier_name'] = $this->lookup('SELECT name FROM carriers WHERE id = ? LIMIT 1', $carrierId);
        }
        $trunkId = (int) ($row['carrier_trunk_id'] ?? 0);
        if ($trunkId > 0 && trim((string) ($row['trunk_name'] ?? '')) === '') {
            $row['trunk_name'] = $this->lookup('SELECT name FROM carrier_trunks WHERE id = ? LIMIT 1', $trunkId);
        }
        foreach (['customer_name', 'sip_username', 'carrier_name', 'trunk_name'] as $key) {
            if (isset($row[$key]) && trim((string) $row[$key]) === '') {
                $row[$key] = null;
            }
        }
        return $row;
    }

    public function rememberCustomer(int $customerId, string $name): void
    {
        if ($customerId <= 0 || trim($name) === '') {
            return;
        }
        $this->ensureColumns();
        $this->stamp(
            'customer_id = ? AND (customer_name IS NULL OR customer_name = \'\')',
            [$customerId],
            'customer_name = ?',
            [mb_substr(trim($name), 0, 120)]
        );
    }

    public function rememberSipAccount(int $sipAccountId, string $username, ?int $customerId = null, ?string $customerName = null): void
    {
        if ($sipAccountId <= 0 || trim($username) === '') {
            return;
        }
        $this->ensureColumns();
        $this->stamp(
            'sip_account_id = ? AND (sip_username IS NULL OR sip_username = \'\')',
            [$sipAccountId],
            'sip_username = ?',
            [mb_substr(trim($username), 0, 64)]
        );
        if ($customerId !== null && $customerId > 0 && $customerName !== null && trim($customerName) !== '') {
            $this->stamp(
                'sip_account_id = ? AND (customer_id IS NULL OR customer_name IS NULL OR customer_name = \'\')',
                [$sipAccountId],
                'customer_id = COALESCE(customer_id, ?), customer_name = COALESCE(NULLIF(customer_name, \'\'), ?)',
                [$customerId, mb_substr(trim($customerName), 0, 120)]
            );
        }
    }

    public function rememberTrunk(int $trunkId, string $trunkName, ?string $carrierName = null): void
    {
        if ($trunkId <= 0) {
            return;
        }
        $this->ensureColumns();
        if (trim($trunkName) !== '') {
            $this->stamp(
                'carrier_trunk_id = ? AND (trunk_name IS NULL OR trunk_name = \'\')',
                [$trunkId],
                'trunk_name = ?',
                [mb_substr(trim($trunkName), 0, 120)]
            );
        }
        if ($carrierName !== null && trim($carrierName) !== '') {
            $this->stamp(
                'carrier_trunk_id = ? AND (carrier_name IS NULL OR carrier_name = \'\')',
                [$trunkId],
                'carrier_name = ?',
                [mb_substr(trim($carrierName), 0, 120)]
            );
        }
    }

    public function rememberCarrier(int $carrierId, string $carrierName): void
    {
        if ($carrierId <= 0 || trim($carrierName) === '') {
            return;
        }
        $this->ensureColumns();
        $this->stamp(
            'carrier_id = ? AND (carrier_name IS NULL OR carrier_name = \'\')',
            [$carrierId],
            'carrier_name = ?',
            [mb_substr(trim($carrierName), 0, 120)]
        );
        $st = $this->pdo->prepare('SELECT id, name FROM carrier_trunks WHERE carrier_id = ?');
        $st->execute([$carrierId]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $trunk) {
            $this->rememberTrunk((int) $trunk['id'], (string) $trunk['name'], $carrierName);
        }
    }

    /**
     * @param list<int|string> $whereParams
     * @param list<int|string> $setParams
     */
    private function stamp(string $where, array $whereParams, string $set, array $setParams): void
    {
        $pick = $this->pdo->prepare(
            "SELECT id FROM cdrs WHERE {$where} AND id > ? ORDER BY id ASC LIMIT 2000"
        );
        $last = 0;
        while (true) {
            $pick->execute([...$whereParams, $last]);
            $ids = array_map('intval', $pick->fetchAll(PDO::FETCH_COLUMN) ?: []);
            if ($ids === []) {
                return;
            }
            $ph = implode(',', array_fill(0, count($ids), '?'));
            $this->pdo->prepare("UPDATE cdrs SET {$set} WHERE id IN ({$ph})")->execute([...$setParams, ...$ids]);
            $last = $ids[count($ids) - 1];
            if (count($ids) < 2000) {
                return;
            }
        }
    }

    private function lookup(string $sql, int $id): ?string
    {
        $st = $this->pdo->prepare($sql);
        $st->execute([$id]);
        $val = $st->fetchColumn();
        $text = is_string($val) ? trim($val) : '';
        return $text !== '' ? $text : null;
    }
}
