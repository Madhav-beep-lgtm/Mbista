<?php
declare(strict_types=1);

function load_env_file(string $filePath): void
{
    if (!is_file($filePath) || !is_readable($filePath)) {
        return;
    }

    $lines = file($filePath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lines === false) {
        return;
    }

    foreach ($lines as $line) {
        $trimmed = trim($line);
        if ($trimmed === '' || str_starts_with($trimmed, '#')) {
            continue;
        }

        $parts = explode('=', $trimmed, 2);
        if (count($parts) !== 2) {
            continue;
        }

        $key = trim($parts[0]);
        $value = trim($parts[1]);

        if ($key === '' || getenv($key) !== false) {
            continue;
        }

        if (
            (str_starts_with($value, '"') && str_ends_with($value, '"'))
            || (str_starts_with($value, "'") && str_ends_with($value, "'"))
        ) {
            $value = substr($value, 1, -1);
        }

        putenv($key . '=' . $value);
        $_ENV[$key] = $value;
        $_SERVER[$key] = $value;
    }
}

load_env_file(dirname(__DIR__) . '/.env');

function env(string $key, ?string $default = null): ?string
{
    $value = getenv($key);

    if ($value === false || $value === '') {
        return $default;
    }

    return $value;
}

define('APP_NAME', env('APP_NAME', 'M.B Group'));
define('APP_ENV', env('APP_ENV', 'production'));

define('APP_URL', rtrim(env('APP_URL', ''), '/'));

/**
 * The sites that share this core and this database:
 *   WEBSITE_URL  the public website          (mbca.com.np)
 *   ACCOUNT_URL  accounting and payroll      (account.mbca.com.np)
 *   WORK_URL     tasks, tickets, attendance  (work.mbca.com.np)
 *   ADMIN_URL    the Super Admin's platform  (admin.mbca.com.np)
 * Each falls back to APP_URL, so an installation that sets none of them keeps
 * working as the single site it always was.
 */
define('WEBSITE_URL', rtrim(env('WEBSITE_URL', APP_URL) ?? '', '/'));
define('ACCOUNT_URL', rtrim(env('ACCOUNT_URL', APP_URL) ?? '', '/'));
define('WORK_URL', rtrim(env('WORK_URL', APP_URL) ?? '', '/'));
define('ADMIN_URL', rtrim(env('ADMIN_URL', ACCOUNT_URL) ?? '', '/'));

/**
 * Cookie domain for the login session. Leave it EMPTY: each site keeps its own
 * sign-in, on its own host, under its own cookie name (see helpers.php). A
 * domain such as ".mbca.com.np" only makes browsers send every site's cookie
 * to every subdomain; the sessions stay separate either way.
 */
define('SESSION_COOKIE_DOMAIN', (string) env('SESSION_COOKIE_DOMAIN', ''));

define('DB_HOST', env('DB_HOST', 'localhost'));
define('DB_NAME', env('DB_NAME', 'mbista_altiora_complete_hosting'));
define('DB_USER', env('DB_USER', 'root'));
define('DB_PASS', env('DB_PASS', ''));
define('DB_CHARSET', env('DB_CHARSET', 'utf8mb4'));

/**
 * The one clock the whole application runs on.
 *
 * Nothing used to set this, so PHP took whatever php.ini happened to say while
 * MySQL took the server's own timezone — on this machine that is 5 hours 45
 * minutes apart. For an accounting system that is not cosmetic: a document
 * dated with PHP's date('Y-m-d') and compared against MySQL's CURDATE() can
 * disagree about which DAY it is for the whole of that window, and a sale
 * entered late at night on the last day of a fiscal year would post into the
 * wrong year.
 *
 * Asia/Kathmandu is the default because the books, the fiscal years and the
 * Nepali dates all belong to that calendar. Override with APP_TIMEZONE if the
 * business ever runs somewhere else.
 */
define('APP_TIMEZONE', env('APP_TIMEZONE', 'Asia/Kathmandu'));
date_default_timezone_set(APP_TIMEZONE);
