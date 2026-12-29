<?php
declare(strict_types=1);

/**
 * Makes the repeating tasks that are due, then sends the morning work
 * reminders. deploy/tasks.sh installs the timer job:
 *
 *   15 1 * * * php ~/repositories/Mbista/deploy/morning-reminders.php ~     (01:15 UTC = 7:00 AM in Nepal)
 *
 * The argument is the application base (the folder holding app/ and .env).
 * The emails are switched on and off in the admin site, WhatsApp & email.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
ini_set('display_errors', 'stderr');
error_reporting(E_ALL);

$appBase = (string) ($argv[1] ?? '');
if ($appBase === '' || !is_file($appBase . '/app/bootstrap.php')) {
    fwrite(STDERR, "morning-reminders: pass the application base directory as the first argument.\n");
    exit(2);
}
require $appBase . '/app/bootstrap.php';
if (!function_exists('work_reminders_send')) {
    exit(0);
}

$lock = db()->query("SELECT GET_LOCK('mbca_morning_reminders', 0)")->fetchColumn();
if ((int) $lock !== 1) {
    exit(0);
}
try {
    $result = ['tasks' => work_repeats_run()] + work_reminders_send();
    echo date('Y-m-d H:i:s') . ' morning reminders: ' . json_encode($result) . PHP_EOL;
} catch (Throwable $exception) {
    fwrite(STDERR, 'morning-reminders: ' . $exception->getMessage() . PHP_EOL);
    exit(1);
}
exit(0);
