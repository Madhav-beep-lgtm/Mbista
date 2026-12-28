<?php
declare(strict_types=1);

/**
 * Where "New journal entry", "View voucher" and "Open books" in an email lead.
 *
 * The link carries no permission at all: it names a company and a page. A
 * visitor who is not signed in signs in first and is then brought back here.
 * Opening another company than the one now open is asked first (a POST), so a
 * link can never quietly change the books somebody is working in; whether they
 * may open it is decided by handle_company_switch(), as everywhere else.
 */

require_once __DIR__ . '/../app/bootstrap.php';

header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store');

$source = $_SERVER['REQUEST_METHOD'] === 'POST' ? $_POST : $_GET;
$companyId = is_scalar($source['c'] ?? null) ? (int) $source['c'] : 0;
$page = is_string($source['p'] ?? null) ? $source['p'] : '';
$id = is_scalar($source['id'] ?? null) ? (int) $source['id'] : 0;
$pages = [
    'journal' => ['admin/voucher-form.php?type=journal', 'to add a journal entry'],
    'voucher' => ['admin/voucher-view.php?id=' . $id, 'to see the voucher'],
    'ledger' => ['admin/ledgers.php?ledger_id=' . $id, 'to see the ledger'],
    'reports' => ['admin/reports-center.php', 'to see the reports'],
    'approvals' => ['admin/audit-trail.php', 'to see what waits for approval'],
    'books' => ['admin/accounting-dashboard.php', ''],
];
if (!isset($pages[$page]) || $companyId <= 0) {
    redirect('login.php');
}

$user = current_user();
if (!$user) {
    $_SESSION['after_login'] = ['c' => $companyId, 'p' => $page, 'id' => $id, 'at' => time()];
    flash('success', 'Please sign in to continue.');
    redirect('login.php');
}
if ((string) ($user['role'] ?? '') === 'customer') {
    redirect(role_home_path($user));
}
[$target, $purpose] = $pages[$page];
if ((int) current_company_id() === $companyId && user_can_access_company($companyId)) {
    redirect($target);
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    handle_company_switch($companyId, role_home_path($user), $target);
}

// Name the company only to somebody who may open it.
$company = user_can_access_company($companyId) ? company_by_id($companyId) : null;
if (!$company) {
    flash('error', 'You are not authorized to open that organization.');
    redirect(role_home_path($user));
}
$emailPageTitle = 'Open books';
$emailPageBody = static function () use ($company, $companyId, $page, $id, $purpose): void { ?>
    <h1>Open the books of <?= e((string) $company['name']) ?>?</h1>
    <p>This opens their books <?= e($purpose) ?>. Any other company you have open in this browser will change to this one.</p>
    <form method="post" action="<?= e(url('email-link.php')) ?>">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="c" value="<?= $companyId ?>">
        <input type="hidden" name="p" value="<?= e($page) ?>">
        <input type="hidden" name="id" value="<?= $id ?>">
        <div class="reply-actions">
            <button type="submit" class="button">Open books</button>
            <a class="button secondary" href="<?= e(url(role_home_path())) ?>">Not now</a>
        </div>
    </form>
<?php };
require __DIR__ . '/../app/views/email_page.php';
