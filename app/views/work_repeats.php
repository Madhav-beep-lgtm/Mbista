<?php
declare(strict_types=1);

/** Repeating tasks and ready step lists. Included by admin/workspace.php; the forms are handled by work_repeat_post(). */
$rpUrl = static fn(array $query = []): string => url('admin/workspace.php?' . http_build_query(['view' => 'repeats'] + $query));
$rpToken = '<input type="hidden" name="csrf_token" value="' . e(csrf_token()) . '">';
$stepLists = work_step_lists($companyId);
$rpMode = (string) ($_GET['mode'] ?? '');
$rpEdit = $rpList = null;
$rpAll = [];
if (work_desk_ready()) {
    $stmt = db()->prepare('SELECT r.*, cp.organization_name, cp.is_active AS client_active FROM work_task_repeats r INNER JOIN client_profiles cp ON cp.id = r.client_id WHERE r.company_id = ? ORDER BY r.is_active DESC, r.next_on, cp.organization_name');
    $stmt->execute([$companyId]);
    $rpAll = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $rpEdit = array_column($rpAll, null, 'id')[(int) ($_GET['repeat_id'] ?? 0)] ?? null;
    $rpList = array_column($stepLists, null, 'id')[(int) ($_GET['list_id'] ?? 0)] ?? null;
}
// "Repeat this task" on a task's page: the form starts from that task.
$rpFrom = [];
if ($rpMode === 'new' && (int) ($_GET['from_task'] ?? 0) > 0) {
    $stmt = db()->prepare('SELECT * FROM client_tasks WHERE id = ? AND company_id = ?');
    $stmt->execute([(int) $_GET['from_task'], $companyId]);
    if ($task = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $stmt = db()->prepare('SELECT stage_name, stage_fee FROM task_stages WHERE task_id = ? ORDER BY sequence_no, id');
        $stmt->execute([(int) $task['id']]);
        $days = $task['start_date'] && $task['due_date'] ? (int) ((strtotime($task['due_date']) - strtotime($task['start_date'])) / 86400) : null;
        $rpFrom = ['steps' => json_encode($stmt->fetchAll(PDO::FETCH_NUM), JSON_UNESCAPED_UNICODE), 'staff_ids' => implode(',', task_assignee_ids((int) $task['id'])), 'due_after_days' => $days]
            + array_intersect_key($task, array_flip(['client_id', 'team_id', 'title', 'description', 'quoted_fee', 'priority']));
    }
}
$rpForm = $rpEdit ?? $rpFrom;
$rpNames = array_column($staffUsers, 'name', 'id');
?>
<div class="tk-page">
<?php if (!work_desk_ready()): ?>
    <section class="mbw-card"><p>Deploy the accounting site first: it adds the tables for repeating tasks.</p></section>
<?php elseif ($rpMode === 'new' || $rpEdit): ?>
    <div class="tk-head"><h2><?= $rpEdit ? 'Change repeating task' : 'New repeating task' ?></h2></div>
    <form method="post" class="tk-form"><?= $rpToken ?><input type="hidden" name="action" value="save_repeat"><?php if ($rpEdit): ?><input type="hidden" name="repeat_id" value="<?= (int) $rpEdit['id'] ?>"><?php endif; ?>
        <div class="tk-form-main">
            <section class="mbw-card tk-part">
                <h2><span class="mbw-chip tone-blue"><?= icon('tasks') ?></span>The work</h2>
                <?php if ($rpEdit): ?>
                    <p>Client: <b><?= e((string) $rpEdit['organization_name']) ?></b></p>
                <?php else: ?>
                    <p>Tick every client who needs this work. Each one gets its own task.</p>
                    <div class="tk-tools"><input type="search" id="rpFind" placeholder="Find a client" aria-label="Find a client" style="max-width:260px"><button type="button" class="button secondary" id="rpAll">Tick all shown</button><small id="rpCount"></small></div>
                    <div class="tk-people" id="rpClients" style="max-height:320px;overflow:auto">
                        <?php foreach ($clients as $client): if ((int) $client['is_active'] !== 1) { continue; } ?>
                            <div class="tk-person"><label><input type="checkbox" name="client_ids[]" value="<?= (int) $client['id'] ?>" <?= (int) ($rpFrom['client_id'] ?? 0) === (int) $client['id'] ? 'checked' : '' ?>><span><b><?= e((string) $client['organization_name']) ?></b></span></label></div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
                <div class="tk-two">
                    <label class="is-wide">Task title<input type="text" name="title" maxlength="160" required value="<?= e((string) ($rpForm['title'] ?? '')) ?>" placeholder="VAT return"></label>
                    <label class="is-wide">Month in the title<select name="title_month" class="no-search"><?php foreach (WORK_REPEAT_MONTH as $key => $label): ?><option value="<?= $key ?>" <?= ($rpForm['title_month'] ?? 'none') === $key ? 'selected' : '' ?>><?= $label ?><?= $key === 'none' ? '' : ', like "VAT return - ' . e(str_replace('x - ', '', work_repeat_title('x', $key, date('Y-m-d')))) . '"' ?></option><?php endforeach; ?></select></label>
                    <label class="is-wide"><span>Details <i>optional</i></span><textarea name="description" rows="3"><?= e((string) ($rpForm['description'] ?? '')) ?></textarea></label>
                </div>
            </section>
            <section class="mbw-card tk-part">
                <h2><span class="mbw-chip tone-green"><?= icon('layers') ?></span>Steps <i>optional</i></h2>
                <?php $stepRows = work_steps_decode($rpForm['steps'] ?? null); require __DIR__ . '/work_steps_fields.php'; ?>
            </section>
            <section class="mbw-card tk-part">
                <h2><span class="mbw-chip tone-purple"><?= icon('users') ?></span>Who will do it</h2>
                <?php $tkPeopleIds = array_values(array_filter(array_map('intval', explode(',', (string) ($rpForm['staff_ids'] ?? ''))))); $tkLoad = array_column(work_task_stats($companyId)['staff'], 'total', 'user_id'); require __DIR__ . '/work_task_people.php'; ?>
                <label class="tk-team"><span>Team <i>optional</i></span><select name="team_id" class="no-search"><option value="0">No team</option><?php foreach ($teams as $team): if ((int) $team['is_active'] !== 1 && (int) ($rpForm['team_id'] ?? 0) !== (int) $team['id']) { continue; } ?><option value="<?= (int) $team['id'] ?>" <?= (int) ($rpForm['team_id'] ?? 0) === (int) $team['id'] ? 'selected' : '' ?>><?= e((string) $team['name']) ?></option><?php endforeach; ?></select></label>
            </section>
        </div>
        <aside class="tk-form-side"><section class="mbw-card tk-part">
            <h2><span class="mbw-chip tone-amber"><?= icon('calendar') ?></span>When and how much</h2>
            <label>Repeat<select name="every_months" class="no-search"><?php foreach (WORK_REPEAT_EVERY as $months => $label): ?><option value="<?= $months ?>" <?= (int) ($rpForm['every_months'] ?? 1) === $months ? 'selected' : '' ?>><?= $label ?></option><?php endforeach; ?></select></label>
            <label>Next task is made on<input type="date" name="next_on" required value="<?= e((string) ($rpEdit['next_on'] ?? date('Y-m-d'))) ?>"></label>
            <small>After that, on the same day of the Nepali month.</small>
            <label><span>Days to finish it <i>optional</i></span><input type="number" name="due_after_days" min="0" max="366" step="1" value="<?= isset($rpForm['due_after_days']) ? (int) $rpForm['due_after_days'] : '' ?>" placeholder="25"></label>
            <fieldset class="tk-choice"><legend>Priority</legend><?php foreach (WORK_TASK_PRIORITY as $key => [$label, $colour]): ?><label class="is-<?= $colour ?>"><input type="radio" name="priority" value="<?= $key ?>" <?= ($rpForm['priority'] ?? 'normal') === $key ? 'checked' : '' ?>><span><?= $label ?></span></label><?php endforeach; ?></fieldset>
            <label>Fee each time (<?= e(trim(site_currency_symbol())) ?>)<input type="number" name="quoted_fee" min="0" step="0.01" value="<?= e((string) ($rpForm['quoted_fee'] ?? '')) ?>"></label>
            <button class="button tk-green"><?= icon('save') ?>Save</button>
            <a class="button secondary" href="<?= e($rpUrl()) ?>">Cancel</a>
        </section></aside>
    </form>
    <?php require __DIR__ . '/work_steps_script.php'; ?>
    <?php require __DIR__ . '/work_people_script.php'; ?>
    <script>
    (function () {
        var box = document.getElementById('rpClients'), find = document.getElementById('rpFind'), count = document.getElementById('rpCount');
        if (!box) { return; }
        var rows = Array.from(box.children), tell = function () { count.textContent = box.querySelectorAll('input:checked').length + ' ticked'; };
        find.addEventListener('input', function () { var words = find.value.trim().toLowerCase(); rows.forEach(function (r) { r.hidden = r.textContent.toLowerCase().indexOf(words) < 0; }); });
        find.addEventListener('keydown', function (event) { if (event.key === 'Enter') { event.preventDefault(); } });
        document.getElementById('rpAll').addEventListener('click', function () { rows.forEach(function (r) { if (!r.hidden) { r.querySelector('input').checked = true; } }); tell(); });
        box.addEventListener('change', tell);
        tell();
    })();
    </script>
<?php elseif ($rpMode === 'new-list' || $rpList): ?>
    <div class="tk-head"><h2><?= $rpList ? 'Change step list' : 'New step list' ?></h2></div>
    <form method="post" class="mbw-card tk-part tk-reply"><?= $rpToken ?><input type="hidden" name="action" value="save_step_list"><?php if ($rpList): ?><input type="hidden" name="list_id" value="<?= (int) $rpList['id'] ?>"><?php endif; ?>
        <label>Name of the list<input type="text" name="name" maxlength="120" required value="<?= e((string) ($rpList['name'] ?? '')) ?>" placeholder="Income tax return"></label>
        <?php $stepRows = work_steps_decode($rpList['steps'] ?? null); $stepLists = []; require __DIR__ . '/work_steps_fields.php'; ?>
        <div class="tk-row"><button class="button tk-green"><?= icon('save') ?>Save list</button><a class="button secondary" href="<?= e($rpUrl()) ?>">Cancel</a></div>
    </form>
    <?php require __DIR__ . '/work_steps_script.php'; ?>
<?php else: ?>
    <section class="mbw-card tk-part">
        <div class="tk-head"><h2>Repeating tasks</h2><a class="button tk-green tk-push" href="<?= e($rpUrl(['mode' => 'new'])) ?>"><?= icon('plus') ?>New repeating task</a></div>
        <p>Work that comes back, such as VAT, TDS and payroll. The task is made by itself on its date, for each client.</p>
        <div class="att-scroll"><table class="tk-table">
            <thead><tr><th>Task</th><th>Client</th><th>Repeats</th><th>Next one</th><th>Staff</th><th class="is-numeric">Fee</th><th></th></tr></thead>
            <tbody>
                <?php foreach ($rpAll as $repeat): $on = (int) $repeat['is_active'] === 1; $people = array_filter(array_map(static fn(string $id): string => (string) ($rpNames[(int) $id] ?? ''), explode(',', (string) $repeat['staff_ids']))); ?>
                    <tr>
                        <td><a href="<?= e($rpUrl(['repeat_id' => $repeat['id']])) ?>"><b><?= e((string) $repeat['title']) ?></b></a><?php if ($steps = count(work_steps_decode($repeat['steps']))): ?><small><?= $steps ?> <?= $steps === 1 ? 'step' : 'steps' ?></small><?php endif; ?></td>
                        <td><?= e((string) $repeat['organization_name']) ?><?php if ((int) $repeat['client_active'] !== 1): ?><small>Client is not active, so none are made</small><?php endif; ?></td>
                        <td><?= e(WORK_REPEAT_EVERY[(int) $repeat['every_months']] ?? '') ?></td>
                        <td><?= $on ? e(app_date((string) $repeat['next_on'])) : work_task_pill('gray', 'Paused') ?></td>
                        <td><?= $people !== [] ? e(implode(', ', $people)) : '<span class="tk-nobody">Nobody</span>' ?></td>
                        <td class="is-numeric"><?= e(number_format((float) $repeat['quoted_fee'], 2)) ?></td>
                        <td><span class="tk-actions">
                            <a class="tk-icon is-gray" href="<?= e($rpUrl(['repeat_id' => $repeat['id']])) ?>" title="Change" aria-label="Change <?= e((string) $repeat['title']) ?>"><?= icon('edit') ?></a>
                            <form method="post"><?= $rpToken ?><input type="hidden" name="action" value="toggle_repeat"><input type="hidden" name="repeat_id" value="<?= (int) $repeat['id'] ?>"><button class="tk-icon is-<?= $on ? 'violet' : 'green' ?>" title="<?= $on ? 'Pause' : 'Start again' ?>" aria-label="<?= $on ? 'Pause' : 'Start again' ?>: <?= e((string) $repeat['title']) ?>"><?= icon($on ? 'timesheets' : 'reconcile') ?></button></form>
                            <form method="post" data-confirm="Remove this repeating task? The tasks it already made stay."><?= $rpToken ?><input type="hidden" name="action" value="delete_repeat"><input type="hidden" name="repeat_id" value="<?= (int) $repeat['id'] ?>"><button class="tk-icon is-red" title="Remove" aria-label="Remove <?= e((string) $repeat['title']) ?>"><?= icon('trash') ?></button></form>
                        </span></td>
                    </tr>
                <?php endforeach; ?>
                <?php if ($rpAll === []): ?><tr><td colspan="7" class="tk-empty">None yet. Press New repeating task.</td></tr><?php endif; ?>
            </tbody>
        </table></div>
    </section>
    <section class="mbw-card tk-part" id="lists">
        <div class="tk-head"><h2>Ready step lists</h2><a class="button tk-soft-green tk-push" href="<?= e($rpUrl(['mode' => 'new-list'])) ?>"><?= icon('plus') ?>New list</a></div>
        <p>Pick one of these when you make a task, and its steps are filled in.</p>
        <div class="att-scroll"><table class="tk-table">
            <thead><tr><th>List</th><th>Steps</th><th></th></tr></thead>
            <tbody>
                <?php foreach ($stepLists as $list): ?>
                    <tr>
                        <td><a href="<?= e($rpUrl(['list_id' => $list['id']])) ?>"><b><?= e((string) $list['name']) ?></b></a></td>
                        <td><?= e(implode(', ', array_column(work_steps_decode($list['steps']), 0))) ?></td>
                        <td><span class="tk-actions"><a class="tk-icon is-gray" href="<?= e($rpUrl(['list_id' => $list['id']])) ?>" title="Change" aria-label="Change <?= e((string) $list['name']) ?>"><?= icon('edit') ?></a><form method="post" data-confirm="Remove this list?"><?= $rpToken ?><input type="hidden" name="action" value="delete_step_list"><input type="hidden" name="list_id" value="<?= (int) $list['id'] ?>"><button class="tk-icon is-red" title="Remove" aria-label="Remove <?= e((string) $list['name']) ?>"><?= icon('trash') ?></button></form></span></td>
                    </tr>
                <?php endforeach; ?>
                <?php if ($stepLists === []): ?><tr><td colspan="3" class="tk-empty">No lists yet.</td></tr><?php endif; ?>
            </tbody>
        </table></div>
    </section>
<?php endif; ?>
</div>
