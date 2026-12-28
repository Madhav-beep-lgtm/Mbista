<?php
declare(strict_types=1);

/**
 * Hospitality Accounting engine — recipe costing and ESTIMATED gross profit.
 *
 * REFERENCE-ONLY by architecture: this file contains every hospitality
 * calculation and deliberately never calls (or includes anything that calls)
 * create_voucher_with_entries(), ledger/journal posting, COGS posting,
 * inventory issue/consumption, stock adjustment, or tax-report code. It READS
 * posted sales (task_invoices / invoice_line_items) and writes only to the
 * hospitality_* reference tables. Every figure it produces is an estimate for
 * management and is labelled as such in the UI and exports.
 *
 * The module's one POSTING path — the daily sales Excel upload that creates
 * real sales vouchers — deliberately lives OUTSIDE this file, in
 * hospitality_sales_posting.php, so this costing engine stays pure.
 *
 * Tenant model: all data is scoped to the client's BOOKS company id, and the
 * module unlocks only when the books company belongs to a client whose
 * client_profiles.hospitality_accounting_enabled = 1 (Super Admin controlled).
 * The firm's own workspaces are never client books, so the module can never
 * appear there.
 */

// ---------------------------------------------------------------------------
// Activation and gating
// ---------------------------------------------------------------------------

/** The client profile served by this books company, or null. */
function hospitality_client_profile_for_company(int $companyId): ?array
{
    if ($companyId <= 0 || !table_exists('client_profiles')) {
        return null;
    }
    $stmt = db()->prepare('SELECT cp.* FROM client_profiles cp
        INNER JOIN companies c ON c.id = cp.books_company_id
        WHERE cp.books_company_id = :cid AND c.is_client_company = 1
        LIMIT 1');
    $stmt->execute(['cid' => $companyId]);
    return $stmt->fetch() ?: null;
}

/**
 * Is Hospitality Accounting active for this books company? False for every
 * non-client company (including the firm's own workspaces) and for clients
 * whose flag is off — routes, menus and queries all key off this.
 */
function hospitality_legacy_enabled_for_company(int $companyId): bool
{
    if (!column_exists('client_profiles', 'hospitality_accounting_enabled')) {
        return false;
    }
    $profile = hospitality_client_profile_for_company($companyId);
    return $profile !== null
        && (int) ($profile['is_active'] ?? 0) === 1
        && (int) ($profile['hospitality_accounting_enabled'] ?? 0) === 1;
}

function hospitality_enabled_for_company(int $companyId): bool
{
    return company_module_enabled('hospitality',$companyId) && !company_module_enabled('jewellery',$companyId);
}

/**
 * Page gate: authenticated books access + company context + the client flag +
 * the hospitality.view permission. Direct URL access with the feature off is
 * denied server-side (never rely on the hidden menu alone).
 */
function require_hospitality(): void
{
    require_staff_admin_or_client_books();
    require_company_context();
    if (!hospitality_enabled_for_company(current_company_id())) {
        deny_access('Hospitality Accounting is not enabled for this company.', current_company_id());
    }
    require_permission('hospitality', 'view');
}

/** The screens of this module: the side menu and the tabs are the same list. */
function hospitality_screens(): array
{
    return [
        'dashboard' => ['Dashboard', 'dashboard'],
        'sales-upload' => ['Sales Upload', 'upload'],
        'sheet-editor' => ['Sheet Editor', 'edit'],
        'menu-items' => ['Menu Items', 'receipt-voucher'],
        'recipes' => ['Recipes', 'journal'],
        'ingredients' => ['Ingredients', 'box'],
        'reports' => ['Reports', 'reports'],
        'settings' => ['Settings', 'sliders'],
    ];
}

/** Tenant-specific settings row (auto-created with safe defaults). */
function hospitality_settings(int $companyId): array
{
    $stmt = db()->prepare('SELECT * FROM hospitality_settings WHERE company_id = :cid LIMIT 1');
    $stmt->execute(['cid' => $companyId]);
    $row = $stmt->fetch();
    if (!$row) {
        db()->prepare('INSERT INTO hospitality_settings (company_id) VALUES (:cid)')->execute(['cid' => $companyId]);
        $stmt->execute(['cid' => $companyId]);
        $row = $stmt->fetch();
    }
    return (array) $row;
}

// ---------------------------------------------------------------------------
// Ingredient costing
// ---------------------------------------------------------------------------

/**
 * Reference cost per RECIPE unit for an ingredient row:
 *   base   = purchase cost / conversion factor
 *   +wastage: cost / (1 - wastage%)   (usable share is smaller)
 *   +yield:   cost / yield%           (only the yield share is usable)
 * Returns ['ok', 'unit_cost', 'error'] — never divides by zero.
 */
function hospitality_ingredient_unit_cost(array $ingredient, ?float $purchaseCost = null): array
{
    $conversion = (float) ($ingredient['conversion_factor'] ?? 0);
    $wastage = (float) ($ingredient['wastage_pct'] ?? 0);
    $yield = (float) ($ingredient['yield_pct'] ?? 100);
    $cost = $purchaseCost !== null ? $purchaseCost : (float) ($ingredient['purchase_cost'] ?? 0);
    if ($conversion <= 0) {
        return ['ok' => false, 'unit_cost' => 0.0, 'error' => 'Unit-conversion factor must be greater than zero.'];
    }
    if ($wastage < 0 || $wastage >= 100) {
        return ['ok' => false, 'unit_cost' => 0.0, 'error' => 'Wastage must be between 0% and below 100%.'];
    }
    if ($yield <= 0 || $yield > 100) {
        return ['ok' => false, 'unit_cost' => 0.0, 'error' => 'Yield must be above 0% and at most 100%.'];
    }
    if ($cost < 0) {
        return ['ok' => false, 'unit_cost' => 0.0, 'error' => 'Cost cannot be negative.'];
    }
    $unit = $cost / $conversion;
    if ($wastage > 0) {
        $unit = $unit / (1 - $wastage / 100);
    }
    if ($yield < 100) {
        $unit = $unit / ($yield / 100);
    }
    return ['ok' => true, 'unit_cost' => round($unit, 6), 'error' => null];
}

/**
 * The purchase-unit reference cost in force on a date: the latest history row
 * effective on/before the date; if the earliest recorded cost is dated AFTER
 * the requested date, that earliest known cost is used (never the possibly
 * newer master value — sale-date snapshots must not drift when later cost
 * changes are recorded). Master cost is the last resort with no history.
 */
function hospitality_ingredient_cost_on(array $ingredient, string $date, ?string $costSource = null): float
{
    $costSource=$costSource ?? (string)($ingredient['cost_source'] ?? 'manual');
    $companyId=(int)($ingredient['ingredient_company_id'] ?? $ingredient['company_id'] ?? 0);
    $itemId=(int)($ingredient['inventory_item_id'] ?? 0);
    if ($costSource==='latest_purchase' && $companyId>0 && $itemId>0 && table_exists('inventory_transactions') && column_exists('inventory_transactions','source_voucher_id')) {
        $returnFilter=table_exists('business_voucher_notes') ? " AND NOT EXISTS (
            SELECT 1 FROM business_voucher_notes n JOIN vouchers r ON r.id=n.voucher_id
            WHERE n.original_voucher_id=v.id AND n.company_id=t.company_id
              AND n.applied_at IS NOT NULL AND r.status='posted' AND r.voucher_date<=?)" : '';
        $purchase=db()->prepare("SELECT t.rate FROM inventory_transactions t
            JOIN inventory_items i ON i.id=t.item_id AND i.company_id=t.company_id
            JOIN vouchers v ON v.id=COALESCE(NULLIF(t.source_voucher_id,0),NULLIF(t.voucher_id,0)) AND v.company_id=t.company_id
            WHERE t.company_id=? AND t.item_id=? AND t.transaction_type='purchase'
              AND t.qty_in>0 AND t.rate>=0 AND t.transaction_date<=? AND v.status='posted' $returnFilter
            ORDER BY t.transaction_date DESC,t.id DESC LIMIT 1");
        $purchase->execute($returnFilter!=='' ? [$companyId,$itemId,$date,$date] : [$companyId,$itemId,$date]);
        $cost=$purchase->fetchColumn();
        if ($cost!==false) return (float)$cost;
    }
    // Rows may be plain ingredient rows ('id') or recipe-line joins where the
    // ingredient id is aliased ('ingredient_id') and 'id' is the LINE id.
    $ingredientId = (int) ($ingredient['ingredient_id'] ?? $ingredient['id'] ?? 0);
    if ($ingredientId > 0 && $date !== '' && table_exists('hospitality_ingredient_costs')) {
        $stmt = db()->prepare('SELECT purchase_cost FROM hospitality_ingredient_costs
            WHERE ingredient_id = :id AND effective_date <= :d
            ORDER BY effective_date DESC, id DESC LIMIT 1');
        $stmt->execute(['id' => $ingredientId, 'd' => $date]);
        $cost = $stmt->fetchColumn();
        if ($cost !== false && $cost !== null) {
            return (float) $cost;
        }
        if ($costSource==='latest_purchase') return 0.0;
        $earliest = db()->prepare('SELECT purchase_cost FROM hospitality_ingredient_costs
            WHERE ingredient_id = :id ORDER BY effective_date ASC, id ASC LIMIT 1');
        $earliest->execute(['id' => $ingredientId]);
        $cost = $earliest->fetchColumn();
        if ($cost !== false && $cost !== null) {
            return (float) $cost;
        }
    }
    if ($costSource==='latest_purchase' && (empty($ingredient['effective_date']) || $ingredient['effective_date']>$date)) return 0.0;
    return (float) ($ingredient['purchase_cost'] ?? 0);
}

// ---------------------------------------------------------------------------
// Recipes
// ---------------------------------------------------------------------------

function hospitality_recipe(int $recipeId): ?array
{
    $stmt = db()->prepare('SELECT r.*, m.name AS menu_item_name, m.code AS menu_item_code, m.category AS menu_item_category
        FROM hospitality_recipes r INNER JOIN hospitality_menu_items m ON m.id = r.menu_item_id
        WHERE r.id = :id LIMIT 1');
    $stmt->execute(['id' => $recipeId]);
    return $stmt->fetch() ?: null;
}

/** The recipe version in force for a menu item on a sale date, or null. */
function hospitality_active_recipe(int $menuItemId, string $date): ?array
{
    $stmt = db()->prepare("SELECT * FROM hospitality_recipes
        WHERE menu_item_id = :mid AND status = 'active'
          AND effective_from <= :d AND (effective_to IS NULL OR effective_to >= :d2)
        ORDER BY effective_from DESC, version DESC LIMIT 1");
    $stmt->execute(['mid' => $menuItemId, 'd' => $date, 'd2' => $date]);
    return $stmt->fetch() ?: null;
}

/**
 * Full recipe costing:
 *   line cost        = quantity x ingredient reference cost per recipe unit
 *   ingredient total = sum of line costs, / (1 - prep wastage%) when set
 *   batch cost       = ingredient total + packaging + other direct cost
 *   per portion      = batch cost / portions
 * Optional tenant-setting overlays (kitchen wastage / packaging / other %)
 * are computed SEPARATELY and only included when explicitly enabled.
 * Returns ok, errors[], lines[], and every intermediate figure.
 */
function hospitality_recipe_cost(int $recipeId, string $onDate = '', ?array $settings = null): array
{
    $recipe = hospitality_recipe($recipeId);
    if (!$recipe) {
        return ['ok' => false, 'errors' => ['Recipe not found.'], 'lines' => []];
    }
    $settings = $settings ?? hospitality_settings((int) $recipe['company_id']);
    $onDate = $onDate !== '' ? $onDate : (string) $recipe['effective_from'];
    $stmt = db()->prepare('SELECT l.*, i.code AS ingredient_code, i.name AS ingredient_name, i.recipe_unit,
            i.purchase_unit, i.conversion_factor, i.wastage_pct, i.yield_pct, i.purchase_cost, i.active AS ingredient_active,
            i.id AS ingredient_id, i.inventory_item_id, i.company_id AS ingredient_company_id, i.cost_source, i.effective_date
        FROM hospitality_recipe_lines l
        INNER JOIN hospitality_ingredients i ON i.id = l.ingredient_id
        WHERE l.recipe_id = :rid AND i.company_id = :cid ORDER BY l.id ASC');
    $stmt->execute(['rid' => $recipeId, 'cid'=>(int)$recipe['company_id']]);
    $errors = [];
    $lines = [];
    $ingredientTotal = 0.0;
    foreach ($stmt->fetchAll() as $line) {
        $purchaseCost = hospitality_ingredient_cost_on($line, $onDate,(string)($settings['cost_source'] ?? 'manual'));
        $unit = hospitality_ingredient_unit_cost($line, $purchaseCost);
        $qty = (float) $line['quantity'];
        $lineCost = $unit['ok'] ? round($qty * $unit['unit_cost'], 4) : null;
        if (!$unit['ok']) {
            $errors[] = $line['ingredient_name'] . ': ' . $unit['error'];
        } elseif ($purchaseCost <= 0) {
            $errors[] = $line['ingredient_name'] . ': reference cost is missing (zero).';
        }
        if ($lineCost !== null) {
            $ingredientTotal += $lineCost;
        }
        $lines[] = [
            'ingredient_id' => (int) $line['ingredient_id'],
            'code' => (string) $line['ingredient_code'],
            'name' => (string) $line['ingredient_name'],
            'quantity' => $qty,
            'unit' => (string) ($line['unit'] ?? $line['recipe_unit']),
            'purchase_cost' => $purchaseCost,
            'conversion_factor' => (float) $line['conversion_factor'],
            'wastage_pct' => (float) $line['wastage_pct'],
            'yield_pct' => (float) $line['yield_pct'],
            'unit_cost' => $unit['ok'] ? $unit['unit_cost'] : null,
            'line_cost' => $lineCost,
            'error' => $unit['ok'] ? ($purchaseCost <= 0 ? 'missing cost' : null) : $unit['error'],
        ];
    }
    $prepWastage = (float) $recipe['prep_wastage_pct'];
    if ($prepWastage < 0 || $prepWastage >= 100) {
        $errors[] = 'Preparation wastage must be between 0% and below 100%.';
        $prepWastage = 0.0;
    }
    $adjustedIngredient = $prepWastage > 0 ? $ingredientTotal / (1 - $prepWastage / 100) : $ingredientTotal;
    $batchCost = $adjustedIngredient + (float) $recipe['packaging_cost'] + (float) $recipe['other_cost'];
    $portions = (float) $recipe['portions'];
    if ($portions <= 0) {
        $errors[] = 'A recipe with zero portions cannot be costed or activated.';
    }
    $perPortion = $portions > 0 ? $batchCost / $portions : 0.0;

    // Setting-based overlays — shown separately, applied only when enabled.
    $overlay = ['kitchen_wastage' => 0.0, 'packaging' => 0.0, 'other_variable' => 0.0];
    if ((int) ($settings['include_kitchen_wastage'] ?? 0) === 1 && (float) $settings['kitchen_wastage_pct'] > 0 && (float) $settings['kitchen_wastage_pct'] < 100) {
        $overlay['kitchen_wastage'] = $perPortion / (1 - (float) $settings['kitchen_wastage_pct'] / 100) - $perPortion;
    }
    if ((int) ($settings['include_packaging'] ?? 0) === 1 && (float) $settings['packaging_pct'] > 0) {
        $overlay['packaging'] = $perPortion * (float) $settings['packaging_pct'] / 100;
    }
    if ((int) ($settings['include_other_variable'] ?? 0) === 1 && (float) $settings['other_variable_pct'] > 0) {
        $overlay['other_variable'] = $perPortion * (float) $settings['other_variable_pct'] / 100;
    }
    $effectivePortion = $perPortion + $overlay['kitchen_wastage'] + $overlay['packaging'] + $overlay['other_variable'];

    return [
        'ok' => $errors === [],
        'errors' => $errors,
        'recipe' => $recipe,
        'lines' => $lines,
        'ingredient_total' => round($ingredientTotal, 4),
        'prep_wastage_pct' => $prepWastage,
        'adjusted_ingredient_total' => round($adjustedIngredient, 4),
        'packaging_cost' => (float) $recipe['packaging_cost'],
        'other_cost' => (float) $recipe['other_cost'],
        'batch_cost' => round($batchCost, 4),
        'portions' => $portions,
        'cost_per_portion' => round($perPortion, 4),
        'overlay' => array_map(static fn (float $v): float => round($v, 4), $overlay),
        'effective_cost_per_portion' => round($effectivePortion, 4),
        'costed_on' => $onDate,
    ];
}

// ---------------------------------------------------------------------------
// Sales mapping
// ---------------------------------------------------------------------------

function hospitality_normalize_desc(string $description): string
{
    return mb_strtolower(trim((string) preg_replace('/\s+/', ' ', $description)));
}

/**
 * Resolve a sales line to a mapping row. Priority: exact sales item id, then
 * approved normalized description. Returns the mapping (status mapped or
 * ignored) or null = unmapped for manual review. Never guesses silently.
 */
function hospitality_resolve_mapping(int $companyId, ?int $salesItemId, string $description, string $date): ?array
{
    if ($salesItemId !== null && $salesItemId > 0) {
        $stmt = db()->prepare("SELECT * FROM hospitality_sales_mappings
            WHERE company_id = :cid AND match_type = 'item' AND item_id = :item AND active = 1
              AND (effective_from IS NULL OR effective_from <= :d) AND (effective_to IS NULL OR effective_to >= :d2)
            ORDER BY id DESC LIMIT 1");
        $stmt->execute(['cid' => $companyId, 'item' => $salesItemId, 'd' => $date, 'd2' => $date]);
        $row = $stmt->fetch();
        if ($row) {
            return (array) $row;
        }
    }
    $norm = hospitality_normalize_desc($description);
    if ($norm === '') {
        return null;
    }
    $stmt = db()->prepare("SELECT * FROM hospitality_sales_mappings
        WHERE company_id = :cid AND match_type = 'description' AND description_norm = :norm AND active = 1
          AND (effective_from IS NULL OR effective_from <= :d) AND (effective_to IS NULL OR effective_to >= :d2)
        ORDER BY id DESC LIMIT 1");
    $stmt->execute(['cid' => $companyId, 'norm' => $norm, 'd' => $date, 'd2' => $date]);
    $row = $stmt->fetch();
    return $row ? (array) $row : null;
}

// ---------------------------------------------------------------------------
// Sales reading (READ ONLY — the source records are never modified)
// ---------------------------------------------------------------------------

/**
 * Eligible sales lines for a date range: issued/paid invoices only, tax
 * invoices plus proformas that were never converted (avoids double counting a
 * converted pair). Cancelled and draft sales are excluded entirely. Includes
 * per-invoice line-taxable totals so the invoice-level discount can be
 * allocated proportionally without double counting on the join.
 */
function hospitality_eligible_sales_lines(int $companyId, string $from, string $to): array
{
    $stmt = db()->prepare("SELECT li.id AS line_id, li.invoice_id, li.item_id, li.description, li.unit,
            li.quantity, li.rate, li.taxable_amount, li.vat_amount, li.total_amount,
            ti.invoice_no, ti.issued_on, ti.status AS invoice_status, ti.invoice_category,
            ti.discount_amount AS invoice_discount,
            inv_tot.line_taxable_total
        FROM invoice_line_items li
        INNER JOIN task_invoices ti ON ti.id = li.invoice_id
        INNER JOIN (
            SELECT invoice_id, SUM(taxable_amount) AS line_taxable_total
            FROM invoice_line_items GROUP BY invoice_id
        ) inv_tot ON inv_tot.invoice_id = li.invoice_id
        WHERE ti.company_id = :cid
          AND ti.status IN ('issued', 'paid')
          AND (ti.invoice_category = 'tax' OR (ti.invoice_category = 'proforma' AND ti.tax_invoice_id IS NULL))
          AND ti.issued_on BETWEEN :f AND :t
        ORDER BY ti.issued_on ASC, li.invoice_id ASC, li.id ASC");
    $stmt->execute(['cid' => $companyId, 'f' => $from, 't' => $to]);
    return $stmt->fetchAll();
}

// ---------------------------------------------------------------------------
// Daily costing (snapshots)
// ---------------------------------------------------------------------------

function hospitality_run_for_date(int $companyId, string $date): ?array
{
    $stmt = db()->prepare('SELECT * FROM hospitality_costing_runs WHERE company_id = :cid AND costing_date = :d LIMIT 1');
    $stmt->execute(['cid' => $companyId, 'd' => $date]);
    return $stmt->fetch() ?: null;
}

/** Aggregate totals of one run (for recalc before/after history). */
function hospitality_run_totals(int $runId): array
{
    $stmt = db()->prepare("SELECT COUNT(*) AS line_count,
            COALESCE(SUM(net_sales), 0) AS net_sales,
            COALESCE(SUM(CASE WHEN status = 'costed' THEN total_cost ELSE 0 END), 0) AS est_cost,
            COALESCE(SUM(CASE WHEN status = 'costed' THEN gross_profit ELSE 0 END), 0) AS est_gp,
            COALESCE(SUM(CASE WHEN status = 'costed' THEN net_sales ELSE 0 END), 0) AS costed_net_sales
        FROM hospitality_costing_lines WHERE run_id = :run");
    $stmt->execute(['run' => $runId]);
    $row = (array) $stmt->fetch();
    return [
        'line_count' => (int) ($row['line_count'] ?? 0),
        'net_sales' => round((float) ($row['net_sales'] ?? 0), 2),
        'est_cost' => round((float) ($row['est_cost'] ?? 0), 2),
        'est_gp' => round((float) ($row['est_gp'] ?? 0), 2),
        'costed_net_sales' => round((float) ($row['costed_net_sales'] ?? 0), 2),
    ];
}

/**
 * Generate (or, with $recalc = true, controlled-recalculate) the costing
 * snapshot for one sale date. Reads eligible sales, resolves mappings and the
 * recipe in force on the sale date, snapshots quantities/costs/conversions,
 * and stores per-line estimated cost, GP and status. NEVER writes to any
 * accounting, voucher, ledger, inventory, or stock table.
 */
function hospitality_generate_costing(int $companyId, int $fiscalYearId, string $date, int $userId, bool $recalc = false, string $reason = ''): array
{
    // The date must sit inside the selected fiscal year.
    $fy = fiscal_year_by_id($fiscalYearId);
    if (!$fy || (int) $fy['company_id'] !== $companyId) {
        return ['ok' => false, 'error' => 'Fiscal year not found for this company.'];
    }
    if ($date < (string) $fy['start_date'] || $date > (string) $fy['end_date']) {
        return ['ok' => false, 'error' => 'The costing date must fall inside the selected fiscal year (' . $fy['start_date'] . ' to ' . $fy['end_date'] . ').'];
    }

    $existing = hospitality_run_for_date($companyId, $date);
    if ($existing && !$recalc) {
        return ['ok' => false, 'error' => 'This date is already costed. Use Recalculate (with a reason) to redo it.', 'run_id' => (int) $existing['id']];
    }
    if ($recalc && !$existing) {
        return ['ok' => false, 'error' => 'Nothing to recalculate — this date has not been costed yet.'];
    }
    if ($recalc && trim($reason) === '') {
        return ['ok' => false, 'error' => 'A reason is required for recalculation — it is kept in the audit trail.'];
    }

    $settings = hospitality_settings($companyId);
    $salesLines = hospitality_eligible_sales_lines($companyId, $date, $date);

    $pdo = db();
    $pdo->beginTransaction();
    try {
        $oldTotals = null;
        if ($existing) {
            $oldTotals = hospitality_run_totals((int) $existing['id']);
            $pdo->prepare('DELETE FROM hospitality_costing_lines WHERE run_id = :run')->execute(['run' => (int) $existing['id']]);
            $runId = (int) $existing['id'];
        } else {
            $pdo->prepare('INSERT INTO hospitality_costing_runs (company_id, fiscal_year_id, costing_date, generated_by, generated_at)
                    VALUES (:cid, :fy, :d, :by, NOW())')
                ->execute(['cid' => $companyId, 'fy' => $fiscalYearId, 'd' => $date, 'by' => $userId]);
            $runId = (int) $pdo->lastInsertId();
        }

        $insert = $pdo->prepare('INSERT INTO hospitality_costing_lines (
                run_id, company_id, fiscal_year_id, sale_date, invoice_id, invoice_no, line_id, sales_item_id, description,
                menu_item_id, menu_item_code, menu_item_name, category, recipe_id, recipe_version,
                qty_sold, qty_returned, net_qty, gross_sales, discount, vat, net_sales,
                unit_cost, total_cost, gross_profit, gp_pct, status, warning, snapshot_json, calculated_by
            ) VALUES (
                :run, :cid, :fy, :sd, :inv, :inv_no, :line, :item, :descr,
                :mid, :mcode, :mname, :cat, :rid, :rver,
                :qs, :qr, :nq, :gross, :disc, :vat, :net,
                :ucost, :tcost, :gp, :gpp, :status, :warning, :snap, :by
            )');

        $costedCount = 0;
        $lineCount = 0;
        foreach ($salesLines as $sale) {
            $lineCount++;
            $qty = (float) $sale['quantity'];
            $qtySold = $qty > 0 ? $qty : 0.0;
            $qtyReturned = $qty < 0 ? abs($qty) : 0.0;
            $netQty = round($qtySold - $qtyReturned, 3);
            $taxable = (float) $sale['taxable_amount'];
            $vat = (float) $sale['vat_amount'];
            $gross = round($taxable + $vat, 2);
            $discount = 0.0;
            if ((int) $settings['include_invoice_discount'] === 1 && (float) $sale['invoice_discount'] > 0 && (float) $sale['line_taxable_total'] != 0.0) {
                $discount = round((float) $sale['invoice_discount'] * $taxable / (float) $sale['line_taxable_total'], 2);
            }
            $netSales = (int) $settings['net_of_vat'] === 1
                ? round($taxable - $discount, 2)
                : round($gross - $discount, 2);

            $mapping = hospitality_resolve_mapping($companyId, $sale['item_id'] !== null ? (int) $sale['item_id'] : null, (string) $sale['description'], $date);
            $status = 'unmapped';
            $warning = null;
            $menuItem = null;
            $recipe = null;
            $recipeCost = null;
            $unitCost = null;
            $totalCost = null;
            $gp = null;
            $gpPct = null;
            $snapshot = null;

            if ($mapping !== null && (string) $mapping['status'] === 'ignored') {
                $status = 'ignored';
                $warning = (string) ($mapping['ignore_reason'] ?? '');
            } elseif ($mapping !== null && (int) ($mapping['menu_item_id'] ?? 0) > 0) {
                $miStmt = $pdo->prepare('SELECT * FROM hospitality_menu_items WHERE id = :id AND company_id = :cid LIMIT 1');
                $miStmt->execute(['id' => (int) $mapping['menu_item_id'], 'cid' => $companyId]);
                $menuItem = $miStmt->fetch() ?: null;
                if ($menuItem === null) {
                    $status = 'unmapped';
                    $warning = 'Mapping points to a missing menu item.';
                } elseif ($netQty == 0.0 && $qtySold == 0.0 && $qtyReturned == 0.0) {
                    $status = 'no_quantity';
                    $warning = 'The sales line has no quantity.';
                } else {
                    $recipe = hospitality_active_recipe((int) $menuItem['id'], $date);
                    if ($recipe === null) {
                        $draftStmt = $pdo->prepare("SELECT COUNT(*) FROM hospitality_recipes WHERE menu_item_id = :mid AND status = 'draft'");
                        $draftStmt->execute(['mid' => (int) $menuItem['id']]);
                        $status = (int) $draftStmt->fetchColumn() > 0 ? 'draft_recipe' : 'missing_recipe';
                        $warning = $status === 'draft_recipe' ? 'Only a draft recipe exists for the sale date.' : 'No active recipe covers the sale date.';
                    } else {
                        $recipeCost = hospitality_recipe_cost((int) $recipe['id'], $date, $settings);
                        if (!$recipeCost['ok']) {
                            $invalidConversion = false;
                            foreach ($recipeCost['lines'] as $rcLine) {
                                if ((string) ($rcLine['error'] ?? '') !== '' && str_contains((string) $rcLine['error'], 'conversion')) {
                                    $invalidConversion = true;
                                }
                            }
                            $status = $invalidConversion ? 'invalid_conversion' : 'missing_cost';
                            $warning = implode(' | ', array_slice($recipeCost['errors'], 0, 3));
                        } else {
                            $status = 'costed';
                            $costedCount++;
                            $unitCost = (float) $recipeCost['effective_cost_per_portion'];
                            $totalCost = round($netQty * $unitCost, 2);
                            $gp = round($netSales - $totalCost, 2);
                            $gpPct = $netSales != 0.0 ? round($gp / $netSales * 100, 2) : null;
                            $snapshot = json_encode([
                                'recipe' => ['id' => (int) $recipe['id'], 'version' => (int) $recipe['version'], 'name' => (string) $recipe['name']],
                                'lines' => $recipeCost['lines'],
                                'ingredient_total' => $recipeCost['ingredient_total'],
                                'prep_wastage_pct' => $recipeCost['prep_wastage_pct'],
                                'batch_cost' => $recipeCost['batch_cost'],
                                'portions' => $recipeCost['portions'],
                                'cost_per_portion' => $recipeCost['cost_per_portion'],
                                'overlay' => $recipeCost['overlay'],
                                'effective_cost_per_portion' => $recipeCost['effective_cost_per_portion'],
                                'settings' => [
                                    'net_of_vat' => (int) $settings['net_of_vat'],
                                    'include_invoice_discount' => (int) $settings['include_invoice_discount'],
                                    'cost_source' => (string) $settings['cost_source'],
                                ],
                            ], JSON_UNESCAPED_UNICODE);
                            if ($netQty < 0) {
                                $warning = 'Net quantity is negative (returns exceed sales) — reversal applied consistently.';
                            }
                        }
                    }
                }
            }

            $insert->execute([
                'run' => $runId, 'cid' => $companyId, 'fy' => $fiscalYearId, 'sd' => $date,
                'inv' => (int) $sale['invoice_id'], 'inv_no' => (string) $sale['invoice_no'], 'line' => (int) $sale['line_id'],
                'item' => $sale['item_id'] !== null ? (int) $sale['item_id'] : null,
                'descr' => (string) $sale['description'],
                'mid' => $menuItem !== null ? (int) $menuItem['id'] : null,
                'mcode' => $menuItem !== null ? (string) $menuItem['code'] : null,
                'mname' => $menuItem !== null ? (string) $menuItem['name'] : null,
                'cat' => $menuItem !== null ? (string) $menuItem['category'] : null,
                'rid' => $recipe !== null ? (int) $recipe['id'] : null,
                'rver' => $recipe !== null ? (int) $recipe['version'] : null,
                'qs' => $qtySold, 'qr' => $qtyReturned, 'nq' => $netQty,
                'gross' => $gross, 'disc' => $discount, 'vat' => $vat, 'net' => $netSales,
                'ucost' => $unitCost, 'tcost' => $totalCost, 'gp' => $gp, 'gpp' => $gpPct,
                'status' => $status, 'warning' => $warning, 'snap' => $snapshot, 'by' => $userId,
            ]);
        }

        $runStatus = $lineCount === 0 ? 'empty' : ($costedCount === $lineCount ? 'costed' : 'partial');
        $pdo->prepare('UPDATE hospitality_costing_runs SET status = :st, fiscal_year_id = :fy,
                generated_by = COALESCE(generated_by, :by), generated_at = COALESCE(generated_at, NOW()),
                recalculated_at = :recalc_at
            WHERE id = :id')
            ->execute([
                'st' => $runStatus, 'fy' => $fiscalYearId, 'by' => $userId,
                'recalc_at' => $recalc ? date('Y-m-d H:i:s') : null, 'id' => $runId,
            ]);

        if ($recalc) {
            $newTotals = hospitality_run_totals($runId);
            $pdo->prepare('INSERT INTO hospitality_recalc_history (company_id, run_id, costing_date, old_totals_json, new_totals_json, reason, recalculated_by)
                    VALUES (:cid, :run, :d, :old, :new, :reason, :by)')
                ->execute([
                    'cid' => $companyId, 'run' => $runId, 'd' => $date,
                    'old' => json_encode($oldTotals, JSON_UNESCAPED_UNICODE),
                    'new' => json_encode($newTotals, JSON_UNESCAPED_UNICODE),
                    'reason' => trim($reason), 'by' => $userId,
                ]);
        }
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return ['ok' => false, 'error' => $exception->getMessage()];
    }

    log_activity('hospitality_costing', $runId, $recalc ? 'recalculated' : 'generated',
        ($recalc ? 'Hospitality costing recalculated for ' : 'Hospitality costing generated for ') . $date
        . ' (' . $lineCount . ' sales lines, ' . $costedCount . ' costed)'
        . ($recalc ? ' — reason: ' . trim($reason) : '') . '. Reference estimate only; no accounting entry posted.', $userId);

    return ['ok' => true, 'run_id' => $runId, 'lines' => $lineCount, 'costed' => $costedCount, 'status' => $runStatus];
}

// ---------------------------------------------------------------------------
// Aggregation (single source of truth so all reports reconcile)
// ---------------------------------------------------------------------------

/**
 * Consolidated summary over stored costing lines for a period. Valid costed
 * sales are kept apart from uncosted ones — missing cost is NEVER treated as
 * zero cost, and completeness shows how much of the sales the estimate covers.
 */
function hospitality_summary(int $companyId, string $from, string $to): array
{
    $stmt = db()->prepare("SELECT
            COALESCE(SUM(CASE WHEN status <> 'ignored' THEN net_sales ELSE 0 END), 0) AS eligible_net_sales,
            COALESCE(SUM(CASE WHEN status = 'costed' THEN net_sales ELSE 0 END), 0) AS costed_net_sales,
            COALESCE(SUM(CASE WHEN status = 'costed' THEN total_cost ELSE 0 END), 0) AS est_cost,
            COALESCE(SUM(CASE WHEN status = 'costed' THEN gross_profit ELSE 0 END), 0) AS est_gp,
            COALESCE(SUM(CASE WHEN status = 'costed' THEN gross_sales ELSE 0 END), 0) AS costed_gross,
            COALESCE(SUM(CASE WHEN status = 'costed' THEN discount ELSE 0 END), 0) AS costed_discount,
            COALESCE(SUM(CASE WHEN status = 'costed' THEN vat ELSE 0 END), 0) AS costed_vat,
            COALESCE(SUM(CASE WHEN status = 'costed' THEN qty_sold ELSE 0 END), 0) AS qty_sold,
            COALESCE(SUM(CASE WHEN status = 'costed' THEN qty_returned ELSE 0 END), 0) AS qty_returned,
            COALESCE(SUM(CASE WHEN status = 'costed' THEN net_qty ELSE 0 END), 0) AS net_qty,
            COUNT(DISTINCT CASE WHEN status = 'costed' THEN invoice_id END) AS sales_txn_count,
            COUNT(DISTINCT CASE WHEN status = 'costed' THEN menu_item_id END) AS items_sold,
            SUM(CASE WHEN status = 'unmapped' THEN 1 ELSE 0 END) AS unmapped_count,
            COALESCE(SUM(CASE WHEN status = 'unmapped' THEN net_sales ELSE 0 END), 0) AS unmapped_value,
            SUM(CASE WHEN status IN ('missing_recipe', 'draft_recipe') THEN 1 ELSE 0 END) AS missing_recipe_count,
            SUM(CASE WHEN status IN ('missing_cost', 'invalid_conversion') THEN 1 ELSE 0 END) AS missing_cost_count,
            COALESCE(SUM(CASE WHEN status NOT IN ('costed', 'ignored') THEN net_sales ELSE 0 END), 0) AS uncosted_value
        FROM hospitality_costing_lines
        WHERE company_id = :cid AND sale_date BETWEEN :f AND :t");
    $stmt->execute(['cid' => $companyId, 'f' => $from, 't' => $to]);
    $row = (array) $stmt->fetch();

    $costedNet = (float) $row['costed_net_sales'];
    $estGp = (float) $row['est_gp'];
    $eligibleNet = (float) $row['eligible_net_sales'];

    // Simple average of valid item GP ratios (secondary analytical figure).
    $itemStmt = db()->prepare("SELECT menu_item_id, SUM(net_sales) AS s, SUM(gross_profit) AS g
        FROM hospitality_costing_lines
        WHERE company_id = :cid AND sale_date BETWEEN :f AND :t AND status = 'costed' AND menu_item_id IS NOT NULL
        GROUP BY menu_item_id HAVING SUM(net_sales) <> 0");
    $itemStmt->execute(['cid' => $companyId, 'f' => $from, 't' => $to]);
    $ratios = [];
    foreach ($itemStmt->fetchAll() as $itemRow) {
        $ratios[] = (float) $itemRow['g'] / (float) $itemRow['s'] * 100;
    }

    return [
        'eligible_net_sales' => round($eligibleNet, 2),
        'costed_net_sales' => round($costedNet, 2),
        'gross_sales' => round((float) $row['costed_gross'], 2),
        'discount' => round((float) $row['costed_discount'], 2),
        'vat' => round((float) $row['costed_vat'], 2),
        'est_cost' => round((float) $row['est_cost'], 2),
        'est_gp' => round($estGp, 2),
        'weighted_gp_pct' => $costedNet != 0.0 ? round($estGp / $costedNet * 100, 2) : null,
        'simple_avg_item_gp_pct' => $ratios !== [] ? round(array_sum($ratios) / count($ratios), 2) : null,
        'qty_sold' => round((float) $row['qty_sold'], 3),
        'qty_returned' => round((float) $row['qty_returned'], 3),
        'net_qty' => round((float) $row['net_qty'], 3),
        'sales_txn_count' => (int) $row['sales_txn_count'],
        'items_sold' => (int) $row['items_sold'],
        'gp_per_sale' => (int) $row['sales_txn_count'] > 0 ? round($estGp / (int) $row['sales_txn_count'], 2) : null,
        'gp_per_unit' => (float) $row['net_qty'] != 0.0 ? round($estGp / (float) $row['net_qty'], 2) : null,
        'unmapped_count' => (int) $row['unmapped_count'],
        'unmapped_value' => round((float) $row['unmapped_value'], 2),
        'missing_recipe_count' => (int) $row['missing_recipe_count'],
        'missing_cost_count' => (int) $row['missing_cost_count'],
        'uncosted_value' => round((float) $row['uncosted_value'], 2),
        'completeness_pct' => $eligibleNet != 0.0 ? round($costedNet / $eligibleNet * 100, 2) : null,
    ];
}

/**
 * Grouped rows over VALID COSTED lines. $groupBy: 'category', 'menu_item' or
 * 'period_day' | 'period_week' | 'period_month' | 'period_quarter'.
 * Contributions are computed against the same costed population so category,
 * item and consolidated totals always reconcile.
 */
function hospitality_grouped(int $companyId, string $from, string $to, string $groupBy): array
{
    $key = match ($groupBy) {
        'menu_item' => 'CONCAT(menu_item_code, \' — \', menu_item_name)',
        'period_day' => 'sale_date',
        'period_week' => "DATE_FORMAT(sale_date, '%x-W%v')",
        'period_month' => "DATE_FORMAT(sale_date, '%Y-%m')",
        'period_quarter' => "CONCAT(YEAR(sale_date), '-Q', QUARTER(sale_date))",
        default => 'category',
    };
    $stmt = db()->prepare("SELECT $key AS grp,
            MAX(category) AS category, MAX(menu_item_id) AS menu_item_id,
            MAX(recipe_version) AS recipe_version,
            COUNT(DISTINCT menu_item_id) AS item_count,
            SUM(qty_sold) AS qty_sold, SUM(qty_returned) AS qty_returned, SUM(net_qty) AS net_qty,
            SUM(gross_sales) AS gross_sales, SUM(discount) AS discount, SUM(vat) AS vat,
            SUM(net_sales) AS net_sales, SUM(total_cost) AS est_cost, SUM(gross_profit) AS est_gp,
            COUNT(DISTINCT invoice_id) AS txn_count, MAX(sale_date) AS last_sale
        FROM hospitality_costing_lines
        WHERE company_id = :cid AND sale_date BETWEEN :f AND :t AND status = 'costed'
        GROUP BY $key ORDER BY net_sales DESC");
    $stmt->execute(['cid' => $companyId, 'f' => $from, 't' => $to]);
    $rows = $stmt->fetchAll();

    $totalNet = 0.0;
    $totalGp = 0.0;
    foreach ($rows as $row) {
        $totalNet += (float) $row['net_sales'];
        $totalGp += (float) $row['est_gp'];
    }
    $result = [];
    foreach ($rows as $row) {
        $net = (float) $row['net_sales'];
        $gp = (float) $row['est_gp'];
        $result[] = [
            'group' => (string) $row['grp'],
            'category' => (string) ($row['category'] ?? ''),
            'menu_item_id' => (int) ($row['menu_item_id'] ?? 0),
            'recipe_version' => $row['recipe_version'] !== null ? (int) $row['recipe_version'] : null,
            'item_count' => (int) $row['item_count'],
            'qty_sold' => round((float) $row['qty_sold'], 3),
            'qty_returned' => round((float) $row['qty_returned'], 3),
            'net_qty' => round((float) $row['net_qty'], 3),
            'gross_sales' => round((float) $row['gross_sales'], 2),
            'discount' => round((float) $row['discount'], 2),
            'vat' => round((float) $row['vat'], 2),
            'net_sales' => round($net, 2),
            'est_cost' => round((float) $row['est_cost'], 2),
            'est_gp' => round($gp, 2),
            'gp_pct' => $net != 0.0 ? round($gp / $net * 100, 2) : null,
            'avg_price' => (float) $row['net_qty'] != 0.0 ? round($net / (float) $row['net_qty'], 2) : null,
            'avg_cost' => (float) $row['net_qty'] != 0.0 ? round((float) $row['est_cost'] / (float) $row['net_qty'], 4) : null,
            'sales_contribution_pct' => $totalNet != 0.0 ? round($net / $totalNet * 100, 2) : null,
            'gp_contribution_pct' => $totalGp != 0.0 ? round($gp / $totalGp * 100, 2) : null,
            'txn_count' => (int) $row['txn_count'],
            'last_sale' => (string) ($row['last_sale'] ?? ''),
        ];
    }
    return $result;
}

/** Exception rows (everything not cleanly costed) for a period. */
function hospitality_exceptions(int $companyId, string $from, string $to): array
{
    $stmt = db()->prepare("SELECT * FROM hospitality_costing_lines
        WHERE company_id = :cid AND sale_date BETWEEN :f AND :t AND status NOT IN ('costed')
        ORDER BY sale_date DESC, id DESC LIMIT 500");
    $stmt->execute(['cid' => $companyId, 'f' => $from, 't' => $to]);
    return $stmt->fetchAll();
}

// ---------------------------------------------------------------------------
// Costing driven by the uploaded daily sales sheet. The upload itself (parse,
// preview, voucher posting) lives in hospitality_sales_posting.php; the rows
// it stores in hospitality_sales_upload_lines are re-used here to build the
// reference-only daily costing runs — one sheet, both outcomes.
// ---------------------------------------------------------------------------

/** Exact case-insensitive match on active item name / code / Nepali name. */
function hospitality_match_menu_item(int $companyId, string $name): ?array
{
    $stmt = db()->prepare('SELECT * FROM hospitality_menu_items
        WHERE company_id = :cid AND active = 1
          AND (LOWER(name) = :n1 OR LOWER(code) = :n2 OR LOWER(COALESCE(name_np, "")) = :n3) LIMIT 1');
    $needle = mb_strtolower(trim($name));
    $stmt->execute(['cid' => $companyId, 'n1' => $needle, 'n2' => $needle, 'n3' => $needle]);
    return $stmt->fetch() ?: null;
}

/**
 * Cost an uploaded sales sheet: one daily costing run per sale date. Item
 * names are matched against menu items at costing time, so adding a missing
 * item and re-running picks it up. A date that was already costed is
 * REPLACED — its previous totals are snapshotted into
 * hospitality_recalc_history first, so every earlier costing stays on record.
 */
function hospitality_upload_costing(int $companyId, int $fiscalYearId, int $uploadId, int $userId, string $reason = ''): array
{
    $fy = fiscal_year_by_id($fiscalYearId);
    if (!$fy || (int) $fy['company_id'] !== $companyId) {
        return ['ok' => false, 'error' => 'Fiscal year not found for this company.'];
    }
    $uploadStmt = db()->prepare('SELECT * FROM hospitality_sales_uploads WHERE id = :id AND company_id = :cid');
    $uploadStmt->execute(['id' => $uploadId, 'cid' => $companyId]);
    $upload = $uploadStmt->fetch();
    if (!$upload) {
        return ['ok' => false, 'error' => 'Upload not found.'];
    }
    $rowsStmt = db()->prepare('SELECT * FROM hospitality_sales_upload_lines WHERE upload_id = :up AND company_id = :cid ORDER BY sale_date ASC, id ASC');
    $rowsStmt->execute(['up' => $uploadId, 'cid' => $companyId]);
    $salesRows = $rowsStmt->fetchAll();
    if ($salesRows === []) {
        return ['ok' => false, 'error' => 'The upload has no rows.'];
    }

    return hospitality_cost_sales_days($companyId, $fiscalYearId, array_column($salesRows, 'sale_date'), $userId,
        $reason !== '' ? $reason : 'Re-costed from sales upload #' . $uploadId . ' (' . (string) ($upload['file_name'] ?? 'sheet') . ')',
        $uploadId);
}

/**
 * Work out the recipe cost of whole trading days.
 *
 * THE UNIT IS THE DAY, NOT THE SHEET. A run is one row per company per date, so
 * costing sheet by sheet let a second upload for the same day (the evening
 * shift, a forgotten bill) replace the first one's cost and quietly lose it.
 * Every uploaded line of the day is read here, whichever sheet carried it.
 *
 * Reference figures only: nothing in the accounts is read or written.
 */
function hospitality_cost_sales_days(int $companyId, int $fiscalYearId, array $dates, int $userId, string $reason = '', int $uploadId = 0): array
{
    $fy = fiscal_year_by_id($fiscalYearId);
    if (!$fy || (int) $fy['company_id'] !== $companyId) {
        return ['ok' => false, 'error' => 'Fiscal year not found for this company.'];
    }
    $settings = hospitality_settings($companyId);
    $byDate = [];
    $skippedDates = [];
    $dayStmt = db()->prepare('SELECT * FROM hospitality_sales_upload_lines
        WHERE company_id = :cid AND sale_date = :d ORDER BY upload_id ASC, id ASC');
    foreach (array_unique(array_map('strval', $dates)) as $date) {
        if ($date < (string) $fy['start_date'] || $date > (string) $fy['end_date']) {
            $skippedDates[$date] = true;
            continue;
        }
        $dayStmt->execute(['cid' => $companyId, 'd' => $date]);
        $dayRows = $dayStmt->fetchAll();
        if ($dayRows !== []) {
            $byDate[$date] = $dayRows;
        }
    }
    if ($byDate === []) {
        return ['ok' => false, 'error' => $skippedDates !== []
            ? 'Every sale date falls outside the selected fiscal year (' . $fy['start_date'] . ' to ' . $fy['end_date'] . ').'
            : 'There are no uploaded sales in this period.'];
    }
    ksort($byDate);

    $pdo = db();
    $pdo->beginTransaction();
    try {
        $insert = $pdo->prepare('INSERT INTO hospitality_costing_lines (
                run_id, company_id, fiscal_year_id, sale_date, invoice_id, invoice_no, line_id, sales_row_id, sales_item_id, description,
                menu_item_id, menu_item_code, menu_item_name, category, recipe_id, recipe_version,
                qty_sold, qty_returned, net_qty, gross_sales, discount, vat, net_sales,
                unit_cost, total_cost, gross_profit, gp_pct, status, warning, snapshot_json, calculated_by
            ) VALUES (
                :run, :cid, :fy, :sd, NULL, NULL, NULL, :srow, NULL, :descr,
                :mid, :mcode, :mname, :cat, :rid, :rver,
                :qs, :qr, :nq, :gross, :disc, :vat, :net,
                :ucost, :tcost, :gp, :gpp, :status, :warning, :snap, :by
            )');

        $runIds = [];
        $costedCount = 0;
        $lineCount = 0;
        $matchCache = [];
        $recipeCache = [];
        foreach ($byDate as $date => $dateRows) {
            $dayUploadId = $uploadId > 0 ? $uploadId : (int) $dateRows[count($dateRows) - 1]['upload_id'];
            $existing = hospitality_run_for_date($companyId, $date);
            if ($existing) {
                $oldTotals = hospitality_run_totals((int) $existing['id']);
                $pdo->prepare('INSERT INTO hospitality_recalc_history (company_id, run_id, costing_date, old_totals_json, new_totals_json, reason, recalculated_by)
                        VALUES (:cid, :run, :d, :old, NULL, :reason, :by)')
                    ->execute([
                        'cid' => $companyId, 'run' => (int) $existing['id'], 'd' => $date,
                        'old' => json_encode($oldTotals, JSON_UNESCAPED_UNICODE),
                        'reason' => $reason !== '' ? $reason : 'Worked out again',
                        'by' => $userId,
                    ]);
                $pdo->prepare('DELETE FROM hospitality_costing_lines WHERE run_id = :run')->execute(['run' => (int) $existing['id']]);
                $pdo->prepare("UPDATE hospitality_costing_runs SET source = 'upload', upload_id = :up, fiscal_year_id = :fy, recalculated_at = NOW() WHERE id = :id")
                    ->execute(['up' => $dayUploadId, 'fy' => $fiscalYearId, 'id' => (int) $existing['id']]);
                $runId = (int) $existing['id'];
            } else {
                $pdo->prepare("INSERT INTO hospitality_costing_runs (company_id, fiscal_year_id, costing_date, source, upload_id, generated_by, generated_at)
                        VALUES (:cid, :fy, :d, 'upload', :up, :by, NOW())")
                    ->execute(['cid' => $companyId, 'fy' => $fiscalYearId, 'd' => $date, 'up' => $dayUploadId, 'by' => $userId]);
                $runId = (int) $pdo->lastInsertId();
            }
            $runIds[$date] = $runId;

            $dateCosted = 0;
            foreach ($dateRows as $row) {
                $lineCount++;
                $qty = (float) $row['qty'];
                $qtySold = $qty > 0 ? $qty : 0.0;
                $qtyReturned = $qty < 0 ? abs($qty) : 0.0;
                $netQty = round($qtySold - $qtyReturned, 3);
                $gross = (float) $row['gross_amount'];
                $discount = (float) $row['discount'];
                $vat = (float) $row['vat_amount'];
                // The posting pipeline already netted discount and VAT out.
                $netSales = (int) $settings['net_of_vat'] === 1
                    ? (float) $row['taxable_amount']
                    : round($gross - $discount, 2);

                $itemKey = mb_strtolower(trim((string) $row['item_name']));
                if (!array_key_exists($itemKey, $matchCache)) {
                    $matchCache[$itemKey] = hospitality_match_menu_item($companyId, (string) $row['item_name']);
                }
                $menuItem = $matchCache[$itemKey];

                $status = 'unmapped';
                $warning = null;
                $recipe = null;
                $unitCost = null;
                $totalCost = null;
                $gp = null;
                $gpPct = null;
                $snapshot = null;

                if ($menuItem === null) {
                    $warning = 'No item matches "' . $row['item_name'] . '" — add it under Menu Items (same name), then work out the cost again.';
                } else {
                    // One dish sells on many lines of the same day; its recipe
                    // and cost on that day are the same for all of them.
                    $recipeKey = (int) $menuItem['id'] . '|' . $date;
                    if (!array_key_exists($recipeKey, $recipeCache)) {
                        $dayRecipe = hospitality_active_recipe((int) $menuItem['id'], (string) $date);
                        $recipeCache[$recipeKey] = [$dayRecipe, $dayRecipe === null
                            ? null
                            : hospitality_recipe_cost((int) $dayRecipe['id'], (string) $date, $settings)];
                    }
                    [$recipe, $recipeCost] = $recipeCache[$recipeKey];
                    if ($recipe === null) {
                        $status = 'missing_recipe';
                        $warning = 'No active recipe covers the sale date.';
                    } else {
                        if (!$recipeCost['ok']) {
                            $status = 'missing_cost';
                            $warning = implode(' | ', array_slice($recipeCost['errors'], 0, 3));
                        } else {
                            $status = 'costed';
                            $costedCount++;
                            $dateCosted++;
                            $unitCost = (float) $recipeCost['effective_cost_per_portion'];
                            $totalCost = round($netQty * $unitCost, 2);
                            $gp = round($netSales - $totalCost, 2);
                            $gpPct = $netSales != 0.0 ? round($gp / $netSales * 100, 2) : null;
                            $snapshot = json_encode([
                                'source' => 'upload',
                                'upload_id' => (int) $row['upload_id'],
                                'recipe' => ['id' => (int) $recipe['id'], 'version' => (int) $recipe['version'], 'name' => (string) $recipe['name']],
                                'lines' => $recipeCost['lines'],
                                'cost_per_portion' => $recipeCost['cost_per_portion'],
                                'effective_cost_per_portion' => $recipeCost['effective_cost_per_portion'],
                            ], JSON_UNESCAPED_UNICODE);
                        }
                    }
                }

                $insert->execute([
                    'run' => $runId, 'cid' => $companyId, 'fy' => $fiscalYearId, 'sd' => $date,
                    'srow' => (int) $row['id'], 'descr' => (string) $row['item_name'],
                    'mid' => $menuItem !== null ? (int) $menuItem['id'] : null,
                    'mcode' => $menuItem !== null ? (string) $menuItem['code'] : null,
                    'mname' => $menuItem !== null ? (string) $menuItem['name'] : null,
                    'cat' => $menuItem !== null && (string) $menuItem['category'] !== ''
                        ? (string) $menuItem['category']
                        : ((string) ($row['category'] ?? '') ?: null),
                    'rid' => $recipe !== null ? (int) $recipe['id'] : null,
                    'rver' => $recipe !== null ? (int) $recipe['version'] : null,
                    'qs' => $qtySold, 'qr' => $qtyReturned, 'nq' => $netQty,
                    'gross' => $gross, 'disc' => $discount, 'vat' => $vat, 'net' => $netSales,
                    'ucost' => $unitCost, 'tcost' => $totalCost, 'gp' => $gp, 'gpp' => $gpPct,
                    'status' => $status, 'warning' => $warning, 'snap' => $snapshot, 'by' => $userId,
                ]);
            }
            $pdo->prepare('UPDATE hospitality_costing_runs SET status = :s WHERE id = :id')
                ->execute(['s' => $dateCosted === count($dateRows) ? 'costed' : ($dateCosted > 0 ? 'partial' : 'empty'), 'id' => $runId]);
        }
        $pdo->commit();
    } catch (Throwable $exception) {
        $pdo->rollBack();
        throw $exception;
    }
    log_activity($uploadId > 0 ? 'hospitality_upload' : 'hospitality_costing', $uploadId > 0 ? $uploadId : $companyId, 'costed', 'Sales costed: ' . count($runIds) . ' day(s), ' . $costedCount . '/' . $lineCount . ' lines costed.', $userId);
    return ['ok' => true, 'runs' => $runIds, 'lines' => $lineCount, 'costed' => $costedCount,
        'skipped_dates' => array_keys($skippedDates)];
}

/**
 * Which trading days have uploaded sales whose cost is missing or out of step.
 *
 * A day is waiting when it has no run, or when its run no longer covers the
 * same number of lines and the same sales as the sheets do. `gone` are runs
 * whose sales have since been deleted.
 *
 * @return array{days:int, waiting:string[], gone:int[], from:?string, to:?string}
 */
function hospitality_costing_state(int $companyId, string $from, string $to): array
{
    $state = ['days' => 0, 'waiting' => [], 'gone' => [], 'from' => null, 'to' => null];
    if (!table_exists('hospitality_sales_upload_lines')) {
        return $state;
    }
    $salesStmt = db()->prepare('SELECT sale_date, COUNT(*) AS n, MAX(id) AS last_row
        FROM hospitality_sales_upload_lines WHERE company_id = :cid AND sale_date BETWEEN :f AND :t GROUP BY sale_date ORDER BY sale_date');
    $salesStmt->execute(['cid' => $companyId, 'f' => $from, 't' => $to]);
    $sales = [];
    foreach ($salesStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $sales[(string) $row['sale_date']] = $row;
    }
    $runStmt = db()->prepare("SELECT r.id, r.costing_date, r.source, COUNT(l.id) AS n, MAX(l.sales_row_id) AS last_row
        FROM hospitality_costing_runs r LEFT JOIN hospitality_costing_lines l ON l.run_id = r.id
        WHERE r.company_id = :cid AND r.costing_date BETWEEN :f AND :t GROUP BY r.id");
    $runStmt->execute(['cid' => $companyId, 'f' => $from, 't' => $to]);
    $runs = [];
    foreach ($runStmt->fetchAll(PDO::FETCH_ASSOC) as $run) {
        $date = (string) $run['costing_date'];
        $runs[$date] = $run;
        if (!isset($sales[$date]) && (string) $run['source'] === 'upload') {
            $state['gone'][] = (int) $run['id'];
        }
    }
    foreach ($sales as $date => $row) {
        $run = $runs[$date] ?? null;
        if ($run === null || (int) $run['n'] !== (int) $row['n'] || (int) $run['last_row'] !== (int) $row['last_row']) {
            $state['waiting'][] = $date;
        }
    }
    $state['days'] = count($sales);
    if ($sales !== []) {
        $state['from'] = (string) array_key_first($sales);
        $state['to'] = (string) array_key_last($sales);
    }

    return $state;
}

/**
 * Bring the cost of a period in line with its sales: days still waiting (or
 * every day, after a recipe or price change), and runs left behind by deleted
 * sales removed. What each run said before is kept in the history either way.
 */
function hospitality_costing_refresh(int $companyId, int $fiscalYearId, string $from, string $to, int $userId, bool $everyDay = false, string $reason = ''): array
{
    $state = hospitality_costing_state($companyId, $from, $to);
    foreach ($state['gone'] as $goneRunId) {
        hospitality_run_delete($companyId, $goneRunId, $userId, 'its sales were deleted');
    }
    $dates = $state['waiting'];
    if ($everyDay) {
        $all = db()->prepare('SELECT DISTINCT sale_date FROM hospitality_sales_upload_lines WHERE company_id = :cid AND sale_date BETWEEN :f AND :t');
        $all->execute(['cid' => $companyId, 'f' => $from, 't' => $to]);
        $dates = $all->fetchAll(PDO::FETCH_COLUMN);
    }
    $total = ['ok' => true, 'runs' => [], 'lines' => 0, 'costed' => 0, 'skipped_dates' => [], 'removed' => count($state['gone']), 'left' => 0];
    // A year of history is thousands of lines. It goes in fortnights, each kept
    // as it finishes, and stops before the web server would cut the page off.
    $started = microtime(true);
    foreach (array_chunk($dates, 14) as $index => $fortnight) {
        if ($index > 0 && microtime(true) - $started > 20) {
            $total['left'] = count($dates) - $index * 14;
            break;
        }
        $part = hospitality_cost_sales_days($companyId, $fiscalYearId, $fortnight, $userId, $reason);
        if (!$part['ok']) {
            return $part;
        }
        $total['runs'] += $part['runs'];
        $total['lines'] += $part['lines'];
        $total['costed'] += $part['costed'];
        $total['skipped_dates'] = array_merge($total['skipped_dates'], $part['skipped_dates']);
    }

    return $total;
}

/** The sales themselves, straight from the uploaded sheets, costed or not. */
function hospitality_sales_totals(int $companyId, string $from, string $to): array
{
    $totals = ['lines' => 0, 'days' => 0, 'qty' => 0.0, 'net_sales' => 0.0, 'vat' => 0.0, 'last_day' => null];
    if (!table_exists('hospitality_sales_upload_lines')) {
        return $totals;
    }
    $stmt = db()->prepare('SELECT COUNT(*) AS n, COUNT(DISTINCT sale_date) AS days, COALESCE(SUM(qty), 0) AS qty,
            COALESCE(SUM(taxable_amount), 0) AS net, COALESCE(SUM(vat_amount), 0) AS vat, MAX(sale_date) AS last_day
        FROM hospitality_sales_upload_lines WHERE company_id = :cid AND sale_date BETWEEN :f AND :t');
    $stmt->execute(['cid' => $companyId, 'f' => $from, 't' => $to]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

    return ['lines' => (int) ($row['n'] ?? 0), 'days' => (int) ($row['days'] ?? 0), 'qty' => round((float) ($row['qty'] ?? 0), 3),
        'net_sales' => round((float) ($row['net'] ?? 0), 2), 'vat' => round((float) ($row['vat'] ?? 0), 2),
        'last_day' => $row['last_day'] ?? null];
}

/**
 * Sales that could not be costed, one row per dish and reason, biggest first.
 * The same dish missing its recipe on forty days is one thing to fix, not forty.
 */
function hospitality_cost_problems(int $companyId, string $from, string $to): array
{
    $stmt = db()->prepare("SELECT status, COALESCE(menu_item_name, description) AS name, MAX(menu_item_id) AS menu_item_id,
            MAX(recipe_id) AS recipe_id, MAX(category) AS category, COUNT(*) AS lines_count, COUNT(DISTINCT sale_date) AS days,
            SUM(net_qty) AS qty, SUM(net_sales) AS net_sales, MAX(warning) AS warning
        FROM hospitality_costing_lines
        WHERE company_id = :cid AND sale_date BETWEEN :f AND :t AND status NOT IN ('costed', 'ignored')
        GROUP BY status, COALESCE(menu_item_name, description) ORDER BY net_sales DESC, name ASC LIMIT 200");
    $stmt->execute(['cid' => $companyId, 'f' => $from, 't' => $to]);

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/** Costing state of each upload: runs generated, lines costed, totals. */
function hospitality_upload_costing_summary(int $companyId, int $uploadId): array
{
    $stmt = db()->prepare("SELECT COUNT(DISTINCT r.id) AS run_count,
            COALESCE(SUM(CASE WHEN l.status = 'costed' THEN 1 ELSE 0 END), 0) AS costed_lines,
            COUNT(l.id) AS total_lines,
            COALESCE(SUM(CASE WHEN l.status = 'costed' THEN l.net_sales END), 0) AS net_sales,
            COALESCE(SUM(CASE WHEN l.status = 'costed' THEN l.total_cost END), 0) AS est_cost,
            COALESCE(SUM(CASE WHEN l.status = 'costed' THEN l.gross_profit END), 0) AS est_gp
        FROM hospitality_costing_runs r
        LEFT JOIN hospitality_costing_lines l ON l.run_id = r.id
        WHERE r.company_id = :cid AND r.source = 'upload' AND r.upload_id = :up");
    $stmt->execute(['cid' => $companyId, 'up' => $uploadId]);
    return $stmt->fetch() ?: ['run_count' => 0, 'costed_lines' => 0, 'total_lines' => 0, 'net_sales' => 0, 'est_cost' => 0, 'est_gp' => 0];
}

/** Delete one costing run; its final totals stay in the recalc history. */
function hospitality_run_delete(int $companyId, int $runId, int $userId, string $reason = ''): bool
{
    $stmt = db()->prepare('SELECT id, costing_date FROM hospitality_costing_runs WHERE id = :id AND company_id = :cid');
    $stmt->execute(['id' => $runId, 'cid' => $companyId]);
    $run = $stmt->fetch();
    if (!$run) {
        return false;
    }
    $totals = hospitality_run_totals($runId);
    db()->prepare('INSERT INTO hospitality_recalc_history (company_id, run_id, costing_date, old_totals_json, new_totals_json, reason, recalculated_by)
            VALUES (:cid, :run, :d, :old, NULL, :reason, :by)')
        ->execute(['cid' => $companyId, 'run' => $runId, 'd' => (string) $run['costing_date'],
            'old' => json_encode($totals, JSON_UNESCAPED_UNICODE),
            'reason' => 'Run deleted' . ($reason !== '' ? ': ' . $reason : ''), 'by' => $userId]);
    db()->prepare('DELETE FROM hospitality_costing_lines WHERE run_id = :run')->execute(['run' => $runId]);
    db()->prepare('DELETE FROM hospitality_costing_runs WHERE id = :id')->execute(['id' => $runId]);
    log_activity('hospitality_run', $runId, 'deleted', 'Costing run for ' . $run['costing_date'] . ' deleted' . ($reason !== '' ? ' (' . $reason . ')' : '') . '.', $userId);
    return true;
}

// ------------------------------------------- ingredients from inventory items

/**
 * Is the ingredient master fed from inventory on this database?
 *
 * Older installs have ingredients that were typed in directly and carry no
 * inventory item. Those keep working; the link is additive.
 */
function hospitality_ingredients_linked(): bool
{
    return table_exists('hospitality_ingredients')
        && column_exists('hospitality_ingredients', 'inventory_item_id')
        && column_exists('inventory_items', 'is_ingredient');
}

/**
 * Bring the ingredient master in line with the inventory items marked as
 * ingredients.
 *
 * The kitchen buys rice once, so it should be described once. Ticking "use as
 * a recipe ingredient" on an inventory item is what puts it here; the name,
 * code, category, purchase unit and cost are READ from the item every time,
 * because inventory is where those are actually maintained. What stays on the
 * ingredient is only what inventory has no opinion about — the unit a recipe
 * measures it in, how many of those go in a purchase unit, and the wastage and
 * yield of preparing it.
 *
 * Un-ticking an item deactivates its ingredient rather than deleting it:
 * recipes may already quote it, and their costed history must not change
 * because somebody adjusted a checkbox today.
 *
 * Three queries regardless of how many items there are — read both sides, then
 * write only the differences.
 */
function hospitality_sync_ingredients_from_inventory(int $companyId, ?int $userId = null): array
{
    if (!hospitality_ingredients_linked()) {
        return ['created' => 0, 'updated' => 0, 'retired' => 0, 'restored' => 0];
    }

    $itemStmt = db()->prepare("SELECT id, sku, name, category, unit, purchase_rate, status
        FROM inventory_items WHERE company_id = :cid AND is_ingredient = 1");
    $itemStmt->execute(['cid' => $companyId]);
    $items = $itemStmt->fetchAll(PDO::FETCH_ASSOC);

    $linkedStmt = db()->prepare('SELECT id, inventory_item_id, code, name, category, purchase_unit, purchase_cost, cost_source, active
        FROM hospitality_ingredients WHERE company_id = :cid AND inventory_item_id IS NOT NULL');
    $linkedStmt->execute(['cid' => $companyId]);
    $linked = [];
    foreach ($linkedStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $linked[(int) $row['inventory_item_id']] = $row;
    }

    $created = 0;
    $updated = 0;
    $restored = 0;
    $today = date('Y-m-d');
    $seen = [];

    $insert = db()->prepare('INSERT INTO hospitality_ingredients
            (company_id, inventory_item_id, code, name, category, purchase_unit, recipe_unit, conversion_factor,
             purchase_cost, cost_source, effective_date, wastage_pct, yield_pct, active, notes, created_by, updated_by)
        VALUES (:cid, :item, :code, :name, :cat, :punit, :runit, 1.0000,
             :cost, :src, :eff, 0.00, 100.00, :active, :notes, :by, :by2)');
    $update = db()->prepare('UPDATE hospitality_ingredients
        SET code = :code, name = :name, category = :cat, purchase_unit = :punit,
            purchase_cost = :cost, active = :active, updated_by = :by
        WHERE id = :id AND company_id = :cid');

    foreach ($items as $item) {
        $itemId = (int) $item['id'];
        $seen[$itemId] = true;
        $active = (string) $item['status'] === 'active' ? 1 : 0;
        $existing = $linked[$itemId] ?? null;

        if ($existing === null) {
            $insert->execute([
                'cid' => $companyId,
                'item' => $itemId,
                'code' => mb_substr((string) $item['sku'], 0, 40),
                'name' => mb_substr((string) $item['name'], 0, 160),
                'cat' => mb_substr((string) ($item['category'] ?? ''), 0, 80) ?: null,
                'punit' => mb_substr((string) $item['unit'], 0, 40) ?: 'Unit',
                // The recipe unit starts as the purchase unit at one-to-one.
                // A cook who measures rice in grams changes it here, and that
                // is the one thing this screen is still for.
                'runit' => mb_substr((string) $item['unit'], 0, 40) ?: 'Unit',
                'cost' => round((float) $item['purchase_rate'], 4),
                'src' => 'latest_purchase',
                'eff' => $today,
                'active' => $active,
                'notes' => 'Linked to inventory item ' . (string) $item['sku'] . '.',
                'by' => $userId ?: null,
                'by2' => $userId ?: null,
            ]);
            $created++;
            continue;
        }

        // Only write when something actually differs, so a page that syncs on
        // load does not churn the table on every view.
        $sameCode = (string) $existing['code'] === mb_substr((string) $item['sku'], 0, 40);
        $sameName = (string) $existing['name'] === mb_substr((string) $item['name'], 0, 160);
        $sameCategory = (string) ($existing['category'] ?? '') === mb_substr((string) ($item['category'] ?? ''), 0, 80);
        $sameUnit = (string) $existing['purchase_unit'] === (mb_substr((string) $item['unit'], 0, 40) ?: 'Unit');
        $referenceCost=$existing['cost_source']==='manual' ? (float)$existing['purchase_cost'] : (float)$item['purchase_rate'];
        $sameCost = abs((float) $existing['purchase_cost'] - $referenceCost) < 0.00005;
        $sameActive = (int) $existing['active'] === $active;
        if ($sameCode && $sameName && $sameCategory && $sameUnit && $sameCost && $sameActive) {
            continue;
        }
        $update->execute([
            'id' => (int) $existing['id'],
            'cid' => $companyId,
            'code' => mb_substr((string) $item['sku'], 0, 40),
            'name' => mb_substr((string) $item['name'], 0, 160),
            'cat' => mb_substr((string) ($item['category'] ?? ''), 0, 80) ?: null,
            'punit' => mb_substr((string) $item['unit'], 0, 40) ?: 'Unit',
            'cost' => round($referenceCost, 4),
            'active' => $active,
            'by' => $userId ?: null,
        ]);
        if ((int) $existing['active'] === 0 && $active === 1) {
            $restored++;
        } else {
            $updated++;
        }
    }

    // Anything linked to an item that is no longer marked: deactivate, never
    // delete. A recipe may quote it, and costed history must not move because
    // of a checkbox changed today.
    $retired = 0;
    $orphans = [];
    foreach ($linked as $itemId => $row) {
        if (!isset($seen[$itemId]) && (int) $row['active'] === 1) {
            $orphans[] = (int) $row['id'];
        }
    }
    if ($orphans !== []) {
        $placeholders = implode(',', array_fill(0, count($orphans), '?'));
        $stmt = db()->prepare("UPDATE hospitality_ingredients SET active = 0
            WHERE company_id = ? AND id IN ($placeholders)");
        $stmt->execute(array_merge([$companyId], $orphans));
        $retired = count($orphans);
    }

    return ['created' => $created, 'updated' => $updated, 'retired' => $retired, 'restored' => $restored];
}
