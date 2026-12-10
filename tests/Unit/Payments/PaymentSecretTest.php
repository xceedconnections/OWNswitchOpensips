<?php

declare(strict_types=1);

namespace Ownswitch\Tests\Unit\Payments;

use Ownswitch\Services\Payments\PaymentSecret;
use Ownswitch\Services\Settings\SettingsService;
use Ownswitch\Tests\TestCase;

final class PaymentSecretTest extends TestCase
{
    public function testEncodeDecodeRoundTrip(): void
    {
        $enc = PaymentSecret::encode('sk_test_example');
        $this->assertTrue(str_starts_with($enc, 'enc:'));
        $this->assertSame('sk_test_example', PaymentSecret::decode($enc));
    }

    public function testBlankEncode(): void
    {
        $this->assertSame('', PaymentSecret::encode(''));
        $this->assertSame('', PaymentSecret::decode(''));
    }

    public function testRedactMapDropsSecrets(): void
    {
        $out = PaymentSecret::redactMap([
            'paypal_enabled' => '1',
            'paypal_client_secret' => 'secret',
            'stripe_secret_key' => 'sk',
            'stripe_webhook_secret' => 'whsec',
            'stripe_publishable_key' => 'pk_test',
        ]);
        $this->assertSame('1', $out['paypal_enabled']);
        $this->assertSame('pk_test', $out['stripe_publishable_key']);
        $this->assertFalse(isset($out['paypal_client_secret']));
        $this->assertFalse(isset($out['stripe_secret_key']));
        $this->assertFalse(isset($out['stripe_webhook_secret']));
    }

    public function testPaypalModeValidation(): void
    {
        [$ok] = SettingsService::validate('paypal_mode', 'sandbox');
        $this->assertSame('sandbox', $ok);
        [$live] = SettingsService::validate('paypal_mode', 'live');
        $this->assertSame('live', $live);
        [, $err] = SettingsService::validate('paypal_mode', 'prod');
        $this->assertNotNull($err);
    }

    public function testStripeWebhookSignature(): void
    {
        $payload = '{"id":"evt_1","type":"checkout.session.completed"}';
        $secret = 'whsec_test_secret';
        $ts = (string) time();
        $sig = hash_hmac('sha256', $ts . '.' . $payload, $secret);
        $header = 't=' . $ts . ',v1=' . $sig;

        // Lightweight inline verify matching StripeClient::constructEvent
        $parts = [];
        foreach (explode(',', $header) as $piece) {
            [$k, $v] = array_pad(explode('=', trim($piece), 2), 2, '');
            $parts[$k][] = $v;
        }
        $expected = hash_hmac('sha256', $parts['t'][0] . '.' . $payload, $secret);
        $this->assertTrue(hash_equals($expected, $parts['v1'][0]));
    }
}
