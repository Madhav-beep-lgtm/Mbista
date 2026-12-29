<?php
declare(strict_types=1);
// The Profit or Loss and Cash Flow list the accounts behind every headline,
// the parts add up to it, and unapproved vouchers are counted, not lost.
require_once __DIR__ . '/../app/bootstrap.php';
require_once __DIR__ . '/../app/reports_engine.php';
if (!in_array(DB_HOST, ['localhost', '127.0.0.1'], true) && !str_starts_with(DB_HOST, '127.0.0.1')) {
    throw new RuntimeException('Local database only');
}
function rd_ok(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
    echo "  ok  {$message}\n";
}
$num = static fn (string $text): float => $text === '–' ? 0.0 : (float) str_replace([',', '(', ')'], ['', '-', ''], $text);
$pdo = db();
$pdo->beginTransaction();
try {
    $sfx = bin2hex(random_bytes(3));
    $pdo->prepare('INSERT INTO companies (name, code) VALUES (?, ?)')->execute(['Report detail ' . $sfx, 'RD' . $sfx]);
    $cid = (int) $pdo->lastInsertId();
    $pdo->prepare("INSERT INTO fiscal_years (company_id, label, start_date, end_date, is_default, status) VALUES (?, 'RD', '2026-07-17', '2027-07-16', 1, 'open')")->execute([$cid]);
    $fy = (int) $pdo->lastInsertId();
    $ledger = static function (string $name, string $master, string $type, int $cash = 0, float $opening = 0.0) use ($pdo, $cid): int {
        static $n = 0;
        $n++;
        $pdo->prepare('INSERT INTO ledger_groups (company_id, code, name, master_key, is_cash_or_bank) VALUES (?, ?, ?, ?, ?)')
            ->execute([$cid, 'G' . $n, $name . ' group', $master, $cash]);
        $gid = (int) $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO ledgers (company_id, group_id, code, name, type, status, opening_balance, opening_side) VALUES (?, ?, ?, ?, ?, 'active', ?, 'debit')")
            ->execute([$cid, $gid, 'L' . $n, $name, $type, $opening]);
        return (int) $pdo->lastInsertId();
    };
    $cash = $ledger('Cash', 'current_asset', 'asset', 1, 500);
    $bank = $ledger('Bank', 'current_asset', 'asset', 1);
    $debtor = $ledger('Debtor', 'current_asset', 'asset');
    $van = $ledger('Van', 'non_current_asset', 'asset');
    $payable = $ledger('Supplier', 'current_liability', 'liability');
    $vat = $ledger('VAT', 'current_liability', 'liability');
    $loan = $ledger('Loan', 'non_current_liability', 'liability');
    $capital = $ledger('Capital', 'equity', 'equity');
    $sales = $ledger('Food sales', 'direct_income', 'revenue');
    $drinks = $ledger('Drink sales', 'direct_income', 'revenue');
    $food = $ledger('Kitchen supplies', 'direct_expense', 'expense');
    $rent = $ledger('Rent', 'indirect_expense', 'expense');
    $interest = $ledger('Loan interest', 'indirect_expense', 'expense');
    $post = static function (string $date, array $lines, array $extra = []) use ($pdo, $cid, $fy): void {
        static $v = 0;
        $v++;
        $total = array_sum(array_map(static fn (array $l): float => max(0, $l[1]), $lines));
        $row = $extra + ['company_id' => $cid, 'fiscal_year_id' => $fy, 'voucher_no' => 'RD-' . $v, 'voucher_date' => $date,
            'status' => 'posted', 'approval_state' => 'approved', 'total_amount' => $total];
        $pdo->prepare('INSERT INTO vouchers (' . implode(',', array_keys($row)) . ') VALUES (' . implode(',', array_fill(0, count($row), '?')) . ')')
            ->execute(array_values($row));
        $id = (int) $pdo->lastInsertId();
        foreach ($lines as [$lid, $amount]) {
            $pdo->prepare('INSERT INTO voucher_entries (voucher_id, ledger_id, entry_type, amount) VALUES (?, ?, ?, ?)')
                ->execute([$id, $lid, $amount > 0 ? 'debit' : 'credit', abs($amount)]);
        }
    };
    $openingType = accounting_opening_source_types()[0];
    $post('2026-07-17', [[$bank, 1000], [$capital, -1000]], ['source_type' => $openingType]);
    $post('2026-08-01', [[$cash, 565], [$debtor, 565], [$sales, -600], [$drinks, -400], [$vat, -130]], ['location' => 'Branch Office']);
    $post('2026-08-02', [[$food, 300], [$cash, -300]]);
    $post('2026-08-03', [[$rent, 100], [$cash, -100]], ['location' => 'Head Office']);
    $post('2026-08-04', [[$bank, 2000], [$loan, -2000]]);
    $post('2026-08-05', [[$loan, 150], [$interest, 50], [$bank, -200]]);
    $post('2026-08-06', [[$van, 900], [$bank, -400], [$payable, -500]]);
    $post('2026-08-07', [[$bank, 100], [$cash, -100]]);
    $post('2026-08-08', [[$rent, 777], [$cash, -777]], ['status' => 'draft', 'approval_state' => 'pending_approval']);
    $post('2026-08-09', [[$rent, 11], [$cash, -11]], ['status' => 'draft', 'approval_state' => 'draft']);

    $from = '2026-07-17';
    $to = '2027-07-16';
    $ctx = ['currency' => 'NPR', 'biz' => 'trading', 'org_default' => 'trading', 'company_id' => $cid, 'fy_start' => $from];
    $partsAddUp = static function (array $report, int $labelCell) use ($num): void {
        $nodes = [];
        $sums = [];
        foreach ($report['rows'] as $row) {
            rd_ok(count($row['cells']) === count($report['columns']) || false, 'Row has every column: ' . $row['cells'][$labelCell]);
            $meta = $row['meta'] ?? [];
            if (!empty($meta['node'])) {
                $nodes[$meta['node']] = [$row['cells'][$labelCell], $num($row['cells'][2])];
            }
            if (!empty($meta['parent'])) {
                $sums[$meta['parent']] = ($sums[$meta['parent']] ?? 0) + $num($row['cells'][2]);
            }
        }
        foreach ($nodes as $node => [$label, $amount]) {
            rd_ok(abs($amount - ($sums[$node] ?? 0)) < 0.005, "The lines under \"{$label}\" add up to it");
        }
    };
    $value = static function (array $report, string $label, int $labelCell) use ($num): ?float {
        foreach ($report['rows'] as $row) {
            if ($row['cells'][$labelCell] === $label) {
                return $num($row['cells'][2]);
            }
        }
        return null;
    };

    $pl = rc_generate('profit-loss', $cid, $from, $to, $ctx);
    $partsAddUp($pl, 1);
    rd_ok($value($pl, 'Food sales', 1) === 600.0 && $value($pl, 'Drink sales', 1) === 400.0, 'Each sales account has its own line');
    rd_ok($value($pl, 'Kitchen supplies', 1) === 300.0 && $value($pl, 'Rent', 1) === 100.0, 'So has each cost and expense');
    rd_ok($value($pl, 'Profit After Tax', 1) === 550.0, 'The profit is unchanged by the detail: 550');
    $branch = rc_generate('profit-loss', $cid, $from, $to, $ctx + ['dims' => ['location' => 'Branch Office']]);
    rd_ok($value($branch, 'Gross Sales', 1) === 1000.0 && $value($branch, 'Rent', 1) === null, 'The branch filter reaches a trading statement');

    $cf = rc_generate('cash-flow', $cid, $from, $to, $ctx);
    $partsAddUp($cf, 0);
    rd_ok($value($cf, 'Opening Cash and Bank Balance', 0) === 1500.0, 'Opening cash counts the balance on the account and the opening entry');
    rd_ok($value($cf, 'Cash Flow from Investing Activities', 0) === -400.0, 'A part-credit purchase counts only the cash that was paid');
    rd_ok($value($cf, 'Loan', 0) === 2000.0 && $value($cf, 'Cash Flow from Financing Activities', 0) === 1850.0, 'Loan principal is financing');
    rd_ok($value($cf, 'Loan interest', 0) === -50.0, 'Loan interest is operating');
    rd_ok($value($cf, 'Food sales', 0) === 300.0, 'A part-credit sale counts only the cash received: 565 x 600 / 1130');
    $cashNow = 0.0;
    foreach (rc_ledger_balances($cid, $from, $to) as $balance) {
        $cashNow += (int) $balance['is_cash_or_bank'] === 1 ? (float) $balance['closing_net'] : 0.0;
    }
    rd_ok(abs($value($cf, 'Closing Cash and Bank Balance', 0) - $cashNow) < 0.005, 'Closing cash is the cash and bank balance in the books');

    $left = rc_unposted_summary($cid, $from, $to);
    rd_ok($left['waiting'] === 1 && $left['waiting_amount'] === 777.0, 'The voucher waiting for approval is reported');
    rd_ok($left['draft'] === 1 && $left['draft_amount'] === 11.0, 'And so is the draft');
    $service = rc_generate('profit-loss', $cid, $from, $to, ['biz' => 'service'] + $ctx);
    rd_ok($value($service, 'NET PROFIT FOR THE PERIOD', 1) === 550.0, 'The service layout reaches the same profit');
    echo "Report detail passed (rolled back).\n";
} finally {
    $pdo->rollBack();
}
