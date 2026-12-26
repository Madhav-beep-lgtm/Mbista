<?php
declare(strict_types=1);

/**
 * Approving vouchers away from the books: by WhatsApp reply or by email.
 *
 * approval_decide() is the one place a voucher waiting for approval is
 * approved or rejected from outside the Audit Trail. Approving goes through
 * voucher_billing_approve() - the Approve button's own path, with its checks
 * (balanced lines, an open year, an unlocked period, the client-books rule) -
 * and rejecting writes exactly what the Reject button writes.
 *
 * By email: each voucher waiting for approval is emailed once to the
 * addresses set on the admin site, with Approve and Reject buttons. A button
 * opens approve.php on the accounting site, which shows the voucher and asks
 * again before doing anything: mail scanners open every link in an email, so
 * a link alone must never approve. The link carries a random token (only its
 * hash is stored), works for the person it was sent to, and expires.
 */

const APPROVAL_LINK_DAYS = 7;

function approval_ensure_schema(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    db()->exec("CREATE TABLE IF NOT EXISTS `approval_links` (
        `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
        `voucher_id` INT UNSIGNED NOT NULL,
        `token_hash` CHAR(64) NOT NULL,
        `email` VARCHAR(190) NOT NULL,
        `user_id` INT UNSIGNED DEFAULT NULL,
        `expires_at` DATETIME NOT NULL,
        `used_at` DATETIME DEFAULT NULL,
        `used_action` VARCHAR(20) DEFAULT NULL,
        `send_error` VARCHAR(500) DEFAULT NULL,
        `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`),
        UNIQUE KEY `uq_approval_token` (`token_hash`),
        KEY `idx_approval_voucher` (`voucher_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

/**
 * Approve or reject one voucher waiting for approval.
 *
 * @return array{ok: bool, message: string}
 */
function approval_decide(int $voucherId, int $actorId, string $decision, string $reason = '', string $via = 'WhatsApp'): array
{
    $stmt = db()->prepare('SELECT * FROM vouchers WHERE id = :id LIMIT 1');
    $stmt->execute(['id' => $voucherId]);
    $voucher = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$voucher) {
        return ['ok' => false, 'message' => 'That voucher no longer exists.'];
    }
    if ($voucher['approval_state'] !== 'pending_approval' || $voucher['status'] !== 'draft') {
        return ['ok' => false, 'message' => 'Voucher ' . $voucher['voucher_no'] . ' is no longer waiting for approval ('
            . str_replace('_', ' ', (string) $voucher['approval_state']) . ').'];
    }
    $companyId = (int) $voucher['company_id'];

    if ($decision === 'approve') {
        try {
            voucher_billing_approve($voucherId, $companyId, $actorId);
        } catch (Throwable $exception) {
            return ['ok' => false, 'message' => 'Not approved: ' . ($exception instanceof PDOException ? 'posting failed; nothing was changed.' : $exception->getMessage())];
        }
        if (function_exists('log_field_changes')) {
            log_field_changes('voucher', $voucherId, ['approval_state' => 'pending_approval'], ['approval_state' => 'approved'], $companyId, $actorId);
        }
        approval_log('voucher', $voucherId, 'approved', 'Voucher ' . $voucher['voucher_no'] . ' approved and posted (' . $via . ').', $actorId, $companyId);

        return ['ok' => true, 'message' => 'Approved and posted: ' . $voucher['voucher_no'] . '.'];
    }

    if ($decision === 'reject') {
        $reason = trim($reason) !== '' ? mb_substr(trim($reason), 0, 250) : 'Rejected';
        db()->prepare("UPDATE vouchers SET approval_state = 'rejected', status = 'cancelled', approved_by = :uid, approved_at = NOW(), rejection_reason = :reason
            WHERE id = :id AND approval_state = 'pending_approval' AND status = 'draft'")
            ->execute(['uid' => $actorId, 'reason' => $reason, 'id' => $voucherId]);
        if (function_exists('log_field_changes')) {
            log_field_changes('voucher', $voucherId, ['approval_state' => 'pending_approval'], ['approval_state' => 'rejected'], $companyId, $actorId);
        }
        approval_log('voucher', $voucherId, 'rejected', 'Voucher ' . $voucher['voucher_no'] . ' rejected (' . $via . '): ' . $reason, $actorId, $companyId);

        return ['ok' => true, 'message' => 'Rejected: ' . $voucher['voucher_no'] . '.'];
    }

    return ['ok' => false, 'message' => 'Nothing done.'];
}

/** log_activity() without the request it expects: stamped with the right company. */
function approval_log(string $entityType, int $entityId, string $action, string $details, int $actorId, int $companyId): void
{
    $columns = ['entity_type', 'entity_id', 'action', 'details', 'actor_id'];
    $values = [$entityType, $entityId, $action, $details, $actorId > 0 ? $actorId : null];
    if (column_exists('activity_logs', 'company_id')) {
        $columns[] = 'company_id';
        $values[] = $companyId > 0 ? $companyId : null;
    }
    db()->prepare('INSERT INTO activity_logs (' . implode(', ', $columns) . ') VALUES (' . implode(', ', array_fill(0, count($columns), '?')) . ')')
        ->execute($values);
}

/** The voucher waiting for approval, with its company, for showing. */
function approval_voucher(int $voucherId): ?array
{
    $stmt = db()->prepare('SELECT v.*, c.name AS company_name FROM vouchers v INNER JOIN companies c ON c.id = v.company_id WHERE v.id = :id LIMIT 1');
    $stmt->execute(['id' => $voucherId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    return $row ?: null;
}

function approval_voucher_lines(int $voucherId): array
{
    $stmt = db()->prepare('SELECT e.entry_type, e.amount, e.memo, l.name AS ledger_name FROM voucher_entries e
        LEFT JOIN ledgers l ON l.id = e.ledger_id WHERE e.voucher_id = :id ORDER BY e.id');
    $stmt->execute(['id' => $voucherId]);

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

// ---------------------------------------------------------------------------
// By email
// ---------------------------------------------------------------------------

function approval_email_on(): bool
{
    return wa_setting('approval_email_on', '0') === '1' && approval_email_addresses() !== [];
}

function approval_email_addresses(): array
{
    $emails = [];
    foreach (preg_split('/[\s,;]+/', wa_setting('approval_emails', '')) ?: [] as $raw) {
        $email = strtolower(trim((string) $raw));
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $emails[$email] = true;
        }
    }

    return array_keys($emails);
}

/** Who acts when an emailed button is used: the active admin with that email, else the Super Admin. */
function approval_user_for_email(string $email): int
{
    $stmt = db()->prepare("SELECT id FROM users WHERE LOWER(email) = :e AND role = 'admin' AND status = 'active' ORDER BY id LIMIT 1");
    $stmt->execute(['e' => strtolower($email)]);
    $id = (int) ($stmt->fetchColumn() ?: 0);
    if ($id > 0) {
        return $id;
    }

    return (int) (db()->query("SELECT id FROM users WHERE role = 'admin' AND access_level = 'super_admin' AND status = 'active' ORDER BY id LIMIT 1")->fetchColumn() ?: 0);
}

/** Vouchers newly waiting for the firm's approval (a client's own books wait for the client). */
function approval_pending_for_firm(string $notYetSentVia): array
{
    $notSent = $notYetSentVia === 'email'
        ? 'NOT EXISTS (SELECT 1 FROM approval_links a WHERE a.voucher_id = v.id)'
        : "NOT EXISTS (SELECT 1 FROM whatsapp_messages w WHERE w.related_type = 'voucher' AND w.related_id = v.id AND w.direction = 'out')";
    $stmt = db()->prepare("SELECT v.*, c.name AS company_name FROM vouchers v
        INNER JOIN companies c ON c.id = v.company_id
        WHERE v.approval_state = 'pending_approval' AND v.status = 'draft' AND v.id > :after AND $notSent
        ORDER BY v.id LIMIT 50");
    $stmt->execute(['after' => wa_cursor('vouchers')]);
    $rows = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $voucher) {
        if (function_exists('client_mirror_admin_approval_blocker') && client_mirror_admin_approval_blocker($voucher) !== null) {
            continue;
        }
        $rows[] = $voucher;
    }

    return $rows;
}

/** Email each new voucher waiting for approval, once, to every approval address. */
function approval_dispatch_email(): int
{
    if (!approval_email_on()) {
        return 0;
    }
    approval_ensure_schema();
    if (!function_exists('send_app_email')) {
        require_once __DIR__ . '/mailer.php';
    }
    $count = 0;
    foreach (approval_pending_for_firm('email') as $voucher) {
        foreach (approval_email_addresses() as $email) {
            $token = bin2hex(random_bytes(32));
            db()->prepare('INSERT INTO approval_links (voucher_id, token_hash, email, user_id, expires_at)
                VALUES (:v, :h, :e, :u, DATE_ADD(NOW(), INTERVAL ' . APPROVAL_LINK_DAYS . ' DAY))')->execute([
                'v' => (int) $voucher['id'],
                'h' => hash('sha256', $token),
                'e' => $email,
                'u' => approval_user_for_email($email) ?: null,
            ]);
            $linkId = (int) db()->lastInsertId();
            $subject = 'Approval needed: ' . $voucher['voucher_no'] . ' - ' . $voucher['company_name'];
            $html = approval_email_html($voucher, $token);
            $result = send_app_email($email, $subject, function_exists('branded_email_html') ? branded_email_html($subject, $html) : $html);
            if (empty($result['ok'])) {
                db()->prepare('UPDATE approval_links SET send_error = :e WHERE id = :id')
                    ->execute(['e' => mb_substr((string) ($result['error'] ?? 'not sent'), 0, 500), 'id' => $linkId]);
            }
            $count++;
        }
    }

    return $count;
}

function approval_link(string $token, string $action): string
{
    return site_url('account', 'approve.php?t=' . $token . '&do=' . $action);
}

function approval_email_html(array $voucher, string $token): string
{
    $rows = '';
    foreach (approval_voucher_lines((int) $voucher['id']) as $line) {
        $isDebit = $line['entry_type'] === 'debit';
        $rows .= '<tr><td style="padding:6px 8px;border-bottom:1px solid #eef2f7">' . e((string) $line['ledger_name'])
            . (!empty($line['memo']) ? '<br><span style="color:#667;font-size:12px">' . e((string) $line['memo']) . '</span>' : '') . '</td>'
            . '<td style="padding:6px 8px;border-bottom:1px solid #eef2f7;text-align:right">' . ($isDebit ? number_format((float) $line['amount'], 2) : '') . '</td>'
            . '<td style="padding:6px 8px;border-bottom:1px solid #eef2f7;text-align:right">' . (!$isDebit ? number_format((float) $line['amount'], 2) : '') . '</td></tr>';
    }
    $type = ucfirst(str_replace('_', ' ', (string) $voucher['voucher_type']));
    $button = 'display:inline-block;padding:11px 26px;border-radius:8px;color:#ffffff;text-decoration:none;font-weight:bold;margin-right:10px';

    return '<p style="margin:0 0 10px"><strong>' . e((string) $voucher['company_name']) . '</strong><br>'
        . e($type) . ' <strong>' . e((string) $voucher['voucher_no']) . '</strong>, ' . e((string) $voucher['voucher_date'])
        . '<br>Amount: <strong>Rs ' . number_format((float) $voucher['total_amount'], 2) . '</strong></p>'
        . (!empty($voucher['narration']) ? '<p style="margin:0 0 12px;color:#334">' . nl2br(e((string) $voucher['narration'])) . '</p>' : '')
        . ($rows !== '' ? '<table style="width:100%;border-collapse:collapse;font-size:14px;margin-bottom:18px"><thead><tr>'
            . '<th style="text-align:left;padding:6px 8px;background:#f4f7fb">Ledger</th><th style="text-align:right;padding:6px 8px;background:#f4f7fb">Debit</th>'
            . '<th style="text-align:right;padding:6px 8px;background:#f4f7fb">Credit</th></tr></thead><tbody>' . $rows . '</tbody></table>' : '')
        . '<p style="margin:0 0 16px">'
        . '<a href="' . e(approval_link($token, 'approve')) . '" style="' . $button . ';background:#15803d">Approve</a>'
        . '<a href="' . e(approval_link($token, 'reject')) . '" style="' . $button . ';background:#b91c1c">Reject</a></p>'
        . '<p style="margin:0;color:#667;font-size:12px">Each button opens a page that asks you to confirm. '
        . 'The buttons work for ' . APPROVAL_LINK_DAYS . ' days and only for this voucher. Do not forward this email.</p>';
}

/** The emailed link a token belongs to, if it is still good. */
function approval_link_row(string $token): ?array
{
    if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
        return null;
    }
    approval_ensure_schema();
    $stmt = db()->prepare('SELECT * FROM approval_links WHERE token_hash = :h LIMIT 1');
    $stmt->execute(['h' => hash('sha256', $token)]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    return $row ?: null;
}
