<?php
declare(strict_types=1);

/**
 * The firm's office calendar: the weekly holiday, public holidays, festivals
 * and holidays the office declares itself, with a reason. A day can also be
 * marked as a working day, to open the office on a weekly holiday.
 *
 * Days are kept by their AD date. The Attendance app, the attendance list and
 * the counting of leave days all ask office_day() here.
 */

const OFFICE_DAY_KINDS = [
    'public' => 'Public holiday',
    'festival' => 'Festival holiday',
    'office' => 'Office holiday (declared by us)',
    'working' => 'Working day (office open)',
];

const OFFICE_WEEKDAYS = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];

/**
 * Suggestions from the government's list for 2083 BS (Ministry of Home Affairs
 * notice of 2 March 2026): date, name, kind, note. A note means it is not a
 * holiday everywhere, so it is not ticked beforehand. Nothing is added until
 * the Super Admin ticks and saves it.
 */
const OFFICE_HOLIDAY_SUGGESTIONS = [
    ['2027-01-11', 'Prithvi Jayanti (National Unity Day)', 'public', ''],
    ['2027-01-15', 'Maghe Sankranti (Maghi)', 'festival', ''],
    ['2027-01-30', "Martyrs' Day", 'public', ''],
    ['2027-02-07', 'Sonam Lhosar', 'festival', ''],
    ['2027-02-19', 'National Democracy Day', 'public', ''],
    ['2027-03-06', 'Maha Shivaratri', 'festival', ''],
    ['2027-03-09', 'Gyalpo Lhosar', 'festival', ''],
    ['2027-03-21', 'Fagu Purnima (Holi)', 'festival', 'Hill and mountain districts'],
    ['2027-03-22', 'Terai Holi', 'festival', 'Terai districts'],
    ['2027-04-06', 'Ghode Jatra', 'festival', 'Kathmandu Valley only'],
    ['2027-04-14', 'Nepali New Year', 'public', ''],
];

function office_calendar_ensure_schema(): void
{
    db()->exec("CREATE TABLE IF NOT EXISTS `office_holidays` (
        `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
        `company_id` INT UNSIGNED NOT NULL,
        `holiday_date` DATE NOT NULL,
        `kind` VARCHAR(20) NOT NULL DEFAULT 'public',
        `name` VARCHAR(120) NOT NULL,
        `reason` VARCHAR(500) DEFAULT NULL,
        `created_by` INT UNSIGNED DEFAULT NULL,
        `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`),
        UNIQUE KEY `uq_office_holiday` (`company_id`, `holiday_date`),
        CONSTRAINT `fk_office_holiday_company` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

/** Home and Exam Leave for the firm, once. Renaming or switching them off later is respected. */
function office_calendar_seed_leave_types(): void
{
    $firmId = attendance_firm_id();
    require_once __DIR__ . '/whatsapp.php';
    if ($firmId <= 0 || !table_exists('leave_types') || wa_setting('attendance_leave_types_added', '0') === '1') {
        return;
    }
    foreach ([['Sick Leave', 12], ['Home Leave', 18], ['Exam Leave', 0]] as [$name, $days]) {
        db()->prepare('INSERT IGNORE INTO leave_types (company_id, name, default_days_per_year, is_system) VALUES (?, ?, ?, 0)')->execute([$firmId, $name, $days]);
    }
    wa_setting_put('attendance_leave_types_added', '1');
}

function office_calendar_ready(): bool
{
    return table_exists('office_holidays') && attendance_firm_id() > 0;
}

/** Weekly holidays as numbers, 0 = Sunday to 6 = Saturday. */
function office_weekly_off(): array
{
    require_once __DIR__ . '/whatsapp.php';
    $saved = wa_setting('office_weekly_off', '6');

    return $saved === 'none' ? [] : array_values(array_filter(array_map('intval', explode(',', $saved)), static fn(int $d): bool => $d >= 0 && $d <= 6));
}

/** The days saved in the calendar: date => row. */
function office_calendar_rows(string $from, string $to): array
{
    if (!office_calendar_ready()) {
        return [];
    }
    $stmt = db()->prepare('SELECT * FROM office_holidays WHERE company_id = ? AND holiday_date BETWEEN ? AND ? ORDER BY holiday_date');
    $stmt->execute([attendance_firm_id(), $from, $to]);

    return array_column($stmt->fetchAll(PDO::FETCH_ASSOC), null, 'holiday_date');
}

/** Every day off between two dates: date => ['name', 'kind', 'reason']. Kind is "weekly" for the weekly holiday. */
function office_days_off(string $from, string $to): array
{
    if (!office_calendar_ready()) {
        return [];
    }
    $rows = office_calendar_rows($from, $to);
    $weekly = office_weekly_off();
    $off = [];
    for ($day = new DateTimeImmutable($from), $end = new DateTimeImmutable($to); $day <= $end; $day = $day->modify('+1 day')) {
        $date = $day->format('Y-m-d');
        $row = $rows[$date] ?? null;
        if ($row !== null && $row['kind'] !== 'working') {
            $off[$date] = ['name' => (string) $row['name'], 'kind' => (string) $row['kind'], 'reason' => (string) $row['reason']];
        } elseif ($row === null && in_array((int) $day->format('w'), $weekly, true)) {
            $off[$date] = ['name' => $day->format('l'), 'kind' => 'weekly', 'reason' => ''];
        }
    }

    return $off;
}

/** Is the office closed on this date? The day off, or null on a working day. */
function office_day(string $date): ?array
{
    // Lists ask about the same few dates again and again.
    if (!array_key_exists($date, $GLOBALS['office_day_seen'] ?? [])) {
        $GLOBALS['office_day_seen'][$date] = office_days_off($date, $date)[$date] ?? null;
    }

    return $GLOBALS['office_day_seen'][$date];
}

/**
 * Leave days to count between two dates. Holidays inside the firm's leave are
 * not used up, except for leave that cuts salary: payroll cuts by calendar
 * days, and the two must say the same.
 */
function office_leave_days(int $companyId, int $leaveTypeId, string $from, string $to): int
{
    $days = (int) (new DateTimeImmutable($to))->diff(new DateTimeImmutable($from))->days + 1;
    if (!office_calendar_ready() || $companyId !== attendance_firm_id()) {
        return $days;
    }
    $stmt = db()->prepare('SELECT deduct_salary FROM leave_types WHERE id = ?');
    $stmt->execute([$leaveTypeId]);

    return (int) $stmt->fetchColumn() === 1 ? $days : $days - count(office_days_off($from, $to));
}

/** Handles the calendar's forms. Returns [flash key, message], or null when $action is not one of them. */
function office_calendar_post(string $action, array $post, int $actorId): ?array
{
    if (!in_array($action, ['office_day_add', 'office_day_remove', 'office_weekly_save', 'office_suggested_add'], true)) {
        return null;
    }
    if (!user_is_super_admin()) {
        return ['error', 'Only the Super Admin can change this.'];
    }
    if (!office_calendar_ready()) {
        return ['error', 'The calendar is being updated. Please try again in a few minutes.'];
    }
    unset($GLOBALS['office_day_seen']);
    $firmId = attendance_firm_id();
    $save = db()->prepare('INSERT INTO office_holidays (company_id, holiday_date, kind, name, reason, created_by) VALUES (?, ?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE kind = VALUES(kind), name = VALUES(name), reason = VALUES(reason), created_by = VALUES(created_by)');

    if ($action === 'office_weekly_save') {
        $days = array_values(array_unique(array_filter(array_map('intval', (array) ($post['weekly'] ?? [])), static fn(int $d): bool => $d >= 0 && $d <= 6)));
        if (count($days) > 6) {
            return ['error', 'Leave at least one working day.'];
        }
        require_once __DIR__ . '/whatsapp.php';
        wa_setting_put('office_weekly_off', $days === [] ? 'none' : implode(',', $days));
        log_activity('office_calendar', $firmId, 'weekly_holiday', 'Weekly holiday: ' . ($days === [] ? 'none' : implode(', ', array_map(static fn(int $d): string => OFFICE_WEEKDAYS[$d], $days))) . '.', $actorId);

        return ['success', 'Weekly holiday saved.'];
    }
    if ($action === 'office_suggested_add') {
        $picked = array_map('strval', (array) ($post['dates'] ?? []));
        $added = 0;
        foreach (OFFICE_HOLIDAY_SUGGESTIONS as [$date, $name, $kind]) {
            if (in_array($date, $picked, true) && !isset(office_calendar_rows($date, $date)[$date])) {
                $save->execute([$firmId, $date, $kind, $name, null, $actorId]);
                $added++;
            }
        }
        if ($added > 0) {
            log_activity('office_calendar', $firmId, 'holidays_added', $added . ' suggested holidays added.', $actorId);
        }

        return $added > 0 ? ['success', $added . ($added === 1 ? ' holiday' : ' holidays') . ' added.'] : ['error', 'Tick the holidays to add.'];
    }
    if ($action === 'office_day_remove') {
        $stmt = db()->prepare('SELECT name, holiday_date FROM office_holidays WHERE id = ? AND company_id = ?');
        $stmt->execute([(int) ($post['day_id'] ?? 0), $firmId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return ['error', 'Already removed.'];
        }
        db()->prepare('DELETE FROM office_holidays WHERE id = ? AND company_id = ?')->execute([(int) $post['day_id'], $firmId]);
        log_activity('office_calendar', $firmId, 'day_removed', $row['name'] . ', ' . $row['holiday_date'] . ' removed.', $actorId);

        return ['success', $row['name'] . ' removed from the calendar.'];
    }

    $kind = (string) ($post['kind'] ?? '');
    $name = mb_substr(trim((string) ($post['name'] ?? '')), 0, 120);
    $reason = mb_substr(trim((string) ($post['reason'] ?? '')), 0, 500);
    $from = (string) ($post['from'] ?? '');
    $to = (string) ($post['to'] ?? '') !== '' ? (string) $post['to'] : $from;
    foreach ([$from, $to] as $date) {
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if (!$parsed || $parsed->format('Y-m-d') !== $date) {
            return ['error', 'Choose the date.'];
        }
    }
    if (!isset(OFFICE_DAY_KINDS[$kind]) || $name === '') {
        return ['error', 'Choose the type and write a name.'];
    }
    if ($kind === 'office' && $reason === '') {
        return ['error', 'Write the reason for a holiday the office declares.'];
    }
    $count = $from <= $to ? (int) (new DateTimeImmutable($to))->diff(new DateTimeImmutable($from))->days + 1 : 0;
    if ($count < 1 || $count > 31) {
        return ['error', 'The last day must be on or after the first day, and at most 31 days.'];
    }
    for ($i = 0; $i < $count; $i++) {
        $save->execute([$firmId, date('Y-m-d', strtotime($from . ' +' . $i . ' days')), $kind, $name, $reason !== '' ? $reason : null, $actorId]);
    }
    log_activity('office_calendar', $firmId, 'day_added', OFFICE_DAY_KINDS[$kind] . ': ' . $name . ', ' . $from . ($to !== $from ? ' to ' . $to : '') . '.', $actorId);
    $message = $name . ' saved for ' . ($count === 1 ? date('d M Y', strtotime($from)) : $count . ' days') . '.';
    if (!empty($post['tell_staff'])) {
        [$sent, $failed] = office_calendar_tell_staff($kind, $name, $reason, $from, $to);
        $message .= ' Email sent to ' . $sent . ' staff' . ($failed > 0 ? ', ' . $failed . ' not sent' : '') . '.';
    }

    return ['success', $message];
}

/** Email the firm's staff about a day. Returns [sent, failed]. */
function office_calendar_tell_staff(string $kind, string $name, string $reason, string $from, string $to): array
{
    action_email_load();
    ignore_user_abort(true);
    $date = date('l, d M Y', strtotime($from)) . ($to !== $from ? ' to ' . date('l, d M Y', strtotime($to)) : '');
    $bs = bs_format($from) . ($to !== $from ? ' to ' . bs_format($to) : '');
    $title = $kind === 'working' ? 'Office is open' : 'Office holiday';
    $html = '<p>' . ($kind === 'working' ? 'The office will be <strong>open</strong> on this day.' : 'The office will be <strong>closed</strong>.') . '</p>'
        . action_email_table([$title, ''], array_values(array_filter([[$kind === 'working' ? 'Day' : 'Holiday', $name], ['Date', $date], ['BS date', $bs], $reason !== '' ? ['Reason', $reason] : null])));
    $sent = $failed = 0;
    foreach (attendance_app_staff() as $person) {
        $result = action_email_send((string) $person['email'], $title . ': ' . $name . ', ' . date('d M Y', strtotime($from)), $title, $html);
        empty($result['ok']) ? $failed++ : $sent++;
    }

    return [$sent, $failed];
}

/**
 * The holidays for the calendars on the page (assets/js/nepali-date.js).
 * Holidays the office declared for itself are shown to the firm's own people
 * only: clients see the weekly, public and festival ones.
 */
function office_calendar_script(): string
{
    $calendar = ['weekly' => [6], 'days' => []];
    try {
        $user = current_user();
        if ($user && office_calendar_ready()) {
            $own = user_is_super_admin($user) || attendance_app_user((int) $user['id']) !== null;
            $calendar['weekly'] = $own ? office_weekly_off() : [6];
            foreach (office_calendar_rows(date('Y-m-d', strtotime('-3 years')), date('Y-m-d', strtotime('+2 years'))) as $date => $row) {
                if ($own || in_array($row['kind'], ['public', 'festival'], true)) {
                    $calendar['days'][$date] = [(string) $row['name'], (string) $row['kind']];
                }
            }
        }
    } catch (Throwable $exception) {
        error_log('office calendar script: ' . $exception->getMessage());
    }
    $calendar['days'] = (object) $calendar['days'];

    return '<script>window.mbwHolidays=' . json_encode($calendar, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) . ';</script>';
}
