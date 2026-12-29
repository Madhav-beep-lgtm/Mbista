<?php
declare(strict_types=1);

/**
 * The Salary Sheet report: one payroll run, or the total of every salary month
 * inside the dates (from the start of the year till today, or any dates).
 * A run belongs to its salary month, never to the day it was paid: months paid
 * together on one day used to vanish from the dates chosen.
 */

/** The company's runs whose salary month falls in these dates, oldest first. Cancelled runs are left out. */
function salary_sheet_runs(int $companyId, string $from, string $to): array
{
    require_once __DIR__ . '/payroll_engine.php';
    $stmt = db()->prepare("SELECT * FROM payroll_runs WHERE company_id = ? AND status <> 'cancelled'");
    $stmt->execute([$companyId]);
    $runs = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $run) {
        [$start, $end] = payroll_run_range($run);
        if ($start !== '' && $start <= $to && $end >= $from) {
            $runs[] = $run + ['month_start' => $start];
        }
    }
    usort($runs, static fn (array $a, array $b): int => [$a['month_start'], (int) $a['id']] <=> [$b['month_start'], (int) $b['id']]);

    return $runs;
}

/** The same runs as a list for SQL "IN (...)". Never empty, so the SQL stays valid. */
function salary_sheet_run_ids(int $companyId, string $from, string $to): string
{
    return implode(',', array_map('intval', array_column(salary_sheet_runs($companyId, $from, $to), 'id'))) ?: '0';
}

/** "Bhadra", or "Bhadra (Dashain bonus)" when the run was given a name of its own. */
function salary_sheet_run_name(array $run): string
{
    require_once __DIR__ . '/payroll_engine.php';

    return payroll_run_name($run);
}

/** @return array{title:string,subtitle:string,columns:array,rows:array,totals:?array} */
function salary_sheet_report(int $companyId, string $from, string $to, string $sym, int $runId = 0, int $employeeId = 0): array
{
    require_once __DIR__ . '/payroll_engine.php';
    $nothing = static fn (string $text): array => ['title' => 'Salary Sheet', 'subtitle' => $text, 'columns' => [['Info', 'left', '']], 'rows' => [[$text]], 'totals' => null];
    if (!table_exists('payroll_runs')) {
        return $nothing('Payroll module not available.');
    }
    if ($runId > 0) {
        $stmt = db()->prepare('SELECT * FROM payroll_runs WHERE id = ? AND company_id = ?');
        $stmt->execute([$runId, $companyId]);
        $runs = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } else {
        $runs = salary_sheet_runs($companyId, $from, $to);
    }
    if ($runs === []) {
        return $nothing('No salary month falls in ' . app_date($from) . ' to ' . app_date($to) . '. Create a run under Payroll Processing, or change the dates.');
    }
    $ids = implode(',', array_map('intval', array_column($runs, 'id')));
    $stmt = db()->query("SELECT l.*, pe.employee_code, pe.department, COALESCE(u.name, pe.full_name, CONCAT('Employee ', pe.employee_code)) AS person_name
        FROM payroll_run_lines l INNER JOIN payroll_employees pe ON pe.id = l.payroll_employee_id LEFT JOIN users u ON u.id = pe.user_id
        WHERE l.run_id IN ($ids)" . ($employeeId > 0 ? ' AND l.payroll_employee_id = ' . $employeeId : '') . ' ORDER BY pe.employee_code ASC');
    $lines = $stmt->fetchAll(PDO::FETCH_ASSOC);
    if ($lines === []) {
        return $nothing($employeeId > 0 ? 'This employee is on no payroll run in these dates.' : 'The payroll runs in these dates are not calculated yet.');
    }

    // One column per pay component used, priced as PAID: worked days reduce a
    // component, and the configured figure would not add up to the gross.
    $names = $less = $cells = [];
    if (table_exists('payroll_run_components')) {
        foreach (db()->query("SELECT c.*, l.worked_days, l.period_days FROM payroll_run_components c
                LEFT JOIN payroll_run_lines l ON l.run_id = c.run_id AND l.payroll_employee_id = c.payroll_employee_id
                WHERE c.run_id IN ($ids)" . ($employeeId > 0 ? ' AND c.payroll_employee_id = ' . $employeeId : ''))->fetchAll(PDO::FETCH_ASSOC) as $row) {
            // Overtime has its own column taken from the line; here it would show twice.
            if ($row['posting_behaviour'] === 'non_posting' || in_array($row['category'], ['info', 'overtime'], true)) {
                continue;
            }
            $code = (string) $row['component_code'];
            $names[$code] = (string) $row['component_name'];
            $less[$code] = in_array($row['posting_behaviour'], ['deduction_liability', 'advance_recovery'], true) || in_array($row['category'], ['deduction', 'tax', 'advance_recovery'], true);
            $cells[(int) $row['run_id']][(int) $row['payroll_employee_id']][$code] = payroll_component_row_effective($row);
        }
        ksort($names);
    }
    $earn = array_values(array_filter(array_keys($names), static fn ($code): bool => !$less[$code]));
    $minus = array_values(array_filter(array_keys($names), static fn ($code): bool => $less[$code]));

    // Every figure of a line by column, so the row adds up from Basic to Net Pay.
    $figures = static function (array $line) use ($cells, $earn, $minus): array {
        $own = $cells[(int) $line['run_id']][(int) $line['payroll_employee_id']] ?? [];
        $v = ['basic' => (float) $line['basic']];
        $added = $v['basic'] + (float) $line['overtime'];
        $taken = (float) $line['retirement_employee_month'] + (float) $line['tax_month'] + (float) $line['advance_deduction'];
        foreach ($earn as $code) {
            $added += $v['c:' . $code] = (float) ($own[$code] ?? 0);
        }
        // Allowances of runs made before pay components, and hand adjustments.
        $v['more'] = max(0.0, round((float) $line['gross'] - $added, 2));
        $v['overtime'] = (float) $line['overtime'];
        $v['gross'] = (float) $line['gross'];
        foreach ($minus as $code) {
            $taken += $v['c:' . $code] = (float) ($own[$code] ?? 0);
        }
        $v['otherless'] = max(0.0, round((float) $line['gross'] - $taken - (float) $line['net_pay'], 2));

        return $v + ['taxable' => payroll_line_taxable_month($line), 'ret_emp' => (float) $line['retirement_employee_month'], 'ret_er' => (float) $line['retirement_employer_month'],
            'tax' => (float) $line['tax_month'], 'advance' => (float) $line['advance_deduction'], 'net' => (float) $line['net_pay']];
    };
    $grand = $people = $months = $monthOf = [];
    foreach ($runs as $item) {
        $monthOf[(int) $item['id']] = $item['fiscal_year_id'] . '-' . $item['period_no'];
    }
    $add = static function (array &$sum, array $v): void {
        foreach ($v as $key => $amount) {
            $sum[$key] = round(($sum[$key] ?? 0) + $amount, 2);
        }
    };
    foreach ($lines as $line) {
        $v = $figures($line);
        $person = (int) $line['payroll_employee_id'];
        $run = (int) $line['run_id'];
        $people[$person] ??= ['code' => $line['employee_code'], 'name' => $line['person_name'] . ((string) ($line['department'] ?? '') !== '' ? ' (' . $line['department'] . ')' : ''), 'months' => [], 'sum' => []];
        // Two lots or a bonus in one month are still one month.
        $people[$person]['months'][$monthOf[$run]] = 1;
        $months[$run] ??= ['people' => 0, 'sum' => []];
        $months[$run]['people']++;
        $add($people[$person]['sum'], $v);
        $add($months[$run]['sum'], $v);
        $add($grand, $v);
    }

    $labels = ['basic' => 'Basic', 'more' => 'Other earnings', 'overtime' => 'Overtime', 'gross' => 'Gross', 'otherless' => 'Other deductions', 'taxable' => 'Taxable Rem.',
        'ret_emp' => 'Retirement Emp.', 'ret_er' => 'Retirement Emplr.', 'tax' => 'Income Tax', 'advance' => 'Advance', 'net' => 'Net Pay'];
    $keys = array_values(array_filter(array_keys($grand), static fn ($key): bool => !in_array($key, ['more', 'otherless'], true) || $grand[$key] > 0.01));
    $many = $runId <= 0;
    $byMonth = $many && $employeeId > 0;
    $columns = $byMonth ? [['Month', 'left', ''], ['Status', 'left', '']] : [['Code', 'left', ''], ['Employee', 'left', '']];
    if ($many && !$byMonth) {
        $columns[] = ['Months', 'right', ''];
    }
    foreach ($keys as $key) {
        $code = substr($key, 2);
        $columns[] = [(str_starts_with($key, 'c:') ? $names[$code] . ($less[$code] ? ', less' : '') : $labels[$key]) . ' (' . $sym . ')', 'right', ''];
    }
    $amounts = static fn (array $sum): array => array_map(static fn ($key): string => rc_fmt((float) ($sum[$key] ?? 0)), $keys);

    $rows = $waiting = $monthRows = [];
    foreach ($runs as $run) {
        $status = ucfirst(str_replace('_', ' ', (string) $run['status']));
        if (!in_array($run['status'], ['approved', 'posted', 'paid'], true)) {
            $waiting[] = salary_sheet_run_name($run) . ' (' . strtolower($status) . ')';
        }
        $month = $months[(int) $run['id']] ?? null;
        if ($month !== null) {
            $count = $month['people'] . ($month['people'] === 1 ? ' employee' : ' employees');
            $monthRows[] = $byMonth ? array_merge([salary_sheet_run_name($run), $status], $amounts($month['sum']))
                : array_merge(['', salary_sheet_run_name($run) . ', ' . strtolower($status), $count], $amounts($month['sum']));
        }
    }
    if ($byMonth) {
        $rows = $monthRows;
    } else {
        foreach ($people as $person) {
            $rows[] = array_merge([$person['code'], $person['name']], $many ? [(string) count($person['months'])] : [], $amounts($person['sum']));
        }
        if (count($monthRows) > 1) {
            $rows[] = rc_row(array_merge(['', 'The same total, month by month'], array_fill(0, count($columns) - 2, '')), 'section');
            $rows = array_merge($rows, $monthRows);
        }
    }
    $first = payroll_bs_month_name((int) $runs[0]['period_no']);
    $last = payroll_bs_month_name((int) $runs[count($runs) - 1]['period_no']);
    $monthCount = count(array_unique(array_map(static fn (array $run): string => $run['fiscal_year_id'] . '-' . $run['period_no'], $runs)));
    if ($many) {
        $title = 'Salary Sheet: ' . ($first === $last ? $first : $first . ' to ' . $last) . ($byMonth ? ', ' . reset($people)['name'] : '');
        $subtitle = 'Total of ' . $monthCount . ($monthCount === 1 ? ' month' : ' months') . ' (' . implode(', ', array_map('salary_sheet_run_name', $runs)) . '). Whole salary months are counted.'
            . ($waiting !== [] ? ' Not approved yet, but included: ' . implode(', ', $waiting) . '.' : '');
    } else {
        $title = 'Salary Sheet: ' . salary_sheet_run_name($runs[0]);
        $subtitle = 'Status ' . strtolower(str_replace('_', ' ', (string) $runs[0]['status'])) . ($runs[0]['pay_date'] ? ', pay date ' . app_date((string) $runs[0]['pay_date']) : '') . '.';
    }
    $count = count($people) . (count($people) === 1 ? ' employee' : ' employees');

    return ['title' => $title, 'subtitle' => $subtitle . ' The employer retirement contribution is a cost of the employer and does not reduce net pay.', 'columns' => $columns, 'rows' => $rows,
        'totals' => array_merge($byMonth ? ['Total', ''] : ['', 'Total (' . $count . ')'], $many && !$byMonth ? [''] : [], $amounts($grand))];
}
