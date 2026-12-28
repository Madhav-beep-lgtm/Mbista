<?php
declare(strict_types=1);

/**
 * Units on voucher lines: the quantity a person types in kilos has to reach a
 * shelf kept in grams as a thousand times as many, whatever the browser says,
 * and the money on the line must not move by a paisa.
 *
 *   php deploy/test-inventory-units.php
 */
require_once __DIR__ . '/../app/inventory_units.php';
require_once __DIR__ . '/../app/voucher_types.php';
require_once __DIR__ . '/../app/stock_check.php';
require_once __DIR__ . '/../app/payroll_engine.php';
require_once __DIR__ . '/../app/purchase_line_import.php';

function check_units(bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
}
$coffee = ['id' => 1, 'name' => 'Coffee', 'sku' => 'C1', 'unit' => 'G', 'unit_id' => 0];
$own = [
    7 => ['id' => 7, 'name' => 'KG', 'base_unit_id' => 7, 'factor' => 1.0, 'active' => 1],
    8 => ['id' => 8, 'name' => 'Sack', 'base_unit_id' => 7, 'factor' => 50.0, 'active' => 1],
    9 => ['id' => 9, 'name' => 'Old bag', 'base_unit_id' => 7, 'factor' => 10.0, 'active' => 0],
];

// Conversions
check_units(inv_line_units($coffee, [])[0] === ['name' => 'G', 'factor' => 1.0], 'The item\'s own unit comes first');
foreach (['kg' => 1000.0, 'KG' => 1000.0, 'Kgs' => 1000.0, 'quintal' => 100000.0] as $name => $factor) {
    check_units((inv_line_unit_pick($coffee, [], (string) $name)['factor'] ?? 0) === $factor, "$name in grams");
}
check_units((inv_line_unit_pick($coffee, $own, 'Sack')['factor'] ?? 0) === 50000.0, 'A company pack of 50 KG on an item kept in G');
check_units(inv_line_unit_pick($coffee, $own, 'Old bag') === null, 'An inactive unit is not offered');
check_units(inv_line_unit_pick($coffee, $own, 'litre') === null, 'Coffee is not measured in litres');
check_units((inv_line_unit_pick(['unit' => 'PCS'], [], 'dozen')['factor'] ?? 0) === 12.0, 'A dozen is twelve');
check_units(count(inv_line_units(['unit' => 'Plate'], [])) === 1, 'An unknown unit converts to nothing');

// The browser cannot name its own factor
$input = ['value_item' => [1], 'value_unit' => ['kg'], '_unit_factor' => [5], '_unit_name' => ['x']];
check_units(voucher_apply_line_units($input, [1 => $coffee], []) === [] && $input['_unit_factor'][0] === 1000.0 && $input['_unit_name'][0] === 'kg', 'Factor comes from the server');
$input = ['value_item' => [1], 'value_unit' => ['litre']];
check_units(count(voucher_apply_line_units($input, [1 => $coffee], [])) === 1, 'A unit that does not fit is refused');

// Text and rates
check_units(inv_qty_text(8000.0) === '8,000' && inv_qty_text(0.25) === '0.25', 'Quantity text');
check_units(inv_rate_text(2.67035) === '2.67035' && inv_rate_text(12.5) === '12.50', 'Rate text');
check_units(round((float) inv_line_rate(21362.80, 8) * 8, 2) === 21362.80, 'The rate gives the amount back');

// Finding the wrong unit: 8 "G" for 21,362.80 against a usual 2.67 a gram
$options = inv_line_units($coffee, []);
check_units((stock_check_suggest_unit(21362.80, 8.0, 2.67, $options)['name'] ?? '') === 'kg', 'Eight kilos typed as eight grams');
check_units(stock_check_suggest_unit(21362.80, 8.0, 40.0, $options) === null, 'No guess when no unit fits');
check_units(stock_check_usual_rate(0.0, [2.67, 2670.35]) === 0.0, 'Two rates that disagree prove nothing');
check_units(stock_check_usual_rate(0.0, [2.67, 2.68, 2670.35]) === 2.68, 'The middle rate stands for the rest');

// Import: an optional last column, and the older six columns still work
$sheet = static fn (array $columns, array $cells): array => [['n' => 1, 'cells' => $columns], ['n' => 2, 'cells' => $cells]];
$columns = purchase_line_columns();
$row = purchase_line_parse($sheet($columns, ['C1', '8', '2670.35', 'General', 'exclusive', '13', 'kg']), [$coffee], ['General']);
check_units($row['value_unit'] === ['kg'] && $row['value_amount'] === [21362.80], 'Unit column is read');
$row = purchase_line_parse($sheet(array_slice($columns, 0, 6), ['C1', '8', '2.67', 'General', 'exclusive', '13']), [$coffee], ['General']);
check_units(($row['value_unit'][0] ?? '') === '', 'A sheet without the column still imports');

// Payroll: the month's taxable pay is the month's, not a twelfth of the year's estimate
check_units(payroll_line_taxable_month(['gross' => 30000.01, 'assessable_month' => 30000.01, 'assessable_annual' => 364500.12]) === 30000.01, 'Taxable pay does not exceed the month\'s gross');
check_units(payroll_line_taxable_month(['gross' => 30000.0, 'assessable_month' => 0, 'assessable_annual' => 360000.0]) === 30000.0, 'Older lines without a month figure keep the twelfth');

echo "Inventory units: OK\n";
