<?php
declare(strict_types=1);
require_once __DIR__ . '/../../app/bootstrap.php';
require_once __DIR__ . '/../../app/item_profit_report.php';
require_once __DIR__ . '/../../app/inventory_stock_types.php';
require_staff_admin_or_client_books();
require_company_context();
require_permission('inventory', 'view');
$company = current_company(); $year = current_fiscal_year();
$companyId = (int)$company['id'];
if (!$year || (int)$year['company_id'] !== $companyId) { flash('error', 'Select a fiscal year.'); redirect('admin/accounting-dashboard.php'); }
$from = (string)($_GET['from'] ?? $year['start_date']);
$to = (string)($_GET['to'] ?? $year['end_date']);
if (inventory_valid_date($from) !== $from || inventory_valid_date($to) !== $to || $from > $to
    || $from < $year['start_date'] || $to > $year['end_date']) {
    flash('error', 'Choose a valid date range within the active fiscal year.'); redirect('admin/item-profit.php');
}
$itemFilter = max(0, (int)($_GET['item_id'] ?? 0));
$typeFilter = max(0, (int)($_GET['stock_type_id'] ?? 0));
$stockTypes = inv_stock_types($companyId);
$itemStmt = db()->prepare('SELECT id, sku, name FROM inventory_items WHERE company_id = ? ORDER BY name');
$itemStmt->execute([$companyId]);
$filterItems = $itemStmt->fetchAll(PDO::FETCH_ASSOC);
if (($itemFilter && !in_array($itemFilter, array_map('intval', array_column($filterItems, 'id')), true)) || ($typeFilter && !isset($stockTypes[$typeFilter]))) {
    flash('error', 'Select an item and stock type belonging to this company.'); redirect('admin/item-profit.php');
}
$report = item_profit_report($companyId, $from, $to, ['item_id'=>$itemFilter, 'stock_type_id'=>$typeFilter]);
$periodic = inv_accounting_method($companyId) === 'periodic';
$trading = $periodic && !$itemFilter && !$typeFilter ? inv_periodic_trading_figures($companyId, $from, $to) : null;
if (in_array((string)($_GET['export'] ?? ''), ['csv', 'xlsx', 'print'], true)) {
    require_permission('inventory', 'export');
    require_once __DIR__ . '/../../app/export_engine.php';
    $sheet = [['Code', 'Item', 'Unit', 'Net quantity sold', 'Net sales', 'Cost of items sold', 'Gross profit', 'Margin %']];
    foreach ($report['rows'] as $row) {
        $sheet[] = [$row['code'], $row['name'], $row['unit'], round($row['quantity'], 3), round($row['revenue'], 2),
            $row['missing'] ? 'Not available' : round($row['cost'], 2), $row['profit'] ?? 'Not available', $row['margin'] ?? ''];
    }
    $sheet[] = ['Total', '', '', '', round($report['totals']['revenue'], 2), $report['totals']['missing'] ? 'Not available' : round($report['totals']['cost'], 2), $report['totals']['profit'] ?? 'Not available', $report['totals']['margin'] ?? ''];
    export_dispatch((string)$_GET['export'], 'item-profitability-' . $from . '-' . $to, $sheet, 'Item Profitability', ['Company'=>(string)$company['name'], 'Period'=>$from . ' to ' . $to]);
}
$exportLink = static fn(string $format): string => url('admin/item-profit.php?' . http_build_query(['from'=>$from, 'to'=>$to, 'item_id'=>$itemFilter, 'stock_type_id'=>$typeFilter, 'export'=>$format]));
$pageTitle = 'Item Profitability'; $pageHero = false;
$bodyClass = 'admin-layout accounting-module-page reports-center-page';
include __DIR__ . '/../../app/views/partials/admin_header.php';
$money = static fn($value) => $value === null ? 'Not available' : number_format((float)$value, 2);
?>
<section class="mbw-card" style="padding:20px">
<form method="get" class="rc2-filters" aria-label="Item profitability filters">
    <div class="rc2-filters-body" style="--rc-filter-columns:6">
    <div class="rc-filter-grid">
    <label>From date<input type="date" name="from" value="<?= e($from) ?>" required></label>
    <label>To date<input type="date" name="to" value="<?= e($to) ?>" required></label>
    <label>Item<select name="item_id" class="js-searchable"><option value="0">All items</option><?php foreach ($filterItems as $item): ?><option value="<?= (int)$item['id'] ?>" <?= $itemFilter === (int)$item['id'] ? 'selected' : '' ?>><?= e($item['sku'] . ' — ' . $item['name']) ?></option><?php endforeach; ?></select></label>
    <label>Stock type<select name="stock_type_id"><option value="0">All stock types</option><?php foreach ($stockTypes as $id => $name): ?><option value="<?= (int)$id ?>" <?= $typeFilter === (int)$id ? 'selected' : '' ?>><?= e($name) ?></option><?php endforeach; ?></select></label>
    </div>
    <div class="rc2-filter-actions">
    <button class="button secondary" type="submit"><?= icon('filter') ?>Apply</button><a class="button secondary" href="<?= e(url('admin/item-profit.php')) ?>">Clear</a>
    <?php if (user_can_do('inventory', 'export')): ?><a class="button secondary" href="<?= e($exportLink('xlsx')) ?>">Excel</a><a class="button secondary" target="_blank" rel="noopener" href="<?= e($exportLink('print')) ?>">Print</a><?php endif; ?>
    </div>
    </div>
</form>
<div class="rc-table-scroll"><table class="rc-table">
<thead><tr><th>Code</th><th>Item</th><th>Unit</th><th class="is-numeric">Net quantity sold</th><th class="is-numeric">Net sales</th><th class="is-numeric">Cost of items sold</th><th class="is-numeric">Gross profit</th><th class="is-numeric">Margin %</th></tr></thead><tbody>
<?php foreach ($report['rows'] as $row): ?><tr>
<td><?= e($row['code']) ?></td><td><a href="<?= e(url('admin/stock-ledger.php?item=' . $row['id'])) ?>"><?= e($row['name']) ?></a><?= $row['missing'] ? ' — stock cost incomplete' : '' ?></td><td><?= e($row['unit']) ?></td><td class="is-numeric"><?= number_format($row['quantity'], 3) ?></td>
<td class="is-numeric"><?= $money($row['revenue']) ?></td><td class="is-numeric"><?= $row['missing'] ? 'Not available' : $money($row['cost']) ?></td><td class="is-numeric"><?= $money($row['profit']) ?></td><td class="is-numeric"><?= $money($row['margin']) ?></td></tr><?php endforeach; ?>
<?php if (!$report['rows']): ?><tr><td colspan="8">No posted item sales in this period.</td></tr><?php endif; ?>
</tbody><tfoot><tr><th colspan="4">Total</th><th class="is-numeric"><?= $money($report['totals']['revenue']) ?></th><th class="is-numeric"><?= $report['totals']['missing'] ? 'Not available' : $money($report['totals']['cost']) ?></th><th class="is-numeric"><?= $money($report['totals']['profit']) ?></th><th class="is-numeric"><?= $money($report['totals']['margin']) ?></th></tr></tfoot></table></div>
<?php if ($trading && $trading['available']): ?>
<h3>Reconciliation to periodic trading account</h3>
<p>Periodic cost of sales: <?= $money($trading['cogs']) ?>. Item-report cost: <?= $report['totals']['missing'] ? 'Not available' : $money($report['totals']['cost']) ?>.
Unreconciled difference: <?= $report['totals']['missing'] ? 'Not available' : $money($trading['cogs'] - $report['totals']['cost']) ?>.</p>
<?php endif; ?>
</section>
<?php include __DIR__ . '/../../app/views/partials/admin_footer.php'; ?>
