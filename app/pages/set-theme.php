<?php
declare(strict_types=1);
require_once __DIR__ . '/../bootstrap.php';

require_login();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    save_user_theme((int) $_SESSION['user_id'], (string) ($_POST['theme'] ?? ''));
}

// Return to the page the user came from (local paths only).
$return = (string) ($_POST['return'] ?? '');
$path = ltrim((string) (parse_url($return, PHP_URL_PATH) ?: ''), '/');
$query = parse_url($return, PHP_URL_QUERY);
if ($path === '' || str_contains($path, '..') || str_contains($path, '://')) {
    $path = 'index.php';
    $query = null;
}
redirect($path . ($query ? '?' . $query : ''));
