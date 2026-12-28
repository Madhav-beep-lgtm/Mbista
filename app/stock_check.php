<?php
declare(strict_types=1);

require_once __DIR__ . '/voucher_stock.php';
require_once __DIR__ . '/inventory_units.php';

/**
 * Stock check: finding quantities that were typed in the wrong unit, and
 * putting them right without touching the money.
 *
 * Eight kilos entered as eight grams costs a thousand times the usual price per
 * gram. The bill, the supplier and the ledgers are correct; only the quantity
 * on the shelf is not. So the correction changes the quantity on the voucher
 * line, lets the stock engine record the movement again, and leaves every debit
 * and credit exactly where it was.
 */

/** How far from the usual rate a line has to be before it is worth asking. */
const STOCK_CHECK_ODD_RATE = 10.0;

/**
 * What one stock unit of each item normally costs or sells for: the rate on the
 * item, or failing that the middle one of the rates it has actually had.
 */
function stock_check_usual_rate(float $itemRate, array $rates): float
{
    if ($itemRate > 0) {
        return $itemRate;
    }
    $rates = array_values(array_filter($rates, static fn (float $rate): bool => $rate > 0));
    if (count($rates) < 3) {
        return 0.0; // two rates that disagree do not say which one is wrong
    }
    sort($rates);

    return $rates[intdiv(count($rates), 2)];
}

/**
 * The unit that would bring the line back to the usual rate, or null.
 *
 * @param array $options inv_line_units() of the item
 */
function stock_check_suggest_unit(float $amount, float $typedQty, float $usual, array $options): ?array
{
    $best = null;
    $bestDistance = log(3.0);
    foreach ($options as $option) {
        $quantity = $typedQty * (float) $option['factor'];
        if ($quantity <= 0 || $usual <= 0 || $amount <= 0) {
            continue;
        }
        $distance = abs(log($amount / $quantity / $usual));
        if ($distance < $bestDistance) {
            $bestDistance = $distance;
            $best = $option;
        }
    }

    return $best;
}

/** Posted voucher lines whose rate is nowhere near the item's usual one. */
function stock_check_unit_suspects(int $companyId): array
{
    if (!voucher_stock_ready()) {
        return [];
    }
    $hasUnits = column_exists('voucher_entries', 'unit_qty');
    $stmt = db()->prepare("SELECT e.id, e.voucher_id, e.item_id, e.quantity, e.amount"
        . ($hasUnits ? ', e.unit_name, e.unit_qty' : ", NULL AS unit_name, NULL AS unit_qty") . ",
            v.voucher_no, v.voucher_type, v.voucher_date, v.reference_no,
            i.sku, i.name, i.unit, i.unit_id, i.purchase_rate, i.sales_rate
        FROM voucher_entries e
        INNER JOIN vouchers v ON v.id = e.voucher_id
        INNER JOIN inventory_items i ON i.id = e.item_id AND i.company_id = v.company_id
        WHERE v.company_id = ? AND v.status = 'posted' AND e.quantity > 0 AND e.amount > 0
          AND v.voucher_type IN ('purchase', 'debit_note', 'sales', 'credit_note')
          AND EXISTS (SELECT 1 FROM inventory_transactions t WHERE t.source_voucher_id = v.id AND t.item_id = e.item_id)
        ORDER BY v.voucher_date, e.id");
    $stmt->execute([$companyId]);
    $lines = array_map(static fn (array $line): array => $line + ['movement_id' => 0], $stmt->fetchAll(PDO::FETCH_ASSOC));
    // Bills from the earlier purchase screen: the quantity is on the stock
    // movement, and the voucher line carries only the money.
    $older = db()->prepare("SELECT 0 AS id, t.id AS movement_id, t.voucher_id, t.item_id, t.qty_in + t.qty_out AS quantity, t.amount,
            NULL AS unit_name, NULL AS unit_qty, v.voucher_no,
            CASE WHEN t.transaction_type = 'purchase_return' THEN 'debit_note' ELSE 'purchase' END AS voucher_type,
            t.transaction_date AS voucher_date, v.reference_no,
            i.sku, i.name, i.unit, i.unit_id, i.purchase_rate, i.sales_rate
        FROM inventory_transactions t
        INNER JOIN vouchers v ON v.id = t.voucher_id AND v.source_type = 'inventory_movement'
        INNER JOIN inventory_items i ON i.id = t.item_id
        WHERE t.company_id = ? AND t.source_voucher_id IS NULL AND t.transaction_type IN ('purchase', 'purchase_return')
          AND t.qty_in + t.qty_out > 0 AND t.amount > 0"
        . (column_exists('inventory_transactions', 'jewellery_stock_txn_id') ? ' AND t.jewellery_stock_txn_id IS NULL' : '') . '
        ORDER BY t.transaction_date, t.id');
    $older->execute([$companyId]);
    $lines = array_merge($lines, $older->fetchAll(PDO::FETCH_ASSOC));
    usort($lines, static fn (array $a, array $b): int => strcmp((string) $a['voucher_date'], (string) $b['voucher_date']));
    $side = static fn (array $line): string => in_array($line['voucher_type'], ['purchase', 'debit_note'], true) ? 'purchase' : 'sales';
    $rates = [];
    foreach ($lines as $line) {
        $rates[$line['item_id'] . ':' . $side($line)][] = (float) $line['amount'] / (float) $line['quantity'];
    }
    $units = inv_units_list($companyId);
    $suspects = [];
    foreach ($lines as $line) {
        $usual = stock_check_usual_rate((float) $line[$side($line) . '_rate'], $rates[$line['item_id'] . ':' . $side($line)]);
        $each = (float) $line['amount'] / (float) $line['quantity'];
        if ($usual <= 0 || ($each / $usual < STOCK_CHECK_ODD_RATE && $each / $usual > 1 / STOCK_CHECK_ODD_RATE)) {
            continue;
        }
        $typedQty = (float) ($line['unit_qty'] ?? 0) > 0 ? (float) $line['unit_qty'] : (float) $line['quantity'];
        $options = inv_line_units($line, $units);
        $suspects[] = $line + [
            'usual' => $usual,
            'each' => $each,
            'typed_qty' => $typedQty,
            'typed_unit' => (float) ($line['unit_qty'] ?? 0) > 0 ? (string) $line['unit_name'] : (string) $line['unit'],
            'options' => $options,
            'suggest' => stock_check_suggest_unit((float) $line['amount'], $typedQty, $usual, $options),
        ];
    }

    return $suspects;
}

/** Purchases whose stock value is not the value on the bill, item by item. */
function stock_check_value_differences(int $companyId): array
{
    if (!voucher_stock_ready()) {
        return [];
    }
    $stmt = db()->prepare("SELECT s.voucher_id, s.item_id, s.stock_value, b.bill_value, v.voucher_no, v.voucher_date, v.voucher_type, i.sku, i.name
        FROM (SELECT source_voucher_id AS voucher_id, item_id, SUM(ROUND((qty_in + qty_out) * rate, 2)) AS stock_value
                FROM inventory_transactions
                WHERE company_id = ? AND source_voucher_id IS NOT NULL AND transaction_type = 'purchase'
                GROUP BY source_voucher_id, item_id) s
        INNER JOIN (SELECT voucher_id, item_id, SUM(amount) AS bill_value FROM voucher_entries
                WHERE item_id IS NOT NULL AND quantity > 0 GROUP BY voucher_id, item_id) b
            ON b.voucher_id = s.voucher_id AND b.item_id = s.item_id
        INNER JOIN vouchers v ON v.id = s.voucher_id AND v.company_id = ? AND v.status = 'posted'
        INNER JOIN inventory_items i ON i.id = s.item_id
        WHERE ABS(s.stock_value - b.bill_value) >= 0.05
        ORDER BY v.voucher_date, v.id");
    $stmt->execute([$companyId, $companyId]);

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Purchases that reached the ledgers twice.
 *
 * The purchase voucher debits stock by itself. "Reconcile now" used to miss that
 * and post a second entry for the same goods; this finds those entries.
 */
function stock_check_double_entries(int $companyId, int $voucherId = 0): array
{
    if (!voucher_stock_ready()) {
        return [];
    }
    $stmt = db()->prepare("SELECT v.id AS voucher_id, v.voucher_no, v.voucher_date, COUNT(DISTINCT d.id) AS entries,
            GROUP_CONCAT(DISTINCT d.voucher_no ORDER BY d.id SEPARATOR ', ') AS entry_nos, SUM(d.total_amount) AS amount
        FROM inventory_transactions t
        INNER JOIN vouchers v ON v.id = t.source_voucher_id AND v.status = 'posted'
        INNER JOIN vouchers d ON d.id = t.voucher_id AND d.source_type = 'inventory_movement' AND d.id <> v.id
        WHERE t.company_id = ? AND t.transaction_type IN ('purchase', 'purchase_return')" . ($voucherId > 0 ? ' AND v.id = ?' : '') . '
        GROUP BY v.id ORDER BY v.voucher_date, v.id');
    $stmt->execute($voucherId > 0 ? [$companyId, $voucherId] : [$companyId]);

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/** Take the second entry out; the purchase voucher itself is not touched. */
function stock_check_remove_double(int $companyId, int $voucherId, int $userId): string
{
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $voucher = stock_check_open_voucher($companyId, $voucherId);
        $double = stock_check_double_entries($companyId, $voucherId)[0] ?? null;
        if (!$double) {
            throw new RuntimeException('This purchase has no second entry.');
        }
        stock_check_record_again($companyId, $voucher, $userId);
        $text = 'Second entry ' . $double['entry_nos'] . ' (' . number_format((float) $double['amount'], 2) . ') for ' . $voucher['voucher_no'] . ' removed. The purchase itself is unchanged.';
        log_activity('voucher', $voucherId, 'updated', $text, $userId);
        security_event('stock_double_entry_removed', 'success', $text, $companyId, $userId);
        $pdo->commit();

        return $text;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }
}

/** Items that have gone below nothing. */
function stock_check_negative_items(int $companyId): array
{
    $stmt = db()->prepare('SELECT i.id, i.sku, i.name, i.unit, i.opening_qty + COALESCE(SUM(t.qty_in - t.qty_out), 0) AS on_hand
        FROM inventory_items i LEFT JOIN inventory_transactions t ON t.item_id = i.id
        WHERE i.company_id = ? GROUP BY i.id HAVING on_hand < -0.0005 ORDER BY i.name');
    $stmt->execute([$companyId]);

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/** The posted voucher behind a correction, locked, or an exception saying why not. */
function stock_check_open_voucher(int $companyId, int $voucherId): array
{
    $stmt = db()->prepare("SELECT * FROM vouchers WHERE id = ? AND company_id = ? AND status = 'posted' FOR UPDATE");
    $stmt->execute([$voucherId, $companyId]);
    $voucher = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$voucher || voucher_stock_movement_type((string) $voucher['voucher_type']) === null) {
        throw new RuntimeException('Posted stock voucher not found for this company.');
    }
    $moved = db()->prepare('SELECT COUNT(*) FROM inventory_transactions WHERE company_id = ? AND source_voucher_id = ?');
    $moved->execute([$companyId, $voucherId]);
    if ((int) $moved->fetchColumn() === 0) {
        throw new RuntimeException('This voucher has no stock movement of its own to correct.');
    }
    // Locked periods, closed years and issued invoices refuse here exactly as
    // they refuse an edit.
    $blocker = voucher_mutation_blocker($voucher);
    if ($blocker !== null) {
        throw new RuntimeException($blocker);
    }

    return $voucher;
}

/**
 * Say which unit a posted line was really in.
 *
 * Returns what changed. The ledger amounts are compared before and after inside
 * the same transaction, so a correction that moved money cannot be saved.
 */
function stock_check_correct_unit(int $companyId, int $entryId, string $unitName, int $userId): array
{
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $entryStmt = $pdo->prepare('SELECT e.*, i.name, i.unit, i.unit_id, i.allow_negative_stock FROM voucher_entries e
            INNER JOIN vouchers v ON v.id = e.voucher_id INNER JOIN inventory_items i ON i.id = e.item_id AND i.company_id = v.company_id
            WHERE e.id = ? AND v.company_id = ? AND e.quantity > 0');
        $entryStmt->execute([$entryId, $companyId]);
        $entry = $entryStmt->fetch(PDO::FETCH_ASSOC);
        if (!$entry) {
            throw new RuntimeException('Voucher line not found for this company.');
        }
        $voucher = stock_check_open_voucher($companyId, (int) $entry['voucher_id']);
        if (stock_check_double_entries($companyId, (int) $voucher['id']) !== []) {
            throw new RuntimeException($voucher['voucher_no'] . ' was posted twice. Remove the second entry first.');
        }
        $unit = inv_line_unit_pick($entry, inv_units_list($companyId), $unitName);
        if (!$unit) {
            throw new RuntimeException($entry['name'] . ' cannot be counted in that unit.');
        }
        $typedQty = (float) ($entry['unit_qty'] ?? 0) > 0 ? (float) $entry['unit_qty'] : (float) $entry['quantity'];
        $before = (float) $entry['quantity'];
        $after = round($typedQty * (float) $unit['factor'], 3);
        if ($after <= 0 || abs($after - $before) < 0.0005) {
            throw new RuntimeException('That unit leaves the quantity as it is. Choose the unit on the supplier\'s bill.');
        }
        $movementType = (string) voucher_stock_movement_type((string) $voucher['voucher_type']);
        $incoming = voucher_stock_direction($movementType) === 'in';
        $item = voucher_stock_item($companyId, (int) $entry['item_id']);
        $onHandAfter = (float) $item['on_hand'] + ($incoming ? $after - $before : $before - $after);
        if ($onHandAfter < -0.0005 && (int) $item['allow_negative_stock'] !== 1) {
            throw new RuntimeException('This would leave ' . $entry['name'] . ' at ' . inv_qty_text($onHandAfter) . ' ' . $entry['unit'] . '. Check the other vouchers for this item first.');
        }

        $ledgerSum = static function (int $voucherId) use ($pdo): string {
            $stmt = $pdo->prepare("SELECT GROUP_CONCAT(CONCAT(id, ':', ledger_id, ':', entry_type, ':', amount) ORDER BY id) FROM voucher_entries WHERE voucher_id = ?");
            $stmt->execute([$voucherId]);
            return (string) $stmt->fetchColumn();
        };
        $moneyBefore = $ledgerSum((int) $voucher['id']);

        $converted = (float) $unit['factor'] !== 1.0;
        $memo = (string) ($entry['memo'] ?? '');
        $cut = strrpos($memo, ' — ');
        $memo = mb_substr(($cut !== false ? substr($memo, 0, $cut) : ($memo !== '' ? $memo : (string) $entry['name']))
            . ' — ' . inv_qty_text($typedQty) . ' ' . $unit['name'] . ' × ' . inv_rate_text((float) $entry['amount'] / $typedQty), 0, 255);
        $pdo->prepare('UPDATE voucher_entries SET quantity = ?, unit_name = ?, unit_qty = ?, memo = ? WHERE id = ?')
            ->execute([$after, $converted ? $unit['name'] : null, $converted ? $typedQty : null, $memo, $entryId]);

        $notes = stock_check_record_again($companyId, $voucher, $userId);
        if ($ledgerSum((int) $voucher['id']) !== $moneyBefore) {
            throw new RuntimeException('The correction would have changed the ledger amounts, so nothing was saved.');
        }
        $text = $entry['name'] . ' on ' . $voucher['voucher_no'] . ': ' . inv_qty_text($before) . ' ' . $entry['unit'] . ' corrected to '
            . inv_qty_text($after) . ' ' . $entry['unit'] . ($converted ? ' (' . inv_qty_text($typedQty) . ' ' . $unit['name'] . ')' : '') . '. Ledger amounts unchanged.';
        log_activity('voucher', (int) $voucher['id'], 'updated', 'Unit corrected. ' . $text, $userId);
        security_event('stock_unit_corrected', 'success', $text, $companyId, $userId);

        // Later sales were costed at the average of the day they were posted.
        $later = stock_check_later_issues($companyId, (int) $entry['item_id'], (string) $voucher['voucher_date'], (int) $voucher['id']);
        $pdo->commit();

        return ['message' => $text, 'notes' => $notes, 'later' => $later];
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }
}

/**
 * The same correction for a bill from the earlier purchase screen, where the
 * quantity lives on the stock movement alone. No voucher line is written to.
 */
function stock_check_correct_movement(int $companyId, int $movementId, string $unitName, int $userId): array
{
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare("SELECT t.*, i.name, i.unit, i.unit_id, v.voucher_no FROM inventory_transactions t
            INNER JOIN inventory_items i ON i.id = t.item_id AND i.company_id = t.company_id
            INNER JOIN vouchers v ON v.id = t.voucher_id AND v.source_type = 'inventory_movement'
            WHERE t.id = ? AND t.company_id = ? AND t.source_voucher_id IS NULL AND t.transaction_type IN ('purchase', 'purchase_return') FOR UPDATE");
        $stmt->execute([$movementId, $companyId]);
        $movement = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$movement) {
            throw new RuntimeException('Purchase movement not found for this company.');
        }
        $date = (string) $movement['transaction_date'];
        $year = fiscal_year_for_date($companyId, $date);
        $blocker = $year ? fiscal_year_posting_blocker($year, $date) : 'No fiscal year covers ' . $date . '.';
        if ($blocker !== null) {
            throw new RuntimeException($blocker);
        }
        $unit = inv_line_unit_pick($movement, inv_units_list($companyId), $unitName);
        if (!$unit) {
            throw new RuntimeException($movement['name'] . ' cannot be counted in that unit.');
        }
        $incoming = (float) $movement['qty_in'] > 0;
        $before = (float) $movement['qty_in'] + (float) $movement['qty_out'];
        $after = round($before * (float) $unit['factor'], 3);
        if ($after <= 0 || abs($after - $before) < 0.0005) {
            throw new RuntimeException('That unit leaves the quantity as it is. Choose the unit on the supplier\'s bill.');
        }
        $item = voucher_stock_item($companyId, (int) $movement['item_id']);
        $onHandAfter = (float) $item['on_hand'] + ($incoming ? $after - $before : $before - $after);
        if ($onHandAfter < -0.0005 && (int) $item['allow_negative_stock'] !== 1) {
            throw new RuntimeException('This would leave ' . $movement['name'] . ' at ' . inv_qty_text($onHandAfter) . ' ' . $movement['unit'] . '. Check the other vouchers for this item first.');
        }
        $typed = inv_qty_text($before) . ' ' . $unit['name'];
        $pdo->prepare('UPDATE inventory_transactions SET qty_in = ?, qty_out = ?, rate = ?, notes = ? WHERE id = ? AND company_id = ?')
            ->execute([$incoming ? $after : 0, $incoming ? 0 : $after, round((float) $movement['amount'] / $after, 6),
                mb_substr(trim((string) $movement['notes'] . ' [' . $typed . ']'), 0, 255), $movementId, $companyId]);
        inv_rebuild_item($companyId, (int) $movement['item_id']);

        $text = $movement['name'] . ' on ' . $movement['voucher_no'] . ': ' . inv_qty_text($before) . ' ' . $movement['unit'] . ' corrected to '
            . inv_qty_text($after) . ' ' . $movement['unit'] . ' (' . $typed . '). Ledger amounts unchanged.';
        log_activity('voucher', (int) $movement['voucher_id'], 'updated', 'Unit corrected. ' . $text, $userId);
        security_event('stock_unit_corrected', 'success', $text, $companyId, $userId);
        $later = stock_check_later_issues($companyId, (int) $movement['item_id'], $date, 0);
        $pdo->commit();

        return ['message' => $text, 'notes' => [], 'later' => $later];
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }
}

/** Issues after a purchase that were already costed and posted at the old average. */
function stock_check_later_issues(int $companyId, int $itemId, string $date, int $exceptVoucherId): int
{
    $stmt = db()->prepare('SELECT COUNT(*) FROM inventory_transactions WHERE company_id = ? AND item_id = ? AND qty_out > 0
        AND transaction_date >= ? AND COALESCE(source_voucher_id, 0) <> ? AND voucher_id IS NOT NULL');
    $stmt->execute([$companyId, $itemId, $date, $exceptVoucherId]);

    return (int) $stmt->fetchColumn();
}

/** Record a purchase's stock again so that it is worth exactly what the bill says. */
function stock_check_match_value(int $companyId, int $voucherId, int $userId): string
{
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $voucher = stock_check_open_voucher($companyId, $voucherId);
        if ((string) $voucher['voucher_type'] !== 'purchase') {
            throw new RuntimeException('Only purchases are matched to their bill here.');
        }
        if (stock_check_double_entries($companyId, (int) $voucher['id']) !== []) {
            throw new RuntimeException($voucher['voucher_no'] . ' was posted twice. Remove the second entry first.');
        }
        stock_check_record_again($companyId, $voucher, $userId);
        $text = 'Stock value of ' . $voucher['voucher_no'] . ' matched to the bill. Ledger amounts unchanged.';
        log_activity('voucher', $voucherId, 'updated', $text, $userId);
        $pdo->commit();

        return $text;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }
}

function stock_check_record_again(int $companyId, array $voucher, int $userId): array
{
    $itemStmt = db()->prepare('SELECT DISTINCT item_id FROM inventory_transactions WHERE company_id = ? AND source_voucher_id = ?');
    $itemStmt->execute([$companyId, (int) $voucher['id']]);
    $itemIds = array_map('intval', $itemStmt->fetchAll(PDO::FETCH_COLUMN));
    $notes = voucher_stock_sync($companyId, (int) $voucher['fiscal_year_id'], $voucher, $userId, true);
    // Recorded last, but dated in the past: replay so the cost layers stand in
    // the order things happened.
    foreach ($itemIds as $itemId) {
        inv_rebuild_item($companyId, $itemId);
    }

    return $notes;
}
