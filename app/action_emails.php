<?php
declare(strict_types=1);

/**
 * Emails that ask for, or report, an action: vouchers and leave waiting for a
 * decision, the result to whoever asked, ledgers and reports as PDF, and the
 * daily summary of new entries.
 *
 *  - They go to the addresses set on the admin site (approval_email_addresses()),
 *    each kind with its own switch, all off until switched on there.
 *  - Approve and Reject open a page that asks again (approve.php for vouchers,
 *    approve-leave.php for leave): mail scanners open every link in an email.
 *  - "New journal entry" and "Open books" always need a sign-in. email-link.php
 *    remembers where the person was going.
 *  - Always sent from the firm's own mail account, whichever company it is about.
 *
 * Emails go out before the page answers. Work left until after the response was
 * lost on the live server (LiteSpeed), see notify_message_by_email().
 */

const LEAVE_LINK_DAYS = 7;

/** wa_setting(), the approval links and the mailer, loaded only when needed. */
function action_email_load(): void
{
    require_once __DIR__ . '/whatsapp.php';
    require_once __DIR__ . '/mailer.php';
}

/** send_app_email() from the firm's own mail account. */
function action_email_send(string $to, string $subject, string $title, string $innerHtml, array $attachments = []): array
{
    action_email_load();
    $previousScope = $GLOBALS['mail_settings_company_id'] ?? null;
    $firm = company_by_code('MBAACA');
    $GLOBALS['mail_settings_company_id'] = (int) ($firm['id'] ?? 0);
    if (PHP_SAPI !== 'cli') {
        // Somebody is waiting for the page.
        $GLOBALS['mail_timeout'] = 8;
    }
    try {
        $result = send_app_email($to, $subject, branded_email_html($title, $innerHtml, 'This is an automated message from the {brand} portal.'), $attachments);
        if (empty($result['ok'])) {
            error_log('action email "' . $subject . '": ' . (string) ($result['error'] ?? 'not sent'));
        }

        return $result;
    } catch (Throwable $exception) {
        error_log('action email "' . $subject . '": ' . $exception->getMessage());

        return ['ok' => false, 'error' => $exception->getMessage(), 'transport' => ''];
    } finally {
        unset($GLOBALS['mail_timeout']);
        if ($previousScope === null) {
            unset($GLOBALS['mail_settings_company_id']);
        } else {
            $GLOBALS['mail_settings_company_id'] = $previousScope;
        }
    }
}

/** A button in an email. $colour fills it; without one it is an outline. */
function action_email_button(string $label, string $url, string $colour = ''): string
{
    $look = $colour !== '' ? 'background:' . $colour . ';border:2px solid ' . $colour . ';color:#ffffff' : 'background:#ffffff;border:2px solid #1676A3;color:#1676A3';

    return '<a href="' . e($url) . '" style="' . $look . ';display:inline-block;padding:9px 22px;border-radius:999px;text-decoration:none;font-weight:bold;margin:0 10px 10px 0">' . e($label) . '</a>';
}

/** A page of one company's books, after signing in. $page: journal, voucher, ledger, reports, approvals or books. */
function action_email_books_link(int $companyId, string $page, int $id = 0): string
{
    return site_url('account', 'email-link.php?c=' . $companyId . '&p=' . $page . ($id > 0 ? '&id=' . $id : ''));
}

function action_email_table(array $head, array $rows, array $rightAligned = []): string
{
    $cell = static fn (string $tag, int $i, string $text, string $style): string => '<' . $tag . ' style="padding:6px 8px;text-align:' . (in_array($i, $rightAligned, true) ? 'right;white-space:nowrap' : 'left') . ';' . $style . '">' . $text . '</' . $tag . '>';
    $html = '<table style="width:100%;border-collapse:collapse;font-size:13px;margin:0 0 14px"><thead><tr>';
    foreach (array_values($head) as $i => $label) {
        $html .= $cell('th', $i, e($label), 'background:#f4f7fb');
    }
    $html .= '</tr></thead><tbody>';
    foreach ($rows as $row) {
        $html .= '<tr>';
        foreach (array_values($row) as $i => $text) {
            $html .= $cell('td', $i, e((string) $text), 'border-bottom:1px solid #eef2f7');
        }
        $html .= '</tr>';
    }

    return $html . '</tbody></table>';
}

function action_email_voucher_type(string $type): string
{
    return ucfirst(str_replace('_', ' ', $type));
}

// ---------------------------------------------------------------------------
// Ledgers and reports as PDF
// ---------------------------------------------------------------------------

/** One report of the Reports Centre as a PDF section, for the year up to $to. */
function action_report_section(int $companyId, string $reportKey, string $to, int $ledgerId = 0): ?array
{
    require_once __DIR__ . '/reports_engine.php';
    $year = fiscal_year_for_date($companyId, $to);
    if (!$year) {
        return null;
    }
    $from = (string) $year['start_date'];
    $company = company_by_id($companyId);
    $report = rc_generate($reportKey, $companyId, $from, $to, [
        'currency' => (string) setting('currency_symbol', '$', false, $companyId),
        'vtype' => '',
        'group_id' => 0,
        'ledger_id' => $ledgerId,
        'item_id' => 0,
        'biz' => 'all',
        'fy_start' => $from,
        'company_id' => $companyId,
        'company_name' => (string) ($company['name'] ?? ''),
        'subsidiaries' => [],
    ]);

    return action_report_pdf_section($report, (string) (rc_report_registry()[$reportKey][0] ?? $reportKey));
}

/** rc_pdf_section() with the account named in the title, the group in each heading and the totals as the last row. */
function action_report_pdf_section(array $report, string $label): array
{
    if (!empty($report['entity_line'])) {
        $label = (string) preg_replace('/^Account: /', '', (string) $report['entity_line']);
    }
    foreach ($report['columns'] ?? [] as $i => $column) {
        if ((string) ($column[2] ?? '') !== '') {
            $report['columns'][$i][0] = $column[2] . ' ' . $column[0];
        }
    }
    if (is_array($report['totals'] ?? null)) {
        $report['rows'][] = rc_row($report['totals'], 'total');
    }

    return rc_pdf_section($report, $label);
}

/** Statements of these ledgers (at most $limit), the current year up to today. */
function action_ledger_sections(int $companyId, array $ledgerIds, int $limit = 10): array
{
    $sections = [];
    $to = date('Y-m-d');
    $year = fiscal_year_for_date($companyId, $to);
    if (!$year) {
        return [];
    }
    foreach (array_slice(array_values(array_unique(array_filter(array_map('intval', $ledgerIds)))), 0, $limit) as $ledgerId) {
        $section = action_report_section($companyId, 'ledger-report', $to, $ledgerId);
        if ($section !== null) {
            $sections[] = $section;
        }
    }

    return $sections;
}

/** An attachment for send_app_email(), or none: a PDF problem never stops the email. */
function action_pdf_attachment(int $companyId, string $name, callable $sections, string $period = ''): array
{
    try {
        $made = $sections();
        if ($made === []) {
            return [];
        }
        require_once __DIR__ . '/pdf_engine.php';
        $company = company_by_id($companyId);

        return [[
            'name' => trim((string) preg_replace('/[^A-Za-z0-9._-]+/', '-', $name), '-') . '.pdf',
            'mime' => 'application/pdf',
            'content' => pdf_document($made, [
                'company_name' => (string) ($company['name'] ?? ''),
                'period' => $period !== '' ? $period : 'Up to ' . date('d M Y'),
                'generated' => 'Sent by email - ' . app_name() . ' - ' . date('d M Y H:i'),
            ]),
        ]];
    } catch (Throwable $exception) {
        error_log('action email PDF ' . $name . ': ' . $exception->getMessage());

        return [];
    }
}

// ---------------------------------------------------------------------------
// Vouchers
// ---------------------------------------------------------------------------

/**
 * Remember a voucher that has just been sent for approval. It is emailed when
 * the request ends, so only after its transaction is committed; a voucher that
 * was rolled back is simply not found then.
 */
function approval_email_queue(int $voucherId): void
{
    static $queue = [];
    if ($voucherId <= 0 || PHP_SAPI === 'cli') {
        return;
    }
    if ($queue === []) {
        register_shutdown_function(static function () use (&$queue): void {
            try {
                if (db()->inTransaction()) {
                    return;
                }
                action_email_load();
                ignore_user_abort(true);
                @set_time_limit(180);
                // In Messages always; by email when that switch is on.
                chat_approval_ask_vouchers(array_keys($queue));
                if (approval_email_on()) {
                    approval_email_new(array_keys($queue));
                }
            } catch (Throwable $exception) {
                error_log('approval email: ' . $exception->getMessage());
            }
        });
    }
    $queue[$voucherId] = true;
}

/** Tell whoever entered a voucher what was decided, in Messages and by email. */
function approval_email_result(int $voucherId, int $actorId): void
{
    chat_approval_told('voucher:' . $voucherId, $actorId);
    try {
        action_email_load();
        if (!approval_email_on()) {
            return;
        }
        $stmt = db()->prepare("SELECT v.*, c.name AS company_name, s.name AS submitter_name, s.email AS submitter_email, s.role AS submitter_role, a.name AS actor_name
            FROM vouchers v INNER JOIN companies c ON c.id = v.company_id
            INNER JOIN users s ON s.id = v.submitted_by AND s.status = 'active'
            LEFT JOIN users a ON a.id = :actor
            WHERE v.id = :id AND v.approval_state IN ('approved', 'rejected') AND v.submitted_by <> :actor2");
        $stmt->execute(['id' => $voucherId, 'actor' => $actorId, 'actor2' => $actorId]);
        $voucher = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$voucher) {
            return;
        }
        $approved = $voucher['approval_state'] === 'approved';
        $word = $approved ? 'approved' : 'rejected';
        $html = '<p>Hello ' . e((string) $voucher['submitter_name']) . ',</p>'
            . '<p>' . e(action_email_voucher_type((string) $voucher['voucher_type'])) . ' <strong>' . e((string) $voucher['voucher_no']) . '</strong> of <strong>'
            . e((string) $voucher['company_name']) . '</strong>, Rs ' . number_format((float) $voucher['total_amount'], 2)
            . ', was <strong style="color:' . ($approved ? '#15803d' : '#b91c1c') . '">' . $word . '</strong>'
            . (!empty($voucher['actor_name']) ? ' by ' . e((string) $voucher['actor_name']) : '') . '.</p>'
            . (!$approved && !empty($voucher['rejection_reason']) ? '<p>Reason: ' . e((string) $voucher['rejection_reason']) . '</p>' : '')
            . '<p style="margin:18px 0 0">' . ($voucher['submitter_role'] === 'customer'
                ? action_email_button('Open books', site_url('account', 'login.php'))
                : action_email_button('View voucher', action_email_books_link((int) $voucher['company_id'], 'voucher', $voucherId))
                    . action_email_button('New journal entry', action_email_books_link((int) $voucher['company_id'], 'journal'))) . '</p>';
        action_email_send((string) $voucher['submitter_email'], 'Voucher ' . $voucher['voucher_no'] . ' ' . $word, 'Voucher ' . $word, $html);
    } catch (Throwable $exception) {
        error_log('voucher result email ' . $voucherId . ': ' . $exception->getMessage());
    }
}

// ---------------------------------------------------------------------------
// Leave
// ---------------------------------------------------------------------------

/** Who gets and may answer staff requests: the approval addresses, or the Super Admins' own while that list is empty. */
function staff_request_email_addresses(): array
{
    action_email_load();
    $addresses = approval_email_addresses();
    if ($addresses !== []) {
        return $addresses;
    }

    return array_values(array_unique(array_map('strtolower', db()->query("SELECT email FROM users WHERE role = 'admin' AND access_level = 'super_admin' AND status = 'active'")->fetchAll(PDO::FETCH_COLUMN))));
}

function leave_email_on(): bool
{
    action_email_load();

    return wa_setting('leave_email_on', '1') === '1' && staff_request_email_addresses() !== [];
}

function leave_ensure_schema(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    db()->exec("CREATE TABLE IF NOT EXISTS `leave_approval_links` (
        `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
        `leave_request_id` INT UNSIGNED NOT NULL,
        `token_hash` CHAR(64) NOT NULL,
        `email` VARCHAR(190) NOT NULL,
        `user_id` INT UNSIGNED DEFAULT NULL,
        `expires_at` DATETIME NOT NULL,
        `used_at` DATETIME DEFAULT NULL,
        `used_action` VARCHAR(20) DEFAULT NULL,
        `send_error` VARCHAR(500) DEFAULT NULL,
        `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`),
        UNIQUE KEY `uq_leave_link_token` (`token_hash`),
        KEY `idx_leave_link_request` (`leave_request_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

function leave_request_detail(int $requestId): ?array
{
    $stmt = db()->prepare('SELECT lr.*, u.name AS staff_name, u.email AS staff_email, u.status AS staff_status, lt.name AS leave_type_name,
            lt.default_days_per_year, c.name AS company_name, r.name AS reviewer_name
        FROM leave_requests lr
        INNER JOIN users u ON u.id = lr.staff_user_id
        INNER JOIN leave_types lt ON lt.id = lr.leave_type_id
        INNER JOIN companies c ON c.id = lr.company_id
        LEFT JOIN users r ON r.id = lr.reviewed_by
        WHERE lr.id = :id LIMIT 1');
    $stmt->execute(['id' => $requestId]);

    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** "28 Dec 2026 to 30 Dec 2026 (3 days)", with the Nepali dates. */
function leave_period_text(array $leave): string
{
    $from = (string) $leave['start_date'];
    $to = (string) $leave['end_date'];
    $days = (int) $leave['total_days'];
    $bs = $from === $to ? bs_format($from) : bs_format($from) . ' to ' . bs_format($to);

    return date('d M Y', strtotime($from)) . ($from !== $to ? ' to ' . date('d M Y', strtotime($to)) : '')
        . ' (' . $days . ($days === 1 ? ' day' : ' days') . ')' . (trim($bs, ' to') !== '' ? ' - BS ' . $bs : '');
}

/** The details both the email and the confirm page show. */
function leave_summary_rows(array $leave): array
{
    $rows = [
        ['Staff', (string) $leave['staff_name']],
        ['Leave', (string) $leave['leave_type_name']],
        ['Dates', leave_period_text($leave)],
        ['Reason', (string) $leave['reason']],
    ];
    $inside = (int) (new DateTimeImmutable((string) $leave['end_date']))->diff(new DateTimeImmutable((string) $leave['start_date']))->days + 1 - (int) $leave['total_days'];
    if ($inside > 0) {
        array_splice($rows, 3, 0, [['Holidays inside', $inside . ($inside === 1 ? ' day' : ' days') . ', not counted as leave']]);
    }
    if ((int) $leave['default_days_per_year'] > 0) {
        $rows[] = ['Days left this year', (string) leave_balance_remaining((int) $leave['staff_user_id'], (int) $leave['leave_type_id'], (int) $leave['default_days_per_year'])];
    }
    if (!empty($leave['attachment_name'])) {
        $rows[] = ['File', $leave['attachment_name'] . ' (open it in the portal)'];
    }

    return $rows;
}

/** A new leave request: a message to the Super Admins, and an email to every approval address. */
function leave_email_request(int $requestId): void
{
    chat_approval_ask('leave:' . $requestId);
    try {
        if (!leave_email_on()) {
            return;
        }
        $leave = leave_request_detail($requestId);
        if (!$leave || $leave['status'] !== 'pending') {
            return;
        }
        leave_ensure_schema();
        ignore_user_abort(true);
        foreach (staff_request_email_addresses() as $email) {
            $token = bin2hex(random_bytes(32));
            db()->prepare('INSERT INTO leave_approval_links (leave_request_id, token_hash, email, user_id, expires_at)
                VALUES (:r, :h, :e, :u, DATE_ADD(NOW(), INTERVAL ' . LEAVE_LINK_DAYS . ' DAY))')->execute([
                'r' => $requestId, 'h' => hash('sha256', $token), 'e' => $email, 'u' => approval_user_for_email($email) ?: null,
            ]);
            $linkId = (int) db()->lastInsertId();
            $link = static fn (string $do): string => site_url('work', 'approve-leave.php?t=' . $token . '&do=' . $do);
            $html = '<p><strong>' . e((string) $leave['staff_name']) . '</strong> asks for leave.</p>'
                . action_email_table(['Request', ''], leave_summary_rows($leave))
                . '<p style="margin:0 0 10px">' . action_email_button('Approve', $link('approve'), '#15803d') . action_email_button('Reject', $link('reject'), '#b91c1c')
                . action_email_button('Open leave list', site_url('work', 'admin/hr.php?view=leave')) . '</p>'
                . '<p style="margin:0;color:#667;font-size:12px">Approve and Reject open a page that asks you to confirm. They work for '
                . LEAVE_LINK_DAYS . ' days and only for this request. Do not forward this email.</p>';
            $result = action_email_send($email, 'Leave request: ' . $leave['staff_name'] . ', from ' . date('d M Y', strtotime((string) $leave['start_date'])), 'Leave request', $html);
            if (empty($result['ok'])) {
                db()->prepare('UPDATE leave_approval_links SET send_error = :e WHERE id = :id')
                    ->execute(['e' => mb_substr((string) ($result['error'] ?? 'not sent'), 0, 500), 'id' => $linkId]);
            }
        }
    } catch (Throwable $exception) {
        error_log('leave email ' . $requestId . ': ' . $exception->getMessage());
    }
}

function leave_link_row(string $token): ?array
{
    if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
        return null;
    }
    leave_ensure_schema();
    $stmt = db()->prepare('SELECT * FROM leave_approval_links WHERE token_hash = :h LIMIT 1');
    $stmt->execute(['h' => hash('sha256', $token)]);

    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** Decide a request that is still waiting, from an emailed button. Returns an error, or null. */
function leave_decide_by_email(array $link, string $decision, string $remarks): ?string
{
    if (!in_array($decision, ['approved', 'rejected'], true)) {
        return 'Nothing done.';
    }
    $leave = leave_request_detail((int) $link['leave_request_id']);
    // Asked again now: the approver may have been switched off since.
    $actorId = approval_user_for_email((string) $link['email']);
    if (!$leave || $actorId <= 0 || !in_array(strtolower((string) $link['email']), staff_request_email_addresses(), true)) {
        return 'This request can no longer be decided by email.';
    }
    $problem = leave_decide((int) $leave['id'], $decision, $remarks, $actorId, 'email by ' . $link['email']);
    if ($problem === null) {
        db()->prepare('UPDATE leave_approval_links SET used_at = NOW(), used_action = :a WHERE id = :id')
            ->execute(['a' => $decision, 'id' => (int) $link['id']]);
    }

    return $problem;
}

/** Decide a leave request that is still waiting, away from the leave list. Returns an error, or null. */
function leave_decide(int $requestId, string $decision, string $remarks, int $actorId, string $via): ?string
{
    action_email_load();
    $leave = leave_request_detail($requestId);
    if (!$leave || !in_array($decision, ['approved', 'rejected'], true)) {
        return 'Nothing done.';
    }
    $remarks = mb_substr(trim($remarks), 0, 500);
    $stmt = db()->prepare("UPDATE leave_requests SET status = :s, reviewer_remarks = :r, reviewed_by = :u, reviewed_at = NOW()
        WHERE id = :id AND status = 'pending'");
    $stmt->execute(['s' => $decision, 'r' => $remarks !== '' ? $remarks : null, 'u' => $actorId, 'id' => $requestId]);
    if ($stmt->rowCount() !== 1) {
        return 'This request has already been decided.';
    }
    approval_log('leave_request', $requestId, $decision, 'Leave request ' . $decision . ' (' . $via . ').', $actorId, (int) $leave['company_id']);
    leave_email_result($requestId);

    return null;
}

/** Tell the staff member what was decided. */
function leave_email_result(int $requestId): void
{
    chat_approval_told('leave:' . $requestId, (int) (leave_request_detail($requestId)['reviewed_by'] ?? 0));
    try {
        if (!leave_email_on()) {
            return;
        }
        $leave = leave_request_detail($requestId);
        if (!$leave || !in_array($leave['status'], ['approved', 'rejected'], true) || $leave['staff_status'] !== 'active') {
            return;
        }
        $approved = $leave['status'] === 'approved';
        $html = '<p>Hello ' . e((string) $leave['staff_name']) . ',</p>'
            . '<p>Your ' . e((string) $leave['leave_type_name']) . ' request for <strong>' . e(leave_period_text($leave)) . '</strong> was <strong style="color:'
            . ($approved ? '#15803d' : '#b91c1c') . '">' . e((string) $leave['status']) . '</strong>'
            . (!empty($leave['reviewer_name']) ? ' by ' . e((string) $leave['reviewer_name']) : '') . '.</p>'
            . (!empty($leave['reviewer_remarks']) ? '<p>Remarks: ' . nl2br(e((string) $leave['reviewer_remarks'])) . '</p>' : '')
            . '<p style="margin:18px 0 0">' . action_email_button('My leave', site_url('work', 'admin/hr.php?view=leave')) . '</p>';
        action_email_send((string) $leave['staff_email'], 'Your leave was ' . $leave['status'], 'Leave ' . $leave['status'], $html);
    } catch (Throwable $exception) {
        error_log('leave result email ' . $requestId . ': ' . $exception->getMessage());
    }
}

// ---------------------------------------------------------------------------
// Daily summary
// ---------------------------------------------------------------------------

function daily_summary_on(): bool
{
    action_email_load();

    return wa_setting('daily_summary_on', '0') === '1' && approval_email_addresses() !== [];
}

/**
 * One email with the entries made since the last summary, company by company,
 * and what is still waiting for a decision. Each company's PDF holds the new
 * entries line by line, the ledgers they touched, the trial balance and the
 * profit and loss. Nothing new and nothing waiting: no email.
 *
 * @return array{sent: int, entries: int, note: string}
 */
function daily_summary_send(): array
{
    if (!daily_summary_on()) {
        return ['sent' => 0, 'entries' => 0, 'note' => 'switched off'];
    }
    $until = (string) db()->query('SELECT NOW()')->fetchColumn();
    $since = wa_setting('daily_summary_until', '');
    $oldest = date('Y-m-d H:i:s', strtotime($until . ' -7 days'));
    if ($since === '' || strtotime($since) === false) {
        $since = date('Y-m-d H:i:s', strtotime($until . ' -1 day'));
    }
    $since = max($since, $oldest);

    $stmt = db()->prepare("SELECT v.*, c.name AS company_name, c.code AS company_code, u.name AS by_name
        FROM vouchers v INNER JOIN companies c ON c.id = v.company_id AND c.is_active = 1
        LEFT JOIN users u ON u.id = COALESCE(v.submitted_by, v.posted_by)
        WHERE v.created_at > :a AND v.created_at <= :b AND v.approval_state <> 'draft'
        ORDER BY c.name, v.id");
    $stmt->execute(['a' => $since, 'b' => $until]);
    $byCompany = [];
    $entries = 0;
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $voucher) {
        $byCompany[(int) $voucher['company_id']][] = $voucher;
        $entries++;
    }
    $waiting = db()->query("SELECT v.id, v.voucher_no, v.voucher_type, v.total_amount, v.company_id, v.source_type, c.name AS company_name
        FROM vouchers v INNER JOIN companies c ON c.id = v.company_id AND c.is_active = 1
        WHERE v.approval_state = 'pending_approval' AND v.status = 'draft' ORDER BY v.id LIMIT 200")->fetchAll(PDO::FETCH_ASSOC);
    $waiting = array_values(array_filter($waiting, static fn (array $v): bool => client_mirror_admin_approval_blocker($v) === null));
    $leave = table_exists('leave_requests') ? db()->query("SELECT lr.id FROM leave_requests lr WHERE lr.status = 'pending' ORDER BY lr.id LIMIT 50")->fetchAll(PDO::FETCH_COLUMN) : [];
    $leave = array_values(array_filter(array_map(static fn ($id): ?array => leave_request_detail((int) $id), $leave)));
    if ($entries === 0 && $waiting === [] && $leave === []) {
        wa_setting_put('daily_summary_until', $until);

        return ['sent' => 0, 'entries' => 0, 'note' => 'nothing to report'];
    }

    $html = '<p>From ' . e(date('d M Y, g:i A', strtotime($since))) . ' to ' . e(date('d M Y, g:i A', strtotime($until))) . ': <strong>'
        . $entries . '</strong> new ' . ($entries === 1 ? 'entry' : 'entries') . ' in ' . count($byCompany) . (count($byCompany) === 1 ? ' company' : ' companies') . '.</p>';
    if ($waiting !== [] || $leave !== []) {
        $html .= '<h3 style="margin:18px 0 8px;font-size:15px;color:#0f1e33">Waiting for your decision</h3>';
        if ($waiting !== []) {
            $html .= action_email_table(['Voucher', 'Company', 'Amount'], array_map(static fn (array $v): array => [
                action_email_voucher_type((string) $v['voucher_type']) . ' ' . $v['voucher_no'], $v['company_name'], 'Rs ' . number_format((float) $v['total_amount'], 2),
            ], array_slice($waiting, 0, 15)), [2])
                . (count($waiting) > 15 ? '<p>and ' . (count($waiting) - 15) . ' more.</p>' : '')
                . '<p style="margin:0">' . action_email_button('Open approvals', action_email_books_link((int) $waiting[0]['company_id'], 'approvals')) . '</p>';
        }
        if ($leave !== []) {
            $html .= action_email_table(['Leave', 'Dates'], array_map(static fn (array $l): array => [
                $l['staff_name'] . ', ' . $l['leave_type_name'], leave_period_text($l),
            ], array_slice($leave, 0, 15)))
                . '<p style="margin:0">' . action_email_button('Open leave list', site_url('work', 'admin/hr.php?view=leave')) . '</p>';
        }
    }

    $attachments = [];
    foreach ($byCompany as $companyId => $vouchers) {
        $first = $vouchers[0];
        $html .= '<h3 style="margin:22px 0 8px;font-size:15px;color:#0f1e33">' . e((string) $first['company_name']) . ' - ' . count($vouchers) . '</h3>'
            . action_email_table(['Date', 'Voucher', 'By', 'Amount'], array_map(static fn (array $v): array => [
                date('d M Y', strtotime((string) $v['voucher_date'])),
                action_email_voucher_type((string) $v['voucher_type']) . ' ' . $v['voucher_no']
                    . ($v['approval_state'] === 'pending_approval' ? ' (waiting)' : ($v['approval_state'] === 'rejected' ? ' (rejected)' : ($v['status'] === 'cancelled' ? ' (cancelled)' : ''))),
                (string) ($v['by_name'] ?? ''),
                'Rs ' . number_format((float) $v['total_amount'], 2),
            ], array_slice($vouchers, 0, 15)), [3])
            . (count($vouchers) > 15 ? '<p>and ' . (count($vouchers) - 15) . ' more, in the PDF.</p>' : '')
            . '<p style="margin:0">' . action_email_button('New journal entry', action_email_books_link($companyId, 'journal'), '#1676A3')
            . action_email_button('Open books', action_email_books_link($companyId, 'books')) . '</p>';
        $attachments = array_merge($attachments, action_pdf_attachment($companyId, $first['company_code'] . '-' . date('Y-m-d'),
            static fn (): array => daily_summary_sections($companyId, $vouchers)));
    }
    if ($attachments !== []) {
        $html .= '<p style="margin:18px 0 0;color:#667;font-size:12px">Attached for each company: the new entries, the ledgers they touched, the trial balance and the profit and loss, as PDF. Please do not forward this email outside the firm.</p>';
    }

    $pending = count($waiting) + count($leave);
    $subject = 'Daily summary, ' . date('d M Y') . ': ' . implode(', ', array_filter([
        $entries > 0 ? $entries . ($entries === 1 ? ' new entry' : ' new entries') : '',
        $pending > 0 ? $pending . ' waiting for you' : '',
    ]));
    $sent = 0;
    foreach (approval_email_addresses() as $email) {
        $result = action_email_send($email, $subject, 'Daily summary', $html, $attachments);
        $sent += !empty($result['ok']) ? 1 : 0;
    }
    if ($sent > 0) {
        // Otherwise tomorrow's summary covers today too.
        wa_setting_put('daily_summary_until', $until);
    }

    return ['sent' => $sent, 'entries' => $entries, 'note' => $sent > 0 ? 'sent' : 'the mail server refused it'];
}

function daily_summary_sections(int $companyId, array $vouchers): array
{
    $ids = array_map(static fn (array $v): int => (int) $v['id'], $vouchers);
    $numbers = array_column($vouchers, null, 'id');
    $rows = [];
    $ledgerIds = [];
    foreach (array_chunk($ids, 500) as $chunk) {
        $stmt = db()->prepare('SELECT e.voucher_id, e.ledger_id, e.entry_type, e.amount, l.name AS ledger_name FROM voucher_entries e
            LEFT JOIN ledgers l ON l.id = e.ledger_id WHERE e.voucher_id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ') ORDER BY e.voucher_id, e.id');
        $stmt->execute($chunk);
        $last = 0;
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $line) {
            $voucher = $numbers[(int) $line['voucher_id']];
            $new = $last !== (int) $line['voucher_id'];
            $last = (int) $line['voucher_id'];
            $ledgerIds[(int) $line['ledger_id']] = true;
            $debit = $line['entry_type'] === 'debit';
            $rows[] = [
                'date' => $new ? date('d M Y', strtotime((string) $voucher['voucher_date'])) : ' ',
                'no' => $new ? (string) $voucher['voucher_no'] : ' ',
                'type' => $new ? action_email_voucher_type((string) $voucher['voucher_type']) : ' ',
                'ledger' => (string) $line['ledger_name'],
                'debit' => $debit ? number_format((float) $line['amount'], 2) : ' ',
                'credit' => $debit ? ' ' : number_format((float) $line['amount'], 2),
            ];
        }
    }
    $sections = [];
    if ($rows !== []) {
        $sections[] = ['title' => 'New entries', 'note' => '', 'rows' => $rows, 'totals' => [], 'columns' => [
            ['date', 'Date', 'left'], ['no', 'Voucher', 'left'], ['type', 'Type', 'left'], ['ledger', 'Ledger', 'left'], ['debit', 'Debit', 'right'], ['credit', 'Credit', 'right'],
        ]];
    }

    return array_values(array_filter(array_merge(
        $sections,
        [action_report_section($companyId, 'trial-balance', date('Y-m-d')), action_report_section($companyId, 'profit-loss', date('Y-m-d'))],
        action_ledger_sections($companyId, array_keys($ledgerIds))
    )));
}

// ---------------------------------------------------------------------------
// Signing in from an email's button
// ---------------------------------------------------------------------------

/** Where to go after signing in: the page an email's button asked for, else $default. */
function login_next_path(string $default): string
{
    $next = $_SESSION['after_login'] ?? null;
    unset($_SESSION['after_login']);
    if (is_array($next) && (int) ($next['at'] ?? 0) > time() - 1800 && current_site() === 'account') {
        return 'email-link.php?c=' . (int) $next['c'] . '&p=' . rawurlencode((string) $next['p']) . '&id=' . (int) $next['id'];
    }

    return $default;
}
