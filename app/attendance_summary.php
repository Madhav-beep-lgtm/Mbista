<?php
declare(strict_types=1);

/**
 * The firm's attendance added up for a month: what the Monthly Summary page
 * shows and what "Fill days from attendance" puts on the salary sheet.
 *
 * A working day with no record is never taken as absent by itself. It stays
 * "please check", and paid, until somebody marks it.
 */

const ATTENDANCE_DAY_LABELS = [
    'present' => 'Present',
    'holiday' => 'Holiday',
    'leave' => 'Paid leave',
    'unpaid' => 'Unpaid leave',
    'absent' => 'Absent',
    'paid' => 'Paid day (marked)',
    'check' => 'Please check',
    'before' => 'Before attendance started',
    'ahead' => 'Not yet',
    'out' => 'Not employed',
];

/** New table and two new empty columns. Nothing that exists is changed. */
function attendance_summary_ensure_schema(): void
{
    db()->exec("CREATE TABLE IF NOT EXISTS `attendance_day_marks` (
        `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
        `company_id` INT UNSIGNED NOT NULL,
        `staff_user_id` INT UNSIGNED NOT NULL,
        `mark_date` DATE NOT NULL,
        `mark` ENUM('absent','paid') NOT NULL,
        `marked_by` INT UNSIGNED DEFAULT NULL,
        `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`),
        UNIQUE KEY `uq_attendance_mark` (`staff_user_id`, `mark_date`),
        CONSTRAINT `fk_attendance_mark_user` FOREIGN KEY (`staff_user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
        CONSTRAINT `fk_attendance_mark_company` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    if (table_exists('payroll_runs') && db()->query("SHOW COLUMNS FROM payroll_runs LIKE 'period_start'")->fetch() === false) {
        db()->exec('ALTER TABLE `payroll_runs` ADD COLUMN `period_start` DATE NULL AFTER `period_label`, ADD COLUMN `period_end` DATE NULL AFTER `period_start`');
    }
}

function attendance_summary_ready(): bool
{
    return attendance_app_ready() && table_exists('attendance_day_marks');
}

/** First and last AD date of a Nepali month. */
function attendance_bs_month_dates(int $year, int $month): array
{
    $first = (string) bs_to_ad($year, $month, 1);

    return [$first, date('Y-m-d', strtotime($first . ' +' . (bs_month_days($year, $month) - 1) . ' days'))];
}

/**
 * Every day of every person between two dates, and the totals.
 *
 * Returns user id => ['name', 'days' => date => ['status', 'in', 'out', 'hours',
 * 'late', 'note'], 'total' => [...], 'started' => first date with a record or
 * null, 'pay_days' => days to pay out of the payroll's standard month].
 * Without $userIds: the firm's staff, and anyone else with a record.
 */
function attendance_summary(string $from, string $to, ?array $userIds = null): array
{
    require_once __DIR__ . '/payroll_engine.php';
    $firmId = attendance_firm_id();
    $people = [];
    if ($userIds === null) {
        foreach (attendance_app_staff() as $person) {
            $people[(int) $person['id']] = (string) $person['name'];
        }
        $stmt = db()->prepare('SELECT DISTINCT u.id, u.name FROM attendance a INNER JOIN users u ON u.id = a.staff_user_id WHERE a.company_id = ? AND a.attendance_date BETWEEN ? AND ?');
        $stmt->execute([$firmId, $from, $to]);
        $people += $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
    } elseif ($userIds !== []) {
        $people = db()->query('SELECT id, name FROM users WHERE id IN (' . implode(',', array_map('intval', $userIds)) . ')')->fetchAll(PDO::FETCH_KEY_PAIR);
    }
    if ($people === [] || $firmId <= 0) {
        return [];
    }
    asort($people, SORT_FLAG_CASE | SORT_STRING);
    $in = implode(',', array_map('intval', array_keys($people)));

    $records = $marks = $leaves = $employed = [];
    $stmt = db()->prepare("SELECT staff_user_id, attendance_date, check_in_time, check_out_time, remarks FROM attendance WHERE company_id = ? AND staff_user_id IN ($in) AND attendance_date BETWEEN ? AND ?");
    $stmt->execute([$firmId, $from, $to]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $records[(int) $row['staff_user_id']][$row['attendance_date']] = $row;
    }
    $stmt = db()->prepare("SELECT staff_user_id, MIN(attendance_date) FROM attendance WHERE company_id = ? AND staff_user_id IN ($in) AND check_in_time IS NOT NULL GROUP BY staff_user_id");
    $stmt->execute([$firmId]);
    $started = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
    if (table_exists('attendance_day_marks')) {
        $stmt = db()->prepare("SELECT staff_user_id, mark_date, mark FROM attendance_day_marks WHERE company_id = ? AND staff_user_id IN ($in) AND mark_date BETWEEN ? AND ?");
        $stmt->execute([$firmId, $from, $to]);
        foreach ($stmt->fetchAll(PDO::FETCH_NUM) as [$id, $date, $mark]) {
            $marks[(int) $id][$date] = $mark;
        }
    }
    $stmt = db()->prepare("SELECT r.staff_user_id, r.start_date, r.end_date, t.name, t.deduct_salary FROM leave_requests r INNER JOIN leave_types t ON t.id = r.leave_type_id
        WHERE r.company_id = ? AND r.status = 'approved' AND r.staff_user_id IN ($in) AND r.start_date <= ? AND r.end_date >= ? ORDER BY t.deduct_salary DESC");
    $stmt->execute([$firmId, $to, $from]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $leaves[(int) $row['staff_user_id']][] = $row;
    }
    $stmt = db()->prepare("SELECT user_id, joined_on, terminated_on FROM payroll_employees WHERE company_id = ? AND user_id IN ($in)");
    $stmt->execute([$firmId]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $employed[(int) $row['user_id']] = $row;
    }

    $settings = payroll_settings($firmId);
    $standard = max(1.0, (float) ($settings['standard_working_days'] ?? 30));
    $cutsUnpaid = (int) ($settings['deduct_unpaid_leave'] ?? 1) === 1;
    $daysOff = office_days_off($from, $to);
    $workStart = attendance_work_time('work_start_time', '10:00');
    $today = date('Y-m-d');
    $dates = [];
    for ($day = new DateTimeImmutable($from), $end = new DateTimeImmutable($to); $day <= $end; $day = $day->modify('+1 day')) {
        $dates[] = $day->format('Y-m-d');
    }

    $summary = [];
    foreach ($people as $id => $name) {
        $id = (int) $id;
        $total = array_fill_keys(array_keys(ATTENDANCE_DAY_LABELS), 0) + ['working' => 0, 'on_holiday' => 0, 'late' => 0, 'no_out' => 0, 'hours' => 0.0];
        $joined = (string) ($employed[$id]['joined_on'] ?? '');
        $left = (string) ($employed[$id]['terminated_on'] ?? '');
        $days = [];
        foreach ($dates as $date) {
            $row = $records[$id][$date] ?? null;
            $off = $daysOff[$date] ?? null;
            $leave = null;
            foreach ($leaves[$id] ?? [] as $candidate) {
                if ($date >= $candidate['start_date'] && $date <= $candidate['end_date']) {
                    $leave = $candidate; // unpaid leave is first in the list
                    break;
                }
            }
            $checkedIn = $row !== null && $row['check_in_time'] !== null;
            $status = match (true) {
                ($joined !== '' && $date < $joined) || ($left !== '' && $date > $left) => 'out',
                // Payroll cuts approved unpaid leave by calendar days, holidays included.
                $leave !== null && (int) $leave['deduct_salary'] === 1 => 'unpaid',
                $checkedIn => 'present',
                $off !== null => 'holiday',
                $leave !== null => 'leave',
                isset($marks[$id][$date]) => $marks[$id][$date],
                $date >= $today => 'ahead',
                !isset($started[$id]) || $date < $started[$id] => 'before',
                default => 'check',
            };
            $late = $checkedIn && $off === null && substr((string) $row['check_in_time'], 0, 10) === $date && substr((string) $row['check_in_time'], 11, 5) > $workStart;
            $hours = $row !== null ? attendance_hours_worked($row['check_in_time'], $row['check_out_time']) : 0.0;
            $days[$date] = [
                'status' => $status, 'in' => $row['check_in_time'] ?? null, 'out' => $row['check_out_time'] ?? null, 'hours' => $hours, 'late' => $late,
                'note' => implode(', ', array_filter([$off['name'] ?? '', $leave['name'] ?? '', (string) ($row['remarks'] ?? '')])),
            ];
            $total[$status]++;
            $total['hours'] += $hours;
            $total['late'] += $late ? 1 : 0;
            $total['no_out'] += $checkedIn && $row['check_out_time'] === null && $date < $today ? 1 : 0;
            if ($status !== 'out') {
                $total[$off !== null ? 'on_holiday' : 'working'] += $off === null || $status === 'present' ? 1 : 0;
            }
        }
        // Out of the standard month (30), as the salary sheet counts. Somebody
        // employed for part of the month starts from the days they were employed.
        $payFrom = $total['out'] > 0 ? min($standard, count($dates) - $total['out']) : $standard;
        $summary[$id] = [
            'name' => (string) $name,
            'days' => $days,
            'total' => ['hours' => round($total['hours'], 2)] + $total,
            'started' => $started[$id] ?? null,
            'pay_days' => (float) max(0, $payFrom - $total['absent'] - ($cutsUnpaid ? $total['unpaid'] : 0)),
        ];
    }

    return $summary;
}

/** Marks days as absent or paid, or clears the mark. Only days without a check-in can be marked. Returns [flash key, message]. */
function attendance_mark_days(int $userId, array $dates, string $mark, int $actorId): array
{
    $dates = array_values(array_unique(array_filter(array_map('strval', $dates), static fn(string $d): bool => preg_match('/^\d{4}-\d{2}-\d{2}$/D', $d) === 1 && $d < date('Y-m-d'))));
    sort($dates);
    if (!in_array($mark, ['absent', 'paid', 'clear'], true) || $dates === [] || count($dates) > 62) {
        return ['error', 'Tick the days first.'];
    }
    $person = attendance_summary($dates[0], $dates[count($dates) - 1], [$userId])[$userId] ?? null;
    if ($person === null || ($person['started'] === null && attendance_app_user($userId) === null)) {
        return ['error', 'That person is not on the firm\'s staff list.'];
    }
    $dates = array_values(array_filter($dates, static fn(string $d): bool => in_array($person['days'][$d]['status'], ['check', 'before', 'absent', 'paid'], true)));
    if ($dates === []) {
        return ['error', 'Those days already have attendance, leave or a holiday.'];
    }
    $firmId = attendance_firm_id();
    $save = $mark === 'clear'
        ? db()->prepare('DELETE FROM attendance_day_marks WHERE company_id = ? AND staff_user_id = ? AND mark_date = ?')
        : db()->prepare('INSERT INTO attendance_day_marks (company_id, staff_user_id, mark_date, mark, marked_by) VALUES (?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE mark = VALUES(mark), marked_by = VALUES(marked_by)');
    foreach ($dates as $date) {
        $save->execute($mark === 'clear' ? [$firmId, $userId, $date] : [$firmId, $userId, $date, $mark, $actorId]);
    }
    $what = ['absent' => 'marked absent', 'paid' => 'marked as paid', 'clear' => 'cleared'][$mark];
    log_activity('attendance', $userId, 'days_' . $mark, $person['name'] . ': ' . implode(', ', $dates) . ' ' . $what . '.', $actorId);

    return ['success', count($dates) . (count($dates) === 1 ? ' day ' : ' days ') . $what . ' for ' . $person['name'] . '.'];
}

/** The month's summary as rows for a CSV file, heading first. */
function attendance_summary_rows(array $summary): array
{
    $rows = [['Staff', 'Working days', 'Present', 'Worked on holiday', 'Holidays', 'Paid leave', 'Unpaid leave', 'Absent', 'Marked paid', 'Please check', 'Before attendance started', 'Not yet', 'Not employed', 'Late days', 'No check-out', 'Hours', 'Days to pay']];
    foreach ($summary as $person) {
        $t = $person['total'];
        $rows[] = [attendance_csv_cell($person['name']), $t['working'], $t['present'], $t['on_holiday'], $t['holiday'], $t['leave'], $t['unpaid'], $t['absent'], $t['paid'], $t['check'], $t['before'], $t['ahead'], $t['out'], $t['late'], $t['no_out'], $t['hours'], $person['pay_days']];
    }

    return $rows;
}

/** A cell that starts like a formula must open as text. */
function attendance_csv_cell(string $cell): string
{
    return preg_match('/^[=+\-@\t]/', $cell) ? "'" . $cell : $cell;
}
