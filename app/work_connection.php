<?php
declare(strict_types=1);

/**
 * Connecting work-portal clients to accounting companies.
 *
 * Accounting (account.mbca.com.np) and the work portal (work.mbca.com.np) are
 * separate products on one database. A work client is the firm's customer; an
 * accounting company is a set of books. They meet only when the company's
 * owner hands the firm a connection code:
 *
 *   1. In accounting, the owner issues a code (company settings). It is shown
 *      once; only its SHA-256 is kept, so nobody can read it back later.
 *   2. In the work portal, the firm enters it on one of its clients. The code
 *      is used up and client_profiles.linked_books_company_id is set.
 *   3. From then on the firm's billing for that client posts its mirror entry
 *      into the company's books, and the firm's staff reach those books under
 *      the same rules as before.
 *
 * Either side can disconnect. The link never gives the work client's OWN login
 * access to the books: customer access still comes only from books_company_id.
 */

const WORK_CONNECT_ALPHABET = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';
const WORK_CONNECT_MAX_FAILURES = 5;
const WORK_CONNECT_WINDOW_SECONDS = 900;

/** True once the connection columns exist (schema repair has run). */
function work_connection_ready(): bool
{
    static $ready = null;
    if ($ready === null) {
        $ready = column_exists('client_profiles', 'linked_books_company_id')
            && column_exists('companies', 'work_connect_code_hash');
    }

    return $ready;
}

/**
 * SQL for "the books this client's work posts into": its own books, or the
 * company it was connected to by code. $alias is the client_profiles alias.
 */
function client_books_company_sql(string $alias = ''): string
{
    $prefix = $alias !== '' ? $alias . '.' : '';
    if (!work_connection_ready()) {
        return $prefix . 'books_company_id';
    }

    return 'COALESCE(' . $prefix . 'books_company_id, ' . $prefix . 'linked_books_company_id)';
}

/** The same, for a client_profiles row already fetched. */
function client_profile_books_company_id(array $profile): int
{
    $own = (int) ($profile['books_company_id'] ?? 0);

    return $own > 0 ? $own : (int) ($profile['linked_books_company_id'] ?? 0);
}

/** Uppercase, without spaces, dashes or the WK prefix. */
function work_connect_normalize(string $code): string
{
    $code = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code) ?? '');
    if (str_starts_with($code, 'WK')) {
        $code = substr($code, 2);
    }

    return $code;
}

function work_connect_hash(string $normalizedCode): string
{
    return hash('sha256', 'mbca-work-connect|' . $normalizedCode);
}

/**
 * Issue a new code for a company, replacing any unused one. Returns the code
 * in readable form (WK-XXXX-XXXX-XXXX); it cannot be retrieved again.
 */
function company_work_code_issue(int $companyId): string
{
    if (!work_connection_ready()) {
        throw new RuntimeException('Work portal connections are not set up on this database yet.');
    }
    $company = company_by_id($companyId);
    if (!$company || (int) ($company['is_active'] ?? 0) !== 1) {
        throw new RuntimeException('That company is not active.');
    }

    $alphabetLength = strlen(WORK_CONNECT_ALPHABET);
    $raw = '';
    for ($i = 0; $i < 12; $i++) {
        $raw .= WORK_CONNECT_ALPHABET[random_int(0, $alphabetLength - 1)];
    }

    db()->prepare('UPDATE companies SET work_connect_code_hash = :hash, work_connect_code_created_at = NOW() WHERE id = :id')
        ->execute(['hash' => work_connect_hash($raw), 'id' => $companyId]);
    security_event('work_connect_code', 'success', 'Work portal connection code issued.', $companyId);

    return 'WK-' . implode('-', str_split($raw, 4));
}

/** Cancel the company's unused code, if any. */
function company_work_code_revoke(int $companyId): void
{
    if (!work_connection_ready()) {
        return;
    }
    db()->prepare('UPDATE companies SET work_connect_code_hash = NULL, work_connect_code_created_at = NULL WHERE id = :id')
        ->execute(['id' => $companyId]);
    security_event('work_connect_code', 'success', 'Work portal connection code cancelled.', $companyId);
}

/** ['has_code' => bool, 'created_at' => ?string] for the settings screen. */
function company_work_code_status(int $companyId): array
{
    if (!work_connection_ready()) {
        return ['has_code' => false, 'created_at' => null];
    }
    $stmt = db()->prepare('SELECT work_connect_code_hash, work_connect_code_created_at FROM companies WHERE id = :id');
    $stmt->execute(['id' => $companyId]);
    $row = $stmt->fetch() ?: [];

    return [
        'has_code' => !empty($row['work_connect_code_hash']),
        'created_at' => $row['work_connect_code_created_at'] ?? null,
    ];
}

/** Work clients connected to this company's books (normally zero or one). */
function company_work_connections(int $companyId): array
{
    if (!work_connection_ready()) {
        return [];
    }
    $stmt = db()->prepare('SELECT cp.id, cp.organization_name, cp.client_code, cp.linked_books_at,
            firm.name AS firm_name, u.name AS linked_by_name
        FROM client_profiles cp
        LEFT JOIN companies firm ON firm.id = cp.company_id
        LEFT JOIN users u ON u.id = cp.linked_books_by
        WHERE cp.linked_books_company_id = :cid
        ORDER BY cp.linked_books_at DESC');
    $stmt->execute(['cid' => $companyId]);

    return $stmt->fetchAll() ?: [];
}

/**
 * Connect a work client to the company whose code was entered.
 *
 * @return array{ok: bool, message: string, company: ?array}
 */
function work_client_connect(int $clientProfileId, string $code): array
{
    $fail = static fn (string $message): array => ['ok' => false, 'message' => $message, 'company' => null];

    if (!work_connection_ready()) {
        return $fail('Connections are not set up on this database yet.');
    }

    // Codes are long and random, but a form that answers "wrong code" forever
    // is still a guessing machine. A few misses per quarter hour is plenty for
    // a typo.
    $now = time();
    $failures = array_values(array_filter(
        (array) ($_SESSION['work_connect_failures'] ?? []),
        static fn ($t): bool => is_int($t) && $t > $now - WORK_CONNECT_WINDOW_SECONDS
    ));
    $_SESSION['work_connect_failures'] = $failures;
    if (count($failures) >= WORK_CONNECT_MAX_FAILURES) {
        return $fail('Too many wrong codes. Wait 15 minutes and try again.');
    }

    $stmt = db()->prepare('SELECT * FROM client_profiles WHERE id = :id AND is_active = 1 LIMIT 1');
    $stmt->execute(['id' => $clientProfileId]);
    $client = $stmt->fetch();
    if (!$client) {
        return $fail('That client was not found.');
    }
    if (client_profile_books_company_id($client) > 0) {
        return $fail('This client is already connected to accounting. Disconnect it first.');
    }

    $normalized = work_connect_normalize($code);
    $company = null;
    if (strlen($normalized) === 12) {
        $stmt = db()->prepare('SELECT * FROM companies WHERE work_connect_code_hash = :hash AND is_active = 1 LIMIT 1');
        $stmt->execute(['hash' => work_connect_hash($normalized)]);
        $company = $stmt->fetch() ?: null;
    }
    if (!$company) {
        $_SESSION['work_connect_failures'][] = $now;
        security_event('work_connect', 'denied', 'Wrong connection code entered for client #' . $clientProfileId . '.');

        return $fail('That code is not valid. Check it with the company, or ask them for a new one.');
    }

    $companyId = (int) $company['id'];
    if ($companyId === (int) ($client['company_id'] ?? 0)) {
        return $fail('A client cannot be connected to the books of the firm that serves it.');
    }
    $taken = db()->prepare('SELECT COUNT(*) FROM client_profiles WHERE linked_books_company_id = :cid OR (books_company_id = :cid2 AND company_id IS NOT NULL)');
    $taken->execute(['cid' => $companyId, 'cid2' => $companyId]);
    if ((int) $taken->fetchColumn() > 0) {
        return $fail('That company is already connected to a work client.');
    }

    $pdo = db();
    $pdo->beginTransaction();
    try {
        $pdo->prepare('UPDATE client_profiles SET linked_books_company_id = :cid, linked_books_at = NOW(), linked_books_by = :uid WHERE id = :id')
            ->execute(['cid' => $companyId, 'uid' => (int) (current_user()['id'] ?? 0) ?: null, 'id' => $clientProfileId]);
        // One code, one connection.
        $pdo->prepare('UPDATE companies SET work_connect_code_hash = NULL, work_connect_code_created_at = NULL WHERE id = :id')
            ->execute(['id' => $companyId]);
        $pdo->commit();
    } catch (Throwable $exception) {
        $pdo->rollBack();
        throw $exception;
    }

    $_SESSION['work_connect_failures'] = [];
    security_event('work_connect', 'success', 'Work client #' . $clientProfileId . ' (' . ($client['organization_name'] ?? '') . ') connected to accounting.', $companyId);

    return ['ok' => true, 'message' => 'Connected to the accounting books of ' . $company['name'] . '.', 'company' => $company];
}

/** Remove a code connection. Old-style own books (books_company_id) are left alone. */
function work_client_disconnect(int $clientProfileId): bool
{
    if (!work_connection_ready()) {
        return false;
    }
    $stmt = db()->prepare('SELECT linked_books_company_id, organization_name FROM client_profiles WHERE id = :id');
    $stmt->execute(['id' => $clientProfileId]);
    $row = $stmt->fetch();
    $companyId = (int) ($row['linked_books_company_id'] ?? 0);
    if ($companyId <= 0) {
        return false;
    }

    db()->prepare('UPDATE client_profiles SET linked_books_company_id = NULL, linked_books_at = NULL, linked_books_by = NULL WHERE id = :id')
        ->execute(['id' => $clientProfileId]);
    security_event('work_connect', 'success', 'Work client #' . $clientProfileId . ' (' . ($row['organization_name'] ?? '') . ') disconnected from accounting.', $companyId);

    return true;
}
