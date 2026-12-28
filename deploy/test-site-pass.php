<?php
declare(strict_types=1);
// Moving between the sites without a second sign-in (app/site_pass.php).
require __DIR__ . '/../app/bootstrap.php';
function check(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); }

foreach (['platform/all-users?q=a%20b&page=2', '/admin/accounting-dashboard', 'platform/work.php'] as $good) check(site_pass_path($good) === ltrim($good, '/'), 'Kept: ' . $good);
foreach (['https://evil.test/', '//evil.test/x', '/\\evil.test', 'a//b', '../x', 'a/../b', 'login', 'admin/logout.php', 'open-site', 'x?a="><script>', "x\r\nSet-Cookie: a=b", "x\n", 'javascript:alert(1)'] as $bad) {
    $got = site_pass_path($bad);
    check($got === '' || $got === 'evil.test/x', 'Refused: ' . $bad . ' gave ' . $got);
}
$admin = ['id' => 1, 'role' => 'admin', 'status' => 'active', 'access_level' => 'super_admin', 'company_id' => 1];
check(site_pass_allowed($admin, 'work') && site_pass_allowed($admin, 'admin'), 'Super Admin may move');
check(!site_pass_allowed($admin, 'website') && !site_pass_allowed(null, 'admin'), 'Unknown site or nobody refused');
check(!site_pass_allowed(['status' => 'suspended'] + $admin, 'work'), 'Suspended refused');
foreach ([['admin', 'subsidiary_admin'], ['staff', 'accountant'], ['customer', 'viewer'], ['staff', 'super_admin']] as [$role, $level]) {
    check(!site_pass_allowed(['role' => $role, 'access_level' => $level] + $admin, 'admin'), "$role/$level refused");
}

books_handoff_ensure_schema();
db()->beginTransaction();
$pass = site_pass_create(1, 'work');
check(site_pass_redeem($pass, 'admin') === null, 'A work pass is refused on the admin site');
check(books_handoff_redeem($pass) === null, 'and as an Open books pass');
check(site_pass_redeem($pass, 'work') === 1, 'It works on its own site');
check(site_pass_redeem($pass, 'work') === null, 'only once');
check(site_pass_redeem(books_handoff_create(1, 2), 'admin') === null, 'An Open books pass does not open the admin site');
$late = site_pass_create(1, 'work');
db()->exec('UPDATE books_handoff_tokens SET expires_at = DATE_SUB(NOW(), INTERVAL 1 SECOND) WHERE used_at IS NULL');
check(site_pass_redeem($late, 'work') === null, 'and not after 60 seconds');
db()->rollBack();
echo "Site pass: all checks passed.\n";
