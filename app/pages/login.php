<?php
declare(strict_types=1);
require_once __DIR__ . '/../bootstrap.php';

$pageTitle = 'Login · ' . site_title();
$bodyClass = 'auth-page';
$currentUser = current_user();

if ($currentUser) {
    redirect(role_home_path($currentUser));
}

// Single sign-in point for every role, so a fresh install has to bootstrap its
// first admin from here. Guard on the table: before the schema is imported the
// public login page must still render rather than fatal on a missing users table.
if (table_exists('users') && admin_count() === 0) {
    redirect('setup.php');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();

    $email = trim((string) ($_POST['email'] ?? ''));
    $password = (string) ($_POST['password'] ?? '');

    if ($email === '' || $password === '') {
        flash('error', 'Enter your email and password.');
        redirect('login.php');
    }

    // Throttle brute force by email + IP over a rolling window.
    if (login_is_throttled($email)) {
        security_event('login_throttled', 'denied', 'Too many failed attempts.', null, null, $email);
        flash('error', 'Too many failed attempts. Please wait a few minutes and try again.');
        redirect('login.php');
    }

    if (!login_user($email, $password, (string)($_POST['company_code'] ?? ''))) {
        flash('error', 'Invalid login credentials. Company users must enter their company code.');
        redirect('login.php');
    }

    // The password was right, but each site decides who it is for: the admin
    // site takes Super Admins only, the work portal its own clients, and so on.
    $refusal = site_sign_in_refusal((array) current_user());
    if ($refusal !== null) {
        security_event('login_wrong_site', 'denied', $refusal, null, (int) (current_user()['id'] ?? 0), $email);
        logout_user();
        start_fresh_session();
        flash('error', $refusal);
        redirect('login.php');
    }

    // The password was right. If this account carries a second factor, that is
    // only half the answer — hold the user at the door rather than letting the
    // session stand, and send them to the challenge.
    require_once __DIR__ . '/../two_factor.php';
    $signedIn = current_user();
    if ($signedIn && two_factor_is_active((int) $signedIn['id'])) {
        two_factor_hold_pending((int) $signedIn['id']);
        $_SESSION['2fa_remember'] = !empty($_POST['remember']) ? 1 : 0;
        redirect('two-factor.php');
    }

    if (!empty($_POST['remember'])) {
        // Keep the session cookie alive for 30 days instead of ending with the browser.
        setcookie(session_name(), session_id(), [
            'expires' => time() + 60 * 60 * 24 * 30,
            'path' => '/',
            'secure' => !empty($_SERVER['HTTPS']),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    $user = current_user();
    flash('success', 'Welcome back, ' . ($user['name'] ?? 'user') . '.');
    finish_login_company_context($user);
    redirect(role_home_path($user));
}

$authSupportEmail = (string) setting('support_email', 'info@mbca.com.np');
include __DIR__ . '/../views/partials/header.php';
?>
<section class="auth2">
    <div class="auth2-left">
        <a class="auth2-wordmark" href="<?= e(site_url('website')) ?>">
            <span class="auth2-mark">MB</span>
            <span class="auth2-wordmark-text">
                <strong><?= e(strtoupper(setting('brand_name', 'M. Bista & Associates'))) ?></strong>
                <small>CHARTERED ACCOUNTANTS</small>
            </span>
        </a>
        <div class="auth2-copy">
            <h1>
                <span>Professional Clarity.</span>
                <span class="auth2-gold">Trusted Expertise.</span>
                <span>Stronger Financial Futures.</span>
            </h1>
            <div class="auth2-rule"></div>
        </div>
        <div class="auth2-features">
            <div class="auth2-feature">
                <span class="auth2-feature-icon"><?= icon('admin') ?></span>
                <strong>Secure Access</strong>
            </div>
            <div class="auth2-feature">
                <span class="auth2-feature-icon"><?= icon('award') ?></span>
                <strong>Trusted by Clients</strong>
            </div>
            <div class="auth2-feature">
                <span class="auth2-feature-icon"><?= icon('reports') ?></span>
                <strong>Expert Advisory</strong>
            </div>
            <div class="auth2-feature">
                <span class="auth2-feature-icon"><?= icon('attendance') ?></span>
                <strong>Always Available</strong>
            </div>
        </div>
    </div>

    <div class="auth2-right">
        <div class="auth2-card">
            <span class="auth2-badge"><?= icon('admin') ?></span>
            <h2>Welcome back</h2>
            <p class="auth2-site">Sign in to <strong><?= e(site_title()) ?></strong></p>
            <form method="post" class="auth2-form">
                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                <?php if (current_site() !== 'admin'): ?>
                <label>Company code
                    <span class="auth2-input">
                        <?= icon('companies') ?>
                        <input type="text" name="company_code" maxlength="30" autocomplete="organization" spellcheck="false">
                    </span>
                </label>
                <?php endif; ?>
                <label>Email address
                    <span class="auth2-input">
                        <?= icon('profile') ?>
                        <input type="email" name="email" required autocomplete="email">
                    </span>
                </label>
                <label>Password
                    <span class="auth2-input">
                        <?= icon('lock') ?>
                        <input type="password" name="password" id="auth2Password" required autocomplete="current-password">
                        <button type="button" class="auth2-eye" id="auth2Eye" aria-label="Show password" title="Show password"><?= icon('eye') ?></button>
                    </span>
                </label>
                <div class="auth2-row">
                    <label class="auth2-remember"><input type="checkbox" name="remember" value="1">Remember me</label>
                    <a href="<?= e(url('forgot-password.php')) ?>">Forgot password?</a>
                </div>
                <button type="submit" class="auth2-submit"><?= icon('login') ?>Sign in</button>
            </form>
        </div>
    </div>

    <div class="auth2-foot">
        <span><?= brand_logo('light', 'mbw-logo mbw-logo-auth') ?></span>
        <span>&copy; <?= e(date('Y')) ?> <?= e(setting('brand_name', 'M. Bista & Associates')) ?>. All rights reserved. &nbsp;<?= powered_by_mbworld() ?></span>
        <span><?= icon('headset') ?>Need help? Contact <a href="mailto:<?= e($authSupportEmail) ?>"><?= e($authSupportEmail) ?></a></span>
    </div>
</section>
<script>
(function () {
    var eye = document.getElementById('auth2Eye');
    var field = document.getElementById('auth2Password');
    if (eye && field) {
        eye.addEventListener('click', function () {
            var show = field.type === 'password';
            field.type = show ? 'text' : 'password';
            eye.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
            eye.classList.toggle('is-on', show);
        });
    }
})();
</script>
<?php include __DIR__ . '/../views/partials/footer.php'; ?>
