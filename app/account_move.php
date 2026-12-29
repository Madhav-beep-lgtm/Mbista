<?php
declare(strict_types=1);

/**
 * Move one account (ledger or subledger) to another place in the chart.
 *
 * Every report reads an account's nature and group as they are now, so a move
 * changes how its old entries are shown, in earlier years too. That is why the
 * edit form keeps those fields locked and this file asks more questions first:
 * account_move_check() says what would change or why the move is refused, and
 * account_move() repeats the same check inside its transaction before saving.
 * No voucher, amount or date is ever touched.
 */

/** Accounts the app finds by a fixed code and posts to by itself. */
const ACCOUNT_BUILT_IN_CODES = '/^(CASH|AR|AP|TAX_PAYABLE|EXCISE_PAYABLE|SERVICE_REVENUE|HOSTING_REVENUE|OPENING_BAL|FINES-PEN|DISC-ALLOWED|(CUST-ADV|INV-|JW-|MTL-).*)$/';

/** Settings that make the app post to an account by itself: table => [columns, words for the user]. */
function account_move_automatic_links(): array
{
    return [
        'accounting_parties' => [['ledger_id', 'payable_ledger_id', 'advance_ledger_id', 'supplier_advance_ledger_id'], 'it belongs to a customer or supplier'],
        'company_ledger_mappings' => [['ledger_id'], 'it is a default account in the company settings'],
        'inventory_ledger_mappings' => [['ledger_id'], 'Inventory or Jewellery posts to it automatically'],
        'inventory_items' => [['ledger_id'], 'a stock item uses it'],
        'asset_ledger_mappings' => [['ledger_id'], 'Fixed Assets posts to it automatically'],
        'fixed_asset_book_links' => [['ledger_id'], 'a fixed asset uses it'],
        'jewellery_karigars' => [['metal_ledger_id'], 'it holds the metal of a goldsmith'],
        'payroll_settings' => [['salary_expense_ledger_id', 'employer_contrib_expense_ledger_id', 'tds_payable_ledger_id', 'sst_payable_ledger_id',
            'retirement_payable_ledger_id', 'salary_payable_ledger_id', 'advance_ledger_id', 'bank_ledger_id'], 'Payroll posts to it automatically'],
        'payroll_components' => [['debit_ledger_id', 'credit_ledger_id', 'employer_expense_ledger_id', 'contribution_payable_ledger_id'], 'a salary item in Payroll posts to it'],
        'hospitality_settings' => [['post_sales_ledger_id', 'post_vat_ledger_id', 'post_discount_ledger_id', 'post_receivable_ledger_id'], 'Hospitality posts to it automatically'],
        'hospitality_sales_ledger_maps' => [['sales_ledger_id', 'receivable_ledger_id', 'discount_ledger_id'], 'Hospitality sales post to it automatically'],
    ];
}

/** Why the app itself needs this account where it is, or null. */
function account_move_automatic_use(int $companyId, array $ledger): ?string
{
    if ((int) ($ledger['is_system'] ?? 0) === 1
        || preg_match(ACCOUNT_BUILT_IN_CODES, (string) ($ledger['legacy_code'] ?? '')) === 1
        || preg_match(ACCOUNT_BUILT_IN_CODES, (string) $ledger['code']) === 1) {
        return 'it is a built-in account of the app';
    }
    foreach (account_move_automatic_links() as $table => [$columns, $words]) {
        if (!table_exists($table)) {
            continue;
        }
        $columns = array_values(array_filter($columns, static fn (string $column): bool => column_exists($table, $column)));
        if ($columns === []) {
            continue;
        }
        $stmt = db()->prepare("SELECT 1 FROM {$table} WHERE company_id = ? AND ? IN (" . implode(', ', $columns) . ') LIMIT 1');
        $stmt->execute([$companyId, (int) $ledger['id']]);
        if ($stmt->fetchColumn()) {
            return $words;
        }
    }
    return null;
}

/** The last date of this company's books that is closed or locked, or null when all is open. */
function account_move_locked_through(int $companyId): ?string
{
    $dates = [];
    $stmt = db()->prepare("SELECT MAX(end_date) FROM fiscal_years WHERE company_id = ? AND status IN ('closed', 'locked')");
    $stmt->execute([$companyId]);
    $dates[] = (string) $stmt->fetchColumn();
    if (table_exists('fiscal_period_locks')) {
        $stmt = db()->prepare('SELECT MAX(locked_through) FROM fiscal_period_locks WHERE company_id = ?');
        $stmt->execute([$companyId]);
        $dates[] = (string) $stmt->fetchColumn();
    }
    $last = max($dates);
    return $last !== '' ? $last : null;
}

/**
 * What moving this account under $parent would do.
 *
 * @param string $parent 'group:12' for a ledger, 'ledger:34' for a subledger
 * @return array{error: ?string, ledger?: array, from?: array, to?: array, children?: array, balance?: float, years?: array, notes?: string[]}
 */
function account_move_check(int $companyId, int $ledgerId, string $parent): array
{
    $refuse = static fn (string $why): array => ['error' => $why];
    $read = db()->prepare('SELECT * FROM ledgers WHERE id = ? AND company_id = ?');
    $read->execute([$ledgerId, $companyId]);
    $ledger = $read->fetch(PDO::FETCH_ASSOC);
    if (!$ledger) {
        return $refuse('Account not found.');
    }
    if ($ledger['status'] !== 'active') {
        return $refuse('This account is not active, so it cannot be moved.');
    }
    if (preg_match('/^(group|ledger):([1-9]\d*)$/D', $parent, $match) !== 1) {
        return $refuse('Choose the new parent.');
    }

    $children = db()->prepare('SELECT * FROM ledgers WHERE parent_ledger_id = ? AND company_id = ? ORDER BY id');
    $children->execute([$ledgerId, $companyId]);
    $children = $children->fetchAll(PDO::FETCH_ASSOC);

    // Where it goes. The nature always comes from the new parent.
    $newParentLedger = null;
    if ($match[1] === 'ledger') {
        $read->execute([(int) $match[2], $companyId]);
        $newParentLedger = $read->fetch(PDO::FETCH_ASSOC);
        if (!$newParentLedger || $newParentLedger['status'] !== 'active' || (int) $newParentLedger['id'] === $ledgerId || !empty($newParentLedger['parent_ledger_id'])) {
            return $refuse('Choose an active parent account.');
        }
        if ($children !== []) {
            return $refuse('This account has subledgers, so it cannot become a subledger itself. Choose a group as the parent.');
        }
    }
    $groupId = $newParentLedger ? (int) $newParentLedger['group_id'] : (int) $match[2];
    $groupStmt = db()->prepare('SELECT * FROM ledger_groups WHERE id = ? AND company_id = ? AND is_active = 1');
    $groupStmt->execute([$groupId, $companyId]);
    $group = $groupStmt->fetch(PDO::FETCH_ASSOC);
    $nature = $group ? ledger_master_nature((string) $group['master_key']) : null;
    if ($nature === null) {
        return $refuse('Choose a parent that has its place in the chart of accounts.');
    }
    if ($newParentLedger) {
        $nature = (string) $newParentLedger['type'];
    }
    $newParentId = $newParentLedger ? (int) $newParentLedger['id'] : null;
    if ((int) $ledger['group_id'] === $groupId && (int) $ledger['parent_ledger_id'] === (int) $newParentId && $ledger['type'] === $nature) {
        return $refuse('The account is already there. Choose a different parent.');
    }

    foreach (array_merge([$ledger], $children) as $account) {
        $use = account_move_automatic_use($companyId, $account);
        if ($use !== null) {
            return $refuse('"' . $account['name'] . '" cannot be moved because ' . $use . '.');
        }
        if ($nature !== 'asset' && !empty($account['is_fixed_asset'])) {
            return $refuse('"' . $account['name'] . '" is marked Fixed Asset, which only an asset account can be. Untick it on the edit page first.');
        }
        if ($nature !== 'asset' && !empty($account['is_cash_equivalent'])) {
            return $refuse('"' . $account['name'] . '" is marked Cash or cash equivalent, which only an asset account can be. Untick it on the edit page first.');
        }
    }

    $ids = array_merge([$ledgerId], array_map(static fn (array $row): int => (int) $row['id'], $children));
    $marks = implode(', ', array_fill(0, count($ids), '?'));
    $opening = 0.0;
    $hasOpening = false;
    foreach (array_merge([$ledger], $children) as $account) {
        $amount = (float) ($account['opening_balance'] ?? 0);
        $hasOpening = $hasOpening || $amount > 0.004;
        $opening += ($account['opening_side'] ?? '') === 'credit' ? -$amount : $amount;
    }
    $toProfit = in_array($nature, ['revenue', 'expense'], true);
    $fromProfit = in_array($ledger['type'], ['revenue', 'expense'], true);
    if ($hasOpening && $toProfit) {
        return $refuse('This account has an opening balance. Income and expense accounts cannot have one, so it cannot be moved there.');
    }

    // Nothing that was closed or locked may read differently afterwards.
    $lockedThrough = account_move_locked_through($companyId);
    if ($lockedThrough !== null) {
        $old = db()->prepare("SELECT 1 FROM voucher_entries e JOIN vouchers v ON v.id = e.voucher_id
            WHERE v.company_id = ? AND v.status = 'posted' AND v.voucher_date <= ? AND e.ledger_id IN ({$marks}) LIMIT 1");
        $old->execute(array_merge([$companyId, $lockedThrough], $ids));
        if ($hasOpening || $old->fetchColumn()) {
            return $refuse('The books are locked up to ' . app_date($lockedThrough) . ', and this account has amounts from that time. Moving it would change those reports. '
                . 'Make a new account in the right place and transfer the balance with a journal voucher instead.');
        }
    }
    if (table_exists('opening_balance_lines') && table_exists('opening_balance_batches')) {
        $fixed = db()->prepare("SELECT 1 FROM opening_balance_lines l JOIN opening_balance_batches b ON b.id = l.batch_id
            WHERE b.company_id = ? AND b.status IN (" . ($toProfit !== $fromProfit ? "'finalized', 'locked'" : "'locked'") . ")
              AND ABS(l.final_opening_debit - l.final_opening_credit) > 0.004 AND l.ledger_id IN ({$marks}) LIMIT 1");
        $fixed->execute(array_merge([$companyId], $ids));
        if ($fixed->fetchColumn()) {
            return $refuse('This account is part of opening balances that are already finalized or locked, so it cannot be moved.');
        }
    }

    $entries = db()->prepare("SELECT COUNT(*) AS entries,
            COALESCE(SUM(CASE WHEN e.entry_type = 'debit' THEN e.amount ELSE 0 END), 0) AS debit,
            COALESCE(SUM(CASE WHEN e.entry_type = 'credit' THEN e.amount ELSE 0 END), 0) AS credit
        FROM voucher_entries e JOIN vouchers v ON v.id = e.voucher_id
        WHERE v.company_id = ? AND v.status = 'posted' AND v.voucher_date BETWEEN ? AND ? AND e.ledger_id IN ({$marks})");
    $entries->execute(array_merge([$companyId, '1000-01-01', '9999-12-31'], $ids));
    $all = $entries->fetch(PDO::FETCH_ASSOC);
    $yearStmt = db()->prepare('SELECT label, start_date, end_date FROM fiscal_years WHERE company_id = ? ORDER BY start_date');
    $yearStmt->execute([$companyId]);
    $years = [];
    foreach ($yearStmt->fetchAll(PDO::FETCH_ASSOC) as $year) {
        $entries->execute(array_merge([$companyId, $year['start_date'], $year['end_date']], $ids));
        $sum = $entries->fetch(PDO::FETCH_ASSOC);
        if ((int) $sum['entries'] > 0) {
            $years[] = ['label' => (string) $year['label'], 'entries' => (int) $sum['entries'], 'debit' => (float) $sum['debit'], 'credit' => (float) $sum['credit']];
        }
    }

    $oldGroupStmt = db()->prepare('SELECT * FROM ledger_groups WHERE id = ? AND company_id = ?');
    $oldGroupStmt->execute([(int) $ledger['group_id'], $companyId]);
    $oldGroup = $oldGroupStmt->fetch(PDO::FETCH_ASSOC) ?: [];
    $oldParent = null;
    if (!empty($ledger['parent_ledger_id'])) {
        $read->execute([(int) $ledger['parent_ledger_id'], $companyId]);
        $oldParent = $read->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    $notes = [];
    if ($toProfit !== $fromProfit) {
        $notes[] = 'Your profit will change in every year listed below, because the account moves between the Balance Sheet and Profit & Loss.';
    } elseif ($ledger['type'] !== $nature) {
        $notes[] = $toProfit ? 'The total profit stays the same. The amount moves between income and expenses in Profit & Loss.'
            : 'Profit does not change. The amount moves to another side of the Balance Sheet.';
    } else {
        $notes[] = 'Profit and totals do not change. The account only appears under another heading.';
    }
    $oldCash = !empty($oldGroup['is_cash_or_bank']);
    $newCash = !empty($group['is_cash_or_bank']);
    if ($oldCash !== $newCash) {
        $notes[] = $newCash ? 'It will count as a cash or bank account, in the Cash & Bank Book and in vouchers.'
            : 'It will no longer count as a cash or bank account, in the Cash & Bank Book and in vouchers.';
    }
    if ($children !== []) {
        $notes[] = count($children) . (count($children) === 1 ? ' subledger moves' : ' subledgers move') . ' with it. The amounts below include all of them.';
    }

    return [
        'error' => null,
        'ledger' => $ledger,
        'from' => ['nature' => (string) $ledger['type'], 'group_id' => (int) $ledger['group_id'], 'parent_ledger_id' => (int) $ledger['parent_ledger_id'],
            'name' => (string) ($oldParent['name'] ?? $oldGroup['name'] ?? 'No group')],
        'to' => ['nature' => $nature, 'group_id' => $groupId, 'parent_ledger_id' => $newParentId, 'master_key' => (string) $group['master_key'],
            'name' => (string) ($newParentLedger['name'] ?? $group['name'])],
        'children' => $children,
        'opening' => round($opening, 2),
        'balance' => round($opening + (float) $all['debit'] - (float) $all['credit'], 2),
        'years' => $years,
        'notes' => $notes,
    ];
}

/** A short stamp of where the account is now, so a move confirmed on an old page is not carried out. */
function account_move_stamp(array $check): string
{
    return implode('-', [$check['from']['nature'], $check['from']['group_id'], $check['from']['parent_ledger_id'], $check['balance'], count($check['children'])]);
}

/**
 * Carry out the move. Returns null when done, or the reason it was refused.
 */
function account_move(int $companyId, int $ledgerId, string $parent, string $stamp, int $actorId): ?string
{
    db()->beginTransaction();
    try {
        // The same lock account creation takes, so two codes can never clash.
        db()->prepare('SELECT id FROM companies WHERE id = ? FOR UPDATE')->execute([$companyId]);
        db()->prepare('SELECT id FROM ledgers WHERE company_id = ? AND (id = ? OR parent_ledger_id = ?) FOR UPDATE')->execute([$companyId, $ledgerId, $ledgerId]);
        $check = account_move_check($companyId, $ledgerId, $parent);
        $error = $check['error'];
        if ($error === null && account_move_stamp($check) !== $stamp) {
            $error = 'The account changed after you opened this page, so nothing was moved. Please look at the new figures and confirm again.';
        }
        if ($error !== null) {
            db()->rollBack();
            return $error;
        }

        $to = $check['to'];
        $place = db()->prepare('UPDATE ledgers SET group_id = ?, parent_ledger_id = ?, type = ? WHERE id = ? AND company_id = ?');
        $place->execute([$to['group_id'], $to['parent_ledger_id'], $to['nature'], $ledgerId, $companyId]);
        foreach ($check['children'] as $child) {
            $place->execute([$to['group_id'], $ledgerId, $to['nature'], (int) $child['id'], $companyId]);
        }
        // New codes that match the new place. The planner keeps every other code as it is.
        $rows = coa_company_code_rows($companyId);
        $codes = coa_code_plan($rows['ledger_groups'], $rows['ledgers'])['ledgers'];
        $setCode = db()->prepare('UPDATE ledgers SET code = ? WHERE id = ? AND company_id = ?');
        foreach (array_merge([$ledgerId], array_map(static fn (array $row): int => (int) $row['id'], $check['children'])) as $id) {
            if (!isset($codes[$id])) {
                throw new InvalidArgumentException('No account code is free in the new place.');
            }
            $setCode->execute([$codes[$id], $id, $companyId]);
        }
        if (table_exists('opening_balance_lines') && table_exists('opening_balance_batches')) {
            db()->prepare("UPDATE opening_balance_lines l JOIN opening_balance_batches b ON b.id = l.batch_id JOIN ledgers a ON a.id = l.ledger_id
                SET l.account_type = a.type, l.master_key = ?
                WHERE b.company_id = ? AND b.status <> 'locked' AND a.company_id = ? AND (a.id = ? OR a.parent_ledger_id = ?)")
                ->execute([$to['master_key'], $companyId, $companyId, $ledgerId, $ledgerId]);
        }
        // As on creation: an account placed among customers or suppliers gets its party.
        sync_party_from_chart_ledger($companyId, $ledgerId, $actorId);
        log_activity('ledger', $ledgerId, 'moved', sprintf('Moved "%s" from %s / %s (%s) to %s / %s (%s). Balance %s %s, %d subledger(s) moved with it.',
            $check['ledger']['name'], $check['from']['nature'], $check['from']['name'], $check['ledger']['code'], $to['nature'], $to['name'], $codes[$ledgerId],
            number_format(abs($check['balance']), 2), $check['balance'] < 0 ? 'Cr' : 'Dr', count($check['children'])), $actorId);
        db()->commit();
        return null;
    } catch (Throwable $exception) {
        if (db()->inTransaction()) {
            db()->rollBack();
        }
        return $exception instanceof InvalidArgumentException ? $exception->getMessage() : 'The account could not be moved. Nothing was changed.';
    }
}
