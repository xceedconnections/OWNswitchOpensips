<?php
/**
 * @var list<array{key:string,label:string,path:?string,group:string,parent:?string}> $pages
 * @var array<string, array<string, array{view:bool,add:bool,edit:bool,delete:bool}>> $matrix
 * @var string $vendorName
 * @var string $activeTab
 */
$activeTab = in_array(($activeTab ?? 'admin'), ['admin', 'user'], true) ? $activeTab : 'admin';
$pages = is_array($pages ?? null) ? $pages : [];
$matrix = is_array($matrix ?? null) ? $matrix : [];

$grouped = [];
foreach ($pages as $page) {
    $grouped[(string) ($page['group'] ?? 'Pages')][] = $page;
}
foreach ($grouped as $group => $items) {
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
        $key = (string) ($row['key'] ?? '');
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
            $ck = (string) ($child['key'] ?? '');
            if ($ck !== '' && isset($placed[$ck])) {
                continue;
            }
            $ordered[] = $child;
            if ($ck !== '') {
                $placed[$ck] = true;
            }
        }
    }
    $grouped[$group] = $ordered;
}

$pageCount = count($pages);
$actions = ['view' => 'View', 'add' => 'Add', 'edit' => 'Edit', 'delete' => 'Delete'];

$renderMatrix = static function (array $grouped, string $tabKey) use ($activeTab, $matrix, $actions): void {
    $audience = $tabKey === 'user' ? 'customer' : 'admin';
    $paneId = 'pane-' . $tabKey;
    $tabId = 'tab-' . $tabKey;
    $active = $activeTab === $tabKey;
    $first = true;
    ?>
    <div class="tab-pane fade<?= $active ? ' show active' : '' ?>" id="<?= e($paneId) ?>" role="tabpanel" aria-labelledby="<?= e($tabId) ?>">
        <?php if ($grouped === []): ?>
            <div class="alert alert-secondary mt-3 mb-0">No pages are registered yet.</div>
        <?php else: ?>
            <?php foreach ($grouped as $group => $items): ?>
                <div class="os-table-wrap os-report-card mb-3<?= $first ? ' mt-3' : '' ?>">
                    <?php $first = false; ?>
                    <div class="px-3 py-2 border-bottom" style="background:linear-gradient(180deg,#f0fafb,#e8f4f6)">
                        <strong><?= e((string) $group) ?></strong>
                        <span class="small text-muted ms-2"><?= e((string) count($items)) ?> options</span>
                    </div>
                    <div class="table-responsive">
                        <table class="table table-sm mb-0 os-table os-access-matrix">
                            <thead>
                            <tr>
                                <th>Option</th>
                                <th>Path</th>
                                <?php foreach ($actions as $label): ?>
                                    <th class="text-center"><?= e($label) ?></th>
                                <?php endforeach; ?>
                            </tr>
                            </thead>
                            <tbody>
                            <?php foreach ($items as $it):
                                $key = (string) ($it['key'] ?? '');
                                $perm = $matrix[$audience][$key] ?? ['view' => false, 'add' => false, 'edit' => false, 'delete' => false];
                                $isTab = !empty($it['parent']);
                                $viewOnly = str_starts_with($key, 'dash.');
                                ?>
                                <tr>
                                    <td>
                                        <?php if ($isTab): ?>
                                            <span class="text-muted me-1">↳</span><span class="small text-muted">Tab ·</span>
                                        <?php endif; ?>
                                        <?= e((string) ($it['label'] ?? $key)) ?>
                                    </td>
                                    <td class="os-mono small text-muted"><?= e((string) ($it['path'] ?? '— dashboard —')) ?></td>
                                    <?php foreach ($actions as $action => $label):
                                        $checked = !empty($perm[$action]);
                                        $disabled = $viewOnly && $action !== 'view';
                                        ?>
                                        <td class="text-center">
                                            <?php if ($disabled): ?>
                                                <span class="text-muted">—</span>
                                            <?php else: ?>
                                                <input type="checkbox" class="form-check-input"
                                                    name="perm[<?= e($tabKey) ?>][<?= e($key) ?>][<?= e($action) ?>]" value="1"
                                                    <?= $checked ? ' checked' : '' ?>
                                                    data-perm-box data-perm-tab="<?= e($tabKey) ?>" data-perm-key="<?= e($key) ?>"
                                                    data-perm-action="<?= e($action) ?>"
                                                    aria-label="<?= e($label . ' ' . (string) ($it['label'] ?? $key)) ?>">
                                            <?php endif; ?>
                                        </td>
                                    <?php endforeach; ?>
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
        <p class="os-page-sub">Vendor controls · signed in as <span class="os-mono"><?= e($vendorName) ?></span>. You always keep full access. Every page and tab is listed for the admin group and the user group. Choose View, Add, Edit, and Delete separately.</p>
    </div>
    <a class="btn btn-outline-secondary btn-sm" href="<?= e(url('/settings')) ?>"><i class="bi bi-arrow-left me-1"></i>Settings</a>
</div>

<form method="post" action="<?= e(url('/settings/admin-access')) ?>" class="os-report-page" id="access-visibility-form" autocomplete="off">
    <?= csrf_field() ?>
    <input type="hidden" name="active_tab" id="access_active_tab" value="<?= e($activeTab) ?>">

    <div class="os-report-filters mb-0">
        <div class="os-report-filters-head">
            <div class="os-form-section-kicker">Permission matrix</div>
            <p class="os-form-section-lead mb-0">View shows the page or tab. Add, Edit, and Delete control those actions. Nested <strong>Tab</strong> rows, including System Tools, can be set one by one. Direct URLs follow the same choices. Admins can further restrict sub-users under Settings → User Access. Saving keeps both tabs.</p>
        </div>
        <div class="d-flex flex-wrap gap-2">
            <button type="submit" class="btn btn-primary btn-sm" data-once><i class="bi bi-check2 me-1"></i>Save permissions</button>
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
                <span class="badge text-bg-primary ms-1"><?= e((string) $pageCount) ?></span>
            </button>
        </li>
        <li class="nav-item" role="presentation">
            <button class="nav-link<?= $activeTab === 'user' ? ' active' : '' ?>" id="tab-user" type="button"
                    data-bs-toggle="tab" data-bs-target="#pane-user" role="tab"
                    aria-controls="pane-user" aria-selected="<?= $activeTab === 'user' ? 'true' : 'false' ?>"
                    data-tab="user" data-access-tab>
                User access
                <span class="badge text-bg-success ms-1"><?= e((string) $pageCount) ?></span>
            </button>
        </li>
    </ul>

    <div class="tab-content">
        <?php $renderMatrix($grouped, 'admin'); ?>
        <?php $renderMatrix($grouped, 'user'); ?>
    </div>

    <div class="os-entity-form-foot border rounded-3 px-3 py-3 d-flex gap-2 mt-3">
        <button type="submit" class="btn btn-primary" data-once><i class="bi bi-check2 me-1"></i>Save permissions</button>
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
      document.querySelectorAll('[data-perm-box][data-perm-tab="' + tab + '"]').forEach(function (cb) {
        cb.checked = on;
      });
    });
  });
  document.querySelectorAll('[data-perm-box]').forEach(function (cb) {
    cb.addEventListener('change', function () {
      var tab = cb.getAttribute('data-perm-tab');
      var key = cb.getAttribute('data-perm-key');
      var action = cb.getAttribute('data-perm-action');
      var boxes = document.querySelectorAll('[data-perm-box][data-perm-tab="' + tab + '"][data-perm-key="' + key + '"]');
      if (action === 'view' && !cb.checked) {
        boxes.forEach(function (other) { other.checked = false; });
      } else if (action !== 'view' && cb.checked) {
        boxes.forEach(function (other) {
          if (other.getAttribute('data-perm-action') === 'view') other.checked = true;
        });
      }
    });
  });
})();
</script>
