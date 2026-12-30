<?php
declare(strict_types=1);
require_once __DIR__ . '/../../app/bootstrap.php';
require_once __DIR__ . '/../../app/accounting_module_repair.php';
require_once __DIR__ . '/../../app/hospitality_engine.php';
require_once __DIR__ . '/../../app/hospitality_sales_posting.php';
require_once __DIR__ . '/../../app/hospitality_sales_workbook.php';
// The inventory ledger mapping is ONE shared table; this page shows it rather
// than keeping a restaurant copy of the same setting.
require_once __DIR__ . '/../../app/inventory_mapping.php';

// Server-side gate: books access + company context + client feature flag +
// hospitality.view. Direct URLs are denied when the flag is off — the hidden
// menu is never the only protection.
accounting_module_repair_database();
require_hospitality();

$company = current_company();
$fiscalYear = current_fiscal_year();
if (!$company || !$fiscalYear) {
    flash('error', 'Company and fiscal year context required.');
    redirect('admin/accounting-dashboard.php');
}
$companyId = (int) $company['id'];
$fiscalYearId = (int) $fiscalYear['id'];
$fyStart = (string) $fiscalYear['start_date'];
$fyEnd = (string) $fiscalYear['end_date'];
$currentUser = current_user();
$userId = (int) ($currentUser['id'] ?? 0);
$sym = site_currency_symbol();
$settings = hospitality_settings($companyId);
$canEdit = user_can_do('hospitality', 'edit');
$canCost = user_can_do('hospitality', 'create');
$canRecalc = user_can_do('hospitality', 'adjust');
$canExport = user_can_do('hospitality', 'export');

// Simplified layout: the Excel sales upload drives both posting and costing,
// so the invoice-mapping flow keeps working under the hood but its tabs are
// folded away. Old links keep landing somewhere sensible.
$allowedViews = ['dashboard', 'ingredients', 'menu-items', 'recipes', 'reports', 'sales-upload', 'sheet-editor', 'settings'];
$legacyViews = ['mapping' => 'sales-upload', 'costing' => 'sales-upload', 'gp' => 'reports'];
$view = (string) ($_GET['view'] ?? 'dashboard');
if (isset($legacyViews[$view])) {
    // The dates come along: an old bookmark for March still opens March.
    redirect('admin/hospitality.php?' . http_build_query(['view' => $legacyViews[$view]] + array_intersect_key($_GET, ['from' => 1, 'to' => 1])));
}
if (!in_array($view, $allowedViews, true)) {
    $view = 'dashboard';
}
$canPost = user_can_do('hospitality', 'create');
$hasXlsx = class_exists('ZipArchive');
if ($view==='recipes' || str_starts_with((string)($_POST['action'] ?? ''),'recipe_import_')) {
    require_once __DIR__.'/../../app/hospitality_recipe_import.php';
}
if ($view==='recipes' && isset($_GET['recipe_template'])) {
    require_permission('hospitality','edit');
    if ($_GET['recipe_template']==='xlsx' && $hasXlsx) {
        $q=db()->prepare('SELECT code,name FROM hospitality_menu_items WHERE company_id=? AND active=1 ORDER BY code');
        $q->execute([$companyId]); $menuCodes=array_merge([['Menu item code','Menu item name']],$q->fetchAll(PDO::FETCH_NUM));
        $q=db()->prepare('SELECT code,name,recipe_unit FROM hospitality_ingredients WHERE company_id=? AND active=1 ORDER BY code');
        $q->execute([$companyId]); $ingredientCodes=array_merge([['Ingredient code','Ingredient name','Recipe unit']],$q->fetchAll(PDO::FETCH_NUM));
        $bytes=xlsx_build_sheets(['Recipes'=>[hospitality_recipe_import_headers()], 'Menu codes'=>$menuCodes, 'Ingredient codes'=>$ingredientCodes,
            'Instructions'=>[['Recipe upload'],['Enter one ingredient per row on Recipes. Repeat recipe details for every ingredient.'],['Use active codes from the Menu codes and Ingredient codes sheets.'],['Use a new recipe code. Existing recipes are never overwritten.'],['Dates: YYYY-MM-DD in AD. Quantities use the listed recipe unit.'],['Blank batch yield and portions default to 1; blank costs and wastage default to 0.'],['Upload, review the preview, then confirm. All recipes are saved as drafts.']]]);
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="recipe-template.xlsx"');
        echo $bytes; exit;
    }
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="recipe-template.csv"');
    $out=fopen('php://output','w'); fputcsv($out,hospitality_recipe_import_headers(),',','"','\\'); fclose($out); exit;
}

/** One of a fixed set, or the fallback — a query string never picks its own value. */
function jw_enum_like(?string $value, array $allowed, string $fallback): string
{
    $value = (string) $value;

    return in_array($value, $allowed, true) ? $value : $fallback;
}

// Uploaded day-sheets are held (web-inaccessible) between preview and post.
// A folder per company. It used to be one folder for everybody, so the Sheet
// Editor offered each company the sheets every other company had just uploaded.
$salesUploadRoot = __DIR__ . '/../uploads/hospitality-sales';
$salesUploadDir = $salesUploadRoot . '/company-' . $companyId;
// The same for a sheet half corrected: it stays with the company it was opened in.
if (isset($_SESSION['hospitality_sheet_editor'])
    && (int) ($_SESSION['hospitality_sheet_editor']['company_id'] ?? 0) !== $companyId) {
    unset($_SESSION['hospitality_sheet_editor']);
}

function hospitality_sales_prepare_dir(string $dir): void
{
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
    }
    $htaccess = $dir . '/.htaccess';
    if (!is_file($htaccess)) {
        file_put_contents($htaccess, "Require all denied\n");
    }
    foreach (glob($dir . '/*.{csv,xlsx,name}', GLOB_BRACE) ?: [] as $stale) {
        if (filemtime($stale) < time() - 6 * 3600) {
            @unlink($stale);
        }
    }
}

/**
 * One held sheet.
 *
 * An upload is now a PAIR — what was sold and how it was paid — so each token
 * can carry two files. $slot picks which: '' is the workbook (or the item-wise
 * sheet when the pair arrived as two CSVs), '-b' the second file.
 */
function hospitality_sales_stored_file(string $dir, string $token, string $slot = ''): ?array
{
    if (!preg_match('/^[a-f0-9]{40}$/', $token) || !in_array($slot, ['', '-b'], true)) {
        return null;
    }
    foreach (['xlsx', 'csv'] as $extension) {
        $path = $dir . '/' . $token . $slot . '.' . $extension;
        if (is_file($path)) {
            return ['path' => $path, 'extension' => $extension];
        }
    }

    return null;
}

/** Everything held under one token, removed together once it has been posted. */
function hospitality_sales_forget_upload(string $dir, string $token): void
{
    if (!preg_match('/^[a-f0-9]{40}$/', $token)) {
        return;
    }
    foreach (['', '-b'] as $slot) {
        foreach (['xlsx', 'csv'] as $extension) {
            @unlink($dir . '/' . $token . $slot . '.' . $extension);
        }
    }
    @unlink($dir . '/' . $token . '.name');
}

// Template downloads for the daily sales sheet.
if ($view === 'sales-upload' && isset($_GET['template'])) {
    $template = (string) $_GET['template'];
    // One workbook holding BOTH sheets is the template worth handing out: the
    // pair is reconciled against each other, and two loose files invite
    // uploading a mismatched set.
    if ($template === 'xlsx' && $hasXlsx) {
        $bytes = hospitality_workbook_template_xlsx();
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="daily-sales-template.xlsx"');
        header('Content-Length: ' . strlen($bytes));
        echo $bytes;
        exit;
    }
    if ($template === 'csv' || $template === 'csv-invoices') {
        $which = $template === 'csv-invoices' ? 'invoices' : 'items';
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="daily-sales-' . $which . '.csv"');
        echo hospitality_workbook_template_csv($which);
        exit;
    }
    redirect('admin/hospitality.php?view=sales-upload');
}

// Date filters are clamped into the selected fiscal year (rule 13).
$clampDate = static function (string $date) use ($fyStart, $fyEnd): string {
    if ($date === '' || $date < $fyStart) {
        return $fyStart;
    }
    return $date > $fyEnd ? $fyEnd : $date;
};
$todayInFy = $clampDate(date('Y-m-d'));
$rangeFrom = $clampDate(trim((string) ($_GET['from'] ?? date('Y-m-01'))));
$rangeTo = $clampDate(trim((string) ($_GET['to'] ?? $todayInFy)));
if ($rangeFrom > $rangeTo) {
    $rangeFrom = $rangeTo;
}

$disclaimer = 'Estimated and for management reference only. No accounting entry has been posted.';

/**
 * Bring recipe cost in line after sales were posted or taken out, and say in
 * words how it went. Never stands in the way of the posting it follows: the
 * sales are already in the books, and the cost can be worked out again later.
 */
$costFollowsSales = static function () use ($companyId, $fiscalYearId, $fyStart, $fyEnd, $userId): string {
    try {
        $costed = hospitality_costing_refresh($companyId, $fiscalYearId, $fyStart, $fyEnd, $userId);
    } catch (Throwable $costError) {
        error_log('Hospitality costing after posting: ' . $costError->getMessage());
        return ' The recipe cost could not be worked out just now; press Work out cost on the dashboard.';
    }
    if (!$costed['ok'] || (int) $costed['lines'] === 0) {
        return '';
    }
    return ' Recipe cost worked out for ' . (int) $costed['costed'] . ' of ' . (int) $costed['lines'] . ' line(s)'
        . ((int) $costed['costed'] < (int) $costed['lines'] ? ' — the dashboard lists what the rest still need.' : '.');
};

// ---------------------------------------------------------------------------
// POST actions
// ---------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string) ($_POST['action'] ?? '');
    $back = 'admin/hospitality.php?view=' . urlencode((string) ($_POST['back_view'] ?? $view));
    if (str_starts_with($action,'recipe_import_')) {
        require_permission('hospitality','edit');
        try {
            if ($action==='recipe_import_preview') {
                unset($_SESSION['hospitality_recipe_import']);
                $file=$_FILES['recipe_file'] ?? [];
                if (($file['error'] ?? UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK || !is_uploaded_file((string)($file['tmp_name'] ?? ''))) throw new RuntimeException('Choose a recipe workbook or CSV.');
                if ((int)$file['size']>5*1024*1024) throw new RuntimeException('Recipe uploads must be 5 MB or smaller.');
                $ext=strtolower(pathinfo((string)$file['name'],PATHINFO_EXTENSION));
                if (!in_array($ext,['xlsx','csv'],true)) throw new RuntimeException('Upload .xlsx or .csv.');
                if ($ext==='xlsx') {
                    if (!$hasXlsx) throw new RuntimeException('Excel support is unavailable. Use CSV.');
                    $zip=new ZipArchive();
                    if ($zip->open($file['tmp_name'])!==true) throw new RuntimeException('Invalid Excel workbook.');
                    try {
                        $expanded=0;
                        for($i=0;$i<$zip->numFiles;$i++) $expanded+=(int)$zip->statIndex($i)['size'];
                        if ($expanded>30*1024*1024 || $zip->numFiles>2000) throw new RuntimeException('Workbook is too large when expanded.');
                    } finally { $zip->close(); }
                }
                $rows=spreadsheet_read_rows($file['tmp_name'],$file['name'],1002);
                if (strlen(json_encode($rows,JSON_THROW_ON_ERROR))>1024*1024) throw new RuntimeException('Recipe content is too large. Split it into smaller uploads.');
                hospitality_recipe_import_preview($companyId,$rows);
                $_SESSION['hospitality_recipe_import']=['rows'=>$rows,'company_id'=>$companyId,'user_id'=>$userId,'fiscal_year_id'=>$fiscalYearId,'expires'=>time()+1800,'token'=>bin2hex(random_bytes(24))];
            } elseif (in_array($action,['recipe_import_confirm','recipe_import_cancel'],true)) {
                $held=$_SESSION['hospitality_recipe_import'] ?? [];
                if (($held['company_id'] ?? 0)!==$companyId || ($held['user_id'] ?? 0)!==$userId || ($held['fiscal_year_id'] ?? 0)!==$fiscalYearId
                    || ($held['expires'] ?? 0)<time() || !hash_equals((string)($held['token'] ?? ''),(string)($_POST['import_token'] ?? '')) || empty($held['token'])) throw new RuntimeException('Preview expired or company changed. Upload the file again.');
                if ($action==='recipe_import_confirm') {
                    $ids=hospitality_recipe_import_save($companyId,$held['rows'],$userId);
                    flash('success',count($ids).' recipe draft(s) imported.');
                }
                unset($_SESSION['hospitality_recipe_import']);
            } else throw new RuntimeException('Invalid recipe upload action.');
        } catch(Throwable $e) {
            flash('error',$e instanceof PDOException ? 'Could not import recipes. No recipes were saved; review the template and retry.' : $e->getMessage());
        }
        redirect('admin/hospitality.php?view=recipes');
    }

    // Only the recipe side of an ingredient is editable here. Its code, name,
    // category, purchase unit and cost belong to the inventory item and are
    // maintained there; this screen holds what inventory has no opinion about.
    if ($action === 'save_ingredient_recipe') {
        require_permission('hospitality', 'edit');
        $rows = (array) ($_POST['recipe'] ?? []);
        $saved = 0;
        $problems = [];
        $stmt = db()->prepare('UPDATE hospitality_ingredients
            SET recipe_unit = :runit, conversion_factor = :conv, wastage_pct = :wastage, yield_pct = :yield, updated_by = :by
            WHERE id = :id AND company_id = :cid');
        foreach ($rows as $rowId => $row) {
            $rowId = (int) $rowId;
            if ($rowId <= 0) {
                continue;
            }
            $recipeUnit = trim((string) ($row['recipe_unit'] ?? '')) ?: 'Unit';
            $conversion = round((float) ($row['conversion_factor'] ?? 0), 4);
            $wastage = round((float) ($row['wastage_pct'] ?? 0), 2);
            $yield = round((float) ($row['yield_pct'] ?? 100), 2);
            $label = trim((string) ($row['label'] ?? ('#' . $rowId)));
            if ($conversion <= 0) {
                $problems[] = $label . ': the conversion must be greater than zero.';
                continue;
            }
            if ($wastage < 0 || $wastage >= 100) {
                $problems[] = $label . ': wastage must be between 0% and below 100%.';
                continue;
            }
            if ($yield <= 0 || $yield > 100) {
                $problems[] = $label . ': yield must be above 0% and at most 100%.';
                continue;
            }
            $stmt->execute([
                'id' => $rowId, 'cid' => $companyId,
                'runit' => mb_substr($recipeUnit, 0, 40), 'conv' => $conversion,
                'wastage' => $wastage, 'yield' => $yield, 'by' => $userId,
            ]);
            $saved++;
        }
        if ($problems !== []) {
            flash('error', implode(' ', array_slice($problems, 0, 5)));
        } else {
            log_activity('hospitality_ingredient', $companyId, 'recipe_fields_updated', $saved . ' ingredient recipe setting(s) updated.', $userId);
            flash('success', $saved . ' ingredient' . ($saved === 1 ? '' : 's') . ' updated.');
        }
        redirect($back);
    }

    if ($action === 'sync_ingredients') {
        require_permission('hospitality', 'edit');
        $syncResult = hospitality_sync_ingredients_from_inventory($companyId, $userId);
        flash('success', 'Ingredient list refreshed from inventory — '
            . $syncResult['created'] . ' added, ' . $syncResult['updated'] . ' updated, '
            . $syncResult['restored'] . ' restored, ' . $syncResult['retired'] . ' retired.');
        redirect($back);
    }

    if ($action === 'save_ingredient') {
        require_permission('hospitality', 'edit');
        $ingredientId = (int) ($_POST['ingredient_id'] ?? 0);
        // Ingredients come from inventory items now; this path only still
        // exists to edit one typed in before that was true.
        if ($ingredientId <= 0) {
            flash('error', 'Ingredients are created by ticking "Use as a recipe ingredient" on an inventory item, not here.');
            redirect($back);
        }
        $code = strtoupper(trim((string) ($_POST['code'] ?? '')));
        $name = trim((string) ($_POST['name'] ?? ''));
        $conversion = round((float) ($_POST['conversion_factor'] ?? 0), 4);
        $cost = round((float) ($_POST['purchase_cost'] ?? 0), 4);
        $wastage = round((float) ($_POST['wastage_pct'] ?? 0), 2);
        $yield = round((float) ($_POST['yield_pct'] ?? 100), 2);
        $effectiveDate = trim((string) ($_POST['effective_date'] ?? ''));
        if ($code === '' || $name === '' || $effectiveDate === '') {
            flash('error', 'Code, name, and effective date are required.');
            redirect($back);
        }
        if ($conversion <= 0) {
            flash('error', 'The unit-conversion factor must be greater than zero.');
            redirect($back);
        }
        if ($cost < 0) {
            flash('error', 'The reference cost cannot be negative.');
            redirect($back);
        }
        if ($wastage < 0 || $wastage >= 100) {
            flash('error', 'Wastage must be between 0% and below 100%.');
            redirect($back);
        }
        if ($yield <= 0 || $yield > 100) {
            flash('error', 'Yield must be above 0% and at most 100%.');
            redirect($back);
        }
        $params = [
            'company_id' => $companyId, 'code' => $code, 'name' => $name,
            'name_np' => trim((string) ($_POST['name_np'] ?? '')) ?: null,
            'category' => trim((string) ($_POST['category'] ?? '')) ?: null,
            'purchase_unit' => trim((string) ($_POST['purchase_unit'] ?? 'unit')) ?: 'unit',
            'recipe_unit' => trim((string) ($_POST['recipe_unit'] ?? 'unit')) ?: 'unit',
            'conversion_factor' => $conversion,
            'purchase_cost' => $cost,
            'cost_source' => (string) ($_POST['cost_source'] ?? '') === 'latest_purchase' ? 'latest_purchase' : 'manual',
            'effective_date' => $effectiveDate,
            'wastage_pct' => $wastage, 'yield_pct' => $yield,
            'active' => isset($_POST['active']) ? 1 : 0,
            'notes' => trim((string) ($_POST['notes'] ?? '')) ?: null,
        ];
        try {
            if ($ingredientId > 0) {
                $oldStmt = db()->prepare('SELECT purchase_cost FROM hospitality_ingredients WHERE id = :id AND company_id = :cid');
                $oldStmt->execute(['id' => $ingredientId, 'cid' => $companyId]);
                $oldCost = $oldStmt->fetchColumn();
                if ($oldCost === false) {
                    flash('error', 'Ingredient not found for this client.');
                    redirect($back);
                }
                $params['id'] = $ingredientId;
                $params['updated_by'] = $userId;
                db()->prepare('UPDATE hospitality_ingredients SET code = :code, name = :name, name_np = :name_np, category = :category,
                        purchase_unit = :purchase_unit, recipe_unit = :recipe_unit, conversion_factor = :conversion_factor,
                        purchase_cost = :purchase_cost, cost_source = :cost_source, effective_date = :effective_date,
                        wastage_pct = :wastage_pct, yield_pct = :yield_pct, active = :active, notes = :notes, updated_by = :updated_by
                    WHERE id = :id AND company_id = :company_id')->execute($params);
                if (abs((float) $oldCost - $cost) > 0.00004) {
                    db()->prepare('INSERT INTO hospitality_ingredient_costs (company_id, ingredient_id, purchase_cost, effective_date, source, created_by)
                            VALUES (:cid, :iid, :cost, :d, :src, :by)')
                        ->execute(['cid' => $companyId, 'iid' => $ingredientId, 'cost' => $cost, 'd' => $effectiveDate, 'src' => $params['cost_source'], 'by' => $userId]);
                    log_activity('hospitality_ingredient', $ingredientId, 'cost_changed', $code . ' reference cost changed to ' . number_format($cost, 4) . ' effective ' . $effectiveDate . '.', $userId);
                }
                log_activity('hospitality_ingredient', $ingredientId, 'updated', 'Ingredient ' . $code . ' updated.', $userId);
            } else {
                $params['created_by'] = $userId;
                db()->prepare('INSERT INTO hospitality_ingredients (company_id, code, name, name_np, category, purchase_unit, recipe_unit,
                        conversion_factor, purchase_cost, cost_source, effective_date, wastage_pct, yield_pct, active, notes, created_by)
                    VALUES (:company_id, :code, :name, :name_np, :category, :purchase_unit, :recipe_unit,
                        :conversion_factor, :purchase_cost, :cost_source, :effective_date, :wastage_pct, :yield_pct, :active, :notes, :created_by)')->execute($params);
                $ingredientId = (int) db()->lastInsertId();
                db()->prepare('INSERT INTO hospitality_ingredient_costs (company_id, ingredient_id, purchase_cost, effective_date, source, created_by)
                        VALUES (:cid, :iid, :cost, :d, :src, :by)')
                    ->execute(['cid' => $companyId, 'iid' => $ingredientId, 'cost' => $cost, 'd' => $effectiveDate, 'src' => $params['cost_source'], 'by' => $userId]);
                log_activity('hospitality_ingredient', $ingredientId, 'created', 'Ingredient ' . $code . ' created.', $userId);
            }
            flash('success', 'Ingredient saved (reference costing only — inventory is untouched).');
        } catch (Throwable $exception) {
            flash('error', (string) $exception->getCode() === '23000' ? 'That ingredient code already exists for this client.' : 'Could not save the ingredient.');
        }
        redirect($back);
    }

    if ($action === 'save_menu_item') {
        require_permission('hospitality', 'edit');
        $menuItemId = (int) ($_POST['menu_item_id'] ?? 0);
        $code = strtoupper(trim((string) ($_POST['code'] ?? '')));
        $name = trim((string) ($_POST['name'] ?? ''));
        if ($code === '' || $name === '') {
            flash('error', 'Menu item code and name are required.');
            redirect($back);
        }
        $categories = ['Food', 'Beverage', 'Bakery', 'Bar', 'Catering', 'Accommodation Add-ons', 'Other'];
        $params = [
            'company_id' => $companyId, 'code' => $code, 'name' => $name,
            'name_np' => trim((string) ($_POST['name_np'] ?? '')) ?: null,
            'category' => in_array((string) ($_POST['category'] ?? ''), $categories, true) ? (string) $_POST['category'] : 'Food',
            'standard_price' => max(0.0, round((float) ($_POST['standard_price'] ?? 0), 2)),
            'unit_of_sale' => trim((string) ($_POST['unit_of_sale'] ?? 'plate')) ?: 'plate',
            'tax_inclusive' => isset($_POST['tax_inclusive']) ? 1 : 0,
            'active' => isset($_POST['active']) ? 1 : 0,
            'notes' => trim((string) ($_POST['notes'] ?? '')) ?: null,
        ];
        try {
            if ($menuItemId > 0) {
                $params['id'] = $menuItemId;
                $params['updated_by'] = $userId;
                db()->prepare('UPDATE hospitality_menu_items SET code = :code, name = :name, name_np = :name_np, category = :category,
                        standard_price = :standard_price, unit_of_sale = :unit_of_sale, tax_inclusive = :tax_inclusive,
                        active = :active, notes = :notes, updated_by = :updated_by
                    WHERE id = :id AND company_id = :company_id')->execute($params);
                log_activity('hospitality_menu_item', $menuItemId, 'updated', 'Menu item ' . $code . ' updated.', $userId);
            } else {
                $params['created_by'] = $userId;
                db()->prepare('INSERT INTO hospitality_menu_items (company_id, code, name, name_np, category, standard_price, unit_of_sale, tax_inclusive, active, notes, created_by)
                    VALUES (:company_id, :code, :name, :name_np, :category, :standard_price, :unit_of_sale, :tax_inclusive, :active, :notes, :created_by)')->execute($params);
                log_activity('hospitality_menu_item', (int) db()->lastInsertId(), 'created', 'Menu item ' . $code . ' created.', $userId);
            }
            flash('success', 'Menu item saved.');
        } catch (Throwable $exception) {
            flash('error', (string) $exception->getCode() === '23000' ? 'That menu item code already exists for this client.' : 'Could not save the menu item.');
        }
        redirect($back);
    }

    if ($action === 'save_recipe') {
        require_permission('hospitality', 'edit');
        $recipeId = (int) ($_POST['recipe_id'] ?? 0);
        $menuItemId = (int) ($_POST['menu_item_id'] ?? 0);
        $miStmt = db()->prepare('SELECT id FROM hospitality_menu_items WHERE id = :id AND company_id = :cid');
        $miStmt->execute(['id' => $menuItemId, 'cid' => $companyId]);
        if (!$miStmt->fetchColumn()) {
            flash('error', 'Pick a menu item of this client.');
            redirect($back);
        }
        $recipeName = trim((string) ($_POST['name'] ?? ''));
        $effectiveFrom = trim((string) ($_POST['effective_from'] ?? ''));
        $portions = round((float) ($_POST['portions'] ?? 0), 3);
        $prepWastage = round((float) ($_POST['prep_wastage_pct'] ?? 0), 2);
        if ($recipeName === '' || $effectiveFrom === '') {
            flash('error', 'Recipe name and effective-from date are required.');
            redirect($back);
        }
        if ($prepWastage < 0 || $prepWastage >= 100) {
            flash('error', 'Preparation wastage must be between 0% and below 100%.');
            redirect($back);
        }
        $params = [
            'company_id' => $companyId, 'menu_item_id' => $menuItemId,
            'code' => trim((string) ($_POST['code'] ?? '')) ?: null,
            'name' => $recipeName,
            'effective_from' => $effectiveFrom,
            'effective_to' => trim((string) ($_POST['effective_to'] ?? '')) ?: null,
            'yield_qty' => max(0.0, round((float) ($_POST['yield_qty'] ?? 1), 3)),
            'portions' => max(0.0, $portions),
            'portion_size' => trim((string) ($_POST['portion_size'] ?? '')) ?: null,
            'prep_wastage_pct' => $prepWastage,
            'packaging_cost' => max(0.0, round((float) ($_POST['packaging_cost'] ?? 0), 2)),
            'other_cost' => max(0.0, round((float) ($_POST['other_cost'] ?? 0), 2)),
            'notes' => trim((string) ($_POST['notes'] ?? '')) ?: null,
        ];
        $pdo = db();
        $pdo->beginTransaction();
        try {
            if ($recipeId > 0) {
                $lockStmt = $pdo->prepare('SELECT status FROM hospitality_recipes WHERE id = :id AND company_id = :cid LIMIT 1');
                $lockStmt->execute(['id' => $recipeId, 'cid' => $companyId]);
                $recipeStatus = (string) ($lockStmt->fetchColumn() ?: '');
                if ($recipeStatus === '') {
                    throw new RuntimeException('Recipe not found for this client.');
                }
                if ($recipeStatus !== 'draft') {
                    throw new RuntimeException('Only DRAFT recipes can be edited. Create a new version instead — history stays intact.');
                }
                $params['id'] = $recipeId;
                $params['updated_by'] = $userId;
                $pdo->prepare('UPDATE hospitality_recipes SET menu_item_id = :menu_item_id, code = :code, name = :name,
                        effective_from = :effective_from, effective_to = :effective_to, yield_qty = :yield_qty,
                        portions = :portions, portion_size = :portion_size, prep_wastage_pct = :prep_wastage_pct,
                        packaging_cost = :packaging_cost, other_cost = :other_cost, notes = :notes, updated_by = :updated_by
                    WHERE id = :id AND company_id = :company_id')->execute($params);
                $pdo->prepare('DELETE FROM hospitality_recipe_lines WHERE recipe_id = :rid')->execute(['rid' => $recipeId]);
            } else {
                $verStmt = $pdo->prepare('SELECT COALESCE(MAX(version), 0) + 1 FROM hospitality_recipes WHERE menu_item_id = :mid');
                $verStmt->execute(['mid' => $menuItemId]);
                $params['version'] = (int) $verStmt->fetchColumn();
                $params['created_by'] = $userId;
                $pdo->prepare('INSERT INTO hospitality_recipes (company_id, menu_item_id, code, name, version, effective_from, effective_to,
                        yield_qty, portions, portion_size, prep_wastage_pct, packaging_cost, other_cost, status, notes, created_by)
                    VALUES (:company_id, :menu_item_id, :code, :name, :version, :effective_from, :effective_to,
                        :yield_qty, :portions, :portion_size, :prep_wastage_pct, :packaging_cost, :other_cost, \'draft\', :notes, :created_by)')->execute($params);
                $recipeId = (int) $pdo->lastInsertId();
            }
            $ingredientIds = (array) ($_POST['line_ingredient'] ?? []);
            $quantities = (array) ($_POST['line_qty'] ?? []);
            $lineNotes = (array) ($_POST['line_notes'] ?? []);
            $insertLine = $pdo->prepare('INSERT INTO hospitality_recipe_lines (recipe_id, ingredient_id, quantity, unit, notes)
                SELECT :rid, i.id, :qty, i.recipe_unit, :notes FROM hospitality_ingredients i WHERE i.id = :iid AND i.company_id = :cid');
            foreach ($ingredientIds as $index => $rawIngredientId) {
                $iid = (int) $rawIngredientId;
                $qty = round((float) ($quantities[$index] ?? 0), 4);
                if ($iid <= 0 || $qty <= 0) {
                    continue;
                }
                $insertLine->execute(['rid' => $recipeId, 'qty' => $qty, 'notes' => trim((string) ($lineNotes[$index] ?? '')) ?: null, 'iid' => $iid, 'cid' => $companyId]);
            }
            $pdo->commit();
            log_activity('hospitality_recipe', $recipeId, 'saved', 'Recipe draft saved for menu item #' . $menuItemId . '.', $userId);
            flash('success', 'Recipe saved as draft. Review the cost sheet, then activate it.');
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            flash('error', 'Could not save the recipe: ' . $exception->getMessage());
        }
        redirect('admin/hospitality.php?view=recipes&recipe=' . $recipeId);
    }

    if ($action === 'recipe_status') {
        require_permission('hospitality', 'edit');
        $recipeId = (int) ($_POST['recipe_id'] ?? 0);
        $target = (string) ($_POST['target'] ?? '');
        $recipe = hospitality_recipe($recipeId);
        if (!$recipe || (int) $recipe['company_id'] !== $companyId) {
            flash('error', 'Recipe not found for this client.');
            redirect($back);
        }
        if ($target === 'activate') {
            $costCheck = hospitality_recipe_cost($recipeId, (string) $recipe['effective_from'], $settings);
            if ((float) $recipe['portions'] <= 0) {
                flash('error', 'A recipe with zero portions cannot be activated.');
                redirect('admin/hospitality.php?view=recipes&recipe=' . $recipeId);
            }
            if (!$costCheck['ok']) {
                flash('error', 'Fix these before activation: ' . implode(' | ', array_slice($costCheck['errors'], 0, 4)));
                redirect('admin/hospitality.php?view=recipes&recipe=' . $recipeId);
            }
            $pdo = db();
            $pdo->beginTransaction();
            try {
                // Supersede any overlapping active version: its effective_to is
                // closed the day before this one starts (history preserved).
                $pdo->prepare("UPDATE hospitality_recipes SET effective_to = DATE_SUB(:from, INTERVAL 1 DAY), updated_by = :by
                        WHERE menu_item_id = :mid AND status = 'active' AND id <> :id
                          AND (effective_to IS NULL OR effective_to >= :from2)")
                    ->execute(['from' => $recipe['effective_from'], 'by' => $userId, 'mid' => (int) $recipe['menu_item_id'], 'id' => $recipeId, 'from2' => $recipe['effective_from']]);
                $pdo->prepare("UPDATE hospitality_recipes SET status = 'active', updated_by = :by WHERE id = :id")
                    ->execute(['by' => $userId, 'id' => $recipeId]);
                $pdo->commit();
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                flash('error', 'Could not activate: ' . $exception->getMessage());
                redirect('admin/hospitality.php?view=recipes&recipe=' . $recipeId);
            }
            log_activity('hospitality_recipe', $recipeId, 'activated', 'Recipe v' . $recipe['version'] . ' activated for ' . $recipe['menu_item_name'] . ' from ' . $recipe['effective_from'] . ' (previous versions superseded, history preserved).', $userId);
            flash('success', 'Recipe activated. Old reports keep their snapshots.');
        } elseif ($target === 'archive') {
            db()->prepare("UPDATE hospitality_recipes SET status = 'archived', updated_by = :by WHERE id = :id AND company_id = :cid")
                ->execute(['by' => $userId, 'id' => $recipeId, 'cid' => $companyId]);
            log_activity('hospitality_recipe', $recipeId, 'archived', 'Recipe v' . $recipe['version'] . ' archived.', $userId);
            flash('success', 'Recipe archived (kept for history — never deleted).');
        } elseif ($target === 'duplicate') {
            $pdo = db();
            $pdo->beginTransaction();
            try {
                $verStmt = $pdo->prepare('SELECT COALESCE(MAX(version), 0) + 1 FROM hospitality_recipes WHERE menu_item_id = :mid');
                $verStmt->execute(['mid' => (int) $recipe['menu_item_id']]);
                $newVersion = (int) $verStmt->fetchColumn();
                $pdo->prepare("INSERT INTO hospitality_recipes (company_id, menu_item_id, code, name, version, effective_from, effective_to,
                        yield_qty, portions, portion_size, prep_wastage_pct, packaging_cost, other_cost, status, notes, created_by)
                    SELECT company_id, menu_item_id, code, name, :v, effective_from, NULL, yield_qty, portions, portion_size,
                        prep_wastage_pct, packaging_cost, other_cost, 'draft', notes, :by
                    FROM hospitality_recipes WHERE id = :id")->execute(['v' => $newVersion, 'by' => $userId, 'id' => $recipeId]);
                $newId = (int) $pdo->lastInsertId();
                $pdo->prepare('INSERT INTO hospitality_recipe_lines (recipe_id, ingredient_id, quantity, unit, notes)
                    SELECT :new, ingredient_id, quantity, unit, notes FROM hospitality_recipe_lines WHERE recipe_id = :old')
                    ->execute(['new' => $newId, 'old' => $recipeId]);
                $pdo->commit();
                log_activity('hospitality_recipe', $newId, 'created', 'Recipe duplicated from v' . $recipe['version'] . ' as draft v' . $newVersion . '.', $userId);
                flash('success', 'New draft version v' . $newVersion . ' created from this recipe.');
                redirect('admin/hospitality.php?view=recipes&recipe=' . $newId);
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                flash('error', 'Could not duplicate: ' . $exception->getMessage());
            }
        }
        redirect('admin/hospitality.php?view=recipes&recipe=' . $recipeId);
    }

    if (in_array($action, ['delete_sales_vouchers', 'sales_upload_file', 'sales_upload_commit', 'sheet_editor_post'], true)) require_voucher_type('sales');

    if ($action === 'delete_sales_vouchers') {
        // Removing a posting is an accounting act, not a housekeeping one, so
        // it needs the permission that posts as well as the one that runs this
        // module.
        require_permission('hospitality', 'post');
        require_permission('accounting', 'post');
        // A tick can carry several vouchers when the report is grouped, so the
        // values arrive comma-separated and are flattened here.
        $selectedVouchers = [];
        foreach ((array) ($_POST['voucher_ids'] ?? []) as $selection) {
            foreach (explode(',', (string) $selection) as $rawVoucherId) {
                $selectedVoucherId = (int) trim($rawVoucherId);
                if ($selectedVoucherId > 0) {
                    $selectedVouchers[$selectedVoucherId] = true;
                }
            }
        }
        $backToReport = 'admin/hospitality.php?view=sales-upload&report=' . urlencode((string) ($_POST['report'] ?? 'sheet'))
            . '&rfrom=' . urlencode((string) ($_POST['rfrom'] ?? '')) . '&rto=' . urlencode((string) ($_POST['rto'] ?? ''));
        if ($selectedVouchers === []) {
            flash('error', 'Nothing was selected, so nothing was deleted.');
            redirect($backToReport);
        }
        try {
            $deleteResult = hospitality_sales_delete_vouchers($companyId, array_keys($selectedVouchers), $userId);
        } catch (Throwable $deleteException) {
            flash('error', 'Nothing was deleted: ' . $deleteException->getMessage());
            redirect($backToReport);
        }
        log_activity('hospitality_sales_upload', $companyId, 'deleted',
            $deleteResult['deleted'] . ' daily sales voucher(s) deleted with '
                . $deleteResult['lines'] . ' item line(s) and ' . $deleteResult['invoices'] . ' invoice line(s).', $userId);
        // Whatever was refused is named. A silent partial delete is how
        // somebody comes back a week later to find half a period still posted.
        $skippedNote = '';
        if ($deleteResult['skipped'] !== []) {
            $skippedReasons = [];
            foreach ($deleteResult['skipped'] as $skippedId => $skippedWhy) {
                $skippedReasons[] = '#' . $skippedId . ' — ' . $skippedWhy;
            }
            $skippedNote = ' ' . count($deleteResult['skipped']) . ' left alone: ' . implode('; ', $skippedReasons);
        }
        if ($deleteResult['deleted'] === 0) {
            flash('error', 'Nothing was deleted.' . $skippedNote);
        } else {
            flash('success', $deleteResult['deleted'] . ' daily voucher(s) deleted — '
                . $deleteResult['lines'] . ' item line(s) and ' . $deleteResult['invoices'] . ' invoice line(s) went with them'
                . ($deleteResult['uploads'] > 0 ? ', and ' . $deleteResult['uploads'] . ' upload batch(es) are now empty and removed' : '')
                . '.' . $skippedNote);
            $costFollowsSales();
        }
        redirect($backToReport);
    }

    if ($action === 'save_settings') {
        require_permission('hospitality', 'edit');
        $old = $settings;
        db()->prepare('UPDATE hospitality_settings SET cost_source = :src, costing_basis = :basis,
                include_invoice_discount = :disc, net_of_vat = :vat, include_packaging = :pack, packaging_pct = :packp,
                include_kitchen_wastage = :kw, kitchen_wastage_pct = :kwp, include_other_variable = :ov, other_variable_pct = :ovp,
                cost_precision = :cp, display_precision = :dp, dashboard_range = :dr, updated_by = :by
            WHERE company_id = :cid')
            ->execute([
                'src' => (string) ($_POST['cost_source'] ?? '') === 'latest_purchase' ? 'latest_purchase' : 'manual',
                'basis' => (string) ($_POST['costing_basis'] ?? '') === 'calculation_date' ? 'calculation_date' : 'sale_date',
                'disc' => isset($_POST['include_invoice_discount']) ? 1 : 0,
                'vat' => isset($_POST['net_of_vat']) ? 1 : 0,
                'pack' => isset($_POST['include_packaging']) ? 1 : 0,
                'packp' => max(0.0, min(99.99, round((float) ($_POST['packaging_pct'] ?? 0), 2))),
                'kw' => isset($_POST['include_kitchen_wastage']) ? 1 : 0,
                'kwp' => max(0.0, min(99.99, round((float) ($_POST['kitchen_wastage_pct'] ?? 0), 2))),
                'ov' => isset($_POST['include_other_variable']) ? 1 : 0,
                'ovp' => max(0.0, min(99.99, round((float) ($_POST['other_variable_pct'] ?? 0), 2))),
                'cp' => max(0, min(4, (int) ($_POST['cost_precision'] ?? 2))),
                'dp' => max(0, min(4, (int) ($_POST['display_precision'] ?? 2))),
                'dr' => in_array((string) ($_POST['dashboard_range'] ?? ''), ['today', 'week', 'month', 'fiscal_year'], true) ? (string) $_POST['dashboard_range'] : 'month',
                'by' => $userId, 'cid' => $companyId,
            ]);
        log_activity('hospitality_settings', $companyId, 'updated', 'Hospitality settings updated.', $userId);
        log_field_changes('hospitality_settings', $companyId, $old, hospitality_settings($companyId), $companyId, $userId);
        flash('success', 'Settings saved.');
        redirect('admin/hospitality.php?view=settings');
    }

    // ONE form saves the whole ledger mapping: the default/fallback row, the
    // VAT settings, every existing category row (inline edits + active flag)
    // and an optional new category row — all together, all validated first.
    if ($action === 'save_inventory_mapping') {
        require_permission('hospitality', 'edit');
        $mapNow = inventory_mapping_rows($companyId);
        $mapSaved = 0;
        $mapErrors = [];
        foreach ((array) ($_POST['ledger'] ?? []) as $mapPurpose => $mapLedger) {
            // Only what was changed is written; the rest is left exactly as it is.
            if ((int) $mapLedger === (int) ($mapNow[(string) $mapPurpose]['ledger_id'] ?? 0)) {
                continue;
            }
            try {
                inventory_mapping_save($companyId, (string) $mapPurpose, (int) $mapLedger, $userId);
                $mapSaved++;
            } catch (Throwable $mapException) {
                $mapErrors[] = $mapException->getMessage();
            }
        }
        if ($mapErrors !== []) {
            flash('error', implode(' ', $mapErrors));
        }
        if ($mapSaved > 0 || $mapErrors === []) {
            flash($mapSaved > 0 ? 'success' : 'info', $mapSaved > 0 ? $mapSaved . ' stock ledger(s) saved.' : 'Nothing was changed.');
        }
        redirect('admin/hospitality.php?view=settings');
    }

    if ($action === 'autocreate_inventory_mapping') {
        require_permission('hospitality', 'edit');
        $res = inventory_mapping_autocreate($companyId, $userId);
        if ($res['errors'] !== []) { flash('error', implode(' ', $res['errors'])); }
        flash($res['mapped'] === [] ? 'info' : 'success', $res['mapped'] === []
            ? 'Every inventory purpose was already mapped.'
            : count($res['created']) . ' opened, ' . count($res['mapped']) . ' mapped, ' . count($res['skipped']) . ' left as set.');
        redirect('admin/hospitality.php?view=settings');
    }

    if ($action === 'save_ledger_mapping') {
        require_permission('hospitality', 'edit');

        $checkLedger = static function (int $ledgerId, string $label) use ($companyId): ?int {
            if ($ledgerId <= 0) {
                return null;
            }
            if (hospitality_posting_ledger($companyId, $ledgerId) === null) {
                flash('error', $label . ' must be an active ledger of this company.');
                redirect($back);
            }
            return $ledgerId;
        };

        $defaultSales = $checkLedger((int) ($_POST['post_sales_ledger_id'] ?? 0), 'The default Sales ledger');
        $vatLedger = $checkLedger((int) ($_POST['post_vat_ledger_id'] ?? 0), 'The VAT payable ledger');
        // The receivable and discount ledgers are no longer on the form: the
        // two-sheet upload takes its debit from the invoice sheet and nets
        // discount into the sales credit. A field the form does not send KEEPS
        // what is stored rather than being cleared — the single-sheet path
        // still reads them, and silently wiping a tenant's setup because a
        // column left the screen would be its own kind of bug.
        $defaultReceivable = array_key_exists('post_receivable_ledger_id', $_POST)
            ? $checkLedger((int) $_POST['post_receivable_ledger_id'], 'The default Receivable ledger')
            : ((int) ($settings['post_receivable_ledger_id'] ?? 0) ?: null);
        $defaultDiscount = array_key_exists('post_discount_ledger_id', $_POST)
            ? $checkLedger((int) $_POST['post_discount_ledger_id'], 'The default Discount ledger')
            : ((int) ($settings['post_discount_ledger_id'] ?? 0) ?: null);

        // Validate every category row before anything is written.
        $mapIds = (array) ($_POST['map_id'] ?? []);
        $mapNames = (array) ($_POST['map_category'] ?? []);
        $mapSales = (array) ($_POST['map_sales_ledger'] ?? []);
        $mapReceivable = (array) ($_POST['map_receivable_ledger'] ?? []);
        $mapDiscount = (array) ($_POST['map_discount_ledger'] ?? []);
        $mapNotes = (array) ($_POST['map_notes'] ?? []);
        $mapActive = (array) ($_POST['map_active'] ?? []);
        // One read, so a row whose receivable/discount is not on the form can
        // keep the one it already has.
        $existingMapLedgers = [];
        if ($mapReceivable === [] || $mapDiscount === []) {
            $existingStmt = db()->prepare('SELECT id, receivable_ledger_id, discount_ledger_id
                FROM hospitality_sales_ledger_maps WHERE company_id = :cid');
            $existingStmt->execute(['cid' => $companyId]);
            foreach ($existingStmt->fetchAll(PDO::FETCH_ASSOC) as $existingRow) {
                $existingMapLedgers[(int) $existingRow['id']] = $existingRow;
            }
        }
        $rowsToSave = [];
        $seenNames = [];
        foreach ($mapIds as $index => $rawMapId) {
            $mapId = (int) $rawMapId;
            $name = trim((string) ($mapNames[$index] ?? ''));
            if ($mapId <= 0 && $name === '') {
                continue; // untouched blank "add" row
            }
            if ($name === '') {
                flash('error', 'A category row is missing its name — every row needs the category exactly as written in the sheet.');
                redirect($back);
            }
            $norm = hospitality_sales_norm($name);
            if (isset($seenNames[$norm])) {
                flash('error', 'Two rows use the same category name "' . $name . '" — merge them into one row.');
                redirect($back);
            }
            $seenNames[$norm] = true;
            $salesId = $checkLedger((int) ($mapSales[$index] ?? 0), 'The sales ledger for "' . $name . '"');
            if ($salesId === null) {
                flash('error', 'Category "' . $name . '" needs a sales ledger.');
                redirect($back);
            }
            $rowsToSave[] = [
                'id' => $mapId,
                'name' => $name,
                'norm' => $norm,
                'sales' => $salesId,
                // Absent from the form: keep whatever the row already holds.
                'recv' => array_key_exists($index, $mapReceivable)
                    ? $checkLedger((int) $mapReceivable[$index], 'The receivable ledger for "' . $name . '"')
                    : ((int) ($existingMapLedgers[$mapId]['receivable_ledger_id'] ?? 0) ?: null),
                'disc' => array_key_exists($index, $mapDiscount)
                    ? $checkLedger((int) $mapDiscount[$index], 'The discount ledger for "' . $name . '"')
                    : ((int) ($existingMapLedgers[$mapId]['discount_ledger_id'] ?? 0) ?: null),
                'notes' => trim((string) ($mapNotes[$index] ?? '')) ?: null,
                'active' => isset($mapActive[$index]) ? 1 : 0,
            ];
        }

        $old = $settings;
        $pdo = db();
        $pdo->beginTransaction();
        try {
            $pdo->prepare('UPDATE hospitality_settings SET post_sales_ledger_id = :sales, post_vat_ledger_id = :vat,
                    post_discount_ledger_id = :disc, post_receivable_ledger_id = :recv,
                    post_vat_rate = :rate, post_amount_includes_vat = :incl, updated_by = :by
                WHERE company_id = :cid')
                ->execute([
                    'sales' => $defaultSales, 'vat' => $vatLedger, 'disc' => $defaultDiscount, 'recv' => $defaultReceivable,
                    'rate' => max(0.0, min(99.99, round((float) ($_POST['post_vat_rate'] ?? 13), 2))),
                    // Not on the form any more: the two-sheet upload reads the
                    // Taxable Sales and VAT columns the sheet actually carries,
                    // so there is nothing to infer. Kept as stored for the
                    // single-sheet path, which still extracts VAT itself.
                    'incl' => (int) ($settings['post_amount_includes_vat'] ?? 1),
                    'by' => $userId, 'cid' => $companyId,
                ]);

            $updateRow = $pdo->prepare('UPDATE hospitality_sales_ledger_maps
                    SET match_value = :norm, display_value = :disp, sales_ledger_id = :sales,
                        receivable_ledger_id = :recv, discount_ledger_id = :disc, notes = :notes, active = :active
                    WHERE id = :id AND company_id = :cid');
            $insertRow = $pdo->prepare('INSERT INTO hospitality_sales_ledger_maps
                        (company_id, map_type, match_value, display_value, sales_ledger_id, receivable_ledger_id, discount_ledger_id, active, notes, created_by)
                    VALUES (:cid, \'category\', :norm, :disp, :sales, :recv, :disc, :active, :notes, :by)
                    ON DUPLICATE KEY UPDATE display_value = VALUES(display_value), sales_ledger_id = VALUES(sales_ledger_id),
                        receivable_ledger_id = VALUES(receivable_ledger_id), discount_ledger_id = VALUES(discount_ledger_id),
                        active = VALUES(active), notes = VALUES(notes)');
            foreach ($rowsToSave as $row) {
                $params = [
                    'norm' => $row['norm'], 'disp' => mb_substr($row['name'], 0, 160), 'sales' => $row['sales'],
                    'recv' => $row['recv'], 'disc' => $row['disc'], 'notes' => $row['notes'], 'active' => $row['active'],
                ];
                if ($row['id'] > 0) {
                    $updateRow->execute($params + ['id' => $row['id'], 'cid' => $companyId]);
                } else {
                    $insertRow->execute($params + ['cid' => $companyId, 'by' => $userId]);
                }
            }
            $pdo->commit();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            flash('error', (string) $exception->getCode() === '23000'
                ? 'Two rows ended up with the same category name — rename one of them and save again.'
                : 'Could not save the ledger mapping: ' . $exception->getMessage());
            redirect($back);
        }
        log_activity('hospitality_ledger_map', $companyId, 'saved',
            'Hospitality ledger mapping saved: defaults + VAT + ' . count($rowsToSave) . ' category row(s).', $userId);
        log_field_changes('hospitality_settings', $companyId, $old, hospitality_settings($companyId), $companyId, $userId);
        flash('success', 'Ledger mapping saved (' . count($rowsToSave) . ' category row(s) + defaults & VAT). Uploaded day-sheets will post with it.');
        redirect('admin/hospitality.php?view=sales-upload');
    }

    // Recipe cost of the uploaded sales, a day at a time: the days still waiting,
    // or every day of the period after a recipe or price has changed. What each
    // day said before goes to hospitality_recalc_history first.
    if ($action === 'work_out_cost') {
        require_permission('hospitality', 'create');
        $costFrom = $clampDate(trim((string) ($_POST['from'] ?? '')) ?: $fyStart);
        $costTo = $clampDate(trim((string) ($_POST['to'] ?? '')) ?: $fyEnd);
        $everyDay = (string) ($_POST['every_day'] ?? '') === '1';
        $costBack = in_array((string) ($_POST['back_view'] ?? ''), ['dashboard', 'reports', 'sales-upload'], true) ? (string) $_POST['back_view'] : 'dashboard';
        $costed = hospitality_costing_refresh($companyId, $fiscalYearId, $costFrom, $costTo, $userId, $everyDay,
            $everyDay ? 'Worked out again with current recipes' : '');
        if (!$costed['ok']) {
            flash('error', (string) $costed['error']);
        } elseif ((int) $costed['lines'] === 0) {
            flash('info', 'The cost of every day in this period is already worked out.');
        } else {
            $left = (int) $costed['lines'] - (int) $costed['costed'];
            $daysLeft = (int) ($costed['left'] ?? 0);
            flash('success', 'Cost worked out for ' . count($costed['runs']) . ' day(s): ' . (int) $costed['costed'] . ' of ' . (int) $costed['lines'] . ' lines have a cost.'
                . ($left > 0 ? ' The other ' . $left . ' are listed under "Dishes without a cost" with what each one needs.' : '')
                . ($daysLeft > 0 ? ' ' . $daysLeft . ' day(s) are still to do: press Work out cost again.' : ''));
        }
        redirect('admin/hospitality.php?' . http_build_query(['view' => $costBack] + ($costBack === 'reports' ? ['from' => $costFrom, 'to' => $costTo] : [])));
    }

    if ($action === 'delete_costing_run') {
        require_permission('hospitality', 'adjust');
        $runId = (int) ($_POST['run_id'] ?? 0);
        if (hospitality_run_delete($companyId, $runId, $userId, trim((string) ($_POST['reason'] ?? '')))) {
            flash('success', 'Cost for that day removed. Its last totals are kept in the history.');
        } else {
            flash('error', 'That day was not found for this company.');
        }
        redirect('admin/hospitality.php?view=sales-upload');
    }

    if ($action === 'sales_upload_file') {
        require_permission('hospitality', 'create');
        hospitality_sales_prepare_dir($salesUploadRoot);
        hospitality_sales_prepare_dir($salesUploadDir);
        $token = bin2hex(random_bytes(20));

        // The pair may arrive as one workbook holding both sheets, or as two
        // files. The second input is optional for exactly that reason.
        $checkFile = static function (?array $file, bool $required) use ($hasXlsx): array {
            $errorCode = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
            if ($errorCode === UPLOAD_ERR_NO_FILE || (int) ($file['size'] ?? 0) <= 0) {
                return $required
                    ? ['error' => 'Choose an Excel (.xlsx) or CSV sales sheet to upload.']
                    : ['skip' => true];
            }
            if ($errorCode !== UPLOAD_ERR_OK) {
                return ['error' => 'The file did not upload cleanly. Try again.'];
            }
            if ((int) $file['size'] > 10 * 1024 * 1024) {
                return ['error' => 'The file is larger than 10 MB.'];
            }
            $extension = strtolower((string) pathinfo((string) ($file['name'] ?? ''), PATHINFO_EXTENSION));
            if (!in_array($extension, ['xlsx', 'csv'], true)) {
                return ['error' => $extension === 'xls'
                    ? 'Legacy .xls files are not supported — open the file in Excel and save it as .xlsx or .csv.'
                    : 'Only .xlsx and .csv files can be uploaded.'];
            }
            if ($extension === 'xlsx' && !$hasXlsx) {
                return ['error' => 'This server cannot read .xlsx files (PHP zip extension missing). Save the sheets as .csv and upload those instead.'];
            }

            return ['extension' => $extension];
        };

        foreach ([['sales_file', '', true], ['sales_file_2', '-b', false]] as [$field, $slot, $required]) {
            $file = $_FILES[$field] ?? null;
            $checked = $checkFile($file, $required);
            if (isset($checked['skip'])) {
                continue;
            }
            if (isset($checked['error'])) {
                hospitality_sales_forget_upload($salesUploadDir, $token);
                flash('error', (string) $checked['error']);
                redirect('admin/hospitality.php?view=sales-upload');
            }
            if (!move_uploaded_file((string) $file['tmp_name'], $salesUploadDir . '/' . $token . $slot . '.' . $checked['extension'])) {
                hospitality_sales_forget_upload($salesUploadDir, $token);
                flash('error', 'The uploaded file could not be stored. Try again.');
                redirect('admin/hospitality.php?view=sales-upload');
            }
            if ($slot === '') {
                // Original file name is kept beside the sheet for the audit batch.
                @file_put_contents($salesUploadDir . '/' . $token . '.name', mb_substr((string) $file['name'], 0, 255));
            }
        }
        redirect('admin/hospitality.php?view=sales-upload&token=' . $token);
    }

    // The sheet editor works on rows, not on the file. A correction typed here
    // is checked by the very code that rejected it on the way in, and posted
    // from what is on screen -- the held file is never rewritten, because a
    // spreadsheet that no longer matches what was uploaded is its own problem.
    if ($action === 'sheet_editor_check' || $action === 'sheet_editor_post') {
        require_permission('hospitality', 'create');
        // Two tabs open on two companies: the rows on this form belong to the
        // company it was drawn for, and must never be saved into another.
        if ((int) ($_POST['sheet_company'] ?? 0) !== $companyId) {
            flash('error', 'That sheet belongs to another company. Switch back to it, or upload the sheet again here.');
            redirect('admin/hospitality.php?view=sheet-editor');
        }
        $postedItemRows = hospitality_workbook_editor_rows((array) ($_POST['item_rows'] ?? []), (string) ($_POST['item_rows_kept'] ?? ''));
        $postedInvoiceRows = hospitality_workbook_editor_rows((array) ($_POST['invoice_rows'] ?? []), (string) ($_POST['invoice_rows_kept'] ?? ''));
        $editorItems = hospitality_workbook_editor_to_cells($postedItemRows, 'items');
        $editorInvoices = hospitality_workbook_editor_to_cells($postedInvoiceRows, 'invoices');
        $_SESSION['hospitality_sheet_editor'] = [
            'items' => $postedItemRows,
            'invoices' => $postedInvoiceRows,
            'file_name' => mb_substr(trim((string) ($_POST['file_name'] ?? '')), 0, 255),
            'company_id' => $companyId,
            'token' => (string) ($_SESSION['hospitality_sheet_editor']['token'] ?? ''),
        ];
        if ($action === 'sheet_editor_check') {
            flash('success', 'Checked. Anything still wrong is marked on its own row.');
            redirect('admin/hospitality.php?view=sheet-editor');
        }

        $editorParsed = hospitality_workbook_parse_rows($editorItems, $editorInvoices, $companyId, $fiscalYearId, hospitality_settings($companyId));
        if (isset($editorParsed['error'])) {
            flash('error', (string) $editorParsed['error']);
            redirect('admin/hospitality.php?view=sheet-editor');
        }
        $editorFileName = (string) ($_SESSION['hospitality_sheet_editor']['file_name'] ?? '') ?: 'corrected sheet';
        $editorResult = hospitality_post_sales_workbook($companyId, $fiscalYearId, $editorParsed, $editorFileName, $userId,
            (string) ($_POST['allow_duplicate_dates'] ?? '') === '1');
        if (!$editorResult['ok']) {
            flash('error', (string) $editorResult['error']);
            redirect('admin/hospitality.php?view=sheet-editor');
        }
        // Posted, so the uploaded copy is no longer waiting for anybody.
        $editorToken = (string) ($_SESSION['hospitality_sheet_editor']['token'] ?? '');
        if ($editorToken !== '') {
            hospitality_sales_forget_upload($salesUploadDir, $editorToken);
        }
        unset($_SESSION['hospitality_sheet_editor']);
        flash('success', (int) $editorResult['rows'] . ' item line(s) and ' . (int) $editorResult['invoices'] . ' invoice(s) '
            . ($editorResult['needs_approval']
                ? 'submitted — ' . (int) $editorResult['vouchers'] . ' daily voucher(s) awaiting approval.'
                : 'posted as ' . (int) $editorResult['vouchers'] . ' daily sales voucher(s).')
            . $costFollowsSales());
        redirect('admin/hospitality.php?view=sales-upload');
    }

    // Load a held upload into the editor, so a sheet that would not go in can
    // be fixed here instead of in Excel and uploaded all over again.
    if ($action === 'sheet_editor_load') {
        require_permission('hospitality', 'create');
        $loadToken = (string) ($_POST['token'] ?? '');
        $loadPrimary = hospitality_sales_stored_file($salesUploadDir, $loadToken);
        if ($loadPrimary === null) {
            flash('error', 'That upload has expired. Upload the sheets again.');
            redirect('admin/hospitality.php?view=sales-upload');
        }
        $loadSecond = hospitality_sales_stored_file($salesUploadDir, $loadToken, '-b');
        try {
            $loaded = hospitality_workbook_parse(
                $loadPrimary['path'], $loadPrimary['extension'],
                $loadSecond['path'] ?? null, $loadSecond['extension'] ?? null,
                $companyId, $fiscalYearId, hospitality_settings($companyId)
            );
        } catch (Throwable $loadError) {
            flash('error', 'Could not read the sheets: ' . $loadError->getMessage());
            redirect('admin/hospitality.php?view=sales-upload');
        }
        if (isset($loaded['error'])) {
            flash('error', (string) $loaded['error']);
            redirect('admin/hospitality.php?view=sales-upload&token=' . $loadToken);
        }
        $_SESSION['hospitality_sheet_editor'] = [
            'items' => hospitality_workbook_rows_to_editor($loaded['items']['rows'], 'items'),
            'invoices' => hospitality_workbook_rows_to_editor($loaded['invoices']['rows'], 'invoices'),
            'file_name' => trim((string) @file_get_contents($salesUploadDir . '/' . $loadToken . '.name')),
            'company_id' => $companyId,
            'token' => $loadToken,
        ];
        redirect('admin/hospitality.php?view=sheet-editor');
    }

    if ($action === 'sheet_editor_clear') {
        unset($_SESSION['hospitality_sheet_editor']);
        redirect('admin/hospitality.php?view=sheet-editor');
    }

    if ($action === 'sales_upload_commit') {
        require_permission('hospitality', 'create');
        $token = (string) ($_POST['token'] ?? '');
        $stored = hospitality_sales_stored_file($salesUploadDir, $token);
        if ($stored === null) {
            flash('error', 'The uploaded sheets have expired. Upload them again.');
            redirect('admin/hospitality.php?view=sales-upload');
        }
        $storedSecond = hospitality_sales_stored_file($salesUploadDir, $token, '-b');
        try {
            $parsed = hospitality_workbook_parse(
                $stored['path'], $stored['extension'],
                $storedSecond['path'] ?? null, $storedSecond['extension'] ?? null,
                $companyId, $fiscalYearId, hospitality_settings($companyId)
            );
        } catch (Throwable $exception) {
            flash('error', 'Could not read the sheets: ' . $exception->getMessage());
            redirect('admin/hospitality.php?view=sales-upload');
        }
        if (isset($parsed['error'])) {
            flash('error', (string) $parsed['error']);
            redirect('admin/hospitality.php?view=sales-upload&token=' . $token);
        }
        $fileName = trim((string) @file_get_contents($salesUploadDir . '/' . $token . '.name')) ?: ('sales-sheet.' . $stored['extension']);
        $result = hospitality_post_sales_workbook($companyId, $fiscalYearId, $parsed, $fileName, $userId,
            (string) ($_POST['allow_duplicate_dates'] ?? '') === '1');
        if (!$result['ok']) {
            flash('error', (string) $result['error']);
            redirect('admin/hospitality.php?view=sales-upload&token=' . $token);
        }
        hospitality_sales_forget_upload($salesUploadDir, $token);
        flash('success', (int) $result['rows'] . ' item line(s) and ' . (int) $result['invoices'] . ' invoice(s) '
            . ($result['needs_approval']
                ? 'submitted — ' . (int) $result['vouchers'] . ' daily voucher(s) are awaiting approval.'
                : 'posted as ' . (int) $result['vouchers'] . ' daily sales voucher(s). See them in the Voucher Register.')
            . ((int) $result['menu_created'] > 0 ? ' ' . (int) $result['menu_created'] . ' new menu item(s) were added from the sheet.' : '')
            . $costFollowsSales());
        redirect('admin/hospitality.php?view=sales-upload');
    }

    flash('error', 'Unsupported hospitality action.');
    redirect($back);
}

// ---------------------------------------------------------------------------
// CSV export (reference reports only)
// ---------------------------------------------------------------------------
// The Sales Reports on the upload screen are readings of what was uploaded, and
// they leave the building the same three ways every other list here does.
$salesReportExport = jw_enum_like($_GET['export'] ?? null, ['csv', 'xlsx', 'print'], '');
if ($view === 'sales-upload' && $salesReportExport !== '' && isset($_GET['report'])) {
    require_permission('hospitality', 'export');
    require_once __DIR__ . '/../../app/export_engine.php';
    $exportReportKey = (string) $_GET['report'];
    if (!isset(hospitality_sales_report_options()[$exportReportKey])) {
        $exportReportKey = 'sheet';
    }
    [$exportFromDefault, $exportToDefault] = hospitality_sales_report_default_range($companyId);
    $exportFrom = $clampDate(trim((string) ($_GET['rfrom'] ?? $exportFromDefault)));
    $exportTo = $clampDate(trim((string) ($_GET['rto'] ?? $exportToDefault)));
    if ($exportTo < $exportFrom) {
        $exportTo = $exportFrom;
    }
    // perPage huge: an export is the whole report, never the page on screen.
    $exportReport = hospitality_sales_report(
        $companyId, $exportFrom, $exportTo, $exportReportKey, 1, PHP_INT_MAX,
        (string) ($_GET['rsort'] ?? ''), (string) ($_GET['rdir'] ?? 'asc')
    );
    log_activity('hospitality_sales_upload', $companyId, 'exported',
        'Sales report "' . $exportReportKey . '" exported (' . $exportFrom . ' to ' . $exportTo . ').', $userId);
    export_dispatch(
        $salesReportExport,
        'sales-' . $exportReportKey . '-' . $exportFrom . '-to-' . $exportTo,
        hospitality_sales_report_export_rows($exportReport),
        mb_substr((string) hospitality_sales_report_options()[$exportReportKey], 0, 31),
        ['Company' => (string) ($company['name'] ?? ''), 'Period' => $exportFrom . ' to ' . $exportTo]
    );
}

// Defined HERE, above the fragment handler, not beside the page markup below.
// The fragment exits before that line ever runs, so it was passing an
// undefined $fmt and falling back to the renderer's own formatter -- which
// prints a null as 0.00 where the page prints N/A. A dialog that promises to
// show what the page shows cannot quietly turn "not known" into nought.
$fmt = static fn (?float $n, int $p = 2): string => $n === null ? 'N/A' : number_format($n, $p);

// One section on its own, as a fragment, for the reader that opens it in a
// dialog. Same builder and same renderer as the page -- a popup showing
// something the page would not show is a second report nobody maintains.
if (($_GET['export'] ?? '') === 'pack_html') {
    require_once __DIR__ . '/../../app/hospitality_management_report.php';
    $fragFrom = $clampDate(trim((string) ($_GET['from'] ?? $rangeFrom)));
    $fragTo = $clampDate(trim((string) ($_GET['to'] ?? $rangeTo)));
    $fragWanted = array_values(array_filter(array_map('strval', (array) ($_GET['section'] ?? []))));
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    if ($fragWanted === []) {
        echo '<p>No section asked for.</p>';
        exit;
    }
    foreach (hospitality_pack_build($companyId, $fragFrom, $fragTo, $fragWanted) as $fragSection) {
        if ((string) $fragSection['note'] !== '') {
            echo '<p class="hosp-pack-note">' . e((string) $fragSection['note']) . '</p>';
        }
        hospitality_pack_render_table($fragSection, $fmt);
    }
    exit;
}

// The management pack: several readings of one period, in one file. Excel and
// PDF are the same sections through the same formatter -- see
// hospitality_pack_cell_text() -- so the two containers cannot disagree about
// what a figure says.
if (in_array($_GET['export'] ?? '', ['pack', 'pack_pdf'], true)) {
    require_permission('hospitality', 'export');
    require_once __DIR__ . '/../../app/hospitality_management_report.php';
    require_once __DIR__ . '/../../app/export_engine.php';
    $packFrom = $clampDate(trim((string) ($_GET['from'] ?? $rangeFrom)));
    $packTo = $clampDate(trim((string) ($_GET['to'] ?? $rangeTo)));
    // Sections arrive as a repeated parameter from the tick boxes; none ticked
    // means the whole pack rather than an empty file.
    $packWanted = array_values(array_filter(array_map('strval', (array) ($_GET['section'] ?? []))));
    $pack = hospitality_pack_build($companyId, $packFrom, $packTo, $packWanted);
    $asPdf = ($_GET['export'] ?? '') === 'pack_pdf';
    $packMeta = [
        'company_name' => (string) ($company['name'] ?? ''),
        'from' => $packFrom,
        'to' => $packTo,
        'generated' => 'Generated ' . date('d M Y H:i') . ' by ' . (string) ($currentUser['name'] ?? '')
            . ' - ' . app_name(),
    ];
    $packBytes = $asPdf ? hospitality_pack_pdf($pack, $packMeta) : hospitality_pack_xlsx($pack, $packMeta);
    log_activity('hospitality_report', $companyId, 'exported',
        'Management pack exported as ' . ($asPdf ? 'PDF' : 'Excel') . ' (' . count($pack)
            . ' section(s), ' . $packFrom . ' to ' . $packTo . ').', $userId);
    $packName = 'management-pack-' . $packFrom . '-to-' . $packTo . ($asPdf ? '.pdf' : '.xlsx');
    header('Content-Type: ' . ($asPdf
        ? 'application/pdf'
        : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'));
    header('Content-Disposition: attachment; filename="' . $packName . '"');
    header('Content-Length: ' . strlen($packBytes));
    header('Cache-Control: no-cache, no-store, must-revalidate');
    echo $packBytes;
    exit;
}

if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    require_permission('hospitality', 'export');
    $reportKey = (string) ($_GET['report'] ?? 'item');
    $groupBy = match ($reportKey) {
        'category' => 'category',
        'daily' => 'period_day',
        'monthly' => 'period_month',
        default => 'menu_item',
    };
    $rows = hospitality_grouped($companyId, $rangeFrom, $rangeTo, $groupBy);
    log_activity('hospitality_report', $companyId, 'exported', 'Hospitality ' . $reportKey . ' GP report exported (' . $rangeFrom . ' to ' . $rangeTo . ').', $userId);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="hospitality-' . $reportKey . '-gp-' . $rangeFrom . '-' . $rangeTo . '.csv"');
    $out = fopen('php://output', 'wb');
    fputcsv($out, [$company['name'] . ' — Estimated Gross Profit (' . $reportKey . ')', $fiscalYear['label'] ?? '', $rangeFrom . ' to ' . $rangeTo, 'Generated ' . date('Y-m-d H:i') . ' by ' . ($currentUser['name'] ?? '')], ',', '"', '\\');
    fputcsv($out, ['Group', 'Net Qty', 'Gross Sales', 'Discount', 'VAT', 'Net Sales (ex VAT)', 'Estimated Cost', 'Estimated GP', 'GP %', 'Sales Contribution %', 'GP Contribution %'], ',', '"', '\\');
    foreach ($rows as $row) {
        fputcsv($out, [
            $row['group'], $row['net_qty'], $row['gross_sales'], $row['discount'], $row['vat'], $row['net_sales'],
            $row['est_cost'], $row['est_gp'], $row['gp_pct'] ?? 'N/A', $row['sales_contribution_pct'] ?? 'N/A', $row['gp_contribution_pct'] ?? 'N/A',
        ], ',', '"', '\\');
    }
    fputcsv($out, ['Reference estimate only. This report does not represent posted Cost of Goods Sold and does not create or modify accounting entries.'], ',', '"', '\\');
    fclose($out);
    exit;
}

// ---------------------------------------------------------------------------
// Page data per view
// ---------------------------------------------------------------------------
$pageTitle = 'Hospitality Accounting';
$pageSubtitle = '';
$pageHero = false;
$bodyClass = 'admin-layout accounting-module-page hospitality-page';
include __DIR__ . '/../../app/views/partials/admin_header.php';
?>
<nav class="mbw-tabbar" aria-label="Hospitality sections">
    <?php foreach (hospitality_screens() as $tabView => [$tabLabel, $tabIcon]): ?>
        <a class="mbw-tab <?= $view === $tabView ? 'is-active' : '' ?>" href="<?= e(url('admin/hospitality.php?view=' . $tabView)) ?>"><?= icon($tabIcon) ?> <?= e($tabLabel) ?></a>
    <?php endforeach; ?>
</nav>
<?php
// ---------------------------------------------------------------------------
// Pieces more than one screen uses
// ---------------------------------------------------------------------------
/** Money and percentages, with a dash where the answer is not known. */
$money = static fn (?float $n): string => $n === null ? '—' : money_text($n, $sym);
$pct = static fn (?float $n): string => $n === null ? '—' : number_format($n, 1) . '%';
$dateSpan = static fn (string $a, string $b): string => $a === $b ? app_date($a) : app_date($a) . ' – ' . app_date($b);

/** A row of headline figures: label, value, a line beneath it, icon, tone. */
$kpiRow = static function (array $cards, string $label): void { ?>
    <section class="mbw-kpi-grid" aria-label="<?= e($label) ?>">
        <?php foreach ($cards as [$kpiLabel, $kpiValue, $kpiSub, $kpiIcon, $kpiTone]): ?>
            <article class="mbw-kpi">
                <div><span class="mbw-kpi-label"><?= e($kpiLabel) ?></span><div class="mbw-kpi-value"><?= e($kpiValue) ?></div><small class="hosp-kpi-sub"><?= e($kpiSub) ?></small></div>
                <span class="mbw-chip <?= e($kpiTone) ?>"><?= icon($kpiIcon) ?></span>
            </article>
        <?php endforeach; ?>
    </section>
<?php };

/** "Work out cost", wherever there are sales waiting for it. */
$costButton = static function (string $backView, string $from, string $to, string $label, bool $everyDay = false): void { ?>
    <form method="post"<?= $everyDay ? ' data-confirm="Work out the cost of every day in this period again, using today\'s recipes and prices? The earlier figures are kept in the history. Your sales and accounts are not touched."' : '' ?>>
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="work_out_cost">
        <input type="hidden" name="back_view" value="<?= e($backView) ?>">
        <input type="hidden" name="from" value="<?= e($from) ?>">
        <input type="hidden" name="to" value="<?= e($to) ?>">
        <?php if ($everyDay): ?><input type="hidden" name="every_day" value="1"><?php endif; ?>
        <button type="submit" class="button<?= $everyDay ? ' secondary' : '' ?>"><?= icon('reconcile') ?><?= e($label) ?></button>
    </form>
<?php };
$costNotice = static function (string $backView, string $from, string $to) use ($companyId, $canCost, $costButton): void {
    $state = hospitality_costing_state($companyId, $from, $to);
    $waiting = count($state['waiting']);
    if ($waiting === 0 && $state['gone'] === []) {
        return;
    } ?>
    <div class="hosp-callout">
        <span class="mbw-chip tone-amber"><?= icon('reconcile') ?></span>
        <div>
            <strong><?= $waiting > 0 ? $waiting . ' of ' . (int) $state['days'] . ' day' . ($state['days'] === 1 ? '' : 's') . ' of sales have no up-to-date cost' : 'Some costs belong to sales that were deleted' ?></strong>
            <small>Cost and gross profit stay blank until it is worked out from your recipes. Your accounts are not touched.</small>
        </div>
        <?php if ($canCost) { $costButton($backView, $from, $to, 'Work out cost'); } ?>
    </div>
<?php };

/** Dishes without a cost: what is wrong with each, and the way to put it right. */
$problemTable = static function (array $rows, int $limit = 0) use ($fmt, $canEdit): void {
    $why = [
        'unmapped' => ['Not on the menu list', 'tone-amber', 'Add menu item'],
        'missing_recipe' => ['No recipe', 'tone-red', 'Add recipe'],
        'draft_recipe' => ['Recipe still a draft', 'tone-amber', 'Open recipes'],
        'missing_cost' => ['An ingredient has no price', 'tone-red', 'See cost sheet'],
        'invalid_conversion' => ['Ingredient units do not convert', 'tone-red', 'See cost sheet'],
        'no_quantity' => ['Sold with no quantity', 'tone-gray', ''],
    ];
    $shown = $limit > 0 ? array_slice($rows, 0, $limit) : $rows; ?>
    <div class="hosp-scroll"><table data-columns="all">
        <thead><tr><th>Dish</th><th>What is missing</th><th class="is-numeric">Days</th><th class="is-numeric">Qty</th><th class="is-numeric">Sales</th><th></th></tr></thead>
        <tbody>
            <?php foreach ($shown as $row): ?>
                <?php
                [$whyLabel, $whyTone, $fixLabel] = $why[(string) $row['status']] ?? [ucfirst(str_replace('_', ' ', (string) $row['status'])), 'tone-gray', ''];
                $menuItemId = (int) ($row['menu_item_id'] ?? 0);
                $fixLink = match ((string) $row['status']) {
                    'unmapped' => ['view' => 'menu-items', 'new' => 1, 'name' => (string) $row['name'], 'category' => (string) ($row['category'] ?? '')],
                    'missing_recipe' => ['view' => 'recipes', 'menu_item' => $menuItemId, 'new' => 1],
                    'missing_cost', 'invalid_conversion' => ['view' => 'recipes', 'recipe' => (int) ($row['recipe_id'] ?? 0)],
                    default => ['view' => 'recipes', 'menu_item' => $menuItemId],
                };
                ?>
                <tr>
                    <td><strong><?= e((string) $row['name']) ?></strong><?php if ((string) ($row['category'] ?? '') !== ''): ?> <small class="text-muted"><?= e((string) $row['category']) ?></small><?php endif; ?></td>
                    <td><span class="mbw-pill <?= e($whyTone) ?>" title="<?= e((string) ($row['warning'] ?? '')) ?>"><?= e($whyLabel) ?></span></td>
                    <td class="is-numeric"><?= (int) $row['days'] ?></td>
                    <td class="is-numeric"><?= e(rtrim(rtrim(number_format((float) $row['qty'], 3), '0'), '.')) ?></td>
                    <td class="is-numeric"><?= $fmt((float) $row['net_sales']) ?></td>
                    <td class="hosp-row-action"><?php if ($canEdit && $fixLabel !== ''): ?><a class="button secondary" href="<?= e(url('admin/hospitality.php?' . http_build_query($fixLink))) ?>"><?= e($fixLabel) ?></a><?php endif; ?></td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table></div>
<?php };
?>
<div class="hosp-stack">
<?php if ($view === 'dashboard'): ?>
    <?php
    $mtdFrom = $clampDate(date('Y-m-01', strtotime($todayInFy)));
    $mtd = hospitality_summary($companyId, $mtdFrom, $todayInFy);
    $mtdSales = hospitality_sales_totals($companyId, $mtdFrom, $todayInFy);
    // Books kept from invoices have no sheet; their costed lines are the sales.
    $mtdNet = $mtdSales['lines'] > 0 ? $mtdSales['net_sales'] : (float) $mtd['eligible_net_sales'];
    // The same days of last month, so a month half gone is not set against a whole one.
    $lastFrom = date('Y-m-01', strtotime($mtdFrom . ' -1 day'));
    $lastTo = min(date('Y-m-t', strtotime($lastFrom)), date('Y-m-d', strtotime($lastFrom . ' +' . (int) ((strtotime($todayInFy) - strtotime($mtdFrom)) / 86400) . ' days')));
    $lastNet = $lastFrom >= $fyStart ? hospitality_sales_totals($companyId, $lastFrom, $lastTo)['net_sales'] : 0.0;
    $salesTrend = $lastNet > 0.004
        ? 'Same days last month: ' . $money($lastNet)
        : $mtdSales['days'] . ' trading day' . ($mtdSales['days'] === 1 ? '' : 's') . ' so far';
    $yearSales = hospitality_sales_totals($companyId, $fyStart, $todayInFy);
    $lastDay = (string) ($yearSales['last_day'] ?? '');
    $daySummary = $lastDay !== '' ? hospitality_summary($companyId, $lastDay, $lastDay) : null;
    $daySales = $lastDay !== '' ? hospitality_sales_totals($companyId, $lastDay, $lastDay) : null;
    $topItems = array_slice(hospitality_grouped($companyId, $mtdFrom, $todayInFy, 'menu_item'), 0, 8);
    $categories = hospitality_grouped($companyId, $mtdFrom, $todayInFy, 'category');
    $problems = hospitality_cost_problems($companyId, $mtdFrom, $todayInFy);
    $costed = $mtd['costed_net_sales'] > 0.004;
    $reportsLink = url('admin/hospitality.php?' . http_build_query(['view' => 'reports', 'from' => $mtdFrom, 'to' => $todayInFy]));
    ?>
    <?php $costNotice('dashboard', $fyStart, $fyEnd); ?>
    <?php $kpiRow([
        ['Sales this month', $money($mtdNet), $salesTrend, 'wallet', 'tone-blue'],
        ['Recipe cost', $costed ? $money($mtd['est_cost']) : '—', $costed ? $pct($mtd['est_cost'] / $mtd['costed_net_sales'] * 100) . ' of the sales it covers' : 'Not worked out yet', 'box', 'tone-amber'],
        ['Gross profit', $costed ? $money($mtd['est_gp']) : '—', $costed ? 'Estimate from recipes' : 'Not worked out yet', 'analytics', 'tone-green'],
        ['Gross profit %', $pct($mtd['weighted_gp_pct']), $costed ? $pct($mtdNet > 0.004 ? min(100.0, $mtd['costed_net_sales'] / $mtdNet * 100) : null) . ' of sales have a cost' : 'Not worked out yet', 'pie', 'tone-purple'],
    ], 'This month'); ?>

    <?php if ($daySummary !== null): ?>
        <section class="mbw-card">
            <div class="mbw-card-head"><h2><?= icon('calendar') ?>Last trading day: <?= e(app_date($lastDay)) ?></h2>
                <div class="mbw-card-tools"><a class="button secondary" href="<?= e(url('admin/hospitality.php?' . http_build_query(['view' => 'reports', 'from' => $lastDay, 'to' => $lastDay]))) ?>"><?= icon('reports') ?>Open the day</a></div></div>
            <div class="mbw-stat-row">
                <div class="mbw-stat"><span>Sales</span><strong><?= e($money($daySales['net_sales'])) ?></strong></div>
                <div class="mbw-stat"><span>Items sold</span><strong><?= e(rtrim(rtrim(number_format($daySales['qty'], 3), '0'), '.')) ?></strong></div>
                <div class="mbw-stat"><span>Recipe cost</span><strong><?= e($daySummary['costed_net_sales'] > 0.004 ? $money($daySummary['est_cost']) : '–') ?></strong></div>
                <div class="mbw-stat"><span>Gross profit</span><strong><?= e($daySummary['costed_net_sales'] > 0.004 ? $money($daySummary['est_gp']) : '–') ?></strong></div>
                <div class="mbw-stat"><span>Gross profit %</span><strong><?= e($pct($daySummary['weighted_gp_pct'])) ?></strong></div>
            </div>
        </section>
    <?php elseif ($mtdNet <= 0.004): ?>
        <section class="mbw-card hosp-start">
            <span class="mbw-chip tone-blue"><?= icon('upload') ?></span>
            <div><strong>No sales uploaded in this fiscal year yet</strong><small>Upload your daily sales sheet and this page fills in by itself.</small></div>
            <a class="button" href="<?= e(url('admin/hospitality.php?view=sales-upload')) ?>"><?= icon('upload') ?>Upload sales</a>
        </section>
    <?php endif; ?>

    <?php if ($problems !== []): ?>
        <section class="mbw-card" data-collapsible>
            <div class="mbw-card-head"><h2><?= icon('tasks') ?>Dishes without a cost (<?= count($problems) ?>)</h2>
                <?php if (count($problems) > 6): ?><div class="mbw-card-tools"><a class="button secondary" href="<?= e($reportsLink) ?>#dishes-without-cost">See all</a></div><?php endif; ?></div>
            <?php $problemTable($problems, 6); ?>
        </section>
    <?php endif; ?>

    <?php if ($topItems !== []): ?>
    <div class="hosp-two">
        <section class="mbw-card" data-collapsible>
            <div class="mbw-card-head"><h2><?= icon('star') ?>Best sellers this month</h2><div class="mbw-card-tools"><a class="button secondary" href="<?= e($reportsLink) ?>#items">See all</a></div></div>
            <div class="hosp-scroll"><table data-columns="all">
                <thead><tr><th>Dish</th><th class="is-numeric">Sales</th><th class="is-numeric">Gross profit</th><th class="is-numeric">GP %</th></tr></thead>
                <tbody>
                    <?php foreach ($topItems as $row): ?>
                        <tr><td><?= e($row['group']) ?></td><td class="is-numeric"><?= $fmt($row['net_sales']) ?></td><td class="is-numeric"><?= $fmt($row['est_gp']) ?></td><td class="is-numeric"><?= e($pct($row['gp_pct'])) ?></td></tr>
                    <?php endforeach; ?>
                </tbody>
            </table></div>
        </section>
        <section class="mbw-card" data-collapsible>
            <div class="mbw-card-head"><h2><?= icon('pie') ?>By category this month</h2><div class="mbw-card-tools"><a class="button secondary" href="<?= e($reportsLink) ?>#categories">See all</a></div></div>
            <div class="hosp-scroll"><table data-columns="all">
                <thead><tr><th>Category</th><th class="is-numeric">Sales</th><th class="is-numeric">Cost</th><th class="is-numeric">GP %</th><th class="is-numeric">Share of sales</th></tr></thead>
                <tbody>
                    <?php foreach ($categories as $row): ?>
                        <tr><td><?= e($row['group']) ?></td><td class="is-numeric"><?= $fmt($row['net_sales']) ?></td><td class="is-numeric"><?= $fmt($row['est_cost']) ?></td><td class="is-numeric"><?= e($pct($row['gp_pct'])) ?></td><td class="is-numeric"><?= e($pct($row['sales_contribution_pct'])) ?></td></tr>
                    <?php endforeach; ?>
                </tbody>
            </table></div>
        </section>
    </div>
    <p class="hosp-foot">Both tables cover dishes that have a recipe cost. <?= e($disclaimer) ?></p>
    <?php endif; ?>

<?php elseif ($view === 'ingredients'): ?>
    <?php
    // The list is brought in line with inventory on the way in, so an item
    // ticked as an ingredient a moment ago is already here. It writes nothing
    // when nothing has changed, which is the usual case.
    $ingredientSync = ['created' => 0, 'updated' => 0, 'retired' => 0, 'restored' => 0];
    if ($canEdit && hospitality_ingredients_linked()) {
        $ingredientSync = hospitality_sync_ingredients_from_inventory($companyId, $userId);
    }
    $hasItemLink = hospitality_ingredients_linked();
    $ingredientsStmt = db()->prepare('SELECT i.*, ' . ($hasItemLink ? 'it.sku AS item_sku, it.status AS item_status,' : 'NULL AS item_sku, NULL AS item_status,') . '
            (SELECT COUNT(*) FROM hospitality_recipe_lines l WHERE l.ingredient_id = i.id) AS used_in
        FROM hospitality_ingredients i
        ' . ($hasItemLink ? 'LEFT JOIN inventory_items it ON it.id = i.inventory_item_id AND it.company_id = i.company_id' : '') . '
        WHERE i.company_id = :cid ORDER BY i.active DESC, i.code ASC');
    $ingredientsStmt->execute(['cid' => $companyId]);
    $ingredients = $ingredientsStmt->fetchAll();
    $unlinkedCount = 0;
    foreach ($ingredients as $ingredientRow) {
        if (($ingredientRow['inventory_item_id'] ?? null) === null) {
            $unlinkedCount++;
        }
    }
    ?>
    <section class="mbw-card">
        <div class="mbw-card-head">
            <h2><?= icon('box') ?>Ingredients (<?= count($ingredients) ?>)</h2>
            <div class="mbw-card-tools">
                <a class="button secondary" href="<?= e(url('admin/items.php')) ?>"><?= icon('inventory') ?>Item list</a>
                <?php if ($canEdit): ?>
                    <form method="post">
                        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                        <input type="hidden" name="action" value="sync_ingredients">
                        <input type="hidden" name="back_view" value="ingredients">
                        <button type="submit" class="button secondary"><?= icon('reconcile') ?>Refresh from inventory</button>
                    </form>
                <?php endif; ?>
            </div>
        </div>
        <?php if (!$canEdit): ?><div class="notice">You have view-only access to this list.</div><?php endif; ?>
        <form method="post">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="save_ingredient_recipe">
            <input type="hidden" name="back_view" value="ingredients">
            <div class="hosp-scroll"><table class="hosp-ingredients" data-columns="all">
                <thead><tr>
                    <th>Ingredient</th>
                    <th class="is-numeric">Price you pay</th>
                    <th>Recipe unit</th><th class="is-numeric">How many in one purchase unit</th>
                    <th class="is-numeric">Wastage %</th><th class="is-numeric">Yield %</th>
                    <th class="is-numeric">Cost / recipe unit</th>
                    <th>Used in</th><th>Status</th>
                </tr></thead>
                <tbody>
                    <?php if ($ingredients === []): ?>
                        <tr><td colspan="9">No ingredients yet — tick <em>Use as a recipe ingredient</em> on an inventory item and it will appear here.</td></tr>
                    <?php endif; ?>
                    <?php foreach ($ingredients as $ingredient): ?>
                        <?php
                        $unitCost = hospitality_ingredient_unit_cost($ingredient);
                        $rowId = (int) $ingredient['id'];
                        $isLinked = ($ingredient['inventory_item_id'] ?? null) !== null;
                        ?>
                        <tr<?= (int) $ingredient['active'] === 1 ? '' : ' class="is-inactive"' ?>>
                            <td>
                                <strong><?= e((string) $ingredient['name']) ?></strong> <small class="text-muted"><?= e((string) $ingredient['code']) ?><?= (string) ($ingredient['category'] ?? '') !== '' ? ' · ' . e((string) $ingredient['category']) : '' ?></small>
                                <?php if ($isLinked): ?>
                                    <br><a class="hosp-small-link" href="<?= e(url('admin/items.php?edit_id=' . (int) $ingredient['inventory_item_id'])) ?>"><?= icon('link') ?>Stock item <?= e((string) ($ingredient['item_sku'] ?? '')) ?></a>
                                <?php else: ?>
                                    <br><span class="mbw-pill tone-amber">Not linked to an item</span>
                                <?php endif; ?>
                                <?php if ($canEdit): ?>
                                    <input type="hidden" name="recipe[<?= $rowId ?>][label]" value="<?= e((string) $ingredient['code']) ?>">
                                <?php endif; ?>
                            </td>
                            <td class="is-numeric"><?= $fmt((float) $ingredient['purchase_cost']) ?><br><small class="text-muted">per <?= e((string) $ingredient['purchase_unit']) ?></small></td>
                            <td><?php if ($canEdit): ?>
                                <input type="text" name="recipe[<?= $rowId ?>][recipe_unit]" maxlength="40" value="<?= e((string) $ingredient['recipe_unit']) ?>">
                            <?php else: ?><?= e((string) $ingredient['recipe_unit']) ?><?php endif; ?></td>
                            <td class="is-numeric"><?php if ($canEdit): ?>
                                <input type="number" step="0.0001" min="0.0001" name="recipe[<?= $rowId ?>][conversion_factor]" value="<?= e(rtrim(rtrim(number_format((float) $ingredient['conversion_factor'], 4, '.', ''), '0'), '.')) ?>">
                            <?php else: ?><?= e(rtrim(rtrim(number_format((float) $ingredient['conversion_factor'], 4, '.', ''), '0'), '.')) ?><?php endif; ?></td>
                            <td class="is-numeric"><?php if ($canEdit): ?>
                                <input type="number" step="0.01" min="0" max="99.99" name="recipe[<?= $rowId ?>][wastage_pct]" value="<?= e(rtrim(rtrim(number_format((float) $ingredient['wastage_pct'], 2, '.', ''), '0'), '.')) ?>">
                            <?php else: ?><?= e(number_format((float) $ingredient['wastage_pct'], 2)) ?><?php endif; ?></td>
                            <td class="is-numeric"><?php if ($canEdit): ?>
                                <input type="number" step="0.01" min="0.01" max="100" name="recipe[<?= $rowId ?>][yield_pct]" value="<?= e(rtrim(rtrim(number_format((float) $ingredient['yield_pct'], 2, '.', ''), '0'), '.')) ?>">
                            <?php else: ?><?= e(number_format((float) $ingredient['yield_pct'], 2)) ?><?php endif; ?></td>
                            <td class="is-numeric"><?= $unitCost['ok']
                                ? $fmt($unitCost['unit_cost'], 4)
                                : '<span class="mbw-pill tone-red">' . e((string) $unitCost['error']) . '</span>' ?></td>
                            <td><?= (int) $ingredient['used_in'] > 0 ? '<span class="mbw-pill tone-blue">' . (int) $ingredient['used_in'] . ((int) $ingredient['used_in'] === 1 ? ' recipe' : ' recipes') . '</span>' : '–' ?></td>
                            <td><span class="mbw-pill <?= (int) $ingredient['active'] === 1 ? 'tone-green' : 'tone-gray' ?>"><?= (int) $ingredient['active'] === 1 ? 'Active' : 'Inactive' ?></span></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table></div>
            <?php if ($canEdit && $ingredients !== []): ?>
                <div class="hosp-table-foot"><button type="submit" class="button"><?= icon('save') ?>Save ingredients</button></div>
            <?php endif; ?>
        </form>
        <p class="hosp-foot">
            Cost per recipe unit = purchase cost ÷ conversion, adjusted for wastage and yield.
            Un-ticking an item on the item master deactivates the ingredient; it is not deleted.
            <?php if ($unlinkedCount > 0): ?>
                <br><?= (int) $unlinkedCount ?> ingredient<?= $unlinkedCount === 1 ? ' was' : 's were' ?> entered before ingredients came from the item master.
                <?= $unlinkedCount === 1 ? 'It keeps' : 'They keep' ?> working; link <?= $unlinkedCount === 1 ? 'it' : 'them' ?> by creating the matching inventory item and ticking the box there.
            <?php endif; ?>
        </p>
    </section>


<?php elseif ($view === 'menu-items'): ?>
    <?php
    $editMenuItem = null;
    $editMenuItemId = (int) ($_GET['item'] ?? 0);
    if ($editMenuItemId > 0) {
        $emStmt = db()->prepare('SELECT * FROM hospitality_menu_items WHERE id = :id AND company_id = :cid');
        $emStmt->execute(['id' => $editMenuItemId, 'cid' => $companyId]);
        $editMenuItem = $emStmt->fetch() ?: null;
    }
    $menuItemsStmt = db()->prepare("SELECT m.*,
            (SELECT COUNT(*) FROM hospitality_recipes r WHERE r.menu_item_id = m.id) AS recipe_count,
            (SELECT r2.version FROM hospitality_recipes r2 WHERE r2.menu_item_id = m.id AND r2.status = 'active' ORDER BY r2.effective_from DESC LIMIT 1) AS active_version
        FROM hospitality_menu_items m WHERE m.company_id = :cid ORDER BY m.code ASC");
    $menuItemsStmt->execute(['cid' => $companyId]);
    $menuItems = $menuItemsStmt->fetchAll();
    ?>
    <?php if ($canEdit && ($editMenuItem || isset($_GET['new']))): ?>
    <section class="mbw-card" data-collapsible>
        <div class="mbw-card-head"><h2><?= icon($editMenuItem ? 'edit' : 'plus') ?><?= $editMenuItem ? 'Edit menu item' : 'New menu item' ?></h2><div class="mbw-card-tools"><a class="button secondary" href="<?= e(url('admin/hospitality.php?view=menu-items')) ?>">Cancel</a></div></div>
        <form method="post" class="workspace-form-grid">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="save_menu_item">
            <input type="hidden" name="back_view" value="menu-items">
            <input type="hidden" name="menu_item_id" value="<?= e((int) ($editMenuItem['id'] ?? 0)) ?>">
            <label>Code<input type="text" name="code" maxlength="40" required value="<?= e($editMenuItem['code'] ?? '') ?>" placeholder="CHK-MOMO"></label>
            <label>Name<input type="text" name="name" maxlength="160" required value="<?= e($editMenuItem['name'] ?? mb_substr(trim((string) ($_GET['name'] ?? '')), 0, 160)) ?>" placeholder="Chicken Momo (10 pcs)"></label>
            <label>Name (Nepali)<input type="text" name="name_np" maxlength="160" value="<?= e($editMenuItem['name_np'] ?? '') ?>"></label>
            <label>Category
                <select name="category">
                    <?php foreach (['Food', 'Beverage', 'Bakery', 'Bar', 'Catering', 'Accommodation Add-ons', 'Other'] as $categoryOption): ?>
                        <option value="<?= e($categoryOption) ?>" <?= strcasecmp((string) ($editMenuItem['category'] ?? $_GET['category'] ?? 'Food'), $categoryOption) === 0 ? 'selected' : '' ?>><?= e($categoryOption) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label>Standard selling price (fallback only)<input type="number" step="0.01" min="0" name="standard_price" value="<?= e(number_format((float) ($editMenuItem['standard_price'] ?? 0), 2, '.', '')) ?>"></label>
            <label>Unit of sale<input type="text" name="unit_of_sale" maxlength="40" value="<?= e($editMenuItem['unit_of_sale'] ?? 'plate') ?>"></label>
            <label class="checkbox-line" style="align-self:end"><input type="checkbox" name="tax_inclusive" <?= (int) ($editMenuItem['tax_inclusive'] ?? 0) === 1 ? 'checked' : '' ?>> Price is tax-inclusive</label>
            <label class="checkbox-line" style="align-self:end"><input type="checkbox" name="active" <?= (int) ($editMenuItem['active'] ?? 1) === 1 ? 'checked' : '' ?>> Active</label>
            <label class="workspace-span-2">Notes<input type="text" name="notes" maxlength="255" value="<?= e($editMenuItem['notes'] ?? '') ?>"></label>
            <div class="workspace-span-all"><button type="submit" class="button"><?= icon('save') ?>Save menu item</button></div>
        </form>
    </section>
    <?php endif; ?>
    <section class="mbw-card" data-collapsible>
        <div class="mbw-card-head"><h2><?= icon('receipt-voucher') ?>Menu items (<?= count($menuItems) ?>)</h2>
            <?php if ($canEdit): ?><div class="mbw-card-tools"><a class="button" href="<?= e(url('admin/hospitality.php?view=menu-items&new=1')) ?>"><?= icon('plus') ?>New menu item</a></div><?php endif; ?></div>
        <div class="hosp-scroll"><table data-columns="all">
            <thead><tr><th>Code</th><th>Name</th><th>Category</th><th class="is-numeric">Std. price</th><th>Unit</th><th>Recipes</th><th>Status</th><th></th></tr></thead>
            <tbody>
                <?php if ($menuItems === []): ?><tr><td colspan="8">No menu items yet.</td></tr><?php endif; ?>
                <?php foreach ($menuItems as $menuItem): ?>
                    <tr>
                        <td><strong><?= e($menuItem['code']) ?></strong></td>
                        <td><?= e($menuItem['name']) ?></td>
                        <td><?= e($menuItem['category']) ?></td>
                        <td class="is-numeric"><?= $fmt((float) $menuItem['standard_price']) ?></td>
                        <td><?= e($menuItem['unit_of_sale']) ?></td>
                        <td><?= (int) $menuItem['recipe_count'] > 0
                            ? '<span class="mbw-pill ' . ($menuItem['active_version'] !== null ? 'tone-green">v' . (int) $menuItem['active_version'] . ' active' : 'tone-amber">draft only') . '</span> (' . (int) $menuItem['recipe_count'] . ')'
                            : '<span class="mbw-pill tone-red">No recipe</span>' ?></td>
                        <td><span class="mbw-pill <?= (int) $menuItem['active'] === 1 ? 'tone-green' : 'tone-gray' ?>"><?= (int) $menuItem['active'] === 1 ? 'Active' : 'Inactive' ?></span></td>
                        <td class="hosp-row-action">
                            <?php if ($canEdit): ?><a class="button secondary" href="<?= e(url('admin/hospitality.php?view=menu-items&item=' . (int) $menuItem['id'])) ?>">Edit</a><?php endif; ?>
                            <a class="button secondary" href="<?= e(url('admin/hospitality.php?view=recipes&menu_item=' . (int) $menuItem['id'])) ?>">Recipes</a>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table></div>
    </section>

<?php elseif ($view === 'recipes'): ?>
    <?php
    $menuFilter = (int) ($_GET['menu_item'] ?? 0);
    $recipeId = (int) ($_GET['recipe'] ?? 0);
    $openRecipe = $recipeId > 0 ? hospitality_recipe($recipeId) : null;
    if ($openRecipe && (int) $openRecipe['company_id'] !== $companyId) {
        $openRecipe = null;
    }
    $recipeCostSheet = $openRecipe ? hospitality_recipe_cost((int) $openRecipe['id'], '', $settings) : null;
    $openLines = [];
    if ($openRecipe) {
        $olStmt = db()->prepare('SELECT * FROM hospitality_recipe_lines WHERE recipe_id = :rid ORDER BY id ASC');
        $olStmt->execute(['rid' => (int) $openRecipe['id']]);
        $openLines = $olStmt->fetchAll();
    }
    $recipesStmt = db()->prepare('SELECT r.*, m.code AS mi_code, m.name AS mi_name FROM hospitality_recipes r
        INNER JOIN hospitality_menu_items m ON m.id = r.menu_item_id
        WHERE r.company_id = :cid' . ($menuFilter > 0 ? ' AND r.menu_item_id = :mid' : '') . '
        ORDER BY m.code ASC, r.version DESC');
    $recipeParams = ['cid' => $companyId];
    if ($menuFilter > 0) {
        $recipeParams['mid'] = $menuFilter;
    }
    $recipesStmt->execute($recipeParams);
    $recipes = $recipesStmt->fetchAll();
    $allMenuItems = db()->prepare('SELECT id, code, name FROM hospitality_menu_items WHERE company_id = :cid AND active = 1 ORDER BY code');
    $allMenuItems->execute(['cid' => $companyId]);
    $allMenuItems = $allMenuItems->fetchAll();
    $allIngredients = db()->prepare('SELECT id, code, name, recipe_unit, active FROM hospitality_ingredients WHERE company_id = :cid AND active = 1 ORDER BY code');
    $allIngredients->execute(['cid' => $companyId]);
    $allIngredients = $allIngredients->fetchAll();
    ?>
    <?php
    // The list comes first; the form opens when it is asked for, when a draft
    // is being edited, or for a dish that has no recipe to show.
    $recipeFormOpen = $canEdit && ($openRecipe
        ? (string) $openRecipe['status'] === 'draft'
        : (isset($_GET['new']) || ($menuFilter > 0 && $recipes === [])));
    ?>
    <?php if ($canEdit) include __DIR__ . '/../../app/views/partials/recipe_import.php'; ?>
    <?php if ($recipeFormOpen): ?>
    <section class="mbw-card" data-collapsible>
        <div class="mbw-card-head"><h2><?= icon($openRecipe ? 'edit' : 'plus') ?><?= $openRecipe ? 'Edit draft — ' . e($openRecipe['mi_code'] ?? $openRecipe['menu_item_code']) . ' v' . (int) $openRecipe['version'] : 'New recipe (saved as a draft)' ?></h2>
            <div class="mbw-card-tools"><a class="button secondary" href="<?= e(url('admin/hospitality.php?view=recipes')) ?>">Close</a></div></div>
        <form method="post" class="workspace-form-grid" id="recipe-form">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="save_recipe">
            <input type="hidden" name="back_view" value="recipes">
            <input type="hidden" name="recipe_id" value="<?= e((int) ($openRecipe['id'] ?? 0)) ?>">
            <label>Menu item
                <select name="menu_item_id" required>
                    <option value="">Select…</option>
                    <?php foreach ($allMenuItems as $mi): ?>
                        <option value="<?= (int) $mi['id'] ?>" <?= (int) ($openRecipe['menu_item_id'] ?? $menuFilter) === (int) $mi['id'] ? 'selected' : '' ?>><?= e($mi['code'] . ' — ' . $mi['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label>Recipe name<input type="text" name="name" maxlength="160" required value="<?= e($openRecipe['name'] ?? '') ?>" placeholder="Standard batch"></label>
            <label>Recipe code<input type="text" name="code" maxlength="60" value="<?= e($openRecipe['code'] ?? '') ?>"></label>
            <label>Effective from<input type="date" name="effective_from" required value="<?= e($openRecipe['effective_from'] ?? date('Y-m-d')) ?>"></label>
            <label>Effective to (optional)<input type="date" name="effective_to" value="<?= e($openRecipe['effective_to'] ?? '') ?>"></label>
            <label>Batch yield qty<input type="number" step="0.001" min="0" name="yield_qty" value="<?= e(number_format((float) ($openRecipe['yield_qty'] ?? 1), 3, '.', '')) ?>"></label>
            <label>Portions produced<input type="number" step="0.001" min="0.001" name="portions" required value="<?= e(number_format((float) ($openRecipe['portions'] ?? 1), 3, '.', '')) ?>"></label>
            <label>Portion size<input type="text" name="portion_size" maxlength="60" value="<?= e($openRecipe['portion_size'] ?? '') ?>" placeholder="1 plate / 10 pcs"></label>
            <label>Preparation wastage % (optional)<input type="number" step="0.01" min="0" max="99.99" name="prep_wastage_pct" value="<?= e(number_format((float) ($openRecipe['prep_wastage_pct'] ?? 0), 2, '.', '')) ?>"></label>
            <label>Packaging cost per batch<input type="number" step="0.01" min="0" name="packaging_cost" value="<?= e(number_format((float) ($openRecipe['packaging_cost'] ?? 0), 2, '.', '')) ?>"></label>
            <label>Other direct cost per batch<input type="number" step="0.01" min="0" name="other_cost" value="<?= e(number_format((float) ($openRecipe['other_cost'] ?? 0), 2, '.', '')) ?>"></label>
            <label class="workspace-span-2">Notes<input type="text" name="notes" maxlength="255" value="<?= e($openRecipe['notes'] ?? '') ?>"></label>
            <div class="workspace-span-all">
                <strong class="hosp-sub">Ingredients in this recipe</strong>
                <div class="hosp-scroll"><table id="recipe-lines" data-columns="all">
                    <thead><tr><th>Ingredient (recipe unit)</th><th class="is-numeric">Quantity</th><th>Notes</th><th></th></tr></thead>
                    <tbody>
                        <?php $lineRows = $openLines !== [] ? $openLines : array_fill(0, 3, null); ?>
                        <?php foreach ($lineRows as $lineRow): ?>
                            <tr>
                                <td><select name="line_ingredient[]">
                                    <option value="">–</option>
                                    <?php foreach ($allIngredients as $ing): ?>
                                        <option value="<?= (int) $ing['id'] ?>" <?= $lineRow !== null && (int) $lineRow['ingredient_id'] === (int) $ing['id'] ? 'selected' : '' ?>><?= e($ing['code'] . ' — ' . $ing['name'] . ' (' . $ing['recipe_unit'] . ')') ?></option>
                                    <?php endforeach; ?>
                                </select></td>
                                <td class="is-numeric"><input type="number" step="0.0001" min="0" name="line_qty[]" value="<?= $lineRow !== null ? e(number_format((float) $lineRow['quantity'], 4, '.', '')) : '' ?>"></td>
                                <td><input type="text" name="line_notes[]" maxlength="255" value="<?= e($lineRow['notes'] ?? '') ?>"></td>
                                <td class="hosp-row-action"><button type="button" class="button secondary hosp-icon-button" data-recipe-line-remove title="Remove this ingredient" aria-label="Remove this ingredient"><?= icon('trash') ?></button></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table></div>
                <button type="button" class="button secondary hosp-after" id="recipe-line-add"><?= icon('plus') ?>Add ingredient</button>
            </div>
            <div class="workspace-span-all"><button type="submit" class="button"><?= icon('save') ?>Save draft</button></div>
        </form>
        <script>
        (function () {
            var body = document.querySelector('#recipe-lines tbody');
            if (!body) { return; }
            function empty(row) {
                row.querySelectorAll('input').forEach(function (i) { i.value = ''; });
                var select = row.querySelector('select');
                select.selectedIndex = 0;
                select.dispatchEvent(new Event('change', { bubbles: true }));
            }
            // Copied from a clean line as the page arrived, before anything on
            // the page dresses the dropdown up, so a new line starts plain.
            var blank = body.rows[0].cloneNode(true);
            blank.querySelectorAll('input').forEach(function (i) { i.value = ''; i.removeAttribute('value'); });
            blank.querySelectorAll('option[selected]').forEach(function (o) { o.removeAttribute('selected'); });
            document.getElementById('recipe-line-add').addEventListener('click', function () {
                var row = blank.cloneNode(true);
                row.querySelector('select').selectedIndex = 0;
                body.appendChild(row);
                row.querySelector('select').focus();
            });
            body.addEventListener('click', function (event) {
                var button = event.target.closest('[data-recipe-line-remove]');
                if (!button) { return; }
                var row = button.closest('tr');
                if (body.rows.length > 1) { row.remove(); } else { empty(row); }
            });
        })();
        </script>
    </section>
    <?php endif; ?>

    <?php if ($openRecipe && $recipeCostSheet): ?>
    <section class="mbw-card" data-collapsible>
        <div class="mbw-card-head"><h2><?= icon('coins') ?>Cost sheet — <?= e(($openRecipe['mi_code'] ?? $openRecipe['menu_item_code']) . ' v' . $openRecipe['version']) ?>
            <span class="mbw-pill <?= $openRecipe['status'] === 'active' ? 'tone-green' : ($openRecipe['status'] === 'draft' ? 'tone-amber' : 'tone-gray') ?>"><?= e(ucfirst((string) $openRecipe['status'])) ?></span></h2>
            <div class="mbw-card-tools">
                <button type="button" class="button secondary" onclick="window.print()"><?= icon('printer') ?>Print / PDF</button>
                <?php if ($canEdit): ?>
                    <?php if ((string) $openRecipe['status'] === 'draft'): ?>
                        <form method="post" data-confirm="Activate this recipe from <?= e(app_date((string) $openRecipe['effective_from'])) ?>? Any overlapping active version is end-dated the day before (history preserved).">
                            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="recipe_status"><input type="hidden" name="target" value="activate"><input type="hidden" name="recipe_id" value="<?= (int) $openRecipe['id'] ?>">
                            <button type="submit" class="button"><?= icon('badge-check') ?>Activate</button>
                        </form>
                    <?php endif; ?>
                    <form method="post">
                        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="recipe_status"><input type="hidden" name="target" value="duplicate"><input type="hidden" name="recipe_id" value="<?= (int) $openRecipe['id'] ?>">
                        <button type="submit" class="button secondary"><?= icon('plus') ?>New version</button>
                    </form>
                    <?php if ((string) $openRecipe['status'] !== 'archived'): ?>
                        <form method="post" data-confirm="Archive this recipe version? It stays available in history.">
                            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="recipe_status"><input type="hidden" name="target" value="archive"><input type="hidden" name="recipe_id" value="<?= (int) $openRecipe['id'] ?>">
                            <button type="submit" class="button secondary"><?= icon('history') ?>Archive</button>
                        </form>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        </div>
        <?php if ($recipeCostSheet['errors'] !== []): ?><div class="notice error"><?= e(implode(' | ', $recipeCostSheet['errors'])) ?></div><?php endif; ?>
        <div class="hosp-scroll"><table data-columns="all">
            <thead><tr><th>Ingredient</th><th class="is-numeric">Qty</th><th>Unit</th><th class="is-numeric">Ref. cost / recipe unit</th><th>Wastage / Yield</th><th class="is-numeric">Line cost</th></tr></thead>
            <tbody>
                <?php foreach ($recipeCostSheet['lines'] as $line): ?>
                    <tr>
                        <td><?= e($line['code'] . ' — ' . $line['name']) ?><?= $line['error'] ? ' <span class="mbw-pill tone-red">' . e($line['error']) . '</span>' : '' ?></td>
                        <td class="is-numeric"><?= $fmt($line['quantity'], 3) ?></td>
                        <td><?= e($line['unit']) ?></td>
                        <td class="is-numeric"><?= $line['unit_cost'] !== null ? $fmt($line['unit_cost'], 4) : '–' ?></td>
                        <td><small><?= e(number_format($line['wastage_pct'], 1)) ?>% / <?= e(number_format($line['yield_pct'], 1)) ?>%</small></td>
                        <td class="is-numeric"><?= $line['line_cost'] !== null ? $fmt($line['line_cost']) : '–' ?></td>
                    </tr>
                <?php endforeach; ?>
                <tr class="hosp-total"><td colspan="5">Total ingredient cost<?= $recipeCostSheet['prep_wastage_pct'] > 0 ? ' (+' . e(number_format($recipeCostSheet['prep_wastage_pct'], 1)) . '% prep wastage → ' . $fmt($recipeCostSheet['adjusted_ingredient_total']) . ')' : '' ?></td><td class="is-numeric"><?= $fmt($recipeCostSheet['ingredient_total']) ?></td></tr>
                <tr><td colspan="5">Packaging + other direct cost per batch</td><td class="is-numeric"><?= $fmt($recipeCostSheet['packaging_cost'] + $recipeCostSheet['other_cost']) ?></td></tr>
                <tr class="hosp-total"><td colspan="5">Total batch cost</td><td class="is-numeric"><?= $fmt($recipeCostSheet['batch_cost']) ?></td></tr>
                <tr class="hosp-total"><td colspan="5">Estimated cost per portion (<?= $fmt($recipeCostSheet['portions'], 3) ?> portions)</td><td class="is-numeric"><?= $fmt($recipeCostSheet['cost_per_portion'], 4) ?></td></tr>
                <?php foreach (['kitchen_wastage' => 'General kitchen wastage (setting)', 'packaging' => 'Packaging % (setting)', 'other_variable' => 'Other variable % (setting)'] as $ovKey => $ovLabel): ?>
                    <?php if ((float) $recipeCostSheet['overlay'][$ovKey] > 0): ?>
                        <tr><td colspan="5"><?= e($ovLabel) ?> — shown separately</td><td class="is-numeric">+<?= $fmt($recipeCostSheet['overlay'][$ovKey], 4) ?></td></tr>
                    <?php endif; ?>
                <?php endforeach; ?>
                <tr class="hosp-total"><td colspan="5">Effective cost per portion used for costing</td><td class="is-numeric"><?= $fmt($recipeCostSheet['effective_cost_per_portion'], 4) ?></td></tr>
            </tbody>
        </table></div>
        <p class="hosp-foot"><?= e($disclaimer) ?></p>
    </section>
    <?php endif; ?>

    <section class="mbw-card" data-collapsible>
        <div class="mbw-card-head"><h2><?= icon('journal') ?>Recipes (<?= count($recipes) ?>)</h2><div class="mbw-card-tools">
            <?php if ($menuFilter > 0): ?><a class="button secondary" href="<?= e(url('admin/hospitality.php?view=recipes')) ?>">Show all</a><?php endif; ?>
            <?php if ($canEdit && !$recipeFormOpen): ?><a class="button" href="<?= e(url('admin/hospitality.php?' . http_build_query(['view' => 'recipes', 'new' => 1] + ($menuFilter > 0 ? ['menu_item' => $menuFilter] : [])))) ?>"><?= icon('plus') ?>New recipe</a><?php endif; ?>
        </div></div>
        <div class="hosp-scroll"><table data-columns="all">
            <thead><tr><th>Menu item</th><th>Recipe</th><th>Version</th><th>Effective</th><th class="is-numeric">Portions</th><th>Status</th><th></th></tr></thead>
            <tbody>
                <?php if ($recipes === []): ?><tr><td colspan="7"><?= $menuFilter > 0 ? 'No recipe for this menu item yet.' : 'No recipes yet.' ?></td></tr><?php endif; ?>
                <?php foreach ($recipes as $recipe): ?>
                    <tr>
                        <td><strong><?= e($recipe['mi_code']) ?></strong> <?= e($recipe['mi_name']) ?></td>
                        <td><?= e($recipe['name']) ?></td>
                        <td>v<?= (int) $recipe['version'] ?></td>
                        <td><?= e(app_date($recipe['effective_from'])) ?><?= $recipe['effective_to'] ? ' – ' . e(app_date($recipe['effective_to'])) : ' onwards' ?></td>
                        <td class="is-numeric"><?= e(rtrim(rtrim(number_format((float) $recipe['portions'], 3), '0'), '.')) ?></td>
                        <td><span class="mbw-pill <?= $recipe['status'] === 'active' ? 'tone-green' : ($recipe['status'] === 'draft' ? 'tone-amber' : 'tone-gray') ?>"><?= e(ucfirst((string) $recipe['status'])) ?></span></td>
                        <td class="hosp-row-action"><a class="button secondary" href="<?= e(url('admin/hospitality.php?view=recipes&recipe=' . (int) $recipe['id'])) ?>">Cost sheet</a></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table></div>
    </section>

<?php elseif ($view === 'reports'): ?>
    <?php
    $summary = hospitality_summary($companyId, $rangeFrom, $rangeTo);
    $categoryRows = hospitality_grouped($companyId, $rangeFrom, $rangeTo, 'category');
    $itemRows = hospitality_grouped($companyId, $rangeFrom, $rangeTo, 'menu_item');
    $problems = hospitality_cost_problems($companyId, $rangeFrom, $rangeTo);
    $periodSales = hospitality_sales_totals($companyId, $rangeFrom, $rangeTo);
    $periodNet = $periodSales['lines'] > 0 ? $periodSales['net_sales'] : (float) $summary['eligible_net_sales'];
    $costed = $summary['costed_net_sales'] > 0.004;
    // Previous equivalent period (immediately preceding, same length).
    $spanDays = (int) ((strtotime($rangeTo) - strtotime($rangeFrom)) / 86400) + 1;
    $prevTo = date('Y-m-d', strtotime($rangeFrom . ' -1 day'));
    $prevFrom = date('Y-m-d', strtotime($prevTo . ' -' . ($spanDays - 1) . ' days'));
    $prevComparable = $prevFrom >= $fyStart;
    $prevSummary = $prevComparable ? hospitality_summary($companyId, $prevFrom, $prevTo) : null;
    $prevNet = $prevComparable ? hospitality_sales_totals($companyId, $prevFrom, $prevTo)['net_sales'] : 0.0;
    if ($prevSummary !== null && $prevNet <= 0.004) {
        $prevNet = (float) $prevSummary['eligible_net_sales'];
    }
    ?>
    <section class="mbw-card">
        <div class="mbw-card-head"><h2><?= icon('reports') ?>Reports: <?= e($dateSpan($rangeFrom, $rangeTo)) ?></h2>
            <?php if ($canCost && $costed && $periodSales['lines'] > 0): ?><div class="mbw-card-tools"><?php $costButton('reports', $rangeFrom, $rangeTo, 'Work out cost again', true); ?></div><?php endif; ?></div>
        <div class="hosp-period">
            <form method="get" class="hosp-period-form">
                <input type="hidden" name="view" value="reports">
                <label>From<input type="date" name="from" value="<?= e($rangeFrom) ?>" min="<?= e($fyStart) ?>" max="<?= e($fyEnd) ?>"></label>
                <label>To<input type="date" name="to" value="<?= e($rangeTo) ?>" min="<?= e($fyStart) ?>" max="<?= e($fyEnd) ?>"></label>
                <button type="submit" class="button"><?= icon('search') ?>Show</button>
            </form>
            <div class="hosp-period-quick" role="group" aria-label="Quick periods">
                <?php
                $monthStart = date('Y-m-01', strtotime($todayInFy));
                $lastMonth = date('Y-m-01', strtotime($monthStart . ' -1 day'));
                $lastDay = (string) (hospitality_sales_totals($companyId, $fyStart, $todayInFy)['last_day'] ?? '');
                foreach (array_filter([
                    $lastDay !== '' ? ['Last trading day', $lastDay, $lastDay] : null,
                    ['This month', $clampDate($monthStart), $todayInFy],
                    $lastMonth >= $fyStart ? ['Last month', $lastMonth, date('Y-m-t', strtotime($lastMonth))] : null,
                    ['Whole fiscal year', $fyStart, $todayInFy],
                ]) as [$quickLabel, $quickFrom, $quickTo]): ?>
                    <a class="button secondary<?= $quickFrom === $rangeFrom && $quickTo === $rangeTo ? ' is-active' : '' ?>" href="<?= e(url('admin/hospitality.php?' . http_build_query(['view' => 'reports', 'from' => $quickFrom, 'to' => $quickTo]))) ?>"><?= e($quickLabel) ?></a>
                <?php endforeach; ?>
            </div>
        </div>
    </section>
    <?php $costNotice('reports', $rangeFrom, $rangeTo); ?>
    <?php $kpiRow([
        ['Sales', $money($periodNet), $periodSales['days'] . ' trading day' . ($periodSales['days'] === 1 ? '' : 's') . ', before VAT', 'wallet', 'tone-blue'],
        ['Recipe cost', $costed ? $money($summary['est_cost']) : '—', $costed ? $pct($summary['est_cost'] / $summary['costed_net_sales'] * 100) . ' of the sales it covers' : 'Not worked out yet', 'box', 'tone-amber'],
        ['Gross profit', $costed ? $money($summary['est_gp']) : '—', $costed ? 'Estimate from recipes' : 'Not worked out yet', 'analytics', 'tone-green'],
        ['Gross profit %', $pct($summary['weighted_gp_pct']), $costed ? 'Plain average per dish ' . $pct($summary['simple_avg_item_gp_pct']) : 'Not worked out yet', 'pie', 'tone-purple'],
    ], 'This period'); ?>
    <?php if ($costed): ?>
    <div class="mbw-stat-row">
        <div class="mbw-stat"><span>Sales with a cost</span><strong><?= e($money($summary['costed_net_sales'])) ?></strong></div>
        <div class="mbw-stat"><span>Sales without a cost</span><strong><?= e($money($summary['uncosted_value'])) ?></strong></div>
        <div class="mbw-stat"><span>Share with a cost</span><strong><?= e($pct($summary['completeness_pct'])) ?></strong></div>
        <div class="mbw-stat"><span>Dishes with a cost</span><strong><?= (int) $summary['items_sold'] ?></strong></div>
        <div class="mbw-stat"><span>Gross profit per item sold</span><strong><?= e($money($summary['gp_per_unit'])) ?></strong></div>
    </div>
    <?php endif; ?>
    <?php
    require_once __DIR__ . '/../../app/hospitality_management_report.php';
    // Which sections the reader has asked to SEE. Viewing is separate from
    // ticking for export: somebody reads one section on screen and still wants
    // the whole pack in the file.
    $packViewing = array_values(array_filter(array_map('strval', (array) ($_GET['show'] ?? []))));
    $packViewing = $packViewing === [] ? [] : hospitality_pack_normalise($packViewing);
    $packShown = $packViewing === [] ? [] : hospitality_pack_build($companyId, $rangeFrom, $rangeTo, $packViewing);
    $packLink = static function (array $extra) use ($view, $rangeFrom, $rangeTo): string {
        return url('admin/hospitality.php?' . http_build_query(
            ['view' => $view, 'from' => $rangeFrom, 'to' => $rangeTo] + $extra
        ));
    };
    ?>
    <section class="mbw-card" data-collapsible>
        <div class="mbw-card-head">
            <h2><?= icon('documents') ?>Management pack</h2>
            <div class="mbw-card-tools">
                <?php if ($canExport): ?>
                    <button type="submit" form="hospPackForm" name="export" value="pack" class="button secondary"
                            title="Every marked report in one Excel file, one sheet each"><?= icon('download') ?>Excel</button>
                    <button type="submit" form="hospPackForm" name="export" value="pack_pdf" class="button secondary"
                            title="Every marked report in one PDF"><?= icon('download') ?>PDF</button>
                <?php endif; ?>
                <a class="button secondary" href="<?= e(url('admin/report-schedules.php?report_key=hospitality-pack')) ?>"><?= icon('calendar') ?>Schedule</a>
            </div>
        </div>
        <form method="get" id="hospPackForm">
            <input type="hidden" name="view" value="<?= e($view) ?>">
            <input type="hidden" name="from" value="<?= e($rangeFrom) ?>">
            <input type="hidden" name="to" value="<?= e($rangeTo) ?>">
            <div class="hosp-pack-bar">
                <label class="hosp-pack-all"><input type="checkbox" id="hospPackAll" checked> Mark all</label>
                <span class="mbw-pill tone-blue" id="hospPackCount"><?= count(hospitality_pack_sections()) ?> marked</span>
                <small>Marked reports go into one file, one sheet each. View opens a report here.</small>
            </div>
            <div class="hosp-pack-list">
                <?php $packIcons = hospitality_pack_icons(); ?>
                <?php foreach (hospitality_pack_sections() as $packKey => [$packLabel, $packWhat]): ?>
                    <?php $isShown = in_array($packKey, $packViewing, true); ?>
                    <?php [$packIcon, $packTone] = $packIcons[$packKey] ?? ['reports', 'tone-gray']; ?>
                    <div class="hosp-pack-row<?= $isShown ? ' is-open' : '' ?>">
                        <label class="hosp-pack-pick">
                            <input type="checkbox" name="section[]" value="<?= e($packKey) ?>" checked>
                            <span class="mbw-chip <?= e($packTone) ?>"><?= icon($packIcon) ?></span>
                            <span class="hosp-pack-name">
                                <strong><?= e($packLabel) ?></strong>
                                <small><?= e($packWhat) ?></small>
                            </span>
                        </label>
                        <div class="hosp-pack-actions">
                            <?php // The href is the working no-JS path: it renders the section
                                  // into the page below. With JS the click is caught and the
                                  // same fragment is shown in a dialog instead, so nothing
                                  // moves under the reader. ?>
                            <a class="button secondary hosp-pack-view" data-section="<?= e($packKey) ?>"
                               data-title="<?= e($packLabel) ?>"
                               href="<?= e($packLink($isShown
                                ? ['show' => array_values(array_diff($packViewing, [$packKey]))]
                                : ['show' => array_merge($packViewing, [$packKey])])) ?>#pack-<?= e($packKey) ?>"><?= icon('eye') ?><?= $isShown ? 'Hide' : 'View' ?></a>
                            <?php if ($canExport): ?>
                                <a class="hosp-file-link" href="<?= e($packLink(['export' => 'pack', 'section' => [$packKey]])) ?>"
                                   title="<?= e($packLabel) ?> as Excel">Excel</a>
                                <a class="hosp-file-link" href="<?= e($packLink(['export' => 'pack_pdf', 'section' => [$packKey]])) ?>"
                                   title="<?= e($packLabel) ?> as PDF">PDF</a>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        </form>
        <dialog id="hospPackDialog" class="hosp-pack-dialog">
            <div class="hosp-pack-dialog-head">
                <h3 id="hospPackDialogTitle">Section</h3>
                <div class="hosp-pack-dialog-tools">
                    <a id="hospPackDialogXlsx" class="button secondary" href="#" title="This report as Excel"><?= icon('download') ?>Excel</a>
                    <a id="hospPackDialogPdf" class="button secondary" href="#" title="This report as PDF"><?= icon('download') ?>PDF</a>
                    <button type="button" class="button secondary" data-close-pack-dialog><?= icon('close') ?>Close</button>
                </div>
            </div>
            <div id="hospPackDialogBody" class="hosp-pack-dialog-body"><p>Loading...</p></div>
        </dialog>
        <script>
        (function () {
            var form = document.getElementById('hospPackForm');
            if (!form) { return; }
            var all = document.getElementById('hospPackAll');
            var count = document.getElementById('hospPackCount');
            function boxes() { return form.querySelectorAll('input[name="section[]"]'); }
            function tally() {
                var marked = 0;
                Array.prototype.forEach.call(boxes(), function (b) { if (b.checked) { marked++; } });
                if (count) { count.textContent = marked + ' marked'; }
                if (all) {
                    all.checked = marked === boxes().length;
                    all.indeterminate = marked > 0 && marked < boxes().length;
                }
            }
            if (all) {
                all.addEventListener('change', function () {
                    Array.prototype.forEach.call(boxes(), function (b) { b.checked = all.checked; });
                    tally();
                });
            }
            form.addEventListener('change', tally);
            tally();

            // --- View opens the section where the reader is looking ---------
            var dialog = document.getElementById('hospPackDialog');
            if (!dialog || typeof dialog.showModal !== 'function') { return; }
            var title = document.getElementById('hospPackDialogTitle');
            var body = document.getElementById('hospPackDialogBody');
            var xlsx = document.getElementById('hospPackDialogXlsx');
            var pdf = document.getElementById('hospPackDialogPdf');
            var base = <?= json_encode(url('admin/hospitality.php'), JSON_UNESCAPED_SLASHES) ?>;
            var period = <?= json_encode(['from' => $rangeFrom, 'to' => $rangeTo], JSON_UNESCAPED_SLASHES) ?>;

            function link(kind, section) {
                return base + '?view=<?= e($view) ?>&from=' + encodeURIComponent(period.from)
                    + '&to=' + encodeURIComponent(period.to)
                    + '&export=' + kind + '&section%5B%5D=' + encodeURIComponent(section);
            }

            Array.prototype.forEach.call(document.querySelectorAll('.hosp-pack-view'), function (el) {
                el.addEventListener('click', function (event) {
                    // A modified click is the reader asking for a new tab. Leave it.
                    if (event.metaKey || event.ctrlKey || event.shiftKey || event.button !== 0) { return; }
                    event.preventDefault();
                    var section = el.getAttribute('data-section');
                    title.textContent = el.getAttribute('data-title') || 'Section';
                    body.innerHTML = '<p>Loading...</p>';
                    xlsx.href = link('pack', section);
                    pdf.href = link('pack_pdf', section);
                    dialog.showModal();
                    fetch(link('pack_html', section), { credentials: 'same-origin' })
                        .then(function (response) {
                            if (!response.ok) { throw new Error('HTTP ' + response.status); }
                            return response.text();
                        })
                        .then(function (html) { body.innerHTML = html; })
                        .catch(function () {
                            // Say what went wrong and leave the working link, rather
                            // than a spinner that never stops.
                            body.innerHTML = '<p>This section could not be loaded. '
                                + '<a href="' + el.getAttribute('href') + '">Open it on the page instead</a>.</p>';
                        });
                });
            });

            Array.prototype.forEach.call(dialog.querySelectorAll('[data-close-pack-dialog]'), function (el) {
                el.addEventListener('click', function () { dialog.close(); });
            });
            // Clicking the backdrop closes it, the way every other dialog here does.
            dialog.addEventListener('click', function (event) {
                if (event.target === dialog) { dialog.close(); }
            });
        })();
        </script>
    </section>

    <?php // Sections opened for reading, in full, one card each. ?>
    <?php foreach ($packShown as $shownKey => $shownSection): ?>
        <section class="mbw-card" data-collapsible id="pack-<?= e($shownKey) ?>">
            <div class="mbw-card-head">
                <h2><?= icon('reports') ?><?= e((string) $shownSection['title']) ?></h2>
                <div class="mbw-card-tools">
                    <?php if ($canExport): ?>
                        <a class="button secondary" href="<?= e($packLink(['export' => 'pack', 'section' => [$shownKey]])) ?>"><?= icon('download') ?>Excel</a>
                        <a class="button secondary" href="<?= e($packLink(['export' => 'pack_pdf', 'section' => [$shownKey]])) ?>"><?= icon('download') ?>PDF</a>
                    <?php endif; ?>
                    <a class="button secondary" href="<?= e($packLink(['show' => array_values(array_diff($packViewing, [$shownKey]))])) ?>">Hide</a>
                </div>
            </div>
            <?php if ((string) $shownSection['note'] !== ''): ?>
                <p class="hosp-pack-note"><?= e((string) $shownSection['note']) ?></p>
            <?php endif; ?>
            <?php hospitality_pack_render_table($shownSection, $fmt); ?>
        </section>
    <?php endforeach; ?>

    <?php if ($prevSummary !== null): ?>
    <section class="mbw-card" data-collapsible>
        <div class="mbw-card-head"><h2><?= icon('trend-up') ?>Against the period before (<?= e($dateSpan($prevFrom, $prevTo)) ?>)</h2></div>
        <div class="hosp-scroll"><table data-columns="all">
            <thead><tr><th>Measure</th><th class="is-numeric">Current</th><th class="is-numeric">Previous</th><th class="is-numeric">Change</th><th class="is-numeric">Change %</th></tr></thead>
            <tbody>
                <?php foreach ([
                    ['Sales', $periodNet, $prevNet],
                    ...($costed || $prevSummary['costed_net_sales'] > 0.004 ? [
                        ['Sales with a cost', $summary['costed_net_sales'], $prevSummary['costed_net_sales']],
                        ['Recipe cost', $summary['est_cost'], $prevSummary['est_cost']],
                        ['Gross profit', $summary['est_gp'], $prevSummary['est_gp']],
                    ] : []),
                ] as [$measureLabel, $cur, $prev]): ?>
                    <tr><td><?= e($measureLabel) ?></td><td class="is-numeric"><?= $fmt($cur) ?></td><td class="is-numeric"><?= $fmt($prev) ?></td>
                        <td class="is-numeric"><?= $fmt($cur - $prev) ?></td>
                        <td class="is-numeric"><?= $prev != 0.0 ? $fmt(($cur - $prev) / abs($prev) * 100) . '%' : '–' ?></td></tr>
                <?php endforeach; ?>
                <?php if ($summary['weighted_gp_pct'] !== null && $prevSummary['weighted_gp_pct'] !== null): ?>
                <tr><td>Gross profit %</td>
                    <td class="is-numeric"><?= $fmt($summary['weighted_gp_pct']) ?><?= $summary['weighted_gp_pct'] !== null ? '%' : '' ?></td>
                    <td class="is-numeric"><?= $fmt($prevSummary['weighted_gp_pct']) ?><?= $prevSummary['weighted_gp_pct'] !== null ? '%' : '' ?></td>
                    <td class="is-numeric" colspan="2"><?= ($summary['weighted_gp_pct'] !== null && $prevSummary['weighted_gp_pct'] !== null)
                        ? $fmt($summary['weighted_gp_pct'] - $prevSummary['weighted_gp_pct']) . ' points' : '' ?></td></tr>
                <?php endif; ?>
            </tbody>
        </table></div>
    </section>
    <?php else: ?>
        <p class="hosp-foot">There is no comparison with the period before, because it falls outside this fiscal year.</p>
    <?php endif; ?>

    <?php if ($costed): ?>
    <section class="mbw-card" data-collapsible id="categories">
        <div class="mbw-card-head"><h2><?= icon('pie') ?>Gross profit by category</h2></div>
        <div class="hosp-scroll"><table data-columns="all">
            <thead><tr><th>Category</th><th class="is-numeric">Dishes</th><th class="is-numeric">Qty</th><th class="is-numeric">Gross</th><th class="is-numeric">Discount</th><th class="is-numeric">VAT</th><th class="is-numeric">Sales</th><th class="is-numeric">Recipe cost</th><th class="is-numeric">Gross profit</th><th class="is-numeric">GP %</th><th class="is-numeric">Share of sales</th><th class="is-numeric">Share of profit</th></tr></thead>
            <tbody>
                <?php if ($categoryRows === []): ?><tr><td colspan="12">No valid costed sales in this range.</td></tr><?php endif; ?>
                <?php $catTotals = ['net' => 0.0, 'cost' => 0.0, 'gp' => 0.0]; ?>
                <?php foreach ($categoryRows as $row): ?>
                    <?php $catTotals['net'] += $row['net_sales']; $catTotals['cost'] += $row['est_cost']; $catTotals['gp'] += $row['est_gp']; ?>
                    <tr>
                        <td><strong><?= e($row['group']) ?></strong></td>
                        <td class="is-numeric"><?= (int) $row['item_count'] ?></td>
                        <td class="is-numeric"><?= e(rtrim(rtrim(number_format($row['net_qty'], 3), '0'), '.')) ?></td>
                        <td class="is-numeric"><?= $fmt($row['gross_sales']) ?></td>
                        <td class="is-numeric"><?= $fmt($row['discount']) ?></td>
                        <td class="is-numeric"><?= $fmt($row['vat']) ?></td>
                        <td class="is-numeric"><?= $fmt($row['net_sales']) ?></td>
                        <td class="is-numeric"><?= $fmt($row['est_cost']) ?></td>
                        <td class="is-numeric"><?= $fmt($row['est_gp']) ?></td>
                        <td class="is-numeric"><?= $fmt($row['gp_pct']) ?><?= $row['gp_pct'] !== null ? '%' : '' ?></td>
                        <td class="is-numeric"><?= $fmt($row['sales_contribution_pct']) ?><?= $row['sales_contribution_pct'] !== null ? '%' : '' ?></td>
                        <td class="is-numeric"><?= $fmt($row['gp_contribution_pct']) ?><?= $row['gp_contribution_pct'] !== null ? '%' : '' ?></td>
                    </tr>
                <?php endforeach; ?>
                <?php if ($categoryRows !== []): ?>
                    <tr class="hosp-total"><td colspan="6">Total</td><td class="is-numeric"><?= $fmt($catTotals['net']) ?></td><td class="is-numeric"><?= $fmt($catTotals['cost']) ?></td><td class="is-numeric"><?= $fmt($catTotals['gp']) ?></td><td class="is-numeric"><?= $catTotals['net'] != 0.0 ? $fmt($catTotals['gp'] / $catTotals['net'] * 100) . '%' : '–' ?></td><td colspan="2"></td></tr>
                <?php endif; ?>
            </tbody>
        </table></div>
        
    </section>

    <section class="mbw-card" data-collapsible id="items">
        <div class="mbw-card-head"><h2><?= icon('receipt-voucher') ?>Gross profit by dish</h2></div>
        <?php
        // Returns, and the number of bills, only exist where the sales came from
        // invoices; a column of noughts tells nobody anything.
        $hasReturns = array_filter($itemRows, static fn (array $r): bool => $r['qty_returned'] > 0) !== [];
        $qtyText = static fn (float $q): string => rtrim(rtrim(number_format($q, 3), '0'), '.');
        ?>
        <div class="hosp-scroll"><table data-columns="all">
            <thead><tr><th>Dish</th><?php if ($hasReturns): ?><th class="is-numeric">Sold</th><th class="is-numeric">Returned</th><?php endif; ?><th class="is-numeric"><?= $hasReturns ? 'Net qty' : 'Qty' ?></th><th class="is-numeric">Sales</th><th class="is-numeric">Average price</th><th class="is-numeric">Cost each</th><th class="is-numeric">Recipe cost</th><th class="is-numeric">Gross profit</th><th class="is-numeric">GP %</th><th class="is-numeric">Share of sales</th><th class="is-numeric">Share of profit</th><th>Last sold</th></tr></thead>
            <tbody>
                <?php foreach ($itemRows as $row): ?>
                    <tr>
                        <td><?php if ($row['menu_item_id'] > 0): ?><a href="<?= e(url('admin/hospitality.php?view=recipes&menu_item=' . $row['menu_item_id'])) ?>" title="Open its recipe"><?= e($row['group']) ?></a><?php else: ?><?= e($row['group']) ?><?php endif; ?></td>
                        <?php if ($hasReturns): ?><td class="is-numeric"><?= e($qtyText($row['qty_sold'])) ?></td><td class="is-numeric"><?= e($qtyText($row['qty_returned'])) ?></td><?php endif; ?>
                        <td class="is-numeric"><?= e($qtyText($row['net_qty'])) ?></td>
                        <td class="is-numeric"><?= $fmt($row['net_sales']) ?></td>
                        <td class="is-numeric"><?= $fmt($row['avg_price']) ?></td>
                        <td class="is-numeric"><?= $fmt($row['avg_cost']) ?></td>
                        <td class="is-numeric"><?= $fmt($row['est_cost']) ?></td>
                        <td class="is-numeric"><?= $fmt($row['est_gp']) ?></td>
                        <td class="is-numeric"><?= e($pct($row['gp_pct'])) ?></td>
                        <td class="is-numeric"><?= e($pct($row['sales_contribution_pct'])) ?></td>
                        <td class="is-numeric"><?= e($pct($row['gp_contribution_pct'])) ?></td>
                        <td><?= e(app_date($row['last_sale'])) ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table></div>
        <p class="hosp-foot">The category and dish tables cover dishes that have a recipe cost.</p>
    </section>

    <section class="mbw-card" data-collapsible>
        <div class="mbw-card-head"><h2><?= icon('calendar') ?>Day by day</h2></div>
        <?php
        // Every trading day with ALL its sales, and beside it the part that has
        // a cost. Books kept from invoices have only the costed lines to show.
        $dayRows = hospitality_pack_sales_by($companyId, $rangeFrom, $rangeTo, 'day')
            ?: array_map(static fn (array $r): array => $r + ['costed_net_sales' => $r['net_sales']], hospitality_grouped($companyId, $rangeFrom, $rangeTo, 'period_day'));
        usort($dayRows, static fn (array $a, array $b): int => strcmp((string) $b['group'], (string) $a['group']));
        ?>
        <div class="hosp-scroll"><table data-columns="all">
            <thead><tr><th>Date</th><th class="is-numeric">Sales</th><th class="is-numeric">Sales with a cost</th><th class="is-numeric">Recipe cost</th><th class="is-numeric">Gross profit</th><th class="is-numeric">GP %</th></tr></thead>
            <tbody>
                <?php foreach ($dayRows as $row): ?>
                    <tr><td><?= e(app_date((string) $row['group'])) ?></td><td class="is-numeric"><?= $fmt($row['net_sales']) ?></td><td class="is-numeric"><?= $fmt($row['costed_net_sales']) ?></td><td class="is-numeric"><?= $row['est_cost'] !== null ? $fmt($row['est_cost']) : '–' ?></td><td class="is-numeric"><?= $row['est_gp'] !== null ? $fmt($row['est_gp']) : '–' ?></td><td class="is-numeric"><?= e($pct($row['gp_pct'])) ?></td></tr>
                <?php endforeach; ?>
            </tbody>
        </table></div>
    </section>
    <?php endif; ?>

    <?php if ($problems !== []): ?>
    <section class="mbw-card" data-collapsible id="dishes-without-cost">
        <div class="mbw-card-head"><h2><?= icon('tasks') ?>Dishes without a cost (<?= count($problems) ?>)</h2></div>
        <?php $problemTable($problems); ?>
    </section>
    <?php endif; ?>

    <details class="hosp-method">
        <summary>How these figures are worked out</summary>
        <p>
            Costing basis: <?= e((string) $settings['costing_basis'] === 'sale_date' ? 'recipe and ingredient costs in force on the SALE date' : 'costs at calculation date') ?>.
            Ingredient cost source: <?= e((string) $settings['cost_source']) ?>.
            VAT: sales are analysed <?= (int) $settings['net_of_vat'] === 1 ? 'net of VAT/tax' : 'inclusive of VAT/tax' ?>.
            Invoice discount: <?= (int) $settings['include_invoice_discount'] === 1 ? 'allocated to lines in proportion to line taxable value' : 'not allocated' ?>.
            Returns: negative-quantity lines reverse; cancelled and draft sales are excluded.
            Uncosted sales are listed separately, not treated as zero-cost.
            Recipe version: the one covering the sale date is snapshotted.
            <strong>Reference estimate only. Not posted Cost of Goods Sold.</strong>
        </p>
    </details>

<?php elseif ($view === 'sales-upload'): ?>
    <?php
    // false: this screen posts the two-sheet upload, whose debit comes from the
    // invoice sheet rather than a receivable ledger.
    $configErrors = hospitality_posting_config_errors($companyId, $settings, false);

    // Preview the held pair when a token is present. Problems render inline
    // (the page header is already out, so flash() would only show next load).
    $salesPreview = null;
    $salesPreviewProblem = null;
    $salesToken = (string) ($_GET['token'] ?? '');
    if ($salesToken !== '') {
        $storedSheet = hospitality_sales_stored_file($salesUploadDir, $salesToken);
        if ($storedSheet === null) {
            $salesToken = '';
            $salesPreviewProblem = 'The uploaded sheets have expired. Upload them again.';
        } else {
            $storedSecond = hospitality_sales_stored_file($salesUploadDir, $salesToken, '-b');
            try {
                $salesPreview = hospitality_workbook_parse(
                    $storedSheet['path'], $storedSheet['extension'],
                    $storedSecond['path'] ?? null, $storedSecond['extension'] ?? null,
                    $companyId, $fiscalYearId, $settings
                );
            } catch (Throwable $exception) {
                $salesPreviewProblem = 'Could not read the sheets: ' . $exception->getMessage();
            }
            if ($salesPreview !== null && isset($salesPreview['error'])) {
                // The files are deliberately KEPT: the usual reason to land
                // here is a missing second sheet, and the fix is to add it
                // rather than to upload the first one all over again.
                $salesPreviewProblem = (string) $salesPreview['error'];
                $salesPreview = null;
            }
        }
    }

    ?>

    <?php if ($salesPreview === null): ?>
    <?php if ($salesPreviewProblem !== null): ?>
        <div class="notice error"><?= e($salesPreviewProblem) ?></div>
    <?php endif; ?>
    <?php if ($configErrors !== []): ?>
        <div class="notice error">
            <strong>Before posting:</strong> <?= e(implode(' ', $configErrors)) ?>
            <a href="<?= e(url('admin/hospitality.php?view=settings')) ?>">Open Settings →</a>
        </div>
    <?php endif; ?>

    <?php $costNotice('sales-upload', $fyStart, $fyEnd); ?>
    <section class="mbw-card" data-collapsible>
        <div class="mbw-card-head"><h2><?= icon('upload') ?>Upload daily sales sheet</h2><div class="mbw-card-tools"><button type="button" class="button secondary" id="sales-upload-instructions-open" aria-haspopup="dialog" aria-controls="sales-upload-instructions"><?= icon('about') ?>Instructions</button></div></div>
        <?php if (!$canPost): ?>
            <div class="notice error">You do not have permission to post sales (hospitality create permission needed).</div>
        <?php else: ?>
        <form method="post" enctype="multipart/form-data" class="hosp-upload-toolbar">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="sales_upload_file">
            <input type="hidden" name="back_view" value="sales-upload">
            <label class="hosp-workbook-field"><span>Sales workbook <small>.xlsx · Both sheets · Max 10 MB</small></span>
                <input type="file" name="sales_file" accept=".xlsx" required>
                
            </label>
            <div class="hosp-upload-actions">
                <button type="submit" class="button"><?= icon('upload') ?>Upload &amp; Preview</button>
                <?php if ($hasXlsx): ?><a class="button secondary" href="<?= e(url('admin/hospitality.php?view=sales-upload&template=xlsx')) ?>"><?= icon('download') ?>Download template</a><?php endif; ?>
            </div>
        </form>
        <?php endif; ?>
    </section>
        <dialog id="sales-upload-instructions" class="hosp-dialog" aria-labelledby="sales-upload-instructions-title">
        <div class="mbw-card-head"><h2 id="sales-upload-instructions-title">Upload instructions</h2><button type="button" class="button secondary" id="sales-upload-instructions-close" autofocus>Close</button></div>
        <div class="hosp-scroll"><table data-columns="all">
            <thead><tr><th>Column</th><th>Required</th><th>What it takes</th></tr></thead>
            <tbody>
                <tr><td>Date (AD or BS)</td><td>Yes</td><td>YYYY-MM-DD. Years 2064+ are read as Bikram Sambat. One voucher per date.</td></tr>
                <tr><td>Category</td><td>Yes</td><td>Sales category (Food, Beverage, Bar…). Selects the sales ledger.</td></tr>
                <tr><td>Item</td><td>Yes</td><td>Item name. An item mapping overrides the category ledger.</td></tr>
                <tr><td>Qty</td><td>Optional</td><td>Units sold. Not used in the posting.</td></tr>
                <tr><td>Total Sales Amount</td><td>Yes</td><td>Row's sales value before discount<?= (int) ($settings['post_amount_includes_vat'] ?? 1) === 1 ? ', including VAT (extracted at ' . e(number_format((float) ($settings['post_vat_rate'] ?? 13), 2)) . '%)' : ' excluding VAT (added at ' . e(number_format((float) ($settings['post_vat_rate'] ?? 13), 2)) . '%)' ?>.</td></tr>
                <tr><td>Discount</td><td>Optional</td><td>Debited to the Discount ledger, deducted from the receivable.</td></tr>
                <tr><td>VAT</td><td>Optional</td><td>Overrides the rate-based calculation for that row.</td></tr>
            </tbody>
        </table></div>
        </dialog>
        <script>
        (() => {
            const dialog = document.getElementById('sales-upload-instructions');
            const opener = document.getElementById('sales-upload-instructions-open');
            const closer = document.getElementById('sales-upload-instructions-close');
            opener.addEventListener('click', () => dialog.showModal());
            closer.addEventListener('click', () => dialog.close());
            dialog.addEventListener('close', () => opener.focus());
        })();
        </script>

    <?php
    // What used to be an Upload History is now a set of readings OF what was
    // uploaded. The sheets are the record, so a report here can only ever be a
    // view of them -- there is no second accumulation to drift out of step.
    $reportKey = (string) ($_GET['report'] ?? 'sheet');
    $reportOptions = hospitality_sales_report_options();
    if (!isset($reportOptions[$reportKey])) {
        $reportKey = 'sheet';
    }
    [$defaultFrom, $defaultTo] = hospitality_sales_report_default_range($companyId);
    $reportFrom = $clampDate(trim((string) ($_GET['rfrom'] ?? $defaultFrom)));
    $reportTo = $clampDate(trim((string) ($_GET['rto'] ?? $defaultTo)));
    if ($reportTo < $reportFrom) {
        $reportTo = $reportFrom;
    }
    $reportPage = max(1, (int) ($_GET['rpage'] ?? 1));
    $reportSort = (string) ($_GET['rsort'] ?? '');
    $reportDir = jw_enum_like($_GET['rdir'] ?? null, ['asc', 'desc'], 'asc');
    $report = hospitality_sales_report($companyId, $reportFrom, $reportTo, $reportKey, $reportPage, 200, $reportSort, $reportDir);
    $reportPages = (int) ceil($report['total_rows'] / 200);
    /** The query behind every link on this card, so filter and sort travel together. */
    $reportQuery = static function (array $overrides = []) use ($reportKey, $reportFrom, $reportTo, $reportSort, $reportDir, $reportPage): string {
        return http_build_query(array_merge([
            'view' => 'sales-upload', 'report' => $reportKey,
            'rfrom' => $reportFrom, 'rto' => $reportTo,
            'rsort' => $reportSort, 'rdir' => $reportDir, 'rpage' => $reportPage,
        ], $overrides));
    };
    ?>
    <section class="mbw-card" data-collapsible>
        <div class="mbw-card-head">
            <h2><?= icon('reports') ?>Sales reports</h2>
            <?php if (user_can_do('hospitality', 'export') && $report['rows'] !== []): ?>
                <div class="mbw-card-tools"><?php // The file holds the whole report, sorted as it is on screen. ?>
                    <?php foreach (['csv' => ['CSV', 'download'], 'xlsx' => ['Excel', 'download'], 'print' => ['PDF', 'printer']] as $exportFormat => [$exportLabel, $exportIcon]): ?>
                        <a class="button secondary"<?= $exportFormat === 'print' ? ' target="_blank" rel="noopener"' : '' ?>
                           href="<?= e(url('admin/hospitality.php?' . $reportQuery(['export' => $exportFormat]))) ?>"><?= icon($exportIcon) ?><?= e($exportLabel) ?></a>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
        <form method="get" class="hosp-sales-filters">
            <input type="hidden" name="view" value="sales-upload">
            <input type="hidden" name="rsort" value="<?= e($reportSort) ?>">
            <input type="hidden" name="rdir" value="<?= e($reportDir) ?>">
            <label>Report
                <select name="report" onchange="this.form.submit()">
                    <?php foreach ($reportOptions as $optionKey => $optionLabel): ?>
                        <option value="<?= e($optionKey) ?>" <?= $reportKey === $optionKey ? 'selected' : '' ?>><?= e($optionLabel) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label>From<input type="date" name="rfrom" value="<?= e($reportFrom) ?>" min="<?= e($fyStart) ?>" max="<?= e($fyEnd) ?>"></label>
            <label>To<input type="date" name="rto" value="<?= e($reportTo) ?>" min="<?= e($fyStart) ?>" max="<?= e($fyEnd) ?>"></label>
            <button type="submit" class="button"><?= icon('search') ?>Show report</button>
        </form>
        <?php if (isset($report['note'])): ?>
            <div class="notice"><?= e((string) $report['note']) ?></div>
        <?php endif; ?>
        <?php
        // WHAT A TICK SELECTS IS THE VOUCHER, not the row. An upload posts one
        // voucher per sale date carrying every item line of that day, both
        // party legs and the VAT leg; taking a single item row out of it would
        // leave an entry whose debits no longer match its credits. So a row
        // hands over the voucher(s) behind it, and each goes whole.
        $canDeleteSales = user_can_do('hospitality', 'post') && user_can_do('accounting', 'post');
        $anySelectable = false;
        foreach ($report['rows'] as $checkRow) {
            if (($checkRow['voucher_id_list'] ?? []) !== []) { $anySelectable = true; break; }
        }
        $showSelect = $canDeleteSales && $anySelectable;
        ?>
        <form method="post" id="salesReportDelete" onsubmit="return window.hsConfirmDelete ? window.hsConfirmDelete(this) : false;">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="delete_sales_vouchers">
        <input type="hidden" name="report" value="<?= e($reportKey) ?>">
        <input type="hidden" name="rfrom" value="<?= e($reportFrom) ?>">
        <input type="hidden" name="rto" value="<?= e($reportTo) ?>">
        <div class="hosp-scroll"><table data-columns="all">
            <thead><tr>
                <?php if ($showSelect): ?>
                    <th style="width:34px"><input type="checkbox" id="hsSelectAll" title="Select every row in this report"
                        aria-label="Select all rows"></th>
                <?php endif; ?>
                <?php foreach ($report['columns'] as [$columnKey, $columnLabel, $columnNumeric]): ?>
                    <?php
                    // Every heading sorts, and clicking the active one reverses it.
                    $isSorted = $reportSort === $columnKey;
                    $nextDir = ($isSorted && $reportDir === 'asc') ? 'desc' : 'asc';
                    $arrow = $isSorted ? ($reportDir === 'asc' ? ' ▲' : ' ▼') : ' ⇅';
                    ?>
                    <th<?= $columnNumeric ? ' class="is-numeric"' : '' ?>>
                        <a href="<?= e(url('admin/hospitality.php?' . $reportQuery(['rsort' => $columnKey, 'rdir' => $nextDir, 'rpage' => 1]))) ?>"
                           style="color:inherit;text-decoration:none;white-space:nowrap"
                           title="Sort by <?= e($columnLabel) ?> (<?= $nextDir === 'asc' ? 'ascending' : 'descending' ?>)"><?= e($columnLabel) ?><span style="opacity:<?= $isSorted ? '1' : '.35' ?>"><?= $arrow ?></span></a>
                    </th>
                <?php endforeach; ?>
            </tr></thead>
            <tbody>
                <?php if ($report['rows'] === []): ?>
                    <tr><td class="hosp-sales-empty" colspan="<?= max(1, count($report['columns'])) + ($showSelect ? 1 : 0) ?>">No sales uploaded for <?= e(app_date($reportFrom)) ?> to <?= e(app_date($reportTo)) ?>.</td></tr>
                <?php endif; ?>
                <?php foreach ($report['rows'] as $reportRow): ?>
                    <?php $rowVouchers = (array) ($reportRow['voucher_id_list'] ?? []); ?>
                    <tr>
                        <?php if ($showSelect): ?>
                            <td><?php if ($rowVouchers !== []): ?>
                                <input type="checkbox" class="hs-row-select" name="voucher_ids[]"
                                       value="<?= e(implode(',', $rowVouchers)) ?>"
                                       aria-label="Select <?= e((string) ($reportRow['label'] ?? '')) ?>">
                            <?php endif; ?></td>
                        <?php endif; ?>
                        <?php foreach ($report['columns'] as [$columnKey, $columnLabel, $columnNumeric]): ?>
                            <td<?= $columnNumeric ? ' class="is-numeric"' : '' ?>><?php
                                $cellValue = $reportRow[$columnKey] ?? '';
                                if ($columnKey === 'voucher_ids') {
                                    // The number, linked to the entry it raised,
                                    // so a wrong figure here reaches its voucher
                                    // in one click instead of a hunt.
                                    if ($rowVouchers === []) {
                                        echo '<span class="mbw-pill tone-gray">not posted</span>';
                                    } elseif (count($rowVouchers) === 1) {
                                        // To the register, not to the voucher
                                        // editor: these vouchers are owned by
                                        // this screen and the editor refuses
                                        // them, so sending somebody there
                                        // would only earn them a refusal.
                                        echo '<a href="' . e(url('admin/accounting.php?q=' . urlencode((string) $cellValue)))
                                            . '" title="Find this entry in the Voucher Register">' . e((string) $cellValue) . '</a>';
                                    } else {
                                        echo '<span title="' . e(implode(', ', array_map('strval', $rowVouchers)))
                                            . '">' . e((string) $cellValue) . '</span>';
                                    }
                                } elseif (!$columnNumeric) {
                                    // A plain date follows the AD/BS switch like every other.
                                    echo e(preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $cellValue) ? app_date((string) $cellValue) : (string) $cellValue);
                                } elseif ($columnKey === 'qty') {
                                    echo e(rtrim(rtrim(number_format((float) $cellValue, 3, '.', ','), '0'), '.'));
                                } elseif (in_array($columnKey, ['line_count', 'invoices'], true)) {
                                    echo (int) $cellValue;
                                } else {
                                    echo $fmt((float) $cellValue);
                                }
                            ?></td>
                        <?php endforeach; ?>
                    </tr>
                <?php endforeach; ?>
            </tbody>
            <?php if ($report['rows'] !== []): ?>
            <tfoot><tr>
                <?php if ($showSelect): ?><th></th><?php endif; ?>
                <?php foreach ($report['columns'] as $columnIndex => [$columnKey, $columnLabel, $columnNumeric]): ?>
                    <?php if ($columnIndex === 0): ?>
                        <th>Total (<?= (int) $report['total_rows'] ?> row<?= $report['total_rows'] === 1 ? '' : 's' ?>)</th>
                    <?php elseif ($columnNumeric && isset($report['totals'][$columnKey])): ?>
                        <th class="is-numeric"><?= in_array($columnKey, ['line_count', 'invoices'], true)
                            ? (int) $report['totals'][$columnKey]
                            : ($columnKey === 'qty'
                                ? e(rtrim(rtrim(number_format((float) $report['totals'][$columnKey], 3, '.', ','), '0'), '.'))
                                : $fmt((float) $report['totals'][$columnKey])) ?></th>
                    <?php else: ?>
                        <th></th>
                    <?php endif; ?>
                <?php endforeach; ?>
            </tr></tfoot>
            <?php endif; ?>
        </table></div>
        <?php if ($showSelect): ?>
            <div class="hosp-table-foot">
                <button type="submit" class="button secondary mbw-delete-action" id="hsDeleteButton" disabled><?= icon('trash') ?>Delete selected</button>
                <span id="hsSelectedCount">Nothing selected.</span>
            </div>
        <?php endif; ?>
        </form>
        <?php if ($showSelect): ?>
        <script>
        (function () {
            var form = document.getElementById('salesReportDelete');
            if (!form) { return; }
            var all = document.getElementById('hsSelectAll');
            var boxes = function () { return form.querySelectorAll('.hs-row-select'); };
            var count = document.getElementById('hsSelectedCount');
            // A tick can stand for several vouchers when the report is grouped,
            // so the running total counts VOUCHERS, not ticks — otherwise
            // "3 selected" would delete thirty days.
            function tally() {
                var rows = 0;
                var vouchers = 0;
                Array.prototype.forEach.call(boxes(), function (box) {
                    if (!box.checked) { return; }
                    rows++;
                    vouchers += box.value.split(',').filter(Boolean).length;
                });
                if (all) {
                    all.checked = rows > 0 && rows === boxes().length;
                    all.indeterminate = rows > 0 && rows < boxes().length;
                }
                document.getElementById('hsDeleteButton').disabled = rows === 0;
                count.textContent = rows === 0
                    ? 'Nothing selected.'
                    : rows + ' row(s) selected — ' + vouchers + ' daily voucher(s) will be deleted.';
            }
            if (all) {
                all.addEventListener('change', function () {
                    Array.prototype.forEach.call(boxes(), function (box) { box.checked = all.checked; });
                    tally();
                });
            }
            form.addEventListener('change', function (ev) {
                if (ev.target && ev.target.classList.contains('hs-row-select')) { tally(); }
            });
            tally();
        })();
        function hsConfirmDelete(form) {
            var picked = form.querySelectorAll('.hs-row-select:checked');
            if (picked.length === 0) {
                alert('Tick the rows you want removed first.');
                return false;
            }
            var vouchers = 0;
            Array.prototype.forEach.call(picked, function (box) {
                vouchers += box.value.split(',').filter(Boolean).length;
            });
            return confirm('Delete ' + vouchers + ' daily sales voucher(s) and every uploaded line behind them?\n\n'
                + 'The sales, party and VAT entries go with them. This cannot be undone — re-upload the sheet to put them back.');
        }
        </script>
        <?php endif; ?>
        <?php if ($reportPages > 1): ?>
            <div class="hosp-table-foot">
                <span>Page <?= $reportPage ?> of <?= $reportPages ?></span>
                <?php if ($reportPage > 1): ?>
                    <a class="button secondary" href="<?= e(url('admin/hospitality.php?' . $reportQuery(['rpage' => $reportPage - 1]))) ?>">Previous</a>
                <?php endif; ?>
                <?php if ($reportPage < $reportPages): ?>
                    <a class="button secondary" href="<?= e(url('admin/hospitality.php?' . $reportQuery(['rpage' => $reportPage + 1]))) ?>">Next</a>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </section>

    <?php
    $savedRunsStmt = db()->prepare("SELECT r.id, r.costing_date, r.status, r.source, r.upload_id, r.generated_at, r.recalculated_at,
            COUNT(l.id) AS line_count,
            SUM(CASE WHEN l.status = 'costed' THEN 1 ELSE 0 END) AS costed_count,
            COALESCE(SUM(CASE WHEN l.status = 'costed' THEN l.net_sales END), 0) AS net_sales,
            COALESCE(SUM(CASE WHEN l.status = 'costed' THEN l.total_cost END), 0) AS est_cost,
            COALESCE(SUM(CASE WHEN l.status = 'costed' THEN l.gross_profit END), 0) AS est_gp
        FROM hospitality_costing_runs r
        LEFT JOIN hospitality_costing_lines l ON l.run_id = r.id
        WHERE r.company_id = :cid
        GROUP BY r.id ORDER BY r.costing_date DESC LIMIT 30");
    $savedRunsStmt->execute(['cid' => $companyId]);
    $savedRuns = $savedRunsStmt->fetchAll();
    ?>
    <section class="mbw-card" data-collapsible>
        <div class="mbw-card-head"><h2><?= icon('coins') ?>Cost of each day's sales<?= count($savedRuns) === 30 ? ' (last 30 days)' : '' ?></h2>
            <?php if ($canCost && $savedRuns !== []): ?><div class="mbw-card-tools"><?php $costButton('sales-upload', $reportFrom, $reportTo, 'Work out again', true); ?></div><?php endif; ?>
        </div>
        <div class="hosp-scroll"><table data-columns="all">
            <thead><tr><th>Date</th><th>Status</th><th class="is-numeric">Lines with a cost</th><th class="is-numeric">Sales</th><th class="is-numeric">Recipe cost</th><th class="is-numeric">Gross profit</th><th class="is-numeric">GP %</th><th>Worked out</th><th></th></tr></thead>
            <tbody>
                <?php if ($savedRuns === []): ?><tr><td class="hosp-sales-empty" colspan="9">Nothing here yet. The cost is worked out as soon as a sales sheet is posted.</td></tr><?php endif; ?>
                <?php foreach ($savedRuns as $savedRun): ?>
                    <?php $runNet = (float) $savedRun['net_sales']; ?>
                    <tr>
                        <?php [$runLabel, $runTone] = match ((string) $savedRun['status']) {
                            'costed' => ['Complete', 'tone-green'],
                            'partial' => ['Some dishes missing', 'tone-amber'],
                            default => ['No recipe found', 'tone-red'],
                        }; ?>
                        <td><strong><?= e(app_date((string) $savedRun['costing_date'])) ?></strong></td>
                        <td><span class="mbw-pill <?= e($runTone) ?>"><?= e($runLabel) ?></span></td>
                        <td class="is-numeric"><?= (int) $savedRun['costed_count'] ?>/<?= (int) $savedRun['line_count'] ?></td>
                        <td class="is-numeric"><?= $fmt($runNet) ?></td>
                        <td class="is-numeric"><?= $fmt((float) $savedRun['est_cost']) ?></td>
                        <td class="is-numeric"><?= $fmt((float) $savedRun['est_gp']) ?></td>
                        <td class="is-numeric"><?= $runNet != 0.0 ? $fmt((float) $savedRun['est_gp'] / $runNet * 100) . '%' : '–' ?></td>
                        <?php $workedOut = (string) (($savedRun['recalculated_at'] ?? '') ?: $savedRun['generated_at']); ?>
                        <td><small><?= e(app_date($workedOut) . date(', H:i', strtotime($workedOut))) ?></small></td>
                        <td class="hosp-row-action">
                            <a class="button secondary" href="<?= e(url('admin/hospitality.php?view=reports&from=' . $savedRun['costing_date'] . '&to=' . $savedRun['costing_date'])) ?>"><?= icon('reports') ?>Report</a>
                            <?php if ($canRecalc): ?>
                                <form method="post" data-confirm="Remove the cost worked out for <?= e(app_date((string) $savedRun['costing_date'])) ?>? The sales stay, and it can be worked out again.">
                                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                    <input type="hidden" name="action" value="delete_costing_run">
                                    <input type="hidden" name="run_id" value="<?= (int) $savedRun['id'] ?>">
                                    <button type="submit" class="button secondary mbw-delete-action"><?= icon('trash') ?>Remove cost</button>
                                </form>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table></div>
    </section>

    <?php else: ?>
    <?php
    $pvItems = $salesPreview['items'];
    $pvInvoices = $salesPreview['invoices'];
    $pvRecon = $salesPreview['reconciliation'];
    $pvTotals = $pvItems['totals'];
    $pvBlocked = !$pvRecon['ok'] || $pvItems['errors'] > 0 || $pvInvoices['errors'] > 0 || $salesPreview['config_errors'] !== [];
    ?>
    <section class="mbw-card">
        <div class="mbw-card-head"><h2><?= icon('eye') ?>Check before posting</h2><div class="mbw-card-tools"><a class="button secondary" href="<?= e(url('admin/hospitality.php?view=sales-upload')) ?>"><?= icon('upload') ?>Upload a different file</a></div></div>
        <div class="mbw-stat-row">
            <?php foreach ([
                ['Item lines', $pvItems['valid'] . ($pvItems['errors'] > 0 ? ' (' . $pvItems['errors'] . ' in error)' : '')],
                ['Invoices', $pvInvoices['valid'] . ($pvInvoices['errors'] > 0 ? ' (' . $pvInvoices['errors'] . ' in error)' : '')],
                ['Days (one voucher each)', (string) count($pvItems['days'])],
                ['Sales before VAT', $sym . $fmt((float) $pvTotals['taxable'])],
                ['VAT', $sym . $fmt((float) $pvTotals['vat'])],
                ['Billed with VAT', $sym . $fmt((float) $pvTotals['total'])],
            ] as [$statLabel, $statValue]): ?>
                <div class="mbw-stat"><span><?= e($statLabel) ?></span><strong><?= e($statValue) ?></strong></div>
            <?php endforeach; ?>
        </div>

        <!-- The reconciliation is the whole point of taking two sheets, so it
             is the first thing on the page rather than a footnote. -->
        <div class="notice <?= $pvRecon['ok'] ? '' : 'error' ?>">
            <strong><?= $pvRecon['ok'] ? 'The two sheets agree.' : 'The two sheets do not agree — nothing can be posted until they do.' ?></strong>
            <?php if ($pvRecon['ok']): ?>
                Both cover <?= e((string) $pvRecon['item_range'][0]) ?> to <?= e((string) $pvRecon['item_range'][1]) ?>, and every money column matches.
            <?php else: ?>
                <ul class="hosp-list">
                    <?php foreach ($pvRecon['problems'] as $problem): ?><li><?= e($problem) ?></li><?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </div>
        <div class="hosp-scroll"><table data-columns="all">
            <thead><tr><th>Checked</th><th class="is-numeric">Item-wise sheet</th><th class="is-numeric">Invoice-wise sheet</th><th class="is-numeric">Difference</th></tr></thead>
            <tbody>
                <tr>
                    <td>Trading period</td>
                    <td class="is-numeric"><?= e((string) $pvRecon['item_range'][0]) ?> → <?= e((string) $pvRecon['item_range'][1]) ?></td>
                    <td class="is-numeric"><?= e((string) $pvRecon['invoice_range'][0]) ?> → <?= e((string) $pvRecon['invoice_range'][1]) ?></td>
                    <td class="is-numeric"><?= $pvRecon['item_range'] === $pvRecon['invoice_range']
                        ? '<span class="mbw-pill tone-green">Same</span>'
                        : '<span class="mbw-pill tone-red">Different</span>' ?></td>
                </tr>
                <?php foreach ($pvRecon['differences'] as $difference): ?>
                    <tr>
                        <td><?= e((string) $difference['label']) ?></td>
                        <td class="is-numeric"><?= $fmt((float) $difference['items']) ?></td>
                        <td class="is-numeric"><?= $fmt((float) $difference['invoices']) ?></td>
                        <td class="is-numeric"><?= abs((float) $difference['gap']) < 0.011
                            ? '<span class="mbw-pill tone-green">Agrees</span>'
                            : '<span class="mbw-pill tone-red">' . $fmt((float) $difference['gap']) . '</span>' ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table></div>

        <?php if ($salesPreview['config_errors'] !== []): ?>
            <div class="notice error"><strong>Posting setup incomplete:</strong> <?= e(implode(' ', $salesPreview['config_errors'])) ?></div>
        <?php endif; ?>
        <?php if ($salesPreview['duplicate_dates'] !== []): ?>
            <div class="notice error"><strong>Already posted dates:</strong> <?= e(implode(', ', $salesPreview['duplicate_dates'])) ?>. Post again only for additional sales on those days.</div>
        <?php endif; ?>
    </section>

    <section class="mbw-card" data-collapsible>
        <div class="mbw-card-head"><h2><?= icon('journal') ?>The entry each day will post</h2></div>
        <div class="hosp-scroll"><table data-columns="all">
            <thead><tr><th>Date</th><th>Debit — settled to</th><th>Credit — sales by category</th><th class="is-numeric">VAT</th><th class="is-numeric">Voucher total</th></tr></thead>
            <tbody>
                <?php if ($pvItems['days'] === []): ?><tr><td colspan="5">No valid rows — fix the errors below.</td></tr><?php endif; ?>
                <?php foreach ($pvItems['days'] as $dayDate => $day): ?>
                    <?php $dayInvoice = $pvInvoices['days'][$dayDate] ?? null; ?>
                    <tr>
                        <td><strong><?= e((string) $dayDate) ?></strong></td>
                        <td>
                            <?php if ($dayInvoice === null): ?>
                                <span class="mbw-pill tone-red">Nothing on the invoice sheet for this day</span>
                            <?php else: ?>
                                <?php foreach ($dayInvoice['ledgers'] as $legLedger): ?>
                                    <div><?= e((string) $legLedger['name']) ?> <span class="text-muted"><?= $fmt((float) $legLedger['total']) ?></span></div>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php foreach ($day['ledgers'] as $legLedger): ?>
                                <div><?= e((string) $legLedger['label']) ?> <span class="text-muted"><?= $fmt((float) $legLedger['taxable']) ?></span></div>
                            <?php endforeach; ?>
                        </td>
                        <td class="is-numeric"><?= $fmt((float) $day['vat']) ?></td>
                        <td class="is-numeric"><strong><?= $fmt((float) $day['total']) ?></strong></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table></div>
        
    </section>

    <section class="mbw-card" data-collapsible>
        <div class="mbw-card-head"><h2><?= icon('receipt-voucher') ?>Item-wise sheet (<?= count($pvItems['rows']) ?> row<?= count($pvItems['rows']) === 1 ? '' : 's' ?>)</h2></div>
        <div class="hosp-scroll"><table data-columns="all">
            <thead><tr><th>#</th><th>Date</th><th>Category</th><th>Item</th><th class="is-numeric">Qty</th><th class="is-numeric">Amount</th><th class="is-numeric">Discount</th><th class="is-numeric">Taxable</th><th class="is-numeric">VAT</th><th class="is-numeric">With VAT</th><th>Sales ledger</th></tr></thead>
            <tbody>
                <?php foreach (array_slice($pvItems['rows'], 0, 300) as $previewRow): ?>
                    <tr<?= $previewRow['errors'] !== [] ? ' class="hosp-row-error"' : '' ?>>
                        <td><?= (int) $previewRow['n'] ?></td>
                        <td><?= e((string) ($previewRow['date'] ?? $previewRow['date_raw'])) ?></td>
                        <td><?= e((string) $previewRow['category']) ?></td>
                        <td><?= e((string) $previewRow['item']) ?></td>
                        <td class="is-numeric"><?= e(rtrim(rtrim(number_format((float) $previewRow['qty'], 3, '.', ','), '0'), '.')) ?></td>
                        <td class="is-numeric"><?= $fmt((float) $previewRow['amount']) ?></td>
                        <td class="is-numeric"><?= $fmt((float) $previewRow['discount']) ?></td>
                        <td class="is-numeric"><?= $fmt((float) $previewRow['taxable']) ?></td>
                        <td class="is-numeric"><?= $fmt((float) $previewRow['vat']) ?></td>
                        <td class="is-numeric"><?= $fmt((float) $previewRow['total']) ?></td>
                        <td><?php if ($previewRow['errors'] !== []): ?>
                            <span class="mbw-pill tone-red"><?= e(implode(' ', $previewRow['errors'])) ?></span>
                        <?php else: ?><?= e((string) $previewRow['ledger_label']) ?><?php endif; ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table></div>
        <?php if (count($pvItems['rows']) > 300): ?>
            <p class="hosp-foot">Showing the first 300 of <?= count($pvItems['rows']) ?> rows. All of them will post.</p>
        <?php endif; ?>
    </section>

    <section class="mbw-card" data-collapsible>
        <div class="mbw-card-head"><h2><?= icon('invoice') ?>Invoice-wise sheet (<?= count($pvInvoices['rows']) ?> row<?= count($pvInvoices['rows']) === 1 ? '' : 's' ?>)</h2></div>
        <div class="hosp-scroll"><table data-columns="all">
            <thead><tr><th>#</th><th>Date</th><th>Invoice No</th><th>Payment type</th><th>Ledger code</th><th>Resolved ledger</th><th class="is-numeric">Amount</th><th class="is-numeric">Discount</th><th class="is-numeric">Taxable</th><th class="is-numeric">VAT</th><th class="is-numeric">With VAT</th></tr></thead>
            <tbody>
                <?php foreach (array_slice($pvInvoices['rows'], 0, 300) as $previewRow): ?>
                    <tr<?= $previewRow['errors'] !== [] ? ' class="hosp-row-error"' : '' ?>>
                        <td><?= (int) $previewRow['n'] ?></td>
                        <td><?= e((string) ($previewRow['date'] ?? $previewRow['date_raw'])) ?></td>
                        <td><?= e((string) $previewRow['invoice_no']) ?></td>
                        <td><?= e((string) $previewRow['payment_type']) ?></td>
                        <td><?= e((string) $previewRow['ledger_code']) ?></td>
                        <td><?php if ($previewRow['errors'] !== []): ?>
                            <span class="mbw-pill tone-red"><?= e(implode(' ', $previewRow['errors'])) ?></span>
                        <?php else: ?><span class="mbw-pill tone-green"><?= e((string) $previewRow['ledger_name']) ?></span><?php endif; ?></td>
                        <td class="is-numeric"><?= $fmt((float) $previewRow['amount']) ?></td>
                        <td class="is-numeric"><?= $fmt((float) $previewRow['discount']) ?></td>
                        <td class="is-numeric"><?= $fmt((float) $previewRow['taxable']) ?></td>
                        <td class="is-numeric"><?= $fmt((float) $previewRow['vat']) ?></td>
                        <td class="is-numeric"><?= $fmt((float) $previewRow['total']) ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table></div>
        <?php if (count($pvInvoices['rows']) > 300): ?>
            <p class="hosp-foot">Showing the first 300 of <?= count($pvInvoices['rows']) ?> rows. All of them will post.</p>
        <?php endif; ?>
    </section>

    <section class="mbw-card">
        <div class="mbw-card-head"><h2><?= icon('badge-check') ?>Post</h2></div>
        <?php if (!$canPost): ?>
            <div class="notice error">You do not have permission to post sales.</div>
        <?php elseif ($pvBlocked): ?>
            <div class="notice error">
                Nothing can be posted while the sheets disagree or rows carry errors —
                posting part of a day would leave the two sheets out of step permanently.
                <br><br>Fix them <strong>here</strong> rather than going back to Excel for one cell:
                <form method="post">
                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="action" value="sheet_editor_load">
                    <input type="hidden" name="token" value="<?= e($salesToken) ?>">
                    <button type="submit" class="button secondary"><?= icon('edit') ?> Open in Sheet Editor</button>
                </form>
            </div>
        <?php else: ?>
            <form method="post">
                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                <input type="hidden" name="action" value="sales_upload_commit">
                <input type="hidden" name="back_view" value="sales-upload">
                <input type="hidden" name="token" value="<?= e($salesToken) ?>">
                <?php if ($salesPreview['duplicate_dates'] !== []): ?>
                    <label class="checkbox-line"><input type="checkbox" name="allow_duplicate_dates" value="1"> Post anyway — these sheets hold additional sales for days already posted</label>
                <?php endif; ?>
                <div class="hosp-table-foot">
                    <button type="submit"><?= icon('badge-check') ?>Post <?= count($pvItems['days']) ?> daily voucher<?= count($pvItems['days']) === 1 ? '' : 's' ?></button>
                </div>
            </form>
        <?php endif; ?>
    </section>
    <?php endif; ?>


<?php elseif ($view === 'sheet-editor'): ?>
    <?php
    // What was uploaded, laid out so it can be corrected here.
    //
    // A sheet that will not go in used to mean opening Excel, finding the row,
    // fixing it, saving, and uploading the whole thing again -- for one cell.
    // The rows are held as typed and checked by the same parser that rejected
    // them, so a correction is tested by the code that objected to it.
    //
    // The uploaded FILE is never rewritten. A spreadsheet on disk that no
    // longer says what was uploaded is a worse problem than the one being
    // solved; what posts is what is on this screen.
    $editorState = $_SESSION['hospitality_sheet_editor'] ?? null;
    $editorItemColumns = hospitality_workbook_editor_columns('items');
    $editorInvoiceColumns = hospitality_workbook_editor_columns('invoices');

    // Category and Item are chosen, not typed. A typed category that nothing
    // maps has no sales ledger, and a typed item name that differs by a space
    // becomes a second menu item for the same dish -- both are errors this
    // screen exists to prevent, so it stops offering the chance to make them.
    //
    // The lists include whatever is already on the sheet, even when the books
    // have not seen it before: the editor must never silently change a row it
    // was asked to show, and a first upload legitimately brings new items.
    $editorCategories = [];
    $editorItems = [];
    if ($editorState !== null) {
        foreach ((array) $editorState['items'] as $editorSeen) {
            $seenCategory = trim((string) ($editorSeen['category'] ?? ''));
            if ($seenCategory !== '') {
                $editorCategories[$seenCategory] = true;
            }
            $seenItem = trim((string) ($editorSeen['item'] ?? ''));
            if ($seenItem !== '') {
                $editorItems[$seenItem] = true;
            }
        }
    }
    // Everything the tenant has mapped a ledger to, so a bad category can be
    // corrected to one that actually posts somewhere.
    $editorMapStmt = db()->prepare("SELECT display_value FROM hospitality_sales_ledger_maps
        WHERE company_id = :cid AND map_type = 'category' AND active = 1 ORDER BY display_value ASC");
    $editorMapStmt->execute(['cid' => $companyId]);
    foreach ($editorMapStmt->fetchAll(PDO::FETCH_COLUMN) as $mappedCategory) {
        $editorCategories[(string) $mappedCategory] = true;
    }
    $editorMenuStmt = db()->prepare('SELECT name FROM hospitality_menu_items
        WHERE company_id = :cid AND active = 1 ORDER BY name ASC');
    $editorMenuStmt->execute(['cid' => $companyId]);
    foreach ($editorMenuStmt->fetchAll(PDO::FETCH_COLUMN) as $menuName) {
        $editorItems[(string) $menuName] = true;
    }
    ksort($editorCategories, SORT_NATURAL | SORT_FLAG_CASE);
    ksort($editorItems, SORT_NATURAL | SORT_FLAG_CASE);

    /** The option list for one of the two, built once and shared by every row. */
    $editorOptionsFor = static function (array $values): callable {
        return static function () use ($values): string {
            $html = '<option value="">— choose —</option>';
            foreach (array_keys($values) as $value) {
                $html .= '<option value="' . e((string) $value) . '">' . e((string) $value) . '</option>';
            }

            return $html;
        };
    };
    $editorCategoryOptions = $editorOptionsFor($editorCategories);
    $editorItemOptions = $editorOptionsFor($editorItems);
    $editorChecked = null;
    if ($editorState !== null) {
        $editorChecked = hospitality_workbook_parse_rows(
            hospitality_workbook_editor_to_cells((array) $editorState['items'], 'items'),
            hospitality_workbook_editor_to_cells((array) $editorState['invoices'], 'invoices'),
            $companyId, $fiscalYearId, $settings
        );
    }
    /** Errors for the nth filled row of a sheet, keyed so a row can show its own. */
    $editorErrorsFor = static function (?array $parsed, string $which): array {
        if ($parsed === null || isset($parsed['error'])) {
            return [];
        }
        $byIndex = [];
        foreach ($parsed[$which]['rows'] ?? [] as $offset => $parsedRow) {
            $byIndex[$offset] = $parsedRow['errors'];
        }
        return $byIndex;
    };
    $editorItemErrors = $editorErrorsFor($editorChecked, 'items');
    $editorInvoiceErrors = $editorErrorsFor($editorChecked, 'invoices');
    // The editor drops blank rows before parsing, so the nth NON-BLANK row on
    // screen is the nth parsed row. Anything else would put a message on the
    // wrong line.
    $editorFilledIndex = static function (array $rows, int $upTo, array $columns): int {
        $filled = 0;
        foreach ($rows as $index => $row) {
            if ($index >= $upTo) {
                break;
            }
            foreach (array_keys($columns) as $field) {
                if (trim((string) ($row[$field] ?? '')) !== '') {
                    $filled++;
                    break;
                }
            }
        }
        return $filled;
    };
    $editorHasRows = $editorState !== null;
    // The editor is here to fix what is wrong, so that is what it shows. A
    // month's sheet is several hundred rows and drawing them all as inputs runs
    // to well over a megabyte of boxes nobody is going to touch.
    //
    // The rows that are FINE still travel with the form, as hidden fields —
    // posting uses what is on this screen, so anything left off it would be
    // left out of the books.
    //
    // Every row as boxes only while the form still fits what PHP will read back.
    $editorRowCount = $editorState === null ? 0 : count((array) $editorState['items']) + count((array) $editorState['invoices']);
    $editorCanShowAll = $editorRowCount * 9 + 100 < (int) (ini_get('max_input_vars') ?: 1000);
    $editorShowAll = $editorCanShowAll && ($_GET['all'] ?? '') === '1';
    // A sheet can also be wrong on every row (one category with no ledger, say):
    // fix a screenful, check, and the next ones appear.
    $editorDrawLimit = max(20, min(200, intdiv((int) (ini_get('max_input_vars') ?: 1000) - 200, 18)));
    // The sheets can disagree with no single row at fault. The rows to look at
    // are then those of the days that are out, a few days at a time.
    $editorBadDays = array_slice((array) ($editorChecked['reconciliation']['bad_days'] ?? []), 0, 5);
    $editorClean = $editorChecked !== null && !isset($editorChecked['error'])
        && $editorChecked['items']['errors'] === 0 && $editorChecked['invoices']['errors'] === 0
        && $editorChecked['reconciliation']['ok'];
    ?>

    <?php if (!$editorHasRows): ?>
        <?php
        $heldUploads = [];
        foreach (glob($salesUploadDir . '/*.name') ?: [] as $heldName) {
            $heldToken = basename($heldName, '.name');
            if (hospitality_sales_stored_file($salesUploadDir, $heldToken) === null) {
                continue;
            }
            $heldUploads[] = ['token' => $heldToken,
                'name' => trim((string) @file_get_contents($heldName)) ?: 'sales sheet',
                'when' => (int) @filemtime($heldName)];
        }
        usort($heldUploads, static fn (array $a, array $b): int => $b['when'] <=> $a['when']);
        ?>
        <section class="mbw-card">
            <div class="mbw-card-head"><h2><?= icon('edit') ?>Sheets waiting to be corrected</h2></div>
            
            <?php if ($heldUploads === []): ?>
                <div class="hosp-start">
                    <span class="mbw-chip tone-blue"><?= icon('edit') ?></span>
                    <div><strong>Nothing is waiting to be corrected</strong><small>Upload a sheet first. If something in it is wrong, you can fix it here instead of in Excel.</small></div>
                    <a class="button" href="<?= e(url('admin/hospitality.php?view=sales-upload')) ?>"><?= icon('upload') ?>Upload sales</a>
                </div>
            <?php else: ?>
                <div class="hosp-scroll"><table data-columns="all">
                    <thead><tr><th>File</th><th>Uploaded</th><th></th></tr></thead>
                    <tbody>
                        <?php foreach ($heldUploads as $held): ?>
                            <tr>
                                <td><strong><?= e($held['name']) ?></strong></td>
                                <td><?= e(app_date(date('Y-m-d', $held['when'])) . date(', H:i', $held['when'])) ?></td>
                                <td>
                                    <form method="post">
                                        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                        <input type="hidden" name="action" value="sheet_editor_load">
                                        <input type="hidden" name="token" value="<?= e($held['token']) ?>">
                                        <button type="submit" class="button secondary"><?= icon('edit') ?> Open in editor</button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table></div>
                
            <?php endif; ?>
        </section>

    <?php else: ?>
        <?php if ($editorChecked !== null && isset($editorChecked['error'])): ?>
            <div class="notice error"><?= e((string) $editorChecked['error']) ?></div>
        <?php elseif ($editorClean): ?>
            <div class="notice">
                <strong>Everything checks out.</strong> Both sheets agree and no row has an error — this can be posted.
            </div>
        <?php elseif ($editorChecked !== null): ?>
            <div class="notice error">
                <?php if ($editorChecked['items']['errors'] + $editorChecked['invoices']['errors'] > 0): ?>
                    <strong>Still to fix:</strong>
                    <?= (int) $editorChecked['items']['errors'] ?> item row(s) and <?= (int) $editorChecked['invoices']['errors'] ?> invoice row(s) have errors.
                <?php else: ?>
                    <strong>The two sheets do not agree.</strong> The rows of the day(s) that are out are shown below.
                <?php endif; ?>
                <?php if (!$editorChecked['reconciliation']['ok']): ?>
                    <ul class="hosp-list">
                        <?php foreach ($editorChecked['reconciliation']['problems'] as $editorProblem): ?><li><?= e($editorProblem) ?></li><?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <form method="post">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="file_name" value="<?= e((string) ($editorState['file_name'] ?? '')) ?>">
            <input type="hidden" name="sheet_company" value="<?= (int) $companyId ?>">

            <?php foreach ([
                ['items', 'Item-wise sheet — what was sold', $editorItemColumns, (array) $editorState['items'], $editorItemErrors, 'item_rows'],
                ['invoices', 'Invoice-wise sheet — how it was settled', $editorInvoiceColumns, (array) $editorState['invoices'], $editorInvoiceErrors, 'invoice_rows'],
            ] as [$editorSheet, $editorTitle, $editorColumns, $editorRows, $editorErrors, $editorField]): ?>
                <section class="mbw-card" data-collapsible>
                    <div class="mbw-card-head">
                        <h2><?= icon($editorSheet === 'items' ? 'receipt-voucher' : 'invoice') ?><?= e($editorTitle) ?> (<?= count($editorRows) ?>)</h2>
                        <?php
                        $editorWrongCount = count(array_filter($editorErrors, static fn (array $e): bool => $e !== []));
                        $editorParsedRows = (array) ($editorChecked[$editorSheet]['rows'] ?? []);
                        $editorDayCount = count(array_filter($editorParsedRows, static fn (array $r): bool => in_array((string) ($r['date'] ?? ''), $editorBadDays, true)));
                        $editorAllLink = $editorCanShowAll
                            ? ' · <a href="' . e(url('admin/hospitality.php?view=sheet-editor&all=1')) . '">Show all ' . count($editorRows) . '</a>' : '';
                        ?>
                        <span class="hosp-head-note">
                            <?php if ($editorShowAll): ?>
                                Showing every row ·
                                <a href="<?= e(url('admin/hospitality.php?view=sheet-editor')) ?>">Show only what needs fixing</a>
                            <?php elseif ($editorWrongCount > 0): ?>
                                Showing the <?= (int) $editorWrongCount ?> row(s) that need fixing<?= $editorDayCount > 0 ? ' and the days that are out' : '' ?><?= $editorAllLink ?>
                            <?php elseif ($editorDayCount > 0): ?>
                                Showing the day(s) that are out: <?= e(implode(', ', $editorBadDays)) ?><?= $editorAllLink ?>
                            <?php else: ?>
                                Nothing wrong on this sheet<?= $editorAllLink ?>
                            <?php endif; ?>
                        </span>
                    </div>
                    <div class="hosp-scroll"><table class="mbw-grid-table hosp-edit-grid" data-columns="all">
                        <thead><tr>
                            <th style="width:44px">#</th>
                            <?php foreach ($editorColumns as $editorKey => $editorLabel): ?>
                                <th><?= e($editorLabel) ?></th>
                            <?php endforeach; ?>
                            <th></th>
                        </tr></thead>
                        <tbody>
                            <?php
                            // Two spare rows at the foot, so a line the sheet
                            // missed can be added without another upload.
                            $editorDrawn = array_values($editorRows);
                            $editorDrawn[] = [];
                            $editorDrawn[] = [];
                            ?>
                            <?php $editorKept = []; $editorDrawnCount = 0; ?>
                            <?php foreach ($editorDrawn as $editorIndex => $editorRow): ?>
                                <?php
                                $filledBefore = $editorFilledIndex($editorDrawn, $editorIndex, $editorColumns);
                                $rowIsBlank = true;
                                foreach (array_keys($editorColumns) as $editorCheckKey) {
                                    if (trim((string) ($editorRow[$editorCheckKey] ?? '')) !== '') {
                                        $rowIsBlank = false;
                                        break;
                                    }
                                }
                                $rowErrors = $rowIsBlank ? [] : ($editorErrors[$filledBefore] ?? []);
                                // Shown: anything wrong, the spare lines at the foot, or
                                // everything when it has been asked for.
                                $rowDay = (string) ($editorParsedRows[$filledBefore]['date'] ?? '');
                                $rowDayOut = !$rowIsBlank && in_array($rowDay, $editorBadDays, true);
                                $rowShown = $editorShowAll || $rowIsBlank
                                    || (($rowErrors !== [] || $rowDayOut) && ++$editorDrawnCount <= $editorDrawLimit);
                                ?>
                                <?php if (!$rowShown): ?>
                                    <?php
                                    // Carried, not drawn: all of them go in one field below.
                                    foreach (array_keys($editorColumns) as $editorKey) {
                                        $editorKept[$editorIndex][$editorKey] = (string) ($editorRow[$editorKey] ?? '');
                                    }
                                    continue;
                                    ?>
                                <?php endif; ?>
                                <tr<?= $rowErrors !== [] ? ' class="hosp-row-error"' : '' ?>>
                                    <td><?= $editorIndex + 1 ?></td>
                                    <?php foreach ($editorColumns as $editorKey => $editorLabel): ?>
                                        <td>
                                            <?php
                                            $cellName = $editorField . '[' . $editorIndex . '][' . $editorKey . ']';
                                            $cellValue = (string) ($editorRow[$editorKey] ?? '');
                                            $cellList = $editorKey === 'category' ? 'hosp-edit-categories'
                                                : ($editorKey === 'item' ? 'hosp-edit-items' : '');
                                            ?>
                                            <?php if ($cellList !== ''): ?>
                                                <?php
                                                // One copy of the list for the page, not one per row: a
                                                // month's sheet is hundreds of rows, and a full item list
                                                // on each of them is megabytes of the same thing.
                                                $cellField = shared_options(
                                                    $cellList,
                                                    $cellList === 'hosp-edit-categories' ? $editorCategoryOptions : $editorItemOptions,
                                                    $cellValue
                                                );
                                                ?>
                                                <select name="<?= e($cellName) ?>"<?= $cellField['fill'] ? ' data-fill-from="' . e($cellList) . '"' : '' ?> class="hosp-edit-<?= e($editorKey) ?>"><?= $cellField['html'] ?></select>
                                            <?php else: ?>
                                                <input type="text" name="<?= e($cellName) ?>" value="<?= e($cellValue) ?>"
                                                       class="hosp-edit-<?= e($editorKey) ?>">
                                            <?php endif; ?>
                                        </td>
                                    <?php endforeach; ?>
                                    <td class="hosp-row-action">
                                        <button type="button" class="button secondary jw-line-remove hosp-edit-recalc"
                                                title="Work the money out again from Amount and Discount"
                                                aria-label="Work the money out again"><?= icon('reconcile') ?></button>
                                        <button type="button" class="button secondary jw-line-remove mbw-delete-action hosp-edit-drop"
                                                title="Empty this line"
                                                aria-label="Delete this line"><?= icon('trash') ?></button>
                                    </td>
                                </tr>
                                <?php if ($rowErrors !== []): ?>
                                    <tr class="hosp-row-error hosp-row-why"><td></td><td colspan="<?= count($editorColumns) + 1 ?>"><?= e(implode(' ', $rowErrors)) ?></td></tr>
                                <?php endif; ?>
                            <?php endforeach; ?>
                        </tbody>
                    </table></div>
                    <?php if ($editorKept !== []): ?>
                        <input type="hidden" name="<?= e($editorField) ?>_kept" value="<?= e((string) json_encode($editorKept, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)) ?>">
                        <p class="hosp-foot">
                            <?php if ($editorDrawnCount > $editorDrawLimit): ?>
                                Only the first <?= $editorDrawLimit ?> rows to look at are shown. Correct these and press Save &amp; check to see the next ones.
                            <?php else: ?>
                                <?= count($editorKept) ?> other row(s) have nothing wrong and are not shown. They are still part of the sheet and still post.
                            <?php endif; ?>
                        </p>
                    <?php endif; ?>
                </section>
            <?php endforeach; ?>

            <section class="mbw-card">
                <div class="mbw-card-head"><h2><?= icon('badge-check') ?>Check and post</h2></div>
                <?php if ($editorChecked !== null && !isset($editorChecked['error']) && $editorChecked['duplicate_dates'] !== []): ?>
                    <div class="notice error" style="margin-bottom:10px">
                        <strong>Already posted dates:</strong> <?= e(implode(', ', $editorChecked['duplicate_dates'])) ?>.
                        <label class="checkbox-line" style="margin-top:6px"><input type="checkbox" name="allow_duplicate_dates" value="1"> Post anyway — these are additional sales for those days</label>
                    </div>
                <?php endif; ?>
                <div class="hosp-table-foot">
                    <button type="submit" name="action" value="sheet_editor_check"><?= icon('badge-check') ?> Save &amp; check</button>
                    <?php if ($editorClean && $canPost): ?>
                        <button type="submit" name="action" value="sheet_editor_post"><?= icon('badge-check') ?> Post <?= count($editorChecked['items']['days']) ?> daily voucher(s)</button>
                    <?php else: ?>
                        <button type="button" disabled title="Fix the rows marked above first"><?= icon('badge-check') ?> Post</button>
                    <?php endif; ?>
                    <button type="submit" name="action" value="sheet_editor_clear" class="button secondary" formnovalidate><?= icon('trash') ?>Discard</button>
                </div>
                
            </section>
        </form>
        <script>
        // The money on a row is four figures that must agree, and the sheet
        // arrives with them already out by a paisa often enough that fixing
        // them by hand is most of what this screen would otherwise be for:
        //
        //     Taxable  = Amount − Discount
        //     VAT      = Taxable × rate
        //     With VAT = Taxable + VAT
        //
        // Editing any of the first three works the rest out again. The one
        // being typed in is never overwritten while it has focus, or a number
        // would change under the cursor.
        (function () {
            var VAT_RATE = <?= (float) ($settings['post_vat_rate'] ?? 13) ?>;
            var grids = document.querySelectorAll('.hosp-edit-grid');
            if (!grids.length) { return; }

            function num(field) { return field ? (parseFloat(field.value) || 0) : 0; }
            function put(field, value) {
                if (!field || field === document.activeElement) { return; }
                field.value = value === 0 ? '0' : String(Math.round(value * 100) / 100);
            }
            function fieldIn(row, name) { return row.querySelector('[name$="[' + name + ']"]'); }

            function recalc(row, edited) {
                var amount = fieldIn(row, 'amount');
                var discount = fieldIn(row, 'discount');
                var taxable = fieldIn(row, 'taxable');
                var vat = fieldIn(row, 'vat');
                var total = fieldIn(row, 'total');
                if (!amount || !taxable || !vat || !total) { return; }
                // Nothing to work out on a line nobody has started.
                if (amount.value === '' && taxable.value === '' && vat.value === '') { return; }

                var taxableValue;
                if (edited === 'taxable') {
                    // Taxable typed directly: believe it, and leave Amount and
                    // Discount alone -- they are what the till reported.
                    taxableValue = num(taxable);
                } else {
                    taxableValue = num(amount) - num(discount);
                    put(taxable, taxableValue);
                }
                if (edited !== 'vat') {
                    put(vat, taxableValue * VAT_RATE / 100);
                }
                put(total, taxableValue + num(vat));
            }

            Array.prototype.forEach.call(grids, function (grid) {
                grid.addEventListener('input', function (event) {
                    var field = event.target;
                    var match = /\[(amount|discount|taxable|vat)\]$/.exec(field.name || '');
                    if (!match) { return; }
                    recalc(field.closest('tr'), match[1]);
                });
                grid.addEventListener('click', function (event) {
                    var button = event.target.closest ? event.target.closest('button') : null;
                    if (!button) { return; }
                    var row = button.closest('tr');
                    if (button.classList.contains('hosp-edit-recalc')) {
                        recalc(row, 'amount');
                        return;
                    }
                    if (button.classList.contains('hosp-edit-drop')) {
                        // Emptied rather than removed: the row indexes are what
                        // tie a line to its error message, and a blank row is
                        // already understood as a spare.
                        Array.prototype.forEach.call(row.querySelectorAll('input, select'), function (f) {
                            if (f.tagName === 'SELECT') { f.selectedIndex = 0; } else { f.value = ''; }
                        });
                    }
                });
            });
        })();
        </script>
        <?php // The single copy of each list the stubs above are filled from. ?>
        <?= shared_options_template('hosp-edit-categories', $editorCategoryOptions) ?>
        <?= shared_options_template('hosp-edit-items', $editorItemOptions) ?>
        <?= shared_options_script() ?>
    <?php endif; ?>

<?php elseif ($view === 'settings'): ?>
    <?php
    // Where a sales category posts. This used to sit on the upload screen, but
    // it is set up once and then left alone, and the upload screen is a place
    // people visit daily — it belongs here.
    //
    // It carries the CREDIT side only. The debit comes from the Party Ledger
    // Code on the invoice sheet, and discount is netted into the sales credit
    // (the sheet's Taxable Sales is already net of it), so there is no
    // receivable or discount ledger to choose. Existing values for those are
    // left untouched in the database.
    $ledgerOptions = hospitality_posting_ledger_options($companyId);
    $configErrors = hospitality_posting_config_errors($companyId, $settings, false);
    $allMapsStmt = db()->prepare('SELECT m.*, l.name AS ledger_name, l.code AS ledger_code, l.status AS ledger_status
        FROM hospitality_sales_ledger_maps m
        LEFT JOIN ledgers l ON l.id = m.sales_ledger_id AND l.company_id = m.company_id
        WHERE m.company_id = :cid ORDER BY m.map_type ASC, m.active DESC, m.display_value ASC');
    $allMapsStmt->execute(['cid' => $companyId]);
    $ledgerMapRows = $allMapsStmt->fetchAll();
    $ledgerSelect = static function (string $name, ?int $selected, bool $required = false) use ($ledgerOptions): string {
        $html = '<select name="' . e($name) . '"' . ($required ? ' required' : '') . '>';
        $html .= '<option value="">— not set —</option>';
        foreach ($ledgerOptions as $ledgerOption) {
            $html .= '<option value="' . (int) $ledgerOption['id'] . '"' . ((int) $ledgerOption['id'] === (int) $selected ? ' selected' : '') . '>'
                . e($ledgerOption['name'] . ' (' . $ledgerOption['code'] . ') — ' . $ledgerOption['type']) . '</option>';
        }
        return $html . '</select>';
    };
    ?>
    <section class="mbw-card" data-collapsible>
        <div class="mbw-card-head"><h2><?= icon('wallet') ?>Sales ledgers and VAT</h2></div>
        
        <?php if (!$canEdit): ?><div class="notice">You have view-only access to this setup.</div><?php endif; ?>
        <form method="post" <?= $canEdit ? '' : 'inert' ?>>
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="save_ledger_mapping">
            <input type="hidden" name="back_view" value="settings">
            <div class="hosp-scroll"><table data-columns="all">
                <thead><tr><th>Category (as written in the sheet)</th><th>Sales ledger (credit)</th><th>Notes</th><th>Active</th></tr></thead>
                <tbody>
                    <tr>
                        <td><strong>All other categories</strong></td>
                        <td><?= $ledgerSelect('post_sales_ledger_id', (int) ($settings['post_sales_ledger_id'] ?? 0)) ?></td>
                        <td><small class="text-muted">–</small></td>
                        <td><span class="mbw-pill tone-blue">Always</span></td>
                    </tr>
                    <?php foreach ($ledgerMapRows as $index => $mapRow): ?>
                        <tr>
                            <td>
                                <input type="hidden" name="map_id[<?= $index ?>]" value="<?= (int) $mapRow['id'] ?>">
                                <input type="text" name="map_category[<?= $index ?>]" maxlength="160" value="<?= e($mapRow['display_value']) ?>" style="min-width:160px">
                                <?= (string) $mapRow['map_type'] === 'item' ? '<br><span class="mbw-pill tone-purple">Item override</span>' : '' ?>
                            </td>
                            <td><?= $ledgerSelect('map_sales_ledger[' . $index . ']', (int) $mapRow['sales_ledger_id']) ?><?= $mapRow['ledger_name'] === null ? '<br><span class="mbw-pill tone-red">Ledger missing</span>' : '' ?></td>
                            <td><input type="text" name="map_notes[<?= $index ?>]" maxlength="255" value="<?= e($mapRow['notes'] ?? '') ?>" style="min-width:140px"></td>
                            <td style="text-align:center"><input type="checkbox" name="map_active[<?= $index ?>]" <?= (int) $mapRow['active'] === 1 ? 'checked' : '' ?>></td>
                        </tr>
                    <?php endforeach; ?>
                    <tr>
                        <td>
                            <input type="hidden" name="map_id[new]" value="0">
                            <label class="hosp-add-label"><span>Add a category</span>
                            <input type="text" name="map_category[new]" maxlength="160" style="min-width:160px"></label>
                        </td>
                        <td><?= $ledgerSelect('map_sales_ledger[new]', 0) ?></td>
                        <td><input type="text" name="map_notes[new]" maxlength="255" style="min-width:140px"></td>
                        <td style="text-align:center"><input type="checkbox" name="map_active[new]" checked></td>
                    </tr>
                </tbody>
            </table></div>
            <div class="workspace-form-grid hosp-after">
                <label>VAT payable ledger (credit — common for all categories)<?= $ledgerSelect('post_vat_ledger_id', (int) ($settings['post_vat_ledger_id'] ?? 0)) ?></label>
                <label>VAT rate %<input type="number" step="0.01" min="0" max="99.99" name="post_vat_rate" value="<?= e(number_format((float) ($settings['post_vat_rate'] ?? 13), 2, '.', '')) ?>">
                    </label>
                <?php if ($canEdit): ?><div style="align-self:end"><button type="submit" class="button"><?= icon('save') ?>Save sales ledgers</button></div><?php endif; ?>
            </div>
        </form>
        <?php if ($configErrors !== []): ?>
            <div class="notice error"><strong>Before a sheet can post:</strong> <?= e(implode(' ', $configErrors)) ?></div>
        <?php endif; ?>
        
    </section>

    <?php
        $invMapRows = inventory_mapping_rows($companyId);
        $invMapGaps = inventory_mapping_gaps($companyId);
        $invLedgerList = [];
        if (table_exists('ledgers')) {
            $invLedgerStmt = db()->prepare('SELECT id, code, name FROM ledgers WHERE company_id = :cid ORDER BY code ASC, name ASC');
            $invLedgerStmt->execute(['cid' => $companyId]);
            $invLedgerList = $invLedgerStmt->fetchAll(PDO::FETCH_ASSOC);
        }
    ?>
    <section class="mbw-card" data-collapsible>
        <div class="mbw-card-head"><h2><?= icon('inventory') ?>Stock ledgers</h2>
            <span class="mbw-pill <?= $invMapGaps === [] ? 'tone-green' : 'tone-amber' ?>"><?= $invMapGaps === [] ? 'All set' : count($invMapGaps) . ' not set' ?></span></div>
        <?php if ($canEdit && $invMapGaps !== []): ?>
        <form method="post" class="hosp-callout">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="autocreate_inventory_mapping">
            <span class="mbw-chip tone-amber"><?= icon('inventory') ?></span>
            <div><strong>Some stock ledgers are not chosen</strong><small>The standard ones can be opened and chosen for you. Anything already set stays as it is.</small></div>
            <button type="submit" class="button">Set the standard ledgers</button>
        </form>
        <?php endif; ?>
        <form method="post"<?= $canEdit ? '' : ' inert' ?>>
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="save_inventory_mapping">
            <div class="workspace-form-grid">
                <?php foreach (inventory_mapping_purposes() as $invPurpose => $invMeta): ?>
                    <?php $invMapped = $invMapRows[$invPurpose] ?? null; ?>
                    <label><?= e((string) $invMeta['label']) ?>
                        <select name="ledger[<?= e((string) $invPurpose) ?>]">
                            <option value="0">— not set —</option>
                            <?php foreach ($invLedgerList as $invLedger): ?>
                                <option value="<?= (int) $invLedger['id'] ?>" <?= (int) ($invMapped['ledger_id'] ?? 0) === (int) $invLedger['id'] ? 'selected' : '' ?>><?= e((($invLedger['code'] ?? '') ? $invLedger['code'] . ' — ' : '') . $invLedger['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                <?php endforeach; ?>
            </div>
            <?php if ($canEdit): ?><div class="hosp-table-foot"><button type="submit" class="button"><?= icon('save') ?>Save stock ledgers</button></div><?php endif; ?>
        </form>
    </section>

    <section class="mbw-card" data-collapsible>
        <div class="mbw-card-head"><h2><?= icon('sliders') ?>How cost is worked out</h2></div>
        <?php if (!$canEdit): ?><div class="notice">You have view-only access to these settings.</div><?php endif; ?>
        <form method="post" class="workspace-form-grid" <?= $canEdit ? '' : 'inert' ?>>
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="save_settings">
            <label>Ingredient cost source
                <select name="cost_source">
                    <option value="manual" <?= (string) $settings['cost_source'] === 'manual' ? 'selected' : '' ?>>Manual reference cost</option>
                    <option value="latest_purchase" <?= (string) $settings['cost_source'] === 'latest_purchase' ? 'selected' : '' ?>>Latest posted purchase</option>
                </select>
            </label>
            <label>Costing basis
                <select name="costing_basis">
                    <option value="sale_date" <?= (string) $settings['costing_basis'] === 'sale_date' ? 'selected' : '' ?>>Costs in force on the sale date</option>
                    <option value="calculation_date" <?= (string) $settings['costing_basis'] === 'calculation_date' ? 'selected' : '' ?>>Costs at calculation date</option>
                </select>
            </label>
            <label class="checkbox-line"><input type="checkbox" name="include_invoice_discount" <?= (int) $settings['include_invoice_discount'] === 1 ? 'checked' : '' ?>> Allocate invoice-level discount to lines</label>
            <label class="checkbox-line"><input type="checkbox" name="net_of_vat" <?= (int) $settings['net_of_vat'] === 1 ? 'checked' : '' ?>> Analyse sales net of VAT/tax (recommended)</label>
            <div class="hosp-pair"><label class="checkbox-line"><input type="checkbox" name="include_packaging" <?= (int) $settings['include_packaging'] === 1 ? 'checked' : '' ?>> Add packaging % to portion cost</label>
                <input type="number" step="0.01" min="0" max="99.99" name="packaging_pct" aria-label="Packaging %" value="<?= e(number_format((float) $settings['packaging_pct'], 2, '.', '')) ?>"></div>
            <div class="hosp-pair"><label class="checkbox-line"><input type="checkbox" name="include_kitchen_wastage" <?= (int) $settings['include_kitchen_wastage'] === 1 ? 'checked' : '' ?>> Add general kitchen wastage %</label>
                <input type="number" step="0.01" min="0" max="99.99" name="kitchen_wastage_pct" aria-label="Kitchen wastage %" value="<?= e(number_format((float) $settings['kitchen_wastage_pct'], 2, '.', '')) ?>"></div>
            <div class="hosp-pair"><label class="checkbox-line"><input type="checkbox" name="include_other_variable" <?= (int) $settings['include_other_variable'] === 1 ? 'checked' : '' ?>> Add other variable cost %</label>
                <input type="number" step="0.01" min="0" max="99.99" name="other_variable_pct" aria-label="Other variable %" value="<?= e(number_format((float) $settings['other_variable_pct'], 2, '.', '')) ?>"></div>
            <label>Cost precision (decimals)<input type="number" min="0" max="4" name="cost_precision" value="<?= e((int) $settings['cost_precision']) ?>"></label>
            <label>Display precision (decimals)<input type="number" min="0" max="4" name="display_precision" value="<?= e((int) $settings['display_precision']) ?>"></label>
            <label>Default dashboard range
                <select name="dashboard_range">
                    <?php foreach (['today' => 'Today', 'week' => 'This week', 'month' => 'This month', 'fiscal_year' => 'Fiscal year'] as $rangeValue => $rangeLabel): ?>
                        <option value="<?= e($rangeValue) ?>" <?= (string) $settings['dashboard_range'] === $rangeValue ? 'selected' : '' ?>><?= e($rangeLabel) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <?php if ($canEdit): ?><div class="workspace-span-all"><button type="submit" class="button"><?= icon('save') ?>Save settings</button></div><?php endif; ?>
        </form>
        
    </section>
<?php endif; ?>

</div>
<?php include __DIR__ . '/../../app/views/partials/admin_footer.php'; ?>
