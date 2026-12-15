<?php

declare(strict_types=1);

namespace Ownswitch\Controllers;

use Ownswitch\Http\Request;
use Ownswitch\Http\Response;
use Ownswitch\Repositories\CustomerRepository;
use Ownswitch\Services\Billing\BillingPreviewService;
use Ownswitch\Services\Billing\CarrierBalanceService;
use Ownswitch\Services\Billing\LedgerService;
use Ownswitch\Services\Billing\RatingService;
use Ownswitch\Services\Mail\MailService;
use Ownswitch\Services\Payments\BankAccountService;

final class BillingController extends BaseController
{
    private const FIELDS = ['rate', 'initial', 'subsequent', 'duration', 'connect_fee', 'carrier_rate', 'carrier_initial', 'carrier_subsequent', 'carrier_connect_fee'];
    private const METHODS = ['bank', 'cash', 'card', 'wallet', 'other'];

    public function previewForm(Request $r, array $p = []): Response
    {
        return $this->view('billing/preview', [
            'title' => 'Billing Preview', 'values' => ['rate' => '0.0100', 'initial' => '12', 'subsequent' => '6', 'duration' => '16', 'connect_fee' => '0',
                'carrier_rate' => '0.0060', 'carrier_initial' => '6', 'carrier_subsequent' => '6', 'carrier_connect_fee' => '0'],
            'errors' => [], 'result' => null,
        ]);
    }

    public function preview(Request $r, array $p = []): Response
    {
        $values = [];
        foreach (self::FIELDS as $k) {
            $v = $r->post[$k] ?? '';
            $values[$k] = is_string($v) ? trim($v) : '';
        }
        $out = (new BillingPreviewService())->preview($values);   // server-side RatingService, never JS
        return $this->view('billing/preview', ['title' => 'Billing Preview', 'values' => $values, 'errors' => $out['errors'], 'result' => $out['result']], $out['errors'] ? 422 : 200);
    }

    public function topupForm(Request $r, array $p = []): Response
    {
        $mail = new MailService($this->db());
        $qTarget = (string) ($r->query('target') ?? 'customer') === 'provider' ? 'provider' : 'customer';
        $qCarrier = trim((string) ($r->query('carrier_id') ?? ''));
        $qCustomer = trim((string) ($r->query('customer_id') ?? ''));
        return $this->view('billing/topup', [
            'title' => 'Refills',
            'customers' => $this->customerOptions($r),
            'providers' => $this->providerOptions(),
            'bankAccounts' => (new BankAccountService($this->db()))->all(),
            'values' => [
                'target' => $qTarget,
                'customer_id' => $qCustomer,
                'carrier_id' => $qCarrier,
                'type' => 'topup',
                'amount' => '',
                'method' => 'bank',
                'reference' => '',
                'bank_account_id' => '',
                'description' => '',
                'send_email' => '0',
            ],
            'errors' => [],
            'refillEmailsEnabled' => $mail->refillEmailsEnabled(),
        ]);
    }

    public function topup(Request $r, array $p = []): Response
    {
        $scope = $this->scope($r);
        $mail = new MailService($this->db());
        $banks = new BankAccountService($this->db());
        $target = (string) ($r->post['target'] ?? 'customer') === 'provider' ? 'provider' : 'customer';
        $v = [
            'target' => $target,
            'customer_id' => (string) ($r->post['customer_id'] ?? ''),
            'carrier_id' => (string) ($r->post['carrier_id'] ?? ''),
            'type' => (string) ($r->post['type'] ?? 'topup'),
            'amount' => trim((string) ($r->post['amount'] ?? '')),
            'method' => trim((string) ($r->post['method'] ?? 'bank')),
            'reference' => trim((string) ($r->post['reference'] ?? '')),
            'bank_account_id' => trim((string) ($r->post['bank_account_id'] ?? '')),
            'description' => trim((string) ($r->post['description'] ?? '')),
            'send_email' => !empty($r->post['send_email']) ? '1' : '0',
        ];
        $errors = [];
        $cust = null;
        $carrier = null;
        $bank = null;
        if ($target === 'customer') {
            $cust = ctype_digit($v['customer_id']) ? (new CustomerRepository($this->db()))->find((int) $v['customer_id'], $scope) : null;
            if ($cust === null) {
                $errors[] = 'Select a valid customer.';
            }
        } else {
            $carrier = $this->findProvider((int) $v['carrier_id']);
            if ($carrier === null) {
                $errors[] = 'Select a valid provider.';
            }
        }
        if (!in_array($v['type'], ['topup', 'adjustment', 'refund'], true)) {
            $errors[] = 'Invalid entry type.';
        }
        // adjustment may be negative; topup/refund must be positive magnitudes (refund debits).
        if (!preg_match($v['type'] === 'adjustment' ? '/^-?\d+(\.\d{1,6})?$/' : '/^\d+(\.\d{1,6})?$/', $v['amount']) || bccomp($v['amount'], '0', 6) === 0) {
            $errors[] = 'Amount must be a non-zero decimal with up to 6 places' . ($v['type'] === 'adjustment' ? ' (negative allowed).' : '.');
        }
        if (!in_array($v['method'], self::METHODS, true)) {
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
        // Match payments/create: description optional; build a fallback for the audit trail.
        if ($v['description'] === '') {
            $fallback = 'Refill via ' . $v['method'];
            if ($v['reference'] !== '') {
                $fallback .= ' (' . $v['reference'] . ')';
            }
            if ($bank !== null) {
                $fallback .= ' — ' . BankAccountService::label($bank);
            }
            $v['description'] = mb_substr($fallback, 0, 200);
        }
        if ($errors) {
            return $this->view('billing/topup', [
                'title' => 'Refills',
                'customers' => $this->customerOptions($r),
                'providers' => $this->providerOptions(),
                'bankAccounts' => $banks->all(),
                'values' => $v,
                'errors' => $errors,
                'refillEmailsEnabled' => $mail->refillEmailsEnabled(),
            ], 422);
        }
        $amount = $v['type'] === 'refund' ? bcmul($v['amount'], '-1', 6) : $v['amount'];
        $nonce = is_string($r->post['nonce'] ?? null) ? (string) $r->post['nonce'] : bin2hex(random_bytes(8));

        if ($target === 'provider') {
            $svc = new CarrierBalanceService($this->db());
            $res = $svc->post([
                'carrier_id' => (int) $carrier['id'],
                'entry_type' => $v['type'],
                'amount' => RatingService::round($amount, 6),
                'currency' => 'USD',
                'idempotency_key' => "manual:provider:{$v['type']}:{$carrier['id']}:{$nonce}",
                'description' => $v['description'],
                'created_by' => (int) $this->user($r)['id'],
            ]);
            $this->audit($r, 'carrier_ledger_' . $v['type'], 'carrier_ledger_entries', $res['id'], null, [
                'carrier_id' => $carrier['id'],
                'amount' => $amount,
                'method' => $v['method'],
                'reference' => $v['reference'] !== '' ? $v['reference'] : null,
                'bank_account_id' => $bank !== null ? (int) $bank['id'] : null,
            ]);
            $bal = $svc->balance((int) $carrier['id']);
            $msg = $res['duplicate']
                ? 'Entry already posted (duplicate submit ignored).'
                : 'Provider refill posted. Balance: ' . $bal;
            return $this->redirect($r, '/providers', $msg);
        }

        $ledger = new LedgerService($this->db());
        $res = $ledger->post([
            'customer_id' => (int) $cust['id'], 'reseller_id' => $cust['reseller_id'] !== null ? (int) $cust['reseller_id'] : null,
            'entry_type' => $v['type'], 'amount' => RatingService::round($amount, 6), 'currency' => (string) $cust['currency'],
            'idempotency_key' => "manual:{$v['type']}:{$cust['id']}:{$nonce}",
            'description' => $v['description'],
            'external_ref' => $v['reference'] !== '' ? $v['reference'] : null,
            'created_by' => (int) $this->user($r)['id'],
        ]);
        // Persist method / bank on a payments row for customer top-ups (same shape as Payments → Add).
        if (!$res['duplicate'] && $v['type'] === 'topup' && bccomp($amount, '0', 6) > 0) {
            try {
                $this->db()->prepare(
                    'INSERT INTO payments (customer_id, invoice_id, amount, method, reference, bank_account_id, ledger_entry_id, created_by)
                     VALUES (?,?,?,?,?,?,?,?)'
                )->execute([
                    (int) $cust['id'],
                    null,
                    RatingService::round($amount, 6),
                    $v['method'],
                    $v['reference'] !== '' ? $v['reference'] : null,
                    $bank !== null ? (int) $bank['id'] : null,
                    $res['id'],
                    (int) $this->user($r)['id'],
                ]);
            } catch (\Throwable $e) {
                error_log('[ownswitch] refill payment row: ' . $e->getMessage());
            }
        }
        $this->audit($r, 'ledger_' . $v['type'], 'ledger_entries', $res['id'], null, [
            'customer_id' => $cust['id'],
            'amount' => $amount,
            'method' => $v['method'],
            'reference' => $v['reference'] !== '' ? $v['reference'] : null,
            'bank_account_id' => $bank !== null ? (int) $bank['id'] : null,
        ]);
        $msg = $res['duplicate'] ? 'Entry already posted (duplicate submit ignored).' : 'Ledger entry posted.';
        if (!$res['duplicate'] && $v['send_email'] === '1') {
            $balance = $ledger->balance((int) $cust['id']);
            $sent = $mail->sendRefillNotice(
                $cust,
                $v['type'],
                RatingService::round($amount, 6),
                $balance,
                $v['description']
            );
            if ($sent['ok']) {
                $msg .= ' Email sent.';
            } else {
                $msg .= ' Email not sent: ' . $sent['detail'];
            }
        }
        return $this->redirect($r, '/payments?customer_id=' . (int) $cust['id'], $msg);
    }

    /** @return array<int|string,string> */
    private function customerOptions(Request $r): array
    {
        $o = [];
        foreach ((new CustomerRepository($this->db()))->all($this->scope($r), [], 500, 'name') as $c) {
            // Portal Users only — omit SIP-looking codes from the picker label.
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
            $mode = (string) ($c['billing_mode'] ?? '');
            $cur = (string) ($c['currency'] ?? '');
            $bits = array_values(array_filter([$mode, $cur], static fn ($v) => $v !== ''));
            $o[$c['id']] = $bits === [] ? $label : ($label . ' (' . implode(', ', $bits) . ')');
        }
        return $o;
    }

    /** @return array<int|string,string> */
    private function providerOptions(): array
    {
        $o = [];
        try {
            $rows = $this->db()->query('SELECT id, name FROM carriers ORDER BY name LIMIT 500')->fetchAll() ?: [];
        } catch (\Throwable) {
            return [];
        }
        $balances = [];
        try {
            $ids = array_map(static fn ($c) => (int) $c['id'], $rows);
            $balances = (new CarrierBalanceService($this->db()))->balancesFor($ids);
        } catch (\Throwable) {
            $balances = [];
        }
        foreach ($rows as $c) {
            $id = (int) $c['id'];
            $bal = $balances[$id] ?? null;
            $o[$id] = $bal !== null
                ? ((string) $c['name'] . ' (balance ' . $bal . ')')
                : (string) $c['name'];
        }
        return $o;
    }

    /** @return array<string,mixed>|null */
    private function findProvider(int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        $st = $this->db()->prepare('SELECT id, name, status FROM carriers WHERE id = ? LIMIT 1');
        $st->execute([$id]);
        $row = $st->fetch(\PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }
}
