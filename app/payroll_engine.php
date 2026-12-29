<?php
declare(strict_types=1);

/**
 * Payroll engine: Nepal-style monthly payroll on top of the existing
 * double-entry voucher engine.
 *
 * Design rules:
 * - No tax amounts live in code. Slabs, retirement-deduction limits and
 *   rounding come from the published payroll_tax_versions / payroll_tax_slabs
 *   row selected for the run's fiscal year (effective-dated, versioned,
 *   immutable once published).
 * - Every calculated line stores a full JSON trace (components, annualization,
 *   slab-by-slab tax, limits applied, version id) so historic payroll does not
 *   change when configuration changes later.
 * - Accrual and payment vouchers post through create_voucher_with_entries()
 *   with source_type payroll_run / payroll_payment, so the vouchers UNIQUE
 *   (source_type, source_id) key keeps posting idempotent.
 */

require_once __DIR__ . '/payroll_overtime.php';
require_once __DIR__ . '/payroll_service_charge.php';
require_once __DIR__ . '/payroll_tax_projection.php';
require_once __DIR__ . '/payroll_lots.php';
require_once __DIR__ . '/payroll_salary.php';

function payroll_settings(int $companyId): array
{
    $stmt = db()->prepare('SELECT * FROM payroll_settings WHERE company_id = :cid LIMIT 1');
    $stmt->execute(['cid' => $companyId]);
    $row = $stmt->fetch();
    if (!$row) {
        db()->prepare('INSERT INTO payroll_settings (company_id) VALUES (:cid)')->execute(['cid' => $companyId]);
        $stmt->execute(['cid' => $companyId]);
        $row = $stmt->fetch();
    }
    return (array) $row;
}

/**
 * Put the auto-created payroll ledgers (by code) under classification-correct
 * groups, so they land on the right statement: expenses under an
 * indirect-expense group, statutory withholdings under Duties & Taxes, net
 * salary under Employee Payables, advances under a NON-cash current-asset
 * group. A misgrouped expense sits on the balance sheet and unbalances it; an
 * advance inside a cash/bank group corrupts the cash flow statement.
 * Idempotent — safe from both the seeder and the self-repair.
 */
function payroll_fix_ledger_groups(int $companyId): void
{
    $findGroup = static function (string $masterKey, array $nameLikes, bool $allowCashBank = true) use ($companyId): int {
        foreach ($nameLikes as $like) {
            $stmt = db()->prepare('SELECT id FROM ledger_groups WHERE company_id = :cid AND master_key = :mk AND is_active = 1'
                . ($allowCashBank ? '' : ' AND is_cash_or_bank = 0')
                . ' AND LOWER(name) LIKE :like ORDER BY id ASC LIMIT 1');
            $stmt->execute(['cid' => $companyId, 'mk' => $masterKey, 'like' => $like]);
            $id = (int) ($stmt->fetchColumn() ?: 0);
            if ($id > 0) {
                return $id;
            }
        }
        return 0;
    };
    $ensureGroup = static function (string $masterKey, string $code, string $name, array $nameLikes, bool $allowCashBank = true) use ($companyId, $findGroup): int {
        $id = $findGroup($masterKey, $nameLikes, $allowCashBank);
        if ($id > 0) {
            return $id;
        }
        db()->prepare('INSERT INTO ledger_groups (company_id, master_key, code, name, is_cash_or_bank, is_system, is_active)
                VALUES (:cid, :mk, :code, :name, 0, 0, 1)')
            ->execute(['cid' => $companyId, 'mk' => $masterKey, 'code' => coa_next_group_code($companyId, $masterKey), 'name' => $name]);
        return (int) db()->lastInsertId();
    };

    $targets = [
        // code => [target group resolver, list of group masters considered already-correct]
        'SSF-EXP' => [
            static fn (): int => $ensureGroup('indirect_expense', 'EMP_BENEFIT_EXP', 'Operating/Employee Benefit Expenses', ['%employee%', '%benefit%', '%operating%', '%admin%']),
            ['direct_expense', 'indirect_expense'],
        ],
        'SAL-EXP' => [
            static fn (): int => $ensureGroup('indirect_expense', 'EMP_BENEFIT_EXP', 'Operating/Employee Benefit Expenses', ['%employee%', '%benefit%', '%operating%', '%admin%']),
            ['direct_expense', 'indirect_expense'],
        ],
        'TDS-PAY' => [
            static fn (): int => $ensureGroup('current_liability', 'DUTIES_TAXES', 'Duties and Taxes', ['%duties%', '%tax%']),
            [],
        ],
        'RET-PAY' => [
            static fn (): int => $ensureGroup('current_liability', 'DUTIES_TAXES', 'Duties and Taxes', ['%duties%', '%tax%']),
            [],
        ],
        'SAL-PAY' => [
            static fn (): int => $ensureGroup('current_liability', 'EMP_PAYABLE', 'Employee Payables', ['%employee%payable%', '%payroll%', '%salary%payable%']),
            [],
        ],
        'EMP-ADV' => [
            static fn (): int => $ensureGroup('current_asset', 'LOANS_ADV', 'Loans and Advances', ['%loan%', '%advance%'], false),
            [],
        ],
    ];

    foreach ($targets as $ledgerCode => [$resolveTarget, $okMasters]) {
        $stmt = db()->prepare('SELECT l.id, lg.master_key, COALESCE(lg.is_cash_or_bank, 0) AS is_cash_or_bank, COALESCE(lg.legacy_code, lg.code) AS group_code
            FROM ledgers l LEFT JOIN ledger_groups lg ON lg.id = l.group_id
            WHERE l.company_id = :cid AND :code IN (l.code, l.legacy_code) LIMIT 1');
        $stmt->execute(['cid' => $companyId, 'code' => $ledgerCode]);
        $ledger = $stmt->fetch();
        if (!$ledger) {
            continue;
        }
        // Leave a deliberate, sane placement alone: expenses already under an
        // expense master stay; liabilities/advances move only out of known-bad
        // spots (Trade Payables, cash/bank groups, wrong master, no group).
        $master = (string) ($ledger['master_key'] ?? '');
        $isBad = match ($ledgerCode) {
            'SSF-EXP', 'SAL-EXP' => !in_array($master, $okMasters, true),
            'TDS-PAY', 'RET-PAY', 'SAL-PAY' => $master !== 'current_liability' && $master !== 'non_current_liability'
                || (string) $ledger['group_code'] === 'PAYABLE',
            'EMP-ADV' => !in_array($master, ['current_asset', 'non_current_asset'], true) || (int) $ledger['is_cash_or_bank'] === 1,
            default => false,
        };
        if ($isBad) {
            db()->prepare('UPDATE ledgers SET group_id = :gid WHERE id = :id')
                ->execute(['gid' => $resolveTarget(), 'id' => (int) $ledger['id']]);
        }
    }
}

/**
 * Published tax version for the fiscal year (latest effective first).
 * Income tax slabs are national statute, so a company without its own
 * published version inherits any company's published version whose fiscal
 * year covers the same period; a company-specific version always wins.
 */
function payroll_active_tax_version(int $companyId, int $fiscalYearId): ?array
{
    $stmt = db()->prepare("SELECT * FROM payroll_tax_versions
        WHERE company_id = :cid AND fiscal_year_id = :fy AND status = 'published'
        ORDER BY effective_from DESC, id DESC LIMIT 1");
    $stmt->execute(['cid' => $companyId, 'fy' => $fiscalYearId]);
    $own = $stmt->fetch();
    if ($own) {
        return (array) $own;
    }
    $stmt = db()->prepare("SELECT tv.* FROM payroll_tax_versions tv
        INNER JOIN fiscal_years own_fy ON own_fy.id = :fy
        INNER JOIN fiscal_years their_fy ON their_fy.id = tv.fiscal_year_id
        WHERE tv.status = 'published'
          AND their_fy.start_date = own_fy.start_date AND their_fy.end_date = own_fy.end_date
        ORDER BY tv.effective_from DESC, tv.id DESC LIMIT 1");
    $stmt->execute(['fy' => $fiscalYearId]);
    return $stmt->fetch() ?: null;
}

function payroll_tax_slabs(int $versionId, string $category): array
{
    $stmt = db()->prepare('SELECT lower_bound, upper_bound, rate FROM payroll_tax_slabs
        WHERE version_id = :vid AND category = :cat ORDER BY sort_order ASC, lower_bound ASC');
    $stmt->execute(['vid' => $versionId, 'cat' => $category]);
    return $stmt->fetchAll();
}

/**
 * Progressive slab tax on an annual taxable amount.
 * Returns [totalTax, [['band' => '0 - 500,000', 'rate' => 1.0, 'amount' => x, 'tax' => y], ...]].
 * $firstSlabExempt zeroes the first band's rate (SSF contributors' social
 * security tax exemption, when the version enables it).
 */
function payroll_slab_tax(float $taxableAnnual, array $slabs, bool $firstSlabExempt = false): array
{
    $tax = 0.0;
    $breakdown = [];
    foreach (array_values($slabs) as $index => $slab) {
        $lower = (float) $slab['lower_bound'];
        $upper = $slab['upper_bound'] !== null ? (float) $slab['upper_bound'] : null;
        if ($taxableAnnual <= $lower) {
            break;
        }
        $portion = ($upper === null ? $taxableAnnual : min($taxableAnnual, $upper)) - $lower;
        if ($portion <= 0) {
            continue;
        }
        $rate = (float) $slab['rate'];
        if ($index === 0 && $firstSlabExempt) {
            $rate = 0.0;
        }
        $slabTax = $portion * $rate / 100;
        $tax += $slabTax;
        $breakdown[] = [
            'band' => number_format($lower) . ' - ' . ($upper === null ? 'above' : number_format($upper)),
            'rate' => $rate,
            'amount' => round($portion, 2),
            'tax' => round($slabTax, 2),
        ];
    }
    return [round($tax, 2), $breakdown];
}

function payroll_round(float $amount, string $mode): float
{
    return match ($mode) {
        'down' => floor($amount),
        'nearest' => round($amount),
        default => round($amount, 2),
    };
}

/** Active payroll employees with user names for a company. */
function payroll_company_employees(int $companyId, bool $activeOnly = true): array
{
    $sql = "SELECT pe.*, COALESCE(u.name, pe.full_name, CONCAT('Employee ', pe.employee_code)) AS person_name,
            COALESCE(u.email, pe.email) AS person_email, COALESCE(u.role, 'employee') AS person_role
        FROM payroll_employees pe LEFT JOIN users u ON u.id = pe.user_id
        WHERE pe.company_id = :cid" . ($activeOnly ? " AND pe.status = 'active'" : '') . '
        ORDER BY pe.employee_code ASC';
    $stmt = db()->prepare($sql);
    $stmt->execute(['cid' => $companyId]);
    return $stmt->fetchAll();
}

/** Staff logins of the company that nobody has added to payroll yet. */
function payroll_staff_not_added(int $companyId): array
{
    $stmt = db()->prepare("SELECT u.id, u.name FROM users u WHERE u.company_id = ? AND u.role = 'staff' AND u.status = 'active'
        AND NOT EXISTS (SELECT 1 FROM payroll_employees pe WHERE pe.user_id = u.id AND pe.company_id = u.company_id) ORDER BY u.name");
    $stmt->execute([$companyId]);

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/** Runs whose saved total is more than the people still on them: somebody's payroll record was deleted later. */
function payroll_runs_missing_people(int $companyId): array
{
    $stmt = db()->prepare("SELECT r.id, r.period_label, fy.label AS year_label, r.total_gross - COALESCE(SUM(l.gross), 0) AS missing
        FROM payroll_runs r INNER JOIN fiscal_years fy ON fy.id = r.fiscal_year_id LEFT JOIN payroll_run_lines l ON l.run_id = r.id
        WHERE r.company_id = ? AND r.status <> 'cancelled' GROUP BY r.id, r.period_label, fy.label, r.total_gross HAVING missing > 0.05 ORDER BY r.id");
    $stmt->execute([$companyId]);

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/** All pay components of a company with their accounting mappings. */
function payroll_component_catalog(int $companyId, bool $activeOnly = true): array
{
    $stmt = db()->prepare('SELECT * FROM payroll_components WHERE company_id = :cid'
        . ($activeOnly ? ' AND active = 1' : '') . ' ORDER BY sort_order ASC, code ASC');
    $stmt->execute(['cid' => $companyId]);
    return $stmt->fetchAll();
}

/**
 * Effective posting behaviour of a component. 'category_default' resolves by
 * category so legacy components (031 schema) keep posting exactly as before.
 */
function payroll_component_behaviour(array $component): string
{
    $behaviour = (string) ($component['posting_behaviour'] ?? 'category_default');
    if ($behaviour !== 'category_default') {
        return $behaviour;
    }
    $category = (string) ($component['category'] ?? 'allowance');
    // Legacy employer-paid deduction = an employer cost, not employee pay.
    if ($category === 'deduction' && (int) ($component['employer_paid'] ?? 0) === 1) {
        return 'employer_contribution';
    }
    return match ($category) {
        'deduction' => 'deduction_liability',
        'employer_contribution' => 'employer_contribution',
        'reimbursement' => 'reimbursement',
        'advance_recovery' => 'advance_recovery',
        'tax' => 'deduction_liability',
        'info' => 'non_posting',
        default => 'earning_expense', // allowance / overtime / benefit / earnings
    };
}

/**
 * Is this component part of REGULAR monthly pay - the standing salary that
 * worked days pro-rate and that the sheet totals as "Regular pay"?
 *
 * Yes: an allowance or benefit that is inside gross and recurs every month.
 * No:  overtime and service charge (earned by what happened this month, not by
 *      turning up), one-time additions, every deduction, employer-only costs,
 *      and anything deliberately kept out of gross.
 *
 * Both the engine and the salary sheet call this, so a column can never sit in a
 * group the calculation disagrees with. It accepts a payroll_components row
 * (calc_type) or a payroll_run_components snapshot (calc_method) alike.
 */
function payroll_component_is_regular_pay(array $row): bool
{
    if ((int) ($row['include_in_gross'] ?? 1) !== 1) {
        return false;
    }
    $behaviour = (string) ($row['posting_behaviour'] ?? 'category_default');
    if (in_array($behaviour, ['employer_contribution', 'non_posting', 'deduction_liability', 'advance_recovery'], true)) {
        return false;
    }
    if (in_array((string) ($row['category'] ?? 'allowance'), ['deduction', 'tax', 'advance_recovery', 'overtime', 'info'], true)) {
        return false;
    }
    if (in_array((string) ($row['calc_method'] ?? $row['calc_type'] ?? ''), ['overtime_hours', 'service_charge'], true)) {
        return false;
    }

    return !in_array((string) ($row['source'] ?? 'standard'), ['overtime', 'service_charge', 'one_time'], true);
}

/**
 * The component amount as PAID for a period: the configured amount cut to the
 * days actually worked where that applies, and left alone where it does not.
 *
 * Regular pay pro-rates because that is what worked days mean. A component that
 * is not regular pro-rates only when it has been explicitly flagged
 * (prorate_worked_days) - for a deduction or an out-of-gross item that somebody
 * decided should scale with attendance too.
 *
 * $workedDays NULL (nothing typed) always returns the amount untouched.
 */
function payroll_component_effective_amount(array $row, ?float $workedDays, ?float $periodDays): float
{
    $amount = round((float) ($row['amount'] ?? 0), 2);
    if ($workedDays === null || $periodDays === null || $periodDays <= 0) {
        return $amount;
    }
    $factor = min(1.0, $workedDays / $periodDays);
    if ($factor >= 1.0) {
        return $amount;
    }
    if (payroll_component_is_regular_pay($row) || (int) ($row['prorate_worked_days'] ?? 0) === 1) {
        return round($amount * $factor, 2);
    }

    return $amount;
}

/**
 * Is the component in force for the run's period? Effective dates must COVER
 * the period end (open-ended when NULL). $refDate '' = always in force.
 */
function payroll_component_in_force(array $row, string $refDate): bool
{
    if ($refDate === '') {
        return true;
    }
    $from = trim((string) ($row['effective_from'] ?? ''));
    $to = trim((string) ($row['effective_to'] ?? ''));
    if ($from !== '' && $refDate < $from) {
        return false;
    }
    if ($to !== '' && $refDate > $to) {
        return false;
    }
    return true;
}

/**
 * Component SUGGESTIONS for one employee: the assignment (or master default)
 * produces a suggested amount only — payroll preparation may accept, change,
 * zero or remove it per period. Returns rows of
 * ['component' => master row, 'assignment' => ?row, 'amount' => suggestion,
 *  'taxable' => bool] ordered by sort order. $refDate filters master AND
 * assignment effective-date ranges (pass the run period end, '' = no filter).
 */
function payroll_employee_component_lines(array $employee, string $refDate = ''): array
{
    $stmt = db()->prepare("SELECT c.*, pec.id AS assignment_id, pec.amount AS override_amount,
            pec.percentage AS override_percentage, pec.taxable_override, pec.active AS assignment_active,
            pec.effective_from AS a_from, pec.effective_to AS a_to, pec.remarks AS assignment_remarks
        FROM payroll_components c
        LEFT JOIN payroll_employee_components pec
               ON pec.component_id = c.id AND pec.payroll_employee_id = :pe
        WHERE c.company_id = :cid AND c.active = 1
        ORDER BY c.sort_order ASC, c.code ASC");
    $stmt->execute(['pe' => (int) $employee['id'], 'cid' => (int) $employee['company_id']]);
    $lines = [];
    foreach ($stmt->fetchAll() as $component) {
        if (!payroll_component_in_force($component, $refDate)) {
            continue;
        }
        $hasAssignment = $component['assignment_id'] !== null;
        if ($hasAssignment) {
            if ((int) ($component['assignment_active'] ?? 1) !== 1) {
                continue; // assignment switched off for this employee
            }
            if (!payroll_component_in_force(['effective_from' => $component['a_from'], 'effective_to' => $component['a_to']], $refDate)) {
                continue;
            }
        }
        $calcType = (string) $component['calc_type'];
        // Overtime / service-charge amounts come from their own workflows, and
        // pure-manual components have no suggestion — they enter per period.
        if (in_array($calcType, ['overtime_hours', 'service_charge'], true)) {
            continue;
        }
        $percent = $hasAssignment && $component['override_percentage'] !== null
            ? (float) $component['override_percentage']
            : (float) ($component['percentage'] ?? 0);
        if ($calcType === 'percent_basic' && $percent <= 0) {
            $percent = (float) $component['default_value']; // legacy: % stored in default_value
        }
        $amount = $hasAssignment && $component['override_amount'] !== null && (float) $component['override_amount'] != 0.0
            ? (float) $component['override_amount']
            : ($calcType === 'percent_basic'
                ? round((float) $employee['basic_salary'] * $percent / 100, 2)
                : (float) $component['default_value']);
        if (!$hasAssignment && (float) $component['default_value'] == 0.0 && !($calcType === 'percent_basic' && $percent > 0)) {
            continue; // no default and no assignment -> not part of this employee's pay
        }
        if ($amount == 0.0) {
            continue; // zero suggestion: enters only via an explicit period entry
        }
        $taxable = $component['taxable_override'] !== null
            ? (int) $component['taxable_override'] === 1
            : (int) $component['taxable'] === 1;
        $lines[] = ['component' => $component, 'assignment_id' => $component['assignment_id'], 'amount' => $amount, 'taxable' => $taxable];
    }
    return $lines;
}

/** Stored per-run component lines (the ACTUAL approved amounts + snapshots). */
function payroll_run_component_rows(int $runId, int $employeeId = 0): array
{
    $sql = 'SELECT * FROM payroll_run_components WHERE run_id = :run'
        . ($employeeId > 0 ? ' AND payroll_employee_id = :pe' : '')
        . ' ORDER BY payroll_employee_id ASC, component_code ASC';
    $stmt = db()->prepare($sql);
    $params = ['run' => $runId];
    if ($employeeId > 0) {
        $params['pe'] = $employeeId;
    }
    $stmt->execute($params);
    return $stmt->fetchAll();
}

/**
 * Sync one employee's payroll_run_components rows with the current suggestions
 * and return the effective rows for calculation. Rules:
 * - a row the preparer touched (override_reason / updated_by) keeps its ACTUAL
 *   amount; only its suggestion refreshes;
 * - one-time / overtime / service-charge rows are never regenerated here;
 * - untouched standard rows follow the suggestion; stale ones are removed.
 * The snapshot columns (identity + ledger mapping) refresh while the run is
 * still editable; they freeze naturally once the run is approved/posted
 * because calculation is no longer allowed.
 */
function payroll_sync_run_components(array $run, array $employee, array $componentLines): array
{
    $runId = (int) ($run['id'] ?? 0);
    if ($runId <= 0 || !table_exists('payroll_run_components')) {
        // No persisted run context (e.g. ad-hoc preview): map suggestions only.
        return array_map(static fn (array $line): array => payroll_component_snapshot_row($line['component'], [
            'suggested_amount' => $line['amount'],
            'amount' => $line['amount'],
            'taxable' => $line['taxable'],
            'source' => 'standard',
        ]), $componentLines);
    }
    $employeeId = (int) $employee['id'];
    $existing = [];
    foreach (payroll_run_component_rows($runId, $employeeId) as $row) {
        $existing[(string) $row['component_code']] = $row;
    }

    $pdo = db();
    $upsert = $pdo->prepare('INSERT INTO payroll_run_components (
            run_id, payroll_employee_id, component_id, component_code, component_name, category,
            posting_behaviour, taxable, tax_projection_method, include_in_gross, include_in_net, calc_method,
            prorate_worked_days,
            debit_ledger_id, credit_ledger_id, employer_expense_ledger_id, contribution_payable_ledger_id,
            suggested_amount, amount, source
        ) VALUES (
            :run_id, :pe, :component_id, :code, :name, :category,
            :behaviour, :taxable, :projection, :in_gross, :in_net, :calc_method,
            :prorate,
            :dr, :cr, :er_exp, :er_pay,
            :suggested, :amount, :source
        ) ON DUPLICATE KEY UPDATE
            component_id = VALUES(component_id), component_name = VALUES(component_name),
            category = VALUES(category), posting_behaviour = VALUES(posting_behaviour),
            taxable = VALUES(taxable), tax_projection_method = VALUES(tax_projection_method),
            include_in_gross = VALUES(include_in_gross),
            include_in_net = VALUES(include_in_net), calc_method = VALUES(calc_method),
            prorate_worked_days = VALUES(prorate_worked_days),
            debit_ledger_id = VALUES(debit_ledger_id), credit_ledger_id = VALUES(credit_ledger_id),
            employer_expense_ledger_id = VALUES(employer_expense_ledger_id),
            contribution_payable_ledger_id = VALUES(contribution_payable_ledger_id),
            suggested_amount = VALUES(suggested_amount), amount = VALUES(amount)');

    $seenCodes = [];
    foreach ($componentLines as $line) {
        $component = $line['component'];
        $code = (string) $component['code'];
        $seenCodes[] = $code;
        $existingRow = $existing[$code] ?? null;
        $isTouched = $existingRow !== null
            && ((string) ($existingRow['override_reason'] ?? '') !== '' || (int) ($existingRow['updated_by'] ?? 0) > 0);
        $amount = $isTouched ? (float) $existingRow['amount'] : (float) $line['amount'];
        $upsert->execute([
            'run_id' => $runId, 'pe' => $employeeId,
            'component_id' => (int) $component['id'],
            'code' => $code, 'name' => (string) $component['name'],
            'category' => (string) $component['category'],
            'behaviour' => payroll_component_behaviour($component),
            'prorate' => (int) ($component['prorate_worked_days'] ?? 0) === 1 ? 1 : 0,
            'taxable' => $line['taxable'] ? 1 : 0,
            'projection' => payroll_tax_treatment($component),
            'in_gross' => (int) ($component['include_in_gross'] ?? 1),
            'in_net' => (int) ($component['include_in_net'] ?? 1),
            'calc_method' => (string) $component['calc_type'],
            'dr' => (int) ($component['debit_ledger_id'] ?? 0) ?: null,
            'cr' => (int) ($component['credit_ledger_id'] ?? 0) ?: null,
            'er_exp' => (int) ($component['employer_expense_ledger_id'] ?? 0) ?: null,
            'er_pay' => (int) ($component['contribution_payable_ledger_id'] ?? 0) ?: null,
            'suggested' => (float) $line['amount'],
            'amount' => $amount,
            'source' => 'standard',
        ]);
    }

    // Remove standard rows whose component is no longer suggested and which the
    // preparer never touched (touched rows and workflow rows stay).
    foreach ($existing as $code => $row) {
        if ((string) $row['source'] !== 'standard' || in_array($code, $seenCodes, true)) {
            continue;
        }
        $isTouched = (string) ($row['override_reason'] ?? '') !== '' || (int) ($row['updated_by'] ?? 0) > 0;
        if (!$isTouched) {
            $pdo->prepare('DELETE FROM payroll_run_components WHERE id = :id')->execute(['id' => (int) $row['id']]);
        }
    }

    return payroll_run_component_rows($runId, $employeeId);
}

/** Normalize a master component + values into the run-component row shape. */
function payroll_component_snapshot_row(array $component, array $values): array
{
    return [
        'component_id' => (int) ($component['id'] ?? 0),
        'component_code' => (string) ($component['code'] ?? ''),
        'component_name' => (string) ($component['name'] ?? ''),
        'category' => (string) ($component['category'] ?? 'allowance'),
        'posting_behaviour' => payroll_component_behaviour($component),
        'taxable' => !empty($values['taxable']) ? 1 : 0,
        'tax_projection_method' => payroll_tax_treatment($component),
        'include_in_gross' => (int) ($component['include_in_gross'] ?? 1),
        'include_in_net' => (int) ($component['include_in_net'] ?? 1),
        'calc_method' => (string) ($component['calc_type'] ?? 'manual'),
        // Snapshotted like taxable and the ledgers: a line recalculated later
        // must pro-rate the way this component was set when the run was made.
        'prorate_worked_days' => (int) ($component['prorate_worked_days'] ?? 0) === 1 ? 1 : 0,
        'debit_ledger_id' => (int) ($component['debit_ledger_id'] ?? 0) ?: null,
        'credit_ledger_id' => (int) ($component['credit_ledger_id'] ?? 0) ?: null,
        'employer_expense_ledger_id' => (int) ($component['employer_expense_ledger_id'] ?? 0) ?: null,
        'contribution_payable_ledger_id' => (int) ($component['contribution_payable_ledger_id'] ?? 0) ?: null,
        'suggested_amount' => $values['suggested_amount'] ?? null,
        'amount' => (float) ($values['amount'] ?? 0),
        'override_reason' => (string) ($values['override_reason'] ?? '') ?: null,
        'source' => (string) ($values['source'] ?? 'standard'),
    ];
}

/**
 * Tax already withheld for this employee in EARLIER posted/paid runs of the FY.
 * The period bound is a no-op during normal forward processing (later periods
 * are not posted yet), but it is essential once a mid-year run is reopened for
 * correction and recalculated while later runs remain posted: without it, those
 * later runs' tax would pollute this run's year-to-date base and silently
 * under-withhold (or zero) the corrected period's TDS.
 */
function payroll_tax_withheld_ytd(int $employeeId, int $fiscalYearId, int $excludeRunId = 0, int $beforePeriodNo = 13, string $sameMonth = ''): float
{
    $before = payroll_before_sql($sameMonth);
    $stmt = db()->prepare("SELECT COALESCE(SUM(l.tax_month), 0)
        FROM payroll_run_lines l INNER JOIN payroll_runs r ON r.id = l.run_id
        WHERE l.payroll_employee_id = :pe AND r.fiscal_year_id = :fy
          AND r.status IN ('approved', 'posted', 'paid') AND r.id <> :run
          AND $before");
    $stmt->execute(['pe' => $employeeId, 'fy' => $fiscalYearId, 'run' => $excludeRunId, 'period' => $beforePeriodNo]
        + (str_contains($before, ':same_period') ? ['same_period' => $beforePeriodNo] : []));
    return (float) $stmt->fetchColumn();
}

/**
 * Social Security Tax withheld so far this fiscal year, from approved runs of
 * EARLIER periods. Its own head, its own running balance - see the SST split in
 * payroll_calculate_line().
 */
function payroll_sst_withheld_ytd(int $employeeId, int $fiscalYearId, int $excludeRunId = 0, int $beforePeriodNo = 13, string $sameMonth = ''): float
{
    $before = payroll_before_sql($sameMonth);
    $stmt = db()->prepare("SELECT COALESCE(SUM(l.sst_month), 0)
        FROM payroll_run_lines l INNER JOIN payroll_runs r ON r.id = l.run_id
        WHERE l.payroll_employee_id = :pe AND r.fiscal_year_id = :fy
          AND r.status IN ('approved', 'posted', 'paid') AND r.id <> :run
          AND $before");
    $stmt->execute(['pe' => $employeeId, 'fy' => $fiscalYearId, 'run' => $excludeRunId, 'period' => $beforePeriodNo]
        + (str_contains($before, ':same_period') ? ['same_period' => $beforePeriodNo] : []));

    return (float) $stmt->fetchColumn();
}

/**
 * Calculate one employee's line for a run. Returns the values plus the full
 * trace; does not write anything.
 */
/**
 * Nepali (Bikram Sambat) month name for a payroll period. The fiscal year starts
 * in Shrawan, so period 1 = Shrawan … period 12 = Ashadh.
 */
function payroll_bs_month_name(int $periodNo): string
{
    $months = [
        1 => 'Shrawan', 2 => 'Bhadra', 3 => 'Ashwin', 4 => 'Kartik', 5 => 'Mangsir', 6 => 'Poush',
        7 => 'Magh', 8 => 'Falgun', 9 => 'Chaitra', 10 => 'Baisakh', 11 => 'Jestha', 12 => 'Ashadh',
    ];
    return $months[max(1, min(12, $periodNo))] ?? ('Month ' . $periodNo);
}

/**
 * The date a run's accrual voucher should post on.
 *
 * Priority: the explicit custom voucher_date, else the pay date, else today.
 * The salary EXPENSE is earned in the run's own fiscal year, but a last-period
 * run (Ashadh) is usually paid a few days into the NEXT year — so a raw pay
 * date can fall outside the run's fiscal year and the posting engine rightly
 * refuses it ("no fiscal year covers this date"), which is exactly why the
 * accrual silently failed to post. We therefore clamp the resolved date into
 * the run's fiscal-year range so the accrual always lands in the period it was
 * earned. (The cash PAYMENT voucher keeps its true pay date and may fall in the
 * next year — that is correct; only the accrual is anchored to its own year.)
 */
function payroll_run_voucher_date(array $run): string
{
    $date = trim((string) ($run['voucher_date'] ?? ''));
    if ($date === '') {
        $date = trim((string) ($run['pay_date'] ?? ''));
    }
    if ($date === '') {
        $date = date('Y-m-d');
    }
    $fyId = (int) ($run['fiscal_year_id'] ?? 0);
    if ($fyId > 0 && function_exists('fiscal_year_by_id')) {
        $fy = fiscal_year_by_id($fyId);
        if ($fy) {
            $start = (string) ($fy['start_date'] ?? '');
            $end = (string) ($fy['end_date'] ?? '');
            if ($start !== '' && $date < $start) {
                $date = $start;
            }
            if ($end !== '' && $date > $end) {
                $date = $end;
            }
        }
    }
    return $date;
}

/**
 * Calendar date range for a run's period: the fiscal-year start plus the period
 * offset (period 1 = FY start month, etc.). Used to count leave inside the run.
 * Returns ['', ''] when the fiscal year is unknown.
 */
function payroll_period_range(int $fiscalYearId, int $periodNo): array
{
    static $starts = [];
    if (!array_key_exists($fiscalYearId, $starts)) {
        $stmt = db()->prepare('SELECT start_date FROM fiscal_years WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $fiscalYearId]);
        $starts[$fiscalYearId] = (string) ($stmt->fetchColumn() ?: '');
    }
    $start = $starts[$fiscalYearId];
    if ($start === '') {
        return ['', ''];
    }
    $periodNo = max(1, min(12, $periodNo));
    $periodStart = date('Y-m-d', strtotime($start . ' +' . ($periodNo - 1) . ' months'));
    $periodEnd = date('Y-m-d', strtotime($start . ' +' . $periodNo . ' months -1 day'));
    return [$periodStart, $periodEnd];
}

/**
 * The dates one run covers. A run created since Nepali month dates were added
 * carries its own; an older one keeps the dates it was calculated with, so a
 * finished payroll never changes under anybody.
 */
function payroll_run_range(array $run): array
{
    if (!empty($run['period_start']) && !empty($run['period_end'])) {
        return [(string) $run['period_start'], (string) $run['period_end']];
    }

    return payroll_period_range((int) ($run['fiscal_year_id'] ?? 0), (int) ($run['period_no'] ?? 1));
}

/** The real Nepali month of a period, or null for a fiscal year that does not begin at Shrawan. */
function payroll_nepali_month(int $fiscalYearId, int $periodNo): ?array
{
    static $months = [];
    $periodNo = max(1, min(12, $periodNo));
    if (array_key_exists($fiscalYearId . ':' . $periodNo, $months)) {
        return $months[$fiscalYearId . ':' . $periodNo];
    }
    $year = fiscal_year_by_id($fiscalYearId);
    $bs = $year ? ad_to_bs((string) $year['start_date']) : null;
    $shrawan = $bs ? (string) bs_to_ad($bs[0], 4, 1) : '';
    if ($shrawan === '' || abs(strtotime($shrawan) - strtotime((string) $year['start_date'])) > 5 * 86400) {
        return $months[$fiscalYearId . ':' . $periodNo] = null;
    }
    $month = 3 + $periodNo;
    [$start, $end] = attendance_bs_month_dates($bs[0] + ($month > 12 ? 1 : 0), $month > 12 ? $month - 12 : $month);

    return $months[$fiscalYearId . ':' . $periodNo] = [$periodNo === 1 ? (string) $year['start_date'] : $start, $periodNo === 12 ? (string) $year['end_date'] : $end];
}

/**
 * The dates for a NEW run: the real Nepali month (1 Poush to the end of Poush),
 * which is not the same as counting English months from the fiscal year's start.
 * A fiscal year that does not begin at Shrawan keeps the old counting.
 *
 * Next to an older run that was counted the old way, the new one starts the day
 * after that run ended (or stops the day before it began): no day of leave or
 * overtime may fall in two salaries, or in none.
 */
function payroll_new_run_dates(int $companyId, int $fiscalYearId, int $periodNo): array
{
    $periodNo = max(1, min(12, $periodNo));
    $month = payroll_nepali_month($fiscalYearId, $periodNo);
    if ($month === null) {
        return payroll_period_range($fiscalYearId, $periodNo);
    }
    [$start, $end] = $month;
    $near = db()->prepare("SELECT * FROM payroll_runs WHERE company_id = ? AND fiscal_year_id = ? AND period_no IN (?, ?) AND status <> 'cancelled'");
    $near->execute([$companyId, $fiscalYearId, $periodNo - 1, $periodNo + 1]);
    $newStart = $start;
    $newEnd = $end;
    foreach ($near->fetchAll(PDO::FETCH_ASSOC) as $run) {
        [$runStart, $runEnd] = payroll_run_range($run);
        if ((int) $run['period_no'] < $periodNo) {
            $newStart = date('Y-m-d', strtotime($runEnd . ' +1 day'));
        } else {
            $newEnd = date('Y-m-d', strtotime($runStart . ' -1 day'));
        }
    }

    return $newStart <= $newEnd ? [$newStart, $newEnd] : [$start, $end];
}

/**
 * The worked days and overtime hours typed for one employee on one run, if any.
 * Empty when nothing has been entered, which is what makes the whole feature
 * inert until somebody uses it.
 */
function payroll_run_inputs_for(int $runId, int $employeeId): array
{
    if ($runId <= 0 || $employeeId <= 0 || !table_exists('payroll_run_inputs')) {
        return [];
    }
    $stmt = db()->prepare('SELECT worked_days, overtime_hours FROM payroll_run_inputs WHERE run_id = :run AND payroll_employee_id = :pe LIMIT 1');
    $stmt->execute(['run' => $runId, 'pe' => $employeeId]);

    return $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
}

/**
 * Taxable remuneration of ONE month, from a stored payroll line.
 *
 * assessable_annual is an estimate for the whole year: it carries other
 * months' overtime and one-time payments, so a twelfth of it is not this
 * month's income and can come out above gross. That twelfth is only the
 * fallback for lines calculated before the month's own figure was stored.
 */
function payroll_line_taxable_month(array $line): float
{
    $month = round((float) ($line['assessable_month'] ?? 0), 2);
    if ($month != 0.0 || round((float) ($line['gross'] ?? 0), 2) == 0.0) {
        return $month;
    }

    return round((float) ($line['assessable_annual'] ?? 0) / 12, 2);
}

function payroll_calculate_line(array $employee, array $run, array $taxVersion, array $adjustments = [], ?array $runComponents = null, array $inputs = []): array
{
    // An extra or part-salary run pays the typed amount and nothing else: no
    // basic, no standing components, no attendance, no advance recovery.
    $kind = payroll_run_kind($run);
    // The salary of THIS month: dated changes decide it, split by days when one
    // starts inside the month. Percent allowances and retirement follow it.
    $monthSalary = payroll_run_basic($employee, $run);
    $employee['basic_salary'] = $monthSalary['basic'];
    $masterBasic = round((float) $employee['basic_salary'], 2);
    $partPaid = 0.0;
    if ($kind !== 'regular') {
        $employee['basic_salary'] = 0;
        $runComponents = [];
        $inputs = [];
        if ($kind === 'part') {
            $partPaid = max(0.0, round((float) ($adjustments['earning'] ?? 0), 2));
            $adjustments = ['remark' => $adjustments['remark'] ?? ''];
        }
    }
    $basic = round((float) $employee['basic_salary'], 2);
    $originalBasic = $basic;

    // Unpaid-leave salary cut: reduce basic by (basic / working-days) * approved
    // unpaid-leave days falling in this run's period. Reducing basic makes gross,
    // tax and net all drop like a real absence and keeps the accrual balanced
    // (it posts off gross). Driven by payroll_settings + leave_types.deduct_salary.
    $unpaidLeaveDays = 0.0;
    $unpaidLeaveDeduction = 0.0;
    $payrollSettings = payroll_settings((int) $run['company_id']);
    if ($kind === 'regular' && (int) ($payrollSettings['deduct_unpaid_leave'] ?? 1) === 1
        && (int) ($employee['user_id'] ?? 0) > 0
        && table_exists('leave_requests') && table_exists('leave_types')
        && column_exists('leave_types', 'deduct_salary')) {
        [$periodStart, $periodEnd] = payroll_run_range($run);
        if ($periodStart !== '' && $periodEnd !== '') {
            $leaveStmt = db()->prepare("SELECT COALESCE(SUM(DATEDIFF(LEAST(lr.end_date, :pend), GREATEST(lr.start_date, :pstart)) + 1), 0)
                FROM leave_requests lr INNER JOIN leave_types lt ON lt.id = lr.leave_type_id
                WHERE lr.company_id = :cid AND lr.staff_user_id = :uid AND lr.status = 'approved' AND lt.deduct_salary = 1
                  AND lr.start_date <= :pend2 AND lr.end_date >= :pstart2");
            $leaveStmt->execute([
                'cid' => (int) $run['company_id'], 'uid' => (int) $employee['user_id'],
                'pend' => $periodEnd, 'pstart' => $periodStart, 'pend2' => $periodEnd, 'pstart2' => $periodStart,
            ]);
            $unpaidLeaveDays = max(0.0, (float) $leaveStmt->fetchColumn());
            if ($unpaidLeaveDays > 0) {
                $workingDays = max(1.0, (float) ($payrollSettings['standard_working_days'] ?? 30));
                $unpaidLeaveDeduction = min($originalBasic, round($originalBasic / $workingDays * $unpaidLeaveDays, 2));
                $basic = round($originalBasic - $unpaidLeaveDeduction, 2);
            }
        }
    }

    // Worked days DRIVE regular pay. Type 18 of 30 and basic, every standing
    // allowance and therefore gross are all paid for 18 days - which is the only
    // reading of the box that a payroll clerk expects. An EMPTY box still means
    // "not recorded" and changes nothing, so a run nobody has typed days on is
    // paid in full exactly as before.
    //
    // What it deliberately does NOT touch: overtime, service charge and one-time
    // additions (earned by what actually happened this month, not by attendance),
    // deductions, and anything kept out of gross. payroll_component_is_regular_pay()
    // is the single place that decides which side a component falls on, and the
    // salary sheet groups its columns by the same answer.
    $periodDays = max(1.0, (float) ($payrollSettings['standard_working_days'] ?? 30));
    $workedDays = isset($inputs['worked_days']) && $inputs['worked_days'] !== null && $inputs['worked_days'] !== ''
        ? max(0.0, min($periodDays, round((float) $inputs['worked_days'], 2)))
        : null;
    $prorateFactor = ($workedDays !== null && $periodDays > 0) ? min(1.0, $workedDays / $periodDays) : 1.0;

    if ($workedDays !== null && $prorateFactor < 1.0) {
        // Pro-rating basic and ALSO deducting unpaid leave would cut the same
        // absence twice - both measure days not worked. The days typed win, and
        // the leave cut is released rather than compounded on top of them.
        $basic = round($originalBasic * $prorateFactor, 2);
        $unpaidLeaveDeduction = round($originalBasic - $basic, 2);
    }

    // Overtime hours typed for this run replace whatever weekly attendance worked
    // out for the same employee: two sources for one set of hours is how people
    // get paid twice for one evening.
    //
    // The rate is basic over working days over hours per day, times the overtime
    // multiplier - 18,000 / 30 / 8 x 1.5 = 112.50 an hour at the default
    // settings - computed from the CONTRACT basic, which is the same figure as
    // the pro-rated basic divided by the days actually worked and cannot divide
    // by zero when nobody turned up.
    $typedOtHours = isset($inputs['overtime_hours']) && $inputs['overtime_hours'] !== null && $inputs['overtime_hours'] !== ''
        ? max(0.0, round((float) $inputs['overtime_hours'], 2))
        : null;
    $otRate = $typedOtHours !== null ? payroll_ot_sheet_rate($originalBasic, $employee, $payrollSettings) : 0.0;
    $typedOtAmount = $typedOtHours !== null ? round($typedOtHours * $otRate, 2) : 0.0;

    // The ACTUAL component amounts for this line. A persisted run keeps them in
    // payroll_run_components (suggestions synced, period overrides preserved);
    // an ad-hoc calculation (run id 0) falls back to pure suggestions.
    if ($runComponents === null) {
        [, $periodEndRef] = payroll_run_range($run);
        $refDate = $periodEndRef !== '' ? $periodEndRef : trim((string) ($run['pay_date'] ?? ''));
        $suggestions = payroll_employee_component_lines($employee, $refDate);
        $runComponents = payroll_sync_run_components($run, $employee, $suggestions);
    }

    // Per-period manual adjustments entered on THIS run's salary sheet. The extra
    // earning is taxable remuneration (into gross + assessable income); the extra
    // deduction is a post-tax employee deduction, like "other deductions".
    $adjEarning = max(0.0, round((float) ($adjustments['earning'] ?? 0), 2));
    $adjDeduction = max(0.0, round((float) ($adjustments['deduction'] ?? 0), 2));
    $adjRemark = trim((string) ($adjustments['remark'] ?? ''));

    $allowances = 0.0;
    $overtime = 0.0;
    $benefits = 0.0;
    $regularEarnings = 0.0;  // standing components: the ones worked days pro-rate
    $variableEarnings = 0.0; // service charge / one-time: earned this period only
    $otherDeduction = 0.0;
    $reimbursementNet = 0.0;        // paid with salary but kept out of gross
    $componentEmployerContrib = 0.0; // employer cost only — never employee pay
    $taxableMonthly = $basic; // basic salary is always assessable
    $regularTaxable = $basic;   // predictable recurring income (projectable)
    $irregularTaxable = 0.0;    // earned-only income: OT, service charge, one-time
    // A pro-rated basic on a payslip with no explanation reads as an underpayment,
    // so the label carries the days it was paid for wherever they were typed.
    $basicLabel = ($workedDays !== null && $prorateFactor < 1.0)
        ? 'Basic Salary (' . rtrim(rtrim(number_format($workedDays, 2, '.', ''), '0'), '.')
            . ' of ' . rtrim(rtrim(number_format($periodDays, 2, '.', ''), '0'), '.') . ' days)'
        : 'Basic Salary';
    $salarySplit = $kind === 'regular' ? $monthSalary['split'] : [];
    $splitText = static fn (array $part): string => $part['days'] . ($part['days'] === 1 ? ' day' : ' days') . ' at ' . number_format($part['basic'], 2);
    if ($salarySplit !== [] && $basic === $originalBasic) {
        // Each rate on its own line, so the payslip shows how the month adds up.
        $traceComponents = array_map(static fn (array $part): array => ['label' => 'Basic Salary (' . $splitText($part) . ')', 'category' => 'basic', 'amount' => $part['amount'], 'taxable' => true, 'projection' => 'regular'], $salarySplit);
    } else {
        $traceComponents = [['label' => $basicLabel . ($salarySplit !== [] ? ', ' . implode(' and ', array_map($splitText, $salarySplit)) : ''), 'category' => 'basic', 'amount' => $basic, 'taxable' => true, 'projection' => 'regular']];
    }

    foreach ($runComponents as $row) {
        // Typed hours are the whole overtime answer for this employee, so the
        // attendance-derived row is dropped rather than added to.
        if ($typedOtHours !== null && (string) ($row['source'] ?? '') === 'overtime') {
            continue;
        }
        // The amount as PAID, which is the configured amount cut down to the days
        // actually worked where that applies. The salary sheet asks the very same
        // function for the very same figure, so the column shows what gross was
        // built from rather than the untouched setting.
        $amount = payroll_component_effective_amount($row, $workedDays, $periodDays);
        $isRegularPay = payroll_component_is_regular_pay($row);
        $category = (string) ($row['category'] ?? 'allowance');
        $behaviour = (string) ($row['posting_behaviour'] ?? 'category_default');
        $rowTaxable = (int) ($row['taxable'] ?? 1) === 1;
        $inGross = (int) ($row['include_in_gross'] ?? 1) === 1;
        $inNet = (int) ($row['include_in_net'] ?? 1) === 1;
        $isDeductionFamily = in_array($behaviour, ['deduction_liability', 'advance_recovery'], true)
            || in_array($category, ['deduction', 'tax', 'advance_recovery'], true);
        $rowTreatment = in_array((string) ($row['source'] ?? ''), ['overtime', 'service_charge', 'one_time'], true)
            ? 'actual_only' // workflow amounts and one-time additions are earned-only by nature
            : payroll_tax_treatment($row);

        if ($amount != 0.0 && $behaviour !== 'non_posting' && $category !== 'info') {
            if ($behaviour === 'employer_contribution') {
                $componentEmployerContrib += $amount;
            } elseif ($isDeductionFamily) {
                if ($inNet) {
                    $otherDeduction += $amount;
                }
            } elseif ($category === 'overtime') {
                $overtime += $amount;
            } elseif (!$inGross) {
                if ($inNet) {
                    $reimbursementNet += $amount; // e.g. expense reimbursement
                }
            } elseif ($category === 'benefit' || $category === 'reimbursement') {
                $benefits += $amount;
                if ($isRegularPay) {
                    $regularEarnings += $amount;
                } else {
                    $variableEarnings += $amount;
                }
            } else {
                $allowances += $amount;
                if ($isRegularPay) {
                    $regularEarnings += $amount;
                } else {
                    $variableEarnings += $amount;
                }
            }
            if ($rowTaxable && !$isDeductionFamily && $behaviour !== 'employer_contribution') {
                $taxableMonthly += $amount;
                if (in_array($rowTreatment, ['actual_only', 'manual'], true)) {
                    $irregularTaxable += $amount;
                } else {
                    $regularTaxable += $amount;
                }
            }
        }
        $traceComponents[] = [
            'label' => (string) ($row['component_name'] ?? ''),
            'code' => (string) ($row['component_code'] ?? ''),
            'category' => $category,
            'amount' => $amount,
            'suggested' => isset($row['suggested_amount']) && $row['suggested_amount'] !== null ? (float) $row['suggested_amount'] : null,
            'taxable' => $rowTaxable,
            'source' => (string) ($row['source'] ?? 'standard'),
            'override_reason' => (string) ($row['override_reason'] ?? ''),
            'behaviour' => $behaviour,
            'projection' => $rowTaxable ? $rowTreatment : 'non-taxable',
        ];
    }

    // A manual sheet adjustment is one-time income: assessable but NEVER
    // projected into future months.
    $taxableMonthly += $adjEarning;
    $irregularTaxable += $adjEarning;

    // Overtime is earned, never predictable, so it is assessable in the month it
    // happened and never projected into future months.
    if ($typedOtAmount > 0) {
        $overtime += $typedOtAmount;
        $taxableMonthly += $typedOtAmount;
        $irregularTaxable += $typedOtAmount;
        $traceComponents[] = [
            'label' => 'Overtime (' . number_format((float) $typedOtHours, 2) . ' h x ' . number_format($otRate, 4) . ')',
            'code' => 'OT_HOURS',
            'category' => 'overtime',
            'amount' => $typedOtAmount,
            'suggested' => null,
            'taxable' => true,
            'source' => 'overtime_hours',
            'override_reason' => 'Hours entered on the payroll sheet',
            'behaviour' => 'earning_expense',
            'projection' => 'actual_only',
        ];
    }
    // Two halves, and gross is their sum. Regular pay is what recurs every month
    // and what worked days pro-rate; the earned half is what this period alone
    // produced - overtime, service charge, one-time additions. The salary sheet
    // prints both subtotals, so a reader can see gross foot rather than trust it.
    $regularPay = round($basic + $regularEarnings, 2);
    $earnedPay = round($overtime + $variableEarnings + $adjEarning, 2);
    $gross = round($regularPay + $earnedPay, 2);

    // Retirement contributions (monthly, % of basic per employee profile).
    $retEmployeeMonth = round($basic * (float) $employee['retirement_employee_rate'] / 100, 2);
    $retEmployerMonth = round($basic * (float) $employee['retirement_employer_rate'] / 100, 2);

    // ------------------------------------------------------------------
    // PROJECTED annual tax (v2). NOT "current month x 12": the estimate is
    //   actual assessable income earned so far this fiscal year
    //   + this period's actual assessable income
    //   + predictable REGULAR income for the remaining employment periods
    //   + approved prior-employment income / opening adjustments
    //   + approved manual projections.
    // Irregular income (overtime, service charge, one-time payments) counts
    // only when earned. Employer retirement contribution stays assessable
    // under Nepali practice.
    // ------------------------------------------------------------------
    $periodNo = max(1, min(12, (int) $run['period_no']));
    [$startPeriod, $endPeriod, $employmentStartUsed, $employmentEndUsed] = payroll_employment_span($employee, $run);
    $warnings = [];
    if ($periodNo < $startPeriod) {
        $warnings[] = 'Run period is before the joining date (' . $employmentStartUsed . ') - check the roster.';
        $startPeriod = $periodNo;
    }
    if ($periodNo > $endPeriod) {
        $warnings[] = 'Run period is after the employment end (' . $employmentEndUsed . ') - check the roster.';
        $endPeriod = $periodNo;
    }
    // The divisor INCLUDES the current period and is never zero: the final
    // employment month divides by 1 and settles the whole balance.
    $remainingPeriods = max(1, $endPeriod - $periodNo + 1);

    // Pay already approved in this same month counts too. A salary run looks at
    // the month's extra payments; an extra payment looks at everything, and when
    // the month's salary is not approved yet it still expects that salary.
    $sameMonth = $kind === 'regular' ? 'extra' : 'all';
    $projectAfter = $periodNo;
    $projectEmployee = $employee;
    if ($kind !== 'regular') {
        $projectEmployee['basic_salary'] = $masterBasic;
        if (!str_contains(implode(' ', $warnings), 'after the employment end') && !payroll_salary_approved((int) $employee['id'], (int) $run['fiscal_year_id'], $periodNo)) {
            $projectAfter = $periodNo - 1;
        }
    }

    [$actualRegularToDate, $actualIrregularToDate, $retEmpToDate, $retErToDate] =
        payroll_actuals_to_date((int) $employee['id'], (int) $run['fiscal_year_id'], (int) ($run['id'] ?? 0), $periodNo, $sameMonth);
    [$projectedFutureRegular, $retEmpFuture, $retErFuture, $projectionPerPeriod] =
        payroll_projected_future_regular($projectEmployee, $run, $projectAfter, $endPeriod);
    [$manualProjected, $manualProjectionDetail] =
        payroll_manual_projected_income((int) $employee['id'], (int) $run['fiscal_year_id'], $periodNo, $endPeriod);
    $taxProfile = payroll_tax_profile((int) $employee['id'], (int) $run['fiscal_year_id']);
    $priorEmploymentIncome = round((float) ($taxProfile['prior_employment_income'] ?? 0)
        + (float) ($taxProfile['opening_income_adjustment'] ?? 0), 2);
    $priorEmployerTax = round((float) ($taxProfile['prior_tax_withheld'] ?? 0)
        + (float) ($taxProfile['opening_tax_adjustment'] ?? 0), 2);

    $currentAssessable = round($taxableMonthly + $retEmployerMonth, 2);
    $assessableAnnual = round(
        $actualRegularToDate + $actualIrregularToDate
        + $currentAssessable
        + $projectedFutureRegular + $manualProjected
        + $priorEmploymentIncome,
        2
    );

    // Eligible retirement deduction: actual contributions to date + current +
    // projected future, capped by the version's percent-of-assessable and cap.
    $retirementAnnualContribution = round(
        $retEmpToDate + $retErToDate
        + $retEmployeeMonth + $retEmployerMonth
        + $retEmpFuture + $retErFuture,
        2
    );
    $limitPct = round($assessableAnnual * (float) $taxVersion['retirement_limit_pct'] / 100, 2);
    $limitCap = (float) $taxVersion['retirement_limit_cap'];
    $retirementDeductionAnnual = (string) $employee['retirement_scheme'] === 'none'
        ? 0.0
        : min($retirementAnnualContribution, $limitPct, $limitCap);

    $taxableAnnual = max(0.0, round($assessableAnnual - $retirementDeductionAnnual, 2));

    $category = in_array((string) $employee['marital_status'], ['individual', 'couple'], true)
        ? (string) $employee['marital_status'] : 'individual';
    $slabs = payroll_tax_slabs((int) $taxVersion['id'], $category);
    $firstSlabExempt = (bool) $taxVersion['ssf_first_slab_exempt'] && (string) $employee['retirement_scheme'] === 'ssf';
    [$annualTax, $slabBreakdown] = payroll_slab_tax($taxableAnnual, $slabs, $firstSlabExempt);
    // Nepal splits the withholding: the FIRST slab (1%, or 0% under SSF) is
    // Social Security Tax — a separate revenue head from the remuneration tax
    // of the higher slabs. The monthly withholding keeps the same annual mix.
    $sstAnnual = round((float) ($slabBreakdown[0]['tax'] ?? 0), 2);

    // Remaining balance spread over the remaining EMPLOYMENT periods; the
    // final period takes the whole remainder. Excess withholding is surfaced,
    // never silently zeroed away.
    $taxYtdBefore = payroll_tax_withheld_ytd((int) $employee['id'], (int) $run['fiscal_year_id'], (int) ($run['id'] ?? 0), $periodNo, $sameMonth);
    $totalWithheldBefore = round($taxYtdBefore + $priorEmployerTax, 2);
    $remainingTax = round($annualTax - $totalWithheldBefore, 2);
    $rounding = (string) $taxVersion['rounding'];
    $systemTax = $remainingPeriods <= 1
        ? max(0.0, round($remainingTax, 2))
        : max(0.0, payroll_round($remainingTax / $remainingPeriods, $rounding));
    // The tax on extra pay is what that pay adds to the year's tax, taken now, so
    // the monthly tax on the salary stays as it was. When no salary is left to
    // come this year, the payment settles the whole balance.
    $sstOfExtra = null;
    if ($kind !== 'regular') {
        $settles = $kind === 'extra' && $projectedFutureRegular + $manualProjected <= 0;
        $remainingPeriods = $settles ? 1 : count($projectionPerPeriod) + 1;
        $withoutIncome = round($assessableAnnual - $currentAssessable, 2);
        $withoutRetirement = (string) $employee['retirement_scheme'] === 'none' ? 0.0
            : min($retirementAnnualContribution, round($withoutIncome * (float) $taxVersion['retirement_limit_pct'] / 100, 2), $limitCap);
        [$withoutTax, $withoutSlabs] = payroll_slab_tax(max(0.0, round($withoutIncome - $withoutRetirement, 2)), $slabs, $firstSlabExempt);
        $addedTax = $settles ? $remainingTax : min(payroll_round($annualTax - $withoutTax, $rounding), $remainingTax);
        $systemTax = $kind === 'part' ? 0.0 : max(0.0, round(min($addedTax, $gross), 2));
        if ($kind === 'extra' && $addedTax - $systemTax > 0.05) {
            $warnings[] = 'Tax of ' . number_format($addedTax - $systemTax, 2) . ' for the year is more than this payment and is still to be collected.';
        }
        $sstOfExtra = $settles ? null : payroll_round($sstAnnual - round((float) ($withoutSlabs[0]['tax'] ?? 0), 2), $rounding);
    }
    $excessTax = $kind === 'part' ? 0.0 : max(0.0, round(-$remainingTax, 2));
    // An approver may override the current period's tax (audited); the system
    // figure stays stored beside it.
    $taxOverride = array_key_exists('tax_override', $adjustments) && $adjustments['tax_override'] !== null && $adjustments['tax_override'] !== ''
        ? round((float) $adjustments['tax_override'], 2) : null;
    $taxMonth = $taxOverride !== null ? $taxOverride : $systemTax;

    // Advance/loan recovery: active loans, installment capped by balance.
    $advanceDeduction = 0.0;
    $loanPlan = [];
    foreach ($kind === 'regular' ? payroll_loans_to_recover((int) $employee['id'], $run) : [] as $loan) {
        $recover = min((float) $loan['monthly_installment'], (float) $loan['balance']);
        if ($recover <= 0) {
            continue;
        }
        $advanceDeduction += $recover;
        $loanPlan[] = ['loan_id' => (int) $loan['id'], 'title' => (string) $loan['title'], 'amount' => round($recover, 2), 'balance_before' => (float) $loan['balance']];
    }
    // Part salary paid early is the opposite of a recovery: an advance GIVEN. The
    // salary run of the month shows the same amount as a plus, so the two add up
    // to one normal salary.
    $advanceDeduction = round($advanceDeduction - $partPaid, 2);
    if ($partPaid > $masterBasic && $masterBasic > 0) {
        $warnings[] = 'More than one month of basic salary is paid early.';
    }

    // Social Security Tax is a revenue head of its OWN, posted to its own payable
    // ledger, so it is settled on its own remaining balance exactly the way the
    // total is: (annual SST - SST already withheld) / remaining periods. The old
    // line apportioned this month's total in the ANNUAL ratio instead, which
    // agrees only while every month withholds the same mix and drifts the moment
    // one does not - and the drift lands in a payable ledger, not in a rounding.
    $sstYtdBefore = payroll_sst_withheld_ytd((int) $employee['id'], (int) $run['fiscal_year_id'], (int) ($run['id'] ?? 0), $periodNo, $sameMonth);
    $sstRemaining = round($sstAnnual - $sstYtdBefore, 2);
    $sstMonth = $remainingPeriods <= 1
        ? max(0.0, $sstRemaining)
        : max(0.0, payroll_round($sstRemaining / $remainingPeriods, $rounding));
    if ($sstOfExtra !== null) {
        $sstMonth = max(0.0, min($sstOfExtra, $sstRemaining));
    }
    // Never more than the tax actually withheld this month: the remainder of the
    // withholding is remuneration tax, and an approved override can cut the total
    // below what the two heads would otherwise ask for.
    $sstMonth = min($sstMonth, $taxMonth);

    $netPay = round($gross + $reimbursementNet - $retEmployeeMonth - $taxMonth - $advanceDeduction - $otherDeduction - $adjDeduction, 2);

    if ($netPay < 0) {
        $warnings[] = 'Negative net pay - reduce deductions or review salary.';
    }
    if ((string) ($employee['pan_no'] ?? '') === '') {
        $warnings[] = 'PAN missing.';
    }
    if ((string) ($employee['bank_account'] ?? '') === '') {
        $warnings[] = 'Bank account missing.';
    }
    if ($excessTax > 0) {
        $warnings[] = 'Excess tax already withheld: ' . number_format($excessTax, 2) . ' - review the year-end settlement.';
    }

    return [
        'basic' => $basic,
        'worked_days' => $workedDays,
        'period_days' => $periodDays,
        'overtime_hours' => $typedOtHours,
        'overtime_rate' => $typedOtHours !== null ? round($otRate, 4) : null,
        'allowances' => round($allowances, 2),
        'overtime' => round($overtime, 2),
        'benefits' => round($benefits, 2),
        'regular_pay' => $regularPay,
        'earned_pay' => $earnedPay,
        'gross' => $gross,
        'assessable_month' => $currentAssessable,
        'regular_month' => round($regularTaxable + $retEmployerMonth, 2),
        'irregular_month' => round($irregularTaxable, 2),
        'assessable_annual' => $assessableAnnual,
        'retirement_deduction_annual' => round($retirementDeductionAnnual, 2),
        'taxable_annual' => $taxableAnnual,
        'annual_tax' => $annualTax,
        'tax_ytd_before' => round($taxYtdBefore, 2),
        'tax_month' => $taxMonth,
        'system_tax' => $systemTax,
        'tax_override' => $taxOverride,
        'tax_override_reason' => $taxOverride !== null ? trim((string) ($adjustments['tax_override_reason'] ?? '')) : '',
        'tax_override_by' => $taxOverride !== null ? (int) ($adjustments['tax_override_by'] ?? 0) : 0,
        'excess_tax' => $excessTax,
        'sst_month' => $sstMonth,
        'retirement_employee_month' => $retEmployeeMonth,
        'retirement_employer_month' => $retEmployerMonth,
        'advance_deduction' => $advanceDeduction,
        'other_deduction' => round($otherDeduction, 2),
        'unpaid_leave_days' => round($unpaidLeaveDays, 2),
        'unpaid_leave_deduction' => round($unpaidLeaveDeduction, 2),
        'adj_earning' => $adjEarning,
        'adj_deduction' => $adjDeduction,
        'adj_remark' => $adjRemark,
        'reimbursement_net' => round($reimbursementNet, 2),
        'component_employer_contrib' => round($componentEmployerContrib, 2),
        'net_pay' => $netPay,
        'line_status' => $netPay < 0 ? 'error' : ($warnings !== [] ? 'warning' : 'ok'),
        'warnings' => $warnings,
        'trace' => [
            'tax_version_id' => (int) $taxVersion['id'],
            'tax_version_label' => (string) $taxVersion['label'],
            'tax_method' => 'fy-projection v2',
            'category' => $category,
            'components' => $traceComponents,
            'annualization' => 'actual to date ' . number_format($actualRegularToDate + $actualIrregularToDate, 2)
                . ' + current ' . number_format($currentAssessable, 2)
                . ' + projected regular ' . number_format($projectedFutureRegular + $manualProjected, 2)
                . ' + prior employment ' . number_format($priorEmploymentIncome, 2),
            'projection' => [
                'method' => 'fy-projection v2',
                'start_period' => $startPeriod,
                'end_period' => $endPeriod,
                'remaining_periods' => $remainingPeriods,
                'employment_start_used' => $employmentStartUsed,
                'employment_end_used' => $employmentEndUsed,
                'actual_regular_to_date' => $actualRegularToDate,
                'actual_irregular_to_date' => $actualIrregularToDate,
                'current_regular' => round($regularTaxable + $retEmployerMonth, 2),
                'current_irregular' => round($irregularTaxable, 2),
                'projected_future_regular' => $projectedFutureRegular,
                'projected_periods' => $projectionPerPeriod,
                'manual_projected' => $manualProjected,
                'manual_projections' => $manualProjectionDetail,
                'prior_employment_income' => $priorEmploymentIncome,
                'prior_employer_tax' => $priorEmployerTax,
                'estimated_annual_taxable' => $assessableAnnual,
                'remaining_tax' => $remainingTax,
                'excess_tax' => $excessTax,
                'excess_treatment' => (string) ($payrollSettings['excess_tax_treatment'] ?? 'offset'),
            ],
            'retirement' => [
                'scheme' => (string) $employee['retirement_scheme'],
                'annual_contribution' => $retirementAnnualContribution,
                'limit_pct_amount' => $limitPct,
                'limit_cap' => $limitCap,
                'allowed' => round($retirementDeductionAnnual, 2),
            ],
            'slabs' => $slabBreakdown,
            'first_slab_exempt' => $firstSlabExempt,
            'unpaid_leave' => ['days' => round($unpaidLeaveDays, 2), 'deduction' => round($unpaidLeaveDeduction, 2), 'original_basic' => $originalBasic],
            'withholding' => [
                'method' => $kind === 'part' ? 'none now: taxed with the salary of the month'
                    : ($remainingPeriods <= 1 ? 'final-period settlement' : ($kind === 'extra' ? 'the tax this payment adds to the year' : 'remaining balance / remaining employment periods')),
                'period_no' => $periodNo,
                'months_remaining' => $remainingPeriods,
                'ytd_withheld' => round($taxYtdBefore, 2),
                // The figure actually deducted from THIS month's pay. It was only
                // ever derivable from the override-or-system pair below, which is
                // not something a reader of a payslip should have to work out.
                'tax_month' => $taxMonth,
                'sst_month' => $sstMonth,
                'sst_annual' => $sstAnnual,
                'sst_ytd_withheld' => round($sstYtdBefore, 2),
                'remuneration_month' => round($taxMonth - $sstMonth, 2),
                'remuneration_annual' => round($annualTax - $sstAnnual, 2),
                'system_tax' => $systemTax,
                'tax_override' => $taxOverride,
            ],
            'loans' => $loanPlan,
            'adjustment' => ['earning' => $adjEarning, 'deduction' => $adjDeduction, 'remark' => $adjRemark],
        ] + ($kind === 'regular' ? [] : ['kind' => $kind]) + ($salarySplit === [] ? [] : ['salary_split' => $salarySplit]),
    ];
}

/**
 * The payroll_employees ids a run is scoped to — [] means every active
 * employee (a normal full-company run). Stored as a JSON array on the run so
 * a single-staff / subset run keeps its scope through every recalculation.
 */
function payroll_run_scope_ids(array $run): array
{
    $raw = trim((string) ($run['employee_scope'] ?? ''));
    if ($raw === '') {
        return [];
    }
    $ids = json_decode($raw, true);
    if (!is_array($ids)) {
        return [];
    }
    return array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0)));
}

/** (Re)calculate every line of a draft/calculated run inside a transaction. $amounts: what an extra run pays each employee. */
function payroll_calculate_run(int $runId, array $amounts = []): array
{
    $run = payroll_run($runId);
    if (!$run || !in_array((string) $run['status'], ['draft', 'calculated'], true)) {
        return ['ok' => false, 'error' => 'Run not found or already approved.'];
    }
    $taxVersion = payroll_active_tax_version((int) $run['company_id'], (int) $run['fiscal_year_id']);
    if (!$taxVersion) {
        return ['ok' => false, 'error' => 'No published tax configuration for this fiscal year. Publish one in Payroll Settings first.'];
    }
    $employees = payroll_company_employees((int) $run['company_id']);
    if ($employees === []) {
        return ['ok' => false, 'error' => 'No active payroll employees. Enrol staff/clients in Payroll Employees first.'];
    }
    // A scoped run (single staff or a selected subset) calculates ONLY the
    // employees stored on the run — the scope survives every recalculation.
    $scopeIds = payroll_run_scope_ids($run);
    $employees = payroll_run_employees($run);
    if ($employees === []) {
        if ($scopeIds === []) {
            return ['ok' => false, 'error' => 'Every employee is already on another run of this month.'];
        } else {
            return ['ok' => false, 'error' => 'None of this run\'s selected employees are active any more. Edit the roster or delete the run.'];
        }
    }

    $pdo = db();

    // Preserve any per-period manual adjustments AND approved tax overrides
    // already entered on this run's lines, so recalculating from the employee
    // master never wipes them.
    $existingAdj = [];
    $adjStmt = $pdo->prepare('SELECT payroll_employee_id, adj_earning, advance_deduction, adj_deduction, adj_remark, tax_override, tax_override_reason, tax_override_by FROM payroll_run_lines WHERE run_id = :run');
    $adjStmt->execute(['run' => $runId]);
    foreach ($adjStmt->fetchAll(PDO::FETCH_ASSOC) as $adjRow) {
        $existingAdj[(int) $adjRow['payroll_employee_id']] = [
            'earning' => payroll_line_typed_amount($run, $adjRow),
            'deduction' => (float) $adjRow['adj_deduction'],
            'remark' => (string) ($adjRow['adj_remark'] ?? ''),
            'tax_override' => $adjRow['tax_override'],
            'tax_override_reason' => (string) ($adjRow['tax_override_reason'] ?? ''),
            'tax_override_by' => (int) ($adjRow['tax_override_by'] ?? 0),
        ];
    }

    foreach ($amounts as $amountFor => $amount) {
        $existingAdj[(int) $amountFor] = ['earning' => (float) $amount] + ($existingAdj[(int) $amountFor] ?? []);
    }

    // Worked days and overtime hours are typed facts that must survive the
    // DELETE-and-rebuild below, so they live in payroll_run_inputs and are read
    // back here rather than off the lines being replaced.
    $runInputs = [];
    if (table_exists('payroll_run_inputs')) {
        $inputStmt = $pdo->prepare('SELECT payroll_employee_id, worked_days, overtime_hours FROM payroll_run_inputs WHERE run_id = :run');
        $inputStmt->execute(['run' => $runId]);
        foreach ($inputStmt->fetchAll(PDO::FETCH_ASSOC) as $inputRow) {
            $runInputs[(int) $inputRow['payroll_employee_id']] = [
                'worked_days' => $inputRow['worked_days'],
                'overtime_hours' => $inputRow['overtime_hours'],
            ];
        }
    }

    $pdo->beginTransaction();
    try {
        // Refresh this run's weekly-overtime claim before the lines calculate,
        // so each employee's OT run component carries the period's approved
        // overtime exactly once (claims stamp run_id — no double payment).
        if (table_exists('payroll_run_components')) {
            payroll_ot_inject_run($run, payroll_settings((int) $run['company_id']));
        }
        $pdo->prepare('DELETE FROM payroll_run_lines WHERE run_id = :run')->execute(['run' => $runId]);
        $insert = $pdo->prepare('INSERT INTO payroll_run_lines (
                run_id, payroll_employee_id, basic, allowances, overtime, benefits, gross,
                assessable_month, regular_month, irregular_month,
                assessable_annual, retirement_deduction_annual, taxable_annual, annual_tax,
                tax_ytd_before, tax_month, tax_override, tax_override_reason, tax_override_by,
                sst_month, retirement_employee_month, retirement_employer_month,
                advance_deduction, other_deduction, unpaid_leave_days, unpaid_leave_deduction,
                worked_days, period_days, overtime_hours, overtime_rate,
                adj_earning, adj_deduction, adj_remark, net_pay, trace, line_status, warnings
            ) VALUES (
                :run_id, :pe, :basic, :allowances, :overtime, :benefits, :gross,
                :assess_m, :reg_m, :irr_m,
                :assessable, :ret_ded, :taxable, :annual_tax,
                :ytd, :tax_month, :tax_ovr, :tax_ovr_reason, :tax_ovr_by,
                :sst_month, :ret_emp, :ret_er,
                :advance, :other_ded, :leave_days, :leave_ded,
                :worked_days, :period_days, :ot_hours, :ot_rate,
                :adj_earning, :adj_deduction, :adj_remark, :net, :trace, :line_status, :warnings
            )');
        $totals = ['gross' => 0.0, 'tax' => 0.0, 'deductions' => 0.0, 'employer' => 0.0, 'net' => 0.0];
        foreach ($employees as $employee) {
            $calc = payroll_calculate_line(
                $employee,
                $run,
                $taxVersion,
                $existingAdj[(int) $employee['id']] ?? [],
                null,
                $runInputs[(int) $employee['id']] ?? []
            );
            $insert->execute([
                'run_id' => $runId,
                'pe' => (int) $employee['id'],
                'basic' => $calc['basic'],
                'worked_days' => $calc['worked_days'],
                'period_days' => $calc['period_days'],
                'ot_hours' => $calc['overtime_hours'],
                'ot_rate' => $calc['overtime_rate'],
                'allowances' => $calc['allowances'],
                'overtime' => $calc['overtime'],
                'benefits' => $calc['benefits'],
                'gross' => $calc['gross'],
                'assess_m' => $calc['assessable_month'],
                'reg_m' => $calc['regular_month'],
                'irr_m' => $calc['irregular_month'],
                'assessable' => $calc['assessable_annual'],
                'ret_ded' => $calc['retirement_deduction_annual'],
                'taxable' => $calc['taxable_annual'],
                'annual_tax' => $calc['annual_tax'],
                'ytd' => $calc['tax_ytd_before'],
                'tax_month' => $calc['tax_month'],
                'tax_ovr' => $calc['tax_override'],
                'tax_ovr_reason' => $calc['tax_override'] !== null && $calc['tax_override_reason'] !== '' ? $calc['tax_override_reason'] : null,
                'tax_ovr_by' => $calc['tax_override'] !== null && (int) $calc['tax_override_by'] > 0 ? (int) $calc['tax_override_by'] : null,
                'sst_month' => $calc['sst_month'],
                'ret_emp' => $calc['retirement_employee_month'],
                'ret_er' => $calc['retirement_employer_month'],
                'advance' => $calc['advance_deduction'],
                'other_ded' => $calc['other_deduction'],
                'leave_days' => $calc['unpaid_leave_days'],
                'leave_ded' => $calc['unpaid_leave_deduction'],
                'adj_earning' => $calc['adj_earning'],
                'adj_deduction' => $calc['adj_deduction'],
                'adj_remark' => $calc['adj_remark'] !== '' ? $calc['adj_remark'] : null,
                'net' => $calc['net_pay'],
                'trace' => json_encode($calc['trace'], JSON_UNESCAPED_UNICODE),
                'line_status' => $calc['line_status'],
                'warnings' => $calc['warnings'] === [] ? null : implode(' | ', $calc['warnings']),
            ]);
            payroll_store_tax_snapshot($run, $employee, $calc);
            $totals['gross'] += $calc['gross'];
            $totals['tax'] += $calc['tax_month'];
            $totals['deductions'] += $calc['retirement_employee_month'] + $calc['advance_deduction'] + $calc['other_deduction'] + $calc['adj_deduction'];
            $totals['employer'] += $calc['retirement_employer_month'] + $calc['component_employer_contrib'];
            $totals['net'] += $calc['net_pay'];
        }
        // Component rows for employees no longer on this run are stale.
        if (table_exists('payroll_run_components')) {
            $keepIds = array_map(static fn (array $e): int => (int) $e['id'], $employees);
            $pdo->prepare('DELETE FROM payroll_run_components WHERE run_id = ?'
                . ' AND payroll_employee_id NOT IN (' . implode(',', array_fill(0, count($keepIds), '?')) . ')')
                ->execute(array_merge([$runId], $keepIds));
        }
        $pdo->prepare("UPDATE payroll_runs SET status = 'calculated', tax_version_id = :tv,
                total_gross = :g, total_tax = :t, total_deductions = :d,
                total_employer_contrib = :e, total_net = :n
            WHERE id = :id")
            ->execute([
                'tv' => (int) $taxVersion['id'],
                'g' => round($totals['gross'], 2), 't' => round($totals['tax'], 2),
                'd' => round($totals['deductions'], 2), 'e' => round($totals['employer'], 2),
                'n' => round($totals['net'], 2), 'id' => $runId,
            ]);
        $pdo->commit();
        return ['ok' => true, 'employees' => count($employees)];
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return ['ok' => false, 'error' => $exception->getMessage()];
    }
}

/**
 * Set (or clear, with zeros) the per-period manual adjustment on ONE salary-sheet
 * line and recompute that line plus the run totals. Editing is allowed only while
 * the run is still draft/calculated — never after approval/posting. The extra
 * earning is taxable and the extra deduction is post-tax, so tax and net recompute
 * exactly as a full recalculation would. Returns ['ok'=>bool, 'error'=>?string].
 */
function payroll_set_line_adjustment(int $runId, int $lineId, float $adjEarning, float $adjDeduction, string $remark): array
{
    $run = payroll_run($runId);
    if (!$run || !in_array((string) $run['status'], ['draft', 'calculated'], true)) {
        return ['ok' => false, 'error' => 'The salary sheet can only be edited while the run is draft or calculated (not after approval).'];
    }
    $taxVersion = payroll_active_tax_version((int) $run['company_id'], (int) $run['fiscal_year_id']);
    if (!$taxVersion) {
        return ['ok' => false, 'error' => 'No published tax configuration for this fiscal year.'];
    }
    $lineStmt = db()->prepare('SELECT payroll_employee_id, tax_override, tax_override_reason, tax_override_by FROM payroll_run_lines WHERE id = :id AND run_id = :run LIMIT 1');
    $lineStmt->execute(['id' => $lineId, 'run' => $runId]);
    $lineRow = $lineStmt->fetch();
    $employeeId = (int) ($lineRow['payroll_employee_id'] ?? 0);
    if ($employeeId <= 0) {
        return ['ok' => false, 'error' => 'That salary line is not part of this run.'];
    }
    $empStmt = db()->prepare('SELECT * FROM payroll_employees WHERE id = :id AND company_id = :cid LIMIT 1');
    $empStmt->execute(['id' => $employeeId, 'cid' => (int) $run['company_id']]);
    $employee = $empStmt->fetch();
    if (!$employee) {
        return ['ok' => false, 'error' => 'Employee record not found for this company.'];
    }

    $calc = payroll_calculate_line($employee, $run, $taxVersion, [
        'earning' => max(0.0, round($adjEarning, 2)),
        'deduction' => max(0.0, round($adjDeduction, 2)),
        'remark' => $remark,
        'tax_override' => $lineRow['tax_override'] ?? null,
        'tax_override_reason' => (string) ($lineRow['tax_override_reason'] ?? ''),
        'tax_override_by' => (int) ($lineRow['tax_override_by'] ?? 0),
    ], null, payroll_run_inputs_for($runId, $employeeId));

    $pdo = db();
    $pdo->beginTransaction();
    try {
        $pdo->prepare('UPDATE payroll_run_lines SET
                worked_days = :worked_days, period_days = :period_days,
                overtime_hours = :ot_hours, overtime_rate = :ot_rate,
                basic = :basic, allowances = :allowances, overtime = :overtime, benefits = :benefits, gross = :gross,
                assessable_month = :assess_m, regular_month = :reg_m, irregular_month = :irr_m,
                assessable_annual = :assessable, retirement_deduction_annual = :ret_ded, taxable_annual = :taxable,
                annual_tax = :annual_tax, tax_ytd_before = :ytd, tax_month = :tax_month,
                retirement_employee_month = :ret_emp, retirement_employer_month = :ret_er,
                advance_deduction = :advance, other_deduction = :other_ded,
                unpaid_leave_days = :leave_days, unpaid_leave_deduction = :leave_ded,
                sst_month = :sst_month,
                adj_earning = :adj_earning, adj_deduction = :adj_deduction, adj_remark = :adj_remark,
                net_pay = :net, trace = :trace, line_status = :line_status, warnings = :warnings
            WHERE id = :id AND run_id = :run')
            ->execute([
                'worked_days' => $calc['worked_days'], 'period_days' => $calc['period_days'],
            'ot_hours' => $calc['overtime_hours'], 'ot_rate' => $calc['overtime_rate'],
            'basic' => $calc['basic'], 'allowances' => $calc['allowances'], 'overtime' => $calc['overtime'],
                'benefits' => $calc['benefits'], 'gross' => $calc['gross'],
                'assess_m' => $calc['assessable_month'], 'reg_m' => $calc['regular_month'], 'irr_m' => $calc['irregular_month'],
                'assessable' => $calc['assessable_annual'],
                'ret_ded' => $calc['retirement_deduction_annual'], 'taxable' => $calc['taxable_annual'],
                'annual_tax' => $calc['annual_tax'], 'ytd' => $calc['tax_ytd_before'], 'tax_month' => $calc['tax_month'],
                'sst_month' => $calc['sst_month'],
                'ret_emp' => $calc['retirement_employee_month'], 'ret_er' => $calc['retirement_employer_month'],
                'advance' => $calc['advance_deduction'], 'other_ded' => $calc['other_deduction'],
                'leave_days' => $calc['unpaid_leave_days'], 'leave_ded' => $calc['unpaid_leave_deduction'],
                'adj_earning' => $calc['adj_earning'], 'adj_deduction' => $calc['adj_deduction'],
                'adj_remark' => $calc['adj_remark'] !== '' ? $calc['adj_remark'] : null,
                'net' => $calc['net_pay'], 'trace' => json_encode($calc['trace'], JSON_UNESCAPED_UNICODE),
                'line_status' => $calc['line_status'], 'warnings' => $calc['warnings'] === [] ? null : implode(' | ', $calc['warnings']),
                'id' => $lineId, 'run' => $runId,
            ]);
        payroll_store_tax_snapshot($run, $employee, $calc);

        // Re-sync the run header totals from all its lines.
        $sum = $pdo->prepare('SELECT
                COALESCE(SUM(gross),0) AS g,
                COALESCE(SUM(tax_month),0) AS t,
                COALESCE(SUM(retirement_employee_month + advance_deduction + other_deduction + adj_deduction),0) AS d,
                COALESCE(SUM(retirement_employer_month),0) AS e,
                COALESCE(SUM(net_pay),0) AS n
            FROM payroll_run_lines WHERE run_id = :run');
        $sum->execute(['run' => $runId]);
        $t = $sum->fetch(PDO::FETCH_ASSOC) ?: ['g' => 0, 't' => 0, 'd' => 0, 'e' => 0, 'n' => 0];
        $pdo->prepare("UPDATE payroll_runs SET status = 'calculated', total_gross = :g, total_tax = :t,
                total_deductions = :d, total_employer_contrib = :e, total_net = :n WHERE id = :id")
            ->execute([
                'g' => round((float) $t['g'], 2), 't' => round((float) $t['t'], 2),
                'd' => round((float) $t['d'], 2), 'e' => round((float) $t['e'], 2),
                'n' => round((float) $t['n'], 2), 'id' => $runId,
            ]);
        $pdo->commit();
        return ['ok' => true, 'net_pay' => $calc['net_pay']];
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return ['ok' => false, 'error' => $exception->getMessage()];
    }
}

/**
 * Period entry: set the ACTUAL amount of one component for one employee on a
 * draft/calculated run. Covers accept-as-is, change, change-to-zero, one-time
 * add ($oneTime) and remove ($remove). A change away from the suggestion
 * requires a reason; every touch records who and when, and the employee's
 * whole line (tax, net) recalculates. Returns ['ok'=>bool, 'error'=>?string].
 */
function payroll_set_run_component(int $runId, int $employeeId, int $componentId, float $amount, string $reason, int $userId, bool $oneTime = false, bool $remove = false): array
{
    $run = payroll_run($runId);
    if (!$run || !in_array((string) $run['status'], ['draft', 'calculated'], true)) {
        return ['ok' => false, 'error' => 'Component amounts can only change while the run is draft or calculated.'];
    }
    $empStmt = db()->prepare('SELECT * FROM payroll_employees WHERE id = :id AND company_id = :cid LIMIT 1');
    $empStmt->execute(['id' => $employeeId, 'cid' => (int) $run['company_id']]);
    $employee = $empStmt->fetch();
    if (!$employee) {
        return ['ok' => false, 'error' => 'Employee is not on this company\'s payroll.'];
    }
    $compStmt = db()->prepare('SELECT * FROM payroll_components WHERE id = :id AND company_id = :cid LIMIT 1');
    $compStmt->execute(['id' => $componentId, 'cid' => (int) $run['company_id']]);
    $component = $compStmt->fetch();
    if (payroll_run_kind($run) !== 'regular') {
        return ['ok' => false, 'error' => 'An extra payment has no pay components. Change its amount instead.'];
    }
    if (!$component) {
        return ['ok' => false, 'error' => 'Component not found for this company.'];
    }
    if ($oneTime && (int) $component['active'] !== 1) {
        return ['ok' => false, 'error' => 'An inactive component cannot be added to payroll.'];
    }
    $amount = round($amount, 2);
    if ($amount < 0) {
        return ['ok' => false, 'error' => 'Component amounts cannot be negative — use a deduction component instead.'];
    }
    if ($amount == 0.0 && !$remove && (int) ($component['allow_zero'] ?? 1) !== 1) {
        return ['ok' => false, 'error' => 'This component does not allow a zero amount. Remove it from the month instead.'];
    }
    if (!$remove && !$oneTime && (int) ($component['allow_period_override'] ?? 1) !== 1) {
        return ['ok' => false, 'error' => 'This component does not allow per-month overrides.'];
    }

    $code = (string) $component['code'];
    $rowStmt = db()->prepare('SELECT * FROM payroll_run_components WHERE run_id = :run AND payroll_employee_id = :pe AND component_code = :code LIMIT 1');
    $rowStmt->execute(['run' => $runId, 'pe' => $employeeId, 'code' => $code]);
    $row = $rowStmt->fetch();

    if ($remove) {
        if ($row) {
            db()->prepare('DELETE FROM payroll_run_components WHERE id = :id')->execute(['id' => (int) $row['id']]);
            log_activity('payroll_run', $runId, 'component_removed', $code . ' removed for employee #' . $employeeId . ($reason !== '' ? ' — ' . $reason : ''), $userId);
        }
    } else {
        $suggested = $row ? ($row['suggested_amount'] !== null ? (float) $row['suggested_amount'] : null) : null;
        $changed = $suggested === null || abs($amount - $suggested) > 0.004;
        if ($changed && trim($reason) === '') {
            return ['ok' => false, 'error' => 'Give a short reason when the amount differs from the suggested value — it is kept in the audit trail.'];
        }
        if ($row) {
            db()->prepare('UPDATE payroll_run_components SET amount = :amount, override_reason = :reason, updated_by = :by WHERE id = :id')
                ->execute(['amount' => $amount, 'reason' => $changed ? trim($reason) : null, 'by' => $userId, 'id' => (int) $row['id']]);
        } else {
            $snapshot = payroll_component_snapshot_row($component, [
                'suggested_amount' => null,
                'amount' => $amount,
                'taxable' => (int) $component['taxable'] === 1,
                'override_reason' => trim($reason),
                'source' => 'one_time',
            ]);
            db()->prepare('INSERT INTO payroll_run_components (
                    run_id, payroll_employee_id, component_id, component_code, component_name, category,
                    posting_behaviour, taxable, tax_projection_method, include_in_gross, include_in_net, calc_method,
                    debit_ledger_id, credit_ledger_id, employer_expense_ledger_id, contribution_payable_ledger_id,
                    suggested_amount, amount, override_reason, source, created_by, updated_by
                ) VALUES (:run_id, :pe, :component_id, :code, :name, :category, :behaviour, :taxable, :projection, :in_gross,
                    :in_net, :calc_method, :dr, :cr, :er_exp, :er_pay, :suggested, :amount, :reason, :source, :by, :by2)')
                ->execute([
                    'run_id' => $runId, 'pe' => $employeeId,
                    'component_id' => (int) $component['id'], 'code' => $snapshot['component_code'],
                    'name' => $snapshot['component_name'], 'category' => $snapshot['category'],
                    'behaviour' => $snapshot['posting_behaviour'], 'taxable' => $snapshot['taxable'],
                    'projection' => $snapshot['tax_projection_method'],
                    'in_gross' => $snapshot['include_in_gross'], 'in_net' => $snapshot['include_in_net'],
                    'calc_method' => $snapshot['calc_method'],
                    'dr' => $snapshot['debit_ledger_id'], 'cr' => $snapshot['credit_ledger_id'],
                    'er_exp' => $snapshot['employer_expense_ledger_id'], 'er_pay' => $snapshot['contribution_payable_ledger_id'],
                    'suggested' => null, 'amount' => $amount, 'reason' => $snapshot['override_reason'],
                    'source' => 'one_time', 'by' => $userId, 'by2' => $userId,
                ]);
        }
        log_activity('payroll_run', $runId, 'component_override',
            $code . ' for employee #' . $employeeId . ' set to ' . number_format($amount, 2)
            . ($suggested !== null ? ' (suggested ' . number_format($suggested, 2) . ')' : ' (one-time)')
            . ($reason !== '' ? ' — ' . $reason : ''), $userId);
    }

    return payroll_recalculate_employee_line($runId, $employeeId);
}

/** Recalculate ONE employee's stored line + the run totals (component edits). */
function payroll_recalculate_employee_line(int $runId, int $employeeId): array
{
    $run = payroll_run($runId);
    if (!$run) {
        return ['ok' => false, 'error' => 'Run not found.'];
    }
    $lineStmt = db()->prepare('SELECT id, adj_earning, advance_deduction, adj_deduction, adj_remark FROM payroll_run_lines WHERE run_id = :run AND payroll_employee_id = :pe LIMIT 1');
    $lineStmt->execute(['run' => $runId, 'pe' => $employeeId]);
    $line = $lineStmt->fetch();
    if (!$line) {
        // No line yet (employee added mid-preparation) — full recalc covers it.
        $calc = payroll_calculate_run($runId);
        return $calc['ok'] ? ['ok' => true] : $calc;
    }
    return payroll_set_line_adjustment($runId, (int) $line['id'], payroll_line_typed_amount($run, $line), (float) $line['adj_deduction'], (string) ($line['adj_remark'] ?? ''));
}

function payroll_run(int $runId): ?array
{
    $stmt = db()->prepare('SELECT * FROM payroll_runs WHERE id = :id LIMIT 1');
    $stmt->execute(['id' => $runId]);
    return $stmt->fetch() ?: null;
}

/**
 * The expense ledger a company's OVERTIME component is mapped to, or 0.
 *
 * Hours typed on the salary sheet never create a payroll_run_components row -
 * they are a fact about the line, not a component assignment - so the posting
 * plan has no snapshot to read a mapping from, and the amount would sit in the
 * generic salary-expense debit while the ledger somebody deliberately mapped for
 * overtime went unused. This reads the master component instead, which is the
 * only place the mapping exists for typed hours.
 */
function payroll_overtime_expense_ledger(int $companyId): int
{
    if (!table_exists('payroll_components')) {
        return 0;
    }
    $stmt = db()->prepare("SELECT debit_ledger_id FROM payroll_components
        WHERE company_id = :cid AND active = 1 AND debit_ledger_id > 0
          AND (category = 'overtime' OR calc_type = 'overtime_hours')
        ORDER BY sort_order ASC, id ASC LIMIT 1");
    $stmt->execute(['cid' => $companyId]);

    return (int) $stmt->fetchColumn();
}

/**
 * The paid amount for a component row that has been JOINED to its payroll line,
 * so it carries worked_days and period_days beside the component's own columns.
 *
 * Every report selects the two together and would otherwise repeat the same null
 * handling - and eventually get one of them subtly different, which is how one
 * screen ends up disagreeing with another about what an employee was paid.
 */
function payroll_component_row_effective(array $row): float
{
    return payroll_component_effective_amount(
        $row,
        isset($row['worked_days']) && $row['worked_days'] !== null ? (float) $row['worked_days'] : null,
        isset($row['period_days']) && $row['period_days'] !== null ? (float) $row['period_days'] : null
    );
}

/**
 * Worked days and period days per employee for a run, as the CALCULATION used
 * them (they are written onto each line).
 *
 * Anything that turns a stored component amount into the amount actually paid
 * needs these two numbers, and there must be exactly one answer to the question:
 * a screen and a voucher that disagree about how many days were worked produce a
 * salary sheet and a journal that do not describe the same payroll.
 */
function payroll_run_line_days(int $runId): array
{
    $days = [];
    foreach (payroll_run_lines($runId) as $line) {
        $days[(int) $line['payroll_employee_id']] = [
            isset($line['worked_days']) && $line['worked_days'] !== null ? (float) $line['worked_days'] : null,
            isset($line['period_days']) && $line['period_days'] !== null ? (float) $line['period_days'] : null,
        ];
    }

    return $days;
}

/**
 * Every figure the salary sheet prints, per employee, as plain data.
 *
 * The days and hours boxes save themselves the moment they change - there is no
 * Save button to press - so the answer has to come back as numbers the row can
 * repaint itself from. Reloading the page for each box would throw away the
 * clerk's place in a sheet of forty employees.
 *
 * Component amounts are the effective ones (pro-rated where worked days apply),
 * computed by the same function the calculation used, and the regular/earned
 * split is the same one payroll_component_is_regular_pay() gives the engine - so
 * what the browser draws cannot drift from what was actually calculated.
 */
function payroll_sheet_payload(int $runId): array
{
    $componentsByEmployee = [];
    foreach (payroll_run_component_rows($runId) as $row) {
        $componentsByEmployee[(int) $row['payroll_employee_id']][] = $row;
    }
    $payload = [];
    foreach (payroll_run_lines($runId) as $line) {
        $employeeId = (int) $line['payroll_employee_id'];
        $workedDays = isset($line['worked_days']) && $line['worked_days'] !== null ? (float) $line['worked_days'] : null;
        $periodDays = isset($line['period_days']) && $line['period_days'] !== null ? (float) $line['period_days'] : null;
        $amounts = [];
        $regular = round((float) $line['basic'], 2);
        foreach ($componentsByEmployee[$employeeId] ?? [] as $row) {
            $effective = payroll_component_effective_amount($row, $workedDays, $periodDays);
            $amounts[(string) $row['component_code']] = $effective;
            if (payroll_component_is_regular_pay($row)) {
                $regular = round($regular + $effective, 2);
            }
        }
        $payload[$employeeId] = [
            'basic' => round((float) $line['basic'], 2),
            'worked_days' => $workedDays,
            'period_days' => $periodDays,
            'overtime_hours' => isset($line['overtime_hours']) && $line['overtime_hours'] !== null ? (float) $line['overtime_hours'] : null,
            'overtime_rate' => isset($line['overtime_rate']) && $line['overtime_rate'] !== null ? (float) $line['overtime_rate'] : null,
            'overtime' => round((float) $line['overtime'], 2),
            'regular_pay' => $regular,
            'gross' => round((float) $line['gross'], 2),
            'assessable_annual' => round((float) $line['assessable_annual'], 2),
            'retirement_deduction_annual' => round((float) $line['retirement_deduction_annual'], 2),
            'taxable_annual' => round((float) $line['taxable_annual'], 2),
            'tax_month' => round((float) $line['tax_month'], 2),
            'retirement_employee_month' => round((float) $line['retirement_employee_month'], 2),
            'advance_deduction' => round((float) $line['advance_deduction'], 2),
            'net_pay' => round((float) $line['net_pay'], 2),
            'line_status' => (string) $line['line_status'],
            'components' => $amounts,
            'trace' => (string) ($line['trace'] ?? ''),
        ];
    }

    return $payload;
}

function payroll_run_lines(int $runId): array
{
    $stmt = db()->prepare("SELECT l.*, pe.employee_code, pe.department, pe.pan_no, pe.bank_account,
            pe.marital_status, pe.retirement_scheme,
            COALESCE(u.name, pe.full_name, CONCAT('Employee ', pe.employee_code)) AS person_name
        FROM payroll_run_lines l
        INNER JOIN payroll_employees pe ON pe.id = l.payroll_employee_id
        LEFT JOIN users u ON u.id = pe.user_id
        WHERE l.run_id = :run ORDER BY pe.employee_code ASC");
    $stmt->execute(['run' => $runId]);
    return $stmt->fetchAll();
}

/**
 * Validation gate before approval. Returns a list of blocking errors
 * (empty = approvable) and non-blocking warnings.
 */
function payroll_validate_run(array $run, array $settings, int $approverId): array
{
    $errors = [];
    $warnings = [];
    if ((string) $run['status'] !== 'calculated') {
        $errors[] = 'Run must be calculated before approval.';
    }
    foreach ([
        'salary_expense_ledger_id' => 'Salary expense ledger',
        'salary_payable_ledger_id' => 'Salary payable ledger',
        'tds_payable_ledger_id' => 'Income tax (TDS) payable ledger',
    ] as $key => $label) {
        if ((int) ($settings[$key] ?? 0) <= 0) {
            $errors[] = $label . ' is not mapped in Payroll Settings.';
        }
    }
    $lines = payroll_run_lines((int) $run['id']);
    if ($lines === []) {
        $errors[] = 'Run has no calculated employee lines.';
    }
    $needRetLedger = false;
    $needAdvanceLedger = false;
    foreach ($lines as $line) {
        if ((float) $line['net_pay'] < 0) {
            $errors[] = $line['employee_code'] . ': negative net pay.';
        }
        if ((float) $line['retirement_employee_month'] > 0 || (float) $line['retirement_employer_month'] > 0) {
            $needRetLedger = true;
        }
        if (abs((float) $line['advance_deduction']) > 0) {
            $needAdvanceLedger = true;
        }
        if ((string) ($line['warnings'] ?? '') !== '') {
            $warnings[] = $line['employee_code'] . ': ' . $line['warnings'];
        }
    }
    $errors = array_merge($errors, payroll_lots_errors($run, $lines));
    if ($needRetLedger && (int) ($settings['retirement_payable_ledger_id'] ?? 0) <= 0) {
        $errors[] = 'Retirement fund payable ledger is not mapped (employees have retirement contributions).';
    }
    if ($needRetLedger && (int) ($settings['employer_contrib_expense_ledger_id'] ?? 0) <= 0) {
        $errors[] = 'Employer contribution expense ledger is not mapped.';
    }
    if ($needAdvanceLedger && (int) ($settings['advance_ledger_id'] ?? 0) <= 0) {
        $errors[] = 'Employee advance ledger is not mapped in Payroll Settings (this run gives or takes back advances).';
    }
    if ((int) ($settings['enforce_sod'] ?? 0) === 1 && (int) $run['created_by'] === $approverId) {
        $errors[] = 'Segregation of duties: the preparer of this run cannot approve it.';
    }
    // Component-level mapping problems block POSTING (this gate), never
    // preparation — the sheet stays editable while mappings are completed.
    foreach (payroll_missing_component_mappings($run, $settings) as $missingMapping) {
        $errors[] = 'Component mapping: ' . $missingMapping;
    }
    return ['errors' => $errors, 'warnings' => $warnings];
}

/**
 * Resolve a stored run-component row's behaviour (legacy snapshots may still
 * carry 'category_default').
 */
function payroll_row_behaviour(array $row): string
{
    $behaviour = (string) ($row['posting_behaviour'] ?? 'category_default');
    if ($behaviour !== 'category_default') {
        return $behaviour;
    }
    return match ((string) ($row['category'] ?? 'allowance')) {
        'deduction', 'tax' => 'deduction_liability',
        'employer_contribution' => 'employer_contribution',
        'reimbursement' => 'reimbursement',
        'advance_recovery' => 'advance_recovery',
        'info' => 'non_posting',
        default => 'earning_expense',
    };
}

/**
 * Component-level posting plan for a run: how each stored run-component line
 * maps to ledgers, given its snapshot mapping with the general control
 * ledgers as fallback. Returns:
 *   ['earning_moves' => [ledger => amt], 'extra_debits' => [ledger => amt],
 *    'ded_credits' => [ledger => amt], 'ded_reallocated' => float,
 *    'earning_reallocated' => float, 'er_debits' => [ledger => amt],
 *    'er_credits' => [ledger => amt], 'custom' => [[dr, cr, amt, name]],
 *    'missing' => [error strings], 'names' => [ledger => [component names]]]
 */
function payroll_component_posting_plan(array $run, array $settings): array
{
    $plan = [
        'earning_moves' => [], 'extra_debits' => [], 'ded_credits' => [],
        'er_debits' => [], 'er_credits' => [], 'custom' => [],
        'earning_reallocated' => 0.0, 'ded_reallocated' => 0.0,
        'missing' => [], 'names' => [],
    ];
    if (!table_exists('payroll_run_components')) {
        return $plan;
    }
    $salaryExpense = (int) ($settings['salary_expense_ledger_id'] ?? 0);
    $tdsLedger = (int) ($settings['tds_payable_ledger_id'] ?? 0);
    $advanceLedger = (int) ($settings['advance_ledger_id'] ?? 0);
    $erExpense = (int) ($settings['employer_contrib_expense_ledger_id'] ?? 0);
    $erPayable = (int) ($settings['retirement_payable_ledger_id'] ?? 0);

    $add = static function (array &$bucket, int $ledgerId, float $amount): void {
        $bucket[$ledgerId] = round(($bucket[$ledgerId] ?? 0.0) + $amount, 2);
    };
    $name = static function (array &$names, int $ledgerId, string $componentName): void {
        $names[$ledgerId][$componentName] = true;
    };

    // The amount as PAID, not as configured. Gross was built from components cut
    // down to the days actually worked; debiting the configured amount here put
    // MORE on the debit side than gross contained, and the accrual stopped
    // balancing - a voucher that cannot post, from a salary sheet that looked
    // right. Same function the calculation and the sheet use.
    $lineDays = payroll_run_line_days((int) $run['id']);
    $planLines = [];
    foreach (payroll_run_lines((int) $run['id']) as $planLine) {
        $planLines[(int) $planLine['payroll_employee_id']] = $planLine;
    }
    foreach (payroll_run_component_rows((int) $run['id']) as $row) {
        $rowEmployeeId = (int) $row['payroll_employee_id'];
        // Hours typed on the sheet REPLACE what weekly attendance worked out, and
        // the calculation drops the attendance row for that employee. Posting it
        // anyway would debit an amount gross never contained.
        if ((string) ($row['source'] ?? '') === 'overtime'
            && ($planLines[$rowEmployeeId]['overtime_hours'] ?? null) !== null) {
            continue;
        }
        [$rowWorkedDays, $rowPeriodDays] = $lineDays[$rowEmployeeId] ?? [null, null];
        $amount = payroll_component_effective_amount($row, $rowWorkedDays, $rowPeriodDays);
        if ($amount <= 0.004) {
            continue; // zero amounts never create accounting lines
        }
        $behaviour = payroll_row_behaviour($row);
        $label = (string) $row['component_name'];
        $inGross = (int) ($row['include_in_gross'] ?? 1) === 1;
        $inNet = (int) ($row['include_in_net'] ?? 1) === 1;
        $ownDr = (int) ($row['debit_ledger_id'] ?? 0);
        $ownCr = (int) ($row['credit_ledger_id'] ?? 0);

        switch ($behaviour) {
            case 'non_posting':
                break;
            case 'earning_expense':
            case 'reimbursement':
                if (!$inGross && !$inNet) {
                    break; // informational only
                }
                $dr = $ownDr ?: $salaryExpense;
                if ($dr <= 0) {
                    $plan['missing'][] = $label . ': no expense ledger (map the component or the Salary expense control ledger).';
                    break;
                }
                if ($inGross) {
                    // Already inside the gross salary-expense debit — move it to
                    // its own ledger only when one is mapped.
                    if ($ownDr > 0 && $ownDr !== $salaryExpense) {
                        $add($plan['earning_moves'], $ownDr, $amount);
                        $plan['earning_reallocated'] = round($plan['earning_reallocated'] + $amount, 2);
                        $name($plan['names'], $ownDr, $label);
                    }
                } else {
                    // Outside gross but paid with the salary (e.g. reimbursement):
                    // its own debit on top; the net-salary credit already grew.
                    $add($plan['extra_debits'], $dr, $amount);
                    $name($plan['names'], $dr, $label);
                }
                break;
            case 'deduction_liability':
                if (!$inNet) {
                    break;
                }
                $cr = $ownCr ?: ((string) $row['category'] === 'tax' ? $tdsLedger : 0);
                if ((string) $row['category'] === 'tax' && $cr <= 0) {
                    $plan['missing'][] = $label . ': no tax payable ledger (map the component or the TDS control ledger).';
                    break;
                }
                if ($cr > 0) {
                    // Credit its own liability ledger instead of parking the
                    // amount inside Salary Payable.
                    $add($plan['ded_credits'], $cr, $amount);
                    $plan['ded_reallocated'] = round($plan['ded_reallocated'] + $amount, 2);
                    $name($plan['names'], $cr, $label);
                }
                // No own ledger: the withheld amount stays in Salary Payable
                // until remitted — deliberate control-account treatment.
                break;
            case 'advance_recovery':
                if (!$inNet) {
                    break;
                }
                $cr = $ownCr ?: $advanceLedger;
                if ($cr <= 0) {
                    $plan['missing'][] = $label . ': no advance ledger (map the component or the Employee advance control ledger).';
                    break;
                }
                $add($plan['ded_credits'], $cr, $amount);
                $plan['ded_reallocated'] = round($plan['ded_reallocated'] + $amount, 2);
                $name($plan['names'], $cr, $label);
                break;
            case 'employer_contribution':
                $drE = (int) ($row['employer_expense_ledger_id'] ?? 0) ?: ($ownDr ?: $erExpense);
                $crP = (int) ($row['contribution_payable_ledger_id'] ?? 0) ?: ($ownCr ?: $erPayable);
                if ($drE <= 0 || $crP <= 0) {
                    $plan['missing'][] = $label . ': employer contribution needs an expense AND a payable ledger (component mapping or the control ledgers).';
                    break;
                }
                $add($plan['er_debits'], $drE, $amount);
                $add($plan['er_credits'], $crP, $amount);
                $name($plan['names'], $drE, $label);
                $name($plan['names'], $crP, $label);
                break;
            case 'custom':
                if ($ownDr <= 0 || $ownCr <= 0) {
                    $plan['missing'][] = $label . ': custom posting needs BOTH a debit and a credit ledger on the component.';
                    break;
                }
                $plan['custom'][] = ['dr' => $ownDr, 'cr' => $ownCr, 'amount' => $amount, 'name' => $label];
                break;
        }
    }
    // Overtime typed on the salary sheet, routed to the overtime component's own
    // expense ledger. Only the TYPED amount: an attendance-derived overtime row
    // is a component like any other and was handled in the loop above.
    $overtimeLedger = payroll_overtime_expense_ledger((int) $run['company_id']);
    if ($overtimeLedger > 0 && $overtimeLedger !== $salaryExpense) {
        foreach ($planLines as $planLine) {
            if (($planLine['overtime_hours'] ?? null) === null) {
                continue;
            }
            $typedOvertime = round((float) ($planLine['overtime'] ?? 0), 2);
            if ($typedOvertime <= 0.004) {
                continue;
            }
            $add($plan['earning_moves'], $overtimeLedger, $typedOvertime);
            $plan['earning_reallocated'] = round($plan['earning_reallocated'] + $typedOvertime, 2);
            $name($plan['names'], $overtimeLedger, 'Overtime');
        }
    }

    return $plan;
}

/**
 * Blocking list of component-mapping problems for a run — empty means every
 * used component can post. Never silently substitutes an unrelated ledger.
 */
function payroll_missing_component_mappings(array $run, array $settings): array
{
    return payroll_component_posting_plan($run, $settings)['missing'];
}

/**
 * The accrual journal entries for a calculated run (preview + posting).
 * Component-mapped: each pay component posts through its own ledgers when
 * mapped, with the general payroll control ledgers as the documented
 * fallback. Lines are consolidated per ledger; a memo names the components.
 */
function payroll_accrual_entries(array $run, array $settings): array
{
    $lines = payroll_run_lines((int) $run['id']);
    $sum = static fn (string $col): float => round(array_sum(array_map(static fn (array $l): float => (float) $l[$col], $lines)), 2);
    $gross = $sum('gross');
    $tax = $sum('tax_month');
    $retEmployee = $sum('retirement_employee_month');
    $retEmployer = $sum('retirement_employer_month');
    $advance = $sum('advance_deduction');
    $otherDeduction = $sum('other_deduction');
    $adjDeduction = $sum('adj_deduction');
    $sst = $sum('sst_month');
    $net = $sum('net_pay');

    $plan = payroll_component_posting_plan($run, $settings);
    $memoFor = static function (int $ledgerId, string $fallback) use ($plan): string {
        $names = array_keys($plan['names'][$ledgerId] ?? []);
        return $names === [] ? $fallback : implode(', ', $names);
    };

    $entries = [];
    // Gross earnings stay one debit on the salary-expense control ledger MINUS
    // whatever moved to component-specific expense ledgers.
    $genericGross = round($gross - $plan['earning_reallocated'], 2);
    // Components cannot debit MORE than gross contains. If they do, something
    // upstream priced them differently from the pay - and the old code silently
    // dropped this negative line, which is exactly how an unbalanced journal got
    // drawn on screen instead of an error being raised.
    if ($genericGross < -0.004) {
        $plan['missing'][] = 'Component expense ledgers account for ' . number_format(-$genericGross, 2)
            . ' MORE than gross pay. Recalculate the run; if it persists, a component amount and the pay it produced disagree.';
    }
    $entries[] = ['ledger_id' => (int) $settings['salary_expense_ledger_id'], 'entry_type' => 'debit', 'amount' => $genericGross, 'memo' => 'Gross earnings'];
    foreach ($plan['earning_moves'] as $ledgerId => $amount) {
        $entries[] = ['ledger_id' => (int) $ledgerId, 'entry_type' => 'debit', 'amount' => $amount, 'memo' => $memoFor((int) $ledgerId, 'Component earnings')];
    }
    foreach ($plan['extra_debits'] as $ledgerId => $amount) {
        $entries[] = ['ledger_id' => (int) $ledgerId, 'entry_type' => 'debit', 'amount' => $amount, 'memo' => $memoFor((int) $ledgerId, 'Reimbursements paid with salary')];
    }
    if ($retEmployer > 0) {
        $entries[] = ['ledger_id' => (int) $settings['employer_contrib_expense_ledger_id'], 'entry_type' => 'debit', 'amount' => $retEmployer, 'memo' => 'Employer retirement contribution'];
    }
    foreach ($plan['er_debits'] as $ledgerId => $amount) {
        $entries[] = ['ledger_id' => (int) $ledgerId, 'entry_type' => 'debit', 'amount' => $amount, 'memo' => $memoFor((int) $ledgerId, 'Employer contribution')];
    }
    if ($tax > 0) {
        // Nepal's withholding posts as TWO heads: the 1% first-slab Social
        // Security Tax and the remuneration tax of the higher slabs. When no
        // separate SST ledger is mapped both legs credit the same ledger, but
        // the memos still show the statutory split.
        $sst = round(min($sst, $tax), 2);
        $remuneration = round($tax - $sst, 2);
        $sstLedgerId = (int) ($settings['sst_payable_ledger_id'] ?? 0) ?: (int) $settings['tds_payable_ledger_id'];
        if ($sst > 0) {
            $entries[] = ['ledger_id' => $sstLedgerId, 'entry_type' => 'credit', 'amount' => $sst, 'memo' => 'Social Security Tax withheld (1% slab)'];
        }
        if ($remuneration > 0) {
            $entries[] = ['ledger_id' => (int) $settings['tds_payable_ledger_id'], 'entry_type' => 'credit', 'amount' => $remuneration, 'memo' => 'Remuneration tax withheld'];
        }
    }
    if ($retEmployee + $retEmployer > 0) {
        $entries[] = ['ledger_id' => (int) $settings['retirement_payable_ledger_id'], 'entry_type' => 'credit', 'amount' => round($retEmployee + $retEmployer, 2), 'memo' => 'Retirement fund payable (employee + employer)'];
    }
    if (abs($advance) > 0.004) {
        // Negative when part salary is paid early: the line below turns it into a debit.
        $entries[] = ['ledger_id' => (int) $settings['advance_ledger_id'], 'entry_type' => 'credit', 'amount' => $advance, 'memo' => $advance > 0 ? 'Employee advance recovered' : 'Part of salary paid early'];
    }
    foreach ($plan['ded_credits'] as $ledgerId => $amount) {
        $entries[] = ['ledger_id' => (int) $ledgerId, 'entry_type' => 'credit', 'amount' => $amount, 'memo' => $memoFor((int) $ledgerId, 'Component deduction withheld')];
    }
    foreach ($plan['er_credits'] as $ledgerId => $amount) {
        $entries[] = ['ledger_id' => (int) $ledgerId, 'entry_type' => 'credit', 'amount' => $amount, 'memo' => $memoFor((int) $ledgerId, 'Employer contribution payable')];
    }
    foreach ($plan['custom'] as $pair) {
        $entries[] = ['ledger_id' => (int) $pair['dr'], 'entry_type' => 'debit', 'amount' => $pair['amount'], 'memo' => $pair['name']];
        $entries[] = ['ledger_id' => (int) $pair['cr'], 'entry_type' => 'credit', 'amount' => $pair['amount'], 'memo' => $pair['name']];
    }
    // Other deductions AND manual adjustment deductions stay in salary payable
    // until remitted separately — EXCEPT the portion a component maps to its
    // own liability/recovery ledger (credited above).
    $net = round($net + $otherDeduction + $adjDeduction - $plan['ded_reallocated'], 2);
    $entries[] = ['ledger_id' => (int) $settings['salary_payable_ledger_id'], 'entry_type' => 'credit', 'amount' => $net, 'memo' => 'Net salary payable'];

    // Consolidate per (ledger, side) so one ledger shows one line.
    $consolidated = [];
    foreach ($entries as $entry) {
        $entry['amount'] = round((float) $entry['amount'], 2);
        if (abs($entry['amount']) <= 0.004) {
            continue; // a zero never creates an accounting line
        }
        if ($entry['amount'] < 0) {
            // A negative debit IS a credit. The old test dropped anything not
            // positive, which removed ONE SIDE of an entry and left the voucher
            // out of balance - so an employee whose deductions exceed their pay,
            // or a month with no pay at all, produced a journal that could not
            // post and did not say why. Flipping the side records the unusual
            // thing that happened (salary payable becomes a receivable from the
            // employee) instead of hiding it.
            $entry['entry_type'] = $entry['entry_type'] === 'debit' ? 'credit' : 'debit';
            $entry['amount'] = -$entry['amount'];
        }
        $key = $entry['entry_type'] . ':' . $entry['ledger_id'];
        if (!isset($consolidated[$key])) {
            $consolidated[$key] = $entry;
            continue;
        }
        $consolidated[$key]['amount'] = round($consolidated[$key]['amount'] + $entry['amount'], 2);
        if (!str_contains($consolidated[$key]['memo'], $entry['memo'])) {
            $consolidated[$key]['memo'] .= '; ' . $entry['memo'];
        }
    }
    // Debits first, then credits — the conventional voucher order.
    $ordered = array_values($consolidated);
    usort($ordered, static fn (array $a, array $b): int => strcmp($a['entry_type'], $b['entry_type']));
    return $ordered;
}

/**
 * Approve a calculated run and (auto_post) post the balanced accrual voucher.
 * Returns ['ok' => bool, 'error' => ?, 'voucher_id' => ?].
 */
function payroll_approve_and_post(int $runId, int $approverId): array
{
    $run = payroll_run($runId);
    if (!$run) {
        return ['ok' => false, 'error' => 'Run not found.'];
    }
    $settings = payroll_settings((int) $run['company_id']);
    $validation = payroll_validate_run($run, $settings, $approverId);
    if ($validation['errors'] !== []) {
        return ['ok' => false, 'error' => implode(' ', $validation['errors'])];
    }

    $entries = payroll_accrual_entries($run, $settings);
    $debits = round(array_sum(array_map(static fn (array $entry): float => $entry['entry_type'] === 'debit' ? $entry['amount'] : 0, $entries)), 2);
    $credits = round(array_sum(array_map(static fn (array $entry): float => $entry['entry_type'] === 'credit' ? $entry['amount'] : 0, $entries)), 2);
    if (abs($debits - $credits) > 0.011) {
        return ['ok' => false, 'error' => 'Accrual journal does not balance (Dr ' . number_format($debits, 2) . ' vs Cr ' . number_format($credits, 2) . ').'];
    }

    $pdo = db();
    $pdo->beginTransaction();
    try {
        $voucherId = 0;
        if ((int) $settings['auto_post'] === 1) {
            $voucherId = create_voucher_with_entries([
                'company_id' => (int) $run['company_id'],
                'fiscal_year_id' => (int) $run['fiscal_year_id'],
                'voucher_no' => 'PAY-' . $run['period_label'] . '-' . $runId,
                'voucher_type' => 'journal',
                'voucher_date' => payroll_run_voucher_date($run),
                'source_type' => 'payroll_run',
                'source_id' => $runId,
                'total_amount' => $debits,
                'narration' => 'Payroll accrual for ' . $run['period_label'] . ' (' . count(payroll_run_lines($runId)) . ' employees).',
                'status' => 'posted',
                'posted_by' => $approverId,
            ], $entries);
        }

        // Advance recoveries reduce the loan balances now that the run is final.
        $recoveryLines = payroll_run_lines($runId);
        foreach ($recoveryLines as $line) {
            if ((float) $line['advance_deduction'] <= 0) {
                continue;
            }
            $trace = json_decode((string) $line['trace'], true) ?: [];
            foreach ((array) ($trace['loans'] ?? []) as $loanPlan) {
                $loanId = (int) ($loanPlan['loan_id'] ?? 0);
                $amount = (float) ($loanPlan['amount'] ?? 0);
                if ($loanId <= 0 || $amount <= 0) {
                    continue;
                }
                // Lock the loan row and record the ACTUALLY-APPLIED reduction,
                // not the (possibly stale) planned amount: a plan calculated
                // before an earlier run depleted the balance could exceed what
                // remains. Storing the real delta keeps the recovery txn honest
                // so a later reopen reverses exactly what was taken and never
                // over-restores the balance.
                $balStmt = $pdo->prepare('SELECT balance FROM payroll_loans WHERE id = :id FOR UPDATE');
                $balStmt->execute(['id' => $loanId]);
                $balanceBefore = round((float) ($balStmt->fetchColumn() ?: 0), 2);
                $applied = round(min($amount, max(0.0, $balanceBefore)), 2);
                if ($applied <= 0) {
                    continue;
                }
                $newBalance = round($balanceBefore - $applied, 2);
                $pdo->prepare("UPDATE payroll_loans SET balance = :nb,
                        status = IF(:nb2 <= 0.004, 'settled', status) WHERE id = :id")
                    ->execute(['nb' => $newBalance, 'nb2' => $newBalance, 'id' => $loanId]);
                $pdo->prepare('INSERT INTO payroll_loan_txns (loan_id, run_id, txn_type, amount, txn_date, voucher_id, notes)
                        VALUES (:loan, :run, \'recovery\', :amt, :dt, :vid, :notes)')
                    ->execute([
                        'loan' => $loanId, 'run' => $runId, 'amt' => $applied,
                        'dt' => (string) ($run['pay_date'] ?? date('Y-m-d')),
                        'vid' => $voucherId ?: null,
                        'notes' => 'Recovered in payroll ' . $run['period_label'],
                    ]);
            }
        }

        if (payroll_run_kind($run) === 'part') {
            payroll_part_open_advances($run, $voucherId);
        }

        $pdo->prepare("UPDATE payroll_runs SET status = :status, approved_by = :by, approved_at = NOW(),
                accrual_voucher_id = :vid, posted_at = IF(:vid2 > 0, NOW(), posted_at) WHERE id = :id")
            ->execute([
                'status' => $voucherId > 0 ? 'posted' : 'approved',
                'by' => $approverId, 'vid' => $voucherId ?: null, 'vid2' => $voucherId, 'id' => $runId,
            ]);
        $pdo->commit();
        return ['ok' => true, 'voucher_id' => $voucherId, 'warnings' => $validation['warnings']];
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return ['ok' => false, 'error' => $exception->getMessage()];
    }
}

/**
 * Post the accrual voucher for a run that reached approved/posted/paid WITHOUT
 * one — the case where auto-post was off at approval time, which otherwise left
 * the salary expense, TDS and payables unposted (only the payment voucher, if
 * any, was in the books). Idempotent: refuses when an accrual already exists.
 * Does NOT touch loan recoveries (those already ran at approval time).
 * Returns ['ok'=>bool, 'error'=>?string, 'voucher_id'=>int].
 */
function payroll_post_accrual(int $runId, int $userId): array
{
    $run = payroll_run($runId);
    if (!$run) {
        return ['ok' => false, 'error' => 'Run not found.', 'voucher_id' => 0];
    }
    if (!in_array((string) $run['status'], ['approved', 'posted', 'paid'], true)) {
        return ['ok' => false, 'error' => 'Only an approved, posted or paid run can post its accrual.', 'voucher_id' => 0];
    }
    if ((int) ($run['accrual_voucher_id'] ?? 0) > 0) {
        return ['ok' => false, 'error' => 'The accrual voucher is already posted for this run.', 'voucher_id' => 0];
    }
    $settings = payroll_settings((int) $run['company_id']);
    foreach ([
        'salary_expense_ledger_id' => 'Salary expense',
        'salary_payable_ledger_id' => 'Salary payable',
        'tds_payable_ledger_id' => 'Income tax (TDS) payable',
    ] as $key => $label) {
        if ((int) ($settings[$key] ?? 0) <= 0) {
            return ['ok' => false, 'error' => $label . ' ledger is not mapped in Payroll Settings.', 'voucher_id' => 0];
        }
    }
    $entries = payroll_accrual_entries($run, $settings);
    $debits = round(array_sum(array_map(static fn (array $e): float => $e['entry_type'] === 'debit' ? $e['amount'] : 0, $entries)), 2);
    $credits = round(array_sum(array_map(static fn (array $e): float => $e['entry_type'] === 'credit' ? $e['amount'] : 0, $entries)), 2);
    if (abs($debits - $credits) > 0.011) {
        return ['ok' => false, 'error' => 'Accrual journal does not balance (Dr ' . number_format($debits, 2) . ' vs Cr ' . number_format($credits, 2) . ').', 'voucher_id' => 0];
    }
    $pdo = db();
    // Self-heal: adopt an orphan accrual voucher left by a previous partial
    // failure (voucher committed, run row never stamped). Without this, the
    // idempotency guard above never fires and every retry dies on the
    // uniq_vouchers_source key with a cryptic SQLSTATE[23000].
    $orphanStmt = $pdo->prepare("SELECT id FROM vouchers
        WHERE source_type = 'payroll_run' AND source_id = :rid AND company_id = :cid LIMIT 1");
    $orphanStmt->execute(['rid' => $runId, 'cid' => (int) $run['company_id']]);
    $orphanId = (int) ($orphanStmt->fetchColumn() ?: 0);
    if ($orphanId > 0) {
        $pdo->prepare("UPDATE payroll_runs SET accrual_voucher_id = :vid, posted_at = COALESCE(posted_at, NOW()),
                status = IF(status = 'approved', 'posted', status) WHERE id = :id")
            ->execute(['vid' => $orphanId, 'id' => $runId]);
        return ['ok' => true, 'error' => null, 'voucher_id' => $orphanId];
    }
    // Voucher + run stamp commit together so a mid-flight failure can never
    // strand a voucher the run does not know about.
    $ownsTransaction = !$pdo->inTransaction();
    if ($ownsTransaction) {
        $pdo->beginTransaction();
    }
    try {
        $voucherId = create_voucher_with_entries([
            'company_id' => (int) $run['company_id'],
            'fiscal_year_id' => (int) $run['fiscal_year_id'],
            'voucher_no' => 'PAY-' . $run['period_label'] . '-' . $runId,
            'voucher_type' => 'journal',
            'voucher_date' => payroll_run_voucher_date($run),
            'source_type' => 'payroll_run',
            'source_id' => $runId,
            'total_amount' => $debits,
            'narration' => 'Payroll accrual for ' . $run['period_label'] . ' (' . count(payroll_run_lines($runId)) . ' employees).',
            'status' => 'posted',
            'posted_by' => $userId,
        ], $entries);
        $pdo->prepare("UPDATE payroll_runs SET accrual_voucher_id = :vid, posted_at = COALESCE(posted_at, NOW()),
                status = IF(status = 'approved', 'posted', status) WHERE id = :id")
            ->execute(['vid' => $voucherId, 'id' => $runId]);
        if ($ownsTransaction) {
            $pdo->commit();
        }
        return ['ok' => true, 'error' => null, 'voucher_id' => $voucherId];
    } catch (Throwable $exception) {
        if ($ownsTransaction && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return ['ok' => false, 'error' => $exception->getMessage(), 'voucher_id' => 0];
    }
}

/** Salary payment voucher: Dr Salary Payable / Cr Bank. Marks the run paid. */
function payroll_record_payment(int $runId, int $userId, string $paymentDate = ''): array
{
    $run = payroll_run($runId);
    if (!$run || !in_array((string) $run['status'], ['approved', 'posted'], true)) {
        return ['ok' => false, 'error' => 'Only an approved/posted run can be paid.'];
    }
    $settings = payroll_settings((int) $run['company_id']);
    if ((int) ($settings['bank_ledger_id'] ?? 0) <= 0 || (int) ($settings['salary_payable_ledger_id'] ?? 0) <= 0) {
        return ['ok' => false, 'error' => 'Map the bank and salary payable ledgers in Payroll Settings first.'];
    }
    // Pay employees their net only; other-deduction balances remain in the
    // salary payable ledger until remitted to the third party separately.
    $lines = payroll_run_lines($runId);
    $amount = round(array_sum(array_map(static fn (array $l): float => (float) $l['net_pay'], $lines)), 2);
    if ($amount <= 0) {
        return ['ok' => false, 'error' => 'Nothing payable on this run.'];
    }
    $paymentDate = $paymentDate !== '' ? $paymentDate : date('Y-m-d');
    // The cash truly moves on the payment date, so it is NEVER clamped into the
    // run's fiscal year (unlike the accrual) — but a last-period (Ashadh) run is
    // usually paid a few days into the NEXT Nepali year, which may not be set up
    // yet. Catch that here with an actionable message instead of the posting
    // engine's generic refusal.
    if (!fiscal_year_for_date((int) $run['company_id'], $paymentDate)) {
        return ['ok' => false, 'error' => 'The payment date ' . $paymentDate . ' is not inside any fiscal year of this company — a last-month salary is usually paid in the NEXT fiscal year. Create/open that fiscal year first (Accounting → Fiscal Years), or pick a payment date inside an existing year.'];
    }
    try {
        $voucherId = create_voucher_with_entries([
            'company_id' => (int) $run['company_id'],
            'fiscal_year_id' => (int) $run['fiscal_year_id'],
            'voucher_no' => 'PAYOUT-' . $run['period_label'] . '-' . $runId,
            'voucher_type' => 'payment',
            'voucher_date' => $paymentDate,
            'source_type' => 'payroll_payment',
            'source_id' => $runId,
            'total_amount' => $amount,
            'narration' => 'Salary payment for ' . $run['period_label'] . '.',
            'status' => 'posted',
            'posted_by' => $userId,
        ], [
            ['ledger_id' => (int) $settings['salary_payable_ledger_id'], 'entry_type' => 'debit', 'amount' => $amount, 'memo' => 'Salary payable settled'],
            ['ledger_id' => (int) $settings['bank_ledger_id'], 'entry_type' => 'credit', 'amount' => $amount, 'memo' => 'Bank payment'],
        ]);
        db()->prepare("UPDATE payroll_runs SET status = 'paid', payment_voucher_id = :vid, paid_at = NOW() WHERE id = :id")
            ->execute(['vid' => $voucherId, 'id' => $runId]);
        return ['ok' => true, 'voucher_id' => $voucherId, 'amount' => $amount];
    } catch (Throwable $exception) {
        return ['ok' => false, 'error' => (string) $exception->getCode() === '23000'
            ? 'This run already has a payment voucher.' : $exception->getMessage()];
    }
}

/**
 * Reopen an approved / posted / paid run back to 'calculated' so its salary
 * sheet can be corrected, then re-approved and re-posted. This is the controlled
 * counterpart to posting — the payroll module's own reversal, the very thing the
 * cancel path tells posted runs to use. In one transaction it:
 *   1. reverses the advance/loan recoveries this run made (adds the recovered
 *      amount back, reactivates settled loans) and deletes the recovery ledger
 *      rows, so a later re-post never double-recovers;
 *   2. deletes the run's payment and accrual vouchers — their entries cascade on
 *      the FK, which also frees the uniq_vouchers_source / voucher_no keys so the
 *      corrected re-post reuses the same numbers cleanly;
 *   3. resets the run header to an editable calculated state.
 * Every existing posting guard still applies first: a reconciled bank entry, a
 * locked period or a closed fiscal year blocks the reopen with the voucher
 * engine's own message. A correction reason (>= 10 chars) is required for audit.
 * Returns ['ok'=>bool, 'error'=>?string, 'reversed_vouchers'=>int, 'later_posted'=>int].
 */
function payroll_reopen_run(int $runId, int $userId, string $reason): array
{
    $run = payroll_run($runId);
    if (!$run) {
        return ['ok' => false, 'error' => 'Run not found.'];
    }
    if (!in_array((string) $run['status'], ['approved', 'posted', 'paid'], true)) {
        return ['ok' => false, 'error' => 'Only an approved, posted or paid run can be reopened. Draft and calculated runs are already editable.'];
    }
    $reason = trim($reason);
    if (mb_strlen($reason) < 10) {
        return ['ok' => false, 'error' => 'Give a correction reason of at least 10 characters — it is kept in the audit trail.'];
    }
    $companyId = (int) $run['company_id'];
    $given = payroll_run_kind($run) === 'part' ? payroll_part_advances($runId) : [];
    foreach ($given as $advance) {
        if ((int) $advance['taken_back'] > 0) {
            return ['ok' => false, 'error' => 'The salary run of this month has already taken this payment back. Reopen that salary run first, then this one.'];
        }
    }

    // Gather the vouchers this run posted (payment first, then accrual) and run
    // every one through the shared mutation guard BEFORE touching anything, so a
    // reconciled / period-locked / year-closed voucher aborts the whole reopen
    // cleanly rather than half-reversing it.
    $voucherIds = [];
    foreach (['payment_voucher_id', 'accrual_voucher_id'] as $column) {
        $voucherId = (int) ($run[$column] ?? 0);
        if ($voucherId <= 0) {
            continue;
        }
        $vStmt = db()->prepare('SELECT * FROM vouchers WHERE id = :id AND company_id = :cid LIMIT 1');
        $vStmt->execute(['id' => $voucherId, 'cid' => $companyId]);
        $voucher = $vStmt->fetch();
        if (!$voucher) {
            continue; // already gone — tolerate and keep going
        }
        // Payroll sources are module-guarded against ad-hoc register deletes;
        // reopen IS the payroll module's own reversal, so it may pass its own
        // sources while every other guard (reconciled, locked, closed) holds.
        $blocker = voucher_mutation_blocker((array) $voucher, ['payroll_run', 'payroll_payment']);
        if ($blocker !== null) {
            return ['ok' => false, 'error' => $blocker];
        }
        $voucherIds[] = $voucherId;
    }

    // Later posted runs in the same year withheld tax on top of THIS run's figures
    // (year-to-date base), so they should be recalculated after the correction.
    // This is a warning, not a blocker.
    $laterStmt = db()->prepare("SELECT COUNT(*) FROM payroll_runs
        WHERE company_id = :cid AND fiscal_year_id = :fy AND period_no > :p
          AND status IN ('approved', 'posted', 'paid')");
    $laterStmt->execute(['cid' => $companyId, 'fy' => (int) $run['fiscal_year_id'], 'p' => (int) $run['period_no']]);
    $laterPosted = (int) $laterStmt->fetchColumn();

    $pdo = db();
    $ownsTransaction = !$pdo->inTransaction();
    if ($ownsTransaction) {
        $pdo->beginTransaction();
    }
    try {
        // Re-read the run under a row lock so a concurrent double-submit cannot
        // reverse the same recoveries or delete the same vouchers twice: the
        // second caller blocks here, then sees 'calculated' and aborts.
        $lockStmt = $pdo->prepare('SELECT status FROM payroll_runs WHERE id = :id FOR UPDATE');
        $lockStmt->execute(['id' => $runId]);
        $lockedStatus = (string) ($lockStmt->fetchColumn() ?: '');
        if (!in_array($lockedStatus, ['approved', 'posted', 'paid'], true)) {
            if ($ownsTransaction) {
                $pdo->rollBack();
            }
            return ['ok' => false, 'error' => 'This run was already reopened or changed by another action. Reload the page and try again.'];
        }

        // 1. Reverse this run's advance/loan recoveries: return each recovered
        //    amount to its loan (capped at the loan principal as a safety net for
        //    legacy over-recorded rows) and reactivate a loan that the recovery
        //    had settled, then delete the recovery rows so re-posting recovers once.
        $recStmt = $pdo->prepare("SELECT loan_id, amount FROM payroll_loan_txns
            WHERE run_id = :run AND txn_type = 'recovery'");
        $recStmt->execute(['run' => $runId]);
        foreach ($recStmt->fetchAll(PDO::FETCH_ASSOC) as $recovery) {
            $pdo->prepare("UPDATE payroll_loans
                    SET balance = LEAST(principal, balance + :amt), status = IF(status = 'settled', 'active', status)
                    WHERE id = :id")
                ->execute(['amt' => (float) $recovery['amount'], 'id' => (int) $recovery['loan_id']]);
        }
        $pdo->prepare("DELETE FROM payroll_loan_txns WHERE run_id = :run AND txn_type = 'recovery'")
            ->execute(['run' => $runId]);

        // Part salary: the advance it gave goes away with it.
        foreach ($given as $advance) {
            $pdo->prepare('DELETE FROM payroll_loan_txns WHERE loan_id = ?')->execute([(int) $advance['id']]);
            $pdo->prepare('DELETE FROM payroll_loans WHERE id = ?')->execute([(int) $advance['id']]);
        }

        // 2. Delete the run's vouchers (entries cascade; frees the source-unique
        //    and voucher_no keys for a clean corrected re-post).
        foreach ($voucherIds as $voucherId) {
            $pdo->prepare('DELETE FROM vouchers WHERE id = :id AND company_id = :cid')
                ->execute(['id' => $voucherId, 'cid' => $companyId]);
        }

        // 3. Reset the run header to an editable calculated state.
        $pdo->prepare("UPDATE payroll_runs SET status = 'calculated',
                approved_by = NULL, approved_at = NULL, accrual_voucher_id = NULL, posted_at = NULL,
                payment_voucher_id = NULL, paid_at = NULL
            WHERE id = :id")->execute(['id' => $runId]);

        if ($ownsTransaction) {
            $pdo->commit();
        }
        return ['ok' => true, 'reversed_vouchers' => count($voucherIds), 'later_posted' => $laterPosted,
            'was_paid' => (string) $run['status'] === 'paid'];
    } catch (Throwable $exception) {
        if ($ownsTransaction && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return ['ok' => false, 'error' => $exception->getMessage()];
    }
}
