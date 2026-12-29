<?php
declare(strict_types=1);

/**
 * More than one payroll run in the same month.
 *
 *   regular  the month's salary. It may be paid in lots, each person on one lot only.
 *   extra    bonus, arrears or other pay on top of the salary. Only the typed
 *            amounts are paid, and only the tax they add to the year is taken.
 *   part     a part of this month's salary paid early. It is an advance: no tax
 *            now, and the month's salary run takes it back in full.
 */
function payroll_run_kind(array $run): string
{
    $kind = (string) ($run['run_kind'] ?? 'regular');

    return in_array($kind, ['extra', 'part'], true) ? $kind : 'regular';
}

function payroll_kinds_ready(): bool
{
    static $ready = null;

    return $ready ??= table_exists('payroll_runs') && column_exists('payroll_runs', 'run_kind');
}

/** "Bhadra", "Bhadra lot 2", or "Bhadra (Dashain bonus)" when the run has a name of its own. */
function payroll_run_name(array $run): string
{
    $month = payroll_bs_month_name((int) $run['period_no']);
    $label = trim((string) $run['period_label']);
    if ($label === '') {
        return $month;
    }

    return stripos($label, $month) === 0 ? $label : $month . ' (' . $label . ')';
}

/** SQL that keeps salary runs only, for lists where an extra payment makes no sense. */
function payroll_regular_sql(string $alias = ''): string
{
    return payroll_kinds_ready() ? ' AND ' . ($alias !== '' ? $alias . '.' : '') . "run_kind = 'regular'" : '';
}

/**
 * SQL for "earlier months of the year". $sameMonth also counts this month's
 * other runs: 'extra' only the extra payments, 'all' every one of them.
 */
function payroll_before_sql(string $sameMonth): string
{
    if ($sameMonth === '' || !payroll_kinds_ready()) {
        return 'r.period_no < :period';
    }

    return '(r.period_no < :period OR (r.period_no = :same_period' . ($sameMonth === 'extra' ? " AND r.run_kind = 'extra'" : '') . '))';
}

/** Is this person's salary for this month already approved? */
function payroll_salary_approved(int $employeeId, int $fiscalYearId, int $periodNo): bool
{
    $stmt = db()->prepare("SELECT 1 FROM payroll_run_lines l INNER JOIN payroll_runs r ON r.id = l.run_id
        WHERE l.payroll_employee_id = ? AND r.fiscal_year_id = ? AND r.period_no = ? AND r.status IN ('approved', 'posted', 'paid')" . payroll_regular_sql('r') . ' LIMIT 1');
    $stmt->execute([$employeeId, $fiscalYearId, $periodNo]);

    return (bool) $stmt->fetchColumn();
}

/**
 * Who is already on a salary run, month by month.
 *
 * @return array<int, array{runs:int, open_all:string, people:array<int,string>, done:array<int,int>, lots:array<int,int>}>
 *         lots are the people picked by name; open_all is the name of a run for everybody that can still be recalculated.
 */
function payroll_month_people(int $companyId, int $fiscalYearId, int $exceptRunId = 0): array
{
    $stmt = db()->prepare("SELECT * FROM payroll_runs WHERE company_id = ? AND fiscal_year_id = ? AND id <> ? AND status <> 'cancelled'" . payroll_regular_sql() . ' ORDER BY period_no, id');
    $stmt->execute([$companyId, $fiscalYearId, $exceptRunId]);
    $lines = db()->prepare('SELECT payroll_employee_id FROM payroll_run_lines WHERE run_id = ?');
    $months = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $run) {
        $month = &$months[(int) $run['period_no']];
        $month ??= ['runs' => 0, 'open_all' => '', 'people' => [], 'done' => [], 'lots' => []];
        $month['runs']++;
        $name = trim((string) $run['period_label']) ?: payroll_bs_month_name((int) $run['period_no']);
        $locked = !in_array((string) $run['status'], ['draft', 'calculated'], true);
        $ids = payroll_run_scope_ids($run);
        if ($ids === []) {
            $lines->execute([(int) $run['id']]);
            $ids = array_map('intval', $lines->fetchAll(PDO::FETCH_COLUMN));
            if (!$locked) {
                $month['open_all'] = $name;
            }
        } else {
            $month['lots'] += array_fill_keys($ids, 1);
        }
        foreach ($ids as $id) {
            $month['people'][$id] = $name;
            if ($locked) {
                $month['done'][$id] = 1;
            }
        }
        unset($month);
    }

    return $months;
}

/**
 * The active employees a run pays: its chosen people, or everybody not picked
 * by name on another lot of the month. Two old runs for everybody in one month
 * keep calculating as they always did.
 */
function payroll_run_employees(array $run): array
{
    $employees = payroll_company_employees((int) $run['company_id']);
    $scope = payroll_run_scope_ids($run);
    if ($scope !== []) {
        return array_values(array_filter($employees, static fn (array $e): bool => in_array((int) $e['id'], $scope, true)));
    }
    $months = payroll_month_people((int) $run['company_id'], (int) $run['fiscal_year_id'], (int) ($run['id'] ?? 0));
    $taken = $months[(int) $run['period_no']]['lots'] ?? [];

    return $taken === [] ? $employees : array_values(array_filter($employees, static fn (array $e): bool => !isset($taken[(int) $e['id']])));
}

/**
 * Create a run and calculate it.
 *
 * $input: kind, period_no, period_label, pay_date, voucher_date,
 *         emp_scope (all | remaining | some), employee_ids[], amounts[employee id].
 * @return array{ok:bool, error?:string, run_id?:int, employees?:int, calculated?:bool}
 */
function payroll_create_run(int $companyId, int $fiscalYearId, array $input, int $userId): array
{
    $fail = static fn (string $error): array => ['ok' => false, 'error' => $error];
    $kind = payroll_run_kind(['run_kind' => $input['kind'] ?? 'regular']);
    if ($kind !== 'regular' && !payroll_kinds_ready()) {
        return $fail('Extra payment runs are not ready on this server yet. Run the update step (deploy/tasks.sh) first.');
    }
    $periodNo = max(1, min(12, (int) ($input['period_no'] ?? 1)));
    $monthName = payroll_bs_month_name($periodNo);
    $month = payroll_month_people($companyId, $fiscalYearId)[$periodNo] ?? ['runs' => 0, 'open_all' => '', 'people' => [], 'done' => []];
    $roster = [];
    foreach (payroll_company_employees($companyId) as $employee) {
        $roster[(int) $employee['id']] = $employee;
    }
    $picked = array_values(array_unique(array_filter(array_map('intval', (array) ($input['employee_ids'] ?? [])), static fn (int $id): bool => isset($roster[$id]))));
    $names = static fn (array $ids): string => implode(', ', array_map(static fn (int $id): string => (string) $roster[$id]['person_name'], array_values($ids)));
    $label = mb_substr(trim((string) ($input['period_label'] ?? '')), 0, 60);
    $amounts = [];

    if ($kind === 'regular') {
        $want = (string) ($input['emp_scope'] ?? ($picked !== [] ? 'some' : 'all'));
        if ($month['open_all'] !== '') {
            return $fail('The run "' . $month['open_all'] . '" already takes every employee of ' . $monthName . '. Open it and press Recalculate to include people added later, or cancel it first to pay in lots.');
        }
        if ($want === 'all' && $month['runs'] > 0) {
            return $fail('Some employees are already on a run for ' . $monthName . '. Choose "All remaining employees" so nobody is paid twice.');
        }
        if ($want === 'remaining') {
            $picked = array_values(array_filter(array_keys($roster), static fn (int $id): bool => !isset($month['people'][$id])));
            if ($picked === []) {
                return $fail('Nobody is left for ' . $monthName . ': every active employee is already on a run.');
            }
        } elseif ($want === 'some') {
            if ($picked === []) {
                return $fail('Tick at least one employee.');
            }
            $twice = array_values(array_filter($picked, static fn (int $id): bool => isset($month['people'][$id])));
            if ($twice !== []) {
                return $fail('Already on another run for ' . $monthName . ': ' . $names($twice) . '. For a second payment in the same month, choose a bonus or extra payment.');
            }
        } else {
            $picked = [];
        }
        if ($label === '') {
            $label = $picked === [] ? $monthName : $monthName . ' lot ' . ($month['runs'] + 1);
        }
    } else {
        foreach ($picked as $id) {
            $amount = round((float) ($input['amounts'][$id] ?? 0), 2);
            if ($amount <= 0) {
                return $fail('Type an amount for ' . $names([$id]) . ', or untick them.');
            }
            $amounts[$id] = $amount;
        }
        if ($amounts === []) {
            return $fail('Tick at least one employee and type the amount to pay.');
        }
        if ($kind === 'part') {
            $done = array_values(array_filter($picked, static fn (int $id): bool => isset($month['done'][$id])));
            if ($done !== []) {
                return $fail('The ' . $monthName . ' salary is already approved for ' . $names($done) . ', so a part of it cannot be paid early.');
            }
        }
        if ($label === '') {
            $label = $monthName . ($kind === 'part' ? ' part salary' : ' extra payment');
        }
    }

    $pdo = db();
    $pdo->prepare('INSERT INTO payroll_runs (company_id, fiscal_year_id, period_no, period_label, pay_date, voucher_date, employee_scope, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([$companyId, $fiscalYearId, $periodNo, $label, $input['pay_date'] ?? date('Y-m-d'), $input['voucher_date'] ?? null, $picked !== [] ? json_encode($picked) : null, $userId]);
    $runId = (int) $pdo->lastInsertId();
    if ($kind !== 'regular') {
        $pdo->prepare('UPDATE payroll_runs SET run_kind = ? WHERE id = ?')->execute([$kind, $runId]);
    }
    // The run keeps the dates of its own Nepali month from now on. Lots and extra
    // payments share the dates of the month's first run.
    if (column_exists('payroll_runs', 'period_start')) {
        $same = $pdo->prepare("SELECT * FROM payroll_runs WHERE company_id = ? AND fiscal_year_id = ? AND period_no = ? AND id <> ? AND status <> 'cancelled' ORDER BY id LIMIT 1");
        $same->execute([$companyId, $fiscalYearId, $periodNo, $runId]);
        $first = $same->fetch(PDO::FETCH_ASSOC);
        [$start, $end] = $first ? payroll_run_range($first) : payroll_new_run_dates($companyId, $fiscalYearId, $periodNo);
        if ($start !== '') {
            $pdo->prepare('UPDATE payroll_runs SET period_start = ?, period_end = ? WHERE id = ?')->execute([$start, $end, $runId]);
        }
    }
    $calc = payroll_calculate_run($runId, $amounts);

    return ['ok' => true, 'run_id' => $runId, 'label' => $label, 'calculated' => (bool) $calc['ok'], 'employees' => (int) ($calc['employees'] ?? 0), 'error' => (string) ($calc['error'] ?? '')];
}

/** The amount typed for a person: extra pay sits on the line itself, part salary as an advance given. */
function payroll_line_typed_amount(array $run, array $line): float
{
    return payroll_run_kind($run) === 'part' ? max(0.0, -(float) ($line['advance_deduction'] ?? 0)) : (float) ($line['adj_earning'] ?? 0);
}

/** Part salary becomes an advance when it is approved; the month's salary run recovers it in full. */
function payroll_part_open_advances(array $run, int $voucherId): void
{
    $date = (string) ($run['pay_date'] ?: date('Y-m-d'));
    $title = 'Part salary paid early, ' . payroll_bs_month_name((int) $run['period_no']);
    $loan = db()->prepare("INSERT INTO payroll_loans (company_id, payroll_employee_id, title, principal, balance, monthly_installment, status, issued_on, notes) VALUES (?, ?, ?, ?, ?, ?, 'active', ?, ?)");
    $given = db()->prepare("INSERT INTO payroll_loan_txns (loan_id, run_id, txn_type, amount, txn_date, voucher_id, notes) VALUES (?, ?, 'disbursement', ?, ?, ?, ?)");
    foreach (payroll_run_lines((int) $run['id']) as $line) {
        $amount = payroll_line_typed_amount($run, $line);
        if ($amount <= 0) {
            continue;
        }
        $loan->execute([(int) $run['company_id'], (int) $line['payroll_employee_id'], $title, $amount, $amount, $amount, $date, 'From payroll run ' . $run['period_label']]);
        $given->execute([(int) db()->lastInsertId(), (int) $run['id'], $amount, $date, $voucherId ?: null, 'Paid in payroll run ' . $run['period_label']]);
    }
}

/** The advances a part-salary run gave: loan id => employee, balance, and what was already taken back. */
function payroll_part_advances(int $runId): array
{
    $stmt = db()->prepare("SELECT pl.id, pl.payroll_employee_id, pl.balance,
            (SELECT COUNT(*) FROM payroll_loan_txns back WHERE back.loan_id = pl.id AND back.txn_type <> 'disbursement') AS taken_back
        FROM payroll_loan_txns t INNER JOIN payroll_loans pl ON pl.id = t.loan_id WHERE t.run_id = ? AND t.txn_type = 'disbursement'");
    $stmt->execute([$runId]);

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Active advances to recover from this salary run. Part salary paid early for a
 * LATER month waits for that month.
 */
function payroll_loans_to_recover(int $employeeId, array $run): array
{
    $sql = "SELECT * FROM payroll_loans pl WHERE pl.payroll_employee_id = :pe AND pl.status = 'active' AND pl.balance > 0";
    $params = ['pe' => $employeeId];
    if (payroll_kinds_ready()) {
        $sql .= " AND NOT EXISTS (SELECT 1 FROM payroll_loan_txns t INNER JOIN payroll_runs r ON r.id = t.run_id
            WHERE t.loan_id = pl.id AND t.txn_type = 'disbursement' AND r.run_kind = 'part' AND r.fiscal_year_id = :fy AND r.period_no > :period)";
        $params += ['fy' => (int) $run['fiscal_year_id'], 'period' => (int) $run['period_no']];
    }
    $stmt = db()->prepare($sql);
    $stmt->execute($params);

    return $stmt->fetchAll();
}

/** What must be put right before a run is approved, because of the other runs of the month. */
function payroll_lots_errors(array $run, array $lines): array
{
    $errors = [];
    $kind = payroll_run_kind($run);
    foreach ($lines as $line) {
        $who = (string) $line['employee_code'];
        $employeeId = (int) $line['payroll_employee_id'];
        if ($kind !== 'regular') {
            if (payroll_line_typed_amount($run, $line) <= 0) {
                $errors[] = $who . ': type the amount to pay, or make a new run without this person.';
            }
            if ($kind === 'part' && payroll_salary_approved($employeeId, (int) $run['fiscal_year_id'], (int) $run['period_no'])) {
                $errors[] = $who . ': the salary of this month is already approved, so a part of it cannot be paid early.';
            }
            continue;
        }
        $trace = json_decode((string) $line['trace'], true) ?: [];
        $changes = payroll_salary_changes($employeeId);
        if ($changes !== [] && abs(payroll_run_basic(['id' => $employeeId], $run, $changes)['basic'] - (float) ($trace['unpaid_leave']['original_basic'] ?? 0)) > 0.004) {
            $errors[] = $who . ': the salary was changed after this sheet was worked out. Press Recalculate first.';
        }
        // The sheet was worked out before a part salary was paid or taken back.
        $planned = array_map(static fn (array $loan): int => (int) ($loan['loan_id'] ?? 0), (array) ($trace['loans'] ?? []));
        foreach (payroll_kinds_ready() ? payroll_loans_to_recover($employeeId, $run) : [] as $loan) {
            if (str_starts_with((string) $loan['title'], 'Part salary paid early') && !in_array((int) $loan['id'], $planned, true)) {
                $errors[] = $who . ': a part of the salary was paid early after this sheet was worked out. Press Recalculate first.';
            }
        }
        foreach ($planned as $loanId) {
            $exists = db()->prepare('SELECT 1 FROM payroll_loans WHERE id = ?');
            $exists->execute([$loanId]);
            if (!$exists->fetchColumn()) {
                $errors[] = $who . ': an advance on this sheet no longer exists. Press Recalculate first.';
            }
        }
    }

    return $errors;
}
