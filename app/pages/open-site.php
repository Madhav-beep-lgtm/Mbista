<?php
declare(strict_types=1);

/** Goes to another of our sites, already signed in. See app/site_pass.php. */
require_login();
$user = current_user();
$site = (string) ($_POST['site'] ?? '');
$path = site_pass_path((string) ($_POST['path'] ?? ''));
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect(role_home_path($user));
}
verify_csrf();
if (!site_pass_allowed($user, $site)) {
    security_event('site_pass', 'denied', 'Asked to open another site without Super Admin rights.', null, (int) $user['id']);
    flash('error', 'Only the Super Admin can move between the sites this way.');
    redirect(role_home_path($user));
}
if (site_url($site) === site_url(current_site())) {
    header('Location: ' . site_url($site, $path));
    exit;
}

$pass = site_pass_create((int) $user['id'], $site);
security_event('site_pass', 'success', 'Pass made to open ' . site_title($site) . '.', null, (int) $user['id']);
// This page alone may post to that one site.
preg_match('#^https?://[^/]+#i', site_url($site), $origin);
header("Content-Security-Policy: default-src 'none'; script-src 'unsafe-inline'; style-src 'unsafe-inline'; base-uri 'none'; frame-ancestors 'none'; form-action " . ($origin[0] ?? "'none'"));
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');
?><!DOCTYPE html>
<html lang="en"><head><meta charset="utf-8"><meta name="robots" content="noindex"><title>Opening…</title></head>
<body style="font-family:system-ui,sans-serif;padding:40px">
<form id="openSite" method="post" action="<?= e(site_url($site, 'site-pass.php')) ?>">
    <input type="hidden" name="pass" value="<?= e($pass) ?>">
    <input type="hidden" name="path" value="<?= e($path) ?>">
    <?php if ((int) ($_POST['company'] ?? 0) > 0): ?><input type="hidden" name="company" value="<?= (int) $_POST['company'] ?>"><?php endif; ?>
    <p>Opening <strong><?= e(site_title($site)) ?></strong>…</p>
    <button type="submit">Continue</button>
</form>
<script>document.getElementById('openSite').submit();</script>
</body></html>
