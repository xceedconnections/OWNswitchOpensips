<?php

declare(strict_types=1);

namespace Ownswitch\Controllers;

use Ownswitch\Http\Request;
use Ownswitch\Http\Response;
use Ownswitch\Repositories\CustomerRepository;
use Ownswitch\Services\Billing\LedgerService;
use Ownswitch\Services\Payments\BankAccountService;
use Ownswitch\Services\Payments\OnlinePaymentService;
use Ownswitch\Services\Payments\PaymentGatewayConfig;

/** Customer self-service Add funds via PayPal / Stripe. */
final class OnlinePaymentController extends BaseController
{
    public function form(Request $r, array $p = []): Response
    {
        return $this->renderForm($r, ['amount' => '', 'provider' => ''], [], 200);
    }

    public function start(Request $r, array $p = []): Response
    {
        $scope = $this->scope($r);
        $amount = trim((string) ($r->post['amount'] ?? ''));
        $provider = strtolower(trim((string) ($r->post['provider'] ?? '')));
        $values = ['amount' => $amount, 'provider' => $provider];

        if ($scope->customerId === null) {
            return $this->renderForm($r, $values, ['Your account is not linked to a customer.'], 403);
        }
        $cust = (new CustomerRepository($this->db()))->find($scope->customerId, $scope);
        if ($cust === null) {
            return $this->renderForm($r, $values, ['Customer account not found.'], 403);
        }

        $cfg = new PaymentGatewayConfig($this->db());
        $enabled = $cfg->enabledProviders();
        if ($enabled === []) {
            return $this->renderForm($r, $values, ['Online payments are not available. Contact your administrator.'], 422);
        }
        if (!in_array($provider, $enabled, true)) {
            return $this->renderForm($r, $values, ['Select an available payment method.'], 422);
        }

        $user = $this->user($r);
        try {
            $started = (new OnlinePaymentService($this->db()))->start($provider, $amount, [
                'customer_id' => (int) $cust['id'],
                'reseller_id' => $cust['reseller_id'] !== null ? (int) $cust['reseller_id'] : null,
                'currency' => (string) $cust['currency'],
                'user_id' => (int) ($user['id'] ?? 0) ?: null,
                'email' => (string) ($user['email'] ?? $cust['email_address'] ?? $cust['contact_email'] ?? ''),
            ]);
        } catch (\DomainException $e) {
            return $this->renderForm($r, $values, [$e->getMessage()], 422);
        } catch (\Throwable $e) {
            error_log('[ownswitch] online payment start: ' . $e->getMessage());
            return $this->renderForm($r, $values, ['Could not start payment. Please try again or contact support.'], 500);
        }

        $this->audit($r, 'online_payment_start', 'online_payment_intents', $started['intent_id'], null, [
            'provider' => $provider,
            'amount' => $amount,
            'provider_ref' => $started['provider_ref'],
        ]);
        return Response::redirect($started['redirect_url']);
    }

    public function paypalReturn(Request $r, array $p = []): Response
    {
        $orderId = trim((string) ($r->query('token') ?? ''));
        if ($orderId === '') {
            return $this->redirect($r, '/payments/add-funds', 'PayPal did not return an order reference.', 'danger');
        }
        $scope = $this->scope($r);
        $svc = new OnlinePaymentService($this->db());
        $intent = $svc->findByProviderRef('paypal', $orderId);
        if ($intent === null || (int) $intent['customer_id'] !== (int) $scope->customerId) {
            return $this->redirect($r, '/payments/add-funds', 'PayPal payment not found for this account.', 'danger');
        }
        try {
            $done = $svc->completePayPal($orderId);
        } catch (\DomainException $e) {
            return $this->redirect($r, '/payments/add-funds', $e->getMessage(), 'danger');
        } catch (\Throwable $e) {
            error_log('[ownswitch] paypal return: ' . $e->getMessage());
            return $this->redirect($r, '/payments/add-funds', 'Could not confirm PayPal payment. If you were charged, contact support.', 'danger');
        }
        $this->audit($r, 'online_payment_complete', 'online_payment_intents', (int) $done['id'], null, [
            'provider' => 'paypal',
            'amount' => $done['amount'],
            'ledger_entry_id' => $done['ledger_entry_id'] ?? null,
        ]);
        return $this->redirect(
            $r,
            '/payments',
            'Payment received: ' . fmt_money((string) $done['amount'], 2) . ' ' . $done['currency'] . ' added to your balance.'
        );
    }

    public function paypalCancel(Request $r, array $p = []): Response
    {
        $orderId = trim((string) ($r->query('token') ?? ''));
        if ($orderId !== '') {
            (new OnlinePaymentService($this->db()))->markCancelled('paypal', $orderId);
        }
        return $this->redirect($r, '/payments/add-funds', 'PayPal payment was cancelled.', 'warning');
    }

    public function stripeReturn(Request $r, array $p = []): Response
    {
        $sessionId = trim((string) ($r->query('session_id') ?? ''));
        if ($sessionId === '' || !str_starts_with($sessionId, 'cs_')) {
            return $this->redirect($r, '/payments/add-funds', 'Stripe did not return a session reference.', 'danger');
        }
        $scope = $this->scope($r);
        $svc = new OnlinePaymentService($this->db());
        try {
            $done = $svc->completeStripeSession($sessionId);
        } catch (\DomainException $e) {
            return $this->redirect($r, '/payments/add-funds', $e->getMessage(), 'danger');
        } catch (\Throwable $e) {
            error_log('[ownswitch] stripe return: ' . $e->getMessage());
            return $this->redirect($r, '/payments/add-funds', 'Could not confirm Stripe payment. If you were charged, contact support.', 'danger');
        }
        if ($scope->customerId !== null && (int) $done['customer_id'] !== (int) $scope->customerId) {
            return $this->redirect($r, '/payments/add-funds', 'Stripe payment not found for this account.', 'danger');
        }
        $this->audit($r, 'online_payment_complete', 'online_payment_intents', (int) $done['id'], null, [
            'provider' => 'stripe',
            'amount' => $done['amount'],
            'ledger_entry_id' => $done['ledger_entry_id'] ?? null,
        ]);
        return $this->redirect(
            $r,
            '/payments',
            'Payment received: ' . fmt_money((string) $done['amount'], 2) . ' ' . $done['currency'] . ' added to your balance.'
        );
    }

    /**
     * @param array<string,string> $values
     * @param list<string> $errors
     */
    private function renderForm(Request $r, array $values, array $errors, int $status): Response
    {
        $scope = $this->scope($r);
        $cfg = new PaymentGatewayConfig($this->db());
        $providers = $cfg->enabledProviders();
        $balance = null;
        $currency = null;
        $cid = $scope->customerId;
        if ($cid !== null) {
            try {
                $balance = (new LedgerService($this->db()))->balance($cid);
                $cust = (new CustomerRepository($this->db()))->find($cid, $scope);
                $currency = $cust['currency'] ?? null;
            } catch (\Throwable $e) {
                error_log('[ownswitch] add funds page: ' . $e->getMessage());
            }
        }
        if (!empty($r->query('cancelled'))) {
            $errors[] = 'Payment was cancelled.';
        }
        $bankReady = $cfg->bankEnabled();
        $bankAccounts = $bankReady ? (new BankAccountService($this->db()))->enabled() : [];
        return $this->view('payments/add_funds', [
            'title' => 'Add funds',
            'values' => $values,
            'errors' => array_values(array_unique($errors)),
            'providers' => $providers,
            'balance' => $balance,
            'currency' => $currency,
            'hasCustomer' => $cid !== null,
            'paypalReady' => in_array('paypal', $providers, true),
            'stripeReady' => in_array('stripe', $providers, true),
            'bankReady' => $bankReady,
            'bankAccounts' => $bankAccounts,
        ], $status);
    }
}
