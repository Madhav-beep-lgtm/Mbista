<?php
declare(strict_types=1);

/**
 * Client tasks as the work site shows them: the board, the graphs, one task's
 * page and the staff's own list. The forms are handled by admin/workspace.php
 * and staff/index.php; what a figure means is decided here, once.
 */

/** status => [label, icon, colour class] */
const WORK_TASK_STATUS = [
    'new' => ['New', 'star', 'blue'],
    'in_progress' => ['In progress', 'reconcile', 'amber'],
    'on_hold' => ['On hold', 'timesheets', 'violet'],
    'completed' => ['Completed', 'badge-check', 'green'],
    'cancelled' => ['Cancelled', 'close', 'gray'],
    'terminated' => ['Terminated', 'close', 'red'],
];
const WORK_TASK_PRIORITY = [
    'low' => ['Low', 'gray'],
    'normal' => ['Normal', 'blue'],
    'high' => ['High', 'amber'],
    'urgent' => ['Urgent', 'red'],
];
const WORK_TASK_OPEN = ['new', 'in_progress', 'on_hold'];

/**
 * How much of a task is done, 0 to 100. Finished is always 100. Otherwise the
 * figure somebody entered, or the share of steps finished. Nothing recorded is
 * 0: a task that was only started has no progress to show yet.
 */
function work_task_progress(array $task, int $steps, int $done): int
{
    if (($task['status'] ?? '') === 'completed') {
        return 100;
    }
    if (isset($task['progress_percent'])) {
        return max(0, min(100, (int) $task['progress_percent']));
    }

    return $steps > 0 ? (int) round($done / $steps * 100) : 0;
}

/** Steps => [total, finished] for work_task_progress(). */
function work_task_steps_done(array $stages): array
{
    return [count($stages), count(array_filter($stages, static fn(array $s): bool => ($s['status'] ?? '') === 'completed'))];
}

/**
 * After a step is finished. A figure entered by hand is lifted to the share of
 * steps done if that is higher, and a new task becomes "in progress".
 */
function work_task_step_finished(int $taskId): void
{
    $stmt = db()->prepare("SELECT COUNT(*), SUM(status = 'completed') FROM task_stages WHERE task_id = ?");
    $stmt->execute([$taskId]);
    [$total, $done] = $stmt->fetch(PDO::FETCH_NUM);
    $share = (int) $total > 0 ? (int) round((int) $done / (int) $total * 100) : 0;
    if (column_exists('client_tasks', 'progress_percent')) {
        db()->prepare('UPDATE client_tasks SET progress_percent = GREATEST(progress_percent, ?) WHERE id = ? AND progress_percent IS NOT NULL')->execute([$share, $taskId]);
    }
    db()->prepare("UPDATE client_tasks SET status = 'in_progress' WHERE id = ? AND status = 'new'")->execute([$taskId]);
}

/** Dates typed on the task form: null when fine, otherwise what is wrong. */
function work_task_dates_problem(string $start, string $due): ?string
{
    foreach (['Start date' => $start, 'Due date' => $due] as $label => $date) {
        $parsed = $date !== '' ? DateTimeImmutable::createFromFormat('!Y-m-d', $date) : null;
        if ($date !== '' && (!$parsed || $parsed->format('Y-m-d') !== $date)) {
            return $label . ' is not a real date.';
        }
    }

    return $start !== '' && $due !== '' && $due < $start ? 'The due date is before the start date.' : null;
}

/** "Due in 3 days" with a colour, or null when there is nothing to say. */
function work_task_due(array $task): ?array
{
    $due = (string) ($task['due_date'] ?? '');
    if ($due === '') {
        return null;
    }
    if (!in_array((string) $task['status'], WORK_TASK_OPEN, true)) {
        return ['gray', app_date($due)];
    }
    $days = (int) (new DateTimeImmutable('today'))->diff(new DateTimeImmutable($due))->format('%r%a');

    return match (true) {
        $days < 0 => ['red', abs($days) . (abs($days) === 1 ? ' day late' : ' days late')],
        $days === 0 => ['amber', 'Due today'],
        $days === 1 => ['amber', 'Due tomorrow'],
        $days <= 7 => ['amber', 'Due in ' . $days . ' days'],
        default => ['gray', app_date($due)],
    };
}

/** A round badge with the person's first letters, always the same colour for the same person. */
function work_task_avatar(int $userId, string $name, bool $lead = false): string
{
    $letters = '';
    foreach (array_slice(array_values(array_filter(preg_split('/[^\p{L}]+/u', $name) ?: [])), 0, 2) as $word) {
        $letters .= mb_strtoupper(mb_substr($word, 0, 1));
    }

    return '<span class="tk-face f' . ($userId % 8) . '" title="' . e($name . ($lead ? ' (lead)' : '')) . '">' . user_face($userId, $letters !== '' ? $letters : '?') . '</span>';
}

function work_task_pill(string $colour, string $text, string $icon = ''): string
{
    return '<span class="tk-pill is-' . $colour . '">' . ($icon !== '' ? icon($icon) : '') . e($text) . '</span>';
}

function work_task_bar(int $progress): string
{
    $colour = $progress >= 100 ? 'green' : ($progress >= 50 ? 'blue' : 'amber');

    return '<div class="tk-bar" role="img" aria-label="' . $progress . '% done"><i class="is-' . $colour . '" style="width:' . $progress . '%"></i></div>';
}

/** The last six months, Nepali or English as the page shows dates, ready to be counted into. */
function work_task_months(): array
{
    $bs = date_mode() === 'bs' ? ad_to_bs(date('Y-m-d')) : null;
    $months = [];
    for ($i = 5; $i >= 0; $i--) {
        if ($bs) {
            $n = $bs[0] * 12 + $bs[1] - 1 - $i;
            [$from, $to] = attendance_bs_month_dates(intdiv($n, 12), $n % 12 + 1);
            $label = mb_substr(BS_MONTHS[$n % 12], 0, 4);
        } else {
            $from = date('Y-m-01', strtotime(date('Y-m-01') . " -$i months"));
            [$to, $label] = [date('Y-m-t', strtotime($from)), date('M', strtotime($from))];
        }
        $months[] = ['label' => $label, 'from' => $from, 'to' => $to, 'created' => 0, 'done' => 0];
    }

    return $months;
}

/** A ring with its list. $parts: [label, count, colour, link]. */
function work_task_donut(array $parts, string $noun): string
{
    $all = array_sum(array_column($parts, 1));
    $arcs = $list = '';
    $at = 0.0;
    foreach ($parts as [$label, $count, $colour, $link]) {
        if ($count <= 0) {
            continue;
        }
        $share = $count / $all * 100;
        $arcs .= '<circle class="tk-arc is-' . $colour . '" cx="21" cy="21" r="15.9155" fill="none" stroke-width="6" stroke-dasharray="' . round($share, 3) . ' ' . round(100 - $share, 3) . '" stroke-dashoffset="' . round(25 - $at, 3) . '"><title>' . e($label . ': ' . $count) . '</title></circle>';
        $list .= '<li><a href="' . e($link) . '"><i class="is-' . $colour . '"></i>' . e($label) . '<b>' . $count . '</b></a></li>';
        $at += $share;
    }

    return '<div class="tk-donut"><svg viewBox="0 0 42 42" role="img" aria-label="' . $all . ' ' . e($noun) . ' by status"><circle cx="21" cy="21" r="15.9155" fill="none" style="stroke:var(--tone-100)" stroke-width="6"/>' . $arcs
        . '<text x="21" y="21.6" text-anchor="middle" dominant-baseline="middle">' . $all . '</text></svg><ul>' . ($list !== '' ? $list : '<li>No ' . e($noun) . ' yet</li>') . '</ul></div>';
}

/** Open work per person, late part in red. $people: user_id, name, total, late. $link(user id or 'none') gives the list. */
function work_task_load(array $people, int $nobody, callable $link, string $empty): string
{
    $most = max(1, $nobody, ...array_map('intval', array_column($people, 'total') ?: [1]));
    $out = '';
    foreach (array_slice($people, 0, 7) as $person) {
        $total = (int) $person['total'];
        $late = (int) $person['late'];
        $out .= '<li><a href="' . e($link($person['user_id'])) . '" title="' . $total . ' open, ' . $late . ' late"><span>' . e((string) $person['name']) . '</span><em><i class="is-red" style="width:' . round($late / $most * 100, 1) . '%"></i><i class="is-blue" style="width:' . round(($total - $late) / $most * 100, 1) . '%"></i></em><b>' . $total . '</b></a></li>';
    }
    if ($nobody > 0) {
        $out .= '<li><a href="' . e($link('none')) . '"><span>Nobody</span><em><i class="is-gray" style="width:' . round($nobody / $most * 100, 1) . '%"></i></em><b>' . $nobody . '</b></a></li>';
    }

    return '<ul class="tk-load">' . ($out !== '' ? $out : '<li>' . e($empty) . '</li>') . '</ul><p class="tk-key"><i class="is-red"></i>Late <i class="is-blue"></i>On time</p>';
}

/** Two columns a month: created and finished. */
function work_task_columns(array $months, string $finished): string
{
    $top = max(1, ...array_column($months, 'created'), ...array_column($months, 'done'));
    $out = '';
    foreach ($months as $month) {
        $out .= '<div title="' . e($month['label'] . ': ' . $month['created'] . ' created, ' . $month['done'] . ' ' . strtolower($finished)) . '"><span>';
        foreach (['created' => 'blue', 'done' => 'green'] as $key => $colour) {
            $out .= '<i class="is-' . $colour . '" style="height:' . round($month[$key] / $top * 100) . '%"><b>' . ($month[$key] ?: '') . '</b></i>';
        }
        $out .= '</span><small>' . e($month['label']) . '</small></div>';
    }

    return '<div class="tk-columns">' . $out . '</div><p class="tk-key"><i class="is-blue"></i>Created <i class="is-green"></i>' . e($finished) . '</p>';
}

/** The graphs and the counts on top, for one company. */
function work_task_stats(int $companyId): array
{
    $today = date('Y-m-d');
    $stmt = db()->prepare('SELECT status, COUNT(*) FROM client_tasks WHERE company_id = ? GROUP BY status');
    $stmt->execute([$companyId]);
    $status = array_map('intval', $stmt->fetchAll(PDO::FETCH_KEY_PAIR)) + array_fill_keys(array_keys(WORK_TASK_STATUS), 0);
    $open = "status IN ('new','in_progress','on_hold')";
    $stmt = db()->prepare("SELECT SUM(due_date < ?), SUM(due_date BETWEEN ? AND ?) FROM client_tasks WHERE company_id = ? AND $open");
    $stmt->execute([$today, $today, date('Y-m-d', strtotime('+7 days')), $companyId]);
    [$late, $week] = array_map('intval', $stmt->fetch(PDO::FETCH_NUM));

    // Open tasks per person. A task shared by two people counts for both.
    $people = table_exists('client_task_assignees')
        ? 'SELECT a.user_id, u.name, t.id, t.due_date FROM client_task_assignees a INNER JOIN client_tasks t ON t.id = a.task_id INNER JOIN users u ON u.id = a.user_id'
        : 'SELECT u.id AS user_id, u.name, t.id, t.due_date FROM client_tasks t INNER JOIN users u ON u.id = t.assigned_staff_user_id';
    $stmt = db()->prepare("SELECT w.user_id, w.name, COUNT(*) AS total, SUM(w.due_date IS NOT NULL AND w.due_date < ?) AS late FROM ($people WHERE t.company_id = ? AND t.$open) w GROUP BY w.user_id, w.name ORDER BY total DESC, w.name");
    $stmt->execute([$today, $companyId]);
    $staff = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $nobody = table_exists('client_task_assignees') ? 'NOT EXISTS (SELECT 1 FROM client_task_assignees a WHERE a.task_id = client_tasks.id)' : 'assigned_staff_user_id IS NULL';
    $stmt = db()->prepare("SELECT COUNT(*) FROM client_tasks WHERE company_id = ? AND $open AND $nobody");
    $stmt->execute([$companyId]);
    $unassigned = (int) $stmt->fetchColumn();

    $months = work_task_months();
    foreach (['created' => 'DATE(created_at)', 'done' => "CASE WHEN status = 'completed' THEN DATE(completed_at) END"] as $key => $column) {
        $stmt = db()->prepare("SELECT $column AS day, COUNT(*) FROM client_tasks WHERE company_id = ? AND $column >= ? GROUP BY day");
        $stmt->execute([$companyId, $months[0]['from']]);
        foreach ($stmt->fetchAll(PDO::FETCH_KEY_PAIR) as $day => $count) {
            foreach ($months as &$month) {
                if ($day >= $month['from'] && $day <= $month['to']) {
                    $month[$key] += (int) $count;
                }
            }
            unset($month);
        }
    }

    $review = 0;
    if (work_review_ready()) {
        $stmt = db()->prepare("SELECT COUNT(*) FROM client_tasks WHERE company_id = ? AND $open AND submitted_at IS NOT NULL");
        $stmt->execute([$companyId]);
        $review = (int) $stmt->fetchColumn();
    }

    return ['review' => $review, 'status' => $status, 'open' => $status['new'] + $status['in_progress'] + $status['on_hold'], 'late' => $late, 'week' => $week, 'staff' => $staff, 'unassigned' => $unassigned, 'months' => $months, 'done_month' => $months[5]['done']];
}

/** What happened to a task, newest first. */
function work_task_history(int $taskId): array
{
    $stmt = db()->prepare("SELECT l.action, l.details, l.created_at, l.actor_id, u.name FROM activity_logs l LEFT JOIN users u ON u.id = l.actor_id
        WHERE (l.entity_type = 'client_task' AND l.entity_id = ?) OR (l.entity_type = 'task_stage' AND l.entity_id IN (SELECT id FROM task_stages WHERE task_id = ?))
        ORDER BY l.id DESC LIMIT 40");
    $stmt->execute([$taskId, $taskId]);

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}
