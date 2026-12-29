<?php
declare(strict_types=1);
require_once __DIR__ . '/../../app/bootstrap.php';
require_once __DIR__ . '/../../app/account_move.php';
require_staff_admin_or_client_books();
require_company_context();
require_permission('accounting', 'edit');
if ((string) (current_user()['role'] ?? '') !== 'admin') {
    deny_access('Only an admin can move an account.');
}

$companyId = (int) current_company()['id'];
$ledgerId = max(0, (int) ($_POST['id'] ?? $_GET['id'] ?? 0));
$stmt = db()->prepare('SELECT l.*, g.name AS group_name, p.name AS parent_name FROM ledgers l
    LEFT JOIN ledger_groups g ON g.id = l.group_id LEFT JOIN ledgers p ON p.id = l.parent_ledger_id
    WHERE l.id = ? AND l.company_id = ?');
$stmt->execute([$ledgerId, $companyId]);
$account = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$account) {
    http_response_code(404);
    exit('Account not found.');
}
$editUrl = 'admin/create-account.php?edit_id=' . $ledgerId;
$natureLabels = ['asset' => 'Assets', 'liability' => 'Liabilities', 'equity' => 'Equity', 'expense' => 'Expenses', 'revenue' => 'Income'];

$parent = (string) ($_POST['parent'] ?? $_GET['parent'] ?? '');
$error = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $error = account_move($companyId, $ledgerId, $parent, (string) ($_POST['stamp'] ?? ''), (int) current_user()['id']);
    if ($error === null) {
        flash('success', 'Account moved. All its entries moved with it.');
        redirect($editUrl);
    }
}
$check = $parent !== '' ? account_move_check($companyId, $ledgerId, $parent) : null;
$error ??= $check['error'] ?? null;
$ready = $check !== null && $check['error'] === null;
$blocked = $check === null ? account_move_automatic_use($companyId, $account) : null;

$options = [];
$stmt = db()->prepare('SELECT id, code, name, master_key FROM ledger_groups WHERE company_id = ? AND is_active = 1 ORDER BY code, name');
$stmt->execute([$companyId]);
foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $group) {
    $nature = ledger_master_nature((string) $group['master_key']);
    if ($nature !== null) {
        $options[$nature]['Groups']['group:' . $group['id']] = $group['code'] . ' — ' . $group['name'];
    }
}
$stmt = db()->prepare("SELECT id, code, name, type FROM ledgers WHERE company_id = ? AND status = 'active' AND parent_ledger_id IS NULL AND id <> ? ORDER BY code, name");
$stmt->execute([$companyId, $ledgerId]);
foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $ledger) {
    $options[$ledger['type']]['As a subledger of']['ledger:' . $ledger['id']] = $ledger['code'] . ' — ' . $ledger['name'];
}
$chosenNature = (string) ($check['to']['nature'] ?? $_GET['nature'] ?? $account['type']);
if (!isset($natureLabels[$chosenNature])) {
    $chosenNature = 'asset';
}
$sided = static fn (float $amount): string => number_format(abs($amount), 2) . (abs($amount) < 0.005 ? '' : ($amount < 0 ? ' Cr' : ' Dr'));

$pageTitle = 'Move account';
$pageHero = false;
$bodyClass = 'admin-layout accounting-module-page chart-accounts-page';
include __DIR__ . '/../../app/views/partials/admin_header.php';
?>
<?php if ($error): ?><div class="notice error" role="alert"><?= e($error) ?></div><?php endif; ?>
<section class="mbw-card">
    <div class="mbw-card-head"><h2>Move <?= e((string) $account['name']) ?></h2><a class="button secondary" href="<?= e(url($editUrl)) ?>">Back to account</a></div>
    <p>Now in <strong><?= e(($natureLabels[$account['type']] ?? '') . ' › ' . ($account['parent_name'] ?? $account['group_name'] ?? 'No group')) ?></strong>, code <?= e((string) $account['code']) ?>.</p>
    <?php if ($blocked !== null): ?>
        <div class="notice error">This account cannot be moved because <?= e($blocked) ?>.</div>
    <?php else: ?>
    <form method="get" id="account-move-form">
        <input type="hidden" name="id" value="<?= $ledgerId ?>">
        <div class="workspace-form-grid">
            <label>New nature<select name="nature" id="move-nature"><?php foreach ($natureLabels as $key => $label): ?><option value="<?= $key ?>" <?= $chosenNature === $key ? 'selected' : '' ?>><?= $label ?></option><?php endforeach; ?></select></label>
            <label>New parent<select name="parent" id="move-parent" class="js-searchable" required></select></label>
        </div>
        <div class="actions" style="margin-top:16px"><button class="button<?= $ready ? ' secondary' : '' ?>" type="submit">Show what will change</button></div>
    </form>
    <?php endif; ?>
</section>
<?php if ($ready): ?>
<section class="mbw-card">
    <div class="mbw-card-head"><h2>What will change</h2></div>
    <div class="mbw-tablewrap"><table>
        <thead><tr><th scope="col"></th><th scope="col">Now</th><th scope="col">After the move</th></tr></thead>
        <tbody>
            <tr><th scope="row">Nature</th><td><?= e($natureLabels[$check['from']['nature']] ?? '') ?></td><td><?= e($natureLabels[$check['to']['nature']]) ?></td></tr>
            <tr><th scope="row">Parent</th><td><?= e($check['from']['name']) ?></td><td><?= e($check['to']['name']) ?></td></tr>
            <tr><th scope="row">Balance</th><td><?= e($sided($check['balance'])) ?></td><td><?= e($sided($check['balance'])) ?></td></tr>
        </tbody>
    </table></div>
    <ul>
        <?php foreach ($check['notes'] as $note): ?><li><?= e($note) ?></li><?php endforeach; ?>
        <li>Vouchers, amounts and dates stay as they are. The account gets a new code.</li>
    </ul>
    <?php if ($check['years'] !== [] || abs($check['opening']) > 0.004): ?>
    <h3 style="margin:16px 0 8px">Reports that will read differently</h3>
    <div class="mbw-tablewrap"><table>
        <thead><tr><th scope="col">Fiscal year</th><th scope="col" class="num">Entries</th><th scope="col" class="num">Debit</th><th scope="col" class="num">Credit</th></tr></thead>
        <tbody>
            <?php if (abs($check['opening']) > 0.004): ?><tr><td>Opening balance (all years)</td><td class="num"></td><td class="num"><?= $check['opening'] > 0 ? e(number_format($check['opening'], 2)) : '' ?></td><td class="num"><?= $check['opening'] < 0 ? e(number_format(-$check['opening'], 2)) : '' ?></td></tr><?php endif; ?>
            <?php foreach ($check['years'] as $year): ?><tr><td><?= e($year['label']) ?></td><td class="num"><?= $year['entries'] ?></td><td class="num"><?= e(number_format($year['debit'], 2)) ?></td><td class="num"><?= e(number_format($year['credit'], 2)) ?></td></tr><?php endforeach; ?>
        </tbody>
    </table></div>
    <?php else: ?><p>This account has no entries yet, so no report changes.</p><?php endif; ?>
    <form method="post" data-confirm="Move this account to <?= e($natureLabels[$check['to']['nature']] . ' › ' . $check['to']['name']) ?>?">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="id" value="<?= $ledgerId ?>">
        <input type="hidden" name="parent" value="<?= e($parent) ?>">
        <input type="hidden" name="stamp" value="<?= e(account_move_stamp($check)) ?>">
        <div class="actions" style="margin-top:16px"><button class="button" type="submit">Move account</button><a class="button secondary" href="<?= e(url($editUrl)) ?>">Cancel</a></div>
    </form>
</section>
<?php endif; ?>
<?php if ($blocked === null): ?>
<script>
document.addEventListener('DOMContentLoaded', function () {
    const options = <?= json_encode($options, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    const nature = document.getElementById('move-nature'), parent = document.getElementById('move-parent');
    let chosen = <?= json_encode($parent, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    function fill() {
        parent.replaceChildren(new Option('Select parent', ''));
        Object.entries(options[nature.value] || {}).forEach(function (part) {
            const box = document.createElement('optgroup');
            box.label = part[0];
            Object.entries(part[1]).forEach(function (row) { box.append(new Option(row[1], row[0])); });
            parent.append(box);
        });
        parent.value = Array.from(parent.options).some(function (o) { return o.value === chosen; }) ? chosen : '';
        parent.dispatchEvent(new Event('change', {bubbles: true}));
    }
    parent.addEventListener('change', function () { if (parent.value) { chosen = parent.value; } });
    nature.addEventListener('change', fill);
    fill();
});
</script>
<?php endif; ?>
<?php include __DIR__ . '/../../app/views/partials/admin_footer.php'; ?>
