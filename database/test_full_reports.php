<?php
declare(strict_types=1);
// The Cash & Bank Book opens with the balance brought forward, and no report
// stops part way through a busy period. Everything is rolled back.
// Run: php database/test_full_reports.php
require_once __DIR__ . '/../app/bootstrap.php';
require_once __DIR__ . '/../app/reports_engine.php';
if (preg_match('/^(localhost|127\.0\.0\.1)(;port=\d+)?$/', DB_HOST) !== 1) {
    fwrite(STDERR, "Local DB only\n");
    exit(1);
}
$pass = 0;
$fail = 0;
$ok = static function (bool $condition, string $label) use (&$pass, &$fail): void {
    $condition ? $pass++ : $fail++;
    echo ($condition ? '  PASS  ' : '  FAIL  ') . $label . "\n";
};
$num = static fn (string $text): float => (float) str_replace([',', '(', ')', '–'], ['', '-', '', '0'], $text);

$pdo = db();
$pdo->beginTransaction();
try {
    $code = 'ZF' . strtoupper(bin2hex(random_bytes(3)));
    $pdo->prepare('INSERT INTO companies (name, code) VALUES (?, ?)')->execute(['ZZ Full Reports', $code]);
    $cid = (int) $pdo->lastInsertId();
    $pdo->prepare("INSERT INTO fiscal_years (company_id, label, start_date, end_date) VALUES (?, 'ZZ', '2026-07-17', '2027-07-16')")->execute([$cid]);
    $fid = (int) $pdo->lastInsertId();
    $group = static function (string $name, string $master, int $cash) use ($pdo, $cid): int {
        $pdo->prepare('INSERT INTO ledger_groups (company_id, code, name, master_key, is_cash_or_bank) VALUES (?, ?, ?, ?, ?)')->execute([$cid, substr(md5($name), 0, 8), $name, $master, $cash]);
        return (int) $pdo->lastInsertId();
    };
    $cashGroup = $group('ZZ Cash and bank', 'current_asset', 1);
    $salesGroup = $group('ZZ Sales', 'direct_income', 0);
    $ledger = static function (string $name, string $type, int $groupId, float $opening, string $side) use ($pdo, $cid): int {
        $pdo->prepare("INSERT INTO ledgers (company_id, code, name, type, group_id, status, opening_balance, opening_side) VALUES (?, ?, ?, ?, ?, 'active', ?, ?)")
            ->execute([$cid, substr(md5($name), 0, 10), $name, $type, $groupId, $opening, $side]);
        return (int) $pdo->lastInsertId();
    };
    $cash = $ledger('ZZ Cash', 'asset', $cashGroup, 1000, 'debit');       // typed on the ledger
    $bank = $ledger('ZZ Bank', 'asset', $cashGroup, 0, 'debit');          // opening journal
    $overdraft = $ledger('ZZ Overdraft', 'asset', $cashGroup, 300, 'credit');
    $sales = $ledger('ZZ Sales', 'revenue', $salesGroup, 0, 'debit');

    $voucherStmt = $pdo->prepare('INSERT INTO vouchers (company_id, fiscal_year_id, voucher_no, voucher_type, voucher_date, status, source_type, total_amount) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
    $entryStmt = $pdo->prepare('INSERT INTO voucher_entries (voucher_id, ledger_id, entry_type, amount) VALUES (?, ?, ?, ?)');
    $n = 0;
    $voucher = static function (string $type, string $date, int $dr, int $cr, float $amount, string $status = 'posted', ?string $source = null) use ($pdo, $voucherStmt, $entryStmt, $cid, $fid, $code, &$n): void {
        $voucherStmt->execute([$cid, $fid, $code . '-' . ++$n, $type, $date, $status, $source, $amount]);
        $id = (int) $pdo->lastInsertId();
        $entryStmt->execute([$id, $dr, 'debit', $amount]);
        $entryStmt->execute([$id, $cr, 'credit', $amount]);
    };
    $voucher('receipt', '2026-07-10', $cash, $sales, 40);                             // before the period
    $voucher('journal', '2026-07-17', $bank, $sales, 500, 'posted', 'ledger_opening'); // opening journal
    $voucher('receipt', '2026-08-01', $cash, $sales, 999, 'draft');                   // not approved
    $receipts = 1700;
    $payments = 600;
    $purchases = 550;
    for ($i = 0; $i < $receipts; $i++) {
        $voucher('receipt', date('Y-m-d', strtotime('2026-08-01 +' . ($i % 120) . ' days')), $cash, $sales, 10);
    }
    for ($i = 0; $i < $payments; $i++) {
        $voucher('payment', date('Y-m-d', strtotime('2026-08-01 +' . ($i % 120) . ' days')), $sales, $bank, 3);
    }
    for ($i = 0; $i < $purchases; $i++) {
        $voucher('purchase', '2026-09-01', $sales, $overdraft, 1);
    }

    $ctx = ['currency' => 'Rs.', 'vtype' => '', 'group_id' => 0, 'ledger_id' => 0, 'item_id' => 0, 'biz' => 'all', 'dims' => [], 'fy_start' => '2026-07-17', 'company_id' => $cid, 'company_name' => 'ZZ', 'subsidiaries' => []];
    $run = static fn (string $key, array $more = [], string $from = '2026-07-17', string $to = '2027-07-16'): array => rc_generate($key, $cid, $from, $to, $more + $ctx);

    echo "Cash & Bank Book\n";
    $book = $run('cash-book');
    $entries = $receipts + $payments + $purchases;
    // Cut the report back into its blocks: heading, opening, entries, total.
    $blocks = [];
    foreach ($book['rows'] as $row) {
        $cells = rc_row_cells($row);
        if (rc_row_style($row) === 'section') {
            $current = $cells[2];
            $blocks[$current] = [];
            continue;
        }
        $blocks[$current][] = $cells;
    }
    $ok(count(array_intersect(array_keys($blocks), ['ZZ Cash', 'ZZ Bank', 'ZZ Overdraft'])) === 3, 'each account has its own block');
    $first = array_map(static fn (array $block): array => $block[0], $blocks);
    $last = array_map(static fn (array $block): array => end($block), $blocks);
    $ok($first['ZZ Cash'][5] === '1,040.00 Dr', 'typed opening and earlier receipts are both brought forward');
    $ok($first['ZZ Bank'][5] === '500.00 Dr', 'an opening journal is an opening, not a receipt');
    $ok($first['ZZ Overdraft'][5] === '300.00 Cr', 'an overdraft opens on the credit side');
    $ok(array_sum(array_map(static fn (array $block): int => count($block) - 2, $blocks)) === $entries, 'every line is listed: ' . $entries);
    $closing = 0.0;
    foreach (rc_ledger_balances($cid, '2026-07-17', '2027-07-16', '', 0, 0, [], '2026-07-17') as $b) {
        if (isset($last[$b['name']])) {
            $closing += (float) $b['closing_net'];
            $text = number_format(abs((float) $b['closing_net']), 2) . ((float) $b['closing_net'] >= 0 ? ' Dr' : ' Cr');
            $ok($last[$b['name']][5] === $text && $blocks[$b['name']][count($blocks[$b['name']]) - 2][5] === $text, $b['name'] . ' ends on its trial balance figure: ' . $text);
        }
    }
    $ok($num($book['totals'][3]) === 17000.0 && $num($book['totals'][4]) === 2350.0, 'receipts and payments of all accounts add up without the openings');
    $ok(abs($closing - 15890.0) < 0.005 && $book['totals'][5] === '15,890.00 Dr', 'the total of all accounts agrees with the trial balance: ' . $book['totals'][5]);
    $later = $run('cash-book', [], '2027-01-01', '2027-07-16');
    $ok($later['totals'][5] === '15,890.00 Dr' && count($later['rows']) === 9, 'a later period starts from where the earlier one ended');
    $single = $run('cash-book', ['ledger_id' => $bank]);
    $ok(count($single['rows']) === 3 + $payments && $single['totals'] === null, 'one account can be shown alone');
    $ok(count($run('cash-book', ['ledger_id' => $sales])['rows']) === count($book['rows']), 'an account that is not cash or bank is ignored');

    echo "Nothing is cut short\n";
    $statement = $run('ledger-report', ['ledger_id' => $cash]);
    $ok(count($statement['rows']) === 1 + $receipts, 'Ledger Report lists every line');
    $ok($statement['totals'][7] === '18,040.00', 'Ledger Report closes on the right balance: ' . $statement['totals'][7]);
    $daybook = $run('daybook');
    $ok(count($daybook['rows']) === 1 + $receipts + $payments + $purchases && $num($daybook['totals'][6]) === 19850.0, 'Daybook lists and adds every voucher: ' . $daybook['totals'][6]);
    $paid = $run('payments-register');
    $ok(count($paid['rows']) === $payments && $num($paid['totals'][4]) === 1800.0, 'Payments Register');
    $bought = $run('purchase-register');
    $ok(count($bought['rows']) === $purchases && $num($bought['totals'][5]) === 550.0, 'Purchase Register');
    $engine = (string) file_get_contents(__DIR__ . '/../app/reports_engine.php');
    $ok(preg_match('/LIMIT\s+[1-9]\d{2,}/', $engine) === 0, 'no report has a row limit');
    foreach (['ledgers.php', 'day-book.php'] as $page) {
        $ok(preg_match('/LIMIT\s+[1-9]\d{2,}/', (string) file_get_contents(__DIR__ . '/../public_html/admin/' . $page)) === 0, $page . ' has no row limit');
    }
} finally {
    $pdo->rollBack();
}
echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
