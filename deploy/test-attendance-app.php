<?php
declare(strict_types=1);
// The Attendance app (app/attendance_app.php). Makes practice people and removes them again.
require __DIR__ . '/../app/bootstrap.php';
require_once __DIR__ . '/../app/mailer.php';
function check(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); }
if (trim((string) mail_cfg('smtp_host', 'MAIL_HOST', '')) !== '') { fwrite(STDERR, "Run this only where no real mail is sent.\n"); exit(2); }

check(attendance_parse_point('27.7172, 85.3240') === ['lat' => 27.7172, 'lng' => 85.324] || attendance_parse_point('27.7172, 85.3240') === [27.7172, 85.324], 'Point read');
check(attendance_parse_point('hello') === null, 'Words are not a point');
$metres = attendance_distance_m(27.7172, 85.3240, 27.7000, 85.3000);
check($metres > 2950 && $metres < 3150, 'Distance ' . $metres);
foreach ([['lat' => '95', 'lng' => '10'], ['lat' => 'x', 'lng' => '1'], [], ['location_error' => 'denied']] as $bad) check(attendance_place($bad)['status'] !== 'ok', 'Bad place refused');

attendance_app_ensure_schema();
$firm = attendance_firm_id();
if ($firm <= 0) { echo "Attendance app: firm company not here, database part skipped.\n"; exit(0); }
$ids = [];
$other = (int) db()->query('SELECT id FROM companies WHERE id <> ' . $firm . ' ORDER BY id LIMIT 1')->fetchColumn();
$make = static function (string $name, string $role, int $company) use (&$ids): int {
    db()->prepare("INSERT INTO users (name, email, password_hash, role, status, company_id) VALUES (?, ?, 'x', ?, 'active', ?)")->execute([$name, bin2hex(random_bytes(6)) . '@example.test', $role, $company]);
    return $ids[] = (int) db()->lastInsertId();
};
$team = 0;
try {
    $one = $make('Test One', 'staff', $firm); $two = $make('Test Two', 'staff', $firm);
    $away = $make('Test Away', 'staff', $other); $client = $make('Test Client', 'customer', $firm);
    check(attendance_app_user($one) !== null && attendance_app_user($client) === null, 'Firm staff yes, client no');
    check(attendance_app_user($away) === null, 'Another company\'s staff no');
    db()->prepare("INSERT INTO teams (name, company_id, leader_user_id, is_active) VALUES ('Attendance test team', ?, ?, 1)")->execute([$firm, $one]);
    $team = (int) db()->lastInsertId();
    db()->prepare('INSERT INTO team_members (team_id, user_id) VALUES (?, ?)')->execute([$team, $away]);
    check(attendance_app_user($away) !== null, 'but yes once on a firm team');

    $spot = ['lat' => '27.7', 'lng' => '85.3', 'accuracy' => '20'];
    $phone = static fn(string $key): array => ['label' => 'Test phone', 'phone_key' => hash('sha256', $key)];
    $user = static fn(int $id): array => attendance_app_user($id);
    check(!attendance_punch($user($one), $phone('a'), 'out', $spot)['ok'], 'No check-out before check-in');
    check(attendance_punch($user($one), $phone('a'), 'in', $spot)['ok'], 'Check in');
    check(!attendance_punch($user($one), $phone('a'), 'in', $spot)['ok'], 'Not twice');
    check(attendance_punch($user($two), $phone('a'), 'in', $spot)['ok'], 'Second person, same phone');
    check(attendance_punch($user($one), $phone('b'), 'out', $spot)['ok'], 'Check out from another phone');
    $note = static fn(int $id, string $kind): string => (string) db()->query("SELECT note FROM attendance_punches WHERE staff_user_id = $id AND kind = '$kind'")->fetchColumn();
    check(str_contains($note($two, 'in'), 'Test One'), 'Shared phone is noted');
    check($note($one, 'out') === 'New phone', 'New phone is noted');

    // Corrections: one asked time must fit the other, and must not wipe it.
    $day = date('Y-m-d', strtotime('-3 days'));
    db()->prepare('INSERT INTO attendance (company_id, staff_user_id, attendance_date, check_in_time) VALUES (?, ?, ?, ?)')->execute([$firm, $one, $day, "$day 10:00:00"]);
    check(attendance_request_create($firm, $one, $day, '', '09:00', 'Test') !== null, 'Check-out before the recorded check-in refused');
    check(attendance_request_create($firm, $one, $day, '', '18:00', 'Test') === null, 'A fitting one accepted');
    $request = (int) db()->query("SELECT MAX(id) FROM attendance_correction_requests WHERE staff_user_id = $one")->fetchColumn();
    db()->exec("UPDATE attendance SET check_in_time = '$day 19:00:00' WHERE staff_user_id = $one AND attendance_date = '$day'");
    check(attendance_request_decide($request, 'approved', '', $two) !== null, 'Refused if the record changed since');
    db()->exec("UPDATE attendance SET check_in_time = '$day 10:00:00' WHERE staff_user_id = $one AND attendance_date = '$day'");
    check(attendance_request_decide($request, 'approved', 'Fine', $two) === null, 'Approved');
    check(attendance_request_decide($request, 'rejected', '', $two) !== null, 'Decided once only');
    $row = db()->query("SELECT check_in_time, check_out_time FROM attendance WHERE staff_user_id = $one AND attendance_date = '$day'")->fetch(PDO::FETCH_NUM);
    check($row === ["$day 10:00:00", "$day 18:00:00"], 'Check-in kept, check-out corrected');
} finally {
    $list = implode(',', $ids) ?: '0';
    db()->exec("DELETE FROM attendance_request_links WHERE request_id IN (SELECT id FROM attendance_correction_requests WHERE staff_user_id IN ($list))");
    foreach (['attendance_correction_requests', 'attendance_punches', 'attendance'] as $table) db()->exec("DELETE FROM $table WHERE staff_user_id IN ($list)");
    db()->exec("DELETE FROM attendance_devices WHERE user_id IN ($list)");
    db()->exec("DELETE FROM team_members WHERE team_id = $team");
    db()->exec("DELETE FROM teams WHERE id = $team");
    db()->exec("DELETE FROM activity_logs WHERE actor_id IN ($list)");
    db()->exec("DELETE FROM users WHERE id IN ($list)");
}
echo "Attendance app: all checks passed.\n";

// The office calendar: weekly holiday, saved days, a working Saturday, and leave days.
office_calendar_ensure_schema();
db()->beginTransaction();
db()->exec("DELETE FROM office_holidays WHERE company_id = $firm");
wa_setting_put('office_weekly_off', '6');
$add = db()->prepare('INSERT INTO office_holidays (company_id, holiday_date, kind, name) VALUES (?, ?, ?, ?)');
$add->execute([$firm, '2027-01-15', 'festival', 'Maghe Sankranti']);
$add->execute([$firm, '2027-01-09', 'working', 'Filing work']);
unset($GLOBALS['office_day_seen']);
check(office_day('2027-01-16')['kind'] === 'weekly' && office_day('2027-01-15')['name'] === 'Maghe Sankranti', 'Saturday and festival are off');
check(office_day('2027-01-09') === null && office_day('2027-01-14') === null, 'A working Saturday and a plain day are not');
$type = static function (string $name, int $cuts) use ($firm): int {
    db()->prepare('INSERT INTO leave_types (company_id, name, default_days_per_year, deduct_salary) VALUES (?, ?, 5, ?)')->execute([$firm, $name, $cuts]);
    return (int) db()->lastInsertId();
};
$paid = $type('Test paid leave', 0); $cut = $type('Test cut leave', 1);
check(office_leave_days($firm, $paid, '2027-01-14', '2027-01-18') === 3, 'Holidays are not counted as leave');
check(office_leave_days($firm, $cut, '2027-01-14', '2027-01-18') === 5, 'Salary-cutting leave counts like payroll');
check(office_leave_days($firm, $paid, '2027-01-15', '2027-01-16') === 0, 'Nothing to take on closed days');
check(attendance_punch_flag('in', '2027-01-14 11:00:00') === 'Late' && attendance_punch_flag('in', '2027-01-15 11:00:00') === '', 'Nobody is late on a holiday');
check(attendance_punch_flag('out', '2027-01-14 00:30:00', '2027-01-13') === '', 'A check-out after midnight is not early');
db()->rollBack();
echo "Office calendar: all checks passed.\n";
