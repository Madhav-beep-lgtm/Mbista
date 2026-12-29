<?php
declare(strict_types=1);

/**
 * The staff member's own tasks: the list, or one task with its notes and hours
 * ($mineOne). Included by staff/index.php, which loads the lists and handles the forms.
 */
$mineToday = date('Y-m-d');
$mineWeek = date('Y-m-d', strtotime('+7 days'));
// Work this person only reviews is kept apart from work they do.
$mineReview = array_filter($myTasks, static fn(array $t): bool => work_task_waiting($t) && work_task_can_review($t));
$mineOwn = array_filter($myTasks, static fn(array $t): bool => (int) ($t['reviewer_user_id'] ?? 0) !== $staffId || work_task_given_to($t, $staffId));
$mineOpen = array_filter($mineOwn, static fn(array $t): bool => in_array($t['status'], WORK_TASK_OPEN, true) && !work_task_waiting($t));
$mineSets = [
    'open' => $mineOpen,
    'late' => array_filter($mineOpen, static fn(array $t): bool => !empty($t['due_date']) && $t['due_date'] < $mineToday),
    'week' => array_filter($mineOpen, static fn(array $t): bool => !empty($t['due_date']) && $t['due_date'] >= $mineToday && $t['due_date'] <= $mineWeek),
    'sent' => array_filter($mineOwn, 'work_task_waiting'),
    'finished' => array_filter($mineOwn, static fn(array $t): bool => !in_array($t['status'], WORK_TASK_OPEN, true)),
];
if ($mineReview !== [] || array_filter($myTasks, static fn(array $t): bool => (int) ($t['reviewer_user_id'] ?? 0) === $staffId) !== []) {
    $mineSets = ['review' => $mineReview] + $mineSets;
}
$mineShow = isset($mineSets[$_GET['show'] ?? '']) ? (string) $_GET['show'] : ($mineReview !== [] ? 'review' : 'open');
$mineTasks = $mineSets[$mineShow];
if ($mineShow !== 'finished') {
    // What is due first comes first; no due date goes last.
    usort($mineTasks, static fn(array $a, array $b): int => [($a['due_date'] ?: '9999'), (int) $b['id']] <=> [($b['due_date'] ?: '9999'), (int) $a['id']]);
}
$mineDesk = work_desk_ready();
$whTimer = work_timer_running($staffId);
$mineNotes = [];
if ($mineDesk && $myTasks !== []) {
    $mineNotes = db()->query('SELECT task_id, COUNT(*) FROM client_task_notes WHERE task_id IN (' . implode(',', array_map('intval', array_column($myTasks, 'id'))) . ') GROUP BY task_id')->fetchAll(PDO::FETCH_KEY_PAIR);
}
$mineUrl = static fn(int $taskId): string => url('staff/index.php?view=tasks&task_id=' . $taskId);
// On a task's own page the forms come back to it.
$mineField = static fn(string $action, int $taskId): string => '<input type="hidden" name="csrf_token" value="' . e(csrf_token()) . '"><input type="hidden" name="action" value="' . $action . '"><input type="hidden" name="task_id" value="' . $taskId . '"><input type="hidden" name="return_task" value="' . ($mineOne ? $taskId : 0) . '">';
?>
<div class="tk-page">
    <?php require __DIR__ . '/work_timer_bar.php'; ?>
    <?php if ($mineOne): ?>
        <div class="tk-head"><a class="button secondary" href="<?= e(url('staff/index.php?view=tasks')) ?>">All my tasks</a></div>
    <?php else: ?>
    <section class="tk-kpis">
        <?php foreach (array_intersect_key(['review' => ['teal', 'documents', 'For you to review'], 'open' => ['blue', 'tasks', 'Open tasks'], 'week' => ['amber', 'calendar', 'Due in 7 days'], 'late' => ['red', 'bell', 'Late'], 'sent' => ['violet', 'documents', 'Waiting for review'], 'finished' => ['green', 'badge-check', 'Finished']], $mineSets) as $key => [$colour, $kpiIcon, $label]): ?>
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

    <?php if ($mineTasks === []): ?><section class="mbw-card"><p class="tk-empty"><?= ['review' => 'Nothing is waiting for your review.', 'sent' => 'None of your work is waiting for review.', 'open' => 'You have no open tasks.', 'late' => 'Nothing is late.', 'week' => 'Nothing is due in the next 7 days.', 'finished' => 'No finished tasks yet.'][$mineShow] ?></p></section><?php endif; ?>
    <?php endif; ?>
    <div class="<?= $mineOne ? 'tk-two' : 'tk-cards' ?>" style="align-items:start">
        <?php foreach ($mineOne ? [$mineOne] : array_slice($mineTasks, 0, 100) as $task):
            $mineId = (int) $task['id'];
            $steps = $stagesByTask[$mineId] ?? [];
            [$stepTotal, $stepDone] = work_task_steps_done($steps);
            $progress = work_task_progress($task, $stepTotal, $stepDone);
            $due = work_task_due($task);
            $people = $taskAssigneesMap[$mineId] ?? [];
            $isWaiting = work_task_waiting($task);
            $isOpen = in_array($task['status'], WORK_TASK_OPEN, true) && !$isWaiting;
            $canReview = $isWaiting && work_task_can_review($task);
            $isFull = work_task_part($task, array_map(static fn(array $a): int => (int) $a['user_id'], $people), $steps, $staffId, $myTeamIds);
            $isMine = $isFull !== '';
            $isFull = $isFull === 'full';
            $isTimed = $whTimer && (int) $whTimer['task_id'] === $mineId;
            [$statusLabel, $statusIcon, $statusColour] = work_task_state($task);
            [$priorityLabel, $priorityColour] = WORK_TASK_PRIORITY[$task['priority']] ?? ['Normal', 'blue'];
        ?>
        <article class="mbw-card tk-mine is-<?= $statusColour ?>">
            <div class="tk-row"><?= work_task_pill($statusColour, $statusLabel, $statusIcon) ?><?= work_task_pill($priorityColour, $priorityLabel . ' priority') ?><?= $due ? work_task_pill($due[0], $due[1], 'calendar') : '' ?></div>
            <h2><?php if ($mineOne): ?><?= e((string) $task['title']) ?><?php else: ?><a href="<?= e($mineUrl($mineId)) ?>"><?= e((string) $task['title']) ?></a><?php endif; ?></h2>
            <p><?= e((string) $task['organization_name']) ?><?= $task['contract_no'] ? ', contract ' . e((string) $task['contract_no']) : '' ?></p>
            <?php if ($repeats = work_repeat_of((int) ($task['repeat_id'] ?? 0))): ?><p><small><?= e($repeats['words']) ?>. Next one due <?= e(app_date($repeats['next_due'] ?: $repeats['next_on'])) ?>.</small></p><?php endif; ?>
            <?php if (trim((string) ($task['description'] ?? '')) !== ''): ?><p class="tk-text"><?= nl2br(e((string) $task['description'])) ?></p><?php endif; ?>
            <?php if ($people !== []): ?><div class="tk-row"><span class="tk-faces"><?php foreach ($people as $person): ?><?= work_task_avatar((int) $person['user_id'], (string) $person['name'], !empty($person['is_lead'])) ?><?php endforeach; ?></span><small><?= e(implode(', ', array_column($people, 'name'))) ?></small></div><?php endif; ?>
            <?php if ($isOpen && $isMine && $hasProgressColumn): ?>
                <form method="post" class="tk-slider"><?= $mineField('update_task_progress', $mineId) ?>
                    <label>Progress <output><?= $progress ?>%</output><input type="range" name="progress_percent" min="0" max="100" step="5" value="<?= $progress ?>"></label>
                    <button class="button tk-soft-blue"><?= icon('save') ?>Save</button>
                </form>
            <?php else: ?><div class="tk-progress"><?= work_task_bar($progress) ?><b><?= $progress ?>%</b></div><?php endif; ?>
            <?php if ($steps !== []): ?>
                <ol class="tk-steps">
                    <?php foreach ($steps as $step): $done = $step['status'] === 'completed'; $isMyStep = (int) ($step['assigned_staff_user_id'] ?? 0) === $staffId; ?>
                        <li class="<?= $done ? 'is-done' : '' ?>">
                            <?php if (!$done && $isOpen && ($isFull || $isMyStep)): ?><form method="post"><?= $mineField('complete_stage', $mineId) ?><input type="hidden" name="stage_id" value="<?= (int) $step['id'] ?>"><button class="tk-tick" title="Mark done" aria-label="Mark <?= e((string) $step['stage_name']) ?> done"></button></form>
                            <?php else: ?><span class="tk-tick <?= $done ? 'is-on' : '' ?>"><?= $done ? icon('check') : '' ?></span><?php endif; ?>
                            <div><b><?= e((string) $step['stage_name']) ?></b><?php if ($isMyStep): ?><small>Yours</small><?php endif; ?></div>
                        </li>
                    <?php endforeach; ?>
                </ol>
            <?php endif; ?>
            <div class="tk-row">
                <?php if ($isOpen && $isMine && $mineDesk): ?>
                    <?php if ($isTimed): ?><form method="post"><?= $mineField('timer_stop', $mineId) ?><button class="button tk-red"><?= icon('timesheets') ?>Stop timer</button></form>
                    <?php else: ?><form method="post"><?= $mineField('timer_start', $mineId) ?><button class="button tk-soft-green"><?= icon('timesheets') ?>Start timer</button></form><?php endif; ?>
                <?php endif; ?>
                <?php if ($isOpen && $isFull): ?>
                    <?php if ($task['status'] === 'on_hold'): ?><form method="post"><?= $mineField('resume_task', $mineId) ?><button class="button tk-soft-blue"><?= icon('reconcile') ?>Continue</button></form>
                    <?php elseif ($mineOne && $mineDesk): ?><button type="button" class="button tk-soft-violet" data-hold="mineHold"><?= icon('timesheets') ?>Put on hold</button><?php endif; ?>
                    <form method="post" data-confirm="Is all the work finished? It goes to the reviewer."><?= $mineField('complete_task', $mineId) ?><button class="button tk-green"><?= icon('check') ?>Submit for review</button></form>
                <?php endif; ?>
                <?php if ($isWaiting && $isFull): ?><form method="post"><?= $mineField('resume_task', $mineId) ?><button class="button tk-soft-blue"><?= icon('reconcile') ?>Take it back</button></form><?php endif; ?>
                <?php if ($canReview): ?>
                    <form method="post" data-confirm="Mark this work as reviewed and submitted? The task is then completed."><?= $mineField('approve_task', $mineId) ?><button class="button tk-green"><?= icon('check') ?>Reviewed and submitted</button></form>
                    <?php if ($mineOne): ?><button type="button" class="button tk-soft-amber" data-hold="mineReturn"><?= icon('reconcile') ?>Send back</button><?php else: ?><a class="button secondary" href="<?= e($mineUrl($mineId)) ?>">Open to check</a><?php endif; ?>
                <?php endif; ?>
                <?php if (!$mineOne && $mineDesk): $notes = (int) ($mineNotes[$mineId] ?? 0); ?><a class="button secondary" href="<?= e($mineUrl($mineId)) ?>#notes"><?= icon('messages') ?><?= $notes > 0 ? $notes . ($notes === 1 ? ' note' : ' notes') : 'Add note' ?></a><?php endif; ?>
            </div>
            <?php if ($isWaiting && !$canReview): ?><small>Waiting for <?= e((int) ($task['reviewer_user_id'] ?? 0) > 0 ? work_notice_name((int) $task['reviewer_user_id']) : 'the Super Admin') ?> to review it.</small><?php endif; ?>
            <?php if ($isOpen && !$isMine): ?><small>You review this task when the work is submitted.</small><?php elseif ($isOpen && !$isFull): ?><small>Only the step marked Yours is given to you.</small><?php endif; ?>
        </article>
        <?php if ($mineOne): ?>
        <div style="display:grid;gap:14px">
            <?php if ($mineDesk) { $notesTask = $mineId; $notesHidden = $mineField('add_task_note', $mineId); $notesUser = $staffId; require __DIR__ . '/work_task_notes.php'; } ?>
            <?php if ($mineHours = work_task_hours($mineId)): ?>
            <section class="mbw-card tk-part">
                <h2><span class="mbw-chip tone-green"><?= icon('timesheets') ?></span>Time spent</h2>
                <dl class="tk-sums"><?php foreach ($mineHours as $line): ?><div><dt><?= e((string) $line['name']) ?></dt><dd><?= e(work_minutes_text((int) round((float) $line['hours'] * 60))) ?></dd></div><?php endforeach; ?></dl>
            </section>
            <?php endif; ?>
        </div>
        <?php if ($canReview): ?>
        <dialog class="tk-dialog" id="mineReturn"><form method="post"><?= $mineField('return_task', $mineId) ?><h2>Send back for correction</h2><label>What has to be corrected?<textarea name="body" rows="3" required></textarea></label><div class="tk-row"><button class="button tk-amber"><?= icon('reconcile') ?>Send back</button><button type="button" class="button secondary" data-close>Cancel</button></div></form></dialog>
        <?php endif; ?>
        <?php if ($isOpen && $isFull && $mineDesk): ?>
        <dialog class="tk-dialog" id="mineHold"><form method="post"><?= $mineField('hold_task', $mineId) ?><h2>Put on hold</h2><label>Why does it have to wait?<textarea name="body" rows="3" required placeholder="For example: waiting for the client's bank statement"></textarea></label><div class="tk-row"><button class="button tk-violet"><?= icon('timesheets') ?>Put on hold</button><button type="button" class="button secondary" data-close>Cancel</button></div></form></dialog>
        <?php endif; ?>
        <?php endif; ?>
        <?php endforeach; ?>
    </div>
</div>
<script>
document.querySelectorAll('.tk-slider input[type=range]').forEach(function (range) { range.addEventListener('input', function () { range.closest('form').querySelector('output').textContent = range.value + '%'; }); });
(function () {
    var open = document.querySelector('[data-hold]'), box = open && document.getElementById(open.dataset.hold);
    if (!box || !open) { return; }
    open.addEventListener('click', function () { box.showModal(); });
    box.querySelector('[data-close]').addEventListener('click', function () { box.close(); });
})();
</script>
