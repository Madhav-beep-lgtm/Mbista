<?php
declare(strict_types=1);

/** The other end of open-site.php: takes the one-time pass. See app/site_pass.php. */
$refuse = static function (string $message): never {
    flash('error', $message);
    redirect('login.php');
};
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    $refuse('Please sign in to continue.');
}

$site = current_site();
$userId = site_pass_redeem((string) ($_POST['pass'] ?? ''), $site);
if ($userId === null) {
    security_event('site_pass', 'denied', 'Expired, used or unknown pass.');
    $refuse('That link has expired. Please sign in.');
}

// Already signed in here as the same person: keep the session and its open
// company. Anybody else's session is replaced.
$already = current_user();
if (!$already || (int) $already['id'] !== $userId) {
    pass_begin_session($userId);
}

// Checked again now, not trusted from when the pass was made.
$user = current_user();
if (!site_pass_allowed($user, $site) || site_sign_in_refusal($user) !== null) {
    security_event('site_pass', 'denied', 'Pass user may no longer open this site.', null, $userId);
    logout_user();
    start_fresh_session();
    $refuse('Please sign in to continue.');
}
if (!$already || (int) $already['id'] !== $userId) {
    security_event('login', 'success', 'Signed in from another of our sites.', null, $userId, (string) ($user['email'] ?? ''));
}

$path = site_pass_path((string) ($_POST['path'] ?? ''));
// A page that belongs to one company's books (Issue invoice): open those books
// first. Who may is decided by handle_company_switch(), as everywhere else.
$openCompany = (int) ($_POST['company'] ?? 0);
if ($openCompany > 0 && $path !== '' && $openCompany !== (int) current_company_id()) {
    handle_company_switch($openCompany, role_home_path($user), $path);
}
header('Location: ' . site_url($site, $path !== '' ? $path : role_home_path($user)));
exit;
