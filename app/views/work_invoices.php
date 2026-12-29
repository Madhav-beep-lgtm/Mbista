<?php
declare(strict_types=1);

/** The Invoices page of the work site: finished work, proforma invoices and tax invoices. Included by admin/workspace.php. */
$ivUrl = static fn(array $query = []): string => url('admin/workspace.php?' . http_build_query(['view' => 'invoices'] + $query));
$ivToken = '<input type="hidden" name="csrf_token" value="' . e(csrf_token()) . '">';
$ivTask = static fn(int $id): string => url('admin/workspace.php?view=tasks&task_id=' . $id);
$ivEdit = (int) ($_GET['proforma_id'] ?? 0) > 0 ? (work_proformas($companyId, (int) $_GET['proforma_id'])[0] ?? null) : null;
if (work_proforma_ready() && ($_GET['mode'] ?? '') === 'proforma' && ($ivEdit === null || $ivEdit['status'] === 'issued')):
    $ivLines = $ivEdit['lines'] ?? [];
    $ivClient = (int) ($ivEdit['client_id'] ?? $_GET['client_id'] ?? 0);
    if (!$ivEdit && (int) ($_GET['task_id'] ?? 0) > 0) {
        $stmt = db()->prepare('SELECT id, client_id, title, quoted_fee FROM client_tasks WHERE id = ? AND company_id = ?');
        $stmt->execute([(int) $_GET['task_id'], $companyId]);
        if ($task = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $ivClient = (int) $task['client_id'];
            $ivLines = [['task_id' => (int) $task['id'], 'description' => $task['title'], 'quantity' => 1, 'rate' => (float) $task['quoted_fee']]];
        }
    }
    // The client's other finished work, to put on the same proforma.
    $ivOther = array_values(array_filter(work_finished_tasks($companyId), static fn(array $t): bool => (int) $t['client_id'] === $ivClient && $t['bill'] === 'open' && !in_array((int) $t['id'], array_map('intval', array_column($ivLines, 'task_id')), true)));
    $ivRow = static fn(array $line): string => '<div class="iv-line"><input type="hidden" name="line_task[]" value="' . (int) ($line['task_id'] ?? 0) . '">'
        . '<label>Description<input type="text" name="line_text[]" maxlength="255" value="' . e((string) ($line['description'] ?? '')) . '"></label>'
        . '<label>Quantity<input type="number" name="line_qty[]" min="0" step="0.01" value="' . e((string) (float) ($line['quantity'] ?? 1)) . '"></label>'
        . '<label>Rate<input type="number" name="line_rate[]" min="0" step="0.01" value="' . ((float) ($line['rate'] ?? 0) > 0 ? e(number_format((float) $line['rate'], 2, '.', '')) : '') . '"></label>'
        . '<button type="button" class="tk-icon is-red" data-iv-remove title="Remove line" aria-label="Remove line">' . icon('trash') . '</button></div>';
?>
<div class="tk-page">
    <div class="tk-head"><h2><?= $ivEdit ? 'Change proforma ' . e((string) $ivEdit['proforma_no']) : 'New proforma invoice' ?></h2></div>
    <form method="post" class="tk-form" id="ivForm" data-vat="<?= e((string) default_vat_rate()) ?>"><?= $ivToken ?><input type="hidden" name="action" value="save_proforma"><input type="hidden" name="proforma_id" value="<?= (int) ($ivEdit['id'] ?? 0) ?>">
        <div class="tk-form-main">
            <section class="mbw-card tk-part">
                <h2><span class="mbw-chip tone-blue"><?= icon('invoices') ?></span>What it is for</h2>
                <?php if ($ivEdit || $ivLines !== []): $ivName = array_column($clients, 'organization_name', 'id')[$ivClient] ?? ($ivEdit['organization_name'] ?? ''); ?>
                    <p>Client: <b><?= e((string) $ivName) ?></b></p><input type="hidden" name="client_id" value="<?= $ivClient ?>">
                <?php else: ?>
                    <label>Client<select name="client_id" required><option value="">Select client</option><?php foreach ($clients as $client): ?><option value="<?= (int) $client['id'] ?>" <?= $ivClient === (int) $client['id'] ? 'selected' : '' ?>><?= e((string) $client['organization_name']) ?></option><?php endforeach; ?></select></label>
                <?php endif; ?>
                <div id="ivLines"><?= implode('', array_map($ivRow, $ivLines ?: [[]])) ?></div>
                <template id="ivBlank"><?= $ivRow([]) ?></template>
                <div class="tk-row"><button type="button" class="button tk-soft-green" data-iv-add><?= icon('plus') ?>Add line</button>
                    <?php foreach (array_slice($ivOther, 0, 12) as $task): ?><button type="button" class="button secondary" data-iv-add data-task="<?= (int) $task['id'] ?>" data-text="<?= e((string) $task['title']) ?>" data-rate="<?= e(number_format((float) $task['quoted_fee'], 2, '.', '')) ?>"><?= icon('plus') ?><?= e((string) $task['title']) ?></button><?php endforeach; ?>
                </div>
            </section>
            <section class="mbw-card tk-part">
                <label><span>Note on the proforma <i>optional</i></span><textarea name="notes" rows="3"><?= e((string) ($ivEdit['notes'] ?? '')) ?></textarea></label>
            </section>
        </div>
        <aside class="tk-form-side"><section class="mbw-card tk-part">
            <h2><span class="mbw-chip tone-amber"><?= icon('calendar') ?></span>Date and total</h2>
            <label>Date<input type="date" name="issued_on" required value="<?= e((string) ($ivEdit['issued_on'] ?? date('Y-m-d'))) ?>"></label>
            <label><span>Pay by <i>optional</i></span><input type="date" name="due_on" value="<?= e((string) ($ivEdit['due_on'] ?? '')) ?>"></label>
            <label>VAT<select name="vat" class="no-search"><option value="1">Add VAT <?= e((string) default_vat_rate()) ?>%</option><option value="0" <?= $ivEdit && (float) $ivEdit['vat_rate'] <= 0 ? 'selected' : '' ?>>No VAT</option></select></label>
            <dl class="tk-sums"><div><dt>Before VAT</dt><dd data-iv-sum="base">0.00</dd></div><div><dt>VAT</dt><dd data-iv-sum="vat">0.00</dd></div><div><dt><b>Total</b></dt><dd><b data-iv-sum="total">0.00</b></dd></div></dl>
            <small>A proforma does not go into your books. Issue the tax invoice when the client agrees or pays.</small>
            <button class="button tk-green"><?= icon('save') ?>Save proforma</button>
            <a class="button secondary" href="<?= e($ivUrl()) ?>">Cancel</a>
        </section></aside>
    </form>
</div>
<script>
(function () {
    var form = document.getElementById('ivForm'), box = document.getElementById('ivLines'), blank = document.getElementById('ivBlank');
    var sum = function () {
        var base = 0;
        box.querySelectorAll('.iv-line').forEach(function (line) { base += Math.round((Number(line.querySelector('[name="line_qty[]"]').value) || 0) * (Number(line.querySelector('[name="line_rate[]"]').value) || 0) * 100) / 100; });
        var vat = form.elements.vat.value === '1' ? Math.round(base * Number(form.dataset.vat)) / 100 : 0;
        [['base', base], ['vat', vat], ['total', base + vat]].forEach(function (part) { form.querySelector('[data-iv-sum="' + part[0] + '"]').textContent = part[1].toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); });
    };
    form.addEventListener('click', function (event) {
        var remove = event.target.closest('[data-iv-remove]'), add = event.target.closest('[data-iv-add]');
        if (remove) { remove.closest('.iv-line').remove(); }
        if (add) {
            box.appendChild(blank.content.cloneNode(true));
            var line = box.lastElementChild;
            if (add.dataset.task) {
                line.querySelector('[name="line_task[]"]').value = add.dataset.task;
                line.querySelector('[name="line_text[]"]').value = add.dataset.text;
                line.querySelector('[name="line_rate[]"]').value = add.dataset.rate;
                add.remove();
            } else { line.querySelector('[name="line_text[]"]').focus(); }
        }
        if (remove || add) { sum(); }
    });
    form.addEventListener('input', sum);
    form.addEventListener('change', sum);
    sum();
})();
</script>
<?php else:
    $ivOpen = work_unbilled($companyId);
    $ivDone = work_finished_tasks($companyId);
    $ivNoFee = array_values(array_filter($ivDone, static fn(array $t): bool => $t['bill'] === 'nofee'));
    $ivTabs = ['open' => ['To bill', count($ivOpen)], 'nofee' => ['No fee yet', count($ivNoFee)], 'all' => ['All finished work', count($ivDone)]];
    $ivShow = isset($ivTabs[$_GET['show'] ?? '']) ? (string) $_GET['show'] : ($ivOpen !== [] ? 'open' : ($ivNoFee !== [] ? 'nofee' : 'all'));
    $ivProformas = work_proformas($companyId);
    $ivAsked = [];
    foreach ($ivProformas as $row) {
        foreach ($row['status'] === 'issued' ? $row['task_ids'] : [] as $taskId) {
            $ivAsked[$taskId] ??= $row;
        }
    }
    $ivProformaButton = static function (int $taskId) use ($ivAsked, $ivUrl): string {
        if (!work_proforma_ready()) {
            return '';
        }
        return isset($ivAsked[$taskId])
            ? '<a class="button tk-soft-violet" target="_blank" rel="noopener" href="' . e($ivUrl(['proforma_id' => $ivAsked[$taskId]['id'], 'print' => 1])) . '">' . icon('documents') . e((string) $ivAsked[$taskId]['proforma_no']) . '</a>'
            : '<a class="button tk-soft-violet" href="' . e($ivUrl(['mode' => 'proforma', 'task_id' => $taskId])) . '">' . icon('documents') . 'Proforma</a>';
    };
    $ivDate = static fn(string $date): string => $date !== '' ? e(app_date(substr($date, 0, 10))) : 'Step finished';
?>
<div class="tk-page" style="margin-bottom:16px">
    <section class="mbw-card tk-part">
        <div class="tk-head"><h2><span class="mbw-chip tone-green"><?= icon('badge-check') ?></span>Finished work</h2>
            <span class="tk-switch tk-push"><?php foreach ($ivTabs as $key => [$label, $count]): ?><a class="<?= $ivShow === $key ? 'is-on' : '' ?>" href="<?= e($ivUrl(['show' => $key])) ?>"><?= $label ?> (<?= $count ?>)</a><?php endforeach; ?></span></div>
        <?php if ($ivShow === 'open'): ?>
            <?php if ($ivOpen === []): ?><p>All finished work with a fee is invoiced.</p><?php else: ?>
            <p>To bill: <b><?= e(money_text(array_sum(array_map('floatval', array_column($ivOpen, 'fee'))))) ?></b> before VAT.</p>
            <div class="att-scroll"><table class="tk-table" data-no-row-menu>
                <thead><tr><th>Work</th><th>Client</th><th>Finished</th><th class="is-numeric">Fee</th><th></th></tr></thead>
                <tbody><?php foreach ($ivOpen as $line): ?>
                    <tr>
                        <td><a href="<?= e($ivTask((int) $line['task_id'])) ?>"><b><?= e((string) $line['description']) ?></b></a></td>
                        <td><?= e((string) $line['client']) ?></td>
                        <td><?= $ivDate((string) $line['done_on']) ?></td>
                        <td class="is-numeric"><?= e(number_format((float) $line['fee'], 2)) ?></td>
                        <td><span class="tk-actions"><?= work_invoice_button((int) $line['task_id'], (int) $line['stage_id']) ?><?= (int) $line['stage_id'] === 0 ? $ivProformaButton((int) $line['task_id']) : '' ?></span></td>
                    </tr>
                <?php endforeach; ?></tbody>
            </table></div>
            <?php endif; ?>
        <?php elseif ($ivShow === 'nofee'): ?>
            <?php if ($ivNoFee === []): ?><p>Every finished task has a fee.</p><?php else: ?>
            <p>These are finished, but no fee was written on them, so they cannot be invoiced yet. Write the fee to bill one.</p>
            <div class="att-scroll"><table class="tk-table">
                <thead><tr><th>Work</th><th>Client</th><th>Finished</th><th>Fee</th></tr></thead>
                <tbody><?php foreach ($ivNoFee as $task): ?>
                    <tr>
                        <td><a href="<?= e($ivTask((int) $task['id'])) ?>"><b><?= e((string) $task['title']) ?></b></a></td>
                        <td><?= e((string) $task['organization_name']) ?></td>
                        <td><?= $ivDate((string) $task['completed_at']) ?></td>
                        <td><form method="post" class="tk-row"><?= $ivToken ?><input type="hidden" name="action" value="set_task_fee"><input type="hidden" name="task_id" value="<?= (int) $task['id'] ?>"><input type="number" name="fee" min="0.01" step="0.01" required placeholder="0.00" aria-label="Fee for <?= e((string) $task['title']) ?>" style="width:130px"><button class="button tk-soft-green"><?= icon('save') ?>Save fee</button></form></td>
                    </tr>
                <?php endforeach; ?></tbody>
            </table></div>
            <?php endif; ?>
        <?php else: ?>
            <?php if ($ivDone === []): ?><p>No task is finished yet.</p><?php else: ?>
            <div class="att-scroll"><table class="tk-table">
                <thead><tr><th>Work</th><th>Client</th><th>Finished</th><th class="is-numeric">Fee</th><th>Billing</th></tr></thead>
                <tbody><?php foreach ($ivDone as $task): [$ivWord, $ivColour] = ['invoiced' => ['Invoiced', 'green'], 'part' => ['Partly invoiced', 'amber'], 'open' => ['To bill', 'red'], 'nofee' => ['No fee', 'gray']][$task['bill']]; ?>
                    <tr>
                        <td><a href="<?= e($ivTask((int) $task['id'])) ?>"><b><?= e((string) $task['title']) ?></b></a></td>
                        <td><?= e((string) $task['organization_name']) ?></td>
                        <td><?= $ivDate((string) $task['completed_at']) ?></td>
                        <td class="is-numeric"><?= e(number_format((float) $task['quoted_fee'], 2)) ?></td>
                        <td><?= work_task_pill($ivColour, $ivWord) ?><?php if ($task['invoices']): ?><small><?= e((string) $task['invoices']) ?></small><?php endif; ?></td>
                    </tr>
                <?php endforeach; ?></tbody>
            </table></div>
            <?php endif; ?>
        <?php endif; ?>
    </section>

    <?php if (work_proforma_ready()): ?>
    <section class="mbw-card tk-part" id="proformas" style="margin-top:16px">
        <div class="tk-head"><h2><span class="mbw-chip tone-purple"><?= icon('documents') ?></span>Proforma invoices</h2><a class="button tk-soft-violet tk-push" href="<?= e($ivUrl(['mode' => 'proforma'])) ?>"><?= icon('plus') ?>New proforma</a></div>
        <?php if ($ivProformas === []): ?><p>None yet. Press New proforma, or Proforma beside finished work.</p><?php else: ?>
        <div class="att-scroll"><table class="tk-table">
            <thead><tr><th>Number</th><th>Client</th><th>Date</th><th class="is-numeric">Total</th><th>Status</th><th></th></tr></thead>
            <tbody><?php foreach ($ivProformas as $row): $ivLive = $row['status'] === 'issued'; ?>
                <tr>
                    <td><a target="_blank" rel="noopener" href="<?= e($ivUrl(['proforma_id' => $row['id'], 'print' => 1])) ?>"><b><?= e((string) $row['proforma_no']) ?></b></a><small><?= e(mb_strimwidth(implode(', ', array_column($row['lines'], 'description')), 0, 70, '...')) ?></small></td>
                    <td><?= e((string) $row['organization_name']) ?></td>
                    <td><?= e(app_date((string) $row['issued_on'])) ?></td>
                    <td class="is-numeric"><?= e(number_format((float) $row['total'], 2)) ?></td>
                    <td><?= !$ivLive ? work_task_pill('gray', 'Cancelled') : ($row['is_billed'] ? work_task_pill('green', 'Tax invoice issued') : work_task_pill('amber', 'Waiting')) ?></td>
                    <td><span class="tk-actions"><a class="button secondary" target="_blank" rel="noopener" href="<?= e($ivUrl(['proforma_id' => $row['id'], 'print' => 1])) ?>">Open</a><?php if ($ivLive && !$row['is_billed']): ?><a class="tk-icon is-gray" href="<?= e($ivUrl(['mode' => 'proforma', 'proforma_id' => $row['id']])) ?>" title="Change" aria-label="Change <?= e((string) $row['proforma_no']) ?>"><?= icon('edit') ?></a><form method="post" data-confirm="Cancel proforma <?= e((string) $row['proforma_no']) ?>?"><?= $ivToken ?><input type="hidden" name="action" value="cancel_proforma"><input type="hidden" name="proforma_id" value="<?= (int) $row['id'] ?>"><button class="tk-icon is-red" title="Cancel" aria-label="Cancel <?= e((string) $row['proforma_no']) ?>"><?= icon('close') ?></button></form><?php endif; ?></span></td>
                </tr>
            <?php endforeach; ?></tbody>
        </table></div>
        <?php endif; ?>
    </section>
    <?php endif; ?>
</div>
<?php endif; ?>
