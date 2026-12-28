<?php
declare(strict_types=1);

/**
 * "Open books" from the admin site (Super Admin) or the work site (staff),
 * without signing in again on the accounting site.
 *
 * The sites have separate sign-ins (separate session cookies). When somebody
 * already signed in there (password and any second factor done) opens a
 * company's books, that site makes a one-time pass and posts it to the
 * accounting site, which signs the same person in and opens that company.
 *
 * The pass:
 *  - is 32 random bytes; only its SHA-256 is stored;
 *  - names one user and one company, and opens nothing else;
 *  - lasts 60 seconds and works once (claimed by a single UPDATE);
 *  - travels in a POST body, never in a URL (so not in logs or history);
 *  - is only made for, and only accepted for, somebody who may open that
 *    company at that moment (books_handoff_allowed()).
 */

function books_handoff_ensure_schema(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    db()->exec("CREATE TABLE IF NOT EXISTS `books_handoff_tokens` (
        `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
        `token_hash` CHAR(64) NOT NULL,
        `user_id` INT UNSIGNED NOT NULL,
        `company_id` INT UNSIGNED NOT NULL,
        `expires_at` DATETIME NOT NULL,
        `used_at` DATETIME DEFAULT NULL,
        `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`),
        UNIQUE KEY `uq_books_handoff_token` (`token_hash`),
        KEY `idx_books_handoff_expires` (`expires_at`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

/**
 * Who may be passed into a company's books: the Super Admin into any active
 * company, a staff member only into the books of an active client the Super
 * Admin assigned to them.
 */
function books_handoff_allowed(array $user, int $companyId): bool
{
    $company = $companyId > 0 ? company_by_id($companyId) : null;
    if (!$company || (int) ($company['is_active'] ?? 0) !== 1 || !user_status_allows_login($user)) {
        return false;
    }
    if (user_is_super_admin($user)) {
        return true;
    }
    $clientIds = ($user['role'] ?? '') === 'staff' ? staff_reachable_client_ids((int) $user['id']) : [];
    if ($clientIds === []) {
        return false;
    }
    $stmt = db()->prepare('SELECT COUNT(*) FROM client_profiles WHERE is_active = 1 AND ' . client_books_company_sql() . ' = ? AND id IN (' . implode(',', $clientIds) . ')');
    $stmt->execute([$companyId]);

    return (int) $stmt->fetchColumn() > 0 && user_can_access_company($companyId, $user);
}

/** A one-time pass for $userId to open $companyId on the accounting site. */
function books_handoff_create(int $userId, int $companyId): string
{
    if (!table_exists('books_handoff_tokens')) {
        throw new RuntimeException('books_handoff_tokens is missing: deploy the accounting site first.');
    }
    // Old passes are useless; keep the table small.
    db()->exec('DELETE FROM books_handoff_tokens WHERE expires_at < DATE_SUB(NOW(), INTERVAL 1 DAY)');

    $token = bin2hex(random_bytes(32));
    db()->prepare('INSERT INTO books_handoff_tokens (token_hash, user_id, company_id, expires_at)
                   VALUES (?, ?, ?, DATE_ADD(NOW(), INTERVAL 60 SECOND))')
        ->execute([hash('sha256', $token), $userId, $companyId]);

    return $token;
}

/** Use a pass once. Returns ['user_id' => .., 'company_id' => ..] or null. */
function books_handoff_redeem(string $token): ?array
{
    if (!preg_match('/^[a-f0-9]{64}$/', $token) || !table_exists('books_handoff_tokens')) {
        return null;
    }
    $hash = hash('sha256', $token);
    $claim = db()->prepare('UPDATE books_handoff_tokens SET used_at = NOW()
                            WHERE token_hash = ? AND used_at IS NULL AND expires_at >= NOW()');
    $claim->execute([$hash]);
    if ($claim->rowCount() !== 1) {
        return null;
    }
    $row = db()->prepare('SELECT user_id, company_id FROM books_handoff_tokens WHERE token_hash = ? LIMIT 1');
    $row->execute([$hash]);
    $found = $row->fetch();

    return $found ? ['user_id' => (int) $found['user_id'], 'company_id' => (int) $found['company_id']] : null;
}
