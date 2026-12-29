<?php
declare(strict_types=1);

/** The month asked for, its figures, and the Excel download. Included by admin/hr.php before anything is printed. */
$sumNow = ad_to_bs(date('Y-m-d')) ?? [2083, 1, 1];
$sumMonth = preg_match('/^(\d{4})-(\d{1,2})$/D', (string) ($_GET['month'] ?? ''), $m) ? [(int) $m[1], (int) $m[2]] : [$sumNow[0], $sumNow[1]];
if ($sumMonth[1] < 1 || $sumMonth[1] > 12 || $sumMonth[0] < $sumNow[0] - 10 || $sumMonth[0] * 12 + $sumMonth[1] > $sumNow[0] * 12 + $sumNow[1] + 1) {
    $sumMonth = [$sumNow[0], $sumNow[1]];
}
[$sumYear, $sumNumber] = $sumMonth;
$sumKey = $sumYear . '-' . $sumNumber;
$sumName = BS_MONTHS[$sumNumber - 1] . ' ' . $sumYear;
[$sumFrom, $sumTo] = attendance_bs_month_dates($sumYear, $sumNumber);
$sumUrl = static fn(int $year, int $month, int $staff = 0): string => url('admin/hr.php?view=summary&month=' . ($month < 1 ? $year - 1 : ($month > 12 ? $year + 1 : $year)) . '-' . ($month < 1 ? 12 : ($month > 12 ? 1 : $month)) . ($staff > 0 ? '&staff=' . $staff : ''));
$sumRows = attendance_summary($sumFrom, $sumTo);
$sumStaff = (int) ($_GET['staff'] ?? 0);
$sumPerson = $sumRows[$sumStaff] ?? null;

if (isset($_GET['download'])) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="attendance-summary-' . $sumKey . '.csv"');
    $file = fopen('php://output', 'wb');
    fwrite($file, "\xEF\xBB\xBF");
    foreach (attendance_summary_rows($sumRows) as $line) {
        fputcsv($file, $line, ',', '"', '');
    }
    exit;
}
