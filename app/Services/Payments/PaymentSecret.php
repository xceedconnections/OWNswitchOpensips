<?php

declare(strict_types=1);

namespace Ownswitch\Services\Payments;

use Ownswitch\Support\Crypto;

/** Encrypt / decrypt payment gateway secrets stored in system_settings (same enc: pattern as SMTP). */
final class PaymentSecret
{
    public static function encode(string $plain): string
    {
        $plain = trim($plain);
        if ($plain === '') {
            return '';
        }
        try {
            return 'enc:' . Crypto::encrypt($plain);
        } catch (\Throwable) {
            return $plain;
        }
    }

    public static function decode(string $raw): string
    {
        $raw = (string) $raw;
        if ($raw === '') {
            return '';
        }
        if (str_starts_with($raw, 'enc:')) {
            try {
                return Crypto::decrypt(substr($raw, 4));
            } catch (\Throwable) {
                return '';
            }
        }
        return $raw;
    }

    /** Redact secrets before audit / logs. */
    public static function redactMap(array $data): array
    {
        foreach (['paypal_client_secret', 'stripe_secret_key', 'stripe_webhook_secret', 'smtp_password'] as $k) {
            unset($data[$k]);
        }
        foreach (array_keys($data) as $k) {
            if (is_string($k) && (str_contains($k, 'secret') || str_contains($k, 'password'))) {
                unset($data[$k]);
            }
        }
        return $data;
    }
}
