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
        flash('error', match (login_failure_reason()) {
            'no_code' => 'Enter your company code.',
            'not_assigned' => 'You are not assigned to this company. Ask the Super Admin.',
            'bad_code' => 'Incorrect company code.',
            default => 'Incorrect email or password.',
        });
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
    redirect(($user['role'] ?? '') === 'customer' ? role_home_path($user) : login_next_path(role_home_path($user)));
}

$authSupportEmail = (string) setting('support_email', 'info@mbca.com.np');
// Messages are shown inside the sign-in card, not in a strip above the page:
// taken here, before the header would print (and use up) them.
$authFlashError = flash('error');
$authFlashSuccess = flash('success');
include __DIR__ . '/../views/partials/header.php';
?>
<?php
// Each site has its own sign-in page: its own colour, name and description,
// so nobody has to wonder where they are. The form itself is the same.
$authSite = current_site() === 'website' ? 'account' : current_site();
$authCopy = [
    'account' => [
        'title' => 'Accounting',
        'tagline' => 'Your books, payroll and reports in one secure place.',
        'features' => [
            ['journal', 'Books & vouchers', 'Ledgers, vouchers and bank reconciliation, always in balance.'],
            ['wallet', 'Payroll', 'Salaries, tax and payslips, month after month.'],
            ['reports', 'Reports', 'Trial balance, profit & loss and balance sheet on demand.'],
        ],
        'hint' => 'Use your company code, email and password.',
        'other' => ['work', 'Looking for the Work Portal?'],
    ],
    'work' => [
        'title' => 'Work Portal',
        'tagline' => 'Assignments, tickets and attendance for the firm and its clients.',
        'features' => [
            ['tasks', 'Tasks', 'Assign work and follow it through to done.'],
            ['tickets', 'Tickets & messages', 'Every client request answered in one place.'],
            ['attendance', 'Attendance', 'Check-ins and leave for every team member.'],
        ],
        'hint' => 'Staff and clients of M. Bista & Associates sign in here.',
        'other' => ['account', 'Looking for your accounting books?'],
    ],
    'admin' => [
        'title' => 'Super Admin',
        'tagline' => 'The control centre for every M. Bista site.',
        'features' => [
            ['companies', 'Companies', 'Create companies and manage their licences and modules.'],
            ['users', 'Users & staff', 'Decide who can sign in, and where.'],
            ['insights', 'Website', 'Visitor insights and messages from mbca.com.np.'],
        ],
        'hint' => 'Restricted to Super Admins. Every sign-in is recorded.',
        'other' => null,
    ],
][$authSite] ?? null;
$authCopy ??= [
    'title' => site_title(), 'tagline' => '', 'features' => [], 'hint' => '', 'other' => null,
];
$authOther = $authCopy['other'] && site_url($authCopy['other'][0]) !== site_url($authSite) ? $authCopy['other'] : null;
$authAskCode = $authSite !== 'admin';
// On the accounting site the code is required of everyone (login_company.php).
$authCodeRequired = $authAskCode && login_company_code_required();
?>
<section class="auth3 auth3--<?= e($authSite) ?>">
    <aside class="auth3-panel">
        <a class="auth3-brand" href="<?= e(site_url('website')) ?>">
            <span class="auth3-mark">MB</span>
            <span class="auth3-brand-text">
                <strong><?= e(setting('brand_name', 'M. Bista & Associates')) ?></strong>
                <small>Chartered Accountants</small>
            </span>
        </a>

        <div class="auth3-intro">
            <p class="auth3-eyebrow"><?= icon($authSite === 'admin' ? 'key' : ($authSite === 'work' ? 'tasks' : 'accounting')) ?><?= e($authCopy['title']) ?></p>
            <h1><?= e($authCopy['tagline']) ?></h1>
        </div>

        <?php if ($authCopy['features'] !== []): ?>
        <ul class="auth3-features">
            <?php foreach ($authCopy['features'] as [$featureIcon, $featureTitle, $featureText]): ?>
            <li>
                <span class="auth3-feature-icon"><?= icon($featureIcon) ?></span>
                <span><strong><?= e($featureTitle) ?></strong><small><?= e($featureText) ?></small></span>
            </li>
            <?php endforeach; ?>
        </ul>
        <?php endif; ?>

        <p class="auth3-panel-foot"><?= icon('lock') ?>Secure, encrypted connection</p>
    </aside>

    <div class="auth3-main">
        <div class="auth3-card">
            <span class="auth3-chip"><?= icon($authSite === 'admin' ? 'key' : ($authSite === 'work' ? 'tasks' : 'accounting')) ?><?= e($authCopy['title']) ?></span>
            <h2>Sign in</h2>
            <?php if ($authCopy['hint'] !== ''): ?><p class="auth3-hint"><?= e($authCopy['hint']) ?></p><?php endif; ?>

            <?php if ($authFlashError): ?><div class="auth3-alert auth3-alert--error" role="alert"><?= e((string) $authFlashError) ?></div><?php endif; ?>
            <?php if ($authFlashSuccess): ?><div class="auth3-alert auth3-alert--ok" role="status"><?= e((string) $authFlashSuccess) ?></div><?php endif; ?>

            <form method="post" class="auth3-form">
                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                <?php if ($authAskCode): ?>
                <label class="auth3-field">
                    <span class="auth3-label">Company code <em><?= $authCodeRequired ? 'Required' : 'Not needed for firm staff' ?></em></span>
                    <span class="auth3-input">
                        <?= icon('companies') ?>
                        <input type="text" name="company_code" maxlength="30" autocomplete="organization" spellcheck="false" placeholder="e.g. MBAACA"<?= $authCodeRequired ? ' required' : '' ?>>
                    </span>
                </label>
                <?php endif; ?>
                <label class="auth3-field">
                    <span class="auth3-label">Email address</span>
                    <span class="auth3-input">
                        <?= icon('profile') ?>
                        <input type="email" name="email" required autocomplete="email" placeholder="you@example.com">
                    </span>
                </label>
                <label class="auth3-field">
                    <span class="auth3-label">Password</span>
                    <span class="auth3-input">
                        <?= icon('lock') ?>
                        <input type="password" name="password" id="auth2Password" required autocomplete="current-password">
                        <button type="button" class="auth3-eye" id="auth2Eye" aria-label="Show password" title="Show password"><?= icon('eye') ?></button>
                    </span>
                </label>
                <div class="auth3-row">
                    <label class="auth3-remember"><input type="checkbox" name="remember" value="1">Remember me</label>
                    <a href="<?= e(url('forgot-password.php')) ?>">Forgot password?</a>
                </div>
                <button type="submit" class="auth3-submit"><?= icon('login') ?>Sign in to <?= e($authCopy['title']) ?></button>
            </form>

            <?php if ($authOther): ?>
            <p class="auth3-other"><?= e($authOther[1]) ?> <a href="<?= e(site_url($authOther[0], 'login.php')) ?>"><?= e($authOther[0] === 'work' ? 'Go to the Work Portal' : 'Go to Accounting') ?> &rarr;</a></p>
            <?php endif; ?>
        </div>

        <footer class="auth3-foot">
            <span>&copy; <?= e(date('Y')) ?> <?= e(setting('brand_name', 'M. Bista & Associates')) ?> &middot; <?= powered_by_mbworld() ?></span>
            <span><?= icon('headset') ?>Need help? <a href="mailto:<?= e($authSupportEmail) ?>"><?= e($authSupportEmail) ?></a></span>
        </footer>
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
