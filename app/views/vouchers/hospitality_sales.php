<?php
declare(strict_types=1);
require_once __DIR__.'/../../hospitality_sales_posting.php';
require_once __DIR__.'/../../hospitality_sales_workbook.php';
require_hospitality();
require_permission('accounting','create');
require_permission('hospitality','create');
$menuQuery=db()->prepare('SELECT id,name,category,standard_price FROM hospitality_menu_items WHERE company_id=? AND active=1 ORDER BY name');
$menuQuery->execute([$companyId]);
$menu=[];
foreach($menuQuery->fetchAll() as $row) $menu[(int)$row['id']]=$row;
$ledgers=voucher_ledgers_for_role(voucher_ledger_directory($companyId),'settlement');
$input=$_SERVER['REQUEST_METHOD']==='POST' ? $_POST : [];
$error='';
if ($_SERVER['REQUEST_METHOD']==='POST') {
    verify_csrf();
    try {
        $token=(string)($input['entry_token'] ?? '');
        if (!$token || !isset($_SESSION['hospitality_voucher_tokens'][$companyId][$token])) throw new RuntimeException('This entry has already been submitted or expired. Reload the voucher.');
        if ((int)($input['context_fiscal_year_id'] ?? 0)!==$fiscalYearId) throw new RuntimeException('Fiscal year changed. Reload the voucher.');
        if (count((array)($input['menu_id'] ?? []))>100) throw new RuntimeException('Use Sales Upload for more than 100 menu lines.');
        $date=(string)($input['voucher_date'] ?? '');
        $ledgerId=(int)($input['settlement_ledger_id'] ?? 0);
        $settlement=null;
        foreach($ledgers as $ledger) if ((int)$ledger['id']===$ledgerId) $settlement=$ledger;
        if (!$settlement) throw new RuntimeException('Select a settlement account.');
        $templates=hospitality_workbook_template_sheets();
        $items=[$templates[HOSPITALITY_SHEET_ITEMS][0]];
        $totals=['amount'=>0.0,'discount'=>0.0,'taxable'=>0.0,'vat'=>0.0,'total'=>0.0];
        foreach((array)($input['menu_id'] ?? []) as $index=>$menuId) {
            if (!(int)$menuId) continue;
            $item=$menu[(int)$menuId] ?? null;
            if (!$item) throw new RuntimeException('Select an active menu item of this company.');
            $qty=(float)($input['qty'][$index] ?? 0);
            $amount=round((float)($input['amount'][$index] ?? 0),2);
            $discount=round((float)($input['discount'][$index] ?? 0),2);
            $vat=round((float)($input['vat'][$index] ?? 0),2);
            if ($qty<=0 || $amount<=0 || $discount<0 || $discount>$amount || $vat<0) throw new RuntimeException('Check quantity, sales amount, discount and VAT.');
            $taxable=round($amount-$discount,2); $total=round($taxable+$vat,2);
            $items[]=[$date,$item['category'],$item['name'],$qty,$amount,$discount,$taxable,$vat,$total];
            foreach(array_keys($totals) as $key) $totals[$key]+=${$key};
        }
        if (count($items)===1) throw new RuntimeException('Add at least one menu item.');
        $invoiceNo=trim((string)($input['reference_no'] ?? ''));
        if ($invoiceNo==='') throw new RuntimeException('Enter the bill reference.');
        $invoices=[$templates[HOSPITALITY_SHEET_INVOICES][0],[$date,$invoiceNo,'Voucher',$settlement['code'],$totals['amount'],$totals['discount'],$totals['taxable'],$totals['vat'],$totals['total']]];
        // The engine reads numbered rows of text cells, as they come off a sheet.
        $sheetRows=static fn(array $rows): array => array_map(static fn(array $cells,int $i): array => ['n'=>$i+1,'cells'=>array_map(static fn($cell): string => trim((string)$cell),$cells)],$rows,array_keys($rows));
        $parsed=hospitality_workbook_parse_rows($sheetRows($items),$sheetRows($invoices),$companyId,$fiscalYearId,hospitality_settings($companyId));
        // The workbook engine performs the same reconciliation and posting as upload.
        $result=hospitality_post_sales_workbook($companyId,$fiscalYearId,$parsed,'Voucher '.$invoiceNo,$userId,true,true);
        if (empty($result['ok'])) throw new RuntimeException((string)$result['error']);
        unset($_SESSION['hospitality_voucher_tokens'][$companyId][$token]);
        flash('success',!empty($result['needs_approval']) ? 'Sales voucher submitted for approval.' : 'Sales voucher posted.');
        redirect('admin/accounting.php');
    } catch(Throwable $exception) { $error=$exception instanceof PDOException ? 'Could not save the sales voucher.' : $exception->getMessage(); }
}
$token=(string)($input['entry_token'] ?? '');
if (!$token || !isset($_SESSION['hospitality_voucher_tokens'][$companyId][$token])) {
    $token=bin2hex(random_bytes(20));
    $_SESSION['hospitality_voucher_tokens'][$companyId][$token]=time();
    $_SESSION['hospitality_voucher_tokens'][$companyId]=array_slice($_SESSION['hospitality_voucher_tokens'][$companyId],-20,null,true);
}
$pageTitle='New Sales Voucher'; $pageHero=false;
$bodyClass='admin-layout accounting-module-page voucher-entry-page voucher-type-hospitality-sales';
$spec=['key'=>'sales'];
$currency=site_currency_symbol();
$columns=['qty'=>'Quantity','amount'=>'Sales amount','discount'=>'Discount','vat'=>'VAT'];
include __DIR__.'/../partials/admin_header.php';
?>
<nav class="mbw-tabbar" aria-label="Voucher workspace">
    <a class="mbw-tab" href="<?= e(url('admin/accounting.php')) ?>"><?= icon('journal') ?>Voucher Register</a>
    <a class="mbw-tab" href="<?= e(url('admin/hospitality.php?view=menu-items')) ?>"><?= icon('inventory') ?>Menu items</a>
    <a class="mbw-tab" href="<?= e(url('admin/hospitality.php?view=sales-upload')) ?>"><?= icon('upload') ?>Sales upload</a>
</nav>
<?php if($error): ?><div class="notice error"><?= e($error) ?></div><?php endif; ?>
<form method="post" class="voucher-entry-form" id="hospitality-sales-voucher">
    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
    <input type="hidden" name="type" value="sales">
    <input type="hidden" name="entry_token" value="<?= e($token) ?>">
    <input type="hidden" name="context_fiscal_year_id" value="<?= $fiscalYearId ?>">
    <div class="frm-main">
        <section class="mbw-card frm-section vch-head-card">
            <div class="mbw-card-head"><h2><span class="mbw-chip is-square tone-green"><?= icon('coins') ?></span>New Sales Voucher</h2></div>
            <div class="frm-grid vch-header-grid">
                <?php include __DIR__.'/type_strip.php'; ?>
                <label><span>Voucher date <em>*</em></span><input type="date" name="voucher_date" required value="<?= e($input['voucher_date'] ?? date('Y-m-d')) ?>"></label>
                <label><span>Bill reference <em>*</em></span><input name="reference_no" maxlength="100" required value="<?= e($input['reference_no'] ?? '') ?>"></label>
                <label><span>Settlement account <em>*</em></span><select name="settlement_ledger_id" required><option value="">Select account</option><?php foreach($ledgers as $ledger): ?><option value="<?= (int)$ledger['id'] ?>" <?= (int)($input['settlement_ledger_id'] ?? 0)===(int)$ledger['id'] ? 'selected' : '' ?>><?= e($ledger['name'].' · '.$ledger['code']) ?></option><?php endforeach; ?></select></label>
            </div>
        </section>
        <section class="mbw-card frm-section">
            <div class="mbw-card-head"><h2><?= icon('coins') ?>Menu items sold</h2></div>
            <div class="mbw-tablewrap"><table class="frm-entries vch-table">
                <thead><tr><th class="vch-sn">SN</th><th>Menu item <em>*</em></th><th class="is-numeric" style="width:120px">Quantity <em>*</em></th><th class="is-numeric" style="width:170px">Sales excl. VAT <em>*</em></th><th class="is-numeric" style="width:140px">Discount</th><th class="is-numeric" style="width:140px">VAT</th><th class="is-numeric" style="width:130px">Line total</th><th class="vch-act"></th></tr></thead>
                <tbody id="hospitality-voucher-lines">
                <?php for($i=0;$i<min(100,max(3,count((array)($input['menu_id'] ?? []))));$i++): ?><tr>
                    <td class="vch-sn"><?= $i+1 ?></td>
                    <td><select name="menu_id[]" aria-label="Menu item"><option value="">Select menu item</option><?php foreach($menu as $item): ?><option value="<?= (int)$item['id'] ?>" <?= (int)($input['menu_id'][$i] ?? 0)===(int)$item['id'] ? 'selected' : '' ?>><?= e($item['name']) ?></option><?php endforeach; ?></select></td>
                    <?php foreach($columns as $field=>$label): ?><td><input type="number" name="<?= $field ?>[]" step="<?= $field==='qty' ? '0.001' : '0.01' ?>" min="0" value="<?= e((string)($input[$field][$i] ?? '')) ?>" aria-label="<?= e($label) ?>"></td><?php endforeach; ?>
                    <td class="is-numeric" data-line-total>0.00</td>
                    <td class="vch-act"><button type="button" class="frm-del" data-remove-line aria-label="Remove this line"><?= icon('trash') ?></button></td>
                </tr><?php endfor; ?></tbody>
            </table></div>
            <div class="frm-entries-foot">
                <button type="button" class="button soft" id="hospitality-add-line"><?= icon('plus') ?>Add line</button>
                <dl class="vch-totals">
                    <div><dt>Sales less discount</dt><dd data-total="net">0.00</dd></div>
                    <div><dt>VAT</dt><dd data-total="vat">0.00</dd></div>
                    <div class="is-total"><dt>Total (<?= e(trim($currency)) ?>)</dt><dd data-total="all">0.00</dd></div>
                </dl>
            </div>
        </section>
        <div class="frm-footer mbw-card">
            <a class="button secondary" href="<?= e(url('admin/accounting.php')) ?>">Cancel</a>
            <button class="button frm-submit" type="submit"><?= icon('badge-check') ?>Save sales voucher</button>
        </div>
    </div>
</form>
<script>
(function () {
    var form = document.getElementById('hospitality-sales-voucher');
    var body = document.getElementById('hospitality-voucher-lines');
    // Kept aside untouched, so an added line never copies a search box that
    // has already been attached to the line above it.
    var blank = body.rows[0].cloneNode(true);
    blank.querySelectorAll('input,select').forEach(function (field) { field.value = ''; });
    blank.querySelectorAll('option[selected]').forEach(function (option) { option.removeAttribute('selected'); });

    function money(value) { return value.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }
    function refresh() {
        var net = 0, vat = 0;
        Array.prototype.forEach.call(body.rows, function (row, index) {
            function read(name) { return parseFloat(row.querySelector('[name="' + name + '[]"]').value) || 0; }
            var lineNet = read('amount') - read('discount');
            var lineVat = read('vat');
            row.querySelector('.vch-sn').textContent = index + 1;
            row.querySelector('[data-line-total]').textContent = money(lineNet + lineVat);
            row.querySelector('[data-remove-line]').disabled = body.rows.length === 1;
            net += lineNet; vat += lineVat;
        });
        form.querySelector('[data-total="net"]').textContent = money(net);
        form.querySelector('[data-total="vat"]').textContent = money(vat);
        form.querySelector('[data-total="all"]').textContent = money(net + vat);
    }
    document.getElementById('hospitality-add-line').addEventListener('click', function () {
        if (body.rows.length >= 100) { return; }
        body.appendChild(blank.cloneNode(true));
        refresh();
    });
    body.addEventListener('click', function (event) {
        var button = event.target.closest('[data-remove-line]');
        if (button && body.rows.length > 1) { button.closest('tr').remove(); refresh(); }
    });
    body.addEventListener('input', refresh);
    refresh();
})();
</script>
<?php include __DIR__.'/../partials/admin_footer.php'; ?>
