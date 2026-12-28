<?php
declare(strict_types=1);
// Bill numbers, several bills on one voucher, and one payment settling several bills.
require_once __DIR__ . '/../app/voucher_bills.php';

function check(bool $condition, string $message): void
{
    if (!$condition) { throw new RuntimeException($message); }
}
$customer = ['name' => 'Customer', 'maintain_bill_by_bill' => 1, 'roles' => ['asset' => true, 'receivable' => true]];
$supplier = ['name' => 'Supplier', 'maintain_bill_by_bill' => 1, 'roles' => ['liability' => true, 'payable' => true]];
$directory = [1 => $customer, 2 => ['name' => 'Sales', 'maintain_bill_by_bill' => 0], 3 => $supplier, 4 => ['maintain_bill_by_bill' => 0, 'name' => 'Loose supplier'] + $supplier];
$line = static fn (int $id, string $side, float $amount): array => ['ledger_id' => $id, 'entry_type' => $side, 'amount' => $amount];
$move = static fn (int $id, string $date, float $net, string $ref = '', ?array $rows = null): array => ['voucher_id' => $id, 'voucher_no' => 'V' . $id, 'date' => $date,
    'due_date' => '', 'reference_no' => $ref, 'net' => $net, 'stored' => $rows === null ? null : ['rows' => $rows]];
$balances = static function (array $state, float $expected): bool {
    return abs(array_sum(array_column($state['bills'], 'left')) - $state['advance'] - $expected) < 0.005;
};

// --- Working out what is unpaid ---
$state = voucher_bill_state(-1, 0, [
    $move(10, '2026-08-01', -100, 'A-1'),
    $move(11, '2026-08-02', -300, '', [['type' => 'new', 'bill_no' => 'B-1', 'due_date' => '2026-09-01', 'amount' => 120], ['type' => 'new', 'bill_no' => 'B-2', 'amount' => 180]]),
    $move(12, '2026-08-03', 200, '', [['type' => 'against', 'key' => '10|A-1', 'bill_no' => 'A-1', 'amount' => 100], ['type' => 'against', 'key' => '11|B-2', 'bill_no' => 'B-2', 'amount' => 80], ['type' => 'account', 'amount' => 20]]),
]);
check(array_keys($state['bills']) === ['10|A-1', '11|B-1', '11|B-2'], 'Several bills on one voucher are kept apart');
check($state['bills']['10|A-1']['left'] === 0.0 && $state['bills']['11|B-2']['left'] === 100.0, 'One payment settles several bills');
check($state['bills']['11|B-1']['auto'] === 20.0 && $state['bills']['11|B-1']['left'] === 100.0, 'On account comes off the oldest unpaid bill');
check($state['bills']['11|B-1']['due_date'] === '2026-09-01' && $state['bills']['10|A-1']['due_date'] === '2026-08-01', 'Due dates');
check($balances($state, 200), 'Unpaid bills equal the ledger balance');

$state = voucher_bill_state(1, 50, [$move(20, '2026-08-01', 100), $move(21, '2026-08-02', -500, 'V20'), $move(22, '2026-08-03', 80, 'X', [['type' => 'new', 'bill_no' => 'X', 'amount' => 10]])]);
check($state['bills']['0|Opening balance']['amount'] === 50.0 && $state['bills']['20|V20']['paid'] === 100.0, 'Opening balance and older vouchers count');
check($state['bills']['22|X']['amount'] === 80.0, 'Rows that no longer match the voucher are not trusted');
check($state['advance'] === 270.0 && $balances($state, -270), 'What is over is an advance');
$state = voucher_bill_state(1, -30, [$move(30, '2026-08-01', 100, 'N'), $move(31, '2026-08-02', -10, '', [['type' => 'against', 'key' => '30|old number', 'bill_no' => 'old number', 'amount' => 10]]), $move(32, '2026-08-02', -5, '', [['type' => 'against', 'key' => '99|gone', 'bill_no' => 'gone', 'amount' => 5]])]);
check($state['bills']['30|N']['paid'] === 10.0 && $state['bills']['30|N']['auto'] === 35.0 && $balances($state, 55), 'Renumbered bill still found; a deleted bill becomes on account');
$state = voucher_bill_state(1, 0, [$move(40, '2026-08-01', 100, 'Z'), $move(41, '2026-08-02', -90, '', [['type' => 'against', 'key' => '40|Z', 'amount' => 90]]), $move(42, '2026-08-02', -90, '', [['type' => 'against', 'key' => '40|Z', 'amount' => 90]])]);
check($state['bills']['40|Z']['left'] === 0.0 && $state['advance'] === 80.0, 'A bill is never settled for more than it is');

// --- Restaurant day sheets: one voucher, each invoice its own bill ---
$sheet = [['type' => 'new', 'bill_no' => 'INV-1', 'due_date' => '', 'amount' => 60], ['type' => 'new', 'bill_no' => 'INV-2', 'due_date' => '', 'amount' => 40]];
$state = voucher_bill_state(1, 0, [$move(50, '2026-08-01', 100, 'Day sheet 1', $sheet), $move(51, '2026-08-01', 30, 'Other'),
    $move(52, '2026-08-05', -75, '', [['type' => 'against', 'key' => '50|Day sheet 1', 'bill_no' => 'Day sheet 1', 'amount' => 75]])]);
check($state['bills']['50|INV-1']['left'] === 0.0 && $state['bills']['50|INV-2']['left'] === 25.0 && $state['bills']['51|Other']['left'] === 30.0, 'A payment that named the day sheet stays on its invoices');
$state = voucher_bill_state(1, 0, [$move(51, '2026-08-01', 30, 'Other'), $move(50, '2026-08-01', 100, 'Day sheet 1', $sheet), $move(52, '2026-08-05', -75, 'Day sheet 1')]);
check($state['bills']['50|INV-2']['left'] === 25.0 && $state['bills']['51|Other']['left'] === 30.0 && $balances($state, 55), 'So does an older payment by reference');

// --- How late, and the interest shown for it ---
$bill = ['left' => 36500.0, 'due_date' => '2026-08-01'];
check(voucher_bill_due($bill, '2026-08-11', 12.0) === ['status' => 'Overdue', 'days' => 10, 'interest' => 120.0], 'Interest runs from the due date');
check(voucher_bill_due($bill, '2026-08-01', 12.0) === ['status' => 'Due today', 'days' => 0, 'interest' => 0.0], 'Due today');
check(voucher_bill_due($bill, '2026-07-30', 12.0) === ['status' => 'Not due', 'days' => -2, 'interest' => 0.0], 'No interest before the due date');
check(voucher_bill_due($bill, '2026-08-11', 0.0)['interest'] === 0.0, 'No rate, no interest');
check(voucher_bill_due(['left' => 0.0] + $bill, '2026-08-11', 12.0) === ['status' => 'Paid', 'days' => null, 'interest' => 0.0], 'Paid');
check(voucher_bill_due(['due_date' => ''] + $bill, '2026-08-11', 12.0)['status'] === 'No due date', 'Opening balance');

// --- Aging columns ---
check(array_map(voucher_bill_bucket(...), [null, -3, 0, 1, 30, 31, 60, 61, 90, 91]) === ['current', 'current', 'current', 'b30', 'b30', 'b60', 'b60', 'b90', 'b90', 'b90plus'], 'Each bill falls in one aging column');

// --- Vouchers that bring bills in ---
$purchase = [$line(2, 'debit', 100), $line(3, 'credit', 60), $line(3, 'credit', 40)];
$context = ['type' => 'purchase', 'reference_no' => 'S-9', 'date' => '2026-08-05', 'due_date' => '2026-09-04', 'positions' => [3 => ['bills' => [], 'advance' => 0.0]]];
$result = voucher_validate_bill_details($purchase, $directory, [], $context);
check($result['errors'] === [] && $result['details'] === [3 => ['rows' => [['type' => 'new', 'bill_no' => 'S-9', 'due_date' => '2026-09-04', 'amount' => 100.0]]]], 'Purchase takes its bill from the header');
check(voucher_validate_bill_details($purchase, $directory, [], ['reference_no' => ''] + $context)['errors'] !== [], 'Supplier bill number is asked for');
check(voucher_validate_bill_details([$line(1, 'debit', 5), $line(2, 'credit', 5)], $directory, [], ['type' => 'sales', 'date' => '2026-08-05'])['errors'] === [], 'A sale uses its own number');
$two = static fn (mixed $first, mixed $second, string $no = 'S-2', string $due = '2026-10-01'): array => [3 => ['rows' => [['type' => 'new', 'bill_no' => 'S-1', 'due_date' => '2026-10-01', 'amount' => $first], ['type' => 'new', 'bill_no' => $no, 'due_date' => $due, 'amount' => $second]]]];
$result = voucher_validate_bill_details($purchase, $directory, $two('30', '70'), $context);
check($result['errors'] === [] && count($result['details'][3]['rows']) === 2, 'Two bills on one voucher');
foreach ([[30, 60], [30, -70], ['INF', 70], ['1e999', 70], [[], 70], ['', 70]] as [$first, $second]) {
    $result = voucher_validate_bill_details($purchase, $directory, $two($first, $second), $context);
    check($result['errors'] !== [], 'Wrong amounts accepted');
    json_encode($result['details'], JSON_THROW_ON_ERROR);
}
check(voucher_validate_bill_details($purchase, $directory, $two(30, 70, 's-1'), $context)['errors'] !== [], 'Same bill twice accepted');
check(voucher_validate_bill_details($purchase, $directory, $two(30, 70, ''), $context)['errors'] !== [], 'Bill without a number accepted');
check(voucher_validate_bill_details($purchase, $directory, $two(30, 70, 'S-2', '2026-02-30'), $context)['details'][3]['rows'][1]['due_date'] === '2026-09-04', 'An impossible date falls back to the voucher due date');
$known = ['positions' => [3 => ['bills' => ['7|S-9' => ['voucher_id' => 7, 'bill_no' => 'S-9', 'date' => '2026-07-01', 'amount' => 1, 'paid' => 0, 'left' => 1]], 'advance' => 0]]] + $context;
$result = voucher_validate_bill_details($purchase, $directory, [], $known);
check($result['errors'] === [] && $result['warnings'] !== [], 'A bill number used before is pointed out, not refused');

// --- Vouchers that settle bills ---
$positions = [3 => voucher_bill_state(-1, 0, [$move(10, '2026-08-01', -100, 'A-1'), $move(11, '2026-08-02', -50, 'A-2')])];
$pay = ['type' => 'payment', 'date' => '2026-08-10', 'positions' => $positions];
$payment = [$line(3, 'debit', 130), $line(2, 'credit', 130)];
$against = static fn (float $a, float $b, ?float $account = null): array => [3 => ['rows' => array_merge([['type' => 'against', 'key' => '10|A-1', 'bill_no' => 'A-1', 'amount' => $a], ['type' => 'against', 'key' => '11|A-2', 'bill_no' => 'A-2', 'amount' => $b]], $account !== null ? [['type' => 'account', 'amount' => $account]] : [])]];
check(voucher_validate_bill_details($payment, $directory, $against(100, 30), $pay)['errors'] === [], 'Two bills in one payment, one in part');
check(voucher_validate_bill_details($payment, $directory, $against(80, 30, 20), $pay)['errors'] === [], 'The rest on account');
check(voucher_validate_bill_details($payment, $directory, $against(80, 30), $pay)['errors'] !== [], 'Unplaced amount accepted');
check(voucher_validate_bill_details($payment, $directory, $against(70, 60), $pay)['errors'] !== [], 'Paying more than a bill accepted');
check(voucher_validate_bill_details($payment, $directory, [], $pay)['errors'] !== [], 'Bill-by-bill account must say which bills');
check(voucher_validate_bill_details($payment, $directory, 'tampered', $pay)['errors'] !== [], 'Malformed input accepted');
check(voucher_validate_bill_details($payment, $directory, [3 => ['rows' => [['type' => 'against', 'key' => '55|Q', 'bill_no' => 'Q', 'amount' => 130]]]], $pay)['errors'] !== [], 'Unknown bill accepted');
check(voucher_validate_bill_details($payment, $directory, [], ['draft' => true] + $pay)['errors'] === [], 'An unapproved voucher may be unfinished');
check(voucher_validate_bill_details($payment, $directory, [], ['positions' => [3 => ['bills' => [], 'advance' => 0.0]]] + $pay)['errors'] === [], 'An advance needs no bill');
$loose = [$line(4, 'debit', 130), $line(2, 'credit', 130)];
check(voucher_validate_bill_details($loose, $directory, [], ['positions' => [4 => $positions[3]]] + $pay) === ['details' => [], 'errors' => [], 'warnings' => []], 'Bills are optional on an ordinary party account');
check(voucher_validate_bill_details($loose, $directory, [4 => $against(100, 30)[3]], ['positions' => [4 => $positions[3]]] + $pay)['details'] !== [], 'but can be chosen there');
check(voucher_validate_bill_details($payment, $directory, $against(100, 30) + [999 => $against(1, 1)[3]], $pay)['details'][999] ?? true, 'Unrelated account retained');
check(voucher_validate_bill_details([$line(2, 'debit', 100)], $directory, [], $pay)['errors'] === [], 'Non-bill account requires details');
echo "Voucher bill checks passed.\n";
