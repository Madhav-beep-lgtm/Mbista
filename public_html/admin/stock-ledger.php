<?php
declare(strict_types=1);
require_once __DIR__ . '/../../app/bootstrap.php';
require_once __DIR__ . '/../../app/accounting_module_repair.php';
require_once __DIR__ . '/../../app/stock_report_engine.php';
require_once __DIR__ . '/../../app/inventory_units.php';

require_staff_admin_or_client_books();
require_company_context();
require_permission('inventory', 'view');
accounting_module_repair_database();

$company = current_company();
$fiscalYear = current_fiscal_year();
if (!$company || !$fiscalYear) {
    flash('error', 'Company and fiscal year context required.');
    redirect('admin/accounting-dashboard.php');
}
$companyId = (int) $company['id'];
$fyStart = (string) $fiscalYear['start_date'];
$fyEnd = (string) $fiscalYear['end_date'];

// item_id is what older links and the reports send.
$itemId = (int) ($_GET['item'] ?? $_GET['item_id'] ?? 0);
$clampDate = static function (string $value, string $fallback) use ($fyStart, $fyEnd): string {
    $value = trim($value);
    if ($value === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
        return $fallback;
    }
    return max($fyStart, min($fyEnd, $value));
};
$from = $clampDate((string) ($_GET['from'] ?? ''), $fyStart);
$to = $clampDate((string) ($_GET['to'] ?? ''), $fyEnd);
if ($to < $from) {
    $to = $from;
}
$warehouseIds = array_values(array_filter(array_map('intval', (array) ($_GET['warehouses'] ?? []))));
$returnQs = (string) ($_GET['return'] ?? '');

$pickerStmt = db()->prepare('SELECT id, sku, name FROM inventory_items WHERE company_id = ? ORDER BY name, sku');
$pickerStmt->execute([$companyId]);
$pickerItems = $pickerStmt->fetchAll(PDO::FETCH_ASSOC);
$warehouses = inv_company_warehouses($companyId);

$ledger = $itemId > 0 ? sr_stock_ledger($companyId, $itemId, $from, $to, $warehouseIds) : ['item' => null, 'opening' => null, 'rows' => []];
if ($itemId > 0 && !$ledger['item']) {
    flash('error', 'Item not found for this company.');
    redirect('admin/stock-ledger.php');
}
$item = $ledger['item'];
$opening = $ledger['opening'];
$rows = $ledger['rows'];

// The foot: what came in, what went out, and where that leaves the shelf. A
// move between our own warehouses is neither.
$totals = ['in_qty' => 0.0, 'in_amount' => 0.0, 'out_qty' => 0.0, 'out_amount' => 0.0];
$closing = ['qty' => (float) ($opening['qty'] ?? 0), 'rate' => (float) ($opening['rate'] ?? 0), 'value' => (float) ($opening['value'] ?? 0)];
foreach ($rows as $row) {
    if (!$row['is_location_only']) {
        foreach (array_keys($totals) as $key) {
            $totals[$key] += $row[$key];
        }
    }
    $closing = ['qty' => $row['running_qty'], 'rate' => $row['running_rate'], 'value' => $row['running_value']];
}
$particulars = static fn (array $row): string => ucfirst(str_replace('_', ' ', $row['type']))
    . ($row['party'] !== '' ? ' — ' . $row['party'] : '')
    . ($row['to_warehouse'] !== '' ? ' — ' . ($row['in_qty'] > 0 ? 'from ' : 'to ') . $row['to_warehouse'] : '');

$exportFormat = (string) ($_GET['export'] ?? '');
if ($item && in_array($exportFormat, ['csv', 'xlsx', 'print'], true)) {
    require_permission('inventory', 'export');
    require_once __DIR__ . '/../../app/export_engine.php';
    $sheet = [['Date', 'Voucher', 'Ref', 'Particulars', 'Location', 'In qty', 'In rate', 'In value', 'Out qty', 'Out rate', 'Out value', 'Balance qty', 'Balance rate', 'Balance value']];
    $sheet[] = [$from, '', '', 'Opening balance', '', '', '', '', '', '', '', (float) $opening['qty'], (float) $opening['rate'], (float) $opening['value']];
    foreach ($rows as $row) {
        $sheet[] = [$row['date'], $row['document_no'], $row['ref_no'], $particulars($row), $row['warehouse'],
            $row['in_qty'] ?: '', $row['in_qty'] > 0 ? $row['in_rate'] : '', $row['in_qty'] > 0 ? $row['in_amount'] : '',
            $row['out_qty'] ?: '', $row['out_qty'] > 0 ? $row['out_rate'] : '', $row['out_qty'] > 0 ? $row['out_amount'] : '',
            $row['running_qty'], $row['running_rate'], $row['running_value']];
    }
    $sheet[] = ['Total', '', '', '', '', round($totals['in_qty'], 3), '', round($totals['in_amount'], 2), round($totals['out_qty'], 3), '', round($totals['out_amount'], 2), $closing['qty'], $closing['rate'], $closing['value']];
    export_dispatch($exportFormat, 'stock-ledger-' . preg_replace('/[^A-Za-z0-9-]+/', '-', (string) $item['sku']), $sheet, 'Stock Ledger', [
        'Company' => (string) $company['name'],
        'Item' => $item['sku'] . ' ' . $item['name'] . ' (' . $item['unit'] . ')',
        'Period' => $from . ' to ' . $to,
    ]);
}
$exportUrl = static fn (string $format): string => url('admin/stock-ledger.php?' . http_build_query(['item' => $itemId, 'from' => $from, 'to' => $to, 'warehouses' => $warehouseIds, 'export' => $format]));
$quantity = static fn (float $value): string => number_format($value, 3);

$pageTitle = 'Stock Ledger';
$pageHero = false;
$bodyClass = 'admin-layout accounting-module-page';
include __DIR__ . '/../../app/views/partials/admin_header.php';
?>
<section class="mbw-card" aria-label="Stock ledger">
    <form method="get" class="rc2-filters" aria-label="Stock ledger filters">
        <?php if ($returnQs !== ''): ?><input type="hidden" name="return" value="<?= e($returnQs) ?>"><?php endif; ?>
        <div class="rc2-filters-body" style="--rc-filter-columns:6">
            <div class="rc-filter-grid">
                <label>Item<select name="item" class="js-searchable" required><option value="">Select item</option><?php foreach ($pickerItems as $pick): ?><option value="<?= (int) $pick['id'] ?>" <?= $itemId === (int) $pick['id'] ? 'selected' : '' ?>><?= e($pick['name'] . ' (' . $pick['sku'] . ')') ?></option><?php endforeach; ?></select></label>
                <label>From date<input type="date" name="from" value="<?= e($from) ?>"></label>
                <label>To date<input type="date" name="to" value="<?= e($to) ?>"></label>
                <?php if (count($warehouses) > 1): ?>
                <label>Warehouse<select name="warehouses[]"><option value="">All warehouses</option><?php foreach ($warehouses as $warehouse): ?><option value="<?= (int) $warehouse['id'] ?>" <?= in_array((int) $warehouse['id'], $warehouseIds, true) ? 'selected' : '' ?>><?= e((string) $warehouse['name']) ?></option><?php endforeach; ?></select></label>
                <?php endif; ?>
            </div>
            <div class="rc2-filter-actions"><button class="button secondary" type="submit"><?= icon('filter') ?>Show</button></div>
        </div>
    </form>

    <?php if (!$item): ?>
        <p class="muted" style="padding:12px 0">Select an item to see every movement with its running quantity and value.</p>
    <?php else: ?>
    <div class="mbw-card-head">
        <h2><?= e($item['name']) ?> <small class="muted"><?= e($item['sku']) ?></small></h2>
        <div class="mbw-card-tools">
            <a class="mbw-view-all" href="<?= e(url('admin/stock-summary-report.php' . ($returnQs !== '' ? '?' . $returnQs : ''))) ?>">&#8592; Back to Stock Summary</a>
            <?php if (user_can_do('inventory', 'export')): ?>
                <a class="button secondary" href="<?= e($exportUrl('xlsx')) ?>">Excel</a>
                <a class="button secondary" href="<?= e($exportUrl('csv')) ?>">CSV</a>
                <a class="button secondary" target="_blank" rel="noopener" href="<?= e($exportUrl('print')) ?>">Print</a>
            <?php endif; ?>
        </div>
    </div>
    <div class="mbw-stat-row" style="margin-bottom:12px">
        <div class="mbw-stat"><span>Opening</span><strong><?= e(inv_qty_text((float) $opening['qty']) . ' ' . $item['unit']) ?></strong></div>
        <div class="mbw-stat"><span>In</span><strong><?= e(inv_qty_text($totals['in_qty'])) ?></strong></div>
        <div class="mbw-stat"><span>Out</span><strong><?= e(inv_qty_text($totals['out_qty'])) ?></strong></div>
        <div class="mbw-stat"><span>Closing</span><strong><?= e(inv_qty_text($closing['qty']) . ' ' . $item['unit']) ?></strong></div>
        <div class="mbw-stat"><span>Closing value</span><strong><?= e(site_currency_symbol() . number_format($closing['value'], 2)) ?></strong></div>
    </div>
    <p class="muted">Quantities in <?= e($item['unit']) ?>. Value at cost, <?= e(str_replace('_', ' ', (string) $item['valuation_method'])) ?>.<?= $warehouseIds !== [] ? ' Only the selected warehouse\'s movements are listed; the balance is for all locations.' : '' ?></p>
    <div class="sl-scroll">
    <table class="sl-table" data-no-column-tools>
        <thead>
            <tr><th rowspan="2">Date</th><th rowspan="2">Particulars</th><th colspan="3" class="sl-group">In</th><th colspan="3" class="sl-group">Out (at cost)</th><th colspan="3" class="sl-group">Balance</th></tr>
            <tr><th class="is-numeric sl-first">Qty</th><th class="is-numeric">Rate</th><th class="is-numeric">Value</th><th class="is-numeric sl-first">Qty</th><th class="is-numeric">Rate</th><th class="is-numeric">Value</th><th class="is-numeric sl-first">Qty</th><th class="is-numeric">Rate</th><th class="is-numeric">Value</th></tr>
        </thead>
        <tbody>
            <tr class="sl-strong">
                <td><?= e(app_date($from)) ?></td><td>Opening balance</td>
                <td class="sl-first"></td><td></td><td></td><td class="sl-first"></td><td></td><td></td>
                <td class="is-numeric sl-first"><?= e($quantity((float) $opening['qty'])) ?></td>
                <td class="is-numeric"><?= e(inv_rate_text((float) $opening['rate'], 4)) ?></td>
                <td class="is-numeric"><?= e(number_format((float) $opening['value'], 2)) ?></td>
            </tr>
            <?php if ($rows === []): ?>
                <tr><td colspan="11" class="muted" style="text-align:center;padding:18px">No movements in this period.</td></tr>
            <?php endif; ?>
            <?php foreach ($rows as $row): $isIn = $row['in_qty'] > 0; $isOut = $row['out_qty'] > 0; $moves = !$row['is_location_only']; ?>
                <tr>
                    <td class="sl-date"><?= e(app_date($row['date'])) ?></td>
                    <td>
                        <?= e($particulars($row)) ?>
                        <?php if ($row['posting'] === 'missing'): ?><span class="mbw-pill tone-amber" title="Stock moved but no accounting entry was made, because the item had no ledgers mapped">Not in books</span>
                        <?php elseif ($row['posting'] === 'waiting'): ?><span class="mbw-pill tone-amber">Not posted yet</span><?php endif; ?>
                        <small>
                            <?php if ($row['document_id'] > 0): ?><a data-voucher-preview href="<?= e(url('admin/voucher-view.php?id=' . $row['document_id'])) ?>"><?= e($row['document_no'] ?: 'Voucher') ?></a><?php endif; ?>
                            <?= $row['ref_no'] !== '' && $row['ref_no'] !== $row['document_no'] ? e(($row['document_id'] > 0 ? ' · ' : '') . $row['ref_no']) : '' ?>
                            <?= $row['warehouse'] !== '' ? e(($row['document_id'] > 0 || $row['ref_no'] !== '' ? ' · ' : '') . $row['warehouse']) : '' ?>
                        </small>
                    </td>
                    <td class="is-numeric sl-first"><?= $isIn ? e($quantity($row['in_qty'])) : '' ?></td>
                    <td class="is-numeric"><?= $isIn && $moves ? e(inv_rate_text($row['in_rate'], 4)) : '' ?></td>
                    <td class="is-numeric"><?= $isIn && $moves ? e(number_format($row['in_amount'], 2)) : '' ?></td>
                    <td class="is-numeric sl-first"><?= $isOut ? e($quantity($row['out_qty'])) : '' ?></td>
                    <td class="is-numeric"><?= $isOut && $moves ? e(inv_rate_text($row['out_rate'], 4)) : '' ?></td>
                    <td class="is-numeric"><?= $isOut && $moves ? e(number_format($row['out_amount'], 2)) : '' ?></td>
                    <td class="is-numeric sl-first<?= $row['running_qty'] < 0 ? ' sl-negative' : '' ?>"><?= e($quantity($row['running_qty'])) ?></td>
                    <td class="is-numeric"><?= e(inv_rate_text($row['running_rate'], 4)) ?></td>
                    <td class="is-numeric"><?= e(number_format($row['running_value'], 2)) ?></td>
                </tr>
            <?php endforeach; ?>
        </tbody>
        <tfoot>
            <tr class="sl-strong">
                <td><?= e(app_date($to)) ?></td><td>Total and closing balance</td>
                <td class="is-numeric sl-first"><?= e($quantity($totals['in_qty'])) ?></td><td></td><td class="is-numeric"><?= e(number_format($totals['in_amount'], 2)) ?></td>
                <td class="is-numeric sl-first"><?= e($quantity($totals['out_qty'])) ?></td><td></td><td class="is-numeric"><?= e(number_format($totals['out_amount'], 2)) ?></td>
                <td class="is-numeric sl-first"><?= e($quantity($closing['qty'])) ?></td><td class="is-numeric"><?= e(inv_rate_text($closing['rate'], 4)) ?></td><td class="is-numeric"><?= e(number_format($closing['value'], 2)) ?></td>
            </tr>
        </tfoot>
    </table>
    </div>
    <?php endif; ?>
</section>
<style>
.sl-scroll { overflow-x: auto; }
.sl-table { width: 100%; border-collapse: collapse; font-size: 12.5px; }
.sl-table th, .sl-table td { padding: 7px 8px; border-bottom: 1px solid var(--mbw-border); vertical-align: top; text-align: left; }
.sl-table thead th { background: var(--mbw-gray-soft); color: var(--mbw-heading); white-space: nowrap; vertical-align: bottom; }
.sl-table .sl-group { text-align: center; border-left: 1px solid var(--mbw-border); }
.sl-table .sl-first { border-left: 1px solid var(--mbw-border); }
.sl-table .is-numeric { text-align: right; font-variant-numeric: tabular-nums; white-space: nowrap; }
.sl-table small { display: block; color: var(--mbw-muted); }
.sl-table .sl-date { white-space: nowrap; }
.sl-table .sl-strong td { font-weight: 700; background: var(--mbw-gray-soft); }
.sl-table .sl-negative { color: var(--mbw-red); }
</style>
<?php include __DIR__ . '/../../app/views/partials/admin_footer.php'; ?>
