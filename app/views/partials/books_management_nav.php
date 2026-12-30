<?php
require_once __DIR__ . '/../../inventory_pages.php';
// Shared company-books navigation for admin, staff and client users.
$inventoryNavActive = in_array($headerScript, ['item-profit.php', 'items.php', 'accounting-inventory.php', 'stock-summary-report.php', 'stock-ledger.php', 'stock-check.php', 'stock-transfer-view.php'], true);
$inventoryNavView = (string)($_GET['view'] ?? 'inventory');
$inventoryNavTask = (string)($_GET['task'] ?? ($inventoryNavView === 'manufacturing' ? 'manufacturing' : 'item'));
$manufacturingNavActive = $headerScript === 'accounting-inventory.php' && $inventoryNavView === 'manufacturing';
$inventoryNavActive = $inventoryNavActive && !$manufacturingNavActive;
$inventoryNavProfile = accounting_business_profile(company_accounting_business_type((int)current_company_id()));
$showInventoryManagement = company_module_enabled('inventory') && $inventoryNavProfile['show_inventory'];
$showFixedAssetManagement = company_module_enabled('fixed_assets');
?>
<?php if ($showInventoryManagement || $showFixedAssetManagement || company_module_enabled('nfrs') || company_module_enabled('payroll')): ?>
<span class="admin-nav-group">Management</span>
<?php endif; ?>
<?php if ($showInventoryManagement): ?>
<div class="mbw-nav-parent<?= $inventoryNavActive ? ' is-open' : '' ?>" data-nav-parent="inventory-management">
    <a href="#" data-nav-toggle aria-expanded="<?= $inventoryNavActive ? 'true' : 'false' ?>">
        <?= icon('box') ?>Inventory
        <span class="mbw-nav-caret"><?= icon('chevron') ?></span>
    </a>
    <div class="mbw-subnav">
        <?php
        // Warehouses and opening stock are set up once, so they are tabs on Items.
        $inventoryNavOnTask = static fn (string ...$tasks): bool => $headerScript === 'accounting-inventory.php' && $inventoryNavView === 'inventory' && in_array($inventoryNavTask, $tasks, true);
        foreach ([
            ['Items', 'items.php', 'box', $headerScript === 'items.php' || $inventoryNavOnTask('warehouses', 'opening')],
            ['Purchases', inventory_pages()['purchase']['file'], 'cart', $inventoryNavOnTask('purchase')],
            ['Sales', inventory_pages()['sale']['file'], 'receipt-voucher', $inventoryNavOnTask('sale')],
            ['Stock Adjustments', inventory_pages()['adjust']['file'], 'edit', $inventoryNavOnTask('adjust')],
            ['Stock Transfers', inventory_pages()['transfer']['file'], 'reconcile', $inventoryNavOnTask('transfer') || $headerScript === 'stock-transfer-view.php'],
            ['Stock Summary', 'stock-summary-report.php', 'layers', $headerScript === 'stock-summary-report.php'],
            ['Stock Ledger', 'stock-ledger.php', 'journal', $headerScript === 'stock-ledger.php'],
            ['Valuation & NRV', inventory_pages()['valuation']['file'], 'coins', $headerScript === 'accounting-inventory.php' && $inventoryNavView === 'valuation'],
            ['Item Profitability', 'item-profit.php', 'analytics', $headerScript === 'item-profit.php'],
            ['Stock Check', 'stock-check.php', 'tasks', $headerScript === 'stock-check.php'],
        ] as [$navLabel, $navFile, $navIcon, $navOn]): ?>
        <a class="<?= $navOn ? 'is-active' : '' ?>" href="<?= e(url('admin/' . $navFile)) ?>"><?= icon($navIcon) ?><?= e($navLabel) ?></a>
        <?php endforeach; ?>
    </div>
</div>
<?php if ($inventoryNavProfile['show_manufacturing'] ?? false): ?>
<div class="mbw-nav-parent<?= $manufacturingNavActive ? ' is-open' : '' ?>" data-nav-parent="manufacturing">
    <a href="#" data-nav-toggle aria-expanded="<?= $manufacturingNavActive ? 'true' : 'false' ?>"><?= icon('layers') ?>Manufacturing<span class="mbw-nav-caret"><?= icon('chevron') ?></span></a>
    <div class="mbw-subnav">
        <a class="<?= $manufacturingNavActive && $inventoryNavTask === 'manufacturing' ? 'is-active' : '' ?>" href="<?= e(url('admin/manufacturing-orders.php')) ?>"><?= icon('settings') ?>Production Orders</a>
        <a class="<?= $manufacturingNavActive && $inventoryNavTask === 'bom' ? 'is-active' : '' ?>" href="<?= e(url('admin/manufacturing-bom.php')) ?>"><?= icon('documents') ?>Bill of Materials</a>
    </div>
</div>
<?php endif; ?>
<?php endif; ?>
<?php if ($showFixedAssetManagement): ?>
<a class="<?= $headerScript === 'fixed-assets.php' && $headerView !== 'leases' ? 'is-active' : '' ?>" href="<?= e(url('admin/fixed-assets.php')) ?>"><?= icon('tag') ?>Fixed Assets</a>
<?php endif; ?>
<?php if (company_module_enabled('nfrs')): ?>
<a class="<?= $headerScript === 'fixed-assets.php' && $headerView === 'leases' ? 'is-active' : '' ?>" href="<?= e(url('admin/fixed-assets.php?view=leases')) ?>"><?= icon('key') ?>Leases (NFRS)</a>
<?php endif; ?>
<?php if (company_module_enabled('payroll')): ?>
<?php
// A client login sees the payroll pages; settings only when it is the owner.
$payrollNavLinks = [
    ['Payroll Processing', 'payroll.php', 'card', true],
    [$headerIsCustomer ? 'Employees & Advances' : 'Employees & Pay', 'payroll-employees.php', 'teams', true],
    ['Overtime Review', 'payroll-overtime.php', 'attendance', true],
    ['Service Charge', 'payroll-service-charge.php', 'handshake', true],
    ['Payroll Settings', 'payroll-settings.php', 'sliders', !$headerIsCustomer || client_portal_user_is_owner()],
    ['Pay Components', 'payroll-settings.php#components', 'layers', !$headerIsCustomer],
    ['Payroll Reports', 'reports-center.php?report=salary-sheet', 'analytics', !$headerIsCustomer],
];
?>
<div class="mbw-nav-parent<?= $headerPayrollActive ? ' is-open' : '' ?>" data-nav-parent="payroll">
    <a href="#" data-nav-toggle aria-expanded="<?= $headerPayrollActive ? 'true' : 'false' ?>">
        <?= icon('wallet') ?>Payroll
        <span class="mbw-nav-caret"><?= icon('chevron') ?></span>
    </a>
    <div class="mbw-subnav">
        <?php foreach ($payrollNavLinks as [$navLabel, $navFile, $navIcon, $navShown]): ?>
        <?php if ($navShown): ?><a class="<?= $headerScript === $navFile ? 'is-active' : '' ?>" href="<?= e(url('admin/' . $navFile)) ?>"><?= icon($navIcon) ?><?= e($navLabel) ?></a><?php endif; ?>
        <?php endforeach; ?>
    </div>
</div>
<?php endif; ?>
