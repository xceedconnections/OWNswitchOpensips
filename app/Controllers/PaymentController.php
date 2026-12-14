<?php

declare(strict_types=1);

namespace Ownswitch\Controllers;

use Ownswitch\Http\Request;
use Ownswitch\Http\Response;
use Ownswitch\Repositories\CustomerRepository;
use Ownswitch\Services\Billing\LedgerService;
use Ownswitch\Services\Billing\RatingService;
use Ownswitch\Services\Payments\BankAccountService;

/** Payments added to user accounts (balance credits). */
final class PaymentController extends BaseController
{
    public function index(Request $r, array $p = []): Response
    {
        $scope = $this->scope($r);
        $page = max(1, (int) $r->query('page', 1));
        $per = 25;
        $cid = is_string($r->query('customer_id')) && ctype_digit((string) $r->query('customer_id'))
            ? (int) $r->query('customer_id') : null;
        $sortKey = is_string($r->query('sort')) ? (string) $r->query('sort') : 'created_at';
        $dir = \Ownswitch\Support\Sql::dir(is_string($r->query('dir')) ? (string) $r->query('dir') : 'desc');
        $sortMap = [
            'id' => 'le.id',
            'created_at' => 'le.created_at',
            'customer_name' => 'c.name',
            'amount' => 'le.amount',
            'entry_type' => 'le.entry_type',
            'payment_method' => 'p.method',
            'payment_reference' => 'p.reference',
            'description' => 'le.description',
        ];
        $orderBy = $sortMap[$sortKey] ?? $sortMap['created_at'];
        $sortKey = array_key_exists($sortKey, $sortMap) ? $sortKey : 'created_at';
        // Scope on ledger_entries (le), not customers (c) — owned mode uses customer_id column.
        [$tw, $tp] = $scope->where('owned', 'le');
        $where = [
            "({$tw})",
            'le.affects_balance = 1',
            'le.amount > 0',
            "le.entry_type IN ('topup','invoice_payment','initial_credit','adjustment','refund')",
        ];
        $params = $tp;
        if ($cid !== null && !$scope->isCustomerRole()) {
            $where[] = 'le.customer_id = ?';
            $params[] = $cid;
        }
        $sqlWhere = implode(' AND ', $where);
        try {
            $stc = $this->db()->prepare(
                "SELECT COUNT(*) FROM ledger_entries le
                 JOIN customers c ON c.id = le.customer_id
                 WHERE {$sqlWhere}"
            );
            $stc->execute($params);
            $total = (int) $stc->fetchColumn();
            $st = $this->db()->prepare(
                "SELECT le.id, le.created_at, le.entry_type, le.amount, le.currency, le.description, le.external_ref,
                        c.name AS customer_name, c.code AS customer_code,
                        p.method AS payment_method, p.reference AS payment_reference,
                        ba.title AS bank_title, ba.account_type AS bank_account_type
                 FROM ledger_entries le
                 JOIN customers c ON c.id = le.customer_id
                 LEFT JOIN payments p ON p.ledger_entry_id = le.id
                 LEFT JOIN bank_accounts ba ON ba.id = p.bank_account_id
                 WHERE {$sqlWhere}
                 ORDER BY {$orderBy} {$dir}, le.id DESC
                 LIMIT {$per} OFFSET " . (($page - 1) * $per)
            );
            $st->execute($params);
            $rows = $st->fetchAll(\PDO::FETCH_ASSOC) ?: [];
        } catch (\Throwable $e) {
            error_log('[ownswitch] payments: ' . $e->getMessage());
            $total = 0;
            $rows = [];
        }
        $isCustomer = $scope->isCustomerRole();
        $role = (string) ($this->user($r)['role'] ?? '');
        $query = $r->query;
        $query['sort'] = $sortKey;
        $query['dir'] = strtolower($dir) === 'asc' ? 'asc' : 'desc';
        return $this->view('payments/index', [
            'title' => 'Payments',
            'result' => ['rows' => $rows, 'total' => $total, 'page' => $page, 'per_page' => $per, 'pages' => max(1, (int) ceil($total / $per))],
            'customers' => $isCustomer ? [] : $this->customerOptions($r),
            'customer_id' => $cid !== null ? (string) $cid : '',
            'canWrite' => in_array($role, ['super_admin', 'admin', 'reseller'], true),
            'canDeleteLog' => in_array($role, ['super_admin', 'admin', 'reseller', 'customer_owner', 'customer_tech'], true),
            'isCustomer' => $isCustomer,
            'query' => $query,
        ]);
    }

    public function create(Request $r, array $p = []): Response
    {
        if (!in_array($this->user($r)['role'] ?? '', ['super_admin', 'admin', 'reseller'], true)) {
            return $this->forbidden();
        }
        return $this->view('payments/form', [
            'title' => 'Add payment',
            'customers' => $this->customerOptions($r),
            'bankAccounts' => (new BankAccountService($this->db()))->all(),
            'values' => ['customer_id' => '', 'amount' => '', 'method' => 'bank', 'reference' => '', 'bank_account_id' => '', 'description' => ''],
            'errors' => [],
        ]);
    }

    public function store(Request $r, array $p = []): Response
    {
        if (!in_array($this->user($r)['role'] ?? '', ['super_admin', 'admin', 'reseller'], true)) {
            return $this->forbidden();
        }
        $scope = $this->scope($r);
        $banks = new BankAccountService($this->db());
        $v = [
            'customer_id' => (string) ($r->post['customer_id'] ?? ''),
            'amount' => trim((string) ($r->post['amount'] ?? '')),
            'method' => trim((string) ($r->post['method'] ?? 'bank')),
            'reference' => trim((string) ($r->post['reference'] ?? '')),
            'bank_account_id' => trim((string) ($r->post['bank_account_id'] ?? '')),
            'description' => trim((string) ($r->post['description'] ?? '')),
        ];
        $errors = [];
        $bank = null;
        $cust = ctype_digit($v['customer_id']) ? (new CustomerRepository($this->db()))->find((int) $v['customer_id'], $scope) : null;
        if ($cust === null) {
            $errors[] = 'Select a valid user.';
        }
        if (!preg_match('/^\d+(\.\d{1,6})?$/', $v['amount']) || bccomp($v['amount'], '0', 6) <= 0) {
            $errors[] = 'Amount must be a positive decimal (max 6 places).';
        }
        if (!in_array($v['method'], ['bank', 'cash', 'card', 'wallet', 'other'], true)) {
            $errors[] = 'Invalid payment method.';
        }
        if (mb_strlen($v['reference']) > 190) {
            $errors[] = 'Reference is too long.';
        }
        if (mb_strlen($v['description']) > 200) {
            $errors[] = 'Description is too long.';
        }
        if ($v['method'] === 'bank') {
            if ($v['bank_account_id'] !== '') {
                if (!ctype_digit($v['bank_account_id']) || ($bank = $banks->find((int) $v['bank_account_id'])) === null) {
                    $errors[] = 'Select a valid bank account.';
                    $bank = null;
                }
            } elseif ($banks->all() !== []) {
                $errors[] = 'Select the bank account used for this transfer.';
            }
        } else {
            $v['bank_account_id'] = '';
        }
        if ($errors) {
            return $this->view('payments/form', [
                'title' => 'Add payment',
                'customers' => $this->customerOptions($r),
                'bankAccounts' => $banks->all(),
                'values' => $v,
                'errors' => $errors,
            ], 422);
        }

        $amount = RatingService::round($v['amount'], 6);
        $nonce = is_string($r->post['nonce'] ?? null) ? (string) $r->post['nonce'] : bin2hex(random_bytes(8));
        $desc = $v['description'] !== '' ? $v['description'] : ('Payment via ' . $v['method']);
        if ($v['reference'] !== '') {
            $desc .= ' (' . $v['reference'] . ')';
        }
        if ($bank !== null) {
            $desc .= ' — ' . BankAccountService::label($bank);
        }
        $ledger = (new LedgerService($this->db()))->post([
            'customer_id' => (int) $cust['id'],
            'reseller_id' => $cust['reseller_id'] !== null ? (int) $cust['reseller_id'] : null,
            'entry_type' => 'topup',
            'amount' => $amount,
            'currency' => (string) $cust['currency'],
            'idempotency_key' => "payment:{$cust['id']}:{$nonce}",
            'description' => mb_substr($desc, 0, 200),
            'created_by' => (int) $this->user($r)['id'],
            'external_ref' => $v['reference'] !== '' ? $v['reference'] : null,
        ]);
        try {
            $this->db()->prepare(
                'INSERT INTO payments (customer_id, invoice_id, amount, method, reference, bank_account_id, ledger_entry_id, created_by) VALUES (?,?,?,?,?,?,?,?)'
            )->execute([
                (int) $cust['id'], null, $amount, $v['method'],
                $v['reference'] !== '' ? $v['reference'] : null,
                $bank !== null ? (int) $bank['id'] : null,
                $ledger['id'], (int) $this->user($r)['id'],
            ]);
            $pid = (int) $this->db()->lastInsertId();
        } catch (\Throwable) {
            $pid = (int) $ledger['id'];
        }
        $this->audit($r, 'payment_create', 'payments', $pid, null, [
            'customer_id' => $cust['id'],
            'amount' => $amount,
            'bank_account_id' => $bank !== null ? (int) $bank['id'] : null,
        ]);
        return $this->redirect($r, '/payments', $ledger['duplicate'] ? 'Payment already recorded (duplicate submit ignored).' : 'Payment added to user account.');
    }

    /**
     * Delete a payment log row only — does not reverse or change customer balance.
     * Allowed for staff/reseller and the customer who owns the entry.
     */
    public function destroyLog(Request $r, array $p = []): Response
    {
        $scope = $this->scope($r);
        $role = (string) ($this->user($r)['role'] ?? '');
        $canDelete = in_array($role, ['super_admin', 'admin', 'reseller', 'customer_owner', 'customer_tech'], true);
        if (!$canDelete) {
            return $this->forbidden();
        }

        $id = (int) ($p['id'] ?? 0);
        if ($id <= 0) {
            return $this->notFound();
        }

        [$tw, $tp] = $scope->where('owned', 'le');
        $types = "'topup','invoice_payment','initial_credit','adjustment','refund'";
        $st = $this->db()->prepare(
            "SELECT le.id, le.customer_id, le.reseller_id, le.entry_type, le.amount, le.currency, le.description, le.external_ref
             FROM ledger_entries le
             WHERE le.id = ? AND ({$tw})
               AND le.affects_balance = 1
               AND le.amount > 0
               AND le.entry_type IN ({$types})
             LIMIT 1"
        );
        $st->execute(array_merge([$id], $tp));
        $entry = $st->fetch(\PDO::FETCH_ASSOC);
        if (!is_array($entry)) {
            return $this->redirect($r, $this->safeReturnPath($r), 'Payment record not found or cannot be deleted.', 'danger');
        }

        $pdo = $this->db();
        try {
            $pdo->beginTransaction();
            // Clear soft references first (no FK on ledger_entry_id in payments / intents).
            try {
                $pdo->prepare('DELETE FROM payments WHERE ledger_entry_id = ?')->execute([$id]);
            } catch (\Throwable) {
            }
            try {
                $pdo->prepare('UPDATE online_payment_intents SET ledger_entry_id = NULL WHERE ledger_entry_id = ?')->execute([$id]);
            } catch (\Throwable) {
            }
            try {
                $pdo->prepare('UPDATE voucher_redemptions SET ledger_entry_id = NULL WHERE ledger_entry_id = ?')->execute([$id]);
            } catch (\Throwable) {
            }
            // Drop dependent reversal pointers that would block DELETE (do not reverse balance).
            try {
                $pdo->prepare('UPDATE ledger_entries SET reference_entry_id = NULL WHERE reference_entry_id = ?')->execute([$id]);
            } catch (\Throwable) {
            }
            $del = $pdo->prepare('DELETE FROM ledger_entries WHERE id = ? LIMIT 1');
            $del->execute([$id]);
            if ($del->rowCount() < 1) {
                throw new \RuntimeException('Ledger row was not deleted.');
            }
            // Intentionally do NOT update balances — log/history only.
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('[ownswitch] payment destroyLog: ' . $e->getMessage());
            return $this->redirect($r, $this->safeReturnPath($r), 'Could not delete payment record.', 'danger');
        }

        $this->audit($r, 'payment_delete_log', 'ledger_entries', $id, $entry, null);
        return $this->redirect($r, $this->safeReturnPath($r), 'Payment record deleted (balance unchanged).');
    }

    /** Safe in-app return path after delete (defaults to /payments). */
    private function safeReturnPath(Request $r): string
    {
        $raw = trim((string) ($r->post['return_to'] ?? $r->query('return_to', '') ?? ''));
        if ($raw === '' || !str_starts_with($raw, '/') || str_starts_with($raw, '//')) {
            return '/payments';
        }
        // Allow /users/{id}/edit?tab=payment and similar internal paths only.
        // Use ~ delimiter — a # inside [...] would close a #-delimited pattern and reject every return_to.
        if (!preg_match('~^/[A-Za-z0-9_./?=&\-%]*$~', $raw)) {
            return '/payments';
        }
        return $raw;
    }

    /** @return array<int|string,string> */
    private function customerOptions(Request $r): array
    {
        $o = [];
        foreach ((new CustomerRepository($this->db()))->all($this->scope($r), [], 500, 'name') as $c) {
            // Portal Users only — never SIP usernames / codes in the payments picker.
            $label = trim((string) ($c['company_name'] ?? ''));
            if ($label === '') {
                $label = trim((string) ($c['full_name'] ?? ''));
            }
            if ($label === '') {
                $label = trim((string) ($c['name'] ?? ''));
            }
            if ($label === '') {
                $label = 'User #' . (string) ($c['id'] ?? '');
            }
            $o[$c['id']] = $label;
        }
        return $o;
    }
}
