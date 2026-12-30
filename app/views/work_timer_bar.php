<?php
declare(strict_types=1);

/** "The timer is running on ...", with a Stop button. $whTimer: work_timer_running() or null. */
$whTimerPage = (current_user()['role'] ?? '') === 'admin' ? 'admin/workspace.php?view=tasks' : 'staff/index.php?view=tasks';
if ($whTimer): ?>
<section class="mbw-card tk-row" id="workTimer" data-since="<?= max(0, time() - strtotime((string) $whTimer['started_at'])) ?>">
    <span class="mbw-chip tone-green"><?= icon('timesheets') ?></span>
    <div style="flex:1 1 200px"><b><a href="<?= e(url($whTimerPage . '&task_id=' . (int) $whTimer['task_id'])) ?>"><?= e((string) $whTimer['title']) ?></a></b><br><small>Timer started at <?= e(date('g:i A', strtotime((string) $whTimer['started_at']))) ?></small></div>
    <b data-clock style="font-size:20px;font-variant-numeric:tabular-nums"></b>
    <form method="post" action="<?= e(url($whTimerPage)) ?>"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="timer_stop"><input type="hidden" name="return_task" value="<?= (int) ($_GET['task_id'] ?? 0) ?>"><button class="button tk-red"><?= icon('timesheets') ?>Stop</button></form>
</section>
<script>
(function () {
    var bar = document.getElementById('workTimer'), clock = bar.querySelector('[data-clock]'), from = Date.now() - bar.dataset.since * 1000;
    var show = function () {
        var s = Math.floor((Date.now() - from) / 1000), two = function (n) { return (n < 10 ? '0' : '') + n; };
        clock.textContent = Math.floor(s / 3600) + ':' + two(Math.floor(s / 60) % 60) + ':' + two(s % 60);
    };
    show();
    setInterval(show, 1000);
})();
</script>
<?php endif; ?>
