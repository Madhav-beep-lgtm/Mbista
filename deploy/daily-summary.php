<?php
declare(strict_types=1);

/**
 * Sends the daily summary email. deploy/tasks.sh installs the timer job:
 *
 *   15 12 * * * php ~/repositories/Mbista/deploy/daily-summary.php ~     (12:15 UTC = 6:00 PM in Nepal)
 *
 * The argument is the application base (the folder holding app/ and .env).
 * Does nothing until the summary is switched on in the admin site.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
ini_set('display_errors', 'stderr');
error_reporting(E_ALL);

$appBase = (string) ($argv[1] ?? '');
if ($appBase === '' || !is_file($appBase . '/app/bootstrap.php')) {
    fwrite(STDERR, "daily-summary: pass the application base directory as the first argument.\n");
    exit(2);
}
require $appBase . '/app/bootstrap.php';
if (!function_exists('daily_summary_send')) {
    exit(0);
}

$lock = db()->query("SELECT GET_LOCK('mbca_daily_summary', 0)")->fetchColumn();
if ((int) $lock !== 1) {
    exit(0);
}
try {
    $result = daily_summary_send();
    echo date('Y-m-d H:i:s') . ' daily summary: ' . json_encode($result) . PHP_EOL;
} catch (Throwable $exception) {
    fwrite(STDERR, 'daily-summary: ' . $exception->getMessage() . PHP_EOL);
    exit(1);
}
exit(0);
