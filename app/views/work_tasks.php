<?php
declare(strict_types=1);

/**
 * The Tasks page of the work site. Included by admin/workspace.php, which loads
 * the lists and handles every form. Shows the board, the list, one task, or the
 * create / edit form.
 */
$tkUrl = static fn(array $query = []): string => url('admin/workspace.php?' . http_build_query(['view' => 'tasks'] + $query));
$tkBackField = static fn(int $taskId = 0): string => $taskId > 0
    ? '<input type="hidden" name="return_task" value="' . $taskId . '">'
    : '<input type="hidden" name="return_query" value="' . e(http_build_query($tkFilters + ['page' => $page])) . '">';
$tkToken = '<input type="hidden" name="csrf_token" value="' . e(csrf_token()) . '">';
$tkStats = work_task_stats($companyId);
$tkMoney = static fn(float $amount): string => money_text($amount);

/** One coloured button that changes the status of a task. */
$tkStatusButton = static function (array $task, string $status, bool $small = false, bool $onTask = false) use ($tkToken, $tkBackField): string {
    $open = in_array($task['status'], WORK_TASK_OPEN, true);
    [$label, $icon, $colour] = match ($status) {
        'in_progress' => work_task_waiting($task) ? ['Take it back', 'reconcile', 'blue'] : ($task['status'] === 'new' ? ['Start', 'chevron-right', 'blue'] : [$open ? 'Resume' : 'Open again', 'reconcile', 'blue']),
        'on_hold' => ['Put on hold', 'timesheets', 'violet'],
        'review' => ['Submit for review', 'documents', 'teal'],
        'completed' => ['Reviewed and submitted', 'check', 'green'],
        default => [WORK_TASK_STATUS[$status][0], WORK_TASK_STATUS[$status][1], 'gray'],
    };
    $ask = $status === 'completed' ? ' data-confirm="Mark this work as reviewed and submitted? The task is then completed and can be invoiced."' : '';

    return '<form method="post"' . $ask . '>' . $tkToken . $tkBackField($onTask ? (int) $task['id'] : 0)
        . '<input type="hidden" name="action" value="set_task_status"><input type="hidden" name="task_id" value="' . (int) $task['id'] . '"><input type="hidden" name="status" value="' . $status . '">'
        . ($small
            ? '<button class="tk-icon is-' . $colour . '" title="' . $label . '" aria-label="' . $label . ': ' . e((string) $task['title']) . '">' . icon($icon) . '</button>'
            : '<button class="button tk-' . $colour . '">' . icon($icon) . $label . '</button>')
        . '</form>';
};
$tkButtons = static function (array $task, bool $small) use ($tkStatusButton): string {
    $done = user_is_super_admin() ? 'completed' : 'review';
    $next = work_task_waiting($task) ? (work_task_can_review($task) ? ['completed'] : ['in_progress']) : match ($task['status']) {
        'new' => ['in_progress', $done],
        'in_progress' => ['on_hold', $done],
        'on_hold' => ['in_progress', $done],
        'completed', 'cancelled' => ['in_progress'],
        default => [],
    };

    return implode('', array_map(static fn(string $status): string => $tkStatusButton($task, $status, $small, !$small), $next));
};
$tkFaces = static function (int $taskId) use ($taskAssigneesMap): string {
    $people = $taskAssigneesMap[$taskId] ?? [];
    $out = implode('', array_map(static fn(array $p): string => work_task_avatar($p['user_id'], $p['name'], $p['is_lead']), array_slice($people, 0, 4)));

    return $out !== '' ? '<span class="tk-faces">' . $out . (count($people) > 4 ? '<span class="tk-face f7">+' . (count($people) - 4) . '</span>' : '') . '</span>' : '<span class="tk-nobody">Nobody assigned</span>';
};
$tkMode = $tkTask ? 'task' : ($editTask ? 'edit' : (($_GET['mode'] ?? '') === 'new' ? 'new' : $tkLayout));
?>
<div class="tk-page" id="tasks">
<?php if ($tkMode === 'new' || $tkMode === 'edit'): ?>
    <div class="tk-head"><h2><?= $tkMode === 'edit' ? 'Edit task' : 'New task' ?></h2></div>
    <?php require __DIR__ . '/work_task_form.php'; ?>
<?php elseif ($tkMode === 'task'): ?>
    <?php require __DIR__ . '/work_task_detail.php'; ?>
<?php else: ?>
    <section class="tk-kpis">
        <?php foreach ([
            ['blue', 'tasks', 'Open tasks', $tkStats['open'], []],
            ['amber', 'reconcile', 'In progress', $tkStats['status']['in_progress'], ['layout' => 'list', 'task_status' => 'in_progress']],
            ['teal', 'documents', 'Waiting for review', $tkStats['review'], ['layout' => 'list', 'task_status' => 'review']],
            ['violet', 'calendar', 'Due in 7 days', $tkStats['week'], ['layout' => 'list', 'due' => 'week']],
            ['red', 'bell', 'Late', $tkStats['late'], ['layout' => 'list', 'due' => 'late']],
            ['green', 'badge-check', 'Completed this month', $tkStats['done_month'], ['layout' => 'list', 'task_status' => 'completed']],
        ] as [$colour, $kpiIcon, $label, $value, $query]): ?>
            <a class="tk-kpi is-<?= $colour ?>" href="<?= e($tkUrl($query)) ?>"><?= icon($kpiIcon) ?><span><?= $label ?></span><b><?= (int) $value ?></b></a>
        <?php endforeach; ?>
    </section>

    <section class="tk-graphs">
        <div class="mbw-card"><h2>By status</h2><?= work_task_donut(array_map(static fn(string $key, array $status): array => [$status[0], $tkStats['status'][$key], $status[2], $tkUrl(['layout' => 'list', 'task_status' => $key])], array_keys(WORK_TASK_STATUS), WORK_TASK_STATUS), 'tasks') ?></div>
        <div class="mbw-card"><h2>Open tasks per person</h2><?= work_task_load($tkStats['staff'], $tkStats['unassigned'], static fn($person): string => $tkUrl(['layout' => 'list', 'staff' => $person, 'task_status' => 'open']), 'No open tasks') ?></div>
        <div class="mbw-card"><h2>Last six months</h2><?= work_task_columns($tkStats['months'], 'Completed') ?></div>
    </section>

    <form method="get" class="tk-tools tk-filter no-search">
        <input type="hidden" name="view" value="tasks"><input type="hidden" name="layout" value="<?= $tkLayout ?>">
        <span class="tk-switch"><a class="<?= $tkLayout === 'board' ? 'is-on' : '' ?>" href="<?= e($tkUrl(array_diff_key($tkFilters, ['layout' => 1, 'task_status' => 1]))) ?>"><?= icon('layers') ?>Board</a><a class="<?= $tkLayout === 'list' ? 'is-on' : '' ?>" href="<?= e($tkUrl(['layout' => 'list'] + $tkFilters)) ?>"><?= icon('tasks') ?>List</a></span>
        <input type="search" name="q" value="<?= e($search) ?>" placeholder="Task or client" aria-label="Search task or client" title="Search task or client">
        <?php if ($tkLayout === 'list'): ?><select name="task_status" aria-label="Status"><option value="all">All statuses</option><option value="open" <?= $taskStatusFilter === 'open' ? 'selected' : '' ?>>All open</option><option value="review" <?= $taskStatusFilter === 'review' ? 'selected' : '' ?>>Waiting for review</option><?php foreach ($allowedTaskStatus as $key): ?><option value="<?= $key ?>" <?= $taskStatusFilter === $key ? 'selected' : '' ?>><?= WORK_TASK_STATUS[$key][0] ?></option><?php endforeach; ?></select><?php endif; ?>
        <select name="client_id" aria-label="Client"><option value="0">All clients</option><?php foreach ($clients as $client): ?><option value="<?= (int) $client['id'] ?>" <?= $clientFilter === (int) $client['id'] ? 'selected' : '' ?>><?= e((string) $client['organization_name']) ?></option><?php endforeach; ?></select>
        <select name="staff" aria-label="Staff"><option value="">All staff</option><option value="none" <?= $tkStaff === 'none' ? 'selected' : '' ?>>Nobody assigned</option><?php foreach ($staffUsers as $person): ?><option value="<?= (int) $person['id'] ?>" <?= $tkStaff === (string) $person['id'] ? 'selected' : '' ?>><?= e(work_person_label($person)) ?></option><?php endforeach; ?></select>
        <select name="priority" aria-label="Priority"><option value="">Any priority</option><?php foreach (WORK_TASK_PRIORITY as $key => [$label]): ?><option value="<?= $key ?>" <?= $tkPriority === $key ? 'selected' : '' ?>><?= $label ?></option><?php endforeach; ?></select>
        <select name="due" aria-label="Due date"><option value="">Any due date</option><?php foreach (['late' => 'Late', 'week' => 'Due in 7 days', 'none' => 'No due date'] as $key => $label): ?><option value="<?= $key ?>" <?= $tkDue === $key ? 'selected' : '' ?>><?= $label ?></option><?php endforeach; ?></select>
        <?php if ($tkLayout === 'list'): ?><select name="sort" aria-label="Order"><?php foreach (['created_desc' => 'Newest first', 'created_asc' => 'Oldest first', 'due_asc' => 'Due soonest', 'due_desc' => 'Due latest', 'fee_desc' => 'Highest fee', 'fee_asc' => 'Lowest fee'] as $key => $label): ?><option value="<?= $key ?>" <?= $sort === $key ? 'selected' : '' ?>><?= $label ?></option><?php endforeach; ?></select><?php endif; ?>
        <button class="button tk-blue"><?= icon('filter') ?>Show</button>
        <?php if (array_diff_key($tkFilters, ['layout' => 1])): ?><a class="button secondary" href="<?= e($tkUrl($tkLayout === 'list' ? ['layout' => 'list'] : [])) ?>">Clear</a><?php endif; ?>
    </form>

    <?php if ($tkLayout === 'board'): ?>
        <?php
        $tkColumns = array_fill_keys(['new', 'in_progress', 'on_hold', 'review', 'completed'], []);
        foreach ($tasks as $task) {
            $tkColumns[work_task_waiting($task) ? 'review' : $task['status']][] = $task;
        }
        ?>
        <div class="tk-board" id="tkBoard">
            <?php foreach ($tkColumns as $key => $cards): [$label, $columnIcon, $colour] = $key === 'review' ? WORK_TASK_REVIEW : WORK_TASK_STATUS[$key]; ?>
                <section class="tk-column is-<?= $colour ?>" data-status="<?= $key ?>">
                    <h3><?= icon($columnIcon) ?><?= $label ?><b><?= count($cards) ?></b></h3>
                    <?php if ($key === 'completed'): ?><p>In the last 30 days</p><?php endif; ?>
                    <?php foreach (array_slice($cards, 0, 40) as $task): ?>
                        <?php $progress = work_task_progress($task, (int) $task['stage_total'], (int) $task['stage_completed']); $due = work_task_due($task); [$priorityLabel, $priorityColour] = WORK_TASK_PRIORITY[$task['priority']] ?? ['Normal', 'blue']; ?>
                        <article class="tk-card is-<?= $priorityColour ?>" draggable="true" data-task="<?= (int) $task['id'] ?>">
                            <div class="tk-card-top"><?= work_task_pill($priorityColour, $priorityLabel) ?><?= $due ? work_task_pill($due[0], $due[1], 'calendar') : '' ?></div>
                            <a class="tk-card-title" href="<?= e($tkUrl(['task_id' => $task['id']])) ?>"><?= e((string) $task['title']) ?></a>
                            <small><?= e((string) $task['organization_name']) ?></small>
                            <div class="tk-progress"><?= work_task_bar($progress) ?><b><?= $progress ?>%</b></div>
                            <?php if ((int) $task['stage_total'] > 0): ?><small><?= (int) $task['stage_completed'] ?> of <?= (int) $task['stage_total'] ?> steps done</small><?php endif; ?>
                            <div class="tk-card-foot"><?= $tkFaces((int) $task['id']) ?><span class="tk-actions"><?= $tkButtons($task, true) ?></span></div>
                        </article>
                    <?php endforeach; ?>
                    <?php if ($cards === []): ?><p class="tk-empty">None</p><?php endif; ?>
                    <?php if (count($cards) > 40): ?><a href="<?= e($tkUrl(['layout' => 'list', 'task_status' => $key] + $tkFilters)) ?>">Show all <?= count($cards) ?></a><?php endif; ?>
                </section>
            <?php endforeach; ?>
        </div>
        <form method="post" id="tkMove" hidden><?= $tkToken . $tkBackField() ?><input type="hidden" name="action" value="set_task_status"><input type="hidden" name="task_id"><input type="hidden" name="status"></form>
    <?php else: ?>
        <section class="mbw-card">
            <div class="att-scroll"><table class="tk-table">
                <thead><tr><th>Task</th><th>Client</th><th>Staff</th><th>Priority</th><th>Status</th><th>Progress</th><th>Due</th><th class="is-numeric">Fee</th><th></th></tr></thead>
                <tbody>
                    <?php foreach ($tasks as $task): ?>
                        <?php $progress = work_task_progress($task, (int) $task['stage_total'], (int) $task['stage_completed']); $due = work_task_due($task); [$priorityLabel, $priorityColour] = WORK_TASK_PRIORITY[$task['priority']] ?? ['Normal', 'blue']; [$statusLabel, $statusIcon, $statusColour] = work_task_state($task); ?>
                        <tr>
                            <td><a href="<?= e($tkUrl(['task_id' => $task['id']])) ?>"><b><?= e((string) $task['title']) ?></b></a><small>T<?= (int) $task['id'] ?><?php if ($repeats = work_repeat_of((int) ($task['repeat_id'] ?? 0))): ?>, repeats, next due <?= e(app_date($repeats['next_due'] ?: $repeats['next_on'])) ?><?php endif; ?></small></td>
                            <td><?= e((string) $task['organization_name']) ?></td>
                            <td><?= $tkFaces((int) $task['id']) ?></td>
                            <td><?= work_task_pill($priorityColour, $priorityLabel) ?></td>
                            <td><?= work_task_pill($statusColour, $statusLabel, $statusIcon) ?></td>
                            <td><div class="tk-progress"><?= work_task_bar($progress) ?><b><?= $progress ?>%</b></div></td>
                            <td><?= $due ? work_task_pill($due[0], $due[1]) : '–' ?></td>
                            <td class="is-numeric"><?= e(number_format((float) $task['quoted_fee'], 2)) ?></td>
                            <td><span class="tk-actions"><a class="tk-icon is-gray" href="<?= e($tkUrl(['mode' => 'edit', 'task_id' => $task['id']])) ?>" title="Edit" aria-label="Edit <?= e((string) $task['title']) ?>"><?= icon('edit') ?></a><?= $tkButtons($task, true) ?></span></td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if ($tasks === []): ?><tr><td colspan="9" class="tk-empty">No tasks here. Clear the filters, or press New task.</td></tr><?php endif; ?>
                </tbody>
            </table></div>
            <?php if ($totalPages > 1): ?><div class="tk-pages"><span><?= $totalTasks ?> tasks, page <?= $page ?> of <?= $totalPages ?></span><?php if ($page > 1): ?><a class="button secondary" href="<?= e($tkUrl($tkFilters + ['page' => $page - 1])) ?>">Previous</a><?php endif; ?><?php if ($page < $totalPages): ?><a class="button secondary" href="<?= e($tkUrl($tkFilters + ['page' => $page + 1])) ?>">Next</a><?php endif; ?></div><?php endif; ?>
        </section>
    <?php endif; ?>
<?php endif; ?>
</div>
<?php require __DIR__ . '/work_people_script.php'; ?>
<script>
document.addEventListener('DOMContentLoaded', function () {
    // Board: drop a card on another column to change its status.
    var board = document.getElementById('tkBoard'), move = document.getElementById('tkMove'), held = null;
    if (board && move) {
        board.addEventListener('dragstart', function (event) {
            held = event.target.closest('.tk-card');
            if (held) { held.classList.add('is-held'); event.dataTransfer.effectAllowed = 'move'; event.dataTransfer.setData('text/plain', held.dataset.task); }
        });
        board.addEventListener('dragend', function () { if (held) { held.classList.remove('is-held'); } held = null; board.querySelectorAll('.is-over').forEach(function (c) { c.classList.remove('is-over'); }); });
        board.addEventListener('dragover', function (event) {
            var column = event.target.closest('.tk-column');
            if (!held || !column) { return; }
            event.preventDefault();
            board.querySelectorAll('.is-over').forEach(function (c) { if (c !== column) { c.classList.remove('is-over'); } });
            column.classList.add('is-over');
        });
        board.addEventListener('drop', function (event) {
            var column = event.target.closest('.tk-column');
            if (!held || !column) { return; }
            event.preventDefault();
            var from = held.closest('.tk-column').dataset.status, to = column.dataset.status;
            if (from === to || (to === 'completed' && !window.confirm(<?= user_is_super_admin() ? "'Mark this work as reviewed and submitted? The task is then completed.'" : "'Submit this task for review?'" ?>))) { return; }
            move.elements.task_id.value = held.dataset.task;
            move.elements.status.value = to;
            move.submit();
        });
    }

    // Create form: only the chosen client's contracts.
    var client = document.getElementById('tkClient'), contract = document.getElementById('tkContract');
    if (client && contract) {
        var all = Array.from(contract.options).map(function (o) { return o.cloneNode(true); });
        var fit = function () {
            var keep = contract.value;
            contract.replaceChildren.apply(contract, all.filter(function (o) { return !o.dataset.client || o.dataset.client === client.value; }).map(function (o) { return o.cloneNode(true); }));
            contract.value = keep;
            if (contract.selectedIndex < 0) { contract.selectedIndex = 0; }
        };
        client.addEventListener('change', fit);
        fit();
    }
    // Dialogs on the task page, and the progress slider.
    document.querySelectorAll('[data-open]').forEach(function (button) { button.addEventListener('click', function () { document.getElementById(button.dataset.open).showModal(); }); });
    document.querySelectorAll('.tk-dialog [data-close]').forEach(function (button) { button.addEventListener('click', function () { button.closest('dialog').close(); }); });
    document.querySelectorAll('.tk-slider input[type=range]').forEach(function (range) { range.addEventListener('input', function () { range.closest('form').querySelector('output').textContent = range.value + '%'; }); });
    var ask = new URLSearchParams(location.search).get('ask'), box = ask && document.getElementById('tk-' + ask);
    if (box && box.showModal) { box.showModal(); }
});
</script>
