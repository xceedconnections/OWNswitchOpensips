<?php

declare(strict_types=1);

namespace Ownswitch\Controllers;

use Ownswitch\Http\Request;
use Ownswitch\Http\Response;
use Ownswitch\Services\Payments\PaymentGatewayConfig;
use Ownswitch\Services\Payments\PaymentSecret;
use Ownswitch\Services\Settings\SettingsService;

/** Settings → Payments: enable/configure PayPal and Stripe for customer top-ups. */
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
    ];

    public function edit(Request $r, array $p = []): Response
    {
        return $this->render($this->currentValues(), [], 200, $this->tabFromRequest($r, false));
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
            }
            return $this->render($values, $errors, 422, $activeTab);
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
        $msg = 'Payment settings saved.';
        if ($notes) {
            $msg .= ' ' . implode(' ', $notes);
        }
        $redirect = '/settings/payments';
        if ($activeTab !== 'paypal') {
            $redirect .= '?tab=' . rawurlencode($activeTab);
        }
        return $this->redirect($r, $redirect, $msg);
    }

    /**
     * @param array<string,string> $values
     * @param array<string,string> $errors
     */
    private function render(array $values, array $errors, int $status, string $activeTab): Response
    {
        $s = new SettingsService($this->db());
        $cfg = new PaymentGatewayConfig($this->db());
        $base = $cfg->publicBaseUrl();
        return $this->view('settings/payments', [
            'title' => 'Payments',
            'values' => $values,
            'errors' => $errors,
            'activeTab' => $activeTab,
            'paypalSecretSet' => PaymentSecret::decode((string) $s->get('paypal_client_secret', '')) !== '',
            'stripeSecretSet' => PaymentSecret::decode((string) $s->get('stripe_secret_key', '')) !== '',
            'stripeWebhookSet' => PaymentSecret::decode((string) $s->get('stripe_webhook_secret', '')) !== '',
            'paypalReady' => $cfg->paypalEnabled(),
            'stripeReady' => $cfg->stripeEnabled(),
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
        return in_array($tab, ['paypal', 'stripe'], true) ? $tab : 'paypal';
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
