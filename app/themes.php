<?php
declare(strict_types=1);

/**
 * Looks each person can choose for themselves. A look changes colours, font and
 * icon style together: colours and font are in assets/css/themes.css under
 * html[data-theme="..."], icon drawings are in app/icon_sets/.
 * 'classic' is the blue look the sites had before; it sets nothing.
 */
const APP_THEMES = [
    'pine' => ['label' => 'Pine and Marigold', 'icons' => 'duotone', 'dark_menu' => true, 'bar' => '#12372F', 'dark' => '#12372F', 'swatch' => ['#12372F', '#F0B03C', '#17594A']],
    'plum' => ['label' => 'Plum', 'icons' => 'fill', 'dark_menu' => true, 'bar' => '#351D3A', 'dark' => '#351D3A', 'swatch' => ['#351D3A', '#6B2D67', '#F4EAF3']],
    'graphite' => ['label' => 'Graphite and Copper', 'icons' => 'light', 'dark_menu' => false, 'bar' => '#ECEEF0', 'dark' => '#2A2D31', 'swatch' => ['#ECEEF0', '#9C4A1C', '#2A2D31']],
    'classic' => ['label' => 'Classic blue', 'icons' => '', 'dark_menu' => false, 'bar' => '#F6F9FC', 'dark' => '#0C4A6E', 'swatch' => ['#FFFFFF', '#1676A3', '#EAF6FD']],
];

/** Shown to everyone who has not chosen a look. */
const APP_THEME_DEFAULT = 'pine';

/** Remembers the look on this device, so the sign-in page matches too. */
const APP_THEME_COOKIE = 'mbw_theme';

function themes_ensure_schema(): void
{
    if (table_exists('users') && !column_exists('users', 'theme')) {
        db()->exec('ALTER TABLE users ADD COLUMN theme VARCHAR(20) DEFAULT NULL');
    }
}

/** The signed-in person's saved look; on the sign-in page the one last used on this device. */
function current_theme(): string
{
    static $known = [];
    $userId = (int) ($_SESSION['user_id'] ?? 0);
    $cookie = (string) ($_COOKIE[APP_THEME_COOKIE] ?? '');
    $key = $userId . '|' . $cookie;
    if (isset($known[$key])) {
        return $known[$key];
    }

    $saved = '';
    if ($userId > 0) {
        try {
            $saved = (string) (current_user()['theme'] ?? '');
        } catch (Throwable $e) {
            $saved = '';
        }
    }
    // On a shared computer one person's look must not become the next person's,
    // so the device's look counts only while nobody is signed in.
    $choice = $userId > 0 ? $saved : $cookie;
    return $known[$key] = isset(APP_THEMES[$choice]) ? $choice : APP_THEME_DEFAULT;
}

/** One person's look, for pages that keep their own sign-in (the phone attendance page). */
function user_theme(int $userId): string
{
    $saved = '';
    if ($userId > 0 && column_exists('users', 'theme')) {
        $query = db()->prepare('SELECT theme FROM users WHERE id = ?');
        $query->execute([$userId]);
        $saved = (string) $query->fetchColumn();
    }
    return isset(APP_THEMES[$saved]) ? $saved : APP_THEME_DEFAULT;
}

/** Save the choice for this person on every site. False for a look that does not exist. */
function save_user_theme(int $userId, string $theme): bool
{
    if (!isset(APP_THEMES[$theme])) {
        return false;
    }
    themes_ensure_schema();
    db()->prepare('UPDATE users SET theme = ? WHERE id = ?')->execute([$theme, $userId]);
    remember_theme_here($theme);
    return true;
}

/** Keep this device's sign-in page in the same look. Does nothing once the page has started. */
function remember_theme_here(string $theme): void
{
    if (($_COOKIE[APP_THEME_COOKIE] ?? '') === $theme) {
        return;
    }
    $_COOKIE[APP_THEME_COOKIE] = $theme;
    if (PHP_SAPI !== 'cli' && !headers_sent()) {
        setcookie(APP_THEME_COOKIE, $theme, [
            'expires' => time() + 31536000,
            'path' => '/',
            'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }
}

/** For the <html> tag: ` data-theme="pine"`, or nothing for the classic look. */
function theme_attribute(): string
{
    $theme = current_theme();
    return $theme === 'classic' ? '' : ' data-theme="' . $theme . '"';
}

/** Dark background of the current look, for full-page messages. */
function theme_dark_color(): string
{
    return APP_THEMES[current_theme()]['dark'];
}

/** Browser bar colour on phones. */
function theme_bar_color(): string
{
    return APP_THEMES[current_theme()]['bar'];
}

/** Icon drawings of the current look by icon name; empty for the classic line icons. */
function theme_icons(): array
{
    static $sets = ['' => []];
    $set = APP_THEMES[current_theme()]['icons'];
    return $sets[$set] ??= require __DIR__ . '/icon_sets/' . $set . '.php';
}

/** The icons main.js adds to row menus, in the current look. */
function theme_script_icons(): string
{
    $icons = theme_icons();
    if ($icons === []) {
        return '';
    }
    $names = ['eye', 'edit', 'trash', 'badge-check', 'close', 'lock', 'printer', 'download', 'reports', 'history', 'messages',
        'external', 'key', 'calendar', 'journal', 'upload', 'link', 'save', 'plus', 'chevron-right', 'chevron-down'];
    $markup = [];
    foreach ($names as $name) {
        if (isset($icons[$name])) {
            $markup[$name] = theme_icon_svg($name, $icons[$name]);
        }
    }
    return '<script>window.MBW_ICONS=' . json_encode($markup, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES) . ';</script>' . "\n";
}

function theme_icon_svg(string $name, string $inner): string
{
    return '<svg class="ui-icon" data-icon="' . e($name) . '" aria-hidden="true" viewBox="0 0 256 256" fill="currentColor">' . $inner . '</svg>';
}

/**
 * Logo at the top of the menu. On a dark menu it is the light logo; an uploaded
 * logo that has no light version sits on a white plate, so it can be read.
 */
function sidebar_logo(): string
{
    if (!APP_THEMES[current_theme()]['dark_menu']) {
        return brand_logo('dark', 'mbw-logo mbw-logo-sidebar');
    }
    $needsPlate = (string) setting('platform_logo_light_path', '') === '' && (string) setting('platform_logo_path', '') !== '';
    return brand_logo('light', 'mbw-logo mbw-logo-sidebar' . ($needsPlate ? ' has-plate' : ''));
}
