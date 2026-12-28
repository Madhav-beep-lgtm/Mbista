<?php
declare(strict_types=1);

/**
 * The purchase register and the sales register: every bill and its returns for
 * one financial year, with who it was, what moved and what it came to.
 */

/** Filters as they arrive in the address bar, reduced to known values. */
function inv_register_filters(array $input): array
{
    $date = static fn (string $value): string => preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) ? $value : '';
    $pick = static fn (string $value, array $allowed): string => in_array($value, $allowed, true) ? $value : '';

    return [
        'from' => $date(trim((string) ($input['from'] ?? ''))),
        'to' => $date(trim((string) ($input['to'] ?? ''))),
        'q' => mb_substr(trim((string) ($input['q'] ?? '')), 0, 80),
        'kind' => $pick((string) ($input['kind'] ?? ''), ['bill', 'return']),
        'status' => $pick((string) ($input['status'] ?? ''), ['posted', 'draft']),
    ];
}

/**
 * @param array{0:string,1:string} $types the bill type, then its return type
 * @return array{rows:array, totals:array, count:int, pages:int, page:int}
 */
function inv_voucher_register(int $companyId, int $fiscalYearId, array $types, array $filters, int $page = 1, int $perPage = 50): array
{
    $hasParty = function_exists('column_exists') && column_exists('vouchers', 'party_id') && table_exists('accounting_parties');
    $hasItems = function_exists('column_exists') && column_exists('voucher_entries', 'item_id') && table_exists('inventory_items');

    $where = 'v.company_id = ? AND v.fiscal_year_id = ? AND v.voucher_type IN (?, ?)';
    $params = [$companyId, $fiscalYearId, $types[0], $types[1]];
    if ($filters['from'] !== '') { $where .= ' AND v.voucher_date >= ?'; $params[] = $filters['from']; }
    if ($filters['to'] !== '') { $where .= ' AND v.voucher_date <= ?'; $params[] = $filters['to']; }
    if ($filters['kind'] !== '') { $where .= ' AND v.voucher_type = ?'; $params[] = $types[$filters['kind'] === 'bill' ? 0 : 1]; }
    if ($filters['status'] !== '') { $where .= $filters['status'] === 'posted' ? " AND v.status = 'posted'" : " AND v.status <> 'posted'"; }
    if ($filters['q'] !== '') {
        $like = '%' . addcslashes($filters['q'], '%_\\') . '%';
        $match = ['v.voucher_no LIKE ?', 'v.reference_no LIKE ?'];
        array_push($params, $like, $like);
        if ($hasParty) { $match[] = 'p.name LIKE ?'; $params[] = $like; }
        if ($hasItems) {
            $match[] = 'EXISTS (SELECT 1 FROM voucher_entries fe INNER JOIN inventory_items fi ON fi.id = fe.item_id WHERE fe.voucher_id = v.id AND (fi.name LIKE ? OR fi.sku LIKE ?))';
            array_push($params, $like, $like);
            $match[] = 'EXISTS (SELECT 1 FROM inventory_transactions ft INNER JOIN inventory_items fi ON fi.id = ft.item_id WHERE ft.voucher_id = v.id AND (fi.name LIKE ? OR fi.sku LIKE ?))';
            array_push($params, $like, $like);
        }
        $where .= ' AND (' . implode(' OR ', $match) . ')';
    }
    $source = 'vouchers v' . ($hasParty ? ' LEFT JOIN accounting_parties p ON p.id = v.party_id' : '');

    // The foot covers everything the filters matched, not just this page, and
    // counts posted documents only: a draft has not bought or sold anything.
    $sumStmt = db()->prepare("SELECT v.voucher_type, COUNT(*) AS documents,
            SUM(CASE WHEN v.status = 'posted' THEN v.total_amount ELSE 0 END) AS amount
        FROM $source WHERE $where GROUP BY v.voucher_type");
    $sumStmt->execute($params);
    $totals = ['bills' => 0.0, 'returns' => 0.0, 'net' => 0.0];
    $count = 0;
    foreach ($sumStmt->fetchAll() as $sum) {
        $totals[$sum['voucher_type'] === $types[0] ? 'bills' : 'returns'] = round((float) $sum['amount'], 2);
        $count += (int) $sum['documents'];
    }
    $totals['net'] = round($totals['bills'] - $totals['returns'], 2);
    $pages = $perPage > 0 ? max(1, (int) ceil($count / $perPage)) : 1;
    $page = max(1, min($pages, $page));

    $stmt = db()->prepare('SELECT v.id, v.voucher_date, v.voucher_no, v.voucher_type, v.reference_no, v.total_amount, v.status'
        . ($hasParty ? ', p.name AS party_name' : ", '' AS party_name")
        . " FROM $source WHERE $where ORDER BY v.voucher_date DESC, v.id DESC"
        . ($perPage > 0 ? ' LIMIT ' . $perPage . ' OFFSET ' . (($page - 1) * $perPage) : ''));
    $stmt->execute($params);
    $rows = $stmt->fetchAll();

    $lines = [];
    if ($hasItems && $rows !== []) {
        foreach (array_chunk(array_map('intval', array_column($rows, 'id')), 500) as $ids) {
            $unitColumns = column_exists('voucher_entries', 'unit_qty') ? ', e.unit_name, e.unit_qty' : '';
            $lineStmt = db()->query('SELECT e.voucher_id, e.quantity, e.amount, i.name, i.unit' . $unitColumns . '
                FROM voucher_entries e INNER JOIN inventory_items i ON i.id = e.item_id
                WHERE e.quantity > 0 AND e.voucher_id IN (' . implode(',', $ids) . ') ORDER BY e.id');
            foreach ($lineStmt->fetchAll() as $line) {
                $lines[(int) $line['voucher_id']][] = $line;
            }
            // Bills from the earlier purchase screen keep their items on the
            // stock movements rather than on the voucher's own lines.
            $ids = array_diff($ids, array_keys($lines));
            if ($ids === [] || $types[0] !== 'purchase') { continue; }
            $moveStmt = db()->query('SELECT t.voucher_id, t.qty_in + t.qty_out AS quantity, t.amount, i.name, i.unit
                FROM inventory_transactions t INNER JOIN inventory_items i ON i.id = t.item_id
                WHERE t.voucher_id IN (' . implode(',', $ids) . ') ORDER BY t.id');
            foreach ($moveStmt->fetchAll() as $line) {
                $lines[(int) $line['voucher_id']][] = $line;
            }
        }
    }
    foreach ($rows as &$row) {
        $row['is_return'] = $row['voucher_type'] === $types[1];
        $row['items'] = [];
        $row['goods_value'] = 0.0;
        foreach ($lines[(int) $row['id']] ?? [] as $line) {
            $typed = (float) ($line['unit_qty'] ?? 0) > 0;
            $row['items'][] = $line['name'] . ' — ' . rtrim(rtrim(number_format((float) ($typed ? $line['unit_qty'] : $line['quantity']), 3), '0'), '.')
                . ' ' . ($typed ? $line['unit_name'] : $line['unit']);
            $row['goods_value'] += (float) $line['amount'];
        }
    }
    unset($row);

    return ['rows' => $rows, 'totals' => $totals, 'count' => $count, 'pages' => $pages, 'page' => $page];
}
