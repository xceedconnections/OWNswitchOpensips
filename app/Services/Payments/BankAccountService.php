<?php

declare(strict_types=1);

namespace Ownswitch\Services\Payments;

use PDO;

/** Admin-managed International / Local bank accounts for manual transfers. */
final class BankAccountService
{
    public const TYPES = ['international', 'local'];

    public function __construct(private PDO $pdo)
    {
    }

    /** @return list<array<string,mixed>> */
    public function all(): array
    {
        try {
            $rows = $this->pdo->query(
                'SELECT * FROM bank_accounts ORDER BY sort_order ASC, id ASC'
            )->fetchAll(PDO::FETCH_ASSOC);
            return $rows ?: [];
        } catch (\Throwable) {
            return [];
        }
    }

    /** @return list<array<string,mixed>> */
    public function enabled(): array
    {
        try {
            $st = $this->pdo->query(
                'SELECT * FROM bank_accounts WHERE enabled = 1 ORDER BY sort_order ASC, id ASC'
            );
            $rows = $st ? $st->fetchAll(PDO::FETCH_ASSOC) : [];
            return $rows ?: [];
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
        try {
            $st = $this->pdo->prepare('SELECT * FROM bank_accounts WHERE id = ? LIMIT 1');
            $st->execute([$id]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            return $row === false ? null : $row;
        } catch (\Throwable) {
            return null;
        }
    }

    public function countEnabled(): int
    {
        try {
            return (int) $this->pdo->query(
                'SELECT COUNT(*) FROM bank_accounts WHERE enabled = 1'
            )->fetchColumn();
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * @param array<string,mixed> $raw
     * @return array{ok:bool,id?:int,error?:string,errors?:array<string,string>,data?:array<string,mixed>}
     */
    public function create(array $raw): array
    {
        [$data, $errors] = $this->validate($raw);
        if ($errors !== []) {
            return ['ok' => false, 'errors' => $errors, 'data' => $data];
        }
        $this->pdo->prepare(
            'INSERT INTO bank_accounts (account_type, title, account_number, iban, bank_name, enabled, sort_order)
             VALUES (?,?,?,?,?,?,?)'
        )->execute([
            $data['account_type'],
            $data['title'],
            $data['account_number'],
            $data['iban'],
            $data['bank_name'],
            $data['enabled'],
            $data['sort_order'],
        ]);
        return ['ok' => true, 'id' => (int) $this->pdo->lastInsertId(), 'data' => $data];
    }

    /**
     * @param array<string,mixed> $raw
     * @return array{ok:bool,error?:string,errors?:array<string,string>,data?:array<string,mixed>}
     */
    public function update(int $id, array $raw): array
    {
        if ($this->find($id) === null) {
            return ['ok' => false, 'error' => 'Bank account not found.'];
        }
        [$data, $errors] = $this->validate($raw);
        if ($errors !== []) {
            return ['ok' => false, 'errors' => $errors, 'data' => $data];
        }
        $this->pdo->prepare(
            'UPDATE bank_accounts
             SET account_type = ?, title = ?, account_number = ?, iban = ?, bank_name = ?, enabled = ?, sort_order = ?
             WHERE id = ?'
        )->execute([
            $data['account_type'],
            $data['title'],
            $data['account_number'],
            $data['iban'],
            $data['bank_name'],
            $data['enabled'],
            $data['sort_order'],
            $id,
        ]);
        return ['ok' => true, 'data' => $data];
    }

    public function delete(int $id): bool
    {
        if ($id <= 0) {
            return false;
        }
        $st = $this->pdo->prepare('DELETE FROM bank_accounts WHERE id = ?');
        $st->execute([$id]);
        return $st->rowCount() > 0;
    }

    /**
     * @param array<string,mixed> $raw
     * @return array{0:array<string,mixed>,1:array<string,string>}
     */
    public function validate(array $raw): array
    {
        $data = [
            'account_type' => strtolower(trim((string) ($raw['account_type'] ?? ''))),
            'title' => trim((string) ($raw['title'] ?? '')),
            'account_number' => trim((string) ($raw['account_number'] ?? '')),
            'iban' => strtoupper(preg_replace('/\s+/', '', trim((string) ($raw['iban'] ?? ''))) ?? ''),
            'bank_name' => trim((string) ($raw['bank_name'] ?? '')),
            'enabled' => !empty($raw['enabled']) ? 1 : 0,
            'sort_order' => isset($raw['sort_order']) && is_numeric($raw['sort_order'])
                ? (int) $raw['sort_order'] : 0,
        ];
        $errors = [];
        if (!in_array($data['account_type'], self::TYPES, true)) {
            $errors['account_type'] = 'Select International or Local.';
        }
        if ($data['title'] === '' || mb_strlen($data['title']) > 120) {
            $errors['title'] = 'Bank title is required (max 120 characters).';
        }
        if ($data['bank_name'] === '' || mb_strlen($data['bank_name']) > 120) {
            $errors['bank_name'] = 'Bank name is required (max 120 characters).';
        }
        if ($data['account_number'] !== '' && mb_strlen($data['account_number']) > 64) {
            $errors['account_number'] = 'Account number is too long.';
        }
        if ($data['iban'] !== '') {
            if (mb_strlen($data['iban']) > 64 || !preg_match('/^[A-Z0-9]+$/', $data['iban'])) {
                $errors['iban'] = 'IBAN must be letters/digits only (max 64).';
            }
        }
        if ($data['account_number'] === '' && $data['iban'] === '') {
            $errors['account_number'] = 'Provide an account number and/or IBAN.';
        }
        if ($data['account_type'] === 'international' && $data['iban'] === '' && empty($errors['iban'])) {
            $errors['iban'] = 'IBAN is required for International accounts.';
        }
        if ($data['account_type'] === 'local' && $data['account_number'] === '' && empty($errors['account_number'])) {
            $errors['account_number'] = 'Account number is required for Local accounts.';
        }
        $data['account_number'] = $data['account_number'] !== '' ? $data['account_number'] : null;
        $data['iban'] = $data['iban'] !== '' ? $data['iban'] : null;
        return [$data, $errors];
    }

    /** Label for selects / audit. */
    public static function label(array $row): string
    {
        $type = ((string) ($row['account_type'] ?? '')) === 'local' ? 'Local' : 'International';
        $title = (string) ($row['title'] ?? '');
        $bank = (string) ($row['bank_name'] ?? '');
        return trim($title . ' — ' . $bank . ' (' . $type . ')');
    }
}
