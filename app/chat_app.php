<?php
declare(strict_types=1);

/**
 * The Messages app (work.mbca.com.np/chat/) and everything that rings a phone:
 * people tagged with @Name, and a task given to somebody, which arrives in
 * their private chat with whoever gave it.
 *
 * - A phone signs in once and gets its own long-lived key (chat_devices). The
 *   key opens this app only, never the portal or a client's books. It stops when
 *   the account is switched off or its sessions are revoked.
 * - A phone is rung through its browser maker's push service (Google, Apple,
 *   Mozilla, Microsoft). That signal is EMPTY: no name and no text goes to
 *   them. The phone then asks this site what is new and shows it.
 */

const CHAT_APP_COOKIE = 'mbca_chat';
/** The subject that marks a private one-to-one chat. */
const CHAT_DIRECT_SUBJECT = 'Direct message';

function chat_app_ensure_schema(): void
{
    if (!table_exists('messages')) {
        return;
    }
    db()->exec("CREATE TABLE IF NOT EXISTS `chat_devices` (
        `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
        `user_id` INT UNSIGNED NOT NULL,
        `token_hash` CHAR(64) NOT NULL,
        `label` VARCHAR(120) DEFAULT NULL,
        `push_endpoint` VARCHAR(1000) DEFAULT NULL,
        `created_at` DATETIME NOT NULL,
        `last_seen_at` DATETIME DEFAULT NULL,
        `revoked_at` DATETIME DEFAULT NULL,
        PRIMARY KEY (`id`),
        UNIQUE KEY `uq_chat_device_token` (`token_hash`),
        KEY `idx_chat_device_user` (`user_id`),
        CONSTRAINT `fk_chat_device_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    // No foreign keys: the older messages table may not use the same number type.
    db()->exec("CREATE TABLE IF NOT EXISTS `message_mentions` (
        `message_id` INT UNSIGNED NOT NULL,
        `user_id` INT UNSIGNED NOT NULL,
        PRIMARY KEY (`message_id`, `user_id`),
        KEY `idx_message_mention_user` (`user_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    if (!column_exists('messages', 'task_id')) {
        db()->exec('ALTER TABLE `messages` ADD COLUMN `task_id` INT UNSIGNED DEFAULT NULL');
    }
}

function chat_app_ready(): bool
{
    return table_exists('chat_devices') && table_exists('message_mentions') && column_exists('messages', 'task_id');
}

// ---------------------------------------------------------------------------
// Who may use the app, and the phone's sign-in
// ---------------------------------------------------------------------------

/** The firm's staff and team members, its administrators and the Super Admin. */
function chat_app_user(int $userId): ?array
{
    if ($userId <= 0) {
        return null;
    }
    $stmt = db()->prepare("SELECT * FROM users WHERE id = ? AND status = 'active'");
    $stmt->execute([$userId]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$user) {
        return null;
    }
    $allowed = match ((string) $user['role']) {
        'admin' => (string) ($user['access_level'] ?? '') === 'super_admin' || (int) $user['company_id'] === attendance_firm_id(),
        'staff' => attendance_app_user($userId) !== null,
        default => false,
    };

    return $allowed ? $user : null;
}

function chat_app_cookie_put(string $value): void
{
    setcookie(CHAT_APP_COOKIE, $value, [
        'expires' => $value === '' ? time() - 86400 : time() + 86400 * 390,
        'path' => attendance_cookie_path(),
        'secure' => true,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

/** ['user' => row] when the password is right, else ['error' => text]. Shares the portal's limit on wrong tries. */
function chat_app_check_login(string $email, string $password): array
{
    if ($email === '' || $password === '') {
        return ['error' => 'Enter your email and password.'];
    }
    if (login_is_throttled($email)) {
        security_event('login_throttled', 'denied', 'Messages app: too many failed attempts.', null, null, $email);

        return ['error' => 'Too many failed attempts. Please wait a few minutes and try again.'];
    }
    $account = user_by_email($email);
    if (!$account || !user_status_allows_login($account) || !password_verify($password, (string) $account['password_hash'])) {
        security_event('login_failed', 'failure', 'Messages app: invalid credentials or inactive account.', null, $account ? (int) $account['id'] : null, $email);

        return ['error' => 'Incorrect email or password.'];
    }
    $user = chat_app_user((int) $account['id']);
    if (!$user) {
        security_event('login_wrong_site', 'denied', 'Messages app is for the firm\'s own people.', null, (int) $account['id'], $email);

        return ['error' => 'This app is only for the team of M. Bista & Associates.'];
    }

    return ['user' => $user];
}

function chat_app_device_start(array $user, string $model): void
{
    $token = bin2hex(random_bytes(32));
    $now = date('Y-m-d H:i:s');
    db()->prepare('INSERT INTO chat_devices (user_id, token_hash, label, created_at, last_seen_at) VALUES (?, ?, ?, ?, ?)')->execute([
        (int) $user['id'], hash('sha256', $token), attendance_device_label((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), $model), $now, $now,
    ]);
    chat_app_cookie_put($token);
    security_event('login', 'success', 'Signed in to the Messages app.', attendance_firm_id() ?: null, (int) $user['id'], (string) $user['email']);
}

/** The signed-in phone and its person: ['device' => row, 'user' => row], or null. */
function chat_app_device_current(): ?array
{
    $token = $_COOKIE[CHAT_APP_COOKIE] ?? '';
    if (!is_string($token) || !preg_match('/^[a-f0-9]{64}$/D', $token)) {
        return null;
    }
    $stmt = db()->prepare('SELECT * FROM chat_devices WHERE token_hash = ? AND revoked_at IS NULL LIMIT 1');
    $stmt->execute([hash('sha256', $token)]);
    $device = $stmt->fetch(PDO::FETCH_ASSOC);
    $user = $device ? chat_app_user((int) $device['user_id']) : null;
    if (!$user || (!empty($user['sessions_valid_from']) && strtotime((string) $user['sessions_valid_from']) > strtotime((string) $device['created_at']))) {
        return null;
    }
    if (strtotime((string) $device['last_seen_at']) < time() - 3600) {
        db()->prepare('UPDATE chat_devices SET last_seen_at = ? WHERE id = ?')->execute([date('Y-m-d H:i:s'), (int) $device['id']]);
    }

    return ['device' => $device, 'user' => $user];
}

function chat_app_device_revoke(int $deviceId): void
{
    db()->prepare('UPDATE chat_devices SET revoked_at = ?, push_endpoint = NULL WHERE id = ? AND revoked_at IS NULL')->execute([date('Y-m-d H:i:s'), $deviceId]);
}

// ---------------------------------------------------------------------------
// Tagging people: @Name
// ---------------------------------------------------------------------------

/**
 * People named with @ in a text, out of [id => name]. The longest name wins, so
 * "@Ram Thapa" is not taken for "Ram".
 *
 * @return int[]
 */
function chat_mentioned_ids(string $body, array $people): array
{
    uasort($people, static fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));
    $found = [];
    foreach ($people as $id => $name) {
        $name = trim((string) $name);
        if ($name === '') {
            continue;
        }
        $body = (string) preg_replace_callback('/(?<![\p{L}\p{N}@])@' . preg_quote($name, '/') . '(?![\p{L}\p{N}])/iu', static function () use (&$found, $id): string {
            $found[] = (int) $id;

            return ' ';
        }, $body);
    }

    return array_values(array_unique($found));
}

/** A message as HTML, with the tagged names marked. */
function chat_text_html(string $body, array $names): string
{
    $html = e($body);
    if ($names !== []) {
        usort($names, static fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));
        $pattern = implode('|', array_map(static fn (string $name): string => preg_quote(e(trim($name)), '/'), $names));
        $html = (string) preg_replace('/@(' . $pattern . ')(?![\p{L}\p{N}])/iu', '<b class="chat-at">@$1</b>', $html);
    }

    return nl2br($html);
}

/** Names tagged in these messages: [message id => [name, ..]]. */
function chat_mention_names(array $messageIds): array
{
    $messageIds = array_filter(array_map('intval', $messageIds));
    if ($messageIds === [] || !chat_app_ready()) {
        return [];
    }
    $names = [];
    foreach (db()->query('SELECT x.message_id, u.name FROM message_mentions x INNER JOIN users u ON u.id = x.user_id WHERE x.message_id IN (' . implode(',', $messageIds) . ')') as $row) {
        $names[(int) $row['message_id']][] = (string) $row['name'];
    }

    return $names;
}

/**
 * Right after a message is saved: note who was tagged, then ring the phones.
 * A failure here is logged and never loses the message.
 */
function chat_message_saved(int $messageId): void
{
    if (!chat_app_ready()) {
        return;
    }
    try {
        $stmt = db()->prepare('SELECT thread_id, sender_id, body FROM messages WHERE id = ?');
        $stmt->execute([$messageId]);
        $message = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$message) {
            return;
        }
        $stmt = db()->prepare("SELECT u.id, u.name FROM message_thread_participants p INNER JOIN users u ON u.id = p.user_id WHERE p.thread_id = ? AND u.id <> ? AND u.status = 'active'");
        $stmt->execute([(int) $message['thread_id'], (int) $message['sender_id']]);
        $people = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
        chat_mentions_save($messageId);
        chat_push_users(array_map('intval', array_keys($people)));
    } catch (Throwable $exception) {
        error_log('chat message ' . $messageId . ': ' . $exception->getMessage());
    }
}

/** Note who is tagged in a message, out of the other people in its chat. */
function chat_mentions_save(int $messageId): void
{
    $stmt = db()->prepare("SELECT u.id, u.name, m.body FROM messages m INNER JOIN message_thread_participants p ON p.thread_id = m.thread_id AND p.user_id <> m.sender_id INNER JOIN users u ON u.id = p.user_id WHERE m.id = ? AND u.status = 'active'");
    $stmt->execute([$messageId]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows !== [] ? chat_mentioned_ids((string) $rows[0]['body'], array_column($rows, 'name', 'id')) : [] as $userId) {
        db()->prepare('INSERT IGNORE INTO message_mentions (message_id, user_id) VALUES (?, ?)')->execute([$messageId, $userId]);
    }
}

// ---------------------------------------------------------------------------
// A task given to somebody
// ---------------------------------------------------------------------------

/** The private chat of two people, made when there is none. */
function chat_direct_thread(int $companyId, int $first, int $second): int
{
    $stmt = db()->prepare('SELECT t.id FROM message_threads t
        INNER JOIN message_thread_participants a ON a.thread_id = t.id AND a.user_id = ?
        INNER JOIN message_thread_participants b ON b.thread_id = t.id AND b.user_id = ?
        WHERE t.company_id = ? AND t.client_id IS NULL AND t.subject = ? ORDER BY t.id LIMIT 1');
    $stmt->execute([$first, $second, $companyId, CHAT_DIRECT_SUBJECT]);
    $threadId = (int) $stmt->fetchColumn();
    if ($threadId <= 0) {
        db()->prepare('INSERT INTO message_threads (company_id, client_id, subject, created_by) VALUES (?, NULL, ?, ?)')->execute([$companyId, CHAT_DIRECT_SUBJECT, $first]);
        $threadId = (int) db()->lastInsertId();
        foreach ([$first, $second] as $userId) {
            db()->prepare('INSERT IGNORE INTO message_thread_participants (thread_id, user_id) VALUES (?, ?)')->execute([$threadId, $userId]);
        }
    }

    return $threadId;
}

/**
 * "New task for you" in the chat between $actorId and each of $userIds, and on
 * their phones. No message email: the task has its own email already.
 */
function chat_task_given(int $taskId, array $userIds, int $actorId, string $step = ''): void
{
    if (!chat_app_ready() || $actorId <= 0) {
        return;
    }
    try {
        $stmt = db()->prepare('SELECT t.company_id, t.title, t.priority, t.due_date, t.status, cp.organization_name FROM client_tasks t INNER JOIN client_profiles cp ON cp.id = t.client_id WHERE t.id = ?');
        $stmt->execute([$taskId]);
        $task = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$task || !in_array($task['status'], WORK_TASK_OPEN, true)) {
            return;
        }
        $body = implode("\n", array_filter([
            $step !== '' ? 'A step of a task for you: ' . $step : 'New task for you',
            (string) $task['title'],
            'Client: ' . $task['organization_name'],
            'Due: ' . ($task['due_date'] ? app_date((string) $task['due_date']) : 'no date set'),
            in_array($task['priority'], ['high', 'urgent'], true) ? 'Priority: ' . ucfirst((string) $task['priority']) : '',
        ]));
        chat_task_message($taskId, $userIds, $actorId, $body);
    } catch (Throwable $exception) {
        error_log('chat task ' . $taskId . ': ' . $exception->getMessage());
    }
}

/** A message about a task from one person to others, each in their private chat, with a link to the task. */
function chat_task_message(int $taskId, array $userIds, int $actorId, string $body): void
{
    if (!chat_app_ready() || $actorId <= 0) {
        return;
    }
    try {
        $stmt = db()->prepare('SELECT company_id FROM client_tasks WHERE id = ?');
        $stmt->execute([$taskId]);
        $companyId = (int) $stmt->fetchColumn();
        $told = [];
        foreach (work_notice_people($userIds, $actorId) as $person) {
            $threadId = chat_direct_thread($companyId, $actorId, (int) $person['id']);
            db()->prepare('INSERT INTO messages (thread_id, sender_id, body, task_id) VALUES (?, ?, ?, ?)')->execute([$threadId, $actorId, $body, $taskId]);
            db()->prepare('UPDATE message_threads SET updated_at = NOW() WHERE id = ?')->execute([$threadId]);
            $told[] = (int) $person['id'];
        }
        chat_push_users($told);
    } catch (Throwable $exception) {
        error_log('chat task ' . $taskId . ': ' . $exception->getMessage());
    }
}

// ---------------------------------------------------------------------------
// Ringing the phones (Web Push without content)
// ---------------------------------------------------------------------------

function chat_base64url(string $bytes): string
{
    return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
}

/** Only the browser makers' own push services: the address comes from the phone. */
function chat_push_endpoint_ok(string $endpoint): bool
{
    $url = strlen($endpoint) <= 1000 ? parse_url($endpoint) : false;
    if (!is_array($url) || ($url['scheme'] ?? '') !== 'https' || isset($url['port']) || isset($url['user'])) {
        return false;
    }

    return preg_match('/^(fcm\.googleapis\.com|([a-z0-9-]+\.)*push\.services\.mozilla\.com|([a-z0-9-]+\.)*notify\.windows\.com|([a-z0-9-]+\.)*push\.apple\.com)$/D', strtolower((string) ($url['host'] ?? ''))) === 1;
}

/**
 * This site's own key pair for push, made once and kept with the settings.
 *
 * @return array{private: string, public: string}|null
 */
function chat_push_keys(): ?array
{
    $read = static fn (): ?array => json_decode((string) db()->query("SELECT setting_value FROM settings WHERE company_id = 0 AND setting_key = 'chat_push_keys'")->fetchColumn(), true);
    $keys = $read();
    if (!is_array($keys)) {
        $key = function_exists('openssl_pkey_new') ? openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]) : false;
        if (!$key || !openssl_pkey_export($key, $private)) {
            error_log('chat push: this server cannot make the key (openssl).');

            return null;
        }
        $point = openssl_pkey_get_details($key)['ec'];
        $public = "\x04" . str_pad($point['x'], 32, "\0", STR_PAD_LEFT) . str_pad($point['y'], 32, "\0", STR_PAD_LEFT);
        db()->prepare("INSERT IGNORE INTO settings (company_id, setting_key, setting_value) VALUES (0, 'chat_push_keys', ?)")
            ->execute([json_encode(['private' => $private, 'public' => chat_base64url($public)])]);
        $keys = $read();
    }

    return is_array($keys) && isset($keys['private'], $keys['public']) ? $keys : null;
}

/** The signed line that tells a push service this site is allowed to ring the phone. */
function chat_push_authorization(string $endpoint, array $keys): ?string
{
    $url = parse_url($endpoint);
    $signed = chat_base64url((string) json_encode(['typ' => 'JWT', 'alg' => 'ES256'])) . '.' . chat_base64url((string) json_encode([
        'aud' => 'https://' . $url['host'], 'exp' => time() + 43200, 'sub' => site_url('work'),
    ], JSON_UNESCAPED_SLASHES));
    if (!openssl_sign($signed, $der, $keys['private'], OPENSSL_ALGO_SHA256)) {
        return null;
    }
    // openssl gives the two numbers wrapped (DER); the push services want them bare.
    $at = 2;
    $raw = '';
    foreach ([0, 1] as $part) {
        $length = ord($der[$at + 1]);
        $raw .= str_pad(ltrim(substr($der, $at + 2, $length), "\0"), 32, "\0", STR_PAD_LEFT);
        $at += 2 + $length;
    }

    return 'vapid t=' . $signed . '.' . chat_base64url($raw) . ', k=' . $keys['public'];
}

/** Ring every phone of these people. At most a few seconds, whatever happens. */
function chat_push_users(array $userIds): int
{
    $userIds = array_values(array_unique(array_filter(array_map('intval', $userIds))));
    if (isset($GLOBALS['chat_push_hold'])) {
        // Many at once (the morning's repeating tasks): each phone rings once, at the end.
        $GLOBALS['chat_push_hold'] = array_merge($GLOBALS['chat_push_hold'], $userIds);

        return 0;
    }
    if ($userIds === [] || !function_exists('curl_multi_init')) {
        return 0;
    }
    $devices = db()->query("SELECT d.id, d.push_endpoint FROM chat_devices d INNER JOIN users u ON u.id = d.user_id
        WHERE d.revoked_at IS NULL AND d.push_endpoint IS NOT NULL AND u.status = 'active'
          AND (u.sessions_valid_from IS NULL OR u.sessions_valid_from <= d.created_at)
          AND d.user_id IN (" . implode(',', $userIds) . ') LIMIT 200')->fetchAll(PDO::FETCH_KEY_PAIR);
    $keys = $devices !== [] ? chat_push_keys() : null;
    if ($keys === null) {
        return 0;
    }
    $multi = curl_multi_init();
    $calls = [];
    foreach ($devices as $deviceId => $endpoint) {
        $authorization = chat_push_endpoint_ok((string) $endpoint) ? chat_push_authorization((string) $endpoint, $keys) : null;
        if ($authorization === null) {
            continue;
        }
        $call = curl_init((string) $endpoint);
        curl_setopt_array($call, [
            CURLOPT_POST => true, CURLOPT_POSTFIELDS => '', CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => 5, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_HTTPHEADER => ['Authorization: ' . $authorization, 'TTL: 86400', 'Urgency: high', 'Content-Length: 0'],
        ]);
        curl_multi_add_handle($multi, $call);
        $calls[$deviceId] = $call;
    }
    $until = microtime(true) + 6;
    do {
        curl_multi_exec($multi, $running);
        if ($running) {
            curl_multi_select($multi, 0.5);
        }
    } while ($running && microtime(true) < $until);
    $rung = 0;
    foreach ($calls as $deviceId => $call) {
        $status = (int) curl_getinfo($call, CURLINFO_RESPONSE_CODE);
        if ($status >= 200 && $status < 300) {
            $rung++;
        } elseif ($status === 404 || $status === 410) {
            // The person switched notifications off, or removed the app.
            db()->prepare('UPDATE chat_devices SET push_endpoint = NULL WHERE id = ?')->execute([$deviceId]);
        } else {
            error_log('chat push, phone ' . $deviceId . ': answer ' . $status . ' ' . curl_error($call));
        }
        curl_multi_remove_handle($multi, $call);
    }
    curl_multi_close($multi);

    return $rung;
}

/** The newest unread message of this person, as a notification. */
function chat_push_latest(int $userId): ?array
{
    $stmt = db()->prepare("SELECT m.id, m.thread_id, m.body, m.attachment_name, u.name AS sender, t.subject, cp.organization_name,
            (SELECT COUNT(*) FROM message_thread_participants x WHERE x.thread_id = t.id) AS people,
            EXISTS (SELECT 1 FROM message_mentions x WHERE x.message_id = m.id AND x.user_id = p.user_id) AS tagged
        FROM message_thread_participants p
        INNER JOIN messages m ON m.thread_id = p.thread_id AND m.sender_id <> p.user_id
        INNER JOIN message_threads t ON t.id = m.thread_id AND t.company_id = ?
        INNER JOIN users u ON u.id = m.sender_id
        LEFT JOIN client_profiles cp ON cp.id = t.client_id
        WHERE p.user_id = ? AND (p.last_read_at IS NULL OR m.created_at > p.last_read_at) AND " . chat_seen_sql('m', 'p.user_id') . "
        ORDER BY m.id DESC LIMIT 1");
    $stmt->execute([attendance_firm_id(), $userId]);
    $message = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$message) {
        return null;
    }
    $place = $message['subject'] === CHAT_DIRECT_SUBJECT ? '' : (string) ($message['organization_name'] ?: $message['subject']);
    $text = trim((string) $message['body']) !== '' ? trim((string) $message['body']) : 'File: ' . $message['attachment_name'];

    return [
        'title' => $message['sender'] . ((int) $message['tagged'] === 1 ? ' tagged you' : '') . ($place !== '' ? ' (' . $place . ')' : ''),
        'body' => mb_strimwidth($text, 0, 180, '…'),
        'thread_id' => (int) $message['thread_id'],
        'id' => (int) $message['id'],
        'unread' => unread_message_thread_count($userId),
    ];
}
