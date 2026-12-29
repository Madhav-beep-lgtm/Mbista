<?php
/** One row of tabs for every payroll page. Set $payrollTab and, when there is one, $run first. */
$payrollTabRun = !empty($run['id']) ? (int) $run['id'] : 0;
$payrollTabs = [
    'run' => ['Payroll run', 'wallet', 'admin/payroll.php' . ($payrollTabRun ? '?run=' . $payrollTabRun : '')],
    'employees' => ['Employees', 'users', 'admin/payroll-employees.php'],
    'overtime' => ['Overtime review', 'timesheets', 'admin/payroll-overtime.php' . ($payrollTabRun ? '?run=' . $payrollTabRun : '')],
    'service' => ['Service charge', 'coins', 'admin/payroll-service-charge.php' . ($payrollTabRun ? '?run=' . $payrollTabRun : '')],
    'sheet' => ['Salary sheet', 'reports', 'admin/reports-center.php?report=salary-sheet' . ($payrollTabRun ? '&payroll_run=' . $payrollTabRun : '')],
    'settings' => ['Settings', 'settings', 'admin/payroll-settings.php'],
];
?>
<nav class="page-tabs payroll-tabs" aria-label="Payroll pages">
    <?php foreach ($payrollTabs as $payrollTabKey => [$payrollTabName, $payrollTabIcon, $payrollTabUrl]): ?>
        <a href="<?= e(url($payrollTabUrl)) ?>"<?= $payrollTabKey === ($payrollTab ?? '') ? ' aria-current="page"' : '' ?>><?= icon($payrollTabIcon) ?><?= e($payrollTabName) ?></a>
    <?php endforeach; ?>
</nav>
