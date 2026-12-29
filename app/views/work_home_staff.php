<?php
declare(strict_types=1);

/** The staff member's first page: their own work for today. Included by staff/index.php. */
$whToday = date('Y-m-d');
$whTask = static fn(int $id): string => url('staff/index.php?view=tasks&task_id=' . $id);
$whNow = work_open_tasks($companyId, $staffId, 't.due_date <= ?', [$whToday], 10);
$whNext = work_open_tasks($companyId, $staffId, '(t.due_date > ? OR t.due_date IS NULL)', [$whToday], 8);
$whReview = work_review_ready() ? array_values(array_filter(work_open_tasks($companyId, null, 't.submitted_at IS NOT NULL AND t.reviewer_user_id = ?', [$staffId], 20), static fn(array $t): bool => !work_task_given_to(['id' => $t['id'], 'assigned_staff_user_id' => $t['staff_id']], $staffId))) : [];
$whTickets = work_waiting_tickets($companyId, $staffId);
$whDeadlines = work_deadlines($companyId, 7, $staffId);
$whTimer = work_timer_running($staffId);
$whPill = static function (?string $date): string {
    if (!$date) {
        return '';
    }
    $words = work_due_words($date);

    return work_task_pill(str_contains($words, 'late') ? 'red' : (str_starts_with($words, 'In ') ? 'gray' : 'amber'), $words, 'calendar');
};
$whLine = static fn(string $href, string $title, string $small, string $right): string => '<li><div style="flex:1"><a href="' . e($href) . '"><b>' . e($title) . '</b></a><small>' . e($small) . '</small></div>' . $right . '</li>';
?>
<div class="tk-page">
    <?php require __DIR__ . '/work_timer_bar.php'; ?>
    <section class="tk-kpis">
        <?php foreach ([
            ['blue', 'tasks', 'Open tasks', (string) $openTasks, 'staff/index.php?view=tasks'],
            ['red', 'bell', 'Late', (string) work_open_task_count($companyId, $staffId, 't.due_date < ?', [$whToday]), 'staff/index.php?view=tasks&show=late'],
            ['amber', 'tickets', 'Tickets to answer', (string) count($whTickets), 'admin/tickets.php?status=ours'],
            ['violet', 'messages', 'Unread chats', (string) $unreadMessageCount, 'admin/messages.php'],
            ['green', 'timesheets', 'Hours this week', rtrim(rtrim(number_format((float) $weeklyHours, 2), '0'), '.'), 'admin/hr.php?view=timesheets'],
            ['teal', 'clients', 'My clients', (string) $activeClients, 'staff/index.php?view=clients'],
        ] as [$colour, $kpiIcon, $label, $value, $path]): if (!page_open($path)) { continue; } ?>
            <a class="tk-kpi is-<?= $colour ?>" href="<?= e(url($path)) ?>"><?= icon($kpiIcon) ?><span><?= $label ?></span><b><?= e($value) ?></b></a>
        <?php endforeach; ?>
    </section>

    <div class="tk-two">
        <?php if ($whReview !== []): ?>
        <section class="mbw-card tk-part">
            <h2><span class="mbw-chip tone-teal"><?= icon('documents') ?></span>For you to review <i><?= count($whReview) ?></i></h2>
            <ul class="tk-history"><?php foreach ($whReview as $task): ?><?= $whLine($whTask((int) $task['id']), (string) $task['title'], $task['organization_name'] . ', done by ' . ($task['staff_name'] ?: 'the team'), $whPill($task['due_date'])) ?><?php endforeach; ?></ul>
        </section>
        <?php endif; ?>
        <section class="mbw-card tk-part">
            <h2><span class="mbw-chip tone-red"><?= icon('bell') ?></span>Late and due today</h2>
            <?php if ($whNow === []): ?><p>Nothing is late and nothing is due today.</p><?php endif; ?>
            <ul class="tk-history"><?php foreach ($whNow as $task): ?><?= $whLine($whTask((int) $task['id']), (string) $task['title'], (string) $task['organization_name'], $whPill($task['due_date'])) ?><?php endforeach; ?></ul>
        </section>
        <section class="mbw-card tk-part">
            <h2><span class="mbw-chip tone-blue"><?= icon('tasks') ?></span>Next</h2>
            <?php if ($whNext === []): ?><p>No other open tasks.</p><?php endif; ?>
            <ul class="tk-history"><?php foreach ($whNext as $task): ?><?= $whLine($whTask((int) $task['id']), (string) $task['title'], (string) $task['organization_name'], $whPill($task['due_date'])) ?><?php endforeach; ?></ul>
            <p><a href="<?= e(url('staff/index.php?view=tasks')) ?>">All my tasks</a></p>
        </section>
        <?php if (page_open('admin/tickets.php')): ?>
        <section class="mbw-card tk-part">
            <h2><span class="mbw-chip tone-amber"><?= icon('tickets') ?></span>Tickets waiting for your answer</h2>
            <?php if ($whTickets === []): ?><p>Every ticket of yours is answered.</p><?php endif; ?>
            <ul class="tk-history"><?php foreach (array_slice($whTickets, 0, 8) as $ticket): ?><?= $whLine(url('admin/tickets.php?ticket_id=' . (int) $ticket['id']), (string) $ticket['subject'], (string) $ticket['organization_name'], work_task_pill('amber', work_waiting_words((string) $ticket['updated_at']))) ?><?php endforeach; ?></ul>
        </section>
        <?php endif; ?>
        <?php if (page_open('admin/compliance.php')): ?>
        <section class="mbw-card tk-part">
            <h2><span class="mbw-chip tone-purple"><?= icon('compliance') ?></span>Tax and other deadlines given to you</h2>
            <?php if ($whDeadlines === []): ?><p>None in the next 7 days.</p><?php endif; ?>
            <ul class="tk-history"><?php foreach (array_slice($whDeadlines, 0, 8) as $deadline): ?><?= $whLine(url('admin/compliance.php?view=deadlines'), $deadline['type_name'] . ', ' . $deadline['applicable_period'], (string) $deadline['organization_name'], $whPill($deadline['due_date'])) ?><?php endforeach; ?></ul>
        </section>
        <?php endif; ?>
    </div>
</div>
