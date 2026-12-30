<?php
declare(strict_types=1);

/**
 * The Attendance app (work.mbca.com.np/attendance/): the firm's own staff check
 * in and out from their phone and nothing else.
 *
 * - A phone signs in once with the staff login and gets its own long-lived key
 *   (attendance_devices). The key opens this app only, never the portal, so a
 *   lost phone cannot reach a client's books. It stops when the account is
 *   switched off, its sessions are revoked, or the Super Admin removes the phone.
 * - `attendance` stays the record of the day that payroll and reports read.
 *   attendance_punches keeps the evidence beside it: place, distance from the
 *   office, internet address and phone. Nothing here rewrites a punch.
 * - The time is always the server's. The place is what the phone reports; a
 *   phone can be made to report a false one.
 */

const ATTENDANCE_COOKIE = 'mbca_attendance';
const ATTENDANCE_LINK_DAYS = 7;

function attendance_app_ensure_schema(): void
{
    db()->exec("CREATE TABLE IF NOT EXISTS `attendance_devices` (
        `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
        `user_id` INT UNSIGNED NOT NULL,
        `token_hash` CHAR(64) NOT NULL,
        `phone_key` CHAR(64) DEFAULT NULL,
        `label` VARCHAR(120) DEFAULT NULL,
        `created_at` DATETIME NOT NULL,
        `last_seen_at` DATETIME DEFAULT NULL,
        `revoked_at` DATETIME DEFAULT NULL,
        PRIMARY KEY (`id`),
        UNIQUE KEY `uq_attendance_device_token` (`token_hash`),
        KEY `idx_attendance_device_user` (`user_id`),
        CONSTRAINT `fk_attendance_device_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    db()->exec("CREATE TABLE IF NOT EXISTS `attendance_punches` (
        `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
        `company_id` INT UNSIGNED NOT NULL,
        `staff_user_id` INT UNSIGNED NOT NULL,
        `attendance_date` DATE NOT NULL,
        `kind` ENUM('in','out') NOT NULL,
        `punched_at` DATETIME NOT NULL,
        `location_status` VARCHAR(20) NOT NULL DEFAULT 'none',
        `latitude` DECIMAL(9,6) DEFAULT NULL,
        `longitude` DECIMAL(9,6) DEFAULT NULL,
        `accuracy_m` INT UNSIGNED DEFAULT NULL,
        `office_name` VARCHAR(80) DEFAULT NULL,
        `distance_m` INT UNSIGNED DEFAULT NULL,
        `at_office` TINYINT(1) DEFAULT NULL,
        `ip_address` VARCHAR(60) DEFAULT NULL,
        `device_label` VARCHAR(120) DEFAULT NULL,
        `phone_key` CHAR(64) DEFAULT NULL,
        `note` VARCHAR(255) DEFAULT NULL,
        `notified_at` DATETIME DEFAULT NULL,
        `notify_claimed_at` DATETIME DEFAULT NULL,
        `notify_tries` TINYINT UNSIGNED NOT NULL DEFAULT 0,
        `notify_error` VARCHAR(255) DEFAULT NULL,
        PRIMARY KEY (`id`),
        UNIQUE KEY `uq_attendance_punch` (`staff_user_id`, `attendance_date`, `kind`),
        KEY `idx_attendance_punch_day` (`company_id`, `attendance_date`),
        KEY `idx_attendance_punch_phone` (`phone_key`, `attendance_date`),
        CONSTRAINT `fk_attendance_punch_company` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`) ON DELETE CASCADE,
        CONSTRAINT `fk_attendance_punch_staff` FOREIGN KEY (`staff_user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    db()->exec("CREATE TABLE IF NOT EXISTS `attendance_request_links` (
        `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
        `request_id` INT UNSIGNED NOT NULL,
        `token_hash` CHAR(64) NOT NULL,
        `email` VARCHAR(190) NOT NULL,
        `expires_at` DATETIME NOT NULL,
        `used_at` DATETIME DEFAULT NULL,
        `used_action` VARCHAR(20) DEFAULT NULL,
        `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`),
        UNIQUE KEY `uq_attendance_request_link` (`token_hash`),
        KEY `idx_attendance_request_link` (`request_id`),
        CONSTRAINT `fk_attendance_request_link` FOREIGN KEY (`request_id`) REFERENCES `attendance_correction_requests` (`id`) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

function attendance_app_ready(): bool
{
    return table_exists('attendance_punches') && table_exists('attendance_devices') && table_exists('attendance_request_links');
}

// ---------------------------------------------------------------------------
// Settings and who may use the app
// ---------------------------------------------------------------------------

function attendance_firm_id(): int
{
    return (int) (company_by_code('MBAACA')['id'] ?? 0);
}

function attendance_setting_on(string $key): bool
{
    require_once __DIR__ . '/whatsapp.php';

    return wa_setting($key, '1') === '1';
}

/** [['name' => .., 'lat' => .., 'lng' => .., 'radius' => metres], ..] */
function attendance_offices(): array
{
    require_once __DIR__ . '/whatsapp.php';
    $offices = json_decode(wa_setting('attendance_offices', '[]'), true);

    return is_array($offices) ? array_values(array_filter($offices, static fn($o): bool => is_array($o) && isset($o['name'], $o['lat'], $o['lng'], $o['radius']))) : [];
}

/** The firm's working hours, whatever company is open (setting() follows the open one). */
function attendance_work_time(string $key, string $default): string
{
    $stmt = db()->prepare('SELECT setting_value FROM settings WHERE setting_key = ? AND company_id IN (0, ?) ORDER BY company_id DESC LIMIT 1');
    $stmt->execute([$key, attendance_firm_id()]);
    $value = (string) ($stmt->fetchColumn() ?: '');

    return preg_match('/^\d{2}:\d{2}$/', $value) ? $value : $default;
}

/** Late or early, or nothing. $day is the attendance date: a check-out after midnight belongs to the day before. */
function attendance_punch_flag(string $kind, string $at, ?string $day = null): string
{
    $day ??= substr($at, 0, 10);
    if ($day !== substr($at, 0, 10) || office_day($day) !== null) {
        return '';
    }
    $time = date('H:i', strtotime($at));
    if ($kind === 'in') {
        return $time > attendance_work_time('work_start_time', '10:00') ? 'Late' : '';
    }

    return $time < attendance_work_time('work_end_time', '18:00') ? 'Early' : '';
}

/** The firm's own staff and the members of its teams. Rows of id, name, email, status, sessions_valid_from. */
function attendance_app_staff(?int $userId = null): array
{
    $firmId = attendance_firm_id();
    if ($firmId <= 0) {
        return [];
    }
    $teams = table_exists('teams') && table_exists('team_members')
        ? ' OR u.id IN (SELECT m.user_id FROM team_members m INNER JOIN teams t ON t.id = m.team_id WHERE t.is_active = 1 AND (t.company_id IS NULL OR t.company_id = ' . $firmId . '))
            OR u.id IN (SELECT t.leader_user_id FROM teams t WHERE t.is_active = 1 AND (t.company_id IS NULL OR t.company_id = ' . $firmId . '))' : '';
    $stmt = db()->prepare("SELECT u.id, u.name, u.email, u.status, u.role, " . (column_exists('users', 'sessions_valid_from') ? 'u.sessions_valid_from' : 'NULL AS sessions_valid_from') . "
        FROM users u WHERE u.role = 'staff' AND u.status = 'active' AND (u.company_id = $firmId$teams)" . ($userId !== null ? ' AND u.id = ' . $userId : '') . ' ORDER BY u.name');
    $stmt->execute();

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function attendance_app_user(int $userId): ?array
{
    return $userId > 0 ? (attendance_app_staff($userId)[0] ?? null) : null;
}

// ---------------------------------------------------------------------------
// The phone's sign-in
// ---------------------------------------------------------------------------

function attendance_cookie_path(): string
{
    return rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/'))), '/') . '/';
}

function attendance_cookie_put(string $value): void
{
    setcookie(ATTENDANCE_COOKIE, $value, [
        'expires' => $value === '' ? time() - 86400 : time() + 86400 * 390,
        'path' => attendance_cookie_path(),
        'secure' => true,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

/** A readable name for the phone: "Samsung SM-A155F, Android, Chrome". */
function attendance_device_label(string $agent, string $model = ''): string
{
    $system = match (true) {
        str_contains($agent, 'iPhone') => 'iPhone',
        str_contains($agent, 'iPad') => 'iPad',
        str_contains($agent, 'Android') => 'Android',
        str_contains($agent, 'Windows') => 'Windows computer',
        str_contains($agent, 'Macintosh') => 'Mac',
        default => 'Unknown device',
    };
    $browser = match (true) {
        str_contains($agent, 'SamsungBrowser') => 'Samsung Internet',
        str_contains($agent, 'Edg') => 'Edge',
        str_contains($agent, 'Firefox') || str_contains($agent, 'FxiOS') => 'Firefox',
        str_contains($agent, 'Chrome') || str_contains($agent, 'CriOS') => 'Chrome',
        str_contains($agent, 'Safari') => 'Safari',
        default => '',
    };
    $model = trim((string) preg_replace('/[^A-Za-z0-9 ._()+-]/', '', $model));

    return mb_substr(implode(', ', array_filter([$model, $system, $browser])), 0, 120);
}

/**
 * Check a staff login for this app. Returns ['user' => row] when the password
 * is right, or ['error' => text]. Shares the portal's limit on wrong tries.
 */
function attendance_check_login(string $email, string $password): array
{
    if ($email === '' || $password === '') {
        return ['error' => 'Enter your email and password.'];
    }
    if (login_is_throttled($email)) {
        security_event('login_throttled', 'denied', 'Attendance app: too many failed attempts.', null, null, $email);

        return ['error' => 'Too many failed attempts. Please wait a few minutes and try again.'];
    }
    $account = user_by_email($email);
    if (!$account || !user_status_allows_login($account) || !password_verify($password, (string) $account['password_hash'])) {
        security_event('login_failed', 'failure', 'Attendance app: invalid credentials or inactive account.', null, $account ? (int) $account['id'] : null, $email);

        return ['error' => 'Incorrect email or password.'];
    }
    $user = attendance_app_user((int) $account['id']);
    if (!$user) {
        security_event('login_wrong_site', 'denied', 'Attendance app is for the firm\'s own staff.', null, (int) $account['id'], $email);

        return ['error' => 'This app is only for the staff of M. Bista & Associates.'];
    }

    return ['user' => $user];
}

/** Remember this phone for $user: returns after setting its key as a cookie. */
function attendance_device_start(array $user, string $phoneId, string $model): void
{
    $token = bin2hex(random_bytes(32));
    db()->prepare('INSERT INTO attendance_devices (user_id, token_hash, phone_key, label, created_at, last_seen_at) VALUES (?, ?, ?, ?, ?, ?)')->execute([
        (int) $user['id'], hash('sha256', $token), $phoneId !== '' ? hash('sha256', $phoneId) : null,
        attendance_device_label((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), $model), date('Y-m-d H:i:s'), date('Y-m-d H:i:s'),
    ]);
    attendance_cookie_put($token);
    security_event('login', 'success', 'Signed in to the Attendance app.', attendance_firm_id() ?: null, (int) $user['id'], (string) $user['email']);
}

/** The signed-in phone and its person: ['device' => row, 'user' => row], or null. */
function attendance_device_current(): ?array
{
    $token = $_COOKIE[ATTENDANCE_COOKIE] ?? '';
    if (!is_string($token) || !preg_match('/^[a-f0-9]{64}$/D', $token)) {
        return null;
    }
    $stmt = db()->prepare('SELECT * FROM attendance_devices WHERE token_hash = ? AND revoked_at IS NULL LIMIT 1');
    $stmt->execute([hash('sha256', $token)]);
    $device = $stmt->fetch(PDO::FETCH_ASSOC);
    $user = $device ? attendance_app_user((int) $device['user_id']) : null;
    if (!$user || (!empty($user['sessions_valid_from']) && strtotime((string) $user['sessions_valid_from']) > strtotime((string) $device['created_at']))) {
        return null;
    }
    if (strtotime((string) $device['last_seen_at']) < time() - 3600) {
        db()->prepare('UPDATE attendance_devices SET last_seen_at = ? WHERE id = ?')->execute([date('Y-m-d H:i:s'), (int) $device['id']]);
    }

    return ['device' => $device, 'user' => $user];
}

function attendance_device_revoke(int $deviceId): void
{
    db()->prepare('UPDATE attendance_devices SET revoked_at = ? WHERE id = ? AND revoked_at IS NULL')->execute([date('Y-m-d H:i:s'), $deviceId]);
}

// ---------------------------------------------------------------------------
// Checking in and out
// ---------------------------------------------------------------------------

function attendance_distance_m(float $lat1, float $lng1, float $lat2, float $lng2): int
{
    $a = sin(deg2rad($lat2 - $lat1) / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin(deg2rad($lng2 - $lng1) / 2) ** 2;

    return (int) round(6371000 * 2 * atan2(sqrt($a), sqrt(1 - $a)));
}

/** What the phone sent about its place, checked: status, latitude, longitude, accuracy and the nearest office. */
function attendance_place(array $input): array
{
    $place = ['status' => 'none', 'lat' => null, 'lng' => null, 'accuracy' => null, 'office' => null, 'distance' => null, 'at_office' => null];
    $lat = $input['lat'] ?? null;
    $lng = $input['lng'] ?? null;
    if (!is_numeric($lat) || !is_numeric($lng) || abs((float) $lat) > 90 || abs((float) $lng) > 180) {
        $status = (string) ($input['location_error'] ?? '');
        $place['status'] = in_array($status, ['denied', 'unavailable', 'timeout'], true) ? $status : 'none';

        return $place;
    }
    $place = ['status' => 'ok', 'lat' => round((float) $lat, 6), 'lng' => round((float) $lng, 6)] + $place;
    $place['accuracy'] = is_numeric($input['accuracy'] ?? null) ? (int) min(1000000, max(0, round((float) $input['accuracy']))) : null;
    foreach (attendance_offices() as $office) {
        $distance = attendance_distance_m($place['lat'], $place['lng'], (float) $office['lat'], (float) $office['lng']);
        if ($place['distance'] === null || $distance < $place['distance']) {
            $place['distance'] = $distance;
            $place['office'] = mb_substr((string) $office['name'], 0, 80);
            $place['at_office'] = $distance <= (int) $office['radius'] ? 1 : 0;
        }
    }

    return $place;
}

function attendance_distance_text(int $metres): string
{
    return $metres < 1000 ? $metres . ' m' : number_format($metres / 1000, $metres < 10000 ? 1 : 0) . ' km';
}

/** "At Head Office", "4.2 km from Head Office", "Location recorded" or why there is none. */
function attendance_place_text(array $punch): string
{
    if ($punch['location_status'] !== 'ok') {
        return match ($punch['location_status']) {
            'denied' => 'Location not allowed',
            'unavailable', 'timeout' => 'Location not found',
            default => 'No location',
        };
    }
    if ($punch['office_name'] === null) {
        return 'Location recorded';
    }

    return (int) $punch['at_office'] === 1 ? 'At ' . $punch['office_name'] : attendance_distance_text((int) $punch['distance_m']) . ' from ' . $punch['office_name'];
}

/** Opens the place in Google Maps; $directions starts navigation to it. */
function attendance_map_url(array $punch, bool $directions = false): string
{
    if ($punch['latitude'] === null || $punch['longitude'] === null) {
        return '';
    }
    $spot = rawurlencode((float) $punch['latitude'] . ',' . (float) $punch['longitude']);

    return 'https://www.google.com/maps/' . ($directions ? 'dir/?api=1&destination=' : 'search/?api=1&query=') . $spot;
}

/**
 * The day this person is on now: today's row, or last night's if they checked
 * in within 16 hours and never checked out. ['date' => .., 'in' => .., 'out' => ..]
 */
function attendance_current_day(int $userId, bool $lock = false): array
{
    $stmt = db()->prepare('SELECT id, attendance_date, check_in_time, check_out_time FROM attendance
        WHERE staff_user_id = ? AND attendance_date IN (?, ?) ORDER BY attendance_date DESC' . ($lock ? ' FOR UPDATE' : ''));
    $today = date('Y-m-d');
    $stmt->execute([$userId, $today, date('Y-m-d', strtotime('-1 day'))]);
    $empty = ['id' => 0, 'date' => $today, 'in' => null, 'out' => null];
    $todayRow = null;
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $day = ['id' => (int) $row['id'], 'date' => $row['attendance_date'], 'in' => $row['check_in_time'], 'out' => $row['check_out_time']];
        if ($day['date'] === $today) {
            $todayRow = $day;
            if ($day['in'] !== null) {
                return $day;
            }
        } elseif ($day['in'] !== null && $day['out'] === null && strtotime($day['in']) > time() - 16 * 3600) {
            return $day;
        }
    }

    return $todayRow ?? $empty;
}

/** Record one check-in or check-out. Returns ['ok' => bool, 'message' => text]. */
function attendance_punch(array $user, array $device, string $kind, array $input): array
{
    if (!in_array($kind, ['in', 'out'], true)) {
        return ['ok' => false, 'message' => 'Nothing recorded.'];
    }
    $place = attendance_place($input);
    if ($place['status'] !== 'ok' && attendance_setting_on('attendance_require_location')) {
        return ['ok' => false, 'message' => 'Location is needed. Turn on Location on your phone, allow it for this app, and try again.', 'location' => true];
    }
    $userId = (int) $user['id'];
    $firmId = attendance_firm_id();
    $now = date('Y-m-d H:i:s');

    db()->beginTransaction();
    try {
        // One punch at a time for one person: a double tap waits here.
        db()->prepare('SELECT id FROM users WHERE id = ? FOR UPDATE')->execute([$userId]);
        $day = attendance_current_day($userId, true);
        $problem = match (true) {
            $kind === 'in' && $day['in'] !== null && $day['out'] === null => 'You already checked in at ' . date('g:i A', strtotime($day['in'])) . '.',
            $day['in'] !== null && $day['out'] !== null => 'You already checked in and out today.',
            $kind === 'out' && $day['in'] === null => 'Check in first.',
            default => null,
        };
        if ($problem !== null) {
            db()->rollBack();

            return ['ok' => false, 'message' => $problem];
        }

        $phoneKey = $device['phone_key'] ?? null;
        $notes = [];
        if ($phoneKey !== null) {
            $others = db()->prepare('SELECT DISTINCT u.name FROM attendance_punches p INNER JOIN users u ON u.id = p.staff_user_id
                WHERE p.phone_key = ? AND p.attendance_date = ? AND p.staff_user_id <> ?');
            $others->execute([$phoneKey, $day['date'], $userId]);
            if ($names = $others->fetchAll(PDO::FETCH_COLUMN)) {
                $notes[] = 'Same phone used today by ' . implode(', ', $names);
            }
            $known = db()->prepare('SELECT COUNT(*) AS n, SUM(phone_key = ?) AS same FROM attendance_punches WHERE staff_user_id = ?');
            $known->execute([$phoneKey, $userId]);
            $known = $known->fetch(PDO::FETCH_ASSOC);
            if ((int) $known['n'] > 0 && (int) $known['same'] === 0) {
                $notes[] = 'New phone';
            }
        }

        $punch = [
            'location_status' => $place['status'], 'office_name' => $place['office'], 'distance_m' => $place['distance'], 'at_office' => $place['at_office'],
        ];
        db()->prepare('INSERT INTO attendance_punches (company_id, staff_user_id, attendance_date, kind, punched_at, location_status, latitude, longitude, accuracy_m,
                office_name, distance_m, at_office, ip_address, device_label, phone_key, note) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')->execute([
            $firmId, $userId, $day['date'], $kind, $now, $place['status'], $place['lat'], $place['lng'], $place['accuracy'],
            $place['office'], $place['distance'], $place['at_office'], mb_substr(client_ip_address(), 0, 60), $device['label'], $phoneKey, $notes !== [] ? mb_substr(implode('; ', $notes), 0, 255) : null,
        ]);
        if ($kind === 'out') {
            db()->prepare('UPDATE attendance SET check_out_time = ? WHERE id = ?')->execute([$now, $day['id']]);
        } elseif ($day['id'] > 0) {
            db()->prepare('UPDATE attendance SET check_in_time = ?, work_location = COALESCE(work_location, ?) WHERE id = ?')
                ->execute([$now, mb_substr(attendance_place_text($punch), 0, 100), $day['id']]);
        } else {
            db()->prepare('INSERT INTO attendance (company_id, staff_user_id, attendance_date, check_in_time, work_location) VALUES (?, ?, ?, ?, ?)')
                ->execute([$firmId, $userId, $day['date'], $now, mb_substr(attendance_place_text($punch), 0, 100)]);
        }
        db()->commit();
    } catch (Throwable $exception) {
        if (db()->inTransaction()) {
            db()->rollBack();
        }
        error_log('attendance punch: ' . $exception->getMessage());

        return ['ok' => false, 'message' => 'Not recorded. Please try again.'];
    }
    log_activity('attendance', $userId, $kind === 'in' ? 'check_in' : 'check_out', $kind === 'in' ? 'Staff checked in (Attendance app).' : 'Staff checked out (Attendance app).', $userId);

    return ['ok' => true, 'message' => ($kind === 'in' ? 'Checked in at ' : 'Checked out at ') . date('g:i A', strtotime($now)) . '.'];
}

/** @return array<string, array<int, array{in?: array, out?: array}>> date => user => punches */
function attendance_punches(string $from, string $to, ?int $userId = null): array
{
    $stmt = db()->prepare('SELECT * FROM attendance_punches WHERE company_id = ? AND attendance_date BETWEEN ? AND ?' . ($userId !== null ? ' AND staff_user_id = ' . $userId : ''));
    $stmt->execute([attendance_firm_id(), $from, $to]);
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $out[$row['attendance_date']][(int) $row['staff_user_id']][$row['kind']] = $row;
    }

    return $out;
}

// ---------------------------------------------------------------------------
// Telling the Super Admin
// ---------------------------------------------------------------------------

/**
 * Email this person's punches that nobody has been told about yet. The app asks
 * for it right after a punch, so the phone shows "Checked in" without waiting
 * for the mail server; if the phone is closed too soon, the next opening of the
 * app sends it.
 */
function attendance_notify_pending(int $userId): void
{
    if (!attendance_setting_on('attendance_email_on')) {
        return;
    }
    ignore_user_abort(true);
    action_email_load();
    $addresses = staff_request_email_addresses();
    if ($addresses === []) {
        return;
    }
    $stmt = db()->prepare('SELECT p.*, u.name AS staff_name FROM attendance_punches p INNER JOIN users u ON u.id = p.staff_user_id
        WHERE p.staff_user_id = ? AND p.notified_at IS NULL AND p.notify_tries < 5 AND p.punched_at > ? ORDER BY p.id LIMIT 4');
    $stmt->execute([$userId, date('Y-m-d H:i:s', time() - 86400)]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $punch) {
        $claim = db()->prepare('UPDATE attendance_punches SET notify_tries = notify_tries + 1, notify_claimed_at = ?
            WHERE id = ? AND notified_at IS NULL AND (notify_claimed_at IS NULL OR notify_claimed_at < ?)');
        $claim->execute([date('Y-m-d H:i:s'), (int) $punch['id'], date('Y-m-d H:i:s', time() - 120)]);
        if ($claim->rowCount() !== 1) {
            continue;
        }
        [$subject, $title, $html] = attendance_punch_email($punch);
        $sent = false;
        $error = '';
        foreach ($addresses as $address) {
            $result = action_email_send($address, $subject, $title, $html);
            $sent = $sent || !empty($result['ok']);
            $error = !empty($result['ok']) ? $error : (string) ($result['error'] ?? 'not sent');
        }
        db()->prepare('UPDATE attendance_punches SET notified_at = ?, notify_error = ? WHERE id = ?')
            ->execute([$sent ? date('Y-m-d H:i:s') : null, $error !== '' ? mb_substr($error, 0, 255) : null, (int) $punch['id']]);
    }
}

/** [subject, title, html] */
function attendance_punch_email(array $punch): array
{
    $verb = $punch['kind'] === 'in' ? 'checked in' : 'checked out';
    $time = date('g:i A', strtotime((string) $punch['punched_at']));
    $flags = array_filter([
        attendance_punch_flag((string) $punch['kind'], (string) $punch['punched_at'], (string) $punch['attendance_date']) === 'Late' ? 'late' : '',
        attendance_punch_flag((string) $punch['kind'], (string) $punch['punched_at'], (string) $punch['attendance_date']) === 'Early' ? 'early' : '',
        ($dayOff = office_day((string) $punch['attendance_date'])) !== null ? 'holiday: ' . $dayOff['name'] : '',
        $punch['location_status'] !== 'ok' ? 'no location' : ($punch['at_office'] !== null && (int) $punch['at_office'] === 0 ? 'away from office' : ''),
    ]);
    $rows = [
        ['Time', $time . ', ' . date('d M Y', strtotime((string) $punch['punched_at'])) . ' (BS ' . bs_format(substr((string) $punch['punched_at'], 0, 10)) . ')'],
        ['Place', attendance_place_text($punch) . ($punch['location_status'] === 'ok' && $punch['accuracy_m'] !== null ? ' (accurate to about ' . attendance_distance_text((int) $punch['accuracy_m']) . ')' : '')],
        ['Internet address (IP)', (string) $punch['ip_address']],
        ['Phone', (string) $punch['device_label']],
    ];
    if ($punch['kind'] === 'out') {
        $stmt = db()->prepare('SELECT check_in_time, check_out_time FROM attendance WHERE staff_user_id = ? AND attendance_date = ?');
        $stmt->execute([(int) $punch['staff_user_id'], $punch['attendance_date']]);
        if ($day = $stmt->fetch(PDO::FETCH_ASSOC)) {
            array_splice($rows, 1, 0, [['Hours today', (string) attendance_hours_worked($day['check_in_time'], $day['check_out_time'])]]);
        }
    }
    if (!empty($punch['note'])) {
        $rows[] = ['Please check', (string) $punch['note']];
    }
    $map = attendance_map_url($punch);
    $html = '<p><strong>' . e((string) $punch['staff_name']) . '</strong> ' . $verb . ' at <strong>' . e($time) . '</strong>'
        . ($flags !== [] ? ' <span style="color:#b45309">(' . e(implode(', ', $flags)) . ')</span>' : '') . '.</p>'
        . action_email_table(['Detail', ''], $rows)
        . '<p style="margin:0">' . ($map !== '' ? action_email_button('Show on map', $map, '#1676A3') . action_email_button('Directions', attendance_map_url($punch, true)) : '')
        . action_email_button('Attendance list', site_url('work', 'admin/hr.php?view=attendance&date=' . $punch['attendance_date'])) . '</p>';

    return [$punch['staff_name'] . ' ' . $verb . ', ' . $time . ($flags !== [] ? ' (' . implode(', ', $flags) . ')' : ''), ucfirst($verb), $html];
}

// ---------------------------------------------------------------------------
// Requests: a wrong time, or anything else about a day (late, early, field work)
// ---------------------------------------------------------------------------

/** Would these times, with the ones already recorded that day, still have check-out after check-in? */
function attendance_times_fit(int $userId, string $date, ?string $in, ?string $out): bool
{
    if ($in === null && $out === null) {
        return true;
    }
    $stmt = db()->prepare('SELECT check_in_time, check_out_time FROM attendance WHERE staff_user_id = ? AND attendance_date = ? LIMIT 1');
    $stmt->execute([$userId, $date]);
    $recorded = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    $in ??= $recorded['check_in_time'] ?? null;
    $out ??= $recorded['check_out_time'] ?? null;

    return $in === null || $out === null || strtotime($in) < strtotime($out);
}

/** Save a request and email it. $in and $out are "HH:MM" or ''. Returns an error text or null. */
function attendance_request_create(int $companyId, int $userId, string $date, string $in, string $out, string $reason): ?string
{
    $reason = mb_substr(trim($reason), 0, 1000);
    $day = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    if (!$day || $day->format('Y-m-d') !== $date || $reason === '') {
        return 'Date and reason are required.';
    }
    foreach ([$in, $out] as $time) {
        if ($time !== '' && !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/D', $time)) {
            return 'Enter a valid time.';
        }
    }
    if ($in !== '' && $out !== '' && $in >= $out) {
        return 'Check-out must be after check-in.';
    }
    if (!attendance_times_fit($userId, $date, $in !== '' ? "$date $in:00" : null, $out !== '' ? "$date $out:00" : null)) {
        return 'This does not fit the time already recorded that day. Enter both check-in and check-out.';
    }
    db()->prepare('INSERT INTO attendance_correction_requests (company_id, staff_user_id, attendance_date, requested_check_in, requested_check_out, reason) VALUES (?, ?, ?, ?, ?, ?)')
        ->execute([$companyId, $userId, $date, $in !== '' ? "$date $in:00" : null, $out !== '' ? "$date $out:00" : null, $reason]);
    $id = (int) db()->lastInsertId();
    log_activity('attendance_correction', $id, 'created', 'Attendance request submitted.', $userId);
    attendance_request_email($id);

    return null;
}

function attendance_request_detail(int $id): ?array
{
    $stmt = db()->prepare('SELECT r.*, u.name AS staff_name, u.email AS staff_email, u.status AS staff_status, v.name AS reviewer_name, a.check_in_time, a.check_out_time
        FROM attendance_correction_requests r INNER JOIN users u ON u.id = r.staff_user_id LEFT JOIN users v ON v.id = r.reviewed_by
        LEFT JOIN attendance a ON a.staff_user_id = r.staff_user_id AND a.attendance_date = r.attendance_date WHERE r.id = ? LIMIT 1');
    $stmt->execute([$id]);

    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

function attendance_request_title(array $request): string
{
    return $request['requested_check_in'] !== null || $request['requested_check_out'] !== null ? 'Correct attendance time' : 'Attendance request';
}

function attendance_request_rows(array $request): array
{
    $time = static fn(?string $at): string => $at !== null ? date('g:i A', strtotime($at)) : 'none';
    $rows = [
        ['Staff', (string) $request['staff_name']],
        ['Request', attendance_request_title($request)],
        ['Date', date('d M Y', strtotime((string) $request['attendance_date'])) . ' - BS ' . bs_format((string) $request['attendance_date'])],
    ];
    if ($request['requested_check_in'] !== null) {
        $rows[] = ['Check-in', 'Asked: ' . $time($request['requested_check_in']) . ($request['status'] === 'pending' ? ', recorded: ' . $time($request['check_in_time']) : '')];
    }
    if ($request['requested_check_out'] !== null) {
        $rows[] = ['Check-out', 'Asked: ' . $time($request['requested_check_out']) . ($request['status'] === 'pending' ? ', recorded: ' . $time($request['check_out_time']) : '')];
    }
    $rows[] = ['Reason', (string) $request['reason']];

    return $rows;
}

function attendance_request_email(int $id): void
{
    chat_approval_ask('attendance:' . $id);
    try {
        action_email_load();
        $request = attendance_request_detail($id);
        if (!leave_email_on() || !attendance_app_ready() || !$request || $request['status'] !== 'pending' || (int) $request['company_id'] !== attendance_firm_id()) {
            return;
        }
        ignore_user_abort(true);
        foreach (staff_request_email_addresses() as $email) {
            $token = bin2hex(random_bytes(32));
            db()->prepare('INSERT INTO attendance_request_links (request_id, token_hash, email, expires_at) VALUES (?, ?, ?, DATE_ADD(NOW(), INTERVAL ' . ATTENDANCE_LINK_DAYS . ' DAY))')
                ->execute([$id, hash('sha256', $token), $email]);
            $link = static fn(string $do): string => site_url('work', 'approve-attendance.php?t=' . $token . '&do=' . $do);
            $html = '<p><strong>' . e((string) $request['staff_name']) . '</strong> sent a request.</p>'
                . action_email_table(['Request', ''], attendance_request_rows($request))
                . '<p style="margin:0 0 10px">' . action_email_button('Approve', $link('approve'), '#15803d') . action_email_button('Reject', $link('reject'), '#b91c1c') . '</p>'
                . '<p style="margin:0;color:#667;font-size:12px">Approve and Reject open a page where you can write a reply and confirm. They work for '
                . ATTENDANCE_LINK_DAYS . ' days and only for this request. Do not forward this email.</p>';
            action_email_send($email, attendance_request_title($request) . ': ' . $request['staff_name'] . ', ' . date('d M Y', strtotime((string) $request['attendance_date'])), attendance_request_title($request), $html);
        }
    } catch (Throwable $exception) {
        error_log('attendance request email ' . $id . ': ' . $exception->getMessage());
    }
}

function attendance_request_link(string $token): ?array
{
    if (!preg_match('/^[a-f0-9]{64}$/D', $token) || !attendance_app_ready()) {
        return null;
    }
    $stmt = db()->prepare('SELECT * FROM attendance_request_links WHERE token_hash = ? LIMIT 1');
    $stmt->execute([hash('sha256', $token)]);

    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** Decide a waiting request, from the portal or an email. Returns an error text or null. */
function attendance_request_decide(int $id, string $decision, string $remarks, int $actorId): ?string
{
    if (!in_array($decision, ['approved', 'rejected'], true)) {
        return 'Nothing done.';
    }
    $remarks = mb_substr(trim($remarks), 0, 500);
    db()->beginTransaction();
    try {
        $claim = db()->prepare("UPDATE attendance_correction_requests SET status = ?, reviewer_remarks = ?, reviewed_by = ? WHERE id = ? AND status = 'pending'");
        $claim->execute([$decision, $remarks !== '' ? $remarks : null, $actorId, $id]);
        $request = attendance_request_detail($id);
        if ($claim->rowCount() !== 1 || !$request) {
            db()->rollBack();

            return 'This request has already been decided.';
        }
        if ($decision === 'approved' && !attendance_times_fit((int) $request['staff_user_id'], (string) $request['attendance_date'], $request['requested_check_in'], $request['requested_check_out'])) {
            db()->rollBack();

            return 'Check-out would be before check-in. Reject this and ask for both times.';
        }
        // Only a time that was asked for changes; the other one stays as it was.
        if ($decision === 'approved' && ($request['requested_check_in'] !== null || $request['requested_check_out'] !== null)) {
            db()->prepare('INSERT INTO attendance (company_id, staff_user_id, attendance_date, check_in_time, check_out_time) VALUES (?, ?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE check_in_time = COALESCE(VALUES(check_in_time), check_in_time), check_out_time = COALESCE(VALUES(check_out_time), check_out_time)')
                ->execute([(int) $request['company_id'], (int) $request['staff_user_id'], $request['attendance_date'], $request['requested_check_in'], $request['requested_check_out']]);
        }
        db()->commit();
    } catch (Throwable $exception) {
        if (db()->inTransaction()) {
            db()->rollBack();
        }
        throw $exception;
    }
    log_activity('attendance_correction', $id, $decision, 'Attendance request ' . $decision . '.', $actorId);
    attendance_request_result_email($id);

    return null;
}

function attendance_request_result_email(int $id): void
{
    chat_approval_told('attendance:' . $id, (int) (attendance_request_detail($id)['reviewed_by'] ?? 0));
    try {
        action_email_load();
        $request = attendance_request_detail($id);
        if (!leave_email_on() || !$request || $request['staff_status'] !== 'active') {
            return;
        }
        $approved = $request['status'] === 'approved';
        $html = '<p>Hello ' . e((string) $request['staff_name']) . ',</p><p>Your request for <strong>' . e(app_date((string) $request['attendance_date']))
            . '</strong> was <strong style="color:' . ($approved ? '#15803d' : '#b91c1c') . '">' . e((string) $request['status']) . '</strong>'
            . (!empty($request['reviewer_name']) ? ' by ' . e((string) $request['reviewer_name']) : '') . '.</p>'
            . (!empty($request['reviewer_remarks']) ? '<p>Reply: ' . nl2br(e((string) $request['reviewer_remarks'])) . '</p>' : '')
            . action_email_table(['Your request', ''], array_slice(attendance_request_rows($request), 1));
        action_email_send((string) $request['staff_email'], 'Your request was ' . $request['status'] . ': ' . date('d M Y', strtotime((string) $request['attendance_date'])), 'Request ' . $request['status'], $html);
    } catch (Throwable $exception) {
        error_log('attendance request result ' . $id . ': ' . $exception->getMessage());
    }
}

/** Ask for leave from the app. Returns an error text or null. */
function attendance_leave_create(int $userId, int $typeId, string $from, string $to, string $reason): ?string
{
    $firmId = attendance_firm_id();
    $reason = mb_substr(trim($reason), 0, 1000);
    $start = DateTimeImmutable::createFromFormat('!Y-m-d', $from);
    $end = DateTimeImmutable::createFromFormat('!Y-m-d', $to);
    if (!$start || !$end || $start->format('Y-m-d') !== $from || $end->format('Y-m-d') !== $to || $start > $end || $reason === '') {
        return 'Choose the dates and write a reason.';
    }
    $type = db()->prepare('SELECT id FROM leave_types WHERE id = ? AND company_id = ? AND is_active = 1');
    $type->execute([$typeId, $firmId]);
    if (!$type->fetchColumn()) {
        return 'Choose a leave type.';
    }
    $days = (int) $end->diff($start)->days + 1;
    if ($days > 366) {
        return 'Check the dates.';
    }
    $days = office_leave_days($firmId, $typeId, $from, $to);
    if ($days < 1) {
        return 'The office is already closed on these days. No leave is needed.';
    }
    db()->prepare('INSERT INTO leave_requests (company_id, staff_user_id, leave_type_id, start_date, end_date, total_days, reason) VALUES (?, ?, ?, ?, ?, ?, ?)')
        ->execute([$firmId, $userId, $typeId, $from, $to, $days, $reason]);
    $id = (int) db()->lastInsertId();
    log_activity('leave_request', $id, 'created', 'Leave requested (Attendance app).', $userId);
    leave_email_request($id);

    return null;
}

/** This person's latest requests of both kinds, newest first, for the app. */
function attendance_my_requests(int $userId): array
{
    $stmt = db()->prepare("SELECT * FROM (
            SELECT CONCAT('L', l.id) AS ref, t.name AS title, l.start_date AS from_date, l.end_date AS to_date, l.reason, l.status, l.reviewer_remarks, l.created_at
                FROM leave_requests l INNER JOIN leave_types t ON t.id = l.leave_type_id WHERE l.staff_user_id = ?
            UNION ALL
            SELECT CONCAT('A', r.id), IF(r.requested_check_in IS NULL AND r.requested_check_out IS NULL, 'Other request', 'Correct my time'), r.attendance_date, r.attendance_date, r.reason, r.status, r.reviewer_remarks, r.created_at
                FROM attendance_correction_requests r WHERE r.staff_user_id = ?) x ORDER BY created_at DESC LIMIT 15");
    $stmt->execute([$userId, $userId]);

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

// ---------------------------------------------------------------------------
// The Super Admin's settings (Work Portal > HR & Attendance)
// ---------------------------------------------------------------------------

/** "27.7172, 85.3240", or a Google Maps link that carries the point. [lat, lng] or null. */
function attendance_parse_point(string $text): ?array
{
    foreach (['/!3d(-?\d{1,2}\.\d+)!4d(-?\d{1,3}\.\d+)/', '/@(-?\d{1,2}\.\d+),(-?\d{1,3}\.\d+)/', '/(-?\d{1,2}\.\d+)\s*(?:,|%2C)\s*(-?\d{1,3}\.\d+)/i'] as $pattern) {
        if (preg_match($pattern, $text, $m) && abs((float) $m[1]) <= 90 && abs((float) $m[2]) <= 180) {
            return [round((float) $m[1], 6), round((float) $m[2], 6)];
        }
    }

    return null;
}

/** Handles the settings forms. Returns [flash key, message], or null when $action is not one of them. */
function attendance_admin_post(string $action, array $post): ?array
{
    if (!in_array($action, ['attendance_settings', 'attendance_office_add', 'attendance_office_remove', 'attendance_phone_remove'], true)) {
        return null;
    }
    if (!user_is_super_admin()) {
        return ['error', 'Only the Super Admin can change this.'];
    }
    require_once __DIR__ . '/whatsapp.php';
    $offices = attendance_offices();
    if ($action === 'attendance_settings') {
        foreach (['work_start_time', 'work_end_time'] as $key) {
            $time = (string) ($post[$key] ?? '');
            if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/D', $time)) {
                return ['error', 'Enter the office start and end time.'];
            }
        }
        foreach (['work_start_time', 'work_end_time'] as $key) {
            db()->prepare('INSERT INTO settings (company_id, setting_key, setting_value) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)')
                ->execute([attendance_firm_id(), $key, (string) $post[$key]]);
        }
        wa_setting_put('attendance_email_on', !empty($post['attendance_email_on']) ? '1' : '0');
        wa_setting_put('attendance_require_location', !empty($post['attendance_require_location']) ? '1' : '0');

        return ['success', 'Attendance settings saved.'];
    }
    if ($action === 'attendance_office_add') {
        $name = mb_substr(trim((string) ($post['office_name'] ?? '')), 0, 80);
        $point = attendance_parse_point((string) ($post['office_point'] ?? ''));
        $radius = max(50, min(5000, (int) ($post['office_radius'] ?? 150)));
        if ($name === '' || !$point) {
            return ['error', 'Enter the office name and its location, for example 27.7172, 85.3240.'];
        }
        $offices = array_values(array_filter($offices, static fn(array $o): bool => $o['name'] !== $name));
        $offices[] = ['name' => $name, 'lat' => $point[0], 'lng' => $point[1], 'radius' => $radius];
        wa_setting_put('attendance_offices', json_encode($offices, JSON_UNESCAPED_UNICODE));

        return ['success', $name . ' saved. Check-ins within ' . $radius . ' m count as at the office.'];
    }
    if ($action === 'attendance_office_remove') {
        $name = (string) ($post['office_name'] ?? '');
        wa_setting_put('attendance_offices', json_encode(array_values(array_filter($offices, static fn(array $o): bool => $o['name'] !== $name)), JSON_UNESCAPED_UNICODE));

        return ['success', 'Office removed. Past records keep their place.'];
    }
    attendance_device_revoke((int) ($post['device_id'] ?? 0));

    return ['success', 'Phone removed. It must sign in again to record attendance.'];
}

/** Everyone's attendance for a month as rows for a CSV file, heading first. */
function attendance_month_rows(string $month): array
{
    $from = $month . '-01';
    $to = date('Y-m-t', strtotime($from));
    $punches = attendance_punches($from, $to);
    $stmt = db()->prepare('SELECT a.*, u.name AS staff_name FROM attendance a INNER JOIN users u ON u.id = a.staff_user_id
        WHERE a.company_id = ? AND a.attendance_date BETWEEN ? AND ? ORDER BY a.attendance_date, u.name');
    $stmt->execute([attendance_firm_id(), $from, $to]);
    $rows = [['Date', 'Date (BS)', 'Staff', 'Check in', 'Check in place', 'Check in map', 'Check in IP', 'Check out', 'Check out place', 'Check out map', 'Check out IP', 'Hours', 'Late', 'Early', 'Phone', 'Note', 'Holiday']];
    $daysOff = office_days_off($from, $to);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $day = $punches[$row['attendance_date']][(int) $row['staff_user_id']] ?? [];
        $cells = [$row['attendance_date'], bs_format((string) $row['attendance_date']), $row['staff_name']];
        foreach (['in' => 'check_in_time', 'out' => 'check_out_time'] as $kind => $column) {
            $punch = $day[$kind] ?? null;
            array_push($cells, $row[$column] !== null ? date('H:i', strtotime((string) $row[$column])) : '', $punch ? attendance_place_text($punch) : '', $punch ? attendance_map_url($punch) : '', $punch['ip_address'] ?? '');
        }
        array_push($cells, (string) attendance_hours_worked($row['check_in_time'], $row['check_out_time']),
            $row['check_in_time'] !== null && attendance_punch_flag('in', (string) $row['check_in_time'], (string) $row['attendance_date']) !== '' ? 'Yes' : '',
            $row['check_out_time'] !== null && attendance_punch_flag('out', (string) $row['check_out_time'], (string) $row['attendance_date']) !== '' ? 'Yes' : '',
            $day['in']['device_label'] ?? $day['out']['device_label'] ?? '', trim(($day['in']['note'] ?? '') . ' ' . ($day['out']['note'] ?? '')) ?: (string) $row['remarks'], $daysOff[$row['attendance_date']]['name'] ?? '');
        $rows[] = array_map(static fn($cell): string => attendance_csv_cell((string) $cell), $cells);
    }

    return $rows;
}
