<?php
declare(strict_types=1);

// Shared report engine used by admin/reports-center.php and the schedule runner.

function rc_report_registry(): array
{
    return [
        'trial-balance' => ['Trial Balance', 'Summary of all ledger balances', 'accounting'],
        'profit-loss' => ['Profit or Loss Statement', 'Income and expense summary', 'invoices'],
        'balance-sheet' => ['Balance Sheet', 'Statement of financial position', 'documents'],
        'cash-flow' => ['Cash Flow Statement', 'Operating, investing and financing activities', 'bank'],
        'ledger-report' => ['Ledger Report', 'Account statement with running balance', 'accounting'],
        'group-report' => ['Group Report', 'Summary by ledger groups', 'teams'],
        'consolidated' => ['Consolidated Report', 'Consolidated financials', 'companies'],
        'party-wise' => ['Receivables Aging Report', 'What customers owe, by days past due', 'users'],
        'payables-aging' => ['Payables Aging Report', 'What suppliers are owed, by days past due', 'users'],
        'bills-outstanding' => ['Unpaid Bills', 'What each customer owes and what each supplier is owed, bill by bill', 'invoices'],
        'cash-book' => ['Cash & Bank Book', 'Cash and bank transactions with running balance', 'bank'],
        'daybook' => ['Daybook', 'All day transactions', 'compliance'],
        'sales-register' => ['Sales Register', 'Sales transaction details', 'invoices'],
        'collections-register' => ['Collections Register', 'Customer payments received', 'wallet'],
        'payments-register' => ['Payments Register', 'Supplier and expense payments', 'card'],
        'purchase-register' => ['Purchase Register', 'Purchase transaction details', 'services'],
        'inventory-summary' => ['Inventory Summary', 'Stock summary by item', 'services'],
        'stock-ledger' => ['Stock Ledger', 'Item-wise stock ledger', 'tasks'],
        'stock-movement' => ['Stock Movement Report', 'All stock transactions item-wise with running balances', 'reconcile'],
        'stock-valuation' => ['Stock Valuation Report', 'Closing stock at weighted average cost with margins', 'pie'],
        'manufacturing-statement' => ['Manufacturing Statement', 'Manufacturing performance', 'settings'],
        'manufacturing-cost' => ['Manufacturing Cost Report', 'Per-order material cost breakdown', 'layers'],
        'manufacturing-wip' => ['Work in Progress (WIP)', 'Open production orders and value locked in WIP', 'attendance'],
        'production-variance' => ['Production Variance Report', 'Material, labour and overhead variances vs BOM standard', 'reconcile'],
        'nrv-report' => ['Lower of Cost & NRV', 'IAS 2 net realisable value assessment per item', 'reports'],
        'inventory-gl-reconciliation' => ['Inventory-to-GL Reconciliation', 'Perpetual stock subledger vs general-ledger inventory balance', 'reconcile'],
        'fixed-asset-register' => ['Fixed Asset Register', 'Detailed register with cost, depreciation and carrying amount', 'companies'],
        'depreciation-schedule' => ['Depreciation Schedule', 'Posted depreciation by asset and period', 'download'],
        'asset-gl-reconciliation' => ['Asset-to-GL Reconciliation', 'Fixed-asset register carrying amount vs general ledger', 'reconcile'],
        'salary-sheet' => ['Salary Sheet', 'Payroll register: every pay component, deductions, tax and net pay per employee', 'wallet'],
        'consolidated-salary-sheet' => ['Consolidated Salary Sheet', 'Multi-period payroll: period detail, employee and component totals, grand total', 'layers'],
        'employee-ytd-statement' => ['Employee YTD Salary Statement', 'Per-employee months, earnings, tax deducted, and the projected annual estimate', 'profile'],
        'consolidated-tax-report' => ['Consolidated Payroll Tax', 'Projected annual tax per employee: actual + projected income, deducted, remaining, excess', 'compliance'],
        'payroll-components' => ['Component-wise Payroll', 'Each pay component across runs: who received what, taxable status, totals', 'layers'],
        'overtime-report' => ['Overtime Report', 'Sunday-Saturday weekly overtime: hours, threshold split, rates and approvals', 'attendance'],
        'service-charge-report' => ['Service Charge Allocation', 'Declared totals, 68% employee pool, 32% employer share and per-employee distribution', 'handshake'],
        'payroll-posting' => ['Payroll Posting Report', 'Component-to-ledger accounting detail behind each payroll voucher', 'reconcile'],
        'financial-ratios' => ['Financial Ratios', 'Key financial ratios analysis', 'dashboard'],
        'jewellery-aml-register' => ['Jewellery AML / goAML Register', 'TTR, STR and SAR compliance review register', 'compliance'],
    ];
}


// ---------------------------------------------------------------------------
// Shared formatting + balance engine.
// ---------------------------------------------------------------------------
function rc_fmt(float $amount): string
{
    return abs($amount) < 0.005 ? '–' : number_format($amount, 2);
}

/**
 * Statement row with an optional emphasis style for the template renderer:
 * '' (plain), 'bold' (computed line), 'section' (section heading), 'total'.
 */
function rc_row(array $cells, string $style = '', array $meta = []): array
{
    return ['cells' => $cells, 'style' => $style, 'meta' => $meta];
}

function rc_row_meta(array $row): array
{
    return (array) ($row['meta'] ?? []);
}

/**
 * Groups ledger balances for the unified Master -> Group -> Ledger
 * statements: only ledgers whose $valueFn returns a non-zero vector are
 * kept (zero-balance hiding). Returns
 * ['groups' => [name => ['ledgers' => [['b' =>, 'vals' =>]], 'sum' => []]], 'sum' => []].
 */
function rc_group_balances(array $balances, array $masters, callable $valueFn, bool $hideZero = true): array
{
    $groups = [];
    $sum = [];
    foreach ($balances as $b) {
        if (!in_array((string) ($b['master_key'] ?? ''), $masters, true)) {
            continue;
        }
        $vals = $valueFn($b);
        $nonZero = false;
        foreach ($vals as $v) {
            if (abs((float) $v) > 0.004) {
                $nonZero = true;
                break;
            }
        }
        if ($hideZero && !$nonZero) {
            continue;
        }
        $groupName = (string) (($b['group_name'] ?? '') !== '' ? $b['group_name'] : 'Ungrouped');
        $groups[$groupName]['ledgers'][] = ['b' => $b, 'vals' => $vals];
        foreach ($vals as $i => $v) {
            $groups[$groupName]['sum'][$i] = ($groups[$groupName]['sum'][$i] ?? 0.0) + (float) $v;
            $sum[$i] = ($sum[$i] ?? 0.0) + (float) $v;
        }
    }
    ksort($groups);
    return ['groups' => $groups, 'sum' => $sum];
}

function rc_row_cells(array $row): array
{
    return $row['cells'] ?? $row;
}

function rc_row_style(array $row): string
{
    return (string) ($row['style'] ?? '');
}

/**
 * A Reports Center report as a PDF section.
 *
 * The report already carries its cells as the strings it means to display, so
 * this is a translation of shape rather than of content: the PDF prints what
 * the screen prints. A statement's indent levels come through as leading
 * spaces, which is how the PDF writer is told how deep a line sits.
 */
function rc_pdf_section(array $report, string $title, string $note = ''): array
{
    $report = rc_without_blank_code($report);
    $columns = [];
    foreach (array_values((array) ($report['columns'] ?? [])) as $index => $column) {
        $declared = (string) ($column[1] ?? 'left');
        $columns[] = ['c' . $index, (string) ($column[0] ?? ''), $declared === 'right' ? 'right' : 'left'];
    }

    $rows = [];
    foreach ((array) ($report['rows'] ?? []) as $row) {
        $cells = rc_row_cells($row);
        $meta = rc_row_meta($row);
        $level = isset($meta['level']) ? max(0, (int) $meta['level']) : 0;
        $labelCell = isset($meta['level']) ? (int) ($meta['label_cell'] ?? 0) : -1;
        $out = ['emphasis' => in_array(rc_row_style($row), ['total', 'bold', 'section'], true) ? 'total' : ''];
        foreach (array_values($cells) as $index => $cell) {
            $text = is_array($cell) ? (string) ($cell['text'] ?? '') : (string) $cell;
            $out['c' . $index] = $index === $labelCell && $level > 0
                ? str_repeat('   ', $level) . $text
                : ($text === '' ? ' ' : $text); // left empty on purpose, not a missing figure
        }
        $rows[] = $out;
    }

    return ['title' => $title, 'note' => $note, 'columns' => $columns, 'rows' => $rows, 'totals' => []];
}

/** Immediately preceding period of the same length. */
function rc_previous_period(string $from, string $to): array
{
    $days = max(1, (int) (new DateTimeImmutable($from))->diff(new DateTimeImmutable($to))->days + 1);
    $prevTo = (new DateTimeImmutable($from))->modify('-1 day')->format('Y-m-d');
    $prevFrom = (new DateTimeImmutable($prevTo))->modify('-' . ($days - 1) . ' days')->format('Y-m-d');
    return [$prevFrom, $prevTo];
}

/** Variance helpers for the two-period statement templates. */
function rc_variance_cells(float $current, float $previous): array
{
    $variance = $current - $previous;
    $pct = abs($previous) > 0.004 ? ($variance / abs($previous)) * 100 : null;
    return [rc_fmt($variance), $pct === null ? '–' : number_format($pct, 2) . '%'];
}

/**
 * Period movements aggregated for the P&L / cash-flow templates. Returns
 * per-ledger movement rows plus bucket totals keyed by statement line.
 */
function rc_pl_figures(int $scopeCompanyId, string $from, string $to, array $dims = []): array
{
    $balances = rc_ledger_balances($scopeCompanyId, $from, $to, '', 0, 0, $dims);
    $f = [
        'gross_sales' => 0.0, 'sales_returns' => 0.0, 'other_income' => 0.0,
        'cogs' => 0.0, 'operating_expenses' => 0.0, 'finance_cost' => 0.0,
        'income_tax' => 0.0, 'employee_cost' => 0.0, 'depreciation' => 0.0,
        'revenue_lines' => [], 'purchase_lines' => [],
        // The accounts behind each headline, so the statement can list them.
        'accounts' => [],
    ];
    $account = static function (string $line, array $b, float $amount) use (&$f): void {
        if (abs($amount) > 0.004) {
            $f['accounts'][$line][(int) $b['id']] = ['ledger' => $b, 'amount' => $amount];
        }
    };
    foreach ($balances as $b) {
        $nature = rc_ledger_nature($b);
        $master = (string) ($b['master_key'] ?? '');
        $txDr = (float) $b['tx_dr'];
        $txCr = (float) $b['tx_cr'];
        $name = (string) $b['name'];

        // THE PURCHASES HEAD NETS TO COST OF SALES, on its own, exactly:
        //
        //     Purchases            debit
        //     less Purchase returns        credit
        //     less Change in inventory     credit   (= Closing - Opening)
        //   = Purchases - Returns - Closing + Opening
        //   = COST OF GOODS SOLD
        //
        // which is why it is taken here, before anything else looks at it.
        // Left to the branches below, the debit side would be filed as an
        // operating expense and the credit side -- Purchase returns and Change
        // in inventory both being credits -- would be counted as SALES. The
        // profit would come out wrong twice over and look plausible both times.
        if ($master === 'purchases') {
            $movement = $txDr - $txCr;
            $f['cogs'] += $movement;
            $account('cogs', $b, $movement);
            if (abs($movement) > 0.004) {
                $f['purchase_lines'][] = ['name' => $name, 'amount' => $movement];
            }
            continue;
        }

        if ($nature === 'revenue') {
            if ($master === 'indirect_income') {
                $f['other_income'] += $txCr - $txDr;
                $account('other_income', $b, $txCr - $txDr);
            } else {
                $f['gross_sales'] += $txCr;
                $f['sales_returns'] += $txDr;
                $account('gross_sales', $b, $txCr);
                $account('sales_returns', $b, $txDr);
            }
            if (abs($txCr - $txDr) > 0.004) {
                $f['revenue_lines'][] = ['name' => $name, 'amount' => $txCr - $txDr];
            }
        } elseif ($nature === 'expense') {
            $movement = $txDr - $txCr;
            if (abs($movement) < 0.005) {
                continue;
            }
            $haystack = strtolower($name . ' ' . (string) ($b['group_name'] ?? ''));
            if (preg_match('/income tax|tax expense/', $haystack)) {
                $f['income_tax'] += $movement;
                $account('income_tax', $b, $movement);
            } elseif (preg_match('/interest|finance (cost|charge)|bank charge/', $haystack)) {
                $f['finance_cost'] += $movement;
                $account('finance_cost', $b, $movement);
            } elseif ($master === 'direct_expense') {
                $f['cogs'] += $movement;
                $account('cogs', $b, $movement);
            } else {
                if (preg_match('/salar|wage|staff|employee|payroll/', $haystack)) {
                    $f['employee_cost'] += $movement;
                } elseif (preg_match('/depreciat|amortis|amortiz/', $haystack)) {
                    $f['depreciation'] += $movement;
                }
                $f['operating_expenses'] += $movement;
                $account('operating_expenses', $b, $movement);
            }
        }
    }
    $f['net_sales'] = $f['gross_sales'] - $f['sales_returns'];
    $f['gross_profit'] = $f['net_sales'] - $f['cogs'];
    $f['operating_profit'] = $f['gross_profit'] + $f['other_income'] - $f['operating_expenses'];
    $f['pbt'] = $f['operating_profit'] - $f['finance_cost'];
    $f['pat'] = $f['pbt'] - $f['income_tax'];
    $f['total_revenue'] = $f['net_sales'] + $f['other_income'];
    return $f;
}

/**
 * The trading account, out of the stock records rather than the ledgers.
 *
 * "Cost of Goods Sold: 357,288.84" is a figure nobody can check. What a
 * reader wants, and what every trading account has shown since long before
 * any of this was software, is how it was arrived at: what was on the shelf
 * at the start, what was bought, what is left. Perpetual books post the
 * answer straight to a COGS ledger on each sale and never show the working,
 * which is why the same purchase read as an expense on one screen and as
 * stock on another.
 *
 * These figures are the WORKING, not a second set of books. The postings are
 * untouched; the stock module already holds opening, purchases, damage and
 * closing per item, and this reads its totals. Where the working and the COGS
 * ledger disagree — and they will, whenever stock moved for a reason that is
 * not a sale — the statement says so rather than quietly presenting one as
 * the other.
 *
 * @return array{available: bool, opening: float, purchases: float, other_in: float,
 *     damage: float, closing: float, consumed: float}
 */
function rc_trading_figures(int $scopeCompanyId, string $from, string $to): array
{
    $none = ['available' => false, 'opening' => 0.0, 'purchases' => 0.0, 'other_in' => 0.0,
        'damage' => 0.0, 'closing' => 0.0, 'returns' => 0.0, 'consumed' => 0.0, 'from_ledger' => false];

    // Under the periodic system these figures are LEDGER balances, not a
    // reading of the stock records. That is the whole point of keeping the
    // books that way: the trading account and the trial balance are the same
    // numbers, so they cannot disagree.
    require_once __DIR__ . '/inventory_valuation.php';
    if (inv_accounting_method($scopeCompanyId) === 'periodic') {
        $ledger = inv_periodic_trading_figures($scopeCompanyId, $from, $to);

        return [
            'available' => (bool) $ledger['available'],
            'opening' => $ledger['opening'],
            'purchases' => $ledger['purchases'],
            'other_in' => 0.0,
            'damage' => 0.0,
            'returns' => $ledger['returns'],
            'closing' => $ledger['closing'],
            'consumed' => $ledger['cogs'],
            'from_ledger' => true,
        ];
    }

    if (!table_exists('inventory_items')) {
        return $none;
    }
    require_once __DIR__ . '/stock_report_engine.php';
    try {
        $summary = sr_stock_summary($scopeCompanyId, [
            'from' => $from, 'to' => $to, 'dormant' => true,
            'zero_movement' => true, 'zero_closing' => true,
        ]);
    } catch (Throwable $exception) {
        return $none;
    }
    $t = (array) ($summary['totals'] ?? []);
    $opening = (float) ($t['opening_amount'] ?? 0);
    $purchases = (float) ($t['purchase_amount'] ?? 0);
    $otherIn = (float) ($t['in_amount'] ?? 0) - $purchases;
    $damage = (float) ($t['damage_amount'] ?? 0);
    $closing = (float) ($t['closing_amount'] ?? 0);

    // A company that keeps no stock has no trading account, and inventing one
    // out of noughts would report a real cost of sales as zero.
    $touched = abs($opening) > 0.004 || abs($purchases) > 0.004 || abs($otherIn) > 0.004
        || abs($damage) > 0.004 || abs($closing) > 0.004;

    return [
        'available' => $touched,
        'opening' => $opening,
        'purchases' => $purchases,
        'other_in' => $otherIn,
        'damage' => $damage,
        'returns' => 0.0,
        'from_ledger' => false,
        'closing' => $closing,
        // What left the shelf, at cost. Damage is taken out because it is
        // written off to its own account and is not a cost of anything sold.
        'consumed' => $opening + $purchases + $otherIn - $damage - $closing,
    ];
}

/**
 * Cash movements by activity, and by the account the cash came from or went to.
 *
 * Each posted voucher's net cash movement is shared over the accounts on the
 * OPPOSITE side of it, in proportion to their amounts: what a receipt credits
 * is where the money came from, what a payment debits is what it was spent on.
 * Sharing only the cash that moved keeps a part-credit sale or purchase from
 * reporting money nobody has handed over yet. Each account carries its own
 * activity, so a loan instalment splits into principal (financing) and
 * interest (operating) instead of going wholly to the larger of the two.
 *
 * The opening balance is the one the balance sheet uses: earlier vouchers,
 * openings entered on the cash and bank accounts themselves, and an opening
 * journal dated on the first day, which is where the period started and not
 * cash that arrived in it.
 *
 * @return array{operating: float, investing: float, financing: float, net: float,
 *     opening: float, closing: float, accounts: array}
 */
function rc_cash_flow_figures(int $scopeCompanyId, string $from, string $to, ?string $fyStart = null): array
{
    $openingSql = accounting_opening_source_sql('v.source_type');
    $stmt = db()->prepare("
        SELECT v.id AS voucher_id, l.id AS ledger_id, l.code, l.name, g.master_key,
               COALESCE(g.is_cash_or_bank, 0) AS is_cash,
               SUM(CASE WHEN e.entry_type = 'debit' THEN e.amount ELSE -e.amount END) AS net_debit
        FROM vouchers v
        INNER JOIN voucher_entries e ON e.voucher_id = v.id
        INNER JOIN ledgers l ON l.id = e.ledger_id
        LEFT JOIN ledger_groups g ON g.id = l.group_id
        WHERE v.company_id = :company_id AND v.status = 'posted'
          AND v.voucher_date BETWEEN :from AND :to
          AND NOT (v.voucher_date = :open AND {$openingSql})
          AND EXISTS (
              SELECT 1 FROM voucher_entries ce
              INNER JOIN ledgers cl ON cl.id = ce.ledger_id
              INNER JOIN ledger_groups cg ON cg.id = cl.group_id AND cg.is_cash_or_bank = 1
              WHERE ce.voucher_id = v.id
          )
        GROUP BY v.id, l.id, l.code, l.name, g.master_key, g.is_cash_or_bank
        ORDER BY v.id, l.id
    ");
    $stmt->execute(['company_id' => $scopeCompanyId, 'from' => $from, 'to' => $to, 'open' => $from]);
    $vouchers = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $vouchers[(int) $row['voucher_id']][] = $row;
    }

    $flows = ['operating' => 0.0, 'investing' => 0.0, 'financing' => 0.0, 'accounts' => []];
    $add = static function (string $activity, array $ledger, float $amount) use (&$flows): void {
        $flows[$activity] += $amount;
        $direction = $amount > 0 ? 'in' : 'out';
        $id = (int) $ledger['ledger_id'];
        $flows['accounts'][$activity][$direction][$id] ??= ['ledger' => $ledger, 'amount' => 0.0];
        $flows['accounts'][$activity][$direction][$id]['amount'] += $amount;
    };
    foreach ($vouchers as $lines) {
        $cashNet = 0.0;
        foreach ($lines as $line) {
            if ((int) $line['is_cash'] === 1) {
                $cashNet += (float) $line['net_debit'];
            }
        }
        $cashNet = round($cashNet, 2);
        if (abs($cashNet) < 0.005) {
            continue; // cash moved between the company's own accounts
        }
        $sources = array_values(array_filter($lines, static fn (array $line): bool => (int) $line['is_cash'] === 0
            && ($cashNet > 0 ? (float) $line['net_debit'] < -0.004 : (float) $line['net_debit'] > 0.004)));
        if ($sources === []) {
            $add('operating', ['ledger_id' => 0, 'code' => '', 'name' => 'Not matched to an account'], $cashNet);
            continue;
        }
        $base = array_sum(array_map(static fn (array $line): float => abs((float) $line['net_debit']), $sources));
        $left = $cashNet;
        foreach ($sources as $index => $line) {
            // The last share takes the rounding, so the shares add up to the voucher.
            $share = $index === count($sources) - 1 ? round($left, 2) : round($cashNet * abs((float) $line['net_debit']) / $base, 2);
            $left -= $share;
            if (abs($share) < 0.005) {
                continue;
            }
            $activity = match ((string) ($line['master_key'] ?? '')) {
                'non_current_asset' => 'investing',
                'equity', 'non_current_liability' => 'financing',
                default => 'operating',
            };
            $add($activity, $line, $share);
        }
    }
    $flows['net'] = $flows['operating'] + $flows['investing'] + $flows['financing'];

    $flows['opening'] = 0.0;
    foreach (rc_ledger_balances($scopeCompanyId, $from, $to, '', 0, 0, [], $fyStart) as $balance) {
        if ((int) ($balance['is_cash_or_bank'] ?? 0) === 1) {
            $flows['opening'] += (float) $balance['opening_net'];
        }
    }
    $flows['closing'] = $flows['opening'] + $flows['net'];
    return $flows;
}

/**
 * Entries a posted-only report leaves out: vouchers waiting for approval and
 * drafts dated in the period. A statement that is short should say so itself.
 *
 * @return array{waiting: int, waiting_amount: float, draft: int, draft_amount: float}
 */
function rc_unposted_summary(int $scopeCompanyId, string $from, string $to): array
{
    $out = ['waiting' => 0, 'waiting_amount' => 0.0, 'draft' => 0, 'draft_amount' => 0.0];
    if (!column_exists('vouchers', 'approval_state')) {
        return $out;
    }
    $stmt = db()->prepare("SELECT approval_state = 'pending_approval' AS is_waiting, COUNT(*) AS n, COALESCE(SUM(total_amount), 0) AS amount
        FROM vouchers WHERE company_id = :cid AND status = 'draft' AND voucher_date BETWEEN :f AND :t
        GROUP BY approval_state = 'pending_approval'");
    $stmt->execute(['cid' => $scopeCompanyId, 'f' => $from, 't' => $to]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $key = (int) $row['is_waiting'] === 1 ? 'waiting' : 'draft';
        $out[$key] += (int) $row['n'];
        $out[$key . '_amount'] += (float) $row['amount'];
    }
    return $out;
}

/**
 * Per-ledger opening/transaction/closing figures for a company and period.
 *
 * When $fyStart is given, temporary accounts (revenue/expense) reset at the
 * fiscal-year boundary: their opening balance counts only activity from
 * $fyStart up to $from, never prior years. The prior years' net P&L is
 * returned instead as ONE synthetic equity row — "Retained Earnings b/f"
 * (id 0, master equity) — so the trial balance still balances and the
 * balance sheet shows brought-forward earnings separately from the current
 * year's profit. Permanent (asset/liability/equity) accounts keep their full
 * cumulative opening, which is how closing balances carry forward across
 * any number of years without snapshots or duplication.
 */
function rc_ledger_balances(int $scopeCompanyId, string $from, string $to, string $voucherType = '', int $groupId = 0, int $ledgerId = 0, array $dims = [], ?string $fyStart = null): array
{
    $voucherWhere = "company_id = :company_id AND status = 'posted'";
    $subParams = ['company_id' => $scopeCompanyId];
    if ($voucherType !== '') {
        $voucherWhere .= ' AND voucher_type = :voucher_type';
        $subParams['voucher_type'] = $voucherType;
    }
    // Optional voucher dimensions: branch = location, project = department,
    // cost centre = cost_centre (captured on the voucher form).
    foreach (['location', 'department'] as $dimColumn) {
        $dimValue = trim((string) ($dims[$dimColumn] ?? ''));
        if ($dimValue !== '' && column_exists('vouchers', $dimColumn)) {
            $voucherWhere .= " AND {$dimColumn} = :dim_{$dimColumn}";
            $subParams['dim_' . $dimColumn] = $dimValue;
        }
    }

    // Cost centres belong to entries; header values are a legacy fallback.
    $entryWhere = '';
    $costCentre = trim((string) ($dims['cost_centre'] ?? ''));
    if ($costCentre !== '') {
        $entryWhere = " WHERE COALESCE(NULLIF(e.cost_centre, ''), d.cost_centre) = :entry_cost_centre";
        $subParams['entry_cost_centre'] = $costCentre;
    }

    // An opening journal is dated on the fiscal year's first day, which is
    // also the first day of a "this year" window -- so it used to be counted
    // as a TRANSACTION of day one and the Opening column read nought. It is
    // not something that happened in the period; it is where the period
    // started. Moving it between the two columns leaves the closing balance
    // untouched, because closing = opening + tx_dr - tx_cr either way.
    //
    // Four copies of the same predicate because this driver does not allow a
    // named parameter to be used twice in one statement.
    $openingSrc = accounting_opening_source_sql('d.source_type');
    $openingAt = "(d.vdate = :open1 AND {$openingSrc})";
    $openingAt2 = "(d.vdate = :open2 AND {$openingSrc})";
    $openingAt3 = "(d.vdate = :open3 AND {$openingSrc})";
    $openingAt4 = "(d.vdate = :open4 AND {$openingSrc})";

    $sql = "
        SELECT l.id, l.code, l.name, l.type, l.group_id, l.parent_ledger_id, l.opening_balance, l.opening_side, lg.name AS group_name, lg.master_key, COALESCE(lg.is_cash_or_bank, 0) AS is_cash_or_bank,
               COALESCE(b.op_dr, 0) AS op_dr, COALESCE(b.op_cr, 0) AS op_cr,
               COALESCE(b.tx_dr, 0) AS tx_dr, COALESCE(b.tx_cr, 0) AS tx_cr,
               COALESCE(b.pre_fy_dr, 0) AS pre_fy_dr, COALESCE(b.pre_fy_cr, 0) AS pre_fy_cr
        FROM ledgers l
        LEFT JOIN ledger_groups lg ON lg.id = l.group_id
        LEFT JOIN (
            SELECT e.ledger_id,
                   SUM(CASE WHEN ({$openingAt} OR d.vdate < :from1) AND e.entry_type = 'debit' THEN e.amount ELSE 0 END) AS op_dr,
                   SUM(CASE WHEN ({$openingAt2} OR d.vdate < :from2) AND e.entry_type = 'credit' THEN e.amount ELSE 0 END) AS op_cr,
                   SUM(CASE WHEN d.vdate BETWEEN :from3 AND :to1 AND NOT {$openingAt3} AND e.entry_type = 'debit' THEN e.amount ELSE 0 END) AS tx_dr,
                   SUM(CASE WHEN d.vdate BETWEEN :from4 AND :to2 AND NOT {$openingAt4} AND e.entry_type = 'credit' THEN e.amount ELSE 0 END) AS tx_cr,
                   SUM(CASE WHEN d.vdate < :fy_start1 AND e.entry_type = 'debit' THEN e.amount ELSE 0 END) AS pre_fy_dr,
                   SUM(CASE WHEN d.vdate < :fy_start2 AND e.entry_type = 'credit' THEN e.amount ELSE 0 END) AS pre_fy_cr
            FROM voucher_entries e
            INNER JOIN (
                SELECT id, voucher_date AS vdate, source_type, cost_centre
                FROM vouchers
                WHERE {$voucherWhere}
            ) d ON d.id = e.voucher_id
            {$entryWhere}
            GROUP BY e.ledger_id
        ) b ON b.ledger_id = l.id
        WHERE l.company_id = :company_id2
    ";
    $fyBoundary = $fyStart !== null && $fyStart !== '' ? $fyStart : $from;
    $params = $subParams + [
        'from1' => $from, 'from2' => $from, 'from3' => $from, 'from4' => $from,
        'open1' => $from, 'open2' => $from, 'open3' => $from, 'open4' => $from,
        'to1' => $to, 'to2' => $to,
        'fy_start1' => $fyBoundary, 'fy_start2' => $fyBoundary,
        'company_id2' => $scopeCompanyId,
    ];
    if ($groupId > 0) {
        $sql .= ' AND l.group_id = :group_id';
        $params['group_id'] = $groupId;
    }
    if ($ledgerId > 0) {
        $sql .= ' AND l.id = :ledger_id';
        $params['ledger_id'] = $ledgerId;
    }
    $sql .= ' ORDER BY l.code ASC';

    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll();

    $useFyReset = $fyStart !== null && $fyStart !== '';
    $retainedBroughtForward = 0.0; // net CREDIT = cumulative prior-years profit
    // Direct openings are entered ONE SIDE AT A TIME, so unlike a voucher they
    // do not balance among themselves. Their net is the figure every ledger
    // account is short of — reported below as its own line rather than parked
    // in a real account somebody could post to.
    $directOpeningNet = 0.0; // debit-positive
    foreach ($rows as &$row) {
        $opDr = (float) $row['op_dr'];
        $opCr = (float) $row['op_cr'];
        // Direct openings pre-date the voucher register. They belong in the
        // opening column for every reporting window, never in movement.
        // Unallocated direct openings cannot be attributed to a dimension.
        $directOpening = array_filter($dims) === [] ? round((float) ($row['opening_balance'] ?? 0), 2) : 0.0;
        if ($directOpening > 0.004) {
            if ((string) ($row['opening_side'] ?? 'debit') === 'credit') {
                $opCr += $directOpening;
                $directOpeningNet -= $directOpening;
            } else {
                $opDr += $directOpening;
                $directOpeningNet += $directOpening;
            }
        }
        if ($useFyReset) {
            $nature = rc_ledger_nature($row);
            if ($nature === 'revenue' || $nature === 'expense') {
                // Temporary account: opening = current-fiscal-year activity
                // before the report window only. Everything earlier belongs
                // to prior years' profit and moves to retained earnings.
                $retainedBroughtForward += (float) $row['pre_fy_cr'] - (float) $row['pre_fy_dr'];
                $opDr -= (float) $row['pre_fy_dr'];
                $opCr -= (float) $row['pre_fy_cr'];
            }
        }
        // Written back for EVERY row, not just the temporary ones. op_dr and
        // op_cr are the raw opening columns reports read; leaving them as the
        // SQL returned them while opening_net carried the direct opening left
        // the two disagreeing, and a trial balance summing op_dr/op_cr came up
        // short by exactly the openings entered on the ledgers themselves.
        $row['op_dr'] = $opDr;
        $row['op_cr'] = $opCr;
        $opening = $opDr - $opCr;
        $closing = $opening + (float) $row['tx_dr'] - (float) $row['tx_cr'];
        $row['opening_net'] = $opening;
        $row['closing_net'] = $closing;
        $row['op_side_dr'] = max(0.0, $opening);
        $row['op_side_cr'] = max(0.0, -$opening);
        $row['cl_side_dr'] = max(0.0, $closing);
        $row['cl_side_cr'] = max(0.0, -$closing);
    }
    unset($row);

    if ($useFyReset && abs($retainedBroughtForward) >= 0.005 && $groupId <= 0 && $ledgerId <= 0) {
        // One computed equity line carries the prior years' cumulative
        // result. It is NOT a plug figure: it equals, by construction, the
        // exact amount removed from the temporary accounts' openings above,
        // so total debits still equal total credits. A loss shows as an
        // opening DEBIT (negative retained earnings), never as income.
        $opening = -$retainedBroughtForward; // debit-positive convention
        $rows[] = [
            'id' => 0, 'code' => '', 'name' => 'Retained Earnings b/f',
            'type' => 'equity', 'group_name' => 'Retained Earnings',
            'master_key' => 'equity', 'is_cash_or_bank' => 0,
            'op_dr' => max(0.0, $opening), 'op_cr' => max(0.0, -$opening),
            'tx_dr' => 0.0, 'tx_cr' => 0.0,
            'pre_fy_dr' => 0.0, 'pre_fy_cr' => 0.0,
            'opening_net' => $opening, 'closing_net' => $opening,
            'op_side_dr' => max(0.0, $opening), 'op_side_cr' => max(0.0, -$opening),
            'cl_side_dr' => max(0.0, $opening), 'cl_side_cr' => max(0.0, -$opening),
        ];
    }

    if (abs($directOpeningNet) >= 0.005 && $groupId <= 0 && $ledgerId <= 0) {
        // The counterpart of an opening balance is not an account. It is the
        // rest of the opening balances.
        //
        // This used to be a real equity ledger, "Opening Balance Adjustments",
        // credited by a contra leg on every opening journal. That made a plug
        // figure look like an account: it held a balance on the balance sheet,
        // it appeared in the chart, and anybody could post to it by hand.
        //
        // Entered one side at a time, the openings no longer balance among
        // themselves, and the amount they are short by IS the difference. It
        // is computed, carries no transactions, and cannot be posted to. It
        // sits in opening and closing alike, because nothing happened to it
        // during the period — the whole point is that it is not an event.
        $difference = -$directOpeningNet; // debit-positive convention
        $rows[] = [
            'id' => 0, 'code' => '', 'name' => 'Difference in Opening Balances',
            'type' => 'equity', 'group_name' => 'Difference in Opening Balances',
            'master_key' => 'equity', 'is_cash_or_bank' => 0,
            'op_dr' => max(0.0, $difference), 'op_cr' => max(0.0, -$difference),
            'tx_dr' => 0.0, 'tx_cr' => 0.0,
            'pre_fy_dr' => 0.0, 'pre_fy_cr' => 0.0,
            'opening_net' => $difference, 'closing_net' => $difference,
            'op_side_dr' => max(0.0, $difference), 'op_side_cr' => max(0.0, -$difference),
            'cl_side_dr' => max(0.0, $difference), 'cl_side_cr' => max(0.0, -$difference),
        ];
    }

    return $rows;
}

/** The selected fiscal year's start date from the report context, or null. */
function rc_ctx_fy_start(array $ctx): ?string
{
    $fyStart = (string) ($ctx['fy_start'] ?? '');
    return $fyStart !== '' ? $fyStart : null;
}

function rc_ledger_nature(array $row): string
{
    $type = (string) ($row['type'] ?? '');
    if (in_array($type, ['asset', 'liability', 'equity', 'revenue', 'expense'], true)) {
        return $type;
    }
    return ledger_master_nature((string) ($row['master_key'] ?? '')) ?? 'asset';
}

/**
 * Every voucher entry line for one or more ledgers, in date order. There is no
 * row limit on purpose: a statement cut short shows a wrong closing balance.
 */
function rc_entry_lines(int $scopeCompanyId, array $ledgerIds, string $from, string $to, array $dims = []): array
{
    if ($ledgerIds === []) {
        return [];
    }
    $placeholders = implode(',', array_fill(0, count($ledgerIds), '?'));
    $dimensionSql = '';
    $dimensionParams = [];
    foreach (['location', 'department', 'cost_centre'] as $key) {
        if (trim((string) ($dims[$key] ?? '')) === '') continue;
        $column = $key === 'cost_centre' ? "COALESCE(NULLIF(e.cost_centre, ''), v.cost_centre)" : 'v.' . $key;
        $dimensionSql .= " AND {$column} = ?";
        $dimensionParams[] = $dims[$key];
    }
    $openingSql = accounting_opening_source_sql('v.source_type');
    $sql = "
        SELECT e.ledger_id, e.entry_type, e.amount, e.memo,
               v.voucher_no, v.voucher_type, v.narration, v.reference_no,
               v.voucher_date AS vdate,
               l.code AS ledger_code, l.name AS ledger_name
        FROM voucher_entries e
        INNER JOIN vouchers v ON v.id = e.voucher_id AND v.status = 'posted' AND v.company_id = ?
        INNER JOIN ledgers l ON l.id = e.ledger_id
        WHERE e.ledger_id IN ({$placeholders})
          AND v.voucher_date BETWEEN ? AND ?
          AND NOT (v.voucher_date = ? AND {$openingSql})
          {$dimensionSql}
        ORDER BY vdate ASC, v.id ASC, e.id ASC
    ";
    $stmt = db()->prepare($sql);
    $stmt->execute(array_merge([$scopeCompanyId], $ledgerIds, [$from, $to, $from], $dimensionParams));
    return $stmt->fetchAll();
}

// ---------------------------------------------------------------------------
// Report generators. Each returns columns/rows/totals for the generic renderer.
// ---------------------------------------------------------------------------
function rc_generate(string $reportId, int $scopeCompanyId, string $from, string $to, array $ctx): array
{
    return rc_tidy_report(rc_build_report($reportId, $scopeCompanyId, $from, $to, $ctx));
}

/**
 * One way of writing things in every report, whoever wrote the query: "–" for
 * nothing, brackets for a negative figure, readable dates, and no program
 * codes. The screen, the print page, the PDF and the workbook all follow it.
 */
function rc_tidy_report(array $report): array
{
    $columns = (array) ($report['columns'] ?? []);
    $tidy = static function ($cells) use ($columns): array {
        $out = [];
        foreach (array_values((array) $cells) as $index => $cell) {
            $text = is_array($cell) ? $cell : trim((string) $cell);
            if (is_string($text)) {
                $isFigure = ($columns[$index][1] ?? 'left') === 'right';
                if ($text === '-' || $text === '—' || ($isFigure && preg_match('/^-?0\.0+$/', $text) === 1)) {
                    $text = '–';
                } elseif ($isFigure && preg_match('/^-([\d,]+(?:\.\d+)?)(%?)$/', $text, $m) === 1) {
                    $text = '(' . $m[1] . ')' . $m[2];
                } elseif (preg_match('/^\d{4}-\d{2}-\d{2}$/', $text) === 1) {
                    $text = app_date($text);
                } elseif (($columns[$index][0] ?? '') === 'Code') {
                    $text = account_code_text($text);
                }
            }
            $out[$index] = $text;
        }
        return $out;
    };
    foreach ((array) ($report['rows'] ?? []) as $key => $row) {
        if (isset($row['cells'])) {
            $report['rows'][$key]['cells'] = $tidy($row['cells']);
        } else {
            $report['rows'][$key] = $tidy($row);
        }
    }
    if (($report['totals'] ?? null) !== null) {
        // A row of dashes under "No data" says nothing.
        $report['totals'] = ($report['rows'] ?? []) === [] ? null : $tidy($report['totals']);
    }

    return $report;
}

/** The cells of one row for a CSV file: a spreadsheet reads -1,234.00 as a number, brackets only sometimes. */
function rc_csv_cells(array $cells): array
{
    return array_map(static fn ($cell): string => (string) preg_replace('/^\(([\d,]+(?:\.\d+)?)\)(%?)$/', '-$1$2', (string) $cell), $cells);
}

/**
 * When no account has a readable code the column is only empty space, so it is
 * left out where the report is shown. The report itself keeps every column, so
 * code that reads a cell by its position is never one out.
 */
function rc_without_blank_code(array $report): array
{
    if (($report['columns'][0][0] ?? '') === 'Code' && ($report['rows'] ?? []) !== []) {
        foreach ($report['rows'] as $row) {
            if ((string) (rc_row_cells($row)[0] ?? '') !== '') {
                return $report;
            }
        }
        array_shift($report['columns']);
        foreach ($report['rows'] as $key => $row) {
            $cells = rc_row_cells($row);
            array_shift($cells);
            $meta = rc_row_meta($row);
            if (isset($meta['label_cell'])) {
                $meta['label_cell'] = max(0, (int) $meta['label_cell'] - 1);
            }
            $report['rows'][$key] = rc_row($cells, rc_row_style($row), $meta);
        }
        if (($report['totals'] ?? null) !== null) {
            array_shift($report['totals']);
        }
        if (isset($report['name_cell'])) {
            $report['name_cell'] = max(0, (int) $report['name_cell'] - 1);
        }
    }
    return $report;
}

/** How a column behaves when space is short: figures and short facts stay on one line, words wrap. */
function rc_column_kind(array $column): string
{
    if (($column[1] ?? 'left') === 'right') {
        return 'figure';
    }
    $name = trim((string) ($column[0] ?? ''));
    if ($name === 'Note') {
        return 'note';
    }
    return preg_match('~^(date|received on|paid on|due|due date|due status|due days|voucher|voucher no\.?|voucher type|voucher / ref\.?|code|item code|asset code|type|status|invoice|dr/cr|unit|uom|started|completed|sku|order|case)$~i', $name) === 1 ? 'short' : 'words';
}

function rc_build_report(string $reportId, int $scopeCompanyId, string $from, string $to, array $ctx): array
{
    if (function_exists('company_report_module') && ($module = company_report_module($reportId))) require_company_module($module, $scopeCompanyId);
    $sym = $ctx['currency'];
    $ctx += ['vtype' => '', 'group_id' => 0, 'ledger_id' => 0, 'item_id' => 0, 'biz' => 'all', 'dims' => [],
             'company_id' => $scopeCompanyId, 'company_name' => '', 'subsidiaries' => []];
    switch ($reportId) {
        case 'jewellery-aml-register': {
            require_once __DIR__ . '/jewellery_aml.php';
            if (jw_aml_ready()) {
                jw_aml_scan($scopeCompanyId, $from, $to, 0);
            }
            $cases = jw_aml_cases($scopeCompanyId, $from, $to);
            $rows = [];
            $amount = 0.0;
            foreach ($cases as $case) {
                $amount += (float) $case['aggregate_amount'];
                $rows[] = rc_row([
                    '#' . $case['id'], $case['case_type'], app_date((string) $case['case_date']),
                    $case['due_on'] ? app_date((string) $case['due_on']) : 'Review promptly',
                    $case['party_name'], $case['rule_code'], (string) $case['transaction_count'],
                    rc_fmt((float) $case['aggregate_amount']), (string) $case['risk_score'],
                    ucwords(str_replace('_', ' ', (string) $case['status'])),
                ]);
            }
            return [
                'number' => 'AML-1', 'title' => 'Jewellery AML / goAML Register',
                'subtitle' => 'Automatically detected FIU-Nepal reporting candidates. STR/SAR rows remain subject to compliance-officer review.',
                'columns' => [['Case','left',''],['Type','left',''],['Date','left',''],['Due','left',''],['Customer','left',''],['Rule','left',''],['Txns','right',''],['Amount','right',''],['Risk','right',''],['Status','left','']],
                'rows' => $rows, 'totals' => ['', 'Total', '', '', '', '', (string) array_sum(array_map(static fn($c)=>(int)$c['transaction_count'],$cases)), rc_fmt($amount), '', ''],
            ];
        }
        case 'trial-balance': {
            $balances = rc_ledger_balances($scopeCompanyId, $from, $to, (string) $ctx['vtype'], (int) $ctx['group_id'], (int) $ctx['ledger_id'], (array) ($ctx['dims'] ?? []), rc_ctx_fy_start($ctx));
            $groupStmt = db()->prepare('SELECT * FROM ledger_groups WHERE company_id = ?');
            $groupStmt->execute([$scopeCompanyId]);
            $tree = coa_trial_balance_rows($balances, $groupStmt->fetchAll(PDO::FETCH_ASSOC), (bool) ($ctx['hide_zero'] ?? false));
            $rows = $tree['rows'];
            $grand = $tree['totals'];
            return [
                'number' => '1',
                'title' => 'Trial Balance',
                'subtitle' => 'Ledger balances by master and group. Click a row to expand or drill into the ledger.',
                'columns' => [
                    ['Code', 'left', ''], ['Particulars', 'left', ''],
                    ['Dr.', 'right', 'Opening Balance'], ['Cr.', 'right', 'Opening Balance'],
                    ['Dr.', 'right', 'Transactions'], ['Cr.', 'right', 'Transactions'],
                    ['Dr.', 'right', 'Closing Balance'], ['Cr.', 'right', 'Closing Balance'],
                ],
                'rows' => $rows,
                'totals' => ['', 'Total', rc_fmt($grand[0]), rc_fmt($grand[1]), rc_fmt($grand[2]), rc_fmt($grand[3]), rc_fmt($grand[4]), rc_fmt($grand[5])],
            ];
        }

        case 'profit-loss': {
            $orgType = in_array((string) $ctx['biz'], ['manufacturing', 'trading', 'service'], true)
                ? (string) $ctx['biz']
                : (string) ($ctx['org_default'] ?? 'service');
            [$prevFrom, $prevTo] = rc_previous_period($from, $to);
            $plDims = array_filter((array) ($ctx['dims'] ?? []), static fn ($value): bool => trim((string) $value) !== '');
            $cur = rc_pl_figures($scopeCompanyId, $from, $to, $plDims);
            $prev = rc_pl_figures($scopeCompanyId, $prevFrom, $prevTo, $plDims);

            $columns = [
                ['Code', 'left', ''], ['Particulars', 'left', ''],
                ['Current Period (' . $sym . ')', 'right', ''], ['Previous Period (' . $sym . ')', 'right', ''],
            ];
            $note = 0;
            $line = static function (string $label, float $c, float $p, string $style = '', bool $numbered = true, bool $negative = false) use (&$note): array {
                if ($numbered) {
                    $note++;
                }
                $cs = $negative ? -$c : $c;
                $ps = $negative ? -$p : $p;
                [$var, $pct] = rc_variance_cells($c, $p);
                return rc_row(['', $label, rc_fmt($cs), rc_fmt($ps)], $style);
            };

            $rows = [];
            if ($orgType === 'service') {
                $number = '2C';
                $titleSuffix = 'Service';

                // Master -> Group -> Ledger hierarchy from period movements,
                // with the classic profit checkpoints between sections.
                $balancesCur = rc_ledger_balances($scopeCompanyId, $from, $to, '', 0, 0, (array) ($ctx['dims'] ?? []));
                $balancesPrev = rc_ledger_balances($scopeCompanyId, $prevFrom, $prevTo, '', 0, 0, (array) ($ctx['dims'] ?? []));
                $prevMovement = [];
                foreach ($balancesPrev as $pb) {
                    $nature = rc_ledger_nature($pb);
                    $prevMovement[(int) $pb['id']] = $nature === 'revenue'
                        ? (float) $pb['tx_cr'] - (float) $pb['tx_dr']
                        : (float) $pb['tx_dr'] - (float) $pb['tx_cr'];
                }
                // Budgets (annual, per ledger) add Budget / Budget Variance
                // columns whenever any budget exists for this period's FY.
                $budgetById = [];
                if (table_exists('budgets')) {
                    try {
                        $budgetFyStmt = db()->prepare('SELECT id FROM fiscal_years WHERE company_id = :cid AND start_date <= :f AND end_date >= :t ORDER BY is_default DESC, id DESC LIMIT 1');
                        $budgetFyStmt->execute(['cid' => $scopeCompanyId, 'f' => $from, 't' => $to]);
                        $budgetFyId = (int) ($budgetFyStmt->fetchColumn() ?: 0);
                        if ($budgetFyId > 0) {
                            $budgetStmt = db()->prepare('SELECT ledger_id, amount FROM budgets WHERE company_id = :cid AND fiscal_year_id = :fy AND amount <> 0');
                            $budgetStmt->execute(['cid' => $scopeCompanyId, 'fy' => $budgetFyId]);
                            $budgetById = array_map('floatval', $budgetStmt->fetchAll(PDO::FETCH_KEY_PAIR));
                        }
                    } catch (Throwable $exception) {
                        $budgetById = [];
                    }
                }
                $hasBudgets = $budgetById !== [];
                if ($hasBudgets) {
                    $columns[] = ['Budget (' . $sym . ')', 'right', ''];
                    $columns[] = ['Budget Var (' . $sym . ')', 'right', ''];
                }

                $plCells = static function (string $label, string $note, float $c, float $p, float $budget = 0.0) use ($hasBudgets): array {
                    [$var, $pct] = rc_variance_cells($c, $p);
                    $cells = [$note, $label, rc_fmt($c), rc_fmt($p)];
                    if ($hasBudgets) {
                        $cells[] = rc_fmt($budget);
                        $cells[] = abs($budget) > 0.004 ? rc_fmt($c - $budget) : '–';
                    }
                    return $cells;
                };
                $plSections = [
                    ['no' => '1', 'label' => 'Revenue', 'masters' => ['direct_income'], 'revenue' => true],
                    ['no' => '2', 'label' => 'Direct Costs', 'masters' => ['direct_expense'], 'revenue' => false],
                    ['no' => '3', 'label' => 'Operating and Administrative Expenses', 'masters' => ['indirect_expense'], 'revenue' => false],
                    ['no' => '4', 'label' => 'Other Income', 'masters' => ['indirect_income'], 'revenue' => true],
                ];
                $plGroupStmt = db()->prepare('SELECT id, code FROM ledger_groups WHERE company_id = ?');
                $plGroupStmt->execute([$scopeCompanyId]);
                $plGroupCodes = $plGroupStmt->fetchAll(PDO::FETCH_KEY_PAIR);
                $sectionTotals = [];
                $sectionRows = [];
                foreach ($plSections as $def) {
                    $isRevenue = (bool) $def['revenue'];
                    $section = rc_group_balances($balancesCur, $def['masters'], static function (array $b) use ($isRevenue, $prevMovement, $budgetById): array {
                        $curMove = $isRevenue
                            ? (float) $b['tx_cr'] - (float) $b['tx_dr']
                            : (float) $b['tx_dr'] - (float) $b['tx_cr'];
                        return [$curMove, (float) ($prevMovement[(int) $b['id']] ?? 0.0), (float) ($budgetById[(int) $b['id']] ?? 0.0)];
                    }, (bool)($ctx['hide_zero'] ?? false));
                    $sum = $section['sum'] + [0.0, 0.0, 0.0];
                    $node = 'p' . $def['no'];
                    $secRows = [rc_row($plCells($def['label'], '', (float) $sum[0], (float) $sum[1], (float) $sum[2]), 'bold', ['level' => 0, 'node' => $node, 'label_cell'=>1])];
                    $gi = 0;
                    foreach ($section['groups'] as $groupName => $groupData) {
                        $gi++;
                        $gnode = $node . '.' . $gi;
                        $gsum = $groupData['sum'] + [0.0, 0.0, 0.0];
                        $groupCode = (string)($plGroupCodes[(int)($groupData['ledgers'][0]['b']['group_id'] ?? 0)] ?? '');
                        $secRows[] = rc_row($plCells($groupName, $groupCode, (float) $gsum[0], (float) $gsum[1], (float) $gsum[2]), 'bold', ['level' => 1, 'node' => $gnode, 'parent' => $node, 'label_cell'=>1]);
                        foreach ($groupData['ledgers'] as $ledgerLine) {
                            $ledgerVals = $ledgerLine['vals'] + [0.0, 0.0, 0.0];
                            $secRows[] = rc_row($plCells((string) $ledgerLine['b']['name'], (string)$ledgerLine['b']['code'], (float) $ledgerVals[0], (float) $ledgerVals[1], (float) $ledgerVals[2]), '', ['level' => 2, 'parent' => $gnode, 'ledger_id' => (int) $ledgerLine['b']['id'], 'label_cell'=>1]);
                        }
                    }
                    $sectionTotals[$def['no']] = [(float) $sum[0], (float) $sum[1], (float) $sum[2]];
                    $sectionRows[$def['no']] = $secRows;
                }

                $rows = array_merge($sectionRows['1'], $sectionRows['2']);
                $grossCur = $sectionTotals['1'][0] - $sectionTotals['2'][0];
                $grossPrev = $sectionTotals['1'][1] - $sectionTotals['2'][1];
                $grossBudget = $sectionTotals['1'][2] - $sectionTotals['2'][2];
                $rows[] = rc_row($plCells('GROSS PROFIT', '', $grossCur, $grossPrev, $grossBudget), 'total');
                $rows = array_merge($rows, $sectionRows['4'], $sectionRows['3']);
                $netCur = $grossCur + $sectionTotals['4'][0] - $sectionTotals['3'][0];
                $netPrev = $grossPrev + $sectionTotals['4'][1] - $sectionTotals['3'][1];
                $netBudget = $grossBudget + $sectionTotals['4'][2] - $sectionTotals['3'][2];
                $rows[] = rc_row($plCells('NET PROFIT FOR THE PERIOD', '', $netCur, $netPrev, $netBudget), 'total');
            } else {
                $number = $orgType === 'manufacturing' ? '2A' : '2B';
                $titleSuffix = ucfirst($orgType);

                // A headline, then the group and the accounts that make it up.
                $detail = static function (string $label, string $key, string $style = '', bool $negative = false) use ($cur, $prev): array {
                    $sign = $negative ? -1.0 : 1.0;
                    $groups = [];
                    foreach ([0 => $cur, 1 => $prev] as $slot => $figures) {
                        foreach ((array) ($figures['accounts'][$key] ?? []) as $id => $entry) {
                            $group = (string) (($entry['ledger']['group_name'] ?? '') !== '' ? $entry['ledger']['group_name'] : 'Ungrouped');
                            $groups[$group][$id] ??= ['ledger' => $entry['ledger'], 'amounts' => [0.0, 0.0]];
                            $groups[$group][$id]['amounts'][$slot] = $sign * (float) $entry['amount'];
                        }
                    }
                    $amounts = [rc_fmt($sign * (float) $cur[$key]), rc_fmt($sign * (float) $prev[$key])];
                    if ($groups === []) {
                        return [rc_row(array_merge(['', $label], $amounts), $style)];
                    }
                    ksort($groups);
                    $node = 't-' . $key;
                    $out = [rc_row(array_merge(['', $label], $amounts), 'bold', ['level' => 0, 'node' => $node, 'label_cell' => 1])];
                    $number = 0;
                    foreach ($groups as $group => $entries) {
                        $groupNode = $node . '.' . (++$number);
                        $out[] = rc_row(['', $group,
                            rc_fmt(array_sum(array_map(static fn (array $entry): float => $entry['amounts'][0], $entries))),
                            rc_fmt(array_sum(array_map(static fn (array $entry): float => $entry['amounts'][1], $entries))),
                        ], 'bold', ['level' => 1, 'node' => $groupNode, 'parent' => $node, 'label_cell' => 1]);
                        uasort($entries, static fn (array $a, array $b): int => strnatcasecmp((string) $a['ledger']['code'], (string) $b['ledger']['code']));
                        foreach ($entries as $id => $entry) {
                            $out[] = rc_row([(string) $entry['ledger']['code'], (string) $entry['ledger']['name'],
                                rc_fmt($entry['amounts'][0]), rc_fmt($entry['amounts'][1]),
                            ], '', ['level' => 2, 'parent' => $groupNode, 'ledger_id' => (int) $id, 'label_cell' => 1]);
                        }
                    }
                    return $out;
                };

                array_push($rows, ...$detail('Gross Sales', 'gross_sales'));
                array_push($rows, ...$detail('Less: Sales Returns', 'sales_returns', '', true));
                $rows[] = $line('Net Sales', $cur['net_sales'], $prev['net_sales'], 'bold', false);

                // THE WORKING BEHIND THE COST, where the stock records can
                // show it. One line reading "Cost of Goods Sold" is a figure
                // nobody can check; opening, purchases and closing are the
                // three a reader can tie to the stock summary and the
                // supplier bills. A company keeping no stock keeps the single
                // line, because a trading account made of noughts would
                // report a real cost of sales as nothing at all.
                // The stock records carry no branch, department or cost centre, so
                // a filtered statement shows the cost from the accounts alone.
                $trade = $plDims === [] ? rc_trading_figures($scopeCompanyId, $from, $to) : ['available' => false];
                $tradePrev = $trade['available']
                    ? rc_trading_figures($scopeCompanyId, $prevFrom, $prevTo)
                    : $trade;
                if ($trade['available']) {
                    $rows[] = $line('Opening Stock', $trade['opening'], $tradePrev['opening']);
                    $rows[] = $line('Add: Purchases', $trade['purchases'], $tradePrev['purchases']);
                    if (abs($trade['other_in']) > 0.004 || abs($tradePrev['other_in']) > 0.004) {
                        $rows[] = $line('Add: Other stock inward (production, returns)', $trade['other_in'], $tradePrev['other_in']);
                    }
                    if (abs($trade['damage']) > 0.004 || abs($tradePrev['damage']) > 0.004) {
                        $rows[] = $line('Less: Damage, loss and write-off', $trade['damage'], $tradePrev['damage'], '', true, true);
                    }
                    if (abs($trade['returns']) > 0.004 || abs($tradePrev['returns']) > 0.004) {
                        $rows[] = $line('Less: Purchase returns', $trade['returns'], $tradePrev['returns'], '', true, true);
                    }
                    $rows[] = $line('Less: Closing Stock', $trade['closing'], $tradePrev['closing'], '', true, true);
                    $rows[] = $line('Cost of stock consumed', $trade['consumed'], $tradePrev['consumed'], 'bold', false);

                    // Stock moves for reasons that are not sales, and the COGS
                    // ledger only ever hears about the sales. Saying which is
                    // which beats presenting either one as the other.
                    //
                    // Under the periodic system there is nothing to reconcile:
                    // the working and the cost of sales are the same ledger
                    // balances read twice, so a difference line would always be
                    // nought and would only invite somebody to look for a
                    // meaning in it.
                    $drift = $trade['from_ledger'] ? 0.0 : $cur['cogs'] - $trade['consumed'];
                    $driftPrev = $trade['from_ledger'] ? 0.0 : $prev['cogs'] - $tradePrev['consumed'];
                    if (abs($drift) > 0.004 || abs($driftPrev) > 0.004) {
                        // Either way round it is worth seeing. Positive is
                        // direct cost that never was stock — freight inward,
                        // direct wages. Negative is stock that moved without
                        // the ledger being told, which is a gap, not a cost.
                        $rows[] = $line($drift < -0.004
                            ? 'Less: Stock used but not charged in the accounts'
                            : 'Add: Direct costs that did not come out of stock', $drift, $driftPrev);
                    }
                }
                array_push($rows, ...$detail('Cost of Goods Sold', 'cogs', 'bold'));
                $rows[] = $line('Gross Profit', $cur['gross_profit'], $prev['gross_profit'], 'bold', false);
                if (abs($cur['other_income']) > 0.004 || abs($prev['other_income']) > 0.004) {
                    array_push($rows, ...$detail('Other Operating Income', 'other_income'));
                }
                array_push($rows, ...$detail('Operating Expenses', 'operating_expenses'));
                $rows[] = $line('Operating Profit', $cur['operating_profit'], $prev['operating_profit'], 'bold', false);
                array_push($rows, ...$detail('Finance Cost', 'finance_cost'));
                $rows[] = $line('Profit Before Tax', $cur['pbt'], $prev['pbt'], 'bold', false);
                array_push($rows, ...$detail('Income Tax Expense', 'income_tax'));
                $rows[] = $line('Profit After Tax', $cur['pat'], $prev['pat'], 'total', false);
            }

            return [
                'number' => $number,
                'title' => 'Profit or Loss Statement (' . $titleSuffix . ')',
                'org_label' => $titleSuffix . ' Organization',
                'subtitle' => 'Profit or Loss Statement — ' . $titleSuffix . ' Organization, with previous-period comparison.',
                'columns' => $columns,
                'rows' => $rows,
                'totals' => null,
            ];
        }

        case 'balance-sheet': {
            $balances = rc_ledger_balances($scopeCompanyId, $from, $to, '', 0, 0, (array) ($ctx['dims'] ?? []), rc_ctx_fy_start($ctx));
            $asAtCur = app_date((string) $to);
            $asAtPrev = app_date(date('Y-m-d', strtotime($from . ' -1 day')));

            // Profit for the period folds into equity.
            $profitCur = 0.0;
            $profitPrev = 0.0;
            foreach ($balances as $b) {
                $nature = rc_ledger_nature($b);
                if ($nature === 'revenue') {
                    $profitCur += -(float) $b['closing_net'];
                    $profitPrev += -(float) $b['opening_net'];
                } elseif ($nature === 'expense') {
                    $profitCur -= (float) $b['closing_net'];
                    $profitPrev -= (float) $b['opening_net'];
                }
            }

            // Master -> Group -> Ledger with current, previous, variance.
            $sections = [
                ['no' => '1', 'label' => 'Non-Current Assets', 'masters' => ['non_current_asset'], 'sign' => 1],
                ['no' => '2', 'label' => 'Current Assets', 'masters' => ['current_asset'], 'sign' => 1],
                ['no' => '3', 'label' => 'Equity', 'masters' => ['equity'], 'sign' => -1],
                ['no' => '4', 'label' => 'Non-Current Liabilities', 'masters' => ['non_current_liability'], 'sign' => -1],
                ['no' => '5', 'label' => 'Current Liabilities', 'masters' => ['current_liability'], 'sign' => -1],
            ];
            $bsCells = static function (string $label, string $note, float $cur, float $prev): array {
                [$var, $pct] = rc_variance_cells($cur, $prev);
                return [$label, $note, rc_fmt($cur), rc_fmt($prev), $var, $pct];
            };
            $sectionTotals = [];
            $sectionRows = [];
            foreach ($sections as $def) {
                $sign = (int) $def['sign'];
                $section = rc_group_balances($balances, $def['masters'], static fn (array $b): array => [
                    $sign * (float) $b['closing_net'],
                    $sign * (float) $b['opening_net'],
                ]);
                $sum = $section['sum'] + [0.0, 0.0];
                $node = 's' . $def['no'];
                $rows = [];
                $rows[] = rc_row($bsCells($def['no'] . '. ' . $def['label'], $def['no'], (float) $sum[0], (float) $sum[1]), 'bold', ['level' => 0, 'node' => $node]);
                $gi = 0;
                foreach ($section['groups'] as $groupName => $groupData) {
                    $gi++;
                    $gnode = $node . '.' . $gi;
                    $gsum = $groupData['sum'] + [0.0, 0.0];
                    $rows[] = rc_row($bsCells($def['no'] . '.' . $gi . ' ' . $groupName, '', (float) $gsum[0], (float) $gsum[1]), 'bold', ['level' => 1, 'node' => $gnode, 'parent' => $node]);
                    foreach ($groupData['ledgers'] as $ledgerLine) {
                        $rows[] = rc_row($bsCells((string) $ledgerLine['b']['name'], '', (float) $ledgerLine['vals'][0], (float) $ledgerLine['vals'][1]), '', ['level' => 2, 'parent' => $gnode, 'ledger_id' => (int) $ledgerLine['b']['id']]);
                    }
                }
                $sectionTotals[$def['no']] = [(float) $sum[0], (float) $sum[1]];
                $sectionRows[$def['no']] = $rows;
            }

            $rows = [rc_row(['ASSETS', '', '', '', '', ''], 'section')];
            $rows = array_merge($rows, $sectionRows['1'], $sectionRows['2']);
            $totalAssetsCur = $sectionTotals['1'][0] + $sectionTotals['2'][0];
            $totalAssetsPrev = $sectionTotals['1'][1] + $sectionTotals['2'][1];
            $rows[] = rc_row($bsCells('TOTAL ASSETS', '', $totalAssetsCur, $totalAssetsPrev), 'total');

            $rows[] = rc_row(['EQUITY AND LIABILITIES', '', '', '', '', ''], 'section');
            $rows = array_merge($rows, $sectionRows['3']);
            // With a fiscal-year context, retained earnings brought forward is
            // its own equity row (from rc_ledger_balances) and this line holds
            // ONLY the selected year's result — the profit is never added twice.
            $rows[] = rc_row($bsCells('Profit / (Loss) for the period', '', $profitCur, $profitPrev), 'bold', ['level' => 1, 'parent' => 's3']);
            $rows = array_merge($rows, $sectionRows['4'], $sectionRows['5']);
            $equityCur = $sectionTotals['3'][0] + $profitCur;
            $equityPrev = $sectionTotals['3'][1] + $profitPrev;
            $totalEqLiabCur = $equityCur + $sectionTotals['4'][0] + $sectionTotals['5'][0];
            $totalEqLiabPrev = $equityPrev + $sectionTotals['4'][1] + $sectionTotals['5'][1];
            $rows[] = rc_row($bsCells('TOTAL EQUITY AND LIABILITIES', '', $totalEqLiabCur, $totalEqLiabPrev), 'total');

            return [
                'number' => '3',
                'title' => 'Statement of Financial Position',
                'as_at' => true,
                'subtitle' => 'As at ' . $asAtCur . ' — master, group, and ledger detail. Click rows to expand or drill down.',
                'columns' => [
                    ['Particulars', 'left', ''], ['Note', 'left', ''],
                    ['As at ' . $asAtCur . ' (' . $sym . ')', 'right', ''],
                    ['As at ' . $asAtPrev . ' (' . $sym . ')', 'right', ''],
                    ['Variance (' . $sym . ')', 'right', ''], ['Variance (%)', 'right', ''],
                ],
                'rows' => $rows,
                'totals' => null,
            ];
        }

        case 'cash-flow': {
            [$prevFrom, $prevTo] = rc_previous_period($from, $to);
            $cur = rc_cash_flow_figures($scopeCompanyId, $from, $to, rc_ctx_fy_start($ctx));
            $prev = rc_cash_flow_figures($scopeCompanyId, $prevFrom, $prevTo, rc_ctx_fy_start($ctx));
            // Activity, then money in and money out, then the accounts.
            $rows = [];
            $activities = ['operating' => ['Cash Flow from Operating Activities', '1'],
                'investing' => ['Cash Flow from Investing Activities', '2'],
                'financing' => ['Cash Flow from Financing Activities', '3']];
            foreach ($activities as $activity => [$activityLabel, $activityNote]) {
                $node = 'c' . $activityNote;
                $body = [];
                foreach (['in' => 'Cash received from', 'out' => 'Cash paid for'] as $direction => $directionLabel) {
                    $accounts = [];
                    foreach ([0 => $cur, 1 => $prev] as $slot => $figures) {
                        foreach ((array) ($figures['accounts'][$activity][$direction] ?? []) as $id => $entry) {
                            $accounts[$id] ??= ['ledger' => $entry['ledger'], 'amounts' => [0.0, 0.0]];
                            $accounts[$id]['amounts'][$slot] = (float) $entry['amount'];
                        }
                    }
                    if ($accounts === []) {
                        continue;
                    }
                    uasort($accounts, static fn (array $a, array $b): int => abs($b['amounts'][0]) <=> abs($a['amounts'][0]) ?: strnatcasecmp((string) $a['ledger']['name'], (string) $b['ledger']['name']));
                    $directionNode = $node . '.' . $direction;
                    $body[] = rc_row([$directionLabel, '',
                        rc_fmt(array_sum(array_map(static fn (array $entry): float => $entry['amounts'][0], $accounts))),
                        rc_fmt(array_sum(array_map(static fn (array $entry): float => $entry['amounts'][1], $accounts))),
                    ], 'bold', ['level' => 1, 'node' => $directionNode, 'parent' => $node]);
                    foreach ($accounts as $id => $entry) {
                        $body[] = rc_row([(string) $entry['ledger']['name'], '', rc_fmt($entry['amounts'][0]), rc_fmt($entry['amounts'][1])],
                            '', ['level' => 2, 'parent' => $directionNode, 'ledger_id' => (int) $id]);
                    }
                }
                $rows[] = rc_row([$activityLabel, $activityNote, rc_fmt($cur[$activity]), rc_fmt($prev[$activity])],
                    $body === [] ? '' : 'bold', $body === [] ? [] : ['level' => 0, 'node' => $node]);
                array_push($rows, ...$body);
            }
            array_push($rows,
                rc_row(['Net Increase / (Decrease) in Cash', '', rc_fmt($cur['net']), rc_fmt($prev['net'])], 'bold'),
                rc_row(['Opening Cash and Bank Balance', '', rc_fmt($cur['opening']), rc_fmt($prev['opening'])], 'bold'),
                rc_row(['Closing Cash and Bank Balance', '', rc_fmt($cur['closing']), rc_fmt($prev['closing'])], 'total'),
            );
            return [
                'number' => '4',
                'title' => 'Cash Flow Statement',
                'subtitle' => 'Cash received and paid by activity and account, with previous-period comparison.',
                'columns' => [
                    ['Particulars', 'left', ''], ['Note', 'left', ''],
                    ['Current Period (' . $sym . ')', 'right', ''], ['Previous Period (' . $sym . ')', 'right', ''],
                ],
                'rows' => $rows,
                'totals' => null,
            ];
        }

        case 'ledger-report': {
            // Account statement for one ledger (defaults to the cash ledger).
            $ledgerId = (int) $ctx['ledger_id'];
            $allBalances = rc_ledger_balances($scopeCompanyId, $from, $to, '', 0, 0, (array) ($ctx['dims'] ?? []), rc_ctx_fy_start($ctx));
            $target = null;
            foreach ($allBalances as $b) {
                if ($ledgerId > 0 && (int) $b['id'] === $ledgerId) {
                    $target = $b;
                    break;
                }
                if ($ledgerId <= 0 && $target === null && (int) $b['is_cash_or_bank'] === 1) {
                    $target = $b;
                }
            }
            $target = $target ?? ($allBalances[0] ?? null);
            if ($target === null) {
                return ['number' => '5', 'title' => 'Ledger Report', 'subtitle' => 'No ledgers exist for this company.', 'columns' => [['Info', 'left', '']], 'rows' => [], 'totals' => null];
            }

            $running = (float) $target['opening_net'];
            $drCr = static fn (float $bal): string => $bal >= 0 ? 'Dr' : 'Cr';
            $rows = [
                rc_row([app_date((string) $from), 'Opening', '–', 'Opening Balance', '–', rc_fmt(max(0, $running)), rc_fmt(max(0, -$running)), number_format(abs($running), 2), $drCr($running)], 'bold'),
            ];
            $totalDr = 0.0;
            $totalCr = 0.0;
            foreach (rc_entry_lines($scopeCompanyId, [(int) $target['id']], $from, $to, (array) ($ctx['dims'] ?? [])) as $lineRow) {
                $amount = (float) $lineRow['amount'];
                $isDebit = (string) $lineRow['entry_type'] === 'debit';
                $running += $isDebit ? $amount : -$amount;
                $totalDr += $isDebit ? $amount : 0;
                $totalCr += $isDebit ? 0 : $amount;
                $rows[] = [
                    app_date((string) $lineRow['vdate']),
                    ucwords(str_replace('_', ' ', (string) $lineRow['voucher_type'])),
                    (string) $lineRow['voucher_no'],
                    (string) ($lineRow['memo'] ?: ($lineRow['narration'] ?: '–')),
                    (string) ($lineRow['reference_no'] ?: '–'),
                    $isDebit ? rc_fmt($amount) : '–',
                    $isDebit ? '–' : rc_fmt($amount),
                    number_format(abs($running), 2),
                    $drCr($running),
                ];
            }
            return [
                'number' => '5',
                'title' => 'Ledger Report',
                'entity_line' => 'Account: ' . $target['name'] . (account_code_text((string) $target['code']) !== '' ? ' (' . $target['code'] . ')' : ''),
                'subtitle' => 'Account statement with running balance for ' . $target['name'] . '.',
                'columns' => [
                    ['Date', 'left', ''], ['Voucher Type', 'left', ''], ['Voucher No.', 'left', ''],
                    ['Particulars', 'left', ''], ['Reference', 'left', ''],
                    ['Debit (' . $sym . ')', 'right', ''], ['Credit (' . $sym . ')', 'right', ''],
                    ['Balance (' . $sym . ')', 'right', ''], ['Dr/Cr', 'left', ''],
                ],
                'rows' => $rows,
                'totals' => ['', '', '', 'Total', '', rc_fmt($totalDr), rc_fmt($totalCr), number_format(abs($running), 2), $drCr($running)],
            ];
        }

        case 'group-report': {
            $balances = rc_ledger_balances($scopeCompanyId, $from, $to, $ctx['vtype'], 0, 0, (array) ($ctx['dims'] ?? []), rc_ctx_fy_start($ctx));
            $groups = [];
            foreach ($balances as $b) {
                $groupName = (string) ($b['group_name'] ?? 'Ungrouped');
                $groups[$groupName] ??= ['dr' => 0.0, 'cr' => 0.0, 'cl' => 0.0, 'master' => (string) ($b['master_key'] ?? '')];
                $groups[$groupName]['dr'] += (float) $b['tx_dr'];
                $groups[$groupName]['cr'] += (float) $b['tx_cr'];
                $groups[$groupName]['cl'] += (float) $b['closing_net'];
            }
            ksort($groups);
            $rows = [];
            foreach ($groups as $name => $g) {
                if ($g['dr'] == 0.0 && $g['cr'] == 0.0 && abs($g['cl']) < 0.005) {
                    continue;
                }
                $rows[] = [$name, ledger_masters()[$g['master']]['label'] ?? '-', rc_fmt($g['dr']), rc_fmt($g['cr']), rc_fmt(abs($g['cl'])) . ($g['cl'] >= 0 ? ' Dr' : ' Cr')];
            }
            return [
                'subtitle' => 'Summary by ledger groups.',
                'columns' => [['Group', 'left', ''], ['Master', 'left', ''], ['Period Dr.', 'right', ''], ['Period Cr.', 'right', ''], ['Closing', 'right', '']],
                'rows' => $rows,
                'totals' => null,
            ];
        }

        case 'consolidated': {
            $companies = array_merge([['id' => $ctx['company_id'], 'name' => $ctx['company_name']]], $ctx['subsidiaries']);
            $matrix = [];
            // This reads closing_net, which is opening PLUS the period, so it
            // has to be told where the fiscal year starts. Without it the
            // income and expense accounts never reset and every subsidiary
            // reports its sales cumulatively since the company was founded —
            // right for the balance sheet half of the matrix, and wrong by an
            // entire company history for the other half.
            $consolidatedFyStart = rc_ctx_fy_start($ctx);
            foreach ($companies as $entity) {
                foreach (rc_ledger_balances((int) $entity['id'], $from, $to, '', 0, 0, [], $consolidatedFyStart) as $b) {
                    $key = $b['code'] . '|' . $b['name'];
                    $matrix[$key][(int) $entity['id']] = (float) $b['closing_net'];
                }
            }
            ksort($matrix);
            $rows = [];
            foreach ($matrix as $key => $byCompany) {
                [$code, $name] = explode('|', $key, 2);
                $row = [$code, $name];
                $sum = 0.0;
                foreach ($companies as $entity) {
                    $value = $byCompany[(int) $entity['id']] ?? 0.0;
                    $sum += $value;
                    $row[] = rc_fmt($value);
                }
                if (abs($sum) < 0.005) {
                    continue;
                }
                $row[] = rc_fmt($sum);
                $rows[] = $row;
            }
            $columns = [['Code', 'left', ''], ['Account', 'left', '']];
            foreach ($companies as $entity) {
                $columns[] = [$entity['name'], 'right', ''];
            }
            $columns[] = ['Consolidated', 'right', ''];
            return [
                'subtitle' => count($companies) > 1 ? 'Closing balances across the group (net Dr/Cr).' : 'No subsidiaries found — showing the current company only.',
                'columns' => $columns,
                'rows' => $rows,
                'totals' => null,
            ];
        }


        case 'bills-outstanding': {
            require_once __DIR__ . '/voucher_types.php';
            $accounts = voucher_bill_report_accounts($scopeCompanyId, voucher_ledger_directory($scopeCompanyId));
            uasort($accounts, static fn (array $a, array $b): int => strnatcasecmp((string) $a['name'], (string) $b['name']));
            $detailId = (int) ($ctx['ledger_id'] ?? 0);

            // One account: every bill on it.
            if (isset($accounts[$detailId])) {
                $account = $accounts[$detailId];
                $position = voucher_bill_positions($scopeCompanyId, [$detailId => $account], 0, $to)[$detailId];
                $rate = 0.0;
                if (column_exists('ledgers', 'interest_rate')) {
                    $rateStmt = db()->prepare('SELECT interest_rate FROM ledgers WHERE id = ? AND company_id = ?');
                    $rateStmt->execute([$detailId, $scopeCompanyId]);
                    $rate = (float) $rateStmt->fetchColumn();
                }
                $on = min($to, date('Y-m-d')); // A bill is not late yet on a day still to come.
                $open = $paid = [];
                $sum = ['amount' => 0.0, 'settled' => 0.0, 'left' => 0.0, 'interest' => 0.0];
                foreach ($position['bills'] as $bill) {
                    $due = voucher_bill_due($bill, $on, $rate);
                    $settled = $bill['paid'] + $bill['auto'];
                    $dayText = $due['days'] === null || $due['days'] === 0 ? '–'
                        : ($due['days'] < 0 ? 'in ' : '') . abs($due['days']) . (abs($due['days']) === 1 ? ' day' : ' days');
                    $row = rc_row([$bill['bill_no'], app_date_short($bill['due_date']) ?: '–', $due['status'], $dayText, rc_fmt($bill['amount']),
                        rc_fmt($settled), rc_fmt($bill['left']), rc_fmt($due['interest'])], '', ['tone' => ['Overdue' => 'late', 'Paid' => 'ok'][$due['status']] ?? '']);
                    if ($bill['left'] < 0.005) { $paid[] = $row; } else { $open[] = $row; }
                    $sum['amount'] += $bill['amount'];
                    $sum['settled'] += $settled;
                    $sum['left'] += $bill['left'];
                    $sum['interest'] += $due['interest'];
                }
                $rows = array_merge($open, $paid);
                if ($position['advance'] > 0.004) {
                    $rows[] = rc_row(['Advance, not matched to a bill', '–', '–', '–', '–', rc_fmt($position['advance']), rc_fmt(-$position['advance']), '–']);
                    $sum['settled'] += $position['advance'];
                    $sum['left'] -= $position['advance'];
                }
                $rateText = $rate > 0 ? 'Interest at ' . rtrim(rtrim(number_format($rate, 2), '0'), '.') . '% a year on the unpaid amount from its due date. For information only, not posted.'
                    : 'No interest rate is set on this account.';

                return [
                    'title' => 'Unpaid Bills',
                    'as_at' => true,
                    'entity_line' => 'Account: ' . $account['name'],
                    'subtitle' => $rateText,
                    'bill_account' => ['id' => $detailId, 'name' => (string) $account['name'], 'note' => $rateText],
                    'columns' => [['Bill Number', 'left', ''], ['Due Date', 'left', ''], ['Due Status', 'left', ''], ['Due Days', 'left', ''],
                        ['Bill Amount', 'right', ''], ['Amount Paid', 'right', ''], ['Unpaid Amount', 'right', ''], ['Interest', 'right', '']],
                    'rows' => $rows,
                    'totals' => $rows === [] ? null : ['Total', '', '', '', rc_fmt($sum['amount']), rc_fmt($sum['settled']), rc_fmt($sum['left']), rc_fmt($sum['interest'])],
                ];
            }

            // Every account that is not settled, one line each.
            $positions = voucher_bill_positions($scopeCompanyId, $accounts, 0, $to);
            $rows = [];
            foreach ([1 => 'To receive', -1 => 'To pay'] as $sign => $heading) {
                $body = [];
                $sum = [0.0, 0, 0.0, 0.0];
                foreach ($accounts as $id => $account) {
                    if (voucher_bill_sign($account) !== $sign) {
                        continue;
                    }
                    $bills = $positions[$id]['bills'];
                    $billed = array_sum(array_column($bills, 'amount'));
                    $unpaid = round(array_sum(array_column($bills, 'left')) - $positions[$id]['advance'], 2);
                    if (abs($unpaid) < 0.005) {
                        continue;
                    }
                    $line = [$billed, count($bills), $billed - $unpaid, $unpaid];
                    $body[] = rc_row([(string) $account['name'], rc_fmt($line[0]), (string) $line[1], rc_fmt($line[2]), rc_fmt($line[3])], '',
                        ['level' => 1, 'parent' => 's' . $sign, 'details' => (int) $id]);
                    foreach ($line as $index => $value) {
                        $sum[$index] += $value;
                    }
                }
                if ($body !== []) {
                    $rows[] = rc_row([$heading, rc_fmt($sum[0]), (string) $sum[1], rc_fmt($sum[2]), rc_fmt($sum[3])], 'bold', ['level' => 0, 'node' => 's' . $sign]);
                    array_push($rows, ...$body);
                }
            }

            return [
                'title' => 'Unpaid Bills',
                'as_at' => true,
                'subtitle' => $rows === [] ? 'No unpaid bills as at ' . app_date((string) $to) . '.'
                    : 'Accounts with bills still open as at ' . app_date((string) $to) . '. A payment that named no bill is taken off the oldest bills first.',
                'columns' => [['Ledger Name', 'left', ''], ['Total Billed Amount', 'right', ''], ['Number of Bills', 'right', ''],
                    ['Paid up to this date', 'right', ''], ['Unpaid', 'right', '']],
                'rows' => $rows,
                'totals' => null,
            ];
        }

        case 'party-wise':
        case 'payables-aging': {
            $isPayable = $reportId === 'payables-aging';
            $party = $isPayable ? 'Supplier' : 'Customer';
            $lines = voucher_bill_aging($scopeCompanyId, $to)[$isPayable ? -1 : 1];
            $limits = [];
            if (!$isPayable && table_exists('accounting_parties')) {
                $limitStmt = db()->prepare('SELECT ledger_id, SUM(credit_limit) FROM accounting_parties WHERE company_id = ? AND ledger_id IS NOT NULL GROUP BY ledger_id');
                $limitStmt->execute([$scopeCompanyId]);
                $limits = $limitStmt->fetchAll(PDO::FETCH_KEY_PAIR);
            }
            $buckets = ['total', 'current', 'b30', 'b60', 'b90', 'b90plus'];
            $late = static fn (array $line): string => number_format(($line['total'] - $line['current']) / $line['total'] * 100, 2) . '%';
            $rows = [];
            $sum = array_fill_keys($buckets, 0.0);
            foreach ($lines as $ledgerId => $line) {
                $cells = [$line['code'], $line['name']];
                foreach ($buckets as $bucket) {
                    $cells[] = rc_fmt($line[$bucket]);
                    $sum[$bucket] += $line[$bucket];
                }
                if (!$isPayable) {
                    $limit = (float) ($limits[$ledgerId] ?? 0);
                    $cells[] = $limit > 0 ? rc_fmt($limit) : '–';
                }
                $cells[] = $late($line);
                $rows[] = rc_row($cells, '', ['details' => (int) $ledgerId]);
            }
            $asAt = app_date((string) $to);

            return [
                'title' => $isPayable ? 'Payables Aging Report' : 'Receivables Aging Report',
                'empty' => ($isPayable ? 'Nothing is owed to suppliers' : 'Nothing is owed by customers') . ' as at ' . $asAt . '. Only approved vouchers are counted.',
                'name_cell' => 1, // Ten columns: the details button is its icon alone.
                'as_at' => true,
                'subtitle' => $rows === []
                    ? ($isPayable ? 'Nothing is owed to suppliers' : 'Nothing is owed by customers') . ' as at ' . $asAt . '. Only approved vouchers count.'
                    : ($isPayable ? 'What suppliers are owed' : 'What customers owe') . ' as at ' . $asAt . ', by days past the due date. Bills not due yet, and opening balances, are under Current.',
                'columns' => array_merge(
                    [['Code', 'left', ''], [$party, 'left', ''], [$isPayable ? 'Total Payable' : 'Total Outstanding', 'right', ''], ['Current', 'right', ''],
                        ['1 - 30 Days', 'right', ''], ['31 - 60 Days', 'right', ''], ['61 - 90 Days', 'right', ''], ['Above 90 Days', 'right', '']],
                    $isPayable ? [] : [['Credit Limit', 'right', '']],
                    [['Overdue %', 'right', '']]
                ),
                'rows' => $rows,
                'totals' => $rows === [] ? null : array_merge(['', 'Total'], array_map(rc_fmt(...), array_values($sum)), $isPayable ? [] : [''], [$late($sum)]),
            ];
        }

        case 'collections-register': {
            if (!table_exists('invoice_payment_requests') || !table_exists('task_invoices')) {
                return ['title' => 'Collections Register', 'subtitle' => 'Invoice payment module not available.', 'columns' => [['Info', 'left', '']], 'rows' => [], 'totals' => null];
            }
            $stmt = db()->prepare("
                SELECT COALESCE(pr.payment_received_on, DATE(pr.requested_on)) AS received_on,
                       ti.invoice_no, COALESCE(ap.name, 'Direct') AS party_name,
                       pr.payment_method, pr.payment_amount, pr.status
                FROM invoice_payment_requests pr
                INNER JOIN task_invoices ti ON ti.id = pr.invoice_id AND ti.company_id = :company_id
                LEFT JOIN accounting_parties ap ON ap.id = ti.party_id
                WHERE pr.status IN ('paid', 'partial')
                  AND COALESCE(pr.payment_received_on, DATE(pr.requested_on)) BETWEEN :from AND :to
                ORDER BY received_on ASC, pr.id ASC
            ");
            $stmt->execute(['company_id' => $scopeCompanyId, 'from' => $from, 'to' => $to]);
            $rows = [];
            $total = 0.0;
            foreach ($stmt->fetchAll() as $r) {
                $rows[] = [app_date((string) $r['received_on']), $r['invoice_no'], $r['party_name'], ucfirst((string) ($r['payment_method'] ?: '-')), rc_fmt((float) $r['payment_amount']), (string) $r['status'] === 'partial' ? 'Partially Paid' : ucfirst((string) $r['status'])];
                $total += (float) $r['payment_amount'];
            }
            return [
                'title' => 'Collections Register',
                'subtitle' => 'Customer payments received during the period.',
                'columns' => [['Received On', 'left', ''], ['Invoice', 'left', ''], ['Party', 'left', ''], ['Method', 'left', ''], ['Amount (' . $sym . ')', 'right', ''], ['Status', 'left', '']],
                'rows' => $rows,
                'totals' => ['', '', '', 'Total', rc_fmt($total), ''],
            ];
        }

        case 'payments-register': {
            $stmt = db()->prepare("
                SELECT v.voucher_date AS paid_on,
                       v.voucher_no, COALESCE(ap.name, 'Direct entry') AS party_name,
                       v.reference_no, v.total_amount, v.narration
                FROM vouchers v
                LEFT JOIN accounting_parties ap ON ap.id = v.party_id
                WHERE v.company_id = :company_id AND v.status = 'posted' AND v.voucher_type = 'payment'
                  AND v.voucher_date BETWEEN :from AND :to
                ORDER BY paid_on ASC, v.id ASC
            ");
            $stmt->execute(['company_id' => $scopeCompanyId, 'from' => $from, 'to' => $to]);
            $rows = [];
            $total = 0.0;
            foreach ($stmt->fetchAll() as $r) {
                $rows[] = [app_date((string) $r['paid_on']), $r['voucher_no'], $r['party_name'], (string) ($r['reference_no'] ?: '-'), rc_fmt((float) $r['total_amount']), (string) ($r['narration'] ?: '-')];
                $total += (float) $r['total_amount'];
            }
            return [
                'title' => 'Payments Register',
                'subtitle' => 'Supplier and expense payments during the period.',
                'columns' => [['Paid On', 'left', ''], ['Voucher No.', 'left', ''], ['Party', 'left', ''], ['Reference', 'left', ''], ['Amount (' . $sym . ')', 'right', ''], ['Narration', 'left', '']],
                'rows' => $rows,
                'totals' => ['', '', '', 'Total', rc_fmt($total), ''],
            ];
        }

        case 'cash-book':
        case 'bank-book': {
            // One block per account, each with its own opening, running balance
            // and total, then one total for all of them. Mixed together by date
            // the balance belonged to no account that anybody could check.
            $dims = (array) ($ctx['dims'] ?? []);
            $accounts = array_filter(
                rc_ledger_balances($scopeCompanyId, $from, $to, '', 0, 0, $dims, rc_ctx_fy_start($ctx)),
                static fn (array $account): bool => (int) $account['is_cash_or_bank'] === 1
            );
            $accounts = array_column($accounts, null, 'id');
            $chosen = $accounts[(int) ($ctx['ledger_id'] ?? 0)] ?? null;
            if ($chosen !== null) {
                $accounts = [(int) $chosen['id'] => $chosen];
            }
            $linesByAccount = [];
            foreach (rc_entry_lines($scopeCompanyId, array_map('intval', array_keys($accounts)), $from, $to, $dims) as $line) {
                $linesByAccount[(int) $line['ledger_id']][] = $line;
            }
            $balanceText = static function (float $balance): string {
                $balance = round($balance, 2);
                return $balance == 0.0 ? '–' : rc_fmt(abs($balance)) . ($balance > 0 ? ' Dr' : ' Cr');
            };
            $rows = [];
            $shown = 0;
            $all = ['receipts' => 0.0, 'payments' => 0.0, 'closing' => 0.0];
            foreach ($accounts as $accountId => $account) {
                $lines = $linesByAccount[$accountId] ?? [];
                $running = round((float) $account['opening_net'], 2);
                if ($lines === [] && $running == 0.0) {
                    continue;
                }
                $shown++;
                $receipts = 0.0;
                $payments = 0.0;
                $rows[] = rc_row(['', '', (string) $account['name'], '', '', ''], 'section');
                $rows[] = [app_date((string) $from), '', 'Opening balance', '', '', $balanceText($running)];
                foreach ($lines as $line) {
                    $dr = $line['entry_type'] === 'debit' ? (float) $line['amount'] : 0.0;
                    $cr = $line['entry_type'] === 'credit' ? (float) $line['amount'] : 0.0;
                    $running += $dr - $cr;
                    $receipts += $dr;
                    $payments += $cr;
                    $rows[] = [app_date((string) $line['vdate']), $line['voucher_no'], $line['memo'] ?: ($line['narration'] ?? ''), rc_fmt($dr), rc_fmt($cr), $balanceText($running)];
                }
                $rows[] = rc_row(['', '', 'Total ' . $account['name'], rc_fmt($receipts), rc_fmt($payments), $balanceText($running)], 'total', ['class' => 'total-row']);
                $all['receipts'] += $receipts;
                $all['payments'] += $payments;
                $all['closing'] += $running;
            }
            return [
                'title' => 'Cash & Bank Book',
                'entity_line' => $chosen !== null ? 'Account: ' . $chosen['name'] : '',
                'subtitle' => 'Each cash and bank account with its own opening, entries and closing balance.',
                'columns' => [['Date', 'left', ''], ['Voucher', 'left', ''], ['Particulars', 'left', ''], ['Receipts (Dr.)', 'right', ''], ['Payments (Cr.)', 'right', ''], ['Balance', 'right', '']],
                'rows' => $rows,
                'totals' => $shown > 1 ? ['', '', 'Total of all accounts', rc_fmt($all['receipts']), rc_fmt($all['payments']), $balanceText($all['closing'])] : null,
            ];
        }

        case 'daybook': {
            $sql = "
                SELECT v.voucher_no, v.voucher_type, v.narration, v.total_amount, v.reference_no,
                       v.voucher_date AS vdate,
                       (SELECT COUNT(*) FROM voucher_entries e WHERE e.voucher_id = v.id) AS line_count
                FROM vouchers v
                WHERE v.company_id = :company_id AND v.status = 'posted'
                  AND v.voucher_date BETWEEN :f AND :t
            ";
            $params = ['company_id' => $scopeCompanyId, 'f' => $from, 't' => $to];
            if ($ctx['vtype'] !== '') {
                $sql .= ' AND v.voucher_type = :vtype';
                $params['vtype'] = $ctx['vtype'];
            }
            $sql .= ' ORDER BY vdate ASC, v.id ASC';
            $stmt = db()->prepare($sql);
            $stmt->execute($params);
            $rows = [];
            $total = 0.0;
            foreach ($stmt->fetchAll() as $v) {
                $rows[] = [app_date((string) $v['vdate']), $v['voucher_no'], ucfirst((string) $v['voucher_type']), $v['reference_no'] ?? '-', $v['narration'] ?? '', (string) (int) $v['line_count'], rc_fmt((float) $v['total_amount'])];
                $total += (float) $v['total_amount'];
            }
            return [
                'subtitle' => 'Every posted voucher in the period, in order.',
                'columns' => [['Date', 'left', ''], ['Voucher', 'left', ''], ['Type', 'left', ''], ['Reference', 'left', ''], ['Narration', 'left', ''], ['Lines', 'right', ''], ['Amount (' . $sym . ')', 'right', '']],
                'rows' => $rows,
                'totals' => ['', '', '', '', 'Total', '', rc_fmt($total)],
            ];
        }


        case 'sales-register': {
            if (!table_exists('task_invoices')) {
                return ['subtitle' => 'Invoice module not available.', 'columns' => [['Info', 'left', '']], 'rows' => [], 'totals' => null];
            }
            $hasExciseColumns = column_exists('task_invoices', 'excise_rate') && column_exists('task_invoices', 'excise_amount');
            $exciseSelect = $hasExciseColumns
                ? 'COALESCE(ti.excise_rate, 0) AS excise_rate, COALESCE(ti.excise_amount, 0) AS excise_amount,'
                : '0 AS excise_rate, 0 AS excise_amount,';
            $sql = '
                SELECT ti.invoice_no, ti.invoice_category, ti.invoice_source_type, ti.status, ti.total_amount, ti.vat_amount, ti.taxable_amount,
                       ' . $exciseSelect . '
                       COALESCE(ti.issued_on, DATE(ti.created_at)) AS idate,
                       COALESCE(ap.name, cp.organization_name, "Direct") AS party_name
                FROM task_invoices ti
                LEFT JOIN accounting_parties ap ON ap.id = ti.party_id
                LEFT JOIN client_tasks ct ON ct.id = ti.task_id
                LEFT JOIN client_profiles cp ON cp.id = ct.client_id
                WHERE ti.company_id = :company_id AND ti.status <> "cancelled"
                  AND COALESCE(ti.issued_on, DATE(ti.created_at)) BETWEEN :f AND :t
            ';
            $params = ['company_id' => $scopeCompanyId, 'f' => $from, 't' => $to];
            $bizMap = ['service' => 'task', 'trading' => 'inventory', 'manufacturing' => 'manufacturing'];
            if (isset($bizMap[$ctx['biz']])) {
                $sql .= ' AND ti.invoice_source_type = :src';
                $params['src'] = $bizMap[$ctx['biz']];
            }
            $sql .= ' ORDER BY idate ASC, ti.id ASC';
            $stmt = db()->prepare($sql);
            $stmt->execute($params);
            $salesRows = $stmt->fetchAll();
            $showExcise = $hasExciseColumns && (($ctx['biz'] ?? '') === 'manufacturing');
            $rows = [];
            $totals = ['taxable' => 0.0, 'excise' => 0.0, 'vat' => 0.0, 'total' => 0.0];
            foreach ($salesRows as $candidateRow) {
                if ($hasExciseColumns && ((string) ($candidateRow['invoice_source_type'] ?? 'task') === 'manufacturing' || (float) ($candidateRow['excise_amount'] ?? 0) > 0)) {
                    $showExcise = true;
                    break;
                }
            }
            foreach ($salesRows as $inv) {
                $row = [app_date((string) $inv['idate']), $inv['invoice_no'], $inv['party_name'], ucfirst((string) $inv['invoice_category']), ucfirst((string) ($inv['invoice_source_type'] ?? 'task')), rc_fmt((float) $inv['taxable_amount'])];
                if ($showExcise) {
                    $row[] = rc_fmt((float) $inv['excise_amount']);
                }
                $row[] = rc_fmt((float) $inv['vat_amount']);
                $row[] = rc_fmt((float) $inv['total_amount']);
                $rows[] = $row;
                $totals['taxable'] += (float) $inv['taxable_amount'];
                $totals['excise'] += (float) $inv['excise_amount'];
                $totals['vat'] += (float) $inv['vat_amount'];
                $totals['total'] += (float) $inv['total_amount'];
            }
            return [
                'subtitle' => 'Sales transaction details' . ($ctx['biz'] !== 'all' ? ' — ' . ucfirst($ctx['biz']) . ' only' : '') . '.',
                'columns' => $showExcise
                    ? [['Date', 'left', ''], ['Invoice No.', 'left', ''], ['Party', 'left', ''], ['Category', 'left', ''], ['Source', 'left', ''], ['Taxable', 'right', ''], ['Excise', 'right', ''], ['VAT', 'right', ''], ['Total (' . $sym . ')', 'right', '']]
                    : [['Date', 'left', ''], ['Invoice No.', 'left', ''], ['Party', 'left', ''], ['Category', 'left', ''], ['Source', 'left', ''], ['Taxable', 'right', ''], ['VAT', 'right', ''], ['Total (' . $sym . ')', 'right', '']],
                'rows' => $rows,
                'totals' => $showExcise
                    ? ['', '', '', '', 'Total', rc_fmt($totals['taxable']), rc_fmt($totals['excise']), rc_fmt($totals['vat']), rc_fmt($totals['total'])]
                    : ['', '', '', '', 'Total', rc_fmt($totals['taxable']), rc_fmt($totals['vat']), rc_fmt($totals['total'])],
            ];
        }

        case 'purchase-register': {
            $stmt = db()->prepare('
                SELECT v.voucher_no, v.reference_no, v.narration, v.total_amount,
                       v.voucher_date AS vdate,
                       COALESCE(ap.name, "Direct entry") AS party_name
                FROM vouchers v
                LEFT JOIN accounting_parties ap ON ap.id = v.party_id
                WHERE v.company_id = :company_id AND v.status = "posted" AND v.voucher_type = "purchase"
                  AND v.voucher_date BETWEEN :f AND :t
                ORDER BY vdate ASC, v.id ASC
            ');
            $stmt->execute(['company_id' => $scopeCompanyId, 'f' => $from, 't' => $to]);
            $rows = [];
            $total = 0.0;
            foreach ($stmt->fetchAll() as $v) {
                $rows[] = [app_date((string) $v['vdate']), $v['voucher_no'], $v['party_name'], $v['reference_no'] ?? '-', $v['narration'] ?? '', rc_fmt((float) $v['total_amount'])];
                $total += (float) $v['total_amount'];
            }
            return [
                'subtitle' => 'Purchase transaction details.',
                'columns' => [['Date', 'left', ''], ['Voucher', 'left', ''], ['Supplier', 'left', ''], ['Bill Ref.', 'left', ''], ['Narration', 'left', ''], ['Amount (' . $sym . ')', 'right', '']],
                'rows' => $rows,
                'totals' => ['', '', '', '', 'Total', rc_fmt($total)],
            ];
        }

        case 'inventory-summary': {
            if (!table_exists('inventory_items')) {
                return ['subtitle' => 'Inventory module not available.', 'columns' => [['Info', 'left', '']], 'rows' => [], 'totals' => null];
            }
            // Same replay engine as the Stock Summary Report page, so the two
            // always agree to the paisa. Closing value is the item's ACTUAL
            // cost-flow valuation (FIFO / weighted average history), never
            // closing qty x today's purchase rate — old posted movements keep
            // their historical cost.
            require_once __DIR__ . '/stock_report_engine.php';
            $summary = sr_stock_summary($scopeCompanyId, ['from' => $from, 'to' => $to]);
            $rows = [];
            // Kilos added to pieces is not a quantity. The foot adds quantities
            // up only when every line is in the same unit; the value always.
            $oneUnit = count(array_unique(array_map('strtolower', array_column($summary['rows'], 'unit')))) <= 1;
            $qtyText = static fn (float $quantity): string => number_format($quantity, 3);
            $totals = ['opening' => 0.0, 'in' => 0.0, 'out' => 0.0, 'damage' => 0.0, 'closing' => 0.0, 'value' => 0.0];
            foreach ($summary['rows'] as $item) {
                $rows[] = [
                    $item['sku'], $item['name'],
                    $item['item_type_label'], $item['unit'],
                    $qtyText($item['opening_qty']), $qtyText($item['in_qty']),
                    $qtyText($item['out_qty']),
                    $item['damage_qty'] == 0.0 ? '–' : '(' . $qtyText($item['damage_qty']) . ')',
                    $qtyText($item['closing_qty']), rc_fmt($item['closing_rate']), rc_fmt($item['closing_amount']),
                ];
                $totals['opening'] += $item['opening_qty'];
                $totals['in'] += $item['in_qty'];
                $totals['out'] += $item['out_qty'];
                $totals['damage'] += $item['damage_qty'];
                $totals['closing'] += $item['closing_qty'];
                $totals['value'] += $item['closing_amount'];
            }
            return [
                'number' => '7',
                'title' => 'Inventory Summary Report',
                'as_at' => true,
                'subtitle' => 'Stock summary by item as at ' . app_date((string) $to) . '.',
                'columns' => [
                    ['Item Code', 'left', ''], ['Item Name', 'left', ''], ['Category', 'left', ''], ['Unit', 'left', ''],
                    ['Opening Qty', 'right', ''], ['In Qty', 'right', ''], ['Out Qty', 'right', ''], ['Damage Qty', 'right', ''],
                    ['Closing Qty', 'right', ''], ['Rate (' . $sym . ')', 'right', ''], ['Value (' . $sym . ')', 'right', ''],
                ],
                'rows' => $rows,
                'totals' => $oneUnit
                    ? ['', 'Total', '', '', $qtyText($totals['opening']), $qtyText($totals['in']), $qtyText($totals['out']), $totals['damage'] == 0.0 ? '–' : '(' . $qtyText(abs($totals['damage'])) . ')', $qtyText($totals['closing']), '', rc_fmt($totals['value'])]
                    : ['', 'Total', '', '', '', '', '', '', '', '', rc_fmt($totals['value'])],
            ];
        }

        case 'stock-ledger': {
            if (!table_exists('inventory_transactions')) {
                return ['subtitle' => 'Inventory module not available.', 'columns' => [['Info', 'left', '']], 'rows' => [], 'totals' => null];
            }
            $itemId = $ctx['item_id'];
            if ($itemId <= 0) {
                $first = db()->prepare('SELECT id FROM inventory_items WHERE company_id = ? ORDER BY sku ASC LIMIT 1');
                $first->execute([$scopeCompanyId]);
                $itemId = (int) $first->fetchColumn();
            }
            // The same replay as the Stock Ledger page: what happened before the
            // from date is the opening line, not left out of the balance.
            require_once __DIR__ . '/stock_report_engine.php';
            $ledger = sr_stock_ledger($scopeCompanyId, $itemId, $from, $to);
            if (!$ledger['item']) {
                return ['title' => 'Stock Ledger', 'subtitle' => 'Pick an item in the filter bar.', 'columns' => [['Info', 'left', '']], 'rows' => [], 'totals' => null];
            }
            $opening = $ledger['opening'];
            $rows = [rc_row([app_date((string) $from), 'Opening balance', '', '', '', '', '', number_format((float) $opening['qty'], 3), rc_fmt((float) $opening['value'])], 'section')];
            $totals = ['in' => 0.0, 'in_value' => 0.0, 'out' => 0.0, 'out_value' => 0.0];
            $closing = ['qty' => (float) $opening['qty'], 'value' => (float) $opening['value']];
            foreach ($ledger['rows'] as $line) {
                $rows[] = [
                    app_date((string) $line['date']),
                    ucfirst(str_replace('_', ' ', $line['type'])) . ($line['party'] !== '' ? ' — ' . $line['party'] : ''),
                    $line['document_no'] !== '' ? $line['document_no'] : ($line['ref_no'] !== '' ? $line['ref_no'] : '-'),
                    $line['in_qty'] > 0 ? number_format($line['in_qty'], 3) : '–',
                    $line['in_qty'] > 0 ? rc_fmt($line['in_amount']) : '–',
                    $line['out_qty'] > 0 ? number_format($line['out_qty'], 3) : '–',
                    $line['out_qty'] > 0 ? rc_fmt($line['out_amount']) : '–',
                    number_format($line['running_qty'], 3), rc_fmt($line['running_value']),
                ];
                if (!$line['is_location_only']) {
                    $totals['in'] += $line['in_qty'];
                    $totals['in_value'] += $line['in_amount'];
                    $totals['out'] += $line['out_qty'];
                    $totals['out_value'] += $line['out_amount'];
                }
                $closing = ['qty' => $line['running_qty'], 'value' => $line['running_value']];
            }
            return [
                'title' => 'Stock Ledger',
                'subtitle' => $ledger['item']['sku'] . ' - ' . $ledger['item']['name'] . ', in ' . $ledger['item']['unit'] . ', at cost.',
                'columns' => [['Date', 'left', ''], ['Particulars', 'left', ''], ['Voucher / Ref.', 'left', ''], ['Qty In', 'right', ''], ['Value In (' . $sym . ')', 'right', ''], ['Qty Out', 'right', ''], ['Cost Out (' . $sym . ')', 'right', ''], ['Balance Qty', 'right', ''], ['Balance Value (' . $sym . ')', 'right', '']],
                'rows' => $rows,
                'totals' => ['Closing', '', '', number_format($totals['in'], 3), rc_fmt($totals['in_value']), number_format($totals['out'], 3), rc_fmt($totals['out_value']), number_format($closing['qty'], 3), rc_fmt($closing['value'])],
            ];
        }

        case 'manufacturing-statement': {
            if (!table_exists('manufacturing_orders')) {
                return ['subtitle' => 'Manufacturing module not available.', 'columns' => [['Info', 'left', '']], 'rows' => [], 'totals' => null];
            }
            $stmt = db()->prepare('
                SELECT mo.order_no, mo.status, mo.quantity, mo.started_on, mo.completed_on, fi.sku, fi.name AS item_name,
                       COALESCE((SELECT SUM(mi.quantity * mi.rate) FROM manufacturing_order_inputs mi WHERE mi.manufacturing_order_id = mo.id), 0) AS input_cost
                FROM manufacturing_orders mo
                INNER JOIN inventory_items fi ON fi.id = mo.finished_item_id
                WHERE mo.company_id = :company_id
                  AND COALESCE(mo.started_on, DATE(mo.created_at)) BETWEEN :f AND :t
                ORDER BY mo.id DESC
            ');
            $stmt->execute(['company_id' => $scopeCompanyId, 'f' => $from, 't' => $to]);
            $rows = [];
            foreach ($stmt->fetchAll() as $mo) {
                $unitCost = (float) $mo['quantity'] > 0 ? (float) $mo['input_cost'] / (float) $mo['quantity'] : 0.0;
                $rows[] = [$mo['order_no'], $mo['sku'] . ' - ' . $mo['item_name'], ucfirst(str_replace('_', ' ', (string) $mo['status'])), number_format((float) $mo['quantity'], 2), rc_fmt((float) $mo['input_cost']), rc_fmt($unitCost), $mo['started_on'] ? app_date((string) $mo['started_on']) : '-', $mo['completed_on'] ? app_date((string) $mo['completed_on']) : '-'];
            }
            return [
                'subtitle' => 'Manufacturing orders with input costs.',
                'columns' => [['Order', 'left', ''], ['Finished Item', 'left', ''], ['Status', 'left', ''], ['Qty', 'right', ''], ['Input Cost', 'right', ''], ['Unit Cost', 'right', ''], ['Started', 'left', ''], ['Completed', 'left', '']],
                'rows' => $rows,
                'totals' => null,
            ];
        }

        case 'stock-movement': {
            if (!table_exists('inventory_transactions')) {
                return ['subtitle' => 'Inventory module not available.', 'columns' => [['Info', 'left', '']], 'rows' => [], 'totals' => null];
            }
            $stmt = db()->prepare('
                SELECT t.item_id, t.transaction_date, t.transaction_type, t.ref_no, t.qty_in, t.qty_out, t.rate, t.amount,
                       i.sku, i.name, i.unit, i.opening_qty,
                       COALESCE((SELECT SUM(pt.qty_in - pt.qty_out) FROM inventory_transactions pt
                                 WHERE pt.item_id = t.item_id AND pt.transaction_date < :before), 0) AS net_before
                FROM inventory_transactions t
                INNER JOIN inventory_items i ON i.id = t.item_id
                WHERE t.company_id = :company_id AND t.transaction_date BETWEEN :f AND :t
                ORDER BY i.sku ASC, t.transaction_date ASC, t.id ASC
            ');
            $stmt->execute(['before' => $from, 'company_id' => $scopeCompanyId, 'f' => $from, 't' => $to]);
            $rows = [];
            $totals = ['in' => 0.0, 'out' => 0.0, 'amount' => 0.0];
            $currentItem = 0;
            $running = 0.0;
            foreach ($stmt->fetchAll() as $line) {
                if ((int) $line['item_id'] !== $currentItem) {
                    $currentItem = (int) $line['item_id'];
                    $running = (float) $line['opening_qty'] + (float) $line['net_before'];
                    $rows[] = rc_row([(string) $line['sku'] . ' — ' . (string) $line['name'] . ' (' . (string) $line['unit'] . ')', '', '', '', '', '', '', ''], 'section');
                    $rows[] = rc_row(['Opening balance as at ' . app_date((string) $from), '', '', '', '', '', '', number_format($running, 2)], 'bold');
                }
                $running += (float) $line['qty_in'] - (float) $line['qty_out'];
                $totals['in'] += (float) $line['qty_in'];
                $totals['out'] += (float) $line['qty_out'];
                $totals['amount'] += (float) $line['amount'];
                $rows[] = [
                    app_date((string) $line['transaction_date']),
                    ucfirst(str_replace('_', ' ', (string) $line['transaction_type'])),
                    (string) ($line['ref_no'] ?? '-') ?: '-',
                    (float) $line['qty_in'] > 0 ? number_format((float) $line['qty_in'], 2) : '–',
                    (float) $line['qty_out'] > 0 ? number_format((float) $line['qty_out'], 2) : '–',
                    rc_fmt((float) $line['rate']),
                    rc_fmt((float) $line['amount']),
                    number_format($running, 2),
                ];
            }
            return [
                'title' => 'Stock Movement Report',
                'subtitle' => 'Every stock transaction between ' . app_date((string) $from) . ' and ' . app_date((string) $to) . ', item-wise with running balances.',
                'columns' => [
                    ['Date', 'left', ''], ['Type', 'left', ''], ['Ref.', 'left', ''],
                    ['Qty In', 'right', ''], ['Qty Out', 'right', ''], ['Rate (' . $sym . ')', 'right', ''],
                    ['Amount (' . $sym . ')', 'right', ''], ['Balance Qty', 'right', ''],
                ],
                'rows' => $rows,
                'totals' => ['Total', '', '', number_format($totals['in'], 2), number_format($totals['out'], 2), '', rc_fmt($totals['amount']), ''],
            ];
        }

        case 'stock-valuation': {
            if (!table_exists('inventory_items')) {
                return ['subtitle' => 'Inventory module not available.', 'columns' => [['Info', 'left', '']], 'rows' => [], 'totals' => null];
            }
            // Valued by the same replay as the Stock Summary, so the two reports
            // cannot give two values for one shelf.
            require_once __DIR__ . '/stock_report_engine.php';
            $summary = sr_stock_summary($scopeCompanyId, ['from' => $from, 'to' => $to, 'zero_closing' => false]);
            $salesRates = [];
            $rateStmt = db()->prepare('SELECT sku, sales_rate FROM inventory_items WHERE company_id = ?');
            $rateStmt->execute([$scopeCompanyId]);
            foreach ($rateStmt->fetchAll() as $rateRow) {
                $salesRates[(string) $rateRow['sku']] = (float) $rateRow['sales_rate'];
            }
            $rows = [];
            $totals = ['value' => 0.0, 'potential' => 0.0];
            foreach ($summary['rows'] as $item) {
                $closing = (float) $item['closing_qty'];
                $value = (float) $item['closing_amount'];
                $salesRate = $salesRates[(string) $item['sku']] ?? 0.0;
                // No selling price recorded is not a price of nothing.
                $potential = $salesRate > 0 ? round($closing * $salesRate, 2) : null;
                $rows[] = [
                    (string) $item['sku'], (string) $item['name'], (string) $item['item_type_label'], (string) $item['unit'],
                    number_format($closing, 3), rc_fmt((float) $item['closing_rate']), rc_fmt($value),
                    $salesRate > 0 ? rc_fmt($salesRate) : '–', $potential === null ? '–' : rc_fmt($potential),
                    $potential === null || $value <= 0.004 ? '–' : number_format(($potential - $value) / $value * 100, 1) . '%',
                ];
                $totals['value'] += $value;
                $totals['potential'] += $potential ?? 0.0;
            }
            return [
                'title' => 'Stock Valuation Report',
                'as_at' => true,
                'subtitle' => 'Closing stock at cost, by each item\'s own valuation method, as at ' . app_date((string) $to) . '.',
                'columns' => [
                    ['Item Code', 'left', ''], ['Item Name', 'left', ''], ['Category', 'left', ''], ['Unit', 'left', ''],
                    ['Closing Qty', 'right', ''], ['Cost Rate (' . $sym . ')', 'right', ''], ['Stock Value (' . $sym . ')', 'right', ''],
                    ['Sales Rate (' . $sym . ')', 'right', ''], ['Value at Sales Rate (' . $sym . ')', 'right', ''], ['Mark-up %', 'right', ''],
                ],
                'rows' => $rows,
                'totals' => ['', 'Total', '', '', '', '', rc_fmt($totals['value']), '', rc_fmt($totals['potential']), ''],
            ];
        }

        case 'manufacturing-cost': {
            if (!table_exists('manufacturing_orders')) {
                return ['subtitle' => 'Manufacturing module not available.', 'columns' => [['Info', 'left', '']], 'rows' => [], 'totals' => null];
            }
            $stmt = db()->prepare("
                SELECT mo.id, mo.order_no, mo.quantity, mo.completed_on, fi.sku, fi.name AS item_name, fi.unit
                FROM manufacturing_orders mo
                INNER JOIN inventory_items fi ON fi.id = mo.finished_item_id
                WHERE mo.company_id = :company_id AND mo.status = 'completed'
                  AND COALESCE(mo.completed_on, mo.started_on, DATE(mo.created_at)) BETWEEN :f AND :t
                ORDER BY mo.completed_on DESC, mo.id DESC
            ");
            $stmt->execute(['company_id' => $scopeCompanyId, 'f' => $from, 't' => $to]);
            $rows = [];
            $grandCost = 0.0;
            $inputStmt = db()->prepare('SELECT mi.quantity, mi.rate, ri.sku, ri.name, ri.unit FROM manufacturing_order_inputs mi INNER JOIN inventory_items ri ON ri.id = mi.item_id WHERE mi.manufacturing_order_id = :mo ORDER BY ri.sku ASC');
            foreach ($stmt->fetchAll() as $mo) {
                $rows[] = rc_row([
                    $mo['order_no'] . ' — ' . $mo['sku'] . ' ' . $mo['item_name']
                        . ' (output ' . number_format((float) $mo['quantity'], 2) . ' ' . $mo['unit'] . ')'
                        . ($mo['completed_on'] ? ', completed ' . app_date((string) $mo['completed_on']) : ''),
                    '', '', '',
                ], 'section');
                $inputStmt->execute(['mo' => (int) $mo['id']]);
                $orderCost = 0.0;
                foreach ($inputStmt->fetchAll() as $input) {
                    $cost = (float) $input['quantity'] * (float) $input['rate'];
                    $orderCost += $cost;
                    $rows[] = [
                        $input['sku'] . ' — ' . $input['name'] . ' (' . $input['unit'] . ')',
                        number_format((float) $input['quantity'], 2), rc_fmt((float) $input['rate']), rc_fmt($cost),
                    ];
                }
                $unitCost = (float) $mo['quantity'] > 0 ? $orderCost / (float) $mo['quantity'] : 0.0;
                $rows[] = rc_row(['Total input cost — unit cost ' . money_text((float) $unitCost, $sym), '', '', rc_fmt($orderCost)], 'bold');
                $grandCost += $orderCost;
            }
            return [
                'title' => 'Manufacturing Cost Report',
                'subtitle' => 'Completed production orders with per-material cost breakdown, ' . app_date((string) $from) . ' to ' . app_date((string) $to) . '.',
                'columns' => [['Particulars', 'left', ''], ['Qty', 'right', ''], ['Rate (' . $sym . ')', 'right', ''], ['Amount (' . $sym . ')', 'right', '']],
                'rows' => $rows,
                'totals' => ['Total production cost', '', '', rc_fmt($grandCost)],
            ];
        }

        case 'manufacturing-wip': {
            if (!table_exists('manufacturing_orders')) {
                return ['subtitle' => 'Manufacturing module not available.', 'columns' => [['Info', 'left', '']], 'rows' => [], 'totals' => null];
            }
            $stmt = db()->prepare("
                SELECT mo.id, mo.order_no, mo.status, mo.quantity, mo.started_on, mo.created_at, fi.sku, fi.name AS item_name, fi.unit
                FROM manufacturing_orders mo
                INNER JOIN inventory_items fi ON fi.id = mo.finished_item_id
                WHERE mo.company_id = :company_id AND mo.status IN ('draft', 'in_progress')
                  AND COALESCE(mo.started_on, DATE(mo.created_at)) <= :t
                ORDER BY mo.started_on ASC, mo.id ASC
            ");
            $stmt->execute(['company_id' => $scopeCompanyId, 't' => $to]);
            $rows = [];
            $wipTotal = 0.0;
            $inputStmt = db()->prepare('SELECT mi.quantity, mi.rate, ri.sku, ri.name, ri.unit FROM manufacturing_order_inputs mi INNER JOIN inventory_items ri ON ri.id = mi.item_id WHERE mi.manufacturing_order_id = :mo ORDER BY ri.sku ASC');
            foreach ($stmt->fetchAll() as $mo) {
                $startedOn = (string) ($mo['started_on'] ?? '') !== '' ? (string) $mo['started_on'] : date('Y-m-d', strtotime((string) $mo['created_at']));
                $daysInWip = max(0, (int) ((min(strtotime($to), time()) - strtotime($startedOn)) / 86400));
                $rows[] = rc_row([
                    $mo['order_no'] . ' — ' . $mo['sku'] . ' ' . $mo['item_name']
                        . ' (planned ' . number_format((float) $mo['quantity'], 2) . ' ' . $mo['unit'] . ') — '
                        . ucfirst(str_replace('_', ' ', (string) $mo['status']))
                        . ', started ' . app_date((string) $startedOn) . ' (' . $daysInWip . ' days in WIP)',
                    '', '', '',
                ], 'section');
                $inputStmt->execute(['mo' => (int) $mo['id']]);
                $orderWip = 0.0;
                $inputRows = $inputStmt->fetchAll();
                if ($inputRows === []) {
                    $rows[] = ['No materials issued yet', '–', '–', '–'];
                }
                foreach ($inputRows as $input) {
                    $cost = (float) $input['quantity'] * (float) $input['rate'];
                    $orderWip += $cost;
                    $rows[] = [
                        $input['sku'] . ' — ' . $input['name'] . ' (' . $input['unit'] . ')',
                        number_format((float) $input['quantity'], 2), rc_fmt((float) $input['rate']), rc_fmt($cost),
                    ];
                }
                $rows[] = rc_row(['Value locked in this order', '', '', rc_fmt($orderWip)], 'bold');
                $wipTotal += $orderWip;
            }
            return [
                'title' => 'Work in Progress (WIP) Report',
                'as_at' => true,
                'subtitle' => 'Open production orders and materials issued, as at ' . app_date((string) $to) . '.',
                'columns' => [['Particulars', 'left', ''], ['Qty', 'right', ''], ['Rate (' . $sym . ')', 'right', ''], ['Amount (' . $sym . ')', 'right', '']],
                'rows' => $rows,
                'totals' => ['Total work in progress', '', '', rc_fmt($wipTotal)],
            ];
        }

        case 'salary-sheet': {
            if (!table_exists('payroll_runs')) {
                return ['subtitle' => 'Payroll module not available.', 'columns' => [['Info', 'left', '']], 'rows' => [], 'totals' => null];
            }
            // Specific run when the Payroll Run filter picks one; otherwise the
            // latest finalized (or calculated) run whose pay date falls in the
            // report period.
            $payrollRunId = (int) ($ctx['payroll_run'] ?? 0);
            if ($payrollRunId > 0) {
                $runStmt = db()->prepare('SELECT * FROM payroll_runs WHERE id = :id AND company_id = :cid LIMIT 1');
                $runStmt->execute(['id' => $payrollRunId, 'cid' => $scopeCompanyId]);
                $payrollRun = $runStmt->fetch();
            } else {
                $runStmt = db()->prepare("SELECT * FROM payroll_runs
                    WHERE company_id = :cid AND status <> 'cancelled' AND (pay_date BETWEEN :f AND :t OR pay_date IS NULL)
                    ORDER BY FIELD(status, 'paid', 'posted', 'approved', 'calculated', 'draft'), pay_date DESC, id DESC LIMIT 1");
                $runStmt->execute(['cid' => $scopeCompanyId, 'f' => $from, 't' => $to]);
                $payrollRun = $runStmt->fetch();
                // A run whose pay_date falls outside the report period (e.g. a run
                // in a different fiscal year) must still be reachable — fall back to
                // the company's latest run so the sheet is never silently empty.
                if (!$payrollRun) {
                    $fallbackStmt = db()->prepare("SELECT * FROM payroll_runs
                        WHERE company_id = :cid AND status <> 'cancelled'
                        ORDER BY FIELD(status, 'paid', 'posted', 'approved', 'calculated', 'draft'), pay_date DESC, id DESC LIMIT 1");
                    $fallbackStmt->execute(['cid' => $scopeCompanyId]);
                    $payrollRun = $fallbackStmt->fetch();
                }
            }
            if (!$payrollRun) {
                return [
                    'title' => 'Salary Sheet',
                    'subtitle' => 'No payroll run found for this period. Create one under Payroll > Payroll Processing.',
                    'columns' => [['Info', 'left', '']],
                    'rows' => [['No payroll data for the selected period / run.']],
                    'totals' => null,
                ];
            }
            $lineStmt = db()->prepare("SELECT l.*, pe.employee_code, pe.department, pe.pan_no,
                    COALESCE(u.name, pe.full_name, CONCAT('Employee ', pe.employee_code)) AS person_name
                FROM payroll_run_lines l
                INNER JOIN payroll_employees pe ON pe.id = l.payroll_employee_id
                LEFT JOIN users u ON u.id = pe.user_id
                WHERE l.run_id = :run ORDER BY pe.employee_code ASC");
            $lineStmt->execute(['run' => (int) $payrollRun['id']]);
            $payLines = $lineStmt->fetchAll();

            // Dynamic component columns: one per pay component actually used in
            // this run (falls back to the aggregate layout for legacy runs).
            $componentCodes = [];
            $componentDeducts = [];
            $componentByEmployee = [];
            if (table_exists('payroll_run_components')) {
                // Priced as PAID, not as configured. Worked days pro-rate a component,
                // so a report printing the configured figure sits 12,000 of Dearness
                // Allowance beside a gross that was built on 2,000 of it - a sheet
                // whose own columns do not add up.
                require_once __DIR__ . '/payroll_engine.php';
                $prcStmt = db()->prepare('SELECT c.*, l.worked_days, l.period_days
                    FROM payroll_run_components c
                    LEFT JOIN payroll_run_lines l ON l.run_id = c.run_id AND l.payroll_employee_id = c.payroll_employee_id
                    WHERE c.run_id = :run ORDER BY c.component_code ASC');
                $prcStmt->execute(['run' => (int) $payrollRun['id']]);
                foreach ($prcStmt->fetchAll() as $prcRow) {
                    $behaviour = (string) $prcRow['posting_behaviour'];
                    $category = (string) $prcRow['category'];
                    if ($behaviour === 'non_posting' || $category === 'info') {
                        continue;
                    }
                    // Overtime gets ONE column of its own, taken from the line, because
                    // hours typed on the salary sheet never create a component row. A
                    // component column here as well would show the same rupees twice.
                    if ($category === 'overtime') {
                        continue;
                    }
                    $componentCodes[(string) $prcRow['component_code']] = (string) $prcRow['component_name'];
                    $componentDeducts[(string) $prcRow['component_code']] =
                        in_array($behaviour, ['deduction_liability', 'advance_recovery'], true)
                        || in_array($category, ['deduction', 'tax', 'advance_recovery'], true);
                    $componentByEmployee[(int) $prcRow['payroll_employee_id']][(string) $prcRow['component_code']] = payroll_component_row_effective($prcRow);
                }
                ksort($componentCodes);
            }

            $rows = [];
            if ($componentCodes !== []) {
                // Earnings sit between Basic and Gross so a reader can add across and
                // watch the row foot; deductions sit AFTER Gross with the other
                // deductions. A deduction column standing in the earnings block
                // invites exactly one mistake - adding it in - and then the sheet
                // disagrees with itself in the reader's favour.
                $earnCodes = array_values(array_filter(array_keys($componentCodes),
                    static fn (string $c): bool => !($componentDeducts[$c] ?? false)));
                $dedCodes = array_values(array_filter(array_keys($componentCodes),
                    static fn (string $c): bool => (bool) ($componentDeducts[$c] ?? false)));
                $codeList = array_merge($earnCodes, $dedCodes);
                $fixedTail = 8; // overtime, gross, taxable, ret emp, ret er, tax, advance, net
                $totals = array_fill(0, 1 + count($codeList) + $fixedTail, 0.0);
                foreach ($payLines as $payLine) {
                    $employeeComponents = $componentByEmployee[(int) $payLine['payroll_employee_id']] ?? [];
                    $values = [(float) $payLine['basic']];
                    foreach ($earnCodes as $code) {
                        $values[] = (float) ($employeeComponents[$code] ?? 0);
                    }
                    $values[] = (float) $payLine['overtime'];
                    $values[] = (float) $payLine['gross'];
                    foreach ($dedCodes as $code) {
                        $values[] = (float) ($employeeComponents[$code] ?? 0);
                    }
                    $values[] = payroll_line_taxable_month($payLine);
                    $values[] = (float) $payLine['retirement_employee_month'];
                    $values[] = (float) $payLine['retirement_employer_month'];
                    $values[] = (float) $payLine['tax_month'];
                    $values[] = (float) $payLine['advance_deduction'];
                    $values[] = (float) $payLine['net_pay'];
                    foreach ($values as $index => $value) {
                        $totals[$index] += $value;
                    }
                    $rows[] = array_merge(
                        [$payLine['employee_code'], $payLine['person_name'] . ((string) ($payLine['department'] ?? '') !== '' ? ' (' . $payLine['department'] . ')' : '')],
                        array_map('rc_fmt', $values)
                    );
                }
                $columns = [['Code', 'left', ''], ['Employee', 'left', ''], ['Basic (' . $sym . ')', 'right', '']];
                foreach ($earnCodes as $code) {
                    $columns[] = [$componentCodes[$code] . ' (' . $sym . ')', 'right', ''];
                }
                $columns[] = ['Overtime (' . $sym . ')', 'right', ''];
                $columns[] = ['Gross (' . $sym . ')', 'right', ''];
                foreach ($dedCodes as $code) {
                    $columns[] = [$componentCodes[$code] . ' — less (' . $sym . ')', 'right', ''];
                }
                foreach (['Taxable Rem.', 'Retirement Emp.', 'Retirement Emplr.', 'Income Tax', 'Advance', 'Net Pay'] as $tailLabel) {
                    $columns[] = [$tailLabel . ' (' . $sym . ')', 'right', ''];
                }
            } else {
                $totals = array_fill(0, 11, 0.0);
                foreach ($payLines as $payLine) {
                    $values = [
                        (float) $payLine['basic'], (float) $payLine['allowances'], (float) $payLine['overtime'],
                        (float) $payLine['benefits'], (float) $payLine['gross'],
                        (float) $payLine['retirement_employee_month'], (float) $payLine['retirement_employer_month'],
                        (float) $payLine['tax_month'], (float) $payLine['advance_deduction'],
                        (float) $payLine['other_deduction'], (float) $payLine['net_pay'],
                    ];
                    foreach ($values as $index => $value) {
                        $totals[$index] += $value;
                    }
                    $rows[] = array_merge(
                        [$payLine['employee_code'], $payLine['person_name'] . ((string) ($payLine['department'] ?? '') !== '' ? ' (' . $payLine['department'] . ')' : '')],
                        array_map('rc_fmt', $values)
                    );
                }
                $columns = [
                    ['Code', 'left', ''], ['Employee', 'left', ''],
                    ['Basic (' . $sym . ')', 'right', ''], ['Allowances (' . $sym . ')', 'right', ''], ['Overtime (' . $sym . ')', 'right', ''],
                    ['Benefits (' . $sym . ')', 'right', ''], ['Gross (' . $sym . ')', 'right', ''],
                    ['Retirement Emp. (' . $sym . ')', 'right', ''], ['Retirement Emplr. (' . $sym . ')', 'right', ''],
                    ['Income Tax (' . $sym . ')', 'right', ''], ['Advance (' . $sym . ')', 'right', ''],
                    ['Other Ded. (' . $sym . ')', 'right', ''], ['Net Pay (' . $sym . ')', 'right', ''],
                ];
            }
            return [
                'title' => 'Salary Sheet — ' . $payrollRun['period_label'],
                'subtitle' => 'Payroll register for ' . $payrollRun['period_label'] . ' — status ' . str_replace('_', ' ', ucfirst((string) $payrollRun['status']))
                    . ($payrollRun['pay_date'] ? ', pay date ' . app_date((string) $payrollRun['pay_date']) : '')
                    . '. Employer retirement contribution is an employer expense and does not reduce net pay.',
                'columns' => $columns,
                'rows' => $rows,
                'totals' => array_merge(['', 'Total (' . count($rows) . ' employees)'], array_map('rc_fmt', $totals)),
            ];
        }

        case 'payroll-components': {
            if (!table_exists('payroll_run_components')) {
                return ['subtitle' => 'Component payroll data not available yet.', 'columns' => [['Info', 'left', '']], 'rows' => [], 'totals' => null];
            }
            // Every component line of the period's non-cancelled runs, grouped
            // by component with per-employee detail.
            // Priced as PAID, not as configured. Worked days pro-rate a component,
            // so a report printing the configured figure sits 12,000 of Dearness
            // Allowance beside a gross that was built on 2,000 of it - a sheet
            // whose own columns do not add up.
            require_once __DIR__ . '/payroll_engine.php';
            $stmt = db()->prepare("SELECT c.*, l.worked_days, l.period_days,
                    r.period_label, r.status AS run_status,
                    pe.employee_code, pe.department,
                    COALESCE(u.name, pe.full_name, CONCAT('Employee ', pe.employee_code)) AS person_name
                FROM payroll_run_components c
                LEFT JOIN payroll_run_lines l ON l.run_id = c.run_id AND l.payroll_employee_id = c.payroll_employee_id
                INNER JOIN payroll_runs r ON r.id = c.run_id
                INNER JOIN payroll_employees pe ON pe.id = c.payroll_employee_id
                LEFT JOIN users u ON u.id = pe.user_id
                WHERE r.company_id = :cid AND r.status <> 'cancelled'
                  AND (r.pay_date BETWEEN :f AND :t OR r.pay_date IS NULL)
                ORDER BY c.component_code ASC, r.period_no ASC, pe.employee_code ASC");
            $stmt->execute(['cid' => $scopeCompanyId, 'f' => $from, 't' => $to]);
            $rows = [];
            $grand = 0.0;
            $currentCode = null;
            $componentTotal = 0.0;
            $flushComponent = static function () use (&$rows, &$currentCode, &$componentTotal): void {
                if ($currentCode !== null) {
                    $rows[] = rc_row(['Total — ' . $currentCode, '', '', '', '', rc_fmt($componentTotal)], 'bold');
                }
            };
            foreach ($stmt->fetchAll() as $componentLine) {
                $code = (string) $componentLine['component_code'];
                if ($code !== $currentCode) {
                    $flushComponent();
                    $currentCode = $code;
                    $componentTotal = 0.0;
                    $rows[] = rc_row([$componentLine['component_name'] . ' (' . $code . ') — '
                        . ucwords(str_replace('_', ' ', (string) $componentLine['category']))
                        . ((int) $componentLine['taxable'] === 1 ? ', taxable' : ', non-taxable'), '', '', '', '', ''], 'section');
                }
                $componentAmount = payroll_component_row_effective($componentLine);
                $componentTotal += $componentAmount;
                $grand += $componentAmount;
                $rows[] = [
                    '', $componentLine['employee_code'] . ' — ' . $componentLine['person_name'],
                    (string) ($componentLine['department'] ?? '') ?: '–',
                    $componentLine['period_label'] . ' (' . $componentLine['run_status'] . ')',
                    (string) $componentLine['source'] . ((string) ($componentLine['override_reason'] ?? '') !== '' ? ' — ' . $componentLine['override_reason'] : ''),
                    rc_fmt($componentAmount),
                ];
            }
            $flushComponent();
            return [
                'title' => 'Component-wise Payroll Report',
                'subtitle' => 'Every pay-component line of the period\'s payroll runs, grouped by component. Override reasons and one-time additions are shown in the Source column.',
                'columns' => [['Component', 'left', ''], ['Employee', 'left', ''], ['Department', 'left', ''], ['Payroll Run', 'left', ''], ['Source / Reason', 'left', ''], ['Amount (' . $sym . ')', 'right', '']],
                'rows' => $rows,
                'totals' => ['Grand total', '', '', '', '', rc_fmt($grand)],
            ];
        }

        case 'overtime-report': {
            if (!table_exists('payroll_overtime_weeks')) {
                return ['subtitle' => 'Overtime data not available yet.', 'columns' => [['Info', 'left', '']], 'rows' => [], 'totals' => null];
            }
            $stmt = db()->prepare("SELECT w.*, pe.employee_code,
                    COALESCE(u.name, pe.full_name, CONCAT('Employee ', pe.employee_code)) AS person_name,
                    (SELECT GROUP_CONCAT(DISTINCT r.period_label SEPARATOR ', ') FROM payroll_overtime_entries e
                       INNER JOIN payroll_runs r ON r.id = e.run_id
                       WHERE e.payroll_employee_id = w.payroll_employee_id AND e.week_start = w.week_start) AS paid_in
                FROM payroll_overtime_weeks w
                INNER JOIN payroll_employees pe ON pe.id = w.payroll_employee_id
                LEFT JOIN users u ON u.id = pe.user_id
                WHERE w.company_id = :cid AND w.week_end >= :f AND w.week_start <= :t
                ORDER BY w.week_start ASC, pe.employee_code ASC");
            $stmt->execute(['cid' => $scopeCompanyId, 'f' => $from, 't' => $to]);
            $rows = [];
            $totalHours = 0.0;
            $totalAmount = 0.0;
            foreach ($stmt->fetchAll() as $week) {
                $final = $week['approved_amount'] !== null ? (float) $week['approved_amount'] : (float) $week['calculated_amount'];
                $totalHours += (float) $week['overtime_hours'];
                $totalAmount += $final;
                $rows[] = [
                    $week['employee_code'] . ' — ' . $week['person_name'],
                    $week['week_start'] . ' → ' . $week['week_end'],
                    rc_fmt((float) $week['total_hours']), rc_fmt((float) $week['regular_hours']), rc_fmt((float) $week['overtime_hours']),
                    rc_fmt((float) $week['hourly_rate']) . ' ×' . number_format((float) $week['multiplier'], 2),
                    rc_fmt((float) $week['calculated_amount']),
                    rc_fmt($final) . ((string) ($week['adjust_reason'] ?? '') !== '' ? ' (' . $week['adjust_reason'] . ')' : ''),
                    ucfirst((string) $week['status']) . ((string) ($week['paid_in'] ?? '') !== '' ? ' — paid in ' . $week['paid_in'] : ''),
                ];
            }
            return [
                'title' => 'Overtime Report (Weekly)',
                'subtitle' => 'Sunday-to-Saturday weeks whose cumulative worked hours crossed the threshold. Hours below the threshold stay regular; only the excess is overtime, dated on the day it was worked.',
                'columns' => [['Employee', 'left', ''], ['Week', 'left', ''], ['Total h', 'right', ''], ['Regular h', 'right', ''], ['OT h', 'right', ''], ['Rate', 'right', ''], ['Calculated (' . $sym . ')', 'right', ''], ['Approved (' . $sym . ')', 'right', ''], ['Status', 'left', '']],
                'rows' => $rows,
                'totals' => ['Total', '', '', '', rc_fmt($totalHours), '', '', rc_fmt($totalAmount), ''],
            ];
        }

        case 'service-charge-report': {
            if (!table_exists('payroll_service_charge_runs')) {
                return ['subtitle' => 'Service charge data not available yet.', 'columns' => [['Info', 'left', '']], 'rows' => [], 'totals' => null];
            }
            require_once __DIR__ . '/payroll_engine.php'; // payroll_sc_allocations
            $stmt = db()->prepare("SELECT sc.*, r.period_label, r.status AS run_status,
                    approver.name AS approver_name
                FROM payroll_service_charge_runs sc
                INNER JOIN payroll_runs r ON r.id = sc.run_id
                LEFT JOIN users approver ON approver.id = sc.approved_by
                WHERE sc.company_id = :cid AND (r.pay_date BETWEEN :f AND :t OR r.pay_date IS NULL)
                ORDER BY r.period_no ASC");
            $stmt->execute(['cid' => $scopeCompanyId, 'f' => $from, 't' => $to]);
            $rows = [];
            $totalDeclared = 0.0;
            $totalPool = 0.0;
            $totalEmployer = 0.0;
            foreach ($stmt->fetchAll() as $scRun) {
                $totalDeclared += (float) $scRun['declared_total'];
                $totalPool += (float) $scRun['employee_pool'];
                $totalEmployer += (float) $scRun['employer_share'];
                $rows[] = rc_row([
                    $scRun['period_label'] . ' — declared ' . rc_fmt((float) $scRun['declared_total'])
                    . ' | employees ' . number_format((float) $scRun['employee_pct'], 0) . '% = ' . rc_fmt((float) $scRun['employee_pool'])
                    . ' | employer ' . number_format((float) $scRun['employer_pct'], 0) . '% = ' . rc_fmt((float) $scRun['employer_share'])
                    . ' | ' . str_replace('_', ' ', (string) $scRun['allocation_method'])
                    . ' | ' . ucfirst((string) $scRun['status'])
                    . ($scRun['approver_name'] ? ' by ' . $scRun['approver_name'] . ' at ' . $scRun['approved_at'] : '')
                    . ' | payroll ' . $scRun['run_status'],
                    '', '', '',
                ], 'section');
                foreach (payroll_sc_allocations((int) $scRun['id']) as $allocation) {
                    $rows[] = [
                        $allocation['employee_code'] . ' — ' . $allocation['person_name'],
                        $allocation['eligible_days'] !== null ? number_format((float) $allocation['eligible_days'], 0) . ' days' : '–',
                        rc_fmt((float) $allocation['amount']),
                        'taxable',
                    ];
                }
            }
            return [
                'title' => 'Service Charge Allocation Report',
                'subtitle' => 'Employer-declared service charge per payroll period: the employee pool distributes through payroll as taxable remuneration; the employer share is reporting-only and never enters employee pay or Salary Payable.',
                'columns' => [['Period / Employee', 'left', ''], ['Eligible days', 'left', ''], ['Allocated (' . $sym . ')', 'right', ''], ['Tax status', 'left', '']],
                'rows' => $rows,
                'totals' => ['Declared ' . rc_fmt($totalDeclared) . ' — employees ' . rc_fmt($totalPool) . ', employer ' . rc_fmt($totalEmployer), '', '', ''],
            ];
        }

        case 'payroll-posting': {
            if (!table_exists('payroll_run_components')) {
                return ['subtitle' => 'Component posting data not available yet.', 'columns' => [['Info', 'left', '']], 'rows' => [], 'totals' => null];
            }
            // Ledger-mapped detail behind each posted payroll voucher: every
            // component line with its snapshot mapping plus the voucher header.
            // Priced as PAID, not as configured. Worked days pro-rate a component,
            // so a report printing the configured figure sits 12,000 of Dearness
            // Allowance beside a gross that was built on 2,000 of it - a sheet
            // whose own columns do not add up.
            require_once __DIR__ . '/payroll_engine.php';
            $stmt = db()->prepare("SELECT c.*, l.worked_days, l.period_days,
                    dr.code AS dr_code, dr.name AS dr_name, cr.code AS cr_code, cr.name AS cr_name,
                    pe.employee_code,
                    COALESCE(u.name, pe.full_name, CONCAT('Employee ', pe.employee_code)) AS person_name,
                    r.period_label, r.accrual_voucher_id, v.voucher_no, v.voucher_date
                FROM payroll_run_components c
                LEFT JOIN payroll_run_lines l ON l.run_id = c.run_id AND l.payroll_employee_id = c.payroll_employee_id
                INNER JOIN payroll_runs r ON r.id = c.run_id
                INNER JOIN payroll_employees pe ON pe.id = c.payroll_employee_id
                LEFT JOIN users u ON u.id = pe.user_id
                LEFT JOIN ledgers dr ON dr.id = c.debit_ledger_id
                LEFT JOIN ledgers cr ON cr.id = c.credit_ledger_id
                LEFT JOIN vouchers v ON v.id = r.accrual_voucher_id
                WHERE r.company_id = :cid AND r.status <> 'cancelled'
                  AND (r.pay_date BETWEEN :f AND :t OR r.pay_date IS NULL)
                  AND c.amount > 0.004
                ORDER BY r.period_no ASC, c.component_code ASC, pe.employee_code ASC");
            $stmt->execute(['cid' => $scopeCompanyId, 'f' => $from, 't' => $to]);
            $rows = [];
            $total = 0.0;
            foreach ($stmt->fetchAll() as $postingLine) {
                // The SQL filter keeps rows whose CONFIGURED amount is positive; a
                // month of no days worked prices one of those at zero, and a zero
                // posts nothing, so it has no place on a posting report.
                $postingAmount = payroll_component_row_effective($postingLine);
                if ($postingAmount <= 0.004) {
                    continue;
                }
                $behaviour = (string) $postingLine['posting_behaviour'];
                $isCredit = in_array($behaviour, ['deduction_liability', 'advance_recovery'], true)
                    || in_array((string) $postingLine['category'], ['deduction', 'tax', 'advance_recovery'], true);
                $total += $postingAmount;
                $rows[] = [
                    $postingLine['component_code'] . ' — ' . $postingLine['component_name'],
                    $postingLine['employee_code'] . ' — ' . $postingLine['person_name'],
                    str_replace('_', ' ', $behaviour),
                    (string) ($postingLine['dr_code'] ?? '') !== '' ? $postingLine['dr_code'] . ' ' . $postingLine['dr_name'] : ($isCredit ? '–' : 'control (Salary expense)'),
                    (string) ($postingLine['cr_code'] ?? '') !== '' ? $postingLine['cr_code'] . ' ' . $postingLine['cr_name'] : ($isCredit ? 'control (per behaviour)' : '– (via Salary Payable)'),
                    $isCredit ? '–' : rc_fmt($postingAmount),
                    $isCredit ? rc_fmt($postingAmount) : '–',
                    (string) ($postingLine['voucher_no'] ?? '') !== ''
                        ? $postingLine['voucher_no'] . ($postingLine['voucher_date'] ? ' (' . $postingLine['voucher_date'] . ')' : '')
                        : $postingLine['period_label'] . ' — not posted',
                ];
            }
            return [
                'title' => 'Payroll Accounting Posting Report',
                'subtitle' => 'Component-level detail behind the payroll vouchers: each line\'s snapshot ledger mapping (blank = the general control ledger), consolidated in the actual voucher. Zero-amount lines never post.',
                'columns' => [['Component', 'left', ''], ['Employee', 'left', ''], ['Behaviour', 'left', ''], ['Debit ledger', 'left', ''], ['Credit ledger', 'left', ''], ['Debit (' . $sym . ')', 'right', ''], ['Credit (' . $sym . ')', 'right', ''], ['Voucher', 'left', '']],
                'rows' => $rows,
                'totals' => ['Total component amount', '', '', '', '', '', rc_fmt($total), ''],
            ];
        }

        case 'consolidated-salary-sheet': {
            if (!table_exists('payroll_runs')) {
                return ['subtitle' => 'Payroll module not available.', 'columns' => [['Info', 'left', '']], 'rows' => [], 'totals' => null];
            }
            // Every non-cancelled run whose pay date (or, failing that, period)
            // falls in the report range: period detail, then employee-wise and
            // component-wise consolidations, then the grand total.
            $runsStmt = db()->prepare("SELECT * FROM payroll_runs
                WHERE company_id = :cid AND status <> 'cancelled' AND (pay_date BETWEEN :f AND :t OR pay_date IS NULL)
                ORDER BY period_no ASC, id ASC");
            $runsStmt->execute(['cid' => $scopeCompanyId, 'f' => $from, 't' => $to]);
            $csRuns = $runsStmt->fetchAll();
            if ($csRuns === []) {
                return ['title' => 'Consolidated Salary Sheet', 'subtitle' => 'No payroll runs in the selected range.', 'columns' => [['Info', 'left', '']], 'rows' => [], 'totals' => null];
            }
            $runIds = array_map(static fn (array $r): int => (int) $r['id'], $csRuns);
            $idList = implode(',', $runIds);
            $lineStmt = db()->query("SELECT l.*, r.period_no, r.period_label, r.status AS run_status, r.payment_voucher_id, r.accrual_voucher_id,
                    pe.employee_code, pe.department, pe.designation, pe.joined_on,
                    COALESCE(u.name, pe.full_name, CONCAT('Employee ', pe.employee_code)) AS person_name
                FROM payroll_run_lines l
                INNER JOIN payroll_runs r ON r.id = l.run_id
                INNER JOIN payroll_employees pe ON pe.id = l.payroll_employee_id
                LEFT JOIN users u ON u.id = pe.user_id
                WHERE l.run_id IN ($idList) ORDER BY r.period_no ASC, pe.employee_code ASC");
            $csLines = $lineStmt->fetchAll();
            $componentCells = [];
            $componentCodes = [];
            $componentDeducts = [];
            if (table_exists('payroll_run_components')) {
                // Priced as PAID, not as configured. Worked days pro-rate a component,
                // so a report printing the configured figure sits 12,000 of Dearness
                // Allowance beside a gross that was built on 2,000 of it - a sheet
                // whose own columns do not add up.
                require_once __DIR__ . '/payroll_engine.php';
                foreach (db()->query("SELECT c.*, l.worked_days, l.period_days
                        FROM payroll_run_components c
                        LEFT JOIN payroll_run_lines l ON l.run_id = c.run_id AND l.payroll_employee_id = c.payroll_employee_id
                        WHERE c.run_id IN ($idList)")->fetchAll() as $prc) {
                    if ((string) $prc['posting_behaviour'] === 'non_posting' || (string) $prc['category'] === 'info'
                        || (string) $prc['category'] === 'overtime') {
                        continue; // overtime has its own column, off the line - see the salary sheet
                    }
                    $componentCodes[(string) $prc['component_code']] = (string) $prc['component_name'];
                    $componentDeducts[(string) $prc['component_code']] =
                        in_array((string) $prc['posting_behaviour'], ['deduction_liability', 'advance_recovery'], true)
                        || in_array((string) $prc['category'], ['deduction', 'tax', 'advance_recovery'], true);
                    $componentCells[(int) $prc['run_id']][(int) $prc['payroll_employee_id']][(string) $prc['component_code']] = payroll_component_row_effective($prc);
                }
                ksort($componentCodes);
            }
            // Earnings sit between Basic and Gross so a reader can add across and
            // watch the row foot; deductions sit AFTER Gross with the other
            // deductions. A deduction column standing in the earnings block
            // invites exactly one mistake - adding it in - and then the sheet
            // disagrees with itself in the reader's favour.
            $earnCodes = array_values(array_filter(array_keys($componentCodes),
                static fn (string $c): bool => !($componentDeducts[$c] ?? false)));
            $dedCodes = array_values(array_filter(array_keys($componentCodes),
                static fn (string $c): bool => (bool) ($componentDeducts[$c] ?? false)));
            $codeList = array_merge($earnCodes, $dedCodes);
            $tailLabels = ['Taxable Rem.', 'Total Ded.', 'Net Pay', 'Employer Contrib.', 'Tax Deducted'];
            $columns = [['Period / Employee', 'left', ''], ['Basic (' . $sym . ')', 'right', '']];
            foreach ($earnCodes as $code) {
                $columns[] = [$code . ' (' . $sym . ')', 'right', ''];
            }
            $columns[] = ['Overtime (' . $sym . ')', 'right', ''];
            $columns[] = ['Gross (' . $sym . ')', 'right', ''];
            foreach ($dedCodes as $code) {
                $columns[] = [$code . ' — less (' . $sym . ')', 'right', ''];
            }
            foreach ($tailLabels as $tailLabel) {
                $columns[] = [$tailLabel . ' (' . $sym . ')', 'right', ''];
            }
            $width = count($columns);
            $emptyVector = static fn (): array => array_fill(0, 1 + count($codeList) + 7, 0.0);
            $lineVector = static function (array $line, array $cells) use ($earnCodes, $dedCodes): array {
                $v = [(float) $line['basic']];
                foreach ($earnCodes as $code) {
                    $v[] = (float) ($cells[$code] ?? 0);
                }
                $ded = (float) $line['tax_month'] + (float) $line['retirement_employee_month'] + (float) $line['advance_deduction']
                    + (float) $line['other_deduction'] + (float) ($line['adj_deduction'] ?? 0);
                $v[] = (float) $line['overtime'];
                $v[] = (float) $line['gross'];
                foreach ($dedCodes as $code) {
                    $v[] = (float) ($cells[$code] ?? 0);
                }
                $v[] = payroll_line_taxable_month($line);
                $v[] = $ded;
                $v[] = (float) $line['net_pay'];
                $v[] = (float) $line['retirement_employer_month'];
                $v[] = (float) $line['tax_month'];
                return $v;
            };
            $rows = [];
            $grand = $emptyVector();
            $employeeTotals = [];
            $currentRunId = 0;
            foreach ($csLines as $line) {
                if ((int) $line['run_id'] !== $currentRunId) {
                    $currentRunId = (int) $line['run_id'];
                    $rows[] = rc_row(array_merge([
                        $line['period_label'] . ' — ' . ucfirst((string) $line['run_status'])
                        . ((int) $line['payment_voucher_id'] > 0 ? ', paid' : '')
                        . ((int) $line['accrual_voucher_id'] > 0 ? ', posted' : ', not posted'),
                    ], array_fill(0, $width - 1, '')), 'section');
                }
                $cells = $componentCells[(int) $line['run_id']][(int) $line['payroll_employee_id']] ?? [];
                $vector = $lineVector($line, $cells);
                foreach ($vector as $i => $value) {
                    $grand[$i] += $value;
                }
                $employeeKey = $line['employee_code'] . ' — ' . $line['person_name'];
                if (!isset($employeeTotals[$employeeKey])) {
                    $employeeTotals[$employeeKey] = $emptyVector();
                }
                foreach ($vector as $i => $value) {
                    $employeeTotals[$employeeKey][$i] += $value;
                }
                $rows[] = array_merge([
                    $line['employee_code'] . ' — ' . $line['person_name']
                    . ((string) ($line['department'] ?? '') !== '' ? ' (' . $line['department'] . ')' : ''),
                ], array_map('rc_fmt', $vector));
            }
            if (count($csRuns) > 1) {
                $rows[] = rc_row(array_merge(['Employee-wise consolidated totals'], array_fill(0, $width - 1, '')), 'section');
                foreach ($employeeTotals as $employeeKey => $vector) {
                    $rows[] = rc_row(array_merge([$employeeKey], array_map('rc_fmt', $vector)), 'bold');
                }
            }
            return [
                'title' => 'Consolidated Salary Sheet',
                'subtitle' => count($csRuns) . ' payroll run(s) from ' . app_date((string) $from) . ' to ' . app_date((string) $to)
                    . '. Dynamic columns show every pay component used; employee totals consolidate across periods.',
                'columns' => $columns,
                'rows' => $rows,
                'totals' => array_merge(['Grand total (' . count($csLines) . ' lines)'], array_map('rc_fmt', $grand)),
            ];
        }

        case 'employee-ytd-statement': {
            if (!table_exists('payroll_runs')) {
                return ['subtitle' => 'Payroll module not available.', 'columns' => [['Info', 'left', '']], 'rows' => [], 'totals' => null];
            }
            // Month-by-month actuals per employee for the range, closed by the
            // PROJECTED annual estimate from the latest stored tax snapshot —
            // estimates are clearly marked and kept apart from actuals.
            $stmt = db()->prepare("SELECT l.*, r.period_no, r.period_label, r.status AS run_status,
                    pe.id AS employee_id, pe.employee_code, pe.department, pe.joined_on, pe.terminated_on,
                    COALESCE(u.name, pe.full_name, CONCAT('Employee ', pe.employee_code)) AS person_name
                FROM payroll_run_lines l
                INNER JOIN payroll_runs r ON r.id = l.run_id
                INNER JOIN payroll_employees pe ON pe.id = l.payroll_employee_id
                LEFT JOIN users u ON u.id = pe.user_id
                WHERE r.company_id = :cid AND r.status <> 'cancelled' AND (r.pay_date BETWEEN :f AND :t OR r.pay_date IS NULL)
                ORDER BY pe.employee_code ASC, r.period_no ASC");
            $stmt->execute(['cid' => $scopeCompanyId, 'f' => $from, 't' => $to]);
            $rows = [];
            $currentEmployee = 0;
            $cumTax = 0.0;
            $cumNet = 0.0;
            $latestCalcStmt = table_exists('payroll_tax_calculations')
                ? db()->prepare('SELECT * FROM payroll_tax_calculations WHERE payroll_employee_id = :pe ORDER BY period_no DESC, id DESC LIMIT 1')
                : null;
            $closeEmployee = static function (int $employeeId) use (&$rows, $latestCalcStmt, $sym): void {
                if ($employeeId <= 0 || $latestCalcStmt === null) {
                    return;
                }
                $latestCalcStmt->execute(['pe' => $employeeId]);
                $tc = $latestCalcStmt->fetch();
                if ($tc) {
                    $rows[] = rc_row(['PROJECTED: estimated annual taxable ' . rc_fmt((float) $tc['estimated_annual_taxable_income'])
                        . ' | estimated annual tax ' . rc_fmt((float) $tc['estimated_annual_tax'])
                        . ' | projected future regular income ' . rc_fmt((float) $tc['projected_regular_income'])
                        . ' | remaining tax ' . rc_fmt((float) $tc['remaining_tax'])
                        . ((float) $tc['excess_tax'] > 0 ? ' | EXCESS deducted ' . rc_fmt((float) $tc['excess_tax']) : '')
                        . ' (periods left ' . (int) $tc['remaining_periods'] . ')', '', '', '', '', '', ''], 'bold');
                }
            };
            foreach ($stmt->fetchAll() as $line) {
                if ((int) $line['employee_id'] !== $currentEmployee) {
                    $closeEmployee($currentEmployee);
                    $currentEmployee = (int) $line['employee_id'];
                    $cumTax = 0.0;
                    $cumNet = 0.0;
                    $rows[] = rc_row([
                        $line['employee_code'] . ' — ' . $line['person_name']
                        . ((string) ($line['department'] ?? '') !== '' ? ' (' . $line['department'] . ')' : '')
                        . ' | joined ' . ($line['joined_on'] ?? '-')
                        . ($line['terminated_on'] ? ', left ' . $line['terminated_on'] : ''),
                        '', '', '', '', '', '',
                    ], 'section');
                }
                $cumTax = round($cumTax + (float) $line['tax_month'], 2);
                $cumNet = round($cumNet + (float) $line['net_pay'], 2);
                $taxableMonth = payroll_line_taxable_month($line);
                $rows[] = [
                    $line['period_label'] . ' (' . $line['run_status'] . ')',
                    rc_fmt((float) $line['gross']),
                    rc_fmt($taxableMonth),
                    rc_fmt((float) $line['tax_month']),
                    rc_fmt($cumTax),
                    rc_fmt((float) $line['net_pay']),
                    rc_fmt((float) $line['retirement_employer_month']),
                ];
            }
            $closeEmployee($currentEmployee);
            return [
                'title' => 'Employee Year-to-Date Salary Statement',
                'subtitle' => 'Actual figures per payroll period; each employee closes with the PROJECTED annual estimate from the latest stored tax calculation (clearly marked).',
                'columns' => [['Employee / Period', 'left', ''], ['Gross (' . $sym . ')', 'right', ''], ['Taxable (' . $sym . ')', 'right', ''], ['Tax (' . $sym . ')', 'right', ''], ['Cumulative Tax (' . $sym . ')', 'right', ''], ['Net (' . $sym . ')', 'right', ''], ['Employer Contrib. (' . $sym . ')', 'right', '']],
                'rows' => $rows,
                'totals' => null,
            ];
        }

        case 'consolidated-tax-report': {
            if (!table_exists('payroll_tax_calculations')) {
                return ['subtitle' => 'Projected tax data not available yet — calculate a payroll run first.', 'columns' => [['Info', 'left', '']], 'rows' => [], 'totals' => null];
            }
            // Latest stored calculation per employee: the projection exists for
            // estimation/reporting only and never reaches accounting vouchers.
            $stmt = db()->prepare("SELECT tc.*, pe.employee_code, pe.marital_status, pe.joined_on, pe.terminated_on,
                    COALESCE(u.name, pe.full_name, CONCAT('Employee ', pe.employee_code)) AS person_name,
                    r.period_label, r.status AS run_status
                FROM payroll_tax_calculations tc
                INNER JOIN payroll_employees pe ON pe.id = tc.payroll_employee_id
                LEFT JOIN users u ON u.id = pe.user_id
                INNER JOIN payroll_runs r ON r.id = tc.run_id
                WHERE tc.company_id = :cid
                  AND tc.id = (SELECT tc2.id FROM payroll_tax_calculations tc2
                               WHERE tc2.payroll_employee_id = tc.payroll_employee_id AND tc2.company_id = tc.company_id
                               ORDER BY tc2.period_no DESC, tc2.id DESC LIMIT 1)
                ORDER BY pe.employee_code ASC");
            $stmt->execute(['cid' => $scopeCompanyId]);
            $rows = [];
            $totals = ['actual' => 0.0, 'projected' => 0.0, 'annual' => 0.0, 'current' => 0.0, 'cum' => 0.0, 'excess' => 0.0, 'remaining' => 0.0];
            foreach ($stmt->fetchAll() as $tc) {
                $actual = round((float) $tc['actual_regular_to_date'] + (float) $tc['actual_irregular_to_date']
                    + (float) $tc['current_regular'] + (float) $tc['current_irregular'], 2);
                $cumulative = round((float) $tc['tax_withheld_before_period'] + (float) $tc['current_tax'], 2);
                $totals['actual'] += $actual;
                $totals['projected'] += (float) $tc['projected_regular_income'];
                $totals['annual'] += (float) $tc['estimated_annual_tax'];
                $totals['current'] += (float) $tc['current_tax'];
                $totals['cum'] += $cumulative;
                $totals['excess'] += (float) $tc['excess_tax'];
                $totals['remaining'] += max(0.0, round((float) $tc['remaining_tax'] - (float) $tc['current_tax'], 2));
                $settlement = (int) $tc['remaining_periods'] <= 1 ? 'Final period — settles balance'
                    : ((float) $tc['excess_tax'] > 0 ? 'Excess — needs treatment' : 'On track');
                $rows[] = [
                    $tc['employee_code'] . ' — ' . $tc['person_name'],
                    ucfirst((string) $tc['marital_status']) . ' | ' . ($tc['employment_start_used'] ?? '-'),
                    rc_fmt($actual),
                    rc_fmt((float) $tc['projected_regular_income'] + (float) $tc['manual_projected_income']),
                    rc_fmt((float) $tc['estimated_annual_taxable_income']),
                    rc_fmt((float) $tc['estimated_annual_tax']),
                    (float) $tc['prior_employment_income'] > 0 ? rc_fmt((float) $tc['prior_employment_income']) . ' / ' . rc_fmt((float) $tc['prior_employer_tax']) : '–',
                    rc_fmt((float) $tc['current_tax']) . ($tc['tax_override'] !== null ? ' *ovr' : ''),
                    rc_fmt($cumulative),
                    rc_fmt(max(0.0, round((float) $tc['remaining_tax'] - (float) $tc['current_tax'], 2))),
                    (float) $tc['excess_tax'] > 0 ? rc_fmt((float) $tc['excess_tax']) : '–',
                    $settlement . ' (' . $tc['period_label'] . ')',
                ];
            }
            return [
                'title' => 'Consolidated Payroll Tax Report',
                'subtitle' => 'Latest projected-tax calculation per employee. Projected income exists for estimation and reporting only — it is never posted to accounting vouchers.',
                'columns' => [['Employee', 'left', ''], ['Category / Start', 'left', ''], ['Actual Taxable To Date (' . $sym . ')', 'right', ''], ['Projected Income (' . $sym . ')', 'right', ''], ['Est. Annual Taxable (' . $sym . ')', 'right', ''], ['Est. Annual Tax (' . $sym . ')', 'right', ''], ['Prior Income / Tax (' . $sym . ')', 'right', ''], ['Current Tax (' . $sym . ')', 'right', ''], ['Cumulative Tax (' . $sym . ')', 'right', ''], ['Remaining (' . $sym . ')', 'right', ''], ['Excess (' . $sym . ')', 'right', ''], ['Status', 'left', '']],
                'rows' => $rows,
                'totals' => ['Totals', '', rc_fmt($totals['actual']), rc_fmt($totals['projected']), '', rc_fmt($totals['annual']), '', rc_fmt($totals['current']), rc_fmt($totals['cum']), rc_fmt($totals['remaining']), rc_fmt($totals['excess']), ''],
            ];
        }

        case 'financial-ratios': {
            $balances = rc_ledger_balances($scopeCompanyId, $from, $to, '', 0, 0, [], rc_ctx_fy_start($ctx));
            $agg = ['current_asset' => 0.0, 'asset' => 0.0, 'current_liability' => 0.0, 'liability' => 0.0, 'equity' => 0.0, 'revenue' => 0.0, 'expense' => 0.0, 'inventory' => 0.0, 'cash' => 0.0];
            foreach ($balances as $b) {
                $closing = (float) $b['closing_net'];
                $nature = rc_ledger_nature($b);
                $master = (string) ($b['master_key'] ?? '');
                if ($nature === 'asset') {
                    $agg['asset'] += $closing;
                    if ($master === 'current_asset') {
                        $agg['current_asset'] += $closing;
                    }
                    if (stripos((string) $b['name'], 'inventor') !== false || stripos((string) $b['code'], 'INV') === 0) {
                        $agg['inventory'] += $closing;
                    }
                    if ((int) $b['is_cash_or_bank'] === 1 || $b['code'] === 'CASH') {
                        $agg['cash'] += $closing;
                    }
                } elseif ($nature === 'liability') {
                    $agg['liability'] += -$closing;
                    if ($master === 'current_liability') {
                        $agg['current_liability'] += -$closing;
                    }
                } elseif ($nature === 'equity') {
                    $agg['equity'] += -$closing;
                } elseif ($nature === 'revenue') {
                    $agg['revenue'] += (float) $b['tx_cr'] - (float) $b['tx_dr'];
                } elseif ($nature === 'expense') {
                    $agg['expense'] += (float) $b['tx_dr'] - (float) $b['tx_cr'];
                }
            }
            $net = $agg['revenue'] - $agg['expense'];
            $ratio = static fn (float $a, float $b): string => $b == 0.0 ? 'n/a' : number_format($a / $b, 2);
            $pct = static fn (float $a, float $b): string => $b == 0.0 ? 'n/a' : number_format(($a / $b) * 100, 1) . '%';
            $rows = [
                ['Current Ratio', $ratio($agg['current_asset'], $agg['current_liability']), 'Current assets / current liabilities'],
                ['Quick Ratio', $ratio($agg['current_asset'] - $agg['inventory'], $agg['current_liability']), '(Current assets - inventory) / current liabilities'],
                ['Cash Ratio', $ratio($agg['cash'], $agg['current_liability']), 'Cash and bank / current liabilities'],
                ['Debt-to-Equity', $ratio($agg['liability'], $agg['equity'] + $net), 'Total liabilities / (equity + period profit)'],
                ['Net Profit Margin', $pct($net, $agg['revenue']), 'Net profit / revenue'],
                ['Return on Equity', $pct($net, $agg['equity'] + $net), 'Net profit / (equity + period profit)'],
                ['Asset Turnover', $ratio($agg['revenue'], $agg['asset']), 'Revenue / total assets'],
            ];
            return [
                'subtitle' => 'Key financial ratios computed from live balances.',
                'columns' => [['Ratio', 'left', ''], ['Value', 'right', ''], ['Basis', 'left', '']],
                'rows' => $rows,
                'totals' => null,
            ];
        }

        case 'nrv-report': {
            if (!table_exists('inventory_items') || !function_exists('inv_item_valuation')) {
                return ['subtitle' => 'Inventory module not available.', 'columns' => [['Info', 'left', '']], 'rows' => [], 'totals' => null];
            }
            $stmt = db()->prepare("SELECT * FROM inventory_items WHERE company_id = :cid AND status = 'active' ORDER BY sku ASC");
            $stmt->execute(['cid' => $scopeCompanyId]);
            $rows = [];
            $tCost = 0.0; $tLower = 0.0; $tWd = 0.0;
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $item) {
                $item['on_hand'] = (float) $item['opening_qty'];
                $v = inv_item_valuation($scopeCompanyId, $item);
                if ($v['qty'] <= 0.00005 && $v['cost_value'] <= 0.004) { continue; }
                $rows[] = [
                    (string) $item['sku'], (string) $item['name'],
                    strtoupper(str_replace('_', ' ', (string) ($item['valuation_method'] ?? 'weighted_average'))),
                    number_format($v['qty'], 3), rc_fmt($v['unit_cost']), rc_fmt($v['cost_value']),
                    rc_fmt($v['nrv_per_unit']), rc_fmt($v['lower_value']), rc_fmt($v['write_down']),
                ];
                $tCost += $v['cost_value']; $tLower += $v['lower_value']; $tWd += $v['write_down'];
            }
            return [
                'title' => 'Lower of Cost & NRV (IAS 2)', 'as_at' => true,
                'subtitle' => 'Each item measured at the lower of cost and net realisable value as at ' . app_date((string) $to) . '.',
                'columns' => [
                    ['Item Code', 'left', ''], ['Item Name', 'left', ''], ['Method', 'left', ''], ['Qty', 'right', ''],
                    ['Unit Cost (' . $sym . ')', 'right', ''], ['Cost Value (' . $sym . ')', 'right', ''],
                    ['NRV/Unit (' . $sym . ')', 'right', ''], ['Lower of C&NRV (' . $sym . ')', 'right', ''], ['Write-down (' . $sym . ')', 'right', ''],
                ],
                'rows' => $rows,
                'totals' => ['', 'Total', '', '', '', rc_fmt($tCost), '', rc_fmt($tLower), rc_fmt($tWd)],
            ];
        }

        case 'production-variance': {
            if (!table_exists('production_variances')) {
                return ['subtitle' => 'No production variances recorded.', 'columns' => [['Info', 'left', '']], 'rows' => [], 'totals' => null];
            }
            $stmt = db()->prepare('SELECT pv.*, mo.order_no, i.sku FROM production_variances pv JOIN manufacturing_orders mo ON mo.id = pv.manufacturing_order_id LEFT JOIN inventory_items i ON i.id = mo.finished_item_id WHERE pv.company_id = :cid ORDER BY pv.id DESC');
            $stmt->execute(['cid' => $scopeCompanyId]);
            $rows = []; $tVar = 0.0;
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $var = (float) $r['variance'];
                $rows[] = [
                    (string) $r['order_no'], (string) ($r['sku'] ?? ''), ucwords(str_replace('_', ' ', (string) $r['variance_type'])),
                    rc_fmt((float) $r['standard_amount']), rc_fmt((float) $r['actual_amount']),
                    rc_fmt($var) . ' ' . ($var > 0 ? '(U)' : ($var < 0 ? '(F)' : '')),
                ];
                $tVar += $var;
            }
            return [
                'title' => 'Production Variance Report',
                'subtitle' => 'Actual vs BOM standard; (U) unfavourable, (F) favourable.',
                'columns' => [['Order', 'left', ''], ['Finished Item', 'left', ''], ['Variance Type', 'left', ''], ['Standard (' . $sym . ')', 'right', ''], ['Actual (' . $sym . ')', 'right', ''], ['Variance (' . $sym . ')', 'right', '']],
                'rows' => $rows,
                'totals' => ['', '', 'Net variance', '', '', rc_fmt($tVar)],
            ];
        }

        case 'inventory-gl-reconciliation': {
            if (!table_exists('inventory_items') || !function_exists('inv_company_valuation')) {
                return ['subtitle' => 'Inventory module not available.', 'columns' => [['Info', 'left', '']], 'rows' => [], 'totals' => null];
            }
            require_once __DIR__ . '/stock_report_engine.php';
            $diagnosis = sr_inventory_gl_diagnostics($scopeCompanyId, $to);
            $rows = [];

            $rows[] = rc_row(['LEDGER-BY-LEDGER RECONCILIATION', 'Item subledger and posted GL compared on every inventory-control ledger', 'Section', ''], 'section');
            foreach ((array) $diagnosis['ledger_rows'] as $ledgerRow) {
                $ledgerCode = (string) ($ledgerRow['code'] ?? 'UNMAPPED');
                $ledgerName = (string) ($ledgerRow['name'] ?? 'Inventory ledger');
                $ledgerDifference = (float) ($ledgerRow['difference'] ?? 0);
                $rows[] = [$ledgerCode, $ledgerName . ': item subledger at replayed cost', 'Subledger', rc_fmt((float) ($ledgerRow['subledger'] ?? 0))];
                $rows[] = ['', $ledgerName . ': posted general-ledger balance', 'GL', rc_fmt((float) ($ledgerRow['gl'] ?? 0))];
                $rows[] = ['', $ledgerName . ': difference (subledger minus GL)', abs($ledgerDifference) < 0.005 ? 'Reconciled' : 'Investigate', rc_fmt($ledgerDifference)];
            }
            if (abs((float) $diagnosis['wip']) >= 0.005) {
                $rows[] = ['', 'Work in Progress balance. This is in-process value and is excluded from the item-on-shelf comparison by design.', 'Information', rc_fmt((float) $diagnosis['wip'])];
            }

            $rows[] = rc_row(['CONTROL TOTALS', 'Overall reconciliation as at the selected date', 'Section', ''], 'section');
            $rows[] = ['', 'Stock subledger at replayed cost', 'Subledger', rc_fmt((float) $diagnosis['stock'])];
            $rows[] = ['', 'General-ledger inventory balance, excluding WIP', 'GL', rc_fmt((float) $diagnosis['gl'])];
            // Keep this as a plain row because older exports/tests identify the
            // report contract by this exact difference line.
            $rows[] = ['', 'DIFFERENCE (subledger - GL)', abs((float) $diagnosis['difference']) < 0.005 ? 'Reconciled' : 'Investigate', rc_fmt((float) $diagnosis['difference'])];

            $hasCauses = (array) $diagnosis['causes'] !== [];
            if ($hasCauses || abs((float) $diagnosis['difference']) >= 0.005) {
                $rows[] = rc_row(['AUTOMATIC DIAGNOSIS', 'Each cause is matched to its item, movement or voucher. Impact uses the same sign as subledger minus GL.', 'Section', ''], 'section');
                $rows[] = [
                    'COVERAGE',
                    count((array) $diagnosis['causes']) . ' identified cause(s). Explained difference '
                        . rc_fmt((float) $diagnosis['explained']) . '; remaining unexplained difference '
                        . rc_fmt((float) $diagnosis['unexplained']) . '.',
                    abs((float) $diagnosis['unexplained']) < 0.005 ? 'Fully explained' : 'Further review',
                    rc_fmt((float) $diagnosis['explained']),
                ];
                $rows[] = [
                    'SIGN',
                    'Positive impact means item stock is greater than GL. Negative impact means GL inventory is greater than item stock.',
                    'Reading guide',
                    '–',
                ];
                foreach ((array) $diagnosis['causes'] as $index => $cause) {
                    $causeNo = str_pad((string) ($index + 1), 2, '0', STR_PAD_LEFT);
                    $causeType = ucwords(str_replace('_', ' ', (string) ($cause['type'] ?? 'difference')));
                    $rows[] = [
                        'C-' . $causeNo . ' ' . (string) ($cause['reference'] ?? ''),
                        (string) ($cause['title'] ?? 'Difference cause') . '. ' . (string) ($cause['detail'] ?? ''),
                        (string) ($cause['severity'] ?? 'Review') . ' cause: ' . $causeType,
                        rc_fmt((float) ($cause['impact'] ?? 0)),
                    ];
                    $rows[] = [
                        'R-' . $causeNo,
                        'Recommendation: ' . (string) ($cause['recommendation'] ?? 'Review the source transaction and audit trail.'),
                        'Recommended action',
                        '–',
                    ];
                }
                if (abs((float) $diagnosis['unexplained']) >= 0.005) {
                    $rows[] = [
                        'C-RESIDUAL',
                        'A residual remains after matching every current item opening, stock movement and posted voucher on the designated inventory ledgers.',
                        'Unclassified residual',
                        rc_fmt((float) $diagnosis['unexplained']),
                    ];
                    $rows[] = [
                        'R-RESIDUAL',
                        'Recommendation: Review historical ledger mapping changes and the voucher drill-down for the affected ledger. Correct only the originating record with approval and an audit trail; do not force a balancing journal.',
                        'Recommended action',
                        '–',
                    ];
                }
            } else {
                $rows[] = rc_row(['AUTOMATIC DIAGNOSIS', 'No value difference or offsetting cause was found. Item stock and the designated inventory GL ledgers reconcile.', 'Reconciled', ''], 'section');
            }

            if ((array) $diagnosis['controls'] !== []) {
                $rows[] = rc_row(['RELATED DATA-QUALITY WARNINGS', 'These conditions may create future valuation differences even when they do not explain the entire current amount.', 'Section', ''], 'section');
                foreach ((array) $diagnosis['controls'] as $index => $control) {
                    $controlNo = str_pad((string) ($index + 1), 2, '0', STR_PAD_LEFT);
                    $rows[] = [
                        'W-' . $controlNo . ' ' . (string) ($control['reference'] ?? ''),
                        (string) ($control['title'] ?? 'Control warning') . '. ' . (string) ($control['detail'] ?? ''),
                        (string) ($control['severity'] ?? 'Review') . ' warning',
                        abs((float) ($control['risk_amount'] ?? 0)) >= 0.005 ? rc_fmt((float) $control['risk_amount']) : '–',
                    ];
                    $rows[] = [
                        'WR-' . $controlNo,
                        'Recommendation: ' . (string) ($control['recommendation'] ?? 'Review the source data.'),
                        'Recommended action',
                        '–',
                    ];
                }
            }
            return [
                'title' => 'Inventory-to-GL Reconciliation', 'as_at' => true,
                'subtitle' => 'Detailed automatic reconciliation as at ' . app_date((string) $to)
                    . '. The report matches item openings and movements to posted vouchers, identifies GL-only entries and cost-layer shortages, and recommends the controlled correction path.',
                'columns' => [['Reference / Ledger', 'left', ''], ['Description and cause', 'left', ''], ['Classification', 'left', ''], ['Impact / Amount (' . $sym . ')', 'right', '']],
                'rows' => $rows,
                'totals' => null,
            ];
        }

        case 'fixed-asset-register': {
            if (!table_exists('fixed_assets')) {
                return ['subtitle' => 'Fixed-asset module not available.', 'columns' => [['Info', 'left', '']], 'rows' => [], 'totals' => null];
            }
            $stmt = db()->prepare('SELECT * FROM fixed_assets WHERE company_id = :cid ORDER BY asset_class, asset_code');
            $stmt->execute(['cid' => $scopeCompanyId]);
            $rows = []; $tCost = 0.0; $tDep = 0.0; $tImp = 0.0; $tCarry = 0.0;
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $a) {
                $rows[] = [
                    (string) $a['asset_code'], (string) $a['name'], strtoupper((string) $a['asset_class']),
                    str_replace('_', ' ', (string) $a['depreciation_method']),
                    rc_fmt((float) $a['cost']), rc_fmt((float) $a['accumulated_depreciation']),
                    rc_fmt((float) $a['accumulated_impairment']), rc_fmt((float) $a['carrying_amount']),
                    str_replace('_', ' ', (string) $a['status']),
                ];
                $tCost += (float) $a['cost']; $tDep += (float) $a['accumulated_depreciation'];
                $tImp += (float) $a['accumulated_impairment']; $tCarry += (float) $a['carrying_amount'];
            }
            return [
                'title' => 'Fixed Asset Register', 'as_at' => true,
                'subtitle' => 'Cost, accumulated depreciation/impairment and carrying amount as at ' . app_date((string) $to) . '.',
                'columns' => [
                    ['Code', 'left', ''], ['Asset', 'left', ''], ['Class', 'left', ''], ['Method', 'left', ''],
                    ['Cost (' . $sym . ')', 'right', ''], ['Accum. Dep. (' . $sym . ')', 'right', ''],
                    ['Accum. Imp. (' . $sym . ')', 'right', ''], ['Carrying (' . $sym . ')', 'right', ''], ['Status', 'left', ''],
                ],
                'rows' => $rows,
                'totals' => ['', 'Total', '', '', rc_fmt($tCost), rc_fmt($tDep), rc_fmt($tImp), rc_fmt($tCarry), ''],
            ];
        }

        case 'depreciation-schedule': {
            if (!table_exists('asset_depreciation_schedule')) {
                return ['subtitle' => 'No depreciation posted.', 'columns' => [['Info', 'left', '']], 'rows' => [], 'totals' => null];
            }
            $stmt = db()->prepare('SELECT ads.*, fa.asset_code, fa.name FROM asset_depreciation_schedule ads JOIN fixed_assets fa ON fa.id = ads.asset_id WHERE ads.company_id = :cid AND ads.period_date BETWEEN :f AND :t ORDER BY fa.asset_code, ads.period_no');
            $stmt->execute(['cid' => $scopeCompanyId, 'f' => $from, 't' => $to]);
            $rows = []; $tDep = 0.0;
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $s) {
                $rows[] = [
                    (string) $s['asset_code'], (string) $s['name'], (string) $s['period_no'], (string) $s['period_date'],
                    rc_fmt((float) $s['depreciation']), rc_fmt((float) $s['accumulated']), rc_fmt((float) $s['carrying']),
                    $s['voucher_id'] ? '#' . (int) $s['voucher_id'] : '–',
                ];
                $tDep += (float) $s['depreciation'];
            }
            return [
                'title' => 'Depreciation Schedule',
                'subtitle' => 'Depreciation posted between ' . app_date((string) $from) . ' and ' . app_date((string) $to) . '.',
                'columns' => [['Code', 'left', ''], ['Asset', 'left', ''], ['Period', 'right', ''], ['Date', 'left', ''], ['Depreciation (' . $sym . ')', 'right', ''], ['Accumulated (' . $sym . ')', 'right', ''], ['Carrying (' . $sym . ')', 'right', ''], ['Voucher', 'left', '']],
                'rows' => $rows,
                'totals' => ['', '', '', 'Total', rc_fmt($tDep), '', '', ''],
            ];
        }

        case 'asset-gl-reconciliation': {
            if (!table_exists('fixed_assets')) {
                return ['subtitle' => 'Fixed-asset module not available.', 'columns' => [['Info', 'left', '']], 'rows' => [], 'totals' => null];
            }
            // Register side: net carrying amount from the asset register.
            $reg = db()->prepare('SELECT COALESCE(SUM(carrying_amount),0) AS carry, COALESCE(SUM(cost),0) AS cost, COALESCE(SUM(accumulated_depreciation),0) AS dep, COALESCE(SUM(accumulated_impairment),0) AS imp FROM fixed_assets WHERE company_id = :cid AND status <> \'disposed\'');
            $reg->execute(['cid' => $scopeCompanyId]);
            $r = $reg->fetch(PDO::FETCH_ASSOC);
            $registerCarry = round((float) $r['carry'], 2);
            // GL side: net of mapped PPE cost ledgers less accumulated dep/impairment ledgers.
            $glNet = 0.0;
            $rows = [];
            if (table_exists('asset_ledger_mappings')) {
                $costLedgers = []; $contraLedgers = [];
                $mp = db()->prepare("SELECT purpose, ledger_id FROM asset_ledger_mappings WHERE company_id = :cid AND scope='global' AND purpose IN ('ppe_cost','rou_asset','accumulated_depreciation','accumulated_amortization','accumulated_impairment')");
                $mp->execute(['cid' => $scopeCompanyId]);
                foreach ($mp->fetchAll(PDO::FETCH_ASSOC) as $m) {
                    if (in_array($m['purpose'], ['ppe_cost', 'rou_asset'], true)) { $costLedgers[(int) $m['ledger_id']] = true; }
                    else { $contraLedgers[(int) $m['ledger_id']] = true; }
                }
                $balOf = static function (int $lid, int $cid, string $to): float {
                    $q = db()->prepare("SELECT COALESCE(SUM(CASE WHEN ve.entry_type='debit' THEN ve.amount ELSE -ve.amount END),0)
                        FROM voucher_entries ve JOIN vouchers v ON v.id = ve.voucher_id
                        WHERE ve.ledger_id = ? AND v.company_id = ? AND v.status='posted' AND (v.voucher_date IS NULL OR v.voucher_date <= ?)");
                    $q->execute([$lid, $cid, $to]);
                    return (float) $q->fetchColumn();
                };
                foreach (array_keys($costLedgers) as $lid) { $b = $balOf($lid, $scopeCompanyId, $to); $glNet += $b; }
                foreach (array_keys($contraLedgers) as $lid) { $b = $balOf($lid, $scopeCompanyId, $to); $glNet += $b; }
            }
            $glNet = round($glNet, 2);
            $diff = round($registerCarry - $glNet, 2);
            $rows[] = ['Register gross cost', rc_fmt((float) $r['cost'])];
            $rows[] = ['Register accumulated depreciation', rc_fmt(-(float) $r['dep'])];
            $rows[] = ['Register accumulated impairment', rc_fmt(-(float) $r['imp'])];
            $rows[] = ['Register net carrying amount', rc_fmt($registerCarry)];
            $rows[] = ['General-ledger net (cost − accumulated)', rc_fmt($glNet)];
            $rows[] = ['DIFFERENCE (register − GL)', rc_fmt($diff) . (abs($diff) < 0.005 ? '  ✓ reconciled' : '  ⚠ investigate')];
            return [
                'title' => 'Asset-to-GL Reconciliation', 'as_at' => true,
                'subtitle' => 'Fixed-asset register carrying amount vs the general ledger as at ' . app_date((string) $to) . '.',
                'columns' => [['Description', 'left', ''], ['Amount (' . $sym . ')', 'right', '']],
                'rows' => $rows,
                'totals' => null,
            ];
        }
    }

    return ['subtitle' => '', 'columns' => [], 'rows' => [], 'totals' => null];
}
function rc_has_group_columns(array $report): bool
{
    return array_reduce($report['columns'], static fn (bool $carry, array $col): bool => $carry || $col[2] !== '', false);
}

function rc_render_table(array $report, bool $hasGroups, string $ledgerLinkBase = ''): void
{
    $report = rc_without_blank_code($report);
    $isTrialBalance = ($report['title'] ?? '') === 'Trial Balance';
    $isProfitLoss = str_starts_with((string)($report['title'] ?? ''), 'Profit or Loss Statement');
    // Set for the screen only: a printed or exported report has nothing to press.
    $detailsUrl = (string) ($report['details_url'] ?? '');
    $columnTotal = count($report['columns']);
    $columnClass = [];
    $columnLabel = [];
    $titleCell = -1;
    foreach ($report['columns'] as $index => $column) {
        $kind = rc_column_kind($column);
        $columnClass[$index] = 'align-' . $column[1] . ' rc-col-' . $kind;
        // On a phone each line becomes a card, so the label carries its group.
        $columnLabel[$index] = trim(($column[2] ?? '') . ' ' . $column[0]);
        if ($titleCell < 0 && ($kind === 'words' || preg_match('/^(voucher|voucher no\.?|invoice|order)$/i', (string) $column[0]) === 1)) {
            $titleCell = $index;
        }
    }
    ?>
    <table class="rc-table<?= $isTrialBalance ? ' rc-trial-balance' : ($isProfitLoss ? ' rc-profit-loss' : '') ?><?= $columnTotal >= 9 ? ' is-dense' : '' ?>">
        <thead>
            <?php if ($hasGroups): ?>
                <tr>
                    <?php
                    $index = 0;
                    $columnCount = count($report['columns']);
                    while ($index < $columnCount) {
                        $group = $report['columns'][$index][2];
                        $span = 1;
                        while ($index + $span < $columnCount && $report['columns'][$index + $span][2] === $group && $group !== '') {
                            $span++;
                        }
                        if ($group === '') {
                            echo '<th rowspan="2" class="' . e($columnClass[$index]) . '">' . e($report['columns'][$index][0]) . '</th>';
                            $index++;
                        } else {
                            echo '<th colspan="' . $span . '" class="rc-group-head">' . e($group) . '</th>';
                            $index += $span;
                        }
                    }
                    ?>
                </tr>
                <tr>
                    <?php foreach ($report['columns'] as $colIndex => $col): ?>
                        <?php if ($col[2] !== ''): ?><th class="<?= e($columnClass[$colIndex]) ?>"><?= e($col[0]) ?></th><?php endif; ?>
                    <?php endforeach; ?>
                </tr>
            <?php else: ?>
                <tr>
                    <?php foreach ($report['columns'] as $colIndex => $col): ?>
                        <th class="<?= e($columnClass[$colIndex]) ?>"><?= e($col[0]) ?></th>
                    <?php endforeach; ?>
                    <?php if ($detailsUrl !== ''): ?><th class="align-right">Details</th><?php endif; ?>
                </tr>
            <?php endif; ?>
        </thead>
        <tbody>
            <?php if ($report['rows'] === []): ?>
                <tr><td colspan="<?= count($report['columns']) + ($detailsUrl !== '' ? 1 : 0) ?>"><?= e((string) ($report['empty'] ?? 'No data for the selected filters.')) ?></td></tr>
            <?php endif; ?>
            <?php foreach ($report['rows'] as $row): ?>
                <?php
                $cells = rc_row_cells($row);
                $style = rc_row_style($row);
                $meta = rc_row_meta($row);
                $classes = array_filter([
                    $style !== '' ? 'rpt-row-' . $style : '',
                    isset($meta['level']) ? 'rpt-lvl-' . (int) $meta['level'] : '',
                    !empty($meta['tone']) ? 'rpt-tone-' . $meta['tone'] : '',
                    (string) ($meta['class'] ?? ''),
                ]);
                $attrs = '';
                if (isset($meta['level'])) {
                    $attrs .= ' data-level="' . (int) $meta['level'] . '"';
                }
                if (!empty($meta['node'])) {
                    $attrs .= ' data-node="' . e((string) $meta['node']) . '"';
                }
                if (!empty($meta['parent'])) {
                    $attrs .= ' data-parent="' . e((string) $meta['parent']) . '"';
                }
                if (!empty($meta['ledger_id'])) {
                    $attrs .= ' data-ledger-id="' . (int) $meta['ledger_id'] . '"';
                }
                ?>
                <?php
                $labelCell = isset($meta['level']) ? (int) ($meta['label_cell'] ?? 0) : -1;
                $cardTitle = $labelCell >= 0 ? $labelCell : $titleCell;
                if (in_array((string) ($cells[$cardTitle] ?? ''), ['', '–'], true)) {
                    foreach ($cells as $cellIndex => $cell) {
                        if (rc_column_kind($report['columns'][$cellIndex] ?? []) === 'words' && !in_array((string) $cell, ['', '–'], true)) {
                            $cardTitle = $cellIndex;
                            break;
                        }
                    }
                }
                ?>
                <?php
                // A heading is the only thing on its line, so it gets the whole line.
                $filled = $style === 'section' ? array_filter($cells, static fn ($cell): bool => (string) $cell !== '') : [];
                if (count($filled) === 1): ?>
                    <tr class="<?= e(implode(' ', $classes)) ?>"<?= $attrs ?>><td colspan="<?= $columnTotal + ($detailsUrl !== '' ? 1 : 0) ?>"><?= e((string) reset($filled)) ?></td></tr>
                    <?php continue; ?>
                <?php endif; ?>
                <tr class="<?= e(implode(' ', $classes)) ?>"<?= $attrs ?>>
                    <?php foreach ($cells as $cellIndex => $cell): ?>
                        <td class="<?= e($columnClass[$cellIndex] ?? 'align-left') ?><?= $cellIndex === $labelCell ? ' rpt-cell-main' : '' ?><?= in_array((string) $cell, ['', '–'], true) ? ' is-blank' : '' ?>" data-label="<?= e($columnLabel[$cellIndex] ?? '') ?>"<?= $cellIndex === $cardTitle ? ' data-card-title' : '' ?>><?php if ($ledgerLinkBase !== '' && (int) ($meta['ledger_id'] ?? 0) > 0 && $cellIndex === $labelCell): ?><a class="rc-ledger-link" href="<?= e($ledgerLinkBase . (int) $meta['ledger_id']) ?>"><?= e((string) $cell) ?></a><?php else: ?><?= e((string) $cell) ?><?php endif; ?></td>
                    <?php endforeach; ?>
                    <?php if ($detailsUrl !== ''): ?><td class="align-right"><?php if (!empty($meta['details'])): ?><a class="button secondary is-compact" href="<?= e($detailsUrl . (int) $meta['details']) ?>" title="View details" aria-label="View details of <?= e((string) ($cells[(int) ($report['name_cell'] ?? 0)] ?? '')) ?>"><?= icon('eye') ?><?= empty($report['name_cell']) ? 'View details' : '' ?></a><?php endif; ?></td><?php endif; ?>
                </tr>
            <?php endforeach; ?>
            <?php if ($report['totals'] !== null): ?>
                <tr class="rc-total-row">
                    <?php foreach ($report['totals'] as $cellIndex => $cell): ?>
                        <td class="<?= e($columnClass[$cellIndex] ?? 'align-left') ?><?= in_array((string) $cell, ['', '–'], true) ? ' is-blank' : '' ?>" data-label="<?= e($columnLabel[$cellIndex] ?? '') ?>"<?= (string) $cell === 'Total' ? ' data-card-title' : '' ?>><?= e((string) $cell) ?></td>
                    <?php endforeach; ?>
                </tr>
            <?php endif; ?>
        </tbody>
    </table>
    <?php
}

/**
 * Statement letterhead per the approved report templates: company name,
 * statement title, fiscal-year / period line, branch and currency.
 */
function rc_render_letterhead(array $report, array $meta): void
{
    $title = (string) ($report['title'] ?? $meta['report_label'] ?? 'Report');
    $asAt = (bool) ($report['as_at'] ?? false);
    $dateFn = function_exists('app_date');
    $periodLine = $asAt
        ? 'As at ' . ($dateFn ? app_date((string) $meta['to']) : date('d M Y', strtotime((string) $meta['to'])))
        : ($dateFn ? app_date_range((string) $meta['from'], (string) $meta['to']) : date('d M Y', strtotime((string) $meta['from'])) . ' - ' . date('d M Y', strtotime((string) $meta['to'])));
    if (!empty($meta['fiscal_label'])) {
        $periodLine = $meta['fiscal_label'] . '  |  ' . $periodLine;
    }
    ?>
    <div class="rpt-letterhead">
        <div>
            <div class="rpt-company"><?= e(mb_strtoupper(statement_company_name((string) $meta['company_name']))) ?></div>
            <div class="rpt-title"><?= e($title) ?></div>
            <?php if (!empty($report['entity_line'])): ?>
                <div class="rpt-entity"><?= e((string) $report['entity_line']) ?></div>
            <?php endif; ?>
            <div class="rpt-period"><?= e($periodLine) ?></div>
        </div>
        <div class="rpt-meta">
            <?php if (!empty($report['org_label'])): ?>
                <span><em>Organization Type</em> : <?= e((string) $report['org_label']) ?></span>
            <?php endif; ?>
            <span><em>Branch</em> : <?= e((string) ($meta['branch'] ?? 'Head Office')) ?></span>
            <span><em>Currency</em> : <?= e((string) ($meta['currency_code'] ?? 'NPR')) ?></span>
        </div>
    </div>
    <?php
}

/** Generated-on/by strip with export actions, shown under every statement. */
/**
 * Notes to Accounts block rendered below a statement (screen and print).
 * $notes rows carry note_no + body; numbers match the statement's NOTE column.
 */
function rc_render_notes(array $notes): void
{
    if ($notes === []) {
        return;
    }
    ?>
    <div class="rpt-notes" aria-label="Notes to accounts">
        <div class="rpt-notes-title">Notes to Accounts</div>
        <?php foreach ($notes as $note): ?>
            <div class="rpt-note">
                <span class="rpt-note-no"><?= e((string) $note['note_no']) ?>.</span>
                <div class="rpt-note-body"><?= nl2br(e((string) $note['body'])) ?></div>
            </div>
        <?php endforeach; ?>
    </div>
    <?php
}

function rc_render_report_foot(array $meta): void
{
    ?>
    <div class="rpt-foot">
        <span>Generated On: <?= e(date('d M Y, h:i A')) ?></span>
        <span>Generated By: <?= e((string) ($meta['generated_by'] ?? 'System')) ?></span>
        <?php if (!empty($meta['pdf_url'])): ?>
            <span class="rpt-foot-actions">
                <a href="<?= e((string) $meta['pdf_url']) ?>" target="_blank" aria-label="Export PDF" title="Export PDF"><?= icon('documents') ?></a>
                <a href="<?= e((string) $meta['excel_url']) ?>" aria-label="Export Excel" title="Export Excel"><?= icon('analytics') ?></a>
                <a href="<?= e((string) $meta['pdf_url']) ?>" target="_blank"><?= icon('documents') ?> Print</a>
            </span>
        <?php endif; ?>
    </div>
    <?php
}

// ---------------------------------------------------------------------------
// The same statement as a workbook.
// ---------------------------------------------------------------------------
/**
 * Every report on this screen, as a formatted .xlsx instead of a bare grid.
 *
 * What went out before was CSV under an Excel label: no letterhead, no boxes,
 * no bold heading, no column widths, and — the part that actually cost people
 * time — figures written as the text "1,234.00", which Excel will not add up.
 * An accountant who wants a subtotal of eleven rows has to retype them.
 *
 * The rules are the ones a statement has always followed on paper:
 *   the LETTERHEAD says whose books, which statement, what period, before
 *     anything else, because a filed spreadsheet that cannot say what it is
 *     is not evidence of anything;
 *   the COLUMN HEADING is bold on a tint with a rule under it, and it repeats
 *     at the top of every printed page;
 *   a LEDGER LINE is plain, and indented to sit under the group it belongs to;
 *   a GROUP or MASTER line is bold, so the eye can find the structure;
 *   the TOTAL carries a double rule above it, the one line on the sheet that
 *     has to be seen without being looked for;
 *   and every FIGURE is a number underneath, formatted the way the report
 *     prints it, so the column can be summed, sorted and charted.
 *
 * @param array $report the shape rc_generate() returns
 * @param array $meta   the same meta the print view is given, plus optional
 *                      'notes' rows to reprint below the table
 * @return array{rows: array, widths: array, options: array, sheet: string}
 */
function rc_workbook(array $report, array $meta): array
{
    $report = rc_without_blank_code($report);
    require_once __DIR__ . '/export_engine.php';

    $columns = array_values((array) ($report['columns'] ?? []));
    $columnCount = max(1, count($columns));
    $lastLetter = xlsx_column_letters($columnCount - 1);

    $aligns = [];
    foreach ($columns as $index => $column) {
        $declared = (string) ($column[1] ?? 'left');
        $aligns[$index] = in_array($declared, ['right', 'center'], true) ? $declared : 'left';
    }
    for ($index = count($columns); $index < $columnCount; $index++) {
        $aligns[$index] = 'left';
    }

    $formats = rc_column_formats($report, $aligns);

    $rows = [];
    $kinds = [];
    $indents = [];
    $rowAligns = [];
    $merges = [];
    $widthSource = [];

    $push = static function (array $cells, string $kind) use (&$rows, &$kinds, $columnCount): int {
        $cells = array_slice(array_pad(array_values($cells), $columnCount, ''), 0, $columnCount);
        $rows[] = $cells;
        $index = count($rows) - 1;
        $kinds[$index] = $kind;

        return $index;
    };
    // A heading belongs over the whole statement, not over column A.
    $spread = static function (int $rowIndex) use (&$merges, $lastLetter, $columnCount): void {
        if ($columnCount > 1) {
            $merges[] = 'A' . ($rowIndex + 1) . ':' . $lastLetter . ($rowIndex + 1);
        }
    };

    // --- Letterhead --------------------------------------------------------
    $companyName = function_exists('statement_company_name')
        ? statement_company_name((string) ($meta['company_name'] ?? ''))
        : (string) ($meta['company_name'] ?? '');
    if ($companyName !== '') {
        $spread($push([mb_strtoupper($companyName)], 'company'));
    }
    $title = (string) ($report['title'] ?? $meta['report_label'] ?? 'Report');
    $spread($push([$title], 'title'));
    if ((string) ($report['entity_line'] ?? '') !== '') {
        $spread($push([(string) $report['entity_line']], 'entity'));
    }

    $asAt = (bool) ($report['as_at'] ?? false);
    $periodLine = $asAt
        ? 'As at ' . app_date((string) ($meta['to'] ?? ''))
        : app_date_range((string) ($meta['from'] ?? ''), (string) ($meta['to'] ?? ''));
    if ((string) ($meta['fiscal_label'] ?? '') !== '') {
        $periodLine = $meta['fiscal_label'] . '  |  ' . $periodLine;
    }
    $spread($push([$periodLine], 'meta'));

    $scope = [];
    if ((string) ($report['org_label'] ?? '') !== '') {
        $scope[] = 'Organization Type : ' . $report['org_label'];
    }
    $scope[] = 'Branch : ' . (string) ($meta['branch'] ?? 'Head Office');
    $scope[] = 'Currency : ' . (string) ($meta['currency_code'] ?? 'NPR');
    $spread($push([implode('   -   ', $scope)], 'meta'));
    $push([], 'blank');

    // --- Column heading ----------------------------------------------------
    $headerLabels = [];
    foreach ($columns as $index => $column) {
        $headerLabels[$index] = trim(((string) ($column[2] ?? '') !== '' ? $column[2] . ' ' : '') . (string) ($column[0] ?? ''));
    }
    $widthSource[] = $headerLabels;

    if (rc_has_group_columns($report)) {
        // Two tiers: a spanned group band over the columns it covers, and the
        // ungrouped columns merged down through both so "Code" is not printed
        // twice or, worse, left floating over an empty cell.
        $top = array_fill(0, $columnCount, '');
        $bottom = array_fill(0, $columnCount, '');
        $topAligns = [];
        $topRow = count($rows);
        $bottomRow = $topRow + 1;
        $index = 0;
        while ($index < $columnCount) {
            $group = (string) ($columns[$index][2] ?? '');
            $letter = xlsx_column_letters($index);
            if ($group === '') {
                $top[$index] = (string) ($columns[$index][0] ?? '');
                $merges[] = $letter . ($topRow + 1) . ':' . $letter . ($bottomRow + 1);
                $index++;
                continue;
            }
            $span = 1;
            while ($index + $span < $columnCount && (string) ($columns[$index + $span][2] ?? '') === $group) {
                $span++;
            }
            $top[$index] = $group;
            $topAligns[$index] = 'center';
            for ($offset = 0; $offset < $span; $offset++) {
                $bottom[$index + $offset] = (string) ($columns[$index + $offset][0] ?? '');
            }
            if ($span > 1) {
                $merges[] = $letter . ($topRow + 1) . ':' . xlsx_column_letters($index + $span - 1) . ($topRow + 1);
            }
            $index += $span;
        }
        $push($top, 'header');
        $rowAligns[$topRow] = $topAligns;
        $push($bottom, 'header');
    } else {
        $push(array_map(static fn (array $column): string => (string) ($column[0] ?? ''), $columns), 'header');
    }
    $headerRowIndex = count($rows) - 1;

    // --- The table itself --------------------------------------------------
    $hierarchical = false;
    foreach ((array) ($report['rows'] ?? []) as $reportRow) {
        $cells = rc_row_cells((array) $reportRow);
        $style = rc_row_style((array) $reportRow);
        $rowMeta = rc_row_meta((array) $reportRow);
        $widthSource[] = array_values((array) $cells);

        $kind = match ($style) {
            'total' => 'total',
            'section' => 'section',
            '' => 'body',
            default => 'bold',
        };
        $index = $push(rc_workbook_cells((array) $cells, $formats), $kind);
        // Anything but a run of plain lines is structure — a subtotal in the
        // middle of a profit and loss counts just as much as an indent does.
        if ($kind !== 'body') {
            $hierarchical = true;
        }
        if (isset($rowMeta['level'])) {
            $hierarchical = true;
            $indents[$index] = [(int) ($rowMeta['label_cell'] ?? 0), max(0, min(3, (int) $rowMeta['level']))];
        }
    }
    if ((array) ($report['rows'] ?? []) === []) {
        $push([(string) ($report['empty'] ?? 'No data for the selected filters.')], 'body');
    }

    if (($report['totals'] ?? null) !== null) {
        $widthSource[] = array_values((array) $report['totals']);
        $push(rc_workbook_cells((array) $report['totals'], $formats), 'total');
    }

    // --- Notes and provenance ---------------------------------------------
    $notes = (array) ($meta['notes'] ?? []);
    if ($notes !== []) {
        $push([], 'blank');
        $spread($push(['Notes to Accounts'], 'entity'));
        foreach ($notes as $note) {
            $spread($push([trim((string) ($note['note_no'] ?? '')) . '. ' . (string) ($note['body'] ?? '')], 'meta'));
        }
    }
    $push([], 'blank');
    $spread($push([
        'Generated On: ' . date('d M Y, h:i A')
        . '    Generated By: ' . (string) ($meta['generated_by'] ?? 'System'),
    ], 'meta'));

    // Measured from the DATA, before the letterhead goes on top: a report
    // called "Statement of Profit or Loss for the Period" would otherwise
    // stretch column A to fit its own name.
    $widths = export_column_widths($widthSource, 11, 46);
    // The label column carries the indent as well as the text.
    if ($indents !== []) {
        $first = reset($indents);
        $labelColumn = (int) $first[0];
        if (isset($widths[$labelColumn])) {
            $widths[$labelColumn] = min(52.0, $widths[$labelColumn] + 6);
        }
    }

    return [
        'rows' => $rows,
        'widths' => $widths,
        'sheet' => mb_substr($title, 0, 31),
        'options' => [
            'styled_table' => true,
            'freeze_header' => true,
            // Filter arrows on a statement are a trap: hiding one ledger line
            // leaves its group subtotal and the grand total standing, and the
            // sheet then shows a column that does not add up to its own foot.
            // A flat register has no such structure, so it keeps them.
            'auto_filter' => !$hierarchical,
            'header_row' => $headerRowIndex,
            'row_kinds' => $kinds,
            'row_indents' => $indents,
            'row_aligns' => $rowAligns,
            'column_formats' => $formats,
            'column_aligns' => $aligns,
            'merges' => $merges,
            'print' => [
                'landscape' => $columnCount >= 6,
                'repeat_rows' => $headerRowIndex + 1,
            ],
        ],
    ];
}

/**
 * What each column of a report actually holds.
 *
 * Only a right-aligned column is a candidate — the report already decided that
 * when it declared its columns — and one unparseable value in it (a "12.34%",
 * an "n/a") keeps the whole column text, because half a column of numbers and
 * half of text is worse to work with than either. The decimal places decide
 * the rest: none is a count, one or two is money, more is a weight, which is
 * how the trade keeps them.
 */
function rc_column_formats(array $report, array $aligns): array
{
    $bodies = (array) ($report['rows'] ?? []);
    if (($report['totals'] ?? null) !== null) {
        $bodies[] = ['cells' => (array) $report['totals']];
    }

    $formats = [];
    foreach ($aligns as $column => $align) {
        if ($align !== 'right') {
            $formats[$column] = 'text';
            continue;
        }
        $sawNumber = false;
        $allNumeric = true;
        $decimals = 0;
        foreach ($bodies as $row) {
            $raw = trim((string) (rc_row_cells((array) $row)[$column] ?? ''));
            if ($raw === '' || $raw === "\xe2\x80\x93" || $raw === '-') {
                continue;
            }
            if (rc_workbook_number($raw) === null) {
                $allNumeric = false;
                break;
            }
            $sawNumber = true;
            $point = strrpos($raw, '.');
            if ($point !== false) {
                $decimals = max($decimals, strlen(rtrim(substr($raw, $point + 1), ')')));
            }
        }
        if (!$allNumeric || !$sawNumber) {
            $formats[$column] = 'text';
            continue;
        }
        $formats[$column] = $decimals === 0 ? 'count' : ($decimals <= 2 ? 'money' : 'weight');
    }

    return $formats;
}

/**
 * A formatted figure back as the number it was.
 *
 * "1,234.00" is text to Excel and cannot be summed; 1234.0 with a number
 * format on the cell looks identical and can. Brackets are read as the
 * negative an accountant means by them.
 */
function rc_workbook_number(string $text): ?float
{
    $text = trim($text);
    $negative = false;
    if (preg_match('/^\((.*)\)$/', $text, $match) === 1) {
        $negative = true;
        $text = trim($match[1]);
    }
    if ($text === '' || preg_match('/^-?[\d,]+(\.\d+)?$/', $text) !== 1) {
        return null;
    }
    $value = (float) str_replace(',', '', $text);

    return $negative ? -$value : $value;
}

/** One report row with its figures converted back to numbers. */
function rc_workbook_cells(array $cells, array $formats): array
{
    $out = [];
    foreach (array_values($cells) as $column => $cell) {
        $format = (string) ($formats[$column] ?? 'text');
        if ($format === 'text') {
            $out[$column] = (string) $cell;
            continue;
        }
        $text = trim((string) $cell);
        // A dash is how the statement prints a zero, and the number format the
        // cell carries prints a zero the same way — so it is left empty rather
        // than written as a 0 that adds nothing but noise to the column.
        if ($text === '' || $text === "\xe2\x80\x93" || $text === '-') {
            $out[$column] = '';
            continue;
        }
        $number = rc_workbook_number($text);
        $out[$column] = $number ?? $text;
    }

    return $out;
}
