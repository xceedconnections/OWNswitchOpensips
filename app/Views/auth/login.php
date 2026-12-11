<?php
/** @var ?string $error @var string $email @var string $login @var array{a:int,b:int,token:string} $captcha @var ?string $logoUrl @var string $switchName */
$loginVal = $login ?? $email ?? '';
$captcha = $captcha ?? ['a' => 0, 'b' => 0, 'token' => ''];
$logoUrl = is_string($logoUrl ?? null) ? $logoUrl : null;
$switchName = trim((string) ($switchName ?? ''));
$brand = $switchName !== '' ? $switchName : 'ON Switch';
?>
<div class="os-login">
    <aside class="os-login-hero" aria-hidden="true">
        <div class="os-login-hero-glow"></div>
        <div class="os-login-hero-grid"></div>
        <div class="os-login-hero-inner">
            <?php if ($logoUrl !== null && $logoUrl !== ''): ?>
                <img class="os-login-hero-logo" src="<?= e($logoUrl) ?>" alt="">
            <?php else: ?>
                <div class="os-login-hero-mark"><i class="bi bi-broadcast-pin"></i></div>
            <?php endif; ?>
            <div class="os-login-hero-brand"><?= e($brand) ?></div>
            <p class="os-login-hero-tag">Carrier-grade SIP switching · prepaid billing · live routing</p>
            <ul class="os-login-hero-points">
                <li><i class="bi bi-shield-check"></i> Secure portal access</li>
                <li><i class="bi bi-activity"></i> Live calls &amp; ASR insight</li>
                <li><i class="bi bi-diagram-3"></i> Trunk failover control</li>
            </ul>
        </div>
    </aside>

    <section class="os-login-panel">
        <div class="os-login-panel-top">
            <button type="button" class="os-login-theme" id="os-login-theme" title="Toggle light / dark" aria-label="Toggle theme">
                <i class="bi bi-moon-stars" data-os-theme-icon></i>
            </button>
        </div>

        <div class="os-auth-card os-login-card">
            <div class="os-auth-brand">
                <?php if ($logoUrl !== null && $logoUrl !== ''): ?>
                    <img class="os-auth-logo" src="<?= e($logoUrl) ?>" alt="<?= e($brand) ?>">
                <?php endif; ?>
                <h1><?= e($brand) ?></h1>
                <p>Sign in with username or email + portal password</p>
            </div>

            <?php if ($error): ?>
                <div class="alert alert-danger py-2 os-login-alert" role="alert">
                    <i class="bi bi-exclamation-circle me-1"></i><?= e($error) ?>
                </div>
            <?php endif; ?>

            <form method="post" action="<?= e(url('/login')) ?>" class="os-login-form" autocomplete="on" accept-charset="UTF-8">
                <?= csrf_field() ?>
                <div class="mb-3">
                    <label for="login" class="form-label fw-semibold">Username or email</label>
                    <div class="os-login-field">
                        <i class="bi bi-person" aria-hidden="true"></i>
                        <input type="text" class="form-control form-control-lg" id="login" name="login" value="<?= e($loginVal) ?>" required autofocus autocomplete="username" maxlength="190" placeholder="admin or you@company.com">
                    </div>
                    <div class="form-text">Use the Username from Users, or Email (portal login)</div>
                </div>
                <div class="mb-3">
                    <label for="password" class="form-label fw-semibold">Password</label>
                    <div class="os-login-field">
                        <i class="bi bi-lock" aria-hidden="true"></i>
                        <input type="password" class="form-control form-control-lg" id="password" name="password" required autocomplete="current-password" maxlength="256" placeholder="••••••••••••">
                    </div>
                </div>
                <div class="mb-4">
                    <label for="captcha" class="form-label fw-semibold">Security check</label>
                    <div class="os-login-captcha">
                        <span class="os-login-captcha-sum os-mono" aria-hidden="true"><?= e((string) $captcha['a']) ?> + <?= e((string) $captcha['b']) ?></span>
                        <span class="os-login-captcha-eq" aria-hidden="true">=</span>
                        <input type="text" class="form-control form-control-lg" id="captcha" name="captcha" required inputmode="numeric" autocomplete="off" maxlength="3" placeholder="?" aria-describedby="captchaHelp">
                    </div>
                    <input type="hidden" name="captcha_token" value="<?= e((string) $captcha['token']) ?>">
                    <div class="form-text" id="captchaHelp">Enter the sum to continue (required for all users)</div>
                </div>
                <button type="submit" class="btn btn-primary btn-lg w-100 os-login-submit" data-once>
                    <span>Sign in</span>
                    <i class="bi bi-arrow-right-short" aria-hidden="true"></i>
                </button>
            </form>
        </div>
    </section>
</div>
<script>
(function () {
    var btn = document.getElementById('os-login-theme');
    if (!btn) return;
    var icon = btn.querySelector('[data-os-theme-icon]');
    var sync = function () {
        var theme = document.documentElement.getAttribute('data-theme') === 'dark' ? 'dark' : 'light';
        if (icon) {
            icon.className = theme === 'dark' ? 'bi bi-sun' : 'bi bi-moon-stars';
        }
        btn.setAttribute('aria-label', theme === 'dark' ? 'Switch to light theme' : 'Switch to dark theme');
    };
    sync();
    btn.addEventListener('click', function () {
        var next = document.documentElement.getAttribute('data-theme') === 'dark' ? 'light' : 'dark';
        document.documentElement.setAttribute('data-theme', next);
        try { localStorage.setItem('osTheme', next); } catch (e) {}
        sync();
    });
})();
</script>
