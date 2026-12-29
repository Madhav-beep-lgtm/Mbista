<?php
declare(strict_types=1);

/**
 * Salary changes with a start date.
 *
 * A row of payroll_salary_revisions with previous_basic filled in changes the
 * PAY from its date. Older rows (previous_basic NULL) only ever fed the yearly
 * tax estimate and still do nothing else, so no past figure moves by itself.
 *
 * A month in which the salary changes is split by the real days of that Nepali
 * month: 15 days at the old rate, 15 at the new.
 */
function payroll_salary_ready(): bool
{
    static $ready = null;

    return $ready ??= table_exists('payroll_salary_revisions') && column_exists('payroll_salary_revisions', 'previous_basic') && table_exists('payroll_salary_arrears');
}

/** Dated changes that pay follows, oldest first. */
function payroll_salary_changes(int $employeeId): array
{
    if ($employeeId <= 0 || !payroll_salary_ready()) {
        return [];
    }
    $stmt = db()->prepare('SELECT * FROM payroll_salary_revisions WHERE payroll_employee_id = ? AND previous_basic IS NOT NULL ORDER BY effective_from');
    $stmt->execute([$employeeId]);

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/** The monthly basic on one day. $default is the figure on the employee, used when nothing is dated. */
function payroll_salary_on(array $changes, string $date, float $default): float
{
    if ($changes === []) {
        return round($default, 2);
    }
    $basic = (float) $changes[0]['previous_basic'];
    foreach ($changes as $change) {
        if ((string) $change['effective_from'] > $date) {
            break;
        }
        $basic = (float) $change['basic_salary'];
    }

    return round($basic, 2);
}

/**
 * The basic for a stretch of days, with its parts when the salary changed inside it.
 *
 * @return array{basic:float, split:array<int, array{days:int, basic:float, amount:float, from:string}>}
 */
function payroll_salary_between(array $changes, string $from, string $to, float $default): array
{
    if ($changes === [] || $from === '' || $to < $from) {
        return ['basic' => payroll_salary_on($changes, $to, $default), 'split' => []];
    }
    $starts = [$from];
    foreach ($changes as $change) {
        $date = (string) $change['effective_from'];
        if ($date > $from && $date <= $to) {
            $starts[] = $date;
        }
    }
    $days = static fn (string $a, string $b): int => (int) round((strtotime($b) - strtotime($a)) / 86400);
    $all = $days($from, $to) + 1;
    $parts = [];
    foreach ($starts as $i => $start) {
        $basic = payroll_salary_on($changes, $start, $default);
        $count = isset($starts[$i + 1]) ? $days($start, $starts[$i + 1]) : $days($start, $to) + 1;
        $parts[] = ['days' => $count, 'basic' => $basic, 'amount' => round($basic * $count / $all, 2), 'from' => $start];
    }

    return count($parts) === 1
        ? ['basic' => $parts[0]['basic'], 'split' => []]
        : ['basic' => round(array_sum(array_column($parts, 'amount')), 2), 'split' => $parts];
}

/**
 * The days a salary is split over: always the real Nepali month, even for an old
 * run counted in English months, or a change on the 1st would look like it began
 * a day or two inside the month before.
 */
function payroll_salary_month(array $run): array
{
    return payroll_nepali_month((int) ($run['fiscal_year_id'] ?? 0), (int) ($run['period_no'] ?? 1)) ?? payroll_run_range($run);
}

/**
 * The basic one employee earns in the month of a run. A month whose arrears were
 * already paid keeps the salary it was paid at, so recalculating it cannot pay
 * the increase a second time.
 */
function payroll_run_basic(array $employee, array $run, ?array $changes = null): array
{
    $default = (float) ($employee['basic_salary'] ?? 0);
    $changes ??= payroll_salary_changes((int) ($employee['id'] ?? 0));
    if ($changes === []) {
        return ['basic' => round($default, 2), 'split' => []];
    }
    $paid = db()->prepare("SELECT a.paid_basic FROM payroll_salary_arrears a INNER JOIN payroll_runs r ON r.id = a.run_id
        WHERE a.payroll_employee_id = ? AND a.fiscal_year_id = ? AND a.period_no = ? AND r.status <> 'cancelled' ORDER BY a.id LIMIT 1");
    $paid->execute([(int) $employee['id'], (int) $run['fiscal_year_id'], (int) $run['period_no']]);
    $kept = $paid->fetchColumn();
    if ($kept !== false) {
        return ['basic' => round((float) $kept, 2), 'split' => []];
    }
    [$from, $to] = payroll_salary_month($run);

    return payroll_salary_between($changes, $from, $to !== '' ? $to : date('Y-m-d'), $default);
}

/** Keep the salary shown on the employee equal to today's, so a change dated ahead starts by itself. */
function payroll_salary_sync(int $companyId): void
{
    if (!payroll_salary_ready()) {
        return;
    }
    $stmt = db()->prepare('SELECT DISTINCT pe.id, pe.basic_salary FROM payroll_employees pe
        INNER JOIN payroll_salary_revisions s ON s.payroll_employee_id = pe.id AND s.previous_basic IS NOT NULL WHERE pe.company_id = ?');
    $stmt->execute([$companyId]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $employee) {
        $now = payroll_salary_on(payroll_salary_changes((int) $employee['id']), date('Y-m-d'), (float) $employee['basic_salary']);
        if (abs($now - (float) $employee['basic_salary']) > 0.004) {
            db()->prepare('UPDATE payroll_employees SET basic_salary = ? WHERE id = ?')->execute([$now, (int) $employee['id']]);
        }
    }
}

/** Record a salary change. $oldBasic only when the employee record was already edited to the new salary. */
function payroll_salary_change(int $companyId, int $employeeId, string $from, float $newBasic, float $oldBasic, string $reason, int $userId): array
{
    if (!payroll_salary_ready()) {
        return ['ok' => false, 'error' => 'Salary changes are not ready on this server yet. Run the update step (deploy/tasks.sh) first.'];
    }
    $stmt = db()->prepare('SELECT * FROM payroll_employees WHERE id = ? AND company_id = ?');
    $stmt->execute([$employeeId, $companyId]);
    $employee = $stmt->fetch(PDO::FETCH_ASSOC);
    $day = DateTime::createFromFormat('!Y-m-d', $from);
    if (!$employee || !$day || $day->format('Y-m-d') !== $from || $newBasic <= 0) {
        return ['ok' => false, 'error' => 'Choose the employee, the start date and the new basic salary.'];
    }
    $changes = array_values(array_filter(payroll_salary_changes($employeeId), static fn (array $c): bool => (string) $c['effective_from'] !== $from));
    $before = payroll_salary_on($changes, date('Y-m-d', strtotime($from . ' -1 day')), (float) $employee['basic_salary']);
    if ($changes === []) {
        $same = db()->prepare('SELECT previous_basic FROM payroll_salary_revisions WHERE payroll_employee_id = ? AND effective_from = ?');
        $same->execute([$employeeId, $from]);
        $before = $oldBasic > 0 ? round($oldBasic, 2) : round((float) ($same->fetchColumn() ?: $before), 2);
    }
    if (abs($before - $newBasic) < 0.005) {
        return ['ok' => false, 'error' => 'The salary is already ' . number_format($newBasic, 2) . ' before that date. If you have already changed it on the employee, type the old salary too.'];
    }
    db()->prepare('INSERT INTO payroll_salary_revisions (company_id, payroll_employee_id, effective_from, basic_salary, previous_basic, reason, created_by) VALUES (?, ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE basic_salary = VALUES(basic_salary), previous_basic = VALUES(previous_basic), reason = VALUES(reason), created_by = VALUES(created_by)')
        ->execute([$companyId, $employeeId, $from, $newBasic, $before, $reason !== '' ? mb_substr($reason, 0, 255) : null, $userId ?: null]);
    payroll_salary_relink($employeeId);
    payroll_salary_sync($companyId);
    log_activity('payroll_employee', $employeeId, 'salary_change', 'Salary changed from ' . number_format($before, 2) . ' to ' . number_format($newBasic, 2) . ' from ' . $from . '.', $userId);

    return ['ok' => true, 'before' => $before];
}

/** Each change starts from the one before it, whatever order they were entered or removed in. */
function payroll_salary_relink(int $employeeId): void
{
    $before = null;
    foreach (payroll_salary_changes($employeeId) as $change) {
        if ($before !== null && abs((float) $change['previous_basic'] - $before) > 0.004) {
            db()->prepare('UPDATE payroll_salary_revisions SET previous_basic = ? WHERE id = ?')->execute([$before, (int) $change['id']]);
        }
        $before = (float) $change['basic_salary'];
    }
}

/** Remove a change. The salary goes back to what it was before it. */
function payroll_salary_change_delete(int $companyId, int $revisionId, int $userId): void
{
    $stmt = db()->prepare('SELECT * FROM payroll_salary_revisions WHERE id = ? AND company_id = ?');
    $stmt->execute([$revisionId, $companyId]);
    $gone = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$gone) {
        return;
    }
    $employeeId = (int) $gone['payroll_employee_id'];
    $changes = payroll_salary_changes($employeeId);
    db()->prepare('DELETE FROM payroll_salary_revisions WHERE id = ?')->execute([$revisionId]);
    if (($gone['previous_basic'] ?? null) !== null) {
        if ((int) $changes[0]['id'] === $revisionId && isset($changes[1])) {
            db()->prepare('UPDATE payroll_salary_revisions SET previous_basic = ? WHERE id = ?')->execute([$gone['previous_basic'], (int) $changes[1]['id']]);
        }
        if (count($changes) === 1) {
            db()->prepare('UPDATE payroll_employees SET basic_salary = ? WHERE id = ?')->execute([$gone['previous_basic'], $employeeId]);
        }
        payroll_salary_relink($employeeId);
        payroll_salary_sync($companyId);
    }
    log_activity('payroll_employee', $employeeId, 'salary_change_removed', 'Salary change to ' . number_format((float) $gone['basic_salary'], 2) . ' from ' . $gone['effective_from'] . ' removed.', $userId);
}

/**
 * Arrears: approved months that were paid at less than the salary now in force
 * for them. Basic plus every allowance set as a percent of basic.
 *
 * @return array<int, array{name:string, code:string, total:float, retirement:bool, months:array}>
 */
function payroll_arrears_due(int $companyId): array
{
    if (!payroll_salary_ready() || !payroll_kinds_ready()) {
        return [];
    }
    $lines = db()->prepare("SELECT l.*, r.fiscal_year_id, r.period_no, r.period_start, r.period_end, r.period_label
        FROM payroll_run_lines l INNER JOIN payroll_runs r ON r.id = l.run_id
        WHERE l.payroll_employee_id = ? AND r.company_id = ? AND r.run_kind = 'regular' AND r.status IN ('approved', 'posted', 'paid') ORDER BY r.fiscal_year_id, r.period_no");
    $percent = static function (array $employee, float $basic, string $date, float $factor): float {
        $sum = 0.0;
        foreach (payroll_employee_component_lines(['basic_salary' => $basic] + $employee, $date) as $line) {
            $component = $line['component'];
            if ((string) $component['calc_type'] === 'percent_basic' && (int) ($component['include_in_gross'] ?? 1) === 1
                && in_array(payroll_component_behaviour($component), ['earning_expense', 'reimbursement'], true)) {
                $sum += $line['amount'] * (payroll_component_is_regular_pay(['source' => 'standard'] + $component) ? $factor : 1);
            }
        }

        return $sum;
    };
    // Arrears already paid for a month count, so a later correction owes only the rest.
    $already = db()->prepare("SELECT COALESCE(SUM(a.amount), 0) FROM payroll_salary_arrears a INNER JOIN payroll_runs r ON r.id = a.run_id
        WHERE a.payroll_employee_id = ? AND a.fiscal_year_id = ? AND a.period_no = ? AND r.status <> 'cancelled'");
    $due = [];
    foreach (payroll_company_employees($companyId) as $employee) {
        $id = (int) $employee['id'];
        $changes = payroll_salary_changes($id);
        if ($changes === []) {
            continue;
        }
        $lines->execute([$id, $companyId]);
        $months = [];
        foreach ($lines->fetchAll(PDO::FETCH_ASSOC) as $line) {
            [$start, $end] = payroll_salary_month($line);
            if ($end === '' || $end < (string) $changes[0]['effective_from']) {
                continue;
            }
            $trace = json_decode((string) $line['trace'], true) ?: [];
            $paid = round((float) ($trace['unpaid_leave']['original_basic'] ?? ((float) $line['basic'] + (float) $line['unpaid_leave_deduction'])), 2);
            $should = payroll_salary_between($changes, $start, $end, (float) $employee['basic_salary'])['basic'];
            if ($paid <= 0 || $should - $paid < 0.01) {
                continue;
            }
            $factor = $line['worked_days'] !== null && (float) $line['period_days'] > 0 ? min(1.0, (float) $line['worked_days'] / (float) $line['period_days']) : 1.0;
            $amount = round(($should - $paid) * (float) $line['basic'] / $paid + $percent($employee, $should, $end, $factor) - $percent($employee, $paid, $end, $factor), 2);
            $already->execute([$id, (int) $line['fiscal_year_id'], (int) $line['period_no']]);
            $amount = round($amount - (float) $already->fetchColumn(), 2);
            if ($amount > 0) {
                $months[] = ['fiscal_year_id' => (int) $line['fiscal_year_id'], 'period_no' => (int) $line['period_no'], 'paid_basic' => $paid, 'should_basic' => $should, 'amount' => $amount];
            }
        }
        if ($months !== []) {
            $due[$id] = ['name' => (string) $employee['person_name'], 'code' => (string) $employee['employee_code'], 'months' => $months, 'total' => round(array_sum(array_column($months, 'amount')), 2),
                'retirement' => (float) $employee['retirement_employee_rate'] > 0 || (float) $employee['retirement_employer_rate'] > 0];
        }
    }

    return $due;
}

/** One extra payment run for all arrears due, dated in the current month. */
function payroll_pay_arrears(int $companyId, int $fiscalYearId, int $userId): array
{
    $due = payroll_arrears_due($companyId);
    if ($due === []) {
        return ['ok' => false, 'error' => 'No salary arrears are due.'];
    }
    $year = fiscal_year_for_date($companyId, date('Y-m-d'));
    $today = ad_to_bs(date('Y-m-d'));
    $period = $year && $today ? ((int) $today[1] > 3 ? (int) $today[1] - 3 : (int) $today[1] + 9) : 12;
    $made = payroll_create_run($companyId, $year ? (int) $year['id'] : $fiscalYearId, ['kind' => 'extra', 'period_no' => $period, 'period_label' => 'Salary arrears',
        'employee_ids' => array_keys($due), 'amounts' => array_column(array_map(static fn (int $id, array $d): array => [$id, $d['total']], array_keys($due), $due), 1, 0), 'pay_date' => date('Y-m-d')], $userId);
    if (!$made['ok']) {
        return $made;
    }
    $keep = db()->prepare('INSERT INTO payroll_salary_arrears (company_id, payroll_employee_id, run_id, fiscal_year_id, period_no, paid_basic, amount) VALUES (?, ?, ?, ?, ?, ?, ?)');
    $remark = db()->prepare('UPDATE payroll_run_lines SET adj_remark = ? WHERE run_id = ? AND payroll_employee_id = ?');
    foreach ($due as $employeeId => $person) {
        foreach ($person['months'] as $month) {
            $keep->execute([$companyId, $employeeId, $made['run_id'], $month['fiscal_year_id'], $month['period_no'], $month['paid_basic'], $month['amount']]);
        }
        $remark->execute(['Salary arrears for ' . implode(', ', array_map(static fn (array $m): string => payroll_bs_month_name($m['period_no']), $person['months'])), $made['run_id'], $employeeId]);
    }

    return $made;
}
