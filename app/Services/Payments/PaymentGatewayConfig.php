<?php

declare(strict_types=1);

namespace Ownswitch\Services\Payments;

use Ownswitch\Services\Settings\SettingsService;
use PDO;

/** Read PayPal / Stripe / bank enablement + credentials from system_settings. Never log secrets. */
final class PaymentGatewayConfig
{
    public const PROVIDERS = ['paypal', 'stripe'];

    public function __construct(private PDO $pdo, private ?SettingsService $settings = null)
    {
        $this->settings ??= new SettingsService($pdo);
    }

    public function paypalEnabled(): bool
    {
        return $this->settings->bool('paypal_enabled') && $this->paypalConfigured();
    }

    public function stripeEnabled(): bool
    {
        return $this->settings->bool('stripe_enabled') && $this->stripeConfigured();
    }

    /** Manual bank transfer shown when enabled and at least one bank account is active. */
    public function bankEnabled(): bool
    {
        return $this->settings->bool('bank_transfer_enabled') && $this->bankConfigured();
    }

    public function bankConfigured(): bool
    {
        return (new BankAccountService($this->pdo))->countEnabled() > 0;
    }

    /** @return list<string> */
    public function enabledProviders(): array
    {
        $out = [];
        if ($this->paypalEnabled()) {
            $out[] = 'paypal';
        }
        if ($this->stripeEnabled()) {
            $out[] = 'stripe';
        }
        return $out;
    }

    public function paypalConfigured(): bool
    {
        return trim((string) $this->settings->get('paypal_client_id', '')) !== ''
            && $this->paypalClientSecret() !== '';
    }

    public function stripeConfigured(): bool
    {
        return trim((string) $this->settings->get('stripe_publishable_key', '')) !== ''
            && $this->stripeSecretKey() !== '';
    }

    public function paypalMode(): string
    {
        $m = strtolower(trim((string) $this->settings->get('paypal_mode', 'sandbox')));
        return $m === 'live' ? 'live' : 'sandbox';
    }

    public function paypalClientId(): string
    {
        return trim((string) $this->settings->get('paypal_client_id', ''));
    }

    public function paypalClientSecret(): string
    {
        return PaymentSecret::decode((string) $this->settings->get('paypal_client_secret', ''));
    }

    public function paypalApiBase(): string
    {
        return $this->paypalMode() === 'live'
            ? 'https://api-m.paypal.com'
            : 'https://api-m.sandbox.paypal.com';
    }

    public function stripePublishableKey(): string
    {
        return trim((string) $this->settings->get('stripe_publishable_key', ''));
    }

    public function stripeSecretKey(): string
    {
        return PaymentSecret::decode((string) $this->settings->get('stripe_secret_key', ''));
    }

    public function stripeWebhookSecret(): string
    {
        return PaymentSecret::decode((string) $this->settings->get('stripe_webhook_secret', ''));
    }

    /** Absolute public base URL for gateway return / webhook URLs. */
    public function publicBaseUrl(): string
    {
        $base = rtrim((string) \Ownswitch\Support\Env::get('APP_URL', ''), '/');
        if ($base !== '') {
            return $base;
        }
        $req = \Ownswitch\App::request();
        if ($req !== null) {
            $https = (!empty($req->server['HTTPS']) && $req->server['HTTPS'] !== 'off')
                || ((string) ($req->server['SERVER_PORT'] ?? '') === '443');
            $host = (string) ($req->server['HTTP_HOST'] ?? $req->server['SERVER_NAME'] ?? 'localhost');
            return ($https ? 'https' : 'http') . '://' . $host . $req->basePath;
        }
        return '';
    }
}
