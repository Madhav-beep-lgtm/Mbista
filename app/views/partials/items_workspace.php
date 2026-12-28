<?php
require_once __DIR__ . '/../../inventory_item_list.php';
$itemsSection = $editItem || isset($_GET['edit_id']) ? 'item' : (string) ($_GET['section'] ?? 'list');
if (!in_array($itemsSection, ['list', 'item', 'units', 'categories', 'types'], true)) {
    $itemsSection = 'list';
}
$listFilters = inv_item_list_filters($_GET);
$listQuery = array_filter($listFilters);
$listItems = $itemsSection === 'list' ? inv_item_list($companyId, $listFilters) : [];
$stockTypes = inv_stock_types($companyId);
$categoryRows = inv_categories_list($companyId, false);

if ($itemsSection === 'list' && in_array((string) ($_GET['export'] ?? ''), ['csv', 'xlsx', 'print'], true)) {
    require_permission('inventory', 'export');
    require_once __DIR__ . '/../../export_engine.php';
    export_dispatch((string) $_GET['export'], 'items-' . date('Y-m-d'), inv_item_list_sheet($companyId, $listItems), 'Items and Stock on Hand', [
        'Company' => (string) ($company['name'] ?? ''),
        'Items' => (string) count($listItems) . ($listQuery !== [] ? ' (filtered)' : ''),
    ]);
}
$setupTab = $itemsSection;
$bodyClass = 'admin-layout accounting-module-page items-creation-page';
include __DIR__ . '/admin_header.php';
$canCreateItems = user_can_do('inventory', 'create');
?>
<section class="mbw-card items-creation-card">
<?php include __DIR__ . '/inventory_setup_tabs.php'; ?>

<?php if ($itemsSection === 'list'): ?>
    <?php
    $listPerPage = 50;
    $listPages = max(1, (int) ceil(count($listItems) / $listPerPage));
    $listPage = max(1, min($listPages, (int) ($_GET['page'] ?? 1)));
    $listShown = array_slice($listItems, ($listPage - 1) * $listPerPage, $listPerPage);
    $listValues = inv_item_valuations($companyId, $listItems);
    $listTotal = array_sum(array_map(static fn (array $value): float => (float) $value['cost_value'], $listValues));
    $listUrl = static fn (array $extra): string => url('admin/items.php?' . http_build_query($listQuery + $extra));
    ?>
    <div class="mbw-card-head">
        <h2>Items <small class="muted"><?= count($listItems) ?></small></h2>
        <div class="mbw-card-tools">
            <?php if (user_can_do('inventory', 'export')): ?>
                <a class="button secondary" href="<?= e($listUrl(['export' => 'xlsx'])) ?>">Excel</a>
                <a class="button secondary" target="_blank" rel="noopener" href="<?= e($listUrl(['export' => 'print'])) ?>">Print</a>
            <?php endif; ?>
            <?php if ($canCreateItems): ?><a class="button" href="<?= e(url('admin/items.php?section=item')) ?>">+ New item</a><?php endif; ?>
        </div>
    </div>
    <form method="get" class="rc2-filters" aria-label="Item filters">
        <div class="rc2-filters-body" style="--rc-filter-columns:7"><div class="rc-filter-grid">
            <label>Search<input type="search" name="q" value="<?= e($listFilters['q']) ?>" placeholder="Name, code or category"></label>
            <label>Category<select name="category_id"><option value="">All</option><?php foreach ($categoryRows as $category): ?><option value="<?= $category['id'] ?>" <?= $listFilters['category_id'] === $category['id'] ? 'selected' : '' ?>><?= e($category['name']) ?></option><?php endforeach; ?></select></label>
            <label>Stock type<select name="stock_type_id"><option value="">All</option><?php foreach ($stockTypes as $typeId => $typeName): ?><option value="<?= (int) $typeId ?>" <?= $listFilters['stock_type_id'] === (int) $typeId ? 'selected' : '' ?>><?= e($typeName) ?></option><?php endforeach; ?></select></label>
            <label>Stock<select name="stock"><option value="">Any</option><?php foreach (['in' => 'In stock', 'nil' => 'Nil', 'low' => 'At or below reorder level', 'negative' => 'Below zero'] as $key => $label): ?><option value="<?= $key ?>" <?= $listFilters['stock'] === $key ? 'selected' : '' ?>><?= $label ?></option><?php endforeach; ?></select></label>
            <label>Status<select name="item_status"><option value="">All</option><option value="active" <?= $listFilters['item_status'] === 'active' ? 'selected' : '' ?>>Active</option><option value="inactive" <?= $listFilters['item_status'] === 'inactive' ? 'selected' : '' ?>>Inactive</option></select></label>
        </div>
        <div class="rc2-filter-actions"><button class="button secondary" type="submit">Apply</button><?php if ($listQuery !== []): ?><a class="button secondary" href="<?= e(url('admin/items.php')) ?>">Clear</a><?php endif; ?></div></div>
    </form>
    <div class="rc-table-scroll"><table class="rc-table">
        <thead><tr><th>Code</th><th>Name</th><th>Category</th><th class="is-numeric">On hand</th><th class="is-numeric">Unit cost</th><th class="is-numeric">Stock value</th><th>Status</th><th>Actions</th></tr></thead>
        <tbody>
        <?php if ($listShown === []): ?><tr><td colspan="8"><?= $listQuery !== [] ? 'No item matches these filters.' : 'No items yet. Add the first one with New item.' ?></td></tr><?php endif; ?>
        <?php foreach ($listShown as $row): $rowId = (int) $row['id']; $rowValue = $listValues[$rowId] ?? ['unit_cost' => 0, 'cost_value' => 0]; ?>
            <tr>
                <td><?= e($row['sku']) ?></td>
                <td><a href="<?= e(url('admin/stock-ledger.php?item=' . $rowId)) ?>"><?= e($row['name']) ?></a></td>
                <td><?= e((string) ($row['category'] ?? '') ?: '–') ?></td>
                <td class="is-numeric"><?= e(inv_qty_text((float) $row['on_hand']) . ' ' . $row['unit']) ?><?php if ((float) $row['on_hand'] < -0.0005): ?> <span class="mbw-pill tone-red">Below zero</span><?php elseif ((float) $row['reorder_level'] > 0 && (float) $row['on_hand'] <= (float) $row['reorder_level']): ?> <span class="mbw-pill tone-amber">Low</span><?php endif; ?></td>
                <td class="is-numeric"><?= e(inv_rate_text((float) $rowValue['unit_cost'], 4)) ?></td>
                <td class="is-numeric"><?= e(number_format((float) $rowValue['cost_value'], 2)) ?></td>
                <td><span class="mbw-pill <?= $row['status'] === 'active' ? 'tone-green' : 'tone-gray' ?>"><?= e(ucfirst($row['status'])) ?></span></td>
                <td style="white-space:nowrap">
                    <a class="button secondary" href="<?= e(url('admin/stock-ledger.php?item=' . $rowId)) ?>">Ledger</a>
                    <?php if ($canCreateItems): ?>
                    <a class="button secondary" href="<?= e(url('admin/items.php?edit_id=' . $rowId)) ?>">Edit</a>
                    <a class="button secondary" href="<?= e(url('admin/inventory-adjustments.php?move_item=' . $rowId)) ?>">Adjust</a>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
        <?php if ($listShown !== []): ?><tfoot><tr><th colspan="5">Total stock value, all <?= count($listItems) ?> item(s)</th><th class="is-numeric"><?= e(number_format($listTotal, 2)) ?></th><th></th><th></th></tr></tfoot><?php endif; ?>
    </table></div>
    <?php if ($listPages > 1): ?><div class="actions">
        <?php if ($listPage > 1): ?><a class="button secondary" href="<?= e($listUrl(['page' => $listPage - 1])) ?>">Previous</a><?php endif; ?>
        <span><?= $listPage ?> / <?= $listPages ?></span>
        <?php if ($listPage < $listPages): ?><a class="button secondary" href="<?= e($listUrl(['page' => $listPage + 1])) ?>">Next</a><?php endif; ?>
    </div><?php endif; ?>
    <?php
    $sampleStmt = db()->prepare("SELECT COUNT(*) FROM inventory_items WHERE company_id = ? AND sku LIKE 'SMP-%'");
    $sampleStmt->execute([$companyId]);
    $sampleCount = (int) $sampleStmt->fetchColumn();
    if ($sampleCount > 0 && (string) (current_user()['role'] ?? '') === 'admin' && user_can_do('accounting', 'post')): ?>
    <form method="post" class="actions" data-confirm="Remove ALL sample inventory data (SMP-… items, their movements, vouchers and sample production orders)? Real data is not touched. This cannot be undone.">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="purge_sample_inventory">
        <span class="muted"><?= $sampleCount ?> sample item(s) from the demo are in this list.</span>
        <button type="submit" class="button secondary">Remove sample data</button>
    </form>
    <?php endif; ?>

<?php elseif ($itemsSection === 'item'): ?>
    <h2><?= $editItem ? 'Edit ' . e($editItem['name']) : 'New item' ?></h2>
    <?php if ($categoryRows === [] || $stockTypes === [] || inv_units_list($companyId) === []): ?>
        <div class="notice">An item needs a unit, a category and a stock type. Create the missing ones first in the tabs above.</div>
    <?php endif; ?>
    <?php include __DIR__ . '/item_creation_form.php'; ?>

<?php elseif ($itemsSection === 'units'): ?>
    <?php $unitRows = inv_units_list($companyId, false); ?>
    <h2>Units</h2>
    <p class="muted">Common sizes convert by themselves: mg, g, kg, quintal, tonne, ml, litre, mm, cm, metre, pcs, dozen. Add a unit here for your own packs, such as a sack of 50 kg or a box of 12 pcs.</p>
    <?php if ($canCreateItems): ?>
    <form method="post" class="item-creation-form">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="save_item_unit">
        <div class="workspace-form-grid">
            <label>Unit name<input name="unit_name" maxlength="40" placeholder="e.g. Sack" required></label>
            <label>Made up of<select name="base_unit_id" id="unit-base"><option value="0">Nothing smaller</option><?php foreach ($unitRows as $unit): ?><?php if ($unit['active'] && $unit['base_unit_id'] === $unit['id']): ?><option value="<?= $unit['id'] ?>"><?= e($unit['name']) ?></option><?php endif; ?><?php endforeach; ?></select></label>
            <label>How many in one<input name="factor" type="number" min="0.000001" max="999999999999" step="0.000001" value="1" id="unit-factor"></label>
        </div>
        <button class="button" type="submit">Add unit</button>
    </form>
    <?php endif; ?>
    <div class="rc-table-scroll"><table class="rc-table"><thead><tr><th>Unit</th><th>One is</th><th>Status</th><th></th></tr></thead><tbody>
    <?php foreach ($unitRows as $unit): $unitBase = $unitRows[$unit['base_unit_id']]['name'] ?? $unit['name']; ?>
        <tr><td><?= e($unit['name']) ?></td><td><?= $unit['base_unit_id'] === $unit['id'] ? '–' : e(inv_rate_text($unit['factor']) . ' ' . $unitBase) ?></td>
        <td><span class="mbw-pill <?= $unit['active'] ? 'tone-green' : 'tone-gray' ?>"><?= $unit['active'] ? 'Active' : 'Inactive' ?></span></td>
        <td><?php if ($canCreateItems): ?><form method="post"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="toggle_item_unit"><input type="hidden" name="unit_id" value="<?= $unit['id'] ?>"><button class="button secondary" type="submit"><?= $unit['active'] ? 'Deactivate' : 'Activate' ?></button></form><?php endif; ?></td></tr>
    <?php endforeach; ?>
    <?php if (!$unitRows): ?><tr><td colspan="4">No units yet.</td></tr><?php endif; ?>
    </tbody></table></div>

<?php elseif ($itemsSection === 'categories'): ?>
    <h2>Categories</h2>
    <?php if ($canCreateItems): ?>
    <form method="post" class="mbw-filter-bar">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="save_item_category">
        <label>Category name<input name="category_name" maxlength="120" required></label>
        <button class="button" type="submit">Add category</button>
    </form>
    <?php endif; ?>
    <?php
    $categoryUse = db()->prepare('SELECT category_id, COUNT(*) FROM inventory_items WHERE company_id = ? AND category_id IS NOT NULL GROUP BY category_id');
    $categoryUse->execute([$companyId]);
    $categoryUse = $categoryUse->fetchAll(PDO::FETCH_KEY_PAIR);
    ?>
    <div class="rc-table-scroll"><table class="rc-table"><thead><tr><th>Category</th><th class="is-numeric">Items</th><th>Status</th><th></th></tr></thead><tbody>
    <?php foreach ($categoryRows as $category): ?>
        <tr><td><?= e($category['name']) ?></td><td class="is-numeric"><a href="<?= e(url('admin/items.php?category_id=' . $category['id'])) ?>"><?= (int) ($categoryUse[$category['id']] ?? 0) ?></a></td>
        <td><span class="mbw-pill <?= $category['active'] ? 'tone-green' : 'tone-gray' ?>"><?= $category['active'] ? 'Active' : 'Inactive' ?></span></td>
        <td><?php if ($canCreateItems): ?><form method="post"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="toggle_item_category"><input type="hidden" name="category_id" value="<?= $category['id'] ?>"><button class="button secondary" type="submit"><?= $category['active'] ? 'Deactivate' : 'Activate' ?></button></form><?php endif; ?></td></tr>
    <?php endforeach; ?>
    <?php if (!$categoryRows): ?><tr><td colspan="4">No categories yet.</td></tr><?php endif; ?>
    </tbody></table></div>

<?php else: ?>
    <h2>Stock types</h2>
    <?php if ($canCreateItems): ?>
    <form method="post" class="mbw-filter-bar">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="save_stock_type">
        <label>Stock type name<input name="stock_type_name" maxlength="100" required></label>
        <button class="button" type="submit">Add stock type</button>
    </form>
    <?php endif; ?>
    <div class="rc-table-scroll"><table class="rc-table"><thead><tr><th>Stock type</th></tr></thead><tbody>
        <?php foreach ($stockTypes as $typeName): ?><tr><td><?= e($typeName) ?></td></tr><?php endforeach; ?>
        <?php if (!$stockTypes): ?><tr><td>No stock types yet.</td></tr><?php endif; ?>
    </tbody></table></div>
<?php endif; ?>
</section>
<script>
document.addEventListener('DOMContentLoaded', function () {
    const base = document.getElementById('unit-base'), factor = document.getElementById('unit-factor');
    if (base && factor) {
        const syncUnit = function () { factor.readOnly = base.value === '0'; if (factor.readOnly) factor.value = '1'; };
        base.addEventListener('change', syncUnit); syncUnit();
    }
    // Rates and quantities are per the item's own unit, so the labels say it.
    const unit = document.querySelector('.item-creation-form select[name="unit_id"]');
    if (unit) {
        const nameUnit = function () {
            const name = unit.value ? unit.options[unit.selectedIndex].textContent.trim() : '';
            document.querySelectorAll('[data-per-unit]').forEach(label => { label.textContent = name ? (label.dataset.perUnit === 'per' ? ' per ' : ' in ') + name : ''; });
        };
        unit.addEventListener('change', nameUnit); nameUnit();
    }
    const source = document.getElementById('inv-ledger-options');
    if (source) document.querySelectorAll('[data-fill-from="inv-ledger-options"]').forEach(select => {
        const selected = select.value;
        const placeholder = select.options[0].cloneNode(true);
        select.replaceChildren(placeholder, source.content.cloneNode(true));
        select.value = selected;
        select.removeAttribute('data-fill-from');
        select.dispatchEvent(new Event('change', {bubbles: true}));
    });
});
</script>
<?php include __DIR__ . '/admin_footer.php'; ?>
