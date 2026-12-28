<?php
declare(strict_types=1);

/**
 * Sales, purchase, debit note, credit note — the four screens with a party,
 * a document number from the outside world, and VAT.
 *
 * The person types only the value side: what was sold or bought, and at what
 * rate. The tax line and the party line are worked out and shown before the
 * voucher is posted, because those two are where hand-entered vouchers go wrong
 * — a rounding of one paisa on the tax and the trial balance is off.
 *
 * A purchase quotes the supplier's own bill number and its date. That is the
 * number the tax office matches on, and it is not our voucher number.
 *
 * Settlement is not one thing. A day's counter takings arrive part in cash,
 * part on Fonepay or a QR scan, part on a card, and part left standing on the
 * customer's account — so the third mode below lets the money be split across
 * as many ways as it actually came in, each landing in its own ledger.
 */
$partySide = (string) $spec['party_side'];
$partyIsDebit = $partySide === 'debit';
$settlementMode = (string) ($prefill['settlement_mode'] ?? 'party');
if (!in_array($settlementMode, ['party', 'cash', 'split'], true)) {
    $settlementMode = 'party';
}
$taxMode = (string) ($prefill['tax_mode'] ?? 'exclusive');
$taxRate = (float) ($prefill['tax_rate'] ?? 13);
// Cash rails first, "on credit" last: a split line is usually money that
// actually moved, and the one that did not belongs at the bottom of the list.
$settlementModeOptions = voucher_instrument_modes();
$settlementModeOptions['credit'] = voucher_settlement_modes()['credit'];
$settledLabel = $partyIsDebit ? 'Received' : 'Paid';
?>
<?php if ($spec['key']==='debit_note' && (int) ($_GET['edit'] ?? 0)===0 && empty($existingVoucher)): ?>
<div class="actions"><a class="button secondary" href="<?= e(url('admin/voucher-form.php?type=debit_note&entry=return')) ?>">Return original purchase</a></div>
<?php endif; ?>
<input type="hidden" name="settlement_mode" value="<?= e($settlementMode) ?>">
<input type="hidden" name="reference_no" value="<?= e((string) ($prefill['reference_no'] ?? '')) ?>">
<input type="hidden" name="reference_date" value="<?= e((string) ($prefill['reference_date'] ?? '')) ?>">
<section class="frm-section vch-focus" <?= $spec['key'] !== 'purchase' && $warehouseOptions === [] && empty($spec['needs_reason']) && $settlementMode !== 'cash' ? 'hidden' : '' ?>>
    <div class="frm-grid frm-grid-4">
        <?php // Shown for a credit document and for a split alike: a split can
              // leave part of the bill on the party's account, and that part
              // has to be owed by somebody. ?>
        <label data-settlement-field="cash" hidden>Cash / bank account <em>*</em>
            <select name="settlement_ledger_id" id="vch-settlement-ledger">
                <option value="">Select cash / bank</option>
                <?= $renderLedgerOptions($optionsCashBank, $settlementMode === 'cash' ? (int) ($prefill['settlement_ledger_id'] ?? 0) : 0) ?>
            </select>
        </label>
        <?php if ($warehouseOptions !== [] || $spec['key'] === 'purchase'): ?>
            <label data-goods-field>Warehouse
                <select name="warehouse_id" data-goods-required="<?= $spec['key'] === 'purchase' ? '1' : '0' ?>" <?= $spec['key'] === 'purchase' ? 'required' : '' ?>>
                    <option value="">Select warehouse</option>
                    <?php foreach ($warehouseOptions as $warehouse): ?>
                        <option value="<?= (int) $warehouse['id'] ?>" <?= (int) ($prefill['warehouse_id'] ?? 0) === (int) $warehouse['id'] ? 'selected' : '' ?>><?= e((string) $warehouse['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
        <?php endif; ?>
    </div>



    <?php if (!empty($spec['needs_reason'])): ?>
        <div class="frm-grid frm-grid-2">
            <label class="frm-span-3"><?= e((string) $spec['reason_label']) ?> <em>*</em>
                <input type="text" name="return_reason" maxlength="255" placeholder="Reason for adjustment" value="<?= e((string) ($prefill['return_reason'] ?? '')) ?>" required>
            </label>
        </div>
    <?php endif; ?>
</section>

<?php // How the money moved, one line per way. Each becomes its own entry on
      // the party side of the voucher, so the till, the wallet and the
      // receivable each carry exactly what they took — which is the only way
      // the drawer can be counted against the day book at close of business. ?>
<section class="frm-section vch-entry-panel" data-settlement-field="split" id="vch-settle-section" hidden>
    <div class="frm-section-head">
        <span class="mbw-chip is-square tone-green"><?= icon('coins') ?></span>
        <h2>How it was settled</h2>
        <span class="frm-optional">One line per mode. They must add up to the <?= $partyIsDebit ? 'invoice' : 'bill' ?> total.</span>
    </div>

    <div class="vch-grid" data-grid data-min-rows="1" id="vch-settle-grid" data-prefill="<?= e(json_encode($prefill['settlements'] ?? [], JSON_UNESCAPED_SLASHES)) ?>">
        <div class="mbw-tablewrap">
            <table class="frm-entries vch-table">
                <thead>
                    <tr>
                        <th style="width:36px">SN</th>
                        <th style="width:240px">Account <em>*</em></th>
                        <th style="width:160px">Mode</th>
                        <th>Txn / cheque / reference</th>
                        <th class="is-numeric" style="width:150px"><?= e($settledLabel) ?> (<?= e(trim($currency)) ?>) <em>*</em></th>
                        <th style="width:40px"></th>
                    </tr>
                </thead>
                <tbody data-rows></tbody>
            </table>
        </div>
        <div class="frm-entries-foot">
            <button type="button" class="button soft" data-add-row>＋ Add another mode</button>
            <button type="button" class="button soft" id="vch-settle-balance" title="Put whatever is still unallocated onto the first empty line">Put the rest here</button>
            <div class="frm-entry-totals">
                <span><?= e($settledLabel) ?> (<?= e(trim($currency)) ?>) <strong id="vch-settle-total">0.00</strong></span>
            </div>
        </div>
        <template data-row-template>
            <tr>
                <td data-sn>1</td>
                <td>
                    <select name="settle_ledger[]" data-field="ledger_id" class="vch-settle-ledger">
                        <option value="">Select account</option>
                        <option value="party">On credit — the <?= e(strtolower((string) $spec['party_label'])) ?>'s own account</option>
                        <?= $renderLedgerOptions($optionsSettlement, 0) ?>
                    </select>
                </td>
                <td>
                    <select name="settle_mode[]" data-field="mode" class="vch-settle-mode">
                        <?php foreach ($settlementModeOptions as $modeKey => $modeLabel): ?>
                            <option value="<?= e((string) $modeKey) ?>"><?= e((string) $modeLabel) ?></option>
                        <?php endforeach; ?>
                    </select>
                </td>
                <td><input type="text" name="settle_instrument_no[]" data-field="instrument_no" maxlength="80" placeholder="Fonepay / cheque / txn no."></td>
                <td class="is-numeric"><input type="number" name="settle_amount[]" data-field="amount" class="frm-num vch-settle-amount" step="0.01" min="0" placeholder="0.00"></td>
                <td><button type="button" class="frm-del" data-remove-row aria-label="Remove this settlement line">&#128465;</button></td>
            </tr>
        </template>
    </div>
    <p class="vch-settle-note" id="vch-settle-note" data-state="short"></p>
</section>

<section class="frm-section vch-entry-panel">
    <?php if ($spec['key'] === 'purchase'): ?>
        <div class="purchase-items-toolbar">
            <h2>Purchase details</h2>
            <details class="purchase-item-import" data-goods-field>
                <summary class="button secondary"><?= icon('upload') ?>Import items</summary>
                <div class="purchase-import-panel">
                    <a class="button secondary" href="<?= e(url('admin/voucher-form.php?template=purchase-items')) ?>"><?= icon('download') ?>Download template</a>
                    <label>Item file<input type="file" name="purchase_lines" accept=".csv,.xlsx"></label>
                    <details class="purchase-import-help">
                        <summary>Instructions</summary>
                        <p>Import one supplier bill using the template. Item, quantity, rate, cost centre and tax columns populate the grid. Import replaces the displayed item rows; review them before saving or posting the voucher.</p>
                    </details>
                    <button class="button secondary" type="submit" name="grid_action" value="import_purchase_lines" formnovalidate>Upload and review</button>
                </div>
            </details>
        </div>
    <?php endif; ?>
    <div class="vch-grid" data-grid data-min-rows="1" data-prefill="<?= e(json_encode($prefill['values'] ?? [], JSON_UNESCAPED_SLASHES)) ?>">
        <div class="mbw-tablewrap">
            <table class="frm-entries vch-table">
                <thead>
                    <tr>
                        <th style="width:36px">SN</th>
                        <th style="width:190px" data-goods-field><?= ($businessType ?? '')==='hospitality' ? 'Ingredient / supply' : 'Inventory item' ?> <em>*</em></th>
                        <th style="width:200px" data-service-ledger><?= $spec['value_role'] === 'income' ? 'Sales ledger' : 'Purchase / expense ledger' ?> <em>*</em></th>
                        <th data-description-heading data-service-field>Service</th><th style="width:180px">Cost centre <em>*</em></th>
                        <th class="is-numeric" style="width:100px" data-goods-field>Qty</th>
                        <th style="width:95px" data-goods-field>Unit</th>
                        <th class="is-numeric" style="width:120px" data-goods-field>Rate</th>
                        <th style="width:145px">Tax treatment</th><th style="width:85px">Tax %</th><th class="is-numeric" style="width:120px">Line total</th><th class="is-numeric" style="width:150px">Amount (<?= e(trim($currency)) ?>) <em>*</em></th>
                        <th style="width:40px"></th>
                    </tr>
                </thead>
                <tbody data-rows></tbody>
            </table>
        </div>
        <div class="frm-entries-foot">
            <button type="button" class="button soft" data-add-row>＋ Add line</button>
            <div class="frm-entry-totals">
                <span>Lines (<?= e(trim($currency)) ?>) <strong id="vch-value-total">0.00</strong></span>
            </div>
        </div>
        <template data-row-template>
            <tr>
                <td data-sn>1</td>
                <td data-goods-field>
                    <select name="value_item[]" data-field="item_id" class="vch-item">
                        <option value="">Select inventory item</option>
                        <?php foreach ($itemOptions as $item): ?>
                            <option value="<?= (int) $item['id'] ?>"
                                    data-name="<?= e((string) $item['name']) ?>"
                                    data-unit="<?= e((string) $item['unit']) ?>"
                                    data-units="<?= e((string) json_encode($item['line_units'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) ?>"
                                    data-usual="<?= e((string) ($item['usual_rate'] ?? 0)) ?>"
                                    data-rate="<?= e(number_format((float) $item[$spec['key'] === 'sales' || $spec['key'] === 'credit_note' ? 'sales_rate' : 'purchase_rate'], 2, '.', '')) ?>"
                                    data-ledger="<?= (int) ($spec['value_role'] === 'income' ? $item['sales_ledger_id'] : $item['stock_ledger_id']) ?>"><?= e((string) $item['name']) ?> (<?= e((string) $item['sku']) ?>)</option>
                        <?php endforeach; ?>
                    </select>
                </td>
                <td data-service-ledger>
                    <select name="value_ledger[]" data-field="ledger_id" class="vch-ledger">
                        <option value="">Select ledger</option>
                        <?= $renderLedgerOptions($optionsValue, 0) ?>
                    </select>
                </td>
                <td data-service-field><input type="text" name="value_description[]" data-field="description" maxlength="255" placeholder="Item or service"></td><td><select name="value_cost_centre[]" data-field="cost_centre" required aria-label="Cost centre"><option value="">Select cost centre</option><?php foreach ($costCentres as $centre): ?><option value="<?= e($centre) ?>"><?= e($centre) ?></option><?php endforeach; ?></select></td>
                <td class="is-numeric" data-goods-field><input type="number" name="value_qty[]" data-field="qty" class="frm-num vch-qty" step="0.001" min="0" placeholder="0"><small class="vch-unit-note" data-unit-note hidden></small></td>
                <td data-goods-field><select name="value_unit[]" data-field="unit" class="vch-unit" aria-label="Unit"><option value="">—</option></select></td>
                <td class="is-numeric" data-goods-field><input type="number" name="value_rate[]" data-field="rate" class="frm-num vch-rate" step="any" min="0" placeholder="0.00"><small class="vch-unit-note is-warning" data-rate-note hidden></small></td>

                <td><select name="value_tax_mode[]" data-field="tax_mode" class="vch-line-tax-mode"><option value="exclusive" <?= $taxMode === 'exclusive' ? 'selected' : '' ?>>Exclusive</option><option value="inclusive" <?= $taxMode === 'inclusive' ? 'selected' : '' ?>>Inclusive</option><option value="none" <?= $taxMode === 'none' ? 'selected' : '' ?>>Exempt / no tax</option></select></td>
                <td><input type="number" name="value_tax_rate[]" data-field="tax_rate" class="vch-line-tax-rate" min="0" max="100" step="0.01" value="<?= e((string) $taxRate) ?>"></td>
                <td class="is-numeric" data-line-total>0.00</td>
                <td class="is-numeric"><input type="number" name="value_amount[]" data-field="amount" class="frm-num vch-value-amount" step="0.01" min="0" placeholder="0.00"></td>
                <td><button type="button" class="frm-del" data-remove-row aria-label="Remove this line">&#128465;</button></td>
            </tr>
        </template>
    </div>
</section>

<div class="frm-grid frm-grid-4">
    <label data-tax-field>Tax ledger
        <select name="tax_ledger_id" id="vch-tax-ledger">
            <option value="">Select configured tax ledger</option>
            <?= $renderLedgerOptions($optionsTax, (int) ($prefill['tax_ledger_id'] ?? 0)) ?>
        </select>
    </label>
</div>


<script>
document.addEventListener('DOMContentLoaded', function () {
    var form = document.getElementById('voucher-form');
    var partySelect = document.getElementById('vch-party');
    var settlementLedger = document.getElementById('vch-settlement-ledger');


    var taxLedger = document.getElementById('vch-tax-ledger');
    var partyWord = <?= json_encode(strtolower((string) $spec['party_label'])) ?>;
    var lastTotal = 0;

    function settlementMode() {
        var checked = form.querySelector('input[name="settlement_mode"]');
        return checked ? checked.value : 'party';
    }

    // Which settlement fields are asked for follows the radio, so the screen
    // never demands a party for a cash sale. A field can belong to more than
    // one mode: a split may leave part of the bill on the party's account, so
    // the party is asked for there too.
    function applySettlement() {
        var settleWay = settlementMode();
        form.querySelectorAll('[data-settlement-field]').forEach(function (field) {
            var wanted = (field.getAttribute('data-settlement-field') || '').split(' ').indexOf(settleWay) >= 0;
            field.hidden = !wanted;
            var control = field.querySelector('select');
            // Never required while hidden: the browser cannot focus a hidden
            // control to complain about it. In a split the grid answers for
            // itself, in figures the person can see as they type.
            if (control) { control.required = wanted && settleWay !== 'split'; }
        });
        form.querySelectorAll('.vch-radio').forEach(function (radio) {
            radio.classList.toggle('is-on', radio.querySelector('input').checked);
        });
        if (partySelect) { partySelect.required = settleWay === 'party'; }
        recalc();
    }

    function settlementRows() {
        return form.querySelectorAll('#vch-settle-grid [data-rows] tr');
    }

    // A line that names the party is on credit by definition, and one that
    // names a till is not. Keeping the two in step saves saying it twice.
    function syncSettlementRow(row) {
        if (!row) { return; }
        var ledgerField = row.querySelector('.vch-settle-ledger');
        var modeField = row.querySelector('.vch-settle-mode');
        if (!ledgerField || !modeField) { return; }
        if (ledgerField.value === 'party') { modeField.value = 'credit'; }
        else if (ledgerField.value !== '' && modeField.value === 'credit') { modeField.value = 'cash'; }
    }

    // Picking an item fills the row the way the counter would: its name, the
    // rate it usually goes at, and — when goods are coming IN — the stock
    // ledger their value belongs to. Nothing already typed is overwritten.
    var stockDirection = <?= json_encode($stockDirection) ?>;
    // The units this item can be typed in: its own first, then the ones that
    // convert into it. The server works the conversion out again when saving.
    function unitKey(name) { return String(name || '').toLowerCase().replace(/[\s.]+/g, ''); }
    function fillUnits(row) {
        var itemSelect = row.querySelector('.vch-item');
        var unitSelect = row.querySelector('.vch-unit');
        if (!itemSelect || !unitSelect || unitSelect.getAttribute('data-item') === itemSelect.value) { return; }
        var option = itemSelect.value ? itemSelect.options[itemSelect.selectedIndex] : null;
        var units = [];
        try { units = JSON.parse((option && option.getAttribute('data-units')) || '[]'); } catch (error) { units = []; }
        var wanted = unitKey(unitSelect.getAttribute('data-wanted'));
        unitSelect.removeAttribute('data-wanted');
        unitSelect.setAttribute('data-item', itemSelect.value);
        unitSelect.replaceChildren();
        if (!units.length) { unitSelect.add(new Option('—', '')); }
        units.forEach(function (unit, index) {
            var choice = new Option(unit.name, index === 0 ? '' : unit.name);
            choice.setAttribute('data-factor', unit.factor);
            unitSelect.add(choice);
            if (wanted && unitKey(unit.name) === wanted) { unitSelect.selectedIndex = index; }
        });
        unitSelect.setAttribute('data-factor', unitFactor(row));
    }
    function unitFactor(row) {
        var unitSelect = row.querySelector('.vch-unit');
        var choice = unitSelect && unitSelect.selectedIndex >= 0 ? unitSelect.options[unitSelect.selectedIndex] : null;
        return Number(choice && choice.getAttribute('data-factor')) || 1;
    }
    // The usual rate follows the unit, but only while it is still the usual
    // rate: a price somebody typed is never rescaled behind their back.
    function changeUnit(row) {
        var unitSelect = row.querySelector('.vch-unit');
        var rateField = row.querySelector('.vch-rate');
        var itemSelect = row.querySelector('.vch-item');
        var option = itemSelect.options[itemSelect.selectedIndex];
        var usual = Number(option && option.getAttribute('data-rate')) || 0;
        var before = Number(unitSelect.getAttribute('data-factor')) || 1;
        var now = unitFactor(row);
        unitSelect.setAttribute('data-factor', now);
        if (usual > 0 && Math.abs((Number(rateField.value) || 0) - usual * before) < 0.005) {
            rateField.value = String(Math.round(usual * now * 1000000) / 1000000);
        }
    }
    function describeUnit(row) {
        var itemSelect = row.querySelector('.vch-item');
        var qtyNote = row.querySelector('[data-unit-note]');
        var rateNote = row.querySelector('[data-rate-note]');
        if (!itemSelect || !qtyNote || !rateNote) { return; }
        var option = itemSelect.value ? itemSelect.options[itemSelect.selectedIndex] : null;
        var qty = Number(row.querySelector('.vch-qty').value) || 0;
        var rate = Number(row.querySelector('.vch-rate').value) || 0;
        var factor = unitFactor(row);
        var own = (option && option.getAttribute('data-unit')) || '';
        qtyNote.hidden = !(option && factor !== 1 && qty > 0);
        if (!qtyNote.hidden) { qtyNote.textContent = '= ' + (Math.round(qty * factor * 1000) / 1000).toLocaleString('en-US', { maximumFractionDigits: 3 }) + ' ' + own; }
        // Ten times dearer or cheaper than usual is nearly always the wrong
        // unit: a kilo price against a quantity in grams.
        var usual = Number(option && option.getAttribute('data-usual')) || 0;
        var each = rate / factor;
        var odd = usual > 0 && rate > 0 && (each / usual >= 10 || each / usual <= 0.1);
        rateNote.hidden = !odd;
        row.toggleAttribute('data-odd-rate', odd);
        if (odd) { rateNote.textContent = 'Check the unit: usually ' + (usual * factor).toLocaleString('en-US', { maximumFractionDigits: 4 }) + ' per ' + (factor === 1 ? own : row.querySelector('.vch-unit').value); }
    }

    function applyItem(row) {
        fillUnits(row);
        var itemSelect = row.querySelector('.vch-item');
        if (!itemSelect || !itemSelect.value) { return; }
        var option = itemSelect.options[itemSelect.selectedIndex];
        var description = row.querySelector('[data-field="description"]');
        var rateField = row.querySelector('.vch-rate');
        var qtyField = row.querySelector('.vch-qty');
        var ledgerField = row.querySelector('.vch-ledger');

        if (description && description.value === '') { description.value = option.getAttribute('data-name') || ''; }
        if (rateField && (Number(rateField.value) || 0) === 0) { rateField.value = option.getAttribute('data-rate') || ''; }
        if (qtyField && (Number(qtyField.value) || 0) === 0) { qtyField.value = '1'; }
        var stockLedger = option.getAttribute('data-ledger');
        if (document.getElementById('vch-trade-mode').value === 'goods' && ledgerField) {
            ledgerField.value = stockLedger || '';
        }
        if (ledgerField && ledgerField.type === 'hidden') { ledgerField.value = stockLedger || ''; }
        if (stockDirection === 'in' && ledgerField && ledgerField.value === '' && stockLedger && stockLedger !== '0'
            && ledgerField.querySelector('option[value="' + stockLedger + '"]')) {
            ledgerField.value = stockLedger;
        }
    }

    function applyTradeMode() {
        var goods = document.getElementById('vch-trade-mode').value === 'goods';
        form.querySelectorAll('[data-goods-field]').forEach(function (cell) {
            cell.hidden = !goods;
            cell.querySelectorAll('input, select').forEach(function (field) {
                field.disabled = !goods;
                field.required = goods && (field.classList.contains('vch-item') || field.classList.contains('vch-qty') || field.dataset.goodsRequired === '1');
            });
        });
        form.querySelectorAll('[data-service-field]').forEach(function (cell) { cell.hidden = goods; });
        form.querySelectorAll('[data-service-ledger]').forEach(function (cell) { cell.hidden = goods; });
        var title = form.querySelector('[data-description-heading]');
        if (title) title.textContent = goods ? 'Description' : 'Service';
    }
    function recalc() {
        applyTradeMode();

        var taxable = 0;
        var tax = 0;

        form.querySelectorAll('[data-rows] tr').forEach(function (row) {
            var isGoods = document.getElementById('vch-trade-mode').value === 'goods';
            fillUnits(row);
            describeUnit(row);
            var qty = isGoods ? Number((row.querySelector('.vch-qty') || {}).value) || 0 : 0;
            var unitRate = isGoods ? Number((row.querySelector('.vch-rate') || {}).value) || 0 : 0;
            var amountField = row.querySelector('.vch-value-amount');
            if (!amountField) { return; }
            // Quantity times rate wins whenever both are given: it is the figure
            // the person actually reasoned about.
            if (qty > 0 && unitRate > 0 && document.activeElement !== amountField) {
                amountField.value = window.vchMoney(qty * unitRate);
            }
            var mode = row.querySelector('.vch-line-tax-mode').value;
            var rate = mode === 'none' ? 0 : Number(row.querySelector('.vch-line-tax-rate').value) || 0;
            var gross = Number(amountField.value) || 0;
            row.querySelector('[data-line-total]').textContent = '0.00';
            if (gross <= 0) { return; }
            var lineTaxable = (mode === 'inclusive' && rate > 0) ? Math.round((gross / (1 + rate / 100)) * 100) / 100 : gross;
            taxable += lineTaxable;
            var lineTax = mode === 'none' ? 0 : Math.round(lineTaxable * (rate / 100) * 100) / 100;
            tax += lineTax;
            row.querySelector('[data-line-total]').textContent = window.vchMoney(lineTaxable + lineTax);
        });

        taxable = Math.round(taxable * 100) / 100;
        tax = Math.round(tax * 100) / 100;
        var total = Math.round((taxable + tax) * 100) / 100;

        document.getElementById('vch-value-total').textContent = window.vchMoney(taxable);

        var settleWay = settlementMode();
        lastTotal = total;

        // What the settlement lines have accounted for, and what is still
        // hanging. Shown while it is being typed, because discovering after
        // the fact that eleven rupees are missing means retyping the voucher.
        var settled = 0;
        var settledLines = 0;
        var creditLineNeedsParty = false;
        settlementRows().forEach(function (row) {
            var amountField = row.querySelector('.vch-settle-amount');
            var ledgerField = row.querySelector('.vch-settle-ledger');
            var lineAmount = amountField ? (Number(amountField.value) || 0) : 0;
            if (lineAmount > 0) { settled += lineAmount; settledLines++; }
            if (ledgerField && ledgerField.value === 'party'
                && (!partySelect || !partySelect.value || partySelect.value === '0')) {
                creditLineNeedsParty = true;
            }
        });
        settled = Math.round(settled * 100) / 100;
        var unallocated = Math.round((total - settled) * 100) / 100;

        var settledCell = document.getElementById('vch-settle-total');
        if (settledCell) { settledCell.textContent = window.vchMoney(settled); }

        var settleNote = document.getElementById('vch-settle-note');
        if (settleNote) {
            if (settledLines === 0) {
                settleNote.setAttribute('data-state', 'short');
                settleNote.textContent = 'Nothing allocated yet — ' + window.vchMoney(total) + ' to account for.';
            } else if (Math.abs(unallocated) < 0.005) {
                settleNote.setAttribute('data-state', 'ok');
                settleNote.textContent = 'Allocated in full, across ' + settledLines + ' line(s).';
            } else if (unallocated > 0) {
                settleNote.setAttribute('data-state', 'short');
                settleNote.textContent = window.vchMoney(unallocated) + ' still unallocated — put the rest on credit, or on another mode.';
            } else {
                settleNote.setAttribute('data-state', 'over');
                settleNote.textContent = window.vchMoney(-unallocated) + ' more has been allocated than was billed.';
            }
            if (creditLineNeedsParty) {
                settleNote.setAttribute('data-state', 'short');
                settleNote.textContent += ' One line is on credit, so choose the ' + partyWord + ' who owes it.';
            }
        }

        var target = settleWay === 'cash' ? settlementLedger : partySelect;
        var option = target && target.selectedIndex >= 0 ? target.options[target.selectedIndex] : null;
        var name = option && option.value && option.value !== '0' ? option.textContent.trim() : '—';
        if (settleWay === 'split') {
            name = settledLines > 0 ? 'Split across ' + settledLines + ' line(s)' : '—';
        }

        var taxFields = form.querySelectorAll('[data-tax-field]');
        taxFields.forEach(function (field) { field.hidden = tax <= 0; });

        if (taxLedger) { taxLedger.required = tax > 0; }

        // A split is only complete when every rupee billed has been said to
        // have arrived somewhere. Anything else would post an unbalanced
        // voucher, which is the one thing this screen must never do.
        var ready = settleWay === 'split'
            ? (settledLines > 0 && Math.abs(unallocated) < 0.005 && !creditLineNeedsParty)
            : name !== '—';
        form.setAttribute('data-balanced', total > 0 && ready ? '1' : '0');
    }

    form.querySelectorAll('input[name="settlement_mode"]').forEach(function (radio) {
        radio.addEventListener('change', applySettlement);
    });
    form.addEventListener('vch:change', recalc);
    form.addEventListener('input', recalc);
    form.addEventListener('change', function (event) {
        if (event.target && event.target.classList.contains('vch-item')) {
            applyItem(event.target.closest('tr'));
        }
        if (event.target && event.target.classList.contains('vch-unit')) {
            changeUnit(event.target.closest('tr'));
        }
        if (event.target && event.target.classList.contains('vch-settle-ledger')) {
            syncSettlementRow(event.target.closest('tr'));
        }
        recalc();
    });

    // Whatever is left over, dropped onto the first line still empty. Dividing
    // a day's takings by hand is exactly where the paisa go missing.
    var balanceButton = document.getElementById('vch-settle-balance');
    if (balanceButton) {
        balanceButton.addEventListener('click', function () {
            var rows = settlementRows();
            if (!rows.length) { return; }
            var settled = 0;
            rows.forEach(function (row) {
                var field = row.querySelector('.vch-settle-amount');
                settled += field ? (Number(field.value) || 0) : 0;
            });
            var remainder = Math.round((lastTotal - settled) * 100) / 100;
            if (remainder <= 0) { return; }
            var landing = null;
            rows.forEach(function (row) {
                var field = row.querySelector('.vch-settle-amount');
                if (!landing && field && (Number(field.value) || 0) === 0) { landing = field; }
            });
            if (!landing) { landing = rows[rows.length - 1].querySelector('.vch-settle-amount'); }
            if (!landing) { return; }
            landing.value = window.vchMoney((Number(landing.value) || 0) + remainder);
            recalc();
        });
    }

    form.addEventListener('submit', function (event) {
        if (event.defaultPrevented || (event.submitter && event.submitter.name === 'grid_action')) { return; }
        var goods = document.getElementById('vch-trade-mode').value === 'goods';
        var odd = goods ? Array.prototype.map.call(form.querySelectorAll('[data-rows] tr[data-odd-rate]'), function (row) {
            var select = row.querySelector('.vch-item');
            return select.options[select.selectedIndex].getAttribute('data-name') + ' — ' + row.querySelector('[data-rate-note]').textContent;
        }) : [];
        if (odd.length && !confirm('The rate looks far from usual:\n\n' + odd.join('\n') + '\n\nSave it anyway?')) { event.preventDefault(); }
    });

    applySettlement();
});
</script>
