<?php
declare(strict_types=1);

/**
 * Requests that wait for the Super Admin arrive as a chat message from whoever
 * asked: leave, a correction of attendance, and a voucher sent for approval.
 *
 * - The message has an "Approve or reject" button. It opens approve-request.php,
 *   which shows the request and asks; opening it decides nothing.
 * - The signed code in that link is made each time the chat is shown, only for
 *   the Super Admin reading it, and stops after a day.
 * - The decision itself goes through the same functions as the portal, the
 *   emails and WhatsApp, and the answer comes back in the same chat.
 *
 * messages.approval_ref is "voucher:12", "leave:3", "attendance:4", or
 * "vouchers:6" for a list of many vouchers of company 6.
 */

const CHAT_APPROVAL_HOURS = 24;

function chat_approvals_ensure_schema(): void
{
    if (table_exists('messages') && !column_exists('messages', 'approval_ref')) {
        db()->exec('ALTER TABLE `messages` ADD COLUMN `approval_ref` VARCHAR(40) DEFAULT NULL, ADD KEY `idx_messages_approval` (`approval_ref`)');
    }
}

function chat_approvals_ready(): bool
{
    static $ready = null;

    return $ready ??= chat_messages_ready() && column_exists('messages', 'approval_ref');
}

// ---------------------------------------------------------------------------
// The requests
// ---------------------------------------------------------------------------

/**
 * One request as the chat and the page show it, or null when it is gone:
 * status (pending, approved, rejected or another word), title, rows
 * [[label, value], ...], lines (a voucher's), asker_id, remarks.
 */
function chat_approval_load(string $ref): ?array
{
    [$kind, $id] = explode(':', $ref . ':0');
    $id = (int) $id;
    if ($kind === 'leave') {
        $leave = leave_request_detail($id);

        return $leave ? ['kind' => $kind, 'id' => $id, 'status' => (string) $leave['status'], 'title' => 'Leave request', 'rows' => leave_summary_rows($leave), 'lines' => [],
            'asker_id' => (int) $leave['staff_user_id'], 'remarks' => (string) ($leave['reviewer_remarks'] ?? '')] : null;
    }
    if ($kind === 'attendance') {
        $request = attendance_app_ready() ? attendance_request_detail($id) : null;

        return $request ? ['kind' => $kind, 'id' => $id, 'status' => (string) $request['status'], 'title' => attendance_request_title($request), 'rows' => attendance_request_rows($request), 'lines' => [],
            'asker_id' => (int) $request['staff_user_id'], 'remarks' => (string) ($request['reviewer_remarks'] ?? '')] : null;
    }
    if ($kind !== 'voucher') {
        return null;
    }
    action_email_load();
    $voucher = approval_voucher($id);
    // A client's own entry waits for the client, not for the firm.
    if (!$voucher || client_mirror_admin_approval_blocker($voucher) !== null) {
        return null;
    }
    $state = (string) $voucher['approval_state'];
    $askerId = (int) ($voucher['submitted_by'] ?? 0) ?: (int) ($voucher['created_by'] ?? 0);

    return ['kind' => $kind, 'id' => $id, 'status' => $state === 'pending_approval' ? ($voucher['status'] === 'draft' ? 'pending' : 'closed') : $state, 'title' => 'Voucher for approval',
        'rows' => array_values(array_filter([
            ['Voucher', action_email_voucher_type((string) $voucher['voucher_type']) . ' ' . $voucher['voucher_no']],
            ['Company', (string) $voucher['company_name']],
            ['Date', date('d M Y', strtotime((string) $voucher['voucher_date']))],
            ['Amount', 'Rs ' . number_format((float) $voucher['total_amount'], 2)],
            trim((string) ($voucher['narration'] ?? '')) !== '' ? ['Narration', trim((string) $voucher['narration'])] : null,
        ])),
        'lines' => approval_voucher_lines($id), 'asker_id' => $askerId, 'remarks' => (string) ($voucher['rejection_reason'] ?? ''), 'company_id' => (int) $voucher['company_id'], 'company' => (string) $voucher['company_name']];
}

/** Only the Super Admins decide from a message. */
function chat_approval_people(): array
{
    return array_map('intval', db()->query("SELECT id FROM users WHERE role = 'admin' AND access_level = 'super_admin' AND status = 'active'")->fetchAll(PDO::FETCH_COLUMN));
}

// ---------------------------------------------------------------------------
// Sending
// ---------------------------------------------------------------------------

/** A message from one person of the office to others, each in their private chat, and on their phones. */
function chat_approval_send(int $fromId, array $toIds, string $body, ?string $ref): void
{
    // A client who enters vouchers is not in the office's chats.
    if (work_notice_people([$fromId], 0) === []) {
        return;
    }
    $told = [];
    foreach (work_notice_people($toIds, $fromId) as $person) {
        $threadId = chat_direct_thread(attendance_firm_id(), $fromId, (int) $person['id']);
        db()->prepare('INSERT INTO messages (thread_id, sender_id, body, approval_ref) VALUES (?, ?, ?, ?)')->execute([$threadId, $fromId, $body, $ref]);
        db()->prepare('UPDATE message_threads SET updated_at = NOW() WHERE id = ?')->execute([$threadId]);
        $told[] = (int) $person['id'];
    }
    chat_push_users($told);
}

function chat_approval_text(array $request, string $title): string
{
    return $title . "\n" . implode("\n", array_map(static fn (array $row): string => $row[0] . ': ' . mb_strimwidth((string) $row[1], 0, 300, '…'), $request['rows']));
}

/** A new request: tell the Super Admins. A failure is logged and never stops the request itself. */
function chat_approval_ask(string $ref): void
{
    try {
        $request = chat_approvals_ready() ? chat_approval_load($ref) : null;
        if ($request && $request['status'] === 'pending') {
            chat_approval_send($request['asker_id'], chat_approval_people(), chat_approval_text($request, $request['title']), $ref);
        }
    } catch (Throwable $exception) {
        error_log('chat approval ' . $ref . ': ' . $exception->getMessage());
    }
}

/** Vouchers just sent for approval: a message each, or one message when many came at once (an import). */
function chat_approval_ask_vouchers(array $voucherIds): void
{
    if (!chat_approvals_ready()) {
        return;
    }
    if (count($voucherIds) <= 3) {
        foreach ($voucherIds as $voucherId) {
            chat_approval_ask('voucher:' . $voucherId);
        }

        return;
    }
    try {
        $groups = [];
        foreach ($voucherIds as $voucherId) {
            $request = chat_approval_load('voucher:' . $voucherId);
            if ($request && $request['status'] === 'pending') {
                $groups[$request['asker_id'] . ':' . $request['company_id']][] = $request;
            }
        }
        foreach ($groups as $requests) {
            chat_approval_send($requests[0]['asker_id'], chat_approval_people(), count($requests) . ' vouchers for approval' . "\nCompany: " . $requests[0]['company'], 'vouchers:' . $requests[0]['company_id']);
        }
    } catch (Throwable $exception) {
        error_log('chat approval vouchers: ' . $exception->getMessage());
    }
}

/** Decided, anywhere: tell whoever asked, and let open chats draw the request again. */
function chat_approval_told(string $ref, int $actorId): void
{
    try {
        $request = chat_approvals_ready() ? chat_approval_load($ref) : null;
        if (!$request || !in_array($request['status'], ['approved', 'rejected'], true)) {
            return;
        }
        db()->prepare('UPDATE messages SET changed_at = NOW() WHERE approval_ref = ?')->execute([$ref]);
        $what = ['leave' => 'Leave', 'attendance' => 'Attendance request', 'voucher' => 'Voucher'][$request['kind']];
        $rows = array_values(array_filter($request['rows'], static fn (array $row): bool => in_array($row[0], ['Leave', 'Dates', 'Date', 'Voucher', 'Company', 'Amount'], true)));
        chat_approval_send($actorId, [$request['asker_id']], chat_approval_text(['rows' => $rows], $what . ' ' . $request['status'])
            . (trim($request['remarks']) !== '' ? "\nRemarks: " . trim($request['remarks']) : ''), null);
    } catch (Throwable $exception) {
        error_log('chat approval answer ' . $ref . ': ' . $exception->getMessage());
    }
}

// ---------------------------------------------------------------------------
// In the chat
// ---------------------------------------------------------------------------

/** [status words, colour, link to decide or ''] under a message, or null when it is not a request. */
function chat_approval_state(array $message, int $userId): ?array
{
    $ref = (string) ($message['approval_ref'] ?? '');
    if ($ref === '' || !empty($message['deleted_at'])) {
        return null;
    }
    static $seen = [];
    static $people = null;
    $people ??= chat_approval_people();
    $mayDecide = (int) $message['sender_id'] !== $userId && in_array($userId, $people, true);
    if (str_starts_with($ref, 'vouchers:')) {
        action_email_load();

        return $mayDecide ? ['', '', action_email_books_link((int) substr($ref, 9), 'approvals'), 'Open approvals'] : null;
    }
    $status = $seen[$ref] ??= chat_approval_load($ref)['status'] ?? 'removed';

    return match ($status) {
        'pending' => $mayDecide ? ['', '', chat_approval_link($ref, $userId), 'Approve or reject'] : ['Waiting for approval', 'amber', '', ''],
        'approved' => ['Approved', 'green', '', ''],
        'rejected' => ['Rejected', 'red', '', ''],
        default => [ucfirst(str_replace('_', ' ', $status)), 'gray', '', ''],
    };
}

function chat_approval_sign(string $signed, string $passwordHash): string
{
    return hash_hmac('sha256', 'chat-approval|' . $signed . '|' . $passwordHash, message_reply_secret());
}

function chat_approval_link(string $ref, int $userId): string
{
    $stmt = db()->prepare('SELECT password_hash FROM users WHERE id = ?');
    $stmt->execute([$userId]);
    $signed = str_replace(':', '.', $ref) . '.' . $userId . '.' . (time() + CHAT_APPROVAL_HOURS * 3600);

    return site_url('work', 'approve-request.php?t=' . $signed . '.' . chat_approval_sign($signed, (string) $stmt->fetchColumn()));
}

/** Who decides what with this code: ['ref', 'user'], or null when it is wrong, too old, or that person may no longer decide. */
function chat_approval_context(string $token): ?array
{
    if (!chat_approvals_ready() || !preg_match('/^((voucher|leave|attendance)\.([1-9]\d{0,9})\.([1-9]\d{0,9})\.(\d{10}))\.([0-9a-f]{64})$/D', $token, $part) || (int) $part[5] < time()) {
        return null;
    }
    $stmt = db()->prepare("SELECT id, name, password_hash FROM users WHERE id = ? AND role = 'admin' AND access_level = 'super_admin' AND status = 'active'");
    $stmt->execute([(int) $part[4]]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$user || !hash_equals(chat_approval_sign($part[1], (string) $user['password_hash']), $part[6])) {
        return null;
    }

    return ['ref' => $part[2] . ':' . $part[3], 'user_id' => (int) $user['id'], 'user_name' => (string) $user['name']];
}

/** What the person had in front of them; a request changed since then is shown again first. */
function chat_approval_mark(array $request): string
{
    return hash('sha256', (string) json_encode([$request['rows'], $request['lines']]));
}

/** Decide a waiting request. Returns an error text or null. */
function chat_approval_decide(string $ref, string $decision, string $remarks, int $actorId): ?string
{
    [$kind, $id] = explode(':', $ref);
    $remarks = trim($remarks);
    if ($decision === 'rejected' && $remarks === '') {
        return 'Write the reason for rejecting.';
    }
    if ($kind === 'voucher') {
        action_email_load();
        $result = approval_decide((int) $id, $actorId, $decision === 'approved' ? 'approve' : 'reject', $remarks, 'Messages');

        return $result['ok'] ? null : $result['message'];
    }

    return $kind === 'leave' ? leave_decide((int) $id, $decision, $remarks, $actorId, 'Messages') : attendance_request_decide((int) $id, $decision, $remarks, $actorId);
}
