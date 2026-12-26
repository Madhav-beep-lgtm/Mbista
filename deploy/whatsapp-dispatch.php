<?php
declare(strict_types=1);

/**
 * Sends the WhatsApp notices that are waiting. Run by cron every minute:
 *
 *   * * * * * php ~/repositories/Mbista/deploy/whatsapp-dispatch.php ~ >/dev/null 2>&1
 *
 * The argument is the application base (the folder holding app/ and .env).
 * Does nothing until WhatsApp is switched on in the admin site.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
ini_set('display_errors', 'stderr');
error_reporting(E_ALL);

$appBase = (string) ($argv[1] ?? '');
if ($appBase === '' || !is_file($appBase . '/app/bootstrap.php')) {
    fwrite(STDERR, "whatsapp-dispatch: pass the application base directory as the first argument.\n");
    exit(2);
}

require $appBase . '/app/bootstrap.php';
if (!is_file($appBase . '/app/whatsapp.php')) {
    exit(0);
}
require_once $appBase . '/app/whatsapp.php';

try {
    $sent = wa_dispatch();
} catch (Throwable $exception) {
    fwrite(STDERR, 'whatsapp-dispatch: ' . $exception->getMessage() . PHP_EOL);
    exit(1);
}
$total = array_sum($sent);
if ($total > 0 || in_array('-v', $argv, true)) {
    echo date('Y-m-d H:i:s') . ' whatsapp: ' . json_encode($sent) . PHP_EOL;
}
exit(0);
