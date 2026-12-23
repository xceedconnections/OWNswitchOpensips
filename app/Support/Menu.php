<?php

declare(strict_types=1);

namespace Ownswitch\Support;

/**
 * Navigation — OpenSIPS-backed portal features (no duplicate paths).
 */
final class Menu
{
    public const STAFF = ['super_admin', 'admin'];
    public const ALL = ['super_admin', 'admin', 'reseller', 'customer_owner', 'customer_tech', 'reporter'];
    public const RESELLER_UP = ['super_admin', 'admin', 'reseller'];
    public const SIP_USERS = ['super_admin', 'admin', 'reseller', 'customer_owner', 'customer_tech'];
    public const FINANCE = ['super_admin', 'admin', 'reseller', 'customer_owner', 'customer_tech', 'reporter'];
    public const LEDGER_READ = ['super_admin', 'admin', 'reseller', 'customer_owner', 'reporter'];
    public const DID_STAFF = ['super_admin', 'admin', 'reseller'];
    public const DID_VIEW = ['super_admin', 'admin', 'reseller', 'customer_owner', 'customer_tech'];
    public const CUSTOMER_RATES = ['customer_owner', 'customer_tech'];
    /** Customer-login roles (self-service billing such as voucher redemption). */
    public const CUSTOMER = ['customer_owner', 'customer_tech'];

    /**
     * @param array<string,mixed>|null $user current user (for vendor / feature gates)
     * @return list<array{label:string,items:list<array{label:string,path:string}>}>
     */
    public static function for(string $role, ?array $user = null): array
    {
        $sections = [
            ['Clients', [
                ['Users', '/users', self::RESELLER_UP],
                ['SIP Users', '/sip-users', self::SIP_USERS],
                ['Web-Dialer', '/web-dialer', self::SIP_USERS],
                ['Calls Online', '/calls-online', self::SIP_USERS],
                ['Dial Lab', '/dial-lab', self::STAFF],
                ['IP Endpoints', '/ip-endpoints', self::SIP_USERS],
            ]],
            ['DIDs', [
                ['DID Providers', '/did-providers', self::DID_STAFF],
                ['DIDs', '/dids', self::DID_STAFF],
                ['Buy Numbers', '/buy-numbers', self::DID_VIEW],
                ['Did Connections', '/did-connections', self::SIP_USERS],
                ['My DIDs', '/did-assignments', self::DID_VIEW],
            ]],
            ['Billing', [
                ['Refills', '/billing/refill', self::STAFF],
                ['Payments', '/payments', self::FINANCE],
                ['Add funds', '/payments/add-funds', self::CUSTOMER],
                ['Vouchers', '/vouchers', self::STAFF],
                ['Redeem voucher', '/billing/redeem-voucher', self::CUSTOMER],
                ['Billing Preview', '/billing/preview', self::STAFF],
            ]],
            ['Rates', [
                ['Plans', '/rate-plans', self::STAFF],
                ['Plan Prefixes', '/plan-prefixes', self::STAFF],
                ['Tariffs', '/tariffs', self::STAFF],
                ['Prefixes', '/prefixes', self::STAFF],
                ['Area Codes', '/area-codes', self::STAFF],
                ['User Custom Rates', '/custom-rates', self::STAFF],
                ['Import Tariffs', '/tariffs/import', self::STAFF],
                ['Import Prefixes', '/prefixes/import', self::STAFF],
                ['Import Area Codes', '/area-codes/import', self::STAFF],
            ]],
            ['Reports', [
                ['Alerts', '/reports/alerts', self::STAFF],
                ['CDR', '/cdrs', self::ALL],
                ['Latest CDR', '/reports/latest-cdr', self::ALL],
                ['CDR Reconciliation', '/reports/cdr-reconciliation', self::FINANCE],
                ['Hourly Summary', '/reports/summary-hour', self::ALL],
                ['Summary per Day', '/reports/summary-day', self::ALL],
                ['Summary Day User', '/reports/summary-day-user', self::ALL],
                ['Summary Day Trunk', '/reports/summary-day-trunk', self::STAFF],
                ['Summary per Month', '/reports/summary-month', self::ALL],
                ['Summary Month User', '/reports/summary-month-user', self::ALL],
                ['Summary Month Trunk', '/reports/summary-month-trunk', self::STAFF],
                ['Summary per User', '/reports/summary-user', self::ALL],
                ['Summary per Trunk', '/reports/summary-trunk', self::STAFF],
                ['Summary per Destination', '/reports/summary-destination', self::ALL],
                ['Summary Month Destination', '/reports/summary-month-destination', self::ALL],
                ['PDD', '/reports/pdd', self::ALL],
                ['SIP Response Breakdown', '/reports/sip-response', self::ALL],
                ['Financial', '/reports/financial', self::FINANCE],
                ['Recordings', '/recordings', ['super_admin', 'admin', 'reseller', 'customer_owner']],
                ['Fraud Alerts', '/fraud', self::RESELLER_UP],
                ['Audit Log', '/audit-logs', ['super_admin', 'admin', 'customer_owner', 'customer_tech']],
            ]],
            ['Routes', [
                ['My Tariff', '/my-rates', self::CUSTOMER_RATES],
                ['Providers', '/providers', self::STAFF],
                ['Trunks', '/trunks', self::STAFF],
                ['Trunk Groups', '/trunk-groups', self::STAFF],
                ['Provider Rates', '/provider-rates', self::STAFF],
                ['Destination Policies', '/destination-policies', self::STAFF],
                ['Simulator', '/routing/simulate', self::STAFF],
            ]],
            ['Stats', [
                ['Users', '/stats/users', self::STAFF],
                ['Carriers', '/stats/carriers', self::STAFF],
            ]],
            ['Settings', [
                ['Settings', '/settings', self::STAFF],
                ['Documentation', '/docs', self::STAFF],
                ['SSL', '/settings/ssl', self::STAFF],
                ['STIR/SHAKEN', '/settings/stir-shaken', self::STAFF],
                ['WebRTC', '/settings/webrtc', self::STAFF],
                ['CLI Restriction', '/cli-restrictions', self::STAFF],
                ['CallerID', '/callerid-groups', self::STAFF],
                ['DNC', '/dnc', self::STAFF],
                ['System Tools', '/settings/system-tools', self::STAFF],
                ['Backup/Restore', '/settings/backup', self::STAFF],
                ['Payments', '/settings/payments', self::STAFF],
                ['Chatbox', '/settings/chatbox', self::STAFF],
                ['Update', '/settings/version', self::STAFF],
                ['System Status', '/system/status', self::STAFF],
                ['User Access', '/settings/user-access', self::RESELLER_UP],
                ['Access', '/settings/admin-access', self::STAFF],
            ]],
        ];
        $features = null;
        try {
            $features = new \Ownswitch\Services\Access\FeatureVisibilityService(\Ownswitch\App::db());
        } catch (\Throwable) {
            $features = null;
        }
        $isVendor = \Ownswitch\Services\Access\FeatureVisibilityService::isVendorUser($user);
        $out = [];
        foreach ($sections as [$label, $items]) {
            $visible = [];
            foreach ($items as [$l, $p, $roles]) {
                // Access matrix stays vendor-only (not assignable via toggles).
                if (in_array($p, ['/settings/admin-access', '/settings/feature-access', '/settings/access'], true) && !$isVendor) {
                    continue;
                }
                $roleOk = in_array($role, $roles, true);
                $customerGrant = false;
                if (!$roleOk && $features !== null && in_array($role, self::CUSTOMER, true)) {
                    $customerGrant = $features->menuPathVisible($user, $p, $role);
                }
                $adminGrant = false;
                if (!$roleOk && !$customerGrant && $features !== null && in_array($role, self::STAFF, true)) {
                    $adminGrant = $features->menuPathVisible($user, $p, $role);
                }
                if (!$roleOk && !$customerGrant && !$adminGrant) {
                    continue;
                }
                if ($features !== null && !$features->menuPathVisible($user, $p, $role)) {
                    continue;
                }
                if ($p === '/did-assignments' && !in_array($role, self::CUSTOMER, true)) {
                    $l = 'DID Assignments';
                }
                $visible[] = ['label' => $l, 'path' => $p];
            }
            if ($visible) {
                $out[] = ['label' => $label, 'items' => $visible];
            }
        }
        return $out;
    }

    /** @return array<string,array{title:string,blurb:string,columns:list<string>}> */
    public static function scaffolds(): array
    {
        return [];
    }

    /**
     * Indexed quick-search entries for the sidebar (pages + key parameters).
     * Only includes items the current role can open.
     *
     * @return list<array{title:string,path:string,section:string,type:string,keywords:list<string>,blurb:string}>
     */
    public static function searchIndex(string $role, ?array $user = null): array
    {
        $menu = self::for($role, $user);
        $allowed = ['/' => true];
        $sectionOf = ['/' => 'Home'];
        foreach ($menu as $section) {
            $secLabel = (string) ($section['label'] ?? '');
            foreach ($section['items'] as $item) {
                $path = (string) ($item['path'] ?? '');
                if ($path === '') {
                    continue;
                }
                $allowed[$path] = true;
                $sectionOf[$path] = $secLabel;
            }
        }

        $features = null;
        try {
            $features = new \Ownswitch\Services\Access\FeatureVisibilityService(\Ownswitch\App::db());
        } catch (\Throwable) {
            $features = null;
        }

        $out = [];
        $seen = [];
        $push = static function (array $row) use (&$out, &$seen, $allowed, $sectionOf, $features, $user): void {
            $path = (string) ($row['path'] ?? '');
            // Allow /page?tab=… when the base menu path is permitted (tabs are not separate menu rows).
            $basePath = (string) (strtok($path, '?') ?: $path);
            if ($path === '' || $basePath === '' || empty($allowed[$basePath])) {
                return;
            }
            if ($features !== null && str_contains($path, '?')) {
                $qs = [];
                parse_str((string) (parse_url($path, PHP_URL_QUERY) ?? ''), $qs);
                if (!$features->pathAllowed($user, $basePath, is_array($qs) ? $qs : [])) {
                    return;
                }
            }
            $title = trim((string) ($row['title'] ?? ''));
            if ($title === '') {
                return;
            }
            $key = strtolower($path . "\0" . $title . "\0" . (string) ($row['type'] ?? 'page'));
            if (isset($seen[$key])) {
                return;
            }
            $seen[$key] = true;
            $keywords = [];
            foreach ((array) ($row['keywords'] ?? []) as $kw) {
                $kw = strtolower(trim((string) $kw));
                if ($kw !== '') {
                    $keywords[] = $kw;
                }
            }
            $keywords = array_values(array_unique($keywords));
            $section = trim((string) ($row['section'] ?? ''));
            if ($section === '') {
                $section = (string) ($sectionOf[$basePath] ?? '');
            }
            $out[] = [
                'title' => $title,
                'path' => $path,
                'section' => $section,
                'type' => (string) ($row['type'] ?? 'page'),
                'keywords' => $keywords,
                'blurb' => (string) ($row['blurb'] ?? ''),
            ];
        };

        $push([
            'title' => 'Dashboard',
            'path' => '/',
            'section' => 'Home',
            'type' => 'page',
            'keywords' => ['dash', 'home', 'overview', 'main'],
            'blurb' => 'Portal home',
        ]);

        foreach ($menu as $section) {
            $secLabel = (string) ($section['label'] ?? '');
            foreach ($section['items'] as $item) {
                $path = (string) ($item['path'] ?? '');
                $label = (string) ($item['label'] ?? '');
                $push([
                    'title' => $label,
                    'path' => $path,
                    'section' => $secLabel,
                    'type' => 'page',
                    'keywords' => self::keywordsForPath($path, $label, $secLabel),
                    'blurb' => $secLabel !== '' ? ('Page in ' . $secLabel) : 'Page',
                ]);
            }
        }

        // Tab deep-links (System Tools, Settings, Payments, Access, …).
        foreach (self::tabbedSearchEntries() as $tab) {
            $push($tab);
        }

        foreach (self::parameterCatalog() as $param) {
            $path = (string) ($param['path'] ?? '');
            $basePath = (string) (strtok($path, '?') ?: $path);
            $pageTitle = (string) ($param['page'] ?? ($sectionOf[$basePath] ?? 'Page'));
            $push([
                'title' => (string) ($param['title'] ?? ''),
                'path' => $path,
                'section' => $sectionOf[$basePath] ?? '',
                'type' => 'param',
                'keywords' => array_map('strval', (array) ($param['keywords'] ?? [])),
                'blurb' => 'On page: ' . $pageTitle,
            ]);
        }

        return $out;
    }

    /**
     * Searchable tab targets for pages that use ?tab=… navigation.
     *
     * @return list<array{title:string,path:string,section:string,type:string,keywords:list<string>,blurb:string}>
     */
    private static function tabbedSearchEntries(): array
    {
        return [
            // System Tools
            [
                'title' => 'Disk Clean',
                'path' => '/settings/system-tools?tab=disk',
                'section' => 'Settings',
                'type' => 'page',
                'keywords' => ['disk', 'clean', 'vacuum', 'log', 'space', 'journal'],
                'blurb' => 'System Tools → Disk Clean',
            ],
            [
                'title' => 'Restart',
                'path' => '/settings/system-tools?tab=restart',
                'section' => 'Settings',
                'type' => 'page',
                'keywords' => ['restart', 'reboot', 'opensips', 'reload', 'service'],
                'blurb' => 'System Tools → Restart',
            ],
            [
                'title' => 'API',
                'path' => '/settings/system-tools?tab=api',
                'section' => 'Settings',
                'type' => 'page',
                'keywords' => ['api', 'desktop', 'softphone', 'gate', 'token'],
                'blurb' => 'System Tools → API',
            ],
            [
                'title' => 'Cron',
                'path' => '/settings/system-tools?tab=cron',
                'section' => 'Settings',
                'type' => 'page',
                'keywords' => ['cron', 'schedule', 'report', 'rollup', 'backup', 'binlog', 'timer'],
                'blurb' => 'System Tools → Cron',
            ],
            [
                'title' => 'Firewall',
                'path' => '/settings/system-tools?tab=firewall',
                'section' => 'Settings',
                'type' => 'page',
                'keywords' => ['firewall', 'fail2ban', 'ban', 'unban', 'security', 'allowlist', 'sip', '5060', 'portal'],
                'blurb' => 'System Tools → Firewall',
            ],
            [
                'title' => 'Admin SIP',
                'path' => '/settings/system-tools?tab=admin-sip',
                'section' => 'Settings',
                'type' => 'page',
                'keywords' => ['admin sip', 'spy', 'monitor', 'listen', 'webphone', 'extension'],
                'blurb' => 'System Tools → Admin SIP (spy listening)',
            ],
            [
                'title' => 'Wipe Reports',
                'path' => '/settings/system-tools?tab=wipe',
                'section' => 'Settings',
                'type' => 'page',
                'keywords' => ['wipe', 'reports', 'summary', 'rollup', 'clear summaries'],
                'blurb' => 'System Tools → Wipe Reports',
            ],
            [
                'title' => 'ASR Cool-down',
                'path' => '/settings/system-tools?tab=asr-cooldown',
                'section' => 'Settings',
                'type' => 'page',
                'keywords' => ['asr', 'cooldown', 'cool-down', 'low asr', 'cpu', 'block', 'sip user'],
                'blurb' => 'System Tools → ASR Cool-down',
            ],
            // Main Settings tabs
            [
                'title' => 'Settings · General',
                'path' => '/settings?tab=general',
                'section' => 'Settings',
                'type' => 'page',
                'keywords' => ['general', 'branding', 'logo', 'timezone', 'capacity', 'cps', 'kill switch', 'smtp'],
                'blurb' => 'Settings → General',
            ],
            [
                'title' => 'Settings · Email',
                'path' => '/settings?tab=email',
                'section' => 'Settings',
                'type' => 'page',
                'keywords' => ['email', 'smtp', 'mail', 'outbound'],
                'blurb' => 'Settings → Email',
            ],
            [
                'title' => 'Settings · Font',
                'path' => '/settings?tab=font',
                'section' => 'Settings',
                'type' => 'page',
                'keywords' => ['font', 'theme', 'dark', 'light', 'size', 'appearance'],
                'blurb' => 'Settings → Font setting',
            ],
            // Payments
            [
                'title' => 'Payments · PayPal',
                'path' => '/settings/payments?tab=paypal',
                'section' => 'Settings',
                'type' => 'page',
                'keywords' => ['paypal', 'payment', 'gateway'],
                'blurb' => 'Payments → PayPal',
            ],
            [
                'title' => 'Payments · Stripe',
                'path' => '/settings/payments?tab=stripe',
                'section' => 'Settings',
                'type' => 'page',
                'keywords' => ['stripe', 'payment', 'card', 'gateway'],
                'blurb' => 'Payments → Stripe',
            ],
            [
                'title' => 'Payments · Bank',
                'path' => '/settings/payments?tab=bank',
                'section' => 'Settings',
                'type' => 'page',
                'keywords' => ['bank', 'wire', 'transfer', 'payment', 'account'],
                'blurb' => 'Payments → Bank',
            ],
            [
                'title' => 'Chatbox · Tawk.to',
                'path' => '/settings/chatbox?tab=tawk',
                'section' => 'Settings',
                'type' => 'page',
                'keywords' => ['chatbox', 'tawk', 'tawk.to', 'chat', 'live chat', 'widget', 'support'],
                'blurb' => 'Chatbox → Tawk.to',
            ],
            // Access matrix (vendor)
            [
                'title' => 'Access · Admin',
                'path' => '/settings/admin-access?tab=admin',
                'section' => 'Settings',
                'type' => 'page',
                'keywords' => ['access', 'admin', 'permission', 'feature', 'role', 'visibility'],
                'blurb' => 'Access → Admin features',
            ],
            [
                'title' => 'Access · User',
                'path' => '/settings/admin-access?tab=user',
                'section' => 'Settings',
                'type' => 'page',
                'keywords' => ['access', 'user', 'customer', 'permission', 'feature', 'role', 'visibility'],
                'blurb' => 'Access → User features',
            ],
        ];
    }

    /**
     * Extra aliases for menu paths (prefix / fuzzy search helpers).
     *
     * @return list<string>
     */
    private static function keywordsForPath(string $path, string $label, string $section): array
    {
        $base = [
            strtolower($label),
            strtolower($section),
            strtolower(str_replace(['/', '-', '_'], ' ', $path)),
        ];
        $extra = match ($path) {
            '/settings/version' => ['update', 'upgrade', 'upd', 'version', 'release'],
            '/prefixes', '/prefixes/import' => ['prefix', 'pre', 'prefixes', 'lcr', 'destination'],
            '/plan-prefixes' => ['prefix', 'pre', 'plan prefix', 'rate prefix'],
            '/trunks' => ['trunk', 'tru', 'carrier', 'gateway', 'vendor'],
            '/trunk-groups' => ['trunk', 'tru', 'trunk group', 'tg', 'group', 'failover'],
            '/sip-users' => ['sip', 'ua', 'endpoint', 'account', 'extension'],
            '/ip-endpoints' => ['ip', 'endpoint', 'peer', 'acl'],
            '/reports/alerts' => ['alerts', 'attention', 'asr', 'acd', 'low asr', 'low acd'],
            '/cdrs', '/reports/latest-cdr' => ['cdr', 'call history', 'calls', 'detail record'],
            '/settings' => ['settings', 'config', 'capacity', 'kill switch', 'smtp'],
            // Tab-specific terms live on tabbedSearchEntries() so search opens the right ?tab=.
            '/settings/system-tools' => ['tools', 'system tools'],
            '/settings/backup' => ['backup', 'restore', 'dump'],
            '/cli-restrictions' => ['cli', 'callerid restrict', 'ani'],
            '/callerid-groups' => ['callerid', 'cli', 'cid', 'ani'],
            '/dnc' => ['dnc', 'do not call', 'blacklist'],
            '/rate-plans' => ['rate', 'plan', 'tariff plan', 'rplan'],
            '/tariffs', '/tariffs/import' => ['tariff', 'rate', 'price', 'import rates'],
            '/providers' => ['provider', 'carrier', 'vendor'],
            '/provider-rates' => ['provider rate', 'buy rate', 'cost'],
            '/billing/refill' => ['refill', 'topup', 'credit'],
            '/vouchers', '/billing/redeem-voucher' => ['voucher', 'coupon', 'redeem', 'code'],
            '/calls-online' => ['live', 'online', 'active calls', 'cc'],
            '/dial-lab' => ['lab', 'dummy', 'cps test', 'cc test'],
            '/web-dialer' => ['webphone', 'dialer', 'webrtc phone'],
            '/docs' => ['docs', 'help', 'manual', 'documentation'],
            '/system/status' => ['status', 'health', 'opensips'],
            '/fraud' => ['fraud', 'alert', 'abuse'],
            '/audit-logs' => ['audit', 'log', 'history'],
            '/settings/ssl' => ['ssl', 'tls', 'certificate', 'https'],
            '/settings/webrtc' => ['webrtc', 'wss', 'rtpengine'],
            '/settings/payments' => ['payment', 'bank', 'stripe', 'gateway'],
            '/settings/user-access', '/settings/admin-access' => ['access', 'permission', 'role', 'feature'],
            default => [],
        };
        $words = preg_split('/[\s\/\-_]+/', strtolower($label)) ?: [];
        return array_values(array_unique(array_filter([...$base, ...$extra, ...$words], static fn ($k) => $k !== '')));
    }

    /**
     * Parameter / field index: searchable titles that jump to the page that owns them.
     *
     * @return list<array{title:string,path:string,page:string,keywords:list<string>}>
     */
    private static function parameterCatalog(): array
    {
        return [
            ['title' => 'Trunk CAP', 'path' => '/trunks', 'page' => 'Trunks', 'keywords' => ['cap', 'tcap', 'trunk cap', 'rate cap', 'buy cap', 'max buy']],
            ['title' => 'CAP rate type', 'path' => '/trunks', 'page' => 'Trunks', 'keywords' => ['cap', 'intra', 'inter', 'r1', 'r2', 'rate type']],
            ['title' => 'Trunk CPS', 'path' => '/trunks', 'page' => 'Trunks', 'keywords' => ['cps', 'calls per second', 'trunk cps', 'rate limit']],
            ['title' => 'Trunk channels', 'path' => '/trunks', 'page' => 'Trunks', 'keywords' => ['channels', 'cc', 'concurrent', 'capacity', 'max channels']],
            ['title' => 'SIP CAP', 'path' => '/sip-users', 'page' => 'SIP Users', 'keywords' => ['cap', 'ucap', 'sip cap', 'user cap', 'tariff cap', 'sell cap']],
            ['title' => 'SIP CPS', 'path' => '/sip-users', 'page' => 'SIP Users', 'keywords' => ['cps', 'calls per second', 'sip cps']],
            ['title' => 'SIP concurrent (CC)', 'path' => '/sip-users', 'page' => 'SIP Users', 'keywords' => ['cc', 'concurrent', 'channels', 'call limit', 'max channels']],
            ['title' => 'SIP limits & CAP', 'path' => '/my-rates', 'page' => 'My Tariff', 'keywords' => ['cap', 'cps', 'cc', 'sip cap', 'limits']],
            ['title' => 'System max CPS', 'path' => '/settings', 'page' => 'Settings', 'keywords' => ['cps', 'system cps', 'capacity', 'calls per second']],
            ['title' => 'System max concurrent', 'path' => '/settings', 'page' => 'Settings', 'keywords' => ['cc', 'concurrent', 'capacity', 'system cc']],
            ['title' => 'Kill switch', 'path' => '/settings', 'page' => 'Settings', 'keywords' => ['kill', 'emergency', 'block calls', 'outbound']],
            ['title' => 'Failover SIP codes', 'path' => '/settings', 'page' => 'Settings', 'keywords' => ['failover', '503', 'tcap', 'ucap', 'sip code']],
            ['title' => 'Update / version', 'path' => '/settings/version', 'page' => 'Update', 'keywords' => ['update', 'upd', 'upgrade', 'version', 'release']],
            ['title' => 'Prefixes', 'path' => '/prefixes', 'page' => 'Prefixes', 'keywords' => ['prefix', 'pre', 'destination', 'area']],
            ['title' => 'Plan prefixes', 'path' => '/plan-prefixes', 'page' => 'Plan Prefixes', 'keywords' => ['prefix', 'pre', 'plan', 'rate']],
            ['title' => 'Trunk groups', 'path' => '/trunk-groups', 'page' => 'Trunk Groups', 'keywords' => ['trunk', 'tru', 'group', 'tg', 'failover']],
            ['title' => 'CallerID groups', 'path' => '/callerid-groups', 'page' => 'CallerID', 'keywords' => ['callerid', 'cli', 'cid', 'ani']],
            ['title' => 'CLI restriction', 'path' => '/cli-restrictions', 'page' => 'CLI Restriction', 'keywords' => ['cli', 'restrict', 'ani', 'callerid']],
            ['title' => 'DNC list', 'path' => '/dnc', 'page' => 'DNC', 'keywords' => ['dnc', 'do not call', 'blacklist']],
            ['title' => 'Disk clean', 'path' => '/settings/system-tools?tab=disk', 'page' => 'System Tools', 'keywords' => ['disk', 'clean', 'vacuum', 'log']],
            ['title' => 'Cron jobs', 'path' => '/settings/system-tools?tab=cron', 'page' => 'System Tools', 'keywords' => ['cron', 'schedule', 'report', 'backup', 'binlog']],
            ['title' => 'Backup', 'path' => '/settings/backup', 'page' => 'Backup/Restore', 'keywords' => ['backup', 'restore', 'export', 'dump']],
            ['title' => 'SSL certificate', 'path' => '/settings/ssl', 'page' => 'SSL', 'keywords' => ['ssl', 'tls', 'https', 'cert']],
            ['title' => 'Firewall / fail2ban', 'path' => '/settings/system-tools?tab=firewall', 'page' => 'System Tools', 'keywords' => ['firewall', 'ban', 'fail2ban', 'security', 'allowlist']],
            ['title' => 'Live CPS', 'path' => '/calls-online', 'page' => 'Calls Online', 'keywords' => ['cps', 'live', 'online', 'active']],
            ['title' => 'Dial Lab CPS/CC', 'path' => '/dial-lab', 'page' => 'Dial Lab', 'keywords' => ['cps', 'cc', 'lab', 'test', 'dummy']],
            ['title' => 'Wipe reports', 'path' => '/settings/system-tools?tab=wipe', 'page' => 'System Tools', 'keywords' => ['wipe', 'reports', 'summary', 'rollup']],
            ['title' => 'Admin SIP (spy)', 'path' => '/settings/system-tools?tab=admin-sip', 'page' => 'System Tools', 'keywords' => ['admin sip', 'spy', 'listen', 'monitor']],
            ['title' => 'ASR Cool-down', 'path' => '/settings/system-tools?tab=asr-cooldown', 'page' => 'System Tools', 'keywords' => ['asr', 'cooldown', 'cool-down', 'low asr', 'cpu']],
            ['title' => 'Restart OpenSIPS', 'path' => '/settings/system-tools?tab=restart', 'page' => 'System Tools', 'keywords' => ['restart', 'reload', 'opensips']],
            ['title' => 'Desktop API gate', 'path' => '/settings/system-tools?tab=api', 'page' => 'System Tools', 'keywords' => ['api', 'desktop', 'softphone']],
            ['title' => 'Refill balance', 'path' => '/billing/refill', 'page' => 'Refills', 'keywords' => ['refill', 'credit', 'balance', 'topup']],
            ['title' => 'Voucher redeem', 'path' => '/billing/redeem-voucher', 'page' => 'Redeem voucher', 'keywords' => ['voucher', 'redeem', 'code', 'coupon']],
        ];
    }
}
