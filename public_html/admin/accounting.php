<?php
declare(strict_types=1);
require_once __DIR__ . '/../../app/bootstrap.php';
require_once __DIR__ . '/../../app/accounting_module_repair.php';
require_once __DIR__ . '/../../app/voucher_types.php';

require_staff_admin_or_client_books();
require_company_context();
accounting_module_repair_database();

// Handle fiscal year selection for accounting module. The requested year
// must belong to the current company — a foreign id (typo, tampered URL,
// stale bookmark) must never pollute the session context.
if (!empty($_GET['fiscal_year_id'])) {
    $requestedFy = fiscal_year_by_id((int) $_GET['fiscal_year_id']);
    if ($requestedFy && (int) $requestedFy['company_id'] === current_company_id() && (int) ($requestedFy['is_active'] ?? 0) === 1) {
        set_context(current_company_id(), (int) $requestedFy['id']);
    }
}

$pageTitle = 'Vouchers';
$pageSubtitle = 'Post balanced voucher entries, manage approvals, fiscal years, and period locks.';
$company = current_company();
$fiscalYear = current_fiscal_year();
$currentAdmin = current_user();
$companyId = (int) ($company['id'] ?? 0);
$fiscalYearId = (int) ($fiscalYear['id'] ?? 0);
$userId = (int) ($currentAdmin['id'] ?? 0);
$hasVoucherApprovals = column_exists('vouchers', 'approval_state');
$lockedThrough = period_locked_through($companyId, $fiscalYearId);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $postAction = (string) ($_POST['action'] ?? '');

    if ($postAction === 'save_period_lock' && user_can('admin')) {
        require_permission('accounting', 'edit');

        $lockedThroughInput = trim((string) ($_POST['locked_through'] ?? ''));
        if ($companyId <= 0 || $fiscalYearId <= 0 || $lockedThroughInput === '' || !table_exists('fiscal_period_locks')) {
            flash('error', 'Select a valid fiscal period lock date.');
            redirect('admin/accounting.php');
        }

        db()->prepare('
            INSERT INTO fiscal_period_locks (company_id, fiscal_year_id, locked_through, locked_by)
            VALUES (:company_id, :fiscal_year_id, :locked_through, :locked_by)
            ON DUPLICATE KEY UPDATE locked_through = VALUES(locked_through), locked_by = VALUES(locked_by)
        ')->execute([
            'company_id' => $companyId,
            'fiscal_year_id' => $fiscalYearId,
            'locked_through' => $lockedThroughInput,
            'locked_by' => $userId,
        ]);

        log_activity('fiscal_period_lock', $fiscalYearId, 'updated', 'Accounting period locked through ' . $lockedThroughInput . '.', $userId);
        flash('success', 'Fiscal period lock saved.');
        redirect('admin/accounting.php');
    }

    if (in_array($postAction, ['approve_voucher', 'reject_voucher'], true) && $hasVoucherApprovals) {
        // Working down the waiting list, the next one should be on screen.
        $approvalReturn = 'admin/accounting.php' . (($_POST['return_to'] ?? '') === 'unapproved' ? '?vstatus=unapproved' : '');
        if (!user_can('approve')) {
            flash('error', 'You do not have approval permission.');
            redirect('admin/accounting.php');
        }
        if (staff_accountant_forces_approval()) {
            flash('error', 'Vouchers in client books are approved by the client or the firm admin, not by staff.');
            redirect('admin/accounting.php');
        }

        require_permission('accounting', 'approve');

        $voucherId = (int) ($_POST['voucher_id'] ?? 0);
        $rejectionReason = trim((string) ($_POST['rejection_reason'] ?? ''));
        $voucherStmt = db()->prepare("SELECT * FROM vouchers WHERE id = :id AND company_id = :company_id AND fiscal_year_id = :fiscal_year_id LIMIT 1");
        $voucherStmt->execute(['id' => $voucherId, 'company_id' => $companyId, 'fiscal_year_id' => $fiscalYearId]);
        $voucher = $voucherStmt->fetch();
        if ($voucher && ($blocker = voucher_type_blocker((string) $voucher['voucher_type'])) !== null) {
            flash('error', $blocker);
            redirect($approvalReturn);
        }
        if (!$voucher || (string) $voucher['status'] !== 'draft' || !in_array((string) ($voucher['approval_state'] ?? ''), ['pending_approval', 'draft'], true)) {
            flash('error', 'This voucher has already been approved or rejected.');
            redirect($approvalReturn);
        }
        // Saved but never submitted: a module's own prepared entry stays with
        // that module, which numbers it and keeps its register in step.
        if ((string) $voucher['approval_state'] === 'draft' && ($blocker = voucher_mutation_blocker($voucher)) !== null) {
            flash('error', match ((string) ($voucher['source_type'] ?? '')) {
                'inventory_movement' => 'The Inventory module prepared this voucher. Post it from the Inventory page.',
                'fixed_asset_acquisition' => 'The Fixed Assets module prepared this voucher. Post it from the asset page.',
                default => $blocker,
            });
            redirect($approvalReturn);
        }
        if ($postAction === 'reject_voucher' && $rejectionReason === '') {
            flash('error', 'Rejection reason is required.');
            redirect($approvalReturn);
        }

        if ($postAction === 'approve_voucher') {
            if (($blocker = client_mirror_admin_approval_blocker($voucher)) !== null) {
                flash('error',$blocker);
                redirect($approvalReturn);
            }
        try {
            voucher_billing_approve($voucherId,$companyId,$userId,true);
        } catch (Throwable $exception) {
            flash('error',$exception instanceof PDOException ? 'Posting failed; no changes saved.' : $exception->getMessage());
            redirect($approvalReturn);
        }
            security_event('voucher_approved', 'success', 'Voucher #' . $voucherId . ' approved.', $companyId, $userId);
            log_activity('voucher', $voucherId, 'approved', 'Voucher approved and posted.', $userId);
            flash('success', 'Voucher ' . $voucher['voucher_no'] . ' approved and posted.');
        } else {
            db()->prepare("UPDATE vouchers SET approval_state = 'rejected', status = 'cancelled', approved_by = :approved_by, approved_at = NOW(), rejection_reason = :rejection_reason WHERE id = :id AND company_id = :company_id AND status = 'draft'")
                ->execute(['approved_by' => $userId, 'rejection_reason' => $rejectionReason, 'id' => $voucherId, 'company_id' => $companyId]);
            security_event('voucher_rejected', 'success', 'Voucher #' . $voucherId . ' rejected.', $companyId, $userId);
            log_activity('voucher', $voucherId, 'rejected', 'Voucher rejected: ' . $rejectionReason, $userId);
            // Red on purpose: something was taken out, not put in.
            flash('error', 'Voucher ' . $voucher['voucher_no'] . ' rejected. Reason: ' . $rejectionReason);
        }
        // The goods follow the decision. A sale approved now moves its stock
        // for the first time; one rejected gives back the stock it was holding.
        $decidedStmt = db()->prepare('SELECT * FROM vouchers WHERE id = :id AND company_id = :company_id LIMIT 1');
        $decidedStmt->execute(['id' => $voucherId, 'company_id' => $companyId]);
        $decidedVoucher = $decidedStmt->fetch();
        if ($decidedVoucher && $postAction !== 'approve_voucher') {
            $stockNotes = voucher_stock_sync($companyId, (int) $decidedVoucher['fiscal_year_id'], $decidedVoucher, $userId);
            if ($stockNotes !== []) {
                flash('info', implode(' ', $stockNotes));
            }
        }
        redirect($approvalReturn);
    }

    if ($postAction === 'delete_voucher') {
        if (!user_can('delete')) {
            flash('error', 'You do not have permission to delete vouchers. Ask an administrator to grant the Delete capability.');
            redirect('admin/accounting.php');
        }
        if (staff_accountant_forces_approval()) {
            flash('error', 'Vouchers in client books can be deleted only by the firm admin.');
            redirect('admin/accounting.php');
        }
        require_permission('accounting', 'edit');

        $result = delete_voucher_with_entries((int) ($_POST['voucher_id'] ?? 0), $companyId, $userId);
        flash('error', $result['ok'] ? 'Voucher ' . $result['voucher_no'] . ' deleted permanently.' : $result['error']);
        redirect('admin/accounting.php');
    }

    if ($postAction === 'force_delete_voucher') {
        // Admin-only override for module-posted / bank-reconciled vouchers the
        // normal delete refuses. Rolls the owning register back in the same
        // transaction and demands a written reason; fully security-logged.
        if ((string) ($currentAdmin["role"] ?? "") !== "admin") {
            flash('error', 'Only an admin can force-delete a voucher.');
            redirect('admin/accounting.php');
        }
        require_permission('accounting', 'edit');
        $result = force_delete_voucher((int) ($_POST['voucher_id'] ?? 0), $companyId, (string) ($_POST['force_reason'] ?? ''), $userId);
        flash('error', $result['ok']
            ? 'Voucher ' . $result['voucher_no'] . ' force-deleted.' . ($result['summary'] !== '' ? ' ' . ucfirst($result['summary']) . '.' : '')
            : (string) $result['error']);
        redirect('admin/accounting.php');
    }

    if ($postAction === 'create_voucher') {
        require_permission('accounting', 'create');
        flash('error', 'This old form is no longer supported. Open a new voucher and review the entry.');
        redirect('admin/voucher-form.php');
    }
}

$vouchers = [];
$partyCount = 0;
// Filter-state defaults so the render never sees undefined variables when the
// data guard below cannot run (missing company context or tables).
$vFrom = '';
$vTo = '';
$vDateOk = static fn (string $value): bool => $value !== '' && DateTimeImmutable::createFromFormat('Y-m-d', $value) !== false;
$vType = '';
$vStatus = '';
$vSearch = '';
$voucherTypeOptions = [];
$fyTotals = ['dr' => 0, 'cr' => 0];
$registerPerPage = 100;
$registerPage = 1;
$registerPages = 1;
$registerRows = 0;
$postedTotals = ['n' => 0, 'amount' => 0];
$unapprovedByYear = [];

if ($company && table_exists('ledgers')) {
    if (table_exists('accounting_parties')) {
        $partyStmt = db()->prepare("SELECT COUNT(*) FROM accounting_parties WHERE company_id = :company_id AND status = 'active'");
        $partyStmt->execute(['company_id' => (int) $company['id']]);
        $partyCount = (int) $partyStmt->fetchColumn();
    }

    // Voucher register filters: date range, type, status, and free text over
    // voucher no / reference / narration / party. Ledger balances and the
    // day book moved to their own pages (ledgers.php, day-book.php).
    $vFrom = trim((string) ($_GET['from'] ?? ''));
    $vTo = trim((string) ($_GET['to'] ?? ''));
    $vDateOk = static fn (string $value): bool => $value !== '' && DateTimeImmutable::createFromFormat('Y-m-d', $value) !== false;
    $vType = (string) ($_GET['vtype'] ?? '');
    $vStatus = (string) ($_GET['vstatus'] ?? '');
    if (in_array($vStatus, ['waiting', 'draft'], true)) {
        $vStatus = 'unapproved'; // Links and bookmarks from when these were two choices.
    }
    if (!in_array($vStatus, ['posted', 'unapproved', 'cancelled', ''], true)) {
        $vStatus = '';
    }
    $vSearch = trim((string) ($_GET['q'] ?? ''));

    $voucherFrom = '
        FROM vouchers v
        LEFT JOIN accounting_parties p ON p.id = v.party_id
        WHERE v.company_id = :company_id AND v.fiscal_year_id = :fiscal_year_id
    ';
    $voucherParams = [
        'company_id' => (int) $company['id'],
        'fiscal_year_id' => (int) ($fiscalYear['id'] ?? 0),
    ];
    if ($vDateOk($vFrom)) {
        $voucherFrom .= ' AND COALESCE(v.voucher_date, DATE(v.posted_at)) >= :from_date';
        $voucherParams['from_date'] = $vFrom;
    }
    if ($vDateOk($vTo)) {
        $voucherFrom .= ' AND COALESCE(v.voucher_date, DATE(v.posted_at)) <= :to_date';
        $voucherParams['to_date'] = $vTo;
    }
    if ($vType !== '') {
        $voucherFrom .= ' AND v.voucher_type = :vtype';
        $voucherParams['vtype'] = $vType;
    }
    if ($vStatus !== '') {
        $voucherFrom .= ' AND v.status = :vstatus';
        $voucherParams['vstatus'] = $vStatus === 'unapproved' ? 'draft' : $vStatus;
    }
    if ($vSearch !== '') {
        $voucherFrom .= ' AND (v.voucher_no LIKE :q1 OR v.reference_no LIKE :q2 OR v.narration LIKE :q3 OR p.name LIKE :q4)';
        $vLike = '%' . $vSearch . '%';
        $voucherParams += ['q1' => $vLike, 'q2' => $vLike, 'q3' => $vLike, 'q4' => $vLike];
    }
    // Every voucher is reachable, a page at a time. The register used to stop
    // at the newest 200 without a word, so older entries -- the ones waiting
    // for approval among them -- looked as if they had been lost.
    $countStmt = db()->prepare('SELECT COUNT(*)' . $voucherFrom);
    $countStmt->execute($voucherParams);
    $registerRows = (int) $countStmt->fetchColumn();
    $registerPages = max(1, (int) ceil($registerRows / $registerPerPage));
    $registerPage = min($registerPages, max(1, (int) ($_GET['page'] ?? 1)));
    $voucherStmt = db()->prepare('SELECT v.*, p.code AS party_code, p.name AS party_name' . $voucherFrom
        . ' ORDER BY COALESCE(v.voucher_date, DATE(v.posted_at)) DESC, v.id DESC LIMIT ' . $registerPerPage
        . ' OFFSET ' . (($registerPage - 1) * $registerPerPage));
    $voucherStmt->execute($voucherParams);
    $vouchers = $voucherStmt->fetchAll();

    // Every row asks voucher_mutation_blocker() whether Edit and Delete may be
    // offered, and that used to cost five counts PER ROW -- a hundred and
    // thirty round trips for a page of twenty-six. Asked for the whole list at
    // once it is five, and the blocker reads the answers where this leaves
    // them. Forgetting this line makes the page slower, never wrong.
    voucher_prime_mutation_checks(array_map(static fn (array $row): int => (int) $row['id'], $vouchers));

    $voucherTypeStmt = db()->prepare('SELECT DISTINCT voucher_type FROM vouchers WHERE company_id = :cid ORDER BY voucher_type ASC');
    $voucherTypeStmt->execute(['cid' => (int) $company['id']]);
    $voucherTypeOptions = $voucherTypeStmt->fetchAll(PDO::FETCH_COLUMN);

    // FY debit/credit totals for the KPI cards (posted entries only).
    $totalsStmt = db()->prepare("
        SELECT COALESCE(SUM(CASE WHEN ve.entry_type = 'debit' THEN ve.amount ELSE 0 END), 0) AS dr,
               COALESCE(SUM(CASE WHEN ve.entry_type = 'credit' THEN ve.amount ELSE 0 END), 0) AS cr
        FROM voucher_entries ve
        INNER JOIN vouchers v ON v.id = ve.voucher_id
        WHERE v.company_id = :company_id AND v.fiscal_year_id = :fiscal_year_id AND v.status = 'posted'
    ");
    $totalsStmt->execute([
        'company_id' => (int) $company['id'],
        'fiscal_year_id' => (int) ($fiscalYear['id'] ?? 0),
    ]);
    $fyTotals = $totalsStmt->fetch() ?: ['dr' => 0, 'cr' => 0];

    $postedStmt = db()->prepare("SELECT COUNT(*) AS n, COALESCE(SUM(total_amount), 0) AS amount FROM vouchers
        WHERE company_id = :company_id AND fiscal_year_id = :fiscal_year_id AND status = 'posted'");
    $postedStmt->execute(['company_id' => (int) $company['id'], 'fiscal_year_id' => (int) ($fiscalYear['id'] ?? 0)]);
    $postedTotals = $postedStmt->fetch() ?: $postedTotals;

    if ($hasVoucherApprovals) {
        // Every year, because an entry dated in another one is not in this list.
        $unapprovedStmt = db()->prepare("SELECT v.fiscal_year_id, fy.label, COUNT(*) AS n, COALESCE(SUM(v.total_amount), 0) AS amount
            FROM vouchers v LEFT JOIN fiscal_years fy ON fy.id = v.fiscal_year_id
            WHERE v.company_id = :company_id AND v.status = 'draft'
            GROUP BY v.fiscal_year_id, fy.label ORDER BY v.fiscal_year_id = :current_year DESC, fy.label DESC");
        $unapprovedStmt->execute(['company_id' => (int) $company['id'], 'current_year' => (int) ($fiscalYear['id'] ?? 0)]);
        $unapprovedByYear = $unapprovedStmt->fetchAll();
    }
}

$registerUrl = static function (int $page) use ($vFrom, $vTo, $vType, $vStatus, $vSearch): string {
    return url('admin/accounting.php?' . http_build_query(array_filter([
        'from' => $vFrom, 'to' => $vTo, 'vtype' => $vType, 'vstatus' => $vStatus, 'q' => $vSearch, 'page' => $page > 1 ? $page : null,
    ], static fn ($value): bool => $value !== null && $value !== '')));
};
$ledgerDebitTotal = (float) ($fyTotals['dr'] ?? 0);
$ledgerCreditTotal = (float) ($fyTotals['cr'] ?? 0);
$fiscalYears = table_exists('fiscal_years') ? fiscal_years_for_company((int) $company['id']) : [];
$bodyClass = 'admin-layout accounting-module-page';
ob_start(); ?>
    <?php $entryWorkflow=company_business_workflow(company_business_type($companyId)); ?>
    <?php if (page_open('admin/voucher-form.php?type=sales')): ?><a class="button secondary" href="<?= e(url('admin/voucher-form.php?type=sales')) ?>"><?= e($entryWorkflow['sales_label']) ?></a><?php endif; ?>
    <?php if (page_open('admin/voucher-form.php?type=purchase')): ?><a class="button secondary" href="<?= e(url('admin/voucher-form.php?type=purchase')) ?>"><?= e($entryWorkflow['purchase_label']) ?></a><?php endif; ?>
    <?php if (company_business_type($companyId)==='jewellery'): ?>
    <?php if (page_open('admin/voucher-form.php?type=purchase')): ?><a class="button secondary" href="<?= e(url('admin/voucher-form.php?type=purchase&entry=expense')) ?>">Expense purchase</a><?php endif; ?>
    <?php endif; ?>
    <a class="button" href="<?= e(url('admin/voucher-form.php')) ?>">＋ New Voucher</a>
<?php $pageHeadActions = ob_get_clean();
include __DIR__ . '/../../app/views/partials/admin_header.php';
?>
<?php // The fiscal-year switcher lives in the topbar — no duplicate card here. ?>
<nav class="mbw-tabbar" aria-label="Voucher workspace">
    <a class="mbw-tab is-active" href="<?= e(url('admin/accounting.php')) ?>"><?= icon('journal') ?>Voucher Register</a>
    <a class="mbw-tab" href="<?= e(url('admin/voucher-import.php')) ?>"><?= icon('upload') ?>Import from Excel</a>
    <a class="mbw-tab" href="<?= e(url('admin/ledgers.php')) ?>"><?= icon('contracts') ?>Ledgers</a>
</nav>

<section class="mbw-kpi-grid">
    <article class="mbw-kpi"><div><span class="mbw-kpi-label">Posted vouchers</span><div class="mbw-kpi-value"><?= e(number_format((int) $postedTotals['n'])) ?></div><span class="mbw-kpi-delta"><span class="mbw-kpi-vs"><?= e(money_text((float) $postedTotals['amount'])) ?> total</span></span></div><span class="mbw-chip tone-blue"><?= icon('journal') ?></span></article>
    <article class="mbw-kpi"><div><span class="mbw-kpi-label">Total debits</span><div class="mbw-kpi-value"><?= e(money_text((float) $ledgerDebitTotal)) ?></div><span class="mbw-kpi-delta"><span class="mbw-kpi-vs">Selected fiscal year</span></span></div><span class="mbw-chip tone-green"><?= icon('trend-up') ?></span></article>
    <article class="mbw-kpi"><div><span class="mbw-kpi-label">Total credits</span><div class="mbw-kpi-value"><?= e(money_text((float) $ledgerCreditTotal)) ?></div><span class="mbw-kpi-delta"><span class="mbw-kpi-vs">Selected fiscal year</span></span></div><span class="mbw-chip tone-red"><?= icon('trend-down') ?></span></article>
    <a class="mbw-kpi" href="<?= e(url('admin/accounting-parties.php')) ?>"><div><span class="mbw-kpi-label">Active parties</span><div class="mbw-kpi-value"><?= e((string) $partyCount) ?></div><span class="mbw-kpi-delta"><span class="mbw-kpi-vs">Available for voucher posting</span></span></div><span class="mbw-chip tone-purple"><?= icon('users') ?></span></a>
</section>

<?php if ($lockedThrough !== null): ?>
    <div class="alert alert-info">Accounting entries dated on or before <?= e($lockedThrough) ?> are locked for this fiscal year.</div>
<?php endif; ?>

<?php foreach ($unapprovedByYear as $waiting): ?>
    <?php $waitingHere = (int) $waiting['fiscal_year_id'] === $fiscalYearId; ?>
    <?php if ($waitingHere && $vStatus === 'unapproved') { continue; } ?>
    <div class="alert warning">
        <strong><?= (int) $waiting['n'] ?> <?= (int) $waiting['n'] === 1 ? 'voucher is' : 'vouchers are' ?> unapproved<?= $waitingHere ? '' : ' in ' . e((string) ($waiting['label'] ?? 'another year')) ?></strong>
        (<?= e(money_text((float) $waiting['amount'])) ?>). Reports leave them out until they are approved.
        <a href="<?= e(url('admin/accounting.php?vstatus=unapproved' . ($waitingHere ? '' : '&fiscal_year_id=' . (int) $waiting['fiscal_year_id']))) ?>">Show them</a>
    </div>
<?php endforeach; ?>

<?php // Shareholding rules are listed under Settings > Shareholding & Consolidation. ?>

<section class="mbw-card" aria-label="Voucher register">
    <form method="get" action="<?= e(url('admin/accounting.php')) ?>" class="voucher-register-filters" style="display:flex;align-items:center;flex-wrap:wrap;gap:10px;margin-bottom:16px">
        <?php if (!empty($_GET['fiscal_year_id'])): ?><input type="hidden" name="fiscal_year_id" value="<?= (int) $_GET['fiscal_year_id'] ?>"><?php endif; ?>
        <label><span>From date</span><input type="date" name="from" value="<?= e($vDateOk($vFrom) ? $vFrom : '') ?>" class="field-compact" aria-label="From date"></label>
        <label><span>To date</span><input type="date" name="to" value="<?= e($vDateOk($vTo) ? $vTo : '') ?>" class="field-compact" aria-label="To date"></label>
        <label><span>Voucher type</span><select name="vtype" class="field-compact" aria-label="Voucher type">
            <option value="">All types</option>
            <?php foreach ($voucherTypeOptions as $voucherTypeOption): ?>
                <option value="<?= e($voucherTypeOption) ?>" <?= $vType === $voucherTypeOption ? 'selected' : '' ?>><?= e(voucher_type_label((string) $voucherTypeOption)) ?></option>
            <?php endforeach; ?>
        </select></label>
        <label><span>Status</span><select name="vstatus" class="field-compact" aria-label="Status">
            <option value="">All statuses</option>
            <option value="posted" <?= $vStatus === 'posted' ? 'selected' : '' ?>>Posted</option>
            <option value="unapproved" <?= $vStatus === 'unapproved' ? 'selected' : '' ?>>Unapproved</option>
            <option value="cancelled" <?= $vStatus === 'cancelled' ? 'selected' : '' ?>>Cancelled</option>
        </select></label>
        <label class="voucher-search-label"><span>Search vouchers</span><input type="search" name="q" value="<?= e($vSearch) ?>" class="field-compact voucher-register-search" aria-label="Search vouchers" placeholder="Search vouchers…"></label>
        <button type="submit" class="button secondary"><?= icon('filter') ?>Apply</button>
        <?php if ($vSearch !== '' || $vType !== '' || $vStatus !== '' || $vDateOk($vFrom) || $vDateOk($vTo)): ?><a class="button secondary" href="<?= e(url('admin/accounting.php')) ?>">Clear</a><?php endif; ?>
    </form>
    <div style="overflow-x:auto">
    <table>
        <thead>
            <tr><th>Date (<?= e(strtoupper(date_mode())) ?>)</th><th>Voucher No</th><th>Type</th><th>Reference</th><th class="is-numeric">Total</th><th>Status</th><?php if ($hasVoucherApprovals): ?><th>Approval</th><?php endif; ?><th>Actions</th></tr>
        </thead>
        <tbody>
            <?php if ($vouchers === []): ?>
                <tr><td colspan="<?= $hasVoucherApprovals ? '8' : '7' ?>"><?= $vStatus === 'unapproved' ? 'Nothing is unapproved in this fiscal year.' : 'No vouchers match.' ?></td></tr>
            <?php endif; ?>
            <?php $canEditVouchers = user_can('edit') && user_can_do('accounting', 'edit'); ?>
            <?php $canDeleteVouchers = user_can('delete') && user_can_do('accounting', 'edit') && !staff_accountant_forces_approval(); ?>
            <?php $canApproveVouchers = user_can('approve') && user_can_do('accounting', 'approve'); ?>
            <?php $draftModulePages = ['inventory_movement' => ['Inventory', 'admin/accounting-inventory.php'], 'fixed_asset_acquisition' => ['Fixed Assets', 'admin/fixed-assets.php']]; ?>
            <?php foreach ($vouchers as $voucher): ?>
                <?php $rowTypeOpen = voucher_type_open((string) $voucher['voucher_type']); ?>
                <tr>
                    <td><?= e(app_date_short((string) (($voucher['voucher_date'] ?? '') ?: substr((string) ($voucher['posted_at'] ?? ''), 0, 10)))) ?></td>
                    <td><a href="<?= e(url('admin/voucher-view.php?id=' . (int) $voucher['id'])) ?>" data-voucher-preview><?= e($voucher['voucher_no']) ?></a></td>
                    <td><?php $vRowType = voucher_type_spec((string) $voucher['voucher_type']); ?><span class="mbw-pill tone-<?= e((string) $vRowType['tone']) ?>"><?= e((string) $vRowType['short']) ?></span></td>
                    <td><?= e($voucher['reference_no'] ?? '') ?></td>
                    <td class="is-numeric"><?= e(money_text((float) $voucher['total_amount'])) ?></td>
                    <td><?php
                        [$statusLabel, $statusTone] = voucher_status_label((string) $voucher['status']);
                    ?><span class="mbw-pill tone-<?= e($statusTone) ?>"><?= e($statusLabel) ?></span></td>

                    <?php if ($hasVoucherApprovals): ?>
                        <td class="voucher-approval-cell">
                            <?php
                                $approvalState = (string) ($voucher['approval_state'] ?? 'approved');
                                $isUnapproved = (string) $voucher['status'] === 'draft';
                                $draftModule = $draftModulePages[(string) ($voucher['source_type'] ?? '')] ?? null;
                                $draftBlocker = $rowTypeOpen && $isUnapproved && $approvalState === 'draft' ? voucher_mutation_blocker($voucher) : null;
                            ?>
                            <?php if (!$isUnapproved): ?>
                                <?php if ($approvalState === 'rejected'): ?>
                                    <span class="voucher-decision is-rejected"><?= icon('close') ?>Rejected</span>
                                <?php elseif ((string) $voucher['status'] === 'posted'): ?>
                                    <span class="voucher-decision is-approved"><?= icon('check') ?>Approved</span>
                                <?php endif; ?>
                            <?php elseif ($draftBlocker !== null): ?>
                                <?php if ($draftModule !== null): ?>
                                    <a href="<?= e(url($draftModule[1])) ?>" title="<?= e($draftBlocker) ?>">Approve in <?= e($draftModule[0]) ?></a>
                                <?php else: ?>
                                    <small class="muted"><?= e($draftBlocker) ?></small>
                                <?php endif; ?>
                            <?php elseif (!$canApproveVouchers || !$rowTypeOpen): ?>
                                <small class="muted">Waiting for an approver</small>
                            <?php else: ?>
                                <form method="post" class="inline-action-form">
                                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                    <input type="hidden" name="action" value="approve_voucher">
                                    <?php if ($vStatus === 'unapproved'): ?><input type="hidden" name="return_to" value="unapproved"><?php endif; ?>
                                    <input type="hidden" name="voucher_id" value="<?= e((int) $voucher['id']) ?>">
                                    <button type="submit" class="button success" aria-label="Approve <?= e($voucher['voucher_no']) ?>"><?= icon('check') ?>Approve</button>
                                </form>
                                <details class="voucher-reject">
                                    <summary class="button danger" aria-label="Reject <?= e($voucher['voucher_no']) ?>"><?= icon('close') ?>Reject</summary>
                                    <form method="post" class="voucher-reject-form">
                                        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                        <input type="hidden" name="action" value="reject_voucher">
                                        <?php if ($vStatus === 'unapproved'): ?><input type="hidden" name="return_to" value="unapproved"><?php endif; ?>
                                        <input type="hidden" name="voucher_id" value="<?= e((int) $voucher['id']) ?>">
                                        <label>Reason<input type="text" name="rejection_reason" required></label>
                                        <button type="submit" class="button danger"><?= icon('close') ?>Reject voucher</button>
                                    </form>
                                </details>
                            <?php endif; ?>
                            <?php if (!$isUnapproved && !empty($voucher['rejection_reason'])): ?>
                                <br><small class="muted"><?= e($voucher['rejection_reason']) ?></small>
                            <?php endif; ?>
                        </td>
                    <?php endif; ?>
                    <td class="voucher-actions-cell">
                        <?php $canForceDeleteVoucher = ($currentAdmin['role'] ?? '') === 'admin' && voucher_mutation_blocker($voucher) !== null; ?>
                        <?php if ($rowTypeOpen && ($canEditVouchers || $canDeleteVouchers || $canForceDeleteVoucher)): ?>
                        <button type="button" class="button secondary voucher-actions-toggle" popovertarget="voucher-actions-<?= (int) $voucher['id'] ?>" aria-label="Actions for <?= e($voucher['voucher_no']) ?>">Actions <span aria-hidden="true">⌄</span></button>
                        <div id="voucher-actions-<?= (int) $voucher['id'] ?>" class="voucher-action-menu" popover="auto" role="group" aria-label="Actions for <?= e($voucher['voucher_no']) ?>">
                        <?php if ($canEditVouchers): ?>
                            <a class="voucher-action-item" href="<?= e(url('admin/voucher-form.php?edit=' . (int) $voucher['id'])) ?>">Edit voucher</a>
                        <?php endif; ?>
                        <?php if ($canDeleteVouchers): ?>
                            <form method="post" class="voucher-action-form" data-confirm="Permanently delete voucher <?= e($voucher['voucher_no']) ?>? Its ledger entries are removed from the books and this cannot be undone.">
                                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                <input type="hidden" name="action" value="delete_voucher">
                                <input type="hidden" name="voucher_id" value="<?= (int) $voucher['id'] ?>">
                                <button type="submit" class="voucher-action-item is-danger">Delete voucher</button>
                            </form>
                        <?php endif; ?>
                        <?php if ($canForceDeleteVoucher): ?>
                            <details class="vr-force">
                                <summary class="voucher-action-item is-danger">Advanced: force delete…</summary>
                                <form method="post" class="voucher-force-form"
                                      data-confirm="FORCE delete <?= e($voucher['voucher_no']) ?>? This overrides the module lock: the owning register is rolled back / unlinked, reconciled entries are un-reconciled, and the action is security-logged. It cannot be undone.">
                                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                    <input type="hidden" name="action" value="force_delete_voucher">
                                    <input type="hidden" name="voucher_id" value="<?= (int) $voucher['id'] ?>">
                                    <strong style="font-size:12px">Force delete <?= e($voucher['voucher_no']) ?></strong>
                                    <small style="color:var(--mbw-muted);font-weight:400"><?= e((string) ($voucher['source_type'] ?? 'manual')) ?> — the module register is rolled back with it. Locked periods / closed years still refuse.</small>
                                    <label style="display:grid;gap:3px;font-size:12px;font-weight:600">Reason (required, min 10 chars)
                                        <input type="text" name="force_reason" minlength="10" required placeholder="e.g. duplicate auto-post, corrected outside">
                                    </label>
                                    <button type="submit" class="button danger">Force delete voucher</button>
                                </form>
                            </details>
                        <?php endif; ?>
                        </div>
                        <?php else: ?><span class="muted">–</span><?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <?php if ($registerRows > 0): ?>
    <nav class="ssr-pagination" aria-label="Voucher pages" style="margin-top:14px">
        <div class="ssr-pagination-summary">
            <strong><?= number_format(($registerPage - 1) * $registerPerPage + 1) ?>&ndash;<?= number_format(min($registerRows, $registerPage * $registerPerPage)) ?></strong> of <strong><?= number_format($registerRows) ?></strong> vouchers
        </div>
        <?php if ($registerPages > 1): ?>
            <div class="ssr-pagination-pages">
                <?php if ($registerPage > 1): ?><a href="<?= e($registerUrl($registerPage - 1)) ?>">&lsaquo; Previous</a><?php endif; ?>
                <?php for ($p = 1; $p <= $registerPages; $p++): ?>
                    <?php if ($p === 1 || $p === $registerPages || abs($p - $registerPage) <= 2): ?>
                        <a class="<?= $p === $registerPage ? 'is-active' : '' ?>" href="<?= e($registerUrl($p)) ?>" <?= $p === $registerPage ? 'aria-current="page"' : '' ?>><?= $p ?></a>
                    <?php elseif (abs($p - $registerPage) === 3): ?><span class="ssr-pagination-gap">&hellip;</span><?php endif; ?>
                <?php endfor; ?>
                <?php if ($registerPage < $registerPages): ?><a href="<?= e($registerUrl($registerPage + 1)) ?>">Next &rsaquo;</a><?php endif; ?>
            </div>
        <?php endif; ?>
    </nav>
    <?php endif; ?>
</section>

<script>
document.querySelectorAll('.voucher-action-menu').forEach(function (menu) {
    var trigger = document.querySelector('[popovertarget="' + menu.id + '"]');
    function position() {
        if (!menu.matches(':popover-open')) { return; }
        var rect = trigger.getBoundingClientRect();
        menu.style.left = Math.max(8, Math.min(rect.right - menu.offsetWidth, window.innerWidth - menu.offsetWidth - 8)) + 'px';
        menu.style.top = Math.max(8, Math.min(rect.bottom + 6, window.innerHeight - menu.offsetHeight - 8)) + 'px';
    }
    menu.addEventListener('toggle', position);
    new ResizeObserver(position).observe(menu);
    window.addEventListener('resize', position);
    document.addEventListener('scroll', function (event) {
        if (!menu.contains(event.target)) { position(); }
    }, true);
});
</script>
<?php include __DIR__ . '/../../app/views/vouchers/preview_dialog.php'; ?>
<?php include __DIR__ . '/../../app/views/partials/admin_footer.php'; ?>
