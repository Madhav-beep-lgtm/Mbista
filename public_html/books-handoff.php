<?php
declare(strict_types=1);

// "Open books" from the admin site lands here with a one-time pass (see
// app/books_handoff.php): the Super Admin is signed in here as themselves and
// the company they clicked opens. Anything wrong: the normal sign-in page.
require_once __DIR__ . '/../app/bootstrap.php';

$refuse = static function (string $message): never {
    flash('error', $message);
    redirect('login.php');
};

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    $refuse('Please sign in to continue.');
}

$pass = books_handoff_redeem((string) ($_POST['pass'] ?? ''));
if ($pass === null) {
    security_event('books_handoff', 'denied', 'Expired, used or unknown pass.');
    $refuse('That link has expired. Click Open books again on the admin site.');
}

// Whoever was signed in here before, this is now the pass's user: a fresh
// session id (no fixation) and no company context carried over.
if (!empty($_SESSION['user_id']) && (int) $_SESSION['user_id'] !== $pass['user_id']) {
    logout_user();
    start_fresh_session();
}
if (session_status() === PHP_SESSION_ACTIVE) {
    session_regenerate_id(true);
}
clear_company_pin_verification();
clear_selected_company();
unset($_SESSION['company_id'], $_SESSION['fiscal_year_id'], $_SESSION['license_company_id'], $_SESSION['login_company_id']);
$_SESSION['user_id'] = $pass['user_id'];
$_SESSION['auth_issued_at'] = time();

// Checked again now, not trusted from when the pass was made.
$user = current_user();
if (!$user || !user_status_allows_login($user) || !user_is_super_admin($user) || site_sign_in_refusal($user) !== null) {
    security_event('books_handoff', 'denied', 'Pass user is no longer an active Super Admin.', null, $pass['user_id']);
    logout_user();
    start_fresh_session();
    $refuse('Please sign in to continue.');
}

security_event('login', 'success', 'Signed in from the admin site (Open books).', $pass['company_id'], (int) $user['id'], (string) ($user['email'] ?? ''));
handle_company_switch($pass['company_id'], 'portal.php?choose=1');
