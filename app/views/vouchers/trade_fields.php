<?php
declare(strict_types=1);

/**
 * The header questions only a trade document asks: whose paper it answers to,
 * what kind of thing was traded, and where the goods went. They sit in the one
 * header grid with the date and the party, so the eye reads them in one place.
 *
 * A purchase quotes the supplier's own bill number and its date. That is the
 * number the tax office matches on, and the one a payment later settles.
 *
 * Expects $spec, $prefill, $settlementMode, $warehouseOptions, $optionsCashBank,
 * $tradeMode, $businessType, $businessWorkflow.
 */
$asksReference = $spec['key'] !== 'sales';
?>
<?php if ($asksReference): ?>
    <label><?= e((string) $spec['reference_label']) ?>
        <input type="text" name="reference_no" maxlength="120" autocomplete="off" value="<?= e((string) ($prefill['reference_no'] ?? '')) ?>">
    </label>
    <label><?= e((string) $spec['reference_date_label']) ?>
        <input type="date" name="reference_date" value="<?= e((string) ($prefill['reference_date'] ?? '')) ?>">
    </label>
<?php else: ?>
    <input type="hidden" name="reference_no" value="<?= e((string) ($prefill['reference_no'] ?? '')) ?>">
    <input type="hidden" name="reference_date" value="<?= e((string) ($prefill['reference_date'] ?? '')) ?>">
<?php endif; ?>
<?php if (in_array($spec['key'], ['sales', 'purchase'], true)): ?>
    <label>Due date
        <input type="date" name="due_date" value="<?= e((string) ($prefill['due_date'] ?? '')) ?>">
    </label>
<?php endif; ?>
<input type="hidden" name="settlement_mode" value="<?= e($settlementMode) ?>">
<label>Category
    <select name="trade_mode" id="vch-trade-mode">
        <?php if ($businessWorkflow['inventory']): ?><option value="goods" <?= $tradeMode === 'goods' ? 'selected' : '' ?>><?= $businessType === 'hospitality' ? 'Ingredients & supplies' : 'Goods' ?></option><?php endif; ?>
        <option value="services" <?= $tradeMode === 'services' ? 'selected' : '' ?>>Services</option>
    </select>
</label>
<?php if ($warehouseOptions !== [] || $spec['key'] === 'purchase'): ?>
    <label data-goods-field><span>Warehouse<?= $spec['key'] === 'purchase' ? ' <em>*</em>' : '' ?></span>
        <select name="warehouse_id" data-goods-required="<?= $spec['key'] === 'purchase' ? '1' : '0' ?>" <?= $spec['key'] === 'purchase' ? 'required' : '' ?>>
            <option value="">Select warehouse</option>
            <?php foreach ($warehouseOptions as $warehouse): ?>
                <option value="<?= (int) $warehouse['id'] ?>" <?= (int) ($prefill['warehouse_id'] ?? 0) === (int) $warehouse['id'] ? 'selected' : '' ?>><?= e((string) $warehouse['name']) ?></option>
            <?php endforeach; ?>
        </select>
    </label>
<?php endif; ?>
<label data-settlement-field="cash" hidden><span>Cash / bank account <em>*</em></span>
    <select name="settlement_ledger_id" id="vch-settlement-ledger">
        <option value="">Select cash / bank</option>
        <?= $renderLedgerOptions($optionsCashBank, $settlementMode === 'cash' ? (int) ($prefill['settlement_ledger_id'] ?? 0) : 0) ?>
    </select>
</label>
<?php if (!empty($spec['needs_reason'])): ?>
    <label class="vch-wide"><span><?= e((string) $spec['reason_label']) ?> <em>*</em></span>
        <input type="text" name="return_reason" maxlength="255" value="<?= e((string) ($prefill['return_reason'] ?? '')) ?>" required>
    </label>
<?php endif; ?>
