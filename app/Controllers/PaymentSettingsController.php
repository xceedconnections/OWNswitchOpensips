<?php

declare(strict_types=1);

namespace Ownswitch\Controllers;

use Ownswitch\Http\Request;
use Ownswitch\Http\Response;
use Ownswitch\Services\Payments\BankAccountService;
use Ownswitch\Services\Payments\PaymentGatewayConfig;
use Ownswitch\Services\Payments\PaymentSecret;
use Ownswitch\Services\Settings\SettingsService;

/** Settings → Payments: PayPal, Stripe, and Bank tabs for customer top-ups. */
final class PaymentSettingsController extends BaseController
{
    private const KEYS = [
        'paypal_enabled',
        'paypal_mode',
        'paypal_client_id',
        'paypal_client_secret',
        'stripe_enabled',
        'stripe_publishable_key',
        'stripe_secret_key',
        'stripe_webhook_secret',
        'bank_transfer_enabled',
    ];

    public function edit(Request $r, array $p = []): Response
    {
        $tab = $this->tabFromRequest($r, false);
        $editingId = null;
        $bankValues = null;
        $editRaw = $r->query['edit'] ?? null;
        if (is_string($editRaw) && ctype_digit($editRaw)) {
            $row = (new BankAccountService($this->db()))->find((int) $editRaw);
            if ($row !== null) {
                $editingId = (int) $row['id'];
                $tab = 'bank';
                $bankValues = [
                    'account_type' => (string) ($row['account_type'] ?? 'international'),
                    'title' => (string) ($row['title'] ?? ''),
                    'account_number' => (string) ($row['account_number'] ?? ''),
                    'iban' => (string) ($row['iban'] ?? ''),
                    'bank_name' => (string) ($row['bank_name'] ?? ''),
                    'enabled' => !empty($row['enabled']) ? 1 : 0,
                    'sort_order' => (int) ($row['sort_order'] ?? 0),
                ];
            }
        }
        return $this->render($this->currentValues(), [], [], 200, $tab, $bankValues, $editingId);
    }

    public function update(Request $r, array $p = []): Response
    {
        $s = new SettingsService($this->db());
        $errors = [];
        $clean = [];
        $activeTab = $this->tabFromRequest($r, true);

        foreach (self::KEYS as $k) {
            $type = SettingsService::SCHEMA[$k][1] ?? 'text';
            $raw = $r->post[$k] ?? null;
            [$v, $err] = SettingsService::validate($k, $raw);
            if ($err !== null) {
                $errors[$k] = $err;
                continue;
            }
            if ($type === 'secret') {
                if ($v === null || $v === '') {
                    continue; // keep existing
                }
                $clean[$k] = PaymentSecret::encode((string) $v);
                continue;
            }
            $clean[$k] = $v;
        }

        if ($errors) {
            $values = $this->currentValues();
            foreach (self::KEYS as $k) {
                $type = SettingsService::SCHEMA[$k][1] ?? 'text';
                if ($type === 'secret') {
                    $values[$k] = '';
                    continue;
                }
                if ($type === 'bool') {
                    $values[$k] = !empty($r->post[$k]) ? '1' : '0';
                    continue;
                }
                if (isset($r->post[$k]) && is_string($r->post[$k])) {
                    $values[$k] = (string) $r->post[$k];
                }
            }
            // Prefer the tab that owns the first validation error.
            foreach (array_keys($errors) as $errKey) {
                if (str_starts_with($errKey, 'stripe_')) {
                    $activeTab = 'stripe';
                    break;
                }
                if (str_starts_with($errKey, 'paypal_')) {
                    $activeTab = 'paypal';
                    break;
                }
                if (str_starts_with($errKey, 'bank_')) {
                    $activeTab = 'bank';
                    break;
                }
            }
            return $this->render($values, $errors, [], 422, $activeTab);
        }

        $uid = (int) ($this->user($r)['id'] ?? 0) ?: null;
        $before = PaymentSecret::redactMap(array_intersect_key($s->all(), array_flip(self::KEYS)));
        foreach ($clean as $k => $v) {
            $s->set($k, (string) $v, $uid);
        }
        $this->audit($r, 'payment_settings_update', 'system_settings', null, $before, PaymentSecret::redactMap($clean));

        // Re-read after save for readiness notes.
        $cfg = new PaymentGatewayConfig($this->db());
        $notes = [];
        if (($clean['paypal_enabled'] ?? $s->get('paypal_enabled', '0')) === '1' && !$cfg->paypalConfigured()) {
            $notes[] = 'PayPal is enabled but missing client ID/secret — it will stay hidden from users until configured.';
        }
        if (($clean['stripe_enabled'] ?? $s->get('stripe_enabled', '0')) === '1' && !$cfg->stripeConfigured()) {
            $notes[] = 'Stripe is enabled but missing keys — it will stay hidden from users until configured.';
        }
        if (($clean['bank_transfer_enabled'] ?? $s->get('bank_transfer_enabled', '0')) === '1' && !$cfg->bankConfigured()) {
            $notes[] = 'Bank transfer is enabled but no active bank accounts exist — add one on the Bank tab.';
        }
        $msg = 'Payment settings saved.';
        if ($notes) {
            $msg .= ' ' . implode(' ', $notes);
        }
        return $this->redirect($r, $this->paymentsUrl($activeTab), $msg);
    }

    public function storeBank(Request $r, array $p = []): Response
    {
        $svc = new BankAccountService($this->db());
        $raw = $this->bankFormData($r);
        $result = $svc->create($raw);
        if (!$result['ok']) {
            return $this->render(
                $this->currentValues(),
                [],
                $result['errors'] ?? ['_form' => $result['error'] ?? 'Could not save bank account.'],
                422,
                'bank',
                $result['data'] ?? $raw,
                null
            );
        }
        $this->audit($r, 'bank_account_create', 'bank_accounts', (int) $result['id'], null, [
            'title' => $result['data']['title'] ?? null,
            'account_type' => $result['data']['account_type'] ?? null,
        ]);
        return $this->redirect($r, $this->paymentsUrl('bank'), 'Bank account added.');
    }

    public function updateBank(Request $r, array $p): Response
    {
        $id = (int) ($p['id'] ?? 0);
        $svc = new BankAccountService($this->db());
        $existing = $svc->find($id);
        if ($existing === null) {
            return $this->redirect($r, $this->paymentsUrl('bank'), 'Bank account not found.', 'danger');
        }
        $raw = $this->bankFormData($r);
        $result = $svc->update($id, $raw);
        if (!$result['ok']) {
            return $this->render(
                $this->currentValues(),
                [],
                $result['errors'] ?? ['_form' => $result['error'] ?? 'Could not update bank account.'],
                422,
                'bank',
                $result['data'] ?? $raw,
                $id
            );
        }
        $this->audit($r, 'bank_account_update', 'bank_accounts', $id, [
            'title' => $existing['title'] ?? null,
            'enabled' => $existing['enabled'] ?? null,
        ], [
            'title' => $result['data']['title'] ?? null,
            'enabled' => $result['data']['enabled'] ?? null,
        ]);
        return $this->redirect($r, $this->paymentsUrl('bank'), 'Bank account updated.');
    }

    public function destroyBank(Request $r, array $p): Response
    {
        $id = (int) ($p['id'] ?? 0);
        $svc = new BankAccountService($this->db());
        $existing = $svc->find($id);
        if ($existing === null) {
            return $this->redirect($r, $this->paymentsUrl('bank'), 'Bank account not found.', 'danger');
        }
        $svc->delete($id);
        $this->audit($r, 'bank_account_delete', 'bank_accounts', $id, [
            'title' => $existing['title'] ?? null,
        ], null);
        return $this->redirect($r, $this->paymentsUrl('bank'), 'Bank account removed.');
    }

    /**
     * @param array<string,string> $values
     * @param array<string,string> $errors
     * @param array<string,string> $bankErrors
     * @param array<string,mixed>|null $bankValues
     */
    private function render(
        array $values,
        array $errors,
        array $bankErrors,
        int $status,
        string $activeTab,
        ?array $bankValues = null,
        ?int $editingBankId = null,
    ): Response {
        $s = new SettingsService($this->db());
        $cfg = new PaymentGatewayConfig($this->db());
        $banks = new BankAccountService($this->db());
        $base = $cfg->publicBaseUrl();
        return $this->view('settings/payments', [
            'title' => 'Payments',
            'values' => $values,
            'errors' => $errors,
            'bankErrors' => $bankErrors,
            'bankValues' => $bankValues ?? [
                'account_type' => 'international',
                'title' => '',
                'account_number' => '',
                'iban' => '',
                'bank_name' => '',
                'enabled' => 1,
                'sort_order' => 0,
            ],
            'editingBankId' => $editingBankId,
            'bankAccounts' => $banks->all(),
            'activeTab' => $activeTab,
            'paypalSecretSet' => PaymentSecret::decode((string) $s->get('paypal_client_secret', '')) !== '',
            'stripeSecretSet' => PaymentSecret::decode((string) $s->get('stripe_secret_key', '')) !== '',
            'stripeWebhookSet' => PaymentSecret::decode((string) $s->get('stripe_webhook_secret', '')) !== '',
            'paypalReady' => $cfg->paypalEnabled(),
            'stripeReady' => $cfg->stripeEnabled(),
            'bankReady' => $cfg->bankEnabled(),
            'webhookUrl' => $base !== '' ? $base . '/webhooks/stripe' : '',
            'appUrlSet' => $base !== '',
        ], $status);
    }

    private function tabFromRequest(Request $r, bool $fromPost): string
    {
        $raw = $fromPost
            ? ($r->post['active_tab'] ?? null)
            : ($r->query['tab'] ?? null);
        $tab = is_string($raw) ? $raw : 'paypal';
        return in_array($tab, ['paypal', 'stripe', 'bank'], true) ? $tab : 'paypal';
    }

    private function paymentsUrl(string $tab): string
    {
        return $tab === 'paypal' ? '/settings/payments' : '/settings/payments?tab=' . rawurlencode($tab);
    }

    /** @return array<string,mixed> */
    private function bankFormData(Request $r): array
    {
        return [
            'account_type' => (string) ($r->post['account_type'] ?? ''),
            'title' => (string) ($r->post['title'] ?? ''),
            'account_number' => (string) ($r->post['account_number'] ?? ''),
            'iban' => (string) ($r->post['iban'] ?? ''),
            'bank_name' => (string) ($r->post['bank_name'] ?? ''),
            'enabled' => !empty($r->post['enabled']) ? 1 : 0,
            'sort_order' => (string) ($r->post['sort_order'] ?? '0'),
        ];
    }

    /** @return array<string,string> */
    private function currentValues(): array
    {
        $s = new SettingsService($this->db());
        $defaults = [
            'paypal_enabled' => '0',
            'paypal_mode' => 'sandbox',
            'paypal_client_id' => '',
            'paypal_client_secret' => '',
            'stripe_enabled' => '0',
            'stripe_publishable_key' => '',
            'stripe_secret_key' => '',
            'stripe_webhook_secret' => '',
            'bank_transfer_enabled' => '0',
        ];
        $values = [];
        foreach (self::KEYS as $k) {
            if ((SettingsService::SCHEMA[$k][1] ?? '') === 'secret') {
                $values[$k] = '';
                continue;
            }
            $values[$k] = (string) ($s->get($k, $defaults[$k] ?? '') ?? ($defaults[$k] ?? ''));
        }
        return $values;
    }
}
