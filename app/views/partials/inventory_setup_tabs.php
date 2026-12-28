<?php
// Items and the lists they are built from, on one row of tabs.
$setupTab = $setupTab ?? 'list';
$setupTabs = [
    'list' => ['Items', 'admin/items.php'],
    'units' => ['Units', 'admin/items.php?section=units'],
    'categories' => ['Categories', 'admin/items.php?section=categories'],
    'types' => ['Stock types', 'admin/items.php?section=types'],
    'warehouses' => ['Warehouses', 'admin/inventory-warehouses.php'],
    'opening' => ['Opening stock', 'admin/inventory-opening.php'],
];
?>
<nav class="mbw-tabbar" aria-label="Item setup" style="margin-bottom:16px">
    <?php foreach ($setupTabs as $tabKey => [$tabLabel, $tabUrl]): ?>
        <a class="mbw-tab<?= $setupTab === $tabKey || ($setupTab === 'item' && $tabKey === 'list') ? ' is-active' : '' ?>" href="<?= e(url($tabUrl)) ?>"><?= e($tabLabel) ?></a>
    <?php endforeach; ?>
</nav>
