<?php
declare(strict_types=1);

/** The staff member's own tasks. Included by staff/index.php, which loads the lists and handles the forms. */
$mineToday = date('Y-m-d');
$mineWeek = date('Y-m-d', strtotime('+7 days'));
$mineOpen = array_filter($myTasks, static fn(array $t): bool => in_array($t['status'], WORK_TASK_OPEN, true));
$mineSets = [
    'open' => $mineOpen,
    'late' => array_filter($mineOpen, static fn(array $t): bool => !empty($t['due_date']) && $t['due_date'] < $mineToday),
    'week' => array_filter($mineOpen, static fn(array $t): bool => !empty($t['due_date']) && $t['due_date'] >= $mineToday && $t['due_date'] <= $mineWeek),
    'finished' => array_filter($myTasks, static fn(array $t): bool => !in_array($t['status'], WORK_TASK_OPEN, true)),
];
$mineShow = isset($mineSets[$_GET['show'] ?? '']) ? (string) $_GET['show'] : 'open';
$mineTasks = $mineSets[$mineShow];
if ($mineShow !== 'finished') {
    // What is due first comes first; no due date goes last.
    usort($mineTasks, static fn(array $a, array $b): int => [($a['due_date'] ?: '9999'), (int) $b['id']] <=> [($b['due_date'] ?: '9999'), (int) $a['id']]);
}
$mineField = static fn(string $action, int $taskId): string => '<input type="hidden" name="csrf_token" value="' . e(csrf_token()) . '"><input type="hidden" name="action" value="' . $action . '"><input type="hidden" name="task_id" value="' . $taskId . '">';
?>
<div class="tk-page">
    <section class="tk-kpis">
        <?php foreach (['open' => ['blue', 'tasks', 'Open tasks'], 'week' => ['amber', 'calendar', 'Due in 7 days'], 'late' => ['red', 'bell', 'Late'], 'finished' => ['green', 'badge-check', 'Finished']] as $key => [$colour, $kpiIcon, $label]): ?>
            <a class="tk-kpi is-<?= $colour ?> <?= $mineShow === $key ? 'is-on' : '' ?>" href="<?= e(url('staff/index.php?view=tasks&show=' . $key)) ?>"><?= icon($kpiIcon) ?><span><?= $label ?></span><b><?= count($mineSets[$key]) ?></b></a>
        <?php endforeach; ?>
    </section>

    <?php if ($myHandoffs !== []): ?>
    <section class="mbw-card tk-part">
        <h2><span class="mbw-chip tone-amber"><?= icon('handshake') ?></span>Handed over to you</h2>
        <?php foreach ($myHandoffs as $handoff): ?>
            <details>
                <summary><b><?= e((string) $handoff['task_title']) ?></b> from <?= e((string) ($handoff['from_user_name'] ?? 'previous staff')) ?>, <?= e(app_date(substr((string) $handoff['created_at'], 0, 10))) ?></summary>
                <?php if (!empty($handoff['progress_summary'])): ?><p class="tk-text"><?= nl2br(e((string) $handoff['progress_summary'])) ?></p><?php endif; ?>
                <?php if (!empty($handoff['note'])): ?><p class="tk-text"><b>Note:</b> <?= nl2br(e((string) $handoff['note'])) ?></p><?php endif; ?>
            </details>
        <?php endforeach; ?>
    </section>
    <?php endif; ?>

    <?php if ($mineTasks === []): ?><section class="mbw-card"><p class="tk-empty"><?= ['open' => 'You have no open tasks.', 'late' => 'Nothing is late.', 'week' => 'Nothing is due in the next 7 days.', 'finished' => 'No finished tasks yet.'][$mineShow] ?></p></section><?php endif; ?>
    <div class="tk-cards">
        <?php foreach (array_slice($mineTasks, 0, 100) as $task):
            $mineId = (int) $task['id'];
            $steps = $stagesByTask[$mineId] ?? [];
            [$stepTotal, $stepDone] = work_task_steps_done($steps);
            $progress = work_task_progress($task, $stepTotal, $stepDone);
            $due = work_task_due($task);
            $people = $taskAssigneesMap[$mineId] ?? [];
            $isOpen = in_array($task['status'], WORK_TASK_OPEN, true);
            $isMyAssignment = (int) ($task['assigned_staff_user_id'] ?? 0) === $staffId
                || in_array($staffId, array_map(static fn(array $a): int => (int) $a['user_id'], $people), true)
                || in_array($staffId, array_map(static fn(array $s): int => (int) ($s['assigned_staff_user_id'] ?? 0), $steps), true);
            [$statusLabel, $statusIcon, $statusColour] = WORK_TASK_STATUS[$task['status']];
            [$priorityLabel, $priorityColour] = WORK_TASK_PRIORITY[$task['priority']] ?? ['Normal', 'blue'];
        ?>
        <article class="mbw-card tk-mine is-<?= $statusColour ?>">
            <div class="tk-row"><?= work_task_pill($statusColour, $statusLabel, $statusIcon) ?><?= work_task_pill($priorityColour, $priorityLabel . ' priority') ?><?= $due ? work_task_pill($due[0], $due[1], 'calendar') : '' ?></div>
            <h2><?= e((string) $task['title']) ?></h2>
            <p><?= e((string) $task['organization_name']) ?><?= $task['contract_no'] ? ', contract ' . e((string) $task['contract_no']) : '' ?></p>
            <?php if (trim((string) ($task['description'] ?? '')) !== ''): ?><p class="tk-text"><?= nl2br(e((string) $task['description'])) ?></p><?php endif; ?>
            <?php if ($people !== []): ?><div class="tk-row"><span class="tk-faces"><?php foreach ($people as $person): ?><?= work_task_avatar((int) $person['user_id'], (string) $person['name'], !empty($person['is_lead'])) ?><?php endforeach; ?></span><small><?= e(implode(', ', array_column($people, 'name'))) ?></small></div><?php endif; ?>
            <?php if ($isOpen && $hasProgressColumn && $isMyAssignment): ?>
                <form method="post" class="tk-slider"><?= $mineField('update_task_progress', $mineId) ?>
                    <label>Progress <output><?= $progress ?>%</output><input type="range" name="progress_percent" min="0" max="100" step="5" value="<?= $progress ?>"></label>
                    <button class="button tk-soft-blue"><?= icon('save') ?>Save</button>
                </form>
            <?php else: ?><div class="tk-progress"><?= work_task_bar($progress) ?><b><?= $progress ?>%</b></div><?php endif; ?>
            <?php if ($steps !== []): ?>
                <ol class="tk-steps">
                    <?php foreach ($steps as $step): $done = $step['status'] === 'completed'; ?>
                        <li class="<?= $done ? 'is-done' : '' ?>">
                            <?php if (!$done && $isOpen): ?><form method="post"><?= $mineField('complete_stage', $mineId) ?><input type="hidden" name="stage_id" value="<?= (int) $step['id'] ?>"><button class="tk-tick" title="Mark done" aria-label="Mark <?= e((string) $step['stage_name']) ?> done"></button></form>
                            <?php else: ?><span class="tk-tick <?= $done ? 'is-on' : '' ?>"><?= $done ? icon('check') : '' ?></span><?php endif; ?>
                            <div><b><?= e((string) $step['stage_name']) ?></b><?php if ((int) ($step['assigned_staff_user_id'] ?? 0) === $staffId): ?><small>Yours</small><?php endif; ?></div>
                        </li>
                    <?php endforeach; ?>
                </ol>
            <?php endif; ?>
            <?php if ($isOpen): ?><form method="post" data-confirm="Mark this whole task as completed?"><?= $mineField('complete_task', $mineId) ?><button class="button tk-green"><?= icon('check') ?>Complete task</button></form><?php endif; ?>
        </article>
        <?php endforeach; ?>
    </div>
</div>
<script>
document.querySelectorAll('.tk-slider input[type=range]').forEach(function (range) { range.addEventListener('input', function () { range.closest('form').querySelector('output').textContent = range.value + '%'; }); });
</script>
