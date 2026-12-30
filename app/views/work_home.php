<?php
declare(strict_types=1);

/** The administrator's first page on the work portal: what needs attention now. Included by admin/workspace.php. */
$whToday = date('Y-m-d');
$whTasks = static fn(array $query = []): string => url('admin/workspace.php?' . http_build_query(['view' => 'tasks'] + $query));
$whAttention = work_open_tasks($companyId, null, 't.due_date <= ?', [$whToday], 8);
$whMine = work_open_tasks($companyId, $adminId, '1 = 1', [], 50);
$whTimer = work_timer_running($adminId);
$whLate = work_open_task_count($companyId, null, 't.due_date < ?', [$whToday]);
$whWeek = work_open_task_count($companyId, null, 't.due_date BETWEEN ? AND ?', [$whToday, date('Y-m-d', strtotime('+7 days'))]);
$whNobody = work_open_tasks($companyId, null, 't.assigned_staff_user_id IS NULL AND t.team_id IS NULL', [], 6);
$whReview = work_review_ready() ? work_open_tasks($companyId, null, 't.submitted_at IS NOT NULL', [], 50) : [];
$whTickets = work_waiting_tickets($companyId);
$whDeadlines = work_deadlines($companyId, 7);
$whContracts = work_ending_contracts($companyId);
$whUnbilled = work_unbilled($companyId);
$whPeople = $companyId === attendance_firm_id() ? work_people_today() : [];
$whAway = count(array_filter($whPeople, static fn(array $p): bool => in_array($p[2], ['On leave', 'Absent'], true)));
$whDue = static function (string $date): string {
    $words = work_due_words($date);

    return work_task_pill(str_contains($words, 'late') ? 'red' : 'amber', $words, 'calendar');
};
$whLine = static fn(string $href, string $title, string $small, string $right): string => '<li><div style="flex:1"><a href="' . e($href) . '"><b>' . e($title) . '</b></a><small>' . e($small) . '</small></div>' . $right . '</li>';
$whMore = static fn(int $all, int $shown, string $href): string => $all > $shown ? '<p><a href="' . e($href) . '">Show all ' . $all . '</a></p>' : '';
?>
<div class="tk-page">
    <?php require __DIR__ . '/work_timer_bar.php'; ?>
    <section class="tk-kpis">
        <?php foreach ([
            ['red', 'bell', 'Late tasks', (string) $whLate, $whTasks(['layout' => 'list', 'due' => 'late'])],
            ['amber', 'calendar', 'Due in 7 days', (string) $whWeek, $whTasks(['layout' => 'list', 'due' => 'week'])],
            ['teal', 'documents', 'Waiting for review', (string) count($whReview), $whTasks(['layout' => 'list', 'task_status' => 'review'])],
            ['blue', 'tickets', 'Tickets to answer', (string) count($whTickets), url('admin/tickets.php?status=ours')],
            ['violet', 'compliance', 'Deadlines in 7 days', (string) count($whDeadlines), url('admin/compliance.php?view=deadlines')],
            ['green', 'coins', 'Finished, not billed', (string) count($whUnbilled), url('admin/workspace.php?view=invoices')],
            ['gray', 'handshake', 'Contracts ending', (string) count($whContracts), url('admin/workspace.php?view=contracts')],
        ] as [$colour, $kpiIcon, $label, $value, $href]): if (!page_open($href)) { continue; } ?>
            <a class="tk-kpi is-<?= $colour ?>" href="<?= e($href) ?>"><?= icon($kpiIcon) ?><span><?= $label ?></span><b><?= $value ?></b></a>
        <?php endforeach; ?>
    </section>

    <div class="tk-tools">
        <a class="button tk-green" href="<?= e($whTasks(['mode' => 'new'])) ?>"><?= icon('plus') ?>New task</a>
        <a class="button tk-soft-blue" href="<?= e(url('admin/workspace.php?view=repeats')) ?>"><?= icon('reconcile') ?>Repeating tasks</a>
        <?php if (page_open('admin/tickets.php')): ?><a class="button tk-soft-violet" href="<?= e(url('admin/tickets.php?mode=new')) ?>"><?= icon('tickets') ?>New ticket</a><?php endif; ?>
        <?php if (page_open('admin/documents.php')): ?><a class="button tk-soft-amber" href="<?= e(url('admin/documents.php?view=requests')) ?>"><?= icon('documents') ?>Ask for a document</a><?php endif; ?>
    </div>

    <div class="tk-two">
        <?php if ($whMine !== []): ?>
        <section class="mbw-card tk-part">
            <h2><span class="mbw-chip tone-purple"><?= icon('tasks') ?></span>Given to you <i><?= count($whMine) ?></i></h2>
            <ul class="tk-history"><?php foreach (array_slice($whMine, 0, 8) as $task): ?><?= $whLine($whTasks(['task_id' => $task['id']]), (string) $task['title'], (string) $task['organization_name'], $task['due_date'] ? $whDue((string) $task['due_date']) : '') ?><?php endforeach; ?></ul>
            <?= $whMore(count($whMine), 8, $whTasks(['layout' => 'list', 'task_status' => 'open', 'staff' => $adminId])) ?>
        </section>
        <?php endif; ?>
        <?php if ($whReview !== []): ?>
        <section class="mbw-card tk-part">
            <h2><span class="mbw-chip tone-teal"><?= icon('documents') ?></span>Waiting for review <i><?= count($whReview) ?></i></h2>
            <ul class="tk-history"><?php foreach (array_slice($whReview, 0, 8) as $task): ?><?= $whLine($whTasks(['task_id' => $task['id']]), (string) $task['title'], $task['organization_name'] . ', done by ' . ($task['staff_name'] ?: 'the team'), $task['due_date'] ? $whDue((string) $task['due_date']) : '') ?><?php endforeach; ?></ul>
            <?= $whMore(count($whReview), 8, $whTasks(['layout' => 'list', 'task_status' => 'review'])) ?>
        </section>
        <?php endif; ?>
        <section class="mbw-card tk-part">
            <h2><span class="mbw-chip tone-red"><?= icon('bell') ?></span>Late and due today</h2>
            <?php if ($whAttention === []): ?><p>Nothing is late and nothing is due today.</p><?php endif; ?>
            <ul class="tk-history"><?php foreach ($whAttention as $task): ?><?= $whLine($whTasks(['task_id' => $task['id']]), (string) $task['title'], $task['organization_name'] . ', ' . ($task['staff_name'] ?: 'nobody assigned'), $whDue((string) $task['due_date'])) ?><?php endforeach; ?></ul>
            <?= $whMore($whLate, 8, $whTasks(['layout' => 'list', 'due' => 'late'])) ?>
        </section>

        <?php if (page_open('admin/tickets.php')): ?>
        <section class="mbw-card tk-part">
            <h2><span class="mbw-chip tone-blue"><?= icon('tickets') ?></span>Tickets waiting for our answer</h2>
            <?php if ($whTickets === []): ?><p>Every ticket is answered.</p><?php endif; ?>
            <ul class="tk-history"><?php foreach (array_slice($whTickets, 0, 8) as $ticket): ?><?= $whLine(url('admin/tickets.php?ticket_id=' . (int) $ticket['id']), (string) $ticket['subject'], $ticket['organization_name'] . ', ' . ($ticket['staff_name'] ?: 'nobody assigned'), work_task_pill('amber', work_waiting_words((string) $ticket['updated_at']))) ?><?php endforeach; ?></ul>
            <?= $whMore(count($whTickets), 8, url('admin/tickets.php?status=ours')) ?>
        </section>
        <?php endif; ?>

        <?php if ($whPeople !== []): ?>
        <section class="mbw-card tk-part">
            <h2><span class="mbw-chip tone-green"><?= icon('attendance') ?></span>Staff today<?php if ($whAway > 0): ?> <i><?= $whAway ?> away</i><?php endif; ?></h2>
            <ul class="tk-history"><?php foreach ($whPeople as [$personId, $name, $words, $colour]): ?><li><?= work_task_avatar($personId, $name) ?><div style="flex:1"><b><?= e($name) ?></b></div><?= work_task_pill($colour, $words) ?></li><?php endforeach; ?></ul>
        </section>
        <?php endif; ?>

        <?php if (page_open('admin/compliance.php')): ?>
        <section class="mbw-card tk-part">
            <h2><span class="mbw-chip tone-purple"><?= icon('compliance') ?></span>Tax and other deadlines</h2>
            <?php if ($whDeadlines === []): ?><p>None in the next 7 days.</p><?php endif; ?>
            <ul class="tk-history"><?php foreach (array_slice($whDeadlines, 0, 8) as $deadline): ?><?= $whLine(url('admin/compliance.php?view=deadlines'), $deadline['type_name'] . ', ' . $deadline['applicable_period'], $deadline['organization_name'] . ', ' . ($deadline['staff_name'] ?: 'nobody assigned'), $whDue((string) $deadline['due_date'])) ?><?php endforeach; ?></ul>
            <?= $whMore(count($whDeadlines), 8, url('admin/compliance.php?view=deadlines')) ?>
        </section>
        <?php endif; ?>

        <?php if ($whNobody !== []): ?>
        <section class="mbw-card tk-part">
            <h2><span class="mbw-chip tone-amber"><?= icon('users') ?></span>Tasks nobody has</h2>
            <ul class="tk-history"><?php foreach ($whNobody as $task): ?><?= $whLine($whTasks(['task_id' => $task['id']]), (string) $task['title'], (string) $task['organization_name'], $task['due_date'] ? $whDue((string) $task['due_date']) : '') ?><?php endforeach; ?></ul>
            <p><a href="<?= e($whTasks(['layout' => 'list', 'staff' => 'none', 'task_status' => 'open'])) ?>">Show all</a></p>
        </section>
        <?php endif; ?>

        <?php if ($whUnbilled !== []): ?>
        <section class="mbw-card tk-part">
            <h2><span class="mbw-chip tone-green"><?= icon('coins') ?></span>Finished, not billed</h2>
            <ul class="tk-history"><?php foreach (array_slice($whUnbilled, 0, 6) as $line): ?><?= $whLine($whTasks(['task_id' => $line['task_id']]), (string) $line['description'], (string) $line['client'], '<b>' . e(money_text((float) $line['fee'])) . '</b>') ?><?php endforeach; ?></ul>
            <p><a href="<?= e(url('admin/workspace.php?view=invoices')) ?>">Open the list, <?= e(money_text(array_sum(array_map('floatval', array_column($whUnbilled, 'fee'))))) ?> in total</a></p>
        </section>
        <?php endif; ?>

        <?php if ($whContracts !== []): ?>
        <section class="mbw-card tk-part">
            <h2><span class="mbw-chip tone-teal"><?= icon('handshake') ?></span>Contracts ending in 30 days</h2>
            <ul class="tk-history"><?php foreach (array_slice($whContracts, 0, 6) as $contract): ?><?= $whLine(url('admin/workspace.php?view=contracts'), (string) $contract['title'], $contract['organization_name'] . ', ' . $contract['contract_no'], work_task_pill($contract['end_date'] < $whToday ? 'red' : 'amber', ($contract['end_date'] < $whToday ? 'Ended ' : 'Ends ') . app_date((string) $contract['end_date']))) ?><?php endforeach; ?></ul>
        </section>
        <?php endif; ?>
    </div>
</div>
