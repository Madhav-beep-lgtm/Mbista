<?php
declare(strict_types=1);
require_once __DIR__ . '/../../app/bootstrap.php';

// Staff switch too: handle_company_switch() authorizes per role. A staff
// member always goes through its client-books branch, which lets them in only
// to the books of a client the Super Admin assigned or granted to them -
// however that client's company was created - and never into the firm's own
// companies or the PIN flow.
require_staff_or_admin();
$switchIsStaff = (string) (current_user()['role'] ?? '') === 'staff';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect($switchIsStaff ? role_home_path() : 'portal.php');
}

verify_csrf();

$companyId = (int) ($_POST['company_id'] ?? 0);
$returnTo = trim((string) ($_POST['return_to'] ?? 'admin/index.php'));

// A refused staff switch goes back to their own list of client books. The
// company list (portal.php) is for admins, and sending staff there is what
// turned every refusal into "Admin access required".
$failureUrl = $switchIsStaff ? role_home_path() : ($returnTo !== '' ? $returnTo : 'portal.php');
handle_company_switch($companyId, $failureUrl);
