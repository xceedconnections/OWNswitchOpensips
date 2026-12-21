<?php

declare(strict_types=1);

namespace Ownswitch\Controllers;

use Ownswitch\Http\Request;
use Ownswitch\Http\Response;
use Ownswitch\Services\Billing\LedgerService;
use Ownswitch\Services\Reports\ConcurrentCallsService;
use Ownswitch\Services\Reports\DashboardMetricsService;
use Ownswitch\Support\View;

/** Real, tenant-scoped dashboard KPIs (Xceed-style). */
final class DashboardController extends BaseController
{
    public function index(Request $r, array $p = []): Response
    {
        $scope = $this->scope($r);
        $pdo = $this->db();
        $tz = \Ownswitch\Support\Timezone::fromUser($this->user($r));

        // Admin shell loads empty metrics — sections fetch 1-by-1 to avoid CPU spikes.
        // Customer still needs a full pack for Mission Control (lighter CDR scope).
        $metrics = DashboardMetricsService::empty();
        if ($scope->isCustomerRole()) {
            try {
                $metrics = (new DashboardMetricsService($pdo))->build($scope, $tz);
            } catch (\Throwable $e) {
                error_log('[ownswitch] dashboard build: ' . $e->getMessage());
                $metrics = DashboardMetricsService::empty();
            }
        }

        $hasDemo = false;
        try {
            $hasDemo = (int) $pdo->query(
                'SELECT (SELECT COUNT(*) FROM customers WHERE is_demo = 1) + (SELECT COUNT(*) FROM cdrs WHERE is_demo = 1)'
            )->fetchColumn() > 0;
        } catch (\Throwable) {
        }

        $data = [
            'title' => 'Dashboard',
            'metrics' => $metrics,
            'showDemo' => $hasDemo && $scope->isGlobal(),
            'isGlobal' => $scope->isGlobal(),
            'isStaff' => $scope->isStaff(),
            'counts' => [
                'customers' => 0,
                'sip' => 0,
                'resellers' => null,
                'carriers' => null,
                'openFraud' => 0,
            ],
        ];

        if (!$scope->isCustomerRole()) {
            $count = static function (\PDO $pdo, string $sql, array $params = []): int {
                try {
                    $s = $pdo->prepare($sql);
                    $s->execute($params);
                    return (int) $s->fetchColumn();
                } catch (\Throwable) {
                    return 0;
                }
            };
            [$cuw, $cup] = $scope->where('customer');
            [$sw, $sp] = $scope->where('owned');
            $data['counts'] = [
                'customers' => $count($pdo, "SELECT COUNT(*) FROM customers WHERE ({$cuw})", $cup),
                'sip' => $count($pdo, "SELECT COUNT(*) FROM sip_accounts WHERE status = 'active' AND ({$sw})", $sp),
                'resellers' => $scope->isStaff() ? $count($pdo, 'SELECT COUNT(*) FROM resellers') : null,
                'carriers' => $scope->isGlobal() ? $count($pdo, "SELECT COUNT(*) FROM carriers WHERE status = 'active'") : null,
                'openFraud' => $count($pdo, "SELECT COUNT(*) FROM fraud_events WHERE status = 'open' AND ({$sw})", $sp),
            ];
            return $this->view('dashboard/admin', $data);
        }

        if ($scope->customerId !== null) {
            try {
                $c = $pdo->prepare('SELECT name, billing_mode, credit_limit, reserve_balance, currency, status FROM customers WHERE id = ?');
                $c->execute([$scope->customerId]);
                $cust = $c->fetch() ?: null;
            } catch (\Throwable) {
                $cust = null;
            }
            $balance = '0';
            $available = '0';
            try {
                $ledger = new LedgerService($pdo);
                $balance = $ledger->balance($scope->customerId);
                $available = $cust
                    ? $ledger->availableCredit(
                        $scope->customerId,
                        (string) $cust['billing_mode'],
                        (string) $cust['credit_limit'],
                        (string) ($cust['reserve_balance'] ?? '0')
                    )
                    : '0';
            } catch (\Throwable) {
            }
            $daySpend = (string) ($metrics['today']['spend'] ?? '0');
            $runwayDays = null;
            if (bccomp($daySpend, '0', 6) > 0 && bccomp($available, '0', 6) > 0) {
                $runwayDays = (float) bcdiv($available, $daySpend, 2);
            }
            $sipCount = 0;
            $ipCount = 0;
            try {
                $sip = $pdo->prepare("SELECT COUNT(*) FROM sip_accounts WHERE customer_id = ? AND status = 'active'");
                $sip->execute([$scope->customerId]);
                $sipCount = (int) $sip->fetchColumn();
            } catch (\Throwable) {
            }
            try {
                $ip = $pdo->prepare("SELECT COUNT(*) FROM ip_endpoints WHERE customer_id = ? AND status = 'active'");
                $ip->execute([$scope->customerId]);
                $ipCount = (int) $ip->fetchColumn();
            } catch (\Throwable) {
            }
            $cc = ['label' => '— / —', 'allowed' => 0, 'using' => 0, 'unlimited' => false];
            try {
                $cc = (new ConcurrentCallsService($pdo))->forCustomer((int) $scope->customerId);
            } catch (\Throwable) {
            }
            $cpsAllowed = 0;
            $cpsUnlimited = false;
            $sipLimits = [];
            try {
                $st = $pdo->prepare(
                    "SELECT username, max_channels, max_cps, rate_cap
                     FROM sip_accounts WHERE customer_id = ? AND status = 'active' ORDER BY username LIMIT 50"
                );
                $st->execute([(int) $scope->customerId]);
                $sipLimits = $st->fetchAll(\PDO::FETCH_ASSOC) ?: [];
                foreach ($sipLimits as $s) {
                    $cps = (int) ($s['max_cps'] ?? 0);
                    if ($cps < 0) {
                        $cpsUnlimited = true;
                    } elseif ($cps > $cpsAllowed) {
                        $cpsAllowed = $cps;
                    }
                }
            } catch (\Throwable) {
            }
            $billingMode = strtolower(trim((string) ($cust['billing_mode'] ?? 'prepaid')));
            $status = \Ownswitch\Support\CustomerAccountStatus::normalize((string) ($cust['status'] ?? 'active'));
            $currency = strtoupper(trim((string) ($cust['currency'] ?? 'USD')));
            // Normalize money strings for reliable bccomp (null/empty → 0)
            $balance = bcadd((string) ($balance !== '' ? $balance : '0'), '0', 6);
            $available = bcadd((string) ($available !== '' ? $available : '0'), '0', 6);
            // Prepaid: pause when spendable (balance − reserve + credit limit) is empty — matches dial / allow_calls.
            // Ledger balance may still be > 0 while under the reserve floor (new calls blocked; live calls keep running).
            $fundsEmpty = bccomp($available, '0', 6) <= 0;
            $statusBlocked = $status !== \Ownswitch\Support\CustomerAccountStatus::ACTIVE;
            $fundsPaused = !$statusBlocked && $billingMode !== 'postpaid' && $fundsEmpty;
            $callsPaused = $statusBlocked || $fundsPaused;
            $pauseReason = $statusBlocked
                ? $status
                : ($fundsPaused ? 'nofunds' : null);
            // Orange warning: still callable but under $10 (or 10 units of account currency)
            $lowBalanceWarn = !$callsPaused && $billingMode !== 'postpaid'
                && bccomp($available, '0', 6) > 0 && bccomp($available, '10', 6) < 0;
            $lowRunway = !$callsPaused && !$lowBalanceWarn && $runwayDays !== null && $runwayDays < 2;

            $attention = [];
            if ($pauseReason === \Ownswitch\Support\CustomerAccountStatus::SUSPENDED) {
                $attention[] = [
                    'level' => 'critical',
                    'title' => 'Account suspended',
                    'body' => 'Your account was suspended by support. New calls are refused until support reactivates it.',
                ];
            } elseif ($pauseReason === \Ownswitch\Support\CustomerAccountStatus::CLOSED) {
                $attention[] = [
                    'level' => 'critical',
                    'title' => 'Account closed',
                    'body' => 'Your account is closed. Please contact support.',
                ];
            } elseif ($pauseReason === 'nofunds') {
                $attention[] = [
                    'level' => 'critical',
                    'title' => 'Calling is paused',
                    'body' => 'Your available balance is below the level needed to place calls. Your balance is '
                        . fmt_money($available, 2) . ($currency !== '' ? ' ' . $currency : '') . '.',
                ];
            } elseif ($lowBalanceWarn) {
                $attention[] = [
                    'level' => 'warn',
                    'title' => 'Low balance',
                    'body' => 'Your available balance is '
                        . fmt_money($available, 2) . ($currency !== '' ? ' ' . $currency : '')
                        . '. Add funds before it reaches zero so calling is not paused.',
                ];
            } elseif ($lowRunway) {
                $attention[] = [
                    'level' => 'warn',
                    'title' => 'Low runway',
                    'body' => 'At today’s spend pace you have about '
                        . number_format((float) $runwayDays, 1) . ' days of calling left. Add funds to avoid a pause.',
                ];
            }

            $data['title'] = 'Mission Control';
            $data['customer'] = $cust;
            $data['balance'] = $balance;
            $data['available'] = $available;
            $data['runwayDays'] = $runwayDays;
            $data['sipCount'] = $sipCount;
            $data['ipCount'] = $ipCount;
            $data['ccLabel'] = $cc['label'] ?? '— / —';
            $data['ccAllowed'] = $cc['allowed'] ?? 0;
            $data['ccUsing'] = $cc['using'] ?? 0;
            $data['ccUnlimited'] = !empty($cc['unlimited']);
            $data['cpsAllowed'] = $cpsAllowed;
            $data['cpsUnlimited'] = $cpsUnlimited;
            $data['sipLimits'] = $sipLimits;
            $data['callsPaused'] = $callsPaused;
            $data['pauseReason'] = $pauseReason;
            $data['lowBalanceWarn'] = $lowBalanceWarn;
            $data['lowRunway'] = $lowRunway;
            $data['attention'] = $attention;
            $data['didCountries'] = [];
            try {
                $data['didCountries'] = (new \Ownswitch\Services\Did\DidCatalogService($pdo))->shopCountries();
            } catch (\Throwable) {
                $data['didCountries'] = [];
            }
            return $this->view('dashboard/customer', $data);
        }

        return $this->view('dashboard/admin', $data);
    }

    /**
     * Staged admin dashboard HTML fragments (kpis → money → reports).
     * Keeps initial / paint cheap; spreads CDR scans across separate requests.
     */
    public function section(Request $r, array $p = []): Response
    {
        $scope = $this->scope($r);
        if ($scope->isCustomerRole()) {
            return Response::html('Forbidden', 403);
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        $section = strtolower(trim((string) $r->query('section', '')));
        if (!in_array($section, ['kpis', 'money', 'charts', 'reports'], true)) {
            return Response::html('Unknown section', 400);
        }

        $pdo = $this->db();
        $tz = \Ownswitch\Support\Timezone::fromUser($this->user($r));
        $svc = new DashboardMetricsService($pdo);
        $metrics = DashboardMetricsService::empty();
        try {
            $pack = match ($section) {
                'kpis' => $svc->buildKpis($scope, $tz),
                'money' => $svc->buildMoney($scope, $tz),
                'charts' => $svc->buildCharts($scope, $tz),
                default => $svc->buildReports($scope, $tz),
            };
            $metrics = array_merge($metrics, $pack);
        } catch (\Throwable $e) {
            error_log('[ownswitch] dashboard section ' . $section . ': ' . $e->getMessage());
        }

        $counts = [
            'customers' => 0,
            'sip' => 0,
            'resellers' => null,
            'carriers' => null,
            'openFraud' => 0,
        ];
        if ($section === 'kpis' || $section === 'reports') {
            $count = static function (\PDO $pdo, string $sql, array $params = []): int {
                try {
                    $s = $pdo->prepare($sql);
                    $s->execute($params);
                    return (int) $s->fetchColumn();
                } catch (\Throwable) {
                    return 0;
                }
            };
            [$cuw, $cup] = $scope->where('customer');
            [$sw, $sp] = $scope->where('owned');
            $counts = [
                'customers' => $count($pdo, "SELECT COUNT(*) FROM customers WHERE ({$cuw})", $cup),
                'sip' => $count($pdo, "SELECT COUNT(*) FROM sip_accounts WHERE status = 'active' AND ({$sw})", $sp),
                'resellers' => $scope->isStaff() ? $count($pdo, 'SELECT COUNT(*) FROM resellers') : null,
                'carriers' => $scope->isGlobal() ? $count($pdo, "SELECT COUNT(*) FROM carriers WHERE status = 'active'") : null,
                'openFraud' => $count($pdo, "SELECT COUNT(*) FROM fraud_events WHERE status = 'open' AND ({$sw})", $sp),
            ];
        }

        return Response::html(View::render('dashboard/partials/' . $section, [
            'metrics' => $metrics,
            'counts' => $counts,
            'isGlobal' => $scope->isGlobal(),
            'isStaff' => $scope->isStaff(),
        ], null));
    }
}
