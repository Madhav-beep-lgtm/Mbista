<?php
declare(strict_types=1);

/**
 * Finished work and what was billed for it, and proforma invoices. A proforma
 * is a request for payment on paper: it is kept in its own table and never
 * touches the books. The tax invoice is made by a Sales voucher.
 */

function work_proforma_ensure_schema(): void
{
    if (!table_exists('client_profiles')) {
        return;
    }
    db()->exec("CREATE TABLE IF NOT EXISTS `work_proformas` (
        `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
        `company_id` INT UNSIGNED NOT NULL,
        `client_id` INT UNSIGNED NOT NULL,
        `proforma_no` VARCHAR(40) NOT NULL,
        `issued_on` DATE NOT NULL,
        `due_on` DATE DEFAULT NULL,
        `lines` TEXT NOT NULL,
        `taxable` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
        `vat_rate` DECIMAL(5,2) NOT NULL DEFAULT 0.00,
        `vat_amount` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
        `total` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
        `notes` TEXT DEFAULT NULL,
        `status` VARCHAR(10) NOT NULL DEFAULT 'issued',
        `created_by` INT UNSIGNED DEFAULT NULL,
        `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`),
        UNIQUE KEY `uq_work_proforma_no` (`company_id`, `proforma_no`),
        CONSTRAINT `fk_work_proforma_company` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`) ON DELETE CASCADE,
        CONSTRAINT `fk_work_proforma_client` FOREIGN KEY (`client_id`) REFERENCES `client_profiles` (`id`) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

function work_proforma_ready(): bool
{
    static $ready = null;

    return $ready ??= table_exists('work_proformas');
}

/** Every finished task, newest first, with what was billed for it: 'bill' is invoiced, part, open or nofee. */
function work_finished_tasks(int $companyId, int $limit = 300): array
{
    $stmt = db()->prepare("SELECT t.id, t.client_id, t.title, t.quoted_fee, t.completed_at, cp.organization_name,
            (SELECT GROUP_CONCAT(i.invoice_no ORDER BY i.id SEPARATOR ', ') FROM task_invoices i WHERE i.task_id = t.id AND i.status <> 'cancelled') AS invoices,
            (SELECT MAX(i.stage_id IS NULL) FROM task_invoices i WHERE i.task_id = t.id AND i.status <> 'cancelled') AS whole
        FROM client_tasks t INNER JOIN client_profiles cp ON cp.id = t.client_id
        WHERE t.company_id = ? AND t.status = 'completed' ORDER BY t.completed_at DESC, t.id DESC LIMIT " . $limit);
    $stmt->execute([$companyId]);
    $tasks = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $open = array_flip(array_map('intval', array_column(work_unbilled($companyId), 'task_id')));
    foreach ($tasks as &$task) {
        $isOpen = isset($open[(int) $task['id']]);
        $task['bill'] = match (true) {
            $isOpen && $task['invoices'] !== null => 'part',
            $isOpen => 'open',
            $task['invoices'] !== null => 'invoiced',
            default => 'nofee',
        };
    }

    return $tasks;
}

/** The proformas of a company, newest first, each with its lines and whether its work is invoiced by now. */
function work_proformas(int $companyId, int $id = 0): array
{
    if (!work_proforma_ready()) {
        return [];
    }
    $stmt = db()->prepare('SELECT p.*, cp.organization_name, cp.pan_no, cp.address, COALESCE(NULLIF(u.email, ""), cp.contact_email) AS client_email, COALESCE(NULLIF(u.phone, ""), cp.contact_number) AS client_phone FROM work_proformas p
        INNER JOIN client_profiles cp ON cp.id = p.client_id LEFT JOIN users u ON u.id = cp.user_id WHERE p.company_id = ?' . ($id > 0 ? ' AND p.id = ' . $id : '') . ' ORDER BY p.id DESC LIMIT 150');
    $stmt->execute([$companyId]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $taskIds = [];
    foreach ($rows as &$row) {
        $row['lines'] = json_decode((string) $row['lines'], true) ?: [];
        $row['task_ids'] = array_values(array_unique(array_filter(array_map('intval', array_column($row['lines'], 'task_id')))));
        array_push($taskIds, ...$row['task_ids']);
    }
    unset($row);
    $billed = $taskIds === [] ? [] : array_map('intval', db()->query("SELECT DISTINCT task_id FROM task_invoices WHERE status <> 'cancelled' AND stage_id IS NULL AND task_id IN (" . implode(',', array_unique($taskIds)) . ')')->fetchAll(PDO::FETCH_COLUMN));
    foreach ($rows as &$row) {
        $row['is_billed'] = $row['task_ids'] !== [] && array_diff($row['task_ids'], $billed) === [];
    }

    return $rows;
}

/** The latest live proforma that has this task on it, or null. */
function work_proforma_of_task(int $companyId, int $taskId): ?array
{
    foreach (work_proformas($companyId) as $row) {
        if ($row['status'] === 'issued' && in_array($taskId, $row['task_ids'], true)) {
            return $row;
        }
    }

    return null;
}

function work_proforma_next_no(int $companyId): string
{
    $prefix = rtrim(preg_replace('/[^A-Za-z0-9\/\-]/', '', (string) setting('proforma_invoice_prefix', 'PRO', false, $companyId)) ?: 'PRO', '-') . '-';
    $stmt = db()->prepare('SELECT COALESCE(MAX(CAST(SUBSTRING(proforma_no, ?) AS UNSIGNED)), 0) FROM work_proformas WHERE company_id = ? AND LEFT(proforma_no, ?) = ?');
    $stmt->execute([strlen($prefix) + 1, $companyId, strlen($prefix), $prefix]);

    return $prefix . str_pad((string) ((int) $stmt->fetchColumn() + 1), 4, '0', STR_PAD_LEFT);
}

/** The forms of the Invoices page. Returns [type, message, where to go], or null when it is not one of them. */
function work_proforma_post(string $action, array $post, int $companyId, int $adminId): ?array
{
    $page = 'admin/workspace.php?view=invoices';
    if ($action === 'set_task_fee') {
        $fee = round((float) ($post['fee'] ?? 0), 2);
        $taskId = (int) ($post['task_id'] ?? 0);
        if ($fee <= 0 || $fee > 9999999999) {
            return ['error', 'Write the fee, more than zero.', $page . '&show=nofee'];
        }
        // Never a task that is already invoiced: its fee is on the invoice.
        $stmt = db()->prepare("UPDATE client_tasks SET quoted_fee = ? WHERE id = ? AND company_id = ? AND status = 'completed'
            AND NOT EXISTS (SELECT 1 FROM task_invoices i WHERE i.task_id = client_tasks.id AND i.status <> 'cancelled')");
        $stmt->execute([$fee, $taskId, $companyId]);
        if ($stmt->rowCount() === 0) {
            return ['error', 'The fee was not changed. Only finished work without an invoice can be given a fee here.', $page . '&show=nofee'];
        }
        log_activity('client_task', $taskId, 'updated', 'Fee set to ' . number_format($fee, 2) . '.', $adminId);

        return ['success', 'Fee saved. The task is now in To bill.', $page . '&show=open'];
    }
    if (!in_array($action, ['save_proforma', 'cancel_proforma'], true)) {
        return null;
    }
    if (!work_proforma_ready()) {
        return ['error', 'Deploy the accounting site first: it adds the table for proforma invoices.', $page];
    }
    $id = (int) ($post['proforma_id'] ?? 0);
    $old = $id > 0 ? (work_proformas($companyId, $id)[0] ?? null) : null;
    if (($id > 0 || $action === 'cancel_proforma') && ($old === null || $old['status'] !== 'issued')) {
        return ['error', 'That proforma was not found, or it is cancelled.', $page];
    }
    if ($action === 'cancel_proforma') {
        db()->prepare("UPDATE work_proformas SET status = 'cancelled' WHERE id = ? AND company_id = ?")->execute([$id, $companyId]);
        log_activity('work_proforma', $id, 'cancelled', 'Proforma ' . $old['proforma_no'] . ' cancelled.', $adminId);

        return ['success', 'Proforma ' . $old['proforma_no'] . ' cancelled.', $page . '#proformas'];
    }

    $clientId = (int) ($old['client_id'] ?? $post['client_id'] ?? 0);
    $form = $page . ($id > 0 ? '&proforma_id=' . $id . '&mode=proforma' : '&mode=proforma' . ($clientId > 0 ? '&client_id=' . $clientId : ''));
    $stmt = db()->prepare('SELECT id FROM client_profiles WHERE id = ? AND company_id = ?');
    $stmt->execute([$clientId, $companyId]);
    if (!$stmt->fetchColumn()) {
        return ['error', 'Choose the client.', $form];
    }
    $stmt = db()->prepare('SELECT id FROM client_tasks WHERE client_id = ? AND company_id = ?');
    $stmt->execute([$clientId, $companyId]);
    $own = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    $lines = [];
    foreach (array_slice((array) ($post['line_text'] ?? []), 0, 40, true) as $index => $text) {
        $text = mb_substr(trim((string) $text), 0, 255);
        $qty = round((float) ($post['line_qty'][$index] ?? 1), 2);
        $rate = round((float) ($post['line_rate'][$index] ?? 0), 2);
        if ($text === '' && $rate == 0.0) {
            continue;
        }
        if ($text === '' || $qty <= 0 || $rate <= 0) {
            return ['error', 'Every line needs a description, a quantity and a rate.', $form];
        }
        $taskId = (int) ($post['line_task'][$index] ?? 0);
        $lines[] = ['task_id' => in_array($taskId, $own, true) ? $taskId : 0, 'description' => $text, 'quantity' => $qty, 'rate' => $rate, 'taxable_amount' => round($qty * $rate, 2)];
    }
    $issued = (string) ($post['issued_on'] ?? '');
    $due = (string) ($post['due_on'] ?? '');
    if ($lines === [] || $issued === '') {
        return ['error', 'Write the date and at least one line.', $form];
    }
    if (work_task_dates_problem($issued, $due)) {
        return ['error', 'Check the dates. The pay by date cannot be before the proforma date.', $form];
    }
    $taxable = round(array_sum(array_column($lines, 'taxable_amount')), 2);
    $vatRate = ($post['vat'] ?? '') === '1' ? default_vat_rate() : 0.0;
    $vat = round($taxable * $vatRate / 100, 2);
    $values = [
        'issued_on' => $issued, 'due_on' => $due ?: null, 'lines' => json_encode($lines, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        'taxable' => $taxable, 'vat_rate' => $vatRate, 'vat_amount' => $vat, 'total' => $taxable + $vat, 'notes' => trim((string) ($post['notes'] ?? '')) ?: null,
    ];
    $set = implode(', ', array_map(static fn(string $key): string => '`' . $key . '` = ?', array_keys($values)));
    if ($id > 0) {
        db()->prepare("UPDATE work_proformas SET $set WHERE id = ? AND company_id = ?")->execute([...array_values($values), $id, $companyId]);
        log_activity('work_proforma', $id, 'updated', 'Proforma ' . $old['proforma_no'] . ' changed.', $adminId);

        return ['success', 'Proforma ' . $old['proforma_no'] . ' saved.', $page . '#proformas'];
    }
    // Two people saving at once: the second one takes the next number.
    for ($try = 0; ; $try++) {
        $number = work_proforma_next_no($companyId);
        try {
            db()->prepare("INSERT INTO work_proformas SET company_id = ?, client_id = ?, proforma_no = ?, created_by = ?, $set")->execute([$companyId, $clientId, $number, $adminId, ...array_values($values)]);
            break;
        } catch (PDOException $exception) {
            if ($try >= 4 || (string) $exception->getCode() !== '23000') {
                throw $exception;
            }
        }
    }
    log_activity('work_proforma', (int) db()->lastInsertId(), 'created', 'Proforma ' . $number . ' made.', $adminId);

    return ['success', 'Proforma ' . $number . ' made. Press Open to print it or save it as PDF.', $page . '#proformas'];
}

/** The printed proforma, in the same design as the tax invoice. */
function work_proforma_html(array $proforma): string
{
    return export_invoice_html([
        'company_id' => $proforma['company_id'], 'invoice_no' => $proforma['proforma_no'], 'invoice_category' => 'proforma', 'status' => $proforma['status'], 'issued_on' => $proforma['issued_on'], 'due_on' => $proforma['due_on'],
        'client_name' => $proforma['organization_name'], 'client_pan' => $proforma['pan_no'], 'client_address' => $proforma['address'], 'client_email' => $proforma['client_email'], 'client_phone' => $proforma['client_phone'],
        'taxable_amount' => $proforma['taxable'], 'vat_rate' => $proforma['vat_rate'], 'vat_amount' => $proforma['vat_amount'], 'total_amount' => $proforma['total'],
        'line_items' => $proforma['lines'], 'notes' => $proforma['notes'], 'links' => [['Back to Invoices', url('admin/workspace.php?view=invoices#proformas')]],
    ]);
}

/**
 * A button that opens the Sales voucher with this work filled in. The Super
 * Admin is taken to the accounting site already signed in.
 */
function work_invoice_button(int $taskId, int $stageId = 0, string $class = 'button tk-green', string $label = 'Issue invoice'): string
{
    $path = 'admin/voucher-form.php?type=sales&billing_task=' . $taskId . ':' . $stageId;
    if (!voucher_type_open('sales')) {
        return '';
    }
    $inside = icon('invoices') . e($label);
    if (user_is_super_admin() && site_url('account') !== site_url(current_site())) {
        return '<form method="post" action="' . e(url('open-site.php')) . '"><input type="hidden" name="csrf_token" value="' . e(csrf_token()) . '"><input type="hidden" name="site" value="account"><input type="hidden" name="company" value="' . (int) current_company_id() . '"><input type="hidden" name="path" value="' . e($path) . '"><button class="' . $class . '">' . $inside . '</button></form>';
    }

    return '<a class="' . $class . '" href="' . e(url($path)) . '">' . $inside . '</a>';
}
