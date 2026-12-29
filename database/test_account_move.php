<?php
declare(strict_types=1);

/**
 * Move account: the account and its entries go to the new place, nothing else
 * changes, and every unsafe move is refused.
 * It writes, so it runs on a copied database only (name starting with zt_):
 *   DB_NAME=zt_move php database/test_account_move.php
 */
require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/../app/account_move.php';
if (!str_starts_with((string) DB_NAME, 'zt_') || preg_match('/^(localhost|127\.0\.0\.1)(;port=\d+)?$/', DB_HOST) !== 1) {
    echo "Run this on a local copy whose name starts with zt_.\n";
    exit(1);
}

$passed = 0;
$failed = 0;
function check(bool $ok, string $what): void
{
    global $passed, $failed;
    $ok ? $passed++ : $failed++;
    echo ($ok ? 'ok   ' : 'FAIL ') . $what . "\n";
}
function row(string $sql, array $params = []): array
{
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
}

$db = db();
$db->exec("INSERT INTO companies (name, code, is_active) VALUES ('Move Test Co', 'ZTMOVE', 1)");
$cid = (int) $db->lastInsertId();
$year = static function (string $label, string $from, string $to) use ($db, $cid): int {
    $db->prepare("INSERT INTO fiscal_years (company_id, label, start_date, end_date, status) VALUES (?, ?, ?, ?, 'open')")->execute([$cid, $label, $from, $to]);
    return (int) $db->lastInsertId();
};
$fy1 = $year('Y1', '2025-07-17', '2026-07-16');
$fy2 = $year('Y2', '2026-07-17', '2027-07-16');
$group = static function (string $name, string $master) use ($db, $cid): int {
    $db->prepare('INSERT INTO ledger_groups (company_id, code, name, master_key, is_active) VALUES (?, ?, ?, ?, 1)')->execute([$cid, coa_next_group_code($cid, $master), $name, $master]);
    return (int) $db->lastInsertId();
};
$ledger = static function (string $name, int $groupId, string $type, ?int $parentId = null) use ($db, $cid): int {
    $db->prepare("INSERT INTO ledgers (company_id, group_id, parent_ledger_id, code, name, type, status) VALUES (?, ?, ?, ?, ?, ?, 'active')")
        ->execute([$cid, $groupId, $parentId, coa_next_ledger_code($cid, $groupId, $parentId, $type), $name, $type]);
    return (int) $db->lastInsertId();
};
$post = static function (int $fy, string $date, int $debit, int $credit, float $amount) use ($db, $cid): void {
    static $n = 0;
    $db->prepare("INSERT INTO vouchers (company_id, fiscal_year_id, voucher_no, voucher_date, voucher_type, total_amount, status) VALUES (?, ?, ?, ?, 'journal', ?, 'posted')")
        ->execute([$cid, $fy, 'ZT-' . ++$n, $date, $amount]);
    $id = (int) $db->lastInsertId();
    foreach ([[$debit, 'debit'], [$credit, 'credit']] as [$account, $side]) {
        $db->prepare('INSERT INTO voucher_entries (voucher_id, ledger_id, entry_type, amount) VALUES (?, ?, ?, ?)')->execute([$id, $account, $side, $amount]);
    }
};

$duties = $group('Duties and Taxes', 'current_liability');
$advances = $group('Loans and Advances', 'current_asset');
$other = $group('Other Income', 'indirect_income');
$tds = $ledger('TDS Receivables', $duties, 'liability');
$vat = $ledger('VAT', $duties, 'liability');
$bankCharge = $ledger('Staff Advance', $advances, 'asset');
$income = $ledger('Fees', $other, 'revenue');
$part = $ledger('TDS Bank', $duties, 'liability', $tds);
$post($fy1, '2026-01-10', $tds, $income, 1000);
$post($fy2, '2026-09-10', $tds, $income, 500);
$post($fy2, '2026-09-11', $part, $income, 250);
$codes = static fn (): array => array_column($db->query("SELECT id, code FROM ledgers WHERE company_id = {$cid}")->fetchAll(PDO::FETCH_ASSOC), 'code', 'id');
$money = static fn (): string => md5(json_encode($db->query("SELECT e.*, v.voucher_date, v.status, v.total_amount FROM voucher_entries e JOIN vouchers v ON v.id = e.voucher_id WHERE v.company_id = {$cid} ORDER BY e.id")->fetchAll(PDO::FETCH_ASSOC)));

$beforeCodes = $codes();
$beforeMoney = $money();
$look = account_move_check($cid, $tds, 'group:' . $advances);
check($look['error'] === null && $look['to']['nature'] === 'asset', 'A liability can go under an asset group, and takes its nature');
check(abs($look['balance'] - 1750) < 0.01 && array_column($look['years'], 'label') === ['Y1', 'Y2'], 'The preview shows the balance with subledgers, and both years');
check($codes() === $beforeCodes, 'Looking changes nothing');
check(account_move($cid, $tds, 'group:' . $advances, 'old-page', 1) !== null && $codes() === $beforeCodes, 'A move confirmed on an old page is refused');
check(account_move($cid, $tds, 'group:' . $advances, account_move_stamp($look), 1) === null, 'The move is done');
$now = row('SELECT * FROM ledgers WHERE id = ?', [$tds]);
$child = row('SELECT * FROM ledgers WHERE id = ?', [$part]);
check($now['type'] === 'asset' && (int) $now['group_id'] === $advances && str_starts_with($now['code'], '1.'), 'The account has its new nature, parent and an asset code');
check($child['type'] === 'asset' && (int) $child['group_id'] === $advances && (int) $child['parent_ledger_id'] === $tds && substr($child['code'], 0, 10) === substr($now['code'], 0, 10), 'Its subledger moved with it');
check($money() === $beforeMoney, 'No voucher or amount changed');
$after = $codes();
unset($after[$tds], $after[$part], $beforeCodes[$tds], $beforeCodes[$part]);
check($after === $beforeCodes, 'No other account code changed');
check(count(array_unique($codes())) === 5, 'All codes are different');
$log = row("SELECT details FROM activity_logs WHERE entity_type = 'ledger' AND entity_id = ? AND action = 'moved'", [$tds]);
check(str_contains((string) ($log['details'] ?? ''), 'Duties and Taxes') && str_contains((string) $log['details'], 'Loans and Advances'), 'The move is in the activity log');
check(account_move_check($cid, $tds, 'group:' . $advances)['error'] !== null, 'Moving to the same place is refused');
check(account_move_check($cid, $tds, 'ledger:' . $bankCharge)['error'] !== null, 'An account with subledgers cannot become a subledger');
$toProfit = account_move_check($cid, $tds, 'group:' . $other);
check($toProfit['error'] === null && str_contains($toProfit['notes'][0], 'Your profit will change'), 'Moving into income warns that profit changes');
$sub = account_move_check($cid, $vat, 'ledger:' . $bankCharge);
check($sub['error'] === null && account_move($cid, $vat, 'ledger:' . $bankCharge, account_move_stamp($sub), 1) === null
    && (int) row('SELECT parent_ledger_id FROM ledgers WHERE id = ?', [$vat])['parent_ledger_id'] === $bankCharge, 'An account can become a subledger');

$refused = static fn (int $id, string $parent): string => (string) account_move_check($cid, $id, $parent)['error'];
$foreign = (int) (row('SELECT id FROM ledger_groups WHERE company_id <> ? AND is_active = 1 LIMIT 1', [$cid])['id'] ?? 0);
check($refused($tds, 'group:' . $foreign) !== '', "Another company's group is refused");
check($refused($tds, 'group:0') !== '' && $refused($tds, '') !== '' && $refused($tds, 'x') !== '', 'A missing parent is refused');
$db->exec("UPDATE ledgers SET is_system = 1 WHERE id = {$tds}");
check(str_contains($refused($tds, 'group:' . $duties), 'built-in'), 'A built-in account is refused');
$db->exec("UPDATE ledgers SET is_system = 0, opening_balance = 10, opening_side = 'debit' WHERE id = {$tds}");
check(str_contains($refused($tds, 'group:' . $other), 'opening balance'), 'An account with an opening balance cannot become income');
$db->exec("UPDATE ledgers SET opening_balance = 0, opening_side = NULL, is_fixed_asset = 1 WHERE id = {$tds}");
check(str_contains($refused($tds, 'group:' . $duties), 'Fixed Asset'), 'A fixed asset account cannot leave assets');
$db->exec("UPDATE ledgers SET is_fixed_asset = 0 WHERE id = {$tds}");
$db->prepare('INSERT INTO company_ledger_mappings (company_id, map_key, ledger_id) VALUES (?, ?, ?)')->execute([$cid, 'default_tax_payable', $part]);
check(str_contains($refused($tds, 'group:' . $duties), 'TDS Bank'), 'A subledger the app posts to stops the move');
$db->exec("DELETE FROM company_ledger_mappings WHERE company_id = {$cid}");
$db->exec("UPDATE fiscal_years SET status = 'locked' WHERE id = {$fy1}");
check(str_contains($refused($tds, 'group:' . $duties), 'locked'), 'Entries in a locked year stop the move');
check(account_move($cid, $tds, 'group:' . $duties, 'x', 1) !== null && row('SELECT type FROM ledgers WHERE id = ?', [$tds])['type'] === 'asset', 'A refused move changes nothing');
$new = $ledger('New One', $duties, 'liability');
check($refused($new, 'group:' . $advances) === '', 'An account without old entries can still move when an old year is locked');
foreach (account_move_automatic_links() as $table => [$columns]) {
    if (table_exists($table)) {
        check(array_filter($columns, static fn (string $c): bool => !column_exists($table, $c)) === [] && column_exists($table, 'company_id'), "Link columns of {$table} exist");
    }
}

echo "\n{$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
