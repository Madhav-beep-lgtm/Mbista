<?php
declare(strict_types=1);
/**
 * Put a deleted company back from its safety copy.
 *
 *   php deploy/restore-deleted-company.php                 list the safety copies
 *   php deploy/restore-deleted-company.php FILE            try it, change nothing
 *   php deploy/restore-deleted-company.php FILE --apply    put the company back
 */
if (PHP_SAPI !== 'cli') { exit(1); }
$home = (string) getenv('HOME');
$bootstrap = $home !== '' && is_file($home . '/app/company_delete.php') ? $home . '/app/bootstrap.php' : __DIR__ . '/../app/bootstrap.php';
require_once $bootstrap;

$apply = in_array('--apply', $argv, true);
$names = array_values(array_filter(array_slice($argv, 1), static fn (string $arg): bool => !str_starts_with($arg, '--')));
$dir = company_delete_backup_dir();
if ($names === []) {
    $files = glob($dir . '/*.jsonl') ?: [];
    echo $files === [] ? "No safety copies in {$dir}\n" : implode("\n", array_map('basename', $files)) . "\n";
    exit(0);
}
$file = is_file($names[0]) ? $names[0] : $dir . '/' . basename($names[0]);
try {
    $result = company_delete_restore($file, $apply);
} catch (Throwable $e) {
    fwrite(STDERR, 'STOPPED: ' . $e->getMessage() . "\n");
    exit(1);
}
foreach ($result['notes'] as $note) { echo 'note: ' . $note . "\n"; }
echo ($apply ? 'Put back: ' : 'Ready to put back (nothing changed yet, add --apply): ')
    . $result['company']['name'] . ' (' . $result['company']['code'] . '), ' . $result['rows'] . " records.\n";
