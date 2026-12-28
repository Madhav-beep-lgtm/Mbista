<?php
declare(strict_types=1);
require_once __DIR__ . '/../../inventory_registers.php';
require_permission('accounting', 'view');
$historyIsPurchase = $invTask === 'purchase';
$historyTypes = $historyIsPurchase ? ['purchase', 'debit_note'] : ['sales', 'credit_note'];
$historyFilters = inv_register_filters($_GET);
$historyRegister = inv_voucher_register($companyId, $fiscalYearId, $historyTypes, $historyFilters, (int) ($_GET['page'] ?? 1));
$historyVouchers = $historyRegister['rows'];
$historyPage = $historyRegister['page'];
$historyPages = $historyRegister['pages'];
$historyLabels = ['purchase' => 'Purchase', 'debit_note' => 'Purchase return', 'sales' => 'Sales', 'credit_note' => 'Sales return'];
$historyQuery = array_filter($historyFilters, static fn (string $value): bool => $value !== '');
$historyLink = static fn (array $extra): string => url(inv_back_url(http_build_query($historyQuery + $extra)));
?>
<form method="get" class="rc2-filters" aria-label="Register filters">
    <div class="rc2-filters-body" style="--rc-filter-columns:7">
        <div class="rc-filter-grid">
            <label>From date<input type="date" name="from" value="<?= e($historyFilters['from']) ?>"></label>
            <label>To date<input type="date" name="to" value="<?= e($historyFilters['to']) ?>"></label>
            <label>Search<input type="search" name="q" value="<?= e($historyFilters['q']) ?>" placeholder="<?= $historyIsPurchase ? 'Supplier' : 'Customer' ?>, item, voucher or bill no."></label>
            <label>Type<select name="kind"><option value="">All</option><option value="bill" <?= $historyFilters['kind'] === 'bill' ? 'selected' : '' ?>><?= $historyIsPurchase ? 'Purchases' : 'Sales' ?></option><option value="return" <?= $historyFilters['kind'] === 'return' ? 'selected' : '' ?>>Returns</option></select></label>
            <label>Status<select name="status"><option value="">All</option><option value="posted" <?= $historyFilters['status'] === 'posted' ? 'selected' : '' ?>>Posted</option><option value="draft" <?= $historyFilters['status'] === 'draft' ? 'selected' : '' ?>>Not posted</option></select></label>
        </div>
        <div class="rc2-filter-actions">
            <button class="button secondary" type="submit">Apply</button>
            <?php if ($historyQuery !== []): ?><a class="button secondary" href="<?= e(url(inv_back_url(''))) ?>">Clear</a><?php endif; ?>
        </div>
    </div>
</form>
<div class="rc-table-scroll">
    <table class="rc-table">
        <thead><tr><th>Date</th><th>Voucher</th><th><?= $historyIsPurchase ? 'Supplier' : 'Customer' ?></th><th>Items</th><th>Bill no.</th><th class="is-numeric">Goods value</th><th class="is-numeric">Total with tax</th><th>Status</th></tr></thead>
        <tbody>
        <?php if ($historyVouchers === []): ?>
            <tr><td colspan="8"><?= $historyQuery !== [] ? 'No vouchers match these filters.' : 'No vouchers in this financial year.' ?></td></tr>
        <?php endif; ?>
        <?php foreach ($historyVouchers as $historyVoucher): ?>
            <tr>
                <td style="white-space:nowrap"><?= e(app_date((string) ($historyVoucher['voucher_date'] ?? ''))) ?></td>
                <td style="white-space:nowrap"><a data-voucher-preview href="<?= e(url('admin/voucher-view.php?id=' . (int) $historyVoucher['id'])) ?>"><?= e((string) ($historyVoucher['voucher_no'] ?: 'Draft #' . $historyVoucher['id'])) ?></a><?php if ($historyVoucher['is_return']): ?> <span class="mbw-pill tone-amber"><?= e($historyLabels[$historyVoucher['voucher_type']]) ?></span><?php endif; ?></td>
                <td><?= e((string) (($historyVoucher['party_name'] ?? '') ?: '–')) ?></td>
                <td title="<?= e(implode("\n", $historyVoucher['items'])) ?>"><?= e(implode(', ', array_slice($historyVoucher['items'], 0, 2)) ?: '–') ?><?= count($historyVoucher['items']) > 2 ? ' <span class="mbw-pill tone-gray">+' . (count($historyVoucher['items']) - 2) . ' more</span>' : '' ?></td>
                <td><?= e((string) ($historyVoucher['reference_no'] ?? '')) ?></td>
                <td class="is-numeric"><?= $historyVoucher['goods_value'] > 0 ? e(number_format($historyVoucher['goods_value'], 2)) : '–' ?></td>
                <td class="is-numeric"><?= $historyVoucher['is_return'] ? '(' : '' ?><?= e(number_format((float) $historyVoucher['total_amount'], 2)) ?><?= $historyVoucher['is_return'] ? ')' : '' ?></td>
                <td><span class="mbw-pill <?= $historyVoucher['status'] === 'posted' ? 'tone-green' : 'tone-amber' ?>"><?= e(ucfirst((string) $historyVoucher['status'])) ?></span></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
        <?php if ($historyVouchers !== []): ?>
        <tfoot>
            <tr><th colspan="6"><?= $historyIsPurchase ? 'Purchases' : 'Sales' ?> posted</th><th class="is-numeric"><?= e(number_format($historyRegister['totals']['bills'], 2)) ?></th><th></th></tr>
            <tr><th colspan="6">Less returns</th><th class="is-numeric">(<?= e(number_format($historyRegister['totals']['returns'], 2)) ?>)</th><th></th></tr>
            <tr><th colspan="6">Net <?= $historyIsPurchase ? 'purchases' : 'sales' ?>, all <?= (int) $historyRegister['count'] ?> voucher(s)</th><th class="is-numeric"><?= e(number_format($historyRegister['totals']['net'], 2)) ?></th><th></th></tr>
        </tfoot>
        <?php endif; ?>
    </table>
</div>
<?php if ($historyPages > 1): ?>
<div class="actions">
    <?php if ($historyPage > 1): ?><a class="button secondary" href="<?= e($historyLink(['page' => $historyPage - 1])) ?>">Previous</a><?php endif; ?>
    <span><?= $historyPage ?> / <?= $historyPages ?></span>
    <?php if ($historyPage < $historyPages): ?><a class="button secondary" href="<?= e($historyLink(['page' => $historyPage + 1])) ?>">Next</a><?php endif; ?>
</div>
<?php endif; ?>
