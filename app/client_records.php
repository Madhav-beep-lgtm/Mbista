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
            'contact' => trim((string) ($profile['login_name'] ?? '') . ' ' . (string) ($profile['login_email'] ?? '')),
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
