<?php
declare(strict_types=1);

/**
 * The Bills window: which bills this voucher brings in, or which it settles.
 *
 * Purchases, sales and journals that raise a party's balance carry bills - a
 * number, a due date and an amount, as many as the voucher covers. Payments,
 * receipts and returns settle them: tick the unpaid bills, several at once,
 * in full or in part, and leave the rest on account.
 *
 * Expects $billAccounts, $billPositions, $spec, $editVoucher, $retry, $type.
 */
if ($billAccounts === [] || (string) $spec['layout'] === 'transfer') {
    return;
}
$savedBills = json_decode((string) ($editVoucher['bill_details_json'] ?? '{}'), true) ?: [];
if (is_array($retry) && (string) ($retry['type'] ?? '') === $type) {
    $savedBills = (array) ($retry['input']['bill_details'] ?? []);
}
$billData = [];
foreach ($billAccounts as $billAccountId => $billAccount) {
    $position = $billPositions[$billAccountId] ?? ['bills' => [], 'advance' => 0.0];
    $open = [];
    foreach ($position['bills'] as $bill) {
        $room = round($bill['amount'] - $bill['paid'], 2);
        if ($room > 0.005) {
            $open[] = ['key' => $bill['key'], 'no' => $bill['bill_no'], 'date' => app_date_short($bill['date']), 'due' => app_date_short($bill['due_date']),
                'late' => $bill['due_date'] !== '' && $bill['due_date'] < date('Y-m-d'), 'room' => $room, 'left' => $bill['left']];
        }
    }
    $billData[$billAccountId] = ['name' => (string) $billAccount['name'], 'sign' => voucher_bill_sign($billAccount),
        'required' => !empty($billAccount['maintain_bill_by_bill']), 'open' => $open, 'advance' => $position['advance']];
}
$billFlags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE;
?>
<dialog id="voucher-bill-dialog" class="vch-bill-dialog" aria-labelledby="voucher-bill-title">
    <form id="voucher-bill-editor" novalidate>
        <h2 id="voucher-bill-title">Bills</h2>
        <label class="no-search">Account
            <select id="voucher-bill-account">
                <?php foreach ($billAccounts as $billAccount): ?>
                    <option value="<?= (int) $billAccount['id'] ?>"><?= e((string) $billAccount['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <p class="vch-bill-sum" id="voucher-bill-sum" aria-live="polite"></p>

        <section id="voucher-bill-settle" hidden>
            <h3>Unpaid bills <small>Tick every bill this voucher settles</small></h3>
            <div class="vch-bill-wrap">
                <table class="vch-bill-table">
                    <thead><tr><th><span class="sr-only">Settle</span></th><th>Bill number</th><th>Bill date</th><th>Due date</th><th class="is-numeric">Unpaid</th><th class="is-numeric">Settle now</th></tr></thead>
                    <tbody id="voucher-bill-open"></tbody>
                </table>
            </div>
            <button type="button" class="vch-bill-more" id="voucher-bill-more" hidden></button>
            <label class="vch-bill-account">On account (no bill)
                <input id="voucher-bill-onaccount" type="number" class="frm-num" min="0" step="0.01">
            </label>
        </section>

        <section id="voucher-bill-raise" hidden>
            <h3>Bills on this voucher <small>Add a line for each bill</small></h3>
            <div class="vch-bill-wrap">
                <table class="vch-bill-table">
                    <thead><tr><th>Bill number</th><th>Due date</th><th class="is-numeric">Amount</th><th><span class="sr-only">Remove</span></th></tr></thead>
                    <tbody id="voucher-bill-new"></tbody>
                </table>
            </div>
            <button type="button" class="button soft" id="voucher-bill-add"><?= icon('plus') ?>Add another bill</button>
        </section>

        <p class="vch-bill-error" id="voucher-bill-error" role="alert" hidden></p>
        <div class="vch-bill-actions">
            <button type="button" class="button secondary" id="voucher-bill-fix" hidden></button>
            <button type="button" class="button secondary" id="voucher-bill-cancel">Cancel</button>
            <button type="submit" class="button" id="voucher-bill-save"><?= icon('check') ?>Save bills</button>
        </div>
    </form>
</dialog>
<script>
document.addEventListener('DOMContentLoaded', function () {
    'use strict';
    var form = document.getElementById('voucher-form');
    var dialog = document.getElementById('voucher-bill-dialog');
    var accounts = <?= json_encode((object) $billData, $billFlags) ?>;
    var saved = <?= json_encode((object) $savedBills, $billFlags) ?>;
    var layout = <?= json_encode((string) $spec['layout']) ?>;
    var type = <?= json_encode((string) $spec['key']) ?>;
    // The side this voucher's party lines fall on; a journal decides line by line.
    var side = <?= json_encode((string) ($spec['layout'] === 'tender' ? ($spec['bank_side'] === 'debit' ? 'credit' : 'debit') : ($spec['party_side'] ?? ''))) ?>;
    var account = document.getElementById('voucher-bill-account');
    var openBody = document.getElementById('voucher-bill-open');
    var newBody = document.getElementById('voucher-bill-new');
    var onAccount = document.getElementById('voucher-bill-onaccount');
    var errorBox = document.getElementById('voucher-bill-error');
    var fix = document.getElementById('voucher-bill-fix');
    var more = document.getElementById('voucher-bill-more');
    var returnFocus, showCovered = false;

    var hidden = document.createElement('div');
    hidden.hidden = true;
    form.appendChild(hidden);

    function round(value) { return Math.round((Number(value) || 0) * 100) / 100; }
    function rowsOf(id) { return (saved[id] && Array.isArray(saved[id].rows)) ? saved[id].rows : (saved[id] && saved[id].rows ? Object.values(saved[id].rows) : []); }
    function headerValue(name) { var field = form.querySelector('[name="' + name + '"]'); return field ? field.value.trim() : ''; }

    /** This voucher's debit less credit on one account, as typed so far. */
    function netOf(id) {
        var net = 0;
        if (layout === 'journal') {
            form.querySelectorAll('.vch-journal-ledger').forEach(function (select) {
                if (select.value !== id) { return; }
                var row = select.closest('tr');
                net += round(row.querySelector('.vch-dr').value) - round(row.querySelector('.vch-cr').value);
            });
        } else if (layout === 'tender') {
            form.querySelectorAll('.vch-line-ledger').forEach(function (select) {
                if (select.value === id) { net += (side === 'debit' ? 1 : -1) * round(select.closest('tr').querySelector('.vch-amount').value); }
            });
        } else {
            var party = document.getElementById('vch-party');
            var partyLedger = party && party.selectedOptions[0] ? (party.selectedOptions[0].dataset.ledger || '') : '';
            var mode = headerValue('settlement_mode');
            var total = 0;
            if (mode === 'split') {
                form.querySelectorAll('.vch-settle-ledger').forEach(function (select) {
                    if (select.value === id || (select.value === 'party' && partyLedger === id)) { total += round(select.closest('tr').querySelector('.vch-settle-amount').value); }
                });
            } else if (mode !== 'cash' && partyLedger === id) {
                total = round((document.getElementById('vch-grand-total') || {}).textContent.replace(/,/g, ''));
            }
            net = (side === 'debit' ? 1 : -1) * total;
        }
        return round(net);
    }
    /** Does this voucher raise bills on the account, or settle them? '' while a journal line has no amount. */
    function kindOf(id) {
        var net = layout === 'journal' ? netOf(id) : (side === 'debit' ? 1 : -1);
        if (!net) { return ''; }
        return net * accounts[id].sign > 0 ? 'raise' : 'settle';
    }
    function rowSum(rows) { return round(rows.reduce(function (sum, row) { return sum + round(row.amount); }, 0)); }
    function rowsFor(id, kind) {
        return rowsOf(id).filter(function (row) { return kind === 'raise' ? row.type === 'new' : row.type !== 'new'; });
    }
    /** What is still wrong with an account's bills, or '' when the voucher may be saved. */
    function problem(id) {
        var need = Math.abs(netOf(id));
        if (!need) { return ''; }
        var kind = kindOf(id), rows = rowsFor(id, kind);
        if (rows.length === 0) {
            if (!accounts[id].required) { return ''; }
            if (kind === 'raise') {
                return type === 'journal' || (type === 'purchase' && !headerValue('reference_no')) ? 'Enter the bill number.' : '';
            }
            var unpaid = accounts[id].open.some(function (bill) { return bill.left > 0.005; });
            return unpaid && (layout === 'tender' || layout === 'journal') ? 'Tick the bills this voucher settles, or put the amount on account.' : '';
        }
        if (kind === 'raise' && rows.length === 1) { return ''; } // One bill is always the whole amount.
        return Math.abs(rowSum(rows) - need) > 0.005
            ? 'The bills come to ' + window.vchShow(rowSum(rows)) + ' but the voucher has ' + window.vchShow(need) + '.' : '';
    }

    function writeHidden() {
        hidden.replaceChildren();
        Object.keys(accounts).forEach(function (id) {
            var kind = kindOf(id), rows = kind ? rowsFor(id, kind) : [];
            rows.forEach(function (row, index) {
                ['type', 'key', 'bill_no', 'due_date', 'amount'].forEach(function (key) {
                    var value = row[key] === undefined || row[key] === null ? '' : row[key];
                    if (key === 'amount' && kind === 'raise' && rows.length === 1) { value = ''; }
                    var input = document.createElement('input');
                    input.type = 'hidden';
                    input.name = 'bill_details[' + id + '][rows][' + index + '][' + key + ']';
                    input.value = value;
                    hidden.appendChild(input);
                });
            });
        });
    }
    function summarise() {
        var parts = [], numbers = [];
        Object.keys(accounts).forEach(function (id) {
            var kind = kindOf(id);
            if (!kind || !netOf(id)) { return; }
            rowsFor(id, kind).forEach(function (row) {
                if (row.type === 'account') { parts.push('On account ' + window.vchShow(row.amount)); return; }
                numbers.push(row.bill_no);
                parts.push((row.bill_no || 'Bill') + ' ' + window.vchShow(kind === 'raise' && rowsFor(id, kind).length === 1 ? Math.abs(netOf(id)) : row.amount));
            });
        });
        document.querySelectorAll('[data-bill-summary]').forEach(function (node) {
            node.textContent = parts.length > 3 ? numbers.length + ' bills: ' + parts.slice(0, 3).join(', ') + '…' : (parts.join(', ') || node.dataset.billSummary);
            node.title = parts.join(', ');
        });
        // The voucher list and the printed voucher show which bills were settled.
        var reference = document.getElementById('vch-bill-reference');
        if (reference && parts.length > 0) {
            var text = numbers.join(', ');
            reference.value = text.length > 120 ? text.slice(0, 117) + '...' : text;
        }
    }

    function numberInput(value, label) {
        var input = document.createElement('input');
        input.type = 'number'; input.min = '0'; input.step = '0.01'; input.className = 'frm-num';
        input.value = value ? round(value).toFixed(2) : '';
        input.setAttribute('aria-label', label);
        return input;
    }
    function cell(row, content, numeric) {
        var td = row.insertCell();
        if (numeric) { td.className = 'is-numeric'; }
        if (content instanceof Node) { td.appendChild(content); } else { td.textContent = content; }
        return td;
    }
    function chosenSum() {
        var total = 0;
        if (kindOf(account.value) === 'raise') {
            newBody.querySelectorAll('.frm-num').forEach(function (input) { total += round(input.value); });
        } else {
            openBody.querySelectorAll('.frm-num').forEach(function (input) { total += round(input.value); });
            total += round(onAccount.value);
        }
        return round(total);
    }
    function refresh() {
        var id = account.value, need = Math.abs(netOf(id)), sum = chosenSum(), kind = kindOf(id);
        var text = need ? 'On this voucher: ' + window.vchShow(need) + '  ·  Bills: ' + window.vchShow(sum) : (sum ? 'Bills: ' + window.vchShow(sum) : '');
        var gap = round(need - sum);
        if (need && gap > 0) { text += '  ·  Still to place: ' + window.vchShow(gap); }
        if (need && gap < 0) { text += '  ·  Too much by: ' + window.vchShow(-gap); }
        if (kind === 'settle' && accounts[id].advance > 0.005) { text += '  ·  Advance already held: ' + window.vchShow(accounts[id].advance); }
        document.getElementById('voucher-bill-sum').textContent = text;
        errorBox.hidden = true;
        fix.hidden = true;
        if (kind === 'settle' && need && gap > 0 && sum > 0) {
            fix.hidden = false; fix.textContent = 'Put ' + window.vchShow(gap) + ' on account'; fix.dataset.fix = 'account';
        } else if (kind === 'settle' && need && gap < 0 && layout === 'tender' && linesOf(id).length === 1) {
            fix.hidden = false; fix.textContent = 'Change voucher amount to ' + window.vchShow(sum); fix.dataset.fix = 'amount';
        }
    }
    function linesOf(id) {
        return Array.from(form.querySelectorAll('.vch-line-ledger')).filter(function (select) { return select.value === id; });
    }
    /** Payment and receipt only: the bills decide the figure on the voucher. */
    function setVoucherAmount(id, amount) {
        var lines = linesOf(id);
        if (lines.length === 0) {
            var empty = Array.from(form.querySelectorAll('.vch-line-ledger')).find(function (select) { return select.value === ''; });
            if (!empty) {
                var grid = form.querySelector('#vch-lines-table').closest('[data-grid]');
                empty = window.vchAddRow(grid, null).querySelector('.vch-line-ledger');
            }
            empty.value = id;
            empty.dispatchEvent(new Event('change', { bubbles: true }));
            lines = [empty];
        }
        var field = lines[0].closest('tr').querySelector('.vch-amount');
        var bank = form.querySelectorAll('input[name="tender_amount[]"]');
        var before = 0;
        form.querySelectorAll('input[name="line_amount[]"]').forEach(function (input) { before += round(input.value); });
        field.value = round(amount).toFixed(2);
        var after = 0;
        form.querySelectorAll('input[name="line_amount[]"]').forEach(function (input) { after += round(input.value); });
        // One bank line that was empty, or matched before, keeps matching.
        if (bank.length === 1 && (round(bank[0].value) === 0 || round(bank[0].value) === round(before))) { bank[0].value = round(after).toFixed(2); }
        field.dispatchEvent(new Event('input', { bubbles: true }));
    }

    function drawOpen(id) {
        var rows = rowsFor(id, 'settle'), chosen = {};
        rows.forEach(function (row) { if (row.type === 'against') { chosen[row.key] = row.amount; } });
        openBody.replaceChildren();
        var covered = 0;
        accounts[id].open.forEach(function (bill) {
            var isCovered = bill.left <= 0.005 && chosen[bill.key] === undefined;
            if (isCovered) { covered++; if (!showCovered) { return; } }
            var row = openBody.insertRow();
            row.dataset.key = bill.key; row.dataset.no = bill.no;
            var tick = document.createElement('input');
            tick.type = 'checkbox'; tick.checked = chosen[bill.key] !== undefined;
            tick.setAttribute('aria-label', 'Settle bill ' + bill.no);
            cell(row, tick); cell(row, bill.no); cell(row, bill.date || '–');
            var due = cell(row, bill.due || '–');
            if (bill.late) { due.className = 'is-late'; due.title = 'Past its due date'; }
            var most = isCovered ? bill.room : Math.max(bill.left, round(chosen[bill.key]));
            cell(row, window.vchShow(most), true);
            var amount = numberInput(chosen[bill.key], 'Amount to settle on bill ' + bill.no);
            cell(row, amount, true);
            tick.addEventListener('change', function () {
                if (tick.checked && !round(amount.value)) {
                    var need = Math.abs(netOf(id)), rest = round(need - chosenSum());
                    amount.value = (need && rest > 0 ? Math.min(most, rest) : most).toFixed(2);
                } else if (!tick.checked) { amount.value = ''; }
                refresh();
            });
            amount.addEventListener('input', function () { tick.checked = round(amount.value) > 0; refresh(); });
        });
        if (openBody.rows.length === 0) {
            var none = openBody.insertRow().insertCell();
            none.colSpan = 6; none.textContent = 'No unpaid bills on this account. The amount will be kept on account.';
        }
        more.hidden = covered === 0 || showCovered;
        more.textContent = covered + (covered === 1 ? ' older bill is' : ' older bills are') + ' already covered by payments that named no bill. Show';
        var account = rows.find(function (row) { return row.type === 'account'; });
        onAccount.value = account ? round(account.amount).toFixed(2) : '';
    }
    function addNew(bill) {
        var row = newBody.insertRow();
        var no = document.createElement('input');
        no.type = 'text'; no.maxLength = 120; no.autocomplete = 'off'; no.value = bill.bill_no || ''; no.dataset.part = 'bill_no';
        no.setAttribute('aria-label', 'Bill number');
        var due = document.createElement('input');
        due.type = 'date'; due.value = bill.due_date || headerValue('due_date') || headerValue('voucher_date'); due.dataset.part = 'due_date';
        due.setAttribute('aria-label', 'Due date');
        cell(row, no).dataset.name = 'Bill number'; cell(row, due).dataset.name = 'Due date'; cell(row, numberInput(bill.amount, 'Bill amount'), true).dataset.name = 'Amount';
        if (window.mbwDateField) { window.mbwDateField(due); }
        row.querySelector('.frm-num').addEventListener('input', refresh);
        var remove = document.createElement('button');
        remove.type = 'button'; remove.className = 'frm-del'; remove.setAttribute('aria-label', 'Remove this bill');
        remove.innerHTML = <?= json_encode(icon('trash'), $billFlags) ?>;
        remove.addEventListener('click', function () { if (newBody.rows.length > 1) { row.remove(); refresh(); } });
        cell(row, remove);
        return no;
    }
    function load() {
        var id = account.value, kind = kindOf(id);
        showCovered = false;
        document.getElementById('voucher-bill-settle').hidden = kind !== 'settle';
        document.getElementById('voucher-bill-raise').hidden = kind !== 'raise';
        document.getElementById('voucher-bill-save').disabled = !kind;
        newBody.replaceChildren(); openBody.replaceChildren(); onAccount.value = '';
        if (kind === 'settle') { drawOpen(id); }
        if (kind === 'raise') {
            var rows = rowsFor(id, 'raise'), need = Math.abs(netOf(id));
            if (rows.length === 0) { rows = [{ bill_no: type === 'sales' ? '' : headerValue('reference_no'), due_date: (saved[id] || {}).due_date, amount: need }]; }
            if (rows.length === 1 && need) { rows = [Object.assign({}, rows[0], { amount: need })]; }
            rows.forEach(addNew);
        }
        refresh();
        if (!kind) { document.getElementById('voucher-bill-sum').textContent = 'Enter this account and its amount on the voucher first, then choose its bills.'; }
    }
    function open(id, source, message) {
        returnFocus = source || document.activeElement;
        if (!id) {
            // Whichever bill account is already on the voucher, else one with something to settle.
            var ids = Object.keys(accounts);
            id = ids.find(function (key) { return problem(key); }) || ids.find(function (key) { return netOf(key) !== 0; })
                || (layout === 'tender' && ids.find(function (key) { return linesOf(key).length > 0; }))
                || (layout === 'tender' && ids.find(function (key) { return kindOf(key) === 'settle' && accounts[key].open.some(function (bill) { return bill.left > 0.005; }); })) || ids[0];
        }
        account.value = id;
        load();
        if (!dialog.open) { dialog.showModal(); }
        if (message) { errorBox.textContent = message; errorBox.hidden = false; }
        var first = dialog.querySelector('#voucher-bill-raise:not([hidden]) input, #voucher-bill-settle:not([hidden]) input');
        // After the Tab that opened the window has moved on, or it would carry the cursor past the first box.
        if (first) { setTimeout(function () { if (dialog.open) { first.focus(); } }, 0); }
    }

    function fail(message) { errorBox.textContent = message; errorBox.hidden = false; }
    document.getElementById('voucher-bill-editor').addEventListener('submit', function (event) {
        event.preventDefault();
        event.stopPropagation();
        var id = account.value, kind = kindOf(id), need = Math.abs(netOf(id)), rows = [], sum = chosenSum();
        if (!kind) { return; }
        if (kind === 'raise') {
            var seen = {}, bad = '';
            Array.from(newBody.rows).forEach(function (row) {
                var no = row.querySelector('[data-part="bill_no"]').value.trim(), amount = round(row.querySelector('.frm-num').value);
                if (!no && !(type === 'sales' && newBody.rows.length === 1)) { bad = bad || 'Enter the bill number.'; }
                if (!amount && newBody.rows.length > 1) { bad = bad || 'Enter an amount for every bill.'; }
                if (no && seen[no.toLowerCase()]) { bad = bad || 'Bill ' + no + ' is entered twice.'; }
                seen[no.toLowerCase()] = true;
                rows.push({ type: 'new', bill_no: no, due_date: row.querySelector('[data-part="due_date"]').value, amount: amount });
            });
            if (bad) { fail(bad); return; }
            if (need && rows.length > 1 && Math.abs(sum - need) > 0.005) { fail('The bills come to ' + window.vchShow(sum) + ' but the voucher has ' + window.vchShow(need) + '.'); return; }
            if (need && rows.length === 1 && sum && Math.abs(sum - need) > 0.005) { fail('This bill is ' + window.vchShow(sum) + ' but the voucher has ' + window.vchShow(need) + '. Add the other bills, or correct the amount.'); return; }
        } else {
            var over = '';
            Array.from(openBody.rows).forEach(function (row) {
                var field = row.querySelector('.frm-num'), amount = field ? round(field.value) : 0;
                if (!amount) { return; }
                var bill = accounts[id].open.find(function (item) { return item.key === row.dataset.key; });
                if (amount - bill.room > 0.005) { over = over || 'Only ' + window.vchShow(bill.room) + ' is unpaid on bill ' + bill.no + '.'; }
                rows.push({ type: 'against', key: bill.key, bill_no: bill.no, amount: amount });
            });
            if (over) { fail(over); return; }
            if (round(onAccount.value) > 0) { rows.push({ type: 'account', amount: round(onAccount.value) }); }
            if (rows.length === 0 && accounts[id].open.some(function (bill) { return bill.left > 0.005; })) { fail('Tick at least one bill, or type the amount on account.'); return; }
            if (need && rows.length > 0 && Math.abs(sum - need) > 0.005) { fail(sum < need ? window.vchShow(need - sum) + ' is not placed yet. Tick another bill, or put it on account.' : 'The bills are ' + window.vchShow(sum - need) + ' more than the voucher.'); return; }
        }
        saved[id] = { rows: rows };
        if (layout === 'tender' && !need && sum) { setVoucherAmount(id, sum); }
        summarise();
        dialog.close();
    });
    fix.addEventListener('click', function () {
        var id = account.value;
        if (fix.dataset.fix === 'account') {
            onAccount.value = round(round(onAccount.value) + Math.abs(netOf(id)) - chosenSum()).toFixed(2);
        } else { setVoucherAmount(id, chosenSum()); }
        refresh();
    });
    more.addEventListener('click', function () { showCovered = true; drawOpen(account.value); refresh(); });
    onAccount.addEventListener('input', refresh);
    document.getElementById('voucher-bill-add').addEventListener('click', function () {
        var need = Math.abs(netOf(account.value));
        addNew({ amount: need ? Math.max(0, round(need - chosenSum())) : 0 }).focus();
        refresh();
    });
    account.addEventListener('change', load);
    document.getElementById('voucher-bill-cancel').addEventListener('click', function () { dialog.close(); });
    dialog.addEventListener('close', function () { if (returnFocus && returnFocus.isConnected) { returnFocus.focus(); } });

    var manage = document.createElement('button');
    manage.type = 'button';
    manage.className = 'button secondary';
    manage.textContent = 'Bills';
    manage.addEventListener('click', function () { open(null, manage); });
    form.querySelector('.vch-footer-extra').appendChild(manage);
    document.querySelectorAll('[data-bill-open]').forEach(function (button) {
        button.addEventListener('click', function () { open(null, button); });
    });

    form.addEventListener('change', function (event) {
        var field = event.target, row = field.closest ? field.closest('tr') : null;
        if (event.isTrusted === false && !field.classList.contains('vch-ledger')) { return; }
        if (dialog.open) { return; }
        // Paying or receiving: choosing the party offers its unpaid bills.
        if (layout === 'tender' && field.classList.contains('vch-line-ledger') && accounts[field.value] && rowsOf(field.value).length === 0
            && kindOf(field.value) === 'settle' && accounts[field.value].open.some(function (bill) { return bill.left > 0.005; })) {
            open(field.value, field);
            return;
        }
        // A journal knows only once the line has both its account and its amount.
        if (layout === 'journal' && row && field.matches('.vch-journal-ledger, .vch-dr, .vch-cr')) {
            var id = (row.querySelector('.vch-journal-ledger') || {}).value;
            if (accounts[id] && accounts[id].required && problem(id)) { open(id, field); }
        }
    });
    form.addEventListener('vch:change', summarise);
    // Saving must not bypass the bills. One kept as unapproved may still be unfinished.
    form.addEventListener('submit', function (event) {
        if (event.submitter && ['import_purchase_lines', 'prepare_asset_journal', 'remove_asset_journal'].includes(event.submitter.value)) { writeHidden(); return; }
        summarise();
        writeHidden();
        if ((document.getElementById('frm-save-mode') || {}).value === 'draft') { return; }
        var id = Object.keys(accounts).find(problem);
        if (id) {
            event.preventDefault();
            open(id, event.submitter, problem(id));
        }
    });
    summarise();
});
</script>
