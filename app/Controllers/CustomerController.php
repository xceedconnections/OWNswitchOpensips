<?php

declare(strict_types=1);

namespace Ownswitch\Controllers;

use Ownswitch\App;
use Ownswitch\Http\Request;
use Ownswitch\Http\Response;
use Ownswitch\Integrations\OpenSIPS\OpensipsProvisioner;
use Ownswitch\Repositories\BaseRepository;
use Ownswitch\Repositories\CustomerRepository;
use Ownswitch\Repositories\UserRepository;
use Ownswitch\Services\Customers\UserSipStatsService;
use Ownswitch\Services\Dial\CallLimitService;
use Ownswitch\Services\Reports\ConcurrentCallsService;
use Ownswitch\Services\Reports\LiveDialogStatsService;
use Ownswitch\Services\Sip\SipPresenceService;
use Ownswitch\Support\Crypto;
use Ownswitch\Support\SipCodecs;
use Ownswitch\Support\SipHosts;
use Ownswitch\Support\TenantScope;

/** Magnus Clients → Users — core fields + portal login (email/password). */
final class CustomerController extends CrudController
{
    protected string $base = '/users';
    protected string $singular = 'User';
    protected string $plural = 'Users';
    protected array $writeRoles = ['super_admin', 'admin', 'reseller'];
    protected string $emptyHint = 'No users yet. Create User → Email + Portal password → Plan → credit. A matching Dynamic SIP user is created automatically (same username/password); edit under SIP Users anytime.';

    protected function repo(): BaseRepository
    {
        return new CustomerRepository($this->db());
    }

    protected function filterColumns(): array
    {
        return ['status', 'billing_mode'];
    }

    protected function fields(Request $r): array
    {
        $staff = $this->scope($r)->isStaff();
        $f = [
            ['name' => 'name', 'label' => 'Username', 'required' => true, 'max' => 120, 'list' => true, 'help' => 'Portal login username (also accepted at /login)', 'section' => 'Account'],
            ['name' => 'contact_email', 'label' => 'Email (portal login)', 'type' => 'email', 'required' => true, 'max' => 190, 'list' => true, 'help' => 'Email or Username both work at /login', 'section' => 'Account'],
            [
                'name' => 'portal_password',
                'label' => 'Portal password',
                'type' => 'password',
                'max' => 128,
                'show_current' => true,
                'help' => 'Required on create. Admins see the current password on edit. If blank, set a password once and Save — it will show here afterward.',
                'section' => 'Account',
            ],
            ['name' => 'full_name', 'label' => 'Full name', 'max' => 190, 'section' => 'Personal information'],
            ['name' => 'email_address', 'label' => 'Email address', 'type' => 'email', 'max' => 190, 'section' => 'Personal information', 'help' => 'Used for refill notices and other portal service emails (can differ from login email)'],
            ['name' => 'company_name', 'label' => 'Company name', 'max' => 190, 'list' => true, 'section' => 'Personal information'],
            ['name' => 'phone', 'label' => 'Phone number', 'max' => 32, 'section' => 'Personal information'],
            ['name' => 'teams_id', 'label' => 'Microsoft Teams ID', 'max' => 190, 'help' => 'Teams user / UPN or object ID', 'section' => 'Personal information'],
            ['name' => 'robocall_id', 'label' => 'Robocall ID', 'max' => 64, 'section' => 'Personal information'],
            ['name' => 'frn_id', 'label' => 'FRN ID', 'max' => 64, 'help' => 'FCC Registration Number', 'section' => 'Personal information'],
            ['name' => 'filler_499_id', 'label' => '499 filler ID', 'max' => 64, 'help' => 'FCC Form 499 / filler identifier', 'section' => 'Personal information'],
        ];
        if ($staff) {
            $plans = ['' => '— select —'];
            foreach ($this->db()->query('SELECT id, name FROM rate_plans ORDER BY name LIMIT 500')->fetchAll() as $p) {
                $plans[$p['id']] = $p['name'];
            }
            array_push($f,
                ['name' => 'rate_plan_id', 'label' => 'Plan', 'type' => 'select', 'options' => $plans, 'list' => true, 'section' => 'Billing'],
            );
        }
        array_push($f,
            ['name' => 'billing_mode', 'label' => 'Type paid', 'type' => 'select', 'required' => true, 'options' => ['prepaid' => 'Prepaid', 'postpaid' => 'Postpaid'], 'list' => true, 'default' => 'prepaid', 'section' => 'Billing'],
            [
                'name' => 'status',
                'label' => 'Status',
                'type' => 'select',
                'required' => true,
                'options' => \Ownswitch\Support\CustomerAccountStatus::options(),
                'list' => true,
                'default' => 'active',
                'help' => 'Active = normal dialing. Suspended = reject calls, CDR disposition Suspended. Closed = reject calls with no CDR; portal shows closed lockout.',
                'section' => 'Billing',
            ],
            ['name' => 'balance', 'label' => 'Balance', 'type' => 'number', 'list' => true, 'list_only' => true, 'section' => 'Billing'],
            ['name' => 'credit_limit', 'label' => 'Credit limit', 'type' => 'number', 'default' => '0', 'help' => 'Extra spend after balance hits 0 (prepaid and postpaid). Example: balance 100 + limit 10 allows calls until -10.', 'section' => 'Billing'],
            ['name' => 'reserve_balance', 'label' => 'Reserve balance', 'type' => 'number', 'default' => '0', 'list' => true, 'help' => 'Always held back for loss protection. New calls need balance above this amount (e.g. reserve 10 → can dial while balance is above 10). Running calls keep going and may use the reserve (balance can go below it or negative).', 'section' => 'Billing'],
            ['name' => 'max_concurrent_calls', 'label' => 'Call limit', 'type' => 'int', 'min' => -1, 'max' => 100000, 'required' => true, 'default' => '10', 'list' => true, 'help' => '-1 = unlimited concurrent calls', 'section' => 'Billing'],
        );
        return $f;
    }

    /**
     * Staff edit: fill portal_password with recoverable plaintext (password_enc),
     * falling back to matching Dynamic SIP password when portal copy was never stored.
     *
     * @param array<string,mixed>|null $existing
     * @param array<string,mixed> $values
     * @return array<string,mixed>
     */
    protected function formView(Request $r, ?array $existing): string
    {
        // ConnexCS-style tabbed customer page on edit only (create keeps standard CRUD form).
        return $existing !== null ? 'users/edit' : 'crud/form';
    }

    protected function formValues(Request $r, ?array $existing, array $values): array
    {
        $values = parent::formValues($r, $existing, $values);
        if ($existing === null || !$this->scope($r)->isStaff()) {
            return $values;
        }
        if (trim((string) ($values['portal_password'] ?? '')) !== '') {
            return $values;
        }
        $cid = (int) ($existing['id'] ?? 0);
        if ($cid <= 0) {
            return $values;
        }
        $plain = (new UserRepository($this->db()))->portalPasswordPlain($cid);
        if ($plain === '') {
            $plain = $this->sipPasswordPlainForCustomer($cid, (string) ($existing['name'] ?? ''));
        }
        if ($plain !== '') {
            $values['portal_password'] = $plain;
        }
        return $values;
    }

    /**
     * Related panels for ConnexCS-style user edit (existing portal data only).
     *
     * @return array<string,mixed>
     */
    protected function formExtra(Request $r, ?array $existing): array
    {
        if ($existing === null) {
            return [];
        }
        $cid = (int) ($existing['id'] ?? 0);
        if ($cid <= 0) {
            return [];
        }
        $pdo = $this->db();
        $currency = (string) ($existing['currency'] ?? 'USD');
        if ($currency === '') {
            $currency = 'USD';
        }

        $balance = '0.000000';
        $reserved = '0.000000';
        try {
            $st = $pdo->prepare('SELECT balance, reserved FROM balances WHERE customer_id = ? LIMIT 1');
            $st->execute([$cid]);
            $bal = $st->fetch(\PDO::FETCH_ASSOC);
            if (is_array($bal)) {
                $balance = (string) ($bal['balance'] ?? '0');
                $reserved = (string) ($bal['reserved'] ?? '0');
            }
        } catch (\Throwable) {
        }

        $cc = (new ConcurrentCallsService($pdo))->forCustomer($cid);

        $sipUsers = [];
        try {
            $st = $pdo->prepare(
                "SELECT id, username, domain, connection_mode, sip_host, sip_port, status,
                        max_channels, max_cps, rate_cap, rate_cap_type, rounding_method,
                        caller_id, caller_id_mode, dst_format,
                        media_policy, `qualify`, routing_plan_id, codecs
                 FROM sip_accounts WHERE customer_id = ? ORDER BY username ASC LIMIT 200"
            );
            $st->execute([$cid]);
            $sipUsers = $st->fetchAll(\PDO::FETCH_ASSOC) ?: [];
        } catch (\Throwable) {
            try {
                $st = $pdo->prepare(
                    "SELECT id, username, domain, connection_mode, sip_host, sip_port, status,
                            max_channels, max_cps, caller_id, caller_id_mode, dst_format,
                            media_policy, `qualify`, routing_plan_id, codecs
                     FROM sip_accounts WHERE customer_id = ? ORDER BY username ASC LIMIT 200"
                );
                $st->execute([$cid]);
                $sipUsers = $st->fetchAll(\PDO::FETCH_ASSOC) ?: [];
            } catch (\Throwable) {
            }
        }

        $routeNames = [];
        try {
            foreach ($pdo->query('SELECT id, name FROM routing_plans')->fetchAll(\PDO::FETCH_ASSOC) ?: [] as $rp) {
                $routeNames[(int) $rp['id']] = (string) $rp['name'];
            }
        } catch (\Throwable) {
        }
        foreach ($sipUsers as &$su) {
            $rid = isset($su['routing_plan_id']) ? (int) $su['routing_plan_id'] : 0;
            $su['_trunk_group'] = $rid > 0 ? ($routeNames[$rid] ?? ('#' . $rid)) : '— tariff default —';
            $su['_presence'] = ['online' => false, 'ms' => null, 'state' => '…', 'peers' => []];
            $su['_sip_host_display'] = (string) ($su['sip_host'] ?? '');
        }
        unset($su);
        // Live latency for Auth tab (same as SIP Users list). No OPTIONS during HTML render.
        try {
            $prov = OpensipsProvisioner::fromConfig();
            $regs = $prov->enabled() ? $prov->registeredContacts() : [];
            $presenceSvc = new SipPresenceService();
            foreach ($sipUsers as &$su) {
                $ips = SipHosts::parse((string) ($su['sip_host'] ?? ''));
                if ($ips !== []) {
                    $su['_sip_host_display'] = $ips[0] . (count($ips) > 1 ? ' +' . (count($ips) - 1) : '');
                }
                $probeRow = $su;
                $probeRow['qualify'] = 'no';
                $info = $presenceSvc->forAccount($probeRow, $regs);
                $su['_presence'] = [
                    'online' => !empty($info['online']),
                    'ms' => $info['ms'] ?? null,
                    'state' => (string) ($info['state'] ?? ''),
                    'peers' => is_array($info['peers'] ?? null) ? $info['peers'] : [],
                ];
            }
            unset($su);
        } catch (\Throwable $e) {
            error_log('[ownswitch] user auth presence: ' . $e->getMessage());
        }

        // Per-SIP live concurrent / CPS (Auth table columns + header CAP summary).
        try {
            $limits = new CallLimitService($pdo);
            foreach ($sipUsers as &$su) {
                $user = strtolower(trim((string) ($su['username'] ?? '')));
                $snap = $user !== ''
                    ? $limits->snapshotSipUser($user)
                    : [
                        'using' => 0,
                        'cps' => 0,
                        'max_channels' => (int) ($su['max_channels'] ?? 0),
                        'max_cps' => (int) ($su['max_cps'] ?? 0),
                        'unlimited_channels' => ((int) ($su['max_channels'] ?? 0)) < 0,
                        'unlimited_cps' => ((int) ($su['max_cps'] ?? 0)) < 0,
                    ];
                $su['_live_cc'] = (int) ($snap['using'] ?? 0);
                $su['_live_cps'] = (int) ($snap['cps'] ?? 0);
                $su['_unlimited_cc'] = !empty($snap['unlimited_channels']);
                $su['_unlimited_cps'] = !empty($snap['unlimited_cps']);
            }
            unset($su);
        } catch (\Throwable $e) {
            error_log('[ownswitch] user sip limits: ' . $e->getMessage());
            foreach ($sipUsers as &$su) {
                $su['_live_cc'] = 0;
                $su['_live_cps'] = 0;
                $su['_unlimited_cc'] = ((int) ($su['max_channels'] ?? 0)) < 0;
                $su['_unlimited_cps'] = ((int) ($su['max_cps'] ?? 0)) < 0;
            }
            unset($su);
        }

        // ASR cool-down pills (active firewall / dial blocks for these SIP users).
        try {
            $asrMap = (new \Ownswitch\Services\Dial\AsrCooldownService($pdo))->activeBlocksByUsername();
            foreach ($sipUsers as &$su) {
                $u = strtolower(trim((string) ($su['username'] ?? '')));
                $block = ($u !== '' && isset($asrMap[$u])) ? $asrMap[$u] : null;
                $su['_asr_cooldown'] = $block;
                // Firewall DENY → hide latency (probes cannot reach the blocked IP path).
                if ($block !== null && !empty($block['fw_applied']) && is_array($su['_presence'] ?? null)) {
                    $su['_presence']['ms'] = null;
                    $su['_presence']['state'] = 'ASR blocked';
                    $su['_presence']['asr_fw_blocked'] = true;
                }
            }
            unset($su);
        } catch (\Throwable $e) {
            error_log('[ownswitch] user asr cooldown pills: ' . $e->getMessage());
            foreach ($sipUsers as &$su) {
                $su['_asr_cooldown'] = null;
            }
            unset($su);
        }

        $capSummary = $this->userSipCapSummary($sipUsers);
        $ppSummary = $this->userPlanPrefixSummary($pdo, $cid, (int) ($existing['rate_plan_id'] ?? 0));

        $ipEndpoints = [];
        try {
            $st = $pdo->prepare(
                'SELECT id, label, ip_address, mask, port, proto, status
                 FROM ip_endpoints WHERE customer_id = ? ORDER BY id DESC LIMIT 200'
            );
            $st->execute([$cid]);
            $ipEndpoints = $st->fetchAll(\PDO::FETCH_ASSOC) ?: [];
        } catch (\Throwable) {
        }

        $payments = [];
        try {
            $st = $pdo->prepare(
                "SELECT le.id, le.created_at, le.entry_type, le.amount, le.currency, le.description,
                        p.method AS payment_method, p.reference AS payment_reference
                 FROM ledger_entries le
                 LEFT JOIN payments p ON p.ledger_entry_id = le.id
                 WHERE le.customer_id = ?
                   AND le.affects_balance = 1
                   AND le.amount > 0
                   AND le.entry_type IN ('topup','invoice_payment','initial_credit','adjustment','refund')
                 ORDER BY le.created_at DESC, le.id DESC
                 LIMIT 40"
            );
            $st->execute([$cid]);
            $payments = $st->fetchAll(\PDO::FETCH_ASSOC) ?: [];
        } catch (\Throwable) {
        }

        $ratePlanMeta = null;
        $customerRates = [];
        try {
            $st = $pdo->prepare(
                'SELECT c.rate_plan_id, c.currency, rp.name AS plan_name, rp.code AS plan_code
                 FROM customers c
                 LEFT JOIN rate_plans rp ON rp.id = c.rate_plan_id
                 WHERE c.id = ? LIMIT 1'
            );
            $st->execute([$cid]);
            $ratePlanMeta = $st->fetch(\PDO::FETCH_ASSOC) ?: null;
            $planId = isset($ratePlanMeta['rate_plan_id']) ? (int) $ratePlanMeta['rate_plan_id'] : 0;
            if ($planId > 0) {
                try {
                    $st = $pdo->prepare(
                        "SELECT t.id, t.prefix, t.destination, t.rate, t.rate_inter,
                                t.initial_increment, t.subsequent_increment, t.routing_plan_id,
                                pp.prefix AS plan_prefix, pp.name AS plan_prefix_name,
                                rg.name AS trunk_group
                         FROM rate_plan_tariffs t
                         LEFT JOIN plan_prefixes pp ON pp.id = t.plan_prefix_id
                         LEFT JOIN routing_plans rg ON rg.id = t.routing_plan_id
                         WHERE t.rate_plan_id = ? AND t.status = 'active'
                         ORDER BY pp.prefix IS NULL, pp.prefix ASC, LENGTH(t.prefix) DESC, t.prefix ASC
                         LIMIT 5000"
                    );
                    $st->execute([$planId]);
                    $customerRates = $st->fetchAll(\PDO::FETCH_ASSOC) ?: [];
                } catch (\Throwable) {
                    // Older schema without plan_prefix / routing_plan on tariffs.
                    $st = $pdo->prepare(
                        "SELECT t.id, t.prefix, t.destination, t.rate, t.rate_inter,
                                t.initial_increment, t.subsequent_increment,
                                NULL AS routing_plan_id, NULL AS plan_prefix, NULL AS plan_prefix_name,
                                NULL AS trunk_group
                         FROM rate_plan_tariffs t
                         WHERE t.rate_plan_id = ? AND t.status = 'active'
                         ORDER BY LENGTH(t.prefix) DESC, t.prefix ASC
                         LIMIT 5000"
                    );
                    $st->execute([$planId]);
                    $customerRates = $st->fetchAll(\PDO::FETCH_ASSOC) ?: [];
                }
            }
        } catch (\Throwable $e) {
            error_log('[ownswitch] customer rates tab: ' . $e->getMessage());
        }

        $latestSipId = (int) ($r->query('sip') ?? 0);
        $latestTrunkId = (int) ($r->query('trunk_id') ?? 0);
        $latestDisposition = strtoupper(trim((string) ($r->query('disposition') ?? '')));
        $allowedDisp = ['ANSWERED', 'FAILED', 'BUSY', 'NO_ANSWER', 'CANCELLED'];
        if (!in_array($latestDisposition, $allowedDisp, true)) {
            $latestDisposition = '';
        }
        // Only allow SIP ids that belong to this customer.
        $sipIdSet = [];
        foreach ($sipUsers as $su) {
            $sid = (int) ($su['id'] ?? 0);
            if ($sid > 0) {
                $sipIdSet[$sid] = true;
            }
        }
        if ($latestSipId > 0 && !isset($sipIdSet[$latestSipId])) {
            $latestSipId = 0;
        }

        $cdrs = [];
        $latestTrunkOptions = [];
        try {
            (new \Ownswitch\Services\Cdr\CdrIdentityService($pdo))->ensureColumns();
            $sql = "SELECT c.id, c.setup_at, c.src, c.dst_raw, c.dst_normalized, c.disposition,
                           c.duration_billable_customer, c.duration_actual, c.sip_response,
                           c.customer_charge, c.currency, c.sip_trace, c.carrier_trunk_id, c.sip_account_id,
                           COALESCE(NULLIF(t.name, ''), NULLIF(c.trunk_name, ''), '') AS trunk_name,
                           COALESCE(NULLIF(s.username, ''), NULLIF(c.sip_username, ''), '') AS sip_username
                    FROM cdrs c
                    LEFT JOIN carrier_trunks t ON t.id = c.carrier_trunk_id
                    LEFT JOIN sip_accounts s ON s.id = c.sip_account_id
                    WHERE c.customer_id = ?";
            $params = [$cid];
            if ($latestSipId > 0) {
                $sql .= ' AND c.sip_account_id = ?';
                $params[] = $latestSipId;
            }
            if ($latestTrunkId > 0) {
                $sql .= ' AND c.carrier_trunk_id = ?';
                $params[] = $latestTrunkId;
            }
            if ($latestDisposition !== '') {
                $sql .= ' AND UPPER(c.disposition) = ?';
                $params[] = $latestDisposition;
            }
            $sql .= ' ORDER BY c.setup_at DESC, c.id DESC LIMIT 40';
            $st = $pdo->prepare($sql);
            $st->execute($params);
            foreach ($st->fetchAll(\PDO::FETCH_ASSOC) ?: [] as $row) {
                $trace = trim((string) ($row['sip_trace'] ?? ''));
                $row['has_sip_trace'] = $trace !== '';
                $cdrs[] = $row;
            }

            // Trunk filter choices: trunks this user has actually used (recent).
            $st = $pdo->prepare(
                "SELECT t.id, t.name, COUNT(*) AS n
                 FROM cdrs c
                 INNER JOIN carrier_trunks t ON t.id = c.carrier_trunk_id
                 WHERE c.customer_id = ?
                 GROUP BY t.id, t.name
                 ORDER BY n DESC, t.name ASC
                 LIMIT 100"
            );
            $st->execute([$cid]);
            $latestTrunkOptions = $st->fetchAll(\PDO::FETCH_ASSOC) ?: [];
            if ($latestTrunkId > 0) {
                $known = false;
                foreach ($latestTrunkOptions as $opt) {
                    if ((int) ($opt['id'] ?? 0) === $latestTrunkId) {
                        $known = true;
                        break;
                    }
                }
                if (!$known) {
                    $latestTrunkId = 0;
                }
            }
        } catch (\Throwable) {
        }

        $dids = [];
        try {
            $st = $pdo->prepare(
                "SELECT a.id, a.status, a.sip_account_id,
                        COALESCE(NULLIF(d.number_e164, ''), d.number_norm) AS did_number,
                        d.country, s.username AS sip_username
                 FROM did_assignments a
                 JOIN dids d ON d.id = a.did_id
                 LEFT JOIN sip_accounts s ON s.id = a.sip_account_id
                 WHERE a.customer_id = ?
                 ORDER BY a.id DESC LIMIT 100"
            );
            $st->execute([$cid]);
            $dids = $st->fetchAll(\PDO::FETCH_ASSOC) ?: [];
        } catch (\Throwable) {
        }

        $dialogs = [];
        $dialogsError = null;
        try {
            $live = new LiveDialogStatsService($pdo);
            $all = $live->dialogs();
            $dialogsError = $all['error'];
            $sipSet = [];
            foreach ($sipUsers as $su) {
                $sipSet[strtolower((string) ($su['username'] ?? ''))] = true;
            }
            foreach ($all['dialogs'] as $d) {
                $u = strtolower(trim((string) ($d['sip_user'] ?? $d['from_user'] ?? '')));
                if ($u !== '' && isset($sipSet[$u])) {
                    $dialogs[] = $d;
                }
            }
        } catch (\Throwable $e) {
            $dialogsError = $e->getMessage();
        }

        // Existing ConnexCS-style per-SIP Stats tab (main) — keep alongside page chrome.
        $svc = new UserSipStatsService($pdo);
        $sips = $svc->sipAccounts($cid, $this->scope($r));
        $activeSip = (int) ($r->query('sip') ?? 0);
        if ($activeSip <= 0 && $sips !== []) {
            $activeSip = (int) $sips[0]['id'];
        }
        $window = UserSipStatsService::normalizeMinutes((int) ($r->query('window') ?? 5));
        $filters = [
            'disposition' => (string) ($r->query('disposition') ?? ''),
            'trunk_id' => (int) ($r->query('trunk_id') ?? 0),
        ];
        $pack = $activeSip > 0
            ? $svc->forSip($cid, $activeSip, $this->scope($r), $window, 100, $filters)
            : null;

        return [
            'customerPage' => true,
            'customerBalance' => $balance,
            'customerReserved' => $reserved,
            'customerCurrency' => $currency,
            'customerConcurrent' => $cc,
            'customerLiveUrl' => url('/api/live/concurrent?customer_id=' . $cid),
            'sipUsers' => $sipUsers,
            'sipLivePollUrl' => url('/api/live/sip-presence'),
            'userCapActive' => $capSummary['cap_active'],
            'userCapLabel' => $capSummary['cap_label'],
            'userPpActive' => $ppSummary['pp_active'],
            'userPpLabel' => $ppSummary['pp_label'],
            'ipEndpoints' => $ipEndpoints,
            'customerPayments' => $payments,
            'customerRatePlan' => $ratePlanMeta,
            'customerRates' => $customerRates,
            'customerCdrs' => $cdrs,
            'customerLatestSipId' => $latestSipId,
            'customerLatestTrunkId' => $latestTrunkId,
            'customerLatestDisposition' => $latestDisposition,
            'customerLatestTrunkOptions' => $latestTrunkOptions,
            'customerDids' => $dids,
            'customerDialogs' => $dialogs,
            'customerDialogsError' => $dialogsError,
            'showUserStats' => true,
            'userStatsCustomerId' => $cid,
            'userStatsSips' => $sips,
            'userStatsActiveSip' => $activeSip,
            'userStatsWindow' => $window,
            'userStatsPack' => $pack,
            'userStatsApiUrl' => '/users/' . $cid . '/sip-stats',
        ];
    }

    /**
     * Header CAP pill: any active SIP with a rate CAP (named when multiple).
     *
     * @param list<array<string,mixed>> $sipUsers
     * @return array{cap_active:bool,cap_label:string}
     */
    private function userSipCapSummary(array $sipUsers): array
    {
        $caps = [];
        foreach ($sipUsers as $su) {
            if (($su['status'] ?? '') !== 'active') {
                continue;
            }
            $cap = trim((string) ($su['rate_cap'] ?? ''));
            if ($cap === '' || !is_numeric($cap) || (float) $cap <= 0) {
                continue;
            }
            $fmt = rtrim(rtrim(number_format((float) $cap, 8, '.', ''), '0'), '.');
            $type = strtolower(trim((string) ($su['rate_cap_type'] ?? '')));
            $typeLbl = $type === 'inter' ? 'Inter' : ($type === 'intra' ? 'Intra' : '');
            $name = (string) ($su['username'] ?? 'sip');
            $caps[] = $name . ' @ ' . $fmt . ($typeLbl !== '' ? ' ' . $typeLbl : '');
        }
        return [
            'cap_active' => $caps !== [],
            'cap_label' => $caps === [] ? '' : implode(' · ', array_slice($caps, 0, 3))
                . (count($caps) > 3 ? ' +' . (count($caps) - 3) : ''),
        ];
    }

    /**
     * Header PP pill: plan prefixes on the user’s rate plan (shared by all SIP accounts).
     *
     * @return array{pp_active:bool,pp_label:string}
     */
    private function userPlanPrefixSummary(\PDO $pdo, int $customerId, int $ratePlanId): array
    {
        $labels = [];
        try {
            if ($ratePlanId <= 0) {
                $st = $pdo->prepare('SELECT rate_plan_id FROM customers WHERE id = ? LIMIT 1');
                $st->execute([$customerId]);
                $ratePlanId = (int) ($st->fetchColumn() ?: 0);
            }
            if ($ratePlanId > 0) {
                $st = $pdo->prepare(
                    "SELECT prefix, name FROM plan_prefixes
                     WHERE rate_plan_id = ? AND status = 'active'
                     ORDER BY prefix ASC LIMIT 20"
                );
                $st->execute([$ratePlanId]);
                foreach ($st->fetchAll(\PDO::FETCH_ASSOC) ?: [] as $row) {
                    $pp = trim((string) ($row['prefix'] ?? ''));
                    if ($pp === '') {
                        continue;
                    }
                    $name = trim((string) ($row['name'] ?? ''));
                    $labels[] = $name !== '' && $name !== $pp ? ($pp . ' · ' . $name) : $pp;
                }
            }
        } catch (\Throwable) {
        }
        return [
            'pp_active' => $labels !== [],
            'pp_label' => $labels === [] ? '' : implode(' · ', array_slice($labels, 0, 4))
                . (count($labels) > 4 ? ' +' . (count($labels) - 4) : ''),
        ];
    }

    /** Best-effort plaintext from Dynamic SIP password_enc (same password at create). */
    private function sipPasswordPlainForCustomer(int $customerId, string $portalName): string
    {
        try {
            $st = $this->db()->prepare(
                "SELECT password_enc, username FROM sip_accounts
                 WHERE customer_id = ? AND connection_mode = 'dynamic'
                   AND password_enc IS NOT NULL AND TRIM(password_enc) <> ''
                 ORDER BY id ASC LIMIT 5"
            );
            $st->execute([$customerId]);
            $rows = $st->fetchAll(\PDO::FETCH_ASSOC) ?: [];
            if ($rows === []) {
                return '';
            }
            $want = $this->sipUsernameFromPortalName($portalName, $customerId);
            $pick = $rows[0];
            foreach ($rows as $row) {
                if (strcasecmp((string) ($row['username'] ?? ''), $want) === 0) {
                    $pick = $row;
                    break;
                }
            }
            $enc = trim((string) ($pick['password_enc'] ?? ''));
            return $enc !== '' ? Crypto::decrypt($enc) : '';
        } catch (\Throwable) {
            return '';
        }
    }

    protected function enrichRows(Request $r, array $rows): array
    {
        if ($rows === []) {
            return $rows;
        }
        $ids = array_map(static fn ($row) => (int) $row['id'], $rows);
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $bal = [];
        try {
            $st = $this->db()->prepare("SELECT customer_id, balance FROM balances WHERE customer_id IN ({$ph})");
            $st->execute($ids);
            foreach ($st->fetchAll(\PDO::FETCH_ASSOC) ?: [] as $b) {
                $bal[(int) $b['customer_id']] = (string) $b['balance'];
            }
        } catch (\Throwable) {
        }
        foreach ($rows as &$row) {
            $id = (int) $row['id'];
            $row['balance'] = $bal[$id] ?? '0.000000';
        }
        unset($row);
        return $rows;
    }

    protected function prepare(Request $r, array $data, ?array $existing): array
    {
        $scope = $this->scope($r);
        if ($scope->role === 'reseller') {
            $data['reseller_id'] = $scope->resellerId;
        } elseif (!$scope->isStaff()) {
            throw new \DomainException('Not permitted.');
        } else {
            // Reseller portal UI is disabled for now — keep existing assignment on edit, leave null on create.
            unset($data['reseller_id']);
        }

        $pw = isset($data['portal_password']) ? (string) $data['portal_password'] : '';
        unset($data['portal_password']);
        $r->setAttr('_portal_password', $pw);

        $email = trim((string) ($data['contact_email'] ?? ''));
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new \DomainException('Email is required for portal login.');
        }
        $notifyEmail = trim((string) ($data['email_address'] ?? ''));
        if ($notifyEmail === '') {
            $data['email_address'] = null;
        } elseif (!filter_var($notifyEmail, FILTER_VALIDATE_EMAIL)) {
            throw new \DomainException('Email address in Personal information must be a valid email.');
        } else {
            $data['email_address'] = mb_strtolower($notifyEmail);
        }
        if ($existing === null && $pw === '') {
            throw new \DomainException('Portal password is required when creating a user.');
        }

        $data = $this->autoCode($data, $existing, 'customers');
        if ($existing === null) {
            $data['currency'] = $data['currency'] ?? 'USD';
            $data['timezone'] = $data['timezone'] ?? 'UTC';
            $data['media_policy'] = null;
            $data['recording_enabled'] = $data['recording_enabled'] ?? 0;
        }
        $data['is_demo'] = $existing['is_demo'] ?? 0;
        $data['status'] = \Ownswitch\Support\CustomerAccountStatus::normalize(
            (string) ($data['status'] ?? ($existing['status'] ?? 'active'))
        );
        // Trunk groups belong on SIP users (override tariff), not on the account.
        if ($existing === null) {
            $data['routing_plan_id'] = null;
        } else {
            unset($data['routing_plan_id']);
        }
        return $data;
    }

    protected function afterSave(Request $r, int $id, array $data, ?array $existing): ?string
    {
        $this->db()->prepare('INSERT IGNORE INTO balances (customer_id, balance, reserved) VALUES (?,0,0)')->execute([$id]);

        $row = $this->repo()->findInternal($id);
        if ($row === null) {
            return null;
        }
        $pw = $r->attr('_portal_password');
        $plain = is_string($pw) && $pw !== '' ? $pw : null;
        $users = new UserRepository($this->db());
        $res = $users->upsertCustomerPortal(
            $id,
            (string) ($row['contact_email'] ?? ''),
            (string) ($row['name'] ?? ''),
            $plain,
            isset($row['reseller_id']) && $row['reseller_id'] !== null ? (int) $row['reseller_id'] : null,
            (string) ($row['status'] ?? 'active'),
        );
        if (!$res['ok']) {
            App::session()->flash('warning', 'User saved, but portal login failed: ' . $res['detail']);
            return null;
        }
        // Refresh OpenSIPS allow_calls when prepaid balance / status changes
        OpensipsProvisioner::fromConfig()->refreshAllowCallsForCustomer($id);

        $msg = $res['detail'] . ' Sign in with username or email + portal password.';
        // On create only: Dynamic SIP peer with same username + portal password (admin can edit later).
        if ($existing === null && is_string($plain) && $plain !== '') {
            $sipMsg = $this->createDefaultSipAccount(
                $id,
                (string) ($row['name'] ?? ''),
                $plain,
                (string) ($row['status'] ?? 'active')
            );
            if ($sipMsg !== null) {
                $msg .= ' ' . $sipMsg;
            }
        }
        return $msg;
    }

    /**
     * Create one Dynamic sip_accounts row with minimum defaults (same username/password as portal).
     * Picks a free username if the preferred id is taken. Does not modify existing SIP peers.
     */
    private function createDefaultSipAccount(int $customerId, string $name, string $plainPassword, string $customerStatus): ?string
    {
        $base = $this->sipUsernameFromPortalName($name, $customerId);
        if ($base === '') {
            App::session()->flash('warning', 'User saved, but SIP user was not auto-created (invalid username). Add one under SIP Users.');
            return null;
        }
        $domain = (string) App::config('app.integrations.opensips.sip_domain', 'sip.example.test');
        $username = $this->allocateSipUsername($base, $domain, $customerId);
        if ($username === '') {
            App::session()->flash('warning', 'User saved, but no free SIP username was available. Add one under SIP Users.');
            return null;
        }

        try {
            [$ha1, $ha1b] = OpensipsProvisioner::ha1($username, $domain, $plainPassword);
            $enc = Crypto::encrypt($plainPassword);
        } catch (\Throwable $e) {
            App::session()->flash('warning', 'User saved, but SIP password could not be stored: ' . mb_substr($e->getMessage(), 0, 160));
            return null;
        }

        // Keep SIP peer Active — customer Suspended/Closed blocks dialing in prepare (CDR rules).
        $sipStatus = 'active';
        $codecs = SipCodecs::defaultStorage($this->db());

        // Minimum Dynamic SIP peer — backtick `qualify` (MySQL reserved). Other NOT NULL cols use table defaults.
        try {
            $this->db()->prepare(
                "INSERT INTO sip_accounts
                    (customer_id, username, domain, ha1, ha1b, password_enc, password_changed_at,
                     sip_host, connection_mode, sip_port, codecs, `qualify`, dtmfmode, dtmf_pass,
                     max_channels, max_cps, max_call_duration, caller_id_mode, dst_format, media_policy, status)
                 VALUES
                    (?,?,?,?,?,?,UTC_TIMESTAMP(),
                     'dynamic','dynamic',5060,?,'no','RFC2833','yes',
                     2,1,0,'passthrough','as_is','relay',?)"
            )->execute([$customerId, $username, $domain, $ha1, $ha1b, $enc, $codecs, $sipStatus]);
            $sipId = (int) $this->db()->lastInsertId();
        } catch (\Throwable $e) {
            error_log('[ownswitch] auto SIP insert: ' . $e->getMessage());
            App::session()->flash(
                'warning',
                'User saved, but SIP user insert failed: ' . mb_substr($e->getMessage(), 0, 180)
                . ' Add one under SIP Users.'
            );
            return null;
        }

        $prov = OpensipsProvisioner::fromConfig();
        if ($prov->enabled() && $sipStatus === 'active') {
            try {
                $row = [
                    'username' => $username,
                    'domain' => $domain,
                    'ha1' => $ha1,
                    'ha1b' => $ha1b,
                    'status' => 'active',
                    'connection_mode' => 'dynamic',
                    'sip_host' => 'dynamic',
                    'sip_port' => 5060,
                    'max_channels' => 2,
                    'max_cps' => 1,
                    'caller_id_mode' => 'passthrough',
                    'dtmf_pass' => 'yes',
                    'dst_format' => 'as_is',
                    'media_policy' => null, // inherit Settings → Default media policy
                    'codecs' => $codecs,
                    '_plain_password' => $plainPassword,
                ];
                $effective = \Ownswitch\Support\MediaPolicy::resolve(null, $this->db());
                $prov->upsertSubscriber($username, $domain, $ha1, $ha1b, $row);
                $prov->syncSipPeerProfile(
                    $username,
                    $effective === 'record' ? 'record' : $effective,
                    2,
                    $row
                );
                $prov->reloadAddresses();
            } catch (\Throwable $e) {
                error_log('[ownswitch] auto SIP provision: ' . $e->getMessage());
                App::session()->flash('warning', 'SIP user saved in portal; OpenSIPS provision warning: ' . mb_substr($e->getMessage(), 0, 160));
            }
        }

        $note = $username !== $base ? " (preferred “{$base}” was taken)" : '';
        return "Dynamic SIP user “{$username}”{$note} created (id {$sipId}) with the same password — edit under SIP Users anytime.";
    }

    /** Map portal Username → SIP id (A-Za-z0-9._- , 3–64). */
    private function sipUsernameFromPortalName(string $name, int $customerId): string
    {
        $base = strtolower(trim($name));
        $base = preg_replace('/[^a-z0-9._-]+/', '_', $base) ?? '';
        $base = trim($base, '._-');
        if (strlen($base) < 3) {
            $base = 'user' . $customerId;
        }
        if (strlen($base) > 64) {
            $base = substr($base, 0, 64);
            $base = rtrim($base, '._-');
        }
        if (!preg_match('/^[A-Za-z0-9._-]{3,64}$/', $base)) {
            $base = 'user' . $customerId;
        }
        return $base;
    }

    /** Prefer $base; if taken, try base_id / base_2 … */
    private function allocateSipUsername(string $base, string $domain, int $customerId): string
    {
        $candidates = [$base, $base . '_' . $customerId];
        for ($i = 2; $i <= 50; $i++) {
            $suffix = '_' . $i;
            $trim = 64 - strlen($suffix);
            if ($trim < 3) {
                break;
            }
            $candidates[] = substr($base, 0, $trim) . $suffix;
        }
        foreach ($candidates as $u) {
            if (!preg_match('/^[A-Za-z0-9._-]{3,64}$/', $u)) {
                continue;
            }
            try {
                $st = $this->db()->prepare(
                    'SELECT id FROM sip_accounts WHERE username = ? AND domain = ? LIMIT 1'
                );
                $st->execute([$u, $domain]);
                if (!$st->fetchColumn()) {
                    // Also avoid username-only collisions when schema has UNIQUE(username)
                    $st2 = $this->db()->prepare('SELECT id FROM sip_accounts WHERE username = ? LIMIT 1');
                    $st2->execute([$u]);
                    if (!$st2->fetchColumn()) {
                        return $u;
                    }
                }
            } catch (\Throwable $e) {
                error_log('[ownswitch] auto SIP username allocate: ' . $e->getMessage());
                return '';
            }
        }
        return '';
    }

    protected function beforeDelete(Request $r, array $row): ?string
    {
        $id = (int) $row['id'];
        $pdo = $this->db();

        $sipUsers = [];
        try {
            $st = $pdo->prepare('SELECT id, username, domain FROM sip_accounts WHERE customer_id = ?');
            $st->execute([$id]);
            $sipUsers = $st->fetchAll(\PDO::FETCH_ASSOC) ?: [];
        } catch (\PDOException) {
        }

        // DDL must run outside a transaction — MySQL implicitly commits on CREATE TABLE,
        // which previously left commit() with "There is no active transaction".
        $this->ensureCustomerBalanceArchiveTable($pdo);

        $pdo->beginTransaction();
        try {
            // Preserve CDRs, report rollups, ledger/refill history (do NOT delete or null customer_id).
            // Archive the live balance snapshot, then remove only operational rows.
            $this->archiveCustomerBalance($pdo, $row);
            $identity = new \Ownswitch\Services\Cdr\CdrIdentityService($pdo);
            $identity->rememberCustomer($id, (string) ($row['name'] ?? ''));
            foreach ($sipUsers as $sipUser) {
                $identity->rememberSipAccount(
                    (int) ($sipUser['id'] ?? 0),
                    (string) ($sipUser['username'] ?? ''),
                    $id,
                    (string) ($row['name'] ?? '')
                );
            }

            try {
                $pdo->prepare('UPDATE vouchers SET used_by_customer_id = NULL WHERE used_by_customer_id = ?')->execute([$id]);
            } catch (\PDOException) {
            }

            // Child rows of sip_accounts (FK without CASCADE) must go first.
            $sipIds = array_values(array_filter(array_map(
                static fn (array $s): int => (int) ($s['id'] ?? 0),
                $sipUsers
            )));
            if ($sipIds !== []) {
                $ph = implode(',', array_fill(0, count($sipIds), '?'));
                foreach (['sip_account_cli_restrictions'] as $child) {
                    try {
                        $pdo->prepare("DELETE FROM `{$child}` WHERE sip_account_id IN ({$ph})")->execute($sipIds);
                    } catch (\PDOException $e) {
                        error_log('[ownswitch] user delete cleanup ' . $child . ': ' . $e->getMessage());
                    }
                }
                try {
                    $pdo->prepare("UPDATE did_assignments SET sip_account_id = NULL WHERE sip_account_id IN ({$ph})")->execute($sipIds);
                } catch (\PDOException $e) {
                    error_log('[ownswitch] user delete did sip null: ' . $e->getMessage());
                }
            }

            foreach (
                [
                    'did_assignments',
                    'customer_rate_overrides',
                    'destination_policies',
                    'recordings',
                    'balance_reservations',
                    'balances',
                    'ip_endpoints',
                    'sip_accounts',
                    'users',
                ] as $table
            ) {
                try {
                    $pdo->prepare("DELETE FROM `{$table}` WHERE customer_id = ?")->execute([$id]);
                } catch (\PDOException $e) {
                    error_log('[ownswitch] user delete cleanup ' . $table . ': ' . $e->getMessage());
                    if (in_array($table, ['sip_accounts', 'balances', 'users'], true)) {
                        throw $e;
                    }
                }
            }
            // Confirm SIP users are gone before removing the customer row.
            $left = $pdo->prepare('SELECT COUNT(*) FROM sip_accounts WHERE customer_id = ?');
            $left->execute([$id]);
            if ((int) $left->fetchColumn() > 0) {
                throw new \RuntimeException('SIP users could not be deleted for this account.');
            }
            if ($pdo->inTransaction()) {
                $pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return 'Cannot delete User: ' . mb_substr($e->getMessage(), 0, 200);
        }

        // Best-effort OpenSIPS cleanup for removed SIP peers
        try {
            $prov = \Ownswitch\Integrations\OpenSIPS\OpensipsProvisioner::fromConfig();
            if ($prov->enabled()) {
                foreach ($sipUsers as $s) {
                    $prov->removeSubscriber((string) $s['username'], (string) $s['domain']);
                    $prov->removeSipPeerProfile((string) $s['username']);
                }
            }
        } catch (\Throwable) {
        }

        return null;
    }

    private function ensureCustomerBalanceArchiveTable(\PDO $pdo): void
    {
        try {
            $pdo->exec(
                'CREATE TABLE IF NOT EXISTS customer_balance_archives (
                    id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                    customer_id     BIGINT UNSIGNED NOT NULL,
                    customer_name   VARCHAR(120) NOT NULL DEFAULT \'\',
                    customer_code   VARCHAR(64) NULL,
                    balance         DECIMAL(18,6) NOT NULL DEFAULT 0,
                    reserved        DECIMAL(18,6) NOT NULL DEFAULT 0,
                    currency        CHAR(3) NOT NULL DEFAULT \'USD\',
                    deleted_at      DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
                    KEY ix_cba_customer (customer_id),
                    KEY ix_cba_deleted (deleted_at)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
            );
        } catch (\Throwable $e) {
            error_log('[ownswitch] balance archive schema: ' . $e->getMessage());
        }
    }

    /**
     * Snapshot final wallet into customer_balance_archives (ledger refill/charge rows stay forever).
     *
     * @param array<string,mixed> $customer
     */
    private function archiveCustomerBalance(\PDO $pdo, array $customer): void
    {
        $id = (int) $customer['id'];
        $balance = '0.000000';
        $reserved = '0.000000';
        try {
            $st = $pdo->prepare('SELECT balance, reserved FROM balances WHERE customer_id = ? LIMIT 1');
            $st->execute([$id]);
            $row = $st->fetch(\PDO::FETCH_ASSOC);
            if (is_array($row)) {
                $balance = (string) ($row['balance'] ?? '0');
                $reserved = (string) ($row['reserved'] ?? '0');
            }
        } catch (\PDOException) {
        }

        $currency = (string) ($customer['currency'] ?? 'USD');
        if ($currency === '') {
            $currency = 'USD';
        }
        try {
            $pdo->prepare(
                'INSERT INTO customer_balance_archives
                    (customer_id, customer_name, customer_code, balance, reserved, currency)
                 VALUES (?,?,?,?,?,?)'
            )->execute([
                $id,
                mb_substr((string) ($customer['name'] ?? ''), 0, 120),
                isset($customer['code']) ? mb_substr((string) $customer['code'], 0, 64) : null,
                $balance,
                $reserved,
                $currency,
            ]);
        } catch (\Throwable $e) {
            error_log('[ownswitch] balance archive insert: ' . $e->getMessage());
        }
    }

    /** JSON: window ASR/ACD + filtered CDRs for one SIP of this user. */
    public function sipStats(Request $r, array $p = []): Response
    {
        $cid = (int) ($p['id'] ?? 0);
        $row = $this->repo()->find($cid, $this->scope($r));
        if ($row === null) {
            return Response::json(['ok' => false, 'error' => 'Not found'], 404);
        }
        $sipId = (int) ($r->query('sip') ?? ($p['sip'] ?? 0));
        if ($sipId <= 0) {
            return Response::json(['ok' => false, 'error' => 'Missing sip'], 400);
        }
        $window = UserSipStatsService::normalizeMinutes((int) ($r->query('window') ?? 5));
        $filters = [
            'disposition' => (string) ($r->query('disposition') ?? ''),
            'trunk_id' => (int) ($r->query('trunk_id') ?? 0),
        ];
        $pack = (new UserSipStatsService($this->db()))->forSip($cid, $sipId, $this->scope($r), $window, 100, $filters);
        if (($pack['sip'] ?? null) === null) {
            return Response::json(['ok' => false, 'error' => 'SIP not found'], 404);
        }
        foreach ($pack['calls'] as &$call) {
            $call['setup_at_local'] = fmt_local((string) ($call['setup_at'] ?? ''));
            $call['duration_label'] = fmt_talk($call['duration'] ?? 0, $call['duration_ms'] ?? null);
            $call['talk_label'] = $call['duration_label'];
        }
        unset($call);
        $pack['charged_label'] = fmt_money((string) ($pack['charged'] ?? '0'), 4);
        $pack['profit_label'] = fmt_money((string) ($pack['profit'] ?? '0'), 4);
        $acdSec = (int) round((float) ($pack['acd'] ?? 0));
        $pack['acd_label'] = $acdSec < 60
            ? ($acdSec . 's')
            : (intdiv($acdSec, 60) . 'm ' . ($acdSec % 60) . 's');
        return Response::json(['ok' => true] + $pack);
    }
}

