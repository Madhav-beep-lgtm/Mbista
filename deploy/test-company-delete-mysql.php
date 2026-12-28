<?php
declare(strict_types=1);
/**
 * Forced company delete and its restore, on a throwaway copy of the database:
 *
 *   DB_NAME=zt_something php deploy/test-company-delete-mysql.php
 *
 * Two companies are given a row in every table. One is deleted: the other must
 * keep every byte. Then it is put back: every table must be as it was.
 */
require __DIR__ . '/../app/bootstrap.php';
if (!in_array(strtok(DB_HOST, ';'), ['localhost', '127.0.0.1'], true) || !str_starts_with((string) db()->query('SELECT DATABASE()')->fetchColumn(), 'zt_')) {
    fwrite(STDERR, "This test deletes companies. It only runs on a local database whose name starts with zt_.\n");
    exit(1);
}
function check(bool $ok, string $what): void
{
    if (!$ok) { throw new RuntimeException('FAILED: ' . $what); }
}
$pdo = db();
$admin = (int) $pdo->query("SELECT id FROM users WHERE role = 'admin' AND status = 'active' ORDER BY id LIMIT 1")->fetchColumn();
$_SESSION['user_id'] = $admin;
$_SESSION['auth_issued_at'] = time();
check(user_is_super_admin(), 'a super admin is needed');
$schema = company_delete_schema();
$kept = company_delete_kept_tables();

// --- Every table without a company of its own must be reachable, or known to be shared ---
$shared = ['companies', 'users', 'migrations', 'plans', 'industries', 'whatsapp_messages'];
$reached = ['companies' => true, 'users' => true] + $schema['company'];
do {
    $before = count($reached);
    foreach ($schema['links'] as [$child, , $parent, $letsGo]) {
        if (!$letsGo && isset($reached[$parent])) { $reached[$child] = true; }
    }
} while (count($reached) !== $before);
$lost = array_diff(array_keys($schema['keys']), array_keys($reached), $shared);
echo $lost === [] ? '' : 'note: shared by all companies: ' . implode(', ', $lost) . "\n";

// --- Two companies with a row in every table ---
$info = [];
foreach ($pdo->query("SELECT TABLE_NAME, COLUMN_NAME, DATA_TYPE, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, CHARACTER_MAXIMUM_LENGTH, EXTRA FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME, ORDINAL_POSITION")->fetchAll(PDO::FETCH_NUM) as $c) {
    $info[$c[0]][$c[1]] = $c;
}
$parents = [];
$owned = [];
foreach ($schema['links'] as [$child, $column, $parent, $letsGo]) { $parents[$child][$column] = $parent; $owned[$child][$column] = !$letsGo; }
$pdo->exec('SET SESSION FOREIGN_KEY_CHECKS = 0');
$tick = 0;
$make = static function (string $code) use ($pdo, $info, $parents, $owned, $schema, $admin, &$tick): array {
    $pdo->prepare("INSERT INTO companies (name, code, is_active) VALUES (?, ?, 1)")->execute(['Test ' . $code, $code]);
    $cid = (int) $pdo->lastInsertId();
    $pdo->prepare("INSERT INTO users (name, email, role, status, password_hash, company_id) VALUES (?, ?, 'customer', 'active', 'x', ?)")->execute(['Owner ' . $code, strtolower($code) . '@zt.test', $cid]);
    $uid = (int) $pdo->lastInsertId();
    $pdo->prepare('INSERT INTO client_profiles (user_id, books_company_id, organization_name) VALUES (?, ?, ?)')->execute([$uid, $cid, 'Test ' . $code]);
    $ids = ['companies' => $cid, 'users' => $uid, 'client_profiles' => (int) $pdo->lastInsertId()];
    $shared = ['plans' => (int) $pdo->query('SELECT MIN(id) FROM plans')->fetchColumn(), 'industries' => (int) $pdo->query('SELECT MIN(id) FROM industries')->fetchColumn()];
    $skip = ['companies', 'users', 'client_profiles', 'company_shareholdings', 'migrations', 'plans', 'industries', 'whatsapp_messages', 'settings'];
    // Ids are handed out first, so that links can point both ways.
    foreach (array_keys($info) as $table) {
        if (!in_array($table, $skip, true) && $schema['keys'][$table] === ['id']) {
            $ids[$table] = 900000 + ++$tick;
        }
    }
    foreach ($info as $table => $columns) {
        if (in_array($table, $skip, true) || (!isset($schema['company'][$table]) && !isset($parents[$table]))) { continue; }
        $row = [];
        foreach ($columns as $name => [, , $type, $full, $nullable, , $length]) {
            $parent = $parents[$table][$name] ?? null;
            if ($name === 'id') { $row[$name] = $ids[$table]; continue; }
            if ($name === 'company_id') { $row[$name] = $cid; continue; }
            if ($parent !== null) {
                if ($nullable === 'YES' && $parent === $table) { continue; }
                $row[$name] = $parent === 'users' && !$owned[$table][$name] ? $admin : ($ids[$parent] ?? $shared[$parent] ?? null);
                continue;
            }
            if ($nullable === 'YES' && !in_array($type, ['varchar', 'text', 'longtext', 'decimal'], true)) { continue; }
            $n = ++$tick;
            $row[$name] = match (true) {
                in_array($type, ['varchar', 'char', 'text', 'mediumtext', 'longtext'], true) => str_contains($name, 'json') || $name === 'payload' ? '{"a":"ने"}' : substr('é' . $n . "\t\"\\\n" . $name, 0, max(1, min(24, (int) ($length ?: 24)))),
                in_array($type, ['enum', 'set'], true) => preg_match("/'([^']*)'/", $full, $m) ? $m[1] : '',
                $type === 'date' => '2026-08-01',
                in_array($type, ['datetime', 'timestamp'], true) => '2026-08-01 10:11:12',
                $type === 'time' => '10:11:12',
                $type === 'decimal' => '1.25',
                $type === 'tinyint' => 1,
                $type === 'smallint' => $n % 30000,
                default => $n,
            };
        }
        try {
            $pdo->prepare('INSERT INTO `' . $table . '` (`' . implode('`,`', array_keys($row)) . '`) VALUES (' . implode(',', array_fill(0, count($row), '?')) . ')')->execute(array_values($row));
        } catch (PDOException $e) {
            echo 'note: no row made in ' . $table . ': ' . substr($e->getMessage(), 0, 110) . "\n";
            unset($ids[$table]);
        }
    }
    update_settings(['site_name' => 'Test ' . $code], $cid);

    return $ids;
};
$pdo->exec("SET SESSION sql_mode = ''");
$gone = $make('ZTGONE');
$stay = $make('ZTSTAY');
$pdo->exec('SET SESSION FOREIGN_KEY_CHECKS = 1');
$pdo->exec("SET SESSION sql_mode = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'");
$companyId = $gone['companies'];
// Text that is not valid UTF-8 cannot be stored in these columns, so none is needed here; the copy handles it anyway.
check(company_copy_line(['t' => 'x', 'r' => ['a' => "\xff\xfe"]]) === '{"t":"x","r":{"a":{"b64":"//4="}}}' . "\n", 'odd bytes are kept');

$snapshot = static function () use ($pdo, $schema): array {
    $all = [];
    foreach ($schema['keys'] as $table => $key) {
        if ($key === []) { continue; }
        foreach ($pdo->query('SELECT * FROM `' . $table . '`')->fetchAll(PDO::FETCH_ASSOC) as $row) {
            unset($row[in_array($table, ['client_profiles', 'users'], true) ? 'updated_at' : '-']);
            $all[$table][implode('|', array_map(static fn (string $column): string => (string) $row[$column], $key))] = json_encode($row, JSON_INVALID_UTF8_SUBSTITUTE);
        }
    }

    return $all;
};
$refuses = static function (string $what, callable $do) use ($snapshot): string {
    $before = $snapshot();
    $files = count(glob(company_delete_backup_dir() . '/*') ?: []);
    try {
        $do();
    } catch (RuntimeException $e) {
        check($snapshot() === $before, $what . ': something changed');
        check(count(glob(company_delete_backup_dir() . '/*') ?: []) === $files, $what . ': a copy was left behind');
        check((int) db()->query('SELECT @@SESSION.foreign_key_checks')->fetchColumn() === 1, $what . ': checks left off');

        return $e->getMessage();
    }
    throw new RuntimeException('FAILED: ' . $what . ' was accepted');
};
$delete = static fn (int $id, string $code, string $why = 'Test'): string => company_delete_permanently($id, $code, $admin, true, $why);

// --- Refusals ---
$refuses('a company with records, without force', static fn () => company_delete_permanently($companyId, 'ZTGONE', $admin));
$refuses('a wrong code', static fn () => $delete($companyId, 'ZTSTAY'));
$refuses('no reason', static fn () => $delete($companyId, 'ZTGONE', '  '));
foreach (company_delete_protected_codes() as $code) {
    if ($main = company_by_code($code)) { $refuses('the firm\'s own ' . $code, static fn () => $delete((int) $main['id'], $code)); }
}
$_SESSION['selected_company_id'] = $companyId;
$refuses('the company in use', static fn () => $delete($companyId, 'ZTGONE'));
unset($_SESSION['selected_company_id']);
$undo = static function (string $change, string $back, string $what) use ($pdo, $refuses, $delete, $companyId): void {
    $pdo->exec($change);
    echo '  ' . $what . ': ' . $refuses($what, static fn () => $delete($companyId, 'ZTGONE')) . "\n";
    $pdo->exec($back);
};
$other = $stay['companies'];
$undo("UPDATE companies SET parent_company_id = {$companyId} WHERE id = {$other}", "UPDATE companies SET parent_company_id = NULL WHERE id = {$other}", 'a company grouped under it');
$undo("INSERT INTO company_shareholdings (id, investor_company_id, investee_company_id, ownership_percent) VALUES (990001, {$other}, {$companyId}, 10)", 'DELETE FROM company_shareholdings WHERE id = 990001', 'a shareholding');
$undo("UPDATE vouchers SET party_id = party_id, fiscal_year_id = {$gone['fiscal_years']} WHERE id = {$stay['vouchers']}", "UPDATE vouchers SET fiscal_year_id = {$stay['fiscal_years']} WHERE id = {$stay['vouchers']}", 'another company\'s voucher in its year');
$undo("UPDATE voucher_entries SET ledger_id = {$gone['ledgers']} WHERE id = {$stay['voucher_entries']}", "UPDATE voucher_entries SET ledger_id = {$stay['ledgers']} WHERE id = {$stay['voucher_entries']}", 'another company\'s entry on its ledger');
$undo("UPDATE voucher_entries SET item_id = {$gone['inventory_items']} WHERE id = {$stay['voucher_entries']}", "UPDATE voucher_entries SET item_id = {$stay['inventory_items']} WHERE id = {$stay['voucher_entries']}", 'another company\'s entry on its item');
$undo("UPDATE client_tasks SET client_id = {$gone['client_profiles']} WHERE id = {$stay['client_tasks']}", "UPDATE client_tasks SET client_id = {$stay['client_profiles']} WHERE id = {$stay['client_tasks']}", 'another company\'s work for its owner');
$undo("UPDATE users SET company_id = {$companyId} WHERE id = {$stay['users']}", "UPDATE users SET company_id = {$other} WHERE id = {$stay['users']}", 'another login');
$undo("UPDATE client_profiles SET company_id = {$companyId} WHERE id = {$stay['client_profiles']}", "UPDATE client_profiles SET company_id = NULL WHERE id = {$stay['client_profiles']}", 'a client of its own');

// --- Delete ---
$pdo->exec("UPDATE client_profiles SET linked_books_company_id = {$companyId} WHERE id = {$stay['client_profiles']}");
$pdo->exec("UPDATE activity_logs SET actor_id = {$gone['users']} WHERE id = {$gone['activity_logs']}");
$before = $snapshot();
$plan = company_delete_plan($companyId, company_delete_check($companyId));
check($plan['problems'] === [], implode(' ', $plan['problems']));
$message = $delete($companyId, ' ztgone ');
$file = company_delete_backup_dir() . '/' . trim(substr($message, strrpos($message, ':') + 1));
check(is_file($file), 'the safety copy is there');
$after = $snapshot();
$removed = 0;
foreach ($before as $table => $rows) {
    foreach ($rows as $id => $row) {
        if (isset($plan['rows'][$table][$id])) {
            check(!isset($after[$table][$id]), $table . ' ' . $id . ' is still there');
            $removed++;
        } elseif (($after[$table][$id] ?? '') !== $row) {
            $mentioned = array_filter($plan['release'], static fn (array $r): bool => $r[0] === $table && implode('|', $r[1]) === (string) $id);
            check(isset($after[$table][$id]) && $mentioned !== [], $table . ' ' . $id . ' was changed');
        }
    }
}
foreach ($gone as $table => $id) {
    check(isset($plan['rows'][$table][$id]) || in_array($table, $kept, true) || in_array($table, $lost, true), 'its own row in ' . $table . ' was planned');
}
foreach ($stay as $table => $id) {
    check(isset($after[$table][$id]), 'the other company lost its ' . $table);
}
check(count($after['activity_logs']) === count($before['activity_logs']) + 1, 'the delete is in the history');
echo 'Deleted ' . $removed . ' rows from ' . count($plan['rows']) . " tables; every other row is as it was.\n";

// --- Restore ---
$damaged = $file . '.cut';
file_put_contents($damaged, substr((string) file_get_contents($file), 0, -200));
try { company_delete_restore($damaged, true); check(false, 'a cut-off copy was used'); } catch (RuntimeException $e) { check(!str_starts_with($e->getMessage(), 'FAILED'), $e->getMessage()); }
file_put_contents($damaged, str_replace('Test ZTGONE', 'Test ZTGONF', (string) file_get_contents($file)));
try { company_delete_restore($damaged, true); check(false, 'an altered copy was used'); } catch (RuntimeException $e) { check(!str_starts_with($e->getMessage(), 'FAILED'), $e->getMessage()); }
unlink($damaged);
check($snapshot() === $after, 'a refused restore changed something');
company_delete_restore($file, false);
check($snapshot() === $after, 'a trial restore changed something');
$result = company_delete_restore($file, true);
check($result['rows'] === $removed && $result['notes'] === [], 'all rows are back: ' . implode(' ', $result['notes']));
$back = $snapshot();
foreach ($before as $table => $rows) {
    if ($table === 'activity_logs') { $back[$table] = array_intersect_key($back[$table], $rows); }
    ksort($rows); ksort($back[$table]);
    check($back[$table] === $rows, $table . ' is not exactly as it was');
}
try { company_delete_restore($file, true); check(false, 'restored twice'); } catch (RuntimeException $e) { check(!str_starts_with($e->getMessage(), 'FAILED'), $e->getMessage()); }
unlink($file);
echo 'Restored ' . $result['rows'] . " rows; every table is exactly as it was before.\nCompany delete checks passed.\n";
