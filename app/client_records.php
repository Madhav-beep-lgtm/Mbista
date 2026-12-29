<?php
declare(strict_types=1);

/**
 * The firm's own client list (client_profiles whose company_id is the firm).
 *
 * A client is a record first. A sign-in (user_id) and accounting books
 * (books_company_id) are both optional and never made by themselves.
 */

/** A client may have no sign-in; then its contact is kept on the record itself. Safe to run again. */
function client_records_ensure_schema(): void
{
    if (!table_exists('client_profiles')) {
        return;
    }
    foreach (['contact_person' => 'VARCHAR(150)', 'contact_email' => 'VARCHAR(190)'] as $column => $type) {
        if (!column_exists('client_profiles', $column)) {
            db()->exec("ALTER TABLE `client_profiles` ADD COLUMN `$column` $type DEFAULT NULL AFTER `contact_number`");
        }
    }
    if (!client_login_is_optional()) {
        db()->exec('ALTER TABLE `client_profiles` MODIFY COLUMN `user_id` INT UNSIGNED DEFAULT NULL');
    }
}

/** True once a client record can be saved without a sign-in. */
function client_login_is_optional(): bool
{
    $stmt = db()->query("SELECT IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'client_profiles' AND COLUMN_NAME = 'user_id'");

    return (string) $stmt->fetchColumn() === 'YES';
}

/** The group's own companies: they serve clients, or belong to the firm's group. id => name. */
function client_own_group_companies(): array
{
    $rows = db()->query("SELECT c.id, c.name FROM companies c
        WHERE c.code IN ('" . implode("','", company_delete_protected_codes()) . "')
           OR c.parent_company_id IS NOT NULL
           OR EXISTS (SELECT 1 FROM companies child WHERE child.parent_company_id = c.id)
           OR EXISTS (SELECT 1 FROM client_profiles cp WHERE cp.company_id = c.id AND NOT (cp.books_company_id <=> c.id))
        ORDER BY c.name")->fetchAll(PDO::FETCH_KEY_PAIR);

    return array_map('strval', $rows);
}

/**
 * Companies and client records that the firm $firmId does not see in its Work
 * Portal. Each one says what stands in the way:
 *   new     books only, no client record yet
 *   free    a client record that no company serves
 *   other   a client of another company of the group ($served_by)
 *
 * @return array<string, array{name:string, code:string, kind:string, served_by:string, work:int, note:string, contact:string}>
 */
function client_records_missing_from(int $firmId): array
{
    if ($firmId <= 0) {
        return [];
    }
    $own = client_own_group_companies();
    $companies = db()->query('SELECT id, name, code, is_active FROM companies ORDER BY name, id')->fetchAll(PDO::FETCH_ASSOC);
    $names = array_column($companies, 'name', 'id');
    $booksSql = client_books_company_sql('cp');
    $profiles = db()->query("SELECT cp.*, $booksSql AS books_id, u.name AS login_name, u.email AS login_email
        FROM client_profiles cp LEFT JOIN users u ON u.id = cp.user_id ORDER BY cp.id")->fetchAll(PDO::FETCH_ASSOC);

    $byBooks = [];
    $loose = [];
    foreach ($profiles as $profile) {
        $booksId = (int) ($profile['books_id'] ?? 0);
        if (isset($names[$booksId])) {
            $byBooks[$booksId][] = $profile;
        } else {
            $loose[] = $profile;
        }
    }

    $describe = static function (array $profile) use ($names): array {
        $server = (int) ($profile['company_id'] ?? 0);
        $served = $server > 0 && $server !== (int) ($profile['books_company_id'] ?? 0);

        return [
            'kind' => $served ? 'other' : 'free',
            'served_by' => $served ? (string) ($names[$server] ?? '') : '',
            'contact' => implode(' · ', array_filter([(string) ($profile['login_name'] ?? ''), (string) ($profile['login_email'] ?? '')])),
            'note' => (int) $profile['is_active'] === 1 ? '' : 'Suspended',
        ];
    };

    $missing = [];
    foreach ($companies as $company) {
        $companyId = (int) $company['id'];
        if ($companyId === $firmId || isset($own[$companyId])) {
            continue;
        }
        $rows = $byBooks[$companyId] ?? [];
        if (in_array($firmId, array_map(static fn (array $p): int => (int) $p['company_id'], $rows), true)) {
            continue;
        }
        $row = ['name' => (string) $company['name'], 'code' => (string) $company['code'], 'kind' => 'new', 'served_by' => '', 'contact' => '', 'note' => ''];
        $key = 'c' . $companyId;
        // One record per company: the one that is already somebody's client is the working one.
        usort($rows, static fn (array $a, array $b): int => [(int) $a['company_id'] <= 0, (int) $a['id']] <=> [(int) $b['company_id'] <= 0, (int) $b['id']]);
        if ($rows !== []) {
            $key = 'p' . (int) $rows[0]['id'];
            $row = array_merge($row, $describe($rows[0]));
        }
        if ((int) $company['is_active'] !== 1) {
            $row['note'] = 'Company switched off';
        }
        $missing[$key] = $row;
    }
    foreach ($loose as $profile) {
        if ((int) ($profile['company_id'] ?? 0) === $firmId) {
            continue;
        }
        $missing['p' . (int) $profile['id']] = $describe($profile) + ['name' => (string) $profile['organization_name'], 'code' => (string) ($profile['client_code'] ?? '')];
    }

    foreach ($missing as $key => &$row) {
        $row['work'] = $row['kind'] === 'other' ? client_work_elsewhere((int) substr($key, 1), $firmId) : 0;
    }
    unset($row);

    return $missing;
}

/** How many work records another company of the group keeps for this client. */
function client_work_elsewhere(int $clientId, int $firmId): int
{
    $total = 0;
    foreach (['client_tasks', 'service_contracts', 'service_agreements', 'support_tickets', 'documents', 'document_requests', 'compliance_deadlines', 'message_threads'] as $table) {
        if (!table_exists($table) || !column_exists($table, 'company_id')) {
            continue;
        }
        $stmt = db()->prepare("SELECT COUNT(*) FROM `$table` WHERE client_id = ? AND NOT (company_id <=> ?)");
        $stmt->execute([$clientId, $firmId]);
        $total += (int) $stmt->fetchColumn();
    }

    return $total;
}

/**
 * Put the ticked companies ($keys from client_records_missing_from) in the
 * firm's client list. Books, sign-ins and existing work are not touched.
 *
 * @return int how many were added
 */
function client_records_add_to(int $firmId, array $keys, int $actorId): int
{
    if (!client_login_is_optional()) {
        throw new RuntimeException('Update the accounting site first, then try again. Nothing was changed.');
    }
    $chosen = array_intersect_key(client_records_missing_from($firmId), array_flip(array_filter($keys, 'is_string')));
    $added = [];
    db()->beginTransaction();
    try {
        foreach ($chosen as $key => $row) {
            $id = (int) substr($key, 1);
            if ($key[0] === 'p') {
                $code = db()->prepare('SELECT client_code FROM client_profiles WHERE id = ? FOR UPDATE');
                $code->execute([$id]);
                $clientCode = trim((string) $code->fetchColumn());
                db()->prepare('UPDATE client_profiles SET company_id = ?, client_code = ? WHERE id = ?')
                    ->execute([$firmId, $clientCode !== '' ? $clientCode : generate_client_code($row['name']), $id]);
                $clientId = $id;
            } else {
                db()->prepare("INSERT INTO client_profiles (user_id, company_id, books_company_id, organization_name, client_code, client_status, is_active) VALUES (NULL, ?, ?, ?, ?, 'active', 1)")
                    ->execute([$firmId, $id, mb_substr($row['name'], 0, 190), generate_client_code($row['name'])]);
                $clientId = (int) db()->lastInsertId();
            }
            $added[$clientId] = $row;
        }
        db()->commit();
    } catch (Throwable $exception) {
        db()->rollBack();
        throw $exception;
    }
    foreach ($added as $clientId => $row) {
        log_activity('client_profile', $clientId, 'added_to_work_portal', $row['name'] . ' added to the Work Portal client list'
            . ($row['served_by'] !== '' ? ' (was a client of ' . $row['served_by'] . ')' : '') . '.', $actorId);
    }

    return count($added);
}

/**
 * Check the New client form. Name is the only thing always needed; a login
 * also needs the contact person and an email of its own.
 *
 * @return array{name:string, pan:string, phone:string, person:string, email:string}
 */
function client_record_input(array $input, int $firmId, bool $withLogin): array
{
    $values = [];
    foreach (['name' => ['Client name', 150], 'pan' => ['PAN', 60], 'phone' => ['Phone', 60], 'person' => ['Contact person', 150], 'email' => ['Email', 190]] as $field => [$label, $max]) {
        $values[$field] = trim((string) (is_scalar($input[$field] ?? '') ? $input[$field] ?? '' : ''));
        if (mb_strlen($values[$field]) > $max) {
            throw new RuntimeException($label . ' is too long.');
        }
    }
    if ($values['name'] === '') {
        throw new RuntimeException('Enter the client\'s name.');
    }
    if ($values['phone'] !== '' && !preg_match('/^[0-9+\-\s().\/,]{6,60}$/', $values['phone'])) {
        throw new RuntimeException('Enter a valid phone number.');
    }
    if ($values['email'] !== '' && !filter_var($values['email'], FILTER_VALIDATE_EMAIL)) {
        throw new RuntimeException('Enter a valid email address.');
    }
    if ($withLogin) {
        client_login_check($values['person'], $values['email']);
    }
    $same = db()->prepare("SELECT organization_name FROM client_profiles WHERE company_id = ? AND (organization_name = ? OR (? <> '' AND pan_no = ?)) LIMIT 1");
    $same->execute([$firmId, $values['name'], $values['pan'], $values['pan']]);
    if ($found = $same->fetchColumn()) {
        throw new RuntimeException($found . ' is already a client with this name or PAN.');
    }
    $company = db()->prepare('SELECT name FROM companies WHERE name = ? LIMIT 1');
    $company->execute([$values['name']]);
    if ($company->fetchColumn()) {
        throw new RuntimeException('A company with this name already exists. Add it from Existing companies.');
    }

    return $values;
}

/** Stop before anything is saved when a login cannot be made. */
function client_login_check(string $person, string $email): void
{
    if ($person === '' || $email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        throw new RuntimeException('A login needs the contact person\'s name and an email.');
    }
    if (user_by_email($email)) {
        throw new RuntimeException('Another login already uses ' . $email . '. Use a different email for the login.');
    }
}

/** A client record alone: no login, no books. The caller has checked $values. */
function client_record_create(int $firmId, array $values): int
{
    db()->prepare("INSERT INTO client_profiles (user_id, company_id, organization_name, client_code, pan_no, contact_number, contact_person, contact_email, client_status, is_active)
        VALUES (NULL, ?, ?, ?, ?, ?, ?, ?, 'active', 1)")
        ->execute([$firmId, $values['name'], generate_client_code($values['name']), $values['pan'] ?: null, $values['phone'] ?: null, $values['person'] ?: null, $values['email'] ?: null]);

    return (int) db()->lastInsertId();
}

/** Give a client without a login one. Returns the temporary password, shown once and emailed. */
function client_login_create(int $clientId, string $person, string $email): string
{
    client_login_check($person, $email);
    $stmt = db()->prepare('SELECT * FROM client_profiles WHERE id = ?' . (db()->inTransaction() ? ' FOR UPDATE' : ''));
    $stmt->execute([$clientId]);
    $client = $stmt->fetch();
    if (!$client) {
        throw new RuntimeException('Client not found.');
    }
    if ((int) $client['user_id'] > 0) {
        throw new RuntimeException('This client already has a login.');
    }
    $password = 'Mb' . random_int(10, 99) . '-' . bin2hex(random_bytes(5));
    $userId = create_user([
        'name' => mb_substr($person, 0, 150),
        'email' => $email,
        'password' => $password,
        'role' => 'customer',
        'status' => (int) $client['is_active'] === 1 ? 'active' : 'inactive',
        'company_id' => (int) $client['company_id'] ?: null,
        'phone' => $client['contact_number'] ?: null,
        'company' => $client['organization_name'],
        'must_change_password' => 1,
    ]);
    db()->prepare('UPDATE client_profiles SET user_id = ?, contact_person = ?, contact_email = ? WHERE id = ? AND user_id IS NULL')
        ->execute([$userId, mb_substr($person, 0, 150), $email, $clientId]);

    return $password;
}

/** Tell the client how to sign in. True when a real email went out. */
function client_login_email(int $clientId, string $password): bool
{
    require_once __DIR__ . '/mailer.php';
    $stmt = db()->prepare('SELECT u.name, u.email, c.code FROM client_profiles cp INNER JOIN users u ON u.id = cp.user_id
        LEFT JOIN companies c ON c.id = cp.books_company_id WHERE cp.id = ?');
    $stmt->execute([$clientId]);
    $row = $stmt->fetch();
    if (!$row) {
        return false;
    }
    $line = static fn (string $label, string $value): string => '<p style="margin:0 0 7px"><strong>' . $label . ':</strong> ' . e($value) . '</p>';
    try {
        $sent = send_app_email((string) $row['email'], 'Your client login', branded_email_html('Your client login',
            '<p>Hello ' . e((string) $row['name']) . ',</p><p>You can now sign in to see your work, documents and messages.</p>'
            . ($row['code'] ? $line('Company code', (string) $row['code']) : '')
            . $line('Login email', (string) $row['email']) . $line('Temporary password', $password)
            . '<p><a href="' . e(site_url('work', 'login.php')) . '">Sign in</a>. You will choose your own password the first time.</p>'
            . ($row['code'] ? '' : '<p>Leave the company code empty.</p>')));
    } catch (Throwable $exception) {
        return false;
    }

    return !empty($sent['ok']) && ($sent['transport'] ?? 'log') !== 'log';
}

/** Accounting books for a client that has none, with a one-year licence that is already on. Super Admin only. */
function client_books_create(int $clientId): int
{
    $stmt = db()->prepare('SELECT * FROM client_profiles WHERE id = ?' . (db()->inTransaction() ? ' FOR UPDATE' : ''));
    $stmt->execute([$clientId]);
    $client = $stmt->fetch();
    if (!$client) {
        throw new RuntimeException('Client not found.');
    }
    if (client_profile_books_company_id($client) > 0) {
        throw new RuntimeException('This client already has accounting books.');
    }
    $booksId = provision_client_books($clientId);
    if ($booksId <= 0) {
        throw new RuntimeException('The books could not be made. Nothing was changed.');
    }
    company_license_issue($booksId, (new DateTimeImmutable(company_license_today()))->modify('+1 year')->format('Y-m-d'));
    $license = company_license_read($booksId);
    $license['activated_at'] = (new DateTimeImmutable('now', new DateTimeZone('Asia/Kathmandu')))->format('Y-m-d H:i:s');
    $license['activated_by'] = (int) (current_user()['id'] ?? 0);
    company_license_write($booksId, $license);
    if ((string) $client['pan_no'] !== '') {
        update_settings(['company_pan' => (string) $client['pan_no']], $booksId);
    }

    return $booksId;
}

/**
 * The Super Admin's client forms: new_client, create_login and create_books.
 *
 * @return array{0:string, 1:string, 2:int} message kind, message, client id (0 = nothing saved)
 */
function client_records_post(string $action, array $input, int $firmId, int $actorId): array
{
    if (!user_is_super_admin()) {
        return ['error', 'Only the Super Admin can do this.', 0];
    }
    $clientId = 0;
    $password = '';
    $done = [];
    try {
        if (!client_login_is_optional()) {
            throw new RuntimeException('Update the accounting site first, then try again. Nothing was saved.');
        }
        $withLogin = $action === 'create_login' || ($action === 'new_client' && !empty($input['with_login']));
        $withBooks = $action === 'create_books' || ($action === 'new_client' && !empty($input['with_books']));
        db()->beginTransaction();
        if ($action === 'new_client') {
            $values = client_record_input($input, $firmId, $withLogin);
            $clientId = client_record_create($firmId, $values);
            $done[] = $values['name'] . ' added to the Work Portal.';
        } else {
            $check = db()->prepare('SELECT id FROM client_profiles WHERE id = ? AND company_id = ?');
            $check->execute([(int) ($input['client_id'] ?? 0), $firmId]);
            $clientId = (int) $check->fetchColumn();
            if ($clientId <= 0) {
                throw new RuntimeException('Client not found.');
            }
            $values = ['person' => trim((string) ($input['person'] ?? '')), 'email' => trim((string) ($input['email'] ?? ''))];
        }
        if ($withBooks) {
            $booksId = client_books_create($clientId);
            $done[] = 'Accounting books created (code ' . (string) (company_by_id($booksId)['code'] ?? '') . ').';
        }
        if ($withLogin) {
            $password = client_login_create($clientId, $values['person'], $values['email']);
        }
        db()->commit();
    } catch (Throwable $exception) {
        if (db()->inTransaction()) {
            db()->rollBack();
        }

        return ['error', $exception instanceof RuntimeException && !$exception instanceof PDOException ? $exception->getMessage() : 'It could not be saved. Nothing was changed.', 0];
    }
    log_activity('client_profile', $clientId, $action, implode(' ', $done) . ($withLogin ? ' Login created.' : ''), $actorId);
    if ($withLogin) {
        $sent = client_login_email($clientId, $password);
        $done[] = 'Login created for ' . $values['email'] . '. Temporary password: ' . $password . ' (shown only once). '
            . ($sent ? 'It was also emailed to them.' : 'The email could not be sent, so please give it to them yourself.');
    }

    return ['success', implode(' ', $done), $clientId];
}
