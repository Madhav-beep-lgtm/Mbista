<?php
declare(strict_types=1);

/**
 * Finished work is checked before it counts as completed. Staff submit a task
 * for review; the Super Admin, or the reviewer the Super Admin named on that
 * task, marks it "Reviewed and submitted". Only then is it completed, and only
 * completed work can be invoiced (see voucher_billing_tasks()).
 * Nobody named as reviewer can approve a task that is given to them.
 */

/** How a task shows between "submitted" and "completed": label, icon, colour. */
const WORK_TASK_REVIEW = ['Waiting for review', 'documents', 'teal'];

/** New empty columns only. Tasks completed before this stay completed. */
function work_review_ensure_schema(): void
{
    if (table_exists('client_tasks') && !column_exists('client_tasks', 'submitted_at')) {
        db()->exec('ALTER TABLE `client_tasks` ADD COLUMN `reviewer_user_id` INT UNSIGNED DEFAULT NULL, ADD COLUMN `submitted_at` DATETIME DEFAULT NULL,
            ADD COLUMN `submitted_by` INT UNSIGNED DEFAULT NULL, ADD COLUMN `reviewed_at` DATETIME DEFAULT NULL, ADD COLUMN `reviewed_by` INT UNSIGNED DEFAULT NULL');
    }
    if (table_exists('work_task_repeats') && !column_exists('work_task_repeats', 'reviewer_user_id')) {
        db()->exec('ALTER TABLE `work_task_repeats` ADD COLUMN `reviewer_user_id` INT UNSIGNED DEFAULT NULL');
    }
}

function work_review_ready(): bool
{
    static $ready = null;

    return $ready ??= column_exists('client_tasks', 'submitted_at');
}

function work_task_row(int $taskId): ?array
{
    $stmt = db()->prepare('SELECT * FROM client_tasks WHERE id = ?');
    $stmt->execute([$taskId]);

    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** Submitted and not looked at yet. */
function work_task_waiting(array $task): bool
{
    return !empty($task['submitted_at']) && in_array((string) ($task['status'] ?? ''), WORK_TASK_OPEN, true);
}

/** [label, icon, colour] of a task as people see it. */
function work_task_state(array $task): array
{
    return work_task_waiting($task) ? WORK_TASK_REVIEW : (WORK_TASK_STATUS[$task['status']] ?? WORK_TASK_STATUS['new']);
}

function work_task_given_to(array $task, int $userId): bool
{
    return (int) ($task['assigned_staff_user_id'] ?? 0) === $userId || in_array($userId, task_assignee_ids((int) $task['id']), true);
}

/** May the signed-in person review this task? The Super Admin may also finish work nobody submitted. */
function work_task_can_review(array $task): bool
{
    $userId = (int) (current_user()['id'] ?? 0);
    if (user_is_super_admin()) {
        return true;
    }

    return $userId > 0 && (int) ($task['reviewer_user_id'] ?? 0) === $userId && !work_task_given_to($task, $userId);
}

/** Who has to look at it: the named reviewer, or every Super Admin. */
function work_task_reviewers(array $task): array
{
    $named = (int) ($task['reviewer_user_id'] ?? 0);
    if ($named > 0 && !work_task_given_to($task, $named) && work_notice_people([$named], 0) !== []) {
        return [$named];
    }

    return array_map('intval', db()->query("SELECT id FROM users WHERE role = 'admin' AND access_level = 'super_admin' AND status = 'active'")->fetchAll(PDO::FETCH_COLUMN));
}

/**
 * The reviewer chosen on the task form. Only the Super Admin may choose one.
 * Returns a sentence to add to the message, or ''.
 */
function work_task_set_reviewer(int $taskId, int $reviewerId): string
{
    $task = work_review_ready() && user_is_super_admin() ? work_task_row($taskId) : null;
    if (!$task) {
        return '';
    }
    $stmt = db()->prepare("SELECT name FROM users WHERE id = ? AND company_id = ? AND role IN ('staff', 'admin') AND status = 'active'");
    $stmt->execute([$reviewerId, (int) $task['company_id']]);
    $name = $reviewerId > 0 ? (string) $stmt->fetchColumn() : '';
    $own = $name !== '' && work_task_given_to($task, $reviewerId);
    db()->prepare('UPDATE client_tasks SET reviewer_user_id = ? WHERE id = ?')->execute([$name !== '' && !$own ? $reviewerId : null, $taskId]);

    return $own ? ' ' . $name . ' is doing this task, so the Super Admin will review it.' : '';
}

/** The work goes on, or stopped: it is no longer waiting for anybody. */
function work_review_clear(int $taskId): void
{
    if (work_review_ready()) {
        db()->prepare('UPDATE client_tasks SET submitted_at = NULL, submitted_by = NULL, reviewed_at = NULL, reviewed_by = NULL WHERE id = ?')->execute([$taskId]);
    }
}

/** Staff: "the work is finished, please check it". Returns [type, message]. */
function work_task_submit(int $taskId, int $userId): array
{
    if (!work_review_ready()) {
        return ['error', 'Deploy the accounting site first: it adds what the review needs.'];
    }
    $task = work_task_row($taskId);
    if (!$task || !in_array($task['status'], WORK_TASK_OPEN, true)) {
        return ['error', 'Only an open task can be submitted for review.'];
    }
    if (work_task_waiting($task)) {
        return ['info', 'This task is already waiting for review.'];
    }
    db()->prepare("UPDATE client_tasks SET status = 'in_progress', submitted_at = NOW(), submitted_by = ?, reviewed_at = NULL, reviewed_by = NULL WHERE id = ?")->execute([$userId ?: null, $taskId]);
    log_activity('client_task', $taskId, 'submitted', 'Submitted for review.', $userId ?: null);
    $timer = $userId > 0 ? work_timer_running($userId) : null;
    if ($timer && (int) $timer['task_id'] === $taskId) {
        work_timer_stop($userId);
    }
    $reviewers = work_task_reviewers($task);
    work_notice_review($taskId, $reviewers, $userId, 'Please review this work', 'submitted this work for your review:');
    $names = array_column(work_notice_people($reviewers, 0), 'name');

    return ['success', 'Submitted for review' . (count($names) === 1 ? ' to ' . $names[0] : '') . '. It is completed once it is marked reviewed.'];
}

/** The reviewer: "Reviewed and submitted". This is what completes a task. */
function work_task_approve(int $taskId, int $userId): array
{
    $task = work_task_row($taskId);
    if (!$task || !in_array($task['status'], WORK_TASK_OPEN, true)) {
        return ['error', 'Only an open task can be marked reviewed.'];
    }
    if (!work_task_can_review($task)) {
        return ['error', 'Only the Super Admin or the reviewer of this task can mark it reviewed.'];
    }
    if (!user_is_super_admin() && !work_task_waiting($task)) {
        return ['error', 'The work has to be submitted for review first.'];
    }
    db()->prepare("UPDATE client_tasks SET status = 'completed', completed_at = NOW()" . (work_review_ready() ? ', reviewed_at = NOW(), reviewed_by = ' . $userId : '') . ' WHERE id = ?')->execute([$taskId]);
    log_activity('client_task', $taskId, 'completed', 'Reviewed and submitted. Task completed.', $userId);
    work_notice_review($taskId, array_merge(task_assignee_ids($taskId), [(int) ($task['submitted_by'] ?? 0)]), $userId, 'Reviewed and submitted', 'reviewed your work. The task is completed:');

    return ['success', $task['title'] . ': reviewed and submitted. It can be invoiced now.' . work_repeat_note($taskId)];
}

/** "Completed" chosen in the Work Portal: a review by whoever may review it, otherwise a submission. */
function work_task_finish(int $taskId, int $userId): array
{
    $task = work_task_row($taskId);
    $review = $task && (work_task_waiting($task) ? work_task_can_review($task) : user_is_super_admin());

    return $review ? work_task_approve($taskId, $userId) : work_task_submit($taskId, $userId);
}

/** The reviewer sends it back, saying what is missing. */
function work_task_return(int $taskId, string $reason, int $userId): array
{
    $task = work_task_row($taskId);
    $reason = trim($reason);
    if (!$task || !work_task_waiting($task)) {
        return ['error', 'This task is not waiting for review.'];
    }
    if (!work_task_can_review($task)) {
        return ['error', 'Only the Super Admin or the reviewer of this task can send it back.'];
    }
    if ($reason === '') {
        return ['error', 'Write what has to be corrected.'];
    }
    work_review_clear($taskId);
    log_activity('client_task', $taskId, 'returned', 'Sent back for correction.', $userId);
    if (work_desk_ready()) {
        db()->prepare('INSERT INTO client_task_notes (company_id, task_id, user_id, body) VALUES (?, ?, ?, ?)')->execute([(int) $task['company_id'], $taskId, $userId, 'Sent back: ' . $reason]);
    }
    work_notice_review($taskId, array_merge(task_assignee_ids($taskId), [(int) ($task['submitted_by'] ?? 0)]), $userId, 'Sent back for correction', 'sent this work back to you:', $reason);

    return ['success', 'Sent back for correction.'];
}

/** Email and phone message about a review. */
function work_notice_review(int $taskId, array $userIds, int $actorId, string $title, string $did, string $text = ''): void
{
    $stmt = db()->prepare('SELECT t.title, t.company_id, cp.organization_name FROM client_tasks t INNER JOIN client_profiles cp ON cp.id = t.client_id WHERE t.id = ?');
    $stmt->execute([$taskId]);
    $task = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$task) {
        return;
    }
    chat_task_message($taskId, $userIds, $actorId, $title . "\n" . $task['title'] . "\nClient: " . $task['organization_name'] . ($text !== '' ? "\n" . $text : ''));
    if (!work_notice_on('staff', (int) $task['company_id'])) {
        return;
    }
    foreach (work_notice_people($userIds, $actorId) as $person) {
        work_notice_send((string) $person['email'], $title . ': ' . $task['title'] . ' (' . $task['organization_name'] . ')', $title,
            '<p>Hello ' . e((string) $person['name']) . ',</p><p>' . e(work_notice_name($actorId)) . ' ' . e($did) . '</p>'
            . action_email_table(['', ''], [['Task', (string) $task['title']], ['Client', (string) $task['organization_name']]])
            . work_notice_quote($text)
            . '<p>' . action_email_button('Open the task', work_task_link($taskId, (string) $person['role']), '#1676A3') . '</p>');
    }
}

/** The "Who reviews it" box of the task forms. Only the Super Admin sees it. */
function work_reviewer_field(array $people, int $chosen): string
{
    if (!user_is_super_admin() || !work_review_ready()) {
        return '';
    }
    $html = '<label class="tk-team"><span>Who reviews it</span><select name="reviewer_user_id" class="no-search"><option value="0">Super Admin</option>';
    foreach ($people as $person) {
        $html .= '<option value="' . (int) $person['id'] . '"' . ($chosen === (int) $person['id'] ? ' selected' : '') . '>' . e((string) $person['name']) . '</option>';
    }

    return $html . '</select></label>';
}
