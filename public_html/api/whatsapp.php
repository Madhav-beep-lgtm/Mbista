<?php
declare(strict_types=1);

/**
 * Meta's WhatsApp Cloud API calls this address (https://account.mbca.com.np/api/whatsapp).
 *
 * GET  - once, when the webhook is set up in Meta: echo the challenge if the
 *        verify token matches WHATSAPP_VERIFY_TOKEN in .env.
 * POST - every message sent to the firm's number, and every delivered/read
 *        receipt. Signed with the app secret; anything unsigned is refused.
 *
 * The message is handled first (a client's words land in the portal, an
 * admin's reply goes out), then Meta gets its 200, then anything else waiting
 * is sent.
 */

require_once __DIR__ . '/../../app/bootstrap.php';
require_once __DIR__ . '/../../app/whatsapp.php';

header('Cache-Control: no-store');
header('Content-Type: text/plain; charset=utf-8');
$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

if ($method === 'GET') {
    // PHP turns hub.mode into hub_mode.
    $expected = wa_env('WHATSAPP_VERIFY_TOKEN');
    $given = (string) ($_GET['hub_verify_token'] ?? '');
    if (($_GET['hub_mode'] ?? '') === 'subscribe' && $expected !== '' && hash_equals($expected, $given)) {
        echo preg_replace('/[^A-Za-z0-9_\-.]/', '', (string) ($_GET['hub_challenge'] ?? ''));
        exit;
    }
    http_response_code(403);
    echo 'Forbidden';
    exit;
}

if ($method !== 'POST') {
    http_response_code(405);
    exit;
}

$raw = (string) file_get_contents('php://input');
if (!wa_signature_ok($raw, (string) ($_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? ''))) {
    http_response_code(401);
    echo 'Bad signature';
    exit;
}
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

$payload = json_decode($raw, true);
if (is_array($payload) && wa_ready()) {
    try {
        wa_handle_webhook($payload);
    } catch (Throwable $exception) {
        error_log('whatsapp webhook: ' . $exception->getMessage());
    }
}

http_response_code(200);
echo 'OK';
if (function_exists('litespeed_finish_request')) {
    litespeed_finish_request();
} elseif (function_exists('fastcgi_finish_request')) {
    fastcgi_finish_request();
}

try {
    wa_dispatch();
} catch (Throwable $exception) {
    error_log('whatsapp dispatch: ' . $exception->getMessage());
}
