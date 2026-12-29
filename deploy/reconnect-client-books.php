<?php
declare(strict_types=1);

/**
 * Connect client books that have no client record to the firm (MBAACA) again.
 * The old client record, its sign-in and its staff access are taken from the
 * newest database backup that still has them. Vouchers, ledgers and every
 * other accounting row are only counted, never changed.
 *
 *   php deploy/reconnect-client-books.php CLB0017 CLB0019            show what would happen
 *   php deploy/reconnect-client-books.php CLB0017 CLB0019 --apply    do it
 *   add --dir=FOLDER to read the backups from another folder
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$home = (string) getenv('HOME');
require_once $home !== '' && is_file($home . '/app/work_connection.php') ? $home . '/app/bootstrap.php' : __DIR__ . '/../app/bootstrap.php';

$apply = in_array('--apply', $argv, true);
$codes = array_values(array_filter(array_slice($argv, 1), static fn (string $a): bool => !str_starts_with($a, '--')));
$dir = $home . '/db-backups';
foreach ($argv as $arg) {
    if (str_starts_with($arg, '--dir=')) {
        $dir = substr($arg, 6);
    }
}
$stop = static function (string $why): never {
    fwrite(STDERR, "STOPPED, nothing was changed: {$why}\n");
    exit(1);
};
if ($codes === []) {
    $stop('give the company codes, for example CLB0017 CLB0019');
}

$pdo = db();
if (!$apply) {
    $pdo->exec('SET SESSION TRANSACTION READ ONLY');
}
$one = static function (string $sql, array $params = []) use ($pdo): ?array {
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
};
$firm = $one("SELECT id, name FROM companies WHERE code = 'MBAACA'") ?? $stop('the firm company MBAACA was not found');

/** The rows on one line of a mysqldump INSERT: "(1,'a',NULL),(2,...);". */
function dump_line_rows(string $line): array
{
    $rows = [];
    $at = 0;
    $end = strlen($line);
    while (($at = strpos($line, '(', $at)) !== false) {
        $at++;
        $row = [];
        while (true) {
            if (substr_compare($line, '_binary ', $at, 8) === 0) {
                $at += 8;
            }
            if (($line[$at] ?? '') === "'") {
                $at++;
                $text = '';
                while (true) {
                    $run = strcspn($line, "\\'", $at);
                    $text .= substr($line, $at, $run);
                    $at += $run;
                    if ($at >= $end) {
                        throw new RuntimeException('A row in the backup is cut off.');
                    }
                    if ($line[$at] === '\\') {
                        $text .= strtr($line[$at + 1], ['n' => "\n", 'r' => "\r", 't' => "\t", '0' => "\0", 'Z' => "\x1a", 'b' => "\x08"]);
                        $at += 2;
                    } elseif (($line[$at + 1] ?? '') === "'") {
                        $text .= "'";
                        $at += 2;
                    } else {
                        $at++;
                        break;
                    }
                }
                $row[] = $text;
            } else {
                $run = strcspn($line, ',)', $at);
                $value = substr($line, $at, $run);
                $row[] = $value === 'NULL' ? null : $value;
                $at += $run;
            }
            if (($line[$at] ?? '') === ',') {
                $at++;
                continue;
            }
            if (($line[$at] ?? '') !== ')') {
                throw new RuntimeException('A row in the backup could not be read.');
            }
            $at++;
            break;
        }
        $rows[] = $row;
    }

    return $rows;
}

/** Hand every row of the wanted tables to $each(table, row by column name). */
function dump_read(string $file, array $tables, callable $each): void
{
    $handle = gzopen($file, 'rb'); // reads plain files too
    if (!$handle) {
        throw new RuntimeException('Could not open ' . basename($file));
    }
    $columns = [];
    $making = $filling = '';
    while (($line = gzgets($handle)) !== false) {
        $line = rtrim($line, "\r\n");
        if ($filling === '' && preg_match('/^CREATE TABLE `([^`]+)`/', $line, $m)) {
            $making = $m[1];
            $columns[$making] = [];
            continue;
        }
        if ($making !== '') {
            if (preg_match('/^\s+`([^`]+)` /', $line, $m)) {
                $columns[$making][] = $m[1];
            } elseif (str_starts_with($line, ')')) {
                $making = '';
            }
            continue;
        }
        if ($filling === '') {
            if (!preg_match('/^INSERT INTO `([^`]+)`(?: \(([^)]*)\))? VALUES ?/', $line, $m) || !in_array($m[1], $tables, true)) {
                continue;
            }
            $filling = $m[1];
            if (($m[2] ?? '') !== '') {
                $columns[$filling] = preg_split('/[`,\s]+/', $m[2], -1, PREG_SPLIT_NO_EMPTY);
            }
            $line = substr($line, strlen($m[0]));
        }
        foreach (dump_line_rows($line) as $row) {
            if (count($row) !== count($columns[$filling] ?? [])) {
                throw new RuntimeException('The backup and its table list do not match (' . $filling . ').');
            }
            $each($filling, array_combine($columns[$filling], $row));
        }
        if (str_ends_with($line, ';')) {
            $filling = '';
        }
    }
    gzclose($handle);
}

$plain = static fn (string $name): string => preg_replace('/[^a-z0-9]+/', '', strtolower(statement_company_name($name))) ?? '';
$columnsOf = static fn (string $table): array => array_column($pdo->query("SHOW COLUMNS FROM `{$table}`")->fetchAll(PDO::FETCH_ASSOC), 'Field');
$booksSql = client_books_company_sql();

// 1. What is there now.
$jobs = [];
foreach ($codes as $code) {
    $books = $one('SELECT id, name, code, is_active FROM companies WHERE code = ?', [$code]) ?? $stop("there is no company with the code {$code}");
    $id = (int) $books['id'];
    $job = ['books' => $books, 'vouchers' => (int) $one('SELECT COUNT(*) n FROM vouchers WHERE company_id = ?', [$id])['n'],
        'last' => $one('SELECT MAX(voucher_date) d FROM vouchers WHERE company_id = ?', [$id])['d'],
        'live' => $one("SELECT * FROM client_profiles WHERE {$booksSql} = ? ORDER BY (company_id IS NULL) ASC, id ASC LIMIT 1", [$id]),
        'number' => preg_match('/^CLB0*(\d+)$/', $code, $m) ? (int) $m[1] : 0, 'old' => null, 'file' => ''];
    if (!$job['live'] && $job['number'] > 0) {
        // Still there, only the link to its books was lost.
        $same = $one("SELECT * FROM client_profiles WHERE id = ? AND {$booksSql} IS NULL", [$job['number']]);
        $job['live'] = $same && $plain((string) $same['organization_name']) === $plain((string) $books['name']) ? $same : null;
    }
    $jobs[$code] = $job;
}

// 2. The newest backup that still has each missing record.
$missing = array_filter($jobs, static fn (array $j): bool => !$j['live']);
$found = [];
$looked = 0;
if ($missing !== []) {
    $files = array_filter(array_merge(glob($dir . '/*.sql') ?: [], glob($dir . '/*.sql.gz') ?: []), 'is_file');
    usort($files, static fn (string $a, string $b): int => filemtime($b) <=> filemtime($a));
    foreach (array_slice($files, 0, 40) as $file) {
        $looked++;
        try {
            dump_read($file, ['client_profiles'], static function (string $table, array $row) use (&$jobs, $missing, $file): void {
                foreach ($missing as $code => $job) {
                    $isIts = (int) ($row['books_company_id'] ?? 0) === (int) $job['books']['id'] || (int) ($row['linked_books_company_id'] ?? 0) === (int) $job['books']['id'];
                    $current = $jobs[$code]['file'] === $file ? $jobs[$code]['old'] : null;
                    // The firm's own row for the client wins over the owner's row.
                    if ($isIts && ($jobs[$code]['file'] === '' || ($current && $current['company_id'] === null && $row['company_id'] !== null))) {
                        $jobs[$code]['old'] = $row;
                        $jobs[$code]['file'] = $file;
                    }
                }
            });
        } catch (RuntimeException $e) {
            echo 'note: ' . basename($file) . ' skipped, ' . $e->getMessage() . "\n";
        }
        if (array_filter(array_intersect_key($jobs, $missing), static fn (array $j): bool => $j['file'] === '') === []) {
            break;
        }
    }
    // The sign-in, the staff access, and the voucher numbers of that day.
    $others = array_values(array_diff(array_column($pdo->query("SELECT DISTINCT TABLE_NAME t FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME = 'client_profiles' AND COLUMN_NAME = 'client_id'")->fetchAll(PDO::FETCH_ASSOC), 't'), ['staff_client_accounting_access', 'client_service_provider_entities']));
    foreach (array_unique(array_filter(array_column($jobs, 'file'))) as $file) {
        dump_read($file, array_merge(['users', 'staff_client_accounting_access', 'vouchers'], $others), static function (string $table, array $row) use (&$jobs, &$found, $file): void {
            foreach ($jobs as $code => $job) {
                if ($job['file'] !== $file) {
                    continue;
                }
                if ($table === 'users') {
                    if ((int) $row['id'] === (int) $job['old']['user_id']) {
                        $found[$code]['user'] = $row;
                    }
                } elseif ($table === 'vouchers') {
                    if ((int) $row['company_id'] === (int) $job['books']['id']) {
                        $found[$code]['vouchers'][(int) $row['id']] = (string) $row['voucher_no'];
                    }
                } elseif ((int) ($row['client_id'] ?? 0) === (int) $job['old']['id']) {
                    if ($table === 'staff_client_accounting_access') {
                        $found[$code]['staff'][] = $row;
                    } else {
                        $found[$code]['other'][$table] = ($found[$code]['other'][$table] ?? 0) + 1;
                    }
                }
            }
        });
    }
}

// 3. Say what was found, and do it when asked.
$insert = static function (string $table, array $row) use ($pdo, $columnsOf): int {
    $row = array_intersect_key($row, array_flip($columnsOf($table)));
    $pdo->prepare("INSERT INTO `{$table}` (`" . implode('`,`', array_keys($row)) . '`) VALUES (' . implode(',', array_fill(0, count($row), '?')) . ')')->execute(array_values($row));

    return (int) ($row['id'] ?? 0) ?: (int) $pdo->lastInsertId();
};
$exists = static fn (string $table, $id): bool => (int) $id > 0 && $one("SELECT id FROM `{$table}` WHERE id = ?", [(int) $id]) !== null;

$todo = 0;
if ($apply) {
    $pdo->beginTransaction();
}
try {
    foreach ($jobs as $code => $job) {
        $booksId = (int) $job['books']['id'];
        echo "\n== {$job['books']['name']} ({$code})\n";
        echo 'Books now:      ' . $job['vouchers'] . ' vouchers' . ($job['last'] ? ', last dated ' . app_date((string) $job['last']) : '') . "\n";
        if ($job['live']) {
            $live = $job['live'];
            if ((int) $live['company_id'] === (int) $firm['id'] && (int) $live['is_active'] === 1 && client_profile_books_company_id($live) === $booksId) {
                echo "Client record:  already connected to {$firm['name']}. Nothing to do.\n";
                continue;
            }
            $todo++;
            echo "Client record:  found (no {$live['id']}), " . ($apply ? 'connected' : 'will be connected') . " to {$firm['name']}.\n";
            if ($apply) {
                $pdo->prepare('UPDATE client_profiles SET company_id = ?, is_active = 1, client_status = \'active\'' . (client_profile_books_company_id($live) === $booksId ? '' : ', books_company_id = ' . $booksId) . ' WHERE id = ?')->execute([(int) $firm['id'], (int) $live['id']]);
                log_activity('client_profile', (int) $live['id'], 'reconnected', "Books {$code} connected to {$firm['name']} again.", null);
            }
            continue;
        }
        if (!$job['old']) {
            echo "Client record:  NOT FOUND in any backup in {$dir} ({$looked} looked at). Skipped.\n";
            continue;
        }
        $old = $job['old'];
        $user = $found[$code]['user'] ?? throw new RuntimeException("The backup has the client record of {$code} but not its sign-in.");
        $then = $found[$code]['vouchers'] ?? [];
        $gone = 0;
        foreach (array_chunk(array_keys($then), 500) as $ids) {
            $gone += count($ids) - (int) $one('SELECT COUNT(*) n FROM vouchers WHERE id IN (' . implode(',', $ids) . ')')['n'];
        }
        echo 'Backup used:    ' . basename($job['file']) . "\n";
        echo 'Vouchers then:  ' . count($then) . '. Of these, not there now: ' . $gone . "\n";

        // The sign-in: the same one if it still exists, otherwise from the backup.
        $liveUser = $one('SELECT id, role, email FROM users WHERE email = ?', [$user['email']]);
        if ($liveUser && ($liveUser['role'] !== 'customer' || $one('SELECT id FROM client_profiles WHERE user_id = ?', [$liveUser['id']]))) {
            throw new RuntimeException("The sign-in {$user['email']} of {$code} is used for something else now.");
        }
        $staff = array_filter($found[$code]['staff'] ?? [], static fn (array $s): bool => $exists('users', $s['staff_user_id']));
        $todo++;
        echo 'Client record:  ' . ($apply ? 'put back' : 'will be put back') . " and connected to {$firm['name']}\n";
        echo 'Sign-in:        ' . $user['email'] . ($liveUser ? ' (still there)' : ' (put back with its old password)') . "\n";
        echo 'Staff access:   ' . count($staff) . " staff\n";
        if (!empty($found[$code]['other'])) {
            echo 'Also in backup, NOT put back by this: ' . implode(', ', array_map(static fn (string $t, int $n): string => $n . ' ' . str_replace('_', ' ', $t), array_keys($found[$code]['other']), $found[$code]['other'])) . "\n";
        }
        if (!$apply) {
            continue;
        }
        if ($liveUser) {
            $userId = (int) $liveUser['id'];
        } else {
            if ($exists('users', $user['id'])) {
                unset($user['id']);
            }
            $user['company_id'] = $exists('companies', $user['company_id'] ?? 0) ? $user['company_id'] : null;
            $userId = $insert('users', $user);
        }
        $oldId = (int) $old['id'];
        if ($exists('client_profiles', $oldId)) {
            unset($old['id']);
        }
        foreach (['assigned_staff_user_id' => 'users', 'assigned_team_id' => 'teams'] as $column => $table) {
            $old[$column] = $exists($table, $old[$column] ?? 0) ? $old[$column] : null;
        }
        if (!empty($old['client_code']) && $one('SELECT id FROM client_profiles WHERE client_code = ?', [$old['client_code']])) {
            $old['client_code'] = null;
        }
        foreach (['linked_books_company_id', 'linked_books_at', 'linked_books_by'] as $column) {
            $old[$column] = null;
        }
        $clientId = $insert('client_profiles', ['user_id' => $userId, 'company_id' => (int) $firm['id'], 'books_company_id' => $booksId, 'is_active' => 1, 'client_status' => 'active'] + $old);
        foreach ($staff as $access) {
            unset($access['id']);
            $access['client_id'] = $clientId;
            $access['granted_by'] = $exists('users', $access['granted_by'] ?? 0) ? $access['granted_by'] : null;
            $access['company_id'] = $exists('companies', $access['company_id'] ?? 0) ? $access['company_id'] : null;
            $insert('staff_client_accounting_access', $access);
        }
        log_activity('client_profile', $clientId, 'reconnected', "Client record of {$code} put back from " . basename($job['file']) . " and connected to {$firm['name']}. Old number {$oldId}.", null);
    }
    if ($apply) {
        $pdo->commit();
    }
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    $stop($e->getMessage());
}

echo "\n== Deleted or suspended lately\n";
$logs = $pdo->query("SELECT a.created_at, a.entity_type, a.entity_id, a.action, COALESCE(u.name, '-') who FROM activity_logs a LEFT JOIN users u ON u.id = a.actor_id
    WHERE a.entity_type IN ('user', 'client_profile', 'company') AND (a.action LIKE '%delete%' OR a.action LIKE '%suspend%') ORDER BY a.id DESC LIMIT 12")->fetchAll(PDO::FETCH_NUM);
echo $logs === [] ? "none\n" : implode("\n", array_map(static fn (array $l): string => implode(' | ', $l), $logs)) . "\n";
echo "\n" . ($todo === 0 ? 'NOTHING TO DO.' : ($apply ? "DONE. {$todo} connected." : "ONLY SHOWN, nothing was changed. {$todo} ready to connect.")) . "\n";
