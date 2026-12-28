<?php
declare(strict_types=1);

/**
 * Stock Check: quantities typed in the wrong unit, and purchases the ledgers
 * counted twice.
 *
 * The rule every case here protects: putting the quantity right never moves
 * money, and no purchase is ever posted a second time.
 *
 *   php database/test_stock_check.php
 */
if (PHP_SAPI !== 'cli') { exit('CLI only.'); }
$root = dirname(__DIR__);
require $root . '/app/bootstrap.php';

// These assertions are about the PERPETUAL postings, so the suite says so
// rather than reading whatever the database happens to be set to -- and
// hands the setting back untouched when it finishes.
require_once __DIR__ . '/test_support_method.php';
test_pin_inventory_method('perpetual');
require_once $root . '/app/accounting_module_repair.php';
require_once $root . '/app/stock_check.php';
require_once $root . '/app/stock_report_engine.php';
require_once $root . '/app/inventory_purchase_batch.php';
accounting_module_repair_database();

$pass = 0; $fail = 0;
function ok(bool $c, string $l): void { global $pass, $fail; if ($c) { $pass++; echo "  PASS  $l\n"; } else { $fail++; echo "  FAIL  $l\n"; } }
function near(float $a, float $b, float $tolerance = 0.005): bool { return abs($a - $b) < $tolerance; }

function stc_cleanup(): void
{
    foreach (db()->query("SELECT id FROM companies WHERE code = 'STKCHK'")->fetchAll(PDO::FETCH_COLUMN) as $companyId) {
        $companyId = (int) $companyId;
        db()->exec("DELETE FROM inventory_cost_layers WHERE company_id=$companyId");
        db()->exec("DELETE FROM inventory_transactions WHERE company_id=$companyId");
        db()->exec("DELETE FROM inventory_ledger_mappings WHERE company_id=$companyId");
        db()->exec("DELETE FROM inventory_items WHERE company_id=$companyId");
        db()->exec("DELETE FROM voucher_entries WHERE voucher_id IN (SELECT id FROM vouchers WHERE company_id=$companyId)");
        db()->exec("DELETE FROM vouchers WHERE company_id=$companyId");
        db()->exec("DELETE FROM accounting_parties WHERE company_id=$companyId");
        db()->exec("DELETE FROM ledgers WHERE company_id=$companyId");
        db()->exec("DELETE FROM ledger_groups WHERE company_id=$companyId");
        db()->exec("DELETE FROM fiscal_years WHERE company_id=$companyId");
        db()->exec("DELETE FROM companies WHERE id=$companyId");
    }
}
stc_cleanup();

// ---------------------------------------------------------------------------
// A trading company: a chart of accounts, a supplier, a customer, one item
// ---------------------------------------------------------------------------
db()->prepare('INSERT INTO companies (name, code, is_active) VALUES (:n, :c, 1)')
    ->execute(['n' => 'Stock Check Test Co', 'c' => 'STKCHK']);
$cid = (int) db()->lastInsertId();
$fy = create_fiscal_year($cid, 'STC 2026-27', '2026-07-16', '2027-07-15', true);
$fyId = (int) $fy['id'];
db()->prepare("UPDATE fiscal_years SET status='open' WHERE id=?")->execute([$fyId]);

$groupInsert = db()->prepare('INSERT INTO ledger_groups (company_id, code, name, master_key, is_cash_or_bank, is_system) VALUES (:cid,:code,:name,:mk,:cb,1)');
$groups = [];
foreach ([
    ['BANK', 'Bank', 'current_asset', 1],
    ['RECEIVABLE', 'Trade Receivables', 'current_asset', 0],
    ['PAYABLE', 'Trade Payables', 'current_liability', 0],
    ['DUTIES_TAXES', 'Duties and Taxes', 'current_liability', 0],
    ['DIRECT_INCOME_GRP', 'Sales / Service Income', 'direct_income', 0],
    ['DIRECT_EXP_GRP', 'Direct Expenses', 'direct_expense', 0],
    ['STOCK_GRP', 'Stock in Hand', 'current_asset', 0],
] as [$code, $name, $master, $cashBank]) {
    $groupInsert->execute(['cid' => $cid, 'code' => $code, 'name' => $name, 'mk' => $master, 'cb' => $cashBank]);
    $groups[$code] = (int) db()->lastInsertId();
}

$ledgerInsert = db()->prepare("INSERT INTO ledgers (company_id, group_id, code, name, type, is_system, status) VALUES (:cid,:gid,:code,:name,:type,0,'active')");
$ledgers = [];
foreach ([
    ['BANK1', 'Nabil Bank', 'asset', 'BANK'],
    ['STOCK', 'Stock in hand', 'asset', 'STOCK_GRP'],
    ['VAT', 'VAT payable', 'liability', 'DUTIES_TAXES'],
    ['SALESINC', 'Sales', 'revenue', 'DIRECT_INCOME_GRP'],
    ['COGS', 'Cost of goods sold', 'expense', 'DIRECT_EXP_GRP'],
] as [$code, $name, $type, $group]) {
    $ledgerInsert->execute(['cid' => $cid, 'gid' => $groups[$group], 'code' => $code, 'name' => $name, 'type' => $type]);
    $ledgers[$code] = (int) db()->lastInsertId();
}

// The two mappings that let a sale post what its goods cost.
$mapInsert = db()->prepare("INSERT INTO inventory_ledger_mappings (company_id, scope, purpose, ledger_id) VALUES (:cid,'global',:p,:lid)");
$mapInsert->execute(['cid' => $cid, 'p' => 'inventory_asset', 'lid' => $ledgers['STOCK']]);
$mapInsert->execute(['cid' => $cid, 'p' => 'cogs', 'lid' => $ledgers['COGS']]);

$partyInsert = db()->prepare("INSERT INTO accounting_parties (company_id, code, name, party_type, status) VALUES (:cid,:code,:name,:type,'active')");
$partyInsert->execute(['cid' => $cid, 'code' => 'S-001', 'name' => 'Nepal Traders', 'type' => 'supplier']);
$supplierId = (int) db()->lastInsertId();
$partyInsert->execute(['cid' => $cid, 'code' => 'C-001', 'name' => 'Altiora Pvt Ltd', 'type' => 'customer']);
$customerId = (int) db()->lastInsertId();

db()->prepare("INSERT INTO inventory_items (company_id, sku, name, item_type, valuation_method, unit, tax_rate, sales_rate, purchase_rate, opening_qty, opening_amount, status)
    VALUES (:cid,'SKU-1','House blend','raw_material','weighted_average','G',13,0,2.67,0,0,'active')")->execute(['cid' => $cid]);
$itemId = (int) db()->lastInsertId();

$adminId = (int) db()->query("SELECT id FROM users WHERE role IN ('admin','super_admin') ORDER BY id LIMIT 1")->fetchColumn();
if ($adminId <= 0) { echo "No admin user in this database.\n"; stc_cleanup(); exit(1); }

$supplierLedgerId = ensure_party_ledger($cid, $supplierId, 'payable');
$customerLedgerId = ensure_party_ledger($cid, $customerId, 'receivable');

// ---------------------------------------------------------------------------
// Helpers that stand in for the form: compose, post, then sync the stock.
// ---------------------------------------------------------------------------
function stc_post(int $cid, int $fyId, string $type, array $input, int $adminId, string $date = '2026-08-01'): array
{
    $directory = voucher_ledger_directory($cid);
    $composed = voucher_compose($type, $input, $directory);
    if ($composed['errors'] !== []) {
        return ['id' => 0, 'errors' => $composed['errors'], 'notes' => []];
    }
    $preflight = voucher_stock_preflight($cid, $type, $composed['entries']);
    if ($preflight !== []) {
        return ['id' => 0, 'errors' => $preflight, 'notes' => []];
    }
    $voucherId = create_voucher_with_entries([
        'company_id' => $cid, 'fiscal_year_id' => $fyId,
        'voucher_no' => voucher_next_number($cid, $fyId, $type),
        'voucher_type' => $type, 'source_type' => 'voucher_form', 'source_id' => null,
        'party_id' => ((int) ($input['party_id'] ?? 0)) ?: null,
        'voucher_date' => $date, 'narration' => 'Stock test ' . $type,
        'total_amount' => $composed['total'], 'status' => 'posted', 'approval_state' => 'approved',
        'posted_by' => $adminId, 'posted_at' => date('Y-m-d H:i:s'),
    ], $composed['entries']);

    // What the form does after create_voucher_with_entries: match the per-line
    // dimensions back on by position.
    $lineStmt = db()->prepare('SELECT id FROM voucher_entries WHERE voucher_id = :vid ORDER BY id ASC');
    $lineStmt->execute(['vid' => $voucherId]);
    $lineUpdate = db()->prepare('UPDATE voucher_entries SET item_id = :item_id, quantity = :quantity WHERE id = :id');
    foreach ($lineStmt->fetchAll() as $index => $row) {
        $entry = $composed['entries'][$index] ?? null;
        if ($entry !== null) {
            $lineUpdate->execute([
                'item_id' => ((int) ($entry['item_id'] ?? 0)) ?: null,
                'quantity' => (float) ($entry['quantity'] ?? 0),
                'id' => (int) $row['id'],
            ]);
        }
    }

    $saved = db()->prepare('SELECT * FROM vouchers WHERE id = :id LIMIT 1');
    $saved->execute(['id' => $voucherId]);
    $voucher = $saved->fetch();

    return ['id' => $voucherId, 'errors' => [], 'notes' => voucher_stock_sync($cid, $fyId, $voucher, $adminId), 'voucher' => $voucher];
}

function stc_on_hand(int $cid, int $itemId): float
{
    $stmt = db()->prepare('SELECT i.opening_qty + COALESCE((SELECT SUM(t.qty_in - t.qty_out) FROM inventory_transactions t WHERE t.item_id = i.id), 0)
        FROM inventory_items i WHERE i.id = :id AND i.company_id = :cid');
    $stmt->execute(['id' => $itemId, 'cid' => $cid]);

    return (float) $stmt->fetchColumn();
}

/** What a ledger has been debited (net of credits) across posted vouchers. */
function stc_ledger_net(int $cid, int $ledgerId): float
{
    $stmt = db()->prepare("SELECT COALESCE(SUM(CASE WHEN ve.entry_type='debit' THEN ve.amount ELSE -ve.amount END), 0)
        FROM voucher_entries ve INNER JOIN vouchers v ON v.id = ve.voucher_id
        WHERE v.company_id = :cid AND ve.ledger_id = :lid AND v.status = 'posted'");
    $stmt->execute(['cid' => $cid, 'lid' => $ledgerId]);

    return round((float) $stmt->fetchColumn(), 2);
}

function stc_cost_vouchers(int $cid): int
{
    $stmt = db()->prepare("SELECT COUNT(*) FROM vouchers WHERE company_id = :cid AND source_type = 'inventory_movement'");
    $stmt->execute(['cid' => $cid]);

    return (int) $stmt->fetchColumn();
}

// A second mapping, because the old reconciliation could only double a purchase
// in a company that had its clearing account mapped.
$ledgerInsert->execute(['cid' => $cid, 'gid' => $groups['PAYABLE'], 'code' => 'CLR', 'name' => 'Purchase clearing', 'type' => 'liability']);
$ledgers['CLR'] = (int) db()->lastInsertId();
$mapInsert->execute(['cid' => $cid, 'p' => 'purchase_clearing', 'lid' => $ledgers['CLR']]);

$buy = static fn (string $qty, string $rate, string $amount, string $date): array => stc_post($cid, $fyId, 'purchase', [
    'settlement_mode' => 'party', 'settlement_ledger_id' => $supplierLedgerId, 'party_id' => $supplierId,
    'value_ledger' => [$ledgers['STOCK']], 'value_item' => [$itemId],
    'value_qty' => [$qty], 'value_rate' => [$rate], 'value_amount' => [$amount],
    'tax_mode' => 'none', 'tax_rate' => '0',
], $adminId, $date);
$movement = static function (int $voucherId, string $column): array {
    $stmt = db()->prepare("SELECT * FROM inventory_transactions WHERE $column = ? ORDER BY id");
    $stmt->execute([$voucherId]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
};

echo "1. Eight kilos typed as eight grams\n";
$right = $buy('8000', '2.67', '21360', '2026-07-20');
$wrong = $buy('8', '2670.35', '21362.80', '2026-07-22');
ok($right['id'] > 0 && $wrong['id'] > 0, 'Both purchases post');
$suspects = stock_check_unit_suspects($cid);
ok(count($suspects) === 1 && (int) $suspects[0]['voucher_id'] === $wrong['id'], 'Only the wrong one is listed');
ok(($suspects[0]['suggest']['name'] ?? '') === 'kg', 'And kg is suggested');
$stockBefore = stc_ledger_net($cid, $ledgers['STOCK']);
$owedBefore = stc_ledger_net($cid, $supplierLedgerId);
stock_check_correct_unit($cid, (int) $suspects[0]['id'], 'kg', $adminId);
ok(near(stc_on_hand($cid, $itemId), 16000.0), 'Sixteen thousand grams are on the shelf');
ok(near(stc_ledger_net($cid, $ledgers['STOCK']), $stockBefore) && near(stc_ledger_net($cid, $supplierLedgerId), $owedBefore), 'Neither ledger moved');
ok(near((float) $movement($wrong['id'], 'source_voucher_id')['amount'], 21362.80), 'The stock is worth what the bill says');
ok(stock_check_unit_suspects($cid) === [], 'Nothing is left to correct');
$refused = '';
try { stock_check_correct_unit($cid, (int) $suspects[0]['id'], 'litre', $adminId); } catch (RuntimeException $e) { $refused = $e->getMessage(); }
ok($refused !== '', 'Grams cannot become litres');

echo "\n2. Reconciling never posts a purchase again\n";
ok(sr_unposted_summary($cid)['movements'] === 0, 'Purchases entered as vouchers are not counted as missing from the books');
$run = sr_post_missing_movement_vouchers($cid, $adminId);
ok($run['posted'] === 0 && near(stc_ledger_net($cid, $ledgers['STOCK']), $stockBefore), 'Reconcile posts nothing for them');

echo "\n3. A purchase that was already posted twice\n";
$first = $movement($right['id'], 'source_voucher_id');
$itemRow = db()->query("SELECT * FROM inventory_items WHERE id = $itemId")->fetch(PDO::FETCH_ASSOC);
$second = inv_post_movement_voucher($cid, $fyId, (int) $first['id'], 'purchase', $itemRow, 'in', 21360.0, '2026-07-20', $adminId);
db()->prepare('UPDATE inventory_transactions SET voucher_id = ? WHERE id = ?')->execute([$second, (int) $first['id']]);
ok(near(stc_ledger_net($cid, $ledgers['STOCK']), $stockBefore + 21360), 'The ledger is one purchase too high');
$double = stock_check_double_entries($cid);
ok(count($double) === 1 && (int) $double[0]['voucher_id'] === $right['id'], 'Stock Check finds it');
stock_check_remove_double($cid, $right['id'], $adminId);
ok(near(stc_ledger_net($cid, $ledgers['STOCK']), $stockBefore) && near(stc_ledger_net($cid, $ledgers['CLR']), 0.0), 'Removing it puts both ledgers back');
ok(near(stc_ledger_net($cid, $supplierLedgerId), $owedBefore) && near(stc_on_hand($cid, $itemId), 16000.0), 'The purchase and the stock are untouched');
ok(stock_check_double_entries($cid) === [], 'Nothing is left to remove');

echo "\n4. A bill from the earlier purchase screen\n";
// There the quantity is on the movement alone and the voucher has only money.
db()->prepare("INSERT INTO inventory_transactions (company_id, fiscal_year_id, item_id, transaction_type, ref_no, transaction_date, qty_in, qty_out, rate, amount)
    VALUES (?, ?, ?, 'purchase', 'TI1973', '2026-08-07', 10, 0, 2670.35, 26703.50)")->execute([$cid, $fyId, $itemId]);
$olderId = (int) db()->lastInsertId();
$olderVoucher = inv_post_movement_voucher($cid, $fyId, $olderId, 'purchase', $itemRow, 'in', 26703.50, '2026-08-07', $adminId);
db()->prepare('UPDATE inventory_transactions SET voucher_id = ? WHERE id = ?')->execute([$olderVoucher, $olderId]);
inv_rebuild_item($cid, $itemId);
$suspects = stock_check_unit_suspects($cid);
ok(count($suspects) === 1 && (int) $suspects[0]['movement_id'] === $olderId && ($suspects[0]['suggest']['name'] ?? '') === 'kg', 'It is listed too, with kg suggested');
ok(stock_check_double_entries($cid) === [], 'Its one voucher is not mistaken for a second one');
$stockBefore = stc_ledger_net($cid, $ledgers['STOCK']);
stock_check_correct_movement($cid, $olderId, 'kg', $adminId);
ok(near(stc_on_hand($cid, $itemId), 26000.0) && near(stc_ledger_net($cid, $ledgers['STOCK']), $stockBefore), 'Ten kilos on the shelf, and the ledger where it was');

stc_cleanup();
echo "\nPASS: $pass   FAIL: $fail\n";
exit($fail === 0 ? 0 : 1);
