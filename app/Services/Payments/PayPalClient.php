<?php

declare(strict_types=1);

namespace Ownswitch\Services\Payments;

/** PayPal Orders API v2 (sandbox/live) via raw HTTP. */
final class PayPalClient
{
    private ?string $accessToken = null;

    public function __construct(
        private PaymentGatewayConfig $config,
        private HttpJsonClient $http = new HttpJsonClient(),
    ) {
    }

    /**
     * @return array{id:string,approve_url:string}
     */
    public function createOrder(string $amount, string $currency, string $returnUrl, string $cancelUrl, string $customId): array
    {
        $payload = [
            'intent' => 'CAPTURE',
            'purchase_units' => [[
                'amount' => [
                    'currency_code' => strtoupper($currency),
                    'value' => $this->money($amount),
                ],
                'custom_id' => $customId,
                'description' => 'Account top-up',
            ]],
            'application_context' => [
                'return_url' => $returnUrl,
                'cancel_url' => $cancelUrl,
                'user_action' => 'PAY_NOW',
                'shipping_preference' => 'NO_SHIPPING',
            ],
        ];
        $resp = $this->api('POST', '/v2/checkout/orders', $payload);
        $id = (string) ($resp['id'] ?? '');
        if ($id === '') {
            throw new \RuntimeException('PayPal did not return an order id.');
        }
        $approve = '';
        foreach (($resp['links'] ?? []) as $link) {
            if (($link['rel'] ?? '') === 'approve' && !empty($link['href'])) {
                $approve = (string) $link['href'];
                break;
            }
        }
        if ($approve === '') {
            throw new \RuntimeException('PayPal did not return an approve URL.');
        }
        return ['id' => $id, 'approve_url' => $approve];
    }

    /** @return array<string,mixed> */
    public function captureOrder(string $orderId): array
    {
        return $this->api('POST', '/v2/checkout/orders/' . rawurlencode($orderId) . '/capture', new \stdClass());
    }

    /** @return array<string,mixed> */
    public function getOrder(string $orderId): array
    {
        return $this->api('GET', '/v2/checkout/orders/' . rawurlencode($orderId));
    }

    private function money(string $amount): string
    {
        return bcadd($amount, '0', 2);
    }

    /** @param array<string,mixed>|object|null $json */
    private function api(string $method, string $path, array|object|null $json = null): array
    {
        $token = $this->token();
        $headers = [
            'Authorization' => 'Bearer ' . $token,
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
        ];
        $body = $json === null ? null : json_encode($json, JSON_THROW_ON_ERROR);
        $resp = $this->http->request($method, $this->config->paypalApiBase() . $path, $headers, $body);
        if ($resp['status'] < 200 || $resp['status'] >= 300 || !is_array($resp['json'])) {
            error_log('[ownswitch] paypal api http=' . $resp['status']);
            throw new \RuntimeException('PayPal request failed.');
        }
        return $resp['json'];
    }

    private function token(): string
    {
        if ($this->accessToken !== null) {
            return $this->accessToken;
        }
        $id = $this->config->paypalClientId();
        $secret = $this->config->paypalClientSecret();
        if ($id === '' || $secret === '') {
            throw new \RuntimeException('PayPal is not configured.');
        }
        $headers = [
            'Authorization' => 'Basic ' . base64_encode($id . ':' . $secret),
            'Content-Type' => 'application/x-www-form-urlencoded',
            'Accept' => 'application/json',
        ];
        $resp = $this->http->request(
            'POST',
            $this->config->paypalApiBase() . '/v1/oauth2/token',
            $headers,
            'grant_type=client_credentials'
        );
        $token = (string) ($resp['json']['access_token'] ?? '');
        if ($token === '') {
            error_log('[ownswitch] paypal oauth http=' . $resp['status']);
            throw new \RuntimeException('PayPal authentication failed.');
        }
        $this->accessToken = $token;
        return $token;
    }
}
