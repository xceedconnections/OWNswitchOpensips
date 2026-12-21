<?php

declare(strict_types=1);

namespace Ownswitch\Controllers;

use Ownswitch\App;
use Ownswitch\Http\Request;
use Ownswitch\Integrations\OpenSIPS\OpensipsProvisioner;
use Ownswitch\Repositories\BaseRepository;
use Ownswitch\Repositories\DidRepository;
use Ownswitch\Http\Response;
use Ownswitch\Services\Billing\LedgerService;
use Ownswitch\Services\Billing\RatingService;
use Ownswitch\Services\Did\DidCatalogService;

/**
 * DID Providers / DID inventory / Assignments (inbound → SIP user via OpenSIPS routing).
 * kind: providers | dids | assignments
 */
final class DidController extends CrudController
{
    public function index(Request $r, array $p = []): Response
    {
        if ($this->kind === 'assignments') {
            $scope = $this->scope($r);
            $customerId = $scope->isCustomerRole() ? (int) $scope->customerId : null;
            return $this->view('dids/assignments', [
                'title' => $scope->isCustomerRole() ? 'My DIDs' : 'DID Assignments',
                'rows' => (new DidCatalogService($this->db()))->assignmentList($customerId),
                'isCustomer' => $scope->isCustomerRole(),
                'canRenew' => $scope->isCustomerRole() || $this->canWrite($r),
                'canRelease' => $scope->isCustomerRole() || $this->canWrite($r),
            ]);
        }
        if ($this->kind !== 'dids') {
            return parent::index($r, $p);
        }
        $svc = new DidCatalogService($this->db());
        $q = is_string($r->query('q')) ? trim((string) $r->query('q')) : '';
        $country = is_string($r->query('country')) ? trim((string) $r->query('country')) : '';
        $status = is_string($r->query('status')) ? trim((string) $r->query('status')) : '';
        $providers = $this->db()->query('SELECT id, name FROM did_providers ORDER BY name LIMIT 500')->fetchAll() ?: [];
        return $this->view('dids/admin', [
            'title' => 'DIDs',
            'rows' => $svc->adminList($q, $country, $status),
            'countries' => $svc->searchCountries('', 200),
            'providers' => $providers,
            'q' => $q,
            'country' => $country,
            'status' => $status,
            'canWrite' => $this->canWrite($r),
            'pageScripts' => ['js/dids.js'],
        ]);
    }

    public function renew(Request $r, array $p = []): Response
    {
        if ($this->kind !== 'assignments') {
            return $this->forbidden();
        }
        $scope = $this->scope($r);
        $customerScope = $scope->isCustomerRole() ? (int) $scope->customerId : null;
        if ($customerScope === null && !$this->canWrite($r)) {
            return $this->forbidden();
        }
        $id = (int) ($p['id'] ?? 0);
        try {
            $done = (new DidCatalogService($this->db()))->renew($id, $customerScope, (int) ($this->user($r)['id'] ?? 0));
        } catch (\DomainException $e) {
            return $this->redirect($r, '/did-assignments', $e->getMessage(), 'danger');
        } catch (\Throwable) {
            return $this->redirect($r, '/did-assignments', 'Could not renew this DID.', 'danger');
        }
        $this->audit($r, 'did_renew', 'did_assignments', $id, null, $done);
        return $this->redirect(
            $r,
            '/did-assignments',
            'DID ' . $done['number'] . ' renewed. New expiry ' . fmt_local($done['expires_at']) . '.'
        );
    }

    public function release(Request $r, array $p = []): Response
    {
        if ($this->kind !== 'assignments') {
            return $this->forbidden();
        }
        $scope = $this->scope($r);
        $customerScope = $scope->isCustomerRole() ? (int) $scope->customerId : null;
        if ($customerScope === null && !$this->canWrite($r)) {
            return $this->forbidden();
        }
        $id = (int) ($p['id'] ?? 0);
        $reason = is_string($r->input('reason')) ? (string) $r->input('reason') : '';
        try {
            $done = (new DidCatalogService($this->db()))->release($id, $customerScope, $reason);
        } catch (\DomainException $e) {
            return $this->redirect($r, '/did-assignments', $e->getMessage(), 'danger');
        } catch (\Throwable) {
            return $this->redirect($r, '/did-assignments', 'Could not release this DID.', 'danger');
        }
        $this->audit($r, 'did_release', 'did_assignments', $id, null, $done);
        return $this->redirect(
            $r,
            '/did-assignments',
            'DID ' . $done['number'] . ' released. It is available to buy again.'
            . (!empty($done['connection_removed']) ? ' The DID connection was removed. SIP users with that IP were kept.' : '')
        );
    }

    public function create(Request $r, array $p = []): Response
    {
        if ($this->kind === 'dids') {
            return $this->redirect($r, '/dids');
        }
        return parent::create($r, $p);
    }

    public function countries(Request $r, array $p = []): Response
    {
        $q = is_string($r->query('q')) ? trim((string) $r->query('q')) : '';
        return Response::json(['countries' => (new DidCatalogService($this->db()))->searchCountries($q)]);
    }

    public function bulkStore(Request $r, array $p = []): Response
    {
        if (!$this->canWrite($r) || $this->kind !== 'dids') {
            return $this->forbidden();
        }
        try {
            $result = (new DidCatalogService($this->db()))->bulkAdd($r->post);
        } catch (\DomainException $e) {
            return $this->redirect($r, '/dids', $e->getMessage(), 'danger');
        } catch (\Throwable $e) {
            return $this->redirect($r, '/dids', 'Could not add those DIDs.', 'danger');
        }
        $this->audit($r, 'did_bulk_add', 'dids', null, null, $result);
        $msg = $result['added'] . ' DID' . ($result['added'] === 1 ? '' : 's') . ' added.';
        if ($result['skipped'] > 0) {
            $msg .= ' ' . $result['skipped'] . ' already existed.';
        }
        return $this->redirect($r, '/dids', $msg, $result['added'] > 0 ? 'success' : 'warning');
    }

    public function bulkUpdate(Request $r, array $p = []): Response
    {
        if (!$this->canWrite($r) || $this->kind !== 'dids') {
            return $this->forbidden();
        }
        $ids = is_array($r->post['ids'] ?? null) ? $r->post['ids'] : [];
        try {
            $n = (new DidCatalogService($this->db()))->bulkUpdate($ids, $r->post);
        } catch (\DomainException $e) {
            return $this->redirect($r, '/dids', $e->getMessage(), 'danger');
        } catch (\Throwable) {
            return $this->redirect($r, '/dids', 'Could not update those DIDs.', 'danger');
        }
        $this->audit($r, 'did_bulk_update', 'dids', null, null, ['updated' => $n]);
        return $this->redirect($r, '/dids', $n . ' DID' . ($n === 1 ? '' : 's') . ' updated. Assigned numbers were left unchanged.');
    }

    public function bulkDestroy(Request $r, array $p = []): Response
    {
        if (!$this->canWrite($r) || $this->kind !== 'dids') {
            return $this->forbidden();
        }
        $ids = is_array($r->post['ids'] ?? null) ? $r->post['ids'] : [];
        try {
            $n = (new DidCatalogService($this->db()))->bulkDelete($ids);
        } catch (\DomainException $e) {
            return $this->redirect($r, '/dids', $e->getMessage(), 'danger');
        }
        $this->audit($r, 'did_bulk_delete', 'dids', null, null, ['deleted' => $n]);
        return $this->redirect($r, '/dids', $n . ' DID' . ($n === 1 ? '' : 's') . ' deleted.');
    }

    public function __construct(private string $kind = 'dids')
    {
        $this->base = match ($kind) {
            'providers' => '/did-providers',
            'assignments' => '/did-assignments',
            default => '/dids',
        };
        $this->singular = match ($kind) {
            'providers' => 'DID Provider',
            'assignments' => 'DID Assignment',
            default => 'DID',
        };
        $this->plural = match ($kind) {
            'providers' => 'DID Providers',
            'assignments' => 'DID Assignments',
            default => 'DIDs',
        };
        $this->emptyHint = match ($kind) {
            'providers' => 'No DID providers. Link the vendor you buy numbers from.',
            'assignments' => 'No assignments. Assign a DID to a User + SIP User so inbound calls ring them.',
            default => 'No DIDs. Add numbers, set setup/monthly rates, then assign to users.',
        };
        if ($kind === 'assignments') {
            $this->writeRoles = ['super_admin', 'admin', 'reseller'];
        }
    }

    protected function repo(): BaseRepository
    {
        return match ($this->kind) {
            'providers' => DidRepository::providers($this->db()),
            'assignments' => DidRepository::assignments($this->db()),
            default => DidRepository::dids($this->db()),
        };
    }

    protected function formExtra(Request $r, ?array $existing): array
    {
        if ($this->kind === 'dids') {
            return ['pageScripts' => ['js/dids.js']];
        }
        return [];
    }

    protected function filterColumns(): array
    {
        return match ($this->kind) {
            'providers' => ['status'],
            'assignments' => ['customer_id', 'status'],
            default => ['did_provider_id', 'status'],
        };
    }

    protected function fields(Request $r): array
    {
        $status = ['name' => 'status', 'label' => 'Status', 'type' => 'select', 'required' => true, 'options' => ['active' => 'Active', 'disabled' => 'Inactive'], 'list' => true, 'default' => 'active'];
        if ($this->kind === 'providers') {
            $carriers = ['' => '— optional —'];
            foreach ($this->db()->query('SELECT id, name FROM carriers ORDER BY name LIMIT 500')->fetchAll() as $c) {
                $carriers[(string) $c['id']] = $c['name'];
            }
            return [
                ['name' => 'name', 'label' => 'Name', 'required' => true, 'max' => 120, 'list' => true],
                ['name' => 'carrier_id', 'label' => 'Linked trunk provider', 'type' => 'select', 'options' => $carriers, 'list' => true],
                ['name' => 'notes', 'label' => 'Notes', 'max' => 255],
                $status,
            ];
        }
        if ($this->kind === 'dids') {
            $provs = ['' => '— optional —'];
            foreach ($this->db()->query('SELECT id, name FROM did_providers ORDER BY name LIMIT 500')->fetchAll() as $p) {
                $provs[(string) $p['id']] = $p['name'];
            }
            return [
                ['name' => 'did_provider_id', 'label' => 'DID Provider', 'type' => 'select', 'options' => $provs, 'list' => true],
                ['name' => 'number_e164', 'label' => 'Number', 'required' => true, 'max' => 32, 'list' => true, 'help' => 'E.164 or digits (e.g. 442071234567)'],
                ['name' => 'country', 'label' => 'Country', 'max' => 64, 'list' => true, 'help' => 'Type a saved country, or enter a new one to create the country.'],
                ['name' => 'number_type', 'label' => 'Type', 'type' => 'select', 'required' => true, 'default' => 'local', 'list' => true, 'options' => [
                    'local' => 'Local / DID',
                    'tollfree' => 'Toll-free',
                ]],
                ['name' => 'capability', 'label' => 'Calls / texting', 'type' => 'select', 'required' => true, 'default' => 'calls', 'list' => true, 'options' => [
                    'calls' => 'Calls only',
                    'texts' => 'Texting only',
                    'both' => 'Calls and texting',
                ]],
                ['name' => 'kyc_required', 'label' => 'KYC', 'type' => 'select', 'required' => true, 'default' => '0', 'list' => true, 'options' => [
                    '0' => 'Not required',
                    '1' => 'Required',
                ]],
                ['name' => 'retention_days', 'label' => 'DID retention (days)', 'type' => 'number', 'required' => true, 'default' => '30', 'list' => true, 'help' => '90 days charges 3 months of rent. Setup is charged once.'],
                ['name' => 'buy_setup', 'label' => 'Buy setup', 'type' => 'number', 'required' => true, 'default' => '0'],
                ['name' => 'buy_monthly', 'label' => 'Buy monthly', 'type' => 'number', 'required' => true, 'default' => '0'],
                ['name' => 'buy_per_minute', 'label' => 'Buy per minute', 'type' => 'number', 'required' => true, 'default' => '0'],
                ['name' => 'setup_fee', 'label' => 'Sell setup', 'type' => 'number', 'required' => true, 'default' => '0'],
                ['name' => 'monthly_fee', 'label' => 'Sell monthly', 'type' => 'number', 'required' => true, 'default' => '0', 'list' => true],
                ['name' => 'per_minute', 'label' => 'Sell per minute', 'type' => 'number', 'required' => true, 'default' => '0', 'help' => 'Customer price. Charged on inbound answered calls when set'],
                ['name' => 'currency', 'label' => 'Currency', 'max' => 3, 'required' => true, 'default' => 'USD'],
                ['name' => 'status', 'label' => 'Status', 'type' => 'select', 'required' => true, 'list' => true, 'default' => 'available', 'options' => [
                    'available' => 'Available',
                    'assigned' => 'Assigned',
                    'reserved' => 'Reserved',
                    'disabled' => 'Disabled',
                ]],
                ['name' => 'notes', 'label' => 'Notes', 'max' => 255],
            ];
        }
        // assignments
        $dids = [];
        foreach ($this->db()->query("SELECT id, number_e164, status FROM dids WHERE status IN ('available','assigned','reserved') ORDER BY number_norm LIMIT 1000")->fetchAll() as $d) {
            $dids[(string) $d['id']] = $d['number_e164'] . ' (' . $d['status'] . ')';
        }
        $customers = $this->customerOptions($r);
        $sips = ['' => '— select SIP user —'];
        foreach ($this->db()->query('SELECT id, username, customer_id FROM sip_accounts WHERE status = \'active\' ORDER BY username LIMIT 2000')->fetchAll() as $s) {
            $sips[(string) $s['id']] = $s['username'] . ' (user #' . $s['customer_id'] . ')';
        }
        return [
            ['name' => 'did_id', 'label' => 'DID', 'type' => 'select', 'required' => true, 'options' => $dids, 'list' => true, 'readonly_on_edit' => true],
            ['name' => 'customer_id', 'label' => 'User', 'type' => 'select', 'required' => true, 'options' => $customers, 'list' => true],
            ['name' => 'sip_account_id', 'label' => 'Route to SIP user', 'type' => 'select', 'required' => true, 'options' => $sips, 'list' => true, 'help' => 'Inbound INVITE bridges to this registered OpenSIPS user'],
            ['name' => 'dest_type', 'label' => 'Call flow', 'type' => 'select', 'required' => true, 'default' => 'sip_user', 'options' => [
                'sip_user' => 'SIP username',
                'ip' => 'IP connection',
            ], 'list' => true],
            $status,
        ];
    }

    protected function prepare(Request $r, array $data, ?array $existing): array
    {
        if ($this->kind === 'providers') {
            if (($data['carrier_id'] ?? '') === '') {
                $data['carrier_id'] = null;
            }
        }
        if ($this->kind === 'dids') {
            if (($data['did_provider_id'] ?? '') === '') {
                $data['did_provider_id'] = null;
            }
            $num = preg_replace('/[^\d+]/', '', (string) ($data['number_e164'] ?? '')) ?? '';
            $norm = preg_replace('/\D+/', '', $num) ?? '';
            if ($norm === '') {
                throw new \DomainException('DID number must contain digits.');
            }
            $data['number_e164'] = $num;
            $data['number_norm'] = $norm;
            foreach (['setup_fee', 'monthly_fee', 'per_minute', 'buy_setup', 'buy_monthly', 'buy_per_minute'] as $k) {
                if (!isset($data[$k]) || (string) $data[$k] === '') {
                    $data[$k] = '0';
                }
                RatingService::assertDecimal((string) $data[$k], $k);
            }
            $type = strtolower(trim((string) ($data['number_type'] ?? 'local')));
            $cap = strtolower(trim((string) ($data['capability'] ?? 'calls')));
            if (!in_array($type, ['local', 'tollfree'], true) || !in_array($cap, ['calls', 'texts', 'both'], true)) {
                throw new \DomainException('Choose a valid DID type and calling option.');
            }
            $data['number_type'] = $type;
            $data['capability'] = $cap;
            $data['kyc_required'] = ((string) ($data['kyc_required'] ?? '0') === '1') ? 1 : 0;
            $data['retention_days'] = (new DidCatalogService($this->db()))->retentionDays($data['retention_days'] ?? 30);
            $countryName = trim((string) ($data['country'] ?? ''));
            if ($countryName !== '') {
                $country = (new DidCatalogService($this->db()))->rememberCountry($countryName);
                $data['country'] = $country['name'];
                $data['country_id'] = $country['id'];
            } else {
                $data['country'] = null;
                $data['country_id'] = null;
            }
        }
        if ($this->kind === 'assignments') {
            $sipId = (int) ($data['sip_account_id'] ?? 0);
            $custId = (int) ($data['customer_id'] ?? 0);
            $st = $this->db()->prepare('SELECT id, username, customer_id, connection_mode, sip_host FROM sip_accounts WHERE id = ?');
            $st->execute([$sipId]);
            $sip = $st->fetch(\PDO::FETCH_ASSOC);
            if (!$sip || (int) $sip['customer_id'] !== $custId) {
                throw new \DomainException('SIP user must belong to the selected User.');
            }
            $isIp = strtolower((string) ($sip['connection_mode'] ?? '')) === 'ip';
            $data['destination'] = $isIp ? (string) ($sip['sip_host'] ?: $sip['username']) : (string) $sip['username'];
            $data['dest_type'] = $isIp ? 'ip' : 'sip_user';
            if ($existing === null) {
                $this->assertCanChargeAssignment((int) ($data['did_id'] ?? 0), $custId);
                $boughtAt = gmdate('Y-m-d H:i:s');
                $days = 30;
                $dst = $this->db()->prepare('SELECT retention_days FROM dids WHERE id = ? LIMIT 1');
                $dst->execute([(int) ($data['did_id'] ?? 0)]);
                $days = (new DidCatalogService($this->db()))->retentionDays($dst->fetchColumn() ?: 30);
                $expires = gmdate('Y-m-d H:i:s', strtotime($boughtAt . ' +' . $days . ' days'));
                $data['assigned_at'] = $boughtAt;
                $data['expires_at'] = $expires;
                $data['next_billing_at'] = substr($expires, 0, 10);
            }
        }
        return $data;
    }

    protected function afterSave(Request $r, int $id, array $data, ?array $existing): ?string
    {
        if ($this->kind === 'assignments') {
            $row = $this->repo()->findInternal($id);
            if ($row) {
                $this->db()->prepare("UPDATE dids SET status = 'assigned' WHERE id = ?")->execute([(int) $row['did_id']]);
                if ($existing === null) {
                    $this->chargeSetup((int) $row['did_id'], (int) $row['customer_id'], (int) $this->user($r)['id'], $id);
                }
                $this->pushAlias((int) $row['did_id']);
            }
            return 'DID assigned. Inbound calls follow the selected connection.';
        }
        if ($this->kind === 'dids' && $existing !== null) {
            // re-push alias if assigned
            $this->pushAlias($id);
        }
        return null;
    }

    protected function beforeDelete(Request $r, array $row): ?string
    {
        if ($this->kind === 'dids' && (string) ($row['status'] ?? '') === 'assigned') {
            return 'Assigned DIDs cannot be deleted. Release the number first.';
        }
        return null;
    }

    protected function afterDelete(Request $r, array $row): void
    {
        if ($this->kind === 'assignments') {
            $this->db()->prepare("UPDATE dids SET status = 'available' WHERE id = ?")->execute([(int) $row['did_id']]);
            $this->removeAlias((int) $row['did_id']);
            (new DidCatalogService($this->db()))->dropUnusedConnectionAfterDidRelease(
                (int) ($row['customer_id'] ?? 0),
                (int) ($row['sip_account_id'] ?? 0)
            );
        }
        if ($this->kind === 'dids') {
            $this->removeAlias((int) $row['id']);
        }
    }

    private function chargeSetup(int $didId, int $customerId, int $actorId, int $assignmentId): void
    {
        $did = $this->db()->prepare('SELECT * FROM dids WHERE id = ?');
        $did->execute([$didId]);
        $d = $did->fetch(\PDO::FETCH_ASSOC);
        $cust = $this->db()->prepare('SELECT * FROM customers WHERE id = ?');
        $cust->execute([$customerId]);
        $c = $cust->fetch(\PDO::FETCH_ASSOC);
        if (!$d || !$c) {
            return;
        }
        $svc = new DidCatalogService($this->db());
        $days = $svc->retentionDays($d['retention_days'] ?? 30);
        $setup = (string) $d['setup_fee'];
        $rent = $svc->retentionRent((string) $d['monthly_fee'], $days);
        $ledger = new LedgerService($this->db());
        $currency = (string) ($d['currency'] ?: $c['currency']);
        $resellerId = $c['reseller_id'] !== null ? (int) $c['reseller_id'] : null;
        try {
            if (bccomp($setup, '0', 6) > 0) {
                $ledger->post([
                    'customer_id' => $customerId,
                    'reseller_id' => $resellerId,
                    'entry_type' => 'adjustment',
                    'amount' => RatingService::round(bcmul($setup, '-1', 6), 6),
                    'currency' => $currency,
                    'idempotency_key' => 'did-setup:' . $assignmentId,
                    'description' => 'DID setup fee ' . $d['number_e164'],
                    'created_by' => $actorId,
                ]);
            }
            if (bccomp($rent, '0', 6) > 0) {
                $ledger->post([
                    'customer_id' => $customerId,
                    'reseller_id' => $resellerId,
                    'entry_type' => 'adjustment',
                    'amount' => RatingService::round(bcmul($rent, '-1', 6), 6),
                    'currency' => $currency,
                    'idempotency_key' => 'did-assign-rent:' . $assignmentId,
                    'description' => 'DID rent ' . $days . ' days ' . $d['number_e164'],
                    'created_by' => $actorId,
                ]);
            }
        } catch (\Throwable $e) {
            App::session()->flash('warning', 'DID assigned but the setup or rent charge failed: ' . $e->getMessage());
        }
    }

    private function assertCanChargeAssignment(int $didId, int $customerId): void
    {
        $did = $this->db()->prepare('SELECT setup_fee, monthly_fee, retention_days FROM dids WHERE id = ? LIMIT 1');
        $did->execute([$didId]);
        $d = $did->fetch(\PDO::FETCH_ASSOC);
        $cust = $this->db()->prepare('SELECT billing_mode, credit_limit, status FROM customers WHERE id = ? LIMIT 1');
        $cust->execute([$customerId]);
        $c = $cust->fetch(\PDO::FETCH_ASSOC);
        if (!$d || !$c || (string) $c['status'] !== 'active') {
            throw new \DomainException('This user cannot receive a DID.');
        }
        $total = (new DidCatalogService($this->db()))->purchaseTotal($d);
        if (bccomp($total, '0', 6) <= 0) {
            return;
        }
        $available = (new LedgerService($this->db()))->availableCredit(
            $customerId,
            (string) $c['billing_mode'],
            (string) $c['credit_limit']
        );
        if (bccomp($available, $total, 6) < 0) {
            throw new \DomainException('Not enough balance to assign this DID. Setup is charged once, plus rent for the retention days.');
        }
    }

    private function pushAlias(int $didId): void
    {
        $prov = OpensipsProvisioner::fromConfig();
        if (!$prov->enabled()) {
            return;
        }
        $st = $this->db()->prepare(
            "SELECT d.number_norm, a.destination, a.status AS astatus, s.username, s.domain
             FROM dids d
             JOIN did_assignments a ON a.did_id = d.id AND a.status = 'active'
             LEFT JOIN sip_accounts s ON s.id = a.sip_account_id
             WHERE d.id = ?"
        );
        $st->execute([$didId]);
        $row = $st->fetch(\PDO::FETCH_ASSOC);
        if (!$row) {
            $this->removeAlias($didId);
            return;
        }
        $user = (string) ($row['username'] ?: $row['destination']);
        $domain = (string) ($row['domain'] ?: App::config('app.integrations.opensips.sip_domain', 'localhost'));
        if ($user === '') {
            return;
        }
        try {
            $prov->syncDidAlias((string) $row['number_norm'], $user, $domain);
        } catch (\Throwable $e) {
            App::session()->flash('warning', 'DID saved but OpenSIPS sync failed: ' . $e->getMessage());
        }
    }

    private function removeAlias(int $didId): void
    {
        $prov = OpensipsProvisioner::fromConfig();
        if (!$prov->enabled()) {
            return;
        }
        $st = $this->db()->prepare('SELECT number_norm FROM dids WHERE id = ?');
        $st->execute([$didId]);
        $norm = (string) ($st->fetchColumn() ?: '');
        if ($norm === '') {
            return;
        }
        try {
            $prov->removeDidAlias($norm);
        } catch (\Throwable) {
        }
    }
}
