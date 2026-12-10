<?php

declare(strict_types=1);

namespace Ownswitch\Services\Payments;

use Ownswitch\Services\Billing\LedgerService;
use Ownswitch\Services\Billing\RatingService;
use PDO;

/**
 * Create online top-up intents and credit the ledger after successful PayPal/Stripe payment.
 * Idempotent on provider_ref / idempotency_key — safe for return URL + webhook races.
 */
final class OnlinePaymentService
{
    public function __construct(private PDO $pdo)
    {
    }

    /**
     * @param array{customer_id:int,reseller_id:?int,currency:string,user_id:?int,email?:string} $customer
     * @return array{redirect_url:string,intent_id:int,provider_ref:string}
     */
    public function start(string $provider, string $amount, array $customer): array
    {
        $provider = strtolower($provider);
        if (!in_array($provider, PaymentGatewayConfig::PROVIDERS, true)) {
            throw new \DomainException('Unknown payment method.');
        }
        $cfg = new PaymentGatewayConfig($this->pdo);
        if ($provider === 'paypal' && !$cfg->paypalEnabled()) {
            throw new \DomainException('PayPal is not available.');
        }
        if ($provider === 'stripe' && !$cfg->stripeEnabled()) {
            throw new \DomainException('Stripe is not available.');
        }

        $amount = RatingService::round($amount, 6);
        if (!preg_match('/^\d+(\.\d{1,6})?$/', $amount) || bccomp($amount, '0', 6) <= 0) {
            throw new \DomainException('Amount must be a positive decimal.');
        }
        if (bccomp($amount, '1', 6) < 0) {
            throw new \DomainException('Minimum top-up is 1.00.');
        }
        if (bccomp($amount, '100000', 6) > 0) {
            throw new \DomainException('Amount is too large.');
        }

        $currency = strtoupper((string) $customer['currency']);
        if (!preg_match('/^[A-Z]{3}$/', $currency)) {
            throw new \DomainException('Invalid account currency.');
        }

        $nonce = bin2hex(random_bytes(12));
        $idem = "online:{$provider}:{$customer['customer_id']}:{$nonce}";
        $this->pdo->prepare(
            'INSERT INTO online_payment_intents (customer_id, user_id, provider, amount, currency, status, idempotency_key)
             VALUES (?,?,?,?,?,?,?)'
        )->execute([
            (int) $customer['customer_id'],
            $customer['user_id'],
            $provider,
            $amount,
            $currency,
            'pending',
            $idem,
        ]);
        $intentId = (int) $this->pdo->lastInsertId();
        $base = $cfg->publicBaseUrl();
        if ($base === '') {
            throw new \DomainException('APP_URL is not configured; cannot start online payment.');
        }

        try {
            if ($provider === 'paypal') {
                $client = new PayPalClient($cfg);
                $order = $client->createOrder(
                    $amount,
                    $currency,
                    $base . '/payments/online/paypal/return',
                    $base . '/payments/online/paypal/cancel',
                    $idem
                );
                $this->setProviderRef($intentId, $order['id']);
                return ['redirect_url' => $order['approve_url'], 'intent_id' => $intentId, 'provider_ref' => $order['id']];
            }

            $client = new StripeClient($cfg);
            $session = $client->createCheckoutSession(
                $amount,
                $currency,
                $base . '/payments/online/stripe/return?session_id={CHECKOUT_SESSION_ID}',
                $base . '/payments/add-funds?cancelled=1',
                $idem,
                (string) ($customer['email'] ?? '')
            );
            $this->setProviderRef($intentId, $session['id']);
            return ['redirect_url' => $session['url'], 'intent_id' => $intentId, 'provider_ref' => $session['id']];
        } catch (\Throwable $e) {
            $this->pdo->prepare("UPDATE online_payment_intents SET status = 'failed' WHERE id = ? AND status = 'pending'")
                ->execute([$intentId]);
            throw $e;
        }
    }

    /** Capture / verify PayPal order and credit balance. */
    public function completePayPal(string $orderId): array
    {
        $intent = $this->findByProviderRef('paypal', $orderId);
        if ($intent === null) {
            throw new \DomainException('Payment not found.');
        }
        if ((string) $intent['status'] === 'completed') {
            return $intent;
        }

        $cfg = new PaymentGatewayConfig($this->pdo);
        $client = new PayPalClient($cfg);
        $captured = $client->captureOrder($orderId);
        $status = strtoupper((string) ($captured['status'] ?? ''));
        if ($status !== 'COMPLETED') {
            // Some captures nest status under purchase_units
            $unitStatus = strtoupper((string) ($captured['purchase_units'][0]['payments']['captures'][0]['status'] ?? ''));
            if ($unitStatus !== 'COMPLETED') {
                throw new \DomainException('PayPal payment was not completed.');
            }
        }
        $paid = (string) ($captured['purchase_units'][0]['payments']['captures'][0]['amount']['value']
            ?? $intent['amount']);
        $paidCur = strtoupper((string) ($captured['purchase_units'][0]['payments']['captures'][0]['amount']['currency_code']
            ?? $intent['currency']));
        $this->assertAmountMatches($intent, $paid, $paidCur);
        return $this->credit($intent, $orderId, ['paypal_capture' => true]);
    }

    /** Verify Stripe Checkout session and credit balance. */
    public function completeStripeSession(string $sessionId): array
    {
        $cfg = new PaymentGatewayConfig($this->pdo);
        $client = new StripeClient($cfg);
        $session = $client->retrieveCheckoutSession($sessionId);
        $intent = $this->resolveStripeIntent($session, $sessionId);
        if ((string) $intent['status'] === 'completed') {
            return $intent;
        }
        $payStatus = (string) ($session['payment_status'] ?? '');
        if ($payStatus !== 'paid') {
            throw new \DomainException('Stripe payment is not paid yet.');
        }
        $paidCents = (string) ($session['amount_total'] ?? '');
        $paidCur = strtoupper((string) ($session['currency'] ?? $intent['currency']));
        if ($paidCents !== '' && ctype_digit($paidCents)) {
            $paid = $this->fromMinorUnits($paidCents, $paidCur);
            $this->assertAmountMatches($intent, $paid, $paidCur);
        }
        return $this->credit($intent, $sessionId, ['stripe_session' => true]);
    }

    /** Handle Stripe webhook event (checkout.session.completed). */
    public function handleStripeEvent(array $event): void
    {
        $type = (string) ($event['type'] ?? '');
        if ($type !== 'checkout.session.completed') {
            return;
        }
        $session = $event['data']['object'] ?? null;
        if (!is_array($session)) {
            return;
        }
        $sessionId = (string) ($session['id'] ?? '');
        if ($sessionId === '') {
            return;
        }
        if ((string) ($session['payment_status'] ?? '') !== 'paid') {
            return;
        }
        try {
            $this->completeStripeSession($sessionId);
        } catch (\DomainException $e) {
            error_log('[ownswitch] stripe webhook credit: ' . $e->getMessage());
        }
    }

    public function markCancelled(string $provider, string $providerRef): void
    {
        $this->pdo->prepare(
            "UPDATE online_payment_intents SET status = 'cancelled' WHERE provider = ? AND provider_ref = ? AND status = 'pending'"
        )->execute([$provider, $providerRef]);
    }

    /** @return array<string,mixed>|null */
    public function findByProviderRef(string $provider, string $providerRef): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM online_payment_intents WHERE provider = ? AND provider_ref = ? LIMIT 1');
        $st->execute([$provider, $providerRef]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    private function setProviderRef(int $intentId, string $ref): void
    {
        $this->pdo->prepare('UPDATE online_payment_intents SET provider_ref = ? WHERE id = ?')->execute([$ref, $intentId]);
    }

    /**
     * @param array<string,mixed> $session
     * @return array<string,mixed>
     */
    private function resolveStripeIntent(array $session, string $sessionId): array
    {
        $intent = $this->findByProviderRef('stripe', $sessionId);
        if ($intent !== null) {
            return $intent;
        }
        $key = (string) ($session['client_reference_id'] ?? $session['metadata']['intent_key'] ?? '');
        if ($key !== '') {
            $st = $this->pdo->prepare('SELECT * FROM online_payment_intents WHERE idempotency_key = ? LIMIT 1');
            $st->execute([$key]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if (is_array($row)) {
                if (empty($row['provider_ref'])) {
                    $this->setProviderRef((int) $row['id'], $sessionId);
                    $row['provider_ref'] = $sessionId;
                }
                return $row;
            }
        }
        throw new \DomainException('Payment not found.');
    }

    /**
     * @param array<string,mixed> $intent
     * @param array<string,mixed> $meta
     * @return array<string,mixed>
     */
    private function credit(array $intent, string $providerRef, array $meta): array
    {
        $ledger = new LedgerService($this->pdo);
        $result = $ledger->tx(function () use ($intent, $providerRef, $meta, $ledger): array {
            $st = $this->pdo->prepare('SELECT * FROM online_payment_intents WHERE id = ? FOR UPDATE');
            $st->execute([(int) $intent['id']]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row)) {
                throw new \DomainException('Payment not found.');
            }
            if ((string) $row['status'] === 'completed') {
                return $row;
            }
            if ((string) $row['status'] !== 'pending' && (string) $row['status'] !== 'failed') {
                // allow retry from cancelled only if somehow paid — keep strict
                if ((string) $row['status'] === 'cancelled') {
                    // payment succeeded after cancel click — still credit
                } else {
                    throw new \DomainException('Payment is not pending.');
                }
            }

            $custSt = $this->pdo->prepare('SELECT id, reseller_id, currency FROM customers WHERE id = ?');
            $custSt->execute([(int) $row['customer_id']]);
            $cust = $custSt->fetch(PDO::FETCH_ASSOC);
            if (!is_array($cust)) {
                throw new \DomainException('Customer not found.');
            }

            $amount = RatingService::round((string) $row['amount'], 6);
            $method = (string) $row['provider'];
            $entry = $ledger->post([
                'customer_id' => (int) $cust['id'],
                'reseller_id' => $cust['reseller_id'] !== null ? (int) $cust['reseller_id'] : null,
                'entry_type' => 'topup',
                'amount' => $amount,
                'currency' => (string) $row['currency'],
                'idempotency_key' => 'online_pay:' . $method . ':' . $providerRef,
                'source_system' => $method,
                'external_ref' => $providerRef,
                'description' => 'Online top-up via ' . $method,
                'created_by' => $row['user_id'] !== null ? (int) $row['user_id'] : null,
            ]);

            $paymentId = null;
            try {
                $this->pdo->prepare(
                    'INSERT INTO payments (customer_id, invoice_id, amount, method, reference, ledger_entry_id, created_by) VALUES (?,?,?,?,?,?,?)'
                )->execute([
                    (int) $cust['id'],
                    null,
                    $amount,
                    $method,
                    $providerRef,
                    $entry['id'],
                    $row['user_id'] !== null ? (int) $row['user_id'] : null,
                ]);
                $paymentId = (int) $this->pdo->lastInsertId();
            } catch (\Throwable) {
                $paymentId = null;
            }

            $this->pdo->prepare(
                "UPDATE online_payment_intents
                 SET status = 'completed', provider_ref = ?, ledger_entry_id = ?, payment_id = ?, meta_json = ?, completed_at = CURRENT_TIMESTAMP(3)
                 WHERE id = ?"
            )->execute([
                $providerRef,
                $entry['id'],
                $paymentId,
                json_encode($meta, JSON_UNESCAPED_UNICODE) ?: null,
                (int) $row['id'],
            ]);

            $row['status'] = 'completed';
            $row['ledger_entry_id'] = $entry['id'];
            $row['payment_id'] = $paymentId;
            $row['provider_ref'] = $providerRef;
            $row['duplicate'] = $entry['duplicate'];
            return $row;
        });

        return $result;
    }

    /** @param array<string,mixed> $intent */
    private function assertAmountMatches(array $intent, string $paid, string $paidCur): void
    {
        if (strtoupper($paidCur) !== strtoupper((string) $intent['currency'])) {
            throw new \DomainException('Payment currency mismatch.');
        }
        // Compare at 2 dp (gateway settlement precision)
        if (bccomp(bcadd($paid, '0', 2), bcadd((string) $intent['amount'], '0', 2), 2) !== 0) {
            throw new \DomainException('Payment amount mismatch.');
        }
    }

    private function fromMinorUnits(string $minor, string $currency): string
    {
        $cur = strtoupper($currency);
        $zeroDecimal = ['BIF', 'CLP', 'DJF', 'GNF', 'JPY', 'KMF', 'KRW', 'MGA', 'PYG', 'RWF', 'UGX', 'VND', 'VUV', 'XAF', 'XOF', 'XPF'];
        if (in_array($cur, $zeroDecimal, true)) {
            return bcadd($minor, '0', 0);
        }
        return bcdiv($minor, '100', 2);
    }
}
