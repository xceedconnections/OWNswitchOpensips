<?php

declare(strict_types=1);

use Ownswitch\Controllers\AuditLogController;
use Ownswitch\Controllers\AuthController;
use Ownswitch\Controllers\BillingController;
use Ownswitch\Controllers\CarrierController;
use Ownswitch\Controllers\CallerIdGroupController;
use Ownswitch\Controllers\CliRestrictionController;
use Ownswitch\Controllers\CdrController;
use Ownswitch\Controllers\CustomRateController;
use Ownswitch\Controllers\CustomerController;
use Ownswitch\Controllers\DashboardController;
use Ownswitch\Controllers\DesktopApiController;
use Ownswitch\Controllers\DesktopApiSettingsController;
use Ownswitch\Controllers\DialerController;
use Ownswitch\Controllers\DestinationPolicyController;
use Ownswitch\Controllers\DncController;
use Ownswitch\Controllers\FeatureAccessController;
use Ownswitch\Controllers\FirewallController;
use Ownswitch\Controllers\FraudController;
use Ownswitch\Controllers\InvoiceController;
use Ownswitch\Controllers\IpAuthController;
use Ownswitch\Controllers\LedgerController;
use Ownswitch\Controllers\LiveMetricsController;
use Ownswitch\Controllers\ModuleScaffoldController;
use Ownswitch\Controllers\MyRatesController;
use Ownswitch\Controllers\OnlinePaymentController;
use Ownswitch\Controllers\PaymentController;
use Ownswitch\Controllers\PaymentSettingsController;
use Ownswitch\Controllers\ChatboxSettingsController;
use Ownswitch\Controllers\PaymentWebhookController;
use Ownswitch\Controllers\PlanPrefixController;
use Ownswitch\Controllers\AreaCodeController;
use Ownswitch\Controllers\AreaCodeImportController;
use Ownswitch\Controllers\PrefixController;
use Ownswitch\Controllers\RatePlanController;
use Ownswitch\Controllers\RecordingController;
use Ownswitch\Controllers\ReportController;
use Ownswitch\Controllers\BackupRestoreController;
use Ownswitch\Controllers\RestartController;
use Ownswitch\Controllers\SystemToolsController;
use Ownswitch\Controllers\RoutingController;
use Ownswitch\Controllers\SettingsController;
use Ownswitch\Controllers\SslController;
use Ownswitch\Controllers\StirShakenController;
use Ownswitch\Controllers\UserAccessController;
use Ownswitch\Controllers\WebrtcSettingsController;
use Ownswitch\Controllers\VersionController;
use Ownswitch\Controllers\VoucherController;
use Ownswitch\Controllers\VoucherRedeemController;
use Ownswitch\Controllers\SipUserController;
use Ownswitch\Controllers\StatsController;
use Ownswitch\Controllers\SystemController;
use Ownswitch\Controllers\TariffController;
use Ownswitch\Controllers\CallsOnlineController;
use Ownswitch\Controllers\DialLabController;
use Ownswitch\Controllers\DidController;
use Ownswitch\Controllers\DidShopController;
use Ownswitch\Controllers\DiskCleanController;
use Ownswitch\Controllers\DocsController;
use Ownswitch\Controllers\PrefixImportController;
use Ownswitch\Controllers\TariffImportController;
use Ownswitch\Http\Response;
use Ownswitch\Router;
use Ownswitch\Support\Menu;

/** @var Router $router */

$role = static fn (array $roles): string => 'role:' . implode(',', $roles);
$STAFF = $role(Menu::STAFF);

/** Register list/create/store/edit/update/delete for a CrudController instance. */
$crud = static function (Router $router, string $prefix, object $c, string $roles): void {
    $router->get($prefix, [$c, 'index'], [$roles]);
    $router->get($prefix . '/create', [$c, 'create'], [$roles]);
    $router->post($prefix, [$c, 'store'], [$roles]);
    $router->get($prefix . '/{id}/edit', [$c, 'edit'], [$roles]);
    $router->post($prefix . '/{id}', [$c, 'update'], [$roles]);
    $router->post($prefix . '/{id}/delete', [$c, 'destroy'], [$roles]);
};

// ---- public ----
$router->group('', ['csrf'], function (Router $r): void {
    $r->get('/login', [AuthController::class, 'loginForm']);
    $r->post('/login', [AuthController::class, 'login']);
    // Login page + header branding (no session required)
    $r->get('/branding/logo', [SettingsController::class, 'logo']);
    // STIR/SHAKEN x5u — carriers fetch the public certificate PEM (no session)
    $stirPublic = new StirShakenController();
    $r->get('/stir/cert/{token}', [$stirPublic, 'publicPem']);
});

// Stripe webhooks (signature-verified; no session CSRF)
$router->group('', [], function (Router $r): void {
    $hooks = new PaymentWebhookController();
    $r->post('/webhooks/stripe', [$hooks, 'stripe']);
});

// ---- Windows Softphone / Desktop API (Bearer token; no session CSRF) ----
$router->group('', [], function (Router $r): void {
    $desk = new DesktopApiController();
    $r->post('/api/desktop/login', [$desk, 'login']);
});
$router->group('', ['desktop_auth'], function (Router $r): void {
    $desk = new DesktopApiController();
    $r->post('/api/desktop/logout', [$desk, 'logout']);
    $r->get('/api/desktop/me', [$desk, 'me']);
    $r->get('/api/desktop/cdrs', [$desk, 'cdrs']);
    $r->get('/api/desktop/reports/summary', [$desk, 'reportsSummary']);
    $r->get('/api/desktop/billing', [$desk, 'billing']);
    $r->post('/api/desktop/dialer/credentials', [$desk, 'dialerCredentials']);
    $r->post('/api/desktop/dialer/history', [$desk, 'dialerHistory']);
    $r->get('/api/desktop/dialer/engine', [$desk, 'dialerEngine']);
});

// ---- authenticated (session + tenant scope + feature gates + CSRF on all unsafe methods) ----
$router->group('', ['auth', 'tenant', 'features', 'csrf'], function (Router $r) use ($crud, $role, $STAFF): void {
    $r->post('/logout', [AuthController::class, 'logout']);
    $r->get('/', [DashboardController::class, 'index']);
    $r->get('/api/dashboard/section', [DashboardController::class, 'section'], [$STAFF]);
    $r->get('/account/password', [AuthController::class, 'passwordForm']);
    $r->post('/account/password', [AuthController::class, 'passwordChange']);
    $r->get('/account/profile', [AuthController::class, 'profileForm']);
    $r->post('/account/profile', [AuthController::class, 'profileSave']);

    // Live metrics (10s poll) — host for staff, concurrent for customers
    $live = new LiveMetricsController();
    $r->get('/api/live/host', [$live, 'host'], [$STAFF]);
    $r->get('/api/live/concurrent', [$live, 'concurrent'], [$role(Menu::SIP_USERS)]);
    $r->get('/api/live/dial-stats', [$live, 'dialStats'], [$role(Menu::SIP_USERS)]);
    $r->get('/api/live/sip-presence', [$live, 'sipPresence'], [$role(Menu::SIP_USERS)]);

    // Clients — Magnus Users (+ legacy /customers redirects)
    $users = new CustomerController();
    $crud($r, '/users', $users, $role(Menu::RESELLER_UP));
    $r->get('/users/{id}/sip-stats', [$users, 'sipStats'], [$role(Menu::RESELLER_UP)]);
    $r->get('/customers', static fn () => Response::redirect(url('/users')));
    $r->get('/customers/create', static fn () => Response::redirect(url('/users/create')));
    $r->get('/customers/{id}/edit', static function ($req, array $p) {
        return Response::redirect(url('/users/' . (int) $p['id'] . '/edit'));
    });
    $crud($r, '/sip-users', new SipUserController(), $role(Menu::SIP_USERS));
    $dialer = new DialerController();
    $r->get('/web-dialer', [$dialer, 'index'], [$role(Menu::SIP_USERS)]);
    $r->post('/web-dialer/credentials', [$dialer, 'credentials'], [$role(Menu::SIP_USERS)]);
    $r->post('/web-dialer/history', [$dialer, 'history'], [$role(Menu::SIP_USERS)]);
    $r->get('/dialer', static fn () => Response::redirect(url('/web-dialer')));
    $r->post('/dialer/credentials', static fn () => Response::redirect(url('/web-dialer')));
    $callsOnline = new CallsOnlineController();
    $r->get('/calls-online', [$callsOnline, 'index'], [$role(Menu::SIP_USERS)]);
    $r->post('/calls-online/hangup', [$callsOnline, 'hangup'], [$role(Menu::SIP_USERS)]);
    $r->post('/calls-online/hangup-bulk', [$callsOnline, 'hangupBulk'], [$role(Menu::SIP_USERS)]);
    $r->post('/calls-online/monitor', [$callsOnline, 'monitor'], [$STAFF]);
    $r->post('/calls-online/monitor-ext', [$callsOnline, 'saveMonitorExt'], [$STAFF]);
    $r->get('/calls-online/spy-phone', [$callsOnline, 'spyPhone'], [$STAFF]);
    $r->post('/calls-online/spy-credentials', [$callsOnline, 'spyCredentials'], [$STAFF]);
    $r->post('/calls-online/spy-answer', [$callsOnline, 'spyAnswer'], [$STAFF]);
    $r->get('/calls-online/spy-pending', [$callsOnline, 'spyPending'], [$STAFF]);
    $r->post('/calls-online/spy-pending', [$callsOnline, 'spyPending'], [$STAFF]);
    $dialLab = new DialLabController();
    $r->get('/dial-lab', [$dialLab, 'index'], [$STAFF]);
    $r->post('/dial-lab/start', [$dialLab, 'start'], [$STAFF]);
    $r->post('/dial-lab/stop', [$dialLab, 'stop'], [$STAFF]);
    $r->post('/dial-lab/cps-burst', [$dialLab, 'cpsBurst'], [$STAFF]);
    $r->post('/dial-lab/check', [$dialLab, 'checkLimit'], [$STAFF]);
    $crud($r, '/ip-endpoints', new IpAuthController(), $role(Menu::SIP_USERS)); // IP allowlist
    // Legacy /ip-auth bookmarks. Create goes to SIP Users (IP-based), not IP Endpoints.
    $r->get('/ip-auth', static fn () => Response::redirect(url('/ip-endpoints')));
    $r->get('/ip-auth/create', static function ($req) {
        $q = ['connection_mode' => 'ip'];
        $cid = is_object($req) && method_exists($req, 'query') ? $req->query('customer_id') : ($_GET['customer_id'] ?? null);
        if (is_string($cid) && ctype_digit($cid)) {
            $q['customer_id'] = $cid;
        } elseif (is_int($cid) && $cid > 0) {
            $q['customer_id'] = (string) $cid;
        }
        return Response::redirect(url('/sip-users/create?' . http_build_query($q)));
    });
    $r->get('/ip-auth/{id}/edit', static function ($req, array $p) {
        return Response::redirect(url('/ip-endpoints/' . (int) $p['id'] . '/edit'));
    });
    $r->get('/ip-auth/{rest}', static fn () => Response::redirect(url('/ip-endpoints')));
    $cidGroups = new CallerIdGroupController();
    $crud($r, '/callerid-groups', $cidGroups, $STAFF);
    $r->get('/callerid-groups/{id}/export', [$cidGroups, 'exportNumbers'], [$STAFF]);
    $r->post('/callerid-groups/{id}/import', [$cidGroups, 'importNumbers'], [$STAFF]);
    $r->post('/callerid-groups/{id}/numbers', [$cidGroups, 'addNumber'], [$STAFF]);
    $r->post('/callerid-groups/{id}/numbers/bulk-delete', [$cidGroups, 'bulkDelete'], [$STAFF]);
    $r->post('/callerid-groups/{id}/numbers/{numberId}/delete', [$cidGroups, 'deleteNumber'], [$STAFF]);
    $r->get('/my-rates', [MyRatesController::class, 'index'], [$role(Menu::CUSTOMER_RATES)]);
    $r->get('/my-rates/export', [MyRatesController::class, 'export'], [$role(Menu::CUSTOMER_RATES)]);

    // DIDs (inbound)
    $didAdmin = new DidController('dids');
    $didShop = new DidShopController();
    $DID_SHOP = $role(['super_admin', 'admin', 'reseller', 'customer_owner', 'customer_tech']);
    $DID_CONNECT = $role(Menu::SIP_USERS);
    $r->get('/dids/countries', [$didAdmin, 'countries'], [$role(Menu::DID_STAFF)]);
    $r->post('/dids/bulk-add', [$didAdmin, 'bulkStore'], [$role(Menu::DID_STAFF)]);
    $r->post('/dids/bulk-update', [$didAdmin, 'bulkUpdate'], [$role(Menu::DID_STAFF)]);
    $r->post('/dids/bulk-delete', [$didAdmin, 'bulkDestroy'], [$role(Menu::DID_STAFF)]);
    $r->get('/buy-numbers', [$didShop, 'countries'], [$DID_SHOP]);
    $r->get('/buy-numbers/confirm/{id}', [$didShop, 'confirm'], [$role(Menu::CUSTOMER)]);
    $r->get('/buy-numbers/{id}', [$didShop, 'numbers'], [$DID_SHOP]);
    $r->post('/buy-numbers/buy', [$didShop, 'buy'], [$role(Menu::CUSTOMER)]);
    $r->get('/did-connections', [$didShop, 'connections'], [$DID_CONNECT]);
    $r->post('/did-connections/{id}', [$didShop, 'saveConnection'], [$DID_CONNECT]);
    $crud($r, '/did-providers', new DidController('providers'), $role(Menu::DID_STAFF));
    $crud($r, '/dids', $didAdmin, $role(Menu::DID_STAFF));
    $didAssign = new DidController('assignments');
    $r->post('/did-assignments/{id}/renew', [$didAssign, 'renew'], [$role(Menu::DID_VIEW)]);
    $r->post('/did-assignments/{id}/release', [$didAssign, 'release'], [$role(Menu::DID_VIEW)]);
    $crud($r, '/did-assignments', $didAssign, $role(Menu::DID_VIEW));

    // Rates
    $crud($r, '/rate-plans', new RatePlanController(), $STAFF);
    $crud($r, '/plan-prefixes', new PlanPrefixController(), $STAFF);
    $prefixCrud = new PrefixController();
    $crud($r, '/prefixes', $prefixCrud, $STAFF);
    $r->post('/prefixes/bulk-delete', [$prefixCrud, 'bulkDestroy'], [$STAFF]);
    $r->post('/prefixes/bulk-destination-update', [$prefixCrud, 'bulkDestinationUpdate'], [$STAFF]);
    $areaCodes = new AreaCodeController();
    $r->post('/area-codes/bulk-delete', [$areaCodes, 'bulkDestroy'], [$STAFF]);
    $crud($r, '/area-codes', $areaCodes, $STAFF);
    $aci = new AreaCodeImportController();
    $r->get('/area-codes/import', [$aci, 'form'], [$STAFF]);
    $r->get('/area-codes/export', [$aci, 'export'], [$STAFF]);
    $r->post('/area-codes/import/upload', [$aci, 'upload'], [$STAFF]);
    $r->post('/area-codes/import/preview', [$aci, 'preview'], [$STAFF]);
    $r->post('/area-codes/import/commit', [$aci, 'commit'], [$STAFF]);
    $tariffs = new TariffController('customer');
    $r->post('/tariffs/bulk-delete', [$tariffs, 'bulkDestroy'], [$STAFF]);
    $r->post('/tariffs/bulk-rate-update', [$tariffs, 'bulkRateUpdate'], [$STAFF]);
    $crud($r, '/tariffs', $tariffs, $STAFF);
    $crud($r, '/custom-rates', new CustomRateController(), $STAFF);
    $ti = new TariffImportController();
    $r->get('/tariffs/import', [$ti, 'form'], [$STAFF]);
    $r->get('/tariffs/export', [$ti, 'export'], [$STAFF]);
    $r->post('/tariffs/import/upload', [$ti, 'upload'], [$STAFF]);
    $r->post('/tariffs/import/preview', [$ti, 'preview'], [$STAFF]);
    $r->post('/tariffs/import/commit', [$ti, 'commit'], [$STAFF]);
    $pi = new PrefixImportController();
    $r->get('/prefixes/import', [$pi, 'form'], [$STAFF]);
    $r->get('/prefixes/export', [$pi, 'export'], [$STAFF]);
    $r->post('/prefixes/import/upload', [$pi, 'upload'], [$STAFF]);
    $r->post('/prefixes/import/preview', [$pi, 'preview'], [$STAFF]);
    $r->post('/prefixes/import/commit', [$pi, 'commit'], [$STAFF]);

    // Routes — Providers / Trunk Groups / Provider Rates (legacy paths redirect)
    $providers = new CarrierController('carrier');
    $crud($r, '/providers', $providers, $STAFF);
    $r->get('/carriers', static fn () => Response::redirect(url('/providers')));
    $r->get('/carriers/create', static fn () => Response::redirect(url('/providers/create')));
    $r->get('/carriers/{id}/edit', static function ($req, array $p) {
        return Response::redirect(url('/providers/' . (int) $p['id'] . '/edit'));
    });
    $crud($r, '/trunks', new CarrierController('trunk'), $STAFF);
    $providerRates = new TariffController('carrier');
    $r->get('/provider-rates/import', static fn () => Response::redirect(url('/tariffs/import?kind=carrier')));
    $r->get('/provider-rates/export', static function ($req) {
        $oid = (string) ($req->query('owner_id') ?? '');
        if ($oid !== '' && ctype_digit($oid)) {
            return Response::redirect(url('/tariffs/export?kind=carrier&owner_id=' . rawurlencode($oid)));
        }
        return Response::redirect(url('/tariffs/import?kind=carrier'));
    });
    $r->post('/provider-rates/bulk-delete', [$providerRates, 'bulkDestroy'], [$STAFF]);
    $r->post('/provider-rates/bulk-rate-update', [$providerRates, 'bulkRateUpdate'], [$STAFF]);
    $crud($r, '/provider-rates', $providerRates, $STAFF);
    $r->get('/carrier-tariffs', static fn () => Response::redirect(url('/provider-rates')));
    $r->get('/carrier-tariffs/create', static fn () => Response::redirect(url('/provider-rates/create')));
    $r->get('/carrier-tariffs/{id}/edit', static function ($req, array $p) {
        return Response::redirect(url('/provider-rates/' . (int) $p['id'] . '/edit'));
    });
    $sim = new RoutingController('rules');
    $r->get('/routing/simulate', [$sim, 'simulateForm'], [$STAFF]);
    $r->post('/routing/simulate', [$sim, 'simulate'], [$STAFF]);
    $trunkGroups = new RoutingController('plans');
    $crud($r, '/trunk-groups', $trunkGroups, $STAFF);
    $crud($r, '/destination-policies', new DestinationPolicyController(), $STAFF);
    $cli = new CliRestrictionController();
    $r->get('/cli-restrictions', [$cli, 'index'], [$STAFF]);
    $r->get('/cli-restrictions/create', [$cli, 'create'], [$STAFF]);
    $r->post('/cli-restrictions', [$cli, 'store'], [$STAFF]);
    $r->get('/cli-restrictions/{id}', [$cli, 'numbers'], [$STAFF]);
    $r->post('/cli-restrictions/{id}', [$cli, 'update'], [$STAFF]);
    $r->post('/cli-restrictions/{id}/delete', [$cli, 'destroy'], [$STAFF]);
    $r->post('/cli-restrictions/{id}/numbers', [$cli, 'addNumbers'], [$STAFF]);
    $r->post('/cli-restrictions/{id}/numbers/{numberId}/delete', [$cli, 'deleteNumber'], [$STAFF]);
    $dnc = new DncController();
    $r->get('/dnc', [$dnc, 'index'], [$STAFF]);
    $r->get('/dnc/create', [$dnc, 'create'], [$STAFF]);
    $r->post('/dnc', [$dnc, 'store'], [$STAFF]);
    $r->get('/dnc/{id}', [$dnc, 'numbers'], [$STAFF]);
    $r->get('/dnc/{id}/edit', [$dnc, 'edit'], [$STAFF]);
    $r->post('/dnc/{id}', [$dnc, 'update'], [$STAFF]);
    $r->post('/dnc/{id}/delete', [$dnc, 'destroy'], [$STAFF]);
    $r->post('/dnc/{id}/numbers', [$dnc, 'addNumber'], [$STAFF]);
    $r->post('/dnc/{id}/numbers/delete', [$dnc, 'deleteNumbers'], [$STAFF]);
    $r->get('/dnc/{id}/import', [$dnc, 'importForm'], [$STAFF]);
    $r->post('/dnc/{id}/import/upload', [$dnc, 'importUpload'], [$STAFF]);
    $r->post('/dnc/{id}/import/preview', [$dnc, 'importPreview'], [$STAFF]);
    $r->post('/dnc/{id}/import/commit', [$dnc, 'importCommit'], [$STAFF]);
    $r->post('/dnc/{id}/rebuild-cache', [$dnc, 'rebuildCache'], [$STAFF]);
    $r->get('/routing/plans', static fn () => Response::redirect(url('/trunk-groups')));
    $r->get('/routing/plans/create', static fn () => Response::redirect(url('/trunk-groups/create')));
    $r->get('/routing/plans/{id}/edit', static function ($req, array $p) {
        return Response::redirect(url('/trunk-groups/' . (int) $p['id'] . '/edit'));
    });
    // Legacy /routing CRUD removed — Trunk Groups cover multi-trunk failover
    $r->get('/routing', static fn () => Response::redirect(url('/trunk-groups')));
    $r->get('/routing/create', static fn () => Response::redirect(url('/trunk-groups/create')));
    $r->get('/routing/{id}/edit', static function ($req, array $p) {
        return Response::redirect(url('/trunk-groups'));
    });

    // Reports
    $cdr = new CdrController();
    $all = $role(Menu::ALL);
    $r->get('/cdrs', [$cdr, 'index'], [$all]);
    $r->get('/cdrs/export', [$cdr, 'export'], [$all]);
    $r->post('/cdrs/delete', [$cdr, 'delete'], [$role(Menu::STAFF)]);
    $r->post('/cdrs/delete-progress', [$cdr, 'deleteProgress'], [$role(Menu::STAFF)]);
    $r->get('/cdrs/{id}', [$cdr, 'show'], [$all]);
    $r->get('/reports/latest-cdr', [$cdr, 'later'], [$all]);
    $r->get('/reports/later-cdr', static fn () => Response::redirect(url('/reports/latest-cdr')));
    $rep = new ReportController();
    $r->get('/reports/alerts', [$rep, 'alerts'], [$STAFF]);
    $r->get('/reports/cdr-failed', [$rep, 'cdrFailed'], [$all]);
    $r->get('/reports/asr-acd', static fn () => Response::redirect(url('/reports/summary-day')));
    $r->get('/reports/pdd', [$rep, 'pdd'], [$all]);
    $r->get('/reports/sip-response', [$rep, 'sipResponse'], [$all]);
    $r->get('/reports/cdr-reconciliation', [$rep, 'cdrReconciliation'], [$role(Menu::FINANCE)]);
    $r->get('/reports/financial', [$rep, 'financial'], [$role(Menu::FINANCE)]);
    $r->post('/reports/rollup', [$rep, 'rollupNow'], [$STAFF]);
    // Slugs kept inline so a missing CallSummaryService class cannot 500 the whole app (incl. /login).
    $summaryReports = [
        'summary-day' => false,
        'summary-day-user' => false,
        'summary-day-trunk' => true,
        'summary-month' => false,
        'summary-month-user' => false,
        'summary-month-trunk' => true,
        'summary-user' => false,
        'summary-trunk' => true,
        'summary-destination' => false,
        'summary-month-destination' => false,
        'summary-hour' => false,
    ];
    foreach ($summaryReports as $slug => $staffOnly) {
        $repRoles = $staffOnly ? $STAFF : $all;
        $r->get('/reports/' . $slug, static function ($req, array $p) use ($rep, $slug) {
            return $rep->callSummary($req, ['slug' => $slug]);
        }, [$repRoles]);
    }

    // Billing
    $bill = new BillingController();
    $r->get('/billing/preview', [$bill, 'previewForm'], [$STAFF]);
    $r->post('/billing/preview', [$bill, 'preview'], [$STAFF]);
    $r->get('/billing/refill', [$bill, 'topupForm'], [$STAFF]);
    $r->post('/billing/refill', [$bill, 'topup'], [$STAFF]);
    $r->get('/billing/topup', static fn () => Response::redirect(url('/billing/refill')));
    $crud($r, '/vouchers', new VoucherController(), $STAFF);
    $redeem = new VoucherRedeemController();
    $r->get('/billing/redeem-voucher', [$redeem, 'form'], [$role(Menu::CUSTOMER)]);
    $r->post('/billing/redeem-voucher', [$redeem, 'redeem'], [$role(Menu::CUSTOMER)]);
    $pay = new PaymentController();
    $r->get('/payments', [$pay, 'index'], [$role(Menu::FINANCE)]);
    $r->get('/payments/create', [$pay, 'create'], [$role(Menu::RESELLER_UP)]);
    $r->post('/payments', [$pay, 'store'], [$role(Menu::RESELLER_UP)]);
    // Log-only delete: removes payment/ledger row, does not reverse balance.
    $r->post('/payments/{id}/delete-log', [$pay, 'destroyLog'], [$role(Menu::FINANCE)]);
    $onlinePay = new OnlinePaymentController();
    $r->get('/payments/add-funds', [$onlinePay, 'form'], [$role(Menu::CUSTOMER)]);
    $r->post('/payments/add-funds', [$onlinePay, 'start'], [$role(Menu::CUSTOMER)]);
    $r->get('/payments/online/paypal/return', [$onlinePay, 'paypalReturn'], [$role(Menu::CUSTOMER)]);
    $r->get('/payments/online/paypal/cancel', [$onlinePay, 'paypalCancel'], [$role(Menu::CUSTOMER)]);
    $r->get('/payments/online/stripe/return', [$onlinePay, 'stripeReturn'], [$role(Menu::CUSTOMER)]);
    // Ledger / invoices removed from UI — keep redirects for old bookmarks
    $r->get('/ledger', static fn () => Response::redirect(url('/payments')));
    $r->get('/ledger/{id}/reverse', static fn () => Response::redirect(url('/payments')));
    $r->post('/ledger/{id}/reverse', static fn () => Response::redirect(url('/payments')));
    $r->get('/statements', static fn () => Response::redirect(url('/payments')));
    $r->get('/invoices', static fn () => Response::redirect(url('/payments')));
    $r->get('/invoices/{id}', static fn () => Response::redirect(url('/payments')));
    $r->post('/invoices/generate', static fn () => Response::redirect(url('/payments')));

    // Media & fraud (under Reports in menu)
    $rec = new RecordingController();
    $recRoles = $role(['super_admin', 'admin', 'reseller', 'customer_owner']);
    $r->get('/recordings', [$rec, 'index'], [$recRoles]);
    $r->get('/recordings/{id}/play', [$rec, 'play'], [$recRoles]);
    $r->post('/recordings/delete', [$rec, 'deleteSelected'], [$STAFF]);
    $r->post('/recordings/{id}/delete', [$rec, 'delete'], [$STAFF]);
    $fraud = new FraudController();
    $r->get('/fraud', [$fraud, 'index'], [$role(Menu::RESELLER_UP)]);
    $r->post('/fraud/scan', [$fraud, 'scan'], [$STAFF]);
    $r->post('/fraud/{id}/ack', [$fraud, 'acknowledge'], [$role(Menu::RESELLER_UP)]);
    $r->post('/fraud/rules/{id}', [$fraud, 'updateRule'], [$STAFF]);
    $r->get('/audit-logs', [new AuditLogController(), 'index'], [$role(['super_admin', 'admin', 'customer_owner', 'customer_tech'])]);

    // Settings (includes kill switch, CPS/concurrent caps, failover SIP codes, tax)
    $r->get('/system/status', [new SystemController(), 'status'], [$STAFF]);
    $stats = new StatsController();
    $r->get('/stats/users', [$stats, 'users'], [$STAFF]);
    $r->get('/stats/carriers', [$stats, 'carriers'], [$STAFF]);
    $settings = new SettingsController();
    $r->get('/settings', [$settings, 'edit'], [$STAFF]);
    $r->post('/settings', [$settings, 'update'], [$STAFF]);
    $feat = new FeatureAccessController();
    $r->get('/settings/admin-access', [$feat, 'edit'], [$STAFF]);
    $r->post('/settings/admin-access', [$feat, 'update'], [$STAFF]);
    // Friendly Access URL + legacy Feature Access alias
    $r->get('/settings/access', static fn () => Response::redirect(url('/settings/admin-access')));
    $r->post('/settings/access', [$feat, 'update'], [$STAFF]);
    $r->get('/settings/feature-access', static fn () => Response::redirect(url('/settings/admin-access')));
    $r->post('/settings/feature-access', [$feat, 'update'], [$STAFF]);
    $userAccess = new UserAccessController();
    $r->get('/settings/user-access', [$userAccess, 'index'], [$role(Menu::RESELLER_UP)]);
    $r->get('/settings/user-access/create', [$userAccess, 'create'], [$role(Menu::RESELLER_UP)]);
    $r->post('/settings/user-access', [$userAccess, 'store'], [$role(Menu::RESELLER_UP)]);
    $r->get('/settings/user-access/{id}/edit', [$userAccess, 'edit'], [$role(Menu::RESELLER_UP)]);
    $r->post('/settings/user-access/{id}', [$userAccess, 'update'], [$role(Menu::RESELLER_UP)]);
    $r->post('/settings/user-access/{id}/delete', [$userAccess, 'destroy'], [$role(Menu::RESELLER_UP)]);
    $docs = new DocsController();
    $r->get('/docs', [$docs, 'index'], [$STAFF]);
    $r->get('/docs/{slug}', [$docs, 'show'], [$STAFF]);
    $ssl = new SslController();
    $r->get('/settings/ssl', [$ssl, 'index'], [$STAFF]);
    $r->post('/settings/ssl', [$ssl, 'install'], [$STAFF]);
    $stir = new StirShakenController();
    $r->get('/settings/stir-shaken', [$stir, 'index'], [$STAFF]);
    $r->get('/settings/stir-shaken/create', [$stir, 'create'], [$STAFF]);
    $r->post('/settings/stir-shaken', [$stir, 'store'], [$STAFF]);
    $r->get('/settings/stir-shaken/{id}/edit', [$stir, 'edit'], [$STAFF]);
    $r->post('/settings/stir-shaken/{id}', [$stir, 'update'], [$STAFF]);
    $r->post('/settings/stir-shaken/{id}/delete', [$stir, 'destroy'], [$STAFF]);
    $webrtc = new WebrtcSettingsController();
    $r->get('/settings/webrtc', [$webrtc, 'index'], [$STAFF]);
    $r->post('/settings/webrtc', [$webrtc, 'enable'], [$STAFF]);
    $r->post('/settings/webrtc/stop', [$webrtc, 'disable'], [$STAFF]);
    $fw = new FirewallController();
    $r->get('/settings/firewall', [$fw, 'index'], [$STAFF]); // redirects → System Tools → Firewall
    $r->get('/settings/firewall/export', [$fw, 'export'], [$STAFF]);
    $r->post('/settings/firewall/unban', [$fw, 'unban'], [$STAFF]);
    $r->post('/settings/firewall/ban', [$fw, 'ban'], [$STAFF]);
    $r->post('/settings/firewall/allow-add', [$fw, 'allowAdd'], [$STAFF]);
    $r->post('/settings/firewall/allow-remove', [$fw, 'allowRemove'], [$STAFF]);
    $r->post('/settings/firewall/import-ban', [$fw, 'importBan'], [$STAFF]);
    $r->post('/settings/firewall/import-unban', [$fw, 'importUnban'], [$STAFF]);
    $r->post('/settings/firewall/config', [$fw, 'saveConfig'], [$STAFF]);
    $sysTools = new SystemToolsController();
    $r->get('/settings/system-tools', [$sysTools, 'index'], [$STAFF]);
    $r->post('/settings/system-tools/disk-clean', [$sysTools, 'diskClean'], [$STAFF]);
    $r->post('/settings/system-tools/cron', [$sysTools, 'saveCron'], [$STAFF]);
    $r->post('/settings/system-tools/cron/run', [$sysTools, 'runCron'], [$STAFF]);
    $r->post('/settings/system-tools/wipe-reports', [$sysTools, 'wipeReports'], [$STAFF]);
    $r->post('/settings/system-tools/admin-sip/create', [$sysTools, 'adminSipCreate'], [$STAFF]);
    $r->post('/settings/system-tools/admin-sip/type', [$sysTools, 'adminSipSetType'], [$STAFF]);
    $r->post('/settings/system-tools/admin-sip/reset', [$sysTools, 'adminSipReset'], [$STAFF]);
    $r->post('/settings/system-tools/admin-sip/delete', [$sysTools, 'adminSipDelete'], [$STAFF]);
    $r->post('/settings/system-tools/attention', [$sysTools, 'saveAttention'], [$STAFF]);
    $r->get('/settings/system-tools/asr-cooldown', [$sysTools, 'asrCooldownRedirect'], [$STAFF]);
    $r->get('/settings/system-tools/asr-cooldown/blocks', [$sysTools, 'asrCooldownBlocks'], [$STAFF]);
    $r->post('/settings/system-tools/asr-cooldown', [$sysTools, 'saveAsrCooldown'], [$STAFF]);
    $r->post('/settings/system-tools/asr-cooldown/unblock', [$sysTools, 'asrCooldownUnblock'], [$STAFF]);

    $diskClean = new DiskCleanController();
    $r->get('/settings/disk-clean', [$diskClean, 'index'], [$STAFF]);
    $r->post('/settings/disk-clean/clean', [$diskClean, 'clean'], [$STAFF]);

    $restart = new RestartController();
    $r->get('/settings/restart', [$restart, 'index'], [$STAFF]);
    $r->post('/settings/restart/opensips', [$restart, 'opensips'], [$STAFF]);
    $r->post('/settings/restart/server', [$restart, 'server'], [$STAFF]);

    $backup = new BackupRestoreController();
    $r->get('/settings/backup', [$backup, 'index'], [$STAFF]);
    $r->post('/settings/backup/create', [$backup, 'create'], [$STAFF]);
    $r->get('/settings/backup/download', [$backup, 'download'], [$STAFF]);
    $r->post('/settings/backup/restore', [$backup, 'restore'], [$STAFF]);
    $r->post('/settings/backup/delete', [$backup, 'delete'], [$STAFF]);
    $r->post('/settings/backup/upload', [$backup, 'upload'], [$STAFF]);

    $ver = new VersionController();
    $r->get('/settings/version', [$ver, 'index'], [$STAFF]);
    $r->get('/settings/version/update', static fn () => Response::redirect(url('/settings/version')));
    $r->post('/settings/version/update', [$ver, 'update'], [$STAFF]);

    $apiSettings = new DesktopApiSettingsController();
    $r->get('/settings/api', [$apiSettings, 'index'], [$STAFF]);
    $r->post('/settings/api/enable', [$apiSettings, 'enable'], [$STAFF]);
    $r->post('/settings/api/disable', [$apiSettings, 'disable'], [$STAFF]);

    $paySettings = new PaymentSettingsController();
    $r->get('/settings/payments', [$paySettings, 'edit'], [$STAFF]);
    $r->post('/settings/payments', [$paySettings, 'update'], [$STAFF]);
    $r->post('/settings/payments/banks', [$paySettings, 'storeBank'], [$STAFF]);
    $r->post('/settings/payments/banks/{id}', [$paySettings, 'updateBank'], [$STAFF]);
    $r->post('/settings/payments/banks/{id}/delete', [$paySettings, 'destroyBank'], [$STAFF]);

    $chatboxSettings = new ChatboxSettingsController();
    $r->get('/settings/chatbox', [$chatboxSettings, 'edit'], [$STAFF]);
    $r->post('/settings/chatbox', [$chatboxSettings, 'update'], [$STAFF]);

    // Magnus scaffold modules (every remaining menu item)
    $r->get('/modules/{slug}', [new ModuleScaffoldController(), 'show'], [$STAFF]);
});
