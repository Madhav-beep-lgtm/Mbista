<?php
declare(strict_types=1);

require_once __DIR__ . '/inventory_coding.php';

/**
 * Buying and selling in one unit, keeping stock in another.
 *
 * An item counted in grams is bought by the kilo. Typing 8 against it used to
 * record eight GRAMS at 2,670.35 each: the money was right, the shelf was wrong
 * by a thousand. A voucher line now says which unit it was typed in, and the
 * quantity is turned into the item's own unit before anything is stored.
 *
 * voucher_entries.quantity is ALWAYS in the item's own unit, so every report
 * that already reads it stays right. unit_name and unit_qty only remember what
 * was typed, for showing it back.
 */

/** A unit name reduced to what it means: "Kgs." and "kg" are the same key. */
function inv_unit_key(string $name): string
{
    return (string) preg_replace('/[\s.]+/u', '', mb_strtolower(trim($name)));
}

/** Units whose size is not a matter of opinion. key => [family, factor, label] */
function inv_standard_units(): array
{
    static $units = null;
    if ($units !== null) {
        return $units;
    }
    $families = [
        'weight' => [
            ['mg', 0.001, ['mg', 'mgs', 'milligram', 'milligrams']],
            ['g', 1.0, ['g', 'gm', 'gms', 'gr', 'gram', 'grams', 'gramme', 'grammes']],
            ['kg', 1000.0, ['kg', 'kgs', 'kilo', 'kilos', 'kilogram', 'kilograms']],
            ['quintal', 100000.0, ['quintal', 'quintals', 'qtl']],
            ['tonne', 1000000.0, ['tonne', 'tonnes', 'metricton', 'metrictons']],
        ],
        'volume' => [
            ['ml', 1.0, ['ml', 'mls', 'millilitre', 'millilitres', 'milliliter', 'milliliters']],
            ['litre', 1000.0, ['l', 'lt', 'ltr', 'ltrs', 'lit', 'liter', 'liters', 'litre', 'litres']],
        ],
        'length' => [
            ['mm', 1.0, ['mm', 'millimetre', 'millimetres', 'millimeter', 'millimeters']],
            ['cm', 10.0, ['cm', 'cms', 'centimetre', 'centimetres', 'centimeter', 'centimeters']],
            ['metre', 1000.0, ['m', 'mtr', 'mtrs', 'metre', 'metres', 'meter', 'meters']],
        ],
        'count' => [
            ['pcs', 1.0, ['pcs', 'pc', 'piece', 'pieces', 'nos', 'no']],
            ['dozen', 12.0, ['dozen', 'dozens', 'doz', 'dz']],
        ],
    ];
    $units = [];
    foreach ($families as $family => $members) {
        foreach ($members as [$label, $factor, $aliases]) {
            foreach ($aliases as $alias) {
                $units[$alias] = ['family' => $family, 'factor' => $factor, 'label' => $label];
            }
        }
    }

    return $units;
}

function inv_standard_unit(string $name): ?array
{
    return inv_standard_units()[inv_unit_key($name)] ?? null;
}

/**
 * The units a line for this item may be typed in, its own unit first.
 *
 * Standard sizes come first and win over the company's own list: a kilogram
 * entered there with a factor of 100 is a typing mistake, not a new kilogram.
 * Then whatever the company chained itself — a sack of 50 kg, a box of 12.
 *
 * @param array $units The company's unit master (inv_units_list)
 * @return array<int, array{name:string, factor:float}> factor = how many of the
 *         item's own unit one of this unit is
 */
function inv_line_units(array $item, array $units): array
{
    $own = trim((string) ($item['unit'] ?? ''));
    $own = $own !== '' ? $own : 'pcs';
    $options = [['name' => $own, 'factor' => 1.0]];
    $taken = [inv_unit_key($own) => true];
    $ownStandard = inv_standard_unit($own);

    $add = static function (string $name, float $factor) use (&$options, &$taken, $ownStandard): void {
        $key = inv_unit_key($name);
        $standard = inv_standard_unit($name);
        // Stock is kept to three decimals: a unit smaller than that would
        // round to nothing.
        if ($key === '' || isset($taken[$key]) || !is_finite($factor) || $factor < 0.001) {
            return;
        }
        // "Kgs" when "kg" is already offered.
        if ($standard && $ownStandard && $standard['family'] === $ownStandard['family']) {
            if (isset($taken['=' . $standard['label']])) {
                return;
            }
            $taken['=' . $standard['label']] = true;
        }
        $taken[$key] = true;
        $options[] = ['name' => $name, 'factor' => round($factor, 6)];
    };

    if ($ownStandard) {
        $taken['=' . $ownStandard['label']] = true;
        // The company's own spelling where it has one.
        $spelling = [];
        foreach ($units as $unit) {
            $standard = inv_standard_unit((string) $unit['name']);
            if ($standard && $standard['family'] === $ownStandard['family']) {
                $spelling[$standard['label']] ??= (string) $unit['name'];
            }
        }
        foreach (inv_standard_units() as $standard) {
            if ($standard['family'] === $ownStandard['family']) {
                $add($spelling[$standard['label']] ?? $standard['label'], $standard['factor'] / $ownStandard['factor']);
            }
        }
    }

    $ownRow = null;
    foreach ($units as $unit) {
        if ((int) ($item['unit_id'] ?? 0) === (int) $unit['id'] || ($ownRow === null && inv_unit_key((string) $unit['name']) === inv_unit_key($own))) {
            $ownRow = $unit;
        }
    }
    if ($ownRow !== null && (float) $ownRow['factor'] > 0) {
        foreach ($units as $unit) {
            if ((int) $unit['base_unit_id'] === (int) $ownRow['base_unit_id'] && (int) ($unit['active'] ?? 1) === 1 && (float) $unit['factor'] > 0) {
                $add((string) $unit['name'], (float) $unit['factor'] / (float) $ownRow['factor']);
            }
        }
    }

    // A unit chained to something standard (Sack = 50 KG) also fits an item
    // kept in another size of the same family (G).
    if ($ownStandard) {
        foreach ($units as $unit) {
            $base = $units[(int) $unit['base_unit_id']] ?? null;
            $baseStandard = $base ? inv_standard_unit((string) $base['name']) : null;
            if ($baseStandard && $baseStandard['family'] === $ownStandard['family']
                && !inv_standard_unit((string) $unit['name'])
                && (int) ($unit['active'] ?? 1) === 1 && (float) $unit['factor'] > 0) {
                $add((string) $unit['name'], (float) $unit['factor'] * $baseStandard['factor'] / $ownStandard['factor']);
            }
        }
    }

    return $options;
}

/** The chosen unit among those allowed for the item; '' means its own unit. */
function inv_line_unit_pick(array $item, array $units, string $unitName): ?array
{
    $options = inv_line_units($item, $units);
    if (trim($unitName) === '') {
        return $options[0];
    }
    $key = inv_unit_key($unitName);
    $standard = inv_standard_unit($unitName);
    foreach ($options as $option) {
        if (inv_unit_key($option['name']) === $key) {
            return $option;
        }
    }
    foreach ($options as $option) {
        $optionStandard = inv_standard_unit($option['name']);
        if ($standard && $optionStandard && $standard['family'] === $optionStandard['family'] && $standard['label'] === $optionStandard['label']) {
            return $option;
        }
    }

    return null;
}

/** 8000.000 -> "8,000" and 0.250 -> "0.25": a quantity as a person writes it. */
function inv_qty_text(float $quantity): string
{
    return rtrim(rtrim(number_format($quantity, 3), '0'), '.');
}

/** 2.670350 -> "2.67035", 12.5 -> "12.50": never fewer than two decimals. */
function inv_rate_text(float $rate, int $most = 6): string
{
    $text = number_format($rate, max(2, $most));
    [$whole, $decimals] = explode('.', $text);

    return $whole . '.' . str_pad(rtrim($decimals, '0'), 2, '0');
}

/** Fewest decimals that still give the line its own amount back. */
function inv_line_rate(float $amount, float $quantity): string
{
    if ($quantity <= 0) {
        return '';
    }
    for ($decimals = 2; $decimals < 6; $decimals++) {
        $rate = round($amount / $quantity, $decimals);
        if (abs(round($rate * $quantity, 2) - round($amount, 2)) < 0.005) {
            return number_format($rate, $decimals, '.', '');
        }
    }

    return number_format($amount / $quantity, 6, '.', '');
}
