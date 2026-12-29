<?php
declare(strict_types=1);

/**
 * The looks people choose: every look has all its parts, a choice is saved for
 * one person only, and an unknown choice changes nothing.
 * Usage: php database/test_themes.php
 */
require __DIR__ . '/../app/bootstrap.php';
if (!str_starts_with((string) DB_HOST, '127.0.0.1') && !str_starts_with((string) DB_HOST, 'localhost')) {
    echo "Local database only.\n";
    exit(1);
}

$passed = 0;
$failed = 0;
function check(bool $ok, string $what): void
{
    global $passed, $failed;
    $ok ? $passed++ : $failed++;
    echo ($ok ? 'ok   ' : 'FAIL ') . $what . "\n";
}

$css = (string) file_get_contents(__DIR__ . '/../public_html/assets/css/themes.css');
$source = (string) file_get_contents(__DIR__ . '/../app/helpers.php');
$block = substr($source, (int) strpos($source, 'function icon('), (int) strpos($source, 'function app_name(') - (int) strpos($source, 'function icon('));
preg_match_all("/^        '([a-z0-9-]+)' => \[/m", $block, $names);
foreach (APP_THEMES as $key => $look) {
    if ($key === 'classic') {
        check(!str_contains($css, 'data-theme="classic"'), 'Classic blue has no rules of its own');
        continue;
    }
    check(str_contains($css, 'html[data-theme="' . $key . '"] {'), $look['label'] . ' has its colours');
    preg_match('~data-theme="' . $key . '"\] \{\s*--font-sans: "([^"]+)"~', $css, $font);
    preg_match('~font-family: "' . preg_quote($font[1] ?? '?', '~') . '"; src: url\("\.\./([^"]+)"~', $css, $file);
    check(isset($file[1]) && is_file(__DIR__ . '/../public_html/assets/' . $file[1]), $look['label'] . ' has its font file');
    $icons = require __DIR__ . '/../app/icon_sets/' . $look['icons'] . '.php';
    check(array_diff($names[1], array_keys($icons), ['paths']) === [], $look['label'] . ' draws every icon');
}

themes_ensure_schema();
$db = db();
$db->beginTransaction();
$ids = $db->query("SELECT id FROM users WHERE status = 'active' ORDER BY id LIMIT 2")->fetchAll(PDO::FETCH_COLUMN);
if (count($ids) === 2) {
    [$one, $two] = array_map('intval', $ids);
    $db->exec('UPDATE users SET theme = NULL');
    $_SESSION['user_id'] = $one;
    check(save_user_theme($one, 'plum') && user_theme($one) === 'plum', 'A choice is saved');
    check(current_theme() === 'plum' && str_contains(theme_attribute(), 'plum'), 'The person sees the chosen look');
    check(str_contains(icon('home'), '0 0 256 256') && str_contains(theme_script_icons(), 'MBW_ICONS'), 'Icons follow the look');
    check(!save_user_theme($one, 'nothing"><b') && user_theme($one) === 'plum', 'An unknown look is refused');
    $_SESSION['user_id'] = $two;
    check(current_theme() === APP_THEME_DEFAULT, 'Another person on the same computer keeps the default look');
    $_SESSION['user_id'] = 0;
    check(current_theme() === 'plum', 'The sign-in page keeps the look last used on the device');
} else {
    echo "skip  no two active users in this database\n";
}
$db->rollBack();

echo "\n{$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
