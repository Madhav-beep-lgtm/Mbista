<?php
declare(strict_types=1);
require_once __DIR__ . '/../../app/bootstrap.php';
require_once __DIR__ . '/../../app/accounting_module_repair.php';

require_once __DIR__ . '/../../app/reports_engine.php';
require_once __DIR__ . '/../../app/jewellery_engine.php';
require_once __DIR__ . '/../../app/jewellery_aml.php';
require_once __DIR__ . '/../../app/mailer.php';
require_staff_admin_or_client_books();
require_company_context();
$repairErrors = accounting_module_repair_database();

$pageTitle = 'Reports Center';
$pageSubtitle = '';
$pageHero = false;
$company = current_company();
$companyId = (int) ($company['id'] ?? 0);
$companyBusinessType = company_accounting_business_type($companyId);
$companyBusinessProfile = accounting_business_profile($companyBusinessType);
$currentUser = current_user();
$userId = (int) ($currentUser['id'] ?? 0);
$currencySymbol = site_currency_symbol();

// ---------------------------------------------------------------------------
// Report registry.
// ---------------------------------------------------------------------------
$reportRegistry = rc_report_registry();
$allowedReportKeys = array_keys($reportRegistry);
$allowedReportKeys = array_values(array_filter($allowedReportKeys, static fn(string $key): bool => company_module_enabled(company_report_module($key) ?? '', $companyId)));
if (!($companyBusinessProfile['show_inventory'] ?? false)) {
    $allowedReportKeys = array_values(array_diff($allowedReportKeys, ['inventory-summary', 'stock-ledger', 'stock-movement', 'stock-valuation', 'nrv-report', 'inventory-gl-reconciliation']));
}
if (!($companyBusinessProfile['show_manufacturing'] ?? false)) {
    $allowedReportKeys = array_values(array_diff($allowedReportKeys, ['manufacturing-statement', 'manufacturing-cost', 'manufacturing-wip', 'production-variance']));
}
// Fixed-asset reports (register / depreciation / asset-GL reconciliation) apply
// to every company, so they are not gated by the trading/manufacturing profile.
$allowedReportRegistry = array_intersect_key($reportRegistry, array_flip($allowedReportKeys));
if (!jewellery_enabled_for_company($companyId) || !user_can_do('jewellery', 'post')) {
    unset($allowedReportRegistry['jewellery-aml-register']);
}

// ---------------------------------------------------------------------------
// Filters.
// ---------------------------------------------------------------------------
$reportId = (string) ($_GET['report'] ?? 'trial-balance');
if (in_array($reportId, ['consolidated-salary-sheet', 'employee-ytd-statement'], true)) {
    $reportId = 'salary-sheet'; // both became the totals of the Salary Sheet
}
if (!isset($allowedReportRegistry[$reportId])) {
    $reportId = array_key_first($allowedReportRegistry) ?: 'trial-balance';
}

$fiscalYears = fiscal_years_for_company($companyId, false);
$fiscalYearId = (int) current_fiscal_year_id();
$selectedFiscalYear = null;
foreach ($fiscalYears as $fiscalYearRow) {
    if ((int) $fiscalYearRow['id'] === $fiscalYearId) {
        $selectedFiscalYear = $fiscalYearRow;
        break;
    }
}
if (!$selectedFiscalYear && $fiscalYears !== []) {
    $selectedFiscalYear = $fiscalYears[0];
    $fiscalYearId = (int) $selectedFiscalYear['id'];
}

// STRICT AD date check: the value must round-trip exactly (rejects rolled-over
// impossibilities like 2084-03-32) and sit in a plausible AD range — a BS
// string such as 2084-03-15 must never be compared against AD periods.
$isValidDate = static function (string $value): bool {
    if ($value === '') {
        return false;
    }
    $dt = DateTimeImmutable::createFromFormat('Y-m-d', $value);
    return $dt instanceof DateTimeImmutable
        && $dt->format('Y-m-d') === $value
        && $value >= '1990-01-01' && $value <= '2060-12-31';
};
$fromRequested = trim((string) ($_GET['from'] ?? ''));
$toRequested = trim((string) ($_GET['to'] ?? ''));
$dateFilterNotice = '';
$fyClampStart = (string) ($selectedFiscalYear['start_date'] ?? '');
$fyClampEnd = (string) ($selectedFiscalYear['end_date'] ?? '');
$fromDate = $fromRequested;
$toDate = $toRequested;
if (($fromRequested !== '' && !$isValidDate($fromRequested)) || ($toRequested !== '' && !$isValidDate($toRequested))) {
    $dateFilterNotice = 'The supplied dates could not be read as valid calendar dates — showing the full fiscal year instead.';
    $fromDate = '';
    $toDate = '';
}
if (!$isValidDate($fromDate)) {
    $fromDate = $fyClampStart !== '' ? $fyClampStart : date('Y') . '-01-01';
}
if (!$isValidDate($toDate)) {
    $toDate = $fyClampEnd !== '' ? $fyClampEnd : date('Y') . '-12-31';
}
if ($fromDate > $toDate) {
    [$fromDate, $toDate] = [$toDate, $fromDate];
}
// Date filters can never leave the selected fiscal year. A range that lies
// entirely outside it (stale filters from a previously selected year, an old
// bookmark) RESETS to the full year; a partially-outside range is clamped.
// Either way the user is told what happened instead of silently seeing
// different dates than requested.
if ($fyClampStart !== '' && $fyClampEnd !== '') {
    if ($toDate < $fyClampStart || $fromDate > $fyClampEnd) {
        $dateFilterNotice = 'The requested period ' . $fromDate . ' to ' . $toDate . ' lies outside fiscal year ' . ($selectedFiscalYear['label'] ?? '') . ' (' . $fyClampStart . ' to ' . $fyClampEnd . ') — showing the full fiscal year instead.';
        $fromDate = $fyClampStart;
        $toDate = $fyClampEnd;
    } else {
        $fromClamped = max($fyClampStart, min($fromDate, $fyClampEnd));
        $toClamped = max($fyClampStart, min($toDate, $fyClampEnd));
        if ($fromClamped !== $fromDate || $toClamped !== $toDate) {
            $dateFilterNotice = 'The requested period was adjusted to stay inside fiscal year ' . ($selectedFiscalYear['label'] ?? '') . ': showing ' . $fromClamped . ' to ' . $toClamped . '.';
        }
        $fromDate = $fromClamped;
        $toDate = $toClamped;
    }
}

$voucherType = '';
$ledgerFilterId = in_array($reportId, ['ledger-report', 'bills-outstanding', 'cash-book'], true) ? (int) ($_GET['ledger_id'] ?? 0) : 0;
$groupFilterId = $reportId === 'group-report' ? (int) ($_GET['group_id'] ?? 0) : 0;
$itemFilterId = $reportId === 'stock-ledger' ? (int) ($_GET['item_id'] ?? 0) : 0;
$businessType = $companyBusinessType;
$subsidiaries = child_companies_for_company($companyId);
$scopeCompanyId = $companyId;

// Reporting dimensions (Branch / Department / Cost centre) captured on
// vouchers. Options are the distinct values actually used, so the filters
// only appear once dimension data exists for the scoped company.
$dimensionLabels = ['location' => 'Branch / Location', 'department' => 'Department / Project', 'cost_centre' => 'Cost Centre'];
$dimensionDefaults = [
    'location' => ['Head Office', 'Branch Office', 'Client Site'],
    'department' => ['Accounts & Finance', 'Administration', 'Operations', 'Consulting', 'Training', 'Sales & Marketing'],
    'cost_centre' => ['General', 'Accounting Services', 'Advisory', 'Training', 'Administration'],
];
$dimensionOptions = [];
$dimensionFilters = [];
$supportsDimensions = in_array($reportId, ['trial-balance', 'profit-loss', 'balance-sheet', 'ledger-report', 'group-report'], true);
foreach ($dimensionLabels as $dimColumn => $dimLabel) {
    try {
        $dimStmt = db()->prepare("SELECT DISTINCT {$dimColumn} FROM vouchers WHERE company_id = :cid AND {$dimColumn} IS NOT NULL AND {$dimColumn} <> '' ORDER BY {$dimColumn} ASC");
        $dimStmt->execute(['cid' => $scopeCompanyId]);
        $values = array_map('strval', $dimStmt->fetchAll(PDO::FETCH_COLUMN));
    } catch (Throwable $exception) {
        $values = [];
    }
    if ($dimColumn === 'cost_centre' && column_exists('voucher_entries', 'cost_centre')) {
        $lineDims = db()->prepare("SELECT DISTINCT e.cost_centre FROM voucher_entries e INNER JOIN vouchers v ON v.id = e.voucher_id WHERE v.company_id = ? AND e.cost_centre IS NOT NULL AND e.cost_centre <> ''");
        $lineDims->execute([$companyId]);
        $values = array_merge($values, $lineDims->fetchAll(PDO::FETCH_COLUMN));
    }
    $values = array_values(array_unique(array_merge($dimensionDefaults[$dimColumn], $values)));
    sort($values);
    $dimensionOptions[$dimColumn] = $values;
    $selected = trim((string) ($_GET['dim_' . $dimColumn] ?? ''));
    if ($supportsDimensions && $selected !== '' && in_array($selected, $values, true)) {
        $dimensionFilters[$dimColumn] = $selected;
    }
}

// Salary Sheet: the total till today, the total for any dates, or one payroll run.
$payrollRunOptions = [];
$payrollRunFilter = 0;
$payrollShow = '';
$payrollEmployees = [];
$payrollEmployeeId = 0;
if ($reportId === 'salary-sheet' && table_exists('payroll_runs')) {
    require_once __DIR__ . '/../../app/payroll_engine.php';
    $payrollShow = (string) ($_GET['payroll_run'] ?? '');
    $requestedPayrollRun = ctype_digit($payrollShow) ? (int) $payrollShow : 0;
    $payrollRunsStmt = db()->prepare("SELECT r.*, fy.label AS year_label FROM payroll_runs r INNER JOIN fiscal_years fy ON fy.id = r.fiscal_year_id
        WHERE r.company_id = ? AND r.status <> 'cancelled' AND (r.fiscal_year_id = ? OR r.id = ?) ORDER BY r.fiscal_year_id, r.period_no, r.id");
    $payrollRunsStmt->execute([$scopeCompanyId, $fiscalYearId, $requestedPayrollRun]);
    $payrollRunOptions = $payrollRunsStmt->fetchAll();
    foreach ($payrollRunOptions as $payrollRunOption) {
        if ((int) $payrollRunOption['id'] === $requestedPayrollRun) {
            $payrollRunFilter = $requestedPayrollRun;
            [$fromDate, $toDate] = payroll_run_range($payrollRunOption);
            $dateFilterNotice = '';
        }
    }
    if ($payrollRunFilter === 0) {
        $payrollShow = $payrollShow === 'range' || ($payrollShow !== 'today' && ($fromRequested !== '' || $toRequested !== '')) ? 'range' : 'today';
        if ($payrollShow === 'today') {
            $fromDate = $fyClampStart !== '' ? $fyClampStart : $fromDate;
            $toDate = max($fromDate, $fyClampEnd !== '' ? min(date('Y-m-d'), $fyClampEnd) : date('Y-m-d'));
            $dateFilterNotice = '';
        }
    }
    $payrollEmployees = payroll_company_employees($scopeCompanyId, false);
    $payrollEmployeeId = in_array((int) ($_GET['payroll_employee'] ?? 0), array_map('intval', array_column($payrollEmployees, 'id')), true) ? (int) $_GET['payroll_employee'] : 0;
}

// Notes to Accounts: numbered narrative notes stored per company + fiscal
// year + report, shown under the statement on screen and in print.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && (string) ($_POST['action'] ?? '') === 'save_report_notes') {
    verify_csrf();
    $noteNos = array_values((array) ($_POST['note_no'] ?? []));
    $noteBodies = array_values((array) ($_POST['note_body'] ?? []));
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $pdo->prepare('DELETE FROM report_notes WHERE company_id = :cid AND fiscal_year_id = :fy AND report_key = :rk')
            ->execute(['cid' => $scopeCompanyId, 'fy' => $fiscalYearId, 'rk' => $reportId]);
        $insertNote = $pdo->prepare('INSERT INTO report_notes (company_id, fiscal_year_id, report_key, note_no, body, updated_by)
            VALUES (:cid, :fy, :rk, :no, :body, :by)
            ON DUPLICATE KEY UPDATE body = VALUES(body), updated_by = VALUES(updated_by)');
        $savedNotes = 0;
        foreach ($noteBodies as $index => $rawBody) {
            $body = trim((string) $rawBody);
            if ($body === '') {
                continue;
            }
            $noteNo = trim((string) ($noteNos[$index] ?? ''));
            if ($noteNo === '') {
                $noteNo = (string) ($savedNotes + 1);
            }
            $insertNote->execute([
                'cid' => $scopeCompanyId,
                'fy' => $fiscalYearId,
                'rk' => $reportId,
                'no' => mb_substr($noteNo, 0, 10),
                'body' => $body,
                'by' => $userId,
            ]);
            $savedNotes++;
        }
        $pdo->commit();
        flash('success', $savedNotes > 0 ? 'Notes to Accounts saved (' . $savedNotes . ').' : 'Notes to Accounts cleared.');
    } catch (Throwable $exception) {
        $pdo->rollBack();
        flash('error', 'Could not save notes: ' . $exception->getMessage());
    }
    $queryString = http_build_query($_GET);
    redirect('admin/reports-center.php' . ($queryString !== '' ? '?' . $queryString : ''));
}

$reportNotes = [];
if (table_exists('report_notes')) {
    $notesStmt = db()->prepare('SELECT note_no, body FROM report_notes WHERE company_id = :cid AND fiscal_year_id = :fy AND report_key = :rk ORDER BY LENGTH(note_no) ASC, note_no ASC');
    $notesStmt->execute(['cid' => $scopeCompanyId, 'fy' => $fiscalYearId, 'rk' => $reportId]);
    $reportNotes = $notesStmt->fetchAll();
}

$compareEnabled = (string) ($_GET['compare'] ?? '') === '1';
$compareFrom = trim((string) ($_GET['cfrom'] ?? ''));
$compareTo = trim((string) ($_GET['cto'] ?? ''));
if (!$isValidDate($compareFrom) || !$isValidDate($compareTo)) {
    $periodDays = max(1, (int) (new DateTimeImmutable($fromDate))->diff(new DateTimeImmutable($toDate))->days + 1);
    $compareTo = (new DateTimeImmutable($fromDate))->modify('-1 day')->format('Y-m-d');
    $compareFrom = (new DateTimeImmutable($compareTo))->modify('-' . ($periodDays - 1) . ' days')->format('Y-m-d');
}

function rc_url(array $overrides = []): string
{
    $params = array_merge($_GET, $overrides);
    foreach ($params as $key => $value) {
        if ($value === null || $value === '') {
            unset($params[$key]);
        }
    }
    $query = http_build_query($params);
    return url('admin/reports-center.php' . ($query !== '' ? '?' . $query : ''));
}

$generatorContext = [
    'currency' => $currencySymbol,
    'org_default' => $companyBusinessType,
    'vtype' => $voucherType,
    'group_id' => $groupFilterId,
    'ledger_id' => $ledgerFilterId,
    'item_id' => $itemFilterId,
    'biz' => $businessType,
    'company_id' => $scopeCompanyId,
    'dims' => $dimensionFilters,
    'hide_zero' => ($_GET['hide_zero'] ?? '') === '1',
    'payroll_run' => $payrollRunFilter,
    'payroll_employee' => $payrollEmployeeId,
    // Temporary (income/expense) accounts reset at this boundary; prior
    // years' P&L reports as Retained Earnings b/f — see rc_ledger_balances.
    'fy_start' => (string) ($selectedFiscalYear['start_date'] ?? ''),
    'company_name' => $scopeCompanyId === $companyId ? (string) ($company['name'] ?? '') : '',
    'subsidiaries' => $scopeCompanyId === $companyId ? array_map(static fn (array $row): array => ['id' => (int) $row['id'], 'name' => (string) $row['name']], $subsidiaries) : [],
];
if ($generatorContext['company_name'] === '') {
    foreach ($subsidiaries as $subsidiary) {
        if ((int) $subsidiary['id'] === $scopeCompanyId) {
            $generatorContext['company_name'] = (string) $subsidiary['name'];
        }
    }
}

$report = rc_generate($reportId, $scopeCompanyId, $fromDate, $toDate, $generatorContext);
// Comparative reports are the ONE sanctioned way to look at another period:
// the comparison year is chosen separately, labelled separately, and resolves
// its own fiscal-year boundary so its P&L accounts reset at the right date.
$compareContext = $generatorContext;
if ($compareEnabled) {
    $compareFy = fiscal_year_for_date($scopeCompanyId, $compareFrom);
    $compareContext['fy_start'] = (string) ($compareFy['start_date'] ?? '');
}
$compareContext['payroll_run'] = 0; // another period is another run
$compareReport = $compareEnabled ? rc_generate($reportId, $scopeCompanyId, $compareFrom, $compareTo, $compareContext) : null;
[$reportLabel, $reportDescription, $reportIcon] = $reportRegistry[$reportId];

// ---------------------------------------------------------------------------
// CSV export.
// ---------------------------------------------------------------------------
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    require_permission('reports', 'export');
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $reportId . '-' . $fromDate . '-to-' . $toDate . '.csv"');
    $out = fopen('php://output', 'w');
    $report = rc_without_blank_code($report);
    fputcsv($out, [$reportLabel . ' — ' . ($company['name'] ?? '') . ' — ' . app_date_range($fromDate, $toDate)], ',', '"', '\\');
    fputcsv($out, array_map(static fn (array $col): string => ($col[2] !== '' ? $col[2] . ' ' : '') . $col[0], $report['columns']), ',', '"', '\\');
    foreach ($report['rows'] as $row) {
        fputcsv($out, rc_csv_cells(rc_row_cells($row)), ',', '"', '\\');
    }
    if ($report['totals'] !== null) {
        fputcsv($out, rc_csv_cells($report['totals']), ',', '"', '\\');
    }
    security_event('report_exported', 'success', 'Report exported: ' . $reportLabel . ' (CSV).', $companyId, $userId);
    fclose($out);
    exit;
}

// ---------------------------------------------------------------------------
// Print / PDF view (standalone, browser print dialog handles PDF).
// ---------------------------------------------------------------------------
$hasGroups = rc_has_group_columns($report);
// Reports read posted vouchers only. Say what that leaves out, on screen, so
// an entry still waiting for approval is not taken for a missing one.
$unposted = in_array($reportId, ['trial-balance', 'profit-loss', 'balance-sheet', 'cash-flow', 'ledger-report', 'group-report'], true)
    ? rc_unposted_summary($scopeCompanyId, $fromDate, $toDate)
    : ['waiting' => 0, 'waiting_amount' => 0.0, 'draft' => 0, 'draft_amount' => 0.0];
$hasHierarchy = (bool) array_filter($report['rows'] ?? [], static fn (array $row): bool => isset($row['meta']['level']));

$reportMeta = [
    'company_id' => $scopeCompanyId,
    'report_label' => $reportLabel,
    'company_name' => (string) ($generatorContext['company_name'] ?: ($company['name'] ?? app_name())),
    'from' => $fromDate,
    'to' => $toDate,
    'fiscal_label' => (string) ($selectedFiscalYear['label'] ?? ''),
    'branch' => (string) ($dimensionFilters['location'] ?? 'Head Office')
        . (isset($dimensionFilters['department']) ? ' / ' . $dimensionFilters['department'] : '')
        . (isset($dimensionFilters['cost_centre']) ? ' / ' . $dimensionFilters['cost_centre'] : ''),
    'currency_code' => trim($currencySymbol, ' .') !== '' ? rtrim(trim($currencySymbol), '. ') : 'NPR',
    'generated_by' => (string) ($currentUser['name'] ?? 'System'),
    'pdf_url' => rc_url(['view' => 'print']),
    'excel_url' => rc_url(['export' => 'xlsx']),
];
// Email as PDF: the report on screen, attached to an email.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && (string) ($_POST['action'] ?? '') === 'email_report') {
    verify_csrf();
    require_permission('reports', 'export');
    $emailQuery = http_build_query($_GET);
    $emailBack = (string) ($_POST['return'] ?? '') === 'ledger' && $ledgerFilterId > 0
        ? 'admin/ledgers.php?ledger_id=' . $ledgerFilterId . '&from=' . $fromDate . '&to=' . $toDate
        : 'admin/reports-center.php' . ($emailQuery !== '' ? '?' . $emailQuery : '');
    // Clients may send only to themselves: this goes out in the firm's name.
    $emailTo = (string) ($currentUser['role'] ?? '') === 'customer'
        ? (string) ($currentUser['email'] ?? '')
        : trim((string) ($_POST['recipient'] ?? ''));
    if (!filter_var($emailTo, FILTER_VALIDATE_EMAIL)) {
        flash('error', 'Enter a valid email address.');
        redirect($emailBack);
    }
    $emailPeriod = date('d M Y', strtotime($fromDate)) . ' to ' . date('d M Y', strtotime($toDate));
    $emailSections = static function () use ($report, $reportLabel, $compareReport, $compareFrom, $compareTo): array {
        $sections = [action_report_pdf_section($report, $reportLabel)];
        if ($compareReport !== null) {
            $sections[] = action_report_pdf_section($compareReport, $reportLabel . ', ' . date('d M Y', strtotime($compareFrom)) . ' to ' . date('d M Y', strtotime($compareTo)));
        }

        return $sections;
    };
    $emailPdf = action_pdf_attachment($scopeCompanyId, $reportId . '-' . $fromDate . '-to-' . $toDate, $emailSections, $emailPeriod);
    if ($emailPdf === []) {
        flash('error', 'The PDF could not be made, so nothing was sent.');
        redirect($emailBack);
    }
    $emailName = trim((string) preg_replace('/^Account: /', '', (string) ($report['entity_line'] ?? ''))) ?: $reportLabel;
    $emailResult = action_email_send($emailTo, $emailName . ' - ' . $reportMeta['company_name'] . ' - ' . $emailPeriod, $reportLabel,
        '<p><strong>' . e($emailName) . '</strong> of <strong>' . e((string) $reportMeta['company_name']) . '</strong>, ' . e($emailPeriod) . ', is attached as PDF.</p>'
        . '<p>Sent by ' . e((string) ($currentUser['name'] ?? '')) . '.</p>', $emailPdf);
    security_event('report_emailed', !empty($emailResult['ok']) ? 'success' : 'failed', 'Report emailed: ' . $reportLabel . ' to ' . $emailTo . '.', $companyId, $userId);
    flash(!empty($emailResult['ok']) ? 'success' : 'error', !empty($emailResult['ok']) ? 'The PDF was sent to ' . $emailTo . '.' : 'The email could not be sent. Please try again in a few minutes.');
    redirect($emailBack);
}

// The section number ("5." on the Ledger Report) belongs to a BOUND SET of
// financial statements, where the reader flips between numbered sections. A
// report exported on its own is not section five of anything — the number
// only made people ask what the other four were. The bar keeps the report's
// name, which a printed page does need; the number stays off it.
$reportNumberedTitle = (string) ($report['title'] ?? $reportLabel);

// ---------------------------------------------------------------------------
// Excel export.
// ---------------------------------------------------------------------------
// "Export Excel" used to hand over the CSV above, which opens in Excel and is
// not a spreadsheet in any sense that matters: no heading, no borders, columns
// too narrow to read, and every figure stored as text so the one thing an
// accountant opens a report to do — select a column and read its total — does
// nothing. The workbook below is the same report the print view renders, with
// the same letterhead, the same emphasis on the same rows, and real numbers
// underneath. The CSV stays for anything that needs to be re-imported.
if (isset($_GET['export']) && $_GET['export'] === 'xlsx') {
    require_permission('reports', 'export');
    require_once __DIR__ . '/../../app/export_engine.php';
    $workbook = rc_workbook($report, $reportMeta + ['notes' => $reportNotes]);
    security_event('report_exported', 'success', 'Report exported: ' . $reportLabel . ' (Excel).', $companyId, $userId);
    export_xlsx(
        $reportId . '-' . $fromDate . '-to-' . $toDate . '.xlsx',
        $workbook['rows'],
        $workbook['sheet'],
        $workbook['widths'],
        $workbook['options']
    );
}

if (isset($_GET['view']) && $_GET['view'] === 'print') {
    // The print view carries the full report — it must not bypass the export
    // permission the CSV path enforces.
    require_permission('reports', 'export');
    ?><!doctype html>
    <html lang="en">
    <head>
        <meta charset="utf-8">
        <title><?= e($reportNumberedTitle) ?> | <?= e(statement_company_name((string) $reportMeta['company_name'])) ?></title>
        <style>
            body { font-family: "Inter", "Segoe UI", system-ui, sans-serif; margin: 30px; color: #16263e; }
            /* Full border now that nothing sits on top of it. */
            .rpt-letterhead { display: flex; justify-content: space-between; gap: 16px; padding: 14px; border: 1px solid #d7dfeb; border-radius: 4px 4px 0 0; }
            .rpt-company { color: #16325d; font-weight: 800; font-size: 13px; letter-spacing: 0.02em; }
            .rpt-title { font-weight: 700; font-size: 15px; margin-top: 2px; }
            .rpt-entity { font-weight: 600; font-size: 12.5px; margin-top: 2px; }
            .rpt-period { color: #55657e; font-size: 12px; margin-top: 3px; }
            .rpt-meta { text-align: right; font-size: 11.5px; color: #55657e; display: grid; gap: 3px; align-content: start; }
            .rpt-meta em { font-style: normal; color: #8494ab; }
            .rc-table { width: 100%; border-collapse: collapse; font-size: 12px; border: 1px solid #d7dfeb; border-top: 0; }
            .rc-table th, .rc-table td { border: 1px solid #e3e9f2; padding: 6px 9px; }
            .rc-table thead th { background: #f1f5fb; color: #3f4c61; font-size: 10.5px; letter-spacing: 0.03em; }
            .align-right { text-align: right; }
            /* Dates, voucher numbers and figures stay on one line; words wrap. */
            .rc-table :is(th, td).rc-col-note { width: 36px; text-align: center; }
            .rc-table td.rc-col-short, .rc-table td.rc-col-figure { white-space: nowrap; }
            .rc-table .rc-group-head { text-align: center; }
            .rc-table.is-dense { font-size: 10.5px; }
            .rc-table.is-dense :is(th, td) { padding: 4px 5px; }
            .rc-total-row td, .rpt-row-total td { font-weight: 700; background: #eef3fa; }
            .rpt-row-bold td { font-weight: 700; }
            .rpt-row-section td { font-weight: 700; background: #f6f8fc; letter-spacing: 0.04em; }
            tr[data-level="1"] td.rpt-cell-main { padding-left: 24px; }
            tr[data-level="2"] td.rpt-cell-main { padding-left: 44px; }
            .rpt-notes { border: 1px solid #d7dfeb; border-top: 0; padding: 12px 14px; }
            .rpt-notes-title { font-weight: 700; font-size: 12.5px; color: #16325d; letter-spacing: 0.03em; margin-bottom: 7px; }
            .rpt-note { display: flex; gap: 8px; font-size: 12px; margin-bottom: 6px; }
            .rpt-note-no { font-weight: 700; color: #16325d; min-width: 26px; }
            .rpt-foot { display: flex; gap: 18px; padding: 9px 12px; border: 1px solid #d7dfeb; border-top: 0; color: #55657e; font-size: 11px; }
            .print-button { margin-top: 20px; padding: 10px 18px; background: #16325d; color: #fff; border: 0; border-radius: 6px; cursor: pointer; }
            @page { size: A4 <?= count($report['columns']) >= 7 ? 'landscape' : 'portrait' ?>; margin: 10mm; }
            @media print { .print-button { display: none; } body { margin: 0; } }
        </style>
    <?= report_print_styles() ?>
</head>
    <body>
        <?php // No title bar. The letterhead below prints the statement title
              // already, and a heavy coloured band repeating it is the first thing
              // on a page that a reader has no use for. ?>
        <?php rc_render_letterhead($report, $reportMeta); ?>
        <?php rc_render_table($report, $hasGroups); ?>
        <?php rc_render_notes($reportNotes); ?>
        <?php rc_render_report_foot(['generated_by' => $reportMeta['generated_by']]); ?>
        <button class="print-button" onclick="window.print()">Print / Save as PDF</button>
    </body>
    </html><?php
    exit;
}

// ---------------------------------------------------------------------------
// Page shell.
// ---------------------------------------------------------------------------
$allLedgersStmt = db()->prepare("SELECT l.id, l.code, l.name, COALESCE(lg.is_cash_or_bank, 0) AS is_cash_or_bank FROM ledgers l LEFT JOIN ledger_groups lg ON lg.id = l.group_id WHERE l.company_id = :company_id AND l.status = 'active' ORDER BY l.code ASC");
$allLedgersStmt->execute(['company_id' => $scopeCompanyId]);
$allLedgers = $allLedgersStmt->fetchAll();
$allGroupsStmt = db()->prepare('SELECT id, code, name FROM ledger_groups WHERE company_id = :company_id AND is_active = 1 ORDER BY name ASC');
$allGroupsStmt->execute(['company_id' => $scopeCompanyId]);
$allGroups = $allGroupsStmt->fetchAll();
$allItems = [];
if (table_exists('inventory_items')) {
    $itemsStmt = db()->prepare('SELECT id, sku, name FROM inventory_items WHERE company_id = :company_id ORDER BY sku ASC');
    $itemsStmt->execute(['company_id' => $scopeCompanyId]);
    $allItems = $itemsStmt->fetchAll();
}

$bodyClass = 'admin-layout accounting-module-page reports-center-page';
$showItemFilter = $reportId === 'stock-ledger' && $allItems !== [] && ($companyBusinessProfile['show_inventory'] ?? false);
$billAccount = $report['bill_account'] ?? null;
include __DIR__ . '/../../app/views/partials/admin_header.php';
?>
<?php if ($dateFilterNotice !== ''): ?>
    <div class="notice" style="margin-bottom:12px" role="status"><?= e($dateFilterNotice) ?></div>
<?php endif; ?>
<?php $unapprovedCount = $unposted['waiting'] + $unposted['draft']; ?>
<?php if ($unapprovedCount > 0): ?>
    <div class="alert warning" style="margin-bottom:12px">
        <strong><?= (int) $unapprovedCount ?> <?= $unapprovedCount === 1 ? 'voucher' : 'vouchers' ?> in this period <?= $unapprovedCount === 1 ? 'is' : 'are' ?> unapproved</strong>
        (<?= e(money_text($unposted['waiting_amount'] + $unposted['draft_amount'], $currencySymbol)) ?>) and not included in this report.
        <a href="<?= e(url('admin/accounting.php?' . http_build_query(['fiscal_year_id' => $fiscalYearId, 'vstatus' => 'unapproved', 'from' => $fromDate, 'to' => $toDate]))) ?>">Show them</a>
    </div>
<?php endif; ?>
<form method="get" action="<?= e(url('admin/reports-center.php')) ?>" class="rc-filter-card rc2-filters" id="rc2FilterForm" data-fy-start="<?= e((string) ($selectedFiscalYear['start_date'] ?? '')) ?>" data-fy-end="<?= e((string) ($selectedFiscalYear['end_date'] ?? '')) ?>">
    <input type="hidden" name="report" value="<?= e($reportId) ?>">
    <?php if ($compareEnabled): ?><input type="hidden" name="compare" value="1"><?php endif; ?>
    <div class="rc2-filters-body">
    <div class="rc-filter-grid">
        <label class="rc2-report-view" title="Choose which report to view">Report
            <select onchange="if (this.value) { window.location = this.value; }" aria-label="Choose report">
                <?php foreach ($allowedReportRegistry as $key => [$label, $description, $iconName]): ?>
                    <option value="<?= e(rc_url(['report' => $key, 'ledger_id' => null, 'group_id' => null, 'item_id' => null, 'payroll_run' => null, 'payroll_employee' => null, 'hide_zero' => null])) ?>" <?= $key === $reportId ? 'selected' : '' ?>><?= e($label) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <button type="button" class="rc2-filter-toggle" aria-expanded="false" onclick="var f=this.form;f.classList.toggle('is-open');this.setAttribute('aria-expanded',f.classList.contains('is-open'))"><span><?= e(app_date_range($fromDate, $toDate)) ?></span><?= icon('chevron') ?></button>
        <label>From<input type="date" name="from" value="<?= e($fromDate) ?>"></label>
        <label>To<input type="date" name="to" value="<?= e($toDate) ?>"></label>
        <?php // A branch, department or cost centre can be chosen once vouchers carry one. ?>
        <?php foreach ($supportsDimensions ? ['location' => ['Branch', 'All branches'], 'department' => ['Department', 'All departments'], 'cost_centre' => ['Cost centre', 'All cost centres']] : [] as $dimKey => [$dimLabel, $dimAll]): ?>
            <?php if (!isset($dimensionOptions[$dimKey])) { continue; } ?>
            <label><?= e($dimLabel) ?>
                <select name="dim_<?= e($dimKey) ?>">
                    <option value=""><?= e($dimAll) ?></option>
                    <?php foreach ($dimensionOptions[$dimKey] as $dimValue): ?>
                        <option value="<?= e($dimValue) ?>" <?= ($dimensionFilters[$dimKey] ?? '') === $dimValue ? 'selected' : '' ?>><?= e($dimValue) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
        <?php endforeach; ?>
        <?php if ($reportId === 'salary-sheet'): ?>
            <label class="rc2-wide">Show
                <select name="payroll_run" id="rc2SalaryShow">
                    <option value="today" <?= $payrollShow === 'today' ? 'selected' : '' ?>>Total till today</option>
                    <option value="range" <?= $payrollShow === 'range' ? 'selected' : '' ?>>Total for the dates I choose</option>
                    <?php if ($payrollRunOptions !== []): ?>
                    <optgroup label="One payroll run">
                        <?php foreach ($payrollRunOptions as $payrollRunOption): ?>
                            <option value="<?= (int) $payrollRunOption['id'] ?>" <?= $payrollRunFilter === (int) $payrollRunOption['id'] ? 'selected' : '' ?>><?= e(salary_sheet_run_name($payrollRunOption) . ((int) $payrollRunOption['fiscal_year_id'] !== $fiscalYearId ? ', ' . $payrollRunOption['year_label'] : '') . ' — ' . ucfirst((string) $payrollRunOption['status'])) ?></option>
                        <?php endforeach; ?>
                    </optgroup>
                    <?php endif; ?>
                </select>
            </label>
            <label class="rc2-wide">Employee
                <select name="payroll_employee">
                    <option value="0">All employees</option>
                    <?php foreach ($payrollEmployees as $payrollEmployee): ?>
                        <option value="<?= (int) $payrollEmployee['id'] ?>" <?= $payrollEmployeeId === (int) $payrollEmployee['id'] ? 'selected' : '' ?>><?= e($payrollEmployee['employee_code'] . ' - ' . $payrollEmployee['person_name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <script>
            // Changing a date means "for these dates"; choosing what to show opens it at once.
            (function () {
                var show = document.getElementById('rc2SalaryShow'), form = show.form;
                ['from', 'to'].forEach(function (name) { form.elements[name].addEventListener('change', function () { show.value = 'range'; }); });
                show.addEventListener('change', function () { if (show.value !== 'range') { form.submit(); } else { form.elements.from.focus(); } });
                form.elements.payroll_employee.addEventListener('change', function () { form.submit(); });
            })();
            </script>
        <?php endif; ?>

        <?php if ($reportId === 'ledger-report'): ?>
        <label class="rc2-wide">Ledger
            <select name="ledger_id" class="js-searchable" aria-label="Search ledger by name or code">
                <option value="0">Default cash ledger</option>
                <?php foreach ($allLedgers as $ledger): ?>
                    <option value="<?= e((int) $ledger['id']) ?>" <?= $ledgerFilterId === (int) $ledger['id'] ? 'selected' : '' ?>><?= e($ledger['code'] . ' - ' . $ledger['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <?php endif; ?>
        <?php if ($reportId === 'cash-book'): ?>
        <label class="rc2-wide">Account
            <select name="ledger_id">
                <option value="0">All accounts</option>
                <?php foreach ($allLedgers as $ledger): ?>
                    <?php if ((int) $ledger['is_cash_or_bank'] !== 1) { continue; } ?>
                    <option value="<?= e((int) $ledger['id']) ?>" <?= $ledgerFilterId === (int) $ledger['id'] ? 'selected' : '' ?>><?= e($ledger['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <?php endif; ?>
        <?php if ($billAccount !== null): ?>
            <input type="hidden" name="ledger_id" value="<?= (int) $billAccount['id'] ?>">
            <label class="rc2-wide">Account<input value="<?= e($billAccount['name']) ?>" readonly></label>
        <?php endif; ?>
        <?php if ($reportId === 'group-report'): ?>
        <label class="rc2-wide">Group
            <select name="group_id">
                <option value="0">All Groups</option>
                <?php foreach ($allGroups as $group): ?>
                    <option value="<?= e((int) $group['id']) ?>" <?= $groupFilterId === (int) $group['id'] ? 'selected' : '' ?>><?= e($group['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <?php endif; ?>
        <?php if ($showItemFilter): ?>
            <label class="rc2-wide">Item
                <select name="item_id">
                    <option value="0">First item by SKU (default)</option>
                    <?php foreach ($allItems as $item): ?>
                        <option value="<?= e((int) $item['id']) ?>" <?= $itemFilterId === (int) $item['id'] ? 'selected' : '' ?>><?= e($item['sku'] . ' - ' . $item['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
        <?php endif; ?>

        <?php if ($compareEnabled): ?>
            <label>Compare From<input type="date" name="cfrom" value="<?= e($compareFrom) ?>"></label>
            <label>Compare To<input type="date" name="cto" value="<?= e($compareTo) ?>"></label>
        <?php endif; ?>
    </div>
    <div class="rc2-filter-actions">
        <?php if ($hasHierarchy): ?>
        <label class="rc2-view-select">Detail
            <select id="rc2Level" aria-label="Display level">
                <option value="master">Main heads</option>
                <option value="group">Groups</option>
                <option value="ledger" selected>All ledgers</option>
                <option value="compact">All ledgers, compact</option>
            </select>
        </label>
        <?php endif; ?>
        <?php if ($reportId === 'trial-balance'): ?>
            <label class="rc2-zero-toggle"><input type="checkbox" name="hide_zero" value="1" <?= ($_GET['hide_zero'] ?? '') === '1' ? 'checked' : '' ?>>Hide zero</label>
        <?php endif; ?>
        <div class="rc2-apply-group">
            <button type="submit" class="button secondary"><?= icon('filter') ?>Apply</button>
            <a class="button secondary" href="<?= e(url('admin/reports-center.php?report=' . $reportId)) ?>">Clear</a>
        </div>
        <div class="rc2-export" data-rc2-export>
            <button type="button" class="rc2-export-btn" aria-haspopup="true" aria-expanded="false"><?= icon('download') ?>Export<span class="rc2-caret"><?= icon('chevron') ?></span></button>
            <div class="rc2-export-menu" role="menu">
                <?php // Named in words. Three unlabelled icons in a row left people
                      // guessing which one was the spreadsheet, and the one they
                      // guessed was the CSV. ?>
                <a role="menuitem" target="_blank" href="<?= e(rc_url(['view' => 'print'])) ?>" title="Opens a print view your browser saves as PDF"><?= icon('documents') ?>Export PDF</a>
                <a role="menuitem" href="#" data-email-pdf title="Sends this report as a PDF attachment"><?= icon('messages') ?>Email as PDF</a>
                <a role="menuitem" href="<?= e(rc_url(['export' => 'xlsx'])) ?>" title="Formatted workbook with headings, borders and real figures"><?= icon('analytics') ?>Export Excel (.xlsx)</a>
                <a role="menuitem" href="<?= e(rc_url(['export' => 'csv'])) ?>" title="Plain comma-separated data, for re-importing elsewhere"><?= icon('download') ?>Export CSV</a>
                <a role="menuitem" target="_blank" href="<?= e(rc_url(['view' => 'print'])) ?>"><?= icon('receipt-voucher') ?>Print Report</a>
                <a role="menuitem" href="<?= e(url('admin/report-schedules.php?report_key=' . urlencode($reportId))) ?>"><?= icon('calendar') ?>Schedule Reports</a>
                <a role="menuitem" href="<?= e(rc_url($compareEnabled ? ['compare' => null, 'cfrom' => null, 'cto' => null] : ['compare' => '1'])) ?>"><?= icon('reconcile') ?>Compare Period: <?= $compareEnabled ? 'On' : 'Off' ?></a>
            </div>
        </div>
    </div>
    </div>
</form>

<?php $emailPdfAction = rc_url([]); require __DIR__ . '/../../app/views/partials/email_pdf_dialog.php'; ?>
<?php
if (in_array($reportId, ['bills-outstanding', 'party-wise', 'payables-aging'], true) && $billAccount === null) {
    // Each line opens that account's own bills.
    $report['details_url'] = rc_url(['report' => 'bills-outstanding', 'ledger_id' => null]) . '&ledger_id=';
    if ($compareReport !== null) {
        $compareReport['details_url'] = rc_url(['report' => 'bills-outstanding', 'from' => $compareFrom, 'to' => $compareTo, 'compare' => null, 'cfrom' => null, 'cto' => null, 'ledger_id' => null]) . '&ledger_id=';
    }
}
?>
<?php if ($billAccount !== null): ?>
<div class="mbw-card rc-bill-head">
    <div>
        <h2><?= e($billAccount['name']) ?></h2>
        <p class="muted"><?= e($billAccount['note']) ?></p>
    </div>
    <div class="actions">
        <?php if ($scopeCompanyId === $companyId && user_can_do('accounting', 'edit')): ?><a class="button secondary" href="<?= e(url('admin/create-account.php?edit_id=' . (int) $billAccount['id'])) ?>#account-interest"><?= icon('edit') ?>Interest rate</a><?php endif; ?>
        <a class="button secondary" href="<?= e(rc_url(['ledger_id' => null])) ?>"><?= icon('layers') ?>All accounts</a>
    </div>
</div>
<?php endif; ?>
<section class="rc2-preview mbw-card" id="rc2Preview" aria-label="Report preview">
<div class="rpt-fullwidth">
    <main class="rc-report-view rpt-statement" id="rc2Statement">
        <div class="rc-table-scroll">
            <?php rc_render_table($report, $hasGroups, url('admin/ledgers.php?from=' . $fromDate . '&to=' . $toDate . '&ledger_id=')); ?>
        </div>
        <?php if ($compareEnabled && $compareReport !== null): ?>
            <div class="rpt-bar rpt-bar-compare">Comparison period: <?= e(app_date_range($compareFrom, $compareTo)) ?></div>
            <div class="rc-table-scroll">
                <?php rc_render_table($compareReport, $hasGroups, url('admin/ledgers.php?from=' . $compareFrom . '&to=' . $compareTo . '&ledger_id=')); ?>
            </div>
        <?php endif; ?>
        <?php rc_render_notes($reportNotes); ?>
    </main>
</div>
</section>

<?php if ($reportNotes !== []): ?>
<details class="mbw-card rc2-notes-editor" open>
    <summary class="rc2-notes-summary">
        <?= icon('documents') ?>
        <span>
            <strong>Notes to Accounts</strong>
            
        </span>
        <span class="mbw-pill <?= $reportNotes !== [] ? 'tone-green' : '' ?>"><?= count($reportNotes) ?> note<?= count($reportNotes) === 1 ? '' : 's' ?></span>
    </summary>
    <form method="post" action="<?= e(rc_url()) ?>" id="rc2NotesForm">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="save_report_notes">
        <div id="rc2NotesRows">
            <?php foreach ($reportNotes as $note): ?>
                <div class="rc2-note-row">
                    <input type="text" name="note_no[]" value="<?= e((string) $note['note_no']) ?>" maxlength="10" aria-label="Note number" placeholder="No.">
                    <textarea name="note_body[]" rows="2" aria-label="Note text" placeholder="Note text..."><?= e((string) $note['body']) ?></textarea>
                    <button type="button" class="rc2-note-remove mbw-delete-action" data-note-remove title="Delete this note" aria-label="Delete this note"><?= icon('trash') ?></button>
                </div>
            <?php endforeach; ?>
        </div>
        <template id="rc2NoteTemplate">
            <div class="rc2-note-row">
                <input type="text" name="note_no[]" value="" maxlength="10" aria-label="Note number" placeholder="No.">
                <textarea name="note_body[]" rows="2" aria-label="Note text" placeholder="Note text..."></textarea>
                <button type="button" class="rc2-note-remove mbw-delete-action" data-note-remove title="Delete this note" aria-label="Delete this note"><?= icon('trash') ?></button>
            </div>
        </template>
        <div class="rc2-notes-actions">
            <button type="button" class="mbw-btn-ghost" id="rc2NoteAdd"><?= icon('plus') ?>Add Note</button>
            <button type="submit"><?= icon('tasks') ?>Save Notes</button>
        </div>
    </form>
</details>
<?php endif; ?>

<script>
(function () {
    var rowsHost = document.getElementById('rc2NotesRows');
    var template = document.getElementById('rc2NoteTemplate');
    var addBtn = document.getElementById('rc2NoteAdd');
    if (!rowsHost || !template || !addBtn) { return; }
    addBtn.addEventListener('click', function () {
        rowsHost.appendChild(template.content.cloneNode(true));
        var added = rowsHost.querySelector('.rc2-note-row:last-child input');
        if (added) { added.focus(); }
    });
    rowsHost.addEventListener('click', function (event) {
        var btn = event.target.closest('[data-note-remove]');
        if (btn) { btn.closest('.rc2-note-row').remove(); }
    });
    if (!rowsHost.children.length) {
        rowsHost.appendChild(template.content.cloneNode(true));
    }
})();
</script>

<script>
(function () {
    var form = document.getElementById('rc2FilterForm');

    // Export dropdown menu.
    var exportWrap = document.querySelector('[data-rc2-export]');
    if (exportWrap) {
        exportWrap.querySelector('.rc2-export-btn').addEventListener('click', function (event) {
            event.stopPropagation();
            exportWrap.classList.toggle('is-open');
            this.setAttribute('aria-expanded', exportWrap.classList.contains('is-open') ? 'true' : 'false');
        });
        function closeExport() {
            exportWrap.classList.remove('is-open');
            exportWrap.querySelector('button').setAttribute('aria-expanded', 'false');
        }
        document.addEventListener('click', closeExport);
        document.addEventListener('keydown', function (event) { if (event.key === 'Escape') closeExport(); });
    }

    // --- Unified statement hierarchy: display level, expand/collapse,
    //     account search, and ledger drill-down -----------------------------
    var statement = document.getElementById('rc2Statement');
    var hierRows = statement ? Array.prototype.slice.call(statement.querySelectorAll('tr[data-level]')) : [];
    var levelSelect = document.getElementById('rc2Level');
    var ledgerDrillBase = <?= json_encode(url('admin/reports-center.php?report=ledger-report&fy=' . $fiscalYearId . '&from=' . $fromDate . '&to=' . $toDate . '&ledger_id=')) ?>;

    var parentOf = {};
    hierRows.forEach(function (tr) {
        if (tr.dataset.node) { parentOf[tr.dataset.node] = tr.dataset.parent || ''; }
    });
    var collapsedNodes = {};

    function hierRefresh() {
        hierRows.forEach(function (tr) {
            var hidden = false;
            var p = tr.dataset.parent || '';
            while (p) {
                if (collapsedNodes[p]) { hidden = true; break; }
                p = parentOf[p] || '';
            }
            tr.classList.toggle('rpt-hidden', hidden);
            if (tr.dataset.node) { tr.classList.toggle('is-collapsed', !!collapsedNodes[tr.dataset.node]); }
        });
    }

    function setDisplayLevel(level) {
        collapsedNodes = {};
        if (level === 'master') {
            hierRows.forEach(function (tr) { if (tr.dataset.node && tr.dataset.level === '0') { collapsedNodes[tr.dataset.node] = true; } });
        } else if (level === 'group') {
            hierRows.forEach(function (tr) { if (tr.dataset.node && tr.dataset.level === '1') { collapsedNodes[tr.dataset.node] = true; } });
        }
        if (statement) { statement.classList.toggle('is-compact', level === 'compact'); }
        hierRefresh();
    }

    if (hierRows.length && statement) {
        setDisplayLevel(levelSelect ? levelSelect.value : 'group');
        if (levelSelect) {
            levelSelect.addEventListener('change', function () { setDisplayLevel(levelSelect.value); });
        }
        statement.addEventListener('click', function (event) {
            if (event.target.closest('a')) return;
            var tr = event.target.closest('tr');
            if (!tr) { return; }
            if (tr.dataset.node) {
                collapsedNodes[tr.dataset.node] = !collapsedNodes[tr.dataset.node];
                hierRefresh();
            } else if (tr.dataset.ledgerId) {
                window.location = ledgerDrillBase + tr.dataset.ledgerId;
            }
        });

    } else {
        document.querySelectorAll('.rc2-hier-only').forEach(function (el) { el.style.display = 'none'; });
        if (levelSelect && statement) {
            levelSelect.addEventListener('change', function () {
                statement.classList.toggle('is-compact', levelSelect.value === 'compact');
            });
        }
    }

})();
</script>
<?php include __DIR__ . '/../../app/views/partials/admin_footer.php'; ?>
