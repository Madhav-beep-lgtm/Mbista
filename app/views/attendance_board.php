<?php
declare(strict_types=1);

/**
 * One day of the firm's attendance, with where each check-in and check-out
 * happened, plus the app's settings. Included by admin/hr.php for the firm.
 */
$boardDate = (string) ($_GET['date'] ?? '');
$boardDate = preg_match('/^\d{4}-\d{2}-\d{2}$/D', $boardDate) && strtotime($boardDate) ? $boardDate : date('Y-m-d');
$boardIsToday = $boardDate === date('Y-m-d');
$boardUrl = static fn(string $date): string => url('admin/hr.php?view=attendance&date=' . $date);

$boardRows = [];
foreach (attendance_app_staff() as $person) {
    $boardRows[(int) $person['id']] = ['name' => $person['name'], 'day' => null];
}
$dayStmt = db()->prepare('SELECT a.*, u.name AS staff_name FROM attendance a INNER JOIN users u ON u.id = a.staff_user_id WHERE a.company_id = ? AND a.attendance_date = ?');
$dayStmt->execute([$companyId, $boardDate]);
foreach ($dayStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
    $boardRows[(int) $row['staff_user_id']] = ['name' => $row['staff_name'], 'day' => $row];
}
uasort($boardRows, static fn(array $a, array $b): int => strcasecmp((string) $a['name'], (string) $b['name']));
$boardPunches = attendance_punches($boardDate, $boardDate)[$boardDate] ?? [];
$leaveStmt = db()->prepare("SELECT staff_user_id FROM leave_requests WHERE status = 'approved' AND company_id = ? AND ? BETWEEN start_date AND end_date");
$leaveStmt->execute([$companyId, $boardDate]);
$boardLeave = array_flip(array_map('intval', $leaveStmt->fetchAll(PDO::FETCH_COLUMN)));

$boardCount = ['in' => 0, 'out' => 0, 'none' => 0, 'away' => 0];
foreach ($boardRows as $personId => $row) {
    if (empty($row['day']['check_in_time']) && isset($boardLeave[$personId])) {
        continue;
    }
    $boardCount[empty($row['day']['check_in_time']) ? 'none' : (empty($row['day']['check_out_time']) ? 'in' : 'out')]++;
    foreach ($boardPunches[$personId] ?? [] as $punch) {
        if ($punch['location_status'] !== 'ok' || ($punch['at_office'] !== null && (int) $punch['at_office'] === 0)) {
            $boardCount['away']++;
            break;
        }
    }
}

/** One check-in or check-out: time, place with its map, and the phone behind it. */
$boardOff = office_day($boardDate);
$boardCell = static function (?string $time, ?array $punch, string $kind) use ($boardDate): void {
    if ($time === null || $time === '') {
        echo '–';

        return;
    }
    $flag = attendance_punch_flag($kind, $time, $boardDate);
    echo '<strong>' . e(date('g:i A', strtotime($time))) . '</strong>' . ($flag !== '' ? ' <span class="mbw-pill tone-amber">' . $flag . '</span>' : '');
    if ($punch === null) {
        echo '<small class="att-sub">Entered in the portal</small>';

        return;
    }
    if ($punch['punched_at'] !== $time) {
        echo '<small class="att-sub">Corrected. Phone recorded ' . e(date('g:i A', strtotime((string) $punch['punched_at']))) . '</small>';
    }
    $away = $punch['location_status'] !== 'ok' || ($punch['at_office'] !== null && (int) $punch['at_office'] === 0);
    $map = attendance_map_url($punch);
    echo '<small class="att-sub' . ($away ? ' is-away' : '') . '">' . e(attendance_place_text($punch))
        . ($map !== '' ? ' · <a href="' . e($map) . '" target="_blank" rel="noopener noreferrer">Map</a> · <a href="' . e(attendance_map_url($punch, true)) . '" target="_blank" rel="noopener noreferrer">Directions</a>' : '') . '</small>';
    echo '<small class="att-sub">IP ' . e((string) $punch['ip_address']) . '</small>';
};
$boardSuper = user_is_super_admin();
$appUrl = site_url('work', 'attendance/');
?>
<section class="mbw-kpi-grid att-cards" aria-label="Attendance on this day">
    <?php foreach ([['At work now', $boardCount['in'], 'attendance', 'tone-green'], ['Checked out', $boardCount['out'], 'check', 'tone-blue'], [$boardOff !== null ? 'Day off' : 'Not checked in', $boardCount['none'], 'users', 'tone-amber'], ['Away or no location', $boardCount['away'], 'companies', 'tone-purple']] as [$label, $count, $glyph, $tone]): ?>
        <div class="mbw-kpi"><div><span class="mbw-kpi-label"><?= e($label) ?></span><div class="mbw-kpi-value"><?= $count ?></div></div><span class="mbw-chip <?= $tone ?>"><?= icon($glyph) ?></span></div>
    <?php endforeach; ?>
</section>

<section class="mbw-card">
    <div class="mbw-card-head">
        <h2><?= $boardIsToday ? 'Today' : e(date('l', strtotime($boardDate))) ?>, <?= e(app_date($boardDate)) ?><?php if ($boardOff !== null): ?> <span class="mbw-pill tone-purple">Holiday: <?= e($boardOff['name']) ?></span><?php endif; ?></h2>
        <div class="mbw-card-tools">
            <a class="button secondary" href="<?= e($boardUrl(date('Y-m-d', strtotime($boardDate . ' -1 day')))) ?>">Previous day</a>
            <?php if (!$boardIsToday): ?><a class="button secondary" href="<?= e($boardUrl(date('Y-m-d', strtotime($boardDate . ' +1 day')))) ?>">Next day</a><a class="button secondary" href="<?= e($boardUrl(date('Y-m-d'))) ?>">Today</a><?php endif; ?>
        </div>
    </div>
    <div class="mbw-tablewrap">
        <table class="att-table">
            <thead><tr><th>Staff</th><th>Check in</th><th>Check out</th><th class="is-numeric">Hours</th><th>Phone</th></tr></thead>
            <tbody>
                <?php if ($boardRows === []): ?><tr><td colspan="5">No staff in the firm yet.</td></tr><?php endif; ?>
                <?php foreach ($boardRows as $personId => $row): ?>
                    <?php $punches = $boardPunches[$personId] ?? []; $day = $row['day']; ?>
                    <tr>
                        <td><strong><?= e((string) $row['name']) ?></strong><?php if (isset($boardLeave[$personId])): ?><br><span class="mbw-pill tone-teal">On leave</span><?php endif; ?></td>
                        <td><?php $boardCell($day['check_in_time'] ?? null, $punches['in'] ?? null, 'in'); ?></td>
                        <td><?php $boardCell($day['check_out_time'] ?? null, $punches['out'] ?? null, 'out'); ?></td>
                        <td class="is-numeric"><?= !empty($day['check_in_time']) && !empty($day['check_out_time']) ? e((string) attendance_hours_worked($day['check_in_time'], $day['check_out_time'])) : '–' ?></td>
                        <td><?= e((string) ($punches['in']['device_label'] ?? $punches['out']['device_label'] ?? '–')) ?>
                            <?php foreach (array_unique(array_filter([$punches['in']['note'] ?? '', $punches['out']['note'] ?? ''])) as $note): ?><small class="att-sub is-away"><?= e((string) $note) ?></small><?php endforeach; ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <form method="get" action="<?= e(url('admin/hr.php')) ?>" class="mbw-filter-bar" style="margin:14px 0 0">
        <input type="hidden" name="view" value="attendance">
        <label>Month<input type="month" name="export_month" value="<?= e(substr($boardDate, 0, 7)) ?>" required></label>
        <button type="submit" class="button secondary">Download month (Excel CSV)</button>
    </form>
</section>

<?php if ($boardSuper): ?>
    <?php
    $phones = db()->query('SELECT d.id, d.label, d.created_at, d.last_seen_at, u.name FROM attendance_devices d INNER JOIN users u ON u.id = d.user_id WHERE d.revoked_at IS NULL ORDER BY u.name, d.last_seen_at DESC')->fetchAll(PDO::FETCH_ASSOC);
    $offices = attendance_offices();
    // A place somebody checked in at today can be saved as an office with one click.
    $officePoint = '';
    foreach ($boardPunches as $punches) {
        foreach ($punches as $punch) {
            $officePoint = $officePoint === '' && $punch['location_status'] === 'ok' ? (float) $punch['latitude'] . ', ' . (float) $punch['longitude'] : $officePoint;
        }
    }
    $boardCsrf = '<input type="hidden" name="csrf_token" value="' . e(csrf_token()) . '">';
    ?>
    <section class="mbw-card" data-collapsible data-collapsed>
        <div class="mbw-card-head"><h2>Attendance app</h2></div>
        <p>Send this link to your staff. They open it on their phone, sign in once, and tap <strong>Install app</strong>.<br><strong><a href="<?= e($appUrl) ?>" target="_blank" rel="noopener"><?= e($appUrl) ?></a></strong></p>
        <form method="post" class="att-settings">
            <?= $boardCsrf ?><input type="hidden" name="action" value="attendance_settings">
            <div class="mbw-filter-bar" style="margin-bottom:12px">
                <label>Office starts<input type="time" name="work_start_time" value="<?= e(attendance_work_time('work_start_time', '10:00')) ?>" required></label>
                <label>Office ends<input type="time" name="work_end_time" value="<?= e(attendance_work_time('work_end_time', '18:00')) ?>" required></label>
            </div>
            <label class="att-tick"><input type="checkbox" name="attendance_email_on" value="1" <?= attendance_setting_on('attendance_email_on') ? 'checked' : '' ?>><span>Email the Super Admin at each check-in and check-out</span></label>
            <label class="att-tick"><input type="checkbox" name="attendance_require_location" value="1" <?= attendance_setting_on('attendance_require_location') ? 'checked' : '' ?>><span>Location is required to check in or out</span></label>
            <button type="submit" class="button">Save</button>
        </form>
    </section>

    <section class="mbw-card" data-collapsible data-collapsed>
        <div class="mbw-card-head"><h2>Offices</h2></div>
        <?php if ($offices === []): ?><p>Add your office so each check-in shows whether it was made there.</p><?php else: ?>
            <div class="mbw-tablewrap"><table><thead><tr><th>Office</th><th>Location</th><th class="is-numeric">Counts as here within</th><th>Action</th></tr></thead><tbody>
                <?php foreach ($offices as $office): ?>
                    <tr><td><strong><?= e((string) $office['name']) ?></strong></td>
                        <td><a href="https://www.google.com/maps/search/?api=1&amp;query=<?= e((float) $office['lat'] . ',' . (float) $office['lng']) ?>" target="_blank" rel="noopener noreferrer"><?= e((float) $office['lat'] . ', ' . (float) $office['lng']) ?></a></td>
                        <td class="is-numeric"><?= (int) $office['radius'] ?> m</td>
                        <td><form method="post" onsubmit="return confirm('Remove this office?')"><?= $boardCsrf ?><input type="hidden" name="action" value="attendance_office_remove"><input type="hidden" name="office_name" value="<?= e((string) $office['name']) ?>"><button type="submit" class="button secondary">Remove</button></form></td></tr>
                <?php endforeach; ?>
            </tbody></table></div>
        <?php endif; ?>
        <form method="post" class="mbw-filter-bar" style="margin:14px 0 0">
            <?= $boardCsrf ?><input type="hidden" name="action" value="attendance_office_add">
            <label>Office name<input type="text" name="office_name" maxlength="80" required value="<?= $offices === [] ? 'Head Office' : '' ?>"></label>
            <label class="search-filter">Location (from Google Maps)<input type="text" name="office_point" required value="<?= e($offices === [] ? $officePoint : '') ?>"></label>
            <label>Within (metres)<input type="number" name="office_radius" min="50" max="5000" step="10" value="150" required></label>
            <button type="submit" class="button">Add office</button>
        </form>
        <p class="frm-optional" style="margin:10px 0 0">In Google Maps, press and hold on your office. Copy the two numbers it shows, for example 27.7172, 85.3240.<?= $offices === [] && $officePoint !== '' ? ' The box above already holds the place of a check-in on this day. Use it only if that person was at the office.' : '' ?></p>
    </section>

    <section class="mbw-card" data-collapsible data-collapsed>
        <div class="mbw-card-head"><h2>Phones signed in</h2></div>
        <div class="mbw-tablewrap"><table><thead><tr><th>Staff</th><th>Phone</th><th>Signed in</th><th>Last used</th><th>Action</th></tr></thead><tbody>
            <?php if ($phones === []): ?><tr><td colspan="5">No phone has signed in yet.</td></tr><?php endif; ?>
            <?php foreach ($phones as $phone): ?>
                <tr><td><strong><?= e((string) $phone['name']) ?></strong></td><td><?= e((string) $phone['label']) ?></td><td><?= e(app_date((string) $phone['created_at'])) ?></td><td><?= e(app_date((string) $phone['last_seen_at'])) ?></td>
                    <td><form method="post" onsubmit="return confirm('Remove this phone? It must sign in again.')"><?= $boardCsrf ?><input type="hidden" name="action" value="attendance_phone_remove"><input type="hidden" name="device_id" value="<?= (int) $phone['id'] ?>"><button type="submit" class="button secondary">Remove</button></form></td></tr>
            <?php endforeach; ?>
        </tbody></table></div>
    </section>
<?php endif; ?>
