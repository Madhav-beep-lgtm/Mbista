<?php
declare(strict_types=1);

/**
 * Permanent company delete (Super Admin only), and putting a deleted one back.
 *
 * A company with no business data is deleted after typing its code. One that
 * has records needs a forced delete: a reason and a second confirmation too.
 *
 * Both do the same work:
 *  1. Work out exactly which rows go, by following the links between tables.
 *     If any row of ANOTHER company would be touched, nothing is deleted.
 *  2. Write every one of those rows to a safety copy outside the web folder,
 *     and read it back. No copy, no delete.
 *  3. Delete exactly those rows, then check that nothing is left pointing at
 *     them. Any surprise undoes the whole thing.
 *
 * deploy/restore-deleted-company.php puts a company back from its safety copy.
 */

/** Rows every new company gets by itself: not business data. */
function company_delete_setup_tables(): array
{
    return ['settings', 'fiscal_years', 'ledger_groups', 'ledgers', 'asset_class_measurement_models',
        'company_accounting_preferences', 'company_ledger_mappings', 'inventory_ledger_mappings',
        'compliance_types', 'leave_types', 'company_bank_accounts'];
}

/** History tables are kept as they are: the audit trail must survive. */
function company_delete_kept_tables(): array
{
    return ['activity_logs', 'audit_change_history', 'security_events'];
}

/** The firm's own two companies, which the sites look up by code. */
function company_delete_protected_codes(): array
{
    return ['MBAACA', 'AGHPL'];
}

/** Links the database does not know about, on tables that carry no company of their own. */
function company_delete_loose_links(): array
{
    return [
        ['approval_links', 'voucher_id', 'vouchers'],
        ['leave_approval_links', 'leave_request_id', 'leave_requests'],
        ['payroll_run_inputs', 'run_id', 'payroll_runs'],
        ['user_two_factor', 'user_id', 'users'],
    ];
}

/**
 * How the tables hang together.
 *
 * @return array{keys: array, company: array, links: array, engines: array}
 *   keys     table => primary key columns
 *   company  table => true when it has a company_id column
 *   links    list of [child table, column, parent table, true when the child only lets go (SET NULL)]
 *   engines  table => storage engine
 */
function company_delete_schema(): array
{
    static $schema = null;
    if ($schema !== null) {
        return $schema;
    }
    $schema = ['keys' => [], 'company' => [], 'links' => [], 'engines' => []];
    $safe = static fn (string ...$names): bool => preg_match('/^[A-Za-z0-9_]+$/', implode('', $names)) === 1;
    foreach (db()->query("SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE'")->fetchAll(PDO::FETCH_NUM) as [$table, $engine]) {
        if ($safe((string) $table)) {
            $schema['engines'][(string) $table] = strtolower((string) $engine);
            $schema['keys'][(string) $table] = [];
        }
    }
    foreach (db()->query("SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND INDEX_NAME = 'PRIMARY' ORDER BY TABLE_NAME, SEQ_IN_INDEX")->fetchAll(PDO::FETCH_NUM) as [$table, $column]) {
        if (isset($schema['keys'][(string) $table]) && $safe((string) $column)) {
            $schema['keys'][(string) $table][] = (string) $column;
        }
    }
    foreach (db()->query("SELECT TABLE_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME = 'company_id'")->fetchAll(PDO::FETCH_COLUMN) as $table) {
        if (isset($schema['keys'][(string) $table])) {
            $schema['company'][(string) $table] = true;
        }
    }
    $links = db()->query("SELECT k.TABLE_NAME, k.COLUMN_NAME, k.REFERENCED_TABLE_NAME, r.DELETE_RULE
        FROM information_schema.KEY_COLUMN_USAGE k
        JOIN information_schema.REFERENTIAL_CONSTRAINTS r ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME AND r.TABLE_NAME = k.TABLE_NAME
        WHERE k.TABLE_SCHEMA = DATABASE() AND k.REFERENCED_COLUMN_NAME = 'id'")->fetchAll(PDO::FETCH_NUM);
    foreach ($links as [$child, $column, $parent, $rule]) {
        if ($safe((string) $child, (string) $column, (string) $parent)) {
            $schema['links'][] = [(string) $child, (string) $column, (string) $parent, strtoupper((string) $rule) === 'SET NULL'];
        }
    }
    foreach (company_delete_loose_links() as [$child, $column, $parent]) {
        if (isset($schema['keys'][$child], $schema['keys'][$parent])) {
            $schema['links'][] = [$child, $column, $parent, false];
        }
    }

    return $schema;
}

/** Every [table, column] that can point at a company. */
function company_delete_links(): array
{
    $links = [];
    $fk = db()->query("SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME = 'companies' AND REFERENCED_COLUMN_NAME = 'id'")->fetchAll(PDO::FETCH_NUM);
    $named = db()->query("SELECT c.TABLE_NAME, c.COLUMN_NAME FROM information_schema.COLUMNS c JOIN information_schema.TABLES t ON t.TABLE_SCHEMA = c.TABLE_SCHEMA AND t.TABLE_NAME = c.TABLE_NAME AND t.TABLE_TYPE = 'BASE TABLE' WHERE c.TABLE_SCHEMA = DATABASE() AND (c.COLUMN_NAME = 'company_id' OR c.COLUMN_NAME LIKE '%\\_company\\_id')")->fetchAll(PDO::FETCH_NUM);
    foreach (array_merge($fk, $named) as [$table, $column]) {
        $table = (string) $table;
        $column = (string) $column;
        if (!preg_match('/^[A-Za-z0-9_]+$/', $table . $column) || ($table === 'companies' && $column === 'id')) {
            continue;
        }
        $links[$table . '.' . $column] = [$table, $column];
    }
    ksort($links);
    return array_values($links);
}

/** True when a login is not simply the owner sign-in of this one company. */
function company_delete_login_is_shared(int $userId, int $companyId, array $profileIds): bool
{
    $stmt = db()->prepare('SELECT role, company_id FROM users WHERE id = ?');
    $stmt->execute([$userId]);
    $user = $stmt->fetch();
    if (!$user || $user['role'] !== 'customer' || (int) $user['company_id'] !== $companyId) {
        return true;
    }
    $profiles = db()->prepare('SELECT id FROM client_profiles WHERE user_id = ?');
    $profiles->execute([$userId]);

    return array_diff(array_map('intval', $profiles->fetchAll(PDO::FETCH_COLUMN)), $profileIds) !== [];
}

/** True when rows would be deleted with a login, or would refuse to let it go. */
function company_delete_login_has_records(int $userId): bool
{
    foreach (company_delete_schema()['links'] as [$table, $column, $parent, $letsGo]) {
        if ($parent !== 'users' || $letsGo || in_array($table, ['client_profiles', 'password_resets', 'user_remember_tokens'], true)) {
            continue;
        }
        $rows = db()->prepare('SELECT COUNT(*) FROM `' . $table . '` WHERE `' . $column . '` = ?');
        $rows->execute([$userId]);
        if ((int) $rows->fetchColumn() > 0) {
            return true;
        }
    }

    return false;
}

/**
 * What stops this company from being deleted.
 *
 * blockers  every reason; an ordinary delete needs this to be empty
 * hard      the ones a forced delete cannot pass either
 * clients   other clients whose books these are: they stay, without the books
 *
 * @return array{company: ?array, blockers: list<string>, hard: list<string>, clients: array, profiles: list<int>, users: list<int>}
 */
function company_delete_check(int $companyId): array
{
    $result = ['company' => null, 'blockers' => [], 'hard' => [], 'clients' => [], 'profiles' => [], 'users' => []];
    $hard = static function (string $reason) use (&$result): void {
        $result['blockers'][] = $result['hard'][] = $reason;
    };
    $stmt = db()->prepare('SELECT * FROM companies WHERE id = ?');
    $stmt->execute([$companyId]);
    $company = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$company) {
        $hard('Company not found.');
        return $result;
    }
    $result['company'] = $company;

    if (in_array(strtoupper(trim((string) $company['code'])), company_delete_protected_codes(), true)) {
        $hard('It is one of the firm\'s own main companies. The sites cannot work without it.');
    }
    $me = current_user();
    if ((int) ($me['company_id'] ?? 0) === $companyId || (int) ($_SESSION['company_id'] ?? 0) === $companyId || (int) ($_SESSION['selected_company_id'] ?? 0) === $companyId) {
        $hard('You are signed in to this company. Switch to another company first.');
    }

    // Sign-ins: only the company's own owner login(s) may go with it, and only
    // when that login is used for nothing else. Deleting a user cascades to
    // their client records, messages and staff files in EVERY company.
    if (column_exists('client_profiles', 'linked_books_company_id')) {
        $linked = db()->prepare('SELECT id, organization_name FROM client_profiles WHERE linked_books_company_id = ?');
        $linked->execute([$companyId]);
        foreach ($linked->fetchAll() as $profile) {
            $result['clients'][(int) $profile['id']] = (string) $profile['organization_name'];
        }
        if ($result['clients'] !== []) {
            $result['blockers'][] = 'A client is linked to these books.';
        }
    }
    $ownerProfiles = db()->prepare('SELECT id, user_id, company_id, organization_name FROM client_profiles WHERE books_company_id = ?');
    $ownerProfiles->execute([$companyId]);
    foreach ($ownerProfiles->fetchAll() as $profile) {
        if (!empty($profile['company_id']) && (int) $profile['company_id'] !== $companyId) {
            $result['clients'][(int) $profile['id']] = (string) $profile['organization_name'];
            $result['blockers'][] = 'These are the books of the client "' . $profile['organization_name'] . '".';
            continue;
        }
        if (client_profile_linked_record_count((int) $profile['id']) > 0) {
            $result['blockers'][] = 'Its client record has linked work, messages, documents or tickets.';
        }
        $result['profiles'][] = (int) $profile['id'];
        if ((int) $profile['user_id'] > 0) {
            $result['users'][] = (int) $profile['user_id'];
        }
    }
    foreach ($result['profiles'] as $profileId) {
        unset($result['clients'][$profileId]);
    }
    $result['users'] = array_values(array_unique($result['users']));
    foreach ($result['users'] as $userId) {
        if (company_delete_login_is_shared($userId, $companyId, $result['profiles'])) {
            $hard('Its owner login is also used for something else.');
        } elseif (company_delete_login_has_records($userId)) {
            $result['blockers'][] = 'Its owner login has records of its own.';
        }
    }
    $users = db()->prepare('SELECT id FROM users WHERE company_id = ?');
    $users->execute([$companyId]);
    $others = array_diff(array_map('intval', $users->fetchAll(PDO::FETCH_COLUMN)), $result['users']);
    if ($others !== []) {
        $hard(count($others) . ' other login(s) belong to it. Delete those logins, or move them to another company, first.');
    }

    // Business data anywhere else.
    $setup = company_delete_setup_tables();
    $kept = company_delete_kept_tables();
    $found = [];
    foreach (company_delete_links() as [$table, $column]) {
        if (in_array($table, $kept, true) || $table === 'users' && $column === 'company_id') {
            continue;
        }
        if ($table === 'client_profiles' && in_array($column, ['books_company_id', 'linked_books_company_id'], true)) {
            continue;
        }
        if ($column === 'company_id' && in_array($table, $setup, true)) {
            continue;
        }
        $not = $table === 'client_profiles' && $result['profiles'] !== [] ? ' AND id NOT IN (' . implode(',', $result['profiles']) . ')' : '';
        $count = db()->prepare('SELECT COUNT(*) FROM `' . $table . '` WHERE `' . $column . '` = ?' . $not);
        $count->execute([$companyId]);
        $n = (int) $count->fetchColumn();
        if ($n === 0) {
            continue;
        }
        if ($table === 'client_profiles') {
            $hard($n . ' client(s) belong to it. Delete those clients first.');
        } elseif ($table === 'companies') {
            $hard($n . ' other company(ies) are grouped under it. Take them out of the group first.');
        } elseif ($column !== 'company_id') {
            $hard('Another company is linked to it in ' . str_replace('_', ' ', $table) . ' (' . $n . '). Remove that link first.');
        } else {
            $found[] = str_replace('_', ' ', $table) . ' (' . $n . ')';
        }
    }
    if ($found !== []) {
        $result['blockers'][] = 'It has records: ' . implode(', ', $found) . '.';
    }
    if (column_exists('ledgers', 'opening_balance')) {
        $opening = db()->prepare('SELECT COUNT(*) FROM ledgers WHERE company_id = ? AND opening_balance <> 0');
        $opening->execute([$companyId]);
        $n = (int) $opening->fetchColumn();
        if ($n > 0) {
            $result['blockers'][] = $n . ' ledger(s) have opening balances.';
        }
    }
    return $result;
}

/** WHERE conditions that pick rows by primary key, a few hundred at a time: [sql, params, rows]. */
function company_delete_batches(array $keyColumns, array $keys): array
{
    $batches = [];
    foreach (array_chunk($keys, 400) as $chunk) {
        if (count($keyColumns) === 1) {
            $batches[] = ['`' . $keyColumns[0] . '` IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')', array_merge(...array_map('array_values', $chunk)), count($chunk)];
            continue;
        }
        $one = '(' . implode(' AND ', array_map(static fn (string $column): string => '`' . $column . '` = ?', $keyColumns)) . ')';
        $batches[] = ['(' . implode(' OR ', array_fill(0, count($chunk), $one)) . ')', array_merge(...array_map('array_values', $chunk)), count($chunk)];
    }

    return $batches;
}

/**
 * Exactly which rows go with a company.
 *
 * rows      table => [key => primary key values]
 * release   rows that stay but point at one that goes: [table, key values, column, old value]
 * problems  why it cannot be done without touching somebody else's records
 *
 * @return array{rows: array, release: array, problems: list<string>}
 */
function company_delete_plan(int $companyId, array $check): array
{
    $schema = company_delete_schema();
    $kept = array_flip(company_delete_kept_tables());
    $rows = [];
    $release = [];
    $problems = [];
    $queue = [];
    $label = static fn (string $table): string => str_replace('_', ' ', $table);

    // Rows of one table picked by a condition, each with its key and its company.
    $find = static function (string $table, string $where, array $params, string $extra = '') use ($schema): array {
        $key = $schema['keys'][$table];
        if ($key === []) {
            throw new RuntimeException('The table ' . $table . ' has no key, so it cannot be copied safely. Nothing was deleted.');
        }
        $stmt = db()->prepare('SELECT `' . implode('`,`', $key) . '`' . (isset($schema['company'][$table]) ? ', company_id AS _company' : ', NULL AS _company') . $extra . ' FROM `' . $table . '` WHERE ' . $where);
        $stmt->execute($params);
        $found = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $values = array_intersect_key($row, array_flip($key));
            $found[implode('|', array_map('strval', $values))] = [$values, $row['_company'] === null ? null : (int) $row['_company'], $row['_value'] ?? null];
        }

        return $found;
    };
    $take = static function (string $table, array $found) use (&$rows, &$queue, $schema): void {
        foreach ($found as $id => [$values]) {
            if (!isset($rows[$table][$id])) {
                $rows[$table][$id] = $values;
                if ($schema['keys'][$table] === ['id']) {
                    $queue[$table][] = (int) $values['id'];
                }
            }
        }
    };

    // The company itself, everything marked with it, and its own owner sign-in.
    $take('companies', $find('companies', 'id = ?', [$companyId]));
    foreach (array_keys($schema['company']) as $table) {
        if (!isset($kept[$table]) && !in_array($table, ['users', 'client_profiles'], true)) {
            $take($table, $find($table, 'company_id = ?', [$companyId]));
        }
    }
    foreach (['client_profiles' => $check['profiles'], 'users' => $check['users']] as $table => $ids) {
        if ($ids !== []) {
            $take($table, $find($table, 'id IN (' . implode(',', array_map('intval', $ids)) . ')', []));
        }
    }

    // Then whatever cannot exist without one of those rows, and so on down.
    $inside = array_fill_keys($check['profiles'], true);
    while ($queue !== []) {
        $parent = (string) array_key_first($queue);
        $ids = $queue[$parent];
        unset($queue[$parent]);
        foreach ($schema['links'] as [$child, $column, $linkParent, $letsGo]) {
            if ($linkParent !== $parent || $letsGo) {
                continue;
            }
            foreach (array_chunk($ids, 1000) as $chunk) {
                $found = array_diff_key($find($child, '`' . $column . '` IN (' . implode(',', $chunk) . ')', []), $rows[$child] ?? []);
                foreach ($found as $id => [$values, $owner]) {
                    $foreign = ($owner !== null && $owner !== $companyId) || isset($kept[$child])
                        || $child === 'users' || $child === 'companies' || ($child === 'client_profiles' && !isset($inside[(int) $values['id']]));
                    if ($foreign) {
                        $problems[$child . $parent] = 'Other companies\' ' . $label($child) . ' are linked to its ' . $label($parent) . '.';
                        unset($found[$id]);
                    }
                }
                $take($child, $found);
            }
        }
    }

    // A row with no company of its own must belong to this one through every parent.
    foreach ($schema['links'] as [$child, $column, $parent, $letsGo]) {
        if ($letsGo || !isset($rows[$child]) || isset($schema['company'][$child]) || in_array($child, ['users', 'companies'], true) || $parent === 'users') {
            continue;
        }
        foreach (company_delete_batches($schema['keys'][$child], array_values($rows[$child])) as [$where, $params]) {
            $stmt = db()->prepare('SELECT DISTINCT `' . $column . '` FROM `' . $child . '` WHERE `' . $column . '` IS NOT NULL AND ' . $where);
            $stmt->execute($params);
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
                if (isset($rows[$parent][(string) $id])) {
                    continue;
                }
                $owner = isset($schema['company'][$parent]) ? (array_values($find($parent, 'id = ?', [(int) $id]))[0][1] ?? null) : 0;
                if ($owner !== null) {
                    $problems[$child . $parent] = 'Some of its ' . $label($child) . ' also belong to another company\'s ' . $label($parent) . '.';
                }
            }
        }
    }

    // Rows that stay but mention one that goes: the mention is cleared, never the row.
    $mentions = array_filter($schema['links'], static fn (array $link): bool => $link[3]);
    if (column_exists('client_profiles', 'books_company_id') && !in_array(['client_profiles', 'books_company_id', 'companies', true], $mentions, true)) {
        $mentions[] = ['client_profiles', 'books_company_id', 'companies', true];
    }
    foreach ($mentions as [$child, $column, $parent]) {
        $ids = $schema['keys'][$parent] === ['id'] ? array_map('intval', array_column($rows[$parent] ?? [], 'id')) : [];
        foreach (array_chunk($ids, 1000) as $chunk) {
            foreach (array_diff_key($find($child, '`' . $column . '` IN (' . implode(',', $chunk) . ')', [], ', `' . $column . '` AS _value'), $rows[$child] ?? []) as [$values, $owner, $old]) {
                $isClientBooks = $child === 'client_profiles' && in_array($column, ['books_company_id', 'linked_books_company_id'], true);
                if (!$isClientBooks && !isset($kept[$child])) {
                    // Belongs to somebody else? Follow its own parents to find out.
                    $foreign = $owner !== null && $owner !== $companyId;
                    foreach ($owner === null ? $schema['links'] : [] as [$rowTable, $rowColumn, $rowParent, $rowLetsGo]) {
                        if ($rowTable === $child && !$rowLetsGo && $rowParent !== 'users') {
                            $stmt = db()->prepare('SELECT COUNT(`' . $rowColumn . '`) FROM `' . $child . '` WHERE ' . company_delete_batches($schema['keys'][$child], [$values])[0][0]);
                            $stmt->execute(array_values($values));
                            $foreign = $foreign || (int) $stmt->fetchColumn() > 0;
                        }
                    }
                    if ($foreign) {
                        $problems[$child . $parent] = 'Other companies\' ' . $label($child) . ' mention its ' . $label($parent) . '.';
                    }
                }
                $release[] = [$child, $values, $column, $old];
            }
        }
    }
    foreach (array_keys($rows + array_flip(array_column($release, 0))) as $table) {
        if (($schema['engines'][$table] ?? '') !== 'innodb') {
            $problems['engine' . $table] = 'The table ' . $table . ' cannot be undone if something goes wrong.';
        }
    }
    ksort($rows);

    return ['rows' => $rows, 'release' => $release, 'problems' => array_values($problems)];
}

/** Folder for safety copies, outside the web folder (next to the database backups). */
function company_delete_backup_dir(): string
{
    $status = backup_status_read();
    $dir = dirname((string) $status['path']);
    if (!is_dir($dir)) {
        $dir = dirname(__DIR__) . '/storage/backups';
    }
    return $dir . '/deleted-companies';
}

/** One line of a safety copy. Text that is not valid UTF-8 is kept byte for byte. */
function company_copy_line(array $data): string
{
    if (isset($data['r'])) {
        foreach ($data['r'] as $column => $value) {
            if (is_string($value) && preg_match('//u', $value) !== 1) {
                $data['r'][$column] = ['b64' => base64_encode($value)];
            }
        }
    }

    return json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION) . "\n";
}

/**
 * Read a safety copy, a line at a time, and check it is whole.
 *
 * @return array{head: array, rows: int}
 */
function company_copy_read(string $file, ?callable $each = null): array
{
    $handle = @fopen($file, 'rb');
    if (!$handle) {
        throw new RuntimeException('The safety copy could not be read.');
    }
    try {
        $hash = hash_init('sha256');
        $head = null;
        $end = null;
        $rows = 0;
        while (($line = fgets($handle)) !== false) {
            $data = json_decode($line, true);
            if (!is_array($data)) {
                break; // Cut off or damaged: refused below.
            }
            if (isset($data['end'])) {
                $end = $data;
                break;
            }
            hash_update($hash, $line);
            if ($head === null) {
                $head = $data;
                continue;
            }
            if (isset($data['r'])) {
                $rows++;
                foreach ($data['r'] as $column => $value) {
                    if (is_array($value)) {
                        $data['r'][$column] = base64_decode((string) $value['b64'], true);
                    }
                }
            }
            if ($each !== null) {
                $each($data);
            }
        }
    } finally {
        fclose($handle);
    }
    if (($head['format'] ?? 0) !== 2 || $end === null || (int) $end['rows'] !== $rows || !hash_equals((string) $end['sha256'], hash_final($hash))) {
        throw new RuntimeException('The safety copy is not complete.');
    }

    return ['head' => $head, 'rows' => $rows];
}

/** Write every row of the plan to a new safety copy, locking each as it is read. Returns the file. */
function company_copy_write(array $company, array $plan, int $actorId, string $reason): string
{
    $dir = company_delete_backup_dir();
    if (!is_dir($dir)) {
        @mkdir($dir, 0700, true);
    }
    $file = $dir . '/' . preg_replace('/[^A-Za-z0-9_-]/', '_', (string) $company['code']) . '-' . $company['id'] . '-' . date('Y-m-d-His') . '-' . bin2hex(random_bytes(3)) . '.jsonl';
    $handle = @fopen($file, 'xb');
    if (!$handle) {
        throw new RuntimeException('Could not save a safety copy, so nothing was deleted.');
    }
    try {
        @chmod($file, 0600);
        $hash = hash_init('sha256');
        $put = static function (string $line) use ($handle): void {
            if (@fwrite($handle, $line) !== strlen($line)) {
                throw new RuntimeException('Could not save a safety copy, so nothing was deleted.');
            }
        };
        $line = company_copy_line(['format' => 2, 'deleted_at' => date('c'), 'deleted_by' => $actorId, 'reason' => $reason,
            'company' => ['id' => (int) $company['id'], 'code' => (string) $company['code'], 'name' => (string) $company['name']],
            'tables' => array_map('count', $plan['rows'])]);
        hash_update($hash, $line);
        $put($line);
        $total = 0;
        $keys = company_delete_schema()['keys'];
        foreach ($plan['rows'] as $table => $rows) {
            foreach (company_delete_batches($keys[$table], array_values($rows)) as [$where, $params, $expected]) {
                $stmt = db()->prepare('SELECT * FROM `' . $table . '` WHERE ' . $where . ' FOR UPDATE');
                $stmt->execute($params);
                $got = 0;
                while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                    $line = company_copy_line(['t' => $table, 'r' => $row]);
                    hash_update($hash, $line);
                    $put($line);
                    $got++;
                }
                if ($got !== $expected) {
                    throw new RuntimeException('Somebody is working in this company right now. Nothing was deleted. Try again in a minute.');
                }
                $total += $got;
            }
        }
        foreach ($plan['release'] as [$table, $key, $column, $old]) {
            $line = company_copy_line(['n' => $table, 'k' => $key, 'c' => $column, 'v' => $old]);
            hash_update($hash, $line);
            $put($line);
        }
        $put(json_encode(['end' => true, 'rows' => $total, 'sha256' => hash_final($hash)]) . "\n");
        if (!fflush($handle)) {
            throw new RuntimeException('Could not save a safety copy, so nothing was deleted.');
        }
        fclose($handle);
        company_copy_read($file);
    } catch (Throwable $e) {
        if (is_resource($handle)) {
            fclose($handle);
        }
        @unlink($file);
        throw $e;
    }

    return $file;
}

/**
 * Delete a company for good. The typed code must match. A company that holds
 * records also needs $force and a reason. Returns the message to show; throws
 * RuntimeException when nothing was deleted.
 */
function company_delete_permanently(int $companyId, string $typedCode, int $actorId, bool $force = false, string $reason = ''): string
{
    if (!user_is_super_admin()) {
        throw new RuntimeException('Super admin required.');
    }
    $reason = mb_substr(trim($reason), 0, 500);
    @set_time_limit(600);
    ignore_user_abort(true);
    $file = '';
    $pdo = db();
    $pdo->beginTransaction();
    try {
        // Lock the company first: nobody can add records to it while it is
        // being checked, copied and deleted.
        $pdo->prepare('SELECT id FROM companies WHERE id = ? FOR UPDATE')->execute([$companyId]);
        $check = company_delete_check($companyId);
        $company = $check['company'];
        if (!$company) {
            throw new RuntimeException('Company not found.');
        }
        if (strcasecmp(trim($typedCode), trim((string) $company['code'])) !== 0) {
            throw new RuntimeException('The company code you typed does not match. Nothing was deleted.');
        }
        if ($check['hard'] !== [] || (!$force && $check['blockers'] !== [])) {
            throw new RuntimeException('This company cannot be deleted. Nothing was deleted.');
        }
        if ($force && $reason === '') {
            throw new RuntimeException('Write why the company is being deleted. Nothing was deleted.');
        }
        $plan = company_delete_plan($companyId, $check);
        if ($plan['problems'] !== []) {
            throw new RuntimeException('Nothing was deleted. ' . implode(' ', $plan['problems']));
        }

        $file = company_copy_write($company, $plan, $actorId, $reason);

        // Exactly the planned rows go, nothing by a side effect, so the
        // database's own cascades are off here and checked by hand below.
        $schema = company_delete_schema();
        $pdo->exec('SET SESSION FOREIGN_KEY_CHECKS = 0');
        foreach ($plan['release'] as [$table, $key, $column]) {
            $pdo->prepare('UPDATE `' . $table . '` SET `' . $column . '` = NULL WHERE ' . company_delete_batches($schema['keys'][$table], [$key])[0][0])->execute(array_values($key));
        }
        $total = 0;
        foreach ($plan['rows'] as $table => $rows) {
            foreach (company_delete_batches($schema['keys'][$table], array_values($rows)) as [$where, $params, $expected]) {
                $stmt = $pdo->prepare('DELETE FROM `' . $table . '` WHERE ' . $where);
                $stmt->execute($params);
                if ($stmt->rowCount() !== $expected) {
                    throw new RuntimeException('Somebody is working in this company right now. Nothing was deleted. Try again in a minute.');
                }
                $total += $expected;
            }
        }
        // Nothing may be left behind, not even something saved a moment ago.
        foreach ($schema['links'] as [$child, $column, $parent]) {
            foreach (array_chunk(array_map('intval', array_column($plan['rows'][$parent] ?? [], 'id')), 1000) as $chunk) {
                if ($pdo->query('SELECT 1 FROM `' . $child . '` WHERE `' . $column . '` IN (' . implode(',', $chunk) . ') LIMIT 1 LOCK IN SHARE MODE')->fetchColumn()) {
                    throw new RuntimeException('Some ' . str_replace('_', ' ', $child) . ' still belong to this company. Nothing was deleted. Try again in a minute.');
                }
            }
        }
        foreach (company_delete_links() as [$table, $column]) {
            if (in_array($table, company_delete_kept_tables(), true)) {
                continue;
            }
            if ($pdo->query('SELECT 1 FROM `' . $table . '` WHERE `' . $column . '` = ' . $companyId . ' LIMIT 1 LOCK IN SHARE MODE')->fetchColumn()) {
                throw new RuntimeException('Some ' . str_replace('_', ' ', $table) . ' still belong to this company. Nothing was deleted. Try again in a minute.');
            }
        }
        $pdo->exec('SET SESSION FOREIGN_KEY_CHECKS = 1');
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $pdo->exec('SET SESSION FOREIGN_KEY_CHECKS = 1');
        if ($file !== '' && is_file($file)) {
            @unlink($file);
        }
        if ($e instanceof RuntimeException && !$e instanceof PDOException) {
            throw $e;
        }
        error_log('company_delete ' . $companyId . ': ' . $e->getMessage());
        throw new RuntimeException('The company could not be deleted, so nothing was changed.');
    }
    log_activity('company', $companyId, 'deleted', 'Company ' . $company['name'] . ' (' . $company['code'] . ') permanently deleted, ' . $total . ' records.'
        . ($reason !== '' ? ' Reason: ' . rtrim($reason, '.') . '.' : '') . ' Safety copy: ' . basename($file), $actorId);
    return 'Company "' . $company['name'] . '" was deleted. A safety copy was saved: ' . basename($file);
}

/**
 * Put a deleted company back from its safety copy, exactly as it was.
 * With $apply false everything is tried and then undone.
 *
 * @return array{company: array, rows: int, notes: list<string>}
 */
function company_delete_restore(string $file, bool $apply): array
{
    $info = company_copy_read($file);
    $company = $info['head']['company'];
    $schema = company_delete_schema();
    $pdo = db();
    $notes = [];
    $columns = [];
    $read = $pdo->query('SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()')->fetchAll(PDO::FETCH_NUM);
    foreach ($read as [$table, $column]) {
        $columns[(string) $table][(string) $column] = true;
    }
    $pdo->beginTransaction();
    try {
        $taken = $pdo->prepare('SELECT COUNT(*) FROM companies WHERE id = ? OR code = ?');
        $taken->execute([(int) $company['id'], (string) $company['code']]);
        if ((int) $taken->fetchColumn() > 0) {
            throw new RuntimeException('A company with this number or code is already there. Nothing was put back.');
        }
        $pdo->exec('SET SESSION FOREIGN_KEY_CHECKS = 0');
        $mode = (string) $pdo->query('SELECT @@SESSION.sql_mode')->fetchColumn();
        $pdo->exec("SET SESSION sql_mode = 'STRICT_TRANS_TABLES,NO_AUTO_VALUE_ON_ZERO'"); // Old zero dates go back as they were.
        $back = [];
        $inserts = [];
        company_copy_read($file, static function (array $line) use ($pdo, $schema, $columns, &$notes, &$back, &$inserts): void {
            $table = (string) ($line['t'] ?? $line['n'] ?? '');
            if (!isset($columns[$table])) {
                throw new RuntimeException('The table ' . $table . ' is no longer there. Nothing was put back.');
            }
            if (isset($line['n'])) {
                $where = company_delete_batches(array_keys($line['k']), [$line['k']])[0][0];
                $pdo->prepare('UPDATE `' . $table . '` SET `' . $line['c'] . '` = ? WHERE `' . $line['c'] . '` IS NULL AND ' . $where)->execute(array_merge([$line['v']], array_values($line['k'])));
                return;
            }
            foreach (array_diff_key($line['r'], $columns[$table]) as $column => $value) {
                $notes[$table . '.' . $column] = $table . '.' . $column . ' is no longer used and was left out.';
            }
            $row = array_intersect_key($line['r'], $columns[$table]);
            $inserts[$table] ??= $pdo->prepare('INSERT INTO `' . $table . '` (`' . implode('`,`', array_keys($row)) . '`) VALUES (' . implode(',', array_fill(0, count($row), '?')) . ')');
            $inserts[$table]->execute(array_values($row));
            $back[$table][] = array_intersect_key($row, array_flip($schema['keys'][$table]));
        });
        // Everything put back must point at something that is still there.
        foreach ($schema['links'] as [$child, $column, $parent, $letsGo]) {
            $gone = [];
            foreach (company_delete_batches($schema['keys'][$child], $back[$child] ?? []) as [$where, $params]) {
                $stmt = $pdo->prepare('SELECT `' . $column . '` AS v, COUNT(*) AS n FROM `' . $child . '` WHERE `' . $column . '` IS NOT NULL AND ' . $where . ' GROUP BY `' . $column . '`');
                $stmt->execute($params);
                foreach ($stmt->fetchAll(PDO::FETCH_KEY_PAIR) as $id => $count) {
                    $exists = $pdo->prepare('SELECT 1 FROM `' . $parent . '` WHERE id = ?');
                    $exists->execute([$id]);
                    if ($exists->fetchColumn()) {
                        continue;
                    }
                    if (!$letsGo) {
                        throw new RuntimeException('Some ' . str_replace('_', ' ', $child) . ' belong to ' . str_replace('_', ' ', $parent) . ' that no longer exist. Nothing was put back.');
                    }
                    $pdo->prepare('UPDATE `' . $child . '` SET `' . $column . '` = NULL WHERE `' . $column . '` = ? AND ' . $where)->execute(array_merge([$id], $params));
                    $gone[] = (int) $count;
                }
            }
            if ($gone !== []) {
                $notes[] = array_sum($gone) . ' ' . str_replace('_', ' ', $child) . ' lost their ' . str_replace('_', ' ', $column) . ': it was deleted in the meantime.';
            }
        }
        $pdo->exec('SET SESSION FOREIGN_KEY_CHECKS = 1');
        $pdo->exec('SET SESSION sql_mode = ' . $pdo->quote($mode));
        $apply ? $pdo->commit() : $pdo->rollBack();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $pdo->exec('SET SESSION FOREIGN_KEY_CHECKS = 1');
        throw $e;
    }
    if ($apply) {
        log_activity('company', (int) $company['id'], 'restored', 'Company ' . $company['name'] . ' (' . $company['code'] . ') put back from ' . basename($file) . '.', null);
    }

    return ['company' => $company, 'rows' => $info['rows'], 'notes' => array_values($notes)];
}
