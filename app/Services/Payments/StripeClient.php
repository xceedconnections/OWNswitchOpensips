<?php

declare(strict_types=1);

namespace Ownswitch\Services\Payments;

/** Stripe Checkout + webhook helpers via raw HTTP (no SDK). */
final class StripeClient
{
    public function __construct(
        private PaymentGatewayConfig $config,
        private HttpJsonClient $http = new HttpJsonClient(),
    ) {
    }

    /**
     * @return array{id:string,url:string}
     */
    public function createCheckoutSession(
        string $amount,
        string $currency,
        string $successUrl,
        string $cancelUrl,
        string $clientReferenceId,
        string $customerEmail = '',
    ): array {
        $cents = $this->toMinorUnits($amount, $currency);
        $fields = [
            'mode' => 'payment',
            'success_url' => $successUrl,
            'cancel_url' => $cancelUrl,
            'client_reference_id' => $clientReferenceId,
            'line_items[0][quantity]' => '1',
            'line_items[0][price_data][currency]' => strtolower($currency),
            'line_items[0][price_data][unit_amount]' => (string) $cents,
            'line_items[0][price_data][product_data][name]' => 'Account top-up',
            'metadata[intent_key]' => $clientReferenceId,
        ];
        if ($customerEmail !== '' && filter_var($customerEmail, FILTER_VALIDATE_EMAIL)) {
            $fields['customer_email'] = $customerEmail;
        }
        $resp = $this->api('POST', '/v1/checkout/sessions', $fields);
        $id = (string) ($resp['id'] ?? '');
        $url = (string) ($resp['url'] ?? '');
        if ($id === '' || $url === '') {
            throw new \RuntimeException('Stripe did not return a Checkout Session.');
        }
        return ['id' => $id, 'url' => $url];
    }

    /** @return array<string,mixed> */
    public function retrieveCheckoutSession(string $sessionId): array
    {
        return $this->api('GET', '/v1/checkout/sessions/' . rawurlencode($sessionId));
    }

    /**
     * Verify Stripe-Signature header. Returns event payload or throws.
     *
     * @return array<string,mixed>
     */
    public function constructEvent(string $payload, string $sigHeader): array
    {
        $secret = $this->config->stripeWebhookSecret();
        if ($secret === '') {
            throw new \RuntimeException('Stripe webhook secret is not configured.');
        }
        $parts = [];
        foreach (explode(',', $sigHeader) as $piece) {
            [$k, $v] = array_pad(explode('=', trim($piece), 2), 2, '');
            $parts[$k][] = $v;
        }
        $timestamp = (string) (($parts['t'][0] ?? ''));
        $signatures = $parts['v1'] ?? [];
        if ($timestamp === '' || $signatures === []) {
            throw new \RuntimeException('Invalid Stripe signature header.');
        }
        if (abs(time() - (int) $timestamp) > 300) {
            throw new \RuntimeException('Stripe webhook timestamp too old.');
        }
        $signed = $timestamp . '.' . $payload;
        $expected = hash_hmac('sha256', $signed, $secret);
        $ok = false;
        foreach ($signatures as $sig) {
            if (hash_equals($expected, (string) $sig)) {
                $ok = true;
                break;
            }
        }
        if (!$ok) {
            throw new \RuntimeException('Stripe webhook signature mismatch.');
        }
        $event = json_decode($payload, true);
        if (!is_array($event)) {
            throw new \RuntimeException('Invalid Stripe event JSON.');
        }
        return $event;
    }

    /** Zero-decimal currencies per Stripe (subset commonly used). */
    private function toMinorUnits(string $amount, string $currency): int
    {
        $cur = strtoupper($currency);
        $zeroDecimal = ['BIF', 'CLP', 'DJF', 'GNF', 'JPY', 'KMF', 'KRW', 'MGA', 'PYG', 'RWF', 'UGX', 'VND', 'VUV', 'XAF', 'XOF', 'XPF'];
        if (in_array($cur, $zeroDecimal, true)) {
            return (int) bcadd($amount, '0', 0);
        }
        return (int) bcmul(bcadd($amount, '0', 2), '100', 0);
    }

    /** @param array<string,string>|null $form */
    private function api(string $method, string $path, ?array $form = null): array
    {
        $key = $this->config->stripeSecretKey();
        if ($key === '') {
            throw new \RuntimeException('Stripe is not configured.');
        }
        $headers = [
            'Authorization' => 'Bearer ' . $key,
            'Accept' => 'application/json',
        ];
        $body = null;
        if ($form !== null) {
            $headers['Content-Type'] = 'application/x-www-form-urlencoded';
            $body = http_build_query($form);
        }
        $resp = $this->http->request($method, 'https://api.stripe.com' . $path, $headers, $body);
        if ($resp['status'] < 200 || $resp['status'] >= 300 || !is_array($resp['json'])) {
            error_log('[ownswitch] stripe api http=' . $resp['status']);
            throw new \RuntimeException('Stripe request failed.');
        }
        return $resp['json'];
    }
}
