<?php
declare(strict_types=1);

/**
 * WhatsApp: the firm runs the business from its phone.
 *
 * The firm's WhatsApp Business number is connected through Meta's WhatsApp
 * Cloud API. Two things happen:
 *
 *   Out  - wa_dispatch() runs every minute (cron) and after every webhook. It
 *          looks for what is new since it last looked - client messages,
 *          tickets, website enquiries, staff task updates, vouchers waiting for
 *          approval, tasks newly assigned to staff - and sends each to whoever
 *          should hear about it: the admin's own WhatsApp, the assigned staff
 *          member, or the client.
 *
 *   In   - Meta posts every message sent to the business number to
 *          whatsapp-webhook.php, which hands it to wa_handle_webhook(). A
 *          swipe-reply to one of our notifications carries the id of that
 *          notification, so the app knows what is being answered: the admin's
 *          reply to a client message goes into that client's conversation (and
 *          on to the client), "APPROVE" on an approval request approves the
 *          voucher, "DONE" from staff on a task assignment completes the task.
 *          A client who just writes to the number lands in their portal
 *          conversation.
 *
 * Everything the app sends or receives is kept in whatsapp_messages. The
 * module only reads the existing tables to find what is new, and writes to
 * them through the same statements the portal pages use. It never changes
 * accounting data except to approve or reject a voucher the admin explicitly
 * answered APPROVE or REJECT to, and that goes through voucher_billing_approve(),
 * the same function the Audit Trail's Approve button calls.
 *
 * Settings: .env holds the Meta credentials (WHATSAPP_TOKEN,
 * WHATSAPP_PHONE_NUMBER_ID, WHATSAPP_VERIFY_TOKEN, WHATSAPP_APP_SECRET); the
 * admin site's WhatsApp page holds the rest in the settings table.
 */

require_once __DIR__ . '/approvals.php';

const WA_GRAPH_VERSION = 'v21.0';
const WA_SOURCES = ['messages', 'support_tickets', 'support_ticket_messages', 'contacts', 'activity_logs', 'task_assignment_events', 'vouchers'];

// ---------------------------------------------------------------------------
// Configuration
// ---------------------------------------------------------------------------

function wa_env(string $key): string
{
    return trim((string) env($key, ''));
}

/** Simulation mode: nothing goes to Meta; used to test on a laptop. */
function wa_simulating(): bool
{
    return in_array(strtolower(wa_env('WHATSAPP_SIMULATE')), ['1', 'true', 'yes', 'on'], true);
}

/** The Meta credentials are present. */
function wa_ready(): bool
{
    return wa_simulating() || (wa_env('WHATSAPP_TOKEN') !== '' && wa_env('WHATSAPP_PHONE_NUMBER_ID') !== '');
}

/** Switched on in the admin site, and able to send. */
function wa_enabled(): bool
{
    return wa_ready() && wa_setting('whatsapp_enabled', '0') === '1';
}

/**
 * Installation-wide settings, read straight from the table: the dispatcher runs
 * from cron with no signed-in user and no company, where setting() would
 * resolve the wrong scope.
 */
function wa_setting(string $key, string $default = ''): string
{
    $stmt = db()->prepare('SELECT setting_value FROM settings WHERE company_id = 0 AND setting_key = :k LIMIT 1');
    $stmt->execute(['k' => $key]);
    $value = $stmt->fetchColumn();

    return $value === false || $value === null ? $default : (string) $value;
}

function wa_setting_put(string $key, string $value): void
{
    db()->prepare('INSERT INTO settings (company_id, setting_key, setting_value) VALUES (0, :k, :v)
        ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)')->execute(['k' => $key, 'v' => $value]);
}

/** Which kinds of notice go out. All on unless switched off on the settings page. */
function wa_notify_on(string $kind): bool
{
    return wa_setting('whatsapp_notify_' . $kind, '1') === '1';
}

function wa_ensure_schema(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    db()->exec("CREATE TABLE IF NOT EXISTS `whatsapp_messages` (
        `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
        `direction` ENUM('in','out') NOT NULL,
        `wa_message_id` VARCHAR(160) DEFAULT NULL,
        `phone` VARCHAR(32) NOT NULL,
        `user_id` INT UNSIGNED DEFAULT NULL,
        `body` TEXT DEFAULT NULL,
        `context_wa_id` VARCHAR(160) DEFAULT NULL,
        `related_type` VARCHAR(40) DEFAULT NULL,
        `related_id` INT UNSIGNED DEFAULT NULL,
        `kind` VARCHAR(40) DEFAULT NULL,
        `status` VARCHAR(20) NOT NULL DEFAULT 'new',
        `error` VARCHAR(500) DEFAULT NULL,
        `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`),
        UNIQUE KEY `uq_wa_message_id` (`wa_message_id`),
        KEY `idx_wa_phone` (`phone`, `direction`, `created_at`),
        KEY `idx_wa_related` (`related_type`, `related_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

// ---------------------------------------------------------------------------
// Phone numbers and people
// ---------------------------------------------------------------------------

/**
 * A number as WhatsApp writes it: country code and digits, no plus. A
 * ten-digit Nepali mobile (98..., 97...) gets 977 in front, which is how the
 * firm's staff and clients usually type their numbers in.
 */
function wa_phone(string $raw): string
{
    $digits = (string) preg_replace('/\D+/', '', $raw);
    if (str_starts_with($digits, '00')) {
        $digits = substr($digits, 2);
    }
    if (strlen($digits) === 11 && str_starts_with($digits, '0')) {
        $digits = substr($digits, 1);
    }
    if (strlen($digits) === 10 && str_starts_with($digits, '9')) {
        $digits = '977' . $digits;
    }

    return strlen($digits) >= 8 && strlen($digits) <= 15 ? $digits : '';
}

/** The admin numbers that receive the firm's notices, as a list. */
function wa_admin_numbers(): array
{
    $numbers = [];
    foreach (preg_split('/[\s,;]+/', wa_setting('whatsapp_admin_numbers', '')) ?: [] as $raw) {
        $phone = wa_phone((string) $raw);
        if ($phone !== '') {
            $numbers[$phone] = true;
        }
    }

    return array_map('strval', array_keys($numbers));
}

function wa_is_admin_phone(string $phone): bool
{
    return in_array(wa_phone($phone), wa_admin_numbers(), true);
}

/**
 * The person who owns a WhatsApp number: matched on users.phone first, then
 * on a client's contact number. Active accounts only. When two accounts share
 * a number, an admin wins over staff over a client.
 */
function wa_user_by_phone(string $phone): ?array
{
    $phone = wa_phone($phone);
    if ($phone === '') {
        return null;
    }
    $rank = ['admin' => 0, 'staff' => 1, 'customer' => 2];
    $best = null;
    $rows = db()->query("SELECT u.id, u.name, u.email, u.role, u.phone, u.company_id, cp.contact_number
        FROM users u
        LEFT JOIN client_profiles cp ON cp.user_id = u.id
        WHERE u.status = 'active' AND (COALESCE(u.phone, '') <> '' OR COALESCE(cp.contact_number, '') <> '')")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $row) {
        $matches = wa_phone((string) ($row['phone'] ?? '')) === $phone
            || wa_phone((string) ($row['contact_number'] ?? '')) === $phone;
        if (!$matches) {
            continue;
        }
        if ($best === null || ($rank[$row['role']] ?? 9) < ($rank[$best['role']] ?? 9)) {
            $best = $row;
        }
    }

    return $best;
}

/** A user's WhatsApp number, from their profile or their client record. */
function wa_user_phone(int $userId): string
{
    if ($userId <= 0) {
        return '';
    }
    $stmt = db()->prepare("SELECT u.phone, cp.contact_number FROM users u
        LEFT JOIN client_profiles cp ON cp.user_id = u.id
        WHERE u.id = :id AND u.status = 'active' LIMIT 1");
    $stmt->execute(['id' => $userId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return '';
    }
    $phone = wa_phone((string) ($row['phone'] ?? ''));

    return $phone !== '' ? $phone : wa_phone((string) ($row['contact_number'] ?? ''));
}

/**
 * Who the admin's WhatsApp replies are posted as: the admin account with that
 * number, else the Super Admin.
 */
function wa_admin_user_id(string $phone): int
{
    $user = wa_user_by_phone($phone);
    if ($user && $user['role'] === 'admin') {
        return (int) $user['id'];
    }
    $id = db()->query("SELECT id FROM users WHERE role = 'admin' AND access_level = 'super_admin' AND status = 'active' ORDER BY id LIMIT 1")->fetchColumn();

    return (int) ($id ?: 0);
}

function wa_user_row(int $userId): ?array
{
    $stmt = db()->prepare('SELECT id, name, email, role, company_id FROM users WHERE id = :id LIMIT 1');
    $stmt->execute(['id' => $userId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    return $row ?: null;
}

// ---------------------------------------------------------------------------
// Sending
// ---------------------------------------------------------------------------

/** Meta's Graph API. In simulation the call is skipped and a fake id returned. */
function wa_api(array $payload): array
{
    if (wa_simulating()) {
        return ['ok' => true, 'id' => 'wamid.SIM.' . bin2hex(random_bytes(8)), 'error' => null];
    }
    $url = 'https://graph.facebook.com/' . WA_GRAPH_VERSION . '/' . rawurlencode(wa_env('WHATSAPP_PHONE_NUMBER_ID')) . '/messages';
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_HTTPHEADER => [
            'Authorization: Bearer ' . wa_env('WHATSAPP_TOKEN'),
            'Content-Type: application/json',
        ],
        CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
    ]);
    $raw = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);
    curl_close($ch);

    if ($raw === false) {
        return ['ok' => false, 'id' => null, 'error' => 'Network: ' . $curlError];
    }
    $data = json_decode((string) $raw, true);
    $id = $data['messages'][0]['id'] ?? null;
    if ($status >= 200 && $status < 300 && is_string($id)) {
        return ['ok' => true, 'id' => $id, 'error' => null];
    }
    $message = (string) ($data['error']['message'] ?? ('HTTP ' . $status));
    $details = (string) ($data['error']['error_data']['details'] ?? '');

    return ['ok' => false, 'id' => null, 'error' => trim($message . ($details !== '' ? ' - ' . $details : ''))];
}

/**
 * WhatsApp lets a business send free text only within 24 hours of the
 * person's last message to it. Outside that window only an approved template
 * may open the conversation.
 */
function wa_window_open(string $phone): bool
{
    $stmt = db()->prepare("SELECT 1 FROM whatsapp_messages WHERE phone = :p AND direction = 'in'
        AND created_at >= (NOW() - INTERVAL 23 HOUR) LIMIT 1");
    $stmt->execute(['p' => $phone]);

    return (bool) $stmt->fetchColumn();
}

/**
 * Send a message and record it. Inside the 24-hour window it goes as plain
 * text; outside it, through the template named on the settings page, whose
 * one variable carries the text (templates allow no line breaks, so they
 * become " | ").
 *
 * @return array{ok: bool, id: ?string, error: ?string, row_id: int}
 */
function wa_send(string $to, string $text, ?string $relatedType = null, ?int $relatedId = null, ?int $userId = null, string $kind = 'notice'): array
{
    wa_ensure_schema();
    $phone = wa_phone($to);
    $text = trim($text);
    if ($phone === '' || $text === '') {
        return ['ok' => false, 'id' => null, 'error' => 'No number or no text.', 'row_id' => 0];
    }
    if (mb_strlen($text) > 3800) {
        $text = mb_substr($text, 0, 3790) . '...';
    }

    $template = wa_setting('whatsapp_template_name', '');
    if (wa_window_open($phone) || $template === '') {
        $payload = [
            'messaging_product' => 'whatsapp',
            'to' => $phone,
            'type' => 'text',
            'text' => ['preview_url' => false, 'body' => $text],
        ];
        $sentAs = 'text';
    } else {
        $flat = trim((string) preg_replace(['/\s*\R+\s*/u', '/[ \t]{4,}/'], [' | ', '   '], $text));
        if (mb_strlen($flat) > 900) {
            $flat = mb_substr($flat, 0, 890) . '...';
        }
        $payload = [
            'messaging_product' => 'whatsapp',
            'to' => $phone,
            'type' => 'template',
            'template' => [
                'name' => $template,
                'language' => ['code' => wa_setting('whatsapp_template_lang', 'en')],
                'components' => [[
                    'type' => 'body',
                    'parameters' => [['type' => 'text', 'text' => $flat]],
                ]],
            ],
        ];
        $sentAs = 'template';
    }

    $result = wa_api($payload);
    db()->prepare('INSERT INTO whatsapp_messages (direction, wa_message_id, phone, user_id, body, related_type, related_id, kind, status, error)
        VALUES (\'out\', :wid, :phone, :uid, :body, :rtype, :rid, :kind, :status, :error)')->execute([
        'wid' => $result['id'],
        'phone' => $phone,
        'uid' => $userId,
        'body' => $text,
        'rtype' => $relatedType,
        'rid' => $relatedId,
        'kind' => $kind . ':' . $sentAs,
        'status' => $result['ok'] ? 'sent' : 'failed',
        'error' => $result['ok'] ? null : mb_substr((string) $result['error'], 0, 500),
    ]);
    $result['row_id'] = (int) db()->lastInsertId();

    return $result;
}

/** One notice to every admin number. Returns how many WhatsApp accepted. */
function wa_send_admins(string $text, string $relatedType, int $relatedId, ?string $exceptPhone = null): int
{
    $accepted = 0;
    foreach (wa_admin_numbers() as $phone) {
        if ($exceptPhone !== null && $phone === wa_phone($exceptPhone)) {
            continue;
        }
        $accepted += wa_send($phone, $text, $relatedType, $relatedId, null, 'notice')['ok'] ? 1 : 0;
    }

    return $accepted;
}

/**
 * A client's message to the staff member who looks after that client, when
 * switched on. Not to a staff member who is also on the admin list: they
 * already have it.
 */
function wa_send_staff(int $staffId, string $text, string $relatedType, int $relatedId): int
{
    if ($staffId <= 0 || !wa_notify_on('staffchat')) {
        return 0;
    }
    $phone = wa_user_phone($staffId);
    if ($phone === '' || in_array($phone, wa_admin_numbers(), true)) {
        return 0;
    }
    wa_send($phone, $text, $relatedType, $relatedId, $staffId, 'notice');

    return 1;
}

function wa_send_user(int $userId, string $text, string $relatedType, int $relatedId): void
{
    $phone = wa_user_phone($userId);
    if ($phone !== '') {
        wa_send($phone, $text, $relatedType, $relatedId, $userId, 'notice');
    }
}

/**
 * Every notice opens with its kind, so one chat still reads at a glance and
 * WhatsApp's search finds them all: search APPROVAL, ENQUIRY, CLIENT...
 * (WhatsApp shows *word* in bold.)
 */
function wa_tag(string $kind): string
{
    return match ($kind) {
        'approval' => "\u{2705} *APPROVAL*",
        'enquiry' => "\u{1F310} *ENQUIRY*",
        'client' => "\u{1F4AC} *CLIENT*",
        'ticket' => "\u{1F3AB} *TICKET*",
        'staff' => "\u{1F477} *STAFF*",
        'task' => "\u{1F4CB} *TASK*",
        'number' => "\u{1F4F1} *NEW NUMBER*",
        default => '',
    } . "\n";
}

function wa_clip(string $text, int $max = 1200): string
{
    $text = trim($text);

    return mb_strlen($text) > $max ? mb_substr($text, 0, $max - 3) . '...' : $text;
}

// ---------------------------------------------------------------------------
// Out: what is new since last time
// ---------------------------------------------------------------------------

/**
 * Where each source was read up to. The first run only records today's last
 * row, so switching WhatsApp on does not replay years of history.
 */
function wa_cursor(string $source): int
{
    return (int) wa_setting('whatsapp_cursor_' . $source, '-1');
}

function wa_cursor_put(string $source, int $id): void
{
    wa_setting_put('whatsapp_cursor_' . $source, (string) $id);
}

function wa_cursors_start(): void
{
    foreach (WA_SOURCES as $source) {
        if (wa_cursor($source) >= 0) {
            continue;
        }
        $max = table_exists($source) ? (int) db()->query("SELECT COALESCE(MAX(id), 0) FROM `$source`")->fetchColumn() : 0;
        wa_cursor_put($source, $max);
    }
}

/**
 * Send everything new. Safe to call often: a database lock keeps two runs
 * (cron and a webhook, say) from sending the same notice twice.
 *
 * @return array<string,int> notices sent per source
 */
function wa_dispatch(): array
{
    $whatsappOn = wa_enabled();
    if (!$whatsappOn && !approval_email_on()) {
        return [];
    }
    wa_ensure_schema();
    approval_ensure_schema();
    $lock = db()->query("SELECT GET_LOCK('mbca_whatsapp_dispatch', 0)")->fetchColumn();
    if ((int) $lock !== 1) {
        return [];
    }
    $sent = [];
    try {
        wa_cursors_start();
        if ($whatsappOn) {
            $sent['messages'] = wa_dispatch_messages();
            $sent['support_tickets'] = wa_dispatch_new_tickets();
            $sent['support_ticket_messages'] = wa_dispatch_ticket_messages();
            $sent['contacts'] = wa_dispatch_contacts();
            $sent['activity_logs'] = wa_dispatch_task_updates();
            $sent['task_assignment_events'] = wa_dispatch_assignments();
            $sent['vouchers'] = wa_dispatch_approvals();
        } else {
            // Not sending on WhatsApp: keep its place at today, so switching it on
            // later does not send everything that happened while it was off.
            wa_cursors_skip_to_now();
        }
        $sent['approval_emails'] = approval_dispatch_email();
        wa_setting_put('whatsapp_last_dispatch', date('Y-m-d H:i:s'));
    } finally {
        db()->query("SELECT RELEASE_LOCK('mbca_whatsapp_dispatch')");
    }

    return $sent;
}

/** Every WhatsApp source but approvals moves to its newest row. */
function wa_cursors_skip_to_now(): void
{
    foreach (WA_SOURCES as $source) {
        if ($source === 'vouchers' || !table_exists($source)) {
            continue;
        }
        wa_cursor_put($source, (int) db()->query("SELECT COALESCE(MAX(id), 0) FROM `$source`")->fetchColumn());
    }
}

/** Rows after the cursor, oldest first; the cursor moves as each is handled. */
function wa_new_rows(string $source, string $sql): array
{
    $stmt = db()->prepare($sql);
    $stmt->execute(['after' => wa_cursor($source)]);

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/** Portal conversation messages: clients' go to the admin, the firm's go to the client. */
function wa_dispatch_messages(): int
{
    $count = 0;
    $rows = wa_new_rows('messages', 'SELECT m.id, m.thread_id, m.sender_id, m.body, m.attachment_name,
            t.subject, t.client_id, u.name AS sender_name, u.role AS sender_role,
            cp.organization_name, cp.assigned_staff_user_id
        FROM messages m
        INNER JOIN message_threads t ON t.id = m.thread_id
        LEFT JOIN users u ON u.id = m.sender_id
        LEFT JOIN client_profiles cp ON cp.id = t.client_id
        WHERE m.id > :after' . (chat_messages_ready() ? ' AND m.deleted_at IS NULL AND m.view_request_id IS NULL' : '') . ' ORDER BY m.id LIMIT 100');
    foreach ($rows as $row) {
        $body = wa_clip((string) $row['body']) . (!empty($row['attachment_name']) ? "\n[Attachment: " . $row['attachment_name'] . ']' : '');
        $who = trim((string) ($row['organization_name'] ?: $row['sender_name']));
        if ($row['sender_role'] === 'customer') {
            if (wa_notify_on('messages')) {
                wa_send_admins(wa_tag('client') . "Message from {$who}\n({$row['subject']})\n\n{$body}\n\nSwipe-reply to answer.", 'thread', (int) $row['thread_id']);
                $count++;
            }
            $count += wa_send_staff((int) $row['assigned_staff_user_id'], wa_tag('client') . "Message from {$who}\n({$row['subject']})\n\n{$body}\n\nSwipe-reply to answer the client.", 'thread', (int) $row['thread_id']);
        } else {
            if (wa_notify_on('clients')) {
                // To the client people in the conversation, never back to the sender.
                $participants = db()->prepare("SELECT p.user_id FROM message_thread_participants p
                    INNER JOIN users u ON u.id = p.user_id
                    WHERE p.thread_id = :t AND u.role = 'customer' AND p.user_id <> :s");
                $participants->execute(['t' => $row['thread_id'], 's' => (int) $row['sender_id']]);
                foreach ($participants->fetchAll(PDO::FETCH_COLUMN) as $clientUserId) {
                    wa_send_user((int) $clientUserId, wa_firm_name() . "\n({$row['subject']})\n\n{$body}", 'thread', (int) $row['thread_id']);
                    $count++;
                }
            }
            // Staff writing to a client: the admin sees it too. One-to-one
            // chats between two people of the team are private.
            $private = empty($row['client_id']) && (string) $row['subject'] === 'Direct message';
            if ($row['sender_role'] === 'staff' && !$private && wa_notify_on('messages')) {
                wa_send_admins(wa_tag('staff') . "{$row['sender_name']} wrote to {$who}\n({$row['subject']})\n\n{$body}", 'thread', (int) $row['thread_id']);
            }
        }
        wa_cursor_put('messages', (int) $row['id']);
    }

    return $count;
}

function wa_dispatch_new_tickets(): int
{
    if (!table_exists('support_tickets')) {
        return 0;
    }
    $count = 0;
    $rows = wa_new_rows('support_tickets', 'SELECT st.id, st.ticket_no, st.subject, st.description, st.priority, st.assigned_staff_user_id,
            cp.organization_name, u.name AS client_name
        FROM support_tickets st
        LEFT JOIN client_profiles cp ON cp.id = st.client_id
        LEFT JOIN users u ON u.id = cp.user_id
        WHERE st.id > :after ORDER BY st.id LIMIT 100');
    foreach ($rows as $row) {
        if (wa_notify_on('tickets')) {
            $who = trim((string) ($row['organization_name'] ?: $row['client_name']));
            $priority = in_array($row['priority'], ['high', 'urgent'], true) ? ' [' . strtoupper((string) $row['priority']) . ']' : '';
            $text = "New ticket {$row['ticket_no']}{$priority} from {$who}\n{$row['subject']}\n\n" . wa_clip((string) $row['description']) . "\n\nSwipe-reply to answer.";
            wa_send_admins(wa_tag('ticket') . $text, 'ticket', (int) $row['id']);
            $count++;
            $count += wa_send_staff((int) $row['assigned_staff_user_id'], wa_tag('ticket') . $text, 'ticket', (int) $row['id']);
        }
        wa_cursor_put('support_tickets', (int) $row['id']);
    }

    return $count;
}

function wa_dispatch_ticket_messages(): int
{
    if (!table_exists('support_ticket_messages')) {
        return 0;
    }
    $count = 0;
    $rows = wa_new_rows('support_ticket_messages', 'SELECT sm.id, sm.ticket_id, sm.sender_id, sm.body, sm.attachment_name,
            st.ticket_no, st.subject, st.assigned_staff_user_id, cp.user_id AS client_user_id, cp.organization_name,
            u.name AS sender_name, u.role AS sender_role
        FROM support_ticket_messages sm
        INNER JOIN support_tickets st ON st.id = sm.ticket_id
        LEFT JOIN client_profiles cp ON cp.id = st.client_id
        LEFT JOIN users u ON u.id = sm.sender_id
        WHERE sm.id > :after ORDER BY sm.id LIMIT 100');
    foreach ($rows as $row) {
        $body = wa_clip((string) $row['body']) . (!empty($row['attachment_name']) ? "\n[Attachment: " . $row['attachment_name'] . ']' : '');
        if ($row['sender_role'] === 'customer') {
            if (wa_notify_on('tickets')) {
                $who = trim((string) ($row['organization_name'] ?: $row['sender_name']));
                wa_send_admins(wa_tag('ticket') . "Ticket {$row['ticket_no']} - {$who}\n{$row['subject']}\n\n{$body}\n\nSwipe-reply to answer.", 'ticket', (int) $row['ticket_id']);
                $count++;
            }
            $count += wa_send_staff((int) $row['assigned_staff_user_id'], wa_tag('ticket') . "Ticket {$row['ticket_no']} - {$who}\n{$row['subject']}\n\n{$body}\n\nSwipe-reply to answer the client.", 'ticket', (int) $row['ticket_id']);
        } elseif (wa_notify_on('clients') && (int) $row['client_user_id'] > 0 && (int) $row['client_user_id'] !== (int) $row['sender_id']) {
            wa_send_user((int) $row['client_user_id'], wa_firm_name() . " - ticket {$row['ticket_no']}\n{$row['subject']}\n\n{$body}", 'ticket', (int) $row['ticket_id']);
            $count++;
        }
        wa_cursor_put('support_ticket_messages', (int) $row['id']);
    }

    return $count;
}

function wa_dispatch_contacts(): int
{
    $count = 0;
    $rows = wa_new_rows('contacts', 'SELECT id, name, email, subject, message FROM contacts WHERE id > :after ORDER BY id LIMIT 100');
    foreach ($rows as $row) {
        if (wa_notify_on('contacts')) {
            $accepted = wa_send_admins(wa_tag('enquiry') . "Website enquiry from {$row['name']} <{$row['email']}>\n{$row['subject']}\n\n" . wa_clip((string) $row['message']) . "\n\nSwipe-reply to answer by email.", 'contact', (int) $row['id']);
            wa_cursor_put('contacts', (int) $row['id']);
            if ($accepted === 0) {
                wa_email_enquiry((int) $row['id']);
            }
            $count++;
        }
        wa_cursor_put('contacts', (int) $row['id']);
    }

    return $count;
}

/**
 * WhatsApp did not take an enquiry (key expired, 24-hour rule, no network):
 * it goes by email instead, so nobody who writes to the firm is missed.
 * To the approval addresses, or the Super Admins when there are none.
 */
function wa_email_enquiry(int $contactId): void
{
    $stmt = db()->prepare('SELECT name, email, subject, message FROM contacts WHERE id = :id LIMIT 1');
    $stmt->execute(['id' => $contactId]);
    $contact = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$contact) {
        return;
    }
    $to = approval_email_addresses() ?: db()->query("SELECT email FROM users WHERE role = 'admin' AND access_level = 'super_admin' AND status = 'active'")->fetchAll(PDO::FETCH_COLUMN);
    $html = '<p><strong>' . e((string) $contact['name']) . '</strong> (<a href="mailto:' . e((string) $contact['email']) . '">' . e((string) $contact['email']) . '</a>) wrote on the website:</p>'
        . '<p><strong>' . e((string) $contact['subject']) . '</strong></p><p>' . nl2br(e((string) $contact['message'])) . '</p>'
        . '<p>This enquiry could not be sent to you on WhatsApp. To answer, write to the address above.</p>'
        . '<p>' . action_email_button('See all enquiries', site_url('admin', 'platform/website-messages.php')) . '</p>';
    $sent = false;
    foreach ($to as $email) {
        $result = action_email_send((string) $email, 'Website enquiry from ' . $contact['name'], 'Website enquiry', $html);
        $sent = !empty($result['ok']) || $sent;
    }
    if ($sent) {
        db()->prepare("UPDATE whatsapp_messages SET error = LEFT(CONCAT(COALESCE(error, 'Not sent'), '. Sent by email instead.'), 500)
            WHERE related_type = 'contact' AND related_id = :id AND direction = 'out' AND status = 'failed' AND kind LIKE 'notice:%'")->execute(['id' => $contactId]);
    }
}

/** Progress, notes and completions staff record on a task. */
function wa_dispatch_task_updates(): int
{
    $count = 0;
    $rows = wa_new_rows('activity_logs', "SELECT a.id, a.entity_id AS task_id, a.action, a.details, a.actor_id,
            u.name AS actor_name, u.role AS actor_role,
            t.title, t.status, cp.user_id AS client_user_id, cp.organization_name
        FROM activity_logs a
        LEFT JOIN users u ON u.id = a.actor_id
        LEFT JOIN client_tasks t ON t.id = a.entity_id
        LEFT JOIN client_profiles cp ON cp.id = t.client_id
        WHERE a.id > :after AND a.entity_type = 'client_task' ORDER BY a.id LIMIT 200");
    foreach ($rows as $row) {
        $isUpdate = in_array($row['action'], ['progress_updated', 'submitted', 'completed', 'whatsapp_note', 'started'], true);
        if ($isUpdate && $row['title'] !== null) {
            if ($row['actor_role'] === 'staff' && wa_notify_on('tasks')) {
                wa_send_admins(wa_tag('staff') . "Task update - {$row['title']} ({$row['organization_name']})\n{$row['actor_name']}: " . wa_clip((string) $row['details'], 800) . "\n\nSwipe-reply to answer {$row['actor_name']}.", 'task', (int) $row['task_id']);
                $count++;
            }
            if ($row['action'] === 'completed' && wa_notify_on('clients') && (int) $row['client_user_id'] > 0) {
                wa_send_user((int) $row['client_user_id'], wa_firm_name() . "\nYour work \"{$row['title']}\" is completed. Thank you.", 'task', (int) $row['task_id']);
                $count++;
            }
        }
        wa_cursor_put('activity_logs', (int) $row['id']);
    }

    return $count;
}

/** A task newly given to a staff member. */
function wa_dispatch_assignments(): int
{
    if (!table_exists('task_assignment_events')) {
        return 0;
    }
    $count = 0;
    $rows = wa_new_rows('task_assignment_events', "SELECT e.id, e.task_id, e.to_user_id, e.note,
            t.title, t.due_date, t.priority, t.description, cp.organization_name
        FROM task_assignment_events e
        INNER JOIN client_tasks t ON t.id = e.task_id
        LEFT JOIN client_profiles cp ON cp.id = t.client_id
        WHERE e.id > :after AND e.event_type IN ('assigned', 'replaced') ORDER BY e.id LIMIT 100");
    foreach ($rows as $row) {
        if (wa_notify_on('staff') && (int) $row['to_user_id'] > 0) {
            $due = !empty($row['due_date']) ? "\nDue: " . $row['due_date'] : '';
            $note = trim((string) ($row['note'] ?? '')) !== '' ? "\nNote: " . wa_clip((string) $row['note'], 400) : '';
            $text = wa_tag('task') . "New task for you (T{$row['task_id']})\n{$row['title']} - {$row['organization_name']}{$due}{$note}\n\n"
                . "Swipe-reply to this message:\nSTARTED - when you begin\n50% - progress\nDONE - when finished\nor type a note.";
            wa_send_user((int) $row['to_user_id'], $text, 'task', (int) $row['task_id']);
            $count++;
        }
        wa_cursor_put('task_assignment_events', (int) $row['id']);
    }

    return $count;
}

/**
 * Vouchers waiting for approval. Not by cursor: a voucher written as a draft
 * last week and submitted today is new today. Each is sent once.
 */
function wa_dispatch_approvals(): int
{
    if (!wa_notify_on('approvals')) {
        return 0;
    }
    $count = 0;
    foreach (approval_pending_for_firm('whatsapp') as $voucher) {
        $text = wa_tag('approval') . "Approval needed - {$voucher['company_name']}\n"
            . ucfirst(str_replace('_', ' ', (string) $voucher['voucher_type'])) . " {$voucher['voucher_no']}, {$voucher['voucher_date']}\n"
            . 'Amount: Rs ' . number_format((float) $voucher['total_amount'], 2) . "\n"
            . wa_clip((string) ($voucher['narration'] ?? ''), 300) . "\n\n"
            . "Swipe-reply APPROVE, or REJECT and the reason.";
        wa_send_admins($text, 'voucher', (int) $voucher['id']);
        $count++;
    }

    return $count;
}

// ---------------------------------------------------------------------------
// In: the webhook
// ---------------------------------------------------------------------------

/** Meta signs each post with the app secret; anything unsigned is refused. */
function wa_signature_ok(string $rawBody, string $header): bool
{
    $secret = wa_env('WHATSAPP_APP_SECRET');
    if ($secret === '') {
        return wa_simulating();
    }
    if (!str_starts_with($header, 'sha256=')) {
        return false;
    }

    return hash_equals('sha256=' . hash_hmac('sha256', $rawBody, $secret), $header);
}

function wa_handle_webhook(array $payload): void
{
    wa_ensure_schema();
    foreach ((array) ($payload['entry'] ?? []) as $entry) {
        foreach ((array) ($entry['changes'] ?? []) as $change) {
            $value = (array) ($change['value'] ?? []);
            foreach ((array) ($value['statuses'] ?? []) as $status) {
                wa_record_status((array) $status);
            }
            $names = [];
            foreach ((array) ($value['contacts'] ?? []) as $contact) {
                $names[(string) ($contact['wa_id'] ?? '')] = (string) ($contact['profile']['name'] ?? '');
            }
            foreach ((array) ($value['messages'] ?? []) as $message) {
                $message = (array) $message;
                try {
                    wa_handle_inbound($message, $names[(string) ($message['from'] ?? '')] ?? '');
                } catch (Throwable $exception) {
                    error_log('whatsapp inbound: ' . $exception->getMessage());
                }
            }
        }
    }
    wa_setting_put('whatsapp_last_webhook', date('Y-m-d H:i:s'));
}

/** Delivered, read or failed: kept on the message it belongs to. */
function wa_record_status(array $status): void
{
    $id = (string) ($status['id'] ?? '');
    $state = (string) ($status['status'] ?? '');
    if ($id === '' || $state === '') {
        return;
    }
    $error = null;
    if ($state === 'failed') {
        $error = mb_substr((string) ($status['errors'][0]['title'] ?? $status['errors'][0]['message'] ?? 'Failed'), 0, 500);
    }
    // Meta may report the same failure twice; only the first one counts.
    $update = db()->prepare("UPDATE whatsapp_messages SET status = :s, error = COALESCE(:e, error) WHERE wa_message_id = :id AND direction = 'out' AND status <> 'failed'");
    $update->execute(['s' => $state, 'e' => $error, 'id' => $id]);
    if ($state !== 'failed' || $update->rowCount() === 0) {
        return;
    }
    // An enquiry WhatsApp accepted first and then failed to deliver to every admin.
    $stmt = db()->prepare("SELECT related_id FROM whatsapp_messages WHERE wa_message_id = :id AND related_type = 'contact' AND kind LIKE 'notice:%'");
    $stmt->execute(['id' => $id]);
    $contactId = (int) $stmt->fetchColumn();
    if ($contactId > 0) {
        $stmt = db()->prepare("SELECT COUNT(*) FROM whatsapp_messages WHERE related_type = 'contact' AND related_id = :c AND direction = 'out' AND kind LIKE 'notice:%' AND status <> 'failed'");
        $stmt->execute(['c' => $contactId]);
        if ((int) $stmt->fetchColumn() === 0) {
            wa_email_enquiry($contactId);
        }
    }
}

/** The words of a message, whatever kind it is. */
function wa_message_text(array $message): string
{
    $type = (string) ($message['type'] ?? '');

    return trim(match ($type) {
        'text' => (string) ($message['text']['body'] ?? ''),
        'button' => (string) ($message['button']['text'] ?? ''),
        'interactive' => (string) ($message['interactive']['button_reply']['title'] ?? $message['interactive']['list_reply']['title'] ?? ''),
        'image', 'video', 'document' => '[' . $type . ' sent on WhatsApp]' . (!empty($message[$type]['caption']) ? ' ' . $message[$type]['caption'] : ''),
        'audio' => '[voice message sent on WhatsApp]',
        'location' => '[location sent on WhatsApp]',
        default => '[' . ($type !== '' ? $type : 'message') . ' sent on WhatsApp]',
    });
}

function wa_handle_inbound(array $message, string $profileName): void
{
    $waId = (string) ($message['id'] ?? '');
    $phone = wa_phone((string) ($message['from'] ?? ''));
    if ($waId === '' || $phone === '') {
        return;
    }
    // Meta retries a webhook it thinks failed: each message is handled once.
    $seen = db()->prepare('SELECT 1 FROM whatsapp_messages WHERE wa_message_id = :id LIMIT 1');
    $seen->execute(['id' => $waId]);
    if ($seen->fetchColumn()) {
        return;
    }
    if (($message['type'] ?? '') === 'reaction') {
        return;
    }

    $text = wa_message_text($message);
    $contextId = (string) ($message['context']['id'] ?? '');
    $user = wa_user_by_phone($phone);

    db()->prepare('INSERT INTO whatsapp_messages (direction, wa_message_id, phone, user_id, body, context_wa_id, kind, status)
        VALUES (\'in\', :wid, :phone, :uid, :body, :ctx, :kind, \'received\')')->execute([
        'wid' => $waId,
        'phone' => $phone,
        'uid' => $user['id'] ?? null,
        'body' => $text,
        'ctx' => $contextId !== '' ? $contextId : null,
        'kind' => (string) ($message['type'] ?? 'text'),
    ]);
    $inboundId = (int) db()->lastInsertId();

    // What it answers: the notice it was swiped on.
    $original = null;
    if ($contextId !== '') {
        $find = db()->prepare("SELECT * FROM whatsapp_messages WHERE wa_message_id = :id AND direction = 'out' LIMIT 1");
        $find->execute(['id' => $contextId]);
        $original = $find->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    if (wa_is_admin_phone($phone)) {
        [$relatedType, $relatedId] = wa_route_admin($phone, $text, $original);
    } elseif ($user && $user['role'] === 'staff') {
        [$relatedType, $relatedId] = wa_route_staff($phone, $user, $text, $original);
    } elseif ($user && $user['role'] === 'customer') {
        [$relatedType, $relatedId] = wa_route_client($phone, $user, $text, $original, $inboundId, $profileName);
    } else {
        [$relatedType, $relatedId] = wa_route_unknown($phone, $text, $inboundId, $profileName, $user);
    }

    db()->prepare('UPDATE whatsapp_messages SET related_type = :t, related_id = :r, status = \'handled\' WHERE id = :id')
        ->execute(['t' => $relatedType, 'r' => $relatedId, 'id' => $inboundId]);

    if (!wa_is_admin_phone($phone) && !($user && $user['role'] === 'staff')) {
        wa_auto_reply($phone, $user ? (int) $user['id'] : null);
    }
}

/**
 * Anyone outside the firm who writes gets a quick "received" - once a day,
 * so a conversation is not answered by a robot after every line.
 */
function wa_auto_reply(string $phone, ?int $userId): void
{
    if (wa_setting('whatsapp_autoreply_on', '0') !== '1') {
        return;
    }
    $recent = db()->prepare("SELECT 1 FROM whatsapp_messages WHERE phone = :p AND direction = 'out' AND kind LIKE 'autoreply%'
        AND created_at >= (NOW() - INTERVAL 1 DAY) LIMIT 1");
    $recent->execute(['p' => $phone]);
    if ($recent->fetchColumn()) {
        return;
    }
    wa_send($phone, wa_autoreply_text(), null, null, $userId, 'autoreply');
}

function wa_autoreply_text(): string
{
    $text = trim(wa_setting('whatsapp_autoreply_text', ''));

    return $text !== '' ? $text : 'Thank you for contacting ' . wa_firm_name() . '. We have received your message and will reply shortly.';
}

/** Admin: a reply to a notice is sent where that notice came from. */
function wa_route_admin(string $phone, string $text, ?array $original): array
{
    $adminId = wa_admin_user_id($phone);
    if ($original === null || empty($original['related_type'])) {
        wa_send($phone, "To answer something, swipe right on its notice and reply to it.\nYour message was not sent to anyone.", null, null, $adminId, 'help');

        return [null, null];
    }
    $type = (string) $original['related_type'];
    $id = (int) $original['related_id'];

    switch ($type) {
        case 'thread':
            // An alert from before one-to-one chats became private.
            $outsider = db()->prepare("SELECT 1 FROM message_threads t WHERE t.id = :t AND t.client_id IS NULL AND t.subject = 'Direct message'
                AND NOT EXISTS (SELECT 1 FROM message_thread_participants p WHERE p.thread_id = t.id AND p.user_id = :u)");
            $outsider->execute(['t' => $id, 'u' => $adminId]);
            if ($outsider->fetchColumn()) {
                wa_send($phone, 'That is a private chat between two people, so your reply was not sent.', $type, $id, $adminId, 'ack');
                break;
            }
            wa_post_thread_message($id, $adminId, $text);
            wa_send($phone, 'Sent to the client.', $type, $id, $adminId, 'ack');
            break;
        case 'ticket':
            db()->prepare('INSERT INTO support_ticket_messages (ticket_id, sender_id, body) VALUES (:t, :s, :b)')
                ->execute(['t' => $id, 's' => $adminId, 'b' => $text]);
            db()->prepare("UPDATE support_tickets SET status = 'waiting_for_client' WHERE id = :id AND status IN ('open', 'assigned', 'in_progress')")
                ->execute(['id' => $id]);
            wa_send($phone, 'Reply added to the ticket and sent to the client.', $type, $id, $adminId, 'ack');
            break;
        case 'contact':
            wa_send($phone, wa_reply_contact($id, $text) ?? 'Emailed to the enquirer.', $type, $id, $adminId, 'ack');
            break;
        case 'voucher':
            wa_send($phone, wa_decide_voucher($id, $adminId, $text), $type, $id, $adminId, 'ack');
            break;
        case 'task':
            wa_send($phone, wa_admin_task_reply($id, $adminId, $text), $type, $id, $adminId, 'ack');
            break;
        case 'phone':
            $to = db()->prepare("SELECT phone FROM whatsapp_messages WHERE id = :id AND direction = 'in' LIMIT 1");
            $to->execute(['id' => $id]);
            $target = (string) ($to->fetchColumn() ?: '');
            if ($target !== '') {
                $result = wa_send($target, $text, 'phone', $id, null, 'reply');
                wa_send($phone, $result['ok'] ? 'Sent.' : 'Not sent: ' . $result['error'], 'phone', $id, $adminId, 'ack');
            }
            break;
        default:
            wa_send($phone, 'That notice cannot be answered from WhatsApp. Please use the portal.', null, null, $adminId, 'help');
    }

    return [$type, $id];
}

/** A message in a portal conversation, as the portal's own pages write one. */
function wa_post_thread_message(int $threadId, int $senderId, string $body): void
{
    db()->prepare('INSERT INTO messages (thread_id, sender_id, body) VALUES (:t, :s, :b)')
        ->execute(['t' => $threadId, 's' => $senderId, 'b' => $body]);
    db()->prepare('INSERT IGNORE INTO message_thread_participants (thread_id, user_id) VALUES (:t, :u)')
        ->execute(['t' => $threadId, 'u' => $senderId]);
    db()->prepare('UPDATE message_thread_participants SET last_read_at = NOW() WHERE thread_id = :t AND user_id = :u')
        ->execute(['t' => $threadId, 'u' => $senderId]);
    db()->prepare('UPDATE message_threads SET updated_at = NOW(), is_archived = 0 WHERE id = :t')->execute(['t' => $threadId]);
    notify_message_by_email($threadId, $senderId);
}

/** Website enquiry: the answer goes to the enquirer by email. Returns an error, or null. */
function wa_reply_contact(int $contactId, string $text): ?string
{
    $stmt = db()->prepare('SELECT name, email, subject, message FROM contacts WHERE id = :id LIMIT 1');
    $stmt->execute(['id' => $contactId]);
    $contact = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$contact) {
        return 'That enquiry no longer exists.';
    }
    if (!function_exists('send_app_email')) {
        require_once __DIR__ . '/mailer.php';
    }
    $subject = 'Re: ' . (string) $contact['subject'];
    $html = '<p>Dear ' . e((string) $contact['name']) . ',</p><p>' . nl2br(e($text)) . '</p>'
        . '<p>Regards,<br>' . e(wa_firm_name()) . '</p>'
        . '<hr><p style="color:#667">Your message:<br>' . nl2br(e((string) $contact['message'])) . '</p>';
    $result = send_app_email((string) $contact['email'], $subject, function_exists('branded_email_html') ? branded_email_html($subject, $html) : $html);
    if (empty($result['ok'])) {
        return 'Email not sent: ' . (string) ($result['error'] ?? 'unknown error');
    }
    db()->prepare("UPDATE contacts SET status = 'replied', replied_at = NOW() WHERE id = :id")->execute(['id' => $contactId]);

    return null;
}

/**
 * APPROVE or REJECT on an approval notice. The same checks and the same
 * posting as the Audit Trail's buttons; anything else is asked again.
 */
function wa_decide_voucher(int $voucherId, int $adminId, string $text): string
{
    $word = strtolower((string) preg_replace('/[^a-z]/i', '', strtok($text, " \n") ?: ''));
    $decision = match (true) {
        in_array($word, ['approve', 'approved', 'ok', 'yes'], true) => 'approve',
        in_array($word, ['reject', 'rejected', 'no'], true) => 'reject',
        default => '',
    };
    $voucher = approval_voucher($voucherId);
    if ($decision === '' && $voucher && $voucher['approval_state'] === 'pending_approval' && $voucher['status'] === 'draft') {
        return 'Nothing done. Reply APPROVE, or REJECT and the reason.';
    }
    $reason = $decision === 'reject' ? trim((string) preg_replace('/^\s*\S+\s*/u', '', $text)) : '';

    return approval_decide($voucherId, $adminId, $decision !== '' ? $decision : 'none', $reason, 'WhatsApp')['message'];
}

/** The admin answering a staff member's task update: it goes to the staff on the task. */
function wa_admin_task_reply(int $taskId, int $adminId, string $text): string
{
    $task = wa_task($taskId);
    if (!$task) {
        return 'That task no longer exists.';
    }
    $sent = 0;
    foreach (wa_task_staff_ids($taskId) as $staffId) {
        $phone = wa_user_phone($staffId);
        if ($phone !== '') {
            wa_send($phone, "Admin on T{$taskId} - {$task['title']}:\n{$text}", 'task', $taskId, $staffId, 'reply');
            $sent++;
        }
    }
    wa_log_activity('client_task', $taskId, 'admin_note', 'Admin (WhatsApp): ' . $text, $adminId, (int) $task['company_id']);

    return $sent > 0 ? 'Sent to the staff on the task.' : 'Noted on the task, but no staff on it has a WhatsApp number.';
}

/** Staff: progress, done, or a note on a task. */
function wa_route_staff(string $phone, array $user, string $text, ?array $original): array
{
    $staffId = (int) $user['id'];
    if ($original !== null && in_array($original['related_type'], ['thread', 'ticket'], true)) {
        return wa_staff_answer_client($phone, $staffId, $text, (string) $original['related_type'], (int) $original['related_id']);
    }
    $taskId = 0;
    if ($original !== null && $original['related_type'] === 'task') {
        $taskId = (int) $original['related_id'];
    } elseif (preg_match('/^\s*#?T(\d+)\b\s*(.*)$/isu', $text, $match)) {
        // "T123 done" works without swiping.
        $taskId = (int) $match[1];
        $text = trim($match[2]);
    }
    if ($taskId <= 0) {
        wa_send($phone, wa_staff_task_list($staffId), null, null, $staffId, 'help');

        return [null, null];
    }
    wa_send($phone, wa_staff_task_update($taskId, $staffId, $text), 'task', $taskId, $staffId, 'ack');

    return ['task', $taskId];
}

/**
 * Staff swipe-replying to a client's message: posted in the portal as the
 * staff member, and from there sent on to the client (and the admin sees it).
 * Only the staff member who looks after that client, or is in the
 * conversation or on the ticket, may answer.
 */
function wa_staff_answer_client(string $phone, int $staffId, string $text, string $type, int $id): array
{
    if ($type === 'thread') {
        $stmt = db()->prepare('SELECT t.id FROM message_threads t
            LEFT JOIN client_profiles cp ON cp.id = t.client_id
            LEFT JOIN message_thread_participants p ON p.thread_id = t.id AND p.user_id = :s1
            WHERE t.id = :id AND (cp.assigned_staff_user_id = :s2 OR p.id IS NOT NULL) LIMIT 1');
        $stmt->execute(['id' => $id, 's1' => $staffId, 's2' => $staffId]);
        if (!$stmt->fetchColumn()) {
            wa_send($phone, 'You are not on this client\'s conversation, so your reply was not sent.', $type, $id, $staffId, 'ack');

            return [$type, $id];
        }
        wa_post_thread_message($id, $staffId, $text);
    } else {
        $stmt = db()->prepare('SELECT st.id FROM support_tickets st
            LEFT JOIN client_profiles cp ON cp.id = st.client_id
            WHERE st.id = :id AND (st.assigned_staff_user_id = :s1 OR cp.assigned_staff_user_id = :s2) LIMIT 1');
        $stmt->execute(['id' => $id, 's1' => $staffId, 's2' => $staffId]);
        if (!$stmt->fetchColumn()) {
            wa_send($phone, 'This ticket is not assigned to you, so your reply was not sent.', $type, $id, $staffId, 'ack');

            return [$type, $id];
        }
        db()->prepare('INSERT INTO support_ticket_messages (ticket_id, sender_id, body) VALUES (:t, :s, :b)')
            ->execute(['t' => $id, 's' => $staffId, 'b' => $text]);
        db()->prepare("UPDATE support_tickets SET status = 'waiting_for_client' WHERE id = :id AND status IN ('open', 'assigned', 'in_progress')")
            ->execute(['id' => $id]);
    }
    wa_send($phone, 'Sent to the client.', $type, $id, $staffId, 'ack');

    return [$type, $id];
}

function wa_task(int $taskId): ?array
{
    $stmt = db()->prepare('SELECT t.*, cp.organization_name FROM client_tasks t
        LEFT JOIN client_profiles cp ON cp.id = t.client_id WHERE t.id = :id LIMIT 1');
    $stmt->execute(['id' => $taskId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    return $row ?: null;
}

/** Everyone working on a task: the lead, the assignee list, and stage owners. */
function wa_task_staff_ids(int $taskId): array
{
    $ids = [];
    $task = wa_task($taskId);
    if ($task && (int) ($task['assigned_staff_user_id'] ?? 0) > 0) {
        $ids[] = (int) $task['assigned_staff_user_id'];
    }
    if (table_exists('client_task_assignees')) {
        $stmt = db()->prepare('SELECT user_id FROM client_task_assignees WHERE task_id = :t');
        $stmt->execute(['t' => $taskId]);
        $ids = array_merge($ids, array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
    }
    if (column_exists('task_stages', 'assigned_staff_user_id')) {
        $stmt = db()->prepare('SELECT assigned_staff_user_id FROM task_stages WHERE task_id = :t AND assigned_staff_user_id IS NOT NULL');
        $stmt->execute(['t' => $taskId]);
        $ids = array_merge($ids, array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
    }

    return array_values(array_unique(array_filter($ids)));
}

/** The staff portal's rules: only staff on the task, and not once it is closed. */
function wa_staff_task_update(int $taskId, int $staffId, string $text): string
{
    $task = wa_task($taskId);
    if (!$task || !in_array($staffId, wa_task_staff_ids($taskId), true)) {
        return "T{$taskId} is not one of your tasks.";
    }
    $title = (string) $task['title'];
    if (in_array((string) $task['status'], ['completed', 'cancelled', 'terminated'], true)) {
        return "T{$taskId} {$title} is already " . $task['status'] . '.';
    }
    $companyId = (int) $task['company_id'];
    $word = strtolower(trim((string) preg_replace('/[^a-z% 0-9]/i', '', $text)));

    if (in_array($word, ['done', 'completed', 'complete', 'finished'], true)) {
        // Staff never complete a task themselves: it goes to the reviewer.
        return "T{$taskId} {$title}: " . work_task_submit($taskId, $staffId)[1];
    }
    if (in_array($word, ['started', 'start', 'working', 'begun'], true)) {
        db()->prepare("UPDATE client_tasks SET status = 'in_progress' WHERE id = :id AND status IN ('new', 'on_hold')")->execute(['id' => $taskId]);
        wa_log_activity('client_task', $taskId, 'started', 'Work started (WhatsApp).', $staffId, $companyId);

        return "T{$taskId} {$title} is in progress.";
    }
    if (preg_match('/^(\d{1,3})\s*%$/', $word, $pct) && (int) $pct[1] <= 100) {
        $percent = (int) $pct[1];
        $statusSql = $percent > 0 && (string) $task['status'] === 'new' ? ", status = 'in_progress'" : '';
        db()->prepare("UPDATE client_tasks SET progress_percent = :p{$statusSql} WHERE id = :id")->execute(['p' => $percent, 'id' => $taskId]);
        wa_log_activity('client_task', $taskId, 'progress_updated', 'Work progress set to ' . $percent . '% from WhatsApp.', $staffId, $companyId);

        return "T{$taskId} {$title}: progress {$percent}%.";
    }
    if (trim($text) === '') {
        return "Reply STARTED, a % like 50%, DONE, or a note.";
    }
    wa_log_activity('client_task', $taskId, 'whatsapp_note', $text, $staffId, $companyId);

    return "Note added to T{$taskId} {$title}. The admin has it.";
}

function wa_staff_task_list(int $staffId): string
{
    $stmt = db()->prepare("SELECT DISTINCT t.id, t.title, t.status, t.due_date FROM client_tasks t
        LEFT JOIN client_task_assignees a ON a.task_id = t.id
        WHERE (t.assigned_staff_user_id = :s1 OR a.user_id = :s2) AND t.status IN ('new', 'in_progress', 'on_hold')
        ORDER BY t.due_date IS NULL, t.due_date, t.id LIMIT 15");
    $stmt->execute(['s1' => $staffId, 's2' => $staffId]);
    $lines = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $lines[] = "T{$row['id']} {$row['title']}" . (!empty($row['due_date']) ? " (due {$row['due_date']})" : '');
    }

    return "Swipe-reply to a task message, or write the task number first, like:\nT12 DONE\nT12 50%\nT12 waiting for documents"
        . ($lines !== [] ? "\n\nYour open tasks:\n" . implode("\n", $lines) : "\n\nYou have no open tasks.");
}

/** Client: into their portal conversation (or the ticket they answered). */
function wa_route_client(string $phone, array $user, string $text, ?array $original, int $inboundId, string $profileName): array
{
    $clientUserId = (int) $user['id'];
    if ($original !== null && $original['related_type'] === 'ticket') {
        $ticketId = (int) $original['related_id'];
        db()->prepare('INSERT INTO support_ticket_messages (ticket_id, sender_id, body) VALUES (:t, :s, :b)')
            ->execute(['t' => $ticketId, 's' => $clientUserId, 'b' => $text]);
        db()->prepare("UPDATE support_tickets SET status = 'open' WHERE id = :id AND status = 'waiting_for_client'")->execute(['id' => $ticketId]);

        return ['ticket', $ticketId];
    }

    $profile = db()->prepare('SELECT id, company_id FROM client_profiles WHERE user_id = :u ORDER BY id LIMIT 1');
    $profile->execute(['u' => $clientUserId]);
    $clientProfile = $profile->fetch(PDO::FETCH_ASSOC);
    if (!$clientProfile || (int) $clientProfile['company_id'] <= 0) {
        // A books-only client has no portal conversation: the admin gets it as from a number.
        return wa_route_unknown($phone, $text, $inboundId, $profileName, $user);
    }

    $threadId = 0;
    if ($original !== null && $original['related_type'] === 'thread') {
        $threadId = (int) $original['related_id'];
    }
    if ($threadId <= 0) {
        // The conversation they last used, if recent; otherwise a new one.
        $recent = db()->prepare('SELECT id FROM message_threads WHERE client_id = :c AND is_archived = 0
            AND updated_at >= (NOW() - INTERVAL 30 DAY) ORDER BY updated_at DESC, id DESC LIMIT 1');
        $recent->execute(['c' => (int) $clientProfile['id']]);
        $threadId = (int) ($recent->fetchColumn() ?: 0);
    }
    if ($threadId > 0) {
        wa_post_thread_message($threadId, $clientUserId, $text);
    } else {
        $threadId = create_message_thread((int) $clientProfile['company_id'], (int) $clientProfile['id'], 'WhatsApp message', $clientUserId, $text);
    }

    return ['thread', $threadId];
}

/** A number the app does not know: the admin sees it and can answer it. */
function wa_route_unknown(string $phone, string $text, int $inboundId, string $profileName, ?array $user): array
{
    if (wa_notify_on('messages')) {
        $who = $user ? $user['name'] : ($profileName !== '' ? $profileName : 'Unknown');
        wa_send_admins(wa_tag('number') . "WhatsApp from {$who} (+{$phone})\n\n" . wa_clip($text) . "\n\nSwipe-reply to answer them.", 'phone', $inboundId);
    }

    return ['phone', $inboundId];
}

/** log_activity() without the request it expects: stamped with the right company. */
function wa_log_activity(string $entityType, int $entityId, string $action, string $details, int $actorId, int $companyId): void
{
    $columns = ['entity_type', 'entity_id', 'action', 'details', 'actor_id'];
    $values = [$entityType, $entityId, $action, $details, $actorId > 0 ? $actorId : null];
    if (column_exists('activity_logs', 'company_id')) {
        $columns[] = 'company_id';
        $values[] = $companyId > 0 ? $companyId : null;
    }
    if (column_exists('activity_logs', 'ip_address')) {
        $columns[] = 'ip_address';
        $values[] = 'whatsapp';
    }
    db()->prepare('INSERT INTO activity_logs (' . implode(', ', $columns) . ') VALUES (' . implode(', ', array_fill(0, count($columns), '?')) . ')')
        ->execute($values);
}

/** How the firm signs its messages to clients. */
function wa_firm_name(): string
{
    return wa_setting('whatsapp_firm_name', 'M. Bista & Associates');
}
