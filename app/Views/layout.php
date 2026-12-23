<?php
/** @var string $content @var string $title @var array $flashes @var array $menu */
$user = current_user();
$roleLabels = [
    'super_admin' => 'Super Admin', 'admin' => 'Admin', 'reseller' => 'Reseller',
    'customer_owner' => 'Customer', 'customer_tech' => 'Customer Tech', 'reporter' => 'Reporter',
];
$currentPath = \Ownswitch\App::request()?->path ?? '/';
// Longest menu-path match only — avoids /reports/summary-day lighting up summary-day-trunk too.
$menuPaths = ['/'];
foreach ($menu as $section) {
    foreach ($section['items'] as $item) {
        $menuPaths[] = (string) ($item['path'] ?? '');
    }
}
$menuPaths = array_values(array_unique(array_filter($menuPaths, static fn ($p) => $p !== '')));
usort($menuPaths, static fn ($a, $b) => strlen($b) <=> strlen($a));
$activeMenuPath = null;
foreach ($menuPaths as $p) {
    if ($p === '/') {
        if ($currentPath === '/') {
            $activeMenuPath = '/';
            break;
        }
        continue;
    }
    if ($currentPath === $p || str_starts_with($currentPath, rtrim($p, '/') . '/')) {
        $activeMenuPath = $p;
        break;
    }
}
$itemActive = static function (string $path) use ($activeMenuPath): bool {
    return $activeMenuPath !== null && $path === $activeMenuPath;
};
$sectionActive = static function (array $section) use ($itemActive): bool {
    foreach ($section['items'] as $item) {
        if ($itemActive((string) $item['path'])) {
            return true;
        }
    }
    return false;
};
$initials = static function (string $name): string {
    $parts = preg_split('/\s+/', trim($name)) ?: [];
    $a = strtoupper(substr($parts[0] ?? 'U', 0, 1));
    $b = strtoupper(substr($parts[1] ?? '', 0, 1));
    return $a . $b;
};
$logoUrl = null;
$footerBrand = 'ON Switch';
try {
    $settingsSvc = new \Ownswitch\Services\Settings\SettingsService(\Ownswitch\App::db());
    $logoUrl = switch_logo_url();
    $sn = $settingsSvc->get('switch_name', '');
    if (is_string($sn) && trim($sn) !== '') {
        $footerBrand = trim($sn);
        // Legacy product name → ON Switch
        if (preg_match('/^own[\s_-]*switch$/i', $footerBrand)) {
            $footerBrand = 'ON Switch';
        }
    }
} catch (\Throwable) {
    $logoUrl = null;
}
$headerBalance = null;
if ($user && in_array($user['role'] ?? '', ['customer_owner', 'customer_tech'], true) && !empty($user['customer_id'])) {
    try {
        $led = new \Ownswitch\Services\Billing\LedgerService(\Ownswitch\App::db());
        $headerBalance = $led->balance((int) $user['customer_id']);
    } catch (\Throwable) {
        $headerBalance = null;
    }
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow">
    <title><?= e($title) ?> · <?= e($footerBrand) ?></title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" crossorigin="anonymous">
    <link rel="stylesheet" href="<?= e(asset('css/app.css')) ?>">
    <script>
    (function () {
        try {
            var root = document.documentElement;
            var theme = localStorage.getItem('osTheme');
            var font = localStorage.getItem('osFontSize');
            if (theme !== 'dark' && theme !== 'light') { theme = 'light'; }
            if (font !== 'large' && font !== 'small') { font = 'small'; }
            root.setAttribute('data-theme', theme);
            root.setAttribute('data-font-size', font);
            <?php if ($user): ?>
            if (localStorage.getItem('osSidebarPinned') === '0') root.classList.add('os-sidebar-hidden');
            <?php endif; ?>
        } catch (e) {
            document.documentElement.setAttribute('data-theme', 'light');
            document.documentElement.setAttribute('data-font-size', 'small');
        }
    })();
    </script>
</head>
<?php
$customerAccountStatus = isset($customerAccountStatus) ? (string) $customerAccountStatus : null;
$isCustomerSuspended = $customerAccountStatus === 'suspended';
$isCustomerClosed = $customerAccountStatus === 'closed';
$bodyExtra = '';
if ($user && $isCustomerSuspended) {
    $bodyExtra .= ' os-account-suspended';
}
if ($user && $isCustomerClosed) {
    $bodyExtra .= ' os-account-closed';
}
?>
<?php
$permView = $permAdd = $permEdit = $permDelete = '1';
if ($user) {
    try {
        $permSvc = new \Ownswitch\Services\Access\FeatureVisibilityService(\Ownswitch\App::db());
        $permReq = \Ownswitch\App::request();
        $permPath = $permReq ? (string) $permReq->path : '/';
        $permQuery = $permReq ? $permReq->query : [];
        $permKey = $permSvc->pageKeyForPath($permPath, is_array($permQuery) ? $permQuery : []);
        if (is_string($permKey) && $permKey !== '') {
            $permView = $permSvc->can($user, $permKey, 'view') ? '1' : '0';
            $permAdd = $permSvc->can($user, $permKey, 'add') ? '1' : '0';
            $permEdit = $permSvc->can($user, $permKey, 'edit') ? '1' : '0';
            $permDelete = $permSvc->can($user, $permKey, 'delete') ? '1' : '0';
        }
    } catch (\Throwable) {
    }
}
?>
<body class="os-body<?= $user ? ' os-app' : ' os-auth-body' ?><?= e($bodyExtra) ?>" data-perm-view="<?= e($permView) ?>" data-perm-add="<?= e($permAdd) ?>" data-perm-edit="<?= e($permEdit) ?>" data-perm-delete="<?= e($permDelete) ?>">
<?php if ($user):
    $sideIcons = [
        'Clients' => 'bi-people',
        'DIDs' => 'bi-telephone',
        'Billing' => 'bi-credit-card',
        'Rates' => 'bi-tags',
        'Reports' => 'bi-bar-chart',
        'Routes' => 'bi-signpost-split',
        'Stats' => 'bi-graph-up',
        'Settings' => 'bi-gear',
    ];
    $subIcons = [
        '/users' => 'bi-person-badge',
        '/sip-users' => 'bi-headset',
        '/web-dialer' => 'bi-phone',
        '/calls-online' => 'bi-broadcast',
        '/dial-lab' => 'bi-lightning-charge',
        '/ip-endpoints' => 'bi-hdd-network',
        '/buy-numbers' => 'bi-cart-plus',
        '/did-connections' => 'bi-diagram-3',
        '/did-providers' => 'bi-building',
        '/dids' => 'bi-telephone-forward',
        '/did-assignments' => 'bi-telephone-inbound',
        '/billing/refill' => 'bi-wallet2',
        '/payments' => 'bi-cash-coin',
        '/payments/add-funds' => 'bi-plus-circle',
        '/vouchers' => 'bi-ticket-perforated',
        '/billing/redeem-voucher' => 'bi-gift',
        '/billing/preview' => 'bi-calculator',
        '/rate-plans' => 'bi-journal-text',
        '/plan-prefixes' => 'bi-diagram-3',
        '/tariffs' => 'bi-currency-dollar',
        '/prefixes' => 'bi-hash',
        '/area-codes' => 'bi-geo-alt',
        '/custom-rates' => 'bi-sliders',
        '/tariffs/import' => 'bi-upload',
        '/prefixes/import' => 'bi-file-earmark-arrow-up',
        '/area-codes/import' => 'bi-file-earmark-arrow-up',
        '/cdrs' => 'bi-journal-richtext',
        '/reports/latest-cdr' => 'bi-clock-history',
        '/reports/cdr-reconciliation' => 'bi-arrow-left-right',
        '/reports/summary-day' => 'bi-calendar-day',
        '/reports/summary-day-user' => 'bi-person-lines-fill',
        '/reports/summary-day-trunk' => 'bi-hdd-stack',
        '/reports/summary-month' => 'bi-calendar-month',
        '/reports/summary-month-user' => 'bi-people',
        '/reports/summary-month-trunk' => 'bi-diagram-2',
        '/reports/summary-user' => 'bi-person',
        '/reports/summary-trunk' => 'bi-share',
        '/reports/summary-destination' => 'bi-geo',
        '/reports/summary-month-destination' => 'bi-map',
        '/reports/pdd' => 'bi-hourglass-split',
        '/reports/sip-response' => 'bi-chat-left-dots',
        '/reports/financial' => 'bi-graph-up-arrow',
        '/recordings' => 'bi-mic',
        '/fraud' => 'bi-shield-exclamation',
        '/audit-logs' => 'bi-clipboard-check',
        '/my-rates' => 'bi-tag',
        '/providers' => 'bi-buildings',
        '/trunks' => 'bi-ethernet',
        '/trunk-groups' => 'bi-collection',
        '/provider-rates' => 'bi-cash-stack',
        '/destination-policies' => 'bi-funnel',
        '/routing/simulate' => 'bi-play-circle',
        '/stats/users' => 'bi-person-bounding-box',
        '/stats/carriers' => 'bi-bar-chart-line',
        '/settings' => 'bi-sliders2',
        '/docs' => 'bi-book',
        '/settings/ssl' => 'bi-lock',
        '/settings/stir-shaken' => 'bi-shield-check',
        '/settings/webrtc' => 'bi-camera-video',
        '/cli-restrictions' => 'bi-telephone-x',
        '/callerid-groups' => 'bi-person-vcard',
        '/dnc' => 'bi-slash-circle',
        '/settings/system-tools' => 'bi-tools',
        '/settings/backup' => 'bi-cloud-arrow-down',
        '/settings/payments' => 'bi-credit-card-2-front',
        '/settings/chatbox' => 'bi-chat-dots',
        '/settings/version' => 'bi-arrow-repeat',
        '/system/status' => 'bi-heart-pulse',
        '/settings/user-access' => 'bi-person-lock',
        '/settings/admin-access' => 'bi-key',
    ];
?>
<aside class="os-sidebar" id="osSidebar">
    <div class="os-sidebar-brand">
        <a class="os-logo" href="<?= e(url('/')) ?>">
            <?php if ($logoUrl): ?>
                <img src="<?= e($logoUrl) ?>" alt="<?= e($footerBrand) ?>" class="os-logo-img">
            <?php else: ?>
                <span class="os-logo-mark">ON</span>
                <span class="os-logo-text"><?= e($footerBrand) ?></span>
            <?php endif; ?>
        </a>
        <button type="button" class="os-pin-btn" id="osSidebarPin" aria-pressed="true" title="Unpin menu" aria-label="Unpin menu">
            <i class="bi bi-pin-angle-fill" aria-hidden="true"></i>
        </button>
    </div>
    <nav class="os-side-nav" aria-label="Main">
        <?php
        $menuSearch = is_array($menuSearch ?? null) ? $menuSearch : [];
        $menuSearchOut = [];
        foreach ($menuSearch as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $path = (string) ($entry['path'] ?? '');
            $menuSearchOut[] = [
                'title' => (string) ($entry['title'] ?? ''),
                'path' => $path,
                'href' => url($path !== '' ? $path : '/'),
                'section' => (string) ($entry['section'] ?? ''),
                'type' => (string) ($entry['type'] ?? 'page'),
                'keywords' => array_values(array_map('strval', (array) ($entry['keywords'] ?? []))),
                'blurb' => (string) ($entry['blurb'] ?? ''),
            ];
        }
        // Attribute values decode HTML entities; <script> text does not — so keep the index on data-*.
        $menuSearchJson = json_encode($menuSearchOut, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '[]';
        ?>
        <div class="os-menu-search" data-os-menu-search data-os-menu-search-index="<?= e($menuSearchJson) ?>">
            <label class="visually-hidden" for="osMenuSearch">Quick search menus and pages</label>
            <div class="os-menu-search-field">
                <i class="bi bi-search" aria-hidden="true"></i>
                <input type="search" id="osMenuSearch" class="os-menu-search-input" placeholder="Search menus…" autocomplete="off" spellcheck="false" enterkeyhint="search">
                <button type="button" class="os-menu-search-clear" data-os-menu-search-clear hidden aria-label="Clear search">&times;</button>
            </div>
            <div class="os-menu-search-results" data-os-menu-search-results hidden role="listbox" aria-label="Search results"></div>
        </div>
        <a class="os-side-link<?= $itemActive('/') ? ' is-active' : '' ?>" href="<?= e(url('/')) ?>">
            <i class="bi bi-speedometer2" aria-hidden="true"></i>
            <span>Dashboard</span>
        </a>
        <?php foreach ($menu as $section):
            $active = $sectionActive($section);
            $icon = $sideIcons[$section['label']] ?? 'bi-folder';
            ?>
            <div class="os-side-group<?= $active ? ' is-open' : '' ?>">
                <button type="button" class="os-side-group-btn<?= $active ? ' is-active' : '' ?>" aria-expanded="<?= $active ? 'true' : 'false' ?>">
                    <i class="bi <?= e($icon) ?>" aria-hidden="true"></i>
                    <span><?= e($section['label']) ?></span>
                    <i class="bi bi-chevron-down os-side-chevron" aria-hidden="true"></i>
                </button>
                <div class="os-side-sub">
                    <?php foreach ($section['items'] as $item):
                        $subPath = (string) ($item['path'] ?? '');
                        $subIcon = $subIcons[$subPath] ?? 'bi-dot';
                        ?>
                        <a class="os-side-sublink<?= $itemActive($subPath) ? ' is-active' : '' ?>" href="<?= e(url($subPath)) ?>">
                            <i class="bi <?= e($subIcon) ?>" aria-hidden="true"></i>
                            <span><?= e((string) $item['label']) ?></span>
                        </a>
                    <?php endforeach; ?>
                </div>
            </div>
        <?php endforeach; ?>
    </nav>
    <?php
    $navVersion = '';
    try {
        $navVersion = (new \Ownswitch\Services\System\VersionService())->installedShort();
    } catch (\Throwable) {
        $navVersion = '';
    }
    ?>
    <div class="os-sidebar-foot">
        <div class="os-sidebar-version" title="Installed version">
            <span class="os-sidebar-version-lbl">Version</span>
            <span class="os-sidebar-version-num os-mono"><?= e($navVersion !== '' ? $navVersion : '—') ?></span>
        </div>
    </div>
</aside>
<div class="os-sidebar-backdrop" id="osSidebarBackdrop" hidden></div>
<div class="os-shell">
<header class="os-header">
    <div class="os-header-inner">
        <button class="btn os-nav-burger" type="button" id="osSidebarOpen" aria-controls="osSidebar" aria-expanded="false" aria-label="Show menu">
            <i class="bi bi-list fs-4"></i>
        </button>
        <a class="os-logo os-top-logo" href="<?= e(url('/')) ?>">
            <?php if ($logoUrl): ?>
                <img src="<?= e($logoUrl) ?>" alt="<?= e($footerBrand) ?>" class="os-logo-img">
            <?php else: ?>
                <span class="os-logo-mark">ON</span>
                <span class="os-logo-text"><?= e($footerBrand) ?></span>
            <?php endif; ?>
        </a>

        <div class="os-header-actions">
            <?php if ($user && in_array($user['role'] ?? '', ['customer_owner', 'customer_tech'], true) && !empty($user['customer_id'])): ?>
                <div class="os-cc-pill" id="osCcPill" title="Concurrent calls: allowed / in use" data-os-cc data-url="<?= e(url('/api/live/concurrent')) ?>">
                    <span class="os-cc-k">CC</span>
                    <span class="os-cc-v" data-os-cc-value>— / —</span>
                </div>
            <?php endif; ?>
            <?php if ($headerBalance !== null): ?>
                <div class="os-balance-chip" title="Available balance">
                    <span class="os-dot os-dot-ok"></span>
                    <span class="os-balance-label">Balance</span>
                    <strong class="os-mono"><?= e(fmt_money($headerBalance, 2)) ?></strong>
                </div>
            <?php endif; ?>
            <div class="os-theme-toggle" role="group" aria-label="Theme">
                <button type="button" class="os-theme-btn" data-os-theme="light" title="Light theme" aria-label="Light theme">
                    <i class="bi bi-sun-fill" aria-hidden="true"></i>
                </button>
                <button type="button" class="os-theme-btn" data-os-theme="dark" title="Dark theme" aria-label="Dark theme">
                    <i class="bi bi-moon-stars-fill" aria-hidden="true"></i>
                </button>
            </div>
            <div class="dropdown">
                <button class="os-avatar-btn dropdown-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false" aria-label="Account">
                    <span class="os-avatar"><?= e($initials((string) $user['name'])) ?></span>
                </button>
                <ul class="dropdown-menu dropdown-menu-end os-dd-menu shadow-sm border-0">
                    <li class="px-3 py-2">
                        <div class="fw-semibold"><?= e((string) $user['name']) ?></div>
                        <div class="small text-muted"><?= e((string) $user['email']) ?></div>
                        <div class="small text-muted"><?= e($roleLabels[$user['role']] ?? (string) $user['role']) ?></div>
                    </li>
                    <li><hr class="dropdown-divider"></li>
                    <li><a class="dropdown-item" href="<?= e(url('/account/profile')) ?>"><i class="bi bi-person-gear me-2"></i>My profile</a></li>
                    <li><a class="dropdown-item" href="<?= e(url('/account/password')) ?>"><i class="bi bi-key me-2"></i>Change password</a></li>
                    <li>
                        <form method="post" action="<?= e(url('/logout')) ?>">
                            <?= csrf_field() ?>
                            <button type="submit" class="dropdown-item text-danger"><i class="bi bi-box-arrow-right me-2"></i>Sign out</button>
                        </form>
                    </li>
                </ul>
            </div>
            <form method="post" action="<?= e(url('/logout')) ?>" class="os-logout-form">
                <?= csrf_field() ?>
                <button type="submit" class="os-logout-btn" title="Log out" aria-label="Log out">
                    <i class="bi bi-box-arrow-right" aria-hidden="true"></i>
                </button>
            </form>
        </div>
    </div>
</header>
<?php
$tabPath = $activeMenuPath ?: $currentPath;
$tabLabel = (string) $title;
$tabIcon = 'bi-window';
if ($tabPath === '/') {
    $tabLabel = 'Dashboard';
    $tabIcon = 'bi-speedometer2';
} else {
    foreach ($menu as $section) {
        foreach ($section['items'] as $item) {
            if ((string) ($item['path'] ?? '') === $tabPath) {
                $tabLabel = (string) ($item['label'] ?? $tabLabel);
                break 2;
            }
        }
    }
    $tabIcon = $subIcons[$tabPath] ?? 'bi-window';
}
?>
<nav class="os-open-tabs" id="osOpenTabs" aria-label="Open menus"
     data-user="<?= e((string) ($user['id'] ?? '0')) ?>"
     data-path="<?= e($tabPath) ?>"
     data-title="<?= e($tabLabel) ?>"
     data-icon="<?= e($tabIcon) ?>"
     data-href="<?= e(url($tabPath !== '' ? $tabPath : '/')) ?>"
     data-home="<?= e(url('/')) ?>">
    <div class="os-open-tabs-row" data-os-open-tabs-row></div>
</nav>

<main class="os-main-top">
    <?php if (!empty($killSwitch)): ?>
        <div class="alert alert-danger mb-3" role="alert">
            <strong>Emergency kill switch is ON.</strong> New outbound calls should be rejected. Turn it off in Settings when safe.
            <?php
            $cu = function_exists('current_user') ? current_user() : null;
            if (is_array($cu) && in_array((string) ($cu['role'] ?? ''), ['super_admin', 'admin'], true)): ?>
                <a class="alert-link ms-1" href="<?= e(url('/settings')) ?>">Open Settings</a>
            <?php endif; ?>
        </div>
    <?php endif; ?>
    <?php if ($isCustomerSuspended): ?>
        <div class="os-account-banner os-account-banner--suspended" role="alert">
            <i class="bi bi-exclamation-triangle-fill" aria-hidden="true"></i>
            <div>
                <strong>Your account is suspended.</strong>
                Please contact support.
            </div>
        </div>
    <?php endif; ?>
    <?php foreach ($flashes as $f): ?>
        <div class="alert alert-<?= e(in_array($f['type'], ['success', 'danger', 'warning', 'info'], true) ? $f['type'] : 'info') ?> alert-dismissible fade show" role="alert">
            <?= e($f['message']) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    <?php endforeach; ?>
    <?php if (!$isCustomerClosed): ?>
        <?= $content ?>
    <?php endif; ?>
</main>
<?php if ($isCustomerClosed): ?>
<div class="os-account-closed-lock" role="dialog" aria-modal="true" aria-labelledby="os-account-closed-title">
    <div class="os-account-closed-card">
        <div class="os-account-closed-icon" aria-hidden="true"><i class="bi bi-lock-fill"></i></div>
        <h2 id="os-account-closed-title">Account is Closed</h2>
        <p>Your account is Closed, please contact our support team.</p>
        <form method="post" action="<?= e(url('/logout')) ?>" class="mt-3 mb-0">
            <?= csrf_field() ?>
            <button type="submit" class="btn btn-outline-light btn-sm">Sign out</button>
        </form>
    </div>
</div>
<?php endif; ?>
<footer class="os-footer">
    <div class="os-footer-inner">
        <span class="os-footer-brand"><?= e($footerBrand) ?></span>
        <span class="os-footer-sep" aria-hidden="true">·</span>
        <span class="os-footer-meta">ON-Switch - Powered By <a href="https://xceedconnections.com/onswitch-hosted-switch-cloud.php" target="_blank" rel="noopener noreferrer">Xceed Connections</a></span>
    </div>
</footer>
</div>
<?php else: ?>
<main class="os-auth-page">
    <div class="os-auth-wrap">
        <?php foreach ($flashes as $f): ?>
            <div class="alert alert-<?= e(in_array($f['type'], ['success', 'danger', 'warning', 'info'], true) ? $f['type'] : 'info') ?> os-login-flash" role="alert"><?= e($f['message']) ?></div>
        <?php endforeach; ?>
        <?= $content ?>
        <p class="os-auth-foot mb-0">ON-Switch - Powered By <a href="https://xceedconnections.com/onswitch-hosted-switch-cloud.php" target="_blank" rel="noopener noreferrer">Xceed Connections</a></p>
    </div>
</main>
<?php endif; ?>
<?php if ($user): ?>
<div id="os-player" class="os-audio-dock" hidden>
    <div class="os-audio-dock-inner">
        <i class="bi bi-play-circle" aria-hidden="true"></i>
        <span class="os-audio-dock-label" id="os-player-label">Recording</span>
        <audio id="os-player-audio" controls preload="none"></audio>
        <a id="os-player-dl" class="btn btn-outline-secondary btn-sm" href="#"><i class="bi bi-download me-1"></i>Download</a>
    </div>
</div>
<?php endif; ?>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js" crossorigin="anonymous"></script>
<script src="<?= e(asset('js/app.js')) ?>"></script>
<?php foreach (($pageScripts ?? []) as $src): ?>
<script src="<?= e(asset((string) $src)) ?>"></script>
<?php endforeach; ?>
<?php
// Tawk.to chat widget — only when Settings → Chatbox is ON and both IDs are set.
$tawkPropertyId = '';
$tawkWidgetId = '';
$tawkEnabled = false;
try {
    $tawkSettings = new \Ownswitch\Services\Settings\SettingsService(\Ownswitch\App::db());
    $tawkEnabled = $tawkSettings->bool('tawk_enabled');
    $tawkPropertyId = trim((string) ($tawkSettings->get('tawk_property_id', '') ?? ''));
    $tawkWidgetId = trim((string) ($tawkSettings->get('tawk_widget_id', '') ?? ''));
} catch (\Throwable) {
    $tawkEnabled = false;
}
if ($tawkEnabled
    && $tawkPropertyId !== ''
    && $tawkWidgetId !== ''
    && preg_match('/^[A-Za-z0-9_-]+$/', $tawkPropertyId)
    && preg_match('/^[A-Za-z0-9_-]+$/', $tawkWidgetId)
):
    $tawkSrc = 'https://embed.tawk.to/' . rawurlencode($tawkPropertyId) . '/' . rawurlencode($tawkWidgetId);
    ?>
<script>
var Tawk_API = Tawk_API || {}, Tawk_LoadStart = new Date();
(function () {
    var s1 = document.createElement('script'), s0 = document.getElementsByTagName('script')[0];
    s1.async = true;
    s1.src = <?= json_encode($tawkSrc, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) ?>;
    s1.charset = 'UTF-8';
    s1.setAttribute('crossorigin', '*');
    s0.parentNode.insertBefore(s1, s0);
})();
</script>
<?php endif; ?>
</body>
</html>
