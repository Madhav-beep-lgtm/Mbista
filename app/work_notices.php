<?php
declare(strict_types=1);

/**
 * Emails about work: a task or ticket given to somebody, a ticket or document
 * from a client, a document asked of a client, a note on a task, and the
 * morning reminders.
 *
 * The switches are "Staff alerts" and "Client alerts" in the firm's Settings.
 * Emails go out before the page answers: on the live server work done after
 * the answer gets lost.
 */

function work_notice_on(string $who, int $companyId): bool
{
    return in_array(strtolower((string) setting('notify_' . $who . '_email', '1', false, $companyId)), ['1', 'true', 'yes', 'on'], true);
}

/** Active logins among these user ids, without the person who did it. */
function work_notice_people(array $userIds, int $exceptId): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $userIds), static fn(int $id): bool => $id > 0 && $id !== $exceptId)));
    if ($ids === []) {
        return [];
    }

    return db()->query("SELECT id, name, email, role FROM users WHERE status = 'active' AND role IN ('staff', 'admin') AND id IN (" . implode(',', $ids) . ')')->fetchAll(PDO::FETCH_ASSOC);
}

/** One email. Failing to send never stops the work itself. */
function work_notice_send(string $email, string $subject, string $title, string $html): bool
{
    try {
        return !empty(action_email_send($email, trim((string) preg_replace('/\s+/', ' ', $subject)), $title, $html)['ok']);
    } catch (Throwable $exception) {
        error_log('work notice: ' . $exception->getMessage());

        return false;
    }
}

function work_task_link(int $taskId, string $role): string
{
    return site_url('work', ($role === 'admin' ? 'admin/workspace.php' : 'staff/index.php') . '?view=tasks&task_id=' . $taskId);
}

function work_notice_quote(string $text): string
{
    $text = trim($text);
    $text = mb_strlen($text) > 600 ? mb_substr($text, 0, 600) . '…' : $text;

    return $text === '' ? '' : '<div style="background:#f2f6f9;border-left:4px solid #1676A3;border-radius:6px;padding:12px 16px;margin:14px 0">' . nl2br(e($text)) . '</div>';
}

/** Somebody's name for an email. */
function work_notice_name(int $userId): string
{
    $stmt = db()->prepare('SELECT name FROM users WHERE id = ?');
    $stmt->execute([$userId]);

    return (string) ($stmt->fetchColumn() ?: 'The office');
}

/** $userIds were just given this task (or, with $step, a step of it). */
function work_notice_task_given(int $taskId, array $userIds, int $actorId, string $step = ''): void
{
    // In their messages and on their phone too, whatever the email switch says.
    chat_task_given($taskId, $userIds, $actorId, $step);
    $stmt = db()->prepare('SELECT t.*, cp.organization_name FROM client_tasks t INNER JOIN client_profiles cp ON cp.id = t.client_id WHERE t.id = ?');
    $stmt->execute([$taskId]);
    $task = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$task || !in_array($task['status'], WORK_TASK_OPEN, true) || !work_notice_on('staff', (int) $task['company_id'])) {
        return;
    }
    foreach (work_notice_people($userIds, $actorId) as $person) {
        $what = $step !== '' ? 'a step of a task' : 'a task';
        work_notice_send((string) $person['email'], ($step !== '' ? 'Step for you: ' . $step . ', ' : 'New task: ') . $task['title'] . ' (' . $task['organization_name'] . ')', 'Work for you',
            '<p>Hello ' . e((string) $person['name']) . ',</p><p>' . e(work_notice_name($actorId)) . ' gave you ' . $what . ':</p>'
            . action_email_table(['', ''], array_values(array_filter([
                ['Task', (string) $task['title']],
                $step !== '' ? ['Your step', $step] : null,
                ['Client', (string) $task['organization_name']],
                ['Priority', WORK_TASK_PRIORITY[$task['priority']][0] ?? 'Normal'],
                ['Due', $task['due_date'] ? app_date((string) $task['due_date']) : 'No date set'],
            ])))
            . work_notice_quote((string) $task['description'])
            . '<p>' . action_email_button('Open the task', work_task_link($taskId, (string) $person['role']), '#1676A3') . '</p>');
    }
}

/** A note or file was added: tell the others on the task, and whoever made it. */
function work_notice_note(int $noteId): void
{
    $stmt = db()->prepare('SELECT n.*, t.title, t.created_by, t.assigned_staff_user_id, cp.organization_name FROM client_task_notes n INNER JOIN client_tasks t ON t.id = n.task_id INNER JOIN client_profiles cp ON cp.id = t.client_id WHERE n.id = ?');
    $stmt->execute([$noteId]);
    $note = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$note || !work_notice_on('staff', (int) $note['company_id'])) {
        return;
    }
    $taskId = (int) $note['task_id'];
    foreach (work_notice_people(array_merge(task_assignee_ids($taskId), [(int) $note['assigned_staff_user_id'], (int) $note['created_by']]), (int) $note['user_id']) as $person) {
        work_notice_send((string) $person['email'], 'Note on ' . $note['title'] . ' (' . $note['organization_name'] . ')', 'Note on a task',
            '<p><strong>' . e(work_notice_name((int) $note['user_id'])) . '</strong> wrote on <strong>' . e((string) $note['title']) . '</strong>, ' . e((string) $note['organization_name']) . ':</p>'
            . work_notice_quote((string) $note['body'])
            . ($note['attachment_name'] ? '<p>File: ' . e((string) $note['attachment_name']) . '</p>' : '')
            . '<p>' . action_email_button('Open the task', work_task_link($taskId, (string) $person['role']), '#1676A3') . '</p>');
    }
}

function work_notice_ticket(int $ticketId): ?array
{
    $stmt = db()->prepare('SELECT st.*, cp.organization_name FROM support_tickets st INNER JOIN client_profiles cp ON cp.id = st.client_id WHERE st.id = ?');
    $stmt->execute([$ticketId]);

    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** A ticket was given to somebody. */
function work_notice_ticket_given(int $ticketId, int $userId, int $actorId): void
{
    $ticket = work_notice_ticket($ticketId);
    if (!$ticket || !work_notice_on('staff', (int) $ticket['company_id'])) {
        return;
    }
    foreach (work_notice_people([$userId], $actorId) as $person) {
        work_notice_send((string) $person['email'], 'Ticket for you: ' . $ticket['subject'] . ' (' . $ticket['organization_name'] . ')', 'Ticket for you',
            '<p>Hello ' . e((string) $person['name']) . ',</p><p>' . e(work_notice_name($actorId)) . ' gave you ticket ' . e((string) $ticket['ticket_no']) . ' from <strong>' . e((string) $ticket['organization_name']) . '</strong>: <strong>' . e((string) $ticket['subject']) . '</strong></p>'
            . work_notice_quote((string) $ticket['description'])
            . '<p>' . action_email_button('Open the ticket', site_url('work', 'admin/tickets.php?ticket_id=' . $ticketId), '#1676A3') . '</p>');
    }
}

/** Emails for the office: the person it was given to, or the firm's own addresses while it is nobody's. */
function work_notice_office_emails(array $userIds): array
{
    $emails = array_column(work_notice_people($userIds, 0), 'email');

    return $emails !== [] ? array_values(array_unique($emails)) : staff_request_email_addresses();
}

/** A client opened a ticket, or answered one. */
function work_notice_ticket_from_client(int $ticketId, string $text, bool $isNew): void
{
    $ticket = work_notice_ticket($ticketId);
    if (!$ticket || !work_notice_on('staff', (int) $ticket['company_id'])) {
        return;
    }
    foreach (work_notice_office_emails([(int) $ticket['assigned_staff_user_id']]) as $email) {
        work_notice_send($email, ($isNew ? 'New ticket from ' : 'Reply from ') . $ticket['organization_name'] . ': ' . $ticket['subject'], $isNew ? 'New ticket' : 'The client replied',
            '<p><strong>' . e((string) $ticket['organization_name']) . '</strong> ' . ($isNew ? 'opened ticket ' : 'replied on ticket ') . e((string) $ticket['ticket_no']) . ': <strong>' . e((string) $ticket['subject']) . '</strong></p>'
            . work_notice_quote($text)
            . '<p>' . action_email_button('Open the ticket', site_url('work', 'admin/tickets.php?ticket_id=' . $ticketId), '#1676A3') . '</p>');
    }
}

function work_notice_document_request(int $requestId): ?array
{
    $stmt = db()->prepare('SELECT r.*, cp.organization_name, u.name AS client_name, u.email AS client_email, u.status AS client_login FROM document_requests r
        INNER JOIN client_profiles cp ON cp.id = r.client_id INNER JOIN users u ON u.id = cp.user_id WHERE r.id = ?');
    $stmt->execute([$requestId]);

    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** Ask the client for a document; $again when the one they sent was not accepted. */
function work_notice_document_asked(int $requestId, bool $again = false): void
{
    $request = work_notice_document_request($requestId);
    if (!$request || $request['client_login'] !== 'active' || !work_notice_on('client', (int) $request['company_id'])) {
        return;
    }
    work_notice_send((string) $request['client_email'], ($again ? 'Please send again: ' : 'Document needed: ') . $request['title'], $again ? 'Please send it again' : 'Document needed',
        '<p>Hello ' . e((string) $request['client_name']) . ',</p><p>' . ($again ? 'We could not use the file you sent for ' : 'Please send us this document: ') . '<strong>' . e((string) $request['title']) . '</strong>'
        . ($request['due_date'] ? ', by ' . e(app_date((string) $request['due_date'])) : '') . '.</p>'
        . work_notice_quote((string) ($again ? $request['staff_comment'] : $request['description']))
        . '<p>' . action_email_button('Upload the document', site_url('work', 'dashboard.php?view=document-requests'), '#1676A3') . '</p>');
}

/** The client has sent the document: tell whoever asked for it. */
function work_notice_document_received(int $requestId): void
{
    $request = work_notice_document_request($requestId);
    if (!$request || !work_notice_on('staff', (int) $request['company_id'])) {
        return;
    }
    foreach (work_notice_office_emails([(int) $request['requested_by']]) as $email) {
        work_notice_send($email, 'Document from ' . $request['organization_name'] . ': ' . $request['title'], 'Document received',
            '<p><strong>' . e((string) $request['organization_name']) . '</strong> uploaded <strong>' . e((string) $request['title']) . '</strong>. Please check it.</p>'
            . work_notice_quote((string) $request['client_comment'])
            . '<p>' . action_email_button('Check the document', site_url('work', 'admin/documents.php?view=requests'), '#1676A3') . '</p>');
    }
}

/** The bell: work that waits for this person. */
function work_bell_items(array $user, int $companyId): array
{
    if ($companyId <= 0 || !table_exists('client_tasks')) {
        return [];
    }
    $mine = ($user['role'] ?? '') === 'staff' ? (int) $user['id'] : null;
    $tasks = $mine !== null ? 'staff/index.php?view=tasks' : 'admin/workspace.php?view=tasks&layout=list';
    $items = [
        ['label' => $mine !== null ? 'Tickets for you to answer' : 'Tickets to answer', 'count' => count(work_waiting_tickets($companyId, $mine)), 'url' => url('admin/tickets.php?status=ours')],
        ['label' => 'Late tasks', 'count' => work_open_task_count($companyId, $mine, 't.due_date < ?', [date('Y-m-d')]), 'url' => url($tasks . ($mine !== null ? '&show=late' : '&due=late'))],
    ];
    if ($mine === null) {
        // Work given to an office admin themselves, the Super Admin included.
        $items[] = ['label' => 'Tasks given to you', 'count' => work_open_task_count($companyId, (int) $user['id']), 'url' => url($tasks . '&task_status=open&staff=' . (int) $user['id'])];
    }
    if ($mine !== null) {
        $items[] = ['label' => 'New tasks for you', 'count' => work_open_task_count($companyId, $mine, "t.status = 'new'"), 'url' => url($tasks)];
    }

    return $items;
}

// ---------------------------------------------------------------------------
// Morning reminders
// ---------------------------------------------------------------------------

function work_reminders_on(): bool
{
    action_email_load();

    return wa_setting('work_reminders_on', '1') === '1';
}

/** "3 days late", "today", "in 5 days". */
function work_due_words(string $date): string
{
    $days = (int) (new DateTimeImmutable('today'))->diff(new DateTimeImmutable($date))->format('%r%a');

    return match (true) {
        $days < -1 => abs($days) . ' days late',
        $days === -1 => '1 day late',
        $days === 0 => 'Today',
        $days === 1 => 'Tomorrow',
        default => 'In ' . $days . ' days',
    };
}

/** A heading and a table, or nothing when there are no rows. */
function work_reminder_block(string $title, array $head, array $rows): string
{
    return $rows === [] ? '' : '<h3 style="margin:20px 0 8px;font-size:15px;color:#0f1e33">' . e($title) . ' (' . count($rows) . ')</h3>'
        . action_email_table($head, array_slice($rows, 0, 20)) . (count($rows) > 20 ? '<p>and ' . (count($rows) - 20) . ' more.</p>' : '');
}

/**
 * One email a morning for each staff member with something late, due soon or
 * waiting, and one for the office with everybody's. Nothing to say: no email.
 * Not sent on days the office is closed, nor twice on one day.
 *
 * @return array{sent: int, note: string}
 */
function work_reminders_send(): array
{
    $firmId = attendance_firm_id();
    $today = date('Y-m-d');
    if (!work_desk_ready() || $firmId <= 0 || !work_reminders_on()) {
        return ['sent' => 0, 'note' => 'switched off'];
    }
    if (office_day($today) !== null) {
        return ['sent' => 0, 'note' => 'the office is closed today'];
    }
    $last = (string) wa_setting('work_reminders_last', '');
    if (substr($last, 0, 10) === $today) {
        return ['sent' => 0, 'note' => 'already sent today'];
    }
    wa_setting_put('work_reminders_last', date('Y-m-d H:i:s'));
    // Repeating tasks made since the last email, a closed day in between included.
    $since = max($last, date('Y-m-d', strtotime('-14 days')));
    $since = $last === '' ? $today : $since;
    $sent = 0;
    $soon = date('Y-m-d', strtotime('+3 days'));
    $task = static fn(array $t): array => [(string) $t['title'], (string) $t['organization_name'], $t['due_date'] ? work_due_words((string) $t['due_date']) : 'No date'];
    $deadline = static fn(array $d): array => [$d['type_name'] . ', ' . $d['applicable_period'], (string) $d['organization_name'], work_due_words((string) $d['due_date'])];
    $ticket = static fn(array $t): array => [(string) $t['subject'], (string) $t['organization_name'], work_waiting_words((string) $t['updated_at'])];

    foreach (work_notice_on('staff', $firmId) ? work_people($firmId) : [] as $person) {
        $id = (int) $person['id'];
        $late = work_open_tasks($firmId, $id, 't.due_date < ?', [$today], 200);
        $new = work_open_tasks($firmId, $id, "t.repeat_id IS NOT NULL AND t.status = 'new' AND t.created_at >= ? AND (t.due_date IS NULL OR t.due_date >= ?)", [$since, $today], 200);
        $newIds = array_column($new, 'id');
        $next = array_filter(work_open_tasks($firmId, $id, 't.due_date BETWEEN ? AND ?', [$today, $soon], 200), static fn(array $t): bool => !in_array($t['id'], $newIds, true));
        $html = work_reminder_block('Late', ['Task', 'Client', 'Due'], array_map($task, $late))
            . work_reminder_block('New', ['Task', 'Client', 'Due'], array_map($task, $new))
            . work_reminder_block('Due in the next 3 days', ['Task', 'Client', 'Due'], array_map($task, array_values($next)))
            . work_reminder_block('Tax and other deadlines', ['Deadline', 'Client', 'Due'], array_map($deadline, work_deadlines($firmId, 7, $id)))
            . work_reminder_block('Tickets waiting for your answer', ['Ticket', 'Client', 'Waiting'], array_map($ticket, work_waiting_tickets($firmId, $id)));
        if ($html !== '') {
            $sent += work_notice_send((string) $person['email'], 'Your work today, ' . app_date($today) . ($late !== [] ? ': ' . count($late) . ' late' : ''), 'Your work today',
                '<p>Good morning ' . e((string) $person['name']) . ',</p>' . $html . '<p>' . action_email_button('Open my work', site_url('work', $person['role'] === 'admin' ? 'admin/workspace.php' : 'staff/index.php'), '#1676A3') . '</p>') ? 1 : 0;
        }
    }

    $withStaff = static fn(array $t): array => [...$task($t), (string) ($t['staff_name'] ?: 'Nobody')];
    $html = work_reminder_block('Late tasks', ['Task', 'Client', 'Due', 'Staff'], array_map($withStaff, work_open_tasks($firmId, null, 't.due_date < ?', [$today], 200)))
        . work_reminder_block('Tax and other deadlines, next 7 days', ['Deadline', 'Client', 'Due', 'Staff'], array_map(static fn(array $d): array => [...$deadline($d), (string) ($d['staff_name'] ?: 'Nobody')], work_deadlines($firmId, 7)))
        . work_reminder_block('Tickets waiting for our answer', ['Ticket', 'Client', 'Waiting', 'Staff'], array_map(static fn(array $t): array => [...$ticket($t), (string) ($t['staff_name'] ?: 'Nobody')], work_waiting_tickets($firmId)))
        . work_reminder_block('Contracts ending', ['Contract', 'Client', 'Ends'], array_map(static fn(array $c): array => [$c['contract_no'] . ', ' . $c['title'], (string) $c['organization_name'], $c['end_date'] < $today ? 'Ended ' . app_date((string) $c['end_date']) : work_due_words((string) $c['end_date'])], work_ending_contracts($firmId)));
    if ($html !== '') {
        foreach (staff_request_email_addresses() as $email) {
            $sent += work_notice_send($email, 'Office work today, ' . app_date($today), 'Office work today',
                $html . '<p>' . action_email_button('Open the work portal', site_url('work', 'admin/workspace.php'), '#1676A3') . '</p>') ? 1 : 0;
        }
    }

    return ['sent' => $sent, 'note' => $sent > 0 ? 'sent' : 'nothing to report'];
}

/** "Since today", "2 days": how long the client has waited. */
function work_waiting_words(string $since): string
{
    $days = (int) (new DateTimeImmutable(substr($since, 0, 10)))->diff(new DateTimeImmutable('today'))->format('%r%a');

    return $days <= 0 ? 'Since today' : $days . ($days === 1 ? ' day' : ' days');
}
