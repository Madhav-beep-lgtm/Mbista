<?php
declare(strict_types=1);

/**
 * Which existing entries fall in the Nepali months that this app showed one
 * day off until December 2026? It only reads: the database itself is told to
 * refuse any change on this connection.
 *
 *   php deploy/check-nepali-dates.php ~            what is affected, in numbers
 *   php deploy/check-nepali-dates.php ~ list.csv   also writes the vouchers to a file
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$appBase = rtrim($argv[1] ?? dirname(__DIR__), '/\\');
require_once $appBase . '/app/bootstrap.php';
require_once $appBase . '/app/nepali_date.php';
$pdo = db();
$pdo->exec('SET SESSION TRANSACTION READ ONLY');

// Month lengths the app used before the correction.
$before = [2081 => [31, 31, 32, 32, 31, 30, 30, 30, 29, 30, 30, 30], 2082 => [30, 32, 31, 32, 31, 30, 30, 30, 29, 30, 30, 30], 2083 => [31, 31, 32, 31, 31, 30, 30, 30, 29, 30, 30, 30]];
if (bs_to_ad(2083, 10, 1) !== '2027-01-15') {
    fwrite(STDERR, "The corrected calendar is not installed yet. Deploy the account site first.\n");
    exit(1);
}
$shown = []; // AD date => BS date as the app used to show it, only where that was wrong
$groups = []; // "Kartik 2083" => [first AD date, last AD date]
foreach ($before as $year => $lengths) {
    $day = new DateTimeImmutable((string) bs_to_ad($year, 1, 1));
    foreach ($lengths as $index => $length) {
        for ($d = 1; $d <= $length; $d++, $day = $day->modify('+1 day')) {
            $ad = $day->format('Y-m-d');
            $old = $d . ' ' . BS_MONTHS[$index] . ' ' . $year;
            if ($old !== bs_format($ad)) {
                $shown[$ad] = $old;
                $key = BS_MONTHS[$index] . ' ' . $year;
                $groups[$key] = [$groups[$key][0] ?? $ad, $ad];
            }
        }
    }
}
ksort($shown);
$monthOf = static fn(string $ad): string => substr($shown[$ad], strpos($shown[$ad], ' ') + 1);

echo "NEPALI DATE CHECK (reads only, nothing is changed)\n\n";
echo "1. Fiscal years starting or ending one day off 1 Shrawan\n";
$found = 0;
foreach ($pdo->query('SELECT f.label, f.start_date, f.end_date, c.code, c.name FROM fiscal_years f INNER JOIN companies c ON c.id = f.company_id ORDER BY c.name, f.start_date')->fetchAll(PDO::FETCH_ASSOC) as $year) {
    // Only years that follow the Nepali fiscal year, seen by a start or end in mid July.
    foreach ([['starts', (string) $year['start_date'], 0], ['ends', (string) $year['end_date'], 1]] as [$word, $date, $shift]) {
        $next = date('Y-m-d', strtotime($date . ' +' . $shift . ' day'));
        $bs = ad_to_bs($next);
        if (!preg_match('/-07-1[4-9]$/', $next) || !$bs || ($bs[1] === 4 && $bs[2] === 1)) {
            continue;
        }
        $right = date('Y-m-d', strtotime(bs_to_ad($bs[0], 4, 1) . ' -' . $shift . ' day'));
        echo '   ' . $year['code'] . '  ' . $year['label'] . ' ' . $word . ' ' . $date . ', should be ' . $right . "\n";
        $found++;
    }
}
echo $found === 0 ? "   None.\n" : '';

echo "\n2. Vouchers dated in the affected months\n";
$in = implode(',', array_map(static fn(string $d): string => $pdo->quote($d), array_keys($shown)));
$vouchers = $pdo->query("SELECT c.code, c.name, v.voucher_no, v.voucher_type, v.voucher_date, v.status, v.total_amount, v.created_at
    FROM vouchers v INNER JOIN companies c ON c.id = v.company_id WHERE v.voucher_date IN ($in) ORDER BY c.name, v.voucher_date, v.id")->fetchAll(PDO::FETCH_ASSOC);
$totals = [];
foreach ($vouchers as $voucher) {
    $month = $monthOf((string) $voucher['voucher_date']);
    $totals[$voucher['code']][$month]['all'] = ($totals[$voucher['code']][$month]['all'] ?? 0) + 1;
    // Dated the day it was entered: the app filled the date in, so it is right.
    if (substr((string) $voucher['created_at'], 0, 10) === $voucher['voucher_date']) {
        $totals[$voucher['code']][$month]['same'] = ($totals[$voucher['code']][$month]['same'] ?? 0) + 1;
    }
}
if ($totals === []) {
    echo "   None.\n";
}
foreach ($totals as $code => $months) {
    echo '   ' . $code . "\n";
    foreach ($groups as $month => $_) {
        if (isset($months[$month])) {
            $same = $months[$month]['same'] ?? 0;
            echo '      ' . str_pad($month, 15) . $months[$month]['all'] . ' vouchers' . ($same > 0 ? ', ' . $same . ' dated the day they were entered (right already)' : '') . "\n";
        }
    }
}

echo "\n3. Vouchers dated 16 July 2025 (the app called it 1 Shrawan 2082, it is 32 Ashadh 2082)\n";
$edge = array_filter($vouchers, static fn(array $v): bool => $v['voucher_date'] === '2025-07-16');
echo $edge === [] ? "   None.\n" : '';
foreach (array_slice($edge, 0, 40) as $voucher) {
    echo '   ' . $voucher['code'] . '  ' . $voucher['voucher_no'] . '  ' . $voucher['voucher_type'] . '  ' . number_format((float) $voucher['total_amount'], 2) . "\n";
}
echo count($edge) > 40 ? '   and ' . (count($edge) - 40) . " more\n" : '';

echo "\n4. Other dates in the affected months\n";
$skip = ['vouchers.voucher_date' => 1, 'vouchers.posting_date' => 1, 'fiscal_years.start_date' => 1, 'fiscal_years.end_date' => 1, 'office_holidays.holiday_date' => 1, 'attendance.attendance_date' => 1, 'attendance_punches.attendance_date' => 1];
$found = 0;
$columns = $pdo->query("SELECT k.table_name AS t, k.column_name AS c FROM information_schema.columns k INNER JOIN information_schema.tables b ON b.table_schema = k.table_schema AND b.table_name = k.table_name
    WHERE k.table_schema = DATABASE() AND k.data_type = 'date' AND b.table_type = 'BASE TABLE' ORDER BY 1, 2")->fetchAll(PDO::FETCH_ASSOC);
foreach ($columns as $column) {
    if (isset($skip[$column['t'] . '.' . $column['c']])) {
        continue;
    }
    $count = (int) $pdo->query("SELECT COUNT(*) FROM `{$column['t']}` WHERE `{$column['c']}` IN ($in)")->fetchColumn();
    if ($count > 0) {
        echo '   ' . str_pad($column['t'] . ', ' . str_replace('_', ' ', $column['c']), 55) . $count . "\n";
        $found++;
    }
}
echo $found === 0 ? "   None.\n" : '';

if (isset($argv[2])) {
    $file = @fopen($argv[2], 'wb');
    if (!$file) {
        fwrite(STDERR, "\nCould not write " . $argv[2] . "\n");
        exit(1);
    }
    fwrite($file, "\xEF\xBB\xBF");
    fputcsv($file, ['Company', 'Voucher no', 'Type', 'Status', 'Amount', 'Date (AD)', 'Nepali date shown before', 'Correct Nepali date', 'Entered on', 'Dated the day it was entered'], ',', '"', '');
    foreach ($vouchers as $voucher) {
        $line = [$voucher['name'], $voucher['voucher_no'], $voucher['voucher_type'], $voucher['status'], $voucher['total_amount'], $voucher['voucher_date'], $shown[$voucher['voucher_date']], bs_format((string) $voucher['voucher_date']),
            $voucher['created_at'], substr((string) $voucher['created_at'], 0, 10) === $voucher['voucher_date'] ? 'Yes' : ''];
        fputcsv($file, array_map(static fn($cell): string => preg_match('/^[=+\-@\t]/', (string) $cell) ? "'" . $cell : (string) $cell, $line), ',', '"', '');
    }
    fclose($file);
    chmod($argv[2], 0600);
    echo "\n" . count($vouchers) . ' vouchers written to ' . $argv[2] . "\n";
}
echo "\nDone. Nothing was changed.\n";
