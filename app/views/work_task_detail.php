<?php
declare(strict_types=1);

/** One task: progress, steps, people, money, history. Included by work_tasks.php with $tkTask. */
$tkId = (int) $tkTask['id'];
$tkOpen = in_array($tkTask['status'], WORK_TASK_OPEN, true);
$tkSteps = db()->prepare('SELECT s.*, u.name AS staff_name, (SELECT COUNT(*) FROM task_invoices i WHERE i.stage_id = s.id AND i.status <> \'cancelled\') AS invoiced FROM task_stages s LEFT JOIN users u ON u.id = ' . ($hasStageAssignment ? 's.assigned_staff_user_id' : 'NULL') . ' WHERE s.task_id = ? AND s.company_id = ? ORDER BY s.sequence_no, s.id');
$tkSteps->execute([$tkId, $companyId]);
$tkSteps = $tkSteps->fetchAll(PDO::FETCH_ASSOC);
[$tkStepTotal, $tkStepDone] = work_task_steps_done($tkSteps);
$tkProgress = work_task_progress($tkTask, $tkStepTotal, $tkStepDone);
$tkDueNow = work_task_due($tkTask);
[$tkStatusLabel, $tkStatusIcon, $tkStatusColour] = work_task_state($tkTask);
$tkWaiting = work_task_waiting($tkTask);
[$tkPriorityLabel, $tkPriorityColour] = WORK_TASK_PRIORITY[$tkTask['priority']] ?? ['Normal', 'blue'];
$tkPeople = $taskAssigneesMap[$tkId] ?? [];
$tkBills = db()->prepare("SELECT id, invoice_no, total_amount, amount, status, issued_on FROM task_invoices WHERE task_id = ? AND company_id = ? AND status <> 'cancelled' ORDER BY id DESC");
$tkBills->execute([$tkId, $companyId]);
$tkBills = $tkBills->fetchAll(PDO::FETCH_ASSOC);
require_once __DIR__ . '/../advance_engine.php';
$tkAdvance = task_advance_posted($companyId, $tkId);
$tkHidden = static fn(string $action): string => $tkToken . $tkBackField($tkId) . '<input type="hidden" name="action" value="' . $action . '"><input type="hidden" name="task_id" value="' . $tkId . '">';
$tkLoad = array_column($tkStats['staff'], 'total', 'user_id');
$whTimer = work_timer_running($adminId);
require __DIR__ . '/work_timer_bar.php';
?>
<div class="tk-head">
    <a class="button secondary" href="<?= e($tkUrl()) ?>">All tasks</a>
    <div class="tk-actions tk-push">
        <?= $tkButtons($tkTask, false) ?>
        <?php if ($tkWaiting && work_task_can_review($tkTask)): ?><button type="button" class="button tk-soft-amber" data-open="tk-return"><?= icon('reconcile') ?>Send back</button><?php endif; ?>
        <a class="button tk-soft-blue" href="<?= e($tkUrl(['mode' => 'edit', 'task_id' => $tkId])) ?>"><?= icon('edit') ?>Edit</a>
        <?php if ($tkOpen && $hasTermination): ?><button type="button" class="button tk-soft-red" data-open="tk-terminate"><?= icon('close') ?>Terminate</button><?php endif; ?>
    </div>
</div>

<section class="mbw-card tk-hero is-<?= $tkStatusColour ?>">
    <svg class="tk-ring" viewBox="0 0 42 42" role="img" aria-label="<?= $tkProgress ?>% done"><circle cx="21" cy="21" r="15.9155" fill="none" style="stroke:var(--tone-100)" stroke-width="5"/><circle class="tk-arc is-<?= $tkProgress >= 100 ? 'green' : ($tkProgress >= 50 ? 'blue' : 'amber') ?>" cx="21" cy="21" r="15.9155" fill="none" stroke-width="5" stroke-dasharray="<?= $tkProgress ?> <?= 100 - $tkProgress ?>" stroke-dashoffset="25"/><text x="21" y="21.6" text-anchor="middle" dominant-baseline="middle"><?= $tkProgress ?>%</text></svg>
    <div>
        <h2><?= e((string) $tkTask['title']) ?></h2>
        <p><?= e((string) $tkTask['organization_name']) ?></p>
        <div class="tk-row"><?= work_task_pill($tkStatusColour, $tkStatusLabel, $tkStatusIcon) ?><?= work_task_pill($tkPriorityColour, $tkPriorityLabel . ' priority') ?><?= $tkDueNow ? work_task_pill($tkDueNow[0], $tkDueNow[1], 'calendar') : '' ?></div>
        <?php if (trim((string) $tkTask['description']) !== ''): ?><p class="tk-text"><?= nl2br(e((string) $tkTask['description'])) ?></p><?php endif; ?>
        <?php if ($tkTask['status'] === 'terminated'): ?><p class="tk-late">Reason: <?= e((string) ($tkTask['termination_reason'] ?? '')) ?></p><?php endif; ?>
    </div>
    <?php if ($tkOpen && $hasProgressColumn): ?>
        <form method="post" class="tk-slider"><?= $tkHidden('update_task_progress') ?>
            <label>Progress <output><?= $tkProgress ?>%</output><input type="range" name="progress_percent" min="0" max="100" step="5" value="<?= $tkProgress ?>"></label>
            <button class="button tk-blue"><?= icon('save') ?>Save progress</button>
        </form>
    <?php endif; ?>
</section>

<div class="tk-detail">
    <div>
        <section class="mbw-card tk-part">
            <h2><span class="mbw-chip tone-green"><?= icon('layers') ?></span>Steps<?php if ($tkStepTotal): ?> <i><?= $tkStepDone ?> of <?= $tkStepTotal ?> done</i><?php endif; ?></h2>
            <?php if ($tkSteps === []): ?><p>No steps yet. Add the first one below.</p><?php endif; ?>
            <ol class="tk-steps">
                <?php foreach ($tkSteps as $step): $stepDone = $step['status'] === 'completed'; ?>
                    <li class="<?= $stepDone ? 'is-done' : '' ?>">
                        <?php if (!$stepDone && $tkOpen): ?>
                            <form method="post"><?= $tkHidden('complete_stage') ?><input type="hidden" name="stage_id" value="<?= (int) $step['id'] ?>"><button class="tk-tick" title="Mark done" aria-label="Mark <?= e((string) $step['stage_name']) ?> done"></button></form>
                        <?php else: ?><span class="tk-tick <?= $stepDone ? 'is-on' : '' ?>"><?= $stepDone ? icon('check') : '' ?></span><?php endif; ?>
                        <div><b><?= e((string) $step['stage_name']) ?></b><small><?= e(implode(', ', array_filter([
                            $step['staff_name'] ? (string) $step['staff_name'] : '',
                            (float) $step['stage_fee'] > 0 ? 'fee ' . $tkMoney((float) $step['stage_fee']) : '',
                            (int) $step['invoiced'] > 0 ? 'invoiced' : '',
                            $stepDone && $step['completed_at'] ? 'done ' . app_date(substr((string) $step['completed_at'], 0, 10)) : '',
                        ]))) ?></small></div>
                        <?php if ($tkOpen): ?><span class="tk-actions">
                            <?php if (!$stepDone && $hasStageAssignment): ?>
                                <form method="post" class="tk-step-staff no-search"><?= $tkHidden('assign_stage_staff') ?><input type="hidden" name="stage_id" value="<?= (int) $step['id'] ?>"><select name="assigned_staff_user_id" aria-label="Who does this step" onchange="this.form.submit()"><option value="0">Nobody</option><?php foreach ($staffUsers as $person): ?><option value="<?= (int) $person['id'] ?>" <?= (int) $step['assigned_staff_user_id'] === (int) $person['id'] ? 'selected' : '' ?>><?= e(work_person_label($person)) ?></option><?php endforeach; ?></select></form>
                            <?php endif; ?>
                            <?php if ($stepDone && (int) $step['invoiced'] === 0): ?><form method="post"><?= $tkHidden('reopen_stage') ?><input type="hidden" name="stage_id" value="<?= (int) $step['id'] ?>"><button class="tk-icon is-amber" title="Not done yet" aria-label="Open <?= e((string) $step['stage_name']) ?> again"><?= icon('reconcile') ?></button></form><?php endif; ?>
                            <?php if (!$stepDone && (int) $step['invoiced'] === 0): ?><form method="post" data-confirm="Remove this step?"><?= $tkHidden('remove_stage') ?><input type="hidden" name="stage_id" value="<?= (int) $step['id'] ?>"><button class="tk-icon is-red" title="Remove" aria-label="Remove <?= e((string) $step['stage_name']) ?>"><?= icon('trash') ?></button></form><?php endif; ?>
                        </span><?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ol>
            <?php if ($tkOpen): ?>
                <form method="post" class="tk-add no-search"><?= $tkHidden('add_task_stage') ?><input type="hidden" name="sequence_no" value="<?= $tkSteps ? (int) max(array_column($tkSteps, 'sequence_no')) + 1 : 1 ?>">
                    <label>New step<input type="text" name="stage_name" maxlength="190" required></label>
                    <label>Fee<input type="number" name="stage_fee" min="0" step="0.01" value="0"></label>
                    <?php if ($hasStageAssignment): ?><label>Staff<select name="assigned_staff_user_id"><option value="0">Nobody yet</option><?php foreach ($staffUsers as $person): ?><option value="<?= (int) $person['id'] ?>"><?= e(work_person_label($person)) ?></option><?php endforeach; ?></select></label><?php endif; ?>
                    <button class="button tk-soft-green"><?= icon('plus') ?>Add step</button>
                </form>
            <?php endif; ?>
        </section>

        <?php if (work_desk_ready()) { $notesTask = $tkId; $notesHidden = $tkHidden('add_task_note'); $notesUser = $adminId; require __DIR__ . '/work_task_notes.php'; } ?>

        <section class="mbw-card tk-part">
            <h2><span class="mbw-chip tone-gray"><?= icon('history') ?></span>History</h2>
            <ul class="tk-history">
                <?php foreach (work_task_history($tkId) as $entry): ?>
                    <li><?= $entry['name'] ? work_task_avatar((int) $entry['actor_id'], (string) $entry['name']) : '<span class="tk-face f7">-</span>' ?><div><?= e((string) $entry['details']) ?><small><?= e(($entry['name'] ? $entry['name'] . ', ' : '') . app_date(substr((string) $entry['created_at'], 0, 10)) . ' ' . date('g:i a', strtotime((string) $entry['created_at']))) ?></small></div></li>
                <?php endforeach; ?>
            </ul>
        </section>
    </div>

    <aside>
        <?php if ($hasTaskAssignment): ?>
        <section class="mbw-card tk-part">
            <h2><span class="mbw-chip tone-purple"><?= icon('users') ?></span>Staff</h2>
            <?php if ($tkPeople === []): ?><p>Nobody is assigned yet.</p><?php endif; ?>
            <ul class="tk-history"><?php foreach ($tkPeople as $person): ?><li><?= work_task_avatar($person['user_id'], $person['name'], $person['is_lead']) ?><div><b><?= e($person['name']) ?></b><small><?= $person['is_lead'] ? 'Lead' : 'Member' ?></small></div></li><?php endforeach; ?></ul>
            <?php if ($tkOpen): ?><div class="tk-row"><button type="button" class="button tk-soft-violet" data-open="tk-assign"><?= icon('users') ?>Change staff</button><?php if ($tkPeople !== []): ?><button type="button" class="button tk-soft-amber" data-open="tk-replace"><?= icon('handshake') ?>Hand over</button><?php endif; ?></div><?php endif; ?>
        </section>
        <?php endif; ?>
        <?php if (work_review_ready()): ?>
        <section class="mbw-card tk-part">
            <h2><span class="mbw-chip tone-teal"><?= icon('documents') ?></span>Review</h2>
            <dl class="tk-sums">
                <div><dt>Reviewer</dt><dd><?= e((int) ($tkTask['reviewer_user_id'] ?? 0) > 0 ? work_notice_name((int) $tkTask['reviewer_user_id']) : 'Super Admin') ?></dd></div>
                <?php if (!empty($tkTask['submitted_at'])): ?><div><dt>Submitted</dt><dd><?= e(($tkTask['submitted_by'] ? work_notice_name((int) $tkTask['submitted_by']) . ', ' : '') . app_date(substr((string) $tkTask['submitted_at'], 0, 10))) ?></dd></div><?php endif; ?>
                <?php if (!empty($tkTask['reviewed_at'])): ?><div><dt>Reviewed</dt><dd><?= e(work_notice_name((int) $tkTask['reviewed_by']) . ', ' . app_date(substr((string) $tkTask['reviewed_at'], 0, 10))) ?></dd></div><?php endif; ?>
            </dl>
            <?php if ($tkOpen): ?><p><?= $tkWaiting ? 'Waiting to be reviewed.' : 'Not submitted yet.' ?> The invoice can be issued after the review.</p><?php endif; ?>
        </section>
        <?php endif; ?>
        <section class="mbw-card tk-part">
            <h2><span class="mbw-chip tone-teal"><?= icon('wallet') ?></span>Money</h2>
            <dl class="tk-sums">
                <div><dt>Total fee</dt><dd><?= e($tkMoney((float) $tkTask['quoted_fee'])) ?></dd></div>
                <div><dt>Invoiced</dt><dd><?= e($tkMoney((float) $tkTask['invoiced_total'])) ?></dd></div>
                <div><dt>Not invoiced yet</dt><dd><b><?= e($tkMoney((float) $tkTask['quoted_fee'] - (float) $tkTask['invoiced_total'])) ?></b></dd></div>
                <?php if ($tkAdvance > 0): ?><div><dt>Advance received</dt><dd><?= e($tkMoney($tkAdvance)) ?></dd></div><?php endif; ?>
            </dl>
            <?php foreach ($tkBills as $bill): ?><p><a href="<?= e(url('admin/invoice.php?action=view&id=' . (int) $bill['id'])) ?>"><?= e((string) $bill['invoice_no']) ?></a> <?= e($tkMoney((float) ($bill['total_amount'] ?: $bill['amount']))) ?>, <?= e((string) $bill['status']) ?></p><?php endforeach; ?>
            <?php $tkAsked = work_proforma_of_task($companyId, $tkId); $tkToBill = $tkTask['status'] === 'completed' ? array_values(array_filter(work_unbilled($companyId), static fn(array $l): bool => (int) $l['task_id'] === $tkId)) : []; ?>
            <div class="tk-row">
                <?php if ($tkToBill !== []): ?><?= work_invoice_button($tkId, (int) $tkToBill[0]['stage_id']) ?><?php endif; ?>
                <?php if ($tkAsked): ?><a class="button tk-soft-violet" target="_blank" rel="noopener" href="<?= e(url('admin/workspace.php?view=invoices&print=1&proforma_id=' . (int) $tkAsked['id'])) ?>"><?= icon('documents') ?><?= e((string) $tkAsked['proforma_no']) ?></a>
                <?php elseif (work_proforma_ready() && $tkBills === [] && !in_array($tkTask['status'], ['cancelled', 'terminated'], true)): ?><a class="button tk-soft-violet" href="<?= e(url('admin/workspace.php?view=invoices&mode=proforma&task_id=' . $tkId)) ?>"><?= icon('documents') ?>Proforma invoice</a><?php endif; ?>
            </div>
            <?php if ($tkTask['status'] === 'completed' && (float) $tkTask['quoted_fee'] <= 0 && $tkBills === []): ?><p>No fee is written on this task. Press Edit to add it, then issue the invoice.</p><?php endif; ?>
            <?php if ($tkOpen && $tkAdvance <= 0): ?><button type="button" class="button tk-soft-green" data-open="tk-advance"><?= icon('coins') ?>Record advance</button><?php endif; ?>
        </section>
        <section class="mbw-card tk-part">
            <h2><span class="mbw-chip tone-blue"><?= icon('timesheets') ?></span>Time spent</h2>
            <?php $tkHours = work_task_hours($tkId); $tkHoursAll = array_sum(array_map('floatval', array_column($tkHours, 'hours'))); ?>
            <?php if ($tkHours === []): ?><p>No hours yet. Whoever does the task presses Start timer, or fills in Timesheets.</p><?php else: ?>
            <dl class="tk-sums">
                <?php foreach ($tkHours as $line): ?><div><dt><?= e((string) $line['name']) ?></dt><dd><?= e(work_minutes_text((int) round((float) $line['hours'] * 60))) ?></dd></div><?php endforeach; ?>
                <div><dt><b>Total</b></dt><dd><b><?= e(work_minutes_text((int) round($tkHoursAll * 60))) ?></b></dd></div>
                <?php if ((float) $tkTask['quoted_fee'] > 0 && $tkHoursAll >= 1): ?><div><dt>Fee per hour</dt><dd><?= e($tkMoney((float) $tkTask['quoted_fee'] / $tkHoursAll)) ?></dd></div><?php endif; ?>
            </dl>
            <?php endif; ?>
            <?php if ($tkOpen && !$tkWaiting && work_desk_ready() && (int) ($whTimer['task_id'] ?? 0) !== $tkId && in_array(work_task_for_staff($tkId, $adminId, $companyId)['part'] ?? '', ['full', 'step'], true)): ?><form method="post"><?= $tkHidden('timer_start') ?><button class="button tk-soft-green"><?= icon('timesheets') ?>Start timer</button></form><?php endif; ?>
        </section>
        <section class="mbw-card tk-part">
            <h2><span class="mbw-chip tone-amber"><?= icon('calendar') ?></span>Dates and links</h2>
            <dl class="tk-sums">
                <div><dt>Task number</dt><dd>T<?= $tkId ?></dd></div>
                <div><dt>Start</dt><dd><?= $tkTask['start_date'] ? e(app_date((string) $tkTask['start_date'])) : 'Not set' ?></dd></div>
                <div><dt>Due</dt><dd><?= $tkTask['due_date'] ? e(app_date((string) $tkTask['due_date'])) : 'Not set' ?></dd></div>
                <?php if ($tkRepeat = work_repeat_of((int) ($tkTask['repeat_id'] ?? 0))): ?><div><dt>Repeats</dt><dd><?= e($tkRepeat['words']) ?></dd></div><div><dt>Next one starts</dt><dd><?= e(app_date($tkRepeat['next_on'])) ?></dd></div><?php if ($tkRepeat['next_due']): ?><div><dt>Next due</dt><dd><b><?= e(app_date($tkRepeat['next_due'])) ?></b></dd></div><?php endif; ?><?php endif; ?>
                <?php if ($tkTask['completed_at']): ?><div><dt>Completed</dt><dd><?= e(app_date(substr((string) $tkTask['completed_at'], 0, 10))) ?></dd></div><?php endif; ?>
                <?php if ($tkTask['team_name']): ?><div><dt>Team</dt><dd><?= e((string) $tkTask['team_name']) ?></dd></div><?php endif; ?>
                <?php if ($tkTask['contract_no']): ?><div><dt>Contract</dt><dd><?= e((string) $tkTask['contract_no']) ?></dd></div><?php endif; ?>
                <?php if (!empty($tkTask['linked_agreement_id'])): ?><div><dt>Agreement</dt><dd><a href="<?= e(url('admin/agreement-builder.php?id=' . (int) $tkTask['linked_agreement_id'])) ?>"><?= e((string) $tkTask['linked_agreement_no']) ?></a></dd></div><?php endif; ?>
                <div><dt>Created by</dt><dd><?= e((string) ($tkTask['created_by_name'] ?? '–')) ?></dd></div>
            </dl>
            <?php if (work_desk_ready()): ?>
                <?php if (!empty($tkTask['repeat_id'])): ?><a class="button tk-soft-blue" href="<?= e(url('admin/workspace.php?view=repeats&repeat_id=' . (int) $tkTask['repeat_id'])) ?>"><?= icon('reconcile') ?>This task repeats</a>
                <?php else: ?><a class="button tk-soft-blue" href="<?= e(url('admin/workspace.php?view=repeats&mode=new&from_task=' . $tkId)) ?>"><?= icon('reconcile') ?>Repeat this task</a><?php endif; ?>
            <?php endif; ?>
        </section>
    </aside>
</div>

<?php if ($tkWaiting && work_task_can_review($tkTask)): ?>
<dialog class="tk-dialog" id="tk-return"><form method="post"><?= $tkHidden('return_task') ?><h2>Send back for correction</h2><label>What has to be corrected?<textarea name="body" rows="3" required></textarea></label><div class="tk-row"><button class="button tk-amber"><?= icon('reconcile') ?>Send back</button><button type="button" class="button secondary" data-close>Cancel</button></div></form></dialog>
<?php endif; ?>
<?php if ($tkOpen): ?>
<dialog class="tk-dialog" id="tk-assign"><form method="post"><?= $tkHidden('assign_task_staff') ?><h2>Who will do this task</h2><?php $tkPeopleIds = array_column($tkPeople, 'user_id'); require __DIR__ . '/work_task_people.php'; ?><div class="tk-row"><button class="button tk-green"><?= icon('save') ?>Save</button><button type="button" class="button secondary" data-close>Cancel</button></div></form></dialog>
<?php if ($tkPeople !== []): ?><dialog class="tk-dialog" id="tk-replace"><form method="post" class="no-search"><?= $tkHidden('replace_task_staff') ?><h2>Hand over to another person</h2><p>The new person gets the progress so far and your note.</p>
    <label>From<select name="from_user_id" required><?php foreach ($tkPeople as $person): ?><option value="<?= $person['user_id'] ?>"><?= e($person['name']) ?></option><?php endforeach; ?></select></label>
    <label>To<select name="to_user_id" required><option value="">Select staff</option><?php foreach ($staffUsers as $person): ?><?php if (!in_array((int) $person['id'], array_column($tkPeople, 'user_id'), true)): ?><option value="<?= (int) $person['id'] ?>"><?= e(work_person_label($person)) ?></option><?php endif; ?><?php endforeach; ?></select></label>
    <label><span>Note <i>optional</i></span><textarea name="handoff_note" rows="3"></textarea></label>
    <div class="tk-row"><button class="button tk-amber"><?= icon('handshake') ?>Hand over</button><button type="button" class="button secondary" data-close>Cancel</button></div></form></dialog><?php endif; ?>
<dialog class="tk-dialog" id="tk-advance"><form method="post"><?= $tkHidden('record_advance') ?><h2>Record advance</h2><p>This posts a receipt voucher in your books.</p>
    <label>Amount<input type="number" name="advance_amount" min="0.01" step="0.01" required></label><label>Paid by<input type="text" name="advance_method" value="Cash" maxlength="60"></label><label>Received on<input type="date" name="advance_date" value="<?= e(date('Y-m-d')) ?>" required></label>
    <div class="tk-row"><button class="button tk-green"><?= icon('coins') ?>Record advance</button><button type="button" class="button secondary" data-close>Cancel</button></div></form></dialog>
<?php if ($hasTermination): ?><dialog class="tk-dialog" id="tk-terminate"><form method="post"><?= $tkHidden('terminate_task') ?><h2>Terminate this task</h2><p>Work stops here and it cannot be opened again. Finished steps can still be invoiced.</p>
    <label>Reason<textarea name="termination_reason" rows="3" required></textarea></label><label><span>Compensation to claim <i>optional</i></span><input type="number" name="termination_compensation" min="0" step="0.01"></label>
    <div class="tk-row"><button class="button tk-red"><?= icon('close') ?>Terminate task</button><button type="button" class="button secondary" data-close>Cancel</button></div></form></dialog><?php endif; ?>
<?php endif; ?>
