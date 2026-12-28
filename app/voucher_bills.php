<?php
declare(strict_types=1);

/**
 * Bill-by-bill accounts.
 *
 * A bill is raised by whatever increases a party's balance (a sale to a
 * customer, a purchase from a supplier) and settled by whatever reduces it (a
 * receipt, a payment, a return). What a voucher says about its bills is kept in
 * vouchers.bill_details_json, one list of rows per account:
 *
 *   {"12": {"rows": [
 *      {"type": "new",     "bill_no": "INV-7", "due_date": "2026-10-17", "amount": 75000},
 *      {"type": "against", "key": "481|INV-3", "bill_no": "INV-3", "amount": 500},
 *      {"type": "account", "amount": 250}
 *   ]}}
 *
 * What is still unpaid is always worked out from posted vouchers, never stored,
 * so it cannot drift from the ledger: unpaid bills less advances is the
 * account's own balance.
 *
 * Vouchers without rows (older ones, and those other modules post) still count.
 * One that raises the balance is a bill under its reference or voucher number;
 * one that reduces it goes to the bill its reference names, else to the oldest.
 */

/** +1 when a debit raises this account's bills, -1 when a credit does. */
function voucher_bill_sign(array $ledger): int
{
    $roles = $ledger['roles'] ?? [];

    return !empty($roles['liability']) || !empty($roles['payable']) ? -1 : 1;
}

/**
 * The accounts bills can be chosen on: those marked "Maintain bill by bill",
 * where it is required, and every customer's and supplier's own account.
 */
function voucher_bill_accounts(int $companyId, array $directory): array
{
    $accounts = array_filter($directory, static fn (array $ledger): bool => !empty($ledger['maintain_bill_by_bill']));
    if (table_exists('accounting_parties')) {
        $stmt = db()->prepare('SELECT ledger_id, payable_ledger_id FROM accounting_parties WHERE company_id = :cid');
        $stmt->execute(['cid' => $companyId]);
        foreach ($stmt->fetchAll(PDO::FETCH_NUM) as $ids) {
            foreach ($ids as $id) {
                if (isset($directory[(int) $id])) {
                    $accounts[(int) $id] = $directory[(int) $id];
                }
            }
        }
    }

    return $accounts;
}

/** The accounts the due reports cover: the ones above, and everything filed under trade receivables or payables. */
function voucher_bill_report_accounts(int $companyId, array $directory): array
{
    return voucher_bill_accounts($companyId, $directory)
        + array_filter($directory, static fn (array $ledger): bool => !empty($ledger['roles']['receivable']) || !empty($ledger['roles']['payable']));
}

/** Which column of an aging report a bill falls in. A bill with no due date is not late. */
function voucher_bill_bucket(?int $daysLate): string
{
    return match (true) {
        $daysLate === null || $daysLate <= 0 => 'current',
        $daysLate <= 30 => 'b30',
        $daysLate <= 60 => 'b60',
        $daysLate <= 90 => 'b90',
        default => 'b90plus',
    };
}

/**
 * What is still unpaid on each account, split by how many days it is past due.
 *
 * $to picks the vouchers that count; lateness is never counted past today.
 * Accounts with nothing unpaid, or only an advance, are left out.
 *
 * @return array [1 => customers, -1 => suppliers], each ledger id => figures
 */
function voucher_bill_aging(int $companyId, string $to): array
{
    require_once __DIR__ . '/voucher_types.php';
    $accounts = voucher_bill_report_accounts($companyId, voucher_ledger_directory($companyId));
    uasort($accounts, static fn (array $a, array $b): int => strnatcasecmp((string) $a['name'], (string) $b['name']));
    $on = min($to, date('Y-m-d'));
    $result = [1 => [], -1 => []];
    foreach (voucher_bill_positions($companyId, $accounts, 0, $to) as $id => $position) {
        $line = ['name' => (string) $accounts[$id]['name'], 'code' => (string) $accounts[$id]['code'], 'total' => 0.0, 'current' => 0.0, 'b30' => 0.0,
            'b60' => 0.0, 'b90' => 0.0, 'b90plus' => 0.0, 'late_count' => 0, 'week' => 0.0, 'week_count' => 0];
        foreach ($position['bills'] as $bill) {
            if ($bill['left'] < 0.005) {
                continue;
            }
            $days = voucher_bill_due($bill, $on, 0.0)['days'];
            $line[voucher_bill_bucket($days)] += $bill['left'];
            $line['total'] += $bill['left'];
            $line['late_count'] += $days > 0 ? 1 : 0;
            if ($days !== null && $days <= 0 && $days > -7) { // Falls due within the next seven days.
                $line['week'] += $bill['left'];
                $line['week_count']++;
            }
        }
        if ($line['total'] >= 0.005) {
            $result[voucher_bill_sign($accounts[$id])][$id] = $line;
        }
    }

    return $result;
}

/** The rows a voucher saved for one account; none for the older amount-and-due-date form. */
function voucher_bill_stored_rows(mixed $stored): array
{
    $rows = is_array($stored) && is_array($stored['rows'] ?? null) ? $stored['rows'] : [];

    return array_values(array_filter($rows, 'is_array'));
}

/** The bill a payment row names: the exact one, the only one on that voucher, or that number. */
function voucher_bill_find(array $bills, string $key, string $billNo): ?string
{
    if (isset($bills[$key])) {
        return $key;
    }
    $voucherId = (int) $key;
    if ($voucherId > 0) {
        $same = array_keys(array_filter($bills, static fn (array $bill): bool => $bill['voucher_id'] === $voucherId));
        if (count($same) === 1) {
            return $same[0];
        }
    }
    $match = null;
    foreach ($bills as $candidate => $bill) {
        if ($billNo !== '' && strcasecmp($bill['bill_no'], $billNo) === 0) {
            $match ??= $candidate;
            if ($bill['amount'] - $bill['paid'] > 0.005) {
                return $candidate;
            }
        }
    }

    return $match;
}

/**
 * The bills a payment row reaches, in the order they take the money. Usually
 * one; every bill on the voucher when the row was saved before that voucher's
 * own invoice numbers were known.
 */
function voucher_bill_targets(array $bills, string $key, string $billNo): array
{
    if (isset($bills[$key])) {
        return [$key];
    }
    $voucherId = (int) $key;
    $same = $voucherId > 0 ? array_filter($bills, static fn (array $bill): bool => $bill['voucher_id'] === $voucherId) : [];
    if ($same !== []) {
        $named = array_filter($same, static fn (array $bill): bool => $billNo !== '' && strcasecmp($bill['bill_no'], $billNo) === 0);

        return array_keys($named ?: $same);
    }
    $found = voucher_bill_find($bills, $key, $billNo);
    if ($found !== null) {
        return [$found];
    }

    return $billNo === '' ? [] : array_keys(array_filter($bills, static fn (array $bill): bool => strcasecmp((string) ($bill['ref'] ?? ''), $billNo) === 0));
}

/**
 * How late a bill is on a date, and the interest that would have run on it.
 *
 * The interest is a figure for the report only: simple interest on what is
 * still unpaid, from the due date, at the account's yearly rate. Nothing posts it.
 *
 * @return array{status: string, days: ?int, interest: float} days past due, negative while not yet due
 */
function voucher_bill_due(array $bill, string $on, float $rate): array
{
    if ($bill['left'] < 0.005) {
        return ['status' => 'Paid', 'days' => null, 'interest' => 0.0];
    }
    $due = voucher_bill_date($bill['due_date'] ?? '');
    if ($due === '') {
        return ['status' => 'No due date', 'days' => null, 'interest' => 0.0];
    }
    $days = (int) (new DateTimeImmutable($due))->diff(new DateTimeImmutable($on))->format('%r%a');

    return [
        'status' => $days > 0 ? 'Overdue' : ($days === 0 ? 'Due today' : 'Not due'),
        'days' => $days,
        'interest' => $days > 0 ? round($bill['left'] * $rate / 100 * $days / 365, 2) : 0.0,
    ];
}

/**
 * Every bill of one account, and what is left on each.
 *
 * $movements: one row per voucher in date order - voucher_id, voucher_no, date,
 * due_date, reference_no, net (debit less credit), stored (its saved rows).
 *
 * paid  settled by vouchers that name the bill
 * auto  covered by payments that named none, taken off the oldest bills first
 * left  still unpaid
 */
function voucher_bill_state(int $sign, float $opening, array $movements): array
{
    $bills = [];
    $unmatched = 0.0;
    $raise = static function (int $voucherId, string $billNo, array $row) use (&$bills): void {
        $key = $voucherId . '|' . $billNo;
        if (isset($bills[$key])) {
            $bills[$key]['amount'] = round($bills[$key]['amount'] + $row['amount'], 2);
            return;
        }
        $bills[$key] = ['key' => $key, 'voucher_id' => $voucherId, 'bill_no' => $billNo, 'ref' => '', 'paid' => 0.0, 'auto' => 0.0];
        $bills[$key] = array_merge($bills[$key], $row);
    };
    $opening = round($opening * $sign, 2);
    if ($opening > 0) {
        $raise(0, 'Opening balance', ['date' => '', 'due_date' => '', 'amount' => $opening]);
    } else {
        $unmatched = -$opening;
    }
    foreach ($movements as $move) {
        $amount = round((float) $move['net'] * $sign, 2);
        if ($amount < 0.005) {
            continue;
        }
        $rows = voucher_bill_stored_rows($move['stored'] ?? null);
        $ownNo = trim((string) ($move['reference_no'] ?? '')) ?: (string) $move['voucher_no'];
        if ($rows === [] || abs(array_sum(array_map('floatval', array_column($rows, 'amount'))) - $amount) > 0.005) {
            $rows = [['bill_no' => $ownNo, 'due_date' => (string) ($rows[0]['due_date'] ?? $move['stored']['due_date'] ?? ''), 'amount' => $amount]];
        }
        foreach ($rows as $row) {
            $raise((int) $move['voucher_id'], trim((string) ($row['bill_no'] ?? '')) ?: $ownNo, [
                'ref' => trim((string) ($move['reference_no'] ?? '')),
                'date' => (string) $move['date'],
                'due_date' => (string) ($row['due_date'] ?? '') ?: ((string) ($move['due_date'] ?? '') ?: (string) $move['date']),
                'amount' => round((float) $row['amount'], 2),
            ]);
        }
    }
    foreach ($movements as $move) {
        $amount = round(-(float) $move['net'] * $sign, 2);
        if ($amount < 0.005) {
            continue;
        }
        $rows = voucher_bill_stored_rows($move['stored'] ?? null);
        if ($rows === [] || abs(array_sum(array_map('floatval', array_column($rows, 'amount'))) - $amount) > 0.005) {
            $rows = [['type' => 'against', 'key' => '', 'bill_no' => trim((string) ($move['reference_no'] ?? '')), 'amount' => $amount]];
        }
        foreach ($rows as $row) {
            $part = round((float) ($row['amount'] ?? 0), 2);
            $targets = ($row['type'] ?? '') === 'against'
                ? voucher_bill_targets($bills, (string) ($row['key'] ?? ''), (string) ($row['bill_no'] ?? '')) : [];
            foreach ($targets as $key) {
                $taken = min($part, max(0.0, round($bills[$key]['amount'] - $bills[$key]['paid'], 2)));
                $bills[$key]['paid'] = round($bills[$key]['paid'] + $taken, 2);
                $part = round($part - $taken, 2);
            }
            $unmatched = round($unmatched + $part, 2);
        }
    }
    foreach ($bills as &$bill) {
        $bill['auto'] = min($unmatched, max(0.0, round($bill['amount'] - $bill['paid'], 2)));
        $unmatched = round($unmatched - $bill['auto'], 2);
        $bill['left'] = round($bill['amount'] - $bill['paid'] - $bill['auto'], 2);
    }
    unset($bill);

    return ['bills' => $bills, 'advance' => $unmatched];
}

/**
 * The customer invoices behind each restaurant day sheet voucher.
 *
 * A day sheet posts one voucher for the whole day, but the sheet lists every
 * invoice with its own number, and that is the number the customer pays by.
 *
 * @return array ledger id => voucher id => bill rows
 */
function voucher_bill_day_sheet_rows(int $companyId, array $ids): array
{
    if ($ids === [] || !table_exists('hospitality_sales_invoice_lines')) {
        return [];
    }
    $marks = implode(',', array_fill(0, count($ids), '?'));
    $stmt = db()->prepare("SELECT ledger_id, voucher_id, invoice_no, SUM(total_amount) AS amount
        FROM hospitality_sales_invoice_lines
        WHERE company_id = ? AND ledger_id IN ({$marks}) AND voucher_id IS NOT NULL
        GROUP BY ledger_id, voucher_id, invoice_no ORDER BY MIN(id)");
    $stmt->execute(array_merge([$companyId], $ids));
    $rows = [];
    $unusable = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $line) {
        $ledgerId = (int) $line['ledger_id'];
        $voucherId = (int) $line['voucher_id'];
        $amount = round((float) $line['amount'], 2);
        if ($amount < 0) {
            $unusable[] = [$ledgerId, $voucherId]; // A return on the sheet: keep that day as one bill.
        } elseif ($amount > 0) {
            $rows[$ledgerId][$voucherId][] = ['type' => 'new', 'bill_no' => trim((string) $line['invoice_no']), 'due_date' => '', 'amount' => $amount];
        }
    }
    foreach ($unusable as [$ledgerId, $voucherId]) {
        unset($rows[$ledgerId][$voucherId]);
    }

    return $rows;
}

/**
 * voucher_bill_state() for real accounts, from posted vouchers.
 *
 * @param array $accounts ledger id => voucher_ledger_directory() row
 * @return array ledger id => ['bills' => ..., 'advance' => float]
 */
function voucher_bill_positions(int $companyId, array $accounts, int $excludeVoucherId = 0, string $asOf = ''): array
{
    $ids = array_map('intval', array_keys($accounts));
    if ($ids === []) {
        return [];
    }
    $marks = implode(',', array_fill(0, count($ids), '?'));
    $due = column_exists('vouchers', 'due_date') ? 'v.due_date' : 'NULL';
    // An invoice posted by the invoicing screens keeps its due date on the invoice.
    if (table_exists('task_invoices') && column_exists('task_invoices', 'due_on') && column_exists('vouchers', 'source_type') && column_exists('vouchers', 'source_id')) {
        $due = "COALESCE({$due}, (SELECT ti.due_on FROM task_invoices ti WHERE v.source_type = 'task_invoice' AND ti.id = v.source_id AND ti.company_id = v.company_id))";
    }
    $details = column_exists('vouchers', 'bill_details_json') ? 'v.bill_details_json' : 'NULL';
    $sql = "SELECT v.id, v.voucher_no, v.reference_no, COALESCE(v.voucher_date, DATE(v.posted_at)) AS bill_date, {$due} AS due_date,
            {$details} AS details, m.ledger_id, m.net
        FROM (SELECT e.voucher_id, e.ledger_id, SUM(CASE WHEN e.entry_type = 'debit' THEN e.amount ELSE -e.amount END) AS net
              FROM voucher_entries e WHERE e.ledger_id IN ({$marks}) GROUP BY e.voucher_id, e.ledger_id) m
        INNER JOIN vouchers v ON v.id = m.voucher_id
        WHERE v.company_id = ? AND v.status = 'posted' AND v.id <> ?" . ($asOf !== '' ? ' AND COALESCE(v.voucher_date, DATE(v.posted_at)) <= ?' : '') . '
        ORDER BY bill_date, v.id';
    $stmt = db()->prepare($sql);
    $stmt->execute(array_merge($ids, [$companyId, $excludeVoucherId], $asOf !== '' ? [$asOf] : []));
    $movements = [];
    $decoded = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $voucherId = (int) $row['id'];
        $decoded[$voucherId] ??= json_decode((string) ($row['details'] ?? ''), true) ?: [];
        $movements[(int) $row['ledger_id']][] = [
            'voucher_id' => $voucherId, 'voucher_no' => (string) $row['voucher_no'], 'reference_no' => (string) $row['reference_no'],
            'date' => (string) $row['bill_date'], 'due_date' => (string) $row['due_date'], 'net' => (float) $row['net'],
            'stored' => $decoded[$voucherId][(int) $row['ledger_id']] ?? null,
        ];
    }
    foreach (voucher_bill_day_sheet_rows($companyId, $ids) as $ledgerId => $vouchers) {
        foreach ($movements[$ledgerId] ?? [] as $index => $move) {
            if ($move['net'] > 0 && voucher_bill_stored_rows($move['stored']) === [] && isset($vouchers[$move['voucher_id']])) {
                $movements[$ledgerId][$index]['stored'] = ['rows' => $vouchers[$move['voucher_id']]];
            }
        }
    }
    $openings = [];
    if (column_exists('ledgers', 'opening_balance') && column_exists('ledgers', 'opening_side')) {
        $stmt = db()->prepare("SELECT id, opening_balance, opening_side FROM ledgers WHERE id IN ({$marks})");
        $stmt->execute($ids);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $openings[(int) $row['id']] = (float) $row['opening_balance'] * ((string) $row['opening_side'] === 'credit' ? -1 : 1);
        }
    }
    $positions = [];
    foreach ($accounts as $id => $ledger) {
        $positions[(int) $id] = voucher_bill_state(voucher_bill_sign($ledger), $openings[(int) $id] ?? 0.0, $movements[(int) $id] ?? []);
    }

    return $positions;
}

function voucher_bill_date(mixed $value): string
{
    $value = is_string($value) ? $value : '';
    $date = preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) ? DateTimeImmutable::createFromFormat('!Y-m-d', $value) : false;

    return $date && $date->format('Y-m-d') === $value ? $value : '';
}

/**
 * Check what a voucher says about its bills, and return it in the stored form.
 *
 * $context: type (voucher type), reference_no, date, due_date, positions (from
 * voucher_bill_positions()) and draft. A draft keeps what was typed and is
 * checked when it is approved.
 *
 * @return array{details: array, errors: array, warnings: array}
 */
function voucher_validate_bill_details(array $entries, array $directory, mixed $input, array $context = []): array
{
    $type = (string) ($context['type'] ?? 'journal');
    $positions = (array) ($context['positions'] ?? []);
    $voucherDate = (string) ($context['date'] ?? '');
    $nets = [];
    foreach ($entries as $entry) {
        $id = (int) $entry['ledger_id'];
        $nets[$id] = ($nets[$id] ?? 0) + (($entry['entry_type'] ?? 'debit') === 'credit' ? -1 : 1) * (float) $entry['amount'];
    }
    $details = [];
    $errors = [];
    $warnings = [];
    foreach ($nets as $id => $net) {
        $required = !empty($directory[$id]['maintain_bill_by_bill']);
        $typed = is_array($input) ? voucher_bill_stored_rows($input[$id] ?? null) : [];
        if (!isset($directory[$id]) || (!$required && ($typed === [] || !isset($positions[$id])))) {
            continue;
        }
        $signed = round($net * voucher_bill_sign($directory[$id]), 2);
        $total = abs($signed);
        if ($total < 0.005) {
            continue;
        }
        $name = (string) $directory[$id]['name'];
        $bills = (array) ($positions[$id]['bills'] ?? []);
        $rows = [];
        foreach ($typed as $row) {
            $amount = is_scalar($row['amount'] ?? null) && is_numeric($row['amount']) ? (float) $row['amount'] : 0.0;
            $rows[] = [
                'type' => (string) (is_scalar($row['type'] ?? null) ? $row['type'] : ''),
                'key' => is_scalar($row['key'] ?? null) ? (string) $row['key'] : '',
                'bill_no' => mb_substr(trim(is_scalar($row['bill_no'] ?? null) ? (string) $row['bill_no'] : ''), 0, 120),
                'due_date' => voucher_bill_date($row['due_date'] ?? ''),
                'amount' => is_finite($amount) ? round($amount, 2) : 0.0,
                'blank' => !isset($row['amount']) || $row['amount'] === '',
            ];
        }
        $clean = [];
        if ($signed > 0) {
            // This voucher raises the balance: it carries the bill itself.
            $rows = array_values(array_filter($rows, static fn (array $row): bool => $row['type'] === 'new'));
            if ($rows === []) {
                $rows = [['bill_no' => $type === 'sales' ? '' : mb_substr(trim((string) ($context['reference_no'] ?? '')), 0, 120), 'due_date' => '', 'amount' => 0.0, 'blank' => true]];
            }
            $seen = [];
            foreach ($rows as $row) {
                if ($row['blank'] && count($rows) === 1) {
                    $row['amount'] = $total;
                }
                // Our own sales voucher number is the bill number; a supplier's is not ours to invent.
                if ($row['bill_no'] === '' && (count($rows) > 1 || in_array($type, ['purchase', 'journal'], true))) {
                    $errors[] = 'Enter the bill number for ' . $name . '.';
                }
                if ($row['amount'] <= 0) {
                    $errors[] = 'Enter an amount for every bill of ' . $name . '.';
                }
                $number = mb_strtolower($row['bill_no']);
                if ($number !== '' && isset($seen[$number])) {
                    $errors[] = 'Bill ' . $row['bill_no'] . ' of ' . $name . ' is entered twice.';
                }
                $seen[$number] = true;
                foreach ($bills as $bill) {
                    if ($number !== '' && mb_strtolower($bill['bill_no']) === $number) {
                        $warnings[] = 'Bill ' . $row['bill_no'] . ' of ' . $name . ' was already entered on ' . $bill['date'] . '. Check that it is not the same bill twice.';
                        break;
                    }
                }
                $clean[] = ['type' => 'new', 'bill_no' => $row['bill_no'],
                    'due_date' => $row['due_date'] ?: (voucher_bill_date($context['due_date'] ?? '') ?: $voucherDate), 'amount' => $row['amount']];
            }
        } else {
            // It reduces the balance: say which bills it settles.
            $onAccount = 0.0;
            foreach ($rows as $row) {
                if ($row['type'] === 'account') {
                    if ($row['amount'] < 0) {
                        $errors[] = 'The on account amount for ' . $name . ' cannot be negative.';
                    }
                    $onAccount += $row['amount'];
                    continue;
                }
                if ($row['type'] !== 'against' || ($row['blank'] && $row['key'] === '')) {
                    continue;
                }
                $key = voucher_bill_find($bills, $row['key'], $row['bill_no']);
                if ($key === null) {
                    $errors[] = 'Bill ' . $row['bill_no'] . ' was not found for ' . $name . '. Choose the bills again.';
                    continue;
                }
                $room = round($bills[$key]['amount'] - $bills[$key]['paid'], 2);
                if (isset($clean[$key])) {
                    $errors[] = 'Bill ' . $bills[$key]['bill_no'] . ' of ' . $name . ' is chosen twice.';
                } elseif ($row['amount'] <= 0) {
                    $errors[] = 'Enter how much of bill ' . $bills[$key]['bill_no'] . ' is being settled.';
                } elseif ($row['amount'] - $room > 0.005) {
                    $errors[] = 'Only ' . number_format($room, 2) . ' is unpaid on bill ' . $bills[$key]['bill_no'] . ' of ' . $name . ', not ' . number_format($row['amount'], 2) . '.';
                }
                $clean[$key] = ['type' => 'against', 'key' => $key, 'bill_no' => $bills[$key]['bill_no'], 'amount' => $row['amount']];
            }
            $clean = array_values($clean);
            if (round($onAccount, 2) > 0) {
                $clean[] = ['type' => 'account', 'amount' => round($onAccount, 2)];
            }
            if ($clean === []) {
                $unpaid = array_filter($bills, static fn (array $bill): bool => $bill['left'] > 0.005);
                if ($unpaid !== [] && in_array($type, ['payment', 'receipt', 'journal'], true)) {
                    $errors[] = 'Choose which bills of ' . $name . ' this voucher settles, or put the amount on account.';
                }
                continue; // Nothing to match it to: it is an advance.
            }
        }
        $sum = round(array_sum(array_column($clean, 'amount')), 2);
        if (abs($sum - $total) > 0.005) {
            $errors[] = 'The bills for ' . $name . ' come to ' . number_format($sum, 2) . ' but the voucher has ' . number_format($total, 2) . '.';
        }
        $details[$id] = ['rows' => $clean];
    }

    return ['details' => $details, 'errors' => empty($context['draft']) ? $errors : [], 'warnings' => empty($context['draft']) ? array_values(array_unique($warnings)) : []];
}

/**
 * Last check before a saved voucher is posted: since it was typed, another
 * payment may have settled the same bill. Vouchers that name no bills pass.
 */
function voucher_bills_guard(int $voucherId, int $companyId): void
{
    if (!column_exists('vouchers', 'bill_details_json')) {
        return;
    }
    require_once __DIR__ . '/voucher_types.php';
    $stmt = db()->prepare('SELECT voucher_type, voucher_date, reference_no, bill_details_json FROM vouchers WHERE id = ? AND company_id = ?');
    $stmt->execute([$voucherId, $companyId]);
    $voucher = $stmt->fetch(PDO::FETCH_ASSOC);
    $stored = json_decode((string) ($voucher['bill_details_json'] ?? ''), true) ?: [];
    $named = array_filter($stored, static fn (mixed $detail): bool => voucher_bill_stored_rows($detail) !== []);
    if (!$voucher || $named === []) {
        return;
    }
    $stmt = db()->prepare('SELECT ledger_id, entry_type, amount FROM voucher_entries WHERE voucher_id = ?');
    $stmt->execute([$voucherId]);
    $entries = array_filter($stmt->fetchAll(PDO::FETCH_ASSOC), static fn (array $entry): bool => isset($named[(int) $entry['ledger_id']]));
    $directory = array_intersect_key(voucher_ledger_directory($companyId), $named);
    $result = voucher_validate_bill_details($entries, $directory, $named, [
        'type' => (string) $voucher['voucher_type'], 'reference_no' => (string) $voucher['reference_no'], 'date' => (string) $voucher['voucher_date'],
        'positions' => voucher_bill_positions($companyId, $directory, $voucherId),
    ]);
    if ($result['errors'] !== []) {
        throw new RuntimeException(implode(' ', $result['errors']));
    }
}
