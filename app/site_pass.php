<?php
declare(strict_types=1);

/**
 * The Super Admin moves between the admin, accounting and work sites without
 * signing in again. Each site keeps its own session; the site they are signed
 * in on makes a one-time pass and posts it to the other one.
 *
 * The pass is kept in the same table as "Open books" (books_handoff.php) and
 * has the same limits: 32 random bytes, only a hash stored, 60 seconds, one
 * use, sent in a POST body. The hash includes the site it is for, so a pass
 * for one site is worth nothing on another, nor as an "Open books" pass.
 *
 * Only the Super Admin: everybody else signs in on each site as before.
 */
const SITE_PASS_SITES = ['admin', 'account', 'work'];

function site_pass_allowed(?array $user, string $site): bool
{
    return $user !== null
        && in_array($site, SITE_PASS_SITES, true)
        && user_status_allows_login($user)
        && user_is_super_admin($user);
}

/** A page address on the other site, or '' (its start page) if it is not one. */
function site_pass_path(string $path): string
{
    $path = ltrim($path, '/');
    if (strlen($path) > 1000 || !preg_match('#^[A-Za-z0-9_\-./]+(\?[^\s\\\\<>"\']*)?$#D', $path)) {
        return '';
    }
    $page = (string) strtok($path, '?');
    // Nothing that climbs folders, and no landing on a sign-in or sign-out page.
    if (str_contains($page, '..') || str_contains($page, '//')
        || preg_match('#(^|/)(login|logout|two-factor|open-site|site-pass|books-handoff)(\.php)?$#', $page)) {
        return '';
    }

    return $path;
}

function site_pass_hash(string $site, string $token): string
{
    return hash('sha256', 'site:' . $site . ':' . $token);
}

function site_pass_create(int $userId, string $site): string
{
    if (!table_exists('books_handoff_tokens')) {
        throw new RuntimeException('books_handoff_tokens is missing: deploy the accounting site first.');
    }
    db()->exec('DELETE FROM books_handoff_tokens WHERE expires_at < DATE_SUB(NOW(), INTERVAL 1 DAY)');
    $token = bin2hex(random_bytes(32));
    db()->prepare('INSERT INTO books_handoff_tokens (token_hash, user_id, company_id, expires_at)
                   VALUES (?, ?, 0, DATE_ADD(NOW(), INTERVAL 60 SECOND))')
        ->execute([site_pass_hash($site, $token), $userId]);

    return $token;
}

/** Use a pass once, on the site it was made for. Returns the user id or null. */
function site_pass_redeem(string $token, string $site): ?int
{
    if (!preg_match('/^[a-f0-9]{64}$/D', $token) || !table_exists('books_handoff_tokens')) {
        return null;
    }
    $hash = site_pass_hash($site, $token);
    $claim = db()->prepare('UPDATE books_handoff_tokens SET used_at = NOW()
                            WHERE token_hash = ? AND used_at IS NULL AND expires_at >= NOW()');
    $claim->execute([$hash]);
    if ($claim->rowCount() !== 1) {
        return null;
    }
    $row = db()->prepare('SELECT user_id FROM books_handoff_tokens WHERE token_hash = ? LIMIT 1');
    $row->execute([$hash]);

    return (int) $row->fetchColumn() ?: null;
}

/**
 * Sign $userId in here in place of whoever was: a fresh session id (no
 * fixation) and no company carried over. Shared with books-handoff.php.
 */
function pass_begin_session(int $userId): void
{
    if (!empty($_SESSION['user_id']) && (int) $_SESSION['user_id'] !== $userId) {
        logout_user();
        start_fresh_session();
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_regenerate_id(true);
    }
    clear_company_pin_verification();
    clear_selected_company();
    unset($_SESSION['company_id'], $_SESSION['fiscal_year_id'], $_SESSION['license_company_id'], $_SESSION['login_company_id']);
    $_SESSION['user_id'] = $userId;
    $_SESSION['auth_issued_at'] = time();
}
