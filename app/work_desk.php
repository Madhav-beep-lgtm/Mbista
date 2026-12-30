<?php
declare(strict_types=1);

/**
 * The work portal's daily tools: repeating tasks, ready step lists, notes and
 * files on a task, the task timer, and who may do what on a task.
 * Emails and reminders are in work_notices.php.
 */

/** repeat every ... months => words */
const WORK_REPEAT_EVERY = [1 => 'Every month', 2 => 'Every 2 months', 3 => 'Every 3 months', 4 => 'Every 4 months', 6 => 'Every 6 months', 12 => 'Every year'];
const WORK_REPEAT_MONTH = ['none' => 'Leave the title as it is', 'this' => 'Add the month it is made in', 'previous' => 'Add the month before it'];
const WORK_WEEK_DAYS = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];

/** New tables and two new empty columns. Nothing that exists is changed. */
function work_desk_ensure_schema(): void
{
    if (!table_exists('client_tasks') || !table_exists('client_profiles')) {
        return;
    }
    $end = ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    $firstTime = !table_exists('work_step_lists');
    db()->exec("CREATE TABLE IF NOT EXISTS `work_step_lists` (
        `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
        `company_id` INT UNSIGNED NOT NULL,
        `name` VARCHAR(120) NOT NULL,
        `steps` TEXT NOT NULL,
        `created_by` INT UNSIGNED DEFAULT NULL,
        `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`),
        UNIQUE KEY `uq_work_step_list` (`company_id`, `name`),
        CONSTRAINT `fk_work_step_list_company` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`) ON DELETE CASCADE
    )" . $end);
    db()->exec("CREATE TABLE IF NOT EXISTS `work_task_repeats` (
        `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
        `company_id` INT UNSIGNED NOT NULL,
        `client_id` INT UNSIGNED NOT NULL,
        `contract_id` INT UNSIGNED DEFAULT NULL,
        `team_id` INT UNSIGNED DEFAULT NULL,
        `title` VARCHAR(160) NOT NULL,
        `title_month` VARCHAR(10) NOT NULL DEFAULT 'none',
        `description` TEXT DEFAULT NULL,
        `quoted_fee` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
        `priority` VARCHAR(10) NOT NULL DEFAULT 'normal',
        `staff_ids` VARCHAR(255) NOT NULL DEFAULT '',
        `steps` TEXT DEFAULT NULL,
        `every_months` TINYINT UNSIGNED NOT NULL DEFAULT 1,
        `anchor_day` TINYINT UNSIGNED NOT NULL DEFAULT 1,
        `next_on` DATE NOT NULL,
        `due_after_days` SMALLINT UNSIGNED DEFAULT NULL,
        `is_active` TINYINT(1) NOT NULL DEFAULT 1,
        `created_by` INT UNSIGNED DEFAULT NULL,
        `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`),
        KEY `idx_work_repeat_next` (`is_active`, `next_on`),
        CONSTRAINT `fk_work_repeat_company` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`) ON DELETE CASCADE,
        CONSTRAINT `fk_work_repeat_client` FOREIGN KEY (`client_id`) REFERENCES `client_profiles` (`id`) ON DELETE CASCADE
    )" . $end);
    db()->exec("CREATE TABLE IF NOT EXISTS `client_task_notes` (
        `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
        `company_id` INT UNSIGNED NOT NULL,
        `task_id` INT UNSIGNED NOT NULL,
        `user_id` INT UNSIGNED DEFAULT NULL,
        `body` TEXT NOT NULL,
        `attachment_path` VARCHAR(255) DEFAULT NULL,
        `attachment_name` VARCHAR(255) DEFAULT NULL,
        `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`),
        CONSTRAINT `fk_task_note_company` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`) ON DELETE CASCADE,
        CONSTRAINT `fk_task_note_task` FOREIGN KEY (`task_id`) REFERENCES `client_tasks` (`id`) ON DELETE CASCADE,
        CONSTRAINT `fk_task_note_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
    )" . $end);
    db()->exec("CREATE TABLE IF NOT EXISTS `work_timers` (
        `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
        `user_id` INT UNSIGNED NOT NULL,
        `company_id` INT UNSIGNED NOT NULL,
        `task_id` INT UNSIGNED NOT NULL,
        `started_at` DATETIME NOT NULL,
        PRIMARY KEY (`id`),
        UNIQUE KEY `uq_work_timer_user` (`user_id`),
        CONSTRAINT `fk_work_timer_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
        CONSTRAINT `fk_work_timer_company` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`) ON DELETE CASCADE,
        CONSTRAINT `fk_work_timer_task` FOREIGN KEY (`task_id`) REFERENCES `client_tasks` (`id`) ON DELETE CASCADE
    )" . $end);
    if (!column_exists('client_tasks', 'repeat_id')) {
        db()->exec('ALTER TABLE `client_tasks` ADD COLUMN `repeat_id` INT UNSIGNED DEFAULT NULL, ADD COLUMN `repeat_on` DATE DEFAULT NULL,
            ADD UNIQUE KEY `uq_client_task_repeat` (`repeat_id`, `repeat_on`)');
    }
    // Daily and weekly work, and a deadline on a day of the month.
    if (!column_exists('work_task_repeats', 'every_unit')) {
        db()->exec("ALTER TABLE `work_task_repeats` ADD COLUMN `every_unit` VARCHAR(6) NOT NULL DEFAULT 'month' AFTER `steps`,
            ADD COLUMN `week_days` VARCHAR(20) NOT NULL DEFAULT '' AFTER `every_unit`, ADD COLUMN `due_day` TINYINT UNSIGNED DEFAULT NULL AFTER `due_after_days`");
    }

    // A few lists to start from. They can be changed or removed.
    $firmId = attendance_firm_id();
    if ($firstTime && $firmId > 0) {
        foreach ([
            'VAT return' => ['Collect sales and purchase bills', 'Enter and check the books', 'Prepare the VAT return', 'File the return online', 'Payment made and receipt saved'],
            'TDS return' => ['Collect payment details', 'Work out the TDS', 'Deposit the TDS', 'File the TDS return', 'Send the certificate to the client'],
            'Monthly payroll' => ['Collect attendance and changes', 'Prepare the salary sheet', 'Client approves the salary sheet', 'Post the salary and send payslips'],
            'Annual audit' => ['Engagement letter and planning', 'Collect documents and confirmations', 'Check the books and vouchers', 'Queries answered by the client', 'Draft report', 'Final report signed'],
        ] as $name => $steps) {
            db()->prepare('INSERT IGNORE INTO work_step_lists (company_id, name, steps) VALUES (?, ?, ?)')
                ->execute([$firmId, $name, json_encode(array_map(static fn(string $s): array => [$s, 0], $steps), JSON_UNESCAPED_UNICODE)]);
        }
    }
}

function work_desk_ready(): bool
{
    static $ready = null;

    return $ready ??= table_exists('work_task_repeats') && table_exists('work_timers') && column_exists('client_tasks', 'repeat_id') && column_exists('work_task_repeats', 'every_unit');
}

// ---------------------------------------------------------------------------
// Who may do what on a task
// ---------------------------------------------------------------------------

/**
 * Everybody who can be given work in a company: its active staff and office
 * admins, and every Super Admin, whatever company their login was made under.
 */
function work_people(int $companyId): array
{
    return DbRequestCache::get('users', 'work_people:' . $companyId, static function () use ($companyId): array {
        $stmt = db()->prepare("SELECT id, name, email, role FROM users WHERE status = 'active'
            AND ((company_id = ? AND role IN ('staff', 'admin')) OR (role = 'admin' AND access_level = 'super_admin')) ORDER BY name");
        $stmt->execute([$companyId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    });
}

/** One of those people, or null when this person cannot be given work here. */
function work_person(int $userId, int $companyId): ?array
{
    return array_column(work_people($companyId), null, 'id')[$userId] ?? null;
}

/** The name in a list to choose from, with "(you)" on your own. */
function work_person_label(array $person): string
{
    return $person['name'] . ((int) $person['id'] === (int) (current_user()['id'] ?? 0) ? ' (you)' : '');
}

/**
 * A staff member's part in a task: 'full' (given the task, or in its team),
 * 'step' (only a step of it is theirs), or '' (not theirs).
 */
function work_task_part(array $task, array $assigneeIds, array $steps, int $userId, array $teamIds): string
{
    if ((int) ($task['assigned_staff_user_id'] ?? 0) === $userId || in_array($userId, $assigneeIds, true)
        || ((int) ($task['team_id'] ?? 0) > 0 && in_array((int) $task['team_id'], $teamIds, true))) {
        return 'full';
    }

    return in_array($userId, array_map(static fn(array $s): int => (int) ($s['assigned_staff_user_id'] ?? 0), $steps), true) ? 'step' : '';
}

/** One task with its steps and this person's part in it, or null when it is not theirs to open. */
function work_task_for_staff(int $taskId, int $userId, int $companyId): ?array
{
    $stmt = db()->prepare('SELECT * FROM client_tasks WHERE id = ? AND company_id = ?');
    $stmt->execute([$taskId, $companyId]);
    $task = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$task) {
        return null;
    }
    $stmt = db()->prepare('SELECT * FROM task_stages WHERE task_id = ? ORDER BY sequence_no, id');
    $stmt->execute([$taskId]);
    $task['steps'] = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $stmt = db()->prepare('SELECT team_id FROM team_members WHERE user_id = ?');
    $stmt->execute([$userId]);
    $task['part'] = work_task_part($task, task_assignee_ids($taskId), $task['steps'], $userId, array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
    if ($task['part'] === '' && (int) ($task['reviewer_user_id'] ?? 0) === $userId) {
        $task['part'] = 'review';
    }

    return $task['part'] === '' ? null : $task;
}

/** SQL and its values for "this staff member's own tasks" on client_tasks t. $waiting: without those where only a finished step was theirs. */
function work_task_mine_sql(int $userId, bool $waiting = false): array
{
    $sql = '(t.assigned_staff_user_id = ? OR t.team_id IN (SELECT team_id FROM team_members WHERE user_id = ?)
        OR EXISTS (SELECT 1 FROM task_stages ms WHERE ms.task_id = t.id AND ms.assigned_staff_user_id = ?' . ($waiting ? " AND ms.status <> 'completed'" : '') . ')';
    $values = [$userId, $userId, $userId];
    if (table_exists('client_task_assignees')) {
        $sql .= ' OR EXISTS (SELECT 1 FROM client_task_assignees ma WHERE ma.task_id = t.id AND ma.user_id = ?)';
        $values[] = $userId;
    }

    // Work sent for review no longer waits for the one who did it; its reviewer may write hours on it.
    if (work_review_ready()) {
        $sql = $waiting ? '(' . $sql . ') AND t.submitted_at IS NULL' : $sql . ' OR t.reviewer_user_id = ?';
        if (!$waiting) {
            $values[] = $userId;
        }
    }

    return [$sql . ')', $values];
}

// ---------------------------------------------------------------------------
// What staff do on their own tasks
// ---------------------------------------------------------------------------

/**
 * A form on the staff's task pages. Returns [message type, message, task id to
 * open or 0 for the list], or null when the action is not one of these.
 */
function work_task_staff_post(string $action, array $post, array $files, int $userId, int $companyId): ?array
{
    if (!in_array($action, ['complete_stage', 'update_task_progress', 'complete_task', 'approve_task', 'return_task', 'hold_task', 'resume_task', 'add_task_note', 'timer_start', 'timer_stop'], true)) {
        return null;
    }
    $back = (int) ($post['return_task'] ?? 0);
    if ($action === 'timer_stop') {
        [$type, $message] = work_timer_stop($userId);

        return [$type, $message, $back];
    }
    $task = work_task_for_staff((int) ($post['task_id'] ?? 0), $userId, $companyId);
    if ($task === null) {
        return ['error', 'That task is not given to you.', 0];
    }
    $taskId = (int) $task['id'];
    if ($action === 'add_task_note') {
        [$type, $message] = work_task_note_add($taskId, $companyId, $userId, (string) ($post['body'] ?? ''), $files['attachment'] ?? null);

        return [$type, $message, $taskId];
    }
    if (!in_array($task['status'], WORK_TASK_OPEN, true)) {
        return ['error', 'This task is ' . strtolower(WORK_TASK_STATUS[$task['status']][0]) . ', so it can no longer be changed.', $back];
    }
    if ($action === 'timer_start') {
        [$type, $message] = work_timer_start($userId, $companyId, $taskId);

        return [$type, $message, $back];
    }

    if ($action === 'approve_task') {
        [$type, $message] = work_task_approve($taskId, $userId);

        return [$type, $message, $type === 'success' ? 0 : $taskId];
    }
    if ($action === 'return_task') {
        [$type, $message] = work_task_return($taskId, (string) ($post['body'] ?? ''), $userId);

        return [$type, $message, $taskId];
    }
    if ($task['part'] === 'review') {
        return ['error', 'You review this task. The people it was given to do the work.', $taskId];
    }
    if (work_task_waiting($task) && $action !== 'resume_task') {
        return ['error', 'This task is waiting for review. Press Take it back to change it.', $back];
    }

    if ($action === 'complete_stage') {
        $step = array_column($task['steps'], null, 'id')[(int) ($post['stage_id'] ?? 0)] ?? null;
        if ($step === null || ($task['part'] === 'step' && (int) $step['assigned_staff_user_id'] !== $userId)) {
            return ['error', 'That step is not yours.', $back];
        }
        if ($step['status'] !== 'completed') {
            db()->prepare("UPDATE task_stages SET status = 'completed', completed_at = NOW() WHERE id = ?")->execute([(int) $step['id']]);
            work_task_step_finished($taskId);
            log_activity('task_stage', (int) $step['id'], 'completed', 'Step "' . $step['stage_name'] . '" done.', $userId);
        }

        return ['success', 'Step marked as done.', $back];
    }

    if ($action === 'update_task_progress') {
        $progress = trim((string) ($post['progress_percent'] ?? ''));
        if (!ctype_digit($progress) || (int) $progress > 100) {
            return ['error', 'Progress must be a number between 0 and 100.', $back];
        }
        db()->prepare('UPDATE client_tasks SET progress_percent = ?' . ((int) $progress > 0 && $task['status'] === 'new' ? ", status = 'in_progress'" : '') . ' WHERE id = ?')->execute([(int) $progress, $taskId]);
        log_activity('client_task', $taskId, 'progress_updated', 'Progress set to ' . (int) $progress . '%.', $userId);

        return ['success', 'Progress saved: ' . (int) $progress . '%.', $back];
    }

    if ($task['part'] !== 'full') {
        return ['error', 'Only a step of this task is yours. The people it was given to can do this.', $back];
    }
    if ($action === 'complete_task') {
        // Staff do not complete a task: they hand it to the reviewer.
        [$type, $message] = work_task_submit($taskId, $userId);

        return [$type, $message, $back];
    }
    if ($action === 'hold_task') {
        $reason = trim((string) ($post['body'] ?? ''));
        if ($reason === '') {
            return ['error', 'Write why the task has to wait.', $taskId];
        }
        db()->prepare("UPDATE client_tasks SET status = 'on_hold' WHERE id = ?")->execute([$taskId]);
        log_activity('client_task', $taskId, 'status_updated', 'Put on hold.', $userId);
        work_task_note_add($taskId, $companyId, $userId, 'On hold: ' . $reason, null);

        return ['success', 'Task put on hold.', $taskId];
    }
    db()->prepare("UPDATE client_tasks SET status = 'in_progress' WHERE id = ?")->execute([$taskId]);
    if (work_task_waiting($task)) {
        work_review_clear($taskId);
    }
    log_activity('client_task', $taskId, 'status_updated', work_task_waiting($task) ? 'Taken back from review.' : ($task['status'] === 'new' ? 'Work started.' : 'Work started again.'), $userId);

    return ['success', 'Task is in progress.', $back];
}

// ---------------------------------------------------------------------------
// Notes and files
// ---------------------------------------------------------------------------

/** @return array{0: string, 1: string} message type and message */
function work_task_note_add(int $taskId, int $companyId, int $userId, string $body, ?array $file): array
{
    $body = trim($body);
    $upload = [];
    if ($file !== null && (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        $upload = handle_message_attachment_upload($file, 'tasks/' . $taskId);
        if (!$upload['ok']) {
            return ['error', (string) $upload['error']];
        }
    }
    if ($body === '' && empty($upload['file_path'])) {
        return ['error', 'Write a note or choose a file.'];
    }
    db()->prepare('INSERT INTO client_task_notes (company_id, task_id, user_id, body, attachment_path, attachment_name) VALUES (?, ?, ?, ?, ?, ?)')
        ->execute([$companyId, $taskId, $userId, $body, $upload['file_path'] ?? null, isset($upload['original_file_name']) ? mb_substr((string) $upload['original_file_name'], 0, 255) : null]);
    work_notice_note((int) db()->lastInsertId());

    return ['success', 'Note added.'];
}

function work_task_notes(int $taskId): array
{
    $stmt = db()->prepare('SELECT n.*, u.name FROM client_task_notes n LEFT JOIN users u ON u.id = n.user_id WHERE n.task_id = ? ORDER BY n.id');
    $stmt->execute([$taskId]);

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

// ---------------------------------------------------------------------------
// Timer
// ---------------------------------------------------------------------------

/** The timer this person has running, with the task's title, or null. */
function work_timer_running(int $userId): ?array
{
    if (!work_desk_ready()) {
        return null;
    }
    $stmt = db()->prepare('SELECT w.*, t.title, t.client_id FROM work_timers w INNER JOIN client_tasks t ON t.id = w.task_id WHERE w.user_id = ?');
    $stmt->execute([$userId]);

    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** @return array{0: string, 1: string} */
function work_timer_start(int $userId, int $companyId, int $taskId): array
{
    $running = work_timer_running($userId);
    if ($running && (int) $running['task_id'] === $taskId) {
        return ['success', 'The timer is already running on this task.'];
    }
    $before = $running ? work_timer_stop($userId) : null;
    db()->prepare('INSERT INTO work_timers (user_id, company_id, task_id, started_at) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE id = id')
        ->execute([$userId, $companyId, $taskId, date('Y-m-d H:i:s')]);
    db()->prepare("UPDATE client_tasks SET status = 'in_progress' WHERE id = ? AND status IN ('new', 'on_hold')")->execute([$taskId]);

    return [$before[0] ?? 'success', ($before ? $before[1] . ' ' : '') . 'Timer started.'];
}

/**
 * Stops the timer and writes a draft timesheet line. A timer left running into
 * another day is not guessed at: the person is asked to enter the hours.
 *
 * @return array{0: string, 1: string}
 */
function work_timer_stop(int $userId): array
{
    $timer = work_timer_running($userId);
    if (!$timer) {
        return ['error', 'No timer is running.'];
    }
    $stmt = db()->prepare('DELETE FROM work_timers WHERE id = ?');
    $stmt->execute([(int) $timer['id']]);
    if ($stmt->rowCount() === 0) {
        return ['success', 'The timer was already stopped.'];
    }
    $start = strtotime((string) $timer['started_at']);
    $minutes = (int) floor((time() - $start) / 60);
    if (date('Y-m-d', $start) !== date('Y-m-d')) {
        return ['error', 'The timer on "' . $timer['title'] . '" was left running since ' . app_date(date('Y-m-d', $start)) . ', ' . date('g:i A', $start) . ', so no hours were saved. Add the right hours in Timesheets.'];
    }
    if ($minutes < 1) {
        return ['success', 'Timer stopped. Less than a minute, so nothing was saved.'];
    }
    db()->prepare("INSERT INTO timesheet_entries (company_id, staff_user_id, client_id, task_id, entry_date, description, start_time, end_time, total_hours, is_billable, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 1, 'draft')")
        ->execute([(int) $timer['company_id'], $userId, (int) $timer['client_id'], (int) $timer['task_id'], date('Y-m-d'), mb_substr((string) $timer['title'], 0, 255), date('H:i:s', $start), date('H:i:s'), round($minutes / 60, 2)]);

    return ['success', 'Timer stopped: ' . work_minutes_text($minutes) . ' saved in your timesheet as a draft.'];
}

function work_minutes_text(int $minutes): string
{
    return $minutes < 60 ? $minutes . ' min' : intdiv($minutes, 60) . ' h' . ($minutes % 60 ? ' ' . $minutes % 60 . ' min' : '');
}

/** Hours recorded on a task per person, rejected lines left out. */
function work_task_hours(int $taskId): array
{
    if (!table_exists('timesheet_entries')) {
        return [];
    }
    $stmt = db()->prepare("SELECT te.staff_user_id AS user_id, u.name, SUM(te.total_hours) AS hours FROM timesheet_entries te INNER JOIN users u ON u.id = te.staff_user_id
        WHERE te.task_id = ? AND te.status <> 'rejected' GROUP BY te.staff_user_id, u.name ORDER BY hours DESC");
    $stmt->execute([$taskId]);

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

// ---------------------------------------------------------------------------
// Ready step lists
// ---------------------------------------------------------------------------

/** [[name, fee], ...] from the step fields of a form. */
function work_steps_from_post(array $post): array
{
    $steps = [];
    foreach ((array) ($post['step_names'] ?? []) as $index => $name) {
        $name = mb_substr(trim((string) $name), 0, 190);
        if ($name !== '') {
            $steps[] = [$name, max(0.0, round((float) ($post['step_fees'][$index] ?? 0), 2))];
        }
    }

    return $steps;
}

/** [[name, fee], ...] as saved. */
function work_steps_decode(?string $json): array
{
    $steps = json_decode((string) $json, true);

    return is_array($steps) ? array_values(array_filter($steps, static fn($s): bool => is_array($s) && isset($s[0]))) : [];
}

function work_step_lists(int $companyId): array
{
    if (!work_desk_ready()) {
        return [];
    }
    $stmt = db()->prepare('SELECT * FROM work_step_lists WHERE company_id = ? ORDER BY name');
    $stmt->execute([$companyId]);

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

// ---------------------------------------------------------------------------
// Repeating tasks
// ---------------------------------------------------------------------------

/** The first date after $from on which this repeating task comes again. */
function work_repeat_next(string $from, array $repeat): string
{
    $unit = $repeat['every_unit'] ?? 'month';
    if ($unit === 'day' || $unit === 'week') {
        $days = array_filter(explode(',', (string) ($repeat['week_days'] ?? '')), 'strlen');
        for ($step = 1; $step <= 60; $step++) {
            $date = date('Y-m-d', strtotime($from . ' +' . $step . ' days'));
            if ($unit === 'day' ? office_day($date) === null : in_array(date('w', strtotime($date)), $days, true)) {
                return $date;
            }
        }

        return date('Y-m-d', strtotime($from . ($unit === 'day' ? ' +1 day' : ' +7 days')));
    }
    $months = (int) $repeat['every_months'];
    $bs = ad_to_bs($from);
    if ($bs !== null) {
        $n = $bs[0] * 12 + $bs[1] - 1 + $months;

        return work_repeat_month_day($n, (int) $repeat['anchor_day']) ?? date('Y-m-d', strtotime($from . ' +' . $months . ' months'));
    }

    return date('Y-m-d', strtotime($from . ' +' . $months . ' months'));
}

/** Day $day of a Nepali month (counted as year * 12 + month - 1), or the month's last day when it is shorter. */
function work_repeat_month_day(int $n, int $day): ?string
{
    [$year, $month] = [intdiv($n, 12), $n % 12 + 1];

    return bs_to_ad($year, $month, min(max(1, $day), bs_month_days($year, $month)));
}

/** The first date it can be made, on or after $start. */
function work_repeat_first(string $start, array $repeat): string
{
    if (($repeat['every_unit'] ?? 'month') !== 'month') {
        return work_repeat_next(date('Y-m-d', strtotime($start . ' -1 day')), $repeat);
    }
    $bs = ad_to_bs($start);
    if ($bs === null) {
        return $start;
    }
    $n = $bs[0] * 12 + $bs[1] - 1;
    $date = work_repeat_month_day($n, (int) $repeat['anchor_day']);

    return $date !== null && $date < $start ? (work_repeat_month_day($n + 1, (int) $repeat['anchor_day']) ?? $start) : ($date ?? $start);
}

/** The deadline of the task made on $on, or null when it has none. */
function work_repeat_due(string $on, array $repeat): ?string
{
    if (!empty($repeat['due_day']) && ($bs = ad_to_bs($on)) !== null) {
        $n = $bs[0] * 12 + $bs[1] - 1;
        $date = work_repeat_month_day($n, (int) $repeat['due_day']);

        return $date !== null && $date < $on ? work_repeat_month_day($n + 1, (int) $repeat['due_day']) : $date;
    }

    return ($repeat['due_after_days'] ?? null) !== null ? date('Y-m-d', strtotime($on . ' +' . (int) $repeat['due_after_days'] . ' days')) : null;
}

/** "Every week: Sunday, Wednesday" or "Every month on day 1". */
function work_repeat_words(array $repeat): string
{
    return match ($repeat['every_unit'] ?? 'month') {
        'day' => 'Every working day',
        'week' => 'Every week: ' . implode(', ', array_map(static fn(string $day): string => WORK_WEEK_DAYS[(int) $day] ?? '', array_filter(explode(',', (string) $repeat['week_days']), 'strlen'))),
        default => (WORK_REPEAT_EVERY[(int) $repeat['every_months']] ?? '') . ' on ' . ((int) $repeat['anchor_day'] >= 32 ? 'the last day' : 'day ' . (int) $repeat['anchor_day']),
    };
}

/** "Finish by day 25", or '' without a deadline. */
function work_repeat_due_words(array $repeat): string
{
    if (!empty($repeat['due_day'])) {
        return 'Finish by ' . ((int) $repeat['due_day'] >= 32 ? 'the last day' : 'day ' . (int) $repeat['due_day']);
    }
    $days = $repeat['due_after_days'] ?? null;

    return match (true) {
        $days === null => '',
        (int) $days === 0 => 'Finish the same day',
        default => 'Finish in ' . (int) $days . ((int) $days === 1 ? ' day' : ' days'),
    };
}

/** What a task's page says about its repeating: words, next date and next deadline. Null when it does not repeat. */
function work_repeat_of(?int $repeatId): ?array
{
    static $all = null;
    if (!$repeatId || !work_desk_ready()) {
        return null;
    }
    $all ??= db()->query('SELECT r.* FROM work_task_repeats r INNER JOIN client_profiles cp ON cp.id = r.client_id AND cp.is_active = 1 WHERE r.is_active = 1')->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
    $repeat = $all[$repeatId] ?? null;

    return $repeat === null ? null : ['words' => work_repeat_words($repeat), 'next_on' => (string) $repeat['next_on'], 'next_due' => work_repeat_due((string) $repeat['next_on'], $repeat)];
}

/** " The next one starts on ..., due ..." after a repeating task is finished, or ''. */
function work_repeat_note(int $taskId): string
{
    if (!work_desk_ready()) {
        return '';
    }
    $stmt = db()->prepare('SELECT repeat_id FROM client_tasks WHERE id = ?');
    $stmt->execute([$taskId]);
    $next = work_repeat_of((int) $stmt->fetchColumn());

    return $next === null ? '' : ' The next one starts on ' . app_date($next['next_on']) . ($next['next_due'] ? ' and is due on ' . app_date($next['next_due']) : '') . '.';
}

/** Each time a repeating task was made, newest first. */
function work_repeat_times(int $repeatId, int $limit = 24): array
{
    $stmt = db()->prepare('SELECT t.id, t.title, t.status, t.repeat_on, t.due_date, t.completed_at, u.name AS staff_name FROM client_tasks t LEFT JOIN users u ON u.id = t.assigned_staff_user_id WHERE t.repeat_id = ? ORDER BY t.repeat_on DESC LIMIT ' . $limit);
    $stmt->execute([$repeatId]);

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/** The latest task of every repeating task and how many are finished: repeat id => row. */
function work_repeat_latest(int $companyId): array
{
    $stmt = db()->prepare("SELECT m.repeat_id, m.made, m.done, t.id, t.title, t.status, t.due_date, t.completed_at
        FROM (SELECT repeat_id, COUNT(*) AS made, SUM(status = 'completed') AS done, MAX(repeat_on) AS last_on FROM client_tasks WHERE company_id = ? AND repeat_id IS NOT NULL GROUP BY repeat_id) m
        INNER JOIN client_tasks t ON t.repeat_id = m.repeat_id AND t.repeat_on = m.last_on");
    $stmt->execute([$companyId]);

    return array_column($stmt->fetchAll(PDO::FETCH_ASSOC), null, 'repeat_id');
}

/** The title of the task made on $date: "VAT return" => "VAT return - Mangsir 2083"; daily and weekly work gets the date. */
function work_repeat_title(string $title, string $monthRule, string $date, string $unit = 'month'): string
{
    $bs = $monthRule === 'none' ? null : ad_to_bs($date);
    if ($bs === null) {
        return $title;
    }
    $n = $bs[0] * 12 + $bs[1] - 1 - ($monthRule === 'previous' && $unit === 'month' ? 1 : 0);

    return mb_substr($title . ' - ' . ($unit === 'month' ? '' : $bs[2] . ' ') . BS_MONTHS[$n % 12] . ' ' . intdiv($n, 12), 0, 190);
}

/**
 * Makes the tasks that are due to be made. Run every morning by
 * deploy/morning-reminders.php, and when an administrator opens the work
 * portal in case the timer did not run. A date is never made twice.
 */
function work_repeats_run(?int $companyId = null): int
{
    if (!work_desk_ready()) {
        return 0;
    }
    $today = date('Y-m-d');
    $stmt = db()->prepare('SELECT id FROM work_task_repeats WHERE is_active = 1 AND next_on <= ?' . ($companyId !== null ? ' AND company_id = ?' : '') . ' ORDER BY id');
    $stmt->execute($companyId !== null ? [$today, $companyId] : [$today]);
    $made = 0;
    $GLOBALS['chat_push_hold'] = [];
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $repeatId) {
        for ($turn = 0; $turn < 12; $turn++) {
            try {
                $result = work_repeat_make((int) $repeatId, $today);
            } catch (Throwable $exception) {
                if (db()->inTransaction()) {
                    db()->rollBack();
                }
                error_log('repeating task ' . $repeatId . ': ' . $exception->getMessage());
                break;
            }
            if ($result === null) {
                break;
            }
            $made += $result;
        }
    }
    $ring = $GLOBALS['chat_push_hold'];
    unset($GLOBALS['chat_push_hold']);
    if (function_exists('chat_push_users')) {
        chat_push_users($ring);
    }

    return $made;
}

/** Makes one task and moves the date on. 1 made, 0 skipped (client not active), null nothing due. */
function work_repeat_make(int $repeatId, string $today): ?int
{
    db()->beginTransaction();
    $stmt = db()->prepare('SELECT * FROM work_task_repeats WHERE id = ? FOR UPDATE');
    $stmt->execute([$repeatId]);
    $repeat = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$repeat || (int) $repeat['is_active'] !== 1 || $repeat['next_on'] > $today) {
        db()->rollBack();

        return null;
    }
    $on = (string) $repeat['next_on'];
    $companyId = (int) $repeat['company_id'];
    db()->prepare('UPDATE work_task_repeats SET next_on = ? WHERE id = ?')->execute([work_repeat_next($on, $repeat), $repeatId]);

    $stmt = db()->prepare('SELECT is_active FROM client_profiles WHERE id = ? AND company_id = ?');
    $stmt->execute([(int) $repeat['client_id'], $companyId]);
    $exists = db()->prepare('SELECT 1 FROM client_tasks WHERE repeat_id = ? AND repeat_on = ?');
    $exists->execute([$repeatId, $on]);
    if ((int) $stmt->fetchColumn() !== 1 || $exists->fetchColumn()) {
        db()->commit();

        return 0;
    }

    // Only what still exists is carried over.
    $still = static function (string $table, int $id) use ($companyId): ?int {
        if ($id <= 0) {
            return null;
        }
        $stmt = db()->prepare("SELECT id FROM $table WHERE id = ? AND company_id = ?");
        $stmt->execute([$id, $companyId]);

        return $stmt->fetchColumn() ? $id : null;
    };
    $staff = array_values(array_filter(array_map('intval', explode(',', (string) $repeat['staff_ids']))));
    if ($staff !== []) {
        $staff = array_values(array_filter($staff, static fn(int $id): bool => work_person($id, $companyId) !== null));
    }
    $providers = client_service_provider_ids((int) $repeat['client_id']);
    db()->prepare("INSERT INTO client_tasks (company_id, client_id, service_provider_entity_id, contract_id, team_id, assigned_staff_user_id, title, description, quoted_fee, status, priority, start_date, due_date, created_by, repeat_id, repeat_on)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'new', ?, ?, ?, ?, ?, ?)")->execute([
        $companyId, (int) $repeat['client_id'], $providers[0] ?? null, $still('service_contracts', (int) $repeat['contract_id']), $still('teams', (int) $repeat['team_id']), $staff[0] ?? null,
        work_repeat_title((string) $repeat['title'], (string) $repeat['title_month'], $on, (string) $repeat['every_unit']), $repeat['description'], $repeat['quoted_fee'],
        isset(WORK_TASK_PRIORITY[$repeat['priority']]) ? $repeat['priority'] : 'normal', $on,
        work_repeat_due($on, $repeat),
        $repeat['created_by'], $repeatId, $on,
    ]);
    $taskId = (int) db()->lastInsertId();
    if ((int) ($repeat['reviewer_user_id'] ?? 0) > 0 && !in_array((int) $repeat['reviewer_user_id'], $staff, true)) {
        db()->prepare('UPDATE client_tasks SET reviewer_user_id = ? WHERE id = ?')->execute([$still('users', (int) $repeat['reviewer_user_id']), $taskId]);
    }
    foreach (work_steps_decode($repeat['steps']) as $index => [$name, $fee]) {
        db()->prepare("INSERT INTO task_stages (company_id, task_id, stage_name, sequence_no, stage_fee, status) VALUES (?, ?, ?, ?, ?, 'pending')")->execute([$companyId, $taskId, $name, $index + 1, $fee]);
    }
    if ($staff !== []) {
        sync_task_assignees($taskId, $companyId, $staff, (int) $repeat['created_by'] ?: null);
    }
    log_activity('client_task', $taskId, 'created', 'Made automatically by a repeating task.', (int) $repeat['created_by'] ?: null);
    db()->commit();
    if ($staff === [] && (int) $repeat['team_id'] > 0) {
        $stmt = db()->prepare('SELECT user_id FROM team_members WHERE team_id = ?');
        $stmt->execute([(int) $repeat['team_id']]);
        $staff = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }
    chat_task_given($taskId, $staff, (int) $repeat['created_by']);

    return 1;
}

/** The forms of the Repeating Tasks page. Returns [type, message, where to go], or null when it is not one of them. */
function work_repeat_post(string $action, array $post, int $companyId, int $adminId): ?array
{
    $page = 'admin/workspace.php?view=repeats';
    if (in_array($action, ['save_step_list', 'delete_step_list', 'save_repeat', 'toggle_repeat', 'delete_repeat'], true) && !work_desk_ready()) {
        return ['error', 'Deploy the accounting site first: it adds the tables for this.', $page];
    }

    if ($action === 'save_step_list') {
        $id = (int) ($post['list_id'] ?? 0);
        $name = mb_substr(trim((string) ($post['name'] ?? '')), 0, 120);
        $steps = work_steps_from_post($post);
        if ($name === '' || $steps === []) {
            return ['error', 'Give the list a name and at least one step.', $page . ($id > 0 ? '&list_id=' . $id : '&mode=new-list')];
        }
        $stmt = db()->prepare('SELECT 1 FROM work_step_lists WHERE company_id = ? AND name = ? AND id <> ?');
        $stmt->execute([$companyId, $name, $id]);
        if ($stmt->fetchColumn()) {
            return ['error', 'There is already a list called ' . $name . '.', $page . ($id > 0 ? '&list_id=' . $id : '&mode=new-list')];
        }
        $json = json_encode($steps, JSON_UNESCAPED_UNICODE);
        if ($id > 0) {
            db()->prepare('UPDATE work_step_lists SET name = ?, steps = ? WHERE id = ? AND company_id = ?')->execute([$name, $json, $id, $companyId]);
        } else {
            db()->prepare('INSERT INTO work_step_lists (company_id, name, steps, created_by) VALUES (?, ?, ?, ?)')->execute([$companyId, $name, $json, $adminId]);
        }

        return ['success', 'Step list saved.', $page . '#lists'];
    }
    if ($action === 'delete_step_list') {
        db()->prepare('DELETE FROM work_step_lists WHERE id = ? AND company_id = ?')->execute([(int) ($post['list_id'] ?? 0), $companyId]);

        return ['success', 'Step list removed. Tasks that used it keep their steps.', $page . '#lists'];
    }

    if ($action === 'toggle_repeat' || $action === 'delete_repeat') {
        $stmt = db()->prepare('SELECT * FROM work_task_repeats WHERE id = ? AND company_id = ?');
        $stmt->execute([(int) ($post['repeat_id'] ?? 0), $companyId]);
        $repeat = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$repeat) {
            return ['error', 'That repeating task was not found.', $page];
        }
        if ($action === 'delete_repeat') {
            db()->prepare('DELETE FROM work_task_repeats WHERE id = ?')->execute([(int) $repeat['id']]);
            log_activity('work_repeat', (int) $repeat['id'], 'deleted', 'Repeating task removed: ' . $repeat['title'] . '.', $adminId);

            return ['success', 'Repeating task removed. The tasks it already made stay.', $page];
        }
        $on = (int) $repeat['is_active'] === 0;
        // Started again: carry on from the next date, not from the months that were missed.
        $next = (string) $repeat['next_on'];
        while ($on && $next < date('Y-m-d')) {
            $next = work_repeat_next($next, $repeat);
        }
        db()->prepare('UPDATE work_task_repeats SET is_active = ?, next_on = ? WHERE id = ?')->execute([$on ? 1 : 0, $next, (int) $repeat['id']]);

        return ['success', $on ? 'Started again. Next one: ' . app_date($next) . '.' : 'Paused. No new tasks will be made.', $page];
    }

    if ($action !== 'save_repeat') {
        return null;
    }
    $id = (int) ($post['repeat_id'] ?? 0);
    $form = $page . ($id > 0 ? '&repeat_id=' . $id : '&mode=new');
    $title = mb_substr(trim((string) ($post['title'] ?? '')), 0, 160);
    $start = (string) ($post['start_on'] ?? '');
    $clientIds = array_values(array_unique(array_filter(array_map('intval', (array) ($post['client_ids'] ?? [])))));
    $stmt = db()->prepare('SELECT id FROM client_profiles WHERE company_id = ?');
    $stmt->execute([$companyId]);
    $clientIds = array_values(array_intersect($clientIds, array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN))));
    if ($title === '' || $start === '' || $clientIds === [] && $id === 0) {
        return ['error', 'Choose at least one client, and write the title and the start date.', $form];
    }
    if ($problem = work_task_dates_problem($start, '')) {
        return ['error', $problem, $form];
    }
    if ($start < date('Y-m-d')) {
        return ['error', 'The start date cannot be in the past.', $form];
    }
    $staff = array_values(array_unique(array_intersect(
        array_merge([(int) ($post['lead_staff_id'] ?? 0)], array_map('intval', (array) ($post['assigned_staff_user_ids'] ?? []))),
        array_map('intval', array_column(work_people($companyId), 'id'))
    )));
    $staff = array_values(array_intersect($staff, array_map('intval', (array) ($post['assigned_staff_user_ids'] ?? []))));
    $teamId = (int) ($post['team_id'] ?? 0);
    $stmt = db()->prepare('SELECT 1 FROM teams WHERE id = ? AND company_id = ?');
    $stmt->execute([$teamId, $companyId]);
    $teamId = $stmt->fetchColumn() ? $teamId : 0;
    if ($staff === [] && $teamId === 0) {
        return ['error', 'Choose who will do it, so that each new task is given to them by itself.', $form];
    }
    // When: every working day, on chosen week days, or on a day of the Nepali month.
    $every = (string) ($post['every'] ?? 'm1');
    $unit = ['day' => 'day', 'week' => 'week'][$every] ?? 'month';
    $months = $unit === 'month' ? (int) substr($every, 1) : 1;
    $weekDays = array_values(array_intersect(['0', '1', '2', '3', '4', '5', '6'], array_map('strval', array_filter((array) ($post['week_days'] ?? []), 'is_scalar'))));
    if ($unit === 'week' && $weekDays === []) {
        return ['error', 'Tick at least one day of the week.', $form];
    }
    $when = [
        'every_unit' => $unit,
        'week_days' => $unit === 'week' ? implode(',', $weekDays) : '',
        'every_months' => isset(WORK_REPEAT_EVERY[$months]) ? $months : 1,
        'anchor_day' => $unit === 'month' ? min(32, max(1, (int) ($post['month_day'] ?? 1))) : 1,
    ];
    $dueKind = (string) ($post['due_kind'] ?? 'none');
    $dueDays = trim((string) ($post['due_after_days'] ?? ''));
    if ($dueKind === 'days' && !ctype_digit($dueDays)) {
        return ['error', 'Write how many days there are to finish it.', $form];
    }
    $values = [
        'team_id' => $teamId ?: null,
        'title' => $title,
        'title_month' => isset(WORK_REPEAT_MONTH[$post['title_month'] ?? '']) ? $post['title_month'] : 'none',
        'description' => trim((string) ($post['description'] ?? '')) ?: null,
        'quoted_fee' => max(0.0, round((float) ($post['quoted_fee'] ?? 0), 2)),
        'priority' => isset(WORK_TASK_PRIORITY[$post['priority'] ?? '']) ? $post['priority'] : 'normal',
        'staff_ids' => implode(',', array_slice($staff, 0, 20)),
        'steps' => json_encode(work_steps_from_post($post), JSON_UNESCAPED_UNICODE),
        'next_on' => work_repeat_first($start, $when),
        'due_after_days' => match ($dueKind) { 'same' => 0, 'days' => min(366, (int) $dueDays), default => null },
        'due_day' => $dueKind === 'day' && $unit === 'month' ? min(32, max(1, (int) ($post['due_day'] ?? 25))) : null,
    ] + $when;
    if (user_is_super_admin() && column_exists('work_task_repeats', 'reviewer_user_id')) {
        $reviewer = (int) (work_person((int) ($post['reviewer_user_id'] ?? 0), $companyId)['id'] ?? 0);
        if (in_array($reviewer, $staff, true)) {
            return ['error', 'The reviewer cannot be somebody who does the work. Choose another person or the Super Admin.', $form];
        }
        $values['reviewer_user_id'] = $reviewer ?: null;
    }
    if ($id > 0) {
        $stmt = db()->prepare('UPDATE work_task_repeats SET ' . implode(' = ?, ', array_keys($values)) . ' = ? WHERE id = ? AND company_id = ?');
        $stmt->execute([...array_values($values), $id, $companyId]);
        log_activity('work_repeat', $id, 'updated', 'Repeating task changed: ' . $title . '.', $adminId);
        $message = 'Repeating task saved. Tasks already made are not changed.';
    } else {
        foreach ($clientIds as $clientId) {
            db()->prepare('INSERT INTO work_task_repeats (company_id, client_id, created_by, ' . implode(', ', array_keys($values)) . ') VALUES (?, ?, ?' . str_repeat(', ?', count($values)) . ')')
                ->execute([$companyId, $clientId, $adminId, ...array_values($values)]);
            log_activity('work_repeat', (int) db()->lastInsertId(), 'created', 'Repeating task added: ' . $title . '.', $adminId);
        }
        $message = 'Repeating task added for ' . count($clientIds) . (count($clientIds) === 1 ? ' client.' : ' clients.');
    }
    $made = work_repeats_run($companyId);

    return ['success', $message . ($made > 0 ? ' ' . $made . ($made === 1 ? ' task was' : ' tasks were') . ' made for today.' : ''), $page];
}

// ---------------------------------------------------------------------------
// Teams
// ---------------------------------------------------------------------------

/** Changes to a team that exists. Returns [type, message, where to go], or null. */
function work_team_post(string $action, array $post, int $companyId, int $adminId): ?array
{
    if (!in_array($action, ['update_team', 'toggle_team'], true)) {
        return null;
    }
    $page = 'admin/workspace.php?view=teams';
    $stmt = db()->prepare('SELECT * FROM teams WHERE id = ? AND company_id = ?');
    $stmt->execute([(int) ($post['team_id'] ?? 0), $companyId]);
    $team = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$team) {
        return ['error', 'That team was not found.', $page];
    }
    $teamId = (int) $team['id'];
    if ($action === 'toggle_team') {
        $on = (int) $team['is_active'] === 1 ? 0 : 1;
        db()->prepare('UPDATE teams SET is_active = ? WHERE id = ?')->execute([$on, $teamId]);
        log_activity('team', $teamId, 'updated', $on ? 'Team opened again.' : 'Team closed.', $adminId);

        return ['success', $on ? 'Team opened again.' : 'Team closed. It is no longer offered for new tasks; its old tasks stay.', $page];
    }

    $name = trim((string) ($post['name'] ?? ''));
    $staff = array_map('intval', array_column(work_people($companyId), 'id'));
    $leader = (int) ($post['leader_user_id'] ?? 0);
    if ($name === '' || (!in_array($leader, $staff, true) && $leader !== (int) $team['leader_user_id'])) {
        return ['error', 'Write the team name and choose the leader.', $page . '&team_id=' . $teamId];
    }
    $stmt = db()->prepare('SELECT user_id FROM team_members WHERE team_id = ?');
    $stmt->execute([$teamId]);
    $now = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    $wanted = array_values(array_unique(array_merge([$leader], array_intersect(array_map('intval', (array) ($post['member_ids'] ?? [])), array_merge($staff, $now)))));
    db()->beginTransaction();
    try {
        db()->prepare('UPDATE teams SET name = ?, description = ?, leader_user_id = ? WHERE id = ?')->execute([$name, trim((string) ($post['description'] ?? '')) ?: null, $leader, $teamId]);
        db()->prepare('DELETE FROM team_members WHERE team_id = ? AND user_id NOT IN (' . implode(',', $wanted) . ')')->execute([$teamId]);
        foreach ($wanted as $userId) {
            db()->prepare('INSERT IGNORE INTO team_members (team_id, user_id, member_role) VALUES (?, ?, ?)')->execute([$teamId, $userId, 'member']);
        }
        db()->prepare("UPDATE team_members SET member_role = IF(user_id = ?, 'leader', 'member') WHERE team_id = ?")->execute([$leader, $teamId]);
        db()->commit();
    } catch (Throwable $exception) {
        db()->rollBack();

        return ['error', 'The team was not saved. Another team may already have that name.', $page . '&team_id=' . $teamId];
    }
    log_activity('team', $teamId, 'updated', 'Team changed: ' . count($wanted) . ' people.', $adminId);

    return ['success', 'Team saved.', $page];
}

// ---------------------------------------------------------------------------
// First pages
// ---------------------------------------------------------------------------

/** Open tasks, first due first. $userId: only that staff member's own. $extra adds a condition. */
function work_open_tasks(int $companyId, ?int $userId, string $extra = '1 = 1', array $values = [], int $limit = 8): array
{
    [$mine, $mineValues] = $userId !== null ? work_task_mine_sql($userId, true) : ['1 = 1', []];
    $stmt = db()->prepare("SELECT t.id, t.title, t.status, t.priority, t.due_date, cp.organization_name, u.id AS staff_id, u.name AS staff_name
        FROM client_tasks t INNER JOIN client_profiles cp ON cp.id = t.client_id LEFT JOIN users u ON u.id = t.assigned_staff_user_id
        WHERE t.company_id = ? AND t.status IN ('new', 'in_progress', 'on_hold') AND $mine AND $extra
        ORDER BY t.due_date IS NULL, t.due_date, FIELD(t.priority, 'urgent', 'high', 'normal', 'low'), t.id LIMIT $limit");
    $stmt->execute([$companyId, ...$mineValues, ...$values]);

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function work_open_task_count(int $companyId, ?int $userId, string $extra = '1 = 1', array $values = []): int
{
    [$mine, $mineValues] = $userId !== null ? work_task_mine_sql($userId, true) : ['1 = 1', []];
    $stmt = db()->prepare("SELECT COUNT(*) FROM client_tasks t WHERE t.company_id = ? AND t.status IN ('new', 'in_progress', 'on_hold') AND $mine AND $extra");
    $stmt->execute([$companyId, ...$mineValues, ...$values]);

    return (int) $stmt->fetchColumn();
}

/** Tickets where the client waits for our answer, the longest wait first. $userId: only those given to that person. */
function work_waiting_tickets(int $companyId, ?int $userId = null): array
{
    if (!table_exists('support_tickets')) {
        return [];
    }
    $stmt = db()->prepare("SELECT st.id, st.ticket_no, st.subject, st.priority, st.created_at, st.updated_at, cp.organization_name, u.name AS staff_name
        FROM support_tickets st INNER JOIN client_profiles cp ON cp.id = st.client_id LEFT JOIN users u ON u.id = st.assigned_staff_user_id
        WHERE st.company_id = ? AND st.status IN ('open', 'assigned', 'in_progress')" . ($userId !== null ? ' AND st.assigned_staff_user_id = ?' : '') . '
        ORDER BY st.updated_at, st.id');
    $stmt->execute($userId !== null ? [$companyId, $userId] : [$companyId]);

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/** Tax and other deadlines not finished yet, late ones included, up to $days from today. */
function work_deadlines(int $companyId, int $days, ?int $userId = null): array
{
    if (!table_exists('compliance_deadlines')) {
        return [];
    }
    $sql = "SELECT d.id, d.applicable_period, LEAST(d.statutory_due_date, COALESCE(d.internal_due_date, d.statutory_due_date)) AS due_date, d.statutory_due_date,
            ct.name AS type_name, cp.organization_name, u.name AS staff_name
        FROM compliance_deadlines d INNER JOIN client_profiles cp ON cp.id = d.client_id INNER JOIN compliance_types ct ON ct.id = d.compliance_type_id
        LEFT JOIN users u ON u.id = d.assigned_staff_user_id
        WHERE d.company_id = ? AND d.status NOT IN ('filed', 'completed', 'not_applicable')
        AND LEAST(d.statutory_due_date, COALESCE(d.internal_due_date, d.statutory_due_date)) <= ?";
    $values = [$companyId, date('Y-m-d', strtotime('+' . $days . ' days'))];
    if ($userId !== null) {
        $sql .= ' AND d.assigned_staff_user_id = ?';
        $values[] = $userId;
    }
    $stmt = db()->prepare($sql . ' ORDER BY due_date, cp.organization_name');
    $stmt->execute($values);

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/** Active contracts that end within $days, or have ended without being closed. */
function work_ending_contracts(int $companyId, int $days = 30): array
{
    $stmt = db()->prepare("SELECT sc.id, sc.title, sc.contract_no, sc.end_date, sc.end_date AS due_date, cp.organization_name FROM service_contracts sc INNER JOIN client_profiles cp ON cp.id = sc.client_id
        WHERE sc.company_id = ? AND sc.status = 'active' AND sc.end_date <= ? ORDER BY sc.end_date");
    $stmt->execute([$companyId, date('Y-m-d', strtotime('+' . $days . ' days'))]);

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/** Finished work with a fee and no invoice yet: the lines the Sales voucher offers, a whole task counted once. */
function work_unbilled(int $companyId): array
{
    $whole = $steps = [];
    foreach (voucher_billing_tasks($companyId) as $line) {
        if ((float) $line['fee'] <= 0) {
            continue;
        }
        if ((int) $line['stage_id'] === 0) {
            $whole[(int) $line['task_id']] = $line;
        } else {
            $steps[] = $line;
        }
    }
    $lines = array_merge(array_values($whole), array_filter($steps, static fn(array $s): bool => !isset($whole[(int) $s['task_id']])));
    if ($lines === []) {
        return [];
    }
    $ids = implode(',', array_unique(array_map(static fn(array $l): int => (int) $l['task_id'], $lines)));
    $tasks = db()->query("SELECT t.id, t.completed_at, cp.organization_name FROM client_tasks t INNER JOIN client_profiles cp ON cp.id = t.client_id WHERE t.id IN ($ids)")->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
    foreach ($lines as &$line) {
        $line['client'] = (string) ($tasks[$line['task_id']]['organization_name'] ?? '');
        $line['done_on'] = (string) ($tasks[$line['task_id']]['completed_at'] ?? '');
    }
    unset($line);
    usort($lines, static fn(array $a, array $b): int => [$a['done_on'], $a['client']] <=> [$b['done_on'], $b['client']]);

    return $lines;
}

/** Who is at work today: [[id, name, words, colour], ...], people away first. */
function work_people_today(): array
{
    if (!function_exists('attendance_app_ready') || !attendance_app_ready()) {
        return [];
    }
    $today = date('Y-m-d');
    $rows = [];
    foreach (attendance_summary($today, $today) as $id => $person) {
        $day = $person['days'][$today];
        [$order, $text, $colour] = match ($day['status']) {
            'present' => $day['out'] ? [4, 'Left at ' . date('g:i A', strtotime((string) $day['out'])), 'gray'] : [3, 'In since ' . date('g:i A', strtotime((string) $day['in'])) . ($day['late'] ? ', late' : ''), $day['late'] ? 'amber' : 'green'],
            'leave', 'unpaid' => [1, 'On leave', 'violet'],
            'absent' => [0, 'Absent', 'red'],
            'holiday' => [5, 'Day off', 'gray'],
            'ahead', 'before' => [2, 'Not in yet', 'amber'],
            default => [6, '', ''],
        };
        if ($text !== '') {
            $rows[] = [$order, (int) $id, (string) $person['name'], $text, $colour];
        }
    }
    sort($rows);

    return array_map(static fn(array $row): array => array_slice($row, 1), $rows);
}
