<?php
/**
 * @var array<string, list<array{key:string,label:string,audience:string,path:?string,parent:?string,enabled:bool}>> $groups
 * @var string $vendorName
 * @var string $activeTab
 */
$activeTab = in_array(($activeTab ?? 'admin'), ['admin', 'user'], true) ? $activeTab : 'admin';

/** @var array<string, string> admin feature key => customer feature key for shared paths */
$pairToUser = [
    'menu.clients.sip_users' => 'menu.customer.sip_users',
    'menu.clients.web_dialer' => 'menu.customer.web_dialer',
    'menu.clients.calls_online' => 'menu.customer.calls_online',
    'menu.clients.ip_endpoints' => 'menu.customer.ip_endpoints',
    'menu.dids.assignments' => 'menu.customer.dids',
    'menu.billing.payments' => 'menu.customer.payments',
    'menu.reports.cdr' => 'menu.customer.cdr',
    'menu.reports.later_cdr' => 'menu.customer.later_cdr',
    'menu.reports.recordings' => 'menu.customer.recordings',
    'menu.reports.audit' => 'menu.customer.audit',
    'menu.reports.summary' => 'menu.customer.reports',
    'dash.admin.kpis' => 'dash.customer.traffic',
    'dash.admin.shortcuts' => 'dash.customer.payments',
];
$pairToAdmin = array_flip($pairToUser);

/** Flatten catalog into one menu row list (every option once), with adminKey + userKey. */
$byKey = [];
foreach ($groups as $group => $items) {
    foreach ($items as $it) {
        $byKey[$it['key']] = $it + ['group' => (string) $group];
    }
}

$unified = [];
$seen = [];
foreach ($byKey as $key => $it) {
    $audience = (string) ($it['audience'] ?? '');
    if ($audience === 'customer') {
        if (isset($pairToAdmin[$key])) {
            continue; // folded into the admin partner row
        }
        $adminKey = null;
        $userKey = $key;
        $rowId = 'user:' . $key;
    } else {
        $adminKey = $key;
        $userKey = $pairToUser[$key] ?? null;
        $rowId = 'admin:' . $key;
    }
    if (isset($seen[$rowId])) {
        continue;
    }
    $seen[$rowId] = true;
    $userMeta = ($userKey !== null && isset($byKey[$userKey])) ? $byKey[$userKey] : null;
    $parent = $it['parent'] ?? null;
    $unified[(string) $it['group']][] = [
        'label' => (string) $it['label'],
        'path' => $it['path'] ?? ($userMeta['path'] ?? null),
        'parent' => is_string($parent) && $parent !== '' ? $parent : null,
        'adminKey' => $adminKey,
        'userKey' => $userKey,
        'adminEnabled' => $adminKey !== null ? !empty($byKey[$adminKey]['enabled']) : false,
        'userEnabled' => $userKey !== null && isset($byKey[$userKey]) ? !empty($byKey[$userKey]['enabled']) : false,
    ];
}

// Keep nested tabs directly under their parent page within each group.
foreach ($unified as $group => $items) {
    $children = [];
    foreach ($items as $row) {
        $parent = $row['parent'] ?? null;
        if (is_string($parent) && $parent !== '') {
            $children[$parent][] = $row;
        }
    }
    $ordered = [];
    $placed = [];
    foreach ($items as $row) {
        $key = (string) ($row['adminKey'] ?? $row['userKey'] ?? '');
        $parent = $row['parent'] ?? null;
        if (is_string($parent) && $parent !== '') {
            continue;
        }
        if ($key !== '' && isset($placed[$key])) {
            continue;
        }
        $ordered[] = $row;
        if ($key !== '') {
            $placed[$key] = true;
        }
        foreach ($children[$key] ?? [] as $child) {
            $ck = (string) ($child['adminKey'] ?? $child['userKey'] ?? '');
            if ($ck !== '' && isset($placed[$ck])) {
                continue;
            }
            $ordered[] = $child;
            if ($ck !== '') {
                $placed[$ck] = true;
            }
        }
    }
    foreach ($children as $childRows) {
        foreach ($childRows as $child) {
            $ck = (string) ($child['adminKey'] ?? $child['userKey'] ?? '');
            if ($ck !== '' && isset($placed[$ck])) {
                continue;
            }
            $ordered[] = $child;
            if ($ck !== '') {
                $placed[$ck] = true;
            }
        }
    }
    $unified[$group] = $ordered;
}

// Ensure customer-only groups still appear under a clear group name on both tabs.
$adminCount = 0;
$userCount = 0;
foreach ($unified as $items) {
    foreach ($items as $row) {
        if ($row['adminKey'] !== null) {
            $adminCount++;
        }
        if ($row['userKey'] !== null) {
            $userCount++;
        }
    }
}

$renderMatrix = static function (array $matrix, string $tabKey) use ($activeTab): void {
    $paneId = 'pane-' . $tabKey;
    $tabId = 'tab-' . $tabKey;
    $active = $activeTab === $tabKey;
    $keyField = $tabKey === 'user' ? 'userKey' : 'adminKey';
    $enabledField = $tabKey === 'user' ? 'userEnabled' : 'adminEnabled';
    $first = true;
    ?>
    <div class="tab-pane fade<?= $active ? ' show active' : '' ?>" id="<?= e($paneId) ?>" role="tabpanel" aria-labelledby="<?= e($tabId) ?>">
        <?php if ($matrix === []): ?>
            <div class="alert alert-secondary mt-3 mb-0">No menus are registered yet.</div>
        <?php else: ?>
            <?php foreach ($matrix as $group => $items): ?>
                <div class="os-table-wrap os-report-card mb-3<?= $first ? ' mt-3' : '' ?>">
                    <?php $first = false; ?>
                    <div class="px-3 py-2 border-bottom" style="background:linear-gradient(180deg,#f0fafb,#e8f4f6)">
                        <strong><?= e((string) $group) ?></strong>
                        <span class="small text-muted ms-2"><?= e((string) count($items)) ?> options</span>
                    </div>
                    <div class="table-responsive">
                        <table class="table table-sm mb-0 os-table">
                            <thead>
                            <tr>
                                <th style="width:3rem">On</th>
                                <th>Option</th>
                                <th>Path</th>
                            </tr>
                            </thead>
                            <tbody>
                            <?php foreach ($items as $it):
                                $featKey = $it[$keyField] ?? null;
                                $enabled = !empty($it[$enabledField]);
                                $hasKey = is_string($featKey) && $featKey !== '';
                                $isTab = !empty($it['parent']);
                                ?>
                                <tr<?= $hasKey ? '' : ' class="table-secondary"' ?>>
                                    <td>
                                        <?php if ($hasKey): ?>
                                            <input type="checkbox" class="form-check-input" name="features[<?= e($featKey) ?>]" value="1"
                                                <?= $enabled ? ' checked' : '' ?>
                                                data-feat-toggle data-feat-tab="<?= e($tabKey) ?>"
                                                <?= $isTab ? ' data-feat-parent="' . e((string) $it['parent']) . '"' : '' ?>>
                                        <?php else: ?>
                                            <input type="checkbox" class="form-check-input" disabled title="Not available for this group" aria-label="Not available for this group">
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if ($isTab): ?>
                                            <span class="text-muted me-1">↳</span><span class="small text-muted">Tab ·</span>
                                        <?php endif; ?>
                                        <?= e($it['label']) ?>
                                        <?php if (!$hasKey): ?>
                                            <span class="small text-muted ms-1">(not for this group)</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="os-mono small text-muted"><?= e((string) ($it['path'] ?? '— dashboard —')) ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>
    <?php
};
?>
<div class="os-page-head">
    <div>
        <h1 class="os-page-title">Access</h1>
        <p class="os-page-sub">Vendor controls · signed in as <span class="os-mono"><?= e($vendorName) ?></span>. You always keep full access. Every menu appears in both tabs — allow or disallow separately for the admin group and the user group.</p>
    </div>
    <a class="btn btn-outline-secondary btn-sm" href="<?= e(url('/settings')) ?>"><i class="bi bi-arrow-left me-1"></i>Settings</a>
</div>

<form method="post" action="<?= e(url('/settings/admin-access')) ?>" class="os-report-page" id="access-visibility-form" autocomplete="off">
    <?= csrf_field() ?>
    <input type="hidden" name="active_tab" id="access_active_tab" value="<?= e($activeTab) ?>">

    <div class="os-report-filters mb-0">
        <div class="os-report-filters-head">
            <div class="os-form-section-kicker">Visibility matrix</div>
            <p class="os-form-section-lead mb-0">Uncheck an option to hide it from that group. Nested <strong>Tab</strong> rows (e.g. System Tools → Firewall) can be allowed one-by-one. Direct URLs are blocked too. Admins can further restrict sub-users under Settings → User Access. Saving keeps both tabs.</p>
        </div>
        <div class="d-flex flex-wrap gap-2">
            <button type="submit" class="btn btn-primary btn-sm" data-once><i class="bi bi-check2 me-1"></i>Save visibility</button>
            <button type="button" class="btn btn-outline-secondary btn-sm" data-feat-all="1">Enable all on tab</button>
            <button type="button" class="btn btn-outline-secondary btn-sm" data-feat-all="0">Disable all on tab</button>
        </div>
    </div>

    <ul class="nav nav-tabs mb-0" role="tablist">
        <li class="nav-item" role="presentation">
            <button class="nav-link<?= $activeTab === 'admin' ? ' active' : '' ?>" id="tab-admin" type="button"
                    data-bs-toggle="tab" data-bs-target="#pane-admin" role="tab"
                    aria-controls="pane-admin" aria-selected="<?= $activeTab === 'admin' ? 'true' : 'false' ?>"
                    data-tab="admin" data-access-tab>
                Admin access
                <span class="badge text-bg-primary ms-1"><?= e((string) $adminCount) ?></span>
            </button>
        </li>
        <li class="nav-item" role="presentation">
            <button class="nav-link<?= $activeTab === 'user' ? ' active' : '' ?>" id="tab-user" type="button"
                    data-bs-toggle="tab" data-bs-target="#pane-user" role="tab"
                    aria-controls="pane-user" aria-selected="<?= $activeTab === 'user' ? 'true' : 'false' ?>"
                    data-tab="user" data-access-tab>
                User access
                <span class="badge text-bg-success ms-1"><?= e((string) $userCount) ?></span>
            </button>
        </li>
    </ul>

    <div class="tab-content">
        <?php $renderMatrix($unified, 'admin'); ?>
        <?php $renderMatrix($unified, 'user'); ?>
    </div>

    <div class="os-entity-form-foot border rounded-3 px-3 py-3 d-flex gap-2 mt-3">
        <button type="submit" class="btn btn-primary" data-once><i class="bi bi-check2 me-1"></i>Save visibility</button>
        <a class="btn btn-outline-secondary" href="<?= e(url('/')) ?>">Cancel</a>
    </div>
</form>
<script>
(function () {
  var tabInput = document.getElementById('access_active_tab');
  document.querySelectorAll('[data-access-tab]').forEach(function (btn) {
    btn.addEventListener('shown.bs.tab', function () {
      if (tabInput) tabInput.value = btn.getAttribute('data-tab') || 'admin';
    });
    btn.addEventListener('click', function () {
      if (tabInput) tabInput.value = btn.getAttribute('data-tab') || 'admin';
    });
  });
  document.querySelectorAll('[data-feat-all]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var on = btn.getAttribute('data-feat-all') === '1';
      var tab = tabInput ? tabInput.value : 'admin';
      document.querySelectorAll('[data-feat-toggle][data-feat-tab="' + tab + '"]').forEach(function (cb) {
        cb.checked = on;
      });
    });
  });
})();
</script>
