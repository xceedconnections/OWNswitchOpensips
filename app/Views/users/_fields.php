<?php
/**
 * Render a subset of user edit fields by section name(s).
 *
 * @var list<array<string,mixed>> $fields
 * @var array<string,mixed> $values
 * @var array<string,string> $errors
 * @var bool $viewOnly
 * @var list<string> $sectionNames
 */
$viewOnly = !empty($viewOnly);
$sectionNames = is_array($sectionNames ?? null) ? $sectionNames : [];
$want = array_fill_keys($sectionNames, true);
$bySec = [];
foreach ($fields as $f) {
    if (!empty($f['list_only'])) {
        continue;
    }
    $sec = (string) ($f['section'] ?? 'General');
    if ($want !== [] && !isset($want[$sec])) {
        continue;
    }
    $bySec[$sec][] = $f;
}
foreach ($bySec as $sec => $secFields): ?>
    <div class="os-cx-section">
        <h3 class="os-cx-section-title"><?= e($sec) ?></h3>
        <div class="row g-3">
            <?php foreach ($secFields as $f):
                $name = (string) $f['name'];
                $type = (string) ($f['type'] ?? 'text');
                if ($viewOnly && $type === 'password') {
                    continue;
                }
                $readonly = $viewOnly || (!empty($f['readonly_on_edit']));
                $val = array_key_exists($name, $values) ? $values[$name] : ($f['default'] ?? '');
                $showCurrentPw = $type === 'password' && !empty($f['show_current']) && !$viewOnly;
                if ($type === 'password' && !$showCurrentPw) {
                    $val = '';
                }
                $id = 'f_' . $name;
                $err = $errors[$name] ?? null;
                $cls = 'form-control' . ($err ? ' is-invalid' : '');
                $wide = in_array($type, ['textarea', 'password'], true) || !empty($f['wide']);
                ?>
                <div class="<?= $wide ? 'col-12' : 'col-12 col-md-6' ?>">
                    <label class="form-label fw-semibold" for="<?= e($id) ?>"><?= e((string) $f['label']) ?><?= !empty($f['required']) ? ' <span class="text-danger">*</span>' : '' ?><?= !empty($f['help']) ? ' ' . field_help($f['help']) : '' ?></label>
                    <?php if ($type === 'select'):
                        $selectOpts = is_array($f['options'] ?? null) ? $f['options'] : [];
                        if ((string) $val !== '' && !array_key_exists((string) $val, $selectOpts) && !array_key_exists($val, $selectOpts)) {
                            $selectOpts = [(string) $val => (string) $val] + $selectOpts;
                        }
                        ?>
                        <select class="form-select<?= $err ? ' is-invalid' : '' ?>" id="<?= e($id) ?>" name="<?= e($name) ?>"<?= $readonly ? ' disabled' : '' ?>>
                            <?php if (empty($f['required']) && !isset($selectOpts[''])): ?><option value="">—</option><?php endif; ?>
                            <?php foreach ($selectOpts as $k => $label): ?>
                                <option value="<?= e((string) $k) ?>"<?= ((string) $val === (string) $k) ? ' selected' : '' ?>><?= e((string) $label) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <?php if ($readonly): ?><input type="hidden" name="<?= e($name) ?>" value="<?= e((string) $val) ?>"><?php endif; ?>
                    <?php elseif ($type === 'textarea'): ?>
                        <textarea class="<?= e($cls) ?>" id="<?= e($id) ?>" name="<?= e($name) ?>" rows="<?= e((string) ($f['rows'] ?? 3)) ?>"<?= isset($f['max']) ? ' maxlength="' . (int) $f['max'] . '"' : '' ?>><?= e((string) $val) ?></textarea>
                    <?php else:
                        $htmlType = match (true) {
                            $type === 'email' => 'email',
                            $type === 'password' && $showCurrentPw => 'text',
                            $type === 'password' => 'password',
                            default => 'text',
                        };
                        $inputmode = in_array($type, ['int', 'prefix'], true) ? 'numeric' : ($type === 'number' ? 'decimal' : 'text');
                        $pwPlaceholder = $type === 'password' && (string) $val === ''
                            ? (string) ($f['placeholder'] ?? 'Leave blank to keep current')
                            : (string) ($f['placeholder'] ?? '');
                        ?>
                        <input class="<?= e($cls) ?>" type="<?= e($htmlType) ?>" id="<?= e($id) ?>" name="<?= e($name) ?>" value="<?= e((string) $val) ?>"
                               inputmode="<?= e($inputmode) ?>" placeholder="<?= e($pwPlaceholder) ?>"<?= isset($f['max']) && !in_array($type, ['int', 'number'], true) ? ' maxlength="' . (int) $f['max'] . '"' : '' ?>
                               <?= $readonly ? ' readonly' : '' ?><?= $type === 'password' ? ' autocomplete="new-password"' : '' ?>>
                    <?php endif; ?>
                    <?php if ($err): ?><div class="invalid-feedback d-block"><?= e($err) ?></div><?php endif; ?>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
<?php endforeach; ?>
