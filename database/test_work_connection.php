<?php
declare(strict_types=1);
// Work portal <-> accounting connection codes (app/work_connection.php).
// Creates its own ZZ test rows and removes them again. Run: php database/test_work_connection.php
require __DIR__ . '/../app/bootstrap.php';
$ok = 0; $bad = 0;
function check($cond, $label) { global $ok, $bad; if ($cond) { $ok++; echo "  PASS  $label\n"; } else { $bad++; echo "  FAIL  $label\n"; } }
$pdo = db();
// --- test data (local only) ---
$pdo->exec("DELETE FROM client_profiles WHERE organization_name LIKE 'ZZ Test%'");
$pdo->exec("DELETE FROM users WHERE email LIKE 'zz-%@example.com'");
$pdo->exec("DELETE FROM companies WHERE code IN ('ZZSHOP','ZZOTHER')");
$pdo->exec("INSERT INTO companies (name, code, is_active, is_client_company) VALUES ('ZZ Test Shop', 'ZZSHOP', 1, 1), ('ZZ Test Other', 'ZZOTHER', 1, 1)");
$shop = (int) $pdo->query("SELECT id FROM companies WHERE code='ZZSHOP'")->fetchColumn();
$other = (int) $pdo->query("SELECT id FROM companies WHERE code='ZZOTHER'")->fetchColumn();
$ownerId = create_user(['name'=>'ZZ Shop Owner','email'=>'zz-owner@example.com','password'=>'x-Long-Pass-1','role'=>'customer','company_id'=>$shop]);
$pdo->prepare("INSERT INTO client_profiles (user_id, books_company_id, organization_name, client_status, is_active) VALUES (?, ?, 'ZZ Test Shop (owner profile)', 'active', 1)")->execute([$ownerId, $shop]);
$workUserId = create_user(['name'=>'ZZ Work Client','email'=>'zz-work@example.com','password'=>'x-Long-Pass-1','role'=>'customer','company_id'=>6]);
$pdo->prepare("INSERT INTO client_profiles (user_id, company_id, organization_name, client_code, client_status, is_active) VALUES (?, 6, 'ZZ Test Shop (work client)', 'ZZ-001', 'active', 1)")->execute([$workUserId]);
$workClient = (int) $pdo->lastInsertId();

echo "1. Issuing a code\n";
$code = company_work_code_issue($shop);
check(preg_match('/^WK-[2-9A-HJ-NP-Z]{4}-[2-9A-HJ-NP-Z]{4}-[2-9A-HJ-NP-Z]{4}$/', $code) === 1, "code looks like $code");
$stored = $pdo->query("SELECT work_connect_code_hash FROM companies WHERE id=$shop")->fetchColumn();
check($stored === work_connect_hash(work_connect_normalize($code)) && !str_contains((string) $stored, substr($code, 3, 4)), 'only the hash is stored');
check(company_work_code_status($shop)['has_code'] === true, 'status shows an unused code');

echo "2. Wrong codes are refused and throttled\n";
$_SESSION['work_connect_failures'] = [];
$r = work_client_connect($workClient, 'WK-AAAA-BBBB-CCCC');
check(!$r['ok'] && str_contains($r['message'], 'not valid'), 'a wrong code is refused');
for ($i = 0; $i < 4; $i++) { work_client_connect($workClient, 'WK-AAAA-BBBB-CCC' . $i); }
$r = work_client_connect($workClient, $code);
check(!$r['ok'] && str_contains($r['message'], 'Too many'), 'after 5 misses even the right code waits');
$_SESSION['work_connect_failures'] = [];

echo "3. Connecting\n";
$r = work_client_connect($workClient, strtolower(str_replace('-', ' ', $code)));
check($r['ok'], 'the right code connects (case and spacing forgiven): ' . $r['message']);
$row = $pdo->query("SELECT books_company_id, linked_books_company_id FROM client_profiles WHERE id=$workClient")->fetch();
check((int) $row['linked_books_company_id'] === $shop && $row['books_company_id'] === null, 'stored as a code connection, not as own books');
check(company_work_code_status($shop)['has_code'] === false, 'the code is used up');
$r2 = work_client_connect($workClient, $code);
check(!$r2['ok'], 'the same code cannot be used again');
check(count(company_work_connections($shop)) === 1, 'accounting side lists the connection');

echo "4. Who can reach the books\n";
$firmAdmin = ['id' => 999001, 'role' => 'admin', 'company_id' => 6, 'status' => 'active'];
check(in_array($shop, client_books_company_ids_for_servers([6]), true), "the serving firm's admins reach the connected books");
$work = $pdo->query("SELECT * FROM users WHERE id=$workUserId")->fetch();
check(!in_array($shop, authorized_company_ids($work), true), "the work client's own login does NOT reach the books");
$owner = $pdo->query("SELECT * FROM users WHERE id=$ownerId")->fetch();
check(in_array($shop, authorized_company_ids($owner), true), "the company's owner still reaches their own books");
check(role_home_path($owner) === 'open-books.php', 'the accounting owner lands in their books after login');
check(role_home_path($work) === 'dashboard.php', 'the work client lands on the work dashboard');
check(client_profile_books_company_id($pdo->query("SELECT * FROM client_profiles WHERE id=$workClient")->fetch()) === $shop, 'billing target resolves to the connected books');

echo "5. One company, one connection\n";
$secondUser = create_user(['name'=>'ZZ Second','email'=>'zz-second@example.com','password'=>'x-Long-Pass-1','role'=>'customer','company_id'=>6]); $pdo->prepare("INSERT INTO client_profiles (user_id, company_id, organization_name, client_status, is_active) VALUES (?, 6, 'ZZ Test Second Client', 'active', 1)")->execute([$secondUser]);
$second = (int) $pdo->lastInsertId();
$code2 = company_work_code_issue($shop);
$r = work_client_connect($second, $code2);
check(!$r['ok'] && str_contains($r['message'], 'already connected'), 'a second client cannot connect to the same company');
$firmCode = company_work_code_issue(6);
$r = work_client_connect($second, $firmCode);
check(!$r['ok'] && str_contains($r['message'], 'firm that serves it'), "a client cannot be connected to its own firm's books");
company_work_code_revoke(6);

echo "6. Disconnecting\n";
check(work_client_disconnect($workClient), 'disconnect works');
check(!in_array($shop, client_books_company_ids_for_servers([6]), true), 'after disconnect the firm no longer reaches the books');
check(work_client_disconnect($workClient) === false, 'disconnecting twice is harmless');

// clean up test data
$pdo->exec("DELETE FROM client_profiles WHERE organization_name LIKE 'ZZ Test%'");
$pdo->exec("DELETE FROM users WHERE email LIKE 'zz-%@example.com'");
$pdo->exec("DELETE FROM companies WHERE code IN ('ZZSHOP','ZZOTHER')");
echo "\n$ok passed, $bad failed\n";
exit($bad === 0 ? 0 : 1);