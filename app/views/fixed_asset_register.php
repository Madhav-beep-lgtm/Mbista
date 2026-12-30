<?php
declare(strict_types=1);

/**
 * Fixed assets: the register, one asset, "New asset", and the asset accounts
 * whose money is not in the register yet. Included by admin/fixed-assets.php,
 * which handles every form on this page.
 */
require_permission('accounting','view');
if(!company_module_enabled('fixed_assets',$companyId)) deny_access('Fixed Assets is not active for this company.');
$fabCanAdd=user_can_do('accounting','create');
$fabUrl=static fn(array $query=[]): string=>url('admin/fixed-assets.php'.($query?'?'.http_build_query($query):''));
$fabMoney=static fn(float $n): string=>number_format($n,2);
$fabYear=[(string)($fiscalYear['start_date'] ?? ''),(string)($fiscalYear['end_date'] ?? '')];
$fabBooks=fab_compare($companyId,...$fabYear);
$fabMode=in_array($faRequestedView,['new','books'],true)?$faRequestedView:'list';
$fabInput=(array)($_SESSION['fab_input'] ?? []);unset($_SESSION['fab_input']);
$selected=null;$events=[];$schedule=[];$assets=[];$total=0;

if($fabMode==='list' && (!empty($_GET['asset_id']) || !empty($_GET['view']))) {
    $q=db()->prepare('SELECT * FROM fixed_assets WHERE company_id=? AND id=?');$q->execute([$companyId,(int)($_GET['asset_id'] ?? $_GET['view'])]);$selected=$q->fetch(PDO::FETCH_ASSOC);
    if(!$selected) deny_access('Asset not found.');
    $fabMode='asset';
    $q=db()->prepare("SELECT v.id,v.voucher_no,v.voucher_date,v.status,j.payload FROM fixed_asset_journals j JOIN vouchers v ON v.id=j.voucher_id WHERE j.company_id=? AND ".faj_asset_filter('j.payload')." ORDER BY v.voucher_date DESC,v.id DESC LIMIT 100");$q->execute([$companyId,(string)$selected['id'],(int)$selected['id']]);$events=$q->fetchAll(PDO::FETCH_ASSOC);
    foreach($events as &$event) foreach(faj_events(json_decode($event['payload'],true)) as $detail) if((int)$detail['asset_id']===(int)$selected['id']) $event['payload']=json_encode($detail);
    unset($event);
    $q=db()->prepare('SELECT * FROM asset_depreciation_schedule WHERE company_id=? AND asset_id=? ORDER BY period_date DESC LIMIT 100');$q->execute([$companyId,$selected['id']]);$schedule=$q->fetchAll(PDO::FETCH_ASSOC);
}
$search=trim((string)($_GET['q'] ?? ''));$page=1;$offset=0;
if($fabMode==='list') {
    $params=[$companyId];$where='company_id=?';
    if($search!==''){$where.=' AND (name LIKE ? OR asset_code LIKE ?)';$params[]='%'.$search.'%';$params[]='%'.$search.'%';}
    $q=db()->prepare('SELECT COUNT(*) FROM fixed_assets WHERE '.$where);$q->execute($params);$total=(int)$q->fetchColumn();
    $page=max(1,min((int)($_GET['page'] ?? 1),max(1,(int)ceil($total/50))));$offset=($page-1)*50;
    $q=db()->prepare('SELECT * FROM fixed_assets WHERE '.$where.' ORDER BY asset_code,id LIMIT 50 OFFSET '.$offset);$q->execute($params);$assets=$q->fetchAll(PDO::FETCH_ASSOC);
}
$q=db()->prepare("SELECT COUNT(*),COALESCE(SUM(cost+directly_attributable_cost+restoration_provision),0),COALESCE(SUM(accumulated_depreciation+accumulated_impairment),0),COALESCE(SUM(carrying_amount),0) FROM fixed_assets WHERE company_id=? AND status<>'disposed'");$q->execute([$companyId]);
[$fabCount,$fabCost,$fabUsed,$fabCarrying]=$q->fetch(PDO::FETCH_NUM);

$fabNeedLedgers=in_array($fabMode,['new','books'],true);
$fabLedgers=[];$fabParties=[];
if($fabNeedLedgers) {
    $q=db()->prepare("SELECT id,code,name,type,group_id FROM ledgers WHERE company_id=? AND status='active' ORDER BY name");$q->execute([$companyId]);$fabLedgers=$q->fetchAll(PDO::FETCH_ASSOC);
    if($fabMode==='new' && table_exists('accounting_parties')) {
        $q=db()->prepare("SELECT id,name FROM accounting_parties WHERE company_id=? AND status='active' ORDER BY name");$q->execute([$companyId]);$fabParties=$q->fetchAll(PDO::FETCH_ASSOC);
    }
}
$fabPicked=$fabMode==='books'?($fabBooks['rows'][(int)($_GET['ledger'] ?? 0)] ?? null):null;
$fabIn=static fn(string $key,string $default=''): string=>is_scalar($fabInput[$key] ?? null)?(string)$fabInput[$key]:$default;
$fabStatus=static fn(string $status): string=>'<span class="tk-pill is-'.(['active'=>'green','fully_depreciated'=>'blue','held_for_sale'=>'amber','disposed'=>'gray'][$status] ?? 'gray').'">'.e(ucfirst(str_replace('_',' ',$status))).'</span>';
// The depreciation half is the same in both forms.
$fabDepreciation=static function() use($fabIn,$fabLedgers,$companyId): void {
    $method=$fabIn('method','straight_line'); ?>
    <fieldset class="tk-choice is-wide"><legend>How it loses value</legend>
        <label class="is-blue"><input type="radio" name="method" value="straight_line" <?= $method!=='diminishing_balance'?'checked':'' ?>><span>Same amount every year</span></label>
        <label class="is-violet"><input type="radio" name="method" value="diminishing_balance" <?= $method==='diminishing_balance'?'checked':'' ?>><span>A % of the remaining value</span></label>
    </fieldset>
    <label data-fab="straight_line">Years of use<input type="number" name="life_years" min="1" max="100" step="0.5" value="<?= e($fabIn('life_years','5')) ?>"></label>
    <label data-fab="diminishing_balance">Yearly rate %<input type="number" name="rate" min="0.001" max="100" step="0.001" value="<?= e($fabIn('rate','25')) ?>"></label>
    <label>Scrap value at the end<input type="number" name="residual" min="0" step="0.01" value="<?= e($fabIn('residual','0')) ?>"></label>
    <?php foreach([['accumulated_ledger','accumulated_depreciation','Accumulated depreciation account','asset'],['expense_ledger','depreciation_expense','Depreciation expense account','expense']] as [$field,$purpose,$label,$type]): $default=fab_default_ledger($companyId,$purpose); ?>
    <label><?= e($label) ?><select name="<?= $field ?>"><?php if(!$default): ?><option value="0">Create it for me</option><?php endif; ?>
        <?php foreach($fabLedgers as $ledger): if($ledger['type']!==$type) continue; ?><option value="<?= (int)$ledger['id'] ?>" <?= (int)$fabIn($field,(string)$default)===(int)$ledger['id']?'selected':'' ?>><?= e($ledger['name'].' ('.$ledger['code'].')') ?></option><?php endforeach; ?>
    </select></label>
    <?php endforeach;
};
$pageTitle=$fabMode==='asset'?(string)$selected['name']:['new'=>'New Asset','books'=>'Assets Missing from the Register'][$fabMode] ?? 'Fixed Assets';
$pageHero=false;$bodyClass='admin-layout accounting-module-page';
$pageHeadActions=$fabCanAdd&&$fabMode!=='new'?'<a class="button" href="'.e($fabUrl(['view'=>'new'])).'">'.icon('plus').'New asset</a>':'';
include __DIR__.'/partials/admin_header.php';
?>
<div class="tk-page">
<nav class="page-tabs" aria-label="Fixed assets">
    <a class="<?= $fabMode==='list'?'is-active':'' ?>" href="<?= e($fabUrl()) ?>"><?= icon('layers') ?>Register</a>
    <a class="<?= $fabMode==='books'?'is-active':'' ?>" href="<?= e($fabUrl(['view'=>'books'])) ?>"><?= icon('reconcile') ?>Books and register<?php if($fabBooks['missing_count']): ?> <b class="tk-count"><?= $fabBooks['missing_count'] ?></b><?php endif; ?></a>
    <a href="<?= e($fabUrl(['legacy'=>1])) ?>#depreciation"><?= icon('trend-down') ?>Depreciation</a>
    <a href="<?= e($fabUrl(['view'=>'revaluation'])) ?>"><?= icon('trend-up') ?>Revaluation</a>
    <a href="<?= e($fabUrl(['view'=>'categories'])) ?>"><?= icon('tag') ?>Categories</a>
</nav>

<?php if($fabMode!=='new' && $fabMode!=='asset'): ?>
<section class="tk-kpis">
    <div class="tk-kpi is-blue"><?= icon('box') ?><span>Assets held</span><b><?= (int)$fabCount ?></b></div>
    <div class="tk-kpi is-green"><?= icon('wallet') ?><span>Cost in the register</span><b><?= e($fabMoney((float)$fabCost)) ?></b></div>
    <div class="tk-kpi is-amber"><?= icon('trend-down') ?><span>Depreciation so far</span><b><?= e($fabMoney((float)$fabUsed)) ?></b></div>
    <div class="tk-kpi is-violet"><?= icon('coins') ?><span>Value today</span><b><?= e($fabMoney((float)$fabCarrying)) ?></b></div>
</section>
<?php endif; ?>

<?php if($fabMode==='list'): ?>
<?php if($fabBooks['missing_count']): ?>
<section class="tk-alert"><?= icon('reconcile') ?><div><b><?= e($fabMoney($fabBooks['missing'])) ?> is in your books but not in this register.</b><span>It is in <?= $fabBooks['missing_count'] ?> fixed asset <?= $fabBooks['missing_count']===1?'account':'accounts' ?>. Add those assets here. Your books will not change.</span></div><a class="button tk-amber" href="<?= e($fabUrl(['view'=>'books'])) ?>">Show them</a></section>
<?php endif; ?>
<section class="mbw-card">
    <div class="mbw-card-head"><h2>Asset register</h2>
        <form method="get" class="tk-search"><input type="search" name="q" value="<?= e($search) ?>" placeholder="Code or name" aria-label="Search by code or name"><button class="button tk-blue"><?= icon('filter') ?>Search</button></form>
    </div>
    <div class="att-scroll"><table class="tk-table"><thead><tr><th>Code</th><th>Asset</th><th>Bought on</th><th class="is-numeric">Cost</th><th class="is-numeric">Depreciation</th><th class="is-numeric">Value today</th><th>Method</th><th>Status</th><th></th></tr></thead><tbody>
    <?php foreach($assets as $asset): ?><tr>
        <td><b><?= e($asset['asset_code']) ?></b></td><td><a href="<?= e($fabUrl(['asset_id'=>$asset['id']])) ?>"><?= e($asset['name']) ?></a></td><td><?= $asset['purchase_date']?e(app_date((string)$asset['purchase_date'])):'-' ?></td>
        <td class="is-numeric"><?= e($fabMoney((float)$asset['cost']+(float)$asset['directly_attributable_cost']+(float)$asset['restoration_provision'])) ?></td>
        <td class="is-numeric"><?= e($fabMoney((float)$asset['accumulated_depreciation'])) ?></td><td class="is-numeric"><b><?= e($fabMoney((float)$asset['carrying_amount'])) ?></b></td>
        <td><?= $asset['depreciation_method']==='diminishing_balance'?e((float)$asset['diminishing_rate_pct'].'% of value'):e(ucfirst(str_replace('_',' ',$asset['depreciation_method']))) ?></td><td><?= $fabStatus((string)$asset['status']) ?></td>
        <td><a class="tk-icon is-blue" href="<?= e($fabUrl(['asset_id'=>$asset['id']])) ?>" title="Open" aria-label="Open <?= e($asset['name']) ?>"><?= icon('eye') ?></a></td>
    </tr><?php endforeach; ?>
    <?php if(!$assets): ?><tr><td colspan="9" class="tk-empty"><?= $search!==''?'No asset matches this search.':'No assets in the register yet.' ?></td></tr><?php endif; ?>
    </tbody></table></div>
    <?php if($total>50): ?><div class="tk-pages"><span><?= $offset+1 ?> to <?= min($total,$offset+50) ?> of <?= $total ?></span><?php if($page>1): ?><a class="button secondary" href="<?= e($fabUrl(['q'=>$search,'page'=>$page-1])) ?>">Previous</a><?php endif; ?><?php if($offset+50<$total): ?><a class="button secondary" href="<?= e($fabUrl(['q'=>$search,'page'=>$page+1])) ?>">Next</a><?php endif; ?></div><?php endif; ?>
</section>

<?php elseif($fabMode==='books' && !$fabPicked): ?>
<section class="mbw-card">
    <div class="mbw-card-head"><h2>Fixed asset accounts</h2></div>
    <p>The Trial Balance amount of each fixed asset account, beside what the register holds. Press "Add to register" where something is missing.</p>
    <div class="att-scroll"><table class="tk-table"><thead><tr><th>Account</th><th class="is-numeric">In your books</th><th class="is-numeric">In the register</th><th class="is-numeric">Difference</th><th>Result</th><th></th></tr></thead><tbody>
    <?php foreach($fabBooks['rows'] as $id=>$row): ?><tr>
        <td><b><?= e($row['name']) ?></b><small><?= e($row['code'].($row['group_name']!==''?' / '.$row['group_name']:'')) ?><?= $row['own_mark']?'':' / not ticked as Fixed Asset' ?></small></td>
        <td class="is-numeric"><?= e($fabMoney($row['books'])) ?></td><td class="is-numeric"><?= e($fabMoney($row['register'])) ?></td><td class="is-numeric"><b><?= e($fabMoney($row['gap'])) ?></b></td>
        <td><?= abs($row['gap'])<=0.01?work_task_pill('green','Matches','check'):($row['gap']>0?work_task_pill('amber','Missing from register'):work_task_pill('red','Register is higher')) ?></td>
        <td><?php if($row['gap']>0.01 && $fabCanAdd): ?><a class="button tk-green" href="<?= e($fabUrl(['view'=>'books','ledger'=>$id])) ?>"><?= icon('plus') ?>Add to register</a><?php endif; ?></td>
    </tr><?php endforeach; ?>
    <?php if(!$fabBooks['rows']): ?><tr><td colspan="6" class="tk-empty">No fixed asset accounts found. Open the account in your chart of accounts and tick "Fixed Asset".</td></tr><?php endif; ?>
    </tbody></table></div>
    <?php if(array_filter($fabBooks['rows'],static fn(array $r): bool=>$r['gap']<-0.01)): ?><p><b>Register is higher</b> means the asset is in the register but its cost is not in this account. Open the asset and check the account it uses, or the purchase voucher.</p><?php endif; ?>
    <p>Accumulated depreciation: <b><?= e($fabMoney($fabBooks['books_depreciation'])) ?></b> in your books, <b><?= e($fabMoney((float)$fabUsed)) ?></b> in the register.</p>
</section>

<?php elseif($fabMode==='books'): $fabLedgerId=(int)$fabPicked['id'];$fabDebits=fab_debits($companyId,$fabLedgerId); ?>
<form method="post" class="tk-form" id="fabForm">
    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="add_from_books"><input type="hidden" name="ledger_id" value="<?= $fabLedgerId ?>"><input type="hidden" name="voucher_id" value="<?= (int)$fabIn('voucher_id') ?>">
    <div class="tk-form-main">
        <?php if($fabDebits): ?><section class="mbw-card tk-part">
            <h2><span class="mbw-chip tone-blue"><?= icon('documents') ?></span>Entries in <?= e($fabPicked['name']) ?></h2>
            <p>Press "Use" to copy an entry into the form.</p>
            <div class="att-scroll"><table class="tk-table"><thead><tr><th>Date</th><th>Voucher</th><th>Narration</th><th class="is-numeric">Amount</th><th></th></tr></thead><tbody>
            <?php foreach($fabDebits as $debit): ?><tr><td><?= $debit['voucher_date']?e(app_date((string)$debit['voucher_date'])):'-' ?></td><td><a href="<?= e(url('admin/voucher-view.php?id='.(int)$debit['id'])) ?>"><?= e((string)$debit['voucher_no']) ?></a></td><td><?= e(mb_strimwidth((string)$debit['narration'],0,90,'...')) ?></td><td class="is-numeric"><?= e($fabMoney((float)$debit['amount'])) ?></td>
                <td><?php if($debit['left']>0.01): ?><button type="button" class="button tk-soft-blue" data-use="<?= (int)$debit['id'] ?>" data-cost="<?= e(number_format(min($debit['left'],$fabPicked['gap']),2,'.','')) ?>" data-date="<?= e((string)$debit['voucher_date']) ?>" data-name="<?= e(mb_strimwidth((string)$debit['narration'],0,120,'')) ?>">Use</button><?php else: ?><?= work_task_pill('green','In register','check') ?><?php endif; ?></td></tr><?php endforeach; ?>
            </tbody></table></div>
        </section><?php endif; ?>
        <section class="mbw-card tk-part">
            <h2><span class="mbw-chip tone-green"><?= icon('box') ?></span>The asset</h2>
            <p><?= e($fabMoney($fabPicked['gap'])) ?> of this account is not in the register. If it covers several assets, add them one at a time.</p>
            <div class="tk-two">
                <label class="is-wide">Asset name<input type="text" name="name" maxlength="190" required value="<?= e($fabIn('name')) ?>"></label>
                <label>Asset code<input type="text" name="code" maxlength="80" required value="<?= e($fabIn('code',fab_next_code($companyId))) ?>"></label>
                <label>Cost<input type="number" name="cost" min="0.01" max="<?= e(number_format($fabPicked['gap'],2,'.','')) ?>" step="0.01" required value="<?= e($fabIn('cost',number_format($fabPicked['gap'],2,'.',''))) ?>"></label>
                <label>Bought on<input type="date" name="purchase_date" required value="<?= e($fabIn('purchase_date',$fabYear[0])) ?>"></label>
                <label><span>Depreciation starts <i>empty = same day</i></span><input type="date" name="start_date" value="<?= e($fabIn('start_date')) ?>"></label>
                <label class="is-wide"><span>Depreciation already charged in your books for this asset <i>0 if none</i></span><input type="number" name="accumulated" min="0" step="0.01" value="<?= e($fabIn('accumulated','0')) ?>"></label>
            </div>
        </section>
    </div>
    <aside class="tk-form-side"><section class="mbw-card tk-part">
        <h2><span class="mbw-chip tone-amber"><?= icon('trend-down') ?></span>Depreciation</h2>
        <?php $fabDepreciation(); ?>
        <button type="submit" class="button tk-green"><?= icon('plus') ?>Add to register</button>
        <a class="button secondary" href="<?= e($fabUrl(['view'=>'books'])) ?>">Cancel</a>
        <p>This does not make a voucher. Your Trial Balance stays the same.</p>
    </section></aside>
</form>

<?php elseif($fabMode==='new'): $fabCostRows=array_filter($fabBooks['rows'],static fn(array $r): bool=>$r['status']==='active');$fabPaid=$fabIn('funded_from'); ?>
<?php if(!$fabCanAdd): ?><section class="mbw-card"><p>You do not have permission to add assets.</p></section><?php else: ?>
<form method="post" class="tk-form" id="fabForm">
    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="new_asset">
    <div class="tk-form-main">
        <section class="mbw-card tk-part">
            <h2><span class="mbw-chip tone-green"><?= icon('box') ?></span>What you bought</h2>
            <div class="tk-two">
                <label class="is-wide">Asset name<input type="text" name="name" maxlength="190" required value="<?= e($fabIn('name')) ?>"></label>
                <label>Asset code<input type="text" name="code" maxlength="80" required value="<?= e($fabIn('code',fab_next_code($companyId))) ?>"></label>
                <label>Bought on<input type="date" name="purchase_date" required value="<?= e($fabIn('purchase_date',date('Y-m-d'))) ?>"></label>
                <label class="is-wide">Asset account<select name="ledger_id" required><option value="">Select the fixed asset account</option>
                    <?php if($fabCostRows): ?><optgroup label="Fixed asset accounts"><?php foreach($fabCostRows as $id=>$row): ?><option value="<?= (int)$id ?>" <?= (int)$fabIn('ledger_id')===(int)$id?'selected':'' ?>><?= e($row['name'].' ('.$row['code'].')') ?></option><?php endforeach; ?></optgroup><?php endif; ?>
                    <optgroup label="Other asset accounts"><?php foreach($fabLedgers as $ledger): if($ledger['type']!=='asset' || isset($fabCostRows[(int)$ledger['id']])) continue; ?><option value="<?= (int)$ledger['id'] ?>" <?= (int)$fabIn('ledger_id')===(int)$ledger['id']?'selected':'' ?>><?= e($ledger['name'].' ('.$ledger['code'].')') ?></option><?php endforeach; ?></optgroup>
                </select></label>
            </div>
            <?php if(!$fabCostRows): ?><p>No fixed asset account yet. <?php if(user_can_do('accounting','create')): ?><a href="<?= e(url('admin/create-account.php')) ?>">Create one</a> and tick "Fixed Asset".<?php else: ?>Ask your admin to create one.<?php endif; ?></p><?php endif; ?>
        </section>
        <section class="mbw-card tk-part">
            <h2><span class="mbw-chip tone-purple"><?= icon('card') ?></span>What it cost and who was paid</h2>
            <div class="tk-two">
                <label>Cost before VAT<input type="number" name="cost" min="0.01" step="0.01" required value="<?= e($fabIn('cost')) ?>"></label>
                <label><span>VAT you can claim <i>optional</i></span><input type="number" name="vat" min="0" step="0.01" value="<?= e($fabIn('vat')) ?>"></label>
                <label class="is-wide" data-fab-vat>VAT account<select name="vat_ledger"><option value="0">Select the VAT account</option><?php foreach($fabLedgers as $ledger): if(!in_array($ledger['type'],['asset','liability'],true)) continue; ?><option value="<?= (int)$ledger['id'] ?>" <?= (int)$fabIn('vat_ledger')===(int)$ledger['id'] || ($fabIn('vat_ledger')==='' && preg_match('/\bvat\b/i',$ledger['name']))?'selected':'' ?>><?= e($ledger['name'].' ('.$ledger['code'].')') ?></option><?php endforeach; ?></select></label>
                <label>Paid from, or bought on credit from<select name="funded_from" required><option value="">Select bank, cash or supplier</option>
                    <?php if($fabParties): ?><optgroup label="Suppliers (on credit)"><?php foreach($fabParties as $party): ?><option value="P<?= (int)$party['id'] ?>" <?= $fabPaid==='P'.$party['id']?'selected':'' ?>><?= e($party['name']) ?></option><?php endforeach; ?></optgroup><?php endif; ?>
                    <optgroup label="Bank, cash and other accounts"><?php foreach($fabLedgers as $ledger): if(!in_array($ledger['type'],['asset','liability','equity'],true)) continue; ?><option value="L<?= (int)$ledger['id'] ?>" <?= $fabPaid==='L'.$ledger['id']?'selected':'' ?>><?= e($ledger['name'].' ('.$ledger['code'].')') ?></option><?php endforeach; ?></optgroup>
                </select></label>
                <label><span>Bill number <i>optional</i></span><input type="text" name="bill_no" maxlength="120" value="<?= e($fabIn('bill_no')) ?>"></label>
            </div>
        </section>
    </div>
    <aside class="tk-form-side"><section class="mbw-card tk-part">
        <h2><span class="mbw-chip tone-amber"><?= icon('trend-down') ?></span>Depreciation</h2>
        <?php $fabDepreciation(); ?>
        <label><span>Starts on <i>empty = purchase date</i></span><input type="date" name="start_date" value="<?= e($fabIn('start_date')) ?>"></label>
        <button type="submit" class="button tk-green"><?= icon('chevron-right') ?>Next: check the voucher</button>
        <a class="button secondary" href="<?= e($fabUrl()) ?>">Cancel</a>
        <p>Is the purchase already in your books? Use <a href="<?= e($fabUrl(['view'=>'books'])) ?>">Books and register</a>, so it is not entered twice.</p>
    </section></aside>
</form>
<?php endif; ?>

<?php else: $fabActive=in_array($selected['status'],['active','fully_depreciated'],true);$fabJournal=faj_managed_asset($companyId,(int)$selected['id']); ?>
<section class="mbw-card">
    <div class="mbw-card-head"><h2><?= e($selected['asset_code'].' - '.$selected['name']) ?> <?= $fabStatus((string)$selected['status']) ?></h2>
        <div class="tk-tools"><?php if($fabCanAdd && $fabActive): ?>
            <?php if((float)$selected['carrying_amount']>(float)$selected['residual_value']): ?><a class="button tk-soft-violet" href="<?= e($fabUrl(['legacy'=>1,'view'=>$selected['id']])) ?>"><?= icon('trend-down') ?>Charge depreciation</a><?php endif; ?>
            <?php if (voucher_type_open('journal')): ?><a class="button tk-soft-green" href="<?= e(url('admin/voucher-form.php?type=journal&asset_id='.(int)$selected['id'])) ?>"><?= icon('plus') ?>Add cost</a><?php endif; ?>
            <a class="button tk-soft-red" href="<?= e($fabJournal?url('admin/voucher-form.php?type=journal&asset_id='.(int)$selected['id']):$fabUrl(['legacy'=>1,'view'=>$selected['id']])) ?>"><?= icon('handshake') ?>Sell or write off</a><?php endif; ?>
            <a class="button tk-soft-blue" href="<?= e($fabUrl(['legacy'=>1,'view'=>$selected['id']])) ?>#edit-asset"><?= icon('edit') ?>Edit details</a>
        </div>
    </div>
    <div class="tk-kpis">
        <div class="tk-kpi is-green"><?= icon('wallet') ?><span>Cost</span><b><?= e($fabMoney((float)$selected['cost']+(float)$selected['directly_attributable_cost']+(float)$selected['restoration_provision'])) ?></b></div>
        <div class="tk-kpi is-amber"><?= icon('trend-down') ?><span>Depreciation so far</span><b><?= e($fabMoney((float)$selected['accumulated_depreciation'])) ?></b></div>
        <div class="tk-kpi is-violet"><?= icon('coins') ?><span>Value today</span><b><?= e($fabMoney((float)$selected['carrying_amount'])) ?></b></div>
        <div class="tk-kpi is-blue"><?= icon('calendar') ?><span>Next month's depreciation</span><b><?= e($fabMoney($fabActive?fa_asset_monthly_charge($selected+['year_opening_carrying'=>fa_year_opening_carrying($selected,date('Y-m-d'))]):0)) ?></b></div>
    </div>
    <dl class="tk-facts">
        <div><dt>Bought on</dt><dd><?= $selected['purchase_date']?e(app_date((string)$selected['purchase_date'])):'-' ?></dd></div>
        <div><dt>Depreciation starts</dt><dd><?= $selected['depreciation_start_date']?e(app_date((string)$selected['depreciation_start_date'])):'-' ?></dd></div>
        <div><dt>Method</dt><dd><?= $selected['depreciation_method']==='diminishing_balance'?e((float)$selected['diminishing_rate_pct'].'% a year of the remaining value'):e('Same amount for '.round((int)$selected['useful_life_months']/12,1).' years') ?></dd></div>
        <div><dt>Scrap value</dt><dd><?= e($fabMoney((float)$selected['residual_value'])) ?></dd></div>
        <?php foreach(['ppe_cost'=>'Asset account','accumulated_depreciation'=>'Accumulated depreciation account','depreciation_expense'=>'Depreciation expense account'] as $purpose=>$label): $mapped=fa_resolve_mapping($companyId,$purpose,(int)$selected['id']); ?><div><dt><?= e($label) ?></dt><dd><?= $mapped?e($mapped['name']):'<b class="tk-late">Not set</b>' ?></dd></div><?php endforeach; ?>
    </dl>
</section>
<section class="mbw-card"><div class="mbw-card-head"><h2>Vouchers for this asset</h2></div>
    <div class="att-scroll"><table class="tk-table"><thead><tr><th>Date</th><th>Voucher</th><th>What</th><th class="is-numeric">Amount</th><th>Status</th></tr></thead><tbody>
    <?php foreach($events as $event): $eventData=json_decode($event['payload'],true); ?><tr><td><?= e(app_date($event['voucher_date'])) ?></td><td><a href="<?= e(url('admin/voucher-view.php?id='.(int)$event['id'])) ?>"><?= e($event['voucher_no']) ?></a></td><td><?= e(['acquisition'=>'Bought','addition'=>'Cost added'][$eventData['operation']] ?? ucfirst(str_replace('_',' ',$eventData['operation']))) ?></td><td class="is-numeric"><?= e($fabMoney((float)$eventData['amount'])) ?></td><td><?= e(ucfirst($event['status'])) ?></td></tr><?php endforeach; ?>
    <?php if(!$events): ?><tr><td colspan="5" class="tk-empty">None. This asset was not entered through a journal.</td></tr><?php endif; ?></tbody></table></div>
</section>
<section class="mbw-card"><div class="mbw-card-head"><h2>Depreciation charged</h2></div>
    <div class="att-scroll"><table class="tk-table"><thead><tr><th>Date</th><th class="is-numeric">Depreciation</th><th class="is-numeric">Total so far</th><th class="is-numeric">Value left</th><th>Status</th></tr></thead><tbody>
    <?php foreach($schedule as $line): ?><tr><td><?= e(app_date($line['period_date'])) ?></td><td class="is-numeric"><?= e($fabMoney((float)$line['depreciation'])) ?></td><td class="is-numeric"><?= e($fabMoney((float)$line['accumulated'])) ?></td><td class="is-numeric"><?= e($fabMoney((float)$line['carrying'])) ?></td><td><?= $line['posted']?'Posted':'Planned' ?></td></tr><?php endforeach; ?>
    <?php if(!$schedule): ?><tr><td colspan="5" class="tk-empty">Nothing charged yet.</td></tr><?php endif; ?></tbody></table></div>
</section>
<?php endif; ?>
</div>
<?php if($fabNeedLedgers): ?><script>
document.addEventListener('DOMContentLoaded',function(){
    var form=document.getElementById('fabForm');if(!form)return;
    function show(){
        var method=form.querySelector('[name=method]:checked').value;
        form.querySelectorAll('[data-fab]').forEach(function(box){box.hidden=box.dataset.fab!==method;box.querySelector('input').disabled=box.hidden;});
        var vat=form.elements.vat,row=form.querySelector('[data-fab-vat]');if(vat&&row)row.hidden=!(Number(vat.value)>0);
    }
    form.addEventListener('change',show);form.addEventListener('input',show);show();
    form.querySelectorAll('[data-use]').forEach(function(button){button.addEventListener('click',function(){
        form.elements.voucher_id.value=button.dataset.use;form.elements.cost.value=button.dataset.cost;
        if(button.dataset.date){var date=form.elements.purchase_date;date.value=button.dataset.date;date.dispatchEvent(new Event('change',{bubbles:true}));}
        if(!form.elements.name.value)form.elements.name.value=button.dataset.name;
        form.elements.name.focus();
    });});
});
</script><?php endif; ?>
<?php include __DIR__.'/partials/admin_footer.php'; ?>
