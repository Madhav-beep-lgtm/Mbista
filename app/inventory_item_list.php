<?php
declare(strict_types=1);

require_once __DIR__ . '/inventory_units.php';

/** The item list: filters from the address bar, reduced to known values. */
function inv_item_list_filters(array $input): array
{
    $stock = (string) ($input['stock'] ?? '');
    if ((string) ($input['low'] ?? '') === '1') {
        $stock = 'low'; // what the dashboard's older link says
    }
    $status = (string) ($input['item_status'] ?? '');

    return [
        'q' => mb_substr(trim((string) ($input['q'] ?? '')), 0, 80),
        'category_id' => max(0, (int) ($input['category_id'] ?? 0)),
        'stock_type_id' => max(0, (int) ($input['stock_type_id'] ?? 0)),
        'item_status' => in_array($status, ['active', 'inactive'], true) ? $status : '',
        'stock' => in_array($stock, ['in', 'nil', 'low', 'negative'], true) ? $stock : '',
    ];
}

/** Every item the filters leave, with its quantity on hand. */
function inv_item_list(int $companyId, array $filters): array
{
    $where = 'i.company_id = ?';
    $params = [$companyId];
    if ($filters['q'] !== '') {
        $like = '%' . addcslashes($filters['q'], '%_\\') . '%';
        $where .= ' AND (i.sku LIKE ? OR i.name LIKE ? OR i.category LIKE ?)';
        array_push($params, $like, $like, $like);
    }
    foreach (['category_id', 'stock_type_id'] as $column) {
        if ($filters[$column] > 0) {
            $where .= ' AND i.' . $column . ' = ?';
            $params[] = $filters[$column];
        }
    }
    if ($filters['item_status'] !== '') {
        $where .= ' AND i.status = ?';
        $params[] = $filters['item_status'];
    }
    $having = [
        'in' => ' HAVING on_hand > 0.0005',
        'nil' => ' HAVING ABS(on_hand) <= 0.0005',
        'low' => ' HAVING i.reorder_level > 0 AND on_hand <= i.reorder_level',
        'negative' => ' HAVING on_hand < -0.0005',
    ][$filters['stock']] ?? '';
    $stmt = db()->prepare('SELECT i.*, i.opening_qty + COALESCE(SUM(t.qty_in - t.qty_out), 0) AS on_hand
        FROM inventory_items i LEFT JOIN inventory_transactions t ON t.item_id = i.id
        WHERE ' . $where . ' GROUP BY i.id' . $having . ' ORDER BY i.status ASC, i.name ASC, i.sku ASC');
    $stmt->execute($params);

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/** The same list as a sheet: what is on screen is what goes in the file. */
function inv_item_list_sheet(int $companyId, array $items): array
{
    $values = inv_item_valuations($companyId, $items);
    $types = function_exists('inv_stock_types') ? inv_stock_types($companyId) : [];
    $sheet = [['Code', 'Name', 'Category', 'Stock type', 'Unit', 'On hand', 'Unit cost', 'Stock value', 'Selling rate', 'Reorder level', 'Status']];
    $total = 0.0;
    foreach ($items as $item) {
        $value = $values[(int) $item['id']] ?? ['unit_cost' => 0.0, 'cost_value' => 0.0];
        $total += (float) $value['cost_value'];
        $sheet[] = [(string) $item['sku'], (string) $item['name'], (string) ($item['category'] ?? ''), (string) ($types[(int) ($item['stock_type_id'] ?? 0)] ?? ''),
            (string) $item['unit'], (float) $item['on_hand'], (float) $value['unit_cost'], (float) $value['cost_value'],
            (float) $item['sales_rate'], (float) $item['reorder_level'], ucfirst((string) $item['status'])];
    }
    // Only the value is added up: grams and pieces have no common total.
    $sheet[] = ['Total', '', '', '', '', '', '', round($total, 2), '', '', ''];

    return $sheet;
}

/** Why the item's unit may not be changed, or null. */
function inv_unit_change_error(array $existing, string $newUnit): ?string
{
    $old = (string) $existing['unit'];
    $oldStandard = inv_standard_unit($old);
    $newStandard = inv_standard_unit($newUnit);
    if (inv_unit_key($old) === inv_unit_key($newUnit)
        || ($oldStandard && $newStandard && $oldStandard['family'] === $newStandard['family'] && $oldStandard['label'] === $newStandard['label'])) {
        return null; // the same unit under another spelling
    }
    $stmt = db()->prepare('SELECT COUNT(*) FROM inventory_transactions WHERE item_id = ?');
    $stmt->execute([(int) $existing['id']]);
    if ((int) $stmt->fetchColumn() === 0) {
        return null;
    }

    return $existing['name'] . ' already has stock movements in ' . $old . ', so its unit cannot become ' . $newUnit
        . '. You can still buy or sell it in another unit: choose the unit on the voucher line.';
}
