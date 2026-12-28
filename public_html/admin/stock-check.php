<?php
declare(strict_types=1);
require_once __DIR__ . '/../../app/bootstrap.php';
require_once __DIR__ . '/../../app/stock_check.php';

require_staff_admin_or_client_books();
require_company_context();
require_permission('inventory', 'view');
$companyId = (int) current_company_id();
require_company_module('inventory', $companyId);
$userId = (int) (current_user()['id'] ?? 0);
$canCorrect = user_can_do('inventory', 'create') && user_can_do('accounting', 'post')
    && !(function_exists('staff_accountant_forces_approval') && staff_accountant_forces_approval());

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    require_permission('inventory', 'create');
    require_permission('accounting', 'post');
    try {
        if (!$canCorrect) {
            throw new RuntimeException('Your entries need approval, so ask an approver to make this correction.');
        }
        if (($_POST['action'] ?? '') === 'correct_unit') {
            $result = (int) ($_POST['movement_id'] ?? 0) > 0
                ? stock_check_correct_movement($companyId, (int) $_POST['movement_id'], (string) ($_POST['unit'] ?? ''), $userId)
                : stock_check_correct_unit($companyId, (int) ($_POST['entry_id'] ?? 0), (string) ($_POST['unit'] ?? ''), $userId);
            flash('success', $result['message']);
            if ($result['later'] > 0) {
                flash('info', $result['later'] . ' later issue(s) of this item keep the cost they were posted at. See Stock Summary > Reconcile for the difference.');
            }
        } elseif (($_POST['action'] ?? '') === 'remove_double') {
            flash('success', stock_check_remove_double($companyId, (int) ($_POST['voucher_id'] ?? 0), $userId));
        } elseif (($_POST['action'] ?? '') === 'match_value') {
            flash('success', stock_check_match_value($companyId, (int) ($_POST['voucher_id'] ?? 0), $userId));
        }
    } catch (Throwable $error) {
        flash('error', $error->getMessage());
    }
    redirect('admin/stock-check.php');
}

$doubles = stock_check_double_entries($companyId);
$suspects = stock_check_unit_suspects($companyId);
$differences = stock_check_value_differences($companyId);
$negatives = stock_check_negative_items($companyId);
$voucherLabels = ['purchase' => 'Purchase', 'debit_note' => 'Purchase return', 'sales' => 'Sale', 'credit_note' => 'Sales return'];

$pageTitle = 'Stock Check';
$pageHero = false;
$bodyClass = 'admin-layout accounting-module-page';
include __DIR__ . '/../../app/views/partials/admin_header.php';
?>
<?php if ($doubles === [] && $suspects === [] && $differences === [] && $negatives === []): ?>
<section class="mbw-card"><p><span class="mbw-pill tone-green">All clear</span> No double entries, wrong units, value differences or negative stock found.</p></section>
<?php endif; ?>

<?php if ($doubles !== []): ?>
<section class="mbw-card" aria-label="Purchases posted twice">
    <div class="mbw-card-head"><h2>Posted twice <span class="mbw-pill tone-red"><?= count($doubles) ?></span></h2></div>
    <p class="muted">An earlier &ldquo;Reconcile now&rdquo; posted these purchases a second time, so the stock ledger is too high. Removing the second entry leaves the purchase itself as it is.</p>
    <div class="rc-table-scroll"><table class="rc-table">
        <thead><tr><th>Date</th><th>Purchase</th><th>Second entry</th><th class="is-numeric">Counted twice</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($doubles as $line): ?>
            <tr>
                <td><?= e(app_date((string) $line['voucher_date'])) ?></td>
                <td><a data-voucher-preview href="<?= e(url('admin/voucher-view.php?id=' . (int) $line['voucher_id'])) ?>"><?= e($line['voucher_no']) ?></a></td>
                <td><?= e($line['entry_nos']) ?></td>
                <td class="is-numeric"><?= e(number_format((float) $line['amount'], 2)) ?></td>
                <td><?php if ($canCorrect): ?><form method="post" data-confirm="Remove the second entry <?= e($line['entry_nos']) ?> for <?= e($line['voucher_no']) ?>? The purchase voucher stays as it is.">
                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="action" value="remove_double">
                    <input type="hidden" name="voucher_id" value="<?= (int) $line['voucher_id'] ?>">
                    <button type="submit" class="button">Remove second entry</button>
                </form><?php endif; ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
</section>
<?php endif; ?>

<?php if ($suspects !== []): ?>
<section class="mbw-card" aria-label="Quantities to check">
    <div class="mbw-card-head"><h2>Unit looks wrong <span class="mbw-pill tone-amber"><?= count($suspects) ?></span></h2></div>
    <p class="muted">The rate on these lines is ten times or more away from usual, which mostly means the quantity was typed in the wrong unit. Correcting changes the quantity in stock only; the bill and the ledgers stay as they are.</p>
    <div class="rc-table-scroll"><table class="rc-table">
        <thead><tr><th>Voucher</th><th>Item</th><th class="is-numeric">Recorded</th><th class="is-numeric">Amount</th><th class="is-numeric">Rate now</th><th class="is-numeric">Usual rate</th><th>Correct unit</th></tr></thead>
        <tbody>
        <?php foreach ($suspects as $line): ?>
            <tr>
                <td><a data-voucher-preview href="<?= e(url('admin/voucher-view.php?id=' . (int) $line['voucher_id'])) ?>"><?= e($line['voucher_no']) ?></a><br><small class="muted"><?= e($voucherLabels[$line['voucher_type']]) ?>, <?= e(app_date((string) $line['voucher_date'])) ?></small></td>
                <td><a href="<?= e(url('admin/stock-ledger.php?item=' . (int) $line['item_id'])) ?>"><?= e($line['name']) ?></a></td>
                <td class="is-numeric"><?= e(inv_qty_text($line['typed_qty']) . ' ' . $line['typed_unit']) ?></td>
                <td class="is-numeric"><?= e(number_format((float) $line['amount'], 2)) ?></td>
                <td class="is-numeric"><?= e(inv_rate_text($line['each'], 4)) ?> / <?= e($line['unit']) ?></td>
                <td class="is-numeric"><?= e(inv_rate_text($line['usual'], 4)) ?> / <?= e($line['unit']) ?></td>
                <td>
                <?php if ($canCorrect && count($line['options']) > 1): ?>
                    <form method="post" class="stock-check-fix" data-confirm="Correct the unit of <?= e($line['name']) ?> on <?= e($line['voucher_no']) ?>? The stock quantity changes; the amount stays <?= e(number_format((float) $line['amount'], 2)) ?>.">
                        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                        <input type="hidden" name="action" value="correct_unit">
                        <input type="hidden" name="entry_id" value="<?= (int) $line['id'] ?>">
                        <input type="hidden" name="movement_id" value="<?= (int) $line['movement_id'] ?>">
                        <select name="unit" aria-label="Correct unit" required>
                            <?php if (!$line['suggest']): ?><option value="">Choose unit</option><?php endif; ?>
                            <?php foreach ($line['options'] as $option): ?>
                                <?php if (inv_unit_key($option['name']) === inv_unit_key($line['typed_unit'])) { continue; } ?>
                                <option value="<?= e($option['name']) ?>" <?= ($line['suggest']['name'] ?? '') === $option['name'] ? 'selected' : '' ?>><?= e(inv_qty_text($line['typed_qty']) . ' ' . $option['name'] . ' = ' . inv_qty_text($line['typed_qty'] * $option['factor']) . ' ' . $line['unit']) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <button type="submit" class="button">Correct</button>
                    </form>
                <?php else: ?>
                    <a class="button secondary" href="<?= e(url('admin/voucher-view.php?id=' . (int) $line['voucher_id'])) ?>">Open voucher</a>
                <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
</section>
<?php endif; ?>

<?php if ($differences !== []): ?>
<section class="mbw-card" aria-label="Purchases valued differently in stock">
    <div class="mbw-card-head"><h2>Stock value differs from the bill <span class="mbw-pill tone-amber"><?= count($differences) ?></span></h2></div>
    <p class="muted">Older purchases kept the cost per unit to two decimals only, so stock came out a little off the bill.</p>
    <div class="rc-table-scroll"><table class="rc-table">
        <thead><tr><th>Date</th><th>Voucher</th><th>Item</th><th class="is-numeric">On the bill</th><th class="is-numeric">In stock</th><th class="is-numeric">Difference</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($differences as $line): ?>
            <tr>
                <td><?= e(app_date((string) $line['voucher_date'])) ?></td>
                <td><a data-voucher-preview href="<?= e(url('admin/voucher-view.php?id=' . (int) $line['voucher_id'])) ?>"><?= e($line['voucher_no']) ?></a></td>
                <td><?= e($line['name']) ?></td>
                <td class="is-numeric"><?= e(number_format((float) $line['bill_value'], 2)) ?></td>
                <td class="is-numeric"><?= e(number_format((float) $line['stock_value'], 2)) ?></td>
                <td class="is-numeric"><?= e(number_format((float) $line['bill_value'] - (float) $line['stock_value'], 2)) ?></td>
                <td><?php if ($canCorrect): ?><form method="post">
                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="action" value="match_value">
                    <input type="hidden" name="voucher_id" value="<?= (int) $line['voucher_id'] ?>">
                    <button type="submit" class="button secondary">Match to bill</button>
                </form><?php endif; ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
</section>
<?php endif; ?>

<?php if ($negatives !== []): ?>
<section class="mbw-card" aria-label="Negative stock">
    <div class="mbw-card-head"><h2>Below zero <span class="mbw-pill tone-red"><?= count($negatives) ?></span></h2></div>
    <p class="muted">More went out than ever came in. A purchase or an opening quantity is missing.</p>
    <div class="rc-table-scroll"><table class="rc-table">
        <thead><tr><th>Item</th><th class="is-numeric">On hand</th></tr></thead>
        <tbody>
        <?php foreach ($negatives as $line): ?>
            <tr><td><a href="<?= e(url('admin/stock-ledger.php?item=' . (int) $line['id'])) ?>"><?= e($line['sku'] . ' ' . $line['name']) ?></a></td><td class="is-numeric"><?= e(inv_qty_text((float) $line['on_hand']) . ' ' . $line['unit']) ?></td></tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
</section>
<?php endif; ?>
<?php include __DIR__ . '/../../app/views/partials/admin_footer.php'; ?>
