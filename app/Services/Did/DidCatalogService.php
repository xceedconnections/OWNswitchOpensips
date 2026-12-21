<?php

declare(strict_types=1);

namespace Ownswitch\Services\Did;

use Ownswitch\App;
use Ownswitch\Integrations\OpenSIPS\OpensipsProvisioner;
use Ownswitch\Repositories\SipAccountRepository;
use Ownswitch\Services\Billing\LedgerService;
use Ownswitch\Services\Billing\RatingService;
use Ownswitch\Services\Dial\DialSnapshotCache;
use Ownswitch\Services\System\SipPeerFirewallService;
use Ownswitch\Support\Crypto;
use Ownswitch\Support\MediaPolicy;
use Ownswitch\Support\SipHosts;
use PDO;

/**
 * DID country catalog, bulk inventory, customer purchase, and inbound connection.
 */
final class DidCatalogService
{
    public function __construct(private PDO $pdo)
    {
    }

    public static function countryKey(string $name): string
    {
        $name = trim(preg_replace('/\s+/', ' ', $name) ?? '');
        return mb_strtolower($name);
    }

    /** @return array{id:int,name:string,dial_code:?string} */
    public function rememberCountry(string $name, ?string $dialCode = null): array
    {
        $name = trim(preg_replace('/\s+/', ' ', $name) ?? '');
        if ($name === '' || mb_strlen($name) > 80) {
            throw new \DomainException('Enter a country name.');
        }
        $key = self::countryKey($name);
        $st = $this->pdo->prepare('SELECT id, name, dial_code FROM did_countries WHERE name_key = ? LIMIT 1');
        $st->execute([$key]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        $dial = self::normalizeDial($dialCode);
        if ($row) {
            if ($dial !== null && (string) ($row['dial_code'] ?? '') === '') {
                $this->pdo->prepare('UPDATE did_countries SET dial_code = ? WHERE id = ?')->execute([$dial, (int) $row['id']]);
                $row['dial_code'] = $dial;
            }
            return [
                'id' => (int) $row['id'],
                'name' => (string) $row['name'],
                'dial_code' => $row['dial_code'] !== null && $row['dial_code'] !== '' ? (string) $row['dial_code'] : null,
            ];
        }
        $this->pdo->prepare('INSERT INTO did_countries (name, name_key, dial_code) VALUES (?,?,?)')
            ->execute([$name, $key, $dial]);
        return ['id' => (int) $this->pdo->lastInsertId(), 'name' => $name, 'dial_code' => $dial];
    }

    /** @return list<array{id:int,name:string,dial_code:?string}> */
    public function searchCountries(string $q, int $limit = 12): array
    {
        $q = trim($q);
        $limit = max(1, min(30, $limit));
        if ($q === '') {
            $rows = $this->pdo->query(
                'SELECT id, name, dial_code FROM did_countries ORDER BY name LIMIT ' . $limit
            )->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } else {
            $st = $this->pdo->prepare(
                'SELECT id, name, dial_code FROM did_countries
                 WHERE name LIKE ? OR dial_code LIKE ?
                 ORDER BY CASE WHEN name LIKE ? THEN 0 ELSE 1 END, name
                 LIMIT ' . $limit
            );
            $like = '%' . $q . '%';
            $st->execute([$like, $like, $q . '%']);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        }
        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'id' => (int) $row['id'],
                'name' => (string) $row['name'],
                'dial_code' => $row['dial_code'] !== null && $row['dial_code'] !== '' ? (string) $row['dial_code'] : null,
            ];
        }
        return $out;
    }

    /**
     * @param array<string,mixed> $input
     * @return array{added:int,skipped:int,errors:list<string>}
     */
    public function bulkAdd(array $input): array
    {
        $country = $this->rememberCountry((string) ($input['country'] ?? ''), isset($input['dial_code']) ? (string) $input['dial_code'] : null);
        $providerId = (int) ($input['did_provider_id'] ?? 0);
        $providerId = $providerId > 0 ? $providerId : null;
        $prices = $this->prices($input);
        $currency = strtoupper(substr(trim((string) ($input['currency'] ?? 'USD')), 0, 3));
        if ($currency === '') {
            $currency = 'USD';
        }
        $attrs = $this->shopAttrs($input);
        $retention = $this->retentionDays($input['retention_days'] ?? 30);
        $numbers = $this->parseNumbers((string) ($input['numbers'] ?? ''));
        if ($numbers === []) {
            throw new \DomainException('Paste at least one DID number.');
        }
        $added = 0;
        $skipped = 0;
        $errors = [];
        $exists = $this->pdo->prepare('SELECT id FROM dids WHERE number_norm = ? LIMIT 1');
        $ins = $this->pdo->prepare(
            'INSERT INTO dids (did_provider_id, number_e164, number_norm, country, country_id, number_type, capability, kyc_required, retention_days, status,
                setup_fee, monthly_fee, per_minute, buy_setup, buy_monthly, buy_per_minute, currency, notes)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
        );
        foreach ($numbers as $num) {
            $exists->execute([$num['norm']]);
            if ($exists->fetchColumn() !== false) {
                $skipped++;
                continue;
            }
            try {
                $ins->execute([
                    $providerId,
                    $num['e164'],
                    $num['norm'],
                    $country['name'],
                    $country['id'],
                    $attrs['number_type'],
                    $attrs['capability'],
                    $attrs['kyc_required'],
                    $retention,
                    'available',
                    $prices['setup_fee'],
                    $prices['monthly_fee'],
                    $prices['per_minute'],
                    $prices['buy_setup'],
                    $prices['buy_monthly'],
                    $prices['buy_per_minute'],
                    $currency,
                    null,
                ]);
                $added++;
            } catch (\Throwable $e) {
                $errors[] = $num['e164'] . ': ' . $e->getMessage();
            }
        }
        return ['added' => $added, 'skipped' => $skipped, 'errors' => $errors];
    }

    /**
     * @param list<int> $ids
     * @param array<string,mixed> $input
     */
    public function bulkUpdate(array $ids, array $input): int
    {
        $ids = $this->cleanIds($ids);
        if ($ids === []) {
            throw new \DomainException('Select at least one DID.');
        }
        $sets = [];
        $args = [];
        if (trim((string) ($input['country'] ?? '')) !== '') {
            $country = $this->rememberCountry((string) $input['country'], isset($input['dial_code']) ? (string) $input['dial_code'] : null);
            $sets[] = 'country = ?';
            $sets[] = 'country_id = ?';
            $args[] = $country['name'];
            $args[] = $country['id'];
        }
        if (array_key_exists('did_provider_id', $input) && (string) $input['did_provider_id'] !== '') {
            $pid = (int) $input['did_provider_id'];
            $sets[] = 'did_provider_id = ?';
            $args[] = $pid > 0 ? $pid : null;
        }
        foreach (['setup_fee', 'monthly_fee', 'per_minute', 'buy_setup', 'buy_monthly', 'buy_per_minute'] as $field) {
            if (!array_key_exists($field, $input) || trim((string) $input[$field]) === '') {
                continue;
            }
            $val = trim((string) $input[$field]);
            RatingService::assertDecimal($val, $field);
            $sets[] = $field . ' = ?';
            $args[] = $val;
        }
        if (array_key_exists('number_type', $input) && trim((string) $input['number_type']) !== '') {
            $type = strtolower(trim((string) $input['number_type']));
            if (!in_array($type, ['local', 'tollfree'], true)) {
                throw new \DomainException('Type must be Local / DID or Toll-free.');
            }
            $sets[] = 'number_type = ?';
            $args[] = $type;
        }
        if (array_key_exists('capability', $input) && trim((string) $input['capability']) !== '') {
            $cap = strtolower(trim((string) $input['capability']));
            if (!in_array($cap, ['calls', 'texts', 'both'], true)) {
                throw new \DomainException('Choose calls only, texting only, or calls and texting.');
            }
            $sets[] = 'capability = ?';
            $args[] = $cap;
        }
        if (array_key_exists('kyc_required', $input) && (string) $input['kyc_required'] !== '') {
            $sets[] = 'kyc_required = ?';
            $args[] = ((string) $input['kyc_required'] === '1') ? 1 : 0;
        }
        if (array_key_exists('retention_days', $input) && trim((string) $input['retention_days']) !== '') {
            $sets[] = 'retention_days = ?';
            $args[] = $this->retentionDays($input['retention_days']);
        }
        $status = trim((string) ($input['status'] ?? ''));
        if ($status !== '') {
            if (!in_array($status, ['available', 'reserved', 'disabled'], true)) {
                throw new \DomainException('Bulk status can be available, reserved, or disabled.');
            }
            $sets[] = 'status = ?';
            $args[] = $status;
        }
        if ($sets === []) {
            throw new \DomainException('Enter at least one field to update.');
        }
        $place = implode(',', array_fill(0, count($ids), '?'));
        $sql = 'UPDATE dids SET ' . implode(', ', $sets) . " WHERE id IN ($place) AND status <> 'assigned'";
        $st = $this->pdo->prepare($sql);
        $st->execute(array_merge($args, $ids));
        return $st->rowCount();
    }

    /** @param list<int> $ids */
    public function bulkDelete(array $ids): int
    {
        $ids = $this->cleanIds($ids);
        if ($ids === []) {
            throw new \DomainException('Select at least one DID.');
        }
        $place = implode(',', array_fill(0, count($ids), '?'));
        $st = $this->pdo->prepare("SELECT id, status FROM dids WHERE id IN ($place)");
        $st->execute($ids);
        $ok = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            if ((string) $row['status'] === 'assigned') {
                continue;
            }
            $ok[] = (int) $row['id'];
        }
        if ($ok === []) {
            throw new \DomainException('Assigned DIDs cannot be deleted. Release them first.');
        }
        $place = implode(',', array_fill(0, count($ok), '?'));
        $this->pdo->prepare("DELETE FROM dids WHERE id IN ($place) AND status <> 'assigned'")->execute($ok);
        return count($ok);
    }

    /** @return list<array<string,mixed>> */
    public function adminList(string $q, string $country, string $status): array
    {
        $sql = 'SELECT d.*, p.name AS provider_name
                FROM dids d
                LEFT JOIN did_providers p ON p.id = d.did_provider_id
                WHERE 1=1';
        $args = [];
        if ($q !== '') {
            $sql .= ' AND (d.number_e164 LIKE ? OR d.number_norm LIKE ? OR d.country LIKE ?)';
            $like = '%' . $q . '%';
            array_push($args, $like, $like, $like);
        }
        if ($country !== '') {
            $sql .= ' AND d.country = ?';
            $args[] = $country;
        }
        if ($status !== '') {
            $sql .= ' AND d.status = ?';
            $args[] = $status;
        }
        $sql .= ' ORDER BY d.country, d.number_norm LIMIT 500';
        $st = $this->pdo->prepare($sql);
        $st->execute($args);
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /** @return list<array<string,mixed>> */
    public function shopCountries(): array
    {
        $sql = "SELECT c.id, c.name, c.dial_code,
                       COUNT(d.id) AS available_count,
                       MIN(d.monthly_fee) AS from_monthly,
                       MIN(d.setup_fee) AS from_setup,
                       MIN(d.per_minute) AS from_minute
                FROM did_countries c
                JOIN dids d ON d.country_id = c.id AND d.status = 'available'
                GROUP BY c.id, c.name, c.dial_code
                ORDER BY c.name";
        return $this->pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /** @return list<array<string,mixed>> */
    public function shopNumbers(int $countryId, string $q, bool $textOnly = false): array
    {
        $sql = "SELECT id, number_e164, country, number_type, capability, kyc_required, retention_days, setup_fee, monthly_fee, per_minute, currency
                FROM dids
                WHERE country_id = ? AND status = 'available'";
        $args = [$countryId];
        if ($q !== '') {
            $digits = preg_replace('/\D+/', '', $q) ?? '';
            if ($digits !== '') {
                $sql .= ' AND (number_e164 LIKE ? OR number_norm LIKE ? OR country LIKE ?)';
                $like = '%' . $digits . '%';
                $args[] = $like;
                $args[] = $like;
                $args[] = '%' . $q . '%';
            } else {
                $sql .= ' AND country LIKE ?';
                $args[] = '%' . $q . '%';
            }
        }
        if ($textOnly) {
            $sql .= " AND capability IN ('texts','both')";
        }
        $sql .= ' ORDER BY number_norm LIMIT 500';
        $st = $this->pdo->prepare($sql);
        $st->execute($args);
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    public function shopDid(int $id): ?array
    {
        $st = $this->pdo->prepare(
            "SELECT id, number_e164, country, country_id, number_type, capability, kyc_required, retention_days, setup_fee, monthly_fee, per_minute, currency, status
             FROM dids WHERE id = ? LIMIT 1"
        );
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    public function countryById(int $id): ?array
    {
        $st = $this->pdo->prepare('SELECT id, name, dial_code FROM did_countries WHERE id = ? LIMIT 1');
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    /**
     * Buy one available DID. Charges setup once plus rent for the retention window.
     *
     * @return array{assignment_id:int,number:string,charged:string}
     */
    public function purchase(int $didId, int $customerId, int $actorId): array
    {
        $this->pdo->beginTransaction();
        try {
            $custSt = $this->pdo->prepare('SELECT * FROM customers WHERE id = ? FOR UPDATE');
            $custSt->execute([$customerId]);
            $cust = $custSt->fetch(PDO::FETCH_ASSOC);
            if (!$cust || (string) $cust['status'] !== 'active') {
                throw new \DomainException('This account cannot buy a number.');
            }
            $didSt = $this->pdo->prepare('SELECT * FROM dids WHERE id = ? FOR UPDATE');
            $didSt->execute([$didId]);
            $did = $didSt->fetch(PDO::FETCH_ASSOC);
            if (!$did || (string) $did['status'] !== 'available') {
                throw new \DomainException('That number is no longer available.');
            }
            $setup = (string) $did['setup_fee'];
            $days = $this->retentionDays($did['retention_days'] ?? 30);
            $rent = $this->retentionRent((string) $did['monthly_fee'], $days);
            $charge = bcadd($setup, $rent, 6);
            $ledger = new LedgerService($this->pdo);
            $available = $ledger->availableCredit(
                $customerId,
                (string) $cust['billing_mode'],
                (string) $cust['credit_limit']
            );
            if (bccomp($charge, '0', 6) > 0 && bccomp($available, $charge, 6) < 0) {
                throw new \DomainException('Not enough balance to buy this number. Add funds and try again.');
            }
            $boughtAt = gmdate('Y-m-d H:i:s');
            $expiresAt = gmdate('Y-m-d H:i:s', strtotime($boughtAt . ' +' . $days . ' days'));
            $this->pdo->prepare(
                "INSERT INTO did_assignments (did_id, reseller_id, customer_id, sip_account_id, dest_type, destination, status, assigned_at, next_billing_at, expires_at)
                 VALUES (?,?,?,?,?,?, 'active', ?, ?, ?)"
            )->execute([
                $didId,
                $cust['reseller_id'] !== null ? (int) $cust['reseller_id'] : null,
                $customerId,
                null,
                'pending',
                null,
                $boughtAt,
                substr($expiresAt, 0, 10),
                $expiresAt,
            ]);
            $assignmentId = (int) $this->pdo->lastInsertId();
            $this->pdo->prepare("UPDATE dids SET status = 'assigned' WHERE id = ?")->execute([$didId]);
            $currency = (string) ($did['currency'] ?: $cust['currency']);
            $resellerId = $cust['reseller_id'] !== null ? (int) $cust['reseller_id'] : null;
            if (bccomp($setup, '0', 6) > 0) {
                $ledger->post([
                    'customer_id' => $customerId,
                    'reseller_id' => $resellerId,
                    'entry_type' => 'adjustment',
                    'amount' => RatingService::round(bcmul($setup, '-1', 6), 6),
                    'currency' => $currency,
                    'idempotency_key' => 'did-buy:' . $assignmentId,
                    'description' => 'DID setup ' . $did['number_e164'],
                    'created_by' => $actorId,
                ]);
            }
            if (bccomp($rent, '0', 6) > 0) {
                $ledger->post([
                    'customer_id' => $customerId,
                    'reseller_id' => $resellerId,
                    'entry_type' => 'adjustment',
                    'amount' => RatingService::round(bcmul($rent, '-1', 6), 6),
                    'currency' => $currency,
                    'idempotency_key' => 'did-rent:' . $assignmentId,
                    'description' => 'DID rent ' . $days . ' days ' . $did['number_e164'],
                    'created_by' => $actorId,
                ]);
            }
            $this->pdo->commit();
            $this->refreshAllowCalls($customerId);
            return [
                'assignment_id' => $assignmentId,
                'number' => (string) $did['number_e164'],
                'charged' => $charge,
            ];
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Charge monthly DID rent when next_billing_at is today or earlier.
     * A number with too little balance stays due and is retried on the next run.
     *
     * @return array{charged:int,skipped:int}
     */
    public function chargeDueMonthly(): array
    {
        $today = gmdate('Y-m-d');
        $rows = $this->pdo->query(
            "SELECT a.id, a.customer_id, a.next_billing_at, d.number_e164, d.monthly_fee, d.currency,
                    c.reseller_id, c.billing_mode, c.credit_limit, c.status AS customer_status, c.currency AS customer_currency
             FROM did_assignments a
             JOIN dids d ON d.id = a.did_id
             JOIN customers c ON c.id = a.customer_id
             WHERE a.status = 'active' AND a.expires_at IS NULL AND a.next_billing_at IS NOT NULL AND a.next_billing_at <= " . $this->pdo->quote($today) . "
             ORDER BY a.id
             LIMIT 500"
        )->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $charged = 0;
        $skipped = 0;
        $ledger = new LedgerService($this->pdo);
        foreach ($rows as $row) {
            $due = (string) $row['next_billing_at'];
            $fee = (string) $row['monthly_fee'];
            if ((string) $row['customer_status'] !== 'active') {
                $skipped++;
                continue;
            }
            $this->pdo->beginTransaction();
            try {
                $lock = $this->pdo->prepare('SELECT id, next_billing_at, status FROM did_assignments WHERE id = ? FOR UPDATE');
                $lock->execute([(int) $row['id']]);
                $current = $lock->fetch(PDO::FETCH_ASSOC);
                if (!$current || (string) $current['status'] !== 'active' || (string) $current['next_billing_at'] !== $due) {
                    $this->pdo->rollBack();
                    continue;
                }
                if (bccomp($fee, '0', 6) > 0) {
                    $available = $ledger->availableCredit(
                        (int) $row['customer_id'],
                        (string) $row['billing_mode'],
                        (string) $row['credit_limit']
                    );
                    if (bccomp($available, $fee, 6) < 0) {
                        $this->pdo->rollBack();
                        $skipped++;
                        continue;
                    }
                    $ledger->post([
                        'customer_id' => (int) $row['customer_id'],
                        'reseller_id' => $row['reseller_id'] !== null ? (int) $row['reseller_id'] : null,
                        'entry_type' => 'adjustment',
                        'amount' => RatingService::round(bcmul($fee, '-1', 6), 6),
                        'currency' => (string) ($row['currency'] ?: $row['customer_currency'] ?: 'USD'),
                        'idempotency_key' => 'did-month:' . (int) $row['id'] . ':' . $due,
                        'description' => 'DID monthly ' . $row['number_e164'],
                    ]);
                }
                $next = gmdate('Y-m-d', strtotime($due . ' +1 month'));
                $this->pdo->prepare('UPDATE did_assignments SET next_billing_at = ? WHERE id = ?')
                    ->execute([$next, (int) $row['id']]);
                $this->pdo->commit();
                $charged++;
            } catch (\Throwable $e) {
                if ($this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
                $skipped++;
            }
        }
        return ['charged' => $charged, 'skipped' => $skipped];
    }

    /**
     * @param array{mode:string,ip?:string,port?:string,username?:string,password?:string,sip_account_id?:int} $input
     * @return array{username:string,password:?string,domain:string,mode:string}
     */
    public function connect(int $assignmentId, ?int $customerScope, array $input): array
    {
        $st = $this->pdo->prepare(
            'SELECT a.*, d.number_e164, d.number_norm, c.reseller_id
             FROM did_assignments a
             JOIN dids d ON d.id = a.did_id
             JOIN customers c ON c.id = a.customer_id
             WHERE a.id = ? LIMIT 1'
        );
        $st->execute([$assignmentId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new \DomainException('DID connection not found.');
        }
        if ($customerScope !== null && (int) $row['customer_id'] !== $customerScope) {
            throw new \DomainException('DID connection not found.');
        }
        $mode = (string) ($input['mode'] ?? '');
        $customerId = (int) $row['customer_id'];
        $plain = null;
        if ($mode === 'existing' || $mode === 'existing_ip') {
            $sipId = (int) ($input['sip_account_id'] ?? 0);
            $sip = $this->sipForCustomer($sipId, $customerId);
            if ($sip === null) {
                throw new \DomainException('Choose a SIP user that belongs to this account.');
            }
        } elseif ($mode === 'ip' || $mode === 'register') {
            $created = $this->upsertConnectionAccount($row, $mode, $input);
            $sip = $created['sip'];
            $plain = $created['password'];
        } else {
            throw new \DomainException('Choose IP redirect or SIP registration.');
        }
        $isIp = $mode === 'ip' || strtolower((string) ($sip['connection_mode'] ?? '')) === 'ip';
        $this->pdo->prepare(
            "UPDATE did_assignments
             SET sip_account_id = ?, dest_type = ?, destination = ?, status = 'active'
             WHERE id = ?"
        )->execute([
            (int) $sip['id'],
            $isIp ? 'ip' : 'sip_user',
            $isIp ? (string) ($sip['sip_host'] ?? $sip['username']) : (string) $sip['username'],
            $assignmentId,
        ]);
        $this->pushAlias((string) $row['number_norm'], (string) $sip['username'], (string) $sip['domain']);
        DialSnapshotCache::rebuildQuiet('did-connection');
        return [
            'username' => (string) $sip['username'],
            'password' => $plain,
            'domain' => (string) $sip['domain'],
            'mode' => $mode,
        ];
    }

    /** @return list<array<string,mixed>> */
    public function connections(?int $customerId): array
    {
        $sql = "SELECT a.id, a.customer_id, a.dest_type, a.destination, a.status, a.sip_account_id,
                       a.assigned_at, a.expires_at, d.number_e164, d.country, d.retention_days, d.monthly_fee, d.setup_fee,
                       c.name AS customer_name,
                       s.username, s.connection_mode, s.sip_host, s.sip_port, s.domain
                FROM did_assignments a
                JOIN dids d ON d.id = a.did_id
                JOIN customers c ON c.id = a.customer_id
                LEFT JOIN sip_accounts s ON s.id = a.sip_account_id
                WHERE a.status = 'active'";
        $args = [];
        if ($customerId !== null) {
            $sql .= ' AND a.customer_id = ?';
            $args[] = $customerId;
        }
        $sql .= ' ORDER BY a.id DESC LIMIT 500';
        $st = $this->pdo->prepare($sql);
        $st->execute($args);
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /** @return list<array{id:int,username:string,mode:string,host:string,port:string}> */
    public function sipChoices(int $customerId): array
    {
        $st = $this->pdo->prepare(
            "SELECT id, username, connection_mode, sip_host, sip_port FROM sip_accounts
             WHERE customer_id = ? AND status = 'active' AND COALESCE(is_admin_sip, 0) = 0
             ORDER BY username LIMIT 500"
        );
        $st->execute([$customerId]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $mode = strtolower((string) ($row['connection_mode'] ?? 'dynamic')) === 'ip' ? 'ip' : 'register';
            $out[] = [
                'id' => (int) $row['id'],
                'username' => (string) $row['username'],
                'mode' => $mode,
                'host' => (string) ($row['sip_host'] ?? ''),
                'port' => (string) ($row['sip_port'] ?? '5060'),
            ];
        }
        return $out;
    }

    public function retentionDays(mixed $raw): int
    {
        $days = (int) $raw;
        if ($days < 1 || $days > 3650) {
            throw new \DomainException('DID retention must be between 1 and 3650 days.');
        }
        return $days;
    }

    /** Rent for a retention window. 30 days equals one monthly fee. */
    public function retentionRent(string $monthly, int $days): string
    {
        $days = $this->retentionDays($days);
        return RatingService::round(bcmul($monthly, bcdiv((string) $days, '30', 8), 8), 6);
    }

    public function purchaseTotal(array $did): string
    {
        $days = $this->retentionDays($did['retention_days'] ?? 30);
        return bcadd((string) ($did['setup_fee'] ?? '0'), $this->retentionRent((string) ($did['monthly_fee'] ?? '0'), $days), 6);
    }

    /** @return list<array<string,mixed>> */
    public function assignmentList(?int $customerId): array
    {
        return $this->connections($customerId);
    }

    /**
     * Renew from 7 days before expiry. Remaining time stays, and the retention days are added to expiry.
     *
     * @return array{number:string,charged:string,expires_at:string,customer_id:int}
     */
    public function renew(int $assignmentId, ?int $customerScope, int $actorId): array
    {
        $this->pdo->beginTransaction();
        try {
            $st = $this->pdo->prepare(
                'SELECT a.*, d.number_e164, d.retention_days, d.monthly_fee, d.currency, c.reseller_id, c.billing_mode, c.credit_limit, c.status AS customer_status, c.currency AS customer_currency
                 FROM did_assignments a
                 JOIN dids d ON d.id = a.did_id
                 JOIN customers c ON c.id = a.customer_id
                 WHERE a.id = ? FOR UPDATE'
            );
            $st->execute([$assignmentId]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if (!$row || (string) $row['status'] !== 'active') {
                throw new \DomainException('DID not found.');
            }
            if ($customerScope !== null && (int) $row['customer_id'] !== $customerScope) {
                throw new \DomainException('DID not found.');
            }
            if ((string) $row['customer_status'] !== 'active') {
                throw new \DomainException('This account cannot renew a number.');
            }
            $expires = trim((string) ($row['expires_at'] ?? ''));
            if ($expires === '') {
                throw new \DomainException('This DID has no expiry date yet.');
            }
            $expiresTs = strtotime($expires . ' UTC');
            $openTs = $expiresTs - (7 * 86400);
            if (time() < $openTs) {
                throw new \DomainException('Renewal opens 7 days before expiry.');
            }
            $days = $this->retentionDays($row['retention_days'] ?? 30);
            $rent = $this->retentionRent((string) $row['monthly_fee'], $days);
            $ledger = new LedgerService($this->pdo);
            if (bccomp($rent, '0', 6) > 0) {
                $available = $ledger->availableCredit(
                    (int) $row['customer_id'],
                    (string) $row['billing_mode'],
                    (string) $row['credit_limit']
                );
                if (bccomp($available, $rent, 6) < 0) {
                    throw new \DomainException('Not enough balance to renew this number. Add funds and try again.');
                }
                $ledger->post([
                    'customer_id' => (int) $row['customer_id'],
                    'reseller_id' => $row['reseller_id'] !== null ? (int) $row['reseller_id'] : null,
                    'entry_type' => 'adjustment',
                    'amount' => RatingService::round(bcmul($rent, '-1', 6), 6),
                    'currency' => (string) ($row['currency'] ?: $row['customer_currency'] ?: 'USD'),
                    'idempotency_key' => 'did-renew:' . $assignmentId . ':' . $expires,
                    'description' => 'DID renewal ' . $days . ' days ' . $row['number_e164'],
                    'created_by' => $actorId,
                ]);
            }
            $base = $expiresTs > time() ? $expiresTs : time();
            $newExpires = gmdate('Y-m-d H:i:s', $base + ($days * 86400));
            $this->pdo->prepare('UPDATE did_assignments SET expires_at = ?, next_billing_at = ? WHERE id = ?')
                ->execute([$newExpires, substr($newExpires, 0, 10), $assignmentId]);
            $this->pdo->commit();
            $this->refreshAllowCalls((int) $row['customer_id']);
            return [
                'number' => (string) $row['number_e164'],
                'charged' => $rent,
                'expires_at' => $newExpires,
                'customer_id' => (int) $row['customer_id'],
            ];
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Drop a DID from the customer. The number returns to inventory for resale.
     * Rent and setup already charged are not refunded.
     *
     * @return array{number:string,did_id:int,customer_id:int,reason:string,connection_removed:bool}
     */
    public function release(int $assignmentId, ?int $customerScope, string $reason): array
    {
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) < 3) {
            throw new \DomainException('Enter a reason for releasing this DID.');
        }
        if (mb_strlen($reason) > 500) {
            throw new \DomainException('Release reason must be 500 characters or fewer.');
        }
        $this->pdo->beginTransaction();
        try {
            $st = $this->pdo->prepare(
                'SELECT a.id, a.customer_id, a.did_id, a.sip_account_id, a.status, d.number_e164, d.number_norm
                 FROM did_assignments a
                 JOIN dids d ON d.id = a.did_id
                 WHERE a.id = ? FOR UPDATE'
            );
            $st->execute([$assignmentId]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if (!$row || (string) $row['status'] !== 'active') {
                throw new \DomainException('DID not found.');
            }
            if ($customerScope !== null && (int) $row['customer_id'] !== $customerScope) {
                throw new \DomainException('DID not found.');
            }
            $this->pdo->prepare('DELETE FROM did_assignments WHERE id = ?')->execute([$assignmentId]);
            $this->pdo->prepare("UPDATE dids SET status = 'available' WHERE id = ?")->execute([(int) $row['did_id']]);
            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
        $this->removeAlias((string) $row['number_norm']);
        $connectionRemoved = $this->dropUnusedConnectionAfterDidRelease(
            (int) $row['customer_id'],
            (int) ($row['sip_account_id'] ?? 0)
        );
        DialSnapshotCache::rebuildQuiet('did-release');
        return [
            'number' => (string) $row['number_e164'],
            'did_id' => (int) $row['did_id'],
            'customer_id' => (int) $row['customer_id'],
            'reason' => $reason,
            'connection_removed' => $connectionRemoved,
        ];
    }

    /**
     * Remove a DID-only connection when no remaining DID still uses it.
     * A SIP user stays even when a released DID used the same IP or username.
     */
    public function dropUnusedConnectionAfterDidRelease(int $customerId, int $sipAccountId): bool
    {
        if ($customerId <= 0 || $sipAccountId <= 0) {
            return false;
        }
        $st = $this->pdo->prepare('SELECT * FROM sip_accounts WHERE id = ? AND customer_id = ? LIMIT 1');
        $st->execute([$sipAccountId, $customerId]);
        $sip = $st->fetch(PDO::FETCH_ASSOC);
        if (!$sip || (int) ($sip['is_admin_sip'] ?? 0) === 1) {
            return false;
        }
        $mode = strtolower((string) ($sip['connection_mode'] ?? 'dynamic'));
        if ($mode === 'ip') {
            $hosts = SipHosts::parse((string) ($sip['sip_host'] ?? ''));
            if ($hosts === []) {
                return false;
            }
            if ($this->customerIpStillAssigned($customerId, $hosts)) {
                return false;
            }
            $removed = false;
            foreach ($this->customerIpAccounts($customerId) as $account) {
                $accountHosts = SipHosts::parse((string) ($account['sip_host'] ?? ''));
                if ($accountHosts === [] || array_intersect($hosts, $accountHosts) === []) {
                    continue;
                }
                if ($this->sipAccountHasDid((int) $account['id'])) {
                    continue;
                }
                // SIP users keep their IP. Only a DID connection row is removed.
                if (!$this->isDidConnectionAccount($account)) {
                    continue;
                }
                $this->terminateSipAccount($account);
                $removed = true;
            }
            return $removed;
        }
        if ($this->sipAccountHasDid($sipAccountId) || !$this->isDidConnectionAccount($sip)) {
            return false;
        }
        $this->terminateSipAccount($sip);
        return true;
    }

    /** @param array<string,mixed> $account */
    private function isDidConnectionAccount(array $account): bool
    {
        return str_starts_with((string) ($account['notes'] ?? ''), 'did-connection:');
    }

    /** @param list<string> $hosts */
    private function customerIpStillAssigned(int $customerId, array $hosts): bool
    {
        foreach ($this->customerIpAccounts($customerId) as $account) {
            if (!$this->sipAccountHasDid((int) $account['id'])) {
                continue;
            }
            $accountHosts = SipHosts::parse((string) ($account['sip_host'] ?? ''));
            if (array_intersect($hosts, $accountHosts) !== []) {
                return true;
            }
        }
        return false;
    }

    /** @return list<array<string,mixed>> */
    private function customerIpAccounts(int $customerId): array
    {
        $st = $this->pdo->prepare(
            "SELECT * FROM sip_accounts
             WHERE customer_id = ? AND LOWER(IFNULL(connection_mode, '')) = 'ip'
               AND COALESCE(is_admin_sip, 0) = 0"
        );
        $st->execute([$customerId]);
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    private function sipAccountHasDid(int $sipAccountId): bool
    {
        $st = $this->pdo->prepare(
            "SELECT id FROM did_assignments WHERE sip_account_id = ? AND status = 'active' LIMIT 1"
        );
        $st->execute([$sipAccountId]);
        return $st->fetchColumn() !== false;
    }

    /** @param array<string,mixed> $account */
    private function terminateSipAccount(array $account): void
    {
        $id = (int) $account['id'];
        $customerName = null;
        $customerId = (int) ($account['customer_id'] ?? 0);
        if ($customerId > 0) {
            $cst = $this->pdo->prepare('SELECT name FROM customers WHERE id = ? LIMIT 1');
            $cst->execute([$customerId]);
            $found = $cst->fetchColumn();
            $customerName = is_string($found) ? $found : null;
        }
        (new \Ownswitch\Services\Cdr\CdrIdentityService($this->pdo))->rememberSipAccount(
            $id,
            (string) ($account['username'] ?? ''),
            $customerId > 0 ? $customerId : null,
            $customerName
        );
        try {
            $this->pdo->prepare('DELETE FROM sip_account_cli_restrictions WHERE sip_account_id = ?')->execute([$id]);
        } catch (\Throwable) {
        }
        $this->pdo->prepare('DELETE FROM sip_accounts WHERE id = ? AND customer_id = ?')->execute([
            $id,
            (int) $account['customer_id'],
        ]);
        $prov = OpensipsProvisioner::fromConfig();
        if ($prov->enabled()) {
            try {
                $prov->removeSubscriber((string) $account['username'], (string) $account['domain']);
                $prov->removeSipPeerProfile((string) $account['username']);
                $prov->reloadAddresses();
            } catch (\Throwable $e) {
                App::session()->flash('warning', 'DID connection removed locally, but OpenSIPS cleanup failed: ' . mb_substr($e->getMessage(), 0, 180));
            }
        }
        try {
            (new SipPeerFirewallService())->remove((string) $account['username']);
        } catch (\Throwable) {
        }
    }

    private function refreshAllowCalls(int $customerId): void
    {
        try {
            OpensipsProvisioner::fromConfig()->refreshAllowCallsForCustomer($customerId);
        } catch (\Throwable $e) {
            error_log('[ownswitch] allow_calls after DID billing: ' . $e->getMessage());
        }
    }

    public static function canRenew(?string $expiresAt): bool
    {
        $expires = trim((string) $expiresAt);
        if ($expires === '') {
            return false;
        }
        $expiresTs = strtotime($expires . ' UTC');
        return $expiresTs !== false && time() >= ($expiresTs - (7 * 86400));
    }

    /** @param array<string,mixed> $input @return array{number_type:string,capability:string,kyc_required:int} */
    private function shopAttrs(array $input): array
    {
        $type = strtolower(trim((string) ($input['number_type'] ?? 'local')));
        if (!in_array($type, ['local', 'tollfree'], true)) {
            throw new \DomainException('Type must be Local / DID or Toll-free.');
        }
        $cap = strtolower(trim((string) ($input['capability'] ?? 'calls')));
        if (!in_array($cap, ['calls', 'texts', 'both'], true)) {
            throw new \DomainException('Choose calls only, texting only, or calls and texting.');
        }
        return [
            'number_type' => $type,
            'capability' => $cap,
            'kyc_required' => ((string) ($input['kyc_required'] ?? '0') === '1') ? 1 : 0,
        ];
    }

    /** @return array<string,string> */
    private function prices(array $input): array
    {
        $out = [];
        foreach (['setup_fee', 'monthly_fee', 'per_minute', 'buy_setup', 'buy_monthly', 'buy_per_minute'] as $field) {
            $val = trim((string) ($input[$field] ?? '0'));
            if ($val === '') {
                $val = '0';
            }
            RatingService::assertDecimal($val, $field);
            $out[$field] = $val;
        }
        return $out;
    }

    /** @return list<array{e164:string,norm:string}> */
    private function parseNumbers(string $raw): array
    {
        $out = [];
        $seen = [];
        foreach (preg_split('/\R+/', $raw) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $e164 = preg_replace('/[^\d+]/', '', $line) ?? '';
            $norm = preg_replace('/\D+/', '', $e164) ?? '';
            if ($norm === '' || isset($seen[$norm])) {
                continue;
            }
            $seen[$norm] = true;
            $out[] = ['e164' => $e164 !== '' ? $e164 : $norm, 'norm' => $norm];
        }
        return $out;
    }

    /** @param list<int|string> $ids @return list<int> */
    private function cleanIds(array $ids): array
    {
        $out = [];
        foreach ($ids as $id) {
            $n = (int) $id;
            if ($n > 0) {
                $out[$n] = $n;
            }
        }
        return array_values($out);
    }

    private static function normalizeDial(?string $dial): ?string
    {
        $dial = trim((string) $dial);
        if ($dial === '') {
            return null;
        }
        $dial = ltrim($dial, '+');
        if (!preg_match('/^\d{1,6}$/', $dial)) {
            throw new \DomainException('Country code must be digits, for example 1 or 44.');
        }
        return $dial;
    }

    /** @return array<string,mixed>|null */
    private function sipForCustomer(int $sipId, int $customerId): ?array
    {
        $st = $this->pdo->prepare(
            "SELECT * FROM sip_accounts WHERE id = ? AND customer_id = ? AND status = 'active' LIMIT 1"
        );
        $st->execute([$sipId, $customerId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    /**
     * @param array<string,mixed> $assignment
     * @param array<string,mixed> $input
     * @return array{sip:array<string,mixed>,password:?string}
     */
    private function upsertConnectionAccount(array $assignment, string $mode, array $input): array
    {
        $customerId = (int) $assignment['customer_id'];
        $note = 'did-connection:' . (int) $assignment['id'];
        $existing = $this->pdo->prepare('SELECT * FROM sip_accounts WHERE customer_id = ? AND notes = ? LIMIT 1');
        $existing->execute([$customerId, $note]);
        $row = $existing->fetch(PDO::FETCH_ASSOC) ?: null;

        $domain = (string) App::config('app.integrations.opensips.sip_domain', 'localhost');
        $username = $row ? (string) $row['username'] : $this->freshUsername((string) $assignment['number_norm'], $domain);
        $plain = null;
        $data = [
            'reseller_id' => $assignment['reseller_id'] !== null ? (int) $assignment['reseller_id'] : null,
            'customer_id' => $customerId,
            'username' => $username,
            'domain' => $row ? (string) $row['domain'] : $domain,
            'status' => 'active',
            'notes' => $note,
            'max_channels' => 2,
            'sip_port' => 5060,
        ];
        if ($mode === 'ip') {
            $ips = SipHosts::parse((string) ($input['ip'] ?? ''));
            if ($ips === []) {
                throw new \DomainException('Enter a valid IP address to redirect this DID.');
            }
            $port = (int) ($input['port'] ?? 5060);
            if ($port < 0 || $port > 65535) {
                throw new \DomainException('SIP port must be 0–65535.');
            }
            $data['connection_mode'] = 'ip';
            $data['sip_host'] = implode(',', $ips);
            $data['sip_port'] = $port;
            $data['ha1'] = str_repeat('0', 32);
            $data['ha1b'] = str_repeat('0', 32);
            $data['password_enc'] = null;
        } else {
            $plain = trim((string) ($input['password'] ?? ''));
            if ($plain === '') {
                $plain = rtrim(strtr(base64_encode(random_bytes(12)), '+/', 'Ab'), '=') . '7';
            }
            if (strlen($plain) < 8 || strlen($plain) > 128) {
                throw new \DomainException('SIP password must be 8–128 characters.');
            }
            $wantUser = trim((string) ($input['username'] ?? ''));
            if ($wantUser !== '') {
                if (!preg_match('/^[A-Za-z0-9._-]{3,64}$/', $wantUser)) {
                    throw new \DomainException('SIP username must be 3–64 letters, numbers, dot, dash, or underscore.');
                }
                if ($row === null || $wantUser !== (string) $row['username']) {
                    $taken = $this->pdo->prepare('SELECT id FROM sip_accounts WHERE username = ? AND domain = ? LIMIT 1');
                    $taken->execute([$wantUser, $data['domain']]);
                    $takenId = $taken->fetchColumn();
                    if ($takenId !== false && ($row === null || (int) $takenId !== (int) $row['id'])) {
                        throw new \DomainException('That SIP username is already used.');
                    }
                    $username = $wantUser;
                    $data['username'] = $username;
                }
            }
            [$ha1, $ha1b] = OpensipsProvisioner::ha1($username, (string) $data['domain'], $plain);
            $data['connection_mode'] = 'dynamic';
            $data['sip_host'] = 'dynamic';
            $data['ha1'] = $ha1;
            $data['ha1b'] = $ha1b;
            $data['password_enc'] = Crypto::encrypt($plain);
            $data['password_changed_at'] = gmdate('Y-m-d H:i:s');
        }

        $repo = new SipAccountRepository($this->pdo);
        if ($row) {
            $repo->updateInternal((int) $row['id'], $data);
            $id = (int) $row['id'];
        } else {
            $id = $repo->insert($data);
        }
        $saved = $repo->findInternal($id);
        if ($saved === null) {
            throw new \DomainException('Could not save the SIP connection.');
        }
        $this->provisionSip($saved, $plain, $mode === 'ip');
        return ['sip' => $saved, 'password' => $mode === 'register' ? $plain : null];
    }

    private function freshUsername(string $norm, string $domain): string
    {
        $base = 'did' . substr($norm, -12);
        $username = $base;
        $n = 1;
        $st = $this->pdo->prepare('SELECT id FROM sip_accounts WHERE username = ? AND domain = ? LIMIT 1');
        while (true) {
            $st->execute([$username, $domain]);
            if ($st->fetchColumn() === false) {
                return $username;
            }
            $username = $base . $n;
            $n++;
        }
    }

    /** @param array<string,mixed> $row */
    private function provisionSip(array $row, ?string $plain, bool $ipMode): void
    {
        $prov = OpensipsProvisioner::fromConfig();
        if ($prov->enabled()) {
            try {
                if ($ipMode) {
                    $row['_clear_sip_secret'] = true;
                    $row['connection_mode'] = 'ip';
                } elseif ($plain !== null) {
                    $row['_plain_password'] = $plain;
                }
                $effective = MediaPolicy::resolve(
                    isset($row['media_policy']) ? (string) $row['media_policy'] : null,
                    $this->pdo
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
                    $effective === 'record' ? 'record' : $effective,
                    (int) ($row['max_channels'] ?? 2),
                    $row
                );
                $prov->reloadAddresses();
            } catch (\Throwable $e) {
                App::session()->flash('warning', 'Connection saved, but OpenSIPS sync failed: ' . mb_substr($e->getMessage(), 0, 180));
            }
        }
        try {
            $fw = new SipPeerFirewallService();
            if ($ipMode) {
                $fw->syncMany(
                    (string) $row['username'],
                    SipHosts::parse((string) ($row['sip_host'] ?? '')),
                    (int) ($row['sip_port'] ?? 5060)
                );
            } else {
                $fw->remove((string) $row['username']);
            }
        } catch (\Throwable) {
        }
    }

    private function removeAlias(string $norm): void
    {
        $prov = OpensipsProvisioner::fromConfig();
        if (!$prov->enabled()) {
            return;
        }
        try {
            $prov->removeDidAlias($norm);
        } catch (\Throwable $e) {
            App::session()->flash('warning', 'DID released, but inbound routing could not be cleared: ' . mb_substr($e->getMessage(), 0, 180));
        }
    }

    private function pushAlias(string $norm, string $username, string $domain): void
    {
        $prov = OpensipsProvisioner::fromConfig();
        if (!$prov->enabled()) {
            return;
        }
        try {
            $prov->syncDidAlias($norm, $username, $domain);
        } catch (\Throwable $e) {
            App::session()->flash('warning', 'Connection saved, but inbound routing sync failed: ' . mb_substr($e->getMessage(), 0, 180));
        }
    }
}
