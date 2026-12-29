<?php
declare(strict_types=1);
require_once __DIR__ . '/../../app/bootstrap.php';
require_once __DIR__ . '/../../app/accounting_module_repair.php';
require_once __DIR__ . '/../../app/payroll_engine.php';

require_staff_admin_or_client_books();
require_company_context();
require_permission('payroll', 'view');
accounting_module_repair_database();

$company = current_company();
$fiscalYear = current_fiscal_year();
if (!$company || !$fiscalYear) {
    flash('error', 'Company and fiscal year context required.');
    redirect('admin/accounting-dashboard.php');
}
$companyId = (int) $company['id'];
$fiscalYearId = (int) $fiscalYear['id'];
$currentUser = current_user();
$userId = (int) ($currentUser['id'] ?? 0);
$sym = site_currency_symbol();
$settings = payroll_settings($companyId);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string) ($_POST['action'] ?? '');
    if (in_array($action, ['create_run'], true)) {
        require_permission('payroll', 'create');
    } elseif (in_array($action, ['approve_post'], true)) {
        require_permission('payroll', 'approve');
    } elseif (in_array($action, ['post_accrual', 'record_payment', 'reopen_run'], true)) {
        require_permission('payroll', 'post');
    } elseif ($action === 'delete_run' && (string) (current_user()['role'] ?? '') !== 'admin') {
        deny_access('Only an administrator may permanently delete a payroll run.', $companyId);
    } else {
        require_permission('payroll', 'adjust');
    }

    if ($action === 'create_run') {
        $payDate = (string) ($_POST['pay_date'] ?? date('Y-m-d'));
        $voucherDate = trim((string) ($_POST['voucher_date'] ?? ''));
        $voucherDate = ($voucherDate !== '') ? $voucherDate : null;
        // An explicit voucher date must sit inside the run's fiscal year — the
        // engine would clamp it anyway, but silently "fixing" a typo hides it.
        if ($voucherDate !== null && (($fiscalYear['start_date'] ?? '') !== '' && ($voucherDate < $fiscalYear['start_date'] || $voucherDate > $fiscalYear['end_date']))) {
            flash('error', 'Voucher date ' . $voucherDate . ' is outside fiscal year ' . ($fiscalYear['label'] ?? '') . ' (' . $fiscalYear['start_date'] . ' to ' . $fiscalYear['end_date'] . '). Leave it blank to use the pay date, or pick a date inside the year.');
            redirect('admin/payroll.php');
        }
        // Lots, "everyone left" and extra payments: payroll_lots.php decides who
        // may be on this run, so nobody gets the same salary twice.
        $made = payroll_create_run($companyId, $fiscalYearId, ['pay_date' => $payDate, 'voucher_date' => $voucherDate] + $_POST, $userId);
        if (!$made['ok']) {
            flash('error', $made['error']);
            redirect('admin/payroll.php');
        }
        $newRunId = (int) $made['run_id'];
        log_activity('payroll_run', $newRunId, 'created', 'Payroll run ' . $made['label'] . ' created.', $userId);
        security_event('payroll_run_created', 'success', 'Payroll run #' . $newRunId . ' created.', $companyId, $userId);
        flash($made['calculated'] ? 'success' : 'error', $made['calculated']
            ? $made['label'] . ' created and calculated for ' . $made['employees'] . ' employee' . ($made['employees'] === 1 ? '' : 's') . '.'
            : 'Run created but not calculated: ' . $made['error']);
        redirect('admin/payroll.php?run=' . $newRunId);
    }

    $runId = (int) ($_POST['run_id'] ?? 0);
    $runRow = payroll_run($runId);
    if (!$runRow || (int) $runRow['company_id'] !== $companyId) {
        flash('error', 'Payroll run not found for this company.');
        redirect('admin/payroll.php');
    }

    if ($action === 'recalculate') {
        $calc = payroll_calculate_run($runId);
        flash($calc['ok'] ? 'success' : 'error', $calc['ok']
            ? 'Recalculated for ' . $calc['employees'] . ' employees.'
            : (string) ($calc['error'] ?? 'Could not calculate.'));
        redirect('admin/payroll.php?run=' . $runId);
    }

    if ($action === 'save_days_hours') {
        // Worked days and overtime hours for one employee on this run. Stored in
        // payroll_run_inputs rather than on the line, because recalculating a run
        // deletes and rebuilds every line - a figure typed onto a line would not
        // survive the next press of Recalculate.
        //
        // An empty box means "not recorded", which is different from a zero: zero
        // overtime hours deliberately suppresses whatever weekly attendance
        // worked out, while an empty box lets attendance stand.
        $employeeId = (int) ($_POST['employee_id'] ?? 0);
        $daysRaw = trim((string) ($_POST['worked_days'] ?? ''));
        $hoursRaw = trim((string) ($_POST['overtime_hours'] ?? ''));
        $workedDays = $daysRaw === '' ? null : max(0.0, min(31.0, round((float) $daysRaw, 2)));
        $overtimeHours = $hoursRaw === '' ? null : max(0.0, min(744.0, round((float) $hoursRaw, 2)));

        // The boxes save themselves the moment they change - there is no Save
        // button - so the reply has to be numbers the row repaints itself from.
        // Reloading the whole page per box would throw away the clerk's place in
        // a sheet of forty employees. Without JavaScript the same POST arrives
        // without ajax=1 and is answered the old way, by flash and redirect.
        $isAjax = (string) ($_POST['ajax'] ?? '') === '1';
        $respond = static function (bool $ok, string $message) use ($isAjax, $runId): void {
            if ($isAjax) {
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode([
                    'ok' => $ok,
                    'message' => $message,
                    'lines' => $ok ? payroll_sheet_payload($runId) : new stdClass(),
                ], JSON_UNESCAPED_UNICODE);
                exit;
            }
            flash($ok ? 'success' : 'error', $message);
            redirect('admin/payroll.php?run=' . $runId);
        };

        $inRun = db()->prepare('SELECT COUNT(*) FROM payroll_run_lines WHERE run_id = :run AND payroll_employee_id = :pe');
        $inRun->execute(['run' => $runId, 'pe' => $employeeId]);
        if ((int) $inRun->fetchColumn() === 0) {
            $respond(false, 'That employee is not part of this run.');
        }
        // Whatever goes wrong here has to arrive as a sentence on the screen. An
        // uncaught exception becomes a bare HTTP 500, which says nothing about
        // whether the table is missing, the run is locked, or the recalculation
        // itself failed - and a payroll clerk cannot act on a blank page.
        try {
            if (!table_exists('payroll_run_inputs')) {
                throw new RuntimeException('The payroll_run_inputs table is missing on this server. Apply database/migrations/119_payroll_worked_days_and_overtime_hours.sql.');
            }
            if ($workedDays === null && $overtimeHours === null) {
                db()->prepare('DELETE FROM payroll_run_inputs WHERE run_id = :run AND payroll_employee_id = :pe')
                    ->execute(['run' => $runId, 'pe' => $employeeId]);
            } else {
                // Two placeholders for one value, not :uid twice. This connection
                // runs with PDO::ATTR_EMULATE_PREPARES off, where the server binds
                // by position and a name reused across two columns is rejected
                // outright - SQLSTATE[HY093], "Invalid parameter number".
                db()->prepare('INSERT INTO payroll_run_inputs (run_id, payroll_employee_id, worked_days, overtime_hours, created_by, updated_by)
                        VALUES (:run, :pe, :days, :hours, :created_by, :updated_by)
                    ON DUPLICATE KEY UPDATE worked_days = VALUES(worked_days), overtime_hours = VALUES(overtime_hours), updated_by = VALUES(updated_by)')
                    ->execute([
                        'run' => $runId, 'pe' => $employeeId,
                        'days' => $workedDays, 'hours' => $overtimeHours,
                        'created_by' => $userId, 'updated_by' => $userId,
                    ]);
            }
            $calc = payroll_calculate_run($runId);
            $respond((bool) $calc['ok'], $calc['ok']
                ? 'Days and hours saved - the run recalculated.'
                : (string) ($calc['error'] ?? 'Saved, but the run could not be recalculated.'));
        } catch (Throwable $e) {
            $respond(false, 'Could not save days and hours: ' . $e->getMessage());
        }
        redirect('admin/payroll.php?run=' . $runId);
    }

    if ($action === 'fill_days') {
        // Worked days for the ticked employees, as shown and possibly changed in
        // the review box. Only the days are written: overtime hours stay as typed.
        $picked = array_map('intval', (array) ($_POST['pick'] ?? []));
        $typed = (array) ($_POST['days'] ?? []);
        if ($companyId !== attendance_firm_id() || !attendance_summary_ready() || !in_array((string) $runRow['status'], ['draft', 'calculated'], true)) {
            flash('error', 'Days can be filled only while the salary sheet is open for changes.');
            redirect('admin/payroll.php?run=' . $runId);
        }
        $onRun = db()->prepare('SELECT payroll_employee_id FROM payroll_run_lines WHERE run_id = ?');
        $onRun->execute([$runId]);
        $picked = array_values(array_intersect(array_unique($picked), array_map('intval', $onRun->fetchAll(PDO::FETCH_COLUMN))));
        $save = [];
        foreach ($picked as $employeeId) {
            $value = trim((string) ($typed[$employeeId] ?? ''));
            if (!is_numeric($value) || (float) $value < 0 || (float) $value > 31) {
                flash('error', 'Nothing was saved. Days to pay must be a number from 0 to 31.');
                redirect('admin/payroll.php?run=' . $runId);
            }
            $save[$employeeId] = round((float) $value, 2);
        }
        if ($save === []) {
            flash('error', 'Tick at least one employee.');
            redirect('admin/payroll.php?run=' . $runId);
        }
        db()->beginTransaction();
        $write = db()->prepare('INSERT INTO payroll_run_inputs (run_id, payroll_employee_id, worked_days, created_by, updated_by) VALUES (?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE worked_days = VALUES(worked_days), updated_by = VALUES(updated_by)');
        foreach ($save as $employeeId => $days) {
            $write->execute([$runId, $employeeId, $days, $userId, $userId]);
        }
        db()->commit();
        $calc = payroll_calculate_run($runId);
        log_activity('payroll_run', $runId, 'days_filled', 'Worked days filled from attendance for ' . count($save) . ' employee(s).', $userId);
        flash($calc['ok'] ? 'success' : 'error', $calc['ok']
            ? 'Worked days filled for ' . count($save) . ' employee(s) and the sheet recalculated.'
            : (string) ($calc['error'] ?? 'Saved, but the run could not be recalculated.'));
        redirect('admin/payroll.php?run=' . $runId);
    }

    if ($action === 'edit_line') {
        $lineId = (int) ($_POST['line_id'] ?? 0);
        $adjEarning = (float) ($_POST['adj_earning'] ?? 0);
        $adjDeduction = (float) ($_POST['adj_deduction'] ?? 0);
        $adjRemark = trim((string) ($_POST['adj_remark'] ?? ''));
        $result = payroll_set_line_adjustment($runId, $lineId, $adjEarning, $adjDeduction, $adjRemark);
        flash($result['ok'] ? 'success' : 'error', $result['ok']
            ? 'Salary line updated — tax and net pay recalculated.'
            : (string) ($result['error'] ?? 'Could not update the salary line.'));
        redirect('admin/payroll.php?run=' . $runId);
    }

    if ($action === 'approve_post') {
        $result = payroll_approve_and_post($runId, $userId);
        if ($result['ok']) {
            log_activity('payroll_run', $runId, 'approved', 'Payroll approved' . (($result['voucher_id'] ?? 0) > 0 ? ' and posted (voucher #' . $result['voucher_id'] . ')' : '') . '.', $userId);
            security_event('payroll_run_posted', 'success', 'Payroll run #' . $runId . ' approved and posted.', $companyId, $userId);
            flash('success', 'Payroll approved.' . (($result['voucher_id'] ?? 0) > 0 ? ' Accrual voucher posted automatically.' : ' Auto-post is off — use “Post accrual to books” below to post the accrual.'));
        } else {
            flash('error', (string) $result['error']);
        }
        redirect('admin/payroll.php?run=' . $runId);
    }

    if ($action === 'post_accrual') {
        $result = payroll_post_accrual($runId, $userId);
        if ($result['ok']) {
            log_activity('payroll_run', $runId, 'accrual_posted', 'Accrual voucher #' . (int) $result['voucher_id'] . ' posted to the books.', $userId);
            security_event('payroll_run_posted', 'success', 'Payroll run #' . $runId . ' accrual posted (voucher #' . (int) $result['voucher_id'] . ').', $companyId, $userId);
            flash('success', 'Accrual voucher posted to the books.');
        } else {
            flash('error', (string) $result['error']);
        }
        redirect('admin/payroll.php?run=' . $runId);
    }

    if ($action === 'record_payment') {
        $result = payroll_record_payment($runId, $userId, (string) ($_POST['payment_date'] ?? ''));
        if ($result['ok']) {
            log_activity('payroll_run', $runId, 'paid', 'Salary payment voucher posted (' . number_format((float) $result['amount'], 2) . ').', $userId);
            security_event('payroll_payment_recorded', 'success', 'Payment recorded for payroll run #' . $runId . '.', $companyId, $userId);
            flash('success', 'Salary payment recorded: ' . money_text((float) $result['amount'], $sym) . ' paid from bank.');
        } else {
            flash('error', (string) $result['error']);
        }
        redirect('admin/payroll.php?run=' . $runId);
    }

    if ($action === 'edit_component') {
        $componentId = (int) ($_POST['component_id'] ?? 0);
        $employeeId = (int) ($_POST['employee_id'] ?? 0);
        $amount = (float) ($_POST['amount'] ?? 0);
        $reason = trim((string) ($_POST['override_reason'] ?? ''));
        $remove = (string) ($_POST['remove'] ?? '') === '1';
        $oneTime = (string) ($_POST['one_time'] ?? '') === '1';
        $result = payroll_set_run_component($runId, $employeeId, $componentId, $amount, $reason, $userId, $oneTime, $remove);
        flash($result['ok'] ? 'success' : 'error', $result['ok']
            ? ($remove ? 'Component removed for this month — line recalculated.' : 'Component amount saved — tax and net pay recalculated.')
            : (string) ($result['error'] ?? 'Could not update the component.'));
        redirect('admin/payroll.php?run=' . $runId . '#components');
    }

    if ($action === 'edit_tax_override') {
        $employeeId = (int) ($_POST['employee_id'] ?? 0);
        $clear = (string) ($_POST['clear'] ?? '') === '1';
        $amountRaw = trim((string) ($_POST['approved_tax'] ?? ''));
        $result = payroll_set_tax_override(
            $runId,
            $employeeId,
            $clear || $amountRaw === '' ? null : (float) $amountRaw,
            trim((string) ($_POST['override_reason'] ?? '')),
            $userId
        );
        flash($result['ok'] ? 'success' : 'error', $result['ok']
            ? ($clear ? 'Tax override cleared — system calculation restored.' : 'Tax override applied — the system figure stays visible in the breakdown.')
            : (string) ($result['error'] ?? 'Could not update the tax override.'));
        redirect('admin/payroll.php?run=' . $runId);
    }

    if ($action === 'sync_overtime') {
        [$periodStart, $periodEnd] = payroll_run_range($runRow);
        if ($periodStart === '') {
            flash('error', 'Could not resolve the run period dates.');
        } else {
            $weeks = payroll_ot_sync_period($companyId, $periodStart, $periodEnd);
            $calc = payroll_calculate_run($runId);
            flash($calc['ok'] ? 'success' : 'error', $calc['ok']
                ? 'Attendance scanned: ' . $weeks . ' week(s) with overtime. Approve them in Overtime Review, then Recalculate to pull the amounts in.'
                : (string) ($calc['error'] ?? ''));
        }
        redirect('admin/payroll.php?run=' . $runId);
    }

    if ($action === 'cancel_run') {
        if (!in_array((string) $runRow['status'], ['draft', 'calculated'], true)) {
            flash('error', 'Approved/posted runs cannot be cancelled - reopen the run for correction (which reverses its vouchers) or post a reversal voucher instead.');
        } else {
            payroll_ot_release_run($runId); // freed hours can be paid by another run
            db()->prepare("UPDATE payroll_runs SET status = 'cancelled' WHERE id = :id")->execute(['id' => $runId]);
            log_activity('payroll_run', $runId, 'cancelled', 'Payroll run cancelled before approval.', $userId);
            security_event('payroll_run_cancelled', 'success', 'Payroll run #' . $runId . ' cancelled.', $companyId, $userId);
            flash('success', 'Run cancelled.');
        }
        redirect('admin/payroll.php');
    }

    if ($action === 'delete_run') {
        // Delete a salary sheet outright. Only runs with NOTHING in the books:
        // draft/calculated (never approved) or cancelled — an approved/posted/
        // paid run must be reopened first, which reverses its vouchers and
        // loan recoveries and lands it back here as 'calculated'.
        if (!in_array((string) $runRow['status'], ['draft', 'calculated', 'cancelled'], true)) {
            flash('error', 'Only a draft, calculated or cancelled salary sheet can be deleted. Reopen a posted run for correction first — that reverses its vouchers, then it can be deleted.');
            redirect('admin/payroll.php?run=' . $runId);
        }
        if ((int) ($runRow['accrual_voucher_id'] ?? 0) > 0 || (int) ($runRow['payment_voucher_id'] ?? 0) > 0) {
            flash('error', 'This run still has posted vouchers — reopen it for correction first.');
            redirect('admin/payroll.php?run=' . $runId);
        }
        payroll_ot_release_run($runId); // freed hours can be paid by another run
        db()->prepare('DELETE FROM payroll_run_lines WHERE run_id = :id')->execute(['id' => $runId]);
        db()->prepare('DELETE FROM payroll_runs WHERE id = :id AND company_id = :cid')->execute(['id' => $runId, 'cid' => $companyId]);
        log_activity('payroll_run', $runId, 'deleted', 'Salary sheet ' . (string) $runRow['period_label'] . ' deleted (' . (string) $runRow['status'] . ').', $userId);
        security_event('payroll_run_deleted', 'warning', 'Payroll run #' . $runId . ' (' . (string) $runRow['period_label'] . ') deleted.', $companyId, $userId);
        flash('success', 'Salary sheet deleted.');
        redirect('admin/payroll.php');
    }

    if ($action === 'reopen_run') {
        $reason = trim((string) ($_POST['reopen_reason'] ?? ''));
        $result = payroll_reopen_run($runId, $userId, $reason);
        if ($result['ok']) {
            log_activity('payroll_run', $runId, 'reopened', 'Payroll run reopened for correction (' . (int) $result['reversed_vouchers'] . ' voucher(s) reversed): ' . $reason, $userId);
            security_event('payroll_run_reopened', 'warning', 'Payroll run #' . $runId . ' reopened for correction; ' . (int) $result['reversed_vouchers'] . ' voucher(s) reversed.', $companyId, $userId);
            $message = 'Run reopened for correction.'
                . ((int) $result['reversed_vouchers'] > 0 ? ' ' . (int) $result['reversed_vouchers'] . ' voucher(s) reversed and advance recoveries restored.' : '')
                . ' Edit the salary sheet, then Approve & Post again.';
            if (!empty($result['was_paid'])) {
                $message .= ' Because this run was already paid, Record Payment again after re-posting so the bank payout is booked once.';
            }
            if ((int) ($result['later_posted'] ?? 0) > 0) {
                $message .= ' Note: ' . (int) $result['later_posted'] . ' later posted run(s) this year used this run’s tax as their year-to-date base — recalculate and repost them after this correction.';
            }
            flash('success', $message);
        } else {
            flash('error', (string) $result['error']);
        }
        redirect('admin/payroll.php?run=' . $runId);
    }
}

// ---------------------------------------------------------------------------
// Page data.
// ---------------------------------------------------------------------------
// Scope the run list to the current (open/default) fiscal year — the one
// selected in the header — so runs from other years don't mix in.
$runsStmt = db()->prepare('SELECT r.*, fy.label AS fy_label FROM payroll_runs r
    INNER JOIN fiscal_years fy ON fy.id = r.fiscal_year_id
    WHERE r.company_id = :cid AND r.fiscal_year_id = :fy ORDER BY r.created_at DESC LIMIT 30');
$runsStmt->execute(['cid' => $companyId, 'fy' => $fiscalYearId]);
$runs = $runsStmt->fetchAll();

payroll_salary_sync($companyId);
$rosterForRun = payroll_company_employees($companyId);
$arrearsDue = payroll_arrears_due($companyId);
$selectedRunId = (int) ($_GET['run'] ?? 0);
$run = $selectedRunId > 0 ? payroll_run($selectedRunId) : null;
if ($run && (int) $run['company_id'] !== $companyId) {
    $run = null;
}
if (!$run && $runs !== []) {
    $run = payroll_run((int) $runs[0]['id']);
}
$lines = $run ? payroll_run_lines((int) $run['id']) : [];
$deptFilter = trim((string) ($_GET['dept'] ?? ''));
if ($deptFilter !== '') {
    $lines = array_values(array_filter($lines, static fn (array $l): bool => (string) $l['department'] === $deptFilter));
}
$departments = array_values(array_unique(array_filter(array_map(static fn (array $l): string => (string) ($l['department'] ?? ''), $run ? payroll_run_lines((int) $run['id']) : []))));

// Per-employee component lines of this run (the dynamic matrix) + the master
// catalog for one-time additions.
$runComponentsByEmployee = [];
$matrixCodes = [];
if ($run && table_exists('payroll_run_components')) {
    foreach (payroll_run_component_rows((int) $run['id']) as $componentRow) {
        $runComponentsByEmployee[(int) $componentRow['payroll_employee_id']][] = $componentRow;
        $matrixCodes[(string) $componentRow['component_code']] = (string) $componentRow['component_name'];
    }
    ksort($matrixCodes);
}
// The columns this sheet shows are the components this run actually pays, not a
// fixed set of buckets. A company that creates "Field Allowance" sees a Field
// Allowance column; one that creates none sees none. Ordered by the catalogue's
// own sort order so the sheet reads the way the components were set up.
//
// Overtime components are left out on purpose: overtime has its own hours and
// amount columns, and showing it twice would read as two payments.
$sheetComponents = [];
foreach ($runComponentsByEmployee as $employeeComponentRows) {
    foreach ($employeeComponentRows as $componentRow) {
        $code = (string) $componentRow['component_code'];
        if ((string) $componentRow['category'] === 'overtime' || isset($sheetComponents[$code])) {
            continue;
        }
        $isRegularColumn = payroll_component_is_regular_pay($componentRow);
        $columnInGross = (int) ($componentRow['include_in_gross'] ?? 1) === 1;
        $isDeductionColumn = in_array((string) $componentRow['posting_behaviour'], ['deduction_liability', 'advance_recovery'], true)
            || in_array((string) $componentRow['category'], ['deduction', 'tax', 'advance_recovery'], true);
        $sheetComponents[$code] = [
            'code' => $code,
            'name' => (string) $componentRow['component_name'],
            'category' => (string) $componentRow['category'],
            'behaviour' => (string) $componentRow['posting_behaviour'],
            'prorates' => $isRegularColumn || (int) ($componentRow['prorate_worked_days'] ?? 0) === 1,
            'in_gross' => $columnInGross,
            // Where the column sits, decided by what the component IS - the same
            // answer the engine used to build gross, so a column can never end up
            // in a subtotal the calculation disagrees with:
            //   regular - standing pay, before the Regular pay total
            //   earned  - service charge and one-offs, between Overtime and Gross
            //   other   - deductions and anything outside gross, with the
            //             deduction columns after tax
            'group' => $isRegularColumn ? 'regular' : (($columnInGross && !$isDeductionColumn) ? 'earned' : 'other'),
        ];
    }
}
$componentCatalog = payroll_component_catalog($companyId);
$sheetOrder = [];
foreach ($componentCatalog as $catalogIndex => $catalogRow) {
    $sheetOrder[(string) $catalogRow['code']] = $catalogIndex;
}
uasort($sheetComponents, static fn (array $a, array $b): int
    => ($sheetOrder[$a['code']] ?? PHP_INT_MAX) <=> ($sheetOrder[$b['code']] ?? PHP_INT_MAX));
$regularColumns = array_filter($sheetComponents, static fn (array $c): bool => $c['group'] === 'regular');
$earnedColumns = array_filter($sheetComponents, static fn (array $c): bool => $c['group'] === 'earned');
$otherColumns = array_filter($sheetComponents, static fn (array $c): bool => $c['group'] === 'other');
// A component shown on the sheet but kept out of gross pay does not add up with
// the rest of the row, and silence about that is how a sheet stops footing.
$outOfGrossColumns = array_values(array_map(
    static fn (array $c): string => $c['name'],
    array_filter($sheetComponents, static fn (array $c): bool => !$c['in_gross'])
));

// Amount per employee per component code, so a row can be laid out by column.
// The figure is the EFFECTIVE one - cut to the days actually worked where that
// applies - from the same function the calculation used. Printing the configured
// amount instead would show 18,000 of Dearness Allowance in a row whose gross was
// built from 9,000.
$sheetDays = [];
foreach ($lines as $daysLine) {
    $sheetDays[(int) $daysLine['payroll_employee_id']] = [
        isset($daysLine['worked_days']) && $daysLine['worked_days'] !== null ? (float) $daysLine['worked_days'] : null,
        isset($daysLine['period_days']) && $daysLine['period_days'] !== null ? (float) $daysLine['period_days'] : null,
    ];
}
$sheetAmounts = [];
foreach ($runComponentsByEmployee as $sheetEmployeeId => $employeeComponentRows) {
    [$sheetWorked, $sheetPeriod] = $sheetDays[(int) $sheetEmployeeId] ?? [null, null];
    foreach ($employeeComponentRows as $componentRow) {
        $sheetAmounts[(int) $sheetEmployeeId][(string) $componentRow['component_code']]
            = payroll_component_effective_amount($componentRow, $sheetWorked, $sheetPeriod);
    }
}
$componentIdByCode = [];
foreach ($componentCatalog as $catalogRow) {
    $componentIdByCode[(string) $catalogRow['code']] = (int) $catalogRow['id'];
}
$scSummary = $run ? payroll_sc_get((int) $run['id']) : null;

$taxVersion = payroll_active_tax_version($companyId, $fiscalYearId);
$validation = $run ? payroll_validate_run($run, $settings, $userId) : ['errors' => [], 'warnings' => []];
// Journal section. A run whose accrual IS posted shows the voucher's real
// entries straight from the books — the source of truth. (It must NOT be gated
// on $validation: payroll_validate_run checks approval READINESS, so it always
// "errors" with "Run must be calculated" on approved/posted/paid runs, which
// used to blank the journal on every posted run.) An unposted run computes a
// live preview, validated as-if calculated so ledger-mapping problems still
// hide a would-be-garbage preview without the status false-positive.
$journalPreview = [];
if ($run && (int) ($run['accrual_voucher_id'] ?? 0) > 0) {
    $journalStmt = db()->prepare("SELECT ledger_id, entry_type, amount, memo FROM voucher_entries
        WHERE voucher_id = :vid ORDER BY entry_type = 'credit', id");
    $journalStmt->execute(['vid' => (int) $run['accrual_voucher_id']]);
    $journalPreview = array_map(static fn (array $e): array => [
        'ledger_id' => (int) $e['ledger_id'], 'entry_type' => (string) $e['entry_type'],
        'amount' => (float) $e['amount'], 'memo' => (string) ($e['memo'] ?? ''),
    ], $journalStmt->fetchAll(PDO::FETCH_ASSOC));
} elseif ($run && in_array((string) $run['status'], ['calculated', 'approved', 'posted', 'paid'], true)) {
    $previewValidation = payroll_validate_run(array_merge($run, ['status' => 'calculated']), $settings, 0);
    if ($previewValidation['errors'] === []) {
        $journalPreview = payroll_accrual_entries($run, $settings);
    }
}
$ledgerNames = [];
if ($journalPreview !== []) {
    $ledgerIds = array_values(array_unique(array_map(static fn (array $entry): int => (int) $entry['ledger_id'], $journalPreview)));
    $namesStmt = db()->prepare('SELECT id, name FROM ledgers WHERE id IN (' . implode(',', array_fill(0, count($ledgerIds), '?')) . ')');
    $namesStmt->execute($ledgerIds);
    $ledgerNames = $namesStmt->fetchAll(PDO::FETCH_KEY_PAIR);
}

$kpi = [
    'employees' => count($lines),
    'gross' => (float) ($run['total_gross'] ?? 0),
    'employer' => (float) ($run['total_employer_contrib'] ?? 0),
    'deductions' => (float) ($run['total_deductions'] ?? 0),
    'tax' => (float) ($run['total_tax'] ?? 0),
    'net' => (float) ($run['total_net'] ?? 0),
];
$statusFlow = ['draft' => 1, 'calculated' => 2, 'approved' => 3, 'posted' => 4, 'paid' => 5];
$runStage = $statusFlow[(string) ($run['status'] ?? 'draft')] ?? 0;

// ---------------------------------------------------------------------------
// View. Laid out as one flow, top to bottom: pick a run, see where it stands
// and the one next step, read the totals as a sum, work the sheet, then check
// the journal, the tax working and the components in tabs underneath.
// Every action posts the same form fields the handlers above have always read.
// ---------------------------------------------------------------------------
$fmt = static fn (float $amount): string => number_format($amount, 2);
$csrf = csrf_token();
$runStatus = $run ? (string) $run['status'] : '';
$runIdView = $run ? (int) $run['id'] : 0;
$runMonth = $run ? payroll_bs_month_name((int) $run['period_no']) : '';
$runLabel = $run ? trim((string) $run['period_label']) : '';
$runName = $run ? payroll_run_name($run) : '';
$isEditable = in_array($runStatus, ['draft', 'calculated'], true);

// The review behind "Fill days from attendance": the firm's own runs only,
// because only the firm's staff use the Attendance app.
$fillRows = [];
$runKind = $run ? payroll_run_kind($run) : 'regular';
$canFillDays = $runKind === 'regular' && $run && $isEditable && $companyId === attendance_firm_id() && attendance_summary_ready() && table_exists('payroll_run_inputs');
if ($canFillDays) {
    [$fillFrom, $fillTo] = payroll_run_range($run);
    $fillStmt = db()->prepare('SELECT l.payroll_employee_id, l.worked_days, pe.user_id, pe.employee_code, COALESCE(u.name, pe.full_name, pe.employee_code) AS person_name
        FROM payroll_run_lines l INNER JOIN payroll_employees pe ON pe.id = l.payroll_employee_id LEFT JOIN users u ON u.id = pe.user_id WHERE l.run_id = ? ORDER BY person_name');
    $fillStmt->execute([(int) $run['id']]);
    $fillRows = $fillStmt->fetchAll(PDO::FETCH_ASSOC);
    $fillSummary = $fillFrom !== '' ? attendance_summary($fillFrom, $fillTo, array_values(array_filter(array_map(static fn (array $r): int => (int) $r['user_id'], $fillRows)))) : [];
    $canFillDays = $fillRows !== [] && $fillFrom !== '';
}
$canDelete = (string) ($currentUser['role'] ?? '') === 'admin' && in_array($runStatus, ['draft', 'calculated', 'cancelled'], true);
$hasErrors = $validation['errors'] !== [];
$accrualMissing = in_array($runStatus, ['approved', 'posted', 'paid'], true) && !(int) ($run['accrual_voucher_id'] ?? 0);

// Journal totals, worked out once so the status message and the journal tab
// can never disagree about whether it balances.
$journalDr = 0.0;
$journalCr = 0.0;
foreach ($journalPreview as $entry) {
    if ($entry['entry_type'] === 'debit') { $journalDr += (float) $entry['amount']; } else { $journalCr += (float) $entry['amount']; }
}
$journalDr = round($journalDr, 2);
$journalCr = round($journalCr, 2);
$journalOut = round($journalDr - $journalCr, 2);

// Deductions that have no ledger of their own stay inside Salary payable until
// they are settled - the engine does that on purpose (unpaid leave never gets
// here at all: it lowers the pay itself). Named here so nobody mistakes the
// larger Salary payable figure for a mistake.
$heldInPayable = [];
if ($run) {
    $heldDays = payroll_run_line_days($runIdView);
    foreach ($runComponentsByEmployee as $heldEmployeeId => $heldRows) {
        [$heldWorked, $heldPeriod] = $heldDays[(int) $heldEmployeeId] ?? [null, null];
        foreach ($heldRows as $heldRow) {
            if (payroll_row_behaviour($heldRow) !== 'deduction_liability'
                || (int) ($heldRow['include_in_net'] ?? 1) !== 1
                || (int) ($heldRow['credit_ledger_id'] ?? 0) > 0
                || (string) $heldRow['category'] === 'tax') {
                continue;
            }
            $heldAmount = payroll_component_effective_amount($heldRow, $heldWorked, $heldPeriod);
            if ($heldAmount > 0.004) {
                $heldName = (string) $heldRow['component_name'];
                $heldInPayable[$heldName] = round(($heldInPayable[$heldName] ?? 0.0) + $heldAmount, 2);
            }
        }
    }
    $heldManual = 0.0;
    foreach (payroll_run_lines($runIdView) as $heldLine) {
        $heldManual += (float) ($heldLine['adj_deduction'] ?? 0);
    }
    if ($heldManual > 0.004) {
        $heldInPayable['Extra deductions (Adjust)'] = round($heldManual, 2);
    }
}
$heldText = implode(', ', array_map(
    static fn (string $name, float $amount): string => $name . ' ' . number_format($amount, 2),
    array_keys($heldInPayable),
    array_values($heldInPayable)
));

// The sum, as the stored run totals give it. Anything paid on top of gross
// (a reimbursement kept outside it) shows as its own term, so the line always
// adds up to the net it claims.
$sumOther = round($kpi['net'] - ($kpi['gross'] - $kpi['deductions'] - $kpi['tax']), 2);

$pageTitle = 'Payroll Processing';
$pageSubtitle = 'Calculate, check, approve and pay the monthly salary run.';
$pageHero = ['icon' => 'wallet'];
$bodyClass = 'admin-layout accounting-module-page payroll-page';
include __DIR__ . '/../../app/views/partials/admin_header.php';
?>
<style>
/* Payroll processing. Scoped to .prx-* so nothing leaks to other pages; the
   buttons and fields keep the app's shared 3D look. */
.prx-links { display: flex; align-items: center; gap: var(--space-2); flex-wrap: wrap; margin-bottom: var(--space-4); }
.prx-links nav { flex: 1; min-width: 0; }
.prx-run { padding: 0; overflow: visible; }
.prx-pick { display: flex; flex-wrap: wrap; align-items: flex-end; gap: var(--space-3); padding: var(--space-3) var(--space-5); }
.prx-pick > form { display: contents; }
.prx-pick label { display: grid; grid-template-columns: minmax(0, 1fr); gap: 6px; font-weight: 600; font-size: var(--font-size-sm); }
.prx-pick label { flex: 0 1 300px; min-width: 0; }
.prx-who { align-self: center; margin-top: 22px; gap: 6px; }
.prx-who .ui-icon { width: 14px; height: 14px; }
.prx-menu { position: relative; }
.prx-menu > summary { list-style: none; }
.prx-menu > summary::-webkit-details-marker { display: none; }
.prx-menu-list { position: absolute; right: 0; top: calc(100% + 8px); z-index: 30; display: grid; width: 270px; padding: 6px; background: var(--color-surface); border: 1px solid var(--color-border); border-radius: var(--radius-panel); box-shadow: var(--shadow-menu); }
.prx-menu-list form { margin: 0; }
.prx-menu-list .prx-menu-item { display: flex; width: 100%; align-items: center; gap: 10px; min-height: 40px; padding: 8px 12px; border: 0; border-radius: var(--radius-control); background: none; box-shadow: none; color: var(--color-text); font: inherit; font-weight: 500; text-align: left; text-decoration: none; cursor: pointer; transform: none; }
.prx-menu-list .prx-menu-item:hover { background: var(--color-surface-muted); }
.prx-menu-list .prx-menu-item.is-danger { color: var(--color-danger); }
.prx-menu-list .prx-menu-item .ui-icon { width: 16px; height: 16px; }
.prx-flow { display: flex; flex-wrap: wrap; align-items: center; gap: var(--space-4) var(--space-6); padding: var(--space-3) var(--space-5); border-top: 1px solid var(--color-border); background: linear-gradient(180deg, var(--color-surface-muted), var(--color-surface)); border-radius: 0 0 var(--radius-panel) var(--radius-panel); }
.prx-steps { list-style: none; display: flex; flex: 1 1 520px; margin: 0; padding: 0; counter-reset: prx; }
.prx-steps li { flex: 1; display: flex; align-items: center; gap: 9px; color: var(--color-text-muted); font-size: var(--font-size-sm); font-weight: 600; counter-increment: prx; }
.prx-steps li:last-child { flex: none; }
.prx-steps li::before { content: counter(prx); display: grid; place-items: center; width: 28px; height: 28px; flex: none; border-radius: 8px; background: linear-gradient(180deg, var(--color-surface), var(--color-surface-muted)); box-shadow: inset 0 1px 0 var(--color-surface), 0 2px 0 var(--color-border), 0 4px 8px -5px rgba(15, 40, 60, .35); color: var(--color-text-muted); font-weight: 750; font-size: 13px; }
.prx-steps li:not(:last-child)::after { content: ""; flex: 1; min-width: 12px; height: 3px; margin-right: 10px; border-radius: 3px; background: var(--color-border); }
.prx-steps li.is-done { color: var(--color-text); }
.prx-steps li.is-done::before { content: ""; background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24'%3E%3Cpath d='M6 12.5l4 4 8-9' fill='none' stroke='%23fff' stroke-width='3' stroke-linecap='round' stroke-linejoin='round'/%3E%3C/svg%3E"), linear-gradient(180deg, color-mix(in srgb, var(--color-success) 72%, white), var(--color-success)); background-size: 16px 16px, 100% 100%; background-position: center; background-repeat: no-repeat; }
.prx-steps li.is-done:not(:last-child)::after { background: var(--color-success); }
.prx-steps li.is-now { color: var(--color-text); }
.prx-steps li.is-now::before { background: linear-gradient(180deg, color-mix(in srgb, var(--color-primary) 72%, white), var(--color-primary)); color: white; box-shadow: inset 0 1px 0 rgba(255, 255, 255, .3), 0 2px 0 color-mix(in srgb, var(--color-primary) 60%, black), 0 0 0 4px var(--color-primary-soft); }
.prx-act { display: flex; flex-wrap: wrap; align-items: center; gap: var(--space-2); margin-left: auto; }
.prx-act form { margin: 0; }
.prx-act button[aria-disabled="true"] { opacity: .55; cursor: not-allowed; filter: grayscale(.4); }
.prx-done { display: inline-flex; align-items: center; gap: 8px; color: var(--color-success); font-weight: 700; }
.prx-alert { display: flex; align-items: flex-start; gap: var(--space-3); margin-top: var(--space-3); padding: 10px var(--space-4); border: 1px solid; border-radius: var(--radius-panel); }
.prx-alert > div { display: flex; flex: 1; flex-wrap: wrap; align-items: baseline; gap: 2px 12px; min-width: 0; padding-top: 3px; }
.prx-alert h2 { margin: 0; font-size: 15px; }
.prx-alert ul, .prx-alert form { flex: 1 1 100%; }
.prx-alert p, .prx-alert ul { margin: 0; }
.prx-alert ul { padding-left: 18px; }
.prx-alert form { margin: var(--space-3) 0 0; }
.prx-alert-icon { display: grid; place-items: center; width: 28px; height: 28px; flex: none; border-radius: 8px; color: white; }
.prx-alert-icon .ui-icon { width: 16px; height: 16px; stroke: white; }
.prx-alert.is-ok { background: var(--color-success-soft); border-color: color-mix(in srgb, var(--color-success) 35%, transparent); }
.prx-alert.is-ok h2 { color: var(--color-success); }
.prx-alert.is-ok .prx-alert-icon { background: linear-gradient(180deg, color-mix(in srgb, var(--color-success) 72%, white), var(--color-success)); box-shadow: 0 2px 0 color-mix(in srgb, var(--color-success) 60%, black); }
.prx-alert.is-warn { background: var(--color-warning-soft); border-color: color-mix(in srgb, var(--color-warning) 40%, transparent); }
.prx-alert.is-warn h2 { color: color-mix(in srgb, var(--color-warning) 70%, black); }
.prx-alert.is-warn .prx-alert-icon { background: linear-gradient(180deg, color-mix(in srgb, var(--color-warning) 72%, white), var(--color-warning)); box-shadow: 0 2px 0 color-mix(in srgb, var(--color-warning) 60%, black); }
.prx-alert.is-bad { background: var(--color-danger-soft); border-color: color-mix(in srgb, var(--color-danger) 35%, transparent); }
.prx-alert.is-bad h2 { color: var(--color-danger); }
.prx-alert.is-bad .prx-alert-icon { background: linear-gradient(180deg, color-mix(in srgb, var(--color-danger) 72%, white), var(--color-danger)); box-shadow: 0 2px 0 color-mix(in srgb, var(--color-danger) 60%, black); }
.prx-alert.is-info { background: var(--color-info-soft); border-color: color-mix(in srgb, var(--color-info) 30%, transparent); }
.prx-alert.is-info h2 { color: var(--color-info); }
.prx-alert.is-info .prx-alert-icon { background: linear-gradient(180deg, color-mix(in srgb, var(--color-info) 72%, white), var(--color-info)); box-shadow: 0 2px 0 color-mix(in srgb, var(--color-info) 60%, black); }
.prx-review { margin-top: var(--space-3); border: 1px solid var(--color-border); border-radius: var(--radius-panel); background: var(--color-surface); }
.prx-review > summary { padding: 9px var(--space-4); cursor: pointer; font-weight: 600; color: color-mix(in srgb, var(--color-warning) 70%, black); }
.prx-review ul { margin: 0; padding: 0 var(--space-5) var(--space-4) calc(var(--space-5) + 14px); color: var(--color-text-muted); }
.prx-sum { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: var(--space-3) var(--space-6); margin-top: var(--space-3); padding: var(--space-3) var(--space-5); }
.prx-sum dl { display: flex; flex-wrap: wrap; align-items: flex-end; gap: var(--space-3) var(--space-5); margin: 0; }
.prx-sum dl > div { position: relative; }
.prx-sum dt { color: var(--color-text-muted); font-size: var(--font-size-sm); font-weight: 600; }
.prx-sum dd { margin: 0; font-size: 21px; font-weight: 700; letter-spacing: -.02em; line-height: 1.25; font-variant-numeric: tabular-nums; }
.prx-sum .prx-op { padding-left: 32px; }
.prx-sum .prx-op::before { content: attr(data-op); position: absolute; left: 0; bottom: 0; font-size: 21px; line-height: 1.25; color: var(--color-text-muted); font-weight: 400; }
.prx-sum .prx-net dd { color: var(--color-primary); }
.prx-sum .prx-net { padding: 6px 14px; border-radius: 12px; background: var(--color-primary-soft); }
.prx-sum .prx-op.prx-net { padding-left: 34px; }
.prx-sum .prx-net::before { left: 10px; bottom: 6px; }
.prx-sum-foot { display: flex; flex-wrap: wrap; gap: 2px var(--space-5); margin: 0; color: var(--color-text-muted); font-size: var(--font-size-sm); }
.prx-sum-foot b { color: var(--color-text); }
.prx-held { flex: 1 1 100%; display: flex; gap: 8px; align-items: flex-start; margin: var(--space-2) 0 0; color: var(--color-text-muted); font-size: var(--font-size-sm); }
.prx-held .ui-icon { width: 16px; height: 16px; flex: none; margin-top: 2px; }
.prx-panel { margin-top: var(--space-4); padding: 0; overflow: hidden; }
.prx-panel-head { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: var(--space-3); padding: var(--space-3) var(--space-5); }
.prx-panel-head h2 { margin: 0; font-size: 18px; }
.prx-panel-head p { margin: 2px 0 0; color: var(--color-text-muted); font-size: var(--font-size-sm); }
.prx-tools { display: flex; flex-wrap: wrap; align-items: center; gap: var(--space-4); }
.prx-dlg.is-wide { width: min(980px, calc(100vw - 32px)); }
.prx-fill td, .prx-fill th { white-space: nowrap; }
.prx-fill td small { display: block; max-width: 250px; color: var(--color-text-muted); white-space: normal; }
.prx-fill input[type=number] { width: 84px; text-align: right; }
.prx-fill input[type=checkbox] { width: 18px; height: 18px; min-height: 0; margin: 0; }
.prx-dlg .prx-note { padding: 10px 14px; border-radius: 10px; background: #fff6e0; color: #6b4300; }
.prx-switch { display: inline-flex; align-items: center; gap: 9px; font-weight: 600; cursor: pointer; white-space: nowrap; }
.prx-scroll { overflow-x: auto; }
.prx-sheet .pr-table { width: 100%; }
.prx-sheet .pr-table th, .prx-sheet .pr-table td { padding: 8px 7px; font-size: 12.5px; white-space: nowrap; }
.prx-sheet .pr-table thead th { white-space: normal; }
/* The pay itself stays in view while the columns between scroll. */
.prx-sheet .pr-table .pr-net { position: sticky; right: 0; z-index: 1; background: var(--color-primary-soft); box-shadow: -1px 0 0 var(--color-border); }
.prx-sheet .pr-table .pr-actions { flex-wrap: nowrap; justify-content: flex-start; gap: 2px; }
.pr-act { display: grid; place-items: center; gap: 2px; min-width: 46px; padding: 4px 5px; border-radius: 8px; color: var(--color-text-muted); font-size: 11px; font-weight: 600; line-height: 1.2; text-decoration: none; list-style: none; cursor: pointer; }
.pr-act .ui-icon { width: 17px; height: 17px; color: var(--color-primary); }
.pr-act:hover, .pr-act:focus-visible { background: var(--color-primary-soft); color: var(--color-text); }
.prx-sheet .pr-table th:first-child, .prx-sheet .pr-table td:first-child { position: sticky; left: 0; z-index: 1; background: var(--color-surface); box-shadow: 1px 0 0 var(--color-border); }
.prx-sheet .pr-table thead th:first-child { background: var(--color-surface-muted); }
.prx-sheet .pr-table .yr { display: none; }
.prx-sheet.is-wide .pr-table .yr { display: table-cell; background: color-mix(in srgb, var(--color-info-soft) 55%, var(--color-surface)); }
.prx-sheet .pr-line { cursor: pointer; }
.prx-sheet .pr-line:hover td { background: color-mix(in srgb, var(--color-primary-soft) 40%, var(--color-surface)); }
.prx-sheet .pr-line.is-selected td { background: var(--color-primary-soft); }
.prx-sheet .pr-line-warning td:first-child { box-shadow: inset 3px 0 0 var(--color-warning), 1px 0 0 var(--color-border); }
.prx-sheet .pr-line-error td:first-child { box-shadow: inset 3px 0 0 var(--color-danger), 1px 0 0 var(--color-border); }
.prx-days { display: inline-flex; align-items: center; gap: 6px; }
.prx-sheet input[type=number] { flex: 0 0 60px; width: 60px; min-width: 60px; max-width: 72px; min-height: 36px; text-align: right; }
.prx-sheet .pr-adjust-form input[type=number] { max-width: none; }
.prx-sheet td:first-child .prx-emp { display: inline-grid; vertical-align: middle; }
.prx-sheet td:first-child [data-status-pill] { margin-left: 8px; }
.prx-sheet td:first-child .mbw-pill { padding: 2px 7px; font-size: 11px; }
.prx-emp { display: grid; gap: 1px; padding: 0; border: 0; background: none; box-shadow: none; color: var(--color-text); font: inherit; text-align: left; cursor: pointer; transform: none; min-height: 0; }
.prx-emp b { color: var(--color-primary); font-weight: 700; }
.prx-emp:hover b { text-decoration: underline; }
.prx-emp small, .prx-muted { color: var(--color-text-muted); font-size: 12.5px; }
.prx-sheet-note { margin: 0; padding: var(--space-3) var(--space-5) var(--space-4); color: var(--color-text-muted); font-size: 12.5px; }
.pr-actions { display: flex; gap: 6px; justify-content: flex-end; }
.pr-adjust { position: relative; display: inline-block; }
.pr-adjust > summary { list-style: none; cursor: pointer; }
.pr-adjust > summary::-webkit-details-marker { display: none; }
.pr-adjust-form { position: absolute; right: 0; z-index: 40; margin-top: 6px; width: 260px; display: grid; gap: 10px; padding: 14px; text-align: left; background: var(--color-surface); color: var(--color-text); border: 1px solid var(--color-border); border-radius: var(--radius-panel); box-shadow: var(--shadow-menu); white-space: normal; }
.pr-adjust-form label { display: grid; gap: 4px; font-size: 13px; font-weight: 600; }
.pr-adjust-form textarea { width: 100%; min-height: 64px; font: inherit; resize: vertical; }
.pr-adjust-form small { color: var(--color-text-muted); font-weight: 400; font-size: 12px; }
.pr-comp-row { display: grid; gap: 6px; padding: 0 0 10px; margin: 0; border-bottom: 1px dashed var(--color-border); }
.pr-comp-row .pr-comp-name { display: flex; justify-content: space-between; align-items: center; gap: 8px; font-weight: 600; }
.pr-comp-row .pr-comp-fields { display: flex; gap: 6px; align-items: center; }
.pr-comp-row .pr-comp-fields input[type=number] { max-width: 110px; }
.pr-comp-row .pr-comp-fields input[type=text], .pr-comp-row .pr-comp-fields select { flex: 1; min-width: 0; }
.pr-total td { background: var(--color-surface-muted); border-top: 2px solid var(--color-text); }
.pr-total td small { display: block; font-weight: 400; color: var(--color-text-muted); }
.prx-tabs { display: flex; gap: var(--space-1); padding: var(--space-2) var(--space-4) 0; border-bottom: 1px solid var(--color-border); overflow-x: auto; }
.prx-tabs button[role=tab] .ui-icon { width: 16px; height: 16px; }
.prx-tabs button[role=tab] { display: inline-flex; align-items: center; gap: 7px; min-height: 44px; padding: 10px 14px; border: 0; border-bottom: 3px solid transparent; border-radius: 0; background: none; box-shadow: none; color: var(--color-text-muted); font: inherit; font-weight: 600; white-space: nowrap; cursor: pointer; transform: none; }
.prx-tabs button[role=tab]:hover { color: var(--color-text); }
.prx-tabs button[role=tab][aria-selected="true"] { color: var(--color-primary); border-bottom-color: var(--color-primary); }
.prx-tabpanel { padding: var(--space-4) var(--space-5) var(--space-5); }
.prx-tabpanel-tools { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: var(--space-3); margin-bottom: var(--space-3); }
.prx-tabpanel-tools h3 { margin: 0; font-size: 16px; }
.prx-tabpanel-tools form { margin: 0; }
.prx-journal { width: 100%; }
.prx-journal td:nth-child(2) { color: var(--color-text-muted); white-space: normal; }
.prx-journal tr.is-credit td:first-child { padding-left: 36px; }
.prx-journal tfoot td { font-weight: 700; border-top: 2px solid var(--color-text); }
.prx-journal-bad td { color: var(--color-danger); font-weight: 600; background: var(--color-danger-soft); }
.prx-empty { margin: 0; padding: var(--space-5); border: 1px dashed var(--color-border); border-radius: var(--radius-panel); color: var(--color-text-muted); text-align: center; }
.prx-calc { display: grid; grid-template-columns: 240px minmax(0, 1fr); gap: var(--space-5); }
.prx-calc-side h3 { margin: 0; font-size: 16px; }
.prx-calc-side p { margin: 4px 0 0; color: var(--color-text-muted); font-size: var(--font-size-sm); }
.pr-ins-name { font-size: 16px; font-weight: 700; margin-bottom: var(--space-2); }
.pr-ins-sub { margin: var(--space-3) 0 4px; padding-bottom: 4px; border-bottom: 1px solid var(--color-border); color: var(--color-text-muted); font-size: 12px; font-weight: 700; letter-spacing: .04em; text-transform: uppercase; }
.pr-ins-row { display: flex; justify-content: space-between; gap: var(--space-3); padding: 5px 0; border-bottom: 1px dashed color-mix(in srgb, var(--color-border) 70%, transparent); font-size: 13.5px; }
.pr-ins-row b { font-variant-numeric: tabular-nums; }
.pr-ins-note { color: var(--color-text-muted); font-size: 12.5px; }
.prx-dlg { width: min(560px, calc(100vw - 32px)); padding: 0; }
.prx-dlg::backdrop { background: rgba(12, 30, 48, .55); }
.prx-dlg > form, .prx-dlg > .prx-dlg-body { display: grid; gap: var(--space-3); padding: var(--space-5); }
.prx-dlg h2 { margin: 0; font-size: 19px; }
.prx-dlg p { margin: 0; color: var(--color-text-muted); }
.prx-grid { display: grid; grid-template-columns: 1fr 1fr; gap: var(--space-3); }
.prx-grid label { display: grid; gap: 6px; font-weight: 600; font-size: var(--font-size-sm); }
.prx-grid label i { font-style: normal; font-weight: 400; color: var(--color-text-muted); }
.prx-grid .prx-wide { grid-column: 1 / -1; }
.prx-left-out { padding: var(--space-2) var(--space-3); border-radius: var(--radius-control); background: var(--mbw-primary-soft); font-size: 13px; }
.prx-left-out p { margin: 0 0 4px; }
.prx-pickemp { max-height: 260px; overflow: auto; padding: var(--space-2) var(--space-3); border: 1px solid var(--color-border); border-radius: var(--radius-control); }
.prx-pickemp label { display: flex; flex: 1; gap: 8px; align-items: center; padding: 4px 0; font-weight: 500; }
.prx-person { display: flex; align-items: center; gap: var(--space-2); min-height: 40px; padding: 4px 0; }
.prx-person + .prx-person { border-top: 1px solid var(--color-border); }
.prx-person small { color: var(--color-text-muted); }
.prx-person:has(input[type=checkbox]:disabled:not(:checked)) label { color: var(--color-text-muted); }
.prx-dlg .prx-person input[type=number] { flex: 0 0 120px; width: 120px; min-width: 0; min-height: 34px; text-align: right; }
.prx-dlg .prx-kind-note { padding: var(--space-2) var(--space-3); border-radius: var(--radius-control); background: var(--color-primary-soft); color: var(--color-text); font-size: 13px; }
.prx-fillrow { display: grid; gap: 6px; align-content: start; font-weight: 600; font-size: var(--font-size-sm); }
.prx-fillrow > div { display: flex; gap: 6px; }
.prx-fillrow input { flex: 1; min-width: 60px; width: 60px; }
.prx-fillrow select { width: auto; min-width: 0; }
.prx-dlg [hidden] { display: none !important; }
.prx-facts { display: grid; margin: 0; }
.prx-facts > div { display: flex; justify-content: space-between; padding: 9px 0; border-top: 1px solid var(--color-border); }
.prx-facts dt { color: var(--color-text-muted); }
.prx-facts dd { margin: 0; font-weight: 700; font-variant-numeric: tabular-nums; }
.prx-dlg-foot { display: flex; justify-content: flex-end; gap: var(--space-2); margin-top: var(--space-2); }
.prx-pop-slot > .pr-adjust-form { position: static; width: auto; margin: 0; padding: 0; border: 0; box-shadow: none; max-height: none !important; }
.prx-run, .prx-sum, .prx-panel, .prx-links, .prx-alert, .prx-review { min-width: 0; max-width: 100%; box-sizing: border-box; }
@media (max-width: 900px) {
    .prx-steps { flex: 1 1 100%; min-width: 0; }
    .prx-steps li { min-width: 0; }
    .prx-pick select { min-width: 0; width: 100%; }
    .prx-pick label { flex: 1 1 100%; }
    .prx-calc { grid-template-columns: 1fr; }
    .prx-steps li b { display: none; }
    .prx-steps li.is-now b { display: inline; }
    .prx-act { margin-left: 0; width: 100%; }
    .prx-grid { grid-template-columns: 1fr; }
    .prx-links nav { flex: 1 1 100%; }
    .prx-sum dl { display: grid; flex: 1 1 100%; grid-template-columns: 1fr; }
    .prx-sum dl > div { display: flex; justify-content: space-between; align-items: baseline; padding: 6px 0 6px 26px !important; border-top: 1px solid var(--color-border); }
    .prx-sum .prx-op::before { bottom: auto; top: 6px; }
    .prx-who { margin-top: 0; }
}
</style>

<?php if (!$taxVersion): ?>
    <div class="notice error">No published income tax configuration for <?= e($fiscalYear['label'] ?? 'this fiscal year') ?>.
        <a href="<?= e(url('admin/payroll-settings.php#tax')) ?>">Set the tax slabs in Payroll Settings</a> before calculating payroll.</div>
<?php endif; ?>

<div class="prx-links">
    <?php $payrollTab = 'run'; include __DIR__ . '/../../app/views/partials/_payroll_tabs.php'; ?>
    <button type="button" data-open="prx-new"><?= icon('plus') ?>New run</button>
</div>

<?php if ($arrearsDue !== []): ?>
    <section class="prx-alert is-warn" role="status" style="margin:0 0 var(--space-4)">
        <span class="prx-alert-icon"><?= icon('trend-up') ?></span>
        <div><h2>Salary arrears are due</h2><p><?= e(money_text(array_sum(array_column($arrearsDue, 'total')), $sym)) ?> for <?= count($arrearsDue) === 1 ? '1 employee' : count($arrearsDue) . ' employees' ?>, because a salary change starts inside months already approved. <a href="<?= e(url('admin/payroll-employees.php#arrears')) ?>">See and pay</a></p></div>
    </section>
<?php endif; ?>
<section class="mbw-card prx-run" aria-label="Selected payroll run">
    <div class="prx-pick">
        <form method="get">
            <label>Run
                <select name="run" onchange="this.form.submit()">
                    <?php if ($runs === []): ?><option value="">No runs yet</option><?php endif; ?>
                    <?php foreach ($runs as $runOption): ?>
                        <option value="<?= e((int) $runOption['id']) ?>" <?= $run && (int) $runOption['id'] === $runIdView ? 'selected' : '' ?>>
                            <?= e(payroll_run_name($runOption) . ' — ' . str_replace('_', ' ', ucfirst((string) $runOption['status'])) . ' (' . $runOption['fy_label'] . ')') ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </label>
            <?php if ($departments !== []): ?>
                <label>Department
                    <select name="dept" onchange="this.form.submit()">
                        <option value="">All departments</option>
                        <?php foreach ($departments as $departmentOption): ?>
                            <option value="<?= e($departmentOption) ?>" <?= $deptFilter === $departmentOption ? 'selected' : '' ?>><?= e($departmentOption) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
            <?php endif; ?>
        </form>
        <?php if ($run): ?>
            <?php $wsScope = payroll_run_scope_ids($run); ?>
            <span class="mbw-pill tone-blue prx-who"><?= icon('users') ?><?= $runKind === 'extra' ? 'Extra payment, ' : ($runKind === 'part' ? 'Part salary paid early, ' : ($wsScope !== [] ? 'Lot, ' : '')) ?><?= (int) $kpi['employees'] ?> employee<?= (int) $kpi['employees'] === 1 ? '' : 's' ?></span>
            <div class="prx-act">
                <?php if ($isEditable): ?>
                    <form method="post">
                        <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                        <input type="hidden" name="action" value="recalculate">
                        <input type="hidden" name="run_id" value="<?= e($runIdView) ?>">
                        <button type="submit" class="button secondary"><?= icon('reconcile') ?>Recalculate</button>
                    </form>
                    <?php if ($hasErrors): ?>
                        <button type="button" aria-disabled="true" title="Fix the issues below first"><?= icon('badge-check') ?>Approve and post</button>
                    <?php else: ?>
                        <button type="button" data-open="prx-approve"><?= icon('badge-check') ?>Approve and post</button>
                    <?php endif; ?>
                <?php elseif (in_array($runStatus, ['approved', 'posted'], true)): ?>
                    <?php include __DIR__ . '/../../app/views/partials/_payroll_reopen.php'; ?>
                    <button type="button" data-open="prx-pay"><?= icon('bank') ?>Record payment</button>
                <?php elseif ($runStatus === 'paid'): ?>
                    <?php include __DIR__ . '/../../app/views/partials/_payroll_reopen.php'; ?>
                    <span class="prx-done"><?= icon('badge-check') ?>Salaries paid<?= $run['paid_at'] ? ' ' . e(app_date((string) $run['paid_at'])) : '' ?></span>
                <?php elseif ($runStatus === 'cancelled'): ?>
                    <span class="mbw-pill tone-red">Cancelled</span>
                <?php endif; ?>
            </div>
            <details class="prx-menu">
                <summary class="button secondary">More <?= icon('chevron') ?></summary>
                <div class="prx-menu-list">
                    <?php if ($isEditable && $runKind === 'regular'): ?>
                        <form method="post">
                            <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                            <input type="hidden" name="action" value="sync_overtime">
                            <input type="hidden" name="run_id" value="<?= e($runIdView) ?>">
                            <button type="submit" class="prx-menu-item" title="Scan attendance for Sunday-Saturday weeks over the threshold"><?= icon('reconcile') ?>Scan attendance for overtime</button>
                        </form>
                    <?php endif; ?>
                    <a class="prx-menu-item" href="<?= e(url('admin/reports-center.php?report=salary-sheet&payroll_run=' . $runIdView)) ?>"><?= icon('reports') ?>Open salary sheet report</a>
                    <?php if ($isEditable): ?>
                        <button type="button" class="prx-menu-item" data-open="prx-cancel"><?= icon('close') ?>Cancel run</button>
                    <?php endif; ?>
                    <?php if ($canDelete): ?>
                        <button type="button" class="prx-menu-item is-danger" data-open="prx-delete"><?= icon('trash') ?>Delete sheet</button>
                    <?php endif; ?>
                </div>
            </details>
        <?php endif; ?>
    </div>
    <?php if ($run): ?>
        <div class="prx-flow">
            <ol class="prx-steps" aria-label="Approval steps">
                <?php foreach (['Draft', 'Calculated', 'Approved', 'Posted', 'Paid'] as $stageIndex => $stageLabel): ?>
                    <?php
                    $stepNo = $stageIndex + 1;
                    $stepDone = $runStatus !== 'cancelled' && ($stepNo < $runStage || $runStatus === 'paid');
                    $stepNow = $runStatus !== 'cancelled' && !$stepDone && $stepNo === $runStage;
                    ?>
                    <li class="<?= $stepDone ? 'is-done' : '' ?><?= $stepNow ? 'is-now' : '' ?>"<?= $stepNow ? ' aria-current="step"' : '' ?>><b><?= e($stageLabel) ?></b></li>
                <?php endforeach; ?>
            </ol>
        </div>
    <?php endif; ?>
</section>

<?php if (!$run): ?>
    <p class="prx-empty" style="margin-top:var(--space-5)">No payroll runs in <?= e($fiscalYear['label'] ?? 'this year') ?> yet. Press <b>New run</b> to create and calculate the first one.</p>
<?php else: ?>

<?php if ($runStatus === 'cancelled'): ?>
    <section class="prx-alert is-info" role="status">
        <span class="prx-alert-icon"><?= icon('close') ?></span>
        <div><h2>This run is cancelled</h2><p>Nothing from it is in the books. You can create a new run for <?= e($runMonth) ?><?= $canDelete ? ', or delete this sheet from More actions' : '' ?>.</p></div>
    </section>
<?php elseif ($isEditable && $hasErrors): ?>
    <section class="prx-alert is-warn" role="status">
        <span class="prx-alert-icon"><?= icon('bell') ?></span>
        <div><h2>Fix <?= count($validation['errors']) === 1 ? 'this' : 'these ' . count($validation['errors']) . ' things' ?> before you approve</h2>
            <ul><?php foreach ($validation['errors'] as $validationError): ?><li><?= e((string) $validationError) ?></li><?php endforeach; ?></ul></div>
    </section>
<?php elseif ($isEditable && $journalPreview !== [] && abs($journalOut) >= 0.005): ?>
    <section class="prx-alert is-bad" role="status">
        <span class="prx-alert-icon"><?= icon('bell') ?></span>
        <div><h2>The journal is out by <?= e($fmt(abs($journalOut))) ?></h2><p>It cannot be posted like this. Press Recalculate; if it stays out, a component is priced differently from the pay it produced.</p></div>
        <button type="button" class="button secondary" data-tab="journal">See the journal</button>
    </section>
<?php elseif ($isEditable): ?>
    <section class="prx-alert is-ok" role="status">
        <span class="prx-alert-icon"><?= icon('badge-check') ?></span>
        <div><h2>Ready to approve</h2><p>Net pay is <?= e($fmt($kpi['net'])) ?><?= $journalPreview !== [] ? ' and the journal balances at ' . e($fmt($journalDr)) : '' ?>. Approving posts the journal and locks the worksheet.</p></div>
    </section>
<?php elseif ($accrualMissing): ?>
    <section class="prx-alert is-bad" role="status">
        <span class="prx-alert-icon"><?= icon('bell') ?></span>
        <div><h2>The salary journal is not in the books yet</h2>
            <p>This run was approved while auto-post was off, so salary expense, TDS and payables were never posted. Post it now.</p>
            <form method="post" data-confirm="Post the salary accrual voucher for <?= e($run['period_label']) ?> (Dr salary expense &amp; employer cost / Cr TDS, retirement and net salary payable)?">
                <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                <input type="hidden" name="action" value="post_accrual">
                <input type="hidden" name="run_id" value="<?= e($runIdView) ?>">
                <button type="submit"><?= icon('badge-check') ?>Post accrual to books</button>
            </form></div>
    </section>
<?php elseif (in_array($runStatus, ['approved', 'posted'], true)): ?>
    <section class="prx-alert is-info" role="status">
        <span class="prx-alert-icon"><?= icon('bank') ?></span>
        <div><h2>Posted to the books</h2><p>Journal voucher #<?= (int) $run['accrual_voucher_id'] ?>. Next step: record the salary payment when the bank transfer is made.</p></div>
    </section>
<?php elseif ($runStatus === 'paid'): ?>
    <section class="prx-alert is-ok" role="status">
        <span class="prx-alert-icon"><?= icon('badge-check') ?></span>
        <div><h2>Done: posted and paid</h2><p>Journal voucher #<?= (int) $run['accrual_voucher_id'] ?><?= $run['payment_voucher_id'] ? ', payment voucher #' . (int) $run['payment_voucher_id'] : '' ?>. To correct anything, use Reopen for correction.</p></div>
    </section>
<?php endif; ?>

<?php if ($validation['warnings'] !== []): ?>
    <details class="prx-review">
        <summary><?= count($validation['warnings']) ?> thing<?= count($validation['warnings']) === 1 ? '' : 's' ?> to review (not blocking)</summary>
        <ul><?php foreach ($validation['warnings'] as $validationWarning): ?><li><?= e((string) $validationWarning) ?></li><?php endforeach; ?></ul>
    </details>
<?php endif; ?>

<section class="mbw-card prx-sum" aria-label="Totals for <?= e($runName) ?>, in <?= e(trim($sym)) ?>">
    <?php if ($runKind === 'part'): ?>
    <dl><div class="prx-net"><dt>Paid now</dt><dd><?= e($fmt($kpi['net'])) ?></dd></div></dl>
    <p class="prx-sum-foot"><span>Amounts in <?= e(trim($sym)) ?>. The <?= e($runMonth) ?> salary run takes this back.</span></p>
    <?php else: ?>
    <dl>
        <div><dt>Gross earnings</dt><dd><?= e($fmt($kpi['gross'])) ?></dd></div>
        <div class="prx-op" data-op="&minus;"><dt>Deductions</dt><dd><?= e($fmt($kpi['deductions'])) ?></dd></div>
        <div class="prx-op" data-op="&minus;"><dt>Income tax (TDS)</dt><dd><?= e($fmt($kpi['tax'])) ?></dd></div>
        <?php if (abs($sumOther) >= 0.005): ?>
            <div class="prx-op" data-op="<?= $sumOther > 0 ? '+' : '&minus;' ?>"><dt>Paid outside gross</dt><dd><?= e($fmt(abs($sumOther))) ?></dd></div>
        <?php endif; ?>
        <div class="prx-op prx-net" data-op="="><dt>Net payable</dt><dd><?= e($fmt($kpi['net'])) ?></dd></div>
    </dl>
    <p class="prx-sum-foot">
        <span>Employer contribution <b><?= e($fmt($kpi['employer'])) ?></b></span>
        <span>Total cost (gross + employer) <b><?= e($fmt($kpi['gross'] + $kpi['employer'])) ?></b></span>
        <span>Amounts in <?= e(trim($sym)) ?><?= $deptFilter !== '' ? ', whole run (worksheet filtered to ' . e($deptFilter) . ')' : '' ?></span>
    </p>
    <?php endif; ?>
    <?php if ($heldInPayable !== []): ?>
        <p class="prx-held"><?= icon('scale') ?><span>Kept in Salary payable because they have no ledger of their own: <?= e($heldText) ?>. Settle them from Salary payable, or link the component to a ledger in Payroll settings.</span></p>
    <?php endif; ?>
</section>

<?php if ($runKind !== 'regular'): ?>
<?php include __DIR__ . '/../../app/views/partials/_payroll_extra_sheet.php'; ?>
<?php else: ?>
<section class="mbw-card prx-panel prx-sheet" aria-label="Payroll worksheet">
    <?php
    $sheetEditable = $isEditable;
    $sheetColumns = 16 + count($sheetComponents);
    // A column that is zero for everybody only pushes the pay off the screen.
    $sheetHas = static fn (string ...$keys): bool => array_filter($lines, static fn (array $l): bool => array_filter($keys, static fn (string $k): bool => abs((float) ($l[$k] ?? 0)) > 0.004) !== []) !== [];
    $showRetirement = $sheetHas('retirement_employee_month');
    $showAdvance = $sheetHas('advance_deduction');
    $showAdjust = $sheetHas('adj_earning', 'adj_deduction');
    $showOvertime = $sheetEditable || $sheetHas('overtime', 'overtime_hours');
    $sheetNum = static fn ($v): string => rtrim(rtrim(number_format((float) $v, 2, '.', ''), '0'), '.');
    // A payroll is signed off on its totals, not row by row. They are summed
    // over the rows ACTUALLY SHOWN, so a department filter totals that
    // department rather than quietly reporting the whole company.
    $sheetTotals = array_fill_keys([
        'basic', 'regular_pay', 'overtime_hours', 'overtime', 'gross', 'assessable_annual',
        'retirement_deduction_annual', 'taxable_annual', 'tax_month', 'retirement_employee_month',
        'advance_deduction', 'net_pay', 'adj_earning', 'adj_deduction',
    ], 0.0);
    $sheetTotalComponents = [];
    $sheetTotalRows = 0;
    $sheetHead = static function (array $column): string {
        $note = str_replace('_', ' ', $column['category']);
        if ($column['prorates']) {
            $note .= ' - pro-rates by worked days';
        }
        if (!$column['in_gross']) {
            $note .= ' - paid OUTSIDE gross pay, so it is not part of the gross figure';
        }
        return '<th class="is-numeric" title="' . e($note) . '">' . e($column['name'])
            . ($column['prorates'] ? ' *' : '') . ($column['in_gross'] ? '' : ' &dagger;') . '</th>';
    };
    $otWorkingDays = max(1.0, (float) ($settings['standard_working_days'] ?? 30));
    $otHoursPerDay = max(1.0, (float) ($settings['standard_hours_per_day'] ?? 8));
    $otMultiplier = (float) ($settings['ot_multiplier'] ?? 1.5);
    $otTrim = static fn (float $v): string => rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.');
    ?>
    <div class="prx-panel-head">
        <div>
            <h2>Worksheet: <?= e($runName) ?></h2>
            <p>Monthly amounts. <?= $sheetEditable ? 'Worked days and OT hours save and recalculate when you leave the box. ' : 'Locked after approval. ' ?>Click an employee to see their tax working.</p>
        </div>
        <div class="prx-tools">
            <?php if ($canFillDays): ?><button type="button" class="button secondary" data-open="prx-days"><?= icon('attendance') ?>Fill days from attendance</button><?php endif; ?>
            <label class="prx-switch"><input type="checkbox" data-yearly>Show yearly tax columns</label>
        </div>
    </div>
    <div class="prx-scroll" tabindex="0" role="region" aria-label="Payroll worksheet table">
    <table class="pr-table">
        <thead><tr>
            <th>Employee</th>
            <th class="is-numeric" title="Days actually worked in this period, out of the company's standard days. Type a number and basic and every standing allowance are paid for those days; leave it empty and the month is paid in full.">Worked days</th>
            <th class="is-numeric">Basic</th>
            <?php foreach ($regularColumns as $sheetComponent): ?><?= $sheetHead($sheetComponent) ?><?php endforeach; ?>
            <th class="is-numeric" title="Basic plus every standing allowance - the part of pay that worked days pro-rate.">Regular pay</th>
            <?php if ($showOvertime): ?><th class="is-numeric" title="Hours typed here are paid at basic &divide; <?= e($otTrim($otWorkingDays)) ?> days &divide; <?= e($otTrim($otHoursPerDay)) ?> hours &times; <?= e($otTrim($otMultiplier)) ?>, and they replace whatever weekly attendance calculated for this employee.">OT hours</th>
            <th class="is-numeric">Overtime</th><?php endif; ?>
            <?php foreach ($earnedColumns as $sheetComponent): ?><?= $sheetHead($sheetComponent) ?><?php endforeach; ?>
            <th class="is-numeric" title="Regular pay + overtime + everything else earned in this period.">Gross</th>
            <th class="is-numeric yr">Assessable (yr)</th>
            <th class="is-numeric yr">Retirement ded. (yr)</th><th class="is-numeric yr">Taxable (yr)</th><th class="is-numeric">Tax (month)</th>
            <?php foreach ($otherColumns as $sheetComponent): ?><?= $sheetHead($sheetComponent) ?><?php endforeach; ?>
            <?php if ($showRetirement): ?><th class="is-numeric">Retirement (emp)</th><?php endif; ?>
            <?php if ($showAdvance): ?><th class="is-numeric">Advance</th><?php endif; ?>
            <?php if ($showAdjust): ?><th class="is-numeric">Adjustment</th><?php endif; ?>
            <th class="is-numeric pr-net">Net payable</th><th><span class="sr-only">Actions</span></th>
        </tr></thead>
        <tbody>
            <?php if ($lines === []): ?><tr><td colspan="<?= (int) $sheetColumns ?>">No calculated lines. Enrol employees, then create or recalculate a run.</td></tr><?php endif; ?>
            <?php foreach ($lines as $line): ?>
                <?php
                $sheetLineId = (int) $line['id'];
                $sheetEmpId = (int) $line['payroll_employee_id'];
                // Footed on the row itself, from the same amounts the columns
                // print, so "Regular pay + Overtime + earned = Gross" can be read
                // straight across instead of taken on trust.
                $rowRegular = round((float) $line['basic'], 2);
                foreach ($regularColumns as $regularColumn) {
                    $rowRegular = round($rowRegular + (float) ($sheetAmounts[$sheetEmpId][$regularColumn['code']] ?? 0), 2);
                }
                $sheetTotalRows++;
                $sheetTotals['regular_pay'] = round($sheetTotals['regular_pay'] + $rowRegular, 2);
                foreach (['basic', 'overtime', 'gross', 'assessable_annual', 'retirement_deduction_annual',
                          'taxable_annual', 'tax_month', 'retirement_employee_month', 'advance_deduction',
                          'net_pay', 'adj_earning', 'adj_deduction'] as $totalKey) {
                    $sheetTotals[$totalKey] = round($sheetTotals[$totalKey] + (float) ($line[$totalKey] ?? 0), 2);
                }
                $sheetTotals['overtime_hours'] = round($sheetTotals['overtime_hours'] + (float) ($line['overtime_hours'] ?? 0), 2);
                foreach ($sheetComponents as $totalComponent) {
                    $sheetTotalComponents[$totalComponent['code']] = round(
                        ($sheetTotalComponents[$totalComponent['code']] ?? 0.0)
                        + (float) ($sheetAmounts[$sheetEmpId][$totalComponent['code']] ?? 0), 2);
                }
                $lineName = $line['employee_code'] . ' — ' . $line['person_name'];
                ?>
                <tr class="pr-line<?= $line['line_status'] !== 'ok' ? ' pr-line-' . e($line['line_status']) : '' ?>" data-emp="<?= e($sheetEmpId) ?>" data-line-trace="<?= e((string) $line['trace']) ?>" data-line-name="<?= e($lineName) ?>">
                    <td>
                        <button type="button" class="prx-emp" data-show-tax><b><?= e($line['person_name']) ?></b><small><?= e($line['employee_code']) ?><?= (string) $line['department'] !== '' ? ', ' . e($line['department']) : '' ?></small></button>
                        <span data-status-pill><?php if ($line['line_status'] === 'warning'): ?><span class="mbw-pill tone-amber">Check</span><?php elseif ($line['line_status'] === 'error'): ?><span class="mbw-pill tone-red">Error</span><?php endif; ?></span>
                    </td>
                    <td class="is-numeric" onclick="event.stopPropagation()">
                        <?php if ($sheetEditable): ?>
                            <?php // One form for both boxes. The hours input lives in another cell,
                                  // which no table can put inside the same <form>, so it is tied to it
                                  // by id instead - valid HTML, and it keeps days and hours saving
                                  // together as the single fact about the period that they are. ?>
                            <form method="post" id="dh-<?= $sheetLineId ?>" hidden>
                                <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                                <input type="hidden" name="action" value="save_days_hours">
                                <input type="hidden" name="run_id" value="<?= e($runIdView) ?>">
                                <input type="hidden" name="employee_id" value="<?= e($sheetEmpId) ?>">
                            </form>
                            <span class="prx-days">
                            <input form="dh-<?= $sheetLineId ?>" data-dh="days" type="number" name="worked_days" step="0.5" min="0" max="31"
                                   aria-label="Worked days for <?= e($line['person_name']) ?>"
                                   placeholder="<?= e(number_format((float) ($line['period_days'] ?? 30), 0)) ?>"
                                   value="<?= $line['worked_days'] === null ? '' : e($sheetNum($line['worked_days'])) ?>">
                            <?php if ($line['period_days'] !== null): ?><small class="prx-muted">of <?= e($sheetNum($line['period_days'])) ?></small><?php endif; ?></span>
                        <?php else: ?>
                            <?= $line['worked_days'] === null ? '&ndash;' : e(number_format((float) $line['worked_days'], 2)) ?>
                        <?php endif; ?>
                    </td>
                    <?php $lineSplit = (array) ((json_decode((string) $line['trace'], true) ?: [])['salary_split'] ?? []); ?>
                    <td class="is-numeric" data-cell="basic"><strong style="font-weight:inherit"><?= e($fmt((float) $line['basic'])) ?></strong><?php foreach ($lineSplit as $splitPart): ?><small class="prx-muted" style="display:block"><?= (int) $splitPart['days'] ?> d at <?= e($fmt((float) $splitPart['basic'])) ?></small><?php endforeach; ?></td>
                    <?php foreach ($regularColumns as $sheetComponent): ?>
                        <?php $sheetValue = $sheetAmounts[$sheetEmpId][$sheetComponent['code']] ?? null; ?>
                        <td class="is-numeric" data-comp="<?= e($sheetComponent['code']) ?>"><?= $sheetValue === null ? '&ndash;' : e($fmt((float) $sheetValue)) ?></td>
                    <?php endforeach; ?>
                    <td class="is-numeric" data-cell="regular_pay"><strong><?= e($fmt($rowRegular)) ?></strong></td>
                    <?php if ($showOvertime): ?><td class="is-numeric" onclick="event.stopPropagation()">
                        <?php if ($sheetEditable): ?>
                            <input form="dh-<?= $sheetLineId ?>" data-dh="hours" type="number" name="overtime_hours" step="0.25" min="0"
                                   aria-label="Overtime hours for <?= e($line['person_name']) ?>" placeholder="&ndash;"
                                   value="<?= $line['overtime_hours'] === null ? '' : e($sheetNum($line['overtime_hours'])) ?>">
                        <?php else: ?>
                            <?= $line['overtime_hours'] === null ? '&ndash;' : e(number_format((float) $line['overtime_hours'], 2)) ?>
                        <?php endif; ?>
                        <small data-cell="ot_rate" class="prx-muted" style="display:block"><?= ($line['overtime_rate'] !== null && (float) $line['overtime_rate'] > 0) ? '@' . e($fmt((float) $line['overtime_rate'])) . '/hr' : '' ?></small>
                    </td>
                    <td class="is-numeric" data-cell="overtime"><?= e($fmt((float) $line['overtime'])) ?></td><?php endif; ?>
                    <?php foreach ($earnedColumns as $sheetComponent): ?>
                        <?php $sheetValue = $sheetAmounts[$sheetEmpId][$sheetComponent['code']] ?? null; ?>
                        <td class="is-numeric" data-comp="<?= e($sheetComponent['code']) ?>"><?= $sheetValue === null ? '&ndash;' : e($fmt((float) $sheetValue)) ?></td>
                    <?php endforeach; ?>
                    <td class="is-numeric" data-cell="gross"><strong><?= e($fmt((float) $line['gross'])) ?></strong></td>
                    <td class="is-numeric yr" data-cell="assessable_annual"><?= e($fmt((float) $line['assessable_annual'])) ?></td>
                    <td class="is-numeric yr" data-cell="retirement_deduction_annual"><?= e($fmt((float) $line['retirement_deduction_annual'])) ?></td>
                    <td class="is-numeric yr" data-cell="taxable_annual"><?= e($fmt((float) $line['taxable_annual'])) ?></td>
                    <td class="is-numeric" data-cell="tax_month"><?= e($fmt((float) $line['tax_month'])) ?></td>
                    <?php foreach ($otherColumns as $sheetComponent): ?>
                        <?php $sheetValue = $sheetAmounts[$sheetEmpId][$sheetComponent['code']] ?? null; ?>
                        <td class="is-numeric" data-comp="<?= e($sheetComponent['code']) ?>"><?= $sheetValue === null ? '&ndash;' : e($fmt((float) $sheetValue)) ?></td>
                    <?php endforeach; ?>
                    <?php if ($showRetirement): ?><td class="is-numeric" data-cell="retirement_employee_month"><?= e($fmt((float) $line['retirement_employee_month'])) ?></td><?php endif; ?>
                    <?php if ($showAdvance): ?><td class="is-numeric" data-cell="advance_deduction"><?= e($fmt((float) $line['advance_deduction'])) ?></td><?php endif; ?>
                    <?php $adjE = (float) ($line['adj_earning'] ?? 0); $adjD = (float) ($line['adj_deduction'] ?? 0); ?>
                    <?php if ($showAdjust): ?><td class="is-numeric">
                        <?php if ($adjE > 0 || $adjD > 0): ?>
                            <?php if ($adjE > 0): ?><span class="mbw-pill tone-green">+<?= e($fmt($adjE)) ?></span><?php endif; ?>
                            <?php if ($adjD > 0): ?><span class="mbw-pill tone-amber">&minus;<?= e($fmt($adjD)) ?></span><?php endif; ?>
                            <?php if ((string) ($line['adj_remark'] ?? '') !== ''): ?><small class="prx-muted" style="display:block"><?= e((string) $line['adj_remark']) ?></small><?php endif; ?>
                        <?php else: ?>&ndash;<?php endif; ?>
                    </td><?php endif; ?>
                    <td class="is-numeric pr-net" data-cell="net_pay"><strong><?= e($fmt((float) $line['net_pay'])) ?></strong></td>
                    <td onclick="event.stopPropagation()">
                        <div class="pr-actions">
                        <?php if ((string) ($currentUser['role'] ?? '') === 'admin'): ?><a class="pr-act" target="_blank" href="<?= e(url('admin/payroll-payslip.php?line=' . (int) $line['id'])) ?>" title="Open payslip"><?= icon('documents') ?><span>Payslip</span></a><?php endif; ?>
                        <?php $lineComponents = $runComponentsByEmployee[$sheetEmpId] ?? []; ?>
                        <?php if ($sheetEditable): ?>
                        <details class="pr-adjust" data-pop-title="Components: <?= e($lineName) ?>">
                            <summary class="pr-act" title="Allowances and deductions of this month<?= $lineComponents !== [] ? ' (' . count($lineComponents) . ')' : '' ?>"><?= icon('layers') ?><span>Components</span></summary>
                            <div class="pr-adjust-form" style="width:340px;max-height:420px;overflow:auto">
                                <?php foreach ($lineComponents as $componentRow): ?>
                                    <?php $isOverridden = (string) ($componentRow['override_reason'] ?? '') !== '' || (int) ($componentRow['updated_by'] ?? 0) > 0; ?>
                                    <?php $isManaged = in_array((string) $componentRow['source'], ['overtime', 'service_charge'], true); ?>
                                    <form method="post" class="pr-comp-row">
                                        <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                                        <input type="hidden" name="action" value="edit_component">
                                        <input type="hidden" name="run_id" value="<?= e($runIdView) ?>">
                                        <input type="hidden" name="employee_id" value="<?= e($sheetEmpId) ?>">
                                        <input type="hidden" name="component_id" value="<?= e((int) ($componentIdByCode[(string) $componentRow['component_code']] ?? (int) $componentRow['component_id'])) ?>">
                                        <div class="pr-comp-name">
                                            <span><?= e($componentRow['component_name']) ?>
                                                <?php if ((string) $componentRow['source'] !== 'standard'): ?><span class="mbw-pill tone-blue"><?= e(str_replace('_', ' ', (string) $componentRow['source'])) ?></span><?php endif; ?>
                                                <?php if ($isOverridden): ?><span class="mbw-pill tone-amber" title="<?= e((string) ($componentRow['override_reason'] ?? '')) ?>">edited</span><?php endif; ?>
                                            </span>
                                            <small><?= $componentRow['suggested_amount'] !== null ? 'suggested ' . e($fmt((float) $componentRow['suggested_amount'])) : 'no suggestion' ?></small>
                                        </div>
                                        <div class="pr-comp-fields">
                                            <input type="number" step="0.01" min="0" name="amount" aria-label="Amount for <?= e($componentRow['component_name']) ?>" value="<?= e(number_format((float) $componentRow['amount'], 2, '.', '')) ?>" <?= $isManaged ? 'readonly title="Managed by its own workflow"' : '' ?>>
                                            <input type="text" name="override_reason" maxlength="255" placeholder="Reason if changed" aria-label="Reason" value="<?= e((string) ($componentRow['override_reason'] ?? '')) ?>">
                                            <?php if (!$isManaged): ?>
                                                <button type="submit" class="button secondary">Save</button>
                                                <button type="submit" name="remove" value="1" class="button danger-outline" title="Remove for this month"><?= icon('trash') ?></button>
                                            <?php endif; ?>
                                        </div>
                                    </form>
                                <?php endforeach; ?>
                                <?php if ($componentCatalog !== []): ?>
                                    <form method="post" class="pr-comp-row">
                                        <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                                        <input type="hidden" name="action" value="edit_component">
                                        <input type="hidden" name="run_id" value="<?= e($runIdView) ?>">
                                        <input type="hidden" name="employee_id" value="<?= e($sheetEmpId) ?>">
                                        <input type="hidden" name="one_time" value="1">
                                        <div class="pr-comp-name"><span>Add a one-time component for this month</span></div>
                                        <div class="pr-comp-fields">
                                            <select name="component_id" aria-label="Component">
                                                <?php foreach ($componentCatalog as $catalogRow): ?>
                                                    <?php if (in_array((string) $catalogRow['calc_type'], ['overtime_hours', 'service_charge'], true)) { continue; } ?>
                                                    <option value="<?= (int) $catalogRow['id'] ?>"><?= e($catalogRow['code'] . ' — ' . $catalogRow['name']) ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                            <input type="number" step="0.01" min="0" name="amount" placeholder="Amount" aria-label="Amount" required>
                                        </div>
                                        <input type="text" name="override_reason" maxlength="255" placeholder="Reason (required)" aria-label="Reason" required>
                                        <button type="submit" class="button secondary">Add for this month</button>
                                    </form>
                                <?php endif; ?>
                            </div>
                        </details>
                        <details class="pr-adjust" data-pop-title="Adjust: <?= e($lineName) ?>">
                            <summary class="pr-act" title="Add or cut an amount this month"><?= icon('sliders') ?><span>Adjust</span></summary>
                            <form method="post" class="pr-adjust-form">
                                <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                                <input type="hidden" name="action" value="edit_line">
                                <input type="hidden" name="run_id" value="<?= e($runIdView) ?>">
                                <input type="hidden" name="line_id" value="<?= e($sheetLineId) ?>">
                                <label>Extra earning (taxable)<input type="number" step="0.01" min="0" name="adj_earning" value="<?= e(number_format($adjE, 2, '.', '')) ?>"></label>
                                <label>Extra deduction<input type="number" step="0.01" min="0" name="adj_deduction" value="<?= e(number_format($adjD, 2, '.', '')) ?>"></label>
                                <small>An extra deduction has no ledger of its own, so it stays in Salary payable until you settle it. For breakage or a fine that should go to its own ledger, add a component instead.</small>
                                <label>Remark<input type="text" name="adj_remark" maxlength="255" value="<?= e((string) ($line['adj_remark'] ?? '')) ?>" placeholder="e.g. Dashain bonus"></label>
                                <button type="submit">Save &amp; recalculate</button>
                            </form>
                        </details>
                        <details class="pr-adjust" data-pop-title="Tax override: <?= e($lineName) ?>">
                            <summary class="pr-act" title="Set the tax by hand"><?= icon('scale') ?><span>Tax<?= ($line['tax_override'] ?? null) !== null ? ' *' : '' ?></span></summary>
                            <form method="post" class="pr-adjust-form">
                                <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                                <input type="hidden" name="action" value="edit_tax_override">
                                <input type="hidden" name="run_id" value="<?= e($runIdView) ?>">
                                <input type="hidden" name="employee_id" value="<?= e($sheetEmpId) ?>">
                                <label>System-calculated tax
                                    <input type="text" value="<?= e($fmt((float) ($line['tax_override'] !== null ? (json_decode((string) $line['trace'], true)['withholding']['system_tax'] ?? $line['tax_month']) : $line['tax_month']))) ?>" readonly></label>
                                <label>Approved (override) tax<input type="number" step="0.01" min="0" name="approved_tax" value="<?= ($line['tax_override'] ?? null) !== null ? e(number_format((float) $line['tax_override'], 2, '.', '')) : '' ?>"></label>
                                <label>Reason (required)<input type="text" name="override_reason" maxlength="255" value="<?= e((string) ($line['tax_override_reason'] ?? '')) ?>"></label>
                                <button type="submit">Apply override</button>
                                <?php if (($line['tax_override'] ?? null) !== null): ?>
                                    <button type="submit" name="clear" value="1" class="button secondary">Clear — restore system tax</button>
                                <?php endif; ?>
                            </form>
                        </details>
                        <?php endif; ?>
                        </div>
                    </td>
                </tr>
            <?php endforeach; ?>
        </tbody>
        <?php if ($lines !== []): ?>
        <?php
        $totalCell = static function (string $key, string $extra = '') use ($sheetTotals): string {
            return '<td class="is-numeric' . $extra . '" data-total="' . e($key) . '"><strong>'
                . e(number_format((float) $sheetTotals[$key], 2)) . '</strong></td>';
        };
        $totalComponentCell = static function (array $column) use ($sheetTotalComponents): string {
            return '<td class="is-numeric" data-total-comp="' . e($column['code']) . '"><strong>'
                . e(number_format((float) ($sheetTotalComponents[$column['code']] ?? 0), 2)) . '</strong></td>';
        };
        ?>
        <tfoot>
            <tr class="pr-total">
                <td><strong>Total</strong> <small data-total="employees"><?= (int) $sheetTotalRows ?> employee<?= $sheetTotalRows === 1 ? '' : 's' ?></small></td>
                <?php // Days are not a quantity that sums to anything a payroll is signed
                      // off on, so this cell stays empty on purpose. ?>
                <td></td>
                <?= $totalCell('basic') ?>
                <?php foreach ($regularColumns as $sheetComponent): ?><?= $totalComponentCell($sheetComponent) ?><?php endforeach; ?>
                <?= $totalCell('regular_pay') ?>
                <?= $showOvertime ? $totalCell('overtime_hours') . $totalCell('overtime') : '' ?>
                <?php foreach ($earnedColumns as $sheetComponent): ?><?= $totalComponentCell($sheetComponent) ?><?php endforeach; ?>
                <?= $totalCell('gross') ?>
                <?= $totalCell('assessable_annual', ' yr') ?>
                <?= $totalCell('retirement_deduction_annual', ' yr') ?>
                <?= $totalCell('taxable_annual', ' yr') ?>
                <?= $totalCell('tax_month') ?>
                <?php foreach ($otherColumns as $sheetComponent): ?><?= $totalComponentCell($sheetComponent) ?><?php endforeach; ?>
                <?= $showRetirement ? $totalCell('retirement_employee_month') : '' ?>
                <?= $showAdvance ? $totalCell('advance_deduction') : '' ?>
                <?php if ($showAdjust): ?><td class="is-numeric">
                    <?php if ($sheetTotals['adj_earning'] > 0): ?><span class="mbw-pill tone-green">+<?= e($fmt($sheetTotals['adj_earning'])) ?></span><?php endif; ?>
                    <?php if ($sheetTotals['adj_deduction'] > 0): ?><span class="mbw-pill tone-amber">&minus;<?= e($fmt($sheetTotals['adj_deduction'])) ?></span><?php endif; ?>
                    <?php if ($sheetTotals['adj_earning'] <= 0 && $sheetTotals['adj_deduction'] <= 0): ?>&ndash;<?php endif; ?>
                </td><?php endif; ?>
                <?= $totalCell('net_pay', ' pr-net') ?>
                <td></td>
            </tr>
        </tfoot>
        <?php endif; ?>
    </table>
    </div>
    <?php if ($sheetComponents !== [] || $outOfGrossColumns !== []): ?>
    <p class="prx-sheet-note">
        <?php if ($sheetComponents !== []): ?>* pro-rates by worked days.<?php endif; ?>
        <?php if ($outOfGrossColumns !== []): ?>
            &dagger; <?= e(implode(', ', $outOfGrossColumns)) ?>
            <?= count($outOfGrossColumns) === 1 ? 'is' : 'are' ?> set to be paid OUTSIDE gross pay, so
            <?= count($outOfGrossColumns) === 1 ? 'its column is' : 'those columns are' ?>
            not part of the Gross figure. Change that on the component in
            <a href="<?= e(url('admin/payroll-settings.php#components')) ?>">Payroll settings</a> if it should be.
        <?php endif; ?>
    </p>
    <?php endif; ?>
</section>

<?php endif; ?>

<section class="mbw-card prx-panel" id="prx-detail" aria-label="Run details">
    <div class="prx-tabs" role="tablist" aria-label="Run details">
        <button type="button" role="tab" id="prx-t-journal" aria-controls="prx-p-journal" aria-selected="true"><?= icon('journal') ?>Journal<?= $run['accrual_voucher_id'] ? '' : ' preview' ?></button>
        <button type="button" role="tab" id="prx-t-tax" aria-controls="prx-p-tax" aria-selected="false" tabindex="-1"><?= icon('scale') ?>Tax calculation</button>
        <?php if ($runKind === 'regular'): ?><button type="button" role="tab" id="prx-t-components" aria-controls="prx-p-components" aria-selected="false" tabindex="-1"><?= icon('layers') ?>Pay components</button><?php endif; ?>
    </div>

    <div class="prx-tabpanel" role="tabpanel" id="prx-p-journal" aria-labelledby="prx-t-journal">
        <div class="prx-tabpanel-tools">
            <h3><?= $run['accrual_voucher_id'] ? 'Posted as journal voucher #' . (int) $run['accrual_voucher_id'] : ($accrualMissing ? 'Not posted to the books yet' : 'What will be posted when you approve') ?></h3>
            <?php if ($run['payment_voucher_id']): ?><span class="mbw-pill tone-green">Payment voucher #<?= (int) $run['payment_voucher_id'] ?></span><?php endif; ?>
        </div>
        <?php if ($journalPreview === []): ?>
            <p class="prx-empty">The journal appears here once the run is calculated and every payroll ledger is mapped in Payroll settings.</p>
        <?php else: ?>
            <div class="prx-scroll">
            <table class="prx-journal">
                <thead><tr><th>Ledger</th><th>Memo</th><th class="is-numeric">Debit</th><th class="is-numeric">Credit</th></tr></thead>
                <tbody>
                    <?php // Debits first, then credits - the order a journal is read in. Display only.
                    $journalShown = array_merge(
                        array_values(array_filter($journalPreview, static fn (array $j): bool => $j['entry_type'] === 'debit')),
                        array_values(array_filter($journalPreview, static fn (array $j): bool => $j['entry_type'] !== 'debit'))
                    ); ?>
                    <?php foreach ($journalShown as $entry): ?>
                        <tr class="<?= $entry['entry_type'] === 'credit' ? 'is-credit' : '' ?>">
                            <td><?= e((string) ($ledgerNames[(int) $entry['ledger_id']] ?? ('Ledger #' . $entry['ledger_id']))) ?></td>
                            <td><?= e((string) $entry['memo']) ?></td>
                            <td class="is-numeric"><?= $entry['entry_type'] === 'debit' ? e($fmt((float) $entry['amount'])) : '' ?></td>
                            <td class="is-numeric"><?= $entry['entry_type'] === 'credit' ? e($fmt((float) $entry['amount'])) : '' ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
                <tfoot>
                    <tr><td colspan="2">Total<?= abs($journalOut) < 0.005 ? ' (balanced)' : '' ?></td><td class="is-numeric"><?= e($fmt($journalDr)) ?></td><td class="is-numeric"><?= e($fmt($journalCr)) ?></td></tr>
                    <?php if (abs($journalOut) >= 0.005): ?>
                        <?php // Never let a broken journal look like a normal one. It cannot post -
                              // the voucher writer rejects it - so say so here. ?>
                        <tr class="prx-journal-bad"><td colspan="4">
                            This journal is out by <?= e($fmt(abs($journalOut))) ?> and cannot be posted.
                            Press Recalculate; if it stays out, a component is priced differently from the pay it produced.
                        </td></tr>
                    <?php endif; ?>
                </tfoot>
            </table>
            </div>
            <?php if ($heldInPayable !== []): ?>
                <p class="prx-held"><?= icon('scale') ?><span>Salary payable is <?= e($fmt(array_sum($heldInPayable))) ?> more than net pay because it also holds <?= e($heldText) ?>. That is expected: these deductions have no ledger of their own.</span></p>
            <?php endif; ?>
        <?php endif; ?>
    </div>

    <div class="prx-tabpanel" role="tabpanel" id="prx-p-tax" aria-labelledby="prx-t-tax" hidden>
        <div class="prx-calc">
            <div class="prx-calc-side">
                <h3>Tax and pay working</h3>
                <p>Pick an employee on the worksheet to see how their tax for <?= e($runMonth) ?> was worked out.</p>
            </div>
            <div id="prInspectorBody"><p class="prx-empty">Click an employee name on the worksheet.</p></div>
        </div>
    </div>

    <div class="prx-tabpanel" role="tabpanel" id="prx-p-components" aria-labelledby="prx-t-components" hidden>
        <div class="prx-tabpanel-tools">
            <h3>Who gets what this month</h3>
            <div class="prx-act">
                <?php if ($scSummary): ?>
                    <span class="mbw-pill <?= (string) $scSummary['status'] === 'approved' ? 'tone-green' : 'tone-amber' ?>">
                        Service charge <?= e((string) $scSummary['status']) ?>: <?= e(money_text((float) $scSummary['employee_pool'], $sym)) ?> to employees
                    </span>
                <?php endif; ?>
                <?php if ($isEditable): ?>
                    <form method="post">
                        <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                        <input type="hidden" name="action" value="sync_overtime">
                        <input type="hidden" name="run_id" value="<?= e($runIdView) ?>">
                        <button type="submit" class="button secondary" title="Scan attendance for Sunday-Saturday weeks over the threshold"><?= icon('reconcile') ?>Scan attendance for overtime</button>
                    </form>
                <?php endif; ?>
            </div>
        </div>
        <?php if ($matrixCodes === []): ?>
            <p class="prx-empty">No pay components on this run yet. Set them up under Payroll settings, then Recalculate.</p>
        <?php else: ?>
            <div class="prx-scroll">
            <table class="pr-table">
                <thead><tr>
                    <th>Employee</th>
                    <?php foreach ($matrixCodes as $matrixCode => $matrixName): ?>
                        <th class="is-numeric" title="<?= e($matrixCode) ?>"><?= e($matrixName) ?></th>
                    <?php endforeach; ?>
                </tr></thead>
                <tbody>
                    <?php foreach ($lines as $line): ?>
                        <?php
                        $cellByCode = [];
                        foreach ($runComponentsByEmployee[(int) $line['payroll_employee_id']] ?? [] as $componentRow) {
                            $cellByCode[(string) $componentRow['component_code']] = $componentRow;
                        }
                        [$cellWorked, $cellPeriod] = $sheetDays[(int) $line['payroll_employee_id']] ?? [null, null];
                        ?>
                        <tr>
                            <td><strong><?= e($line['person_name']) ?></strong> <small class="prx-muted"><?= e($line['employee_code']) ?></small></td>
                            <?php foreach ($matrixCodes as $matrixCode => $matrixName): ?>
                                <?php $cell = $cellByCode[$matrixCode] ?? null; ?>
                                <td class="is-numeric">
                                    <?php if ($cell === null): ?>
                                        <span class="prx-muted">&ndash;</span>
                                    <?php else: ?>
                                        <?php $cellOverridden = (string) ($cell['override_reason'] ?? '') !== '' || (int) ($cell['updated_by'] ?? 0) > 0; ?>
                                        <?php // The amount as paid, like every other screen. ?>
                                        <span<?= $cellOverridden ? ' class="mbw-pill tone-amber" title="' . e('Suggested ' . number_format((float) ($cell['suggested_amount'] ?? 0), 2) . ($cell['override_reason'] ? ' — ' . $cell['override_reason'] : '')) . '"' : '' ?>>
                                            <?= e($fmt(payroll_component_effective_amount($cell, $cellWorked, $cellPeriod))) ?>
                                        </span>
                                    <?php endif; ?>
                                </td>
                            <?php endforeach; ?>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            </div>
        <?php endif; ?>
    </div>
</section>

<?php if ($isEditable && !$hasErrors): ?>
<dialog class="prx-dlg" id="prx-approve" aria-labelledby="prx-h-approve">
    <form method="post">
        <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
        <input type="hidden" name="action" value="approve_post">
        <input type="hidden" name="run_id" value="<?= e($runIdView) ?>">
        <h2 id="prx-h-approve">Approve and post <?= e($runName) ?>?</h2>
        <p>This approves the run<?= (int) ($settings['auto_post'] ?? 1) === 1 ? ' and posts the journal to your books' : '. Auto-post is off, so you will post the journal afterwards' ?>. The worksheet will be locked.</p>
        <dl class="prx-facts">
            <div><dt>Employees</dt><dd><?= count(payroll_run_lines($runIdView)) ?></dd></div>
            <div><dt>Net payable</dt><dd><?= e(trim($sym) . ' ' . $fmt($kpi['net'])) ?></dd></div>
            <?php if ($journalPreview !== []): ?><div><dt>Journal total</dt><dd><?= e(trim($sym) . ' ' . $fmt($journalDr)) ?></dd></div><?php endif; ?>
        </dl>
        <div class="prx-dlg-foot">
            <button type="button" class="button secondary" data-close>Go back</button>
            <button type="submit"><?= icon('badge-check') ?>Approve and post</button>
        </div>
    </form>
</dialog>
<?php endif; ?>

<?php if (in_array($runStatus, ['approved', 'posted'], true)): ?>
<dialog class="prx-dlg" id="prx-pay" aria-labelledby="prx-h-pay">
    <form method="post">
        <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
        <input type="hidden" name="action" value="record_payment">
        <input type="hidden" name="run_id" value="<?= e($runIdView) ?>">
        <h2 id="prx-h-pay">Record the salary payment for <?= e($runName) ?></h2>
        <p>This posts a bank payment voucher for the total net pay.</p>
        <div class="prx-grid">
            <label>Payment date<input type="date" name="payment_date" value="<?= e(date('Y-m-d')) ?>" required></label>
        </div>
        <dl class="prx-facts">
            <div><dt>Net pay to be paid</dt><dd><?= e(trim($sym) . ' ' . $fmt((float) ($run['total_net'] ?? 0))) ?></dd></div>
        </dl>
        <div class="prx-dlg-foot">
            <button type="button" class="button secondary" data-close>Go back</button>
            <button type="submit"><?= icon('bank') ?>Record payment</button>
        </div>
    </form>
</dialog>
<?php endif; ?>

<?php if ($isEditable): ?>
<dialog class="prx-dlg" id="prx-cancel" aria-labelledby="prx-h-cancel">
    <form method="post">
        <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
        <input type="hidden" name="action" value="cancel_run">
        <input type="hidden" name="run_id" value="<?= e($runIdView) ?>">
        <h2 id="prx-h-cancel">Cancel the <?= e($runName) ?> run?</h2>
        <p>It will be marked cancelled and can no longer be approved. You can create a new run for the same month afterwards.</p>
        <div class="prx-dlg-foot">
            <button type="button" class="button secondary" data-close>Keep run</button>
            <button type="submit" class="button danger">Cancel run</button>
        </div>
    </form>
</dialog>
<?php endif; ?>

<?php if ($canDelete): ?>
<dialog class="prx-dlg" id="prx-delete" aria-labelledby="prx-h-delete">
    <form method="post">
        <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
        <input type="hidden" name="action" value="delete_run">
        <input type="hidden" name="run_id" value="<?= e($runIdView) ?>">
        <h2 id="prx-h-delete">Delete the <?= e($runName) ?> sheet?</h2>
        <p>This removes the worksheet and its calculations for <?= count(payroll_run_lines($runIdView)) ?> employee(s). Nothing is in the books for it. This cannot be undone.</p>
        <div class="prx-dlg-foot">
            <button type="button" class="button secondary" data-close>Keep sheet</button>
            <button type="submit" class="button danger"><?= icon('trash') ?>Delete sheet</button>
        </div>
    </form>
</dialog>
<?php endif; ?>

<?php endif; /* $run */ ?>

<?php if ($canFillDays): ?>
<dialog class="prx-dlg is-wide" id="prx-days" aria-labelledby="prx-h-days">
    <form method="post">
        <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
        <input type="hidden" name="action" value="fill_days">
        <input type="hidden" name="run_id" value="<?= e($runIdView) ?>">
        <h2 id="prx-h-days">Fill days from attendance</h2>
        <p><?= e(app_date($fillFrom) . ' to ' . app_date($fillTo)) ?>. Check the days, change any you want, and save. Nothing is posted to the books.</p>
        <?php if ($fillTo >= date('Y-m-d')): ?><p class="prx-note">This month is not finished. The days still to come are counted as paid.</p><?php endif; ?>
        <div class="prx-scroll" tabindex="0" role="region" aria-label="Days to pay">
        <table class="prx-fill">
            <thead><tr><th><span class="sr-only">Fill</span></th><th>Employee</th><th class="is-numeric">Present</th><th class="is-numeric">Paid leave</th><th class="is-numeric">Unpaid leave</th><th class="is-numeric">Absent</th><th class="is-numeric">Please check</th><th class="is-numeric">On sheet now</th><th class="is-numeric">Days to pay</th></tr></thead>
            <tbody>
            <?php foreach ($fillRows as $fillRow): ?>
                <?php
                $fillPerson = $fillSummary[(int) $fillRow['user_id']] ?? null;
                $fillId = (int) $fillRow['payroll_employee_id'];
                $fillUsable = $fillPerson !== null && ($fillPerson['started'] !== null || $fillPerson['total']['absent'] + $fillPerson['total']['unpaid'] > 0);
                $fillCheck = $fillPerson !== null ? array_keys(array_filter($fillPerson['days'], static fn (array $d): bool => $d['status'] === 'check')) : [];
                ?>
                <tr>
                    <td><?php if ($fillUsable): ?><input type="checkbox" name="pick[]" value="<?= $fillId ?>" aria-label="Fill days for <?= e((string) $fillRow['person_name']) ?>"<?= $fillRow['worked_days'] === null ? ' checked' : '' ?>><?php endif; ?></td>
                    <td><strong><?= e((string) $fillRow['person_name']) ?></strong>
                        <?php if (!$fillUsable): ?><small><?= $fillPerson === null ? 'No staff login linked to this employee' : 'No attendance recorded yet' ?></small>
                        <?php elseif ($fillCheck !== []): ?><small>No record: <?= e(implode(', ', array_map(static fn (string $d): string => date('d M', strtotime($d)), array_slice($fillCheck, 0, 8))) . (count($fillCheck) > 8 ? ' and ' . (count($fillCheck) - 8) . ' more' : '')) ?></small><?php endif; ?></td>
                    <?php foreach (['present', 'leave', 'unpaid', 'absent', 'check'] as $fillKey): ?><td class="is-numeric"><?php if (!$fillUsable): ?>&ndash;<?php elseif ($fillKey === 'check' && $fillCheck !== []): ?><span class="mbw-pill tone-amber"><?= count($fillCheck) ?></span><?php else: ?><?= (int) $fillPerson['total'][$fillKey] ?><?php endif; ?></td><?php endforeach; ?>
                    <td class="is-numeric"><?= $fillRow['worked_days'] === null ? 'Full month' : e($sheetNum($fillRow['worked_days'])) ?></td>
                    <td class="is-numeric"><?php if ($fillUsable): ?><input type="number" name="days[<?= $fillId ?>]" step="0.5" min="0" max="31" value="<?= e($sheetNum($fillPerson['pay_days'])) ?>" aria-label="Days to pay for <?= e((string) $fillRow['person_name']) ?>"><?php else: ?>&ndash;<?php endif; ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
        <p>Full pay is <?= e($otTrim($otWorkingDays)) ?> days. Holidays and paid leave are paid. "Please check" days are paid until you mark them absent in the <a href="<?= e(site_url('work', 'admin/hr.php?view=summary')) ?>" target="_blank" rel="noopener">Monthly Summary</a>. Fewer days lower basic salary and the regular allowances.</p>
        <div class="prx-dlg-foot">
            <button type="button" class="button secondary" data-close>Close</button>
            <button type="submit"><?= icon('attendance') ?>Fill days and recalculate</button>
        </div>
    </form>
</dialog>
<?php endif; ?>

<dialog class="prx-dlg" id="prx-new" aria-labelledby="prx-h-new">
    <form method="post">
        <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
        <input type="hidden" name="action" value="create_run">
        <h2 id="prx-h-new">New payroll run</h2>
        <?php
        $newMonths = payroll_month_people($companyId, $fiscalYearId);
        $newBs = ad_to_bs(date('Y-m-d'));
        $newMonth = $newBs ? ((int) $newBs[1] > 3 ? (int) $newBs[1] - 3 : (int) $newBs[1] + 9) : 1;
        ?>
        <div class="prx-grid">
            <label class="prx-wide">What are you paying?
                <select name="kind" data-kind>
                    <option value="regular">Monthly salary</option>
                    <?php if (payroll_kinds_ready()): ?>
                    <option value="extra">Bonus, arrears or other extra pay</option>
                    <option value="part">Part of this month's salary, paid early</option>
                    <?php endif; ?>
                </select>
            </label>
            <p class="prx-wide prx-kind-note" data-kind-note></p>
            <label>Month<select name="period_no" data-month><?php for ($m = 1; $m <= 12; $m++): ?><option value="<?= $m ?>"<?= $m === $newMonth ? ' selected' : '' ?>><?= e(payroll_bs_month_name($m)) ?></option><?php endfor; ?></select></label>
            <label data-regular>Employees
                <select name="emp_scope" data-emp-scope>
                    <option value="all">All employees</option>
                    <option value="remaining">All remaining employees</option>
                    <option value="some">Choose employees</option>
                </select>
            </label>
            <div data-extra hidden class="prx-fillrow">
                <span>Fill in for everyone ticked</span>
                <div><input type="number" min="0" step="0.01" data-fill-value aria-label="Amount or percent"><select data-fill-how aria-label="How to fill"><option value="percent">% of basic</option><option value="amount">each</option></select><button type="button" class="button secondary" data-fill>Fill</button></div>
            </div>
            <div class="prx-wide prx-pickemp" data-emp-list hidden>
                <?php foreach ($rosterForRun as $rosterEmp): ?>
                    <div class="prx-person" data-person="<?= (int) $rosterEmp['id'] ?>" data-basic="<?= e(number_format((float) $rosterEmp['basic_salary'], 2, '.', '')) ?>">
                        <label><input type="checkbox" name="employee_ids[]" value="<?= (int) $rosterEmp['id'] ?>"><?= e($rosterEmp['person_name'] . ' (' . $rosterEmp['employee_code'] . ')') ?></label>
                        <small data-why></small>
                        <input type="number" min="0" step="0.01" name="amounts[<?= (int) $rosterEmp['id'] ?>]" placeholder="Amount" aria-label="Amount for <?= e($rosterEmp['person_name']) ?>" hidden disabled>
                    </div>
                <?php endforeach; ?>
                <?php if ($rosterForRun === []): ?><p>No employees enrolled yet.</p><?php endif; ?>
            </div>
            <?php
            // Say who is left out and why, instead of a list that is silently short.
            $rosterInactive = array_column(array_filter(payroll_company_employees($companyId, false), static fn (array $row): bool => $row['status'] !== 'active'), 'person_name');
            $rosterNotAdded = array_column(payroll_staff_not_added($companyId), 'name');
            ?>
            <?php if ($rosterNotAdded !== [] || $rosterInactive !== []): ?>
            <div class="prx-wide prx-left-out">
                <?php if ($rosterNotAdded !== []): ?><p><b>Not added to payroll yet:</b> <?= e(implode(', ', $rosterNotAdded)) ?></p><?php endif; ?>
                <?php if ($rosterInactive !== []): ?><p><b>Marked inactive:</b> <?= e(implode(', ', $rosterInactive)) ?></p><?php endif; ?>
                <a href="<?= e(url('admin/payroll-employees.php')) ?>">Open Payroll Employees</a>
            </div>
            <?php endif; ?>
            <label>Pay date<input type="date" name="pay_date" value="<?= e(date('Y-m-d')) ?>"></label>
            <label><span>Voucher date <i>optional</i></span><input type="date" name="voucher_date" title="Accounting date for the payroll postings. Leave blank to use the pay date."></label>
            <label class="prx-wide"><span>Name of this run <i>optional</i></span><input type="text" name="period_label" maxlength="60" data-label></label>
        </div>
        <div class="prx-dlg-foot">
            <button type="button" class="button secondary" data-close>Close</button>
            <button type="submit"><?= icon('plus') ?>Create and calculate</button>
        </div>
    </form>
</dialog>

<dialog class="prx-dlg" id="prx-pop" aria-labelledby="prx-h-pop">
    <div class="prx-dlg-body">
        <h2 id="prx-h-pop"></h2>
        <div class="prx-pop-slot"></div>
        <div class="prx-dlg-foot"><button type="button" class="button secondary" data-close>Close</button></div>
    </div>
</dialog>

<script>
(function () {
    // Dialogs, tabs, the More actions menu and the yearly columns switch.
    // Interface only: no amount is worked out here.
    var all = function (selector, root) { return Array.prototype.slice.call((root || document).querySelectorAll(selector)); };

    all('[data-open]').forEach(function (button) {
        button.addEventListener('click', function () {
            var dialog = document.getElementById(button.getAttribute('data-open'));
            var menu = button.closest('details.prx-menu');
            if (menu) { menu.open = false; }
            if (dialog && dialog.showModal) { dialog.showModal(); }
        });
    });
    all('dialog.prx-dlg').forEach(function (dialog) {
        all('[data-close]', dialog).forEach(function (b) { b.addEventListener('click', function () { dialog.close(); }); });
        dialog.addEventListener('click', function (event) { if (event.target === dialog) { dialog.close(); } });
    });

    // Row and reopen pop-overs open in a dialog, so a table that scrolls
    // sideways can never cut them off. The form is moved, not copied, and put
    // back on close, so it submits exactly as it always did.
    var pop = document.getElementById('prx-pop');
    var slot = pop ? pop.querySelector('.prx-pop-slot') : null;
    var popHome = null;
    all('details.pr-adjust').forEach(function (details) {
        var summary = details.querySelector('summary');
        summary.addEventListener('click', function (event) {
            if (!pop || !pop.showModal) { return; }
            event.preventDefault();
            var panel = details.querySelector('.pr-adjust-form');
            if (!panel) { return; }
            popHome = details;
            pop.querySelector('h2').textContent = details.getAttribute('data-pop-title') || summary.textContent.trim();
            slot.appendChild(panel);
            pop.showModal();
            var first = panel.querySelector('input:not([type=hidden]):not([readonly]), textarea, select');
            if (first) { first.focus(); }
        });
    });
    if (pop) {
        pop.addEventListener('close', function () {
            var panel = slot.firstElementChild;
            if (panel && popHome) { popHome.appendChild(panel); }
            popHome = null;
        });
    }

    var menu = document.querySelector('details.prx-menu');
    if (menu) {
        document.addEventListener('click', function (event) { if (menu.open && !event.target.closest('details.prx-menu')) { menu.open = false; } });
        document.addEventListener('keydown', function (event) { if (event.key === 'Escape' && menu.open) { menu.open = false; menu.querySelector('summary').focus(); } });
    }

    // New run: who is free this month, and which boxes the chosen payment needs.
    // The server checks all of it again.
    var newRun = document.getElementById('prx-new');
    if (newRun) {
        var months = <?= json_encode($newMonths, JSON_FORCE_OBJECT | JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?>;
        var one = function (selector) { return newRun.querySelector(selector); };
        var kind = one('[data-kind]'), month = one('[data-month]'), scope = one('[data-emp-scope]'), empList = one('[data-emp-list]');
        var people = all('.prx-person', newRun);
        var notes = {
            extra: 'Paid on top of the salary. Only the typed amounts are paid, and only the tax they add to the year is taken.',
            part: 'Paid as an advance, with no tax now. The salary run of the same month takes it back and works out the tax on the whole salary.'
        };
        var refresh = function (monthChanged) {
            var extra = kind.value !== 'regular';
            var info = months[month.value] || {runs: 0, open_all: '', people: {}, done: {}};
            var name = month.options[month.selectedIndex].text;
            var left = people.filter(function (p) { return !info.people[p.dataset.person]; }).length;
            all('[data-extra]', newRun).forEach(function (b) { b.hidden = !extra; });
            all('[data-regular]', newRun).forEach(function (b) { b.hidden = extra; });
            scope.options[0].disabled = info.runs > 0;
            scope.options[1].disabled = info.runs === 0 || left === 0 || info.open_all !== '';
            scope.options[1].text = 'All remaining employees' + (info.runs > 0 ? ' (' + left + ')' : '');
            if (monthChanged) { scope.value = info.runs > 0 ? (left > 0 && !info.open_all ? 'remaining' : 'some') : 'all'; }
            var note = extra ? notes[kind.value] : '';
            if (!extra && info.open_all) { note = info.open_all + ' already takes every employee. Open that run and press Recalculate to include people added later.'; }
            else if (!extra && left === 0 && people.length) { note = 'Everyone is already on a run for ' + name + '. For a second payment, choose extra pay above.'; }
            else if (!extra && info.runs > 0) { note = (people.length - left) + ' of ' + people.length + ' employees are already on a run for ' + name + '. ' + left + (left === 1 ? ' is' : ' are') + ' left.'; }
            one('[data-kind-note]').textContent = note;
            one('[data-kind-note]').hidden = note === '';
            empList.hidden = !extra && scope.value === 'all';
            people.forEach(function (p) {
                var box = p.querySelector('input[type=checkbox]'), amount = p.querySelector('input[type=number]');
                var on = info.people[p.dataset.person] || '';
                var why = extra ? (kind.value === 'part' && info.done[p.dataset.person] ? 'salary already approved' : '') : (on ? 'already in ' + on : '');
                p.querySelector('[data-why]').textContent = why;
                box.disabled = why !== '' || (!extra && scope.value === 'remaining');
                if (!extra && scope.value === 'remaining') { box.checked = why === ''; } else if (why !== '' || monthChanged) { box.checked = false; }
                amount.hidden = !extra || why !== '';
                amount.disabled = amount.hidden || !box.checked;
                amount.required = !amount.disabled;
            });
            one('[data-label]').placeholder = kind.value === 'extra' ? 'For example, Dashain bonus' : (kind.value === 'part' ? name + ' part salary' : name + (scope.value === 'all' ? '' : ' lot ' + (info.runs + 1)));
        };
        kind.addEventListener('change', function () { refresh(true); });
        month.addEventListener('change', function () { refresh(true); });
        scope.addEventListener('change', function () { all('input[type=checkbox]', empList).forEach(function (c) { c.checked = false; }); refresh(false); });
        empList.addEventListener('change', function () { refresh(false); });
        one('[data-fill]').addEventListener('click', function () {
            var value = parseFloat(one('[data-fill-value]').value);
            if (!(value > 0)) { one('[data-fill-value]').focus(); return; }
            var free = people.filter(function (p) { return !p.querySelector('input[type=checkbox]').disabled; });
            if (!free.some(function (p) { return p.querySelector('input[type=checkbox]').checked; })) { free.forEach(function (p) { p.querySelector('input[type=checkbox]').checked = true; }); refresh(false); }
            free.forEach(function (p) {
                if (!p.querySelector('input[type=checkbox]').checked) { return; }
                p.querySelector('input[type=number]').value = (one('[data-fill-how]').value === 'percent' ? Number(p.dataset.basic) * value / 100 : value).toFixed(2);
            });
        });
        refresh(true);
    }

    var yearly = document.querySelector('[data-yearly]');
    var sheet = document.querySelector('.prx-sheet');
    if (yearly && sheet) {
        yearly.addEventListener('change', function () { sheet.classList.toggle('is-wide', yearly.checked); });
    }

    var tabs = all('.prx-tabs [role=tab]');
    var showTab = function (tab, focus) {
        tabs.forEach(function (t) {
            var on = t === tab;
            t.setAttribute('aria-selected', on ? 'true' : 'false');
            t.tabIndex = on ? 0 : -1;
            document.getElementById(t.getAttribute('aria-controls')).hidden = !on;
        });
        if (focus) { tab.focus(); }
    };
    tabs.forEach(function (tab, i) {
        tab.addEventListener('click', function () { showTab(tab); });
        tab.addEventListener('keydown', function (event) {
            var move = {ArrowRight: 1, ArrowLeft: -1}[event.key];
            if (move) { showTab(tabs[(i + move + tabs.length) % tabs.length], true); }
        });
    });
    window.prxShowTab = function (name, scroll) {
        var tab = document.getElementById('prx-t-' + name);
        if (!tab) { return; }
        showTab(tab);
        if (scroll) { document.getElementById('prx-detail').scrollIntoView({behavior: 'smooth', block: 'start'}); }
    };
    all('[data-tab]').forEach(function (b) { b.addEventListener('click', function () { window.prxShowTab(b.getAttribute('data-tab'), true); }); });
    if (window.location.hash === '#components') { window.prxShowTab('components', true); }
})();
</script>

<?php if ($run): ?>
<script>
(function () {
    var body = document.getElementById('prInspectorBody');
    if (!body) { return; }
    var fmt = function (n) { return Number(n).toLocaleString('en-IN', {minimumFractionDigits: 2, maximumFractionDigits: 2}); };
    var esc = function (s) { var d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML; };
    var show = function (row) {
        var trace;
        try { trace = JSON.parse(row.getAttribute('data-line-trace') || '{}'); } catch (err) { return; }
        document.querySelectorAll('.pr-line.is-selected').forEach(function (r) { r.classList.remove('is-selected'); });
        row.classList.add('is-selected');
        var html = '<div class="pr-ins-name">' + esc(row.getAttribute('data-line-name') || '') + '</div>';
        html += '<div class="pr-ins-row"><span>Category</span><b>' + esc(trace.category || '-') + (trace.first_slab_exempt ? ' (SSF: first slab exempt)' : '') + '</b></div>';
        var components = trace.components || [];
        html += '<div class="pr-ins-sub">Monthly components</div>';
        components.forEach(function (c) {
            html += '<div class="pr-ins-row"><span>' + esc(c.label) + (c.taxable ? '' : ' (non-taxable)') + '</span><b>' + fmt(c.amount) + '</b></div>';
        });
        html += '<div class="pr-ins-sub">Annualization</div><div class="pr-ins-note">' + esc(trace.annualization || '') + '</div>';
        var proj = trace.projection;
        if (proj) {
            html += '<div class="pr-ins-sub">Projected annual tax (employment periods ' + esc(proj.start_period) + '–' + esc(proj.end_period) + ')</div>';
            html += '<div class="pr-ins-row"><span>Actual regular income to date</span><b>' + fmt(proj.actual_regular_to_date) + '</b></div>';
            html += '<div class="pr-ins-row"><span>Actual irregular income to date</span><b>' + fmt(proj.actual_irregular_to_date) + '</b></div>';
            html += '<div class="pr-ins-row"><span>Current period — regular</span><b>' + fmt(proj.current_regular) + '</b></div>';
            html += '<div class="pr-ins-row"><span>Current period — irregular (earned only)</span><b>' + fmt(proj.current_irregular) + '</b></div>';
            html += '<div class="pr-ins-row"><span>Projected future REGULAR income</span><b>' + fmt(proj.projected_future_regular) + '</b></div>';
            if (proj.manual_projected > 0) {
                html += '<div class="pr-ins-row"><span>Approved manual projections</span><b>' + fmt(proj.manual_projected) + '</b></div>';
            }
            if (proj.prior_employment_income > 0) {
                html += '<div class="pr-ins-row"><span>Prior employment income (approved)</span><b>' + fmt(proj.prior_employment_income) + '</b></div>';
            }
            html += '<div class="pr-ins-row"><span>Estimated annual taxable (assessable)</span><b>' + fmt(proj.estimated_annual_taxable) + '</b></div>';
            if (proj.projected_periods && proj.projected_periods.length) {
                html += '<details><summary class="pr-ins-note">Period-by-period projection (' + proj.projected_periods.length + ' future months)</summary>';
                proj.projected_periods.forEach(function (pp) {
                    html += '<div class="pr-ins-row"><span>Period ' + esc(pp.period) + ' (basic ' + fmt(pp.basic) + ')</span><b>' + fmt(pp.assessable) + '</b></div>';
                });
                html += '</details>';
            }
            html += '<div class="pr-ins-row"><span>Remaining periods (incl. current)</span><b>' + esc(proj.remaining_periods) + '</b></div>';
            html += '<div class="pr-ins-row"><span>Remaining tax to withhold</span><b>' + fmt(proj.remaining_tax) + '</b></div>';
            if (proj.excess_tax > 0) {
                html += '<div class="pr-ins-row" style="color:var(--color-danger)"><span>EXCESS tax already deducted</span><b>' + fmt(proj.excess_tax) + '</b></div>';
                html += '<div class="pr-ins-note">Treatment: ' + esc(proj.excess_treatment || 'offset') + ' — see Payroll Settings.</div>';
            }
            if (trace.withholding && trace.withholding.tax_override !== null && trace.withholding.tax_override !== undefined) {
                html += '<div class="pr-ins-row" style="color:var(--color-warning)"><span>Approved override (system ' + fmt(trace.withholding.system_tax) + ')</span><b>' + fmt(trace.withholding.tax_override) + '</b></div>';
            }
        }
        if (trace.retirement && trace.retirement.scheme !== 'none') {
            html += '<div class="pr-ins-sub">Retirement deduction (' + esc(String(trace.retirement.scheme).toUpperCase()) + ')</div>';
            html += '<div class="pr-ins-row"><span>Annual contribution</span><b>' + fmt(trace.retirement.annual_contribution) + '</b></div>';
            html += '<div class="pr-ins-row"><span>Limit (% of assessable)</span><b>' + fmt(trace.retirement.limit_pct_amount) + '</b></div>';
            html += '<div class="pr-ins-row"><span>Absolute cap</span><b>' + fmt(trace.retirement.limit_cap) + '</b></div>';
            html += '<div class="pr-ins-row"><span>Allowed deduction</span><b>' + fmt(trace.retirement.allowed) + '</b></div>';
        }
        html += '<div class="pr-ins-sub">Slab-wise annual tax</div>';
        (trace.slabs || []).forEach(function (s) {
            html += '<div class="pr-ins-row"><span>' + esc(s.band) + ' @ ' + esc(s.rate) + '%</span><b>' + fmt(s.tax) + '</b></div>';
        });
        if (trace.withholding) {
            html += '<div class="pr-ins-sub">Withholding</div>';
            // Older traces predate tax_month, so fall back to the
            // override-or-system pair they do carry.
            var taxThisMonth = trace.withholding.tax_month;
            if (taxThisMonth === undefined || taxThisMonth === null) {
                taxThisMonth = (trace.withholding.tax_override !== null && trace.withholding.tax_override !== undefined)
                    ? trace.withholding.tax_override : trace.withholding.system_tax;
            }
            html += '<div class="pr-ins-row"><span><b>Tax deducted THIS month</b></span><b>' + fmt(taxThisMonth) + '</b></div>';
            html += '<div class="pr-ins-row"><span>Method</span><b>' + esc(trace.withholding.method) + '</b></div>';
            html += '<div class="pr-ins-row"><span>Period / months left</span><b>' + esc(trace.withholding.period_no) + ' / ' + esc(trace.withholding.months_remaining) + '</b></div>';
            html += '<div class="pr-ins-row"><span>Tax withheld YTD</span><b>' + fmt(trace.withholding.ytd_withheld) + '</b></div>';
        }
        (trace.loans || []).forEach(function (loan) {
            html += '<div class="pr-ins-row"><span>Advance: ' + esc(loan.title) + '</span><b>' + fmt(loan.amount) + '</b></div>';
        });
        html += '<div class="pr-ins-note">Rule version: ' + esc(trace.tax_version_label || '-') + ' (#' + esc(trace.tax_version_id || '-') + ')</div>';
        body.innerHTML = html;
    };
    window.prxInspect = show;
    document.querySelectorAll('.pr-line').forEach(function (row) {
        row.addEventListener('click', function (event) {
            if (event.target.closest('a, form, details, input')) { return; }
            show(row);
            if (event.target.closest('[data-show-tax]') && window.prxShowTab) { window.prxShowTab('tax', true); }
        });
    });
    var firstRow = document.querySelector('.pr-line');
    if (firstRow) { show(firstRow); }
})();
</script>

<script>
(function () {
    // Worked days and OT hours save themselves. There is no button: the figure a
    // clerk types IS the instruction, and a sheet where half the rows are typed
    // but unsaved is a payroll waiting to go out wrong.
    //
    // The row repaints from what the server actually calculated - never from a
    // sum worked out here - so the screen can only ever show figures the engine
    // produced. Without JavaScript the same form still posts and reloads the
    // page, so the boxes keep working with scripting off.
    var table = document.querySelector('.prx-sheet .pr-table');
    if (!table) { return; }
    var boxes = table.querySelectorAll('input[data-dh]');
    if (!boxes.length) { return; }

    // Matches PHP's number_format: plain thousands, two decimals.
    var fmt = function (n) {
        return Number(n).toLocaleString('en-US', {minimumFractionDigits: 2, maximumFractionDigits: 2});
    };

    var toast = null;
    var say = function (message) {
        if (!toast) {
            toast = document.createElement('div');
            toast.className = 'mbw-toast';
            toast.setAttribute('role', 'alert');
            toast.style.display = 'none';
            document.body.appendChild(toast);
        }
        toast.textContent = message;
        toast.style.display = 'block';
        window.clearTimeout(toast._timer);
        toast._timer = window.setTimeout(function () { toast.style.display = 'none'; }, 7000);
    };

    var repaint = function (lines) {
        Object.keys(lines || {}).forEach(function (employeeId) {
            var row = table.querySelector('.pr-line[data-emp="' + employeeId + '"]');
            if (!row) { return; }
            var data = lines[employeeId];
            row.querySelectorAll('[data-cell]').forEach(function (cell) {
                var key = cell.getAttribute('data-cell');
                if (key === 'ot_rate') {
                    cell.textContent = (data.overtime_rate && data.overtime_rate > 0)
                        ? '@' + fmt(data.overtime_rate) + '/hr' : '';
                    return;
                }
                if (data[key] === undefined || data[key] === null) { return; }
                (cell.querySelector('strong') || cell).textContent = fmt(data[key]);
            });
            row.querySelectorAll('[data-comp]').forEach(function (cell) {
                var amount = (data.components || {})[cell.getAttribute('data-comp')];
                cell.textContent = (amount === undefined || amount === null) ? '\u2013' : fmt(amount);
            });
            // A warning that has been fixed has to stop showing.
            var pill = row.querySelector('[data-status-pill]');
            if (pill) {
                pill.innerHTML = data.line_status === 'warning'
                    ? '<span class="mbw-pill tone-amber">Check</span>'
                    : (data.line_status === 'error' ? '<span class="mbw-pill tone-red">Error</span>' : '');
            }
            row.classList.remove('pr-line-warning', 'pr-line-error');
            if (data.line_status && data.line_status !== 'ok') {
                row.classList.add('pr-line-' + data.line_status);
            }
            if (data.trace) { row.setAttribute('data-line-trace', data.trace); }
            // Show the number that was actually used, unless they are still typing.
            var daysBox = row.querySelector('input[data-dh="days"]');
            if (daysBox && daysBox !== document.activeElement) {
                daysBox.value = (data.worked_days === null || data.worked_days === undefined)
                    ? '' : String(data.worked_days);
            }
            // Keep the tax working honest about the row it is showing.
            if (row.classList.contains('is-selected') && window.prxInspect) { window.prxInspect(row); }
        });
        retotal(lines);
    };

    // Totals are re-summed over the rows ON SCREEN, from the same server figures
    // the rows were just painted with.
    var TOTAL_KEYS = ['basic', 'regular_pay', 'overtime_hours', 'overtime', 'gross',
        'assessable_annual', 'retirement_deduction_annual', 'taxable_annual', 'tax_month',
        'retirement_employee_month', 'advance_deduction', 'net_pay'];
    var retotal = function (lines) {
        var foot = table.querySelector('.pr-total');
        if (!foot) { return; }
        var totals = {};
        var components = {};
        var counted = 0;
        var complete = true;
        table.querySelectorAll('.pr-line[data-emp]').forEach(function (row) {
            var data = lines[row.getAttribute('data-emp')];
            if (!data) { complete = false; return; }
            counted++;
            TOTAL_KEYS.forEach(function (key) {
                if (data[key] !== null && data[key] !== undefined) {
                    totals[key] = (totals[key] || 0) + Number(data[key]);
                }
            });
            Object.keys(data.components || {}).forEach(function (code) {
                components[code] = (components[code] || 0) + Number(data.components[code]);
            });
        });
        if (!complete) { return; }
        foot.querySelectorAll('[data-total]').forEach(function (cell) {
            var key = cell.getAttribute('data-total');
            if (key === 'employees') {
                cell.textContent = counted + (counted === 1 ? ' employee' : ' employees');
                return;
            }
            (cell.querySelector('strong') || cell).textContent = fmt(totals[key] || 0);
        });
        foot.querySelectorAll('[data-total-comp]').forEach(function (cell) {
            (cell.querySelector('strong') || cell).textContent = fmt(components[cell.getAttribute('data-total-comp')] || 0);
        });
    };

    var save = function (input) {
        var form = document.getElementById(input.getAttribute('form'));
        if (!form || form.dataset.busy === '1') { return; }
        form.dataset.busy = '1';
        var row = input.closest('tr');
        if (row) { row.style.opacity = '0.55'; }
        var payload = new FormData(form);
        payload.append('ajax', '1');
        window.fetch(window.location.pathname + window.location.search, {
            method: 'POST',
            body: payload,
            credentials: 'same-origin',
            headers: {'X-Requested-With': 'XMLHttpRequest'}
        }).then(function (response) {
            return response.json();
        }).then(function (result) {
            form.dataset.busy = '';
            if (row) { row.style.opacity = ''; }
            if (!result || !result.ok) {
                say((result && result.message) || 'The sheet could not be recalculated.');
                return;
            }
            repaint(result.lines);
        }).catch(function () {
            // Anything the browser could not parse is answered by the plain
            // form post, which lands on a page that can explain itself.
            form.dataset.busy = '';
            form.submit();
        });
    };

    boxes.forEach(function (input) {
        input.addEventListener('change', function () { save(input); });
        input.addEventListener('keydown', function (event) {
            if (event.key === 'Enter') { event.preventDefault(); input.blur(); }
        });
    });
})();
</script>
<?php endif; ?>
<?php include __DIR__ . '/../../app/views/partials/admin_footer.php'; ?>
