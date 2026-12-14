<?php
/**
 * @var array<string,string> $values
 * @var array<string,string> $errors
 * @var string $activeTab
 * @var bool $tawkReady
 * @var string $tawkStatus active|incomplete|deactivated
 */
$v = $values;
$activeTab = ($activeTab ?? 'tawk') === 'tawk' ? 'tawk' : 'tawk';
$tawkStatus = in_array(($tawkStatus ?? ''), ['active', 'incomplete', 'deactivated'], true)
    ? (string) $tawkStatus
    : 'deactivated';
$err = static fn (string $k): string => !empty($errors[$k])
    ? '<div class="invalid-feedback d-block">' . e($errors[$k]) . '</div>' : '';
?>
<div class="os-page-head">
    <div>
        <h1 class="os-page-title">Chatbox</h1>
        <p class="os-page-sub">Embed and control the Tawk.to live chat widget on the portal</p>
    </div>
    <a class="btn btn-outline-secondary btn-sm" href="<?= e(url('/settings')) ?>"><i class="bi bi-gear me-1"></i>Settings</a>
</div>

<ul class="nav nav-tabs mb-0" role="tablist">
    <li class="nav-item" role="presentation">
        <button class="nav-link<?= $activeTab === 'tawk' ? ' active' : '' ?>" id="tab-tawk" type="button"
                data-bs-toggle="tab" data-bs-target="#pane-tawk" role="tab"
                aria-controls="pane-tawk" aria-selected="<?= $activeTab === 'tawk' ? 'true' : 'false' ?>">
            Tawk.to
            <?php if ($tawkReady): ?>
                <span class="badge text-bg-success ms-1">Active</span>
            <?php elseif ($tawkStatus === 'incomplete'): ?>
                <span class="badge text-bg-warning ms-1">Incomplete</span>
            <?php else: ?>
                <span class="badge text-bg-secondary ms-1">Deactivated</span>
            <?php endif; ?>
        </button>
    </li>
</ul>

<div class="tab-content">
    <div class="tab-pane fade show active" id="pane-tawk" role="tabpanel" aria-labelledby="tab-tawk">
        <form method="post" action="<?= e(url('/settings/chatbox')) ?>" class="os-panel col-12 border-top-0 rounded-top-0" autocomplete="off">
            <div class="p-3 p-md-4">
                <?= csrf_field() ?>
                <input type="hidden" name="active_tab" value="tawk">

                <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
                    <span class="small text-muted text-uppercase fw-semibold">Status</span>
                    <?php if ($tawkStatus === 'active'): ?>
                        <span class="badge text-bg-success">Active</span>
                        <span class="small text-muted">Chat widget is shown on the portal.</span>
                    <?php elseif ($tawkStatus === 'incomplete'): ?>
                        <span class="badge text-bg-warning text-dark">Incomplete</span>
                        <span class="small text-muted">ON, but Property ID / Widget ID missing — widget will not show.</span>
                    <?php else: ?>
                        <span class="badge text-bg-secondary">Deactivated</span>
                        <span class="small text-muted">Chat widget is not injected.</span>
                    <?php endif; ?>
                </div>

                <div class="mb-3">
                    <div class="form-check form-switch">
                        <input class="form-check-input" type="checkbox" role="switch" id="tawk_enabled" name="tawk_enabled" value="1"<?= ($v['tawk_enabled'] ?? '') === '1' ? ' checked' : '' ?>>
                        <label class="form-check-label" for="tawk_enabled">
                            Show Tawk.to on portal
                            <?= field_help('When ON and both IDs are set, the official Tawk.to widget loads on portal pages. When OFF, nothing is injected.') ?>
                        </label>
                    </div>
                </div>

                <div class="row g-3">
                    <div class="col-12 col-md-6">
                        <label class="form-label" for="tawk_property_id">Property ID</label>
                        <input class="form-control os-mono<?= isset($errors['tawk_property_id']) ? ' is-invalid' : '' ?>"
                               type="text" id="tawk_property_id" name="tawk_property_id"
                               value="<?= e($v['tawk_property_id'] ?? '') ?>" maxlength="64" autocomplete="off"
                               placeholder="e.g. 64f1a2b3c4d5e6f7a8b9c0d1">
                        <?= $err('tawk_property_id') ?>
                    </div>
                    <div class="col-12 col-md-6">
                        <label class="form-label" for="tawk_widget_id">Widget ID</label>
                        <input class="form-control os-mono<?= isset($errors['tawk_widget_id']) ? ' is-invalid' : '' ?>"
                               type="text" id="tawk_widget_id" name="tawk_widget_id"
                               value="<?= e($v['tawk_widget_id'] ?? '') ?>" maxlength="64" autocomplete="off"
                               placeholder="e.g. default">
                        <?= $err('tawk_widget_id') ?>
                    </div>
                    <div class="col-12">
                        <label class="form-label" for="tawk_embed_paste">Paste embed snippet or URL (optional)</label>
                        <textarea class="form-control os-mono" id="tawk_embed_paste" name="tawk_embed_paste" rows="4"
                                  placeholder="Paste the tawk.to embed script or https://embed.tawk.to/PROPERTY_ID/WIDGET_ID — IDs above are filled when empty."></textarea>
                        <div class="form-text">Managed on the official Tawk.to dashboard. Nothing is hardcoded in the app; leave fields empty until you paste your IDs.</div>
                    </div>
                </div>

                <div class="mt-4 d-flex flex-wrap gap-2">
                    <button type="submit" class="btn btn-primary btn-sm"><i class="bi bi-check-lg me-1"></i>Save</button>
                    <a class="btn btn-outline-secondary btn-sm" href="https://dashboard.tawk.to/" target="_blank" rel="noopener noreferrer">
                        <i class="bi bi-box-arrow-up-right me-1"></i>Open Tawk.to
                    </a>
                </div>
            </div>
        </form>
    </div>
</div>
