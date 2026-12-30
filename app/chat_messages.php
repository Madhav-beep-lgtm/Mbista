<?php
declare(strict_types=1);

/**
 * What can be done with a message after it is sent: reply to it, edit it,
 * delete it, and see whether it was delivered and read.
 *
 * - Deleting for both empties the message itself, so no page, email link or
 *   phone can show it any more. The text moves to message_archive.
 * - Every edited or deleted text is kept there. The Super Admin sees THAT it
 *   happened on the admin site, but the text only after everybody in that chat
 *   has allowed it (message_view_requests), and then for a few days.
 * - In a group only the group's admin deletes; elsewhere each person deletes
 *   their own messages for both, and any message for themselves.
 */

/** How long a request can be answered, and how long an allowed text can be read. */
const MESSAGE_VIEW_DAYS = 7;
const MESSAGE_DELETED_TEXT = 'This message was deleted';

function chat_messages_ensure_schema(): void
{
    if (!table_exists('messages') || !table_exists('message_thread_participants')) {
        return;
    }
    foreach ([
        'reply_to_id' => 'INT UNSIGNED DEFAULT NULL',
        'edited_at' => 'DATETIME DEFAULT NULL',
        'deleted_at' => 'DATETIME DEFAULT NULL',
        'changed_at' => 'DATETIME DEFAULT NULL',
        'view_request_id' => 'INT UNSIGNED DEFAULT NULL',
    ] as $column => $type) {
        if (!column_exists('messages', $column)) {
            db()->exec("ALTER TABLE `messages` ADD COLUMN `$column` $type");
        }
    }
    if (!column_exists('message_thread_participants', 'last_delivered_at')) {
        db()->exec('ALTER TABLE `message_thread_participants` ADD COLUMN `last_delivered_at` DATETIME DEFAULT NULL');
    }
    // kind: 'deleted' for everybody, 'hidden' for actor_id only, 'edited' (the text before).
    db()->exec("CREATE TABLE IF NOT EXISTS `message_archive` (
        `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
        `company_id` INT UNSIGNED NOT NULL,
        `message_id` INT UNSIGNED NOT NULL,
        `thread_id` INT UNSIGNED NOT NULL,
        `sender_id` INT UNSIGNED NOT NULL,
        `kind` VARCHAR(10) NOT NULL,
        `body` TEXT NOT NULL,
        `attachment_path` VARCHAR(255) DEFAULT NULL,
        `attachment_name` VARCHAR(255) DEFAULT NULL,
        `sent_at` DATETIME NOT NULL,
        `actor_id` INT UNSIGNED NOT NULL,
        `created_at` DATETIME NOT NULL,
        PRIMARY KEY (`id`),
        KEY `idx_message_archive_message` (`message_id`, `kind`, `actor_id`),
        KEY `idx_message_archive_company` (`company_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    db()->exec("CREATE TABLE IF NOT EXISTS `message_view_requests` (
        `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
        `company_id` INT UNSIGNED NOT NULL,
        `archive_id` INT UNSIGNED NOT NULL,
        `requested_by` INT UNSIGNED NOT NULL,
        `reason` VARCHAR(500) NOT NULL,
        `created_at` DATETIME NOT NULL,
        PRIMARY KEY (`id`),
        KEY `idx_message_view_archive` (`archive_id`, `requested_by`),
        KEY `idx_message_view_company` (`company_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    db()->exec("CREATE TABLE IF NOT EXISTS `message_view_answers` (
        `request_id` INT UNSIGNED NOT NULL,
        `user_id` INT UNSIGNED NOT NULL,
        `answer` VARCHAR(3) DEFAULT NULL,
        `answered_at` DATETIME DEFAULT NULL,
        PRIMARY KEY (`request_id`, `user_id`),
        CONSTRAINT `fk_message_view_answer` FOREIGN KEY (`request_id`) REFERENCES `message_view_requests` (`id`) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

/** False between a code update and its database step: messages then work as before. */
function chat_messages_ready(): bool
{
    static $ready = null;

    return $ready ??= chat_app_ready() && table_exists('message_view_answers') && column_exists('messages', 'view_request_id') && column_exists('message_thread_participants', 'last_delivered_at');
}

/** SQL: this message can still be read by this person. $user is a number or a column name. */
function chat_seen_sql(string $message, int|string $user, bool $withDeleted = false): string
{
    return !chat_messages_ready() ? '1 = 1' : ($withDeleted ? '' : "$message.deleted_at IS NULL AND ")
        . "NOT EXISTS (SELECT 1 FROM message_archive hid WHERE hid.message_id = $message.id AND hid.kind = 'hidden' AND hid.actor_id = $user)";
}

/** SQL: "the message was deleted", as a column for the list of chats. */
function chat_deleted_column(string $message): string
{
    return chat_messages_ready() ? "$message.deleted_at" : 'NULL';
}

// ---------------------------------------------------------------------------
// Who may do what
// ---------------------------------------------------------------------------

/** @return array{member: bool, group: bool, boss: bool, admin_id: int, people: int, client: bool, company_id: int} */
function chat_thread_rules(int $threadId, int $userId): array
{
    $stmt = db()->prepare("SELECT t.company_id, t.client_id, t.subject, t.created_by, c.status AS creator_status,
            (SELECT COUNT(*) FROM message_thread_participants p WHERE p.thread_id = t.id) AS people,
            EXISTS (SELECT 1 FROM message_thread_participants p WHERE p.thread_id = t.id AND p.user_id = ?) AS member
        FROM message_threads t LEFT JOIN users c ON c.id = t.created_by WHERE t.id = ?");
    $stmt->execute([$userId, $threadId]);
    $t = $stmt->fetch(PDO::FETCH_ASSOC) ?: ['company_id' => 0, 'client_id' => null, 'subject' => CHAT_DIRECT_SUBJECT, 'created_by' => 0, 'creator_status' => null, 'people' => 0, 'member' => 0];
    $group = $t['client_id'] === null && $t['subject'] !== CHAT_DIRECT_SUBJECT && (int) $t['people'] > 2;
    // Whoever made the group is its admin. When that person has left, the Super Admin is.
    $adminId = $t['creator_status'] === 'active' ? (int) $t['created_by'] : 0;
    $boss = $group && $adminId === $userId;
    if ($group && $adminId === 0) {
        $me = db()->prepare("SELECT * FROM users WHERE id = ? AND status = 'active'");
        $me->execute([$userId]);
        $me = $me->fetch(PDO::FETCH_ASSOC);
        $boss = $me && user_is_super_admin($me);
    }

    return ['member' => (bool) $t['member'], 'group' => $group, 'boss' => $boss, 'admin_id' => $group ? $adminId : 0, 'people' => (int) $t['people'], 'client' => $t['client_id'] !== null, 'company_id' => (int) $t['company_id']];
}

/** The actions open to this person on this message: reply, edit, me, all. */
function chat_message_can(array $message, array $rules, int $userId): array
{
    if (!chat_messages_ready() || !$rules['member'] || !empty($message['deleted_at'])) {
        return [];
    }
    $mine = (int) $message['sender_id'] === $userId;
    // A task notice, a request to approve and a permission request were written by the portal, not typed.
    $typed = empty($message['task_id']) && empty($message['view_request_id']) && empty($message['approval_ref']);

    return array_keys(array_filter([
        'reply' => true,
        'edit' => $mine && $typed,
        'me' => !$rules['group'],
        'all' => empty($message['view_request_id']) && ($rules['group'] ? $rules['boss'] : $mine),
    ]));
}

// ---------------------------------------------------------------------------
// Reading a chat
// ---------------------------------------------------------------------------

/**
 * The messages of a chat for one person, oldest first: those after $after, or,
 * with $changedSince, the older ones that were edited or deleted since then.
 */
function chat_load_messages(int $threadId, int $userId, int $after = 0, ?string $changedSince = null, int $limit = 0): array
{
    $ready = chat_messages_ready();
    if (!$ready && $changedSince !== null) {
        return [];
    }
    $quote = $ready ? ', r.body AS quote_body, ru.name AS quote_name, (r.id IS NULL OR NOT (' . chat_seen_sql('r', $userId) . ')) AS quote_gone' : '';
    $join = $ready ? ' LEFT JOIN messages r ON r.id = m.reply_to_id LEFT JOIN users ru ON ru.id = r.sender_id' : '';
    $stmt = db()->prepare("SELECT m.*, u.name AS sender_name{$quote} FROM messages m INNER JOIN users u ON u.id = m.sender_id{$join}
        WHERE m.thread_id = ? AND " . ($changedSince === null ? 'm.id > ?' : 'm.id <= ? AND m.changed_at >= ?') . ' AND ' . chat_seen_sql('m', $userId, true)
        . ' ORDER BY m.created_at DESC, m.id DESC' . ($limit > 0 ? ' LIMIT ' . $limit : ''));
    $stmt->execute($changedSince === null ? [$threadId, $after] : [$threadId, $after, $changedSince]);
    $rows = array_reverse($stmt->fetchAll(PDO::FETCH_ASSOC));
    if ($rows === []) {
        return [];
    }
    $rules = $ready ? chat_thread_rules($threadId, $userId) : [];
    $names = chat_mention_names(array_column($rows, 'id'));
    foreach ($rows as &$row) {
        $row['tagged'] = $names[(int) $row['id']] ?? [];
        $row['approval'] = chat_approval_state($row, $userId);
        $row['can'] = $ready ? chat_message_can($row, $rules, $userId) : [];
        $row['two'] = $ready && $rules['people'] <= 2;
    }

    return $rows;
}

/** Everything sent to this person so far has reached a screen or phone of theirs. */
function chat_mark_delivered(int $userId): void
{
    if (chat_messages_ready()) {
        db()->prepare('UPDATE message_thread_participants p SET p.last_delivered_at = NOW() WHERE p.user_id = ?
            AND COALESCE(p.last_delivered_at, \'2000-01-01\') <= (SELECT MAX(m.created_at) FROM messages m WHERE m.thread_id = p.thread_id)')->execute([$userId]);
    }
}

/**
 * Up to when this person's messages were delivered and read. In a client chat
 * the other SIDE counts: the client for the firm, any one of the firm for the
 * client. In a group it takes everybody.
 */
function chat_receipts(int $threadId, int $userId): array
{
    $answer = ['now' => (string) db()->query('SELECT NOW()')->fetchColumn(), 'delivered' => '', 'read' => '', 'people' => []];
    if ($threadId <= 0 || !chat_messages_ready()) {
        return $answer;
    }
    $rules = chat_thread_rules($threadId, $userId);
    $stmt = db()->prepare("SELECT u.id, u.name, u.role, COALESCE(p.last_read_at, '') AS seen, GREATEST(COALESCE(p.last_delivered_at, ''), COALESCE(p.last_read_at, '')) AS delivered
        FROM message_thread_participants p INNER JOIN users u ON u.id = p.user_id WHERE p.thread_id = ? AND u.status = 'active' ORDER BY u.name");
    $stmt->execute([$threadId]);
    $people = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $isClient = in_array('customer', array_column(array_filter($people, static fn (array $p): bool => (int) $p['id'] === $userId), 'role'), true);
    $others = array_values(array_filter($people, static fn (array $p): bool => (int) $p['id'] !== $userId && (!$rules['client'] || ($p['role'] === 'customer') !== $isClient)));
    if ($others === []) {
        return $answer;
    }
    $pick = $rules['client'] && $isClient ? 'max' : 'min';
    $answer['delivered'] = $pick(array_column($others, 'delivered'));
    $answer['read'] = $pick(array_column($others, 'seen'));
    if (!$isClient) {
        $answer['people'] = array_map(static fn (array $p): array => ['name' => $p['name'], 'delivered' => $p['delivered'], 'read' => $p['seen']], $others);
    }

    return $answer;
}

// ---------------------------------------------------------------------------
// Replying, editing, deleting
// ---------------------------------------------------------------------------

/** Note which message this one answers; ignored when that one is not in the same chat. */
function chat_set_reply(int $messageId, int $replyTo): void
{
    if ($replyTo > 0 && chat_messages_ready()) {
        db()->prepare('UPDATE messages m INNER JOIN messages r ON r.id = ? AND r.thread_id = m.thread_id AND r.deleted_at IS NULL SET m.reply_to_id = r.id WHERE m.id = ?')->execute([$replyTo, $messageId]);
    }
}

/**
 * $what: 'edit', 'me' (delete for me) or 'all' (delete for both).
 *
 * @return ?string what went wrong
 */
function chat_message_change(int $messageId, int $userId, string $what, string $newBody = ''): ?string
{
    if (!chat_messages_ready()) {
        return 'Messages are being updated. Please try again in a few minutes.';
    }
    $newBody = trim($newBody);
    if ($what === 'edit' && $newBody === '') {
        return 'Message cannot be empty.';
    }
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('SELECT * FROM messages WHERE id = ? FOR UPDATE');
        $stmt->execute([$messageId]);
        $message = $stmt->fetch(PDO::FETCH_ASSOC);
        $rules = $message ? chat_thread_rules((int) $message['thread_id'], $userId) : null;
        if (!$message || !$rules['member'] || !in_array($what, chat_message_can($message, $rules, $userId), true)) {
            $pdo->rollBack();

            return match (true) {
                !$message || !$rules['member'] => 'That message is not available.',
                !empty($message['deleted_at']) => 'That message was already deleted.',
                $what === 'edit' => 'You can edit only your own messages.',
                $rules['group'] => 'In a group only the group admin can delete messages.',
                default => 'You can delete only your own messages for everyone.',
            };
        }
        if ($what === 'edit' && $newBody === trim((string) $message['body'])) {
            $pdo->rollBack();

            return null;
        }
        $hidden = $pdo->prepare("SELECT 1 FROM message_archive WHERE message_id = ? AND kind = 'hidden' AND actor_id = ?");
        $hidden->execute([$messageId, $userId]);
        if ($hidden->fetchColumn()) {
            $pdo->rollBack();

            return $what === 'me' ? null : 'That message is not available.';
        }
        $pdo->prepare('INSERT INTO message_archive (company_id, message_id, thread_id, sender_id, kind, body, attachment_path, attachment_name, sent_at, actor_id, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())')
            ->execute([$rules['company_id'], $messageId, (int) $message['thread_id'], (int) $message['sender_id'], ['edit' => 'edited', 'me' => 'hidden', 'all' => 'deleted'][$what],
                (string) $message['body'], $message['attachment_path'], $message['attachment_name'], (string) $message['created_at'], $userId]);
        if ($what === 'edit') {
            $pdo->prepare('UPDATE messages SET body = ?, edited_at = NOW(), changed_at = NOW() WHERE id = ?')->execute([$newBody, $messageId]);
        } elseif ($what === 'all') {
            $pdo->prepare("UPDATE messages SET body = '', attachment_path = NULL, attachment_name = NULL, task_id = NULL, deleted_at = NOW(), changed_at = NOW() WHERE id = ?")->execute([$messageId]);
        }
        if ($what !== 'me') {
            // Answers quote this message, so open screens draw them again too.
            $pdo->prepare('UPDATE messages SET changed_at = NOW() WHERE reply_to_id = ?')->execute([$messageId]);
            $pdo->prepare('DELETE FROM message_mentions WHERE message_id = ?')->execute([$messageId]);
        }
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('chat message ' . $messageId . ' ' . $what . ': ' . $exception->getMessage());

        return 'That did not work. Please try again.';
    }
    if ($what === 'edit') {
        chat_mentions_save($messageId);
    }

    return null;
}

/** The posted form of either chat page. Returns the chat to go back to and what went wrong. */
function chat_message_post(string $action, int $userId): array
{
    $messageId = (int) ($_POST['message_id'] ?? 0);
    $what = $action === 'edit_message' ? 'edit' : (($_POST['scope'] ?? '') === 'all' ? 'all' : 'me');
    $error = chat_message_change($messageId, $userId, $what, is_string($_POST['body'] ?? null) ? $_POST['body'] : '');
    $stmt = db()->prepare('SELECT m.thread_id FROM messages m INNER JOIN message_thread_participants p ON p.thread_id = m.thread_id AND p.user_id = ? WHERE m.id = ?');
    $stmt->execute([$userId, $messageId]);

    return ['thread_id' => (int) $stmt->fetchColumn(), 'error' => $error];
}

// ---------------------------------------------------------------------------
// The Super Admin asks to read a kept text
// ---------------------------------------------------------------------------

function message_archive_row(int $archiveId): ?array
{
    $stmt = db()->prepare('SELECT a.*, s.name AS sender_name, x.name AS actor_name, t.subject, t.client_id, cp.organization_name
        FROM message_archive a LEFT JOIN users s ON s.id = a.sender_id LEFT JOIN users x ON x.id = a.actor_id
        LEFT JOIN message_threads t ON t.id = a.thread_id LEFT JOIN client_profiles cp ON cp.id = t.client_id WHERE a.id = ?');
    $stmt->execute([$archiveId]);

    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

/**
 * Where a request stands.
 *
 * @return array{state: string, until: string, answers: array} state: none, waiting, allowed, refused or expired
 */
function message_view_state(?array $request): array
{
    if (!$request) {
        return ['state' => 'none', 'until' => '', 'answers' => []];
    }
    $stmt = db()->prepare('SELECT a.user_id, a.answer, a.answered_at, u.name, u.status FROM message_view_answers a LEFT JOIN users u ON u.id = a.user_id WHERE a.request_id = ? ORDER BY u.name');
    $stmt->execute([(int) $request['id']]);
    $answers = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $given = array_column($answers, 'answer');
    $last = max([(string) $request['created_at'], ...array_map('strval', array_column($answers, 'answered_at'))]);
    $allowed = !in_array(null, $given, true) && !in_array('no', $given, true);
    $until = date('Y-m-d H:i:s', strtotime($allowed ? $last : (string) $request['created_at']) + MESSAGE_VIEW_DAYS * 86400);
    $state = in_array('no', $given, true) ? 'refused' : ($until < date('Y-m-d H:i:s') ? 'expired' : ($allowed ? 'allowed' : 'waiting'));

    return ['state' => $state, 'until' => $until, 'answers' => $answers];
}

/** This person's newest request for a kept text. */
function message_view_request(int $archiveId, int $requesterId): ?array
{
    $stmt = db()->prepare('SELECT * FROM message_view_requests WHERE archive_id = ? AND requested_by = ? ORDER BY id DESC LIMIT 1');
    $stmt->execute([$archiveId, $requesterId]);

    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** The people of the chat, by name, for "between A and B". */
function message_archive_people(array $archive): array
{
    $stmt = db()->prepare('SELECT u.id, u.name, u.email, u.role, u.status, u.password_hash FROM users u WHERE u.id = ? OR u.id IN (SELECT user_id FROM message_thread_participants WHERE thread_id = ?) ORDER BY u.name');
    $stmt->execute([(int) $archive['sender_id'], (int) $archive['thread_id']]);

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/** "a message from A to B, sent on 3 Jan 2027 at 4:10 PM": enough to know which one, never its text. */
function message_archive_line(array $archive, int $forUserId = 0): string
{
    $others = array_filter(message_archive_people($archive), static fn (array $p): bool => (int) $p['id'] !== (int) $archive['sender_id']);
    $place = $archive['client_id'] !== null || $archive['subject'] !== CHAT_DIRECT_SUBJECT ? 'in the chat "' . $archive['subject'] . '"' : 'to ' . implode(', ', array_column($others, 'name'));

    return 'a message from ' . ((int) $archive['sender_id'] === $forUserId ? 'you' : $archive['sender_name']) . ' ' . $place . ', sent on ' . app_date(substr((string) $archive['sent_at'], 0, 10)) . ' at ' . date('g:i A', strtotime((string) $archive['sent_at']));
}

/** Ask everybody of the chat, by message and by email. Returns what went wrong. */
function message_view_ask(int $archiveId, array $requester, string $reason): ?string
{
    $archive = message_archive_row($archiveId);
    $reason = mb_substr(trim($reason), 0, 500);
    $requesterId = (int) $requester['id'];
    if (!$archive || !user_is_super_admin($requester)) {
        return 'That message is not available.';
    }
    if ($reason === '') {
        return 'Write why you want to see it. The people in the chat will read this.';
    }
    $old = message_view_request($archiveId, $requesterId);
    $state = message_view_state($old);
    if (in_array($state['state'], ['waiting', 'allowed'], true)) {
        return 'You have already asked for this message.';
    }
    if ($state['state'] === 'refused' && strtotime((string) $old['created_at']) > time() - MESSAGE_VIEW_DAYS * 86400) {
        return 'This was refused. You can ask again ' . MESSAGE_VIEW_DAYS . ' days after the last request.';
    }
    $people = array_values(array_filter(message_archive_people($archive), static fn (array $p): bool => (int) $p['id'] !== $requesterId));
    $off = array_column(array_filter($people, static fn (array $p): bool => $p['status'] !== 'active'), 'name');
    if ($off !== []) {
        return 'Not possible: the login of ' . implode(', ', $off) . ' is switched off, so they cannot give permission.';
    }
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $pdo->prepare('INSERT INTO message_view_requests (company_id, archive_id, requested_by, reason, created_at) VALUES (?, ?, ?, ?, ?)')
            ->execute([(int) $archive['company_id'], $archiveId, $requesterId, $reason, date('Y-m-d H:i:s')]);
        $requestId = (int) $pdo->lastInsertId();
        foreach ($people as $person) {
            $pdo->prepare('INSERT INTO message_view_answers (request_id, user_id) VALUES (?, ?)')->execute([$requestId, (int) $person['id']]);
        }
        foreach ($people as $person) {
            $threadId = $person['role'] === 'customer'
                ? message_view_client_thread((int) $archive['company_id'], (int) $person['id'], $requesterId)
                : chat_direct_thread((int) $archive['company_id'], $requesterId, (int) $person['id']);
            if ($threadId > 0) {
                $pdo->prepare('INSERT INTO messages (thread_id, sender_id, body, view_request_id) VALUES (?, ?, ?, ?)')->execute([$threadId, $requesterId,
                    'I ask your permission to see ' . message_archive_line($archive, (int) $person['id']) . ".\nReason: " . $reason, $requestId]);
                $pdo->prepare('UPDATE message_threads SET updated_at = NOW() WHERE id = ?')->execute([$threadId]);
            }
        }
        $pdo->commit();
    } catch (Throwable $exception) {
        $pdo->rollBack();
        error_log('message view request ' . $archiveId . ': ' . $exception->getMessage());

        return 'The request could not be sent. Please try again.';
    }
    security_event('message_view_asked', 'success', 'Asked to see kept message ' . $archiveId . ': ' . $reason, (int) $archive['company_id'], $requesterId);
    chat_push_users(array_column($people, 'id'));
    foreach ($people as $person) {
        $link = message_view_link($requestId, (int) $person['id']);
        work_notice_send((string) $person['email'], 'Permission to see a message', 'Your permission is needed',
            '<p>Hello ' . e((string) $person['name']) . ',</p><p><strong>' . e((string) $requester['name']) . '</strong> (Super Admin) asks to see ' . e(message_archive_line($archive, (int) $person['id'])) . '.</p>'
            . work_notice_quote('Reason: ' . $reason)
            . '<p>The text stays hidden unless everybody asked says yes. You can say no.</p><p>' . action_email_button('Allow or refuse', $link, '#1676A3') . '</p>'
            . '<p style="font-size:12px;color:#66748c">This link answers in your name and works for ' . MESSAGE_VIEW_DAYS . ' days, so please do not forward this email.</p>');
    }

    return null;
}

/** A client has no private chat with the firm's people, so their request gets a chat of its own. */
function message_view_client_thread(int $companyId, int $clientUserId, int $requesterId): int
{
    $subject = 'Permission to see a message';
    $stmt = db()->prepare('SELECT cp.id, (SELECT t.id FROM message_threads t INNER JOIN message_thread_participants p ON p.thread_id = t.id AND p.user_id = ?
            WHERE t.client_id = cp.id AND t.subject = ? ORDER BY t.id LIMIT 1) AS thread_id
        FROM client_profiles cp WHERE cp.user_id = ? AND cp.company_id = ? ORDER BY cp.id LIMIT 1');
    $stmt->execute([$requesterId, $subject, $clientUserId, $companyId]);
    $client = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$client || (int) $client['thread_id'] > 0) {
        return (int) ($client['thread_id'] ?? 0);
    }
    db()->prepare('INSERT INTO message_threads (company_id, client_id, subject, created_by) VALUES (?, ?, ?, ?)')->execute([$companyId, (int) $client['id'], $subject, $requesterId]);
    $threadId = (int) db()->lastInsertId();
    foreach ([$requesterId, $clientUserId] as $userId) {
        db()->prepare('INSERT IGNORE INTO message_thread_participants (thread_id, user_id) VALUES (?, ?)')->execute([$threadId, $userId]);
    }

    return $threadId;
}

/** The signed code of one person for one request. Like message_reply_token(): changing the password ends it. */
function message_view_token(int $requestId, int $userId, string $passwordHash): string
{
    $signed = $requestId . '.' . $userId;

    return $signed . '.' . hash_hmac('sha256', 'message-view|' . $signed . '|' . $passwordHash, message_reply_secret());
}

function message_view_link(int $requestId, int $userId): string
{
    $stmt = db()->prepare('SELECT password_hash FROM users WHERE id = ?');
    $stmt->execute([$userId]);
    $path = 'message-permission.php?t=' . message_view_token($requestId, $userId, (string) $stmt->fetchColumn());

    return WORK_URL !== '' ? site_url('work', $path) : url($path);
}

/** Who answers what with this code: ['request', 'archive', 'user', 'answer', 'state'], or null. */
function message_view_context(string $token): ?array
{
    if (!chat_messages_ready() || !preg_match('/^([1-9]\d{0,9})\.([1-9]\d{0,9})\.[0-9a-f]{64}$/D', $token, $part)) {
        return null;
    }
    $stmt = db()->prepare("SELECT r.*, a.answer, u.id AS user_id, u.name AS user_name, u.password_hash, q.name AS requester_name, q.email AS requester_email
        FROM message_view_requests r INNER JOIN message_view_answers a ON a.request_id = r.id AND a.user_id = ?
        INNER JOIN users u ON u.id = a.user_id AND u.status = 'active' INNER JOIN users q ON q.id = r.requested_by WHERE r.id = ?");
    $stmt->execute([(int) $part[2], (int) $part[1]]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row || !hash_equals(message_view_token((int) $part[1], (int) $part[2], (string) $row['password_hash']), $token)) {
        return null;
    }
    unset($row['password_hash']);
    $archive = message_archive_row((int) $row['archive_id']);

    return $archive ? ['request' => $row, 'archive' => $archive, 'state' => message_view_state($row)['state']] : null;
}

/** Record one person's yes or no, and tell the Super Admin when it is decided. */
function message_view_answer(array $context, bool $allow): ?string
{
    $request = $context['request'];
    if ($context['state'] !== 'waiting' || $request['answer'] !== null) {
        return 'This request is already closed.';
    }
    $save = db()->prepare('UPDATE message_view_answers SET answer = ?, answered_at = ? WHERE request_id = ? AND user_id = ? AND answer IS NULL');
    $save->execute([$allow ? 'yes' : 'no', date('Y-m-d H:i:s'), (int) $request['id'], (int) $request['user_id']]);
    if ($save->rowCount() !== 1) {
        return 'This request is already closed.';
    }
    security_event('message_view_answer', 'success', ($allow ? 'Allowed' : 'Refused') . ' request ' . $request['id'] . ' to see a kept message.', (int) $request['company_id'], (int) $request['user_id']);
    $state = message_view_state($request)['state'];
    if ($state !== 'waiting') {
        $line = ucfirst(message_archive_line($context['archive']));
        work_notice_send((string) $request['requester_email'], $state === 'allowed' ? 'You may see the message' : 'Request to see a message refused', $state === 'allowed' ? 'Permission given' : 'Permission refused',
            '<p>' . e($line) . '.</p><p>' . ($state === 'allowed' ? 'Everybody allowed it. You can read it for ' . MESSAGE_VIEW_DAYS . ' days on the admin site, under Deleted Messages.' : e((string) $request['user_name']) . ' did not allow it, so the text stays hidden.') . '</p>');
    }

    return null;
}

/** The kept text, only while this Super Admin has everybody's permission. Each reading is written to the security log. */
function message_archive_open(int $archiveId, array $reader): ?array
{
    if (!user_is_super_admin($reader) || message_view_state(message_view_request($archiveId, (int) $reader['id']))['state'] !== 'allowed') {
        return null;
    }
    $archive = message_archive_row($archiveId);
    if ($archive) {
        security_event('message_view_read', 'success', 'Read kept message ' . $archiveId . ' with permission.', (int) $archive['company_id'], (int) $reader['id']);
    }

    return $archive;
}
