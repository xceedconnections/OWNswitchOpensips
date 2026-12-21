<?php

declare(strict_types=1);

namespace Ownswitch\Controllers;

use Ownswitch\Http\Request;
use Ownswitch\Http\Response;
use Ownswitch\Services\Billing\LedgerService;
use Ownswitch\Services\Did\DidCatalogService;

/** Customer DID shop and DID connection settings for users and admins. */
final class DidShopController extends BaseController
{
    public function countries(Request $r, array $p = []): Response
    {
        $svc = new DidCatalogService($this->db());
        $q = is_string($r->query('q')) ? trim((string) $r->query('q')) : '';
        $countries = $svc->shopCountries();
        if ($q !== '') {
            $needle = mb_strtolower($q);
            $countries = array_values(array_filter(
                $countries,
                static function (array $row) use ($needle): bool {
                    $name = mb_strtolower((string) $row['name']);
                    $dial = (string) ($row['dial_code'] ?? '');
                    return str_contains($name, $needle) || str_contains($dial, ltrim($needle, '+'));
                }
            ));
        }
        $balance = null;
        $scope = $this->scope($r);
        if ($scope->isCustomerRole() && $scope->customerId) {
            $balance = (new LedgerService($this->db()))->balance((int) $scope->customerId);
        }
        return $this->view('dids/shop', [
            'title' => 'Buy Number',
            'countries' => $countries,
            'q' => $q,
            'balance' => $balance,
            'canBuy' => $scope->isCustomerRole(),
        ]);
    }

    public function numbers(Request $r, array $p = []): Response
    {
        $svc = new DidCatalogService($this->db());
        $country = $svc->countryById((int) ($p['id'] ?? 0));
        if ($country === null) {
            return $this->notFound();
        }
        $q = is_string($r->query('q')) ? trim((string) $r->query('q')) : '';
        $scope = $this->scope($r);
        $balance = null;
        if ($scope->isCustomerRole() && $scope->customerId) {
            $balance = (new LedgerService($this->db()))->balance((int) $scope->customerId);
        }
        return $this->view('dids/shop_numbers', [
            'title' => (string) $country['name'] . ' numbers',
            'country' => $country,
            'numbers' => $svc->shopNumbers((int) $country['id'], $q),
            'q' => $q,
            'balance' => $balance,
            'canBuy' => $scope->isCustomerRole(),
        ]);
    }

    public function buy(Request $r, array $p = []): Response
    {
        $scope = $this->scope($r);
        if (!$scope->isCustomerRole() || !$scope->customerId) {
            return $this->forbidden();
        }
        $didId = (int) ($r->post['did_id'] ?? 0);
        try {
            $bought = (new DidCatalogService($this->db()))->purchase(
                $didId,
                (int) $scope->customerId,
                (int) ($this->user($r)['id'] ?? 0)
            );
        } catch (\DomainException $e) {
            return $this->redirect($r, '/buy-numbers', $e->getMessage(), 'danger');
        } catch (\Throwable $e) {
            return $this->redirect($r, '/buy-numbers', 'Could not buy that number.', 'danger');
        }
        $this->audit($r, 'did_purchase', 'dids', $didId, null, $bought);
        return $this->redirect(
            $r,
            '/did-connections?setup=' . $bought['assignment_id'],
            'Number ' . $bought['number'] . ' purchased. Choose IP redirect or SIP registration.'
        );
    }

    public function connections(Request $r, array $p = []): Response
    {
        $scope = $this->scope($r);
        $svc = new DidCatalogService($this->db());
        $customerId = $scope->isCustomerRole() ? (int) $scope->customerId : null;
        $rows = $svc->connections($customerId);
        $setupId = (int) $r->query('setup', 0);
        $setup = null;
        foreach ($rows as $row) {
            if ((int) $row['id'] === $setupId) {
                $setup = $row;
                break;
            }
        }
        $sipChoices = [];
        if ($setup !== null) {
            $sipChoices = $svc->sipChoices((int) $setup['customer_id']);
        } elseif ($customerId) {
            $sipChoices = $svc->sipChoices($customerId);
        }
        return $this->view('dids/connections', [
            'title' => 'Did Connections',
            'rows' => $rows,
            'setup' => $setup,
            'sipChoices' => $sipChoices,
            'isCustomer' => $scope->isCustomerRole(),
            'pageScripts' => ['js/dids.js'],
        ]);
    }

    public function saveConnection(Request $r, array $p = []): Response
    {
        $scope = $this->scope($r);
        $assignmentId = (int) ($p['id'] ?? 0);
        $customerScope = $scope->isCustomerRole() ? (int) $scope->customerId : null;
        try {
            $saved = (new DidCatalogService($this->db()))->connect($assignmentId, $customerScope, [
                'mode' => (string) ($r->post['mode'] ?? ''),
                'ip' => (string) ($r->post['ip'] ?? ''),
                'port' => (string) ($r->post['port'] ?? '5060'),
                'username' => (string) ($r->post['username'] ?? ''),
                'password' => (string) ($r->post['password'] ?? ''),
                'sip_account_id' => (int) ($r->post['sip_account_id'] ?? 0),
            ]);
        } catch (\DomainException $e) {
            return $this->redirect($r, '/did-connections?setup=' . $assignmentId, $e->getMessage(), 'danger');
        } catch (\Throwable) {
            return $this->redirect($r, '/did-connections?setup=' . $assignmentId, 'Could not save this connection.', 'danger');
        }
        $this->audit($r, 'did_connection', 'did_assignments', $assignmentId, null, [
            'mode' => $saved['mode'],
            'username' => $saved['username'],
        ]);
        $msg = 'DID now rings ' . $saved['username'] . '.';
        if (!empty($saved['password'])) {
            $msg .= ' SIP username ' . $saved['username'] . ' password ' . $saved['password'] . ' domain ' . $saved['domain'] . '.';
        }
        return $this->redirect($r, '/did-connections', $msg);
    }
}
