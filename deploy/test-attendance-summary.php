<?php
declare(strict_types=1);
// Monthly attendance summary, day marks and the dates of new salary runs. Makes practice people and removes them again.
require __DIR__ . '/../app/bootstrap.php';
require_once __DIR__ . '/../app/payroll_engine.php';
function check(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); }

attendance_app_ensure_schema();
office_calendar_ensure_schema();
attendance_summary_ensure_schema();
attendance_summary_ensure_schema(); // twice is harmless
$firm = attendance_firm_id();
if ($firm <= 0) { echo "Attendance summary: firm company not here, skipped.\n"; exit(0); }

check(attendance_bs_month_dates(2083, 9) === ['2026-12-16', '2027-01-14'], 'Poush 2083 dates');
check(attendance_bs_month_dates(2082, 12)[1] === date('Y-m-d', strtotime(bs_to_ad(2083, 1, 1) . ' -1 day')), 'Chaitra ends the day before New Year');

$ids = $years = $runs = [];
$make = static function (string $name, ?string $joined = null) use (&$ids, $firm): int {
    db()->prepare("INSERT INTO users (name, email, password_hash, role, status, company_id) VALUES (?, ?, 'x', 'staff', 'active', ?)")->execute([$name, bin2hex(random_bytes(6)) . '@example.test', $firm]);
    $id = $ids[] = (int) db()->lastInsertId();
    db()->prepare('INSERT INTO payroll_employees (company_id, user_id, employee_code, basic_salary, joined_on) VALUES (?, ?, ?, 30000, ?)')->execute([$firm, $id, 'T' . $id, $joined]);
    return $id;
};
$attend = static function (int $id, string $date, string $in = '09:55', ?string $out = '18:05') use ($firm): void {
    db()->prepare('INSERT INTO attendance (company_id, staff_user_id, attendance_date, check_in_time, check_out_time) VALUES (?, ?, ?, ?, ?)')->execute([$firm, $id, $date, "$date $in:00", $out !== null ? "$date $out:00" : null]);
};
$leave = static function (int $id, string $name, string $from, string $to, string $status = 'approved') use ($firm): void {
    $type = (int) db()->query("SELECT id FROM leave_types WHERE company_id = $firm AND name = " . db()->quote($name))->fetchColumn();
    check($type > 0, 'Leave type ' . $name);
    db()->prepare("INSERT INTO leave_requests (company_id, staff_user_id, leave_type_id, start_date, end_date, total_days, reason, status) VALUES (?, ?, ?, ?, ?, 1, 'Test', ?)")->execute([$firm, $id, $type, $from, $to, $status]);
};
try {
    // Kartik 2083: 18 Oct to 16 Nov 2026, over, 30 days.
    [$from, $to] = attendance_bs_month_dates(2083, 7);
    $off = office_days_off($from, $to);
    $work = [];
    for ($d = $from; $d <= $to; $d = date('Y-m-d', strtotime($d . ' +1 day'))) { if (!isset($off[$d])) $work[] = $d; }
    $length = count($work) + count($off);
    $a = $make('Summary A'); $b = $make('Summary B'); $c = $make('Summary C', $work[10]);

    foreach ($work as $i => $d) {
        if ($i === 0) $attend($a, $d, '10:20');            // late
        elseif ($i === 1) $attend($a, $d, '09:00', null);  // no check-out
        elseif (in_array($i, [2, 3, 4, 5], true)) continue; // 2 unpaid leave, 3 sick leave, 4 and 5 no record
        else $attend($a, $d);
    }
    $attend($a, array_key_first($off), '11:00', '13:00');   // came in on a holiday
    $leave($a, 'Unpaid Leave', $work[2], $work[2]);
    $leave($a, 'Sick Leave', $work[3], $work[3]);
    $leave($a, 'Unpaid Leave', $work[4], $work[4], 'pending'); // not approved: no effect
    $get = static fn(int $id): array => attendance_summary($from, $to)[$id];
    $t = $get($a)['total'];
    check($t['working'] === count($work) && $t['holiday'] === count($off) - 1 && $t['on_holiday'] === 1, 'Working days and holidays');
    check($t['present'] === count($work) - 4 + 1 && $t['late'] === 1 && $t['no_out'] === 1, 'Present, late (not on a holiday), no check-out');
    check($t['unpaid'] === 1 && $t['leave'] === 1 && $t['check'] === 2 && $t['absent'] === 0, 'Leave and days to check');
    check($get($a)['pay_days'] === 29.0, 'Unknown days are paid, unpaid leave is not: ' . $get($a)['pay_days']);
    $sum = 0; foreach (array_keys(ATTENDANCE_DAY_LABELS) as $key) $sum += $t[$key];
    check($sum === $length, 'Every day counted once');

    check(attendance_mark_days($a, [$work[4], $work[0], 'x'], 'absent', $a)[0] === 'success', 'Mark absent');
    check($get($a)['total']['absent'] === 1 && $get($a)['pay_days'] === 28.0, 'Only the day without a record is marked');
    check(attendance_mark_days($a, [$work[5]], 'paid', $a)[0] === 'success' && $get($a)['total']['check'] === 0 && $get($a)['pay_days'] === 28.0, 'Marked paid');
    check(attendance_mark_days($a, [$work[2], array_key_last($off)], 'absent', $a)[0] === 'error', 'Leave and holidays cannot be marked');
    check(attendance_mark_days($a, [date('Y-m-d')], 'absent', $a)[0] === 'error', 'Nor today');
    $attend($a, $work[4]);
    check($get($a)['total']['absent'] === 0 && $get($a)['pay_days'] === 29.0, 'A later correction wins over the mark');
    check(attendance_mark_days($a, [$work[5]], 'clear', $a)[0] === 'success' && $get($a)['total']['check'] === 1, 'Mark cleared');

    check($get($b)['started'] === null && $get($b)['total']['check'] === 0 && $get($b)['pay_days'] === 30.0, 'Nobody is absent before attendance starts');
    $employed = $length - $get($c)['total']['out'];
    check($employed < $length && $get($c)['pay_days'] === (float) min(30, $employed), 'Joined during the month');
    $attend($c, $work[14]);
    check($get($c)['total']['before'] === 4, 'Days before the first check-in are not "please check"');
    check(count(attendance_summary_rows([1 => ['name' => '=x'] + $get($a)])) === 2 && attendance_summary_rows([1 => ['name' => '=x'] + $get($a)])[1][0] === "'=x", 'CSV');


    // Run dates: a Shrawan fiscal year gets Nepali months, end to end without a gap.
    db()->prepare("INSERT INTO fiscal_years (company_id, label, start_date, end_date) VALUES (?, 'TEST 2095', ?, ?)")->execute([$firm, bs_to_ad(2085, 4, 1), date('Y-m-d', strtotime(bs_to_ad(2086, 4, 1) . ' -1 day'))]);
    $fy = $years[] = (int) db()->lastInsertId();
    $next = (string) bs_to_ad(2085, 4, 1);
    for ($p = 1; $p <= 12; $p++) {
        [$s, $e] = payroll_new_run_dates($firm, $fy, $p);
        check($s === $next, "Month $p starts where the last ended");
        check(ad_to_bs($s)[2] === 1, "Month $p starts on day 1");
        $next = date('Y-m-d', strtotime($e . ' +1 day'));
    }
    check($next === bs_to_ad(2086, 4, 1), 'Year is covered');
    $run = static function (int $p, ?array $dates) use ($firm, $fy, &$runs): void {
        db()->prepare("INSERT INTO payroll_runs (company_id, fiscal_year_id, period_no, period_label, period_start, period_end) VALUES (?, ?, ?, 'Test', ?, ?)")->execute([$firm, $fy, $p, $dates[0] ?? null, $dates[1] ?? null]);
        $runs[] = (int) db()->lastInsertId();
    };
    $run(5, null); // an older run, counted the old way
    [, $oldEnd] = payroll_period_range($fy, 5);
    check(payroll_run_range(payroll_run($runs[0])) === payroll_period_range($fy, 5), 'An older run keeps its dates');
    [$s6, $e6] = payroll_new_run_dates($firm, $fy, 6);
    check($s6 === date('Y-m-d', strtotime($oldEnd . ' +1 day')) && $e6 === attendance_bs_month_dates(2085, 9)[1], 'The next one starts the day after it');
    check(payroll_new_run_dates($firm, $fy, 4)[1] === date('Y-m-d', strtotime(payroll_period_range($fy, 5)[0] . ' -1 day')), 'The one before stops the day before it');
    $run(6, [$s6, $e6]);
    check(payroll_run_range(payroll_run($runs[1])) === [$s6, $e6], 'A new run keeps its own dates');
    db()->prepare("INSERT INTO fiscal_years (company_id, label, start_date, end_date) VALUES (?, 'TEST AD', '2031-01-01', '2031-12-31')")->execute([$firm]);
    $ad = $years[] = (int) db()->lastInsertId();
    check(payroll_new_run_dates($firm, $ad, 3) === ['2031-03-01', '2031-03-31'], 'An English fiscal year is counted as before');
} finally {
    if ($runs !== []) db()->exec('DELETE FROM payroll_runs WHERE id IN (' . implode(',', $runs) . ')');
    if ($years !== []) db()->exec('DELETE FROM fiscal_years WHERE id IN (' . implode(',', $years) . ')');
    if ($ids !== []) {
        $in = implode(',', $ids);
        foreach (['leave_requests' => 'staff_user_id', 'attendance' => 'staff_user_id', 'attendance_day_marks' => 'staff_user_id', 'payroll_employees' => 'user_id', 'activity_logs' => 'actor_id', 'users' => 'id'] as $table => $column) {
            if (table_exists($table)) db()->exec("DELETE FROM $table WHERE $column IN ($in)");
        }
    }
}
echo "Attendance summary, day marks and salary run dates passed.\n";
