<?php
declare(strict_types=1);

if (session_status() !== PHP_SESSION_ACTIVE) {
    // Enforce HttpOnly + SameSite on the session cookie regardless of php.ini,
    // and Secure whenever the request arrived over HTTPS.
    $cookieSecure = (
        (($_SERVER['HTTPS'] ?? '') !== '' && strtolower((string) $_SERVER['HTTPS']) !== 'off')
        || (int) ($_SERVER['SERVER_PORT'] ?? 0) === 443
        || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https'
    );
    $cookieParams = [
        'lifetime' => 0,
        'path' => '/',
        'httponly' => true,
        'secure' => $cookieSecure,
        'samesite' => 'Lax',
    ];
    // Shared across the sibling sites only when configured; see config.php.
    if (defined('SESSION_COOKIE_DOMAIN') && SESSION_COOKIE_DOMAIN !== '') {
        $cookieParams['domain'] = SESSION_COOKIE_DOMAIN;
    }
    session_set_cookie_params($cookieParams);
    // Each site signs people in on its own: accounting, the work portal and the
    // admin site keep separate sessions under separate cookie names, so signing
    // in (or out) on one does not touch the others, and an old cookie shared
    // across subdomains cannot be mistaken for one of them.
    session_name('mbca_' . (defined('MBCA_SITE') ? preg_replace('/[^a-z]/', '', (string) MBCA_SITE) : 'account') . '_session');
    session_start();
}

require_once __DIR__ . '/nepali_date.php';

/**
 * Active date display mode: AD or BS. Legacy 'both' preferences use AD.
 * Session overrides the company default (settings key 'date_mode').
 */
function date_mode(): string
{
    $mode = (string) ($_SESSION['app_date_mode'] ?? '');
    if (!in_array($mode, ['ad', 'bs', 'both'], true)) {
        $mode = (string) (function_exists('setting') ? setting('date_mode', 'both') : 'both');
    }
    return $mode === 'bs' ? 'bs' : 'ad';
}

/**
 * Format one AD date (Y-m-d) for display honoring the active date mode:
 * AD only, BS only, or "AD (BS BS)".
 */
function app_date(?string $adDate, string $adFormat = 'd M Y'): string
{
    $adDate = (string) $adDate;
    if ($adDate === '' || strtotime($adDate) === false) {
        return '';
    }
    $ad = date($adFormat, strtotime($adDate));
    $mode = date_mode();
    if ($mode === 'ad') {
        return $ad;
    }
    $bs = bs_format(substr($adDate, 0, 10));
    if ($bs === '') {
        return $ad;
    }
    if ($mode === 'bs') {
        return $bs . ' BS';
    }
    return $ad . ' (' . $bs . ' BS)';
}

/** Consistent browser preview and PDF-print styling for standalone reports. */
function report_print_styles(): string
{
    return '<link rel="stylesheet" href="' . e(asset_url('assets/css/report-print.css')) . '">';
}

/** Numeric date matching filter controls; the surrounding heading identifies AD/BS. */
function app_date_short(?string $adDate): string
{
    $adDate = substr((string) $adDate, 0, 10);
    if ($adDate === '' || strtotime($adDate) === false) {
        return '';
    }
    if (date_mode() === 'bs') {
        $bs = ad_to_bs($adDate);
        return $bs === null ? app_date($adDate, 'Y-m-d') . ' AD' : sprintf('%04d-%02d-%02d', $bs[0], $bs[1], $bs[2]);
    }
    return date('Y-m-d', strtotime($adDate));
}

/** Format an AD period (from-to) honoring the active date mode. */
function app_date_range(?string $fromAd, ?string $toAd): string
{
    $fromAd = (string) $fromAd;
    $toAd = (string) $toAd;
    $mode = date_mode();
    $adRange = date('d M Y', strtotime($fromAd)) . ' - ' . date('d M Y', strtotime($toAd));
    if ($mode === 'ad') {
        return $adRange;
    }
    $bsRange = function_exists('bs_format_range') ? bs_format_range($fromAd, $toAd) : '';
    if ($bsRange === '') {
        return $adRange;
    }
    if ($mode === 'bs') {
        return $bsRange . ' BS';
    }
    return $adRange . '  |  ' . $bsRange . ' BS';
}

const LEDGER_MASTERS = [
    'equity' => ['label' => 'Equity', 'nature' => 'equity', 'sort_order' => 1],
    'non_current_liability' => ['label' => 'Non-current Liabilities', 'nature' => 'liability', 'sort_order' => 2],
    'current_liability' => ['label' => 'Current Liabilities', 'nature' => 'liability', 'sort_order' => 3],
    'non_current_asset' => ['label' => 'Non-current Assets', 'nature' => 'asset', 'sort_order' => 4],
    'current_asset' => ['label' => 'Current Assets', 'nature' => 'asset', 'sort_order' => 5],
    'direct_income' => ['label' => 'Direct Income', 'nature' => 'revenue', 'sort_order' => 6],
    'indirect_income' => ['label' => 'Indirect Income', 'nature' => 'revenue', 'sort_order' => 7],
    // A purchase is not an expense and it is not inventory. It is a trading
    // account debit which, with opening stock and less closing stock, gives the
    // cost of what was sold. Its NATURE is expense so every report that asks
    // "is this an expense?" keeps working unchanged; what it gains is a head of
    // its own, so purchases are no longer filed among wages and rent.
    'purchases' => [
        'label' => 'Purchases',
        'nature' => 'expense',
        'sort_order' => 8,
        'suggested_groups' => [
            'Purchase Accounts',
        ],
    ],
    'direct_expense' => ['label' => 'Direct Expenses', 'nature' => 'expense', 'sort_order' => 9],
    'indirect_expense' => [
        'label' => 'Indirect Expenses',
        'nature' => 'expense',
        'sort_order' => 10,
        'suggested_groups' => [
            'Administrative Expenses',
            'Operating/Employee Benefit Expenses',
            'Sales and Marketing Expenses',
            'Other Non-operating Expenses',
        ],
    ],
];

function ledger_masters(): array
{
    return LEDGER_MASTERS;
}

function ledger_master_nature(string $masterKey): ?string
{
    return LEDGER_MASTERS[$masterKey]['nature'] ?? null;
}

/**
 * Fixed-width chart identifiers: M.GG.SS.LLL.UU; absent levels are zero-filled.
 */
require_once __DIR__ . '/coa_codes.php';

function coa_master_digit(string $masterKey): string
{
    return (string) (COA_NATURE_CODES[ledger_master_nature($masterKey) ?? ''] ?? throw new InvalidArgumentException('Unknown master.'));
}

function coa_next_group_code(int $companyId, string $masterKey, ?int $parentGroupId = null): string
{
    return coa_allocate_code($companyId, 'ledger_groups', ['master_key' => $masterKey, 'parent_group_id' => $parentGroupId]);
}

function coa_next_ledger_code(int $companyId, int $groupId, ?int $parentLedgerId = null, ?string $nature = null): string
{
    if ($nature === null) {
        $stmt = db()->prepare('SELECT master_key FROM ledger_groups WHERE id = ? AND company_id = ?');
        $stmt->execute([$groupId, $companyId]);
        $nature = ledger_master_nature((string) $stmt->fetchColumn()) ?? 'asset';
    }
    return coa_allocate_code($companyId, 'ledgers', ['group_id' => $groupId ?: null, 'parent_ledger_id' => $parentLedgerId, 'type' => $nature]);
}

function e(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

/**
 * Which build this host is serving, as a string you can read off the page.
 *
 * "Is this a deployment lag or a code bug?" is otherwise unanswerable from the
 * outside: two hosts render the same page from different files and nothing in
 * the output says so. The commit answers it when .git is deployed; the digest
 * answers it always, because it is taken from the files themselves — two hosts
 * showing the same digest ARE running the same code, whatever git says.
 *
 * Cheap enough to run on every request: four stat calls and four small hashes,
 * memoised for the process.
 */
/**
 * A long <option> list written once per page and shared by every select using it.
 *
 * A select carries its own options, and HTML gives no way to point two of them
 * at one list. So a form with four component rows shipped the whole item master
 * four times, and a page with two such grids shipped it eight. On a few hundred
 * items nobody notices; on a few thousand it is most of the page.
 *
 * EVERY select is sent holding only what it already has selected, marked with
 * data-fill-from; shared_options_script() copies the list into them from a
 * single <template>. So a page carries one copy of a long list however many
 * pickers use it.
 *
 * This used to give the FIRST select its copy inline, so a form still worked
 * with no script at all. That fallback is gone deliberately: these screens
 * compute their own totals in script and are not usable without it, so the
 * inline copy bought nothing and cost a second full list on every page.
 *
 * $build is called at most once per list id per request.
 */
function shared_options(string $listId, callable $build, string $selectedValue = ''): array
{
    $options = shared_options_list($listId, $build);

    // A stub: only what this select already holds, so the page reads correctly
    // before the script runs.
    shared_options_stub_issued($listId, true);
    $stub = '';
    if ($selectedValue !== '' && preg_match(
        '/<option value="' . preg_quote($selectedValue, '/') . '".*?<\/option>/s',
        $options,
        $match
    ) === 1) {
        $stub = str_replace('<option ', '<option selected ', $match[0]);
    }

    return ['html' => $stub, 'fill' => true];
}

/**
 * The built list itself, memoised per id for the request.
 *
 * Both the stub-issuing call above and the <template> below read it from here.
 * They used to each hold their own idea of it, which is how the template came
 * to be emitted EMPTY once the stub stopped carrying a copy — the page looked
 * right, and every dropdown on it was blank.
 *
 * $build is called at most once per list id per request.
 */
function shared_options_list(string $listId, callable $build): string
{
    static $lists = [];
    if (!array_key_exists($listId, $lists)) {
        $lists[$listId] = (string) $build();
    }

    return $lists[$listId];
}

/** Whether any select asked to be filled from this list. */
function shared_options_stub_issued(string $listId, bool $mark = false): bool
{
    static $issued = [];
    if ($mark) {
        $issued[$listId] = true;
        $issued['*'] = true;
    }

    return !empty($issued[$listId]);
}

/**
 * The one copy the stubs are filled from. Emits once per list id, and only when
 * a select on this page actually asked to be filled from it — a view that never
 * drew the grid should not ship the list at all.
 */
function shared_options_template(string $listId, callable $build): string
{
    static $emitted = [];
    if (isset($emitted[$listId]) || !shared_options_stub_issued($listId)) {
        return '';
    }
    $emitted[$listId] = true;

    return '<template id="' . e('opts-' . $listId) . '">' . shared_options_list($listId, $build) . '</template>';
}

/** The one script that fills every stub on the page. Emits once. */
function shared_options_script(): string
{
    static $emitted = false;
    // Self-guarding on purpose. It used to be the caller's job to decide, and on
    // a view whose grids were not drawn the guard hid the script while stubs
    // elsewhere on the page still needed it — they stayed empty.
    if ($emitted || !shared_options_stub_issued('*')) {
        return '';
    }
    $emitted = true;

    return <<<'HTML'
<script>
(function () {
    // Runs at parse time rather than on DOMContentLoaded: the searchable-select
    // enhancer decides whether to take a dropdown over by counting its options,
    // so it has to find the real list here and not the stub.
    Array.prototype.forEach.call(document.querySelectorAll('select[data-fill-from]'), function (select) {
        var template = document.getElementById('opts-' + select.getAttribute('data-fill-from'));
        if (!template) { return; }
        var chosen = select.value;
        // APPEND to what the stub already holds rather than replacing it. Some
        // selects carry a placeholder of their own that is not part of the
        // shared list — "— money, not metal —" on a tender row — and replacing
        // the contents wiped it off every row but the first.
        var already = {};
        Array.prototype.forEach.call(select.options, function (option) { already[option.value] = true; });
        var incoming = document.createElement('select');
        incoming.innerHTML = template.innerHTML;
        var addition = document.createDocumentFragment();
        Array.prototype.forEach.call(incoming.options, function (option) {
            if (already[option.value]) { return; }
            addition.appendChild(option.cloneNode(true));
        });
        select.appendChild(addition);
        // Only restore a value the list still offers, or a stale one would
        // silently become whichever option happens to be first.
        if (chosen && select.querySelector('option[value="' + chosen + '"]')) {
            select.value = chosen;
        }
        select.removeAttribute('data-fill-from');
    });
})();
</script>
HTML;
}

function app_build_stamp(): string
{
    static $stamp = null;
    if ($stamp !== null) {
        return $stamp;
    }
    $root = dirname(__DIR__);

    $commit = '';
    $head = $root . '/.git/HEAD';
    if (is_readable($head)) {
        $ref = trim((string) file_get_contents($head));
        if (str_starts_with($ref, 'ref: ')) {
            $refFile = $root . '/.git/' . trim(substr($ref, 5));
            if (is_readable($refFile)) {
                $commit = substr(trim((string) file_get_contents($refFile)), 0, 7);
            }
        } elseif ($ref !== '') {
            $commit = substr($ref, 0, 7);
        }
    }

    // The files a stale deploy actually shows up in. Content, not mtime: a
    // checkout or an rsync rewrites timestamps without changing the code.
    $watched = [
        '/app/views/partials/jewellery_line_grid.php',
        '/app/jewellery_trace.php',
        '/app/helpers.php',
        '/public_html/admin/jewellery-workshop.php',
    ];
    $parts = [];
    foreach ($watched as $relative) {
        $path = $root . $relative;
        $parts[] = is_readable($path) ? (string) md5_file($path) : 'missing';
    }
    $digest = substr(md5(implode('|', $parts)), 0, 8);

    return $stamp = ($commit !== '' ? $commit . '-' : '') . $digest;
}
function icon(string $name): string
{
    $icons = [
        'home' => [
            'viewBox' => '0 0 24 24',
            'paths' => ['M3 10.5 12 3l9 7.5V20a1 1 0 0 1-1 1h-5v-6H9v6H4a1 1 0 0 1-1-1z'],
        ],
        'dashboard' => [
            'viewBox' => '0 0 24 24',
            'paths' => ['M4 4h7v7H4z', 'M13 4h7v4h-7z', 'M13 10h7v10h-7z', 'M4 13h7v7H4z'],
        ],
        'portal' => [
            'viewBox' => '0 0 24 24',
            'paths' => ['M3 12h18', 'M12 3a9 9 0 0 1 0 18', 'M12 3a9 9 0 0 0 0 18', 'M7 5.5a15 15 0 0 0 0 13', 'M17 5.5a15 15 0 0 1 0 13'],
        ],
        'staff' => [
            'viewBox' => '0 0 24 24',
            'paths' => ['M3 7h18v12H3z', 'M8 7V5a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2', 'M3 12h18'],
        ],
        'admin' => [
            'viewBox' => '0 0 24 24',
            'paths' => ['M12 3l8 4v5c0 5.25-3.5 8.75-8 10-4.5-1.25-8-4.75-8-10V7z', 'M9 12l2 2 4-4'],
        ],
        'users' => [
            'viewBox' => '0 0 24 24',
            'paths' => ['M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2', 'M9 11a4 4 0 1 0 0-8', 'M22 21v-2a4 4 0 0 0-3-3.87', 'M16 3.13a4 4 0 0 1 0 7.75'],
        ],
        'clients' => [
            'viewBox' => '0 0 24 24',
            'paths' => ['M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2', 'M12 11a4 4 0 1 0 0-8'],
        ],
        'teams' => [
            'viewBox' => '0 0 24 24',
            'paths' => ['M17 21v-2a4 4 0 0 0-3-3.87', 'M7 21v-2a4 4 0 0 1 3-3.87', 'M12 11a4 4 0 1 0 0-8', 'M5.5 12.5a3 3 0 1 0 0-6', 'M18.5 12.5a3 3 0 1 1 0-6'],
        ],
        'contracts' => [
            'viewBox' => '0 0 24 24',
            'paths' => ['M14 2H7a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V7z', 'M14 2v5h5', 'M9 12h6', 'M9 16h6'],
        ],
        'tasks' => [
            'viewBox' => '0 0 24 24',
            'paths' => ['M9 11l2 2 4-4', 'M5 3h14a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2'],
        ],
        'documents' => [
            'viewBox' => '0 0 24 24',
            'paths' => ['M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z', 'M14 2v6h6', 'M8 12h8', 'M8 16h5'],
        ],
        'compliance' => [
            'viewBox' => '0 0 24 24',
            'paths' => ['M8 2v3', 'M16 2v3', 'M3 8h18', 'M4 5h16a1 1 0 0 1 1 1v14a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1V6a1 1 0 0 1 1-1z', 'M9 13l2 2 4-4'],
        ],
        'messages' => [
            'viewBox' => '0 0 24 24',
            'paths' => ['M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z'],
        ],
        'tickets' => [
            'viewBox' => '0 0 24 24',
            'paths' => ['M3 8a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2v2a2 2 0 0 0 0 4v2a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-2a2 2 0 0 0 0-4z', 'M13 6v12'],
        ],
        'attendance' => [
            'viewBox' => '0 0 24 24',
            'paths' => ['M12 8v4l3 3', 'M12 22a10 10 0 1 0 0-20 10 10 0 0 0 0 20'],
        ],
        'leave' => [
            'viewBox' => '0 0 24 24',
            'paths' => ['M8 2v3', 'M16 2v3', 'M3 8h18', 'M4 5h16a1 1 0 0 1 1 1v14a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1V6a1 1 0 0 1 1-1z'],
        ],
        'timesheets' => [
            'viewBox' => '0 0 24 24',
            'paths' => ['M12 22a10 10 0 1 0 0-20 10 10 0 0 0 0 20', 'M12 6v6l4 2'],
        ],
        'invoices' => [
            'viewBox' => '0 0 24 24',
            'paths' => ['M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z', 'M14 2v6h6', 'M8 13h8', 'M8 17h8'],
        ],
        'companies' => [
            'viewBox' => '0 0 24 24',
            'paths' => ['M3 21h18', 'M5 21V7l7-4 7 4v14', 'M9 10h.01', 'M15 10h.01', 'M9 14h.01', 'M15 14h.01', 'M11 21v-4h2v4'],
        ],
        'accounting' => [
            'viewBox' => '0 0 24 24',
            'paths' => ['M7 3h10a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2z', 'M8 7h8', 'M8 11h3', 'M13 11h3', 'M8 15h3', 'M13 15h3'],
        ],
        'reports' => [
            'viewBox' => '0 0 24 24',
            'paths' => ['M4 19h16', 'M7 16V8', 'M12 16V5', 'M17 16v-3'],
        ],
        'settings' => [
            'viewBox' => '0 0 24 24',
            'paths' => ['M12 15a3 3 0 1 0 0-6', 'M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06A1.65 1.65 0 0 0 15 19.4a1.65 1.65 0 0 0-1 .6 1.65 1.65 0 0 1-3 0 1.65 1.65 0 0 0-1-.6 1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06A1.65 1.65 0 0 0 4.6 15a1.65 1.65 0 0 0-.6-1 1.65 1.65 0 0 1 0-3 1.65 1.65 0 0 0 .6-1 1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06A1.65 1.65 0 0 0 9 4.6a1.65 1.65 0 0 0 1-.6 1.65 1.65 0 0 1 3 0 1.65 1.65 0 0 0 1 .6 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06A1.65 1.65 0 0 0 19.4 9c.24.31.52.55.84.72a1.65 1.65 0 0 1 0 3c-.32.17-.6.41-.84.72z'],
        ],
        'contact' => [
            'viewBox' => '0 0 24 24',
            'paths' => ['M4 4h16a2 2 0 0 1 2 2v12a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2', 'M22 7l-10 6L2 7'],
        ],
        'about' => [
            'viewBox' => '0 0 24 24',
            'paths' => ['M12 22a10 10 0 1 0 0-20 10 10 0 0 0 0 20', 'M12 16v-4', 'M12 8h.01'],
        ],
        'services' => [
            'viewBox' => '0 0 24 24',
            'paths' => ['M14 7h7', 'M10 17H3', 'M17 7a2 2 0 1 1-4 0 2 2 0 0 1 4 0', 'M7 17a2 2 0 1 1-4 0 2 2 0 0 1 4 0', 'M3 7h7', 'M14 17h7'],
        ],
        'insights' => [
            'viewBox' => '0 0 24 24',
            'paths' => ['M3 3v18h18', 'M7 14l3-3 3 2 4-5'],
        ],
        'login' => [
            'viewBox' => '0 0 24 24',
            'paths' => ['M15 3h4a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-4', 'M10 17l5-5-5-5', 'M15 12H3'],
        ],
        'logout' => [
            'viewBox' => '0 0 24 24',
            'paths' => ['M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4', 'M16 17l5-5-5-5', 'M21 12H9'],
        ],
        'profile' => [
            'viewBox' => '0 0 24 24',
            'paths' => ['M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2', 'M12 11a4 4 0 1 0 0-8'],
        ],
        'chevron' => [
            'viewBox' => '0 0 24 24',
            'paths' => ['M6 9l6 6 6-6'],
        ],
        'menu' => [
            'viewBox' => '0 0 24 24',
            'paths' => ['M3 6h18', 'M3 12h18', 'M3 18h18'],
        ],
        'sidebar' => [
            'viewBox' => '0 0 24 24',
            'paths' => ['M4 4h16a1 1 0 0 1 1 1v14a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1V5a1 1 0 0 1 1-1z', 'M9 4v16'],
        ],
        'check' => [
            'viewBox' => '0 0 24 24',
            'paths' => ['M20 6L9 17l-5-5'],
        ],
        'close' => [
            'viewBox' => '0 0 24 24',
            'paths' => ['M18 6L6 18', 'M6 6l12 12'],
        ],
        // An app this full of delete actions had no bin. Twelve controls that
        // destroy something were drawn with the &times; character instead —
        // the same mark used to dismiss a dialog, at whatever size the
        // surrounding font happened to be. 'close' stays for removing a row
        // from a form you are still filling in; this is for deleting a record
        // that is already saved, and the two should not look alike.
        'trash' => [
            'viewBox' => '0 0 24 24',
            'paths' => [
                'M3.5 6h17',
                'M9.5 6V4.5a1 1 0 0 1 1-1h3a1 1 0 0 1 1 1V6',
                'M5.5 6l.9 13.1a1.5 1.5 0 0 0 1.5 1.4h8.2a1.5 1.5 0 0 0 1.5-1.4L18.5 6',
                'M10 10.5v6',
                'M14 10.5v6',
            ],
        ],
        'phone' => [
            'viewBox' => '0 0 24 24',
            'paths' => ['M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72 12.84 12.84 0 0 0 .7 2.81 2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45 12.84 12.84 0 0 0 2.81.7A2 2 0 0 1 22 16.92z'],
        ],
        'target' => [
            'viewBox' => '0 0 24 24',
            'paths' => ['M12 22a10 10 0 1 0 0-20 10 10 0 0 0 0 20', 'M12 18a6 6 0 1 0 0-12 6 6 0 0 0 0 12', 'M12 14a2 2 0 1 0 0-4 2 2 0 0 0 0 4'],
        ],
        'award' => [
            'viewBox' => '0 0 24 24',
            'paths' => ['M12 15a6 6 0 1 0 0-12 6 6 0 0 0 0 12', 'M8.2 13.9 7 21l5-3 5 3-1.2-7.1'],
        ],
        'handshake' => [
            'viewBox' => '0 0 24 24',
            'paths' => ['m11 17 2 2a1 1 0 1 0 3-3', 'm14 14 2.5 2.5a1 1 0 1 0 3-3l-3.88-3.88a3 3 0 0 0-4.24 0l-.88.88a1 1 0 1 1-3-3l2.81-2.81a5.79 5.79 0 0 1 7.06-.87l.47.28a2 2 0 0 0 1.42.25L21 4', 'm21 3 1 11h-2', 'M3 3 2 14l6.5 6.5a1 1 0 1 0 3-3', 'M3 4h8'],
        ],
        'search' => [
            'viewBox' => '0 0 24 24',
            'paths' => ['M11 19a8 8 0 1 0 0-16 8 8 0 0 0 0 16', 'm21 21-4.35-4.35'],
        ],
        'calendar' => [
            'viewBox' => '0 0 24 24',
            'paths' => ['M8 2v4', 'M16 2v4', 'M3 6a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z', 'M3 10h18'],
        ],
        'bank' => [
            'viewBox' => '0 0 24 24',
            'paths' => ['M3 21h18', 'M4 18h16', 'M6 18v-7', 'M10 18v-7', 'M14 18v-7', 'M18 18v-7', 'M12 3 3 8h18z'],
        ],
        'card' => [
            'viewBox' => '0 0 24 24',
            'paths' => ['M3 6a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2v12a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z', 'M3 10h18', 'M7 15h4'],
        ],
        'wallet' => [
            'viewBox' => '0 0 24 24',
            'paths' => ['M20 7H5a2 2 0 0 1-2-2 2 2 0 0 1 2-2h13v4', 'M3 5v14a2 2 0 0 0 2 2h15a1 1 0 0 0 1-1V8a1 1 0 0 0-1-1', 'M16 13.5a1 1 0 1 0 2 0 1 1 0 0 0-2 0'],
        ],
        'receipt-voucher' => [
            'viewBox' => '0 0 24 24',
            'paths' => ['M4 2v20l2-1.5L8 22l2-1.5L12 22l2-1.5L16 22l2-1.5L20 22V2l-2 1.5L16 2l-2 1.5L12 2l-2 1.5L8 2 6 3.5z', 'M8 8h8', 'M8 12h8', 'M8 16h5'],
        ],
        'journal' => [
            'viewBox' => '0 0 24 24',
            'paths' => ['M4 19.5A2.5 2.5 0 0 1 6.5 17H20', 'M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z', 'M9 7h7', 'M9 11h5'],
        ],
        'reconcile' => [
            'viewBox' => '0 0 24 24',
            'paths' => ['M3 12a9 9 0 0 1 15.5-6.2L21 8', 'M21 3v5h-5', 'M21 12a9 9 0 0 1-15.5 6.2L3 16', 'M3 21v-5h5', 'm9 12 2 2 4-4'],
        ],
        'cart' => [
            'viewBox' => '0 0 24 24',
            'paths' => ['M8 21a1 1 0 1 0 0-2 1 1 0 0 0 0 2', 'M19 21a1 1 0 1 0 0-2 1 1 0 0 0 0 2', 'M2.05 2.05h2l2.66 12.42a2 2 0 0 0 2 1.58h9.78a2 2 0 0 0 1.95-1.57L22 6H5.12'],
        ],
        'tag' => [
            'viewBox' => '0 0 24 24',
            'paths' => ['M12.586 2.586A2 2 0 0 0 11.172 2H4a2 2 0 0 0-2 2v7.172a2 2 0 0 0 .586 1.414l8.704 8.704a2.426 2.426 0 0 0 3.42 0l6.58-6.58a2.426 2.426 0 0 0 0-3.42z', 'M7.5 8a.5.5 0 1 0 0-1 .5.5 0 0 0 0 1'],
        ],
        'pie' => [
            'viewBox' => '0 0 24 24',
            'paths' => ['M21 12A9 9 0 1 1 12 3v9z', 'M21 8.5A9 9 0 0 0 15.5 3V8.5z'],
        ],
        'trend-up' => [
            'viewBox' => '0 0 24 24',
            'paths' => ['M22 7l-8.5 8.5-5-5L2 17', 'M16 7h6v6'],
        ],
        'trend-down' => [
            'viewBox' => '0 0 24 24',
            'paths' => ['M22 17l-8.5-8.5-5 5L2 7', 'M16 17h6v-6'],
        ],
        'more-v' => [
            'viewBox' => '0 0 24 24',
            'paths' => ['M12 6.5a.5.5 0 1 0 0-1 .5.5 0 0 0 0 1', 'M12 12.5a.5.5 0 1 0 0-1 .5.5 0 0 0 0 1', 'M12 18.5a.5.5 0 1 0 0-1 .5.5 0 0 0 0 1'],
        ],
        'chevron-right' => [
            'viewBox' => '0 0 24 24',
            'paths' => ['M9 6l6 6-6 6'],
        ],
        'analytics' => [
            'viewBox' => '0 0 24 24',
            'paths' => ['M3 3v16a2 2 0 0 0 2 2h16', 'M7 15v-4', 'M11 17V9', 'M15 14v-3', 'M19 16V7'],
        ],
        'layers' => [
            'viewBox' => '0 0 24 24',
            'paths' => ['m12 2 8.5 4.5L12 11 3.5 6.5z', 'm3.5 12 8.5 4.5 8.5-4.5', 'm3.5 17 8.5 4.5 8.5-4.5'],
        ],
        'tree' => [
            'viewBox' => '0 0 24 24',
            'paths' => ['M8 5a2 2 0 1 1 4 0 2 2 0 0 1-4 0', 'M4 19a2 2 0 1 1 4 0 2 2 0 0 1-4 0', 'M16 19a2 2 0 1 1 4 0 2 2 0 0 1-4 0', 'M10 7v3a2 2 0 0 1-2 2H8a2 2 0 0 0-2 2v3', 'M12 7v3a2 2 0 0 0 2 2h0a2 2 0 0 1 2 2v3'],
        ],
        'upload' => [
            'viewBox' => '0 0 24 24',
            'paths' => ['M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4', 'M17 8l-5-5-5 5', 'M12 3v12'],
        ],
        'badge-check' => [
            'viewBox' => '0 0 24 24',
            'paths' => ['M3.85 8.62a4 4 0 0 1 4.78-4.77 4 4 0 0 1 6.74 0 4 4 0 0 1 4.78 4.78 4 4 0 0 1 0 6.74 4 4 0 0 1-4.77 4.78 4 4 0 0 1-6.75 0 4 4 0 0 1-4.78-4.77 4 4 0 0 1 0-6.76', 'm9 12 2 2 4-4'],
        ],
        'headset' => [
            'viewBox' => '0 0 24 24',
            'paths' => ['M3 11a9 9 0 0 1 18 0', 'M3 11h3a2 2 0 0 1 2 2v3a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z', 'M21 11h-3a2 2 0 0 0-2 2v3a2 2 0 0 0 2 2h1a2 2 0 0 0 2-2z', 'M21 16v2a4 4 0 0 1-4 4h-5'],
        ],
        'facebook' => [
            'viewBox' => '0 0 24 24',
            'paths' => ['M18 2h-3a5 5 0 0 0-5 5v3H7v4h3v8h4v-8h3l1-4h-4V7a1 1 0 0 1 1-1h3z'],
        ],
        'linkedin' => [
            'viewBox' => '0 0 24 24',
            'paths' => ['M16 8a6 6 0 0 1 6 6v7h-4v-7a2 2 0 0 0-2-2 2 2 0 0 0-2 2v7h-4V8h4v1a6 6 0 0 1 2-1z', 'M2 9h4v12H2z', 'M4 6a2 2 0 1 0 0-4 2 2 0 0 0 0 4'],
        ],
        'youtube' => [
            'viewBox' => '0 0 24 24',
            'paths' => ['M22.54 6.42a2.78 2.78 0 0 0-1.94-2C18.88 4 12 4 12 4s-6.88 0-8.6.46a2.78 2.78 0 0 0-1.94 2A29 29 0 0 0 1 11.75a29 29 0 0 0 .46 5.33A2.78 2.78 0 0 0 3.4 19c1.72.46 8.6.46 8.6.46s6.88 0 8.6-.46a2.78 2.78 0 0 0 1.94-1.92 29 29 0 0 0 .46-5.33 29 29 0 0 0-.46-5.33z', 'm9.75 15.02 5.75-3.27-5.75-3.27z'],
        ],
        'filter' => [
            'viewBox' => '0 0 24 24',
            'paths' => ['M22 3H2l8 9.46V19l4 2v-8.54z'],
        ],
        'plus' => [
            'viewBox' => '0 0 24 24',
            'paths' => ['M12 5v14', 'M5 12h14'],
        ],
        'star' => [
            'viewBox' => '0 0 24 24',
            'paths' => ['M12 2l3.09 6.26L22 9.27l-5 4.87 1.18 6.88L12 17.77l-6.18 3.25L7 14.14 2 9.27l6.91-1.01z'],
        ],
        'download' => [
            'viewBox' => '0 0 24 24',
            'paths' => ['M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4', 'M7 10l5 5 5-5', 'M12 15V3'],
        ],
        'maximize' => [
            'viewBox' => '0 0 24 24',
            'paths' => ['M15 3h6v6', 'M9 21H3v-6', 'M21 3l-7 7', 'M3 21l7-7'],
        ],
        'lock' => [
            'viewBox' => '0 0 24 24',
            'paths' => ['M5 11h14a2 2 0 0 1 2 2v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-7a2 2 0 0 1 2-2z', 'M7 11V7a5 5 0 0 1 10 0v4'],
        ],
        'eye' => [
            'viewBox' => '0 0 24 24',
            'paths' => ['M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z', 'M12 15a3 3 0 1 0 0-6 3 3 0 0 0 0 6'],
        ],
        'bell' => [
            'viewBox' => '0 0 24 24',
            'paths' => ['M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9', 'M13.73 21a2 2 0 0 1-3.46 0'],
        ],
        'box' => [
            'viewBox' => '0 0 24 24',
            'paths' => ['M21 8l-9-5-9 5v8l9 5 9-5V8z', 'M3.3 8.3L12 13l8.7-4.7', 'M12 13v9'],
        ],
        'sliders' => [
            'viewBox' => '0 0 24 24',
            'paths' => ['M4 21v-7', 'M4 10V3', 'M12 21v-9', 'M12 8V3', 'M20 21v-5', 'M20 12V3', 'M1 14h6', 'M9 8h6', 'M17 16h6'],
        ],
        'key' => [
            'viewBox' => '0 0 24 24',
            'paths' => ['M21 2l-2 2', 'M15.5 7.5L19 4', 'M21 2l-8.6 8.6', 'M11.4 10.6a5 5 0 1 0 2 2z'],
        ],
        // Names the jewellery module uses. An unknown name renders the bare
        // fallback circle, which is how "fine weight" tiles ended up wearing
        // a plain ring for months — every name used must exist here.
        'scale' => [
            'viewBox' => '0 0 24 24',
            'paths' => ['M12 3v18', 'M8 21h8', 'M4 7h16', 'M6 7l-3 6a3 3 0 0 0 6 0z', 'M18 7l-3 6a3 3 0 0 0 6 0z'],
        ],
        'printer' => [
            'viewBox' => '0 0 24 24',
            'paths' => ['M6 9V3h12v6', 'M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2', 'M6 14h12v7H6z'],
        ],
        'invoice' => [
            'viewBox' => '0 0 24 24',
            'paths' => ['M5 2h14v20l-2.5-1.5L14 22l-2-1.5L10 22l-2.5-1.5L5 22z', 'M9 7h6', 'M9 11h6', 'M9 15h3'],
        ],
        'link' => [
            'viewBox' => '0 0 24 24',
            'paths' => ['M10 13a5 5 0 0 0 7.5.5l3-3a5 5 0 0 0-7-7l-1.7 1.7', 'M14 11a5 5 0 0 0-7.5-.5l-3 3a5 5 0 0 0 7 7l1.7-1.7'],
        ],
        'external' => [
            'viewBox' => '0 0 24 24',
            'paths' => ['M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6', 'M15 3h6v6', 'M10 14L21 3'],
        ],
        'inventory' => [
            'viewBox' => '0 0 24 24',
            'paths' => ['M3 7h18v13a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1z', 'M3 7l2-4h14l2 4', 'M10 11h4'],
        ],
        'save' => [
            'viewBox' => '0 0 24 24',
            'paths' => ['M5 3h11l3 3v15a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V4a1 1 0 0 1 1-1z', 'M8 3v6h7V3', 'M8 15h8'],
        ],
        'coins' => [
            'viewBox' => '0 0 24 24',
            'paths' => ['M8 9a6 3 0 1 0 0-6 6 3 0 0 0 0 6', 'M2 6v4c0 1.66 2.69 3 6 3s6-1.34 6-3V6', 'M14 13.5c.63.95 2.68 1.5 5 1.5', 'M10 13v4c0 1.66 2.69 3 6 3s6-1.34 6-3v-4', 'M22 13c0 1.66-2.69 3-6 3s-6-1.34-6-3'],
        ],
        // These glyphs are used by the compact edit, language and date controls.
        'edit' => [
            'viewBox' => '0 0 24 24',
            'paths' => ['M12 20h9', 'M16.5 3.5a2.121 2.121 0 0 1 3 3L7 19l-4 1 1-4z'],
        ],
        'history' => [
            'viewBox' => '0 0 24 24',
            'paths' => ['M3 12a9 9 0 1 0 2.64-6.36L3 8', 'M3 3v5h5', 'M12 7v5l3 2'],
        ],
        'globe-language' => [
            'viewBox' => '0 0 24 24',
            'paths' => ['M12 21a9 9 0 1 0 0-18 9 9 0 0 0 0 18', 'M3.6 9h16.8', 'M3.6 15h16.8', 'M12 3a15 15 0 0 1 0 18', 'M12 3a15 15 0 0 0 0 18'],
        ],
        'calendar-range' => [
            'viewBox' => '0 0 24 24',
            'paths' => ['M8 2v4', 'M16 2v4', 'M3 6a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z', 'M3 10h18', 'M7 14h5', 'M14 18h3'],
        ],
    ];

    $icon = $icons[$name] ?? [
        'viewBox' => '0 0 24 24',
        'paths' => ['M12 22a10 10 0 1 0 0-20 10 10 0 0 0 0 20'],
    ];

    $svg = '<svg class="ui-icon" data-icon="' . e($name) . '" aria-hidden="true" viewBox="' . e($icon['viewBox']) . '" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">';
    foreach ($icon['paths'] as $path) {
        $svg .= '<path d="' . e($path) . '"></path>';
    }
    $svg .= '</svg>';

    return $svg;
}

function app_name(): string
{
    return setting('site_name', (string) APP_NAME);
}

/**
 * The platform brand name shown in portals and "Powered by" chrome.
 */
function platform_brand_name(): string
{
    return setting('platform_brand', 'M.B. World');
}

/**
 * Renders the M.B. World logo lockup as an <img>. Single source of truth: to
 * drop in official artwork, replace public_html/assets/img/mbworld-logo.svg
 * (and the -light.svg inverse for dark surfaces) — every surface updates.
 *
 * @param string $variant 'dark' text on light surfaces, 'light' for dark ones.
 */
function brand_logo(string $variant = 'dark', string $class = 'mbw-logo', ?string $alt = null): string
{
    $alt = $alt ?? platform_brand_name();

    // Prefer an admin-uploaded platform logo (Settings → Branding); the light
    // variant falls back to the general upload, then to the built-in SVG.
    $uploaded = '';
    if (function_exists('setting')) {
        if ($variant === 'light') {
            $uploaded = (string) setting('platform_logo_light_path', '');
            if ($uploaded === '') {
                $uploaded = (string) setting('platform_logo_path', '');
            }
        } else {
            $uploaded = (string) setting('platform_logo_path', '');
        }
    }

    if ($uploaded !== '') {
        $file = $uploaded;
    } else {
        $file = $variant === 'light' ? 'assets/img/mbworld-logo-light.svg' : 'assets/img/mbworld-logo.svg';
    }

    return '<img src="' . e(url($file)) . '" alt="' . e($alt) . '" class="' . e($class) . '" loading="lazy">';
}

/**
 * Discreet "Powered by M.B. World" line for tenant portals.
 */
function powered_by_mbworld(string $class = 'mbw-poweredby'): string
{
    return '<span class="' . e($class) . '">Powered by <strong>' . e(platform_brand_name()) . '</strong></span>';
}

function app_env(): string
{
    return strtolower((string) APP_ENV);
}

function app_is_production(): bool
{
    return app_env() === 'production';
}

/**
 * Generic CSV export helper.
 *
 * @param string $filename The name of the file to be downloaded.
 * @param array $data The 2D array of data to write to the CSV.
 */
function export_csv(string $filename, array $data): void
{
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Cache-Control: no-cache, no-store, must-revalidate');
    header('Pragma: no-cache');
    header('Expires: 0');

    $output = fopen('php://output', 'w');
    // UTF-8 BOM for Excel compatibility
    fprintf($output, chr(0xEF).chr(0xBB).chr(0xBF));

    foreach ($data as $row) {
        // Formula-injection hardening: user-controlled text (party/ledger
        // names) opening with =, +, @ or a tab would execute as a formula in
        // spreadsheet apps. Leading '-' stays untouched so negative amounts
        // export cleanly.
        $safeRow = array_map(static function ($cell) {
            if (is_string($cell) && $cell !== '' && preg_match('/^[=+@\t]/', $cell)) {
                return "'" . $cell;
            }
            return $cell;
        }, $row);
        fputcsv($output, $safeRow, ',', '"', '\\');
    }

    fclose($output);
    exit;
}

function site_currency_symbol(): string
{
    return setting('currency_symbol', '$');
}

function url(string $path = ''): string
{
    $path = ltrim($path, '/');

    // Platform wrappers reuse mature screens without allowing their links or
    // POST redirects to fall back into a company's books URL.
    if (defined('PLATFORM_WORK_PAGE') && str_starts_with($path, 'admin/workspace.php')) {
        $path = 'platform/work.php' . substr($path, strlen('admin/workspace.php'));
    }
    if (defined('PLATFORM_INSIGHTS_PAGE') && str_starts_with($path, 'admin/insights.php')) {
        $path = 'platform/insights.php' . substr($path, strlen('admin/insights.php'));
    }
    if (defined('PLATFORM_USERS_PAGE') && str_starts_with($path, 'admin/users.php')) {
        $path = 'platform/users.php' . substr($path, strlen('admin/users.php'));
    }
    if (defined('PLATFORM_PROFILE_PAGE') && str_starts_with($path, 'admin/profile.php')) {
        $path = 'platform/profile.php' . substr($path, strlen('admin/profile.php'));
    }
    if (defined('PLATFORM_SETTINGS_PAGE') && str_starts_with($path, 'admin/settings.php')) {
        $path = 'platform/settings.php' . substr($path, strlen('admin/settings.php'));
    }

    // The public website links only to itself; its cross-site links use
    // site_url() explicitly.
    if (defined('MBCA_SITE') && MBCA_SITE === 'website') {
        return '/' . $path;
    }

    // Accounting and the work portal share screens, menus and redirects, and
    // the sign-in pages link to the public website. A link to a page ANOTHER
    // site serves goes to that site; see site_for_path(). Until the sites are
    // configured with their own addresses they are one site and nothing changes.
    $currentSite = defined('MBCA_SITE') ? (string) MBCA_SITE : 'account';
    $targetSite = site_for_path($path);
    if ($targetSite !== $currentSite && site_url($targetSite) !== site_url($currentSite)) {
        return site_url($targetSite, $path);
    }
    if (defined('MBCA_SITE')) {
        return '/' . $path;
    }

    if (APP_URL !== '') {
        return APP_URL . ($path !== '' ? '/' . $path : '');
    }

    return '/' . $path;
}

/**
 * Which site serves a page: 'website' for the public pages, 'work' for the
 * work portal's pages, otherwise 'account'. Paths are the same on both sites (admin/tickets.php is
 * admin/tickets.php on work.mbca.com.np), so moving a page between the two is
 * one line here.
 */
function site_for_path(string $path): string
{
    static $workPages = [
        'admin/workspace.php' => true,
        'platform/work.php' => true,
        'admin/tickets.php' => true,
        'admin/hr.php' => true,
        'admin/messages.php' => true,
        'admin/service-agreements.php' => true,
        'admin/agreement-builder.php' => true,
        'admin/export-agreement.php' => true,
        'admin/export-contract.php' => true,
        'admin/manage-clients.php' => true,
        'dashboard.php' => true,
        'attachment-download.php' => true,
        'message-reply.php' => true,
        'approve-leave.php' => true,
    ];
    // Sign-in and the small pages around it. Each portal site has its own
    // session, so each serves these itself: a link to one stays on the site.
    static $everySitePages = [
        'login.php' => true,
        'logout.php' => true,
        'admin/logout.php' => true,
        'two-factor.php' => true,
        'forgot-password.php' => true,
        'reset-password.php' => true,
        'change-password.php' => true,
        'set-date-mode.php' => true,
        'i18n-dict.php' => true,
        'my-profile.php' => true,
        'my-payslips.php' => true,
        'search.php' => true,
        'admin/profile.php' => true,
        'activate-company.php' => true,
    ];
    static $websitePages = [
        'contact.php' => true,
        'team.php' => true,
        'privacy-policy.php' => true,
        'terms-of-service.php' => true,
    ];

    $page = ltrim((string) preg_replace('/[?#].*$/s', '', $path), '/');
    if ($page !== '' && !str_ends_with($page, '.php') && !str_ends_with($page, '/') && !str_contains(basename($page), '.')) {
        $page .= '.php';
    }
    if (isset($everySitePages[$page])) {
        $here = current_site();
        return $here === 'website' ? 'account' : $here;
    }
    if (isset($workPages[$page]) || str_starts_with($page, 'staff/')) {
        return 'work';
    }
    // The Super Admin's control panel: every platform screen but the Work Portal.
    if (str_starts_with($page, 'platform/') || $page === 'admin/companies.php' || $page === 'admin/insights.php') {
        return 'admin';
    }
    if (isset($websitePages[$page]) || preg_match('#^(about|services|insights|team|contact)(/|\.php$)#', $page)) {
        return 'website';
    }

    return 'account';
}

/**
 * What a page may load, and where its forms may post. Sent from here rather
 * than .htaccess because only the core knows the three sites' addresses: the
 * accounting and work sites post to each other (company switch, date mode,
 * search, a forwarded form), and 'self' alone would make the browser block it.
 * A site can send its own policy after bootstrap; header() replaces this one.
 *
 * 'unsafe-inline' stays for the inline <script> and style="" the pages carry.
 */
function send_content_security_policy(): void
{
    if (PHP_SAPI === 'cli' || headers_sent()) {
        return;
    }
    $siblings = [];
    foreach ([WEBSITE_URL, ACCOUNT_URL, WORK_URL] as $siteUrl) {
        if (preg_match('#^https?://[^/]+#i', (string) $siteUrl, $originMatch)) {
            $siblings[strtolower($originMatch[0])] = true;
        }
    }
    $others = $siblings !== [] ? ' ' . implode(' ', array_keys($siblings)) : '';
    header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline'; "
        . "style-src 'self' 'unsafe-inline'; img-src 'self' data: blob:" . $others . '; '
        . "font-src 'self' data:; connect-src 'self'; object-src 'none'; base-uri 'self'; "
        . "form-action 'self'" . $others . "; frame-ancestors 'self'");
}

/**
 * Old bookmarks and stray links: a page opened on the wrong site is sent on to
 * the site that serves it, query string and all (an About page on the
 * accounting address goes to the website, Tickets goes to the work portal, a
 * ledger opened on the work portal goes to accounting). A form post keeps its
 * method and body (307). Nothing happens while the sites share one address,
 * which is how the live server runs until the switch-over.
 *
 * Runs on the accounting and work sites; the website handles its own.
 */
function forward_to_owning_site(): void
{
    if (PHP_SAPI === 'cli') {
        return;
    }
    $currentSite = defined('MBCA_SITE') ? (string) MBCA_SITE : 'account';
    if ($currentSite === 'website') {
        return;
    }
    $page = ltrim((string) ($_SERVER['SCRIPT_NAME'] ?? ''), '/');
    // .htaccess hands every address with no file of its own to index.php, so
    // for index.php judge by the address that was actually asked for.
    if ($page === 'index.php') {
        $page = ltrim(rawurldecode((string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH)), '/');
    }
    if ($page === '' || $page === 'index.php') {
        return;
    }
    $targetSite = site_for_path($page);
    if ($targetSite === $currentSite || site_url($targetSite) === site_url($currentSite)) {
        return;
    }
    $query = (string) ($_SERVER['QUERY_STRING'] ?? '');
    $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    header('Location: ' . site_url($targetSite, $page . ($query !== '' ? '?' . $query : '')), true, in_array($method, ['GET', 'HEAD'], true) ? 302 : 307);
    exit;
}

/**
 * An absolute link into one of the three sites: 'website', 'account' or 'work'.
 * Use it wherever a page on one site links to a page on another, such as the
 * website's Login button or a team photo uploaded through the admin side.
 */
function site_url(string $site, string $path = ''): string
{
    $base = match ($site) {
        'website' => WEBSITE_URL,
        'account' => ACCOUNT_URL,
        'work' => WORK_URL,
        'admin' => ADMIN_URL,
        default => throw new InvalidArgumentException('Unknown site: ' . $site),
    };
    $path = ltrim($path, '/');

    return $base . ($path !== '' ? '/' . $path : ($base === '' ? '/' : ''));
}

/**
 * A stylesheet or script URL stamped with the file's own modified time.
 *
 * These used to carry a hand-typed date — app.css?v=20260728 — which works
 * exactly as long as somebody remembers to change it. Nobody does, every time.
 * A stylesheet is edited, the stamp stays, and every browser that has been to
 * the site keeps the old copy: the change is live on the server, invisible in
 * the room, and the next hour goes on wondering why the fix did nothing.
 *
 * The mtime cannot be forgotten. rsync -a preserves it on deploy, so the stamp
 * changes on exactly the files that changed and no others — caches keep what
 * they should and drop what they must.
 */
function asset_url(string $path): string
{
    $path = ltrim($path, '/');
    // Every site serves its assets from its own document root. Accounting too:
    // since the split its root is ~/account.mbca.com.np, while ../public_html
    // is the website's, whose stamp never changes when accounting deploys,
    // so browsers and Cloudflare kept an old stylesheet.
    $webRoot = ($_SERVER['DOCUMENT_ROOT'] ?? '') !== ''
        ? rtrim((string) $_SERVER['DOCUMENT_ROOT'], '/\\')
        : __DIR__ . '/../public_html';
    $absolute = $webRoot . '/' . $path;
    // Root-relative, exactly as the hand-stamped links were: an absolute URL
    // here would break every asset the moment APP_URL is wrong, and the stamp
    // is the only thing that needed fixing.
    $stamp = is_file($absolute) ? (string) filemtime($absolute) : (string) time();

    return '/' . $path . '?v=' . $stamp;
}

function redirect(string $path): never
{
    header('Location: ' . url($path));
    exit;
}

function flash(string $key, mixed $value = null): mixed
{
    if ($value !== null) {
        $_SESSION['flash'][$key] = $value;

        return null;
    }

    if (!isset($_SESSION['flash'][$key])) {
        return null;
    }

    $message = $_SESSION['flash'][$key];
    unset($_SESSION['flash'][$key]);

    return $message;
}

/**
 * Renders flashed success and error messages.
 */
function display_flash_messages(): void
{
    $error = flash('error');
    if ($error) {
        echo '<div class="alert alert-danger">' . $error . '</div>';
    }

    $success = flash('success');
    if ($success) {
        echo '<div class="alert alert-success">' . $success . '</div>';
    }

    // You can add other types like 'info' or 'warning' here
    $info = flash('info');
    if ($info) {
        echo '<div class="alert alert-info">' . $info . '</div>';
    }
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['csrf_token'];
}

function verify_csrf(): void
{
    $token = $_POST['csrf_token'] ?? '';

    if (!hash_equals(csrf_token(), (string) $token)) {
        // The page was opened under an earlier sign-in (signed out, timed out,
        // or signed in as someone else in another tab). Nothing is processed.
        // A person gets the page back with a plain message instead of a bare
        // error; scripts still get status 419.
        $wantsJson = str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json')
            || strtolower((string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest';
        if (!$wantsJson && !headers_sent()) {
            $signedIn = !empty($_SESSION['user_id']);
            flash('error', $signedIn
                ? 'This page was out of date, so nothing was changed. Please try again.'
                : 'Your sign-in had ended, so nothing was changed. Please sign in and try again.');
            $back = '';
            $referer = (string) ($_SERVER['HTTP_REFERER'] ?? '');
            $refererParts = $referer !== '' ? parse_url($referer) : false;
            if (is_array($refererParts) && strcasecmp((string) ($refererParts['host'] ?? ''), (string) parse_url('//' . ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST)) === 0) {
                $back = ($refererParts['path'] ?? '/') . (isset($refererParts['query']) ? '?' . $refererParts['query'] : '');
            }
            if ($back === '' || !str_starts_with($back, '/') || str_starts_with($back, '//')) {
                $back = $signedIn ? '/' : '/login.php';
            }
            header('Location: ' . $back, true, 303);
            exit;
        }
        http_response_code(419);
        exit('Invalid CSRF token.');
    }
}

function table_exists(string $tableName): bool
{
    static $cache = [];

    if (array_key_exists($tableName, $cache)) {
        return $cache[$tableName];
    }

    try {
        $stmt = db()->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = :db_name AND table_name = :table_name');
        $stmt->execute([
            'db_name' => DB_NAME,
            'table_name' => $tableName,
        ]);

        $cache[$tableName] = (int) $stmt->fetchColumn() > 0;
    } catch (Throwable $exception) {
        $cache[$tableName] = false;
    }

    return $cache[$tableName];
}

function column_exists(string $tableName, string $columnName): bool
{
    static $cache = [];
    $key = $tableName . '.' . $columnName;

    if (array_key_exists($key, $cache)) {
        return $cache[$key];
    }

    try {
        $stmt = db()->prepare('SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = :db_name AND table_name = :table_name AND column_name = :column_name');
        $stmt->execute([
            'db_name' => DB_NAME,
            'table_name' => $tableName,
            'column_name' => $columnName,
        ]);

        $cache[$key] = (int) $stmt->fetchColumn() > 0;
    } catch (Throwable $exception) {
        $cache[$key] = false;
    }

    return $cache[$key];
}

function client_code_prefix(string $clientName): string
{
    $normalized = preg_replace('/[^A-Za-z0-9\s]/', ' ', $clientName) ?? '';
    $words = preg_split('/\s+/', trim($normalized)) ?: [];
    $ignored = ['and', 'of', 'the', 'for', 'in', 'on', 'at', 'by', 'a', 'an'];
    $prefix = '';

    foreach ($words as $word) {
        $word = trim($word);
        if ($word === '' || in_array(strtolower($word), $ignored, true)) {
            continue;
        }
        $prefix .= strtoupper($word[0]);
    }

    return $prefix !== '' ? substr($prefix, 0, 10) : 'CL';
}

function generate_client_code(string $clientName): string
{
    $prefix = client_code_prefix($clientName);

    for ($attempt = 0; $attempt < 10; $attempt++) {
        $stmt = db()->prepare('
            SELECT client_code
            FROM client_profiles
            WHERE client_code LIKE :prefix
            ORDER BY client_code DESC
            LIMIT 1
            FOR UPDATE
        ');
        $stmt->execute(['prefix' => $prefix . '-%']);
        $lastCode = (string) ($stmt->fetchColumn() ?: '');
        $nextNumber = 1;

        if (preg_match('/-(\d+)$/', $lastCode, $matches)) {
            $nextNumber = (int) $matches[1] + 1;
        }

        $candidate = $prefix . '-' . str_pad((string) $nextNumber, 3, '0', STR_PAD_LEFT);
        $exists = db()->prepare('SELECT COUNT(*) FROM client_profiles WHERE client_code = :code');
        $exists->execute(['code' => $candidate]);

        if ((int) $exists->fetchColumn() === 0) {
            return $candidate;
        }
    }

    return $prefix . '-' . strtoupper(bin2hex(random_bytes(3)));
}

function upload_image_file(string $field, string $directory, ?string $existingPath = null): ?string
{
    if (!isset($_FILES[$field]) || !is_array($_FILES[$field]) || (int) ($_FILES[$field]['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return $existingPath;
    }

    if ((int) ($_FILES[$field]['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) {
        throw new RuntimeException('Image upload failed.');
    }

    $tmpPath = (string) ($_FILES[$field]['tmp_name'] ?? '');
    $size = (int) ($_FILES[$field]['size'] ?? 0);

    if ($size <= 0 || $size > 2 * 1024 * 1024 || !is_uploaded_file($tmpPath)) {
        throw new RuntimeException('Upload an image under 2 MB.');
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = (string) $finfo->file($tmpPath);
    $extensions = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];

    if (!isset($extensions[$mime])) {
        throw new RuntimeException('Only JPG, PNG, and WEBP images are allowed.');
    }

    $uploadDir = __DIR__ . '/../public_html/' . trim($directory, '/');
    if (!is_dir($uploadDir) && !mkdir($uploadDir, 0775, true) && !is_dir($uploadDir)) {
        throw new RuntimeException('Could not create upload directory.');
    }

    $fileName = $field . '-' . date('YmdHis') . '-' . bin2hex(random_bytes(4)) . '.' . $extensions[$mime];
    $targetPath = $uploadDir . '/' . $fileName;

    if (!move_uploaded_file($tmpPath, $targetPath)) {
        throw new RuntimeException('Could not save uploaded image.');
    }

    return trim($directory, '/') . '/' . $fileName;
}

function active_industries(): array
{
    if (!table_exists('industries')) {
        return [];
    }

    return db()->query('SELECT * FROM industries WHERE is_active = 1 ORDER BY name ASC')->fetchAll() ?: [];
}

function active_service_provider_entities(): array
{
    if (!table_exists('service_provider_entities')) {
        return [];
    }

    return db()->query('SELECT * FROM service_provider_entities WHERE is_active = 1 ORDER BY name ASC')->fetchAll() ?: [];
}

function client_service_provider_ids(int $clientId): array
{
    if (!table_exists('client_service_provider_entities')) {
        return [];
    }

    $stmt = db()->prepare('SELECT service_provider_entity_id FROM client_service_provider_entities WHERE client_id = :client_id');
    $stmt->execute(['client_id' => $clientId]);

    return array_map('intval', array_column($stmt->fetchAll(), 'service_provider_entity_id'));
}

function sync_client_service_providers(int $clientId, array $entityIds): void
{
    if (!table_exists('client_service_provider_entities')) {
        return;
    }

    $entityIds = array_values(array_unique(array_filter(array_map('intval', $entityIds), static fn (int $id): bool => $id > 0)));
    $delete = db()->prepare('DELETE FROM client_service_provider_entities WHERE client_id = :client_id');
    $delete->execute(['client_id' => $clientId]);

    if ($entityIds === []) {
        return;
    }

    $check = db()->prepare('SELECT id FROM service_provider_entities WHERE id = :id AND is_active = 1 LIMIT 1');
    $insert = db()->prepare('INSERT IGNORE INTO client_service_provider_entities (client_id, service_provider_entity_id) VALUES (:client_id, :entity_id)');

    foreach ($entityIds as $entityId) {
        $check->execute(['id' => $entityId]);
        if (!$check->fetch()) {
            continue;
        }

        $insert->execute([
            'client_id' => $clientId,
            'entity_id' => $entityId,
        ]);
    }
}

function client_service_provider_names(int $clientId): string
{
    if (!table_exists('client_service_provider_entities')) {
        return '';
    }

    $stmt = db()->prepare('
        SELECT spe.name
        FROM client_service_provider_entities cspe
        INNER JOIN service_provider_entities spe ON spe.id = cspe.service_provider_entity_id
        WHERE cspe.client_id = :client_id
        ORDER BY spe.name ASC
    ');
    $stmt->execute(['client_id' => $clientId]);

    return implode(', ', array_column($stmt->fetchAll(), 'name'));
}

/**
 * Return linked service-provider names for several clients in one query.
 *
 * @param array<int, int|string> $clientIds
 * @return array<int, string>
 */
function client_service_provider_names_by_client(array $clientIds): array
{
    $clientIds = array_values(array_unique(array_filter(
        array_map('intval', $clientIds),
        static fn (int $clientId): bool => $clientId > 0
    )));

    if ($clientIds === []) {
        return [];
    }
    if (!table_exists('client_service_provider_entities')
        || !table_exists('service_provider_entities')) {
        return [];
    }

    $placeholders = implode(',', array_fill(0, count($clientIds), '?'));
    $stmt = db()->prepare(
        'SELECT cspe.client_id, spe.name
         FROM client_service_provider_entities cspe
         INNER JOIN service_provider_entities spe
             ON spe.id = cspe.service_provider_entity_id
         WHERE cspe.client_id IN (' . $placeholders . ')
         ORDER BY cspe.client_id ASC, spe.name ASC'
    );
    $stmt->execute($clientIds);

    $groupedNames = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $clientId = (int) $row['client_id'];
        $groupedNames[$clientId] ??= [];
        $groupedNames[$clientId][] = (string) $row['name'];
    }

    $result = [];
    foreach ($groupedNames as $clientId => $names) {
        $result[$clientId] = implode(', ', $names);
    }

    return $result;
}
/**
 * A setting, read once per request and then cached.
 *
 * $refresh drops the cache. update_settings() uses it: without that, anything
 * that saves a setting and then reads it back in the SAME request gets the
 * value from before the save — a settings page that redirects afterwards never
 * noticed, but anything acting on what it just wrote silently acted on the old
 * value.
 */
/**
 * A setting, for the company currently open, falling back to the installation.
 *
 * `settings` used to be keyed on setting_key alone: one row for the whole
 * installation, shared by every company on it. So a client's PAN, VAT number,
 * bank account and invoice prefix were not that client's — they were
 * everybody's, and setting one set it for every other set of books.
 *
 * Company 0 is the installation default rather than a company, so a key nobody
 * has overridden answers exactly as it always did. That is why no call site
 * had to change: the signature is the same and the resolution is the same
 * whenever there is nothing company-specific to find.
 *
 * $companyId is worth passing wherever the caller HAS one. A scheduled report,
 * a CLI conversion or one client's books opened from another's screen all run
 * for a company that is not the one in the session, and reading the session
 * there would answer with the wrong client's VAT number.
 */
function setting(string $key, mixed $default = '', bool $refresh = false, ?int $companyId = null): mixed
{
    static $byCompany = [];

    if ($refresh) {
        $byCompany = [];
    }
    if ($companyId === null && function_exists('current_company_id')) {
        $companyId = (int) current_company_id();
    }
    $companyId = max(0, (int) $companyId);

    if (!array_key_exists($companyId, $byCompany)) {
        // Both scopes in one query, the company's own last so it overwrites
        // the installation value as the rows are read.
        $stmt = db()->prepare('SELECT setting_key, setting_value FROM settings
            WHERE company_id IN (0, :cid) ORDER BY company_id ASC');
        $stmt->execute(['cid' => $companyId]);

        $resolved = [];
        foreach ($stmt->fetchAll() as $row) {
            $resolved[$row['setting_key']] = $row['setting_value'];
        }
        $byCompany[$companyId] = $resolved;
    }

    return $key === '' ? '' : ($byCompany[$companyId][$key] ?? $default);
}

function all_settings(): array
{
    $rows = db()->query('SELECT setting_key, setting_value FROM settings ORDER BY setting_key')->fetchAll();
    $settings = [];

    foreach ($rows as $row) {
        $settings[$row['setting_key']] = $row['setting_value'];
    }

    return $settings;
}

/**
 * Save settings for one company, or for the installation when $companyId is 0.
 *
 * Existing callers pass nothing and go on writing the installation default,
 * which is what they have always meant.
 */
function update_settings(array $settings, int $companyId = 0): void
{
    foreach (array_keys($settings) as $key) {
        if ($key === 'company_license' && (!user_is_super_admin() || $companyId <= 0)) throw new RuntimeException('Only the super admin can manage licensing.');
        if (str_starts_with((string)$key, 'company_module_') && (!user_is_super_admin() || $companyId <= 0)) throw new RuntimeException('Only the super admin can change company modules.');
    }
    $companyId = max(0, $companyId);
    $stmt = db()->prepare('INSERT INTO settings (company_id, setting_key, setting_value) VALUES (:company_id, :setting_key, :setting_value) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)');

    foreach ($settings as $key => $value) {
        $stmt->execute([
            'company_id' => $companyId,
            'setting_key' => (string) $key,
            'setting_value' => (string) $value,
        ]);
    }

    // Drop the read cache, so anything acting on a setting later in this same
    // request acts on what was just saved rather than on what it replaced.
    setting('', '', true);
}

function plans(bool $onlyActive = true): array
{
    $sql = 'SELECT * FROM plans';
    if ($onlyActive) {
        $sql .= ' WHERE is_active = 1';
    }
    $sql .= ' ORDER BY sort_order ASC, id ASC';

    return db()->query($sql)->fetchAll();
}

function plan_by_id(int $id): ?array
{
    $stmt = db()->prepare('SELECT * FROM plans WHERE id = :id LIMIT 1');
    $stmt->execute(['id' => $id]);

    $plan = $stmt->fetch();

    return $plan ?: null;
}

function plan_by_slug(string $slug): ?array
{
    $stmt = db()->prepare('SELECT * FROM plans WHERE slug = :slug LIMIT 1');
    $stmt->execute(['slug' => $slug]);

    $plan = $stmt->fetch();

    return $plan ?: null;
}

function order_by_id(int $id): ?array
{
    $stmt = db()->prepare('SELECT o.*, p.name AS plan_name, p.slug AS plan_slug FROM orders o INNER JOIN plans p ON p.id = o.plan_id WHERE o.id = :id LIMIT 1');
    $stmt->execute(['id' => $id]);

    $order = $stmt->fetch();

    return $order ?: null;
}

function order_invoice_number(int $orderId): string
{
    return 'INV-' . str_pad((string) $orderId, 6, '0', STR_PAD_LEFT);
}

function order_can_be_viewed(array $order): bool
{
    $user = current_user();

    if ($user && $user['role'] === 'admin') {
        return true;
    }

    if ($user && (int) $order['user_id'] === (int) $user['id']) {
        return true;
    }

    $sessionOrderId = (int) ($_SESSION['last_order_id'] ?? 0);

    return $sessionOrderId > 0 && $sessionOrderId === (int) $order['id'];
}

function payment_settings(): array
{
    return [
        'mode' => (string) setting('payment_mode', 'manual'),
        'label' => (string) setting('payment_label', 'Manual payment / bank transfer'),
        'bank_name' => (string) setting('bank_name', ''),
        'bank_account_name' => (string) setting('bank_account_name', ''),
        'bank_account_number' => (string) setting('bank_account_number', ''),
        'bank_branch' => (string) setting('bank_branch', ''),
        'payment_note' => (string) setting('payment_note', ''),
        'stripe_checkout_url' => (string) setting('stripe_checkout_url', ''),
        'paypal_checkout_url' => (string) setting('paypal_checkout_url', ''),
    ];
}

/**
 * The single source of truth for payment methods across the app: the built-in
 * manual methods (cash / bank transfer / cheque) plus each online gateway the
 * company has enabled in Settings -> Payments. Used to populate every
 * "payment method" dropdown so they all reflect one configuration.
 */
function payment_methods(int $companyId = 0): array
{
    $methods = [
        ['key' => 'cash', 'label' => 'Cash'],
        ['key' => 'bank_transfer', 'label' => 'Bank Transfer'],
        ['key' => 'cheque', 'label' => 'Cheque'],
    ];
    if ($companyId > 0 && table_exists('payment_gateways')) {
        $labels = ['esewa' => 'eSewa', 'khalti' => 'Khalti', 'fonepay' => 'Fonepay', 'stripe' => 'Stripe'];
        try {
            $stmt = db()->prepare('SELECT provider FROM payment_gateways WHERE company_id = :cid AND enabled = 1');
            $stmt->execute(['cid' => $companyId]);
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $provider) {
                $methods[] = ['key' => (string) $provider, 'label' => $labels[(string) $provider] ?? ucfirst((string) $provider)];
            }
        } catch (Throwable $e) {
            // gateways table may not exist yet on older installs — manual methods still returned
        }
    }
    return $methods;
}

/**
 * Render a "payment method" field: a dropdown of the configured methods plus an
 * "Other (type it)" option that reveals a free-text box. A hidden input carries
 * the chosen value under $name so existing handlers keep reading $_POST[$name]
 * unchanged. The wiring JS is emitted once per request.
 */
function payment_method_field(int $companyId, string $current = '', string $name = 'payment_method', string $labelText = 'Payment method'): string
{
    static $jsEmitted = false;
    $methods = payment_methods($companyId);
    $known = false;
    foreach ($methods as $m) {
        if ($current !== '' && strcasecmp($current, (string) $m['label']) === 0) {
            $known = true;
            break;
        }
    }
    $html = '<div class="pm-field">';
    $html .= '<label>' . e($labelText) . '<select class="pm-select">';
    foreach ($methods as $m) {
        $sel = ($known && strcasecmp($current, (string) $m['label']) === 0) ? ' selected' : '';
        $html .= '<option value="' . e((string) $m['label']) . '"' . $sel . '>' . e((string) $m['label']) . '</option>';
    }
    $html .= '<option value="__other__"' . ($known ? '' : ($current !== '' ? ' selected' : '')) . '>Other (type it)</option>';
    $html .= '</select></label>';
    $html .= '<input type="text" class="pm-other" placeholder="Enter payment method" value="' . ($known ? '' : e($current)) . '" style="' . ($known || $current === '' ? 'display:none' : '') . '">';
    $html .= '<input type="hidden" name="' . e($name) . '" class="pm-hidden" value="' . e($current) . '">';
    $html .= '</div>';
    if (!$jsEmitted) {
        $jsEmitted = true;
        $html .= '<script>document.addEventListener("DOMContentLoaded",function(){'
            . 'document.querySelectorAll(".pm-field").forEach(function(f){'
            . 'var s=f.querySelector(".pm-select"),o=f.querySelector(".pm-other"),h=f.querySelector(".pm-hidden");'
            . 'if(!s||!o||!h)return;'
            . 'function sync(){if(s.value==="__other__"){o.style.display="";h.value=o.value;}else{o.style.display="none";h.value=s.value;}}'
            . 's.addEventListener("change",sync);o.addEventListener("input",function(){h.value=o.value;});sync();'
            . '});});</script>';
    }
    return $html;
}

function companies_list(bool $onlyActive = true): array
{
    if (!table_exists('companies')) {
        return [];
    }

    $sql = 'SELECT * FROM companies';
    if ($onlyActive) {
        $sql .= ' WHERE is_active = 1';
    }
    $sql .= ' ORDER BY name ASC';

    return db()->query($sql)->fetchAll();
}

function company_by_id(int $companyId): ?array
{
    if (!table_exists('companies')) {
        return null;
    }

    // Read once per request. Any write empties the cache automatically -- see
    // DbRequestCache in app/database.php -- so this cannot serve a company
    // that has since been renamed or deactivated in the same request.
    return DbRequestCache::get('companies', 'company:' . $companyId, static function () use ($companyId): ?array {
        $stmt = db()->prepare('SELECT * FROM companies WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $companyId]);
        $row = $stmt->fetch();

        return $row ?: null;
    });
}

function company_by_code(string $code): ?array
{
    if (!table_exists('companies')) {
        return null;
    }

    $stmt = db()->prepare('SELECT * FROM companies WHERE code = :code LIMIT 1');
    $stmt->execute(['code' => strtoupper(trim($code))]);
    $row = $stmt->fetch();

    return $row ?: null;
}

function child_companies_for_company(int $companyId, bool $onlyActive = true): array
{
    if ($companyId <= 0 || !table_exists('companies')) {
        return [];
    }

    $sql = 'SELECT * FROM companies WHERE parent_company_id = :company_id';
    if ($onlyActive) {
        $sql .= ' AND is_active = 1';
    }
    $sql .= ' ORDER BY name ASC';

    $stmt = db()->prepare($sql);
    $stmt->execute(['company_id' => $companyId]);

    return $stmt->fetchAll();
}

function fiscal_years_for_company(int $companyId, bool $onlyActive = true): array
{
    if (!table_exists('fiscal_years')) {
        return [];
    }

    $sql = 'SELECT * FROM fiscal_years WHERE company_id = :company_id';
    if ($onlyActive) {
        $sql .= ' AND is_active = 1';
    }
    $sql .= ' ORDER BY start_date DESC';

    $stmt = db()->prepare($sql);
    $stmt->execute(['company_id' => $companyId]);

    return $stmt->fetchAll();
}

function fiscal_year_by_id(int $fiscalYearId): ?array
{
    if (!table_exists('fiscal_years')) {
        return null;
    }

    // The voucher register asked this twenty-three times for one year.
    return DbRequestCache::get('fiscal_years', 'fiscal_year:' . $fiscalYearId, static function () use ($fiscalYearId): ?array {
        $stmt = db()->prepare('SELECT * FROM fiscal_years WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $fiscalYearId]);
        $row = $stmt->fetch();

        return $row ?: null;
    });
}

function set_context(int $companyId, int $fiscalYearId): void
{
    $_SESSION['company_id'] = $companyId;
    $_SESSION['fiscal_year_id'] = $fiscalYearId;
    // Remember the user's viewing selection PER COMPANY so switching between
    // companies restores each one's last-used fiscal year independently.
    // This is the user's selection for viewing — it never changes the
    // company-wide default (that's set_default_fiscal_year()).
    if ($fiscalYearId > 0) {
        $_SESSION['fy_selection'][$companyId] = $fiscalYearId;
    }
}

/**
 * The fiscal year the user last selected for this company (validated), or 0.
 */
function remembered_fiscal_year_id(int $companyId): int
{
    $remembered = (int) ($_SESSION['fy_selection'][$companyId] ?? 0);
    if ($remembered <= 0) {
        return 0;
    }
    $fy = fiscal_year_by_id($remembered);
    return ($fy && (int) $fy['company_id'] === $companyId) ? $remembered : 0;
}

// ---------------------------------------------------------------------------
// Fiscal-year lifecycle service. One canonical AD date pair (start_date /
// end_date) drives every comparison; BS labels are display-only.
// ---------------------------------------------------------------------------

/** Lifecycle status with a safe default for pre-migration rows. */
function fiscal_year_status(array $fiscalYear): string
{
    $status = (string) ($fiscalYear['status'] ?? '');
    return in_array($status, ['upcoming', 'open', 'closed', 'locked'], true) ? $status : 'open';
}

/** The company's fiscal year whose range contains the date, or null. */
function fiscal_year_for_date(int $companyId, string $date): ?array
{
    if ($companyId <= 0 || !table_exists('fiscal_years')) {
        return null;
    }
    $stmt = db()->prepare('SELECT * FROM fiscal_years WHERE company_id = :cid AND :d BETWEEN start_date AND end_date ORDER BY is_default DESC, start_date DESC LIMIT 1');
    $stmt->execute(['cid' => $companyId, 'd' => $date]);
    $row = $stmt->fetch();
    return $row ?: null;
}

/**
 * Why the proposed period is invalid for this company, or null when valid.
 * Overlap rule: new_start <= existing_end AND new_end >= existing_start,
 * scoped by company — different companies may use identical periods.
 */
function fiscal_year_overlap_error(int $companyId, string $startDate, string $endDate, int $excludeId = 0): ?string
{
    $valid = static fn (string $d): bool => DateTimeImmutable::createFromFormat('Y-m-d', $d) instanceof DateTimeImmutable
        && DateTimeImmutable::createFromFormat('Y-m-d', $d)->format('Y-m-d') === $d;
    if (!$valid($startDate) || !$valid($endDate)) {
        return 'Start and end dates must be valid calendar dates (YYYY-MM-DD).';
    }
    if ($startDate >= $endDate) {
        return 'The start date must be before the end date.';
    }
    $stmt = db()->prepare('SELECT label, start_date, end_date FROM fiscal_years WHERE company_id = :cid AND id <> :exclude AND :new_start <= end_date AND :new_end >= start_date LIMIT 1');
    $stmt->execute(['cid' => $companyId, 'exclude' => $excludeId, 'new_start' => $startDate, 'new_end' => $endDate]);
    $clash = $stmt->fetch();
    if ($clash) {
        return 'The period ' . $startDate . ' to ' . $endDate . ' overlaps fiscal year "' . $clash['label'] . '" (' . $clash['start_date'] . ' to ' . $clash['end_date'] . '). Fiscal years of one company must not overlap.';
    }
    return null;
}

/**
 * Creates a fiscal year with overlap protection and race-safe single-default,
 * inside one transaction (the company row lock serializes concurrent creates).
 *
 * @return array{ok: bool, error: ?string, id: int}
 */
function create_fiscal_year(int $companyId, string $label, string $startDate, string $endDate, bool $isDefault, ?int $actorId = null): array
{
    if ($companyId <= 0 || trim($label) === '') {
        return ['ok' => false, 'error' => 'Company and fiscal year label are required.', 'id' => 0];
    }
    try {
        db()->beginTransaction();
        // Serialize per company so two simultaneous requests cannot create
        // overlapping periods or two defaults.
        db()->prepare('SELECT id FROM companies WHERE id = :cid FOR UPDATE')->execute(['cid' => $companyId]);

        $overlapError = fiscal_year_overlap_error($companyId, $startDate, $endDate);
        if ($overlapError !== null) {
            db()->rollBack();
            return ['ok' => false, 'error' => $overlapError, 'id' => 0];
        }
        // Continuity: fiscal years must form an unbroken chain — the previous
        // year's closing IS the next year's opening, so a new year has to
        // touch an existing one (start = an existing end + 1 day, or end = an
        // existing start − 1 day). Filling a legacy gap satisfies both sides.
        // The company's very first year is free to start anywhere.
        $neighborStmt = db()->prepare('SELECT start_date, end_date FROM fiscal_years WHERE company_id = :cid');
        $neighborStmt->execute(['cid' => $companyId]);
        $neighbors = $neighborStmt->fetchAll();
        if ($neighbors !== []) {
            $adjacent = false;
            $latestEnd = null;
            foreach ($neighbors as $neighbor) {
                $afterNeighbor = date('Y-m-d', strtotime((string) $neighbor['end_date'] . ' +1 day'));
                $beforeNeighbor = date('Y-m-d', strtotime((string) $neighbor['start_date'] . ' -1 day'));
                if ($startDate === $afterNeighbor || $endDate === $beforeNeighbor) {
                    $adjacent = true;
                }
                if ($latestEnd === null || (string) $neighbor['end_date'] > $latestEnd) {
                    $latestEnd = (string) $neighbor['end_date'];
                }
            }
            if (!$adjacent) {
                db()->rollBack();
                return ['ok' => false, 'error' => 'Fiscal years must be continuous — the new year must start the day after an existing year ends (e.g. ' . date('Y-m-d', strtotime($latestEnd . ' +1 day')) . ') or end the day before one starts. Gaps between years are not allowed.', 'id' => 0];
            }
        }
        $duplicateLabel = db()->prepare('SELECT COUNT(*) FROM fiscal_years WHERE company_id = :cid AND label = :label');
        $duplicateLabel->execute(['cid' => $companyId, 'label' => trim($label)]);
        if ((int) $duplicateLabel->fetchColumn() > 0) {
            db()->rollBack();
            return ['ok' => false, 'error' => 'A fiscal year named "' . trim($label) . '" already exists for this company.', 'id' => 0];
        }

        if ($isDefault) {
            db()->prepare('UPDATE fiscal_years SET is_default = 0 WHERE company_id = :cid')->execute(['cid' => $companyId]);
        }
        $hasLifecycle = column_exists('fiscal_years', 'status');
        $status = $startDate > date('Y-m-d') ? 'upcoming' : 'open';
        $sql = 'INSERT INTO fiscal_years (company_id, label, start_date, end_date, is_active, is_default'
            . ($hasLifecycle ? ', status, created_by' : '')
            . ') VALUES (:cid, :label, :start_date, :end_date, 1, :is_default'
            . ($hasLifecycle ? ', :status, :created_by' : '') . ')';
        $params = [
            'cid' => $companyId, 'label' => trim($label),
            'start_date' => $startDate, 'end_date' => $endDate,
            'is_default' => $isDefault ? 1 : 0,
        ];
        if ($hasLifecycle) {
            $params['status'] = $status;
            $params['created_by'] = $actorId ?: null;
        }
        db()->prepare($sql)->execute($params);
        $newId = (int) db()->lastInsertId();
        db()->commit();
        log_activity('fiscal_year', $newId, 'created', 'Fiscal year "' . trim($label) . '" (' . $startDate . ' to ' . $endDate . ', ' . $status . ($isDefault ? ', default' : '') . ') created.', $actorId);
        return ['ok' => true, 'error' => null, 'id' => $newId];
    } catch (Throwable $exception) {
        if (db()->inTransaction()) {
            db()->rollBack();
        }
        return ['ok' => false, 'error' => 'Could not create the fiscal year: ' . $exception->getMessage(), 'id' => 0];
    }
}

/**
 * Makes one fiscal year the company-wide default — transactional, so exactly
 * one default can exist per company even under concurrent requests.
 *
 * @return array{ok: bool, error: ?string}
 */
function set_default_fiscal_year(int $companyId, int $fiscalYearId, ?int $actorId = null): array
{
    try {
        db()->beginTransaction();
        db()->prepare('SELECT id FROM companies WHERE id = :cid FOR UPDATE')->execute(['cid' => $companyId]);
        $fyStmt = db()->prepare('SELECT * FROM fiscal_years WHERE id = :id AND company_id = :cid LIMIT 1');
        $fyStmt->execute(['id' => $fiscalYearId, 'cid' => $companyId]);
        $fy = $fyStmt->fetch();
        if (!$fy) {
            db()->rollBack();
            return ['ok' => false, 'error' => 'Fiscal year not found for this company.'];
        }
        db()->prepare('UPDATE fiscal_years SET is_default = 0 WHERE company_id = :cid')->execute(['cid' => $companyId]);
        $updateSql = 'UPDATE fiscal_years SET is_default = 1' . (column_exists('fiscal_years', 'updated_by') ? ', updated_by = :uid' : '') . ' WHERE id = :id';
        $params = ['id' => $fiscalYearId] + (column_exists('fiscal_years', 'updated_by') ? ['uid' => $actorId ?: null] : []);
        db()->prepare($updateSql)->execute($params);
        db()->commit();
        log_activity('fiscal_year', $fiscalYearId, 'default_changed', 'Fiscal year "' . $fy['label'] . '" set as the company default.', $actorId);
        return ['ok' => true, 'error' => null];
    } catch (Throwable $exception) {
        if (db()->inTransaction()) {
            db()->rollBack();
        }
        return ['ok' => false, 'error' => 'Could not change the default fiscal year: ' . $exception->getMessage()];
    }
}

/**
 * Why a transaction dated $date cannot post into this fiscal year, or null.
 * Covers: date outside the year's range, lifecycle status, and the cutoff
 * date (fiscal_period_locks). The error names the date, the year, and its
 * allowed range so the user can see exactly why posting was rejected.
 */
function fiscal_year_posting_blocker(array $fiscalYear, string $date): ?string
{
    $label = (string) ($fiscalYear['label'] ?? '#' . (int) ($fiscalYear['id'] ?? 0));
    $start = (string) ($fiscalYear['start_date'] ?? '');
    $end = (string) ($fiscalYear['end_date'] ?? '');
    $status = fiscal_year_status($fiscalYear);
    if ($status === 'closed' || $status === 'locked') {
        return 'Fiscal year ' . $label . ' (' . $start . ' to ' . $end . ') is ' . $status . ' — accounting changes are not allowed. Reports remain available.';
    }
    if ($status === 'upcoming') {
        return 'Fiscal year ' . $label . ' (' . $start . ' to ' . $end . ') is upcoming — open it before posting transactions.';
    }
    if ($start !== '' && $end !== '' && ($date < $start || $date > $end)) {
        return 'Transaction date ' . $date . ' is outside fiscal year ' . $label . ' (allowed: ' . $start . ' to ' . $end . ').';
    }
    if (is_period_locked((int) ($fiscalYear['company_id'] ?? 0), (int) ($fiscalYear['id'] ?? 0), $date)) {
        $cutoff = period_locked_through((int) ($fiscalYear['company_id'] ?? 0), (int) ($fiscalYear['id'] ?? 0));
        return 'Transaction date ' . $date . ' is on or before the cutoff date ' . (string) $cutoff . ' of fiscal year ' . $label . ' — the period is locked.';
    }
    return null;
}

function set_selected_company(int $companyId): void
{
    $_SESSION['selected_company_id'] = $companyId;
}

function selected_company_id(): int
{
    return (int) ($_SESSION['selected_company_id'] ?? 0);
}

function clear_selected_company(): void
{
    unset($_SESSION['selected_company_id']);
}

function mark_company_pin_verified(int $companyId): void
{
    $_SESSION['verified_company_id'] = $companyId;
}

function verified_company_id(): int
{
    return (int) ($_SESSION['verified_company_id'] ?? 0);
}

function clear_company_pin_verification(): void
{
    unset($_SESSION['verified_company_id']);
}

function company_pin_verified(int $companyId): bool
{
    return verified_company_id() === $companyId;
}

function current_company_id(): int
{
    return (int) ($_SESSION['company_id'] ?? 0);
}

function current_fiscal_year_id(): int
{
    return (int) ($_SESSION['fiscal_year_id'] ?? 0);
}

function current_company(): ?array
{
    $companyId = current_company_id();
    if ($companyId <= 0) {
        return null;
    }

    return company_by_id($companyId);
}

function current_fiscal_year(): ?array
{
    $fiscalYearId = current_fiscal_year_id();
    if ($fiscalYearId <= 0) {
        return null;
    }

    return fiscal_year_by_id($fiscalYearId);
}

function company_accounting_preferences_row(?int $companyId = null): ?array
{
    $companyId = $companyId ?? current_company_id();
    if ($companyId <= 0 || !table_exists('company_accounting_preferences')) {
        return null;
    }

    $stmt = db()->prepare('SELECT * FROM company_accounting_preferences WHERE company_id = :company_id LIMIT 1');
    $stmt->execute(['company_id' => $companyId]);
    $row = $stmt->fetch();

    return $row ?: null;
}

function company_accounting_business_type(?int $companyId = null): string
{
    $companyId=$companyId ?? current_company_id();
    if ($companyId>0 && function_exists('company_business_type')) {
        return company_business_workflow(company_business_type($companyId))['legacy_type'];
    }
    $preferences = company_accounting_preferences_row($companyId);
    $businessType = (string) ($preferences['business_type'] ?? 'service');

    return in_array($businessType, ['service', 'trading', 'manufacturing'], true) ? $businessType : 'service';
}

function company_accounting_default_excise_rate(?int $companyId = null): float
{
    $preferences = company_accounting_preferences_row($companyId);
    $rate = (float) ($preferences['default_excise_rate'] ?? 0);

    return max(0.0, min(100.0, $rate));
}

function accounting_business_profile(?string $businessType = null): array
{
    $businessType = in_array((string) $businessType, ['service', 'trading', 'manufacturing'], true)
        ? (string) $businessType
        : company_accounting_business_type();

    $isService = $businessType === 'service';
    $isTrading = $businessType === 'trading';
    $isManufacturing = $businessType === 'manufacturing';

    // This legacy adapter is fed by the platform-controlled five-way profile.
    // Package permissions are still checked separately at each route.
    return [
        'business_type' => $businessType,
        'label' => $isManufacturing ? 'Manufacturing' : ($isTrading ? 'Trading' : 'Service'),
        'show_inventory' => !$isService,
        'show_manufacturing' => $isManufacturing,
        'show_excise' => !$isService,
        'show_quantity_rate' => !$isService,
        'allowed_invoice_sources' => $isService ? ['task','other'] : ($isManufacturing ? ['inventory','manufacturing','other'] : ['inventory','other']),
        'default_invoice_source' => $isService ? 'task' : ($isTrading ? 'inventory' : 'manufacturing'),
        'report_business_slices' => ['all', 'service', 'trading', 'manufacturing'],
    ];
}

function company_pin_hash_by_id(int $companyId): ?string
{
    if ($companyId <= 0 || !table_exists('companies')) {
        return null;
    }

    $stmt = db()->prepare('SELECT admin_pin_hash FROM companies WHERE id = :id LIMIT 1');
    $stmt->execute(['id' => $companyId]);
    $row = $stmt->fetch();

    $hash = (string) ($row['admin_pin_hash'] ?? '');
    return $hash !== '' ? $hash : null;
}

function company_pin_is_set(int $companyId): bool
{
    return company_pin_hash_by_id($companyId) !== null;
}

function handle_company_switch(int $companyId, string $failureUrl, string $successUrl = ''): never
{
    $failureUrl = $failureUrl !== '' ? $failureUrl : 'portal.php';

    if ($companyId <= 0) {
        flash('error', 'Select a company to continue.');
        redirect($failureUrl);
    }

    $company = company_by_id($companyId);
    if (!$company || (int) ($company['is_active'] ?? 0) !== 1) {
        flash('error', 'Selected company is not available.');
        redirect($failureUrl);
    }

    // Authorization gate: the only thing that used to stand between an admin
    // and an arbitrary company was the 4-digit PIN (and if none was set, they
    // were invited to set it). Now membership/hierarchy is checked first, so a
    // service-provider admin cannot open M.Bista's or a rival provider's books.
    if (!user_can_access_company($companyId)) {
        security_event('company_switch', 'denied', 'Attempted to open company #' . $companyId . ' without membership.', $companyId);
        flash('error', 'You are not authorized to open that organization.');
        redirect($failureUrl);
    }

    // Client books companies open PIN-free for admins with direct access, and
    // for staff accountants the Super Admin assigned/granted to that client.
    //
    // Staff ALWAYS take this branch. A client set up from the admin site's
    // Companies page is an ordinary company (is_client_company = 0) with an
    // owner client profile, and staff reach it only through that profile -
    // the branch below is for the firm's own companies, which staff never
    // open from here.
    $switchIsStaff = (string) (current_user()['role'] ?? '') === 'staff';
    if ((int) ($company['is_client_company'] ?? 0) === 1 || $switchIsStaff) {
        // Own books, or books connected by code to a work client. When both
        // rows exist (the company's owner profile and the firm's work client),
        // the firm's row decides the firm's access, so it is preferred - but a
        // staff member is let in by whichever row they were actually assigned.
        $bookProfileWhere = work_connection_ready()
            ? '(books_company_id = :cid OR linked_books_company_id = :cid2)'
            : '(books_company_id = :cid OR :cid2 = 0)';
        $bookProfileStmt = db()->prepare('SELECT * FROM client_profiles WHERE ' . $bookProfileWhere . ' ORDER BY (company_id IS NULL) ASC, id ASC');
        $bookProfileStmt->execute(['cid' => $companyId, 'cid2' => work_connection_ready() ? $companyId : -1]);
        $bookProfile = false;
        $bookAccessLevel = '';
        foreach ($bookProfileStmt->fetchAll() as $candidateProfile) {
            $candidateLevel = client_books_access_level($candidateProfile);
            if ($bookProfile === false) {
                $bookProfile = $candidateProfile;
                $bookAccessLevel = $candidateLevel;
            }
            if (!$switchIsStaff || $candidateLevel !== '') {
                $bookProfile = $candidateProfile;
                $bookAccessLevel = $candidateLevel;
                break;
            }
        }
        if (!in_array($bookAccessLevel, ['direct', 'approval'], true)) {
            flash('error', 'You do not have access to the books of that client.');
            redirect($failureUrl);
        }
        if (!activate_company_context($companyId, true)) {
            flash('error', 'No active fiscal year is available for the books of this client.');
            redirect($failureUrl);
        }
        flash('success', 'Opened full accounting for ' . ($bookProfile['organization_name'] ?? 'client') . '.'
            . ($bookAccessLevel === 'approval' ? ' Entries you make here are sent to the client and admin for approval.' : ''));
        $_SESSION['books_navigation_neutral'] = true;
        redirect($successUrl !== '' ? $successUrl : 'admin/accounting-dashboard.php');
    }

    if ((string) ($company['code'] ?? '') === 'MBAACA') {
        if (!activate_company_context($companyId, true)) {
            flash('error', 'No active fiscal year is available for M.Bista and Associates.');
            redirect($failureUrl);
        }

        flash('success', 'M.Bista superadmin portal opened.');
        $_SESSION['books_navigation_neutral'] = true;
        redirect($successUrl !== '' ? $successUrl : 'admin/index.php');
    }

    if (!activate_company_context($companyId, true)) {
        flash('error', 'No active fiscal year is available for this company.');
        redirect($failureUrl);
    }

    flash('success', 'Opened ' . (string) ($company['name'] ?? 'company') . '.');
    $_SESSION['books_navigation_neutral'] = true;
    redirect($successUrl !== '' ? $successUrl : 'admin/index.php');
}

function verify_company_pin(int $companyId, string $pin): bool
{
    $hash = company_pin_hash_by_id($companyId);
    if ($hash === null) {
        return false;
    }

    return password_verify($pin, $hash);
}

function update_company_pin(int $companyId, string $pin): bool
{
    if ($companyId <= 0 || !table_exists('companies')) {
        return false;
    }

    $stmt = db()->prepare('UPDATE companies SET admin_pin_hash = :admin_pin_hash, admin_pin_reset_token_hash = NULL, admin_pin_reset_expires_at = NULL, admin_pin_reset_used_at = NULL WHERE id = :id');
    return $stmt->execute([
        'admin_pin_hash' => password_hash($pin, PASSWORD_DEFAULT),
        'id' => $companyId,
    ]);
}

function activate_company_context(int $companyId, bool $markVerified = false): bool
{
    company_license_require($companyId);
    $company = company_by_id($companyId);
    if (!$company || (int) ($company['is_active'] ?? 0) !== 1 || !table_exists('fiscal_years')) {
        return false;
    }

    // The user's remembered per-company selection wins over the company
    // default, so switching companies restores each one's last-used year.
    $fiscalYearId = remembered_fiscal_year_id($companyId);
    if ($fiscalYearId <= 0) {
        $fyStmt = db()->prepare('SELECT * FROM fiscal_years WHERE company_id = :company_id AND is_active = 1 ORDER BY is_default DESC, start_date DESC LIMIT 1');
        $fyStmt->execute(['company_id' => $companyId]);
        $fiscalYear = $fyStmt->fetch();
        if (!$fiscalYear) {
            return false;
        }
        $fiscalYearId = (int) $fiscalYear['id'];
    }

    set_selected_company($companyId);
    set_context($companyId, $fiscalYearId);

    if ($markVerified) {
        mark_company_pin_verified($companyId);
    }

    return true;
}

function resolve_default_company_and_fiscal_year(): ?array
{
    if (!table_exists('companies') || !table_exists('fiscal_years')) {
        return null;
    }

    $companyStmt = db()->query('SELECT * FROM companies WHERE is_active = 1 ORDER BY id ASC LIMIT 1');
    $company = $companyStmt->fetch();
    if (!$company) {
        return null;
    }

    $fyStmt = db()->prepare('SELECT * FROM fiscal_years WHERE company_id = :company_id AND is_active = 1 ORDER BY is_default DESC, start_date DESC LIMIT 1');
    $fyStmt->execute(['company_id' => (int) $company['id']]);
    $fiscalYear = $fyStmt->fetch();
    if (!$fiscalYear) {
        return null;
    }

    return [
        'company' => $company,
        'fiscal_year' => $fiscalYear,
    ];
}

function ensure_context_selected(): bool
{
    $company = current_company();
    $fiscalYear = current_fiscal_year();
    if ($company && $fiscalYear && (int) $fiscalYear['company_id'] === (int) $company['id']) {
        return true;
    }

    $default = resolve_default_company_and_fiscal_year();
    if (!$default) {
        return false;
    }

    set_context((int) $default['company']['id'], (int) $default['fiscal_year']['id']);

    return true;
}

function ensure_company_context_selected(): bool
{
    $company = current_company();
    if (!$company) {
        return false;
    }

    $fiscalYear = current_fiscal_year();
    if ($fiscalYear && (int) $fiscalYear['company_id'] === (int) $company['id']) {
        return true;
    }

    if (!table_exists('fiscal_years')) {
        return false;
    }

    $rememberedId = remembered_fiscal_year_id((int) $company['id']);
    if ($rememberedId > 0) {
        set_context((int) $company['id'], $rememberedId);
        return true;
    }

    $stmt = db()->prepare('SELECT * FROM fiscal_years WHERE company_id = :company_id AND is_active = 1 ORDER BY is_default DESC, start_date DESC LIMIT 1');
    $stmt->execute(['company_id' => (int) $company['id']]);
    $fiscalYear = $stmt->fetch();
    if (!$fiscalYear) {
        return false;
    }

    set_context((int) $company['id'], (int) $fiscalYear['id']);

    return true;
}

function require_company_context(): void
{
    if (!ensure_company_context_selected() || !user_can_access_company(current_company_id())) {
        flash('error', 'Select a company to continue.');
        redirect('portal.php');
    }
    company_modules_enforce_request();
}

function admin_totals(): array
{
    return [
        'pending_orders' => (int) db()->query("SELECT COUNT(*) FROM orders WHERE status = 'pending'")->fetchColumn(),
        'paid_orders' => (int) db()->query("SELECT COUNT(*) FROM orders WHERE payment_status = 'paid'")->fetchColumn(),
        'new_contacts' => (int) db()->query("SELECT COUNT(*) FROM contacts WHERE status = 'new'")->fetchColumn(),
        'active_customers' => (int) db()->query("SELECT COUNT(*) FROM users WHERE role = 'customer' AND status = 'active'")->fetchColumn(),
    ];
}

function stats_summary(): array
{
    return [
        'plans' => (int) db()->query('SELECT COUNT(*) FROM plans WHERE is_active = 1')->fetchColumn(),
        'orders' => (int) db()->query('SELECT COUNT(*) FROM orders')->fetchColumn(),
        'contacts' => (int) db()->query('SELECT COUNT(*) FROM contacts')->fetchColumn(),
        'users' => (int) db()->query('SELECT COUNT(*) FROM users')->fetchColumn(),
    ];
}

function recent_orders(int $limit = 5): array
{
    $stmt = db()->prepare('SELECT o.*, p.name AS plan_name FROM orders o INNER JOIN plans p ON p.id = o.plan_id ORDER BY o.created_at DESC LIMIT :limit');
    $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $stmt->execute();

    return $stmt->fetchAll();
}

function orders_for_user(int $userId): array
{
    $stmt = db()->prepare('SELECT o.*, p.name AS plan_name FROM orders o INNER JOIN plans p ON p.id = o.plan_id WHERE o.user_id = :user_id ORDER BY o.created_at DESC');
    $stmt->execute(['user_id' => $userId]);

    return $stmt->fetchAll();
}

function contacts_list(int $limit = 20): array
{
    $stmt = db()->prepare('SELECT * FROM contacts ORDER BY created_at DESC LIMIT :limit');
    $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $stmt->execute();

    return $stmt->fetchAll();
}

function users_list(int $limit = 50): array
{
    $stmt = db()->prepare('SELECT id, name, email, role, status, phone, company, created_at FROM users ORDER BY created_at DESC LIMIT :limit');
    $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $stmt->execute();

    return $stmt->fetchAll();
}

function current_user(): ?array
{
    if (empty($_SESSION['user_id'])) {
        return null;
    }

    // ONCE PER REQUEST, which is what the guard below has always promised.
    // Nineteen calls on one page meant nineteen reads of the same row and
    // nineteen repeats of a lifecycle check whose answer cannot change
    // between them -- "on EVERY request" is satisfied by running it once,
    // not nineteen times.
    //
    // The key carries the session's user id, so logging in or out mid-request
    // misses and re-reads rather than answering as whoever was here before.
    // A user row that CHANGES mid-request -- suspended, sessions revoked --
    // is a write, and a write empties this cache, so the check runs again.
    return DbRequestCache::get('users', 'current_user:' . (int) $_SESSION['user_id'], static function (): ?array {
        return current_user_uncached();
    });
}

/** The read and the lifecycle guard themselves. See current_user(). */
function current_user_uncached(): ?array
{
    $passwordChangeSelect = column_exists('users', 'must_change_password') ? ', must_change_password' : '';
    $accessLevelSelect = column_exists('users', 'access_level') ? ', access_level' : '';
    $sessionsValidSelect = column_exists('users', 'sessions_valid_from') ? ', sessions_valid_from' : '';
    $stmt = db()->prepare('SELECT id, name, email, role, status, company_id, phone, company, created_at' . $passwordChangeSelect . $accessLevelSelect . $sessionsValidSelect . ' FROM users WHERE id = :id LIMIT 1');
    $stmt->execute(['id' => (int) $_SESSION['user_id']]);

    $user = $stmt->fetch();

    if (!$user) {
        unset($_SESSION['user_id']);
        return null;
    }

    // Enforce lifecycle + session revocation on EVERY request, not just at
    // login: a user suspended/deactivated mid-session, or whose sessions were
    // revoked after a permission change, loses access immediately.
    if (!user_status_allows_login($user) || session_is_revoked($user)) {
        $reason = !user_status_allows_login($user) ? 'status:' . ($user['status'] ?? '?') : 'session revoked';
        security_event('session_terminated', 'denied', 'Session ended mid-request (' . $reason . ').', null, (int) $user['id']);
        destroy_session();
        return null;
    }

    return $user;
}

function user_by_email(string $email): ?array
{
    $passwordChangeSelect = column_exists('users', 'must_change_password') ? ', must_change_password' : '';
    // access_level too: sign-in decides from this row whether the user is a
    // Super Admin, and must decide it the same way current_user() does later.
    $accessLevelSelect = column_exists('users', 'access_level') ? ', access_level' : '';
    $stmt = db()->prepare('SELECT id, name, email, password_hash, role, status, company_id, phone, company, created_at' . $passwordChangeSelect . $accessLevelSelect . ' FROM users WHERE email = :email LIMIT 1');
    $stmt->execute(['email' => $email]);

    $user = $stmt->fetch();

    return $user ?: null;
}

function login_user(string $email, string $password, string $companyCode = ''): bool
{
    $user = user_by_email($email);

    if (!$user || !user_status_allows_login($user) || !password_verify($password, $user['password_hash'])) {
        // Record the failure for throttling + the security log, but do not
        // reveal which of the two conditions failed to the caller.
        security_event('login_failed', 'failure', 'Invalid credentials or inactive account.', null, $user['id'] ?? null, $email);
        return false;
    }

    $loginCompanyId = login_company_target($user, $companyCode);
    if ($loginCompanyId === false) {
        security_event('login_failed', 'failure', 'Invalid company credentials.', null, (int)$user['id'], $email);
        // Email and password were right; only the code was not. The sign-in
        // page says so (still throttled like any failed attempt).
        login_failure_reason(login_company_code_reason($user, $companyCode));
        return false;
    }

    // Prevent session fixation: issue a fresh id the moment identity changes.
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_regenerate_id(true);
    }

    // session_regenerate_id() rotates the id but keeps the session's data, so a
    // company context left behind by a previous identity would survive into this
    // one — enough to walk straight past portal.php's PIN gate into someone
    // else's organization. A new identity always starts with no tenant context.
    clear_company_pin_verification();
    clear_selected_company();
    unset($_SESSION['company_id'], $_SESSION['fiscal_year_id'], $_SESSION['license_company_id']);

    $_SESSION['user_id'] = (int) $user['id'];
    $_SESSION['auth_issued_at'] = time();
    $_SESSION['login_company_id'] = $loginCompanyId;

    security_event('login', 'success', 'User authenticated.', (int) ($user['company_id'] ?? 0) ?: null, (int) $user['id'], $email);

    return true;
}

function role_home_path(?array $user = null): string
{
    $user = $user ?? current_user();
    if (!$user) {
        return 'login.php';
    }

    $role = (string) ($user['role'] ?? 'customer');
    if ($role === 'customer' && !empty($user['must_change_password'])) {
        return 'change-password.php';
    }

    // Each site has its own start page for each role (see site_sign_in_refusal()
    // for who may sign in where).
    $site = current_site();
    if ($site === 'admin') {
        return 'platform/index.php';
    }
    if ($site === 'work') {
        return match ($role) {
            'admin' => site_url('admin') !== site_url('work') ? 'admin/workspace.php' : 'platform/work.php',
            'staff' => 'staff/index.php',
            default => 'dashboard.php',
        };
    }
    if ($role === 'admin') {
        return 'portal.php';
    }
    if ($role === 'staff') {
        return site_url('work') !== site_url('account') ? 'staff-books.php' : 'staff/index.php';
    }

    // A client login whose profile is an accounting company's own (no serving
    // firm, books attached) is an accounting client: straight into its books.
    // A client of the firm lands on the work portal's client dashboard.
    // With the work portal on its own site (own sign-in), every client on the
    // accounting site starts in its books: clients sign in with their books
    // company's code, so each one here has books.
    $profile = function_exists('client_profile_for_user') ? client_profile_for_user((int) ($user['id'] ?? 0)) : null;
    $hasBooks = $profile && (int) ($profile['books_company_id'] ?? 0) > 0;
    if ($hasBooks && ((int) ($profile['company_id'] ?? 0) <= 0 || site_url('work') !== site_url('account'))) {
        return 'open-books.php';
    }

    return 'dashboard.php';
}

/** Which site is serving this request: 'account', 'work', 'admin' or 'website'. */
function current_site(): string
{
    return defined('MBCA_SITE') ? (string) MBCA_SITE : 'account';
}

/** The name people see for a site, as on its login page. */
function site_title(?string $site = null): string
{
    return match ($site ?? current_site()) {
        'work' => 'Work Portal',
        'admin' => 'Super Admin',
        'website' => 'Website',
        default => 'Accounting',
    };
}

/**
 * Why $user may NOT sign in on this site, or null when they may. One account
 * works everywhere it belongs; the site decides who that is:
 *
 *   admin.mbca.com.np    Super Admins only
 *   work.mbca.com.np     admins, staff, and the firm's work clients
 *   account.mbca.com.np  admins, staff, and companies keeping their books
 *
 * A client login can be both a work client and a books keeper; it may then
 * sign in on both. (Clients sign in with their books company's code.)
 *
 * While the sites share one address (before the switch-over) nobody is refused.
 */
function site_sign_in_refusal(array $user): ?string
{
    $site = current_site();
    if (site_url($site) === site_url('account') && $site !== 'account') {
        return null;
    }
    $role = (string) ($user['role'] ?? '');
    if ($site === 'admin') {
        return user_is_super_admin($user) ? null : 'This site is for the Super Admin only. Sign in at ' . site_url('account') . ' instead.';
    }
    if ($role !== 'customer') {
        return null;
    }
    $profile = function_exists('client_profile_for_user') ? client_profile_for_user((int) ($user['id'] ?? 0)) : null;
    $isWorkClient = $profile && (int) ($profile['company_id'] ?? 0) > 0;
    if ($site === 'work' && !$isWorkClient) {
        return 'This login is for accounting. Sign in at ' . site_url('account') . ' instead.';
    }

    return null;
}

function create_user(array $data): int
{
    $mustChangeColumn = column_exists('users', 'must_change_password') ? ', must_change_password' : '';
    $mustChangeValue = column_exists('users', 'must_change_password') ? ', :must_change_password' : '';
    $accessLevelColumn = column_exists('users', 'access_level') ? ', access_level' : '';
    $accessLevelValue = column_exists('users', 'access_level') ? ', :access_level' : '';
    $stmt = db()->prepare('INSERT INTO users (name, email, password_hash, role, status, company_id, phone, company' . $mustChangeColumn . $accessLevelColumn . ') VALUES (:name, :email, :password_hash, :role, :status, :company_id, :phone, :company' . $mustChangeValue . $accessLevelValue . ')');
    $params = [
        'name' => $data['name'],
        'email' => $data['email'],
        'password_hash' => password_hash($data['password'], PASSWORD_DEFAULT),
        'role' => $data['role'] ?? 'customer',
        'status' => $data['status'] ?? 'active',
        'company_id' => $data['company_id'] ?? null,
        'phone' => $data['phone'] ?? null,
        'company' => $data['company'] ?? null,
    ];
    if (column_exists('users', 'must_change_password')) {
        $params['must_change_password'] = !empty($data['must_change_password']) ? 1 : 0;
    }
    if (column_exists('users', 'access_level')) {
        $accessLevel = (string) ($data['access_level'] ?? '');
        $params['access_level'] = array_key_exists($accessLevel, ACCESS_LEVELS) ? $accessLevel : default_access_level_for_role((string) ($data['role'] ?? 'customer'));
    }
    $stmt->execute($params);

    return (int) db()->lastInsertId();
}

function logout_user(): void
{
    if (!empty($_SESSION['user_id'])) {
        security_event('logout', 'success', 'User logged out.', current_company_id() ?: null, (int) $_SESSION['user_id']);
    }
    destroy_session();
}

/**
 * Fully tears down the session: clears all context (company, PIN verification,
 * fiscal year, CSRF, flash), regenerates the id, and drops the cookie. Used by
 * logout and by mid-request termination of suspended/revoked sessions.
 */
function destroy_session(): void
{
    $_SESSION = [];

    if (ini_get('session.use_cookies') && !headers_sent()) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires' => time() - 42000,
            'path' => $params['path'] ?: '/',
            'domain' => $params['domain'] ?? '',
            'secure' => (bool) ($params['secure'] ?? false),
            'httponly' => (bool) ($params['httponly'] ?? true),
            'samesite' => $params['samesite'] ?? 'Lax',
        ]);
    }

    if (session_status() === PHP_SESSION_ACTIVE) {
        session_destroy();
    }
}

/**
 * After destroy_session(): a new, empty session under a NEW id, so a flash
 * message can reach the next page. Restarting under the old id would reuse the
 * cookie destroy_session() just deleted, and the message would be lost.
 */
function start_fresh_session(): void
{
    if (PHP_SAPI === 'cli' || session_status() === PHP_SESSION_ACTIVE || headers_sent()) {
        return;
    }
    session_id(session_create_id());
    session_start();
}

function request_password_reset(string $email, ?string $requestIp = null): ?string
{
    $user = user_by_email($email);
    if (!$user || $user['status'] !== 'active') {
        return null;
    }

    $token = bin2hex(random_bytes(32));
    $tokenHash = hash('sha256', $token);
    $cleanupStmt = db()->prepare('DELETE FROM password_resets WHERE user_id = :user_id AND used_at IS NULL');
    $cleanupStmt->execute(['user_id' => (int) $user['id']]);

    $stmt = db()->prepare('INSERT INTO password_resets (user_id, token_hash, expires_at, requested_ip) VALUES (:user_id, :token_hash, DATE_ADD(NOW(), INTERVAL 1 HOUR), :requested_ip)');
    $stmt->execute([
        'user_id' => (int) $user['id'],
        'token_hash' => $tokenHash,
        'requested_ip' => $requestIp,
    ]);

    log_activity('user', (int) $user['id'], 'password_reset_requested', 'Password reset requested.', null);

    // Email the reset link. In log mode (no SMTP configured) this writes an .eml
    // to storage/mail/ instead of sending; once SMTP is set it goes out for real.
    if (!function_exists('send_app_email') && is_file(__DIR__ . '/mailer.php')) {
        require_once __DIR__ . '/mailer.php';
    }
    if (function_exists('send_app_email')) {
        // A reset link leaves the browser in an email, so a root-relative URL
        // would point at the recipient's mail host rather than this portal.
        $resetUrl = mail_public_url('reset-password.php') . '?token=' . $token;
        $safeUrl = htmlspecialchars($resetUrl, ENT_QUOTES, 'UTF-8');
        $name = htmlspecialchars((string) ($user['name'] ?? ''), ENT_QUOTES, 'UTF-8');
        $inner = '<p>Hello ' . ($name !== '' ? $name : 'there') . ',</p>'
            . '<p>We received a request to reset your password. Click the button below to choose a new one — this link expires in 1 hour.</p>'
            . '<p style="margin:22px 0"><a href="' . $safeUrl . '" style="background:#0b1c36;color:#ffffff;text-decoration:none;padding:11px 22px;border-radius:8px;font-weight:bold;display:inline-block">Reset my password</a></p>'
            . '<p style="font-size:12px;color:#66748c">Or paste this link into your browser:<br>' . $safeUrl . '</p>'
            . '<p style="font-size:12px;color:#66748c">If you did not request this, you can safely ignore this email.</p>';
        try {
            send_app_email((string) $user['email'], 'Reset your password', branded_email_html('Password reset', $inner));
        } catch (Throwable $mailError) {
            // never let a mail failure break the reset-request flow
        }
    }

    return $token;
}

function password_reset_user_by_token(string $token): ?array
{
    if (strlen($token) < 32) {
        return null;
    }

    $tokenHash = hash('sha256', $token);
    $stmt = db()->prepare('SELECT pr.id, pr.user_id, pr.token_hash, pr.expires_at, pr.used_at, u.email, u.status FROM password_resets pr INNER JOIN users u ON u.id = pr.user_id WHERE pr.used_at IS NULL AND pr.expires_at >= NOW() ORDER BY pr.id DESC');
    $stmt->execute();
    $rows = $stmt->fetchAll();

    foreach ($rows as $row) {
        if (hash_equals((string) $row['token_hash'], $tokenHash)) {
            if (($row['status'] ?? 'inactive') !== 'active') {
                return null;
            }

            return [
                'reset_id' => (int) $row['id'],
                'user_id' => (int) $row['user_id'],
                'email' => (string) $row['email'],
            ];
        }
    }

    return null;
}

function reset_password_by_token(string $token, string $newPassword): bool
{
    $resetRow = password_reset_user_by_token($token);
    if (!$resetRow) {
        return false;
    }

    $passwordHash = password_hash($newPassword, PASSWORD_DEFAULT);

    $updateUser = db()->prepare('UPDATE users SET password_hash = :password_hash WHERE id = :id');
    $updateUser->execute([
        'password_hash' => $passwordHash,
        'id' => (int) $resetRow['user_id'],
    ]);

    $markUsed = db()->prepare('UPDATE password_resets SET used_at = NOW() WHERE id = :id');
    $markUsed->execute(['id' => (int) $resetRow['reset_id']]);

    log_activity('user', (int) $resetRow['user_id'], 'password_reset_completed', 'Password reset completed.', null);

    return true;
}

function require_login(): void
{
    $user = current_user();
    if (!$user) {
        flash('error', 'Please log in to continue.');
        redirect('login.php');
    }
    company_modules_enforce_request();

    $script = basename((string) ($_SERVER['SCRIPT_NAME'] ?? ''));
    if (($user['role'] ?? '') === 'customer' && !empty($user['must_change_password']) && !in_array($script, ['change-password.php', 'logout.php'], true)) {
        flash('error', 'Change your temporary password to continue.');
        redirect('change-password.php');
    }
}

function require_admin(): void
{
    $user = current_user();

    if ($user && (string) ($user['role'] ?? '') === 'staff') {
        // A staff member who follows a link to an admin-only page (the company
        // list, Settings, Users...) goes back to where they work - the books
        // they have open, else their own list of client books - rather than
        // through the sign-in page with nothing but "Admin access required".
        flash('error', 'That page is for administrators only.');
        $staffCompanyId = current_company_id();
        redirect($staffCompanyId > 0 && user_can_access_company($staffCompanyId)
            ? 'admin/accounting-dashboard.php'
            : role_home_path($user));
    }
    if (!$user) {
        // Not signed in on this site yet (each site has its own sign-in):
        // nothing is wrong with their access, so do not say it is.
        flash('error', 'Please sign in to continue.');
        redirect('login.php');
    }
    if ($user['role'] !== 'admin') {
        flash('error', 'Admin access required.');
        redirect('login.php');
    }
    company_modules_enforce_request();
}

function require_staff_or_admin(): void
{
    $user = current_user();
    if (!$user || !in_array((string) $user['role'], ['admin', 'staff'], true)) {
        flash('error', 'Staff or admin access required.');
        redirect('login.php');
    }
    company_modules_enforce_request();
}

function staff_scoped_client_ids(int $staffId, int $companyId): array
{
    if (!table_exists('client_profiles')) {
        return [];
    }

    $myTeamIds = [];
    if (table_exists('team_members')) {
        $stmt = db()->prepare('SELECT team_id FROM team_members WHERE user_id = :user_id');
        $stmt->execute(['user_id' => $staffId]);
        $myTeamIds = array_map('intval', array_column($stmt->fetchAll(), 'team_id'));
    }

    $where = 'cp.company_id = ? AND (0 = 1';
    $bindings = [$companyId];
    if (column_exists('client_tasks', 'assigned_staff_user_id')) {
        $where .= ' OR EXISTS (SELECT 1 FROM client_tasks ct WHERE ct.client_id = cp.id AND ct.assigned_staff_user_id = ?)';
        $bindings[] = $staffId;
        if (column_exists('task_stages', 'assigned_staff_user_id')) {
            $where .= ' OR EXISTS (SELECT 1 FROM task_stages ts INNER JOIN client_tasks ct2 ON ct2.id = ts.task_id WHERE ct2.client_id = cp.id AND ts.assigned_staff_user_id = ?)';
            $bindings[] = $staffId;
        }
    }
    if (table_exists('client_task_assignees')) {
        $where .= ' OR EXISTS (SELECT 1 FROM client_task_assignees cta INNER JOIN client_tasks ct4 ON ct4.id = cta.task_id WHERE ct4.client_id = cp.id AND cta.user_id = ?)';
        $bindings[] = $staffId;
    }
    if ($myTeamIds !== []) {
        $teamPlaceholders = implode(',', array_fill(0, count($myTeamIds), '?'));
        $where .= " OR EXISTS (SELECT 1 FROM client_tasks ct3 WHERE ct3.client_id = cp.id AND ct3.team_id IN ($teamPlaceholders))";
        $bindings = array_merge($bindings, $myTeamIds);
    }
    $where .= ')';

    $stmt = db()->prepare("SELECT cp.id FROM client_profiles cp WHERE $where");
    $stmt->execute($bindings);

    return array_map('intval', array_column($stmt->fetchAll(), 'id'));
}

function task_assignee_ids(int $taskId): array
{
    if (!table_exists('client_task_assignees')) {
        return [];
    }

    $stmt = db()->prepare('SELECT user_id FROM client_task_assignees WHERE task_id = :task_id ORDER BY is_lead DESC, id ASC');
    $stmt->execute(['task_id' => $taskId]);

    return array_map('intval', array_column($stmt->fetchAll(), 'user_id'));
}

/**
 * Map of task_id => list of assignee rows (user_id, name, is_lead) for the given tasks.
 */
function task_assignees_by_task(array $taskIds): array
{
    $taskIds = array_values(array_filter(array_map('intval', $taskIds), static fn (int $id): bool => $id > 0));
    if ($taskIds === [] || !table_exists('client_task_assignees')) {
        return [];
    }

    $placeholders = implode(',', array_fill(0, count($taskIds), '?'));
    $stmt = db()->prepare("SELECT cta.task_id, cta.user_id, cta.is_lead, u.name
        FROM client_task_assignees cta
        INNER JOIN users u ON u.id = cta.user_id
        WHERE cta.task_id IN ($placeholders)
        ORDER BY cta.is_lead DESC, cta.id ASC");
    $stmt->execute($taskIds);

    $map = [];
    foreach ($stmt->fetchAll() as $row) {
        $map[(int) $row['task_id']][] = [
            'user_id' => (int) $row['user_id'],
            'name' => (string) $row['name'],
            'is_lead' => (int) $row['is_lead'] === 1,
        ];
    }

    return $map;
}

/**
 * Replace the assignee set of a task with $userIds (first entry becomes lead).
 * Keeps the legacy client_tasks.assigned_staff_user_id column in sync and
 * records assigned/removed events in task_assignment_events.
 */
function sync_task_assignees(int $taskId, int $companyId, array $userIds, ?int $actorId = null): void
{
    if (!table_exists('client_task_assignees')) {
        // Legacy fallback: single-staff column only.
        if (column_exists('client_tasks', 'assigned_staff_user_id')) {
            $firstId = 0;
            foreach ($userIds as $candidate) {
                if ((int) $candidate > 0) {
                    $firstId = (int) $candidate;
                    break;
                }
            }
            db()->prepare('UPDATE client_tasks SET assigned_staff_user_id = :staff_id WHERE id = :id')
                ->execute(['staff_id' => $firstId > 0 ? $firstId : null, 'id' => $taskId]);
        }
        return;
    }

    $userIds = array_values(array_unique(array_filter(array_map('intval', $userIds), static fn (int $id): bool => $id > 0)));
    $currentIds = task_assignee_ids($taskId);

    $toAdd = array_diff($userIds, $currentIds);
    $toRemove = array_diff($currentIds, $userIds);

    $insertStmt = db()->prepare('INSERT IGNORE INTO client_task_assignees (company_id, task_id, user_id, is_lead, assigned_by) VALUES (:company_id, :task_id, :user_id, :is_lead, :assigned_by)');
    foreach ($toAdd as $userId) {
        $insertStmt->execute([
            'company_id' => $companyId,
            'task_id' => $taskId,
            'user_id' => $userId,
            'is_lead' => 0,
            'assigned_by' => $actorId,
        ]);
    }
    if ($toRemove !== []) {
        $removePlaceholders = implode(',', array_fill(0, count($toRemove), '?'));
        $deleteStmt = db()->prepare("DELETE FROM client_task_assignees WHERE task_id = ? AND user_id IN ($removePlaceholders)");
        $deleteStmt->execute(array_merge([$taskId], array_values($toRemove)));
    }

    $leadId = $userIds[0] ?? 0;
    db()->prepare('UPDATE client_task_assignees SET is_lead = CASE WHEN user_id = :lead_id THEN 1 ELSE 0 END WHERE task_id = :task_id')
        ->execute(['lead_id' => $leadId, 'task_id' => $taskId]);
    if (column_exists('client_tasks', 'assigned_staff_user_id')) {
        db()->prepare('UPDATE client_tasks SET assigned_staff_user_id = :staff_id WHERE id = :id')
            ->execute(['staff_id' => $leadId > 0 ? $leadId : null, 'id' => $taskId]);
    }

    if (table_exists('task_assignment_events')) {
        $eventStmt = db()->prepare('INSERT INTO task_assignment_events (company_id, task_id, event_type, from_user_id, to_user_id, created_by) VALUES (:company_id, :task_id, :event_type, :from_user_id, :to_user_id, :created_by)');
        foreach ($toAdd as $userId) {
            $eventStmt->execute([
                'company_id' => $companyId,
                'task_id' => $taskId,
                'event_type' => 'assigned',
                'from_user_id' => null,
                'to_user_id' => $userId,
                'created_by' => $actorId,
            ]);
        }
        foreach ($toRemove as $userId) {
            $eventStmt->execute([
                'company_id' => $companyId,
                'task_id' => $taskId,
                'event_type' => 'removed',
                'from_user_id' => $userId,
                'to_user_id' => null,
                'created_by' => $actorId,
            ]);
        }
    }
}

/**
 * Plain-text progress snapshot of a task: status, stage completion, and
 * billing position. Used as the handoff note when staff are replaced.
 */
function task_progress_summary_text(int $taskId): string
{
    $taskStmt = db()->prepare('SELECT t.*, cp.organization_name FROM client_tasks t INNER JOIN client_profiles cp ON cp.id = t.client_id WHERE t.id = :id LIMIT 1');
    $taskStmt->execute(['id' => $taskId]);
    $task = $taskStmt->fetch();
    if (!$task) {
        return '';
    }

    $lines = [];
    $lines[] = 'Task #' . $taskId . ' "' . (string) $task['title'] . '" for ' . (string) $task['organization_name'];
    $lines[] = 'Status: ' . str_replace('_', ' ', (string) $task['status']) . ' | Priority: ' . (string) $task['priority']
        . ($task['due_date'] ? ' | Due: ' . (string) $task['due_date'] : '');

    if (table_exists('task_stages')) {
        $stageStmt = db()->prepare('SELECT * FROM task_stages WHERE task_id = :task_id ORDER BY sequence_no ASC, id ASC');
        $stageStmt->execute(['task_id' => $taskId]);
        $stages = $stageStmt->fetchAll();
        if ($stages !== []) {
            $completed = count(array_filter($stages, static fn (array $s): bool => ($s['status'] ?? '') === 'completed'));
            $percent = (int) round(($completed / count($stages)) * 100);
            $lines[] = 'Progress: ' . $completed . ' of ' . count($stages) . ' stages completed (' . $percent . '%).';
            foreach ($stages as $stage) {
                $stageLine = ' - Stage ' . (int) $stage['sequence_no'] . ': ' . (string) $stage['stage_name']
                    . ' [' . str_replace('_', ' ', (string) $stage['status']) . ']';
                if (!empty($stage['completed_at'])) {
                    $stageLine .= ' completed ' . (string) $stage['completed_at'];
                }
                $lines[] = $stageLine;
            }
        } else {
            $lines[] = 'Progress: no stages defined; task status is ' . str_replace('_', ' ', (string) $task['status']) . '.';
        }
    }

    if (table_exists('task_invoices')) {
        $invoicedStmt = db()->prepare("SELECT COALESCE(SUM(amount),0) FROM task_invoices WHERE task_id = :task_id AND status <> 'cancelled'");
        $invoicedStmt->execute(['task_id' => $taskId]);
        $invoiced = (float) $invoicedStmt->fetchColumn();
        $lines[] = 'Billing: ' . number_format($invoiced, 2) . ' invoiced of ' . number_format((float) $task['quoted_fee'], 2) . ' quoted.';
    }

    if (!empty($task['description'])) {
        $lines[] = 'Description: ' . (string) $task['description'];
    }

    return implode("\n", $lines);
}

/**
 * Deliver the work-progress handoff to a newly assigned staff member as a
 * message thread. Failures are swallowed so the reassignment itself never
 * rolls back because messaging is unavailable.
 */
function notify_task_handoff(int $companyId, int $taskId, string $taskTitle, int $newStaffId, int $actorId, string $summary, string $note = ''): void
{
    if (!table_exists('message_threads') || !table_exists('message_thread_participants') || !table_exists('messages')) {
        return;
    }

    $body = "You have been assigned to take over this task. Current work progress:\n\n" . $summary;
    if ($note !== '') {
        $body .= "\n\nHandoff note: " . $note;
    }

    try {
        create_message_thread($companyId, null, 'Task handoff: #' . $taskId . ' ' . $taskTitle, $actorId, $body, [], [$newStaffId]);
    } catch (Throwable $exception) {
        // Messaging is best-effort; the assignment event still records the summary.
    }
}

function admin_count(): int
{
    return (int) db()->query("SELECT COUNT(*) FROM users WHERE role = 'admin'")->fetchColumn();
}

/**
 * Where the nightly backup last reported in, read from backup-status.json.
 *
 * The candidates are checked in the same order the backup script resolves its
 * own directory: the .env's BACKUP_DIR, then the script's default of
 * $HOME/db-backups, then the old storage/backups fallback. The audit used to
 * look ONLY in storage/backups while the script wrote to $HOME/db-backups —
 * so a server backing up perfectly every night reported "no backup has ever
 * run", which is the exact false alarm that teaches people to ignore alarms.
 *
 * @return array{path: string, status: ?array} the path consulted (the first
 *         candidate that HAS a status file, else the first candidate), and
 *         the decoded status or null when none has ever been written.
 */
function backup_status_read(): array
{
    $candidates = [];
    $configured = (string) (function_exists('env') ? env('BACKUP_DIR', '') : '');
    if ($configured !== '') {
        $candidates[] = rtrim($configured, '/\\');
    }

    // THE APP'S OWN LOCATION IS THE RELIABLE ONE.
    //
    // The backup writes to $HOME/db-backups, and the first version of this
    // looked there via getenv('HOME') — which is a SHELL variable. PHP under
    // Apache and PHP-FPM usually has no HOME at all, so on the very server
    // this was written for, that candidate silently evaporated and the search
    // fell through to storage/backups, where the backup script has never
    // written anything. The banner then said "no backup has ever reported in"
    // to a shop backing up perfectly every night: the exact false alarm this
    // function's own comment warns about, reintroduced one line lower down.
    //
    // The deploy puts app/ one level below the account root ($HOME/app), so
    // dirname(__DIR__) IS $HOME on a deployed server — no environment
    // variable required, and it is already being computed here.
    $appBase = dirname(__DIR__);
    $candidates[] = $appBase . '/db-backups';

    $home = (string) (getenv('HOME') ?: '');
    if ($home === '' && function_exists('posix_getpwuid') && function_exists('posix_geteuid')) {
        $account = @posix_getpwuid(posix_geteuid());
        $home = (string) ($account['dir'] ?? '');
    }
    if ($home !== '') {
        $candidates[] = rtrim($home, '/\\') . '/db-backups';
    }
    // One level further up, for a layout that puts app/ deeper than the
    // account root.
    $candidates[] = dirname($appBase) . '/db-backups';
    $candidates[] = $appBase . '/storage/backups';

    foreach ($candidates as $dir) {
        $path = $dir . '/backup-status.json';
        if (is_file($path)) {
            $decoded = json_decode((string) file_get_contents($path), true);

            return ['path' => $path, 'status' => is_array($decoded) ? $decoded : null];
        }
    }

    return ['path' => $candidates[0] . '/backup-status.json', 'status' => null];
}

/**
 * The one-line backup warning for the admin header, or null when all is well.
 *
 * A backup that silently stops is only found out on restore day — the worst
 * possible moment. The status file turns "stopped" into a fact; this puts the
 * fact where somebody looks every day, instead of in a CLI audit nobody runs.
 *
 * "Never configured" nags in production only: a development machine without a
 * cron is normal, and a permanent banner there would train the eye to skip
 * the same banner where it matters.
 */
function backup_health_warning(): ?string
{
    // NOT A PRODUCTION SERVER, NOT A PRODUCTION PROBLEM.
    //
    // This guard used to sit inside the "never reported in" branch only, so a
    // development machine was quiet about a MISSING backup and loud about an
    // old one. That is backwards, and it produced a genuinely misleading
    // afternoon: a laptop showed "the last good database backup is 6 days old
    // — the nightly job has stopped" from a stale ~/db-backups/status file
    // left by a one-off dump of an unrelated database, while the production
    // server it was blamed on had been backing up cleanly every hour.
    //
    // A dev machine has no cron, no schedule and nothing to lose, and every
    // banner it shows that does not matter is practice at ignoring the one
    // that does. The three states below — failed, stale, degraded — are about
    // a server that is supposed to be backing something up.
    if ((string) (function_exists('env') ? env('APP_ENV', 'production') : 'production') !== 'production') {
        return null;
    }

    $read = backup_status_read();
    $status = $read['status'];

    if ($status === null) {
        // Name the file that was LOOKED FOR. "Set up the cron" is advice for
        // somebody who has not; somebody who just did needs to know where the
        // app expected the answer, because that is the only thing that tells
        // them the two halves are pointed at different directories.
        return 'No database backup has ever reported in — nothing found at ' . $read['path'] . '. '
            . 'Set up the nightly cron (cPanel → Cron Jobs → deploy/backup-database.sh), '
            . 'or set BACKUP_DIR in .env if it writes elsewhere. Until then, a disk failure loses everything.';
    }

    $state = (string) ($status['state'] ?? 'unknown');
    $ranAt = (string) ($status['at'] ?? '');
    $ageHours = $ranAt !== '' && strtotime($ranAt) !== false
        ? (time() - strtotime($ranAt)) / 3600 : PHP_FLOAT_MAX;

    if ($state !== 'ok') {
        return 'The last database backup FAILED'
            . ($ranAt !== '' ? ' (' . $ranAt . ')' : '')
            . ': ' . (string) ($status['detail'] ?? 'see backup-database.log') . '.';
    }
    if ($ageHours > 48) {
        // Say WHEN, not just how long ago, and do not name a schedule.
        // This account dumps hourly; "the nightly job has stopped" sent
        // somebody to look for a nightly cron that was never the thing
        // running. The timestamp is the useful half anyway — it is what gets
        // compared against the backup log.
        return 'The last good database backup is ' . (int) round($ageHours / 24)
            . ' days old (' . $ranAt . ') — the backup job has stopped. Check the cron entry.';
    }

    // A backup the script had to degrade to get. It falls back to dumping the
    // rows without the routines, triggers and events when those cannot be read,
    // because rows without a trigger beat no backup at all — but the fallback
    // succeeding must not read as a clean night. Restore day is far too late to
    // discover the schema came back incomplete.
    $warning = trim((string) ($status['warning'] ?? ''));
    if ($warning !== '') {
        return 'The last database backup succeeded, but only partly: ' . $warning;
    }

    // A BACKUP ON THE SAME DISK AS THE DATABASE IS NOT A BACKUP.
    //
    // It dies with the disk and ransomware encrypts it alongside everything
    // else, so a shop with fifty perfect nightly dumps and no off-site copy is
    // one hardware failure from having none. security_audit.php has called this
    // HIGH all along — in a CLI report nobody runs, which is the same reason a
    // failed backup used to surface only in a log file. This is the one backup
    // problem that never announces itself: every run succeeds, every figure
    // looks right, and the gap shows up on the single day it cannot be fixed.
    //
    // Last, and only when everything else is clean: a real failure is more
    // urgent than a missing second copy, and two banners at once teaches the
    // eye to skip both.
    // The production check that used to be here is now the first thing the
    // function does, for every state rather than two of them.
    if (trim((string) (function_exists('env') ? env('BACKUP_REMOTE', '') : '')) === '') {
        return 'Backups are working, but every copy is on this server — BACKUP_REMOTE is not set, '
            . 'so a disk failure or ransomware takes the books and the backups together. '
            . 'Set it in .env (rclone:... or scp:...) and the backup job ships them off by itself.';
    }

    return null;
}

function create_order(array $data): int
{
    $stmt = db()->prepare('INSERT INTO orders (company_id, user_id, plan_id, full_name, email, phone, domain_name, billing_cycle, amount, payment_method, payment_status, transaction_id, status, notes) VALUES (:company_id, :user_id, :plan_id, :full_name, :email, :phone, :domain_name, :billing_cycle, :amount, :payment_method, :payment_status, :transaction_id, :status, :notes)');
    $stmt->execute([
        'company_id' => $data['company_id'] ?? null,
        'user_id' => $data['user_id'],
        'plan_id' => $data['plan_id'],
        'full_name' => $data['full_name'],
        'email' => $data['email'],
        'phone' => $data['phone'],
        'domain_name' => $data['domain_name'],
        'billing_cycle' => $data['billing_cycle'],
        'amount' => $data['amount'],
        'payment_method' => $data['payment_method'] ?? 'manual',
        'payment_status' => $data['payment_status'] ?? 'pending',
        'transaction_id' => $data['transaction_id'] ?? null,
        'status' => $data['status'] ?? 'pending',
        'notes' => $data['notes'] ?? null,
    ]);

    return (int) db()->lastInsertId();
}

function ledger_by_code(int $companyId, string $code): ?array
{
    if (!table_exists('ledgers')) {
        return null;
    }

    $stmt = db()->prepare('SELECT * FROM ledgers WHERE company_id = :company_id AND :code IN (code, legacy_code) LIMIT 1');
    $stmt->execute([
        'company_id' => $companyId,
        'code' => $code,
    ]);

    $row = $stmt->fetch();
    return $row ?: null;
}

/**
 * Resolve a company-specific accounting role to a ledger.
 *
 * Legacy ledger codes remain as a fallback so automated posting continues to
 * work before the mapping migration is applied or while a mapping is unset.
 */
function get_mapped_ledger(int $companyId, string $mapKey): ?array
{
    if ($companyId <= 0 || !table_exists('ledgers')) {
        return null;
    }

    if (table_exists('company_ledger_mappings')) {
        $stmt = db()->prepare('
            SELECT l.*
            FROM company_ledger_mappings clm
            INNER JOIN ledgers l
                ON l.id = clm.ledger_id
               AND l.company_id = clm.company_id
            WHERE clm.company_id = :company_id
              AND clm.map_key = :map_key
            LIMIT 1
        ');
        $stmt->execute([
            'company_id' => $companyId,
            'map_key' => $mapKey,
        ]);
        $mappedLedger = $stmt->fetch();
        if ($mappedLedger) {
            return $mappedLedger;
        }
    }

    $fallbackCodes = [
        'default_cash_bank' => ['CASH'],
        'default_accounts_receivable' => ['AR'],
        'default_accounts_payable' => ['AP'],
        'default_tax_payable' => ['TAX_PAYABLE'],
        'default_excise_payable' => ['EXCISE_PAYABLE', 'TAX_PAYABLE'],
        'default_service_revenue' => ['SERVICE_REVENUE'],
        'default_hosting_revenue' => ['HOSTING_REVENUE', 'SERVICE_REVENUE'],
    ];

    foreach ($fallbackCodes[$mapKey] ?? [] as $code) {
        $ledger = ledger_by_code($companyId, $code);
        if ($ledger) {
            return $ledger;
        }
    }

    return null;
}

/**
 * The four balance-sheet relationships that can belong to one Party Master.
 *
 * They deliberately remain separate ledgers: a receivable is an asset, a
 * payable is a liability, money received in advance is a liability, and money
 * paid to a supplier in advance is an asset. `party_role` joins those correct
 * accounting presentations back to one operational party identity.
 */
function party_ledger_role_definitions(): array
{
    return [
        'customer_receivable' => [
            'column' => 'ledger_id',
            'group_code' => 'RECEIVABLE',
            'group_name' => 'Trade Receivables',
            'master_key' => 'current_asset',
            'ledger_type' => 'asset',
            'party_type' => 'customer',
            'name_prefix' => '',
            'label' => 'Customer receivable',
        ],
        'supplier_payable' => [
            'column' => 'payable_ledger_id',
            'group_code' => 'PAYABLE',
            'group_name' => 'Trade Payables',
            'master_key' => 'current_liability',
            'ledger_type' => 'liability',
            'party_type' => 'supplier',
            'name_prefix' => '',
            'label' => 'Supplier payable',
        ],
        'customer_advance' => [
            'column' => 'advance_ledger_id',
            'group_code' => 'CUSTOMER_ADVANCES',
            'group_name' => 'Advances from Customers',
            'master_key' => 'current_liability',
            'ledger_type' => 'liability',
            'party_type' => 'customer',
            'name_prefix' => 'Advance from ',
            'label' => 'Customer advance',
        ],
        'supplier_advance' => [
            'column' => 'supplier_advance_ledger_id',
            'group_code' => 'SUPPLIER_ADVANCES',
            'group_name' => 'Advances to Suppliers',
            'master_key' => 'current_asset',
            'ledger_type' => 'asset',
            'party_type' => 'supplier',
            'name_prefix' => 'Advance to ',
            'label' => 'Supplier advance',
        ],
    ];
}

function party_ledger_group_id(int $companyId, string $role): int
{
    $definitions = party_ledger_role_definitions();
    $definition = $definitions[$role] ?? null;
    if ($companyId <= 0 || !$definition || !table_exists('ledger_groups')) {
        return 0;
    }

    $hasRoleColumn = column_exists('ledger_groups', 'party_role');
    if ($hasRoleColumn) {
        $roleStmt = db()->prepare("SELECT id FROM ledger_groups WHERE company_id = :cid AND party_role = :role AND is_active = 1 LIMIT 1");
        $roleStmt->execute(['cid' => $companyId, 'role' => $role]);
        $roleId = (int) ($roleStmt->fetchColumn() ?: 0);
        if ($roleId > 0) {
            return $roleId;
        }
    }

    // Adopt one legacy canonical group rather than creating a duplicate.
    $legacy = db()->prepare('SELECT id FROM ledger_groups
        WHERE company_id = :cid
          AND is_active = 1
          AND master_key = :master_key
          AND (:code IN (code, legacy_code) OR LOWER(TRIM(name)) = LOWER(TRIM(:name)))
        ORDER BY (:code2 IN (code, legacy_code)) DESC, id ASC
        LIMIT 1');
    $legacy->execute([
        'cid' => $companyId,
        'master_key' => $definition['master_key'],
        'code' => $definition['group_code'],
        'name' => $definition['group_name'],
        'code2' => $definition['group_code'],
    ]);
    $groupId = (int) ($legacy->fetchColumn() ?: 0);
    if ($groupId > 0) {
        if ($hasRoleColumn) {
            db()->prepare('UPDATE ledger_groups SET party_role = :role WHERE id = :id AND company_id = :cid AND party_role IS NULL')
                ->execute(['role' => $role, 'id' => $groupId, 'cid' => $companyId]);
        }
        return $groupId;
    }

    $code = coa_next_group_code($companyId, (string) $definition['master_key']);

    $roleColumn = $hasRoleColumn ? ', party_role' : '';
    $roleValue = $hasRoleColumn ? ', :role' : '';
    $params = [
        'cid' => $companyId,
        'code' => $code,
        'name' => $definition['group_name'],
        'master_key' => $definition['master_key'],
    ];
    if ($hasRoleColumn) {
        $params['role'] = $role;
    }
    db()->prepare('INSERT INTO ledger_groups
            (company_id, code, name, master_key' . $roleColumn . ', is_cash_or_bank, is_system, is_active)
        VALUES (:cid, :code, :name, :master_key' . $roleValue . ', 0, 1, 1)')
        ->execute($params);

    return (int) db()->lastInsertId();
}

function party_ledger_role_for_group(int $companyId, int $groupId): ?string
{
    if ($companyId <= 0 || $groupId <= 0 || !table_exists('ledger_groups')) {
        return null;
    }

    $select = column_exists('ledger_groups', 'party_role') ? ', party_role' : '';
    $stmt = db()->prepare('SELECT COALESCE(legacy_code, code) AS code, name, master_key' . $select . ' FROM ledger_groups WHERE id = :id AND company_id = :cid LIMIT 1');
    $stmt->execute(['id' => $groupId, 'cid' => $companyId]);
    $group = $stmt->fetch();
    if (!$group) {
        return null;
    }
    if (!empty($group['party_role']) && isset(party_ledger_role_definitions()[(string) $group['party_role']])) {
        return (string) $group['party_role'];
    }

    foreach (party_ledger_role_definitions() as $role => $definition) {
        if ((string) $group['master_key'] === (string) $definition['master_key']
            && ((string) $group['code'] === (string) $definition['group_code']
                || strcasecmp(trim((string) $group['name']), (string) $definition['group_name']) === 0)) {
            return $role;
        }
    }
    return null;
}

/** Backwards-compatible group resolver used throughout existing postings. */
function receivable_payable_group_id(int $companyId, string $side): int
{
    return party_ledger_group_id($companyId, $side === 'payable' ? 'supplier_payable' : 'customer_receivable');
}

/**
 * Resolve one role ledger for one party. Existing posted entries are never
 * changed. If an explicitly linked ledger has the right accounting nature but
 * sits in a legacy group, only its group classification is repaired.
 */
function ensure_party_role_ledger(int $companyId, int $partyId, string $role): int
{
    $definition = party_ledger_role_definitions()[$role] ?? null;
    if ($companyId <= 0 || $partyId <= 0 || !$definition
        || !table_exists('accounting_parties') || !table_exists('ledgers')
        || !column_exists('accounting_parties', (string) $definition['column'])) {
        return 0;
    }

    try {
        $partyStmt = db()->prepare('SELECT * FROM accounting_parties WHERE id = :id AND company_id = :cid LIMIT 1');
        $partyStmt->execute(['id' => $partyId, 'cid' => $companyId]);
        $party = $partyStmt->fetch();
        if (!$party) {
            return 0;
        }

        $groupId = party_ledger_group_id($companyId, $role);
        if ($groupId <= 0) {
            return 0;
        }

        $column = (string) $definition['column'];
        $storedId = (int) ($party[$column] ?? 0);
        if ($storedId > 0) {
            $check = db()->prepare("SELECT id, group_id, code, is_system FROM ledgers WHERE id = :id AND company_id = :cid AND status = 'active' AND type = :type LIMIT 1");
            $check->execute(['id' => $storedId, 'cid' => $companyId, 'type' => $definition['ledger_type']]);
            $storedLedger = $check->fetch();
            $isSharedFallback = $storedLedger
                && (int) ($storedLedger['is_system'] ?? 0) === 1
                && in_array((string) ($storedLedger['code'] ?? ''), ['AR', 'AP', 'CUST-ADV'], true);
            if ($storedLedger && !$isSharedFallback) {
                if ((int) $storedLedger['group_id'] !== $groupId) {
                    db()->prepare('UPDATE ledgers SET group_id = :group_id WHERE id = :id AND company_id = :cid')
                        ->execute(['group_id' => $groupId, 'id' => $storedId, 'cid' => $companyId]);
                }
                return $storedId;
            }
            if ($isSharedFallback) {
                db()->prepare("UPDATE accounting_parties SET {$column} = NULL WHERE id = :id AND company_id = :cid")
                    ->execute(['id' => $partyId, 'cid' => $companyId]);
            }
        }

        $ledgerName = (string) $definition['name_prefix'] . (string) $party['name'];
        $existing = db()->prepare("SELECT l.id
            FROM ledgers l
            LEFT JOIN accounting_parties linked
              ON linked.company_id = l.company_id AND linked.{$column} = l.id AND linked.id <> :party_id
            WHERE l.company_id = :cid AND l.group_id = :gid AND l.name = :name
              AND l.status = 'active' AND l.type = :type AND linked.id IS NULL
            ORDER BY l.id ASC LIMIT 1");
        $existing->execute([
            'party_id' => $partyId,
            'cid' => $companyId,
            'gid' => $groupId,
            'name' => $ledgerName,
            'type' => $definition['ledger_type'],
        ]);
        $ledgerId = (int) ($existing->fetchColumn() ?: 0);

        if ($ledgerId <= 0) {
            db()->prepare("INSERT INTO ledgers (company_id, group_id, code, name, type, status) VALUES (:cid, :gid, :code, :name, :type, 'active')")
                ->execute([
                    'cid' => $companyId,
                    'gid' => $groupId,
                    'code' => coa_next_ledger_code($companyId, $groupId),
                    'name' => $ledgerName,
                    'type' => $definition['ledger_type'],
                ]);
            $ledgerId = (int) db()->lastInsertId();
        }

        if ($ledgerId > 0) {
            db()->prepare("UPDATE accounting_parties SET {$column} = :lid WHERE id = :id AND company_id = :cid")
                ->execute(['lid' => $ledgerId, 'id' => $partyId, 'cid' => $companyId]);
        }
        return $ledgerId;
    } catch (Throwable $exception) {
        return 0;
    }
}

/** Existing public API retained for every sales and purchase posting path. */
function ensure_party_ledger(int $companyId, int $partyId, string $side = 'receivable'): int
{
    return ensure_party_role_ledger($companyId, $partyId, $side === 'payable' ? 'supplier_payable' : 'customer_receivable');
}

/**
 * Link a ledger created in a canonical party group back to Party Master.
 * Non-party groups are deliberately ignored. A same-name party is reused only
 * when unique inside the current company; otherwise a new auditable party is
 * created instead of guessing across tenants or duplicate names.
 */
function sync_party_from_chart_ledger(int $companyId, int $ledgerId, ?int $actorId = null): int
{
    if ($companyId <= 0 || $ledgerId <= 0 || !table_exists('ledgers') || !table_exists('accounting_parties')) {
        return 0;
    }

    $ledgerStmt = db()->prepare('SELECT * FROM ledgers WHERE id = :id AND company_id = :cid LIMIT 1');
    $ledgerStmt->execute(['id' => $ledgerId, 'cid' => $companyId]);
    $ledger = $ledgerStmt->fetch();
    if (!$ledger || (int) ($ledger['is_system'] ?? 0) === 1) {
        return 0;
    }

    $role = party_ledger_role_for_group($companyId, (int) ($ledger['group_id'] ?? 0));
    $definition = $role !== null ? (party_ledger_role_definitions()[$role] ?? null) : null;
    if (!$definition || !column_exists('accounting_parties', (string) $definition['column'])) {
        return 0;
    }

    $column = (string) $definition['column'];
    $linkedStmt = db()->prepare("SELECT id FROM accounting_parties WHERE company_id = :cid AND {$column} = :lid LIMIT 1");
    $linkedStmt->execute(['cid' => $companyId, 'lid' => $ledgerId]);
    $partyId = (int) ($linkedStmt->fetchColumn() ?: 0);
    if ($partyId > 0) {
        return $partyId;
    }

    $partyName = trim((string) $ledger['name']);
    $prefix = (string) $definition['name_prefix'];
    if ($prefix !== '' && stripos($partyName, $prefix) === 0) {
        $partyName = trim(substr($partyName, strlen($prefix)));
    }
    if ($partyName === '') {
        return 0;
    }

    $pdo = db();
    $ownsTransaction = !$pdo->inTransaction();
    if ($ownsTransaction) {
        $pdo->beginTransaction();
    }
    try {
        $nameStmt = $pdo->prepare("SELECT id, party_type, {$column} AS role_ledger_id FROM accounting_parties
            WHERE company_id = :cid AND LOWER(TRIM(name)) = LOWER(TRIM(:name))
            ORDER BY id ASC LIMIT 2 FOR UPDATE");
        $nameStmt->execute(['cid' => $companyId, 'name' => $partyName]);
        $matches = $nameStmt->fetchAll(PDO::FETCH_ASSOC);
        if (count($matches) > 1) {
            if ($ownsTransaction) {
                $pdo->rollBack();
            }
            return 0;
        }
        if (count($matches) === 1) {
            $partyId = (int) $matches[0]['id'];
            $authoritativeLedgerId = (int) ($matches[0]['role_ledger_id'] ?? 0);
            if ($authoritativeLedgerId > 0 && $authoritativeLedgerId !== $ledgerId) {
                // Party Master already has a deliberate primary ledger for
                // this role. Never let a legacy same-name ledger silently
                // reverse an administrator's later link correction.
                if ($ownsTransaction) {
                    $pdo->rollBack();
                }
                return 0;
            }
            $currentType = (string) $matches[0]['party_type'];
            $wantedType = (string) $definition['party_type'];
            $nextType = $currentType;
            if (($currentType === 'customer' && $wantedType === 'supplier')
                || ($currentType === 'supplier' && $wantedType === 'customer')) {
                $nextType = 'both';
            } elseif ($currentType === 'other') {
                $nextType = $wantedType;
            }
            $pdo->prepare("UPDATE accounting_parties SET {$column} = :lid, party_type = :party_type WHERE id = :id AND company_id = :cid")
                ->execute(['lid' => $ledgerId, 'party_type' => $nextType, 'id' => $partyId, 'cid' => $companyId]);
        } else {
            $partyCode = strtoupper(substr((string) $definition['party_type'], 0, 3)) . '-L' . str_pad((string) $ledgerId, 6, '0', STR_PAD_LEFT);
            $pdo->prepare("INSERT INTO accounting_parties
                    (company_id, {$column}, code, name, party_type, status)
                VALUES (:cid, :lid, :code, :name, :party_type, 'active')")
                ->execute([
                    'cid' => $companyId,
                    'lid' => $ledgerId,
                    'code' => $partyCode,
                    'name' => $partyName,
                    'party_type' => $definition['party_type'],
                ]);
            $partyId = (int) $pdo->lastInsertId();
        }

        // A party created from an advance group still needs its primary trade
        // ledger; an advance must never become a substitute for receivables or
        // payables.
        if ($partyId > 0) {
            ensure_party_role_ledger(
                $companyId,
                $partyId,
                $definition['party_type'] === 'supplier' ? 'supplier_payable' : 'customer_receivable'
            );
            log_activity('accounting_party', $partyId, 'ledger_synced', (string) $definition['label'] . ' linked from Chart of Accounts.', $actorId);
        }

        if ($ownsTransaction) {
            $pdo->commit();
        }
        return $partyId;
    } catch (Throwable $exception) {
        if ($ownsTransaction && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return 0;
    }
}

/** Adopt every non-system ledger already filed in a canonical party group. */
function sync_company_party_ledgers_from_chart(int $companyId, ?int $actorId = null): array
{
    $result = ['linked' => 0, 'skipped' => 0];
    if ($companyId <= 0 || !table_exists('ledgers') || !table_exists('ledger_groups')) {
        return $result;
    }

    $roleCondition = column_exists('ledger_groups', 'party_role')
        ? 'g.party_role IS NOT NULL'
        : "((g.master_key = 'current_asset' AND LOWER(TRIM(g.name)) IN ('trade receivables','advances to suppliers'))
            OR (g.master_key = 'current_liability' AND LOWER(TRIM(g.name)) IN ('trade payables','advances from customers')))";
    // Only the ledgers that have NO party yet.
    //
    // This runs on every load of the Chart of Ledgers, and it used to hand
    // every party-role ledger to sync_party_from_chart_ledger() — three
    // statements apiece — almost always to find the party already there and do
    // nothing. On a chart with a hundred and twenty of them that was 360 round
    // trips per page view. Asking the question in SQL leaves the steady state
    // at one query, and a ledger created outside this screen is still picked
    // up the next time somebody opens it.
    $linkedColumns = ['ledger_id'];
    foreach (['payable_ledger_id', 'advance_ledger_id', 'supplier_advance_ledger_id'] as $roleColumn) {
        if (column_exists('accounting_parties', $roleColumn)) {
            $linkedColumns[] = $roleColumn;
        }
    }
    $alreadyLinked = implode(' OR ', array_map(
        static fn (string $column): string => 'ap.' . $column . ' = l.id',
        $linkedColumns
    ));
    $stmt = db()->prepare("SELECT l.id
        FROM ledgers l
        INNER JOIN ledger_groups g ON g.id = l.group_id AND g.company_id = l.company_id
        WHERE l.company_id = :cid AND l.status = 'active' AND l.is_system = 0 AND {$roleCondition}
          AND NOT EXISTS (
              SELECT 1 FROM accounting_parties ap
              WHERE ap.company_id = l.company_id AND ({$alreadyLinked})
          )
        ORDER BY l.id ASC");
    $stmt->execute(['cid' => $companyId]);
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $ledgerId) {
        if (sync_party_from_chart_ledger($companyId, (int) $ledgerId, $actorId) > 0) {
            $result['linked']++;
        } else {
            $result['skipped']++;
        }
    }
    return $result;
}

/**
 * Finds or creates the accounting party that represents a work-portal
 * client, so client invoices raised from tasks post to the client's own
 * receivable ledger even when the invoice has no party attached.
 */
function ensure_party_for_client(int $companyId, int $clientId): int
{
    if ($companyId <= 0 || $clientId <= 0 || !table_exists('accounting_parties') || !table_exists('client_profiles')) {
        return 0;
    }

    $hasClientLink = column_exists('accounting_parties', 'client_profile_id');

    try {
        $clientStmt = db()->prepare('
            SELECT cp.organization_name, cp.client_code, cp.pan_no, cp.address,
                   u.email, u.phone
            FROM client_profiles cp
            LEFT JOIN users u ON u.id = cp.user_id
            WHERE cp.id = :id AND cp.company_id = :company_id
            LIMIT 1
        ');
        $clientStmt->execute(['id' => $clientId, 'company_id' => $companyId]);
        $client = $clientStmt->fetch();
        if (!$client || trim((string) $client['organization_name']) === '') {
            return 0;
        }

        $name = trim((string) $client['organization_name']);

        // The permanent link is authoritative. Names, phone numbers and PANs
        // may change, but a client profile must continue to resolve to the same
        // Party Master record and therefore the same receivable ledger.
        if ($hasClientLink) {
            $linkedStmt = db()->prepare('
                SELECT id
                FROM accounting_parties
                WHERE company_id = :company_id AND client_profile_id = :client_id
                LIMIT 1
            ');
            $linkedStmt->execute(['company_id' => $companyId, 'client_id' => $clientId]);
            $linkedPartyId = (int) ($linkedStmt->fetchColumn() ?: 0);
            if ($linkedPartyId > 0) {
                ensure_party_ledger($companyId, $linkedPartyId, 'receivable');
                return $linkedPartyId;
            }
        }

        // A legacy name match is safe only when exactly one party has that
        // normalized name. Ambiguous matches are left for controlled linking;
        // silently picking one would move invoices between financial ledgers.
        $nameStmt = db()->prepare('
            SELECT id, client_profile_id
            FROM accounting_parties
            WHERE company_id = :company_id
              AND LOWER(TRIM(name)) = LOWER(TRIM(:name))
            ORDER BY id ASC
            LIMIT 2
        ');
        $nameStmt->execute(['company_id' => $companyId, 'name' => $name]);
        $nameMatches = $nameStmt->fetchAll(PDO::FETCH_ASSOC);
        if (count($nameMatches) === 1) {
            $partyId = (int) $nameMatches[0]['id'];
            $existingClientId = (int) ($nameMatches[0]['client_profile_id'] ?? 0);
            if (!$hasClientLink || $existingClientId === 0 || $existingClientId === $clientId) {
                if ($hasClientLink) {
                    db()->prepare("\n                        UPDATE accounting_parties\n                        SET client_profile_id = :client_id,\n                            party_type = CASE\n                                WHEN party_type = 'supplier' THEN 'both'\n                                WHEN party_type = 'other' THEN 'customer'\n                                ELSE party_type\n                            END,\n                            pan_no = COALESCE(NULLIF(pan_no, ''), :pan_no),\n                            email = COALESCE(NULLIF(email, ''), :email),\n                            phone = COALESCE(NULLIF(phone, ''), :phone),\n                            billing_address = COALESCE(NULLIF(billing_address, ''), :address)\n                        WHERE id = :id AND company_id = :company_id\n                    ")->execute([
                        'client_id' => $clientId,
                        'pan_no' => trim((string) ($client['pan_no'] ?? '')) ?: null,
                        'email' => trim((string) ($client['email'] ?? '')) ?: null,
                        'phone' => trim((string) ($client['phone'] ?? '')) ?: null,
                        'address' => trim((string) ($client['address'] ?? '')) ?: null,
                        'id' => $partyId,
                        'company_id' => $companyId,
                    ]);
                }
                ensure_party_ledger($companyId, $partyId, 'receivable');
                return $partyId;
            }
        } elseif (count($nameMatches) > 1) {
            return 0;
        }

        $code = strtoupper(trim((string) ($client['client_code'] ?? '')));
        if ($code === '') {
            $code = 'CL-' . $clientId;
        }
        $codeTaken = db()->prepare('SELECT id FROM accounting_parties WHERE company_id = :company_id AND code = :code LIMIT 1');
        $codeTaken->execute(['company_id' => $companyId, 'code' => $code]);
        if ($codeTaken->fetchColumn()) {
            $code .= '-' . $clientId;
        }

        $params = [
            'company_id' => $companyId,
            'code' => $code,
            'name' => $name,
            'pan_no' => trim((string) ($client['pan_no'] ?? '')) ?: null,
            'email' => trim((string) ($client['email'] ?? '')) ?: null,
            'phone' => trim((string) ($client['phone'] ?? '')) ?: null,
            'address' => trim((string) ($client['address'] ?? '')) ?: null,
        ];
        if ($hasClientLink) {
            $params['client_id'] = $clientId;
            db()->prepare("\n                INSERT INTO accounting_parties\n                    (company_id, client_profile_id, code, name, party_type, pan_no, email, phone, billing_address, status)\n                VALUES\n                    (:company_id, :client_id, :code, :name, 'customer', :pan_no, :email, :phone, :address, 'active')\n            ")->execute($params);
        } else {
            db()->prepare("\n                INSERT INTO accounting_parties\n                    (company_id, code, name, party_type, pan_no, email, phone, billing_address, status)\n                VALUES\n                    (:company_id, :code, :name, 'customer', :pan_no, :email, :phone, :address, 'active')\n            ")->execute($params);
        }

        $partyId = (int) db()->lastInsertId();
        ensure_party_ledger($companyId, $partyId, 'receivable');
        return $partyId;
    } catch (Throwable $exception) {
        // A concurrent request may have inserted the unique client link first.
        // Resolve that winner instead of creating or returning another party.
        if ($hasClientLink) {
            try {
                $retry = db()->prepare('
                    SELECT id FROM accounting_parties
                    WHERE company_id = :company_id AND client_profile_id = :client_id
                    LIMIT 1
                ');
                $retry->execute(['company_id' => $companyId, 'client_id' => $clientId]);
                $partyId = (int) ($retry->fetchColumn() ?: 0);
                if ($partyId > 0) {
                    ensure_party_ledger($companyId, $partyId, 'receivable');
                    return $partyId;
                }
            } catch (Throwable $ignored) {
                // Preserve the original safe failure contract below.
            }
        }
        return 0;
    }
}
/**
 * The equity ledger that absorbs opening-balance journals. Found by code,
 * else created under the Reserve & Surplus (or any equity) group.
 */
function opening_balance_ledger_id(int $companyId): int
{
    if ($companyId <= 0 || !table_exists('ledgers')) {
        return 0;
    }
    $stmt = db()->prepare("SELECT id FROM ledgers WHERE company_id = :cid AND 'OPENING_BAL' IN (code, legacy_code) LIMIT 1");
    $stmt->execute(['cid' => $companyId]);
    $ledgerId = (int) ($stmt->fetchColumn() ?: 0);
    if ($ledgerId > 0) {
        return $ledgerId;
    }

    $groupStmt = db()->prepare("SELECT id FROM ledger_groups
        WHERE company_id = :cid AND (code = 'RESERVE_SURPLUS' OR name LIKE 'Reserve%' OR master_key = 'equity')
        ORDER BY (code = 'RESERVE_SURPLUS') DESC, id ASC LIMIT 1");
    $groupStmt->execute(['cid' => $companyId]);
    $groupId = (int) ($groupStmt->fetchColumn() ?: 0);
    if ($groupId <= 0) {
        db()->prepare("INSERT INTO ledger_groups (company_id, code, name, master_key, is_cash_or_bank, is_system) VALUES (:cid, :code, 'Reserve & Surplus', 'equity', 0, 1)")
            ->execute(['cid' => $companyId, 'code' => coa_next_group_code($companyId, 'equity')]);
        $groupId = (int) db()->lastInsertId();
    }

    return coa_create_system_ledger($companyId, $groupId, 'OPENING_BAL', 'Opening Balance Adjustments', 'equity', true);
}

/**
 * Posts a party's opening balance as a journal voucher into its own
 * receivable/payable ledger (contra: Opening Balance Adjustments).
 * Posted at most ONCE per party (source party_opening/<party id>); later
 * edits to the opening-balance field intentionally do not repost.
 * Returns the voucher id, or 0 when nothing was posted.
 */
function post_party_opening_balance(int $companyId, int $partyId, ?int $actorId = null): int
{
    if ($companyId <= 0 || $partyId <= 0 || !table_exists('accounting_parties') || !table_exists('vouchers')) {
        return 0;
    }
    try {
        $existing = db()->prepare("SELECT id FROM vouchers WHERE source_type = 'party_opening' AND source_id = :pid LIMIT 1");
        $existing->execute(['pid' => $partyId]);
        if ($existing->fetchColumn()) {
            return 0;
        }

        $partyStmt = db()->prepare('SELECT * FROM accounting_parties WHERE id = :id AND company_id = :cid LIMIT 1');
        $partyStmt->execute(['id' => $partyId, 'cid' => $companyId]);
        $party = $partyStmt->fetch();
        $amount = $party ? round((float) ($party['opening_balance'] ?? 0), 2) : 0.0;
        if (!$party || $amount <= 0) {
            return 0;
        }
        $balanceType = (string) ($party['opening_balance_type'] ?? 'debit');

        // Suppliers open on the payable side; customers (and "both") on the
        // receivable side unless the balance is a credit we owe.
        $side = (string) $party['party_type'] === 'supplier' ? 'payable'
            : ((string) $party['party_type'] === 'both' && $balanceType === 'credit' ? 'payable' : 'receivable');
        $partyLedgerId = ensure_party_ledger($companyId, $partyId, $side);
        $contraLedgerId = opening_balance_ledger_id($companyId);
        if ($partyLedgerId <= 0 || $contraLedgerId <= 0) {
            return 0;
        }

        $fyStmt = db()->prepare('SELECT id, start_date FROM fiscal_years WHERE company_id = :cid ORDER BY is_default DESC, is_active DESC, id DESC LIMIT 1');
        $fyStmt->execute(['cid' => $companyId]);
        $fy = $fyStmt->fetch();
        if (!$fy) {
            return 0;
        }

        $partyEntryType = $balanceType === 'credit' ? 'credit' : 'debit';
        $contraEntryType = $partyEntryType === 'debit' ? 'credit' : 'debit';

        return create_voucher_with_entries([
            'company_id' => $companyId,
            'fiscal_year_id' => (int) $fy['id'],
            'voucher_no' => 'OB-P' . str_pad((string) $partyId, 6, '0', STR_PAD_LEFT),
            'voucher_type' => 'journal',
            'source_type' => 'party_opening',
            'source_id' => $partyId,
            'party_id' => $partyId,
            'voucher_date' => (string) ($fy['start_date'] ?? date('Y-m-d')),
            'narration' => 'Opening balance for ' . (string) $party['name'],
            'total_amount' => $amount,
            'status' => 'posted',
            'posted_by' => $actorId,
        ], [
            ['ledger_id' => $partyLedgerId, 'entry_type' => $partyEntryType, 'amount' => $amount, 'memo' => 'Opening balance'],
            ['ledger_id' => $contraLedgerId, 'entry_type' => $contraEntryType, 'amount' => $amount, 'memo' => 'Opening balance contra'],
        ]);
    } catch (Throwable $exception) {
        return 0;
    }
}

/**
 * Resolves the party an invoice belongs to: its own party_id when set,
 * otherwise the work-portal client behind its task (creating the party
 * on the fly). Returns 0 when no party can be determined.
 */
function invoice_party_id(array $invoice, int $companyId): int
{
    $partyId = (int) ($invoice['party_id'] ?? 0);
    if ($partyId > 0 && table_exists('accounting_parties')) {
        $check = db()->prepare('SELECT id FROM accounting_parties WHERE id = :id AND company_id = :cid LIMIT 1');
        $check->execute(['id' => $partyId, 'cid' => $companyId]);
        if ($check->fetchColumn()) {
            return $partyId;
        }
        $partyId = 0;
    }
    $taskId = (int) ($invoice['task_id'] ?? 0);
    if ($partyId <= 0 && $taskId > 0 && table_exists('client_tasks')) {
        $clientStmt = db()->prepare('SELECT client_id FROM client_tasks WHERE id = :id LIMIT 1');
        $clientStmt->execute(['id' => $taskId]);
        $clientId = (int) ($clientStmt->fetchColumn() ?: 0);
        if ($clientId > 0) {
            $partyId = ensure_party_for_client($companyId, $clientId);
        }
    }
    return $partyId;
}

function create_voucher_with_entries(array $voucher, array $entries): int
{
    if (!table_exists('vouchers') || !table_exists('voucher_entries')) {
        return 0;
    }

    // Tenant-integrity guard: every ledger posted to must belong to the same
    // company as the voucher, and the fiscal year must too. This is the single
    // choke point for all double-entry posting, so a caller bug (or a tampered
    // ledger_id) can never move money between companies' books.
    $voucherCompanyId = (int) ($voucher['company_id'] ?? 0);
    if ($voucherCompanyId <= 0) {
        throw new RuntimeException('Refusing to post a voucher without a company.');
    }
    $ledgerIds = [];
    foreach ($entries as $entry) {
        $ledgerId = (int) ($entry['ledger_id'] ?? 0);
        if ($ledgerId > 0) {
            $ledgerIds[$ledgerId] = true;
        }
    }
    if ($ledgerIds !== [] && table_exists('ledgers')) {
        $ids = array_keys($ledgerIds);
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $check = db()->prepare('SELECT id FROM ledgers WHERE company_id = ? AND id IN (' . $placeholders . ')');
        $check->execute(array_merge([$voucherCompanyId], $ids));
        $valid = array_map('intval', $check->fetchAll(PDO::FETCH_COLUMN));
        $foreign = array_diff($ids, $valid);
        if ($foreign !== []) {
            throw new RuntimeException('Refusing to post voucher: ledger(s) ' . implode(',', $foreign) . ' do not belong to company #' . $voucherCompanyId . '.');
        }
    }
    if (!empty($voucher['fiscal_year_id']) && table_exists('fiscal_years')) {
        $fyCheck = db()->prepare('SELECT COUNT(*) FROM fiscal_years WHERE id = ? AND company_id = ?');
        $fyCheck->execute([(int) $voucher['fiscal_year_id'], $voucherCompanyId]);
        if ((int) $fyCheck->fetchColumn() === 0) {
            throw new RuntimeException('Refusing to post voucher: fiscal year #' . (int) $voucher['fiscal_year_id'] . ' does not belong to company #' . $voucherCompanyId . '.');
        }
    }
    // The transaction DATE decides the fiscal year — never a submitted
    // fiscal_year_id alone (which the browser, an import file, or a stale
    // session could get wrong). Recalculate the year from the date, then
    // enforce lifecycle status and the cutoff date HERE, at the single
    // choke point every posting module flows through (vouchers, invoices,
    // payroll, inventory, fixed assets, leases, imports, client books).
    if (table_exists('fiscal_years')) {
        $postingDate = (string) ($voucher['voucher_date'] ?? date('Y-m-d'));
        $dateFiscalYear = fiscal_year_for_date($voucherCompanyId, $postingDate);
        if (!$dateFiscalYear) {
            throw new RuntimeException('No fiscal year of company #' . $voucherCompanyId . ' covers the transaction date ' . $postingDate . '. Create or open a fiscal year for this period before posting.');
        }
        $postingBlocker = fiscal_year_posting_blocker($dateFiscalYear, $postingDate);
        if ($postingBlocker !== null) {
            throw new RuntimeException($postingBlocker);
        }
        // Recalculated year wins: a mismatched fiscal_year_id would misfile
        // the voucher in reports and period locks.
        $voucher['fiscal_year_id'] = (int) $dateFiscalYear['id'];
    }
    // A tampered party_id must not attach another tenant's party to this
    // voucher (its name would then surface via party joins). Drop it rather
    // than fail the whole posting when it is foreign.
    if (!empty($voucher['party_id']) && table_exists('accounting_parties')) {
        $partyCheck = db()->prepare('SELECT COUNT(*) FROM accounting_parties WHERE id = ? AND company_id = ?');
        $partyCheck->execute([(int) $voucher['party_id'], $voucherCompanyId]);
        if ((int) $partyCheck->fetchColumn() === 0) {
            $voucher['party_id'] = null;
        }
    }

    $extraColumns = '';
    $extraValues = '';
    $params = [
        'company_id' => $voucher['company_id'],
        'fiscal_year_id' => $voucher['fiscal_year_id'],
        'voucher_no' => $voucher['voucher_no'],
        'voucher_type' => $voucher['voucher_type'],
        // Optional, like every other key around them: a plain manual journal
        // has no source document, and reading them unguarded made the shared
        // writer emit two PHP warnings for the ordinary case.
        'source_type' => $voucher['source_type'] ?? null,
        'source_id' => $voucher['source_id'] ?? null,
        'narration' => $voucher['narration'] ?? null,
        'total_amount' => $voucher['total_amount'],
        'status' => $voucher['status'] ?? 'posted',
        'posted_by' => $voucher['posted_by'] ?? null,
        'posted_at' => $voucher['posted_at'] ?? date('Y-m-d H:i:s'),
    ];
    if (column_exists('vouchers', 'voucher_date')) {
        $extraColumns .= ', voucher_date';
        $extraValues .= ', :voucher_date';
        $params['voucher_date'] = $voucher['voucher_date'] ?? date('Y-m-d');
    }
    if (column_exists('vouchers', 'party_id')) {
        $extraColumns .= ', party_id';
        $extraValues .= ', :party_id';
        $params['party_id'] = $voucher['party_id'] ?? null;
    }
    if (column_exists('vouchers', 'reference_no')) {
        $extraColumns .= ', reference_no';
        $extraValues .= ', :reference_no';
        $params['reference_no'] = $voucher['reference_no'] ?? null;
    }
    foreach (['approval_state', 'submitted_by', 'approved_by', 'approved_at', 'rejection_reason', 'bill_details_json', 'requires_client_approval'] as $approvalColumn) {
        if (column_exists('vouchers', $approvalColumn)) {
            $extraColumns .= ', ' . $approvalColumn;
            $extraValues .= ', :' . $approvalColumn;
            $params[$approvalColumn] = $voucher[$approvalColumn] ?? ($approvalColumn === 'requires_client_approval' ? 0 : null);
        }
    }
    // approval_state is NOT NULL: default it from the posting status when the
    // caller does not manage approvals explicitly (auto-posts, imports, seeds).
    if (array_key_exists('approval_state', $params) && $params['approval_state'] === null) {
        $params['approval_state'] = ($params['status'] === 'posted') ? 'approved' : 'draft';
    }

    // A POSTED voucher must balance: Dr total == Cr total to the paisa. Drafts
    // may be saved unbalanced (work in progress) but can never reach the books
    // unbalanced because posting always flows back through this validation.
    if (($params['status'] ?? 'posted') === 'posted') {
        $balanceCheck = 0.0;
        foreach ($entries as $entry) {
            $entryAmount = round((float) ($entry['amount'] ?? 0), 2);
            $balanceCheck += ($entry['entry_type'] ?? '') === 'debit' ? $entryAmount : -$entryAmount;
        }
        // A posting preview is rolled back in full. Let it materialise an
        // unbalanced draft's proposed legs so the operator can see exactly
        // what is debit and credit; real posts always retain this guard.
        if (abs(round($balanceCheck, 2)) > 0.005 && empty($GLOBALS['jw_allow_unbalanced_preview'])) {
            throw new RuntimeException('Refusing to post unbalanced voucher ' . ($voucher['voucher_no'] ?? '') . ': debits and credits differ by ' . number_format(abs($balanceCheck), 2) . '.');
        }
        if ($entries === []) {
            throw new RuntimeException('Refusing to post voucher ' . ($voucher['voucher_no'] ?? '') . ' without entries.');
        }
    }

    // Header + entries commit together, so a mid-loop failure can never leave
    // a partial (one-legged) voucher behind. Callers that already opened a
    // transaction keep owning it — we only manage one we started ourselves.
    $ownsTransaction = !db()->inTransaction();
    if ($ownsTransaction) {
        db()->beginTransaction();
    }
    try {
        $stmt = db()->prepare('INSERT INTO vouchers (company_id, fiscal_year_id, voucher_no, voucher_type, source_type, source_id, narration, total_amount, status, posted_by, posted_at' . $extraColumns . ') VALUES (:company_id, :fiscal_year_id, :voucher_no, :voucher_type, :source_type, :source_id, :narration, :total_amount, :status, :posted_by, :posted_at' . $extraValues . ')');
        $stmt->execute($params);

        $voucherId = (int) db()->lastInsertId();
        $entryStmt = db()->prepare('INSERT INTO voucher_entries (voucher_id, ledger_id, entry_type, amount, memo) VALUES (:voucher_id, :ledger_id, :entry_type, :amount, :memo)');
        foreach ($entries as $entry) {
            $entryStmt->execute([
                'voucher_id' => $voucherId,
                'ledger_id' => $entry['ledger_id'],
                'entry_type' => $entry['entry_type'],
                'amount' => $entry['amount'],
                'memo' => $entry['memo'] ?? null,
            ]);
        }
        if ($ownsTransaction) {
            db()->commit();
        }
    } catch (Throwable $postingException) {
        if ($ownsTransaction && db()->inTransaction()) {
            db()->rollBack();
        }
        throw $postingException;
    }
    if ($params['status'] === 'draft' && ($params['approval_state'] ?? '') === 'pending_approval' && function_exists('approval_email_queue')) {
        approval_email_queue($voucherId);
    }

    return $voucherId;
}

/**
 * The voucher sources that ESTABLISH a balance rather than move one.
 *
 * Every one of these is dated on the fiscal year's first day, because that is
 * when the balance is true from. That date is also the first day of the
 * reporting window, so a report asking for "this year" found them sitting
 * inside it and listed them as transactions of day one — the ledger showed an
 * opening balance of nought and a journal entry for the figure instead, and
 * the trial balance put it in the Transactions column.
 *
 * An opening is not something that HAPPENED in the period. It is where the
 * period started. Both readings produce the same closing balance, which is why
 * this survived: the money was never wrong, only the column it sat in.
 *
 * @return string[]
 */
function accounting_opening_source_types(): array
{
    return [
        'ledger_opening',
        'party_opening',
        'opening_balance_adj',
        'inventory_opening',
        'inventory_opening_adj',
        'jewellery_opening',
        'jewellery_opening_adj',
    ];
}

/**
 * The same list as a SQL predicate, for the queries that have to tell an
 * opening from a transaction. Interpolated rather than bound: every value is
 * a literal this file owns, and the list is the same for every caller.
 */
function accounting_opening_source_sql(string $column): string
{
    $quoted = array_map(
        static fn (string $type): string => "'" . $type . "'",
        accounting_opening_source_types()
    );

    // Manual vouchers have NULL source_type; they are ordinary movements,
    // not an unknown SQL truth value that disappears under NOT.
    return 'COALESCE(' . $column . ' IN (' . implode(', ', $quoted) . '), 0)';
}

/**
 * Set (or update, or clear with amount 0) the opening balance of a
 * balance-sheet ledger — assets, liabilities and equity only; income and
 * expense ledgers open at zero by definition. Posts a journal against the
 * Opening Balance Adjustments equity ledger, dated at the default fiscal
 * year's start. One voucher per ledger (source ledger_opening/<ledger id>);
 * updating replaces it, honouring the usual mutation guards (reconciled
 * entries, locked periods).
 * Returns null on success or a human-readable reason on failure.
 */
function post_ledger_opening_balance(int $companyId, int $ledgerId, float $amount, string $side, ?int $actorId = null): ?string
{
    if (!column_exists('ledgers', 'opening_balance') || !column_exists('ledgers', 'opening_side')) {
        return 'the ledger opening-balance migration has not run yet';
    }
    $amount = round($amount, 2);
    if ($amount < 0) {
        return 'opening balance cannot be negative — flip the Dr/Cr side instead';
    }
    if (!in_array($side, ['debit', 'credit'], true)) {
        $side = 'debit';
    }

    $ledgerStmt = db()->prepare('SELECT * FROM ledgers WHERE id = :id AND company_id = :cid LIMIT 1');
    $ledgerStmt->execute(['id' => $ledgerId, 'cid' => $companyId]);
    $ledger = $ledgerStmt->fetch();
    if (!$ledger) {
        return 'ledger not found for this company';
    }
    if (!in_array((string) $ledger['type'], ['asset', 'liability', 'equity'], true)) {
        return 'opening balances apply to asset, liability and equity ledgers only — income and expense ledgers always open at zero';
    }

    // An opening establishes the account's starting position; it does not
    // create a transaction or a fictitious contra entry on day one.
    db()->prepare('UPDATE ledgers
        SET opening_balance = :amount, opening_side = :side
        WHERE id = :id AND company_id = :cid')
        ->execute([
            'amount' => $amount > 0.004 ? $amount : 0.0,
            'side' => $amount > 0.004 ? $side : null,
            'id' => $ledgerId,
            'cid' => $companyId,
        ]);
    log_activity('ledger', $ledgerId, 'opening_balance_set', 'Opening balance ' . ($amount > 0 ? number_format($amount, 2) . ' ' . strtoupper(substr($side, 0, 2)) : 'cleared') . ' for ledger ' . $ledger['name'] . '.', $actorId);
    return null;
}


/** The five tables voucher_mutation_blocker() has to ask about, in order. */
function voucher_mutation_ref_tables(): array
{
    return [
        'asset_depreciation_schedule' => 'a depreciation schedule row',
        'lease_schedule_lines' => 'a lease schedule period',
        'asset_impairments' => 'an impairment event',
        'asset_revaluation_lines' => 'a revaluation batch line',
    ];
}

/**
 * How many of a voucher's entries a bank reconciliation has already claimed.
 *
 * Read once per voucher per request. Reconciling writes, and a write empties
 * the request cache, so this cannot report a voucher as free to edit after
 * something in the same request has reconciled it.
 */
function voucher_reconciled_entry_count(int $voucherId): int
{
    if ($voucherId <= 0 || !column_exists('voucher_entries', 'reconciled_at')) {
        return 0;
    }

    return (int) DbRequestCache::get('voucher_entries', 'voucher_reconciled:' . $voucherId, static function () use ($voucherId): int {
        $stmt = db()->prepare('SELECT COUNT(*) FROM voucher_entries WHERE voucher_id = :id AND reconciled_at IS NOT NULL');
        $stmt->execute(['id' => $voucherId]);

        return (int) $stmt->fetchColumn();
    });
}

/** How many rows of one fixed-asset register table point at this voucher. */
function voucher_reference_count(string $refTable, int $voucherId): int
{
    if ($voucherId <= 0 || !array_key_exists($refTable, voucher_mutation_ref_tables()) || !table_exists($refTable)) {
        return 0;
    }

    return (int) DbRequestCache::get($refTable, 'voucher_ref:' . $refTable . ':' . $voucherId,
        static function () use ($refTable, $voucherId): int {
            // $refTable is checked against the fixed list above before it can
            // reach this string, so it can never carry anything of a caller's.
            $stmt = db()->prepare('SELECT COUNT(*) FROM ' . $refTable . ' WHERE voucher_id = :id');
            $stmt->execute(['id' => $voucherId]);

            return (int) $stmt->fetchColumn();
        });
}

/**
 * Answer those questions for a WHOLE PAGE of vouchers at once.
 *
 * The voucher register asks voucher_mutation_blocker() for every row it draws,
 * to decide whether Edit and Delete are offered. Each call asked whether the
 * voucher had a reconciled entry and whether any of four fixed-asset tables
 * pointed at it -- five counts, per row, one voucher at a time. Twenty-six
 * rows on screen meant a hundred and thirty round trips to answer a question
 * the same five queries could answer for all of them.
 *
 * This asks them for the lot and leaves the answers where the per-voucher
 * accessors above look, so the blocker needs no argument it did not have and
 * a caller that forgets to prime is slower rather than wrong.
 *
 * @param int[] $voucherIds
 */
function voucher_prime_mutation_checks(array $voucherIds): void
{
    $ids = [];
    foreach ($voucherIds as $rawId) {
        $id = (int) $rawId;
        if ($id > 0) {
            $ids[$id] = true;
        }
    }
    if ($ids === []) {
        return;
    }
    $ids = array_keys($ids);
    $placeholders = implode(',', array_fill(0, count($ids), '?'));

    if (column_exists('voucher_entries', 'reconciled_at')) {
        $found = [];
        $stmt = db()->prepare("SELECT voucher_id, COUNT(*) AS n FROM voucher_entries
            WHERE voucher_id IN ($placeholders) AND reconciled_at IS NOT NULL GROUP BY voucher_id");
        $stmt->execute($ids);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $found[(int) $row['voucher_id']] = (int) $row['n'];
        }
        // A voucher with no reconciled entry returns no row, and caching only
        // what came back would leave every clean voucher to be asked about
        // individually -- which is most of them, and the whole cost.
        foreach ($ids as $id) {
            DbRequestCache::get('voucher_entries', 'voucher_reconciled:' . $id, static fn (): int => $found[$id] ?? 0);
        }
    }

    foreach (array_keys(voucher_mutation_ref_tables()) as $refTable) {
        if (!table_exists($refTable)) {
            continue;
        }
        $found = [];
        $stmt = db()->prepare("SELECT voucher_id, COUNT(*) AS n FROM " . $refTable . "
            WHERE voucher_id IN ($placeholders) GROUP BY voucher_id");
        $stmt->execute($ids);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $found[(int) $row['voucher_id']] = (int) $row['n'];
        }
        foreach ($ids as $id) {
            DbRequestCache::get($refTable, 'voucher_ref:' . $refTable . ':' . $id, static fn (): int => $found[$id] ?? 0);
        }
    }
}

/**
 * Why a voucher cannot be edited or deleted, or null when it can.
 * The two hard blockers: a bank-reconciled entry (removing it would desync
 * the reconciliation), and a voucher date inside a locked accounting period.
 */
function voucher_mutation_blocker(array $voucher, array $allowModuleSources = []): ?string
{
    if (function_exists('faj_blocker') && ($assetBlock=faj_blocker((int)($voucher['id'] ?? 0)))) return $assetBlock;
    if (function_exists('business_note_blocker') && ($noteBlocker=business_note_blocker((int)($voucher['id'] ?? 0)))) return $noteBlocker;
    if (function_exists('voucher_billing_link') && !empty(voucher_billing_link((int)($voucher['id'] ?? 0))['document_id'])) {
        return 'This voucher has an issued invoice or allocated receipt. Correct it with a linked adjustment rather than changing the original journal.';
    }
    if (function_exists('is_client_mirror_voucher') && is_client_mirror_voucher($voucher)) {
        return 'Client mirror entries cannot be edited or reposted here. The client must accept or reject the original entry in their approval queue.';
    }
    $voucherId = (int) ($voucher['id'] ?? 0);
    if ($voucherId <= 0) {
        return 'Voucher not found.';
    }
    // Both this and the register checks below read through the request cache,
    // so a page that primed them for its whole list (see
    // voucher_prime_mutation_checks) costs five queries rather than five per row.
    if (voucher_reconciled_entry_count($voucherId) > 0) {
        return 'This voucher has bank-reconciled entries. Undo the reconciliation before editing or deleting it.';
    }
    $companyId = (int) ($voucher['company_id'] ?? 0);
    $fiscalYearId = (int) ($voucher['fiscal_year_id'] ?? 0);
    $voucherDate = (string) ($voucher['voucher_date'] ?? '');
    if ($voucherDate !== '' && is_period_locked($companyId, $fiscalYearId, $voucherDate)) {
        return 'This voucher is inside a locked accounting period. Unlock the period first.';
    }
    // A closed or locked fiscal year rejects every accounting change while
    // staying fully available for viewing and export.
    if ($fiscalYearId > 0) {
        $voucherFy = fiscal_year_by_id($fiscalYearId);
        if ($voucherFy) {
            $fyStatus = fiscal_year_status($voucherFy);
            if ($fyStatus === 'closed' || $fyStatus === 'locked') {
                return 'Fiscal year ' . $voucherFy['label'] . ' is ' . $fyStatus . ' — vouchers in it cannot be edited or deleted. Reopen the year first (requires permission and is audited).';
            }
        }
    }
    // Vouchers created by the Fixed Assets module back register rows
    // (depreciation schedules, lease schedules, impairment events) that keep
    // claiming "posted" after the voucher is gone — the exact register/GL
    // drift this guard exists to prevent. Correct those from the asset or
    // lease page; deleting the ASSET removes its vouchers consistently.
    $faSourceTypes = [
        'fixed_asset_acquisition', 'fixed_asset_addition', 'asset_depreciation',
        'asset_impairment', 'asset_impairment_reversal', 'asset_held_for_sale',
        'asset_disposal', 'asset_cwip_capitalization', 'asset_borrowing_cost',
        'asset_revaluation_batch_line', 'lease_commencement', 'lease_period',
        'lease_modification',
    ];
    if (in_array((string) ($voucher['source_type'] ?? ''), $faSourceTypes, true)) {
        return 'This voucher was posted by the Fixed Assets module and backs its register. Correct it from the asset or lease page (or delete the asset, which removes its vouchers consistently) — editing or deleting it here would desync the asset register from the books.';
    }
    // Same protection for the other module-owned vouchers: inventory movements,
    // manufacturing orders, NRV allowances, invoices and their receipts all keep
    // register rows (inventory_transactions.voucher_id, invoice/payment status)
    // that would claim a posting the ledger no longer has. Reverse them from
    // their own module instead.
    $moduleSourceTypes = [
        'inventory_movement' => 'the Inventory module (reverse the movement from Inventory & Manufacturing)',
        'manufacturing_order' => 'the Manufacturing module (its order register references this posting)',
        'inventory_nrv_release' => 'the Inventory module (NRV allowance tracking references this posting)',
        'inventory_nrv_assessment' => 'the Inventory module (NRV allowance tracking references this posting)',
        'task_invoice' => 'the Invoicing module (the invoice would keep claiming revenue was posted)',
        'invoice_payment_request' => 'the Invoicing module (the payment would keep showing paid with no cash in the books)',
        'invoice_discount' => 'the Invoicing module (the invoice totals already reflect this discount — removing its voucher would desync the receivable)',
        'party_opening' => 'the Parties module (the party opening balance would silently vanish from the books)',
        'task_advance' => 'the Advances workflow (deleting it would strand the client advance and leave any applied amount pointing at nothing)',
        'advance_applied' => 'the Advances workflow (the invoice would keep showing an advance payment with no backing voucher)',
        // A day's uploaded sales: every item line and invoice line of that date
        // carries this voucher's id, and deleting it from the register would
        // leave the Sales Reports listing sales the ledger no longer has.
        'hospitality_sales_upload' => 'the Hospitality sales upload (its uploaded item and invoice lines back this posting — delete the day from Sales Upload & Costing instead, which takes the lines with it)',
        'inventory_opening' => 'the Inventory module (the item\'s master opening stock backs it — change the opening on the item instead)',
        'inventory_opening_adj' => 'the Inventory opening (adjust the item\'s opening on the Opening Balances page instead)',
        'manufacturing_order_start' => 'the Manufacturing module (it carries the order\'s materials into WIP — complete or cancel the order instead)',
        'payroll_run' => 'the Payroll module (the run would keep claiming its accrual is posted — reopen the run for correction instead)',
        'payroll_payment' => 'the Payroll module (the run would keep showing paid with no cash in the books — reopen the run for correction instead)',
        'payroll_advance' => 'the Payroll module (the advance register would keep a disbursement the books no longer show)',
        'payroll_advance_repay' => 'the Payroll module (the advance balance already reflects this repayment)',
        // Every jewellery voucher backs a register row (a purchase, a sale and
        // its stock movements, a bill, a karigar wage run) that would keep
        // claiming a posting the ledger no longer has. Each is reversed from
        // its own page, which rolls the register back in the same transaction.
        'jewellery_opening' => 'the Jewellery module (the item\'s opening stock row backs it — unpost the opening from the Jewellery page instead)',
        'jewellery_purchase' => 'the Jewellery module (its stock movements and bill back this posting — unpost the purchase instead)',
        'jewellery_sale' => 'the Jewellery module (its stock movements, COGS and bill back this posting — unpost the sale instead)',
        'jewellery_settlement' => 'the Jewellery module (the bills it settled would reopen with no matching entry — unpost the settlement instead)',
        'jewellery_order_receipt' => 'the Jewellery module (the karigar receipt, its wastage and its wage bill back this posting — unpost the receipt instead)',
        'jewellery_karigar_issue' => 'the Jewellery module (the karigar metal holding backs this posting — cancel the assignment instead)',
        'jewellery_refinery_issue' => 'the Jewellery module (the refinery metal holding backs this posting — cancel the job instead)',
        'jewellery_refinery_receive' => 'the Jewellery module (the refining loss and charges back this posting — reverse the job receipt instead)',
    ];
    $voucherSourceType = (string) ($voucher['source_type'] ?? '');
    if (isset($moduleSourceTypes[$voucherSourceType]) && !in_array($voucherSourceType, $allowModuleSources, true)) {
        return 'This voucher was posted by ' . $moduleSourceTypes[$voucherSourceType] . ' — deleting or cancelling it here would desync that register from the books.';
    }
    foreach (voucher_mutation_ref_tables() as $refTable => $refLabel) {
        if (voucher_reference_count($refTable, $voucherId) > 0) {
            return 'This voucher backs ' . $refLabel . ' in the fixed-asset register. Correct it from the asset or lease page — removing it here would leave the register claiming a posting the ledger no longer has.';
        }
    }
    return null;
}

/**
 * Permanently removes a voucher with its entries and attachments (both
 * cascade on the FK). Callers gate WHO may delete; this enforces WHAT may
 * be deleted: company scope, no reconciled entries, no locked period.
 */
function delete_voucher_with_entries(int $voucherId, int $companyId, ?int $actorId = null): array
{
    $stmt = db()->prepare('SELECT * FROM vouchers WHERE id = :id AND company_id = :company_id LIMIT 1');
    $stmt->execute(['id' => $voucherId, 'company_id' => $companyId]);
    $voucher = $stmt->fetch();
    if (!$voucher) {
        return ['ok' => false, 'error' => 'Voucher not found for this company.', 'voucher_no' => ''];
    }

    // Invoice-family vouchers may be deleted here because their register rows
    // can be rolled back in the same transaction (invoice returns to draft,
    // payment becomes cancelled) — the register never claims a posting the
    // ledger no longer has. Inventory/manufacturing/fixed-asset vouchers stay
    // hard-blocked: their reversal must run through their own module.
    $cascadableSources = ['task_invoice', 'invoice_payment_request'];
    $sourceType = (string) ($voucher['source_type'] ?? '');
    $sourceId = (int) ($voucher['source_id'] ?? 0);
    $blocker = voucher_mutation_blocker($voucher, $cascadableSources);
    if ($blocker !== null) {
        return ['ok' => false, 'error' => $blocker, 'voucher_no' => (string) $voucher['voucher_no']];
    }

    $registerNote = '';
    if ($sourceType === 'task_invoice' && $sourceId > 0 && table_exists('invoice_payment_requests')) {
        $payCheck = db()->prepare("SELECT COUNT(*) FROM invoice_payment_requests WHERE invoice_id = :iid AND status IN ('paid', 'partial')");
        $payCheck->execute(['iid' => $sourceId]);
        if ((int) $payCheck->fetchColumn() > 0) {
            return ['ok' => false, 'error' => 'This sales voucher\'s invoice has recorded payments. Delete the payment (receipt) vouchers first, then this one.', 'voucher_no' => (string) $voucher['voucher_no']];
        }
    }

    // Collect attachment paths now, unlink only after the DB commit succeeds.
    $attachmentPaths = [];
    if (table_exists('voucher_attachments')) {
        $fileStmt = db()->prepare('SELECT file_path FROM voucher_attachments WHERE voucher_id = :id');
        $fileStmt->execute(['id' => $voucherId]);
        $attachmentPaths = $fileStmt->fetchAll(PDO::FETCH_COLUMN);
    }

    $ownsTransaction = !db()->inTransaction();
    if ($ownsTransaction) {
        db()->beginTransaction();
    }
    try {
        if ($sourceType === 'task_invoice' && $sourceId > 0 && table_exists('task_invoices')) {
            db()->prepare("UPDATE task_invoices SET status = 'draft' WHERE id = :id AND company_id = :cid")
                ->execute(['id' => $sourceId, 'cid' => $companyId]);
            $registerNote = ' Its invoice was returned to draft so the register matches the books.';
        }
        if ($sourceType === 'invoice_payment_request' && $sourceId > 0 && table_exists('invoice_payment_requests')) {
            $reqStmt = db()->prepare('SELECT invoice_id FROM invoice_payment_requests WHERE id = :id LIMIT 1');
            $reqStmt->execute(['id' => $sourceId]);
            $paidInvoiceId = (int) ($reqStmt->fetchColumn() ?: 0);
            db()->prepare("UPDATE invoice_payment_requests SET status = 'cancelled' WHERE id = :id")
                ->execute(['id' => $sourceId]);
            if (table_exists('invoice_payment_receipts')) {
                db()->prepare('DELETE FROM invoice_payment_receipts WHERE payment_request_id = :id')
                    ->execute(['id' => $sourceId]);
            }
            // With that payment gone, a fully-paid invoice drops back to issued.
            if ($paidInvoiceId > 0 && table_exists('task_invoices')) {
                $remainStmt = db()->prepare("SELECT COUNT(*) FROM invoice_payment_requests WHERE invoice_id = :iid AND status IN ('paid', 'partial')");
                $remainStmt->execute(['iid' => $paidInvoiceId]);
                if ((int) $remainStmt->fetchColumn() === 0) {
                    db()->prepare("UPDATE task_invoices SET status = 'issued' WHERE id = :id AND company_id = :cid AND status = 'paid'")
                        ->execute(['id' => $paidInvoiceId, 'cid' => $companyId]);
                }
            }
            $registerNote = ' Its payment record was cancelled so the register matches the books.';
        }

        // A sales or purchase voucher that moved goods gives them back. The
        // foreign key would cascade the movement rows away on its own, but the
        // cost layers would go on remembering them and the cost journal the
        // movement posted would be left behind — so release it properly, and
        // replay every item involved once the delete has committed.
        $releasedItems = function_exists('voucher_stock_clear') ? voucher_stock_clear($companyId, $voucherId) : [];
        if ($releasedItems !== []) {
            $registerNote .= ' ' . count($releasedItems) . ' stock item(s) released back to the shelf.';
        }

        db()->prepare('DELETE FROM vouchers WHERE id = :id AND company_id = :company_id')
            ->execute(['id' => $voucherId, 'company_id' => $companyId]);

        if ($ownsTransaction) {
            db()->commit();
        }
        // After the commit, so that a replay that cannot balance some legacy
        // item's history never rolls back a deletion that already succeeded.
        foreach ($releasedItems as $releasedItemId) {
            inv_rebuild_item($companyId, (int) $releasedItemId);
        }
    } catch (Throwable $deleteException) {
        if ($ownsTransaction && db()->inTransaction()) {
            db()->rollBack();
        }
        return ['ok' => false, 'error' => 'Could not delete the voucher: ' . $deleteException->getMessage(), 'voucher_no' => (string) $voucher['voucher_no']];
    }

    foreach ($attachmentPaths as $filePath) {
        $absolute = __DIR__ . '/../public_html/' . ltrim((string) $filePath, '/');
        if (is_file($absolute)) {
            @unlink($absolute);
        }
    }

    $summary = 'Voucher ' . $voucher['voucher_no'] . ' (' . $voucher['voucher_type'] . ', ' . number_format((float) $voucher['total_amount'], 2) . ') deleted.' . $registerNote;
    security_event('voucher_deleted', 'success', $summary, $companyId, $actorId);
    log_activity('voucher', $voucherId, 'deleted', $summary, $actorId);

    return ['ok' => true, 'error' => null, 'voucher_no' => (string) $voucher['voucher_no']];
}

/**
 * ADMIN-ONLY forced deletion of a voucher the normal delete path blocks —
 * module-posted (payroll, inventory, manufacturing, fixed assets, leases,
 * openings) or bank-reconciled entries. It is NOT a blind DELETE: inside one
 * transaction it (1) un-reconciles the voucher's entries, (2) rolls back or
 * unlinks every register row this app knows points at the voucher — so the
 * module stops claiming a posting the ledger no longer has — then (3) deletes
 * the voucher (entries cascade). A written reason (>= 10 chars) is mandatory
 * and the whole action lands in the security log. Period locks and closed
 * fiscal years still refuse: unlock the period / reopen the year first — force
 * delete overrides MODULE ownership, never the accounting calendar.
 * Returns ['ok' => bool, 'error' => ?string, 'voucher_no' => string, 'summary' => string].
 */
function force_delete_voucher(int $voucherId, int $companyId, string $reason, ?int $actorId = null): array
{
    if (function_exists('faj_blocker') && ($assetBlock=faj_blocker($voucherId))) return ['ok'=>false,'error'=>$assetBlock,'voucher_no'=>'','summary'=>''];
    $actor = current_user();
    if (!$actor || (string) ($actor['role'] ?? '') !== 'admin') {
        return ['ok' => false, 'error' => 'Only an admin can force-delete a voucher.', 'voucher_no' => '', 'summary' => ''];
    }
    $reason = trim($reason);
    if (mb_strlen($reason) < 10) {
        return ['ok' => false, 'error' => 'Give a reason of at least 10 characters — it is kept in the security log.', 'voucher_no' => '', 'summary' => ''];
    }
    $stmt = db()->prepare('SELECT * FROM vouchers WHERE id = :id AND company_id = :cid LIMIT 1');
    $stmt->execute(['id' => $voucherId, 'cid' => $companyId]);
    $voucher = $stmt->fetch();
    if (!$voucher) {
        return ['ok' => false, 'error' => 'Voucher not found for this company.', 'voucher_no' => '', 'summary' => ''];
    }
    $voucherNo = (string) $voucher['voucher_no'];
    if (function_exists('business_note_blocker') && ($returnBlock = business_note_blocker($voucherId)) !== null) {
        return ['ok' => false, 'error' => $returnBlock, 'voucher_no' => $voucherNo, 'summary' => ''];
    }
    $sourceType = (string) ($voucher['source_type'] ?? '');
    $sourceId = (int) ($voucher['source_id'] ?? 0);

    // The accounting calendar is never overridden — only module ownership is.
    $calendarDate = (string) ($voucher['voucher_date'] ?? '');
    $voucherFyId = (int) ($voucher['fiscal_year_id'] ?? 0);
    if ($calendarDate !== '' && is_period_locked($companyId, $voucherFyId, $calendarDate)) {
        return ['ok' => false, 'error' => 'This voucher sits in a locked accounting period. Unlock the period first — force delete does not override the calendar.', 'voucher_no' => $voucherNo, 'summary' => ''];
    }
    if ($voucherFyId > 0) {
        $vFy = fiscal_year_by_id($voucherFyId);
        $vFyStatus = $vFy ? fiscal_year_status($vFy) : '';
        if (in_array($vFyStatus, ['closed', 'locked'], true)) {
            return ['ok' => false, 'error' => 'Fiscal year ' . ($vFy['label'] ?? '') . ' is ' . $vFyStatus . '. Reopen the year first — force delete does not override the calendar.', 'voucher_no' => $voucherNo, 'summary' => ''];
        }
    }

    $notes = [];
    $ownsTransaction = !db()->inTransaction();
    if ($ownsTransaction) {
        db()->beginTransaction();
    }
    try {
        // 1. Un-reconcile (audited via the summary + security event).
        if (column_exists('voucher_entries', 'reconciled_at')) {
            $recStmt = db()->prepare('SELECT COUNT(*) FROM voucher_entries WHERE voucher_id = :id AND reconciled_at IS NOT NULL');
            $recStmt->execute(['id' => $voucherId]);
            $reconciledCount = (int) $recStmt->fetchColumn();
            if ($reconciledCount > 0) {
                db()->prepare('UPDATE voucher_entries SET reconciled_at = NULL WHERE voucher_id = :id')->execute(['id' => $voucherId]);
                $notes[] = $reconciledCount . ' bank-reconciled entr' . ($reconciledCount === 1 ? 'y' : 'ies') . ' un-reconciled (re-run the bank reconciliation)';
            }
        }

        // 2. Register rollback per source, so no module keeps claiming this posting.
        switch ($sourceType) {
            case 'payroll_run':
                if ($sourceId > 0 && table_exists('payroll_runs')) {
                    db()->prepare("UPDATE payroll_runs SET accrual_voucher_id = NULL, posted_at = NULL,
                            status = IF(status = 'posted', 'approved', status) WHERE id = :id AND company_id = :cid")
                        ->execute(['id' => $sourceId, 'cid' => $companyId]);
                    $notes[] = 'payroll run #' . $sourceId . ' marked accrual-unposted (re-post from Payroll)';
                }
                break;
            case 'payroll_payment':
                if ($sourceId > 0 && table_exists('payroll_runs')) {
                    db()->prepare("UPDATE payroll_runs SET payment_voucher_id = NULL, paid_at = NULL,
                            status = IF(status = 'paid', IF(accrual_voucher_id IS NULL, 'approved', 'posted'), status)
                            WHERE id = :id AND company_id = :cid")
                        ->execute(['id' => $sourceId, 'cid' => $companyId]);
                    $notes[] = 'payroll run #' . $sourceId . ' marked unpaid (record the payment again from Payroll)';
                }
                break;
            case 'inventory_movement':
            case 'manufacturing_order':
            case 'manufacturing_order_start':
            case 'inventory_nrv_assessment':
            case 'inventory_nrv_release':
                if (table_exists('inventory_transactions')) {
                    $unlink = db()->prepare('UPDATE inventory_transactions SET voucher_id = NULL WHERE voucher_id = :vid AND company_id = :cid');
                    $unlink->execute(['vid' => $voucherId, 'cid' => $companyId]);
                    if ($unlink->rowCount() > 0) {
                        $notes[] = $unlink->rowCount() . ' stock movement(s) kept, unlinked from the books (stock quantities unchanged; the GL no longer carries their value)';
                    }
                }
                if (table_exists('inventory_nrv_assessments') && column_exists('inventory_nrv_assessments', 'voucher_id')) {
                    db()->prepare('UPDATE inventory_nrv_assessments SET voucher_id = NULL WHERE voucher_id = :vid')->execute(['vid' => $voucherId]);
                }
                break;
            case 'inventory_opening':
                $notes[] = 'item keeps its master opening quantity; saving the item (or the opening backfill) re-posts the voucher';
                break;
            case 'task_advance':
            case 'advance_applied':
                $notes[] = 'ADVANCE register may now reference a missing posting — re-record the advance if it is still owed';
                break;
            case 'asset_depreciation':
                if (table_exists('asset_depreciation_schedule')) {
                    $dep = db()->prepare('UPDATE asset_depreciation_schedule SET posted = 0, voucher_id = NULL WHERE voucher_id = :vid AND company_id = :cid');
                    $dep->execute(['vid' => $voucherId, 'cid' => $companyId]);
                    if ($dep->rowCount() > 0) {
                        $notes[] = $dep->rowCount() . ' depreciation schedule period(s) marked unposted (re-run depreciation posting)';
                    }
                }
                break;
            case 'lease_period':
                if (table_exists('lease_schedule_lines') && column_exists('lease_schedule_lines', 'voucher_id')) {
                    $lp = db()->prepare('UPDATE lease_schedule_lines SET voucher_id = NULL' . (column_exists('lease_schedule_lines', 'posted') ? ', posted = 0' : '') . ' WHERE voucher_id = :vid');
                    $lp->execute(['vid' => $voucherId]);
                    if ($lp->rowCount() > 0) {
                        $notes[] = $lp->rowCount() . ' lease schedule period(s) marked unposted (re-post from the lease page)';
                    }
                }
                break;
            case 'task_invoice':
                if ($sourceId > 0 && table_exists('task_invoices')) {
                    db()->prepare("UPDATE task_invoices SET status = 'draft' WHERE id = :id AND company_id = :cid")
                        ->execute(['id' => $sourceId, 'cid' => $companyId]);
                    $notes[] = 'invoice returned to draft';
                }
                break;
            case 'invoice_payment_request':
                if ($sourceId > 0 && table_exists('invoice_payment_requests')) {
                    db()->prepare("UPDATE invoice_payment_requests SET status = 'cancelled' WHERE id = :id")->execute(['id' => $sourceId]);
                    if (table_exists('invoice_payment_receipts')) {
                        db()->prepare('DELETE FROM invoice_payment_receipts WHERE payment_request_id = :id')->execute(['id' => $sourceId]);
                    }
                    $notes[] = 'payment request cancelled and its receipt removed';
                }
                break;
            default:
                // Fixed-asset acquisition/disposal/impairment, ledger/party
                // openings, gateway settlements, everything else: unlink any
                // register row that stores this voucher id, then warn.
                foreach ([
                    ['fixed_assets', 'acquisition_voucher_id'],
                    ['asset_impairments', 'voucher_id'],
                    ['asset_disposals', 'voucher_id'],
                    ['lease_contracts', 'commencement_voucher_id'],
                ] as [$regTable, $regColumn]) {
                    if (table_exists($regTable) && column_exists($regTable, $regColumn)) {
                        db()->prepare("UPDATE `$regTable` SET `$regColumn` = NULL WHERE `$regColumn` = :vid")->execute(['vid' => $voucherId]);
                    }
                }
                if ($sourceType !== '') {
                    $notes[] = 'source ' . $sourceType . ' register may need re-posting from its own module';
                }
                break;
        }

        // 3. Any stock this voucher moved, and the cost journals that carried
        // its value — the foreign key would cascade the movements away on its
        // own, but the layers and those journals would be left behind.
        $forceReleasedItems = function_exists('voucher_stock_clear') ? voucher_stock_clear($companyId, $voucherId) : [];
        if ($forceReleasedItems !== []) {
            $notes[] = count($forceReleasedItems) . ' stock item(s) released back to the shelf';
        }

        // 4. The voucher itself (entries cascade on the FK).
        db()->prepare('DELETE FROM vouchers WHERE id = :id AND company_id = :cid')->execute(['id' => $voucherId, 'cid' => $companyId]);

        if ($ownsTransaction) {
            db()->commit();
        }
        foreach ($forceReleasedItems as $releasedItemId) {
            inv_rebuild_item($companyId, (int) $releasedItemId);
        }
    } catch (Throwable $forceException) {
        if ($ownsTransaction && db()->inTransaction()) {
            db()->rollBack();
        }
        return ['ok' => false, 'error' => 'Force delete failed: ' . $forceException->getMessage(), 'voucher_no' => $voucherNo, 'summary' => ''];
    }

    $summary = 'FORCE-DELETED voucher ' . $voucherNo . ' (' . $sourceType . ', ' . number_format((float) $voucher['total_amount'], 2) . '). Reason: ' . $reason
        . ($notes !== [] ? ' — ' . implode('; ', $notes) . '.' : '');
    security_event('voucher_force_deleted', 'warning', $summary, $companyId, $actorId);
    log_activity('voucher', $voucherId, 'force_deleted', $summary, $actorId);

    return ['ok' => true, 'error' => null, 'voucher_no' => $voucherNo, 'summary' => implode('; ', $notes)];
}

function auto_post_order_payment_voucher(int $orderId, ?int $actorId = null): void
{
    if (!table_exists('vouchers') || !table_exists('voucher_entries') || !table_exists('ledgers')) {
        return;
    }

    $order = order_by_id($orderId);
    if (!$order || ($order['payment_status'] ?? 'pending') !== 'paid') {
        return;
    }

    $existingStmt = db()->prepare('SELECT id FROM vouchers WHERE source_type = :source_type AND source_id = :source_id LIMIT 1');
    $existingStmt->execute([
        'source_type' => 'order_payment',
        'source_id' => $orderId,
    ]);
    if ($existingStmt->fetch()) {
        return;
    }

    $companyId = current_company_id();
    $fiscalYearId = current_fiscal_year_id();
    if ($companyId <= 0 || $fiscalYearId <= 0) {
        $default = resolve_default_company_and_fiscal_year();
        if (!$default) {
            return;
        }
        $companyId = (int) $default['company']['id'];
        $fiscalYearId = (int) $default['fiscal_year']['id'];
    }

    $cashLedger = get_mapped_ledger($companyId, 'default_cash_bank');
    $revenueLedger = get_mapped_ledger($companyId, 'default_hosting_revenue');
    if (!$cashLedger || !$revenueLedger) {
        return;
    }

    $amount = round((float) $order['amount'], 2);
    if ($amount <= 0) {
        return;
    }

    $voucherNo = 'PV-' . date('Ymd') . '-' . str_pad((string) $orderId, 6, '0', STR_PAD_LEFT);
    $voucherId = create_voucher_with_entries([
        'company_id' => $companyId,
        'fiscal_year_id' => $fiscalYearId,
        'voucher_no' => $voucherNo,
        'voucher_type' => 'payment',
        'source_type' => 'order_payment',
        'source_id' => $orderId,
        'narration' => 'Auto posted order payment for order #' . $orderId,
        'total_amount' => $amount,
        'status' => 'posted',
        'posted_by' => $actorId,
        'posted_at' => date('Y-m-d H:i:s'),
    ], [
        [
            'ledger_id' => (int) $cashLedger['id'],
            'entry_type' => 'debit',
            'amount' => $amount,
            'memo' => 'Cash/bank received',
        ],
        [
            'ledger_id' => (int) $revenueLedger['id'],
            'entry_type' => 'credit',
            'amount' => $amount,
            'memo' => 'Hosting revenue recognized',
        ],
    ]);

    log_activity('order', $orderId, 'voucher_posted', 'Auto-posted payment voucher #' . $voucherId . '.', $actorId);
}

function auto_post_order_refund_voucher(int $orderId, ?int $actorId = null): void
{
    if (!table_exists('vouchers') || !table_exists('voucher_entries') || !table_exists('ledgers')) {
        return;
    }

    $order = order_by_id($orderId);
    if (!$order || ($order['payment_status'] ?? 'pending') !== 'refunded') {
        return;
    }

    $existingStmt = db()->prepare('SELECT id FROM vouchers WHERE source_type = :source_type AND source_id = :source_id LIMIT 1');
    $existingStmt->execute([
        'source_type' => 'order_refund',
        'source_id' => $orderId,
    ]);
    if ($existingStmt->fetch()) {
        return;
    }

    $companyId = current_company_id();
    $fiscalYearId = current_fiscal_year_id();
    if ($companyId <= 0 || $fiscalYearId <= 0) {
        $default = resolve_default_company_and_fiscal_year();
        if (!$default) {
            return;
        }
        $companyId = (int) $default['company']['id'];
        $fiscalYearId = (int) $default['fiscal_year']['id'];
    }

    $cashLedger = get_mapped_ledger($companyId, 'default_cash_bank');
    $revenueLedger = get_mapped_ledger($companyId, 'default_hosting_revenue');
    if (!$cashLedger || !$revenueLedger) {
        return;
    }

    $amount = round((float) $order['amount'], 2);
    if ($amount <= 0) {
        return;
    }

    $voucherNo = 'RV-' . date('Ymd') . '-' . str_pad((string) $orderId, 6, '0', STR_PAD_LEFT);
    $voucherId = create_voucher_with_entries([
        'company_id' => $companyId,
        'fiscal_year_id' => $fiscalYearId,
        'voucher_no' => $voucherNo,
        'voucher_type' => 'journal',
        'source_type' => 'order_refund',
        'source_id' => $orderId,
        'narration' => 'Auto-posted refund voucher for order #' . $orderId,
        'total_amount' => $amount,
        'status' => 'posted',
        'posted_by' => $actorId,
        'posted_at' => date('Y-m-d H:i:s'),
    ], [
        [
            'ledger_id' => (int) $revenueLedger['id'],
            'entry_type' => 'debit',
            'amount' => $amount,
            'memo' => 'Revenue reversal',
        ],
        [
            'ledger_id' => (int) $cashLedger['id'],
            'entry_type' => 'credit',
            'amount' => $amount,
            'memo' => 'Cash/bank paid out',
        ],
    ]);

    log_activity('order', $orderId, 'refund_voucher_posted', 'Auto-posted refund voucher #' . $voucherId . '.', $actorId);
}

/**
 * Issue stock and post COGS for every item line of a goods invoice
 * (invoice_source_type inventory or manufacturing, status issued/paid).
 *
 * Lines are aggregated per item and the movement is idempotent — an item that
 * already has a 'sale' movement referencing this invoice number is skipped —
 * so the function can safely run again on the draft→issued/paid transition or
 * as a retry after a mapping failure. Returns human-readable notes.
 */
function invoice_issue_inventory_stock(int $invoiceId, ?int $actorId = null): array
{
    if (!table_exists('task_invoices') || !table_exists('inventory_transactions') || !table_exists('invoice_line_items')) {
        return [];
    }

    $invoiceStmt = db()->prepare('SELECT * FROM task_invoices WHERE id = :id LIMIT 1');
    $invoiceStmt->execute(['id' => $invoiceId]);
    $invoice = $invoiceStmt->fetch();
    if (!$invoice
        || !in_array((string) ($invoice['invoice_source_type'] ?? ''), ['inventory', 'manufacturing'], true)
        || !in_array((string) ($invoice['status'] ?? ''), ['issued', 'paid'], true)) {
        return [];
    }

    $companyId = (int) $invoice['company_id'];
    $invoiceNo = (string) $invoice['invoice_no'];
    $issuedOn = (string) ($invoice['issued_on'] ?? date('Y-m-d'));
    $partyId = (int) ($invoice['party_id'] ?? 0);
    $fiscalYearId = current_fiscal_year_id() ?: null;
    $actorId = (int) ($actorId ?? 0);

    // One movement per item: aggregate the invoice's lines.
    $lineStmt = db()->prepare('
        SELECT item_id, SUM(quantity) AS quantity, SUM(taxable_amount) AS taxable_amount
        FROM invoice_line_items
        WHERE invoice_id = :invoice_id AND item_id IS NOT NULL
        GROUP BY item_id
    ');
    $lineStmt->execute(['invoice_id' => $invoiceId]);
    $itemLines = $lineStmt->fetchAll();
    if ($itemLines === []) {
        return [];
    }

    $hasWarehouseCols = column_exists('inventory_transactions', 'warehouse_id')
        && column_exists('inventory_items', 'default_warehouse_id');

    $itemStmt = db()->prepare('
        SELECT i.*, i.opening_qty + COALESCE((SELECT SUM(t.qty_in - t.qty_out) FROM inventory_transactions t WHERE t.item_id = i.id), 0) AS on_hand
        FROM inventory_items i WHERE i.id = :id AND i.company_id = :company_id LIMIT 1
    ');
    $existsStmt = db()->prepare('
        SELECT COUNT(*) FROM inventory_transactions
        WHERE company_id = :company_id AND item_id = :item_id AND transaction_type = \'sale\' AND ref_no = :ref_no
    ');
    $insertSql = '
        INSERT INTO inventory_transactions (
            company_id, fiscal_year_id, item_id, transaction_type, ref_no, transaction_date,
            qty_in, qty_out, rate, amount, notes' . ($hasWarehouseCols ? ', warehouse_id' : '') . '
        ) VALUES (
            :company_id, :fiscal_year_id, :item_id, \'sale\', :ref_no, :transaction_date,
            0, :qty_out, :rate, :amount, :notes' . ($hasWarehouseCols ? ', :warehouse_id' : '') . '
        )';
    $insertStmt = db()->prepare($insertSql);

    $notes = [];
    foreach ($itemLines as $line) {
        $itemId = (int) $line['item_id'];
        $quantity = round((float) $line['quantity'], 3);
        $taxable = round((float) $line['taxable_amount'], 2);
        if ($itemId <= 0 || $quantity <= 0) {
            continue;
        }

        $existsStmt->execute(['company_id' => $companyId, 'item_id' => $itemId, 'ref_no' => $invoiceNo]);
        if ((int) $existsStmt->fetchColumn() > 0) {
            continue; // Already issued for this invoice.
        }

        $itemStmt->execute(['id' => $itemId, 'company_id' => $companyId]);
        $item = $itemStmt->fetch();
        if (!$item) {
            continue;
        }

        $rate = $quantity > 0 ? round($taxable / $quantity, 2) : 0.0;
        $warehouseId = $hasWarehouseCols ? ((int) ($item['default_warehouse_id'] ?? 0) ?: null) : null;

        try {
            db()->beginTransaction();
            $insertParams = [
                'company_id' => $companyId,
                'fiscal_year_id' => $fiscalYearId,
                'item_id' => $itemId,
                'ref_no' => $invoiceNo,
                'transaction_date' => $issuedOn,
                'qty_out' => $quantity,
                'rate' => $rate,
                'amount' => $taxable,
                'notes' => 'Auto stock issue from invoice ' . $invoiceNo,
            ];
            if ($hasWarehouseCols) {
                $insertParams['warehouse_id'] = $warehouseId;
            }
            $insertStmt->execute($insertParams);
            $txnId = (int) db()->lastInsertId();

            $issueValue = inv_apply_movement(
                $companyId,
                $itemId,
                0.0,
                $quantity,
                $rate,
                $issuedOn,
                (string) ($item['valuation_method'] ?? 'weighted_average'),
                $txnId,
                $warehouseId
            );

            $voucherId = 0;
            try {
                $voucherId = inv_post_movement_voucher(
                    $companyId,
                    $fiscalYearId,
                    $txnId,
                    'sale',
                    $item,
                    'out',
                    $issueValue,
                    $issuedOn,
                    $actorId,
                    $partyId > 0 ? $partyId : null
                );
            } catch (RuntimeException $mapException) {
                if (!str_starts_with($mapException->getMessage(), 'MAP_MISSING:')) {
                    throw $mapException;
                }
                $notes[] = $item['sku'] . ' stock recorded — map its inventory ledgers to auto-post COGS.';
            }
            if ($voucherId > 0) {
                db()->prepare('UPDATE inventory_transactions SET voucher_id = :vid WHERE id = :id AND company_id = :cid')
                    ->execute(['vid' => $voucherId, 'id' => $txnId, 'cid' => $companyId]);
            }

            // Written-down stock sold through an invoice must release its share
            // of the NRV allowance exactly as a manual sale does (IAS 2.34).
            [$allowanceReleased, ] = inv_post_allowance_release(
                $companyId,
                $fiscalYearId,
                $txnId,
                $item,
                'sale',
                'out',
                $quantity,
                (float) ($item['on_hand'] ?? 0),
                $issuedOn,
                $actorId,
                $voucherId,
                $issueValue
            );
            if ($allowanceReleased > 0) {
                $notes[] = $item['sku'] . ' NRV allowance released: ' . site_currency_symbol() . number_format($allowanceReleased, 2) . '.';
            }
            db()->commit();
        } catch (Throwable $stockException) {
            if (db()->inTransaction()) {
                db()->rollBack();
            }
            $notes[] = $item['sku'] . ' stock movement failed: ' . $stockException->getMessage();
        }
    }

    return $notes;
}

/**
 * Posts the sales revenue / receivable / tax voucher for an invoice.
 * Returns null when the voucher was posted (or already existed), otherwise a
 * short human-readable reason the caller can surface. Pure environment /
 * idempotency conditions (accounting tables absent, voucher already posted)
 * also return null so deployments without the accounting module are unaffected.
 */
function auto_post_task_invoice_voucher(int $invoiceId, ?int $actorId = null): ?string
{
    if (table_exists('voucher_billing')) {
        $linked = db()->prepare("SELECT voucher_id FROM voucher_billing WHERE kind='sales' AND document_id=?");
        $linked->execute([$invoiceId]);
        if ($linked->fetchColumn()) return null;
    }
    if (!table_exists('vouchers') || !table_exists('voucher_entries') || !table_exists('ledgers')) {
        return null;
    }

    $existingStmt = db()->prepare('SELECT id FROM vouchers WHERE source_type = :source_type AND source_id = :source_id LIMIT 1');
    $existingStmt->execute([
        'source_type' => 'task_invoice',
        'source_id' => $invoiceId,
    ]);
    if ($existingStmt->fetch()) {
        return null; // Already posted — idempotent success.
    }

    $invoiceStmt = db()->prepare('SELECT * FROM task_invoices WHERE id = :id LIMIT 1');
    $invoiceStmt->execute(['id' => $invoiceId]);
    $invoice = $invoiceStmt->fetch();
    if (!$invoice) {
        return 'invoice record not found';
    }

    $companyId = current_company_id();
    $fiscalYearId = current_fiscal_year_id();
    if ($companyId <= 0 || $fiscalYearId <= 0) {
        $default = resolve_default_company_and_fiscal_year();
        if (!$default) {
            return 'no active company or fiscal year';
        }
        $companyId = (int) $default['company']['id'];
        $fiscalYearId = (int) $default['fiscal_year']['id'];
    }

    $revenueLedger = get_mapped_ledger($companyId, 'default_service_revenue');
    $taxPayableLedger = get_mapped_ledger($companyId, 'default_tax_payable');
    $excisePayableLedger = get_mapped_ledger($companyId, 'default_excise_payable');
    if (!$revenueLedger) {
        return 'sales revenue ledger is not mapped for this company';
    }

    // Receivable posts to the client's own ledger under Trade Receivables;
    // the mapped generic AR ledger is only the no-party fallback.
    $invoicePartyId = invoice_party_id($invoice, $companyId);
    $receivableLedgerId = $invoicePartyId > 0 ? ensure_party_ledger($companyId, $invoicePartyId, 'receivable') : 0;
    if ($receivableLedgerId <= 0) {
        $receivableLedger = get_mapped_ledger($companyId, 'default_accounts_receivable');
        $receivableLedgerId = (int) ($receivableLedger['id'] ?? 0);
    }
    if ($receivableLedgerId <= 0) {
        return 'receivable ledger could not be resolved';
    }

    // The VAT columns default to 0.00 (not NULL), so null-coalescing alone
    // never reaches `amount` on rows written by amount-only insert paths.
    // Rebuild the missing figures exactly like the printed invoice does, or
    // the voucher silently never posts (taxable 0) / posts without VAT.
    $taxableAmount = round((float) ($invoice['taxable_amount'] ?? 0), 2);
    if ($taxableAmount <= 0) {
        $taxableAmount = round((float) ($invoice['amount'] ?? 0), 2);
    }
    $exciseAmount = round((float) ($invoice['excise_amount'] ?? 0), 2);
    $vatAmount = round((float) ($invoice['vat_amount'] ?? 0), 2);
    if ($vatAmount <= 0 && ($taxableAmount + $exciseAmount) > 0) {
        $vatAmount = round(($taxableAmount + $exciseAmount) * (((float) ($invoice['vat_rate'] ?? 13.00)) / 100), 2);
    }
    $totalAmount = round((float) ($invoice['total_amount'] ?? 0), 2);
    if ($totalAmount <= 0) {
        $totalAmount = round($taxableAmount + $exciseAmount + $vatAmount, 2);
    }
    if ($totalAmount <= 0 || $taxableAmount <= 0) {
        return 'invoice has no taxable amount to post';
    }
    if ($exciseAmount > 0 && !$excisePayableLedger) {
        return 'excise payable ledger is not mapped';
    }
    if ($vatAmount > 0 && !$taxPayableLedger) {
        return 'VAT payable ledger is not mapped';
    }

    // Goods invoices credit the 'sales_revenue' ledger mapped per item /
    // category / global (inventory_ledger_mappings); anything unmapped and all
    // service invoices fall back to the company's default service revenue.
    $revenueSplits = [];
    $isGoodsInvoice = in_array((string) ($invoice['invoice_source_type'] ?? ''), ['inventory', 'manufacturing'], true);
    if ($isGoodsInvoice && table_exists('invoice_line_items') && function_exists('inv_resolve_mapping')) {
        $revenueLineStmt = db()->prepare('
            SELECT li.item_id, li.taxable_amount, ii.category
            FROM invoice_line_items li
            LEFT JOIN inventory_items ii ON ii.id = li.item_id
            WHERE li.invoice_id = :invoice_id
        ');
        $revenueLineStmt->execute(['invoice_id' => $invoiceId]);
        foreach ($revenueLineStmt->fetchAll() as $revenueLine) {
            $lineTaxable = round((float) $revenueLine['taxable_amount'], 2);
            if ($lineTaxable <= 0) {
                continue;
            }
            $mapped = !empty($revenueLine['item_id'])
                ? inv_resolve_mapping($companyId, 'sales_revenue', (int) $revenueLine['item_id'], $revenueLine['category'] ?? null)
                : null;
            // inv_resolve_mapping returns the resolved LEDGER row, so its key is id.
            $ledgerId = (int) ($mapped['id'] ?? 0) ?: (int) $revenueLedger['id'];
            $revenueSplits[$ledgerId] = round(($revenueSplits[$ledgerId] ?? 0) + $lineTaxable, 2);
        }
        // Any difference between the header taxable figure and the line sum
        // (rounding, header-level adjustments) stays on the default ledger.
        $splitTotal = round(array_sum($revenueSplits), 2);
        $splitDelta = round($taxableAmount - $splitTotal, 2);
        if (abs($splitDelta) >= 0.01) {
            $defaultLedgerId = (int) $revenueLedger['id'];
            $revenueSplits[$defaultLedgerId] = round(($revenueSplits[$defaultLedgerId] ?? 0) + $splitDelta, 2);
            if ($revenueSplits[$defaultLedgerId] <= 0) {
                unset($revenueSplits[$defaultLedgerId]);
            }
        }
    }
    if ($revenueSplits === []) {
        $revenueSplits = [(int) $revenueLedger['id'] => $taxableAmount];
    }

    $voucherNo = 'SV-' . date('Ymd') . '-' . str_pad((string) $invoiceId, 6, '0', STR_PAD_LEFT);
    $entries = [
        [
            'ledger_id' => $receivableLedgerId,
            'entry_type' => 'debit',
            'amount' => $totalAmount,
            'memo' => 'Amount receivable from client',
        ],
    ];
    foreach ($revenueSplits as $revenueLedgerIdSplit => $revenueAmountSplit) {
        if ($revenueAmountSplit <= 0) {
            continue;
        }
        $entries[] = [
            'ledger_id' => (int) $revenueLedgerIdSplit,
            'entry_type' => 'credit',
            'amount' => $revenueAmountSplit,
            'memo' => $isGoodsInvoice ? 'Sales revenue recognized' : 'Service revenue recognized',
        ];
    }
    if ($exciseAmount > 0 && $excisePayableLedger) {
        $entries[] = [
            'ledger_id' => (int) $excisePayableLedger['id'],
            'entry_type' => 'credit',
            'amount' => $exciseAmount,
            'memo' => 'Excise duty payable on invoice',
        ];
    }
    if ($vatAmount > 0 && $taxPayableLedger) {
        $entries[] = [
            'ledger_id' => (int) $taxPayableLedger['id'],
            'entry_type' => 'credit',
            'amount' => $vatAmount,
            'memo' => 'VAT payable on invoice',
        ];
    }

    $voucherId = create_voucher_with_entries([
        'company_id' => $companyId,
        'fiscal_year_id' => $fiscalYearId,
        'voucher_no' => $voucherNo,
        'voucher_type' => 'sales',
        'source_type' => 'task_invoice',
        'source_id' => $invoiceId,
        'reference_no' => $invoice['invoice_no'] ?? null,
        'voucher_date' => $invoice['issued_on'] ?? date('Y-m-d'),
        'party_id' => $invoicePartyId > 0 ? $invoicePartyId : null,
        'narration' => 'Auto-posted sales voucher for invoice ' . ($invoice['invoice_no'] ?? '#' . $invoiceId),
        'total_amount' => $totalAmount,
        'status' => 'posted',
        'posted_by' => $actorId,
        'posted_at' => date('Y-m-d H:i:s'),
    ], $entries);

    log_activity('task_invoice', $invoiceId, 'voucher_posted', 'Auto-posted sales voucher #' . $voucherId . '.', $actorId);

    auto_post_client_mirror_invoice($invoiceId, $actorId);

    // Offset any advance the client paid before the task started, so the
    // receivable this invoice creates is shown net of the advance.
    if (is_file(__DIR__ . '/advance_engine.php')) {
        require_once __DIR__ . '/advance_engine.php';
        if (function_exists('apply_task_advance_to_invoice')) {
            apply_task_advance_to_invoice($invoiceId, $actorId);
        }
    }

    return null;
}

function auto_post_invoice_payment_voucher(int $paymentRequestId, ?int $actorId = null): void
{
    if (column_exists('invoice_payment_requests','source_voucher_id')) {
        $linked = db()->prepare('SELECT source_voucher_id FROM invoice_payment_requests WHERE id=?');
        $linked->execute([$paymentRequestId]);
        if ($linked->fetchColumn()) return;
    }
    if (!table_exists('vouchers') || !table_exists('voucher_entries') || !table_exists('ledgers') || !table_exists('invoice_payment_requests')) {
        return;
    }

    $existingStmt = db()->prepare('SELECT id FROM vouchers WHERE source_type = :source_type AND source_id = :source_id LIMIT 1');
    $existingStmt->execute([
        'source_type' => 'invoice_payment_request',
        'source_id' => $paymentRequestId,
    ]);
    if ($existingStmt->fetch()) {
        return;
    }

    $stmt = db()->prepare('
        SELECT pr.*, ti.invoice_no, ti.company_id AS invoice_company_id, ti.party_id AS invoice_party_id, ti.task_id AS invoice_task_id
        FROM invoice_payment_requests pr
        INNER JOIN task_invoices ti ON ti.id = pr.invoice_id
        WHERE pr.id = :id
        LIMIT 1
    ');
    $stmt->execute(['id' => $paymentRequestId]);
    $payment = $stmt->fetch();
    if (!$payment || !in_array((string) ($payment['status'] ?? ''), ['paid', 'partial'], true)) {
        return;
    }

    $companyId = (int) ($payment['company_id'] ?? $payment['invoice_company_id'] ?? 0);
    $fiscalYearId = current_fiscal_year_id();
    if ($companyId <= 0 || $fiscalYearId <= 0) {
        $default = resolve_default_company_and_fiscal_year();
        if (!$default) {
            return;
        }
        $companyId = $companyId > 0 ? $companyId : (int) $default['company']['id'];
        $fiscalYearId = (int) $default['fiscal_year']['id'];
    }

    $cashLedger = get_mapped_ledger($companyId, 'default_cash_bank');
    if (!$cashLedger) {
        return;
    }

    // Settle against the exact receivable ledger the invoice's sales
    // voucher debited (keeps old generic-AR invoices and new party-ledger
    // invoices each internally consistent). Fall back to the party's own
    // ledger, then to the mapped generic AR ledger.
    $invoicePartyId = invoice_party_id([
        'party_id' => $payment['invoice_party_id'] ?? null,
        'task_id' => $payment['invoice_task_id'] ?? null,
    ], $companyId);
    $receivableLedgerId = 0;
    try {
        // A sales voucher has exactly one debit leg: the receivable. Reuse
        // it verbatim so settlements always land where the invoice posted,
        // whatever ledger or group layout the company uses.
        $salesLegStmt = db()->prepare("SELECT ve.ledger_id
            FROM vouchers v
            INNER JOIN voucher_entries ve ON ve.voucher_id = v.id
            WHERE v.source_type = 'task_invoice' AND v.source_id = :invoice_id
              AND v.status = 'posted' AND ve.entry_type = 'debit'
            LIMIT 1");
        $salesLegStmt->execute(['invoice_id' => (int) $payment['invoice_id']]);
        $receivableLedgerId = (int) ($salesLegStmt->fetchColumn() ?: 0);
    } catch (Throwable $exception) {
        $receivableLedgerId = 0;
    }
    if ($receivableLedgerId <= 0 && $invoicePartyId > 0) {
        $receivableLedgerId = ensure_party_ledger($companyId, $invoicePartyId, 'receivable');
    }
    if ($receivableLedgerId <= 0) {
        $receivableLedger = get_mapped_ledger($companyId, 'default_accounts_receivable');
        $receivableLedgerId = (int) ($receivableLedger['id'] ?? 0);
    }
    if ($receivableLedgerId <= 0) {
        return;
    }

    $amount = round((float) ($payment['payment_amount'] ?? 0), 2);
    if ($amount <= 0) {
        return;
    }

    $voucherNo = 'RV-' . date('Ymd') . '-' . str_pad((string) $paymentRequestId, 6, '0', STR_PAD_LEFT);
    $voucherId = create_voucher_with_entries([
        'company_id' => $companyId,
        'fiscal_year_id' => $fiscalYearId,
        'voucher_no' => $voucherNo,
        'voucher_type' => 'receipt',
        'source_type' => 'invoice_payment_request',
        'source_id' => $paymentRequestId,
        'reference_no' => $payment['invoice_no'] ?? null,
        'voucher_date' => $payment['payment_received_on'] ?? date('Y-m-d'),
        'party_id' => $invoicePartyId > 0 ? $invoicePartyId : null,
        'narration' => 'Auto-posted receipt for invoice ' . ($payment['invoice_no'] ?? '#' . (int) $payment['invoice_id']),
        'total_amount' => $amount,
        'status' => 'posted',
        'posted_by' => $actorId,
        'posted_at' => date('Y-m-d H:i:s'),
    ], [
        [
            'ledger_id' => (int) $cashLedger['id'],
            'entry_type' => 'debit',
            'amount' => $amount,
            'memo' => 'Client payment received',
        ],
        [
            'ledger_id' => $receivableLedgerId,
            'entry_type' => 'credit',
            'amount' => $amount,
            'memo' => 'Accounts receivable settled',
        ],
    ]);

    log_activity('invoice_payment_request', $paymentRequestId, 'voucher_posted', 'Auto-posted receipt voucher #' . $voucherId . '.', $actorId);

    auto_post_client_mirror_payment($paymentRequestId, $actorId);
}

// ---------------------------------------------------------------------------
// Client-books mirror postings.
//
// Every firm-side invoice event has an equal-and-opposite meaning in the
// client's own books: the firm's income is the client's expense, the firm's
// receipt is the client's payment, the firm's discount given is the client's
// discount received. These helpers post that mirror voucher into the client's
// books company as DRAFT / PENDING APPROVAL flagged for the client, so the
// books never move without the client's owner/approver confirming. All are
// best-effort: a failure here must never break the firm-side posting.
// ---------------------------------------------------------------------------

/**
 * Resolves where a mirror voucher for this invoice should go: the client
 * profile (via the invoice's task, or its party's client_profile_id link),
 * that client's books company, and the books' active fiscal year.
 */
function client_mirror_target(array $invoice): ?array
{
    if (!table_exists('client_profiles') || !column_exists('client_profiles', 'books_company_id')) {
        return null;
    }

    $clientId = 0;
    $taskId = (int) ($invoice['task_id'] ?? 0);
    if ($taskId > 0 && table_exists('client_tasks')) {
        $stmt = db()->prepare('SELECT client_id FROM client_tasks WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $taskId]);
        $clientId = (int) ($stmt->fetchColumn() ?: 0);
    }
    $partyId = (int) ($invoice['party_id'] ?? 0);
    if ($clientId <= 0 && $partyId > 0 && column_exists('accounting_parties', 'client_profile_id')) {
        $stmt = db()->prepare('SELECT client_profile_id FROM accounting_parties WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $partyId]);
        $clientId = (int) ($stmt->fetchColumn() ?: 0);
    }
    if ($clientId <= 0) {
        return null;
    }

    $stmt = db()->prepare('SELECT * FROM client_profiles WHERE id = :id AND is_active = 1 LIMIT 1');
    $stmt->execute(['id' => $clientId]);
    $profile = $stmt->fetch();
    // Own books, or the company connected by code (work_connection.php).
    $booksCompanyId = $profile ? client_profile_books_company_id($profile) : 0;
    if (!$profile || $booksCompanyId <= 0) {
        return null;
    }

    $booksCompany = company_by_id($booksCompanyId);
    if (!$booksCompany || (int) ($booksCompany['is_active'] ?? 0) !== 1) {
        return null;
    }

    $fyStmt = db()->prepare('SELECT id FROM fiscal_years WHERE company_id = :cid AND is_active = 1 ORDER BY is_default DESC, start_date DESC LIMIT 1');
    $fyStmt->execute(['cid' => $booksCompanyId]);
    $fiscalYearId = (int) ($fyStmt->fetchColumn() ?: 0);
    if ($fiscalYearId <= 0) {
        return null;
    }

    $provider = company_by_id((int) ($invoice['company_id'] ?? 0));

    return [
        'client_id' => $clientId,
        'books_company_id' => $booksCompanyId,
        'fiscal_year_id' => $fiscalYearId,
        'provider_name' => (string) ($provider['name'] ?? 'Service provider'),
    ];
}

/**
 * Resolves (or creates) the ledger a mirror entry posts to in the client's
 * books. The mapping keys are editable on Chart of Accounts → Posting
 * Accounts — by the firm while inside the client's books, and by the client
 * in their own accounting workspace. When nothing is mapped a sensible
 * ledger is created once so the mirror works out of the box.
 *
 * $kind: expense_task | expense_inventory | expense_manufacturing |
 *        expense_other | payable | discount_received | cash | tax_receivable
 */
function client_mirror_ledger(int $booksCompanyId, string $kind, ?string $providerName = null): ?array
{
    if ($booksCompanyId <= 0 || !table_exists('ledgers')) {
        return null;
    }

    if ($kind === 'cash') {
        return get_mapped_ledger($booksCompanyId, 'default_cash_bank');
    }
    if ($kind === 'tax_receivable') {
        // Optional: when unmapped the VAT stays inside the expense figure.
        return get_mapped_ledger($booksCompanyId, 'mirror_tax_receivable');
    }

    if (str_starts_with($kind, 'expense_')) {
        $mapped = get_mapped_ledger($booksCompanyId, 'mirror_' . $kind)
            ?: get_mapped_ledger($booksCompanyId, 'mirror_expense_other');
        if ($mapped) {
            return $mapped;
        }
    } elseif ($kind === 'payable') {
        $mapped = get_mapped_ledger($booksCompanyId, 'mirror_provider_payable');
        if ($mapped) {
            return $mapped;
        }
    } elseif ($kind === 'discount_received') {
        $mapped = get_mapped_ledger($booksCompanyId, 'mirror_discount_received');
        if ($mapped) {
            return $mapped;
        }
    } elseif ($kind === 'advance_to_provider') {
        $mapped = get_mapped_ledger($booksCompanyId, 'mirror_advance_to_provider');
        if ($mapped) {
            return $mapped;
        }
    } else {
        return null;
    }

    // Nothing mapped — find or create the default ledger for this role.
    try {
        $findGroup = static function (string $masterKey, string $code, string $name) use ($booksCompanyId): int {
            $stmt = db()->prepare('SELECT id FROM ledger_groups
                WHERE company_id = :cid AND is_active = 1 AND is_cash_or_bank = 0
                  AND (:code IN (code, legacy_code) OR (name = :name AND master_key = :master_key))
                ORDER BY (:code2 IN (code, legacy_code)) DESC, id ASC LIMIT 1');
            $stmt->execute(['cid' => $booksCompanyId, 'code' => $code, 'name' => $name, 'master_key' => $masterKey, 'code2' => $code]);
            $groupId = (int) ($stmt->fetchColumn() ?: 0);
            if ($groupId > 0) {
                return $groupId;
            }
            db()->prepare('INSERT INTO ledger_groups (company_id, code, name, master_key, is_cash_or_bank, is_system) VALUES (:cid, :code, :name, :master_key, 0, 0)')
                ->execute(['cid' => $booksCompanyId, 'code' => coa_next_group_code($booksCompanyId, $masterKey), 'name' => $name, 'master_key' => $masterKey]);

            return (int) db()->lastInsertId();
        };

        $ensureLedger = static function (int $groupId, string $name, string $type) use ($booksCompanyId): ?array {
            $stmt = db()->prepare("SELECT * FROM ledgers WHERE company_id = :cid AND name = :name AND type = :type AND status = 'active' LIMIT 1");
            $stmt->execute(['cid' => $booksCompanyId, 'name' => $name, 'type' => $type]);
            $ledger = $stmt->fetch();
            if ($ledger) {
                return $ledger;
            }
            if ($groupId <= 0) {
                return null;
            }
            db()->prepare("INSERT INTO ledgers (company_id, group_id, code, name, type, status) VALUES (:cid, :gid, :code, :name, :type, 'active')")
                ->execute(['cid' => $booksCompanyId, 'gid' => $groupId, 'code' => coa_next_ledger_code($booksCompanyId, $groupId), 'name' => $name, 'type' => $type]);
            $stmt->execute(['cid' => $booksCompanyId, 'name' => $name, 'type' => $type]);

            return $stmt->fetch() ?: null;
        };

        if (str_starts_with($kind, 'expense_')) {
            $groupId = $findGroup('indirect_expense', 'ADMIN-EXP', 'Administrative Expenses');

            return $ensureLedger($groupId, 'Professional & Consultancy Fees', 'expense');
        }
        if ($kind === 'payable') {
            $groupId = receivable_payable_group_id($booksCompanyId, 'payable');

            return $ensureLedger($groupId, ($providerName ?: 'Service Provider') . ' (Payable)', 'liability');
        }
        if ($kind === 'discount_received') {
            $groupId = $findGroup('indirect_income', 'IND-INC', 'Indirect Incomes');

            return $ensureLedger($groupId, 'Discount Received', 'revenue');
        }
        if ($kind === 'advance_to_provider') {
            $groupId = $findGroup('current_asset', 'ADV-PREPAY', 'Advances & Prepayments');

            return $ensureLedger($groupId, ($providerName ?: 'Service Provider') . ' (Advance Paid)', 'asset');
        }
    } catch (Throwable $exception) {
        return null;
    }

    return null;
}

/**
 * Flags a pending voucher so the client's owner/approver sees it in their
 * approval queue and bell — used for client-mirror vouchers and for vouchers a
 * staff accountant enters directly in a client's books (migration 049).
 */
function mark_voucher_requires_client_approval(int $voucherId): void
{
    if ($voucherId > 0 && column_exists('vouchers', 'requires_client_approval')) {
        db()->prepare('UPDATE vouchers SET requires_client_approval = 1 WHERE id = :id')->execute(['id' => $voucherId]);
    }
}

/** True when a mirror voucher with this source signature already exists. */
function client_mirror_voucher_exists(string $sourceType, int $sourceId): bool
{
    $stmt = db()->prepare('SELECT id FROM vouchers WHERE source_type = :source_type AND source_id = :source_id LIMIT 1');
    $stmt->execute(['source_type' => $sourceType, 'source_id' => $sourceId]);

    return (bool) $stmt->fetch();
}

/** Inserts the mirror voucher as draft/pending, flagged for client approval. */
function client_mirror_create_voucher(array $target, string $sourceType, int $sourceId, string $voucherType, string $voucherNo, string $voucherDate, string $narration, float $totalAmount, array $entries, ?int $actorId): void
{
    if (!column_exists('vouchers','requires_client_approval')) throw new RuntimeException('Client approval migration is required.');
    $voucherId = create_voucher_with_entries([
        'company_id' => (int) $target['books_company_id'],
        'fiscal_year_id' => (int) $target['fiscal_year_id'],
        'voucher_no' => $voucherNo,
        'voucher_type' => $voucherType,
        'source_type' => $sourceType,
        'source_id' => $sourceId,
        'voucher_date' => $voucherDate,
        'narration' => $narration,
        'total_amount' => $totalAmount,
        'status' => 'draft',
        'approval_state' => 'pending_approval',
        'requires_client_approval' => 1,
        'submitted_by' => $actorId,
    ], $entries);

    mark_voucher_requires_client_approval($voucherId);
    if ($voucherId > 0) {
        security_event('client_mirror_posted', 'success', ucfirst($voucherType) . ' mirror voucher #' . $voucherId . ' submitted to client books for approval (' . $sourceType . ' #' . $sourceId . ').', (int) $target['books_company_id'], $actorId);
    }
}

/**
 * Firm invoice issued → client books expense entry (pending client approval):
 *   Dr expense head (per invoice source type)   taxable (+ excise, + VAT when
 *                                               no tax-receivable mapping)
 *   Dr input VAT receivable (if mapped)         VAT
 *   Cr service provider payable                 total
 */
function auto_post_client_mirror_invoice(int $invoiceId, ?int $actorId = null): ?string
{
    try {
        if (!table_exists('vouchers') || !table_exists('voucher_entries') || !table_exists('task_invoices')) {
            return 'accounting tables are missing';
        }
        if (client_mirror_voucher_exists('client_mirror_invoice', $invoiceId)) {
            return null; // Already mirrored.
        }
        $stmt = db()->prepare('SELECT * FROM task_invoices WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $invoiceId]);
        $invoice = $stmt->fetch();
        if (!$invoice) {
            return 'invoice not found';
        }
        $target = client_mirror_target($invoice);
        if (!$target) {
            return 'the invoice\'s party is not linked to an active client profile with its own books — set the party\'s "Client portal link" (Sales & Invoices → edit party) and give that client a books company';
        }

        $taxableAmount = round((float) ($invoice['taxable_amount'] ?? $invoice['amount'] ?? 0), 2);
        $exciseAmount = round((float) ($invoice['excise_amount'] ?? 0), 2);
        $vatAmount = round((float) ($invoice['vat_amount'] ?? 0), 2);
        $totalAmount = round((float) ($invoice['total_amount'] ?? ($taxableAmount + $exciseAmount + $vatAmount)), 2);
        if ($totalAmount <= 0 || $taxableAmount <= 0) {
            return 'invoice total is zero';
        }

        $sourceType = in_array((string) ($invoice['invoice_source_type'] ?? ''), ['task', 'inventory', 'manufacturing'], true)
            ? (string) $invoice['invoice_source_type']
            : 'other';
        $expenseLedger = client_mirror_ledger((int) $target['books_company_id'], 'expense_' . $sourceType, $target['provider_name']);
        $payableLedger = client_mirror_ledger((int) $target['books_company_id'], 'payable', $target['provider_name']);
        if (!$expenseLedger || !$payableLedger) {
            return 'the client books\' expense/payable ledgers could not be resolved or created';
        }
        $taxLedger = $vatAmount > 0 ? client_mirror_ledger((int) $target['books_company_id'], 'tax_receivable') : null;

        $expenseAmount = $taxLedger ? round($taxableAmount + $exciseAmount, 2) : $totalAmount;
        $taskDescription = trim((string)($invoice['description'] ?? ''));
        if (!empty($invoice['task_id'])) {
            $detailStmt = db()->prepare('SELECT t.title,s.stage_name FROM client_tasks t LEFT JOIN task_stages s ON s.id = ? AND s.task_id = t.id AND s.company_id = t.company_id WHERE t.id = ? AND t.company_id = ?');
            $detailStmt->execute([(int)($invoice['stage_id'] ?? 0),(int)$invoice['task_id'],(int)$invoice['company_id']]);
            if ($detail = $detailStmt->fetch()) $taskDescription = trim($detail['title'] . (!empty($detail['stage_name']) ? ' / ' . $detail['stage_name'] : ''));
        }
        $mirrorNarration = 'Provider invoice ' . ($invoice['invoice_no'] ?? '#' . $invoiceId) . ' from ' . $target['provider_name'];
        if ($taskDescription !== '') $mirrorNarration .= ' — ' . $taskDescription;
        $entries = [
            ['ledger_id' => (int) $expenseLedger['id'], 'entry_type' => 'debit', 'amount' => $expenseAmount, 'memo' => mb_substr($mirrorNarration,0,255)],
        ];
        if ($taxLedger) {
            $entries[] = ['ledger_id' => (int) $taxLedger['id'], 'entry_type' => 'debit', 'amount' => $vatAmount, 'memo' => 'Input VAT on provider invoice'];
        }
        $entries[] = ['ledger_id' => (int) $payableLedger['id'], 'entry_type' => 'credit', 'amount' => $totalAmount, 'memo' => 'Payable to ' . $target['provider_name']];

        client_mirror_create_voucher(
            $target,
            'client_mirror_invoice',
            $invoiceId,
            'journal',
            'PM-' . date('Ymd') . '-' . str_pad((string) $invoiceId, 6, '0', STR_PAD_LEFT),
            (string) ($invoice['issued_on'] ?? date('Y-m-d')),
            $mirrorNarration,
            $totalAmount,
            $entries,
            $actorId
        );
        return null;
    } catch (Throwable $exception) {
        // Mirror is best-effort; the firm-side posting must never fail on it.
        return 'mirror posting failed: ' . $exception->getMessage();
    }
}

/**
 * Firm receipt recorded → client books payment entry (pending approval):
 *   Dr service provider payable / Cr bank-cash.
 */
function auto_post_client_mirror_payment(int $paymentRequestId, ?int $actorId = null): void
{
    try {
        if (!table_exists('vouchers') || !table_exists('invoice_payment_requests')) {
            return;
        }
        if (client_mirror_voucher_exists('client_mirror_payment', $paymentRequestId)) {
            return;
        }
        $stmt = db()->prepare('SELECT pr.*, ti.invoice_no, ti.company_id AS invoice_company_id, ti.party_id, ti.task_id
            FROM invoice_payment_requests pr INNER JOIN task_invoices ti ON ti.id = pr.invoice_id
            WHERE pr.id = :id LIMIT 1');
        $stmt->execute(['id' => $paymentRequestId]);
        $payment = $stmt->fetch();
        if (!$payment || !in_array((string) ($payment['status'] ?? ''), ['paid', 'partial'], true)) {
            return;
        }
        $amount = round((float) ($payment['payment_amount'] ?? 0), 2);
        if ($amount <= 0) {
            return;
        }
        $target = client_mirror_target([
            'task_id' => $payment['task_id'],
            'party_id' => $payment['party_id'],
            'company_id' => $payment['invoice_company_id'],
        ]);
        if (!$target) {
            return;
        }

        $payableLedger = client_mirror_ledger((int) $target['books_company_id'], 'payable', $target['provider_name']);
        $cashLedger = client_mirror_ledger((int) $target['books_company_id'], 'cash');
        if (!$payableLedger || !$cashLedger) {
            return;
        }

        client_mirror_create_voucher(
            $target,
            'client_mirror_payment',
            $paymentRequestId,
            'journal',
            'PP-' . date('Ymd') . '-' . str_pad((string) $paymentRequestId, 6, '0', STR_PAD_LEFT),
            (string) ($payment['payment_received_on'] ?? date('Y-m-d')),
            'Payment for provider invoice ' . ($payment['invoice_no'] ?? '#' . (int) $payment['invoice_id']) . ' — ' . (string)($payment['notes'] ?? ''),
            $amount,
            [
                ['ledger_id' => (int) $payableLedger['id'], 'entry_type' => 'debit', 'amount' => $amount, 'memo' => 'Payable settled — ' . $target['provider_name']],
                ['ledger_id' => (int) $cashLedger['id'], 'entry_type' => 'credit', 'amount' => $amount, 'memo' => 'Payment to ' . $target['provider_name']],
            ],
            $actorId
        );
    } catch (Throwable $exception) {
        // best-effort
    }
}

/**
 * Firm side of an approved invoice discount: Dr Discount Allowed (expense)
 * + Dr VAT Payable (the VAT that no longer applies) / Cr the party's
 * receivable, for the drop in the invoice total. Without this the SV voucher
 * kept the full pre-discount receivable on the books forever.
 * Idempotent per billing request. Only posts when the invoice's sales voucher
 * exists (a draft invoice has no posting to adjust).
 */
function auto_post_invoice_discount_voucher(int $billingRequestId, int $invoiceId, float $discountAmount, float $vatDelta, float $totalDelta, ?int $actorId = null): void
{
    if (!table_exists('vouchers') || !table_exists('voucher_entries') || $totalDelta <= 0) {
        return;
    }
    // Namespace the two id domains so a billing_request id can never collide with
    // an unrelated invoice id under the same (source_type, source_id) key. A
    // billing-request-triggered discount stays idempotent per billing request; an
    // invoice-direct discount (no billing request) is idempotent per invoice and
    // lives in its OWN source_type, so the two id spaces never overlap.
    $sourceType = $billingRequestId > 0 ? 'invoice_discount' : 'invoice_discount_direct';
    $sourceId = $billingRequestId > 0 ? $billingRequestId : $invoiceId;
    $existsStmt = db()->prepare("SELECT id FROM vouchers WHERE source_type = :st AND source_id = :sid LIMIT 1");
    $existsStmt->execute(['st' => $sourceType, 'sid' => $sourceId]);
    if ($existsStmt->fetch()) {
        return;
    }
    // No sales voucher -> the revenue/receivable never posted; header change is enough.
    $svStmt = db()->prepare("SELECT id, company_id FROM vouchers WHERE source_type = 'task_invoice' AND source_id = :iid LIMIT 1");
    $svStmt->execute(['iid' => $invoiceId]);
    $salesVoucher = $svStmt->fetch();
    if (!$salesVoucher) {
        return;
    }
    $companyId = (int) $salesVoucher['company_id'];

    $invoiceStmt = db()->prepare('SELECT * FROM task_invoices WHERE id = :id LIMIT 1');
    $invoiceStmt->execute(['id' => $invoiceId]);
    $invoice = $invoiceStmt->fetch();
    if (!$invoice) {
        return;
    }

    // Same receivable resolution as the sales voucher used.
    $invoicePartyId = invoice_party_id($invoice, $companyId);
    $receivableLedgerId = $invoicePartyId > 0 ? ensure_party_ledger($companyId, $invoicePartyId, 'receivable') : 0;
    if ($receivableLedgerId <= 0) {
        $receivableLedger = get_mapped_ledger($companyId, 'default_accounts_receivable');
        $receivableLedgerId = (int) ($receivableLedger['id'] ?? 0);
    }
    if ($receivableLedgerId <= 0) {
        return;
    }

    // Discount Allowed lives under indirect expenses; created once per company.
    $discountLedgerStmt = db()->prepare("SELECT id FROM ledgers WHERE company_id = :cid AND 'DISC-ALLOWED' IN (code, legacy_code) LIMIT 1");
    $discountLedgerStmt->execute(['cid' => $companyId]);
    $discountLedgerId = (int) ($discountLedgerStmt->fetchColumn() ?: 0);
    if ($discountLedgerId <= 0) {
        $groupStmt = db()->prepare("SELECT id FROM ledger_groups WHERE company_id = :cid AND master_key IN ('indirect_expense', 'direct_expense') ORDER BY master_key = 'indirect_expense' DESC LIMIT 1");
        $groupStmt->execute(['cid' => $companyId]);
        $expenseGroupId = (int) ($groupStmt->fetchColumn() ?: 0);
        if ($expenseGroupId <= 0) {
            return;
        }
        $discountLedgerId = coa_create_system_ledger($companyId, $expenseGroupId, 'DISC-ALLOWED', 'Discount Allowed', 'expense');
    }

    // VAT no longer due reduces the VAT payable; without the mapped tax ledger
    // the whole delta is treated as discount so the receivable still corrects.
    $taxLedger = $vatDelta > 0 ? get_mapped_ledger($companyId, 'default_tax_payable') : null;
    if ($vatDelta > 0 && !$taxLedger) {
        $discountAmount = round($discountAmount + $vatDelta, 2);
        $vatDelta = 0.0;
    }
    // Absorb rounding residue into the discount leg so the voucher balances.
    $discountAmount = round($totalDelta - $vatDelta, 2);

    $entries = [
        ['ledger_id' => $discountLedgerId, 'entry_type' => 'debit', 'amount' => $discountAmount, 'memo' => 'Discount allowed on invoice ' . ($invoice['invoice_no'] ?? '#' . $invoiceId)],
    ];
    if ($vatDelta > 0 && $taxLedger) {
        $entries[] = ['ledger_id' => (int) $taxLedger['id'], 'entry_type' => 'debit', 'amount' => $vatDelta, 'memo' => 'VAT reversed on discounted portion'];
    }
    $entries[] = ['ledger_id' => $receivableLedgerId, 'entry_type' => 'credit', 'amount' => $totalDelta, 'memo' => 'Receivable reduced by approved discount'];

    $voucherId = create_voucher_with_entries([
        'company_id' => $companyId,
        'fiscal_year_id' => current_fiscal_year_id() ?: null,
        'voucher_no' => 'DISC-' . date('Ymd') . '-' . str_pad((string) $invoiceId, 6, '0', STR_PAD_LEFT),
        'voucher_type' => 'journal',
        'source_type' => $sourceType,
        'source_id' => $sourceId,
        'reference_no' => $invoice['invoice_no'] ?? null,
        'voucher_date' => date('Y-m-d'),
        'party_id' => $invoicePartyId > 0 ? $invoicePartyId : null,
        'narration' => 'Discount approved on invoice ' . ($invoice['invoice_no'] ?? '#' . $invoiceId),
        'total_amount' => $totalDelta,
        'status' => 'posted',
        'posted_by' => $actorId,
        'posted_at' => date('Y-m-d H:i:s'),
    ], $entries);

    log_activity('task_invoice', $invoiceId, 'discount_posted', 'Discount voucher #' . $voucherId . ' posted (receivable reduced by ' . number_format($totalDelta, 2) . ').', $actorId);
}

/**
 * Firm discount approved → client books discount-received entry (pending
 * approval): Dr provider payable / Cr Discount Received, for the drop in the
 * invoice's total.
 */
function auto_post_client_mirror_discount(int $billingRequestId, int $invoiceId, float $totalDelta, ?int $actorId = null): void
{
    try {
        $totalDelta = round($totalDelta, 2);
        if ($totalDelta <= 0 || !table_exists('vouchers') || !table_exists('task_invoices')) {
            return;
        }
        if (client_mirror_voucher_exists('client_mirror_discount', $billingRequestId)) {
            return;
        }
        $stmt = db()->prepare('SELECT * FROM task_invoices WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $invoiceId]);
        $invoice = $stmt->fetch();
        if (!$invoice) {
            return;
        }
        $target = client_mirror_target($invoice);
        if (!$target) {
            return;
        }

        $payableLedger = client_mirror_ledger((int) $target['books_company_id'], 'payable', $target['provider_name']);
        $discountLedger = client_mirror_ledger((int) $target['books_company_id'], 'discount_received');
        if (!$payableLedger || !$discountLedger) {
            return;
        }

        client_mirror_create_voucher(
            $target,
            'client_mirror_discount',
            $billingRequestId,
            'journal',
            'PD-' . date('Ymd') . '-' . str_pad((string) $billingRequestId, 6, '0', STR_PAD_LEFT),
            date('Y-m-d'),
            'Discount received on provider invoice ' . ($invoice['invoice_no'] ?? '#' . $invoiceId) . ' — awaiting your approval',
            $totalDelta,
            [
                ['ledger_id' => (int) $payableLedger['id'], 'entry_type' => 'debit', 'amount' => $totalDelta, 'memo' => 'Payable reduced by discount'],
                ['ledger_id' => (int) $discountLedger['id'], 'entry_type' => 'credit', 'amount' => $totalDelta, 'memo' => 'Discount received from ' . $target['provider_name']],
            ],
            $actorId
        );
    } catch (Throwable $exception) {
        // best-effort
    }
}

function save_contact(array $data): int
{
    $stmt = db()->prepare('INSERT INTO contacts (company_id, name, email, subject, message, status, assigned_admin_id) VALUES (:company_id, :name, :email, :subject, :message, :status, :assigned_admin_id)');
    $stmt->execute([
        'company_id' => $data['company_id'] ?? null,
        'name' => $data['name'],
        'email' => $data['email'],
        'subject' => $data['subject'],
        'message' => $data['message'],
        'status' => $data['status'] ?? 'new',
        'assigned_admin_id' => $data['assigned_admin_id'] ?? null,
    ]);

    return (int) db()->lastInsertId();
}

function store_first_admin(array $data): int
{
    return create_user([
        'name' => $data['name'],
        'email' => $data['email'],
        'password' => $data['password'],
        'role' => 'admin',
        'status' => 'active',
        'phone' => $data['phone'] ?? null,
        'company' => $data['company'] ?? null,
    ]);
}

function log_activity(string $entityType, int $entityId, string $action, ?string $details = null, ?int $actorId = null): void
{
    $hasIp = column_exists('activity_logs', 'ip_address');
    // Stamp the company the action happened in. The Audit Trail shows a client
    // owner only their own company's history, filtering on this column — and
    // nothing had ever written it, so every client's audit trail was empty
    // however much work they had done. Left NULL when there is no company in
    // context (a signup, say), which is what the accountant-wide view expects.
    $hasCompany = column_exists('activity_logs', 'company_id');
    $columns = 'entity_type, entity_id, action, details, actor_id'
        . ($hasIp ? ', ip_address' : '')
        . ($hasCompany ? ', company_id' : '');
    $values = ':entity_type, :entity_id, :action, :details, :actor_id'
        . ($hasIp ? ', :ip_address' : '')
        . ($hasCompany ? ', :company_id' : '');
    $params = [
        'entity_type' => $entityType,
        'entity_id' => $entityId,
        'action' => $action,
        'details' => $details,
        'actor_id' => $actorId ?? (current_user()['id'] ?? null),
    ];
    if ($hasIp) {
        $params['ip_address'] = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    }
    if ($hasCompany) {
        $params['company_id'] = current_company_id() ?: null;
    }
    $stmt = db()->prepare('INSERT INTO activity_logs (' . $columns . ') VALUES (' . $values . ')');
    $stmt->execute($params);
}

/**
 * Records a field-level before/after change for the Audit Trail page.
 */
function log_field_changes(string $entityType, int $entityId, array $before, array $after, ?int $companyId = null, ?int $actorId = null): void
{
    if (!table_exists('audit_change_history')) {
        return;
    }
    $actorId = $actorId ?? (current_user()['id'] ?? null);
    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    $stmt = db()->prepare('INSERT INTO audit_change_history (company_id, entity_type, entity_id, field_name, old_value, new_value, actor_id, ip_address) VALUES (:company_id, :entity_type, :entity_id, :field_name, :old_value, :new_value, :actor_id, :ip_address)');
    foreach ($after as $field => $newValue) {
        $oldValue = $before[$field] ?? null;
        if ((string) $oldValue === (string) $newValue) {
            continue;
        }
        $stmt->execute([
            'company_id' => $companyId,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'field_name' => $field,
            'old_value' => $oldValue === null ? null : (string) $oldValue,
            'new_value' => $newValue === null ? null : (string) $newValue,
            'actor_id' => $actorId,
            'ip_address' => $ip,
        ]);
    }
}

// ---------------------------------------------------------------------------
// Role matrix / capabilities (blueprint page 17).
// ---------------------------------------------------------------------------
const ACCESS_LEVELS = [
    'super_admin' => 'Super Admin',
    'parent_admin' => 'Parent Company Admin',
    'subsidiary_admin' => 'Subsidiary Company Admin',
    'accountant' => 'Accountant',
    'approver' => 'Approver',
    'viewer' => 'Viewer',
    'support' => 'Support User',
];

/**
 * Capability matrix: level => [capability => true]. Capabilities:
 * view, create, edit, approve, post, delete, report, admin.
 */
function ensure_role_capability_schema(): void
{
    static $ready = false;

    if ($ready) {
        return;
    }

    db()->exec("
        CREATE TABLE IF NOT EXISTS role_capability_overrides (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            company_id INT UNSIGNED NOT NULL,
            access_level VARCHAR(40) NOT NULL,
            capability VARCHAR(40) NOT NULL,
            is_allowed TINYINT(1) NOT NULL DEFAULT 0,
            updated_by INT UNSIGNED DEFAULT NULL,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
                ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uq_role_capability_company_level_action
                (company_id, access_level, capability),
            KEY idx_role_capability_company (company_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
          COLLATE=utf8mb4_unicode_ci
    ");

    $ready = true;
}

function default_access_level_capabilities(): array
{
    return [
        'super_admin' => [
            'view' => true, 'create' => true, 'edit' => true,
            'approve' => true, 'post' => true, 'delete' => true,
            'report' => true, 'admin' => true,
        ],
        'parent_admin' => [
            'view' => true, 'create' => true, 'edit' => true,
            'approve' => true, 'post' => true, 'delete' => false,
            'report' => true, 'admin' => true,
        ],
        'subsidiary_admin' => [
            'view' => true, 'create' => true, 'edit' => true,
            'approve' => true, 'post' => true, 'delete' => false,
            'report' => true, 'admin' => false,
        ],
        'accountant' => [
            'view' => true, 'create' => true, 'edit' => true,
            'approve' => false, 'post' => false, 'delete' => false,
            'report' => true, 'admin' => false,
        ],
        'approver' => [
            'view' => true, 'create' => false, 'edit' => false,
            'approve' => true, 'post' => true, 'delete' => false,
            'report' => true, 'admin' => false,
        ],
        'viewer' => [
            'view' => true, 'create' => false, 'edit' => false,
            'approve' => false, 'post' => false, 'delete' => false,
            'report' => true, 'admin' => false,
        ],
        'support' => [
            'view' => true, 'create' => false, 'edit' => false,
            'approve' => false, 'post' => false, 'delete' => false,
            'report' => false, 'admin' => false,
        ],
    ];
}

function access_level_capabilities(?int $companyId = null): array
{
    $matrix = default_access_level_capabilities();
    $companyId = $companyId ?? current_company_id();

    if ($companyId <= 0) {
        return $matrix;
    }

    ensure_role_capability_schema();

    $stmt = db()->prepare(
        'SELECT access_level, capability, is_allowed
         FROM role_capability_overrides
         WHERE company_id = :company_id'
    );
    $stmt->execute(['company_id' => $companyId]);

    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $level = (string) ($row['access_level'] ?? '');
        $capability = (string) ($row['capability'] ?? '');

        if (
            isset($matrix[$level])
            && array_key_exists($capability, $matrix[$level])
            && $level !== 'super_admin'
        ) {
            $matrix[$level][$capability] = (int) $row['is_allowed'] === 1;
        }
    }

    return $matrix;
}

function save_access_level_capabilities(
    int $companyId,
    array $submitted,
    int $updatedBy
): void {
    if ($companyId <= 0) {
        throw new InvalidArgumentException('A valid company is required.');
    }

    // An entirely-empty submission would strip every capability (even "view")
    // from every editable role and lock all non-super-admin users out of the
    // whole app. That is never intentional — treat it as a bad request.
    $hasAnyGrant = false;
    foreach ($submitted as $levelCaps) {
        if (is_array($levelCaps) && array_filter($levelCaps) !== []) {
            $hasAnyGrant = true;
            break;
        }
    }
    if (!$hasAnyGrant) {
        throw new InvalidArgumentException('No permissions were ticked, so nothing was saved. Use "Reset to defaults" to restore the standard matrix.');
    }

    ensure_role_capability_schema();

    $levels = array_keys(ACCESS_LEVELS);
    $capabilities = [
        'view', 'create', 'edit', 'approve',
        'post', 'delete', 'report', 'admin',
    ];

    db()->beginTransaction();

    try {
        $delete = db()->prepare(
            'DELETE FROM role_capability_overrides
             WHERE company_id = :company_id'
        );
        $delete->execute(['company_id' => $companyId]);

        $insert = db()->prepare(
            'INSERT INTO role_capability_overrides
                (company_id, access_level, capability, is_allowed, updated_by)
             VALUES
                (:company_id, :access_level, :capability, :is_allowed, :updated_by)'
        );

        foreach ($levels as $level) {
            foreach ($capabilities as $capability) {
                $allowed = $level === 'super_admin'
                    ? 1
                    : (!empty($submitted[$level][$capability]) ? 1 : 0);

                $insert->execute([
                    'company_id' => $companyId,
                    'access_level' => $level,
                    'capability' => $capability,
                    'is_allowed' => $allowed,
                    'updated_by' => $updatedBy > 0 ? $updatedBy : null,
                ]);
            }
        }

        db()->commit();
    } catch (Throwable $exception) {
        if (db()->inTransaction()) {
            db()->rollBack();
        }

        throw $exception;
    }
}

/**
 * Removes every stored override for the company so the matrix falls back to
 * default_access_level_capabilities(). Recovery path for a broken matrix
 * (e.g. one saved with everything unchecked by an older version).
 */
function reset_access_level_capabilities(int $companyId): void
{
    if ($companyId <= 0) {
        throw new InvalidArgumentException('A valid company is required.');
    }

    ensure_role_capability_schema();

    db()->prepare('DELETE FROM role_capability_overrides WHERE company_id = :company_id')
        ->execute(['company_id' => $companyId]);
}

function current_access_level(): string
{
    $user = current_user();
    if (!$user) {
        return 'viewer';
    }
    $level = (string) ($user['access_level'] ?? '');
    if (($user['role'] ?? '') === 'admin' && ($level === '' || $level === 'accountant')) {
        $companyId = (int) ($user['company_id'] ?? 0);
        return in_array($companyId, [0, 1], true) ? 'super_admin' : 'parent_admin';
    }
    return $level !== '' ? $level : 'accountant';
}

function user_can(string $capability, ?string $level = null): bool
{
    // Client portal logins are governed by the role their organization's owner
    // assigned (owner/approver/entry_maker), not by the staff access-level
    // matrix — see client_portal_capability().
    if ($level === null && (string) (current_user()['role'] ?? '') === 'customer') {
        return client_portal_capability($capability);
    }

    // Staff approve and post their own entries in the books of the clients
    // assigned to them (see staff_in_assigned_client_books()).
    if ($level === null && in_array($capability, ['approve', 'post'], true)
        && function_exists('staff_in_assigned_client_books') && staff_in_assigned_client_books()) {
        return true;
    }

    $level = $level ?? current_access_level();
    $matrix = access_level_capabilities();
    return (bool) ($matrix[$level][$capability] ?? false);
}

function default_access_level_for_role(string $role): string
{
    return match ($role) {
        'admin' => 'parent_admin',
        'staff' => 'accountant',
        default => 'viewer',
    };
}

// ---------------------------------------------------------------------------
// Fiscal period locks (blueprint page 18).
// ---------------------------------------------------------------------------
function period_locked_through(int $companyId, int $fiscalYearId): ?string
{
    if ($companyId <= 0 || $fiscalYearId <= 0 || !table_exists('fiscal_period_locks')) {
        return null;
    }
    // Asked once per row on any screen that shows whether a date can still be
    // posted to, which on the voucher register was twenty-one times for one
    // answer. Locking a period writes, and the write empties this.
    return DbRequestCache::get('fiscal_period_locks', 'period_lock:' . $companyId . ':' . $fiscalYearId,
        static function () use ($companyId, $fiscalYearId): ?string {
            $stmt = db()->prepare('SELECT locked_through FROM fiscal_period_locks WHERE company_id = :company_id AND fiscal_year_id = :fiscal_year_id LIMIT 1');
            $stmt->execute(['company_id' => $companyId, 'fiscal_year_id' => $fiscalYearId]);
            $value = $stmt->fetchColumn();

            return $value !== false && $value !== null ? (string) $value : null;
        });
}

function is_period_locked(int $companyId, int $fiscalYearId, string $date): bool
{
    $lockedThrough = period_locked_through($companyId, $fiscalYearId);
    if ($lockedThrough === null) {
        return false;
    }
    return strtotime($date) <= strtotime($lockedThrough . ' 23:59:59');
}

// ---------------------------------------------------------------------------
// Voucher approval workflow (blueprint pages 5, 19).
// ---------------------------------------------------------------------------
function approvals_enabled(): bool
{
    return (string) setting('approvals_enabled', '0') === '1';
}

function default_vat_rate(): float
{
    return (float) setting('default_vat_rate', setting('tax_invoice_tax_rate', '13'));
}

function activity_logs_for(string $entityType, int $entityId, int $limit = 20): array
{
    $stmt = db()->prepare('SELECT al.*, u.name AS actor_name FROM activity_logs al LEFT JOIN users u ON u.id = al.actor_id WHERE al.entity_type = :entity_type AND al.entity_id = :entity_id ORDER BY al.created_at DESC LIMIT :limit');
    $stmt->bindValue(':entity_type', $entityType);
    $stmt->bindValue(':entity_id', $entityId, PDO::PARAM_INT);
    $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $stmt->execute();

    return $stmt->fetchAll();
}

function get_available_companies(?array $user = null, ?array $company = null): array
{
    $user = $user ?? current_user();
    $company = $company ?? current_company();
    
    if (!$user || !$company) {
        return [];
    }
    
    $userCompanyId = (int) ($user['company_id'] ?? 0);
    $userRole = (string) ($user['role'] ?? 'customer');
    $currentCompanyId = (int) ($company['id'] ?? 0);
    
    // Super admin (associated with Altiora - id 1 OR no company_id) can see all companies
    if (($userCompanyId === 1 || $userCompanyId === 0) && $userRole === 'admin') {
        $stmt = db()->query('SELECT id, name, code FROM companies WHERE is_active = 1 ORDER BY parent_company_id ASC, name ASC');
        return $stmt->fetchAll();
    }
    
    // Company admin sees their company and all subsidiaries
    if ($userRole === 'admin') {
        $stmt = db()->prepare('SELECT id, name, code FROM companies WHERE (id = :id OR parent_company_id = :parent_id) AND is_active = 1 ORDER BY parent_company_id ASC, name ASC');
        $stmt->execute(['id' => $currentCompanyId, 'parent_id' => $currentCompanyId]);
        return $stmt->fetchAll();
    }
    
    // Staff and customers see only their company
    $stmt = db()->prepare('SELECT id, name, code FROM companies WHERE id = :id AND is_active = 1');
    $stmt->execute(['id' => $currentCompanyId]);
    return $stmt->fetchAll();
}

/**
 * Get invoice details with related information
 */
function get_invoice(int $invoiceId): ?array
{
    $stmt = db()->prepare('
        SELECT ti.*,
               c.name as company_name,
               ct.title as task_title,
               u.email as issued_by_email,
             u.name as issued_by_name,
               cp.organization_name as client_name,
               cp.pan_no as client_pan,
               cu.email as client_email,
               cu.phone as client_phone
        FROM task_invoices ti
        LEFT JOIN companies c ON ti.company_id = c.id
        LEFT JOIN client_tasks ct ON ti.task_id = ct.id
        LEFT JOIN client_profiles cp ON cp.id = ct.client_id
        LEFT JOIN users cu ON cu.id = cp.user_id
        LEFT JOIN users u ON ti.issued_by = u.id
        WHERE ti.id = :id
    ');
    $stmt->execute(['id' => $invoiceId]);
    $invoice = $stmt->fetch();
    
    // Get payment requests if exists
    if ($invoice) {
        $invoice['payment_requests'] = [];
        if (table_exists('invoice_payment_requests')) {
            $stmt = db()->prepare('SELECT * FROM invoice_payment_requests WHERE invoice_id = :id ORDER BY requested_on DESC');
            $stmt->execute(['id' => $invoiceId]);
            $invoice['payment_requests'] = $stmt->fetchAll() ?: [];
        }
        $invoice['line_items'] = [];
        if (table_exists('invoice_line_items')) {
            $stmt = db()->prepare('
                SELECT li.*, ii.sku, ii.name AS item_name
                FROM invoice_line_items li
                LEFT JOIN inventory_items ii ON ii.id = li.item_id
                WHERE li.invoice_id = :id
                ORDER BY li.id ASC
            ');
            $stmt->execute(['id' => $invoiceId]);
            $invoice['line_items'] = $stmt->fetchAll() ?: [];
        }
    }
    
    return $invoice;
}

/**
 * Get invoices for a company with optional filtering
 */
function get_company_invoices(int $companyId, array $filters = []): array
{
    $where = 'ti.company_id = :company_id';
    $params = ['company_id' => $companyId];
    
    // Filter by status
    if (!empty($filters['status'])) {
        $where .= ' AND ti.status = :status';
        $params['status'] = $filters['status'];
    }
    
    // Filter by invoice category (proforma/tax)
    if (!empty($filters['category'])) {
        $where .= ' AND ti.invoice_category = :category';
        $params['category'] = $filters['category'];
    }
    
    // Search by invoice number
    if (!empty($filters['search'])) {
        $where .= ' AND ti.invoice_no LIKE :search';
        $params['search'] = '%' . $filters['search'] . '%';
    }
    
    // Date range
    if (!empty($filters['from_date'])) {
        $where .= ' AND ti.issued_on >= :from_date';
        $params['from_date'] = $filters['from_date'];
    }
    if (!empty($filters['to_date'])) {
        $where .= ' AND ti.issued_on <= :to_date';
        $params['to_date'] = $filters['to_date'];
    }
    
    $stmt = db()->prepare("
        SELECT ti.id, ti.invoice_no, ti.invoice_category, ti.status, ti.amount, 
               ti.total_amount, ti.issued_on, ti.due_on, ct.title as task_title
        FROM task_invoices ti
        LEFT JOIN client_tasks ct ON ti.task_id = ct.id
        WHERE $where
        ORDER BY ti.issued_on DESC, ti.id DESC
    ");
    $stmt->execute($params);
    return $stmt->fetchAll() ?: [];
}

/**
 * Convert proforma invoice to tax invoice
 */
function convert_to_tax_invoice(int $invoiceId, int $userId): bool
{
    $invoice = get_invoice($invoiceId);
    
    if (!$invoice) {
        return false;
    }
    
    if ($invoice['invoice_category'] !== 'proforma') {
        return false;
    }
    
    try {
        $stmt = db()->prepare('
            UPDATE task_invoices 
            SET invoice_category = :category,
                tax_invoice_date = NOW(),
                converted_to_tax_on = NOW(),
                converted_by = :user_id,
                status = :status
            WHERE id = :id
        ');
        
        $stmt->execute([
            'category' => 'tax',
            'user_id' => $userId,
            'status' => 'issued',
            'id' => $invoiceId
        ]);
        
        return true;
    } catch (Exception $e) {
        return false;
    }
}

/**
 * Create payment request for invoice
 */
function create_payment_request(
    int $invoiceId, 
    int $companyId, 
    int $requestedBy, 
    float $amount, 
    ?string $paymentMethod = null, 
    ?string $notes = null
): int|false
{
    try {
        $stmt = db()->prepare('
            INSERT INTO invoice_payment_requests 
            (invoice_id, company_id, requested_by, amount_requested, payment_method, notes)
            VALUES (:invoice_id, :company_id, :requested_by, :amount, :method, :notes)
        ');
        
        $stmt->execute([
            'invoice_id' => $invoiceId,
            'company_id' => $companyId,
            'requested_by' => $requestedBy,
            'amount' => $amount,
            'method' => $paymentMethod,
            'notes' => $notes
        ]);
        
        return (int) db()->lastInsertId();
    } catch (Exception $e) {
        return false;
    }
}

/**
 * Format VAT amount for display
 */
function format_vat_display(float $amount, float $rate = 13.00): string
{
    return 'NPR ' . number_format($amount, 2) . ' @ ' . $rate . '%';
}

/**
 * Whether an invoice may still be edited. Draft invoices are always editable;
 * proforma invoices stay editable until paid/cancelled. Tax invoices are locked
 * (Nepal VAT: no edits after conversion).
 */
function invoice_is_editable(array $invoice): bool
{
    $status = (string) ($invoice['status'] ?? 'draft');
    $category = (string) ($invoice['invoice_category'] ?? 'proforma');

    if (in_array($status, ['paid', 'cancelled'], true)) {
        return false;
    }

    return $status === 'draft' || $category === 'proforma';
}

/**
 * Get invoice status badge HTML
 */
function get_invoice_status_badge(array $invoice): string
{
    $category = $invoice['invoice_category'] ?? 'proforma';
    $status = $invoice['status'] ?? 'draft';
    
    $categoryBadge = match($category) {
        'proforma' => '<span class="badge badge-info">Proforma</span>',
        'tax' => '<span class="badge badge-success">Tax Invoice</span>',
        default => '<span class="badge badge-secondary">Unknown</span>'
    };
    
    $statusBadge = match($status) {
        'draft' => '<span class="badge badge-warning">Draft</span>',
        'issued' => '<span class="badge badge-primary">Issued</span>',
        'paid' => '<span class="badge badge-success">Paid</span>',
        'cancelled' => '<span class="badge badge-danger">Cancelled</span>',
        default => '<span class="badge badge-secondary">Unknown</span>'
    };
    
    return "$categoryBadge $statusBadge";
}

/**
 * ========================================
 * EXPORT FUNCTIONS (PDF, Excel, CSV)
 * ========================================
 */

/**
 * Format number as currency
 */
function format_currency(float $amount, string $currency = 'NPR'): string
{
    $formatted = number_format($amount, 2, '.', ',');
    return "$currency $formatted";
}

/**
 * Export invoice as printable HTML (can be printed to PDF)
 */
/**
 * Amount in words using the Nepali/Indian numbering system
 * (crore, lakh, thousand). E.g. 33900 -> "Thirty Three Thousand
 * Nine Hundred Rupees Only".
 */
function npr_amount_in_words(float $amount): string
{
    $ones = ['', 'One', 'Two', 'Three', 'Four', 'Five', 'Six', 'Seven', 'Eight', 'Nine', 'Ten', 'Eleven', 'Twelve', 'Thirteen', 'Fourteen', 'Fifteen', 'Sixteen', 'Seventeen', 'Eighteen', 'Nineteen'];
    $tens = ['', '', 'Twenty', 'Thirty', 'Forty', 'Fifty', 'Sixty', 'Seventy', 'Eighty', 'Ninety'];

    $twoDigits = static function (int $n) use ($ones, $tens): string {
        if ($n < 20) {
            return $ones[$n];
        }
        return trim($tens[intdiv($n, 10)] . ' ' . $ones[$n % 10]);
    };

    $rupees = (int) floor(round($amount, 2));
    $paisa = (int) round((round($amount, 2) - $rupees) * 100);

    if ($rupees === 0 && $paisa === 0) {
        return 'Zero Rupees Only';
    }

    $parts = [];
    $crore = intdiv($rupees, 10000000);
    $lakh = intdiv($rupees % 10000000, 100000);
    $thousand = intdiv($rupees % 100000, 1000);
    $hundred = intdiv($rupees % 1000, 100);
    $rest = $rupees % 100;

    if ($crore > 0) {
        $parts[] = ($crore >= 100 ? npr_amount_in_words((float) $crore) : $twoDigits($crore));
        $parts[count($parts) - 1] = str_replace(' Rupees Only', '', (string) $parts[count($parts) - 1]) . ' Crore';
    }
    if ($lakh > 0) {
        $parts[] = $twoDigits($lakh) . ' Lakh';
    }
    if ($thousand > 0) {
        $parts[] = $twoDigits($thousand) . ' Thousand';
    }
    if ($hundred > 0) {
        $parts[] = $ones[$hundred] . ' Hundred';
    }
    if ($rest > 0) {
        $parts[] = $twoDigits($rest);
    }

    $words = trim(implode(' ', $parts));
    $result = ($words !== '' ? $words . ' Rupees' : '');
    if ($paisa > 0) {
        $result .= ($result !== '' ? ' and ' : '') . $twoDigits($paisa) . ' Paisa';
    }
    return trim($result) . ' Only';
}

/**
 * The bank accounts a company shows on its invoices, default first. Each
 * company keeps its own list; an empty list falls back to the legacy
 * single-account settings at the call site.
 */
function company_bank_accounts(int $companyId, bool $invoiceOnly = true): array
{
    if ($companyId <= 0 || !table_exists('company_bank_accounts')) {
        return [];
    }
    $stmt = db()->prepare('SELECT * FROM company_bank_accounts
        WHERE company_id = :cid AND active = 1' . ($invoiceOnly ? ' AND show_on_invoice = 1' : '') . '
        ORDER BY is_default DESC, sort_order ASC, id ASC');
    $stmt->execute(['cid' => $companyId]);
    return $stmt->fetchAll();
}

function export_invoice_html(array $invoice): string
{
    $companyId = (int) ($invoice['company_id'] ?? 0);
    $company = company_by_id($companyId);
    $companyName = (string) ($company['name'] ?? app_name());
    $companyNameNp = (string) setting('company_name_np', '');
    $companyAddress = (string) setting('office_address', 'Kathmandu, Nepal');
    $companyPan = (string) setting('company_pan', '');
    $companyVat = (string) setting('company_vat_no', $companyPan);
    $companyPhone = (string) setting('support_phone', '');
    $companyEmail = (string) setting('support_email', '');
    // Only reference brand images whose files actually exist, so a missing
    // upload never prints a broken-image icon on the invoice.
    $assetIfExists = static function (string $settingKey): string {
        $path = trim((string) setting($settingKey, ''), '/');
        if ($path === '') {
            return '';
        }
        return is_file(__DIR__ . '/../public_html/' . $path) ? $path : '';
    };
    $logoPath = $assetIfExists('company_logo_path');
    $signaturePath = $assetIfExists('company_signature_path');
    $stampPath = $assetIfExists('company_stamp_path');
    $qrPath = $assetIfExists('company_qr_path');

    // The ISSUING company's own bank accounts (it may keep several); legacy
    // single-account settings remain the fallback when none are configured.
    $bankAccounts = company_bank_accounts($companyId);
    if ($bankAccounts === []) {
        $legacyBankName = (string) setting('bank_name', '');
        if ($legacyBankName !== '') {
            $bankAccounts[] = [
                'bank_name' => $legacyBankName,
                'account_name' => (string) setting('bank_account_name', $companyName),
                'account_number' => (string) setting('bank_account_number', ''),
                'branch' => (string) setting('bank_branch', ''),
                'swift_code' => '',
            ];
        }
    }

    $invoiceNo = (string) ($invoice['invoice_no'] ?? 'N/A');
    $category = (string) ($invoice['invoice_category'] ?? 'proforma');
    $isTax = $category === 'tax';
    $sourceType = (string) ($invoice['invoice_source_type'] ?? 'task');
    $issuedOn = (string) ($invoice['issued_on'] ?? date('Y-m-d'));
    $issuedOnDisplay = date('d/m/Y', strtotime($issuedOn));
    $issuedOnBs = function_exists('bs_format') ? bs_format($issuedOn) : '';

    $fiscalYearLabel = '';
    try {
        foreach (fiscal_years_for_company($companyId, false) as $fyRow) {
            $fyStart = (string) ($fyRow['start_date'] ?? '');
            $fyEnd = (string) ($fyRow['end_date'] ?? '');
            if ($fyStart !== '' && $fyEnd !== '' && $issuedOn >= $fyStart && $issuedOn <= $fyEnd) {
                $fiscalYearLabel = (string) ($fyRow['label'] ?? '');
                break;
            }
            if ((int) ($fyRow['is_default'] ?? 0) === 1 && $fiscalYearLabel === '') {
                $fiscalYearLabel = (string) ($fyRow['label'] ?? '');
            }
        }
    } catch (Throwable $exception) {
        $fiscalYearLabel = '';
    }

    $clientName = (string) ($invoice['client_name'] ?? 'Client');
    $clientEmail = (string) ($invoice['client_email'] ?? '');
    $clientPhone = (string) ($invoice['client_phone'] ?? '');
    $clientPan = (string) ($invoice['client_pan'] ?? '');

    $vatRate = (float) ($invoice['vat_rate'] ?? 13.00);
    // The VAT columns default to 0.00 (not NULL), so null-coalescing alone
    // never reaches `amount` on rows written by amount-only insert paths —
    // treat a zero taxable/total as "not computed" and rebuild from `amount`.
    $taxableAmount = (float) ($invoice['taxable_amount'] ?? 0);
    if ($taxableAmount <= 0) {
        $taxableAmount = (float) ($invoice['amount'] ?? 0);
    }
    $showExcise = $sourceType === 'manufacturing';
    $exciseRate = $showExcise
        ? (float) ($invoice['excise_rate'] ?? company_accounting_default_excise_rate($companyId))
        : 0.0;
    $exciseAmount = (float) ($invoice['excise_amount'] ?? 0);
    $vatAmount = (float) ($invoice['vat_amount'] ?? 0);
    $vatBase = $taxableAmount + $exciseAmount;
    if ($vatAmount <= 0 && $vatBase > 0) {
        $vatAmount = round($vatBase * ($vatRate / 100), 2);
    }
    $totalAmount = (float) ($invoice['total_amount'] ?? 0);
    if ($totalAmount <= 0) {
        $totalAmount = round($taxableAmount + $exciseAmount + $vatAmount, 2);
    }
    $discountAmount = (float) ($invoice['discount_amount'] ?? 0);
    $amountWords = npr_amount_in_words($totalAmount);

    $lineItems = $invoice['line_items'] ?? [];
    if ($lineItems === []) {
        $lineItems = [[
            'description' => $invoice['description'] ?? ($invoice['task_title'] ?? 'Professional services'),
            'quantity' => 1,
            'rate' => $taxableAmount + $discountAmount,
            'taxable_amount' => $taxableAmount + $discountAmount,
        ]];
    }

    $lineRows = '';
    foreach ($lineItems as $index => $line) {
        $qty = (float) ($line['quantity'] ?? 1);
        $rate = (float) ($line['rate'] ?? 0);
        $lineAmount = (float) ($line['taxable_amount'] ?? 0);
        if ($lineAmount <= 0) {
            $lineAmount = round($qty * $rate, 2);
        }
        if ($rate <= 0 && $qty > 0) {
            $rate = $lineAmount / $qty;
        }
        $titleSource = trim((string) ($line['item_name'] ?? ''));
        $descriptionText = trim((string) ($line['description'] ?? ''));
        if ($titleSource === '') {
            // Split "Title - detail" / first sentence into a bold title + detail line.
            $splitAt = strpos($descriptionText, ' - ');
            if ($splitAt === false) {
                $splitAt = strpos($descriptionText, '. ');
            }
            if ($splitAt !== false && $splitAt > 3) {
                $titleSource = substr($descriptionText, 0, $splitAt);
                $descriptionText = ltrim(substr($descriptionText, $splitAt), ' -.');
            } else {
                $titleSource = $descriptionText !== '' ? $descriptionText : 'Professional services';
                $descriptionText = '';
            }
        }
        $lineRows .= '<tr>'
            . '<td class="c">' . e((string) ($index + 1)) . '</td>'
            . '<td><strong>' . e($titleSource) . '</strong>'
            . ($descriptionText !== '' ? '<br><span class="line-sub">' . e($descriptionText) . '</span>' : '')
            . '</td>'
            . '<td class="c">' . e(rtrim(rtrim(number_format($qty, 2), '0'), '.')) . '</td>'
            . '<td class="r">' . e(number_format($rate, 2)) . '</td>'
            . '<td class="r">' . e(number_format($lineAmount, 2)) . '</td>'
            . '</tr>';
    }

    // Invoice-tab settings drive the title / tax label / note / terms / footer;
    // each falls back to the previous hardcoded default when left blank.
    $titleSetting = trim((string) setting($isTax ? 'tax_invoice_title' : 'proforma_invoice_title', ''));
    $docTitle = $titleSetting !== '' ? nl2br(e($titleSetting)) : ($isTax ? 'TAX<br>INVOICE' : 'PROFORMA<br>INVOICE');
    $docSubtitle = $isTax ? 'कर बिजक (Tax Invoice)' : 'प्रोफर्मा बिल (Estimate Only)';
    $docBadge = $isTax
        ? '<span class="doc-badge is-valid">VALID TAX DOCUMENT — VAT ACT 2052</span>'
        : '<span class="doc-badge">NOT A VALID TAX DOCUMENT</span>';
    $footerSetting = trim((string) setting($isTax ? 'tax_invoice_footer' : 'proforma_invoice_footer', ''));
    $footNote = $footerSetting !== '' ? $footerSetting : ($isTax
        ? 'TAX INVOICE — Issued in accordance with the Nepal Value Added Tax Act, 2052 and VAT Rules, 2053. Please retain this document for your records.'
        : 'PROFORMA INVOICE — This is an estimate only and NOT a valid tax document. A formal Tax Invoice will be issued upon confirmation.');
    $invoiceNoteSetting = trim((string) setting($isTax ? 'tax_invoice_note' : 'proforma_invoice_note', ''));
    $invoiceTermsSetting = trim((string) setting($isTax ? 'tax_invoice_terms' : 'proforma_invoice_terms', ''));
    $taxLabelSetting = trim((string) setting('tax_invoice_tax_label', 'VAT'));
    if ($taxLabelSetting === '') { $taxLabelSetting = 'VAT'; }

    $logoHtml = $logoPath !== ''
        ? '<img class="logo" src="' . e(url($logoPath)) . '" alt="Logo">'
        : '<span class="logo logo-placeholder">' . e(strtoupper(substr($companyName, 0, 2))) . '</span>';
    $qrHtml = $qrPath !== ''
        ? '<img class="qr" src="' . e(url($qrPath)) . '" alt="Payment QR">'
        : '';
    $signatureHtml = '';
    if ($signaturePath !== '') {
        $signatureHtml .= '<img class="sign-img" src="' . e(url($signaturePath)) . '" alt="Signature">';
    }
    if ($stampPath !== '') {
        $signatureHtml .= '<img class="stamp-img" src="' . e(url($stampPath)) . '" alt="Stamp">';
    }

    return '<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Invoice ' . e($invoiceNo) . '</title>
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: "Segoe UI", Arial, sans-serif; color: #26313f; background: #f2f4f7; line-height: 1.5; font-size: 13px; }
        .sheet { max-width: 860px; margin: 18px auto; padding: 34px 38px; background: #fff; box-shadow: 0 4px 24px rgba(20,35,60,0.10); }
        .top { display: flex; justify-content: space-between; gap: 24px; }
        .identity { display: flex; gap: 14px; }
        .logo { width: 74px; height: 74px; object-fit: contain; border: 1px solid #d8dfe8; padding: 4px; }
        .logo-placeholder { display: grid; place-items: center; font: 700 24px Georgia, serif; color: #7a1f1f; }
        .identity h1 { color: #7a1f1f; font-size: 23px; line-height: 1.2; font-weight: 800; }
        .identity .np-name { color: #44515f; font-size: 13px; margin-top: 2px; }
        .identity .meta { color: #5c6a79; font-size: 11.5px; margin-top: 5px; line-height: 1.55; }
        .doc { text-align: right; min-width: 250px; }
        .doc h2 { color: #b05a10; font-size: 27px; font-weight: 800; line-height: 1.08; letter-spacing: 0.5px; }
        .doc .np { color: #5c6a79; font-size: 12px; margin-top: 3px; }
        .doc-badge { display: inline-block; margin-top: 6px; padding: 3px 10px; border: 1px solid #d9a33a; color: #a06508; font-size: 10.5px; font-weight: 700; letter-spacing: 0.04em; background: #fffaf0; }
        .doc-badge.is-valid { border-color: #1c7c3c; color: #14602d; background: #f0faf3; }
        .doc .nums { margin-top: 9px; font-size: 12px; color: #44515f; line-height: 1.6; }
        .doc .nums strong { color: #1a2635; }
        .rule { height: 4px; background: #16325d; margin: 18px 0 20px; }
        .boxes { display: flex; gap: 16px; }
        .box { flex: 1; border: 1px solid #d8dfe8; padding: 13px 16px; min-height: 108px; }
        .box h3 { color: #8a97a5; font-size: 10.5px; font-weight: 700; letter-spacing: 0.09em; margin-bottom: 7px; }
        .box .primary { color: #1a2635; font-weight: 700; font-size: 14px; }
        .box p { font-size: 12px; color: #44515f; margin-top: 2px; }
        .pay-flex { display: flex; justify-content: space-between; gap: 12px; }
        .qr { width: 76px; height: 76px; object-fit: contain; border: 1px solid #d8dfe8; padding: 3px; }
        table.items { width: 100%; border-collapse: collapse; margin-top: 22px; }
        table.items th { padding: 9px 10px; color: #8a97a5; font-size: 10.5px; letter-spacing: 0.08em; text-align: left; border-bottom: 1.5px solid #d8dfe8; }
        table.items td { padding: 11px 10px; font-size: 12.5px; border-bottom: 1px solid #e8edf3; vertical-align: top; }
        table.items .c { text-align: center; }
        table.items .r { text-align: right; }
        table.items th.r { text-align: right; }
        table.items th.c { text-align: center; }
        .line-sub { color: #5c6a79; font-size: 11.5px; }
        table.totals { width: 100%; border-collapse: collapse; }
        table.totals td { padding: 8px 10px; font-size: 12.5px; }
        table.totals .label { text-align: left; color: #44515f; }
        table.totals .value { text-align: right; color: #1a2635; }
        table.totals tr.sep td { border-bottom: 1px solid #e8edf3; }
        table.totals tr.grand td { border-top: 2.5px solid #16325d; padding-top: 11px; font-size: 15px; font-weight: 800; }
        table.totals tr.grand .label { color: #7a1f1f; }
        table.totals tr.grand .value { color: #7a1f1f; }
        .words { margin-top: 16px; border: 1px solid #d8dfe8; padding: 10px 14px; font-size: 12px; }
        .words b { color: #1a2635; }
        .words .cap { color: #8a97a5; font-size: 10.5px; letter-spacing: 0.09em; font-weight: 700; margin-right: 8px; }
        .signs { display: flex; justify-content: space-between; gap: 40px; margin-top: 52px; }
        .sign { flex: 1; max-width: 300px; text-align: center; font-size: 11.5px; color: #44515f; }
        .sign .line { border-top: 1px solid #9aa7b4; margin-bottom: 6px; padding-top: 6px; }
        .sign-img { max-height: 46px; display: block; margin: 0 auto 2px; }
        .stamp-img { max-height: 56px; display: block; margin: 4px auto 0; opacity: 0.9; }
        .foot { margin-top: 34px; padding-top: 12px; border-top: 1px solid #e8edf3; color: #8a97a5; font-size: 10.5px; text-align: center; }
        .print-button { display: block; margin: 16px auto 30px; padding: 10px 22px; background: #16325d; color: #fff; border: 0; border-radius: 6px; font-size: 13px; cursor: pointer; }
        @media print {
            body { background: #fff; }
            .sheet { margin: 0; padding: 8mm 6mm; box-shadow: none; max-width: none; }
            .print-button { display: none; }
        }
    </style>' . report_print_styles() . '
</head>
<body>
    <div class="sheet">
        <div class="top">
            <div class="identity">
                ' . $logoHtml . '
                <div>
                    <h1>' . e($companyName) . '</h1>
                    ' . ($companyNameNp !== '' ? '<div class="np-name">' . e($companyNameNp) . '</div>' : '') . '
                    <div class="meta">
                        ' . e($companyAddress) . '<br>
                        ' . ($companyPan !== '' ? 'PAN: ' . e($companyPan) : '') . ($companyVat !== '' ? ' | VAT Reg: ' . e($companyVat) : '') . '<br>
                        ' . ($companyPhone !== '' ? 'Tel: ' . e($companyPhone) : '') . ($companyEmail !== '' ? ' | ' . e($companyEmail) : '') . '
                    </div>
                </div>
            </div>
            <div class="doc">
                <h2>' . $docTitle . '</h2>
                <div class="np">' . e($docSubtitle) . '</div>
                ' . $docBadge . '
                <div class="nums">
                    <strong>Invoice No:</strong> ' . e($invoiceNo) . '<br>
                    <strong>Date:</strong> ' . e($issuedOnDisplay) . ($issuedOnBs !== '' ? ' | <strong>Miti:</strong> ' . e($issuedOnBs) . ' BS' : '') . '<br>
                    ' . ($fiscalYearLabel !== '' ? '<strong>Fiscal Year:</strong> ' . e($fiscalYearLabel) : '') . '
                </div>
            </div>
        </div>

        <div class="rule"></div>

        <div class="boxes">
            <div class="box">
                <h3>BILL TO / खरिदकर्ता</h3>
                <div class="primary">' . e($clientName) . '</div>
                ' . ($clientPan !== '' ? '<p>PAN: ' . e($clientPan) . '</p>' : '') . '
                ' . ($clientEmail !== '' ? '<p>' . e($clientEmail) . '</p>' : '') . '
                ' . ($clientPhone !== '' ? '<p>' . e($clientPhone) . '</p>' : '') . '
            </div>
            <div class="box">
                <div class="pay-flex">
                    <div>
                        <h3>PAYMENT INFO</h3>
                        ' . ($bankAccounts === [] ? '<p>Payment details available on request.</p>' : implode('', array_map(static function (array $bankAccount): string {
                            $html = '<div style="margin-bottom:6px"><div class="primary">' . e((string) $bankAccount['bank_name']) . '</div>';
                            if ((string) ($bankAccount['account_name'] ?? '') !== '') {
                                $html .= '<p>A/C Name: ' . e((string) $bankAccount['account_name']) . '</p>';
                            }
                            if ((string) ($bankAccount['account_number'] ?? '') !== '') {
                                $html .= '<p>A/C No: ' . e((string) $bankAccount['account_number']) . '</p>';
                            }
                            if ((string) ($bankAccount['branch'] ?? '') !== '') {
                                $html .= '<p>Branch: ' . e((string) $bankAccount['branch']) . '</p>';
                            }
                            if ((string) ($bankAccount['swift_code'] ?? '') !== '') {
                                $html .= '<p>SWIFT: ' . e((string) $bankAccount['swift_code']) . '</p>';
                            }
                            return $html . '</div>';
                        }, $bankAccounts))) . '
                    </div>
                    ' . $qrHtml . '
                </div>
            </div>
        </div>

        <table class="items">
            <thead>
                <tr>
                    <th class="c" style="width:44px">S.N.</th>
                    <th>DESCRIPTION OF SERVICE</th>
                    <th class="c" style="width:60px">QTY</th>
                    <th class="r" style="width:110px">RATE (NPR)</th>
                    <th class="r" style="width:120px">AMOUNT (NPR)</th>
                </tr>
            </thead>
            <tbody>' . $lineRows . '</tbody>
        </table>

        <table class="totals">
            ' . ($discountAmount > 0 ? '<tr class="sep"><td class="label">Discount (छुट)</td><td class="value">- ' . e(number_format($discountAmount, 2)) . '</td></tr>' : '') . '
            <tr class="sep"><td class="label">Taxable Amount</td><td class="value">' . e(number_format($taxableAmount, 2)) . '</td></tr>
            ' . ($showExcise ? '<tr class="sep"><td class="label">Excise Duty @ ' . e(number_format($exciseRate, 2)) . '% (अन्तःशुल्क)</td><td class="value">' . e(number_format($exciseAmount, 2)) . '</td></tr>' : '') . '
            <tr class="sep"><td class="label">' . e($taxLabelSetting) . ' @ ' . e(rtrim(rtrim(number_format($vatRate, 2), '0'), '.')) . '% (मूल्य अभिवृद्धि कर)</td><td class="value">' . e(number_format($vatAmount, 2)) . '</td></tr>
            <tr class="grand"><td class="label">Grand Total (जम्मा रकम)</td><td class="value">NPR ' . e(number_format($totalAmount, 2)) . '</td></tr>
        </table>

        <div class="words"><span class="cap">AMOUNT IN WORDS:</span><b>' . e($amountWords) . '</b></div>

        <div class="signs">
            <div class="sign">
                <div class="line">Client Signature / Stamp<br>' . e($clientName) . '</div>
            </div>
            <div class="sign">
                ' . $signatureHtml . '
                <div class="line">Authorized Signature / Stamp<br>For ' . e($companyName) . '</div>
            </div>
        </div>

        ' . (($invoiceNoteSetting !== '' || $invoiceTermsSetting !== '') ? '<div class="notes-terms" style="margin-top:14px;font-size:11px;line-height:1.5">'
            . ($invoiceNoteSetting !== '' ? '<div style="margin-bottom:6px"><b>NOTE:</b> ' . nl2br(e($invoiceNoteSetting)) . '</div>' : '')
            . ($invoiceTermsSetting !== '' ? '<div><b>TERMS &amp; CONDITIONS:</b> ' . nl2br(e($invoiceTermsSetting)) . '</div>' : '')
            . '</div>' : '') . '
        <div class="foot">' . e($footNote) . '</div>
    </div>
    <button class="print-button" onclick="window.print()">Print / Save as PDF</button>
</body>
</html>';
}

/**
 * Export invoice as printable PDF document
 * Note: This generates HTML that can be printed to PDF using browser print dialog
 * For server-side PDF generation, install mPDF or TCPDF library
 */
function export_invoice_to_pdf_html(int $invoiceId): string
{
    $invoice = get_invoice($invoiceId);
    if (!$invoice) {
        return '';
    }
    
    return export_invoice_html($invoice);
}

/**
 * Generate simple Excel/CSV export for invoice
 */
function export_invoice_to_excel(int $invoiceId): array
{
    $invoice = get_invoice($invoiceId);
    if (!$invoice) {
        return [];
    }
    
    // Prepare CSV data
    $rows = [];
    
    // Header
    $rows[] = ['Invoice Export - ' . date('Y-m-d H:i:s')];
    $rows[] = [];
    
    // Company and Invoice Info
    $company = company_by_id((int) $invoice['company_id']);
    $sourceType = (string) ($invoice['invoice_source_type'] ?? 'task');
    $templateLabel = match ($sourceType) {
        'inventory' => 'Trading Template',
        'manufacturing' => 'Manufacturing Template',
        default => 'Service Template',
    };
    $exciseRate = $sourceType === 'manufacturing'
        ? (float) ($invoice['excise_rate'] ?? company_accounting_default_excise_rate((int) $invoice['company_id']))
        : 0.0;
    $exciseAmount = (float) ($invoice['excise_amount'] ?? 0);
    $rows[] = ['Company', $company['name'] ?? 'N/A'];
    $rows[] = ['Invoice ID', $invoice['id']];
    $rows[] = ['Invoice Type', ucfirst($invoice['invoice_category'] ?? 'invoice')];
    $rows[] = ['Template', $templateLabel];
    $rows[] = ['Source Type', ucfirst($sourceType)];
    $rows[] = ['Status', ucfirst($invoice['status'] ?? 'draft')];
    $rows[] = [];
    
    // Details
    $rows[] = ['Client', $invoice['client_name'] ?? 'N/A'];
    $rows[] = ['Email', $invoice['client_email'] ?? ''];
    $rows[] = ['Phone', $invoice['client_phone'] ?? ''];
    $rows[] = [];
    
    // Invoice Amounts
    $totalCurrency = format_currency((float) $invoice['total_amount'] ?? 0);
    $rows[] = ['Subtotal', $invoice['subtotal'] ?? 0];
    $rows[] = ['Taxable Amount', $invoice['taxable_amount'] ?? 0];
    if ($sourceType === 'manufacturing') {
        $rows[] = ['Excise Rate (%)', $exciseRate];
        $rows[] = ['Excise Amount', $exciseAmount];
    }
    $rows[] = ['VAT Rate (%)', $invoice['vat_rate'] ?? 13];
    $rows[] = ['VAT Amount', $invoice['vat_amount'] ?? 0];
    $rows[] = ['Total Amount', $totalCurrency];
    $rows[] = [];
    $rows[] = ['Generated on', date('Y-m-d H:i:s')];
    
    return [
        'filename' => 'invoice_' . (int) $invoice['id'] . '.csv',
        'rows' => $rows,
        'data' => $rows,
    ];
}

/**
 * Get service contract with company/client metadata
 */
function get_service_contract(int $contractId): ?array
{
    if (!table_exists('service_contracts')) {
        return null;
    }

    $stmt = db()->prepare('SELECT sc.*, c.name AS company_name, c.code AS company_code, cp.organization_name, cp.pan_no, u.name AS created_by_name
        FROM service_contracts sc
        LEFT JOIN companies c ON c.id = sc.company_id
        LEFT JOIN client_profiles cp ON cp.id = sc.client_id
        LEFT JOIN users u ON u.id = sc.created_by
        WHERE sc.id = :id
        LIMIT 1');
    $stmt->execute(['id' => $contractId]);
    $contract = $stmt->fetch();

    return $contract ?: null;
}

/**
 * Export service contract as printable HTML template
 */
function export_contract_html(array $contract): string
{
    $companyName = $contract['company_name'] ?? app_name();
    $clientName = $contract['organization_name'] ?? 'Client';
    $contractNo = $contract['contract_no'] ?? 'N/A';
    $contractTitle = $contract['title'] ?? 'Service Agreement';
    $startDate = $contract['start_date'] ?? 'N/A';
    $endDate = $contract['end_date'] ?? 'N/A';
    $totalValue = format_currency((float) ($contract['total_value'] ?? 0));
    $billingCycle = $contract['billing_cycle'] ?: 'one_time';
    $status = ucfirst((string) ($contract['status'] ?? 'draft'));
    $panNo = $contract['pan_no'] ?? 'N/A';
    $createdBy = $contract['created_by_name'] ?? 'Authorized Representative';
    $terms = trim((string) ($contract['terms'] ?? ''));

    $customTerms = $terms !== ''
        ? '<p style="white-space:pre-wrap;">' . e($terms) . '</p>'
        : '<p>Custom commercial terms are not specified. Standard clauses below apply.</p>';

    return '<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Contract ' . e($contractNo) . '</title>
    <style>
        body { font-family: "Segoe UI", Arial, sans-serif; color: #1f2937; margin: 0; background: #f3f4f6; }
        .sheet { max-width: 980px; margin: 24px auto; background: #fff; padding: 28px; border: 1px solid #e5e7eb; }
        .head { display: flex; justify-content: space-between; gap: 16px; border-bottom: 3px solid #1f2937; padding-bottom: 12px; }
        .head h1 { margin: 0; font-size: 24px; }
        .muted { color: #6b7280; font-size: 12px; }
        .meta { margin-top: 14px; display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 8px 16px; }
        .meta div { font-size: 14px; }
        h2 { margin-top: 22px; margin-bottom: 8px; font-size: 17px; border-left: 4px solid #2563eb; padding-left: 8px; }
        p { font-size: 14px; line-height: 1.6; margin: 8px 0; }
        ul { margin: 6px 0 6px 20px; }
        li { margin: 4px 0; font-size: 14px; }
        .sign { margin-top: 28px; display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 28px; }
        .signbox { border-top: 1px solid #9ca3af; padding-top: 8px; font-size: 13px; }
        .legal { margin-top: 22px; background: #f9fafb; border: 1px solid #e5e7eb; padding: 12px; }
        @media print { body { background: #fff; } .sheet { margin: 0; border: 0; } }
    </style>' . report_print_styles() . '
</head>
<body>
    <div class="sheet">
        <div class="head">
            <div>
                <h1>Service Contract</h1>
                <div class="muted">Contract No: ' . e($contractNo) . '</div>
                <div class="muted">Status: ' . e($status) . '</div>
            </div>
            <div style="text-align:right;">
                <strong>' . e($companyName) . '</strong><br>
                <span class="muted">Client: ' . e($clientName) . '</span><br>
                <span class="muted">Client PAN/Tax ID: ' . e($panNo) . '</span>
            </div>
        </div>

        <div class="meta">
            <div><strong>Contract Title:</strong> ' . e($contractTitle) . '</div>
            <div><strong>Total Contract Value:</strong> ' . e($totalValue) . '</div>
            <div><strong>Start Date:</strong> ' . e($startDate) . '</div>
            <div><strong>End Date:</strong> ' . e($endDate) . '</div>
            <div><strong>Billing Cycle:</strong> ' . e($billingCycle) . '</div>
            <div><strong>Prepared By:</strong> ' . e($createdBy) . '</div>
        </div>

        <h2>1. Scope of Services</h2>
        <p>The Service Provider agrees to provide the services described under this agreement with due care, skill, and professional diligence.</p>

        <h2>2. Payment and Tax</h2>
        <p>Client shall pay fees as per billing cycle and milestones. Applicable taxes, including VAT where required by law, shall be borne and paid in accordance with prevailing tax law of Nepal.</p>

        <h2>3. Term and Termination</h2>
        <p>This contract remains in force for the stated term unless terminated earlier for material breach, insolvency, or mutual written agreement. Outstanding dues remain payable after termination.</p>

        <h2>4. Confidentiality and Data Handling</h2>
        <p>Both parties shall keep confidential all non-public business, financial, and technical information obtained during the contract period and thereafter as required by law.</p>

        <h2>5. Liability and Indemnity</h2>
        <p>Each party is liable for direct losses caused by its breach. Neither party is liable for indirect or consequential losses except where mandated by law.</p>

        <h2>6. Dispute Resolution and Governing Law</h2>
        <p>This agreement is governed by the laws of Nepal, including the Contract Act, 2056 (2000). Parties shall first attempt amicable settlement; unresolved disputes may be referred to competent courts/arbitration in Nepal, as agreed.</p>

        <h2>7. Custom Terms</h2>
        ' . $customTerms . '

        <div class="legal">
            <strong>Legal Notice:</strong>
            <ul>
                <li>This template is prepared to align with common Nepali commercial contracting practice and the Contract Act, 2056.</li>
                <li>For sector-specific or high-value engagements, independent legal review is recommended before execution.</li>
            </ul>
        </div>

        <div class="sign">
            <div class="signbox">
                <strong>For Service Provider</strong><br>
                Name: ________________________<br>
                Signature: _____________________<br>
                Date: _________________________
            </div>
            <div class="signbox">
                <strong>For Client</strong><br>
                Name: ________________________<br>
                Signature: _____________________<br>
                Date: _________________________
            </div>
        </div>
    </div>
</body>
</html>';
}

function export_contract_to_pdf_html(int $contractId): string
{
    $contract = get_service_contract($contractId);
    if (!$contract) {
        return '';
    }

    return export_contract_html($contract);
}

/**
 * Get financial summary for a company for given fiscal year
 * Returns total income, expenses, profit, and profit margin
 */
function get_financial_summary(int $companyId, int $fiscalYearId): array
{
    $db = db();
    
    // Get all ledger entries for the fiscal year
    $query = '
        SELECT 
            l.id, l.code, l.name, l.type,
            SUM(CASE WHEN ve.entry_type = "debit" THEN ve.amount ELSE 0 END) as total_debit,
            SUM(CASE WHEN ve.entry_type = "credit" THEN ve.amount ELSE 0 END) as total_credit
        FROM ledgers l
        LEFT JOIN voucher_entries ve ON l.id = ve.ledger_id
        LEFT JOIN vouchers v ON ve.voucher_id = v.id
            AND v.company_id = l.company_id
            AND v.fiscal_year_id = :fiscal_year_id
            AND v.status = "posted"
        WHERE l.company_id = :company_id
        GROUP BY l.id, l.code, l.name, l.type
        ORDER BY l.code
    ';
    
    $stmt = $db->prepare($query);
    $stmt->execute([
        ':company_id' => $companyId,
        ':fiscal_year_id' => $fiscalYearId,
    ]);
    
    $ledgers = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    $totalIncome = 0;
    $totalExpenses = 0;
    $incomeBreakdown = [];
    $expenseBreakdown = [];
    
    foreach ($ledgers as $ledger) {
        $balance = (float) ($ledger['total_debit'] ?? 0) - (float) ($ledger['total_credit'] ?? 0);
        
        if (in_array($ledger['type'], ['revenue', 'income'])) {
            // Credit side is positive for income
            $balance = (float) ($ledger['total_credit'] ?? 0) - (float) ($ledger['total_debit'] ?? 0);
            $totalIncome += abs($balance);
            if ($balance != 0) {
                $incomeBreakdown[] = [
                    'code' => $ledger['code'],
                    'name' => $ledger['name'],
                    'amount' => abs($balance),
                ];
            }
        } elseif (in_array($ledger['type'], ['expense', 'cost'])) {
            // Debit side is positive for expenses
            $totalExpenses += abs($balance);
            if ($balance != 0) {
                $expenseBreakdown[] = [
                    'code' => $ledger['code'],
                    'name' => $ledger['name'],
                    'amount' => abs($balance),
                ];
            }
        }
    }
    
    $netProfit = $totalIncome - $totalExpenses;
    $profitMargin = $totalIncome > 0 ? (($netProfit / $totalIncome) * 100) : 0;
    
    return [
        'total_income' => $totalIncome,
        'total_expenses' => $totalExpenses,
        'net_profit' => $netProfit,
        'profit_margin' => $profitMargin,
        'income_breakdown' => $incomeBreakdown,
        'expense_breakdown' => $expenseBreakdown,
    ];
}

function get_balance_sheet_summary(int $companyId, int $fiscalYearId): array
{
    if (!table_exists('ledgers') || !table_exists('voucher_entries') || !table_exists('vouchers')) {
        return [
            'assets' => [],
            'liabilities' => [],
            'equity' => [],
            'total_assets' => 0.0,
            'total_liabilities' => 0.0,
            'total_equity' => 0.0,
        ];
    }

    $stmt = db()->prepare('
        SELECT
            l.id,
            l.code,
            l.name,
            l.type,
            COALESCE(SUM(CASE WHEN ve.entry_type = "debit" THEN ve.amount ELSE 0 END), 0) AS total_debit,
            COALESCE(SUM(CASE WHEN ve.entry_type = "credit" THEN ve.amount ELSE 0 END), 0) AS total_credit
        FROM ledgers l
        LEFT JOIN voucher_entries ve ON ve.ledger_id = l.id
        LEFT JOIN vouchers v ON v.id = ve.voucher_id
            AND v.company_id = l.company_id
            AND v.fiscal_year_id = :fiscal_year_id
            AND v.status = "posted"
        WHERE l.company_id = :company_id
          AND l.type IN ("asset", "liability", "equity")
        GROUP BY l.id, l.code, l.name, l.type
        ORDER BY l.code ASC
    ');
    $stmt->execute([
        'company_id' => $companyId,
        'fiscal_year_id' => $fiscalYearId,
    ]);

    $summary = [
        'assets' => [],
        'liabilities' => [],
        'equity' => [],
        'total_assets' => 0.0,
        'total_liabilities' => 0.0,
        'total_equity' => 0.0,
    ];

    foreach ($stmt->fetchAll() as $ledger) {
        $debit = (float) ($ledger['total_debit'] ?? 0);
        $credit = (float) ($ledger['total_credit'] ?? 0);
        $amount = $ledger['type'] === 'asset' ? $debit - $credit : $credit - $debit;

        $row = [
            'code' => $ledger['code'],
            'name' => $ledger['name'],
            'amount' => $amount,
        ];

        if ($ledger['type'] === 'asset') {
            $summary['assets'][] = $row;
            $summary['total_assets'] += $amount;
        } elseif ($ledger['type'] === 'liability') {
            $summary['liabilities'][] = $row;
            $summary['total_liabilities'] += $amount;
        } else {
            $summary['equity'][] = $row;
            $summary['total_equity'] += $amount;
        }
    }

    return $summary;
}

function matching_fiscal_year_id_for_company(int $companyId, int $referenceFiscalYearId): int
{
    $reference = fiscal_year_by_id($referenceFiscalYearId);
    if (!$reference || (int) ($reference['company_id'] ?? 0) === $companyId) {
        return $referenceFiscalYearId;
    }

    $stmt = db()->prepare('
        SELECT id
        FROM fiscal_years
        WHERE company_id = :company_id
          AND (
              label = :label
              OR (start_date = :start_date AND end_date = :end_date)
          )
        ORDER BY is_default DESC, is_active DESC, id DESC
        LIMIT 1
    ');
    $stmt->execute([
        'company_id' => $companyId,
        'label' => $reference['label'],
        'start_date' => $reference['start_date'],
        'end_date' => $reference['end_date'],
    ]);

    return (int) ($stmt->fetchColumn() ?: 0);
}

/**
 * Get consolidated financial summary for parent company
 * Implements IFRS 10 (Consolidated Financial Statements)
 * Handles control, joint ventures, and associates per IFRS standards
 */
function get_consolidated_financial_summary(int $parentCompanyId, int $fiscalYearId, array $subsidiaries): array
{
    $consolidatedIncome = 0;
    $consolidatedExpenses = 0;
    $nciProfit = 0;
    $equityMethodIncome = 0;
    $incomeBreakdown = [];
    $expenseBreakdown = [];
    $entities = [];
    
    // Get parent company data
    $parentData = get_financial_summary($parentCompanyId, $fiscalYearId);
    
    foreach ($parentData['income_breakdown'] as $item) {
        $consolidatedIncome += $item['amount'];
        if (!isset($incomeBreakdown[$item['code']])) {
            $incomeBreakdown[$item['code']] = [
                'name' => $item['name'],
                'amount' => 0,
                'nci' => 0,
            ];
        }
        $incomeBreakdown[$item['code']]['amount'] += $item['amount'];
    }
    
    foreach ($parentData['expense_breakdown'] as $item) {
        $consolidatedExpenses += $item['amount'];
        if (!isset($expenseBreakdown[$item['code']])) {
            $expenseBreakdown[$item['code']] = [
                'name' => $item['name'],
                'amount' => 0,
                'nci' => 0,
            ];
        }
        $expenseBreakdown[$item['code']]['amount'] += $item['amount'];
    }

    $entities[] = [
        'company_id' => $parentCompanyId,
        'company_name' => company_by_id($parentCompanyId)['name'] ?? 'Parent company',
        'ownership_percent' => 100.0,
        'relationship_type' => 'parent',
        'consolidation_method' => 'full',
        'income' => $parentData['total_income'],
        'expenses' => $parentData['total_expenses'],
        'profit' => $parentData['net_profit'],
        'nci_profit' => 0.0,
        'equity_method_share' => 0.0,
    ];
    
    // Process subsidiaries
    foreach ($subsidiaries as $subsidiary) {
        $subId = (int) $subsidiary['id'];
        $subFiscalYearId = matching_fiscal_year_id_for_company($subId, $fiscalYearId);
        $subData = $subFiscalYearId > 0 ? get_financial_summary($subId, $subFiscalYearId) : [
            'total_income' => 0,
            'total_expenses' => 0,
            'net_profit' => 0,
            'profit_margin' => 0,
            'income_breakdown' => [],
            'expense_breakdown' => [],
        ];
        
        $shareholding = get_company_shareholding($parentCompanyId, $subId);
        $ownershipPercent = (float) ($shareholding['ownership_percent'] ?? 100);
        $method = (string) ($shareholding['consolidation_method'] ?? ($ownershipPercent > 50 ? 'full' : 'equity'));
        $relationshipType = (string) ($shareholding['relationship_type'] ?? ($ownershipPercent > 50 ? 'subsidiary' : 'associate'));
        $nciPercent = 100 - $ownershipPercent;

        if ($method === 'full') {
            foreach ($subData['income_breakdown'] as $item) {
                $consolidatedIncome += $item['amount'];
                if (!isset($incomeBreakdown[$item['code']])) {
                    $incomeBreakdown[$item['code']] = [
                        'name' => $item['name'],
                        'amount' => 0,
                        'nci' => 0,
                    ];
                }
                $nciAmount = ($item['amount'] * $nciPercent) / 100;
                $incomeBreakdown[$item['code']]['amount'] += $item['amount'];
                $incomeBreakdown[$item['code']]['nci'] += $nciAmount;
            }

            foreach ($subData['expense_breakdown'] as $item) {
                $consolidatedExpenses += $item['amount'];
                if (!isset($expenseBreakdown[$item['code']])) {
                    $expenseBreakdown[$item['code']] = [
                        'name' => $item['name'],
                        'amount' => 0,
                        'nci' => 0,
                    ];
                }
                $nciAmount = ($item['amount'] * $nciPercent) / 100;
                $expenseBreakdown[$item['code']]['amount'] += $item['amount'];
                $expenseBreakdown[$item['code']]['nci'] += $nciAmount;
            }
            $nciProfit += ((float) $subData['net_profit'] * $nciPercent) / 100;
        } elseif ($method === 'equity') {
            $equityShare = ((float) $subData['net_profit'] * $ownershipPercent) / 100;
            $equityMethodIncome += $equityShare;
            $consolidatedIncome += $equityShare;
            $incomeBreakdown['EQUITY_METHOD_' . $subId] = [
                'name' => 'Share of profit/loss of ' . ($subsidiary['name'] ?? 'associate'),
                'amount' => $equityShare,
                'nci' => 0,
            ];
        } elseif ($method === 'proportionate') {
            $share = $ownershipPercent / 100;
            foreach ($subData['income_breakdown'] as $item) {
                $amount = $item['amount'] * $share;
                $consolidatedIncome += $amount;
                $incomeBreakdown[$item['code']]['name'] = $item['name'];
                $incomeBreakdown[$item['code']]['amount'] = ($incomeBreakdown[$item['code']]['amount'] ?? 0) + $amount;
                $incomeBreakdown[$item['code']]['nci'] = $incomeBreakdown[$item['code']]['nci'] ?? 0;
            }
            foreach ($subData['expense_breakdown'] as $item) {
                $amount = $item['amount'] * $share;
                $consolidatedExpenses += $amount;
                $expenseBreakdown[$item['code']]['name'] = $item['name'];
                $expenseBreakdown[$item['code']]['amount'] = ($expenseBreakdown[$item['code']]['amount'] ?? 0) + $amount;
                $expenseBreakdown[$item['code']]['nci'] = $expenseBreakdown[$item['code']]['nci'] ?? 0;
            }
        }

        $entities[] = [
            'company_id' => $subId,
            'company_name' => $subsidiary['name'] ?? 'Investee',
            'ownership_percent' => $ownershipPercent,
            'relationship_type' => $relationshipType,
            'consolidation_method' => $method,
            'income' => $subData['total_income'],
            'expenses' => $subData['total_expenses'],
            'profit' => $subData['net_profit'],
            'nci_profit' => $method === 'full' ? ((float) $subData['net_profit'] * $nciPercent) / 100 : 0.0,
            'equity_method_share' => $method === 'equity' ? ((float) $subData['net_profit'] * $ownershipPercent) / 100 : 0.0,
        ];
    }
    
    $consolidatedProfit = $consolidatedIncome - $consolidatedExpenses;
    $consolidatedMargin = $consolidatedIncome > 0 ? (($consolidatedProfit / $consolidatedIncome) * 100) : 0;
    
    return [
        'total_income' => $consolidatedIncome,
        'total_expenses' => $consolidatedExpenses,
        'net_profit' => $consolidatedProfit,
        'profit_margin' => $consolidatedMargin,
        'nci_profit' => $nciProfit,
        'profit_attributable_to_parent' => $consolidatedProfit - $nciProfit,
        'equity_method_income' => $equityMethodIncome,
        'income_breakdown' => array_values($incomeBreakdown),
        'expense_breakdown' => array_values($expenseBreakdown),
        'entities' => $entities,
    ];
}

/**
 * One company's headline financials for a fiscal year: cash & bank,
 * mapped receivables/payables balances, income, expenses, net profit.
 * Used by the group dashboard and the consolidated tabular report.
 */
function company_financials_snapshot(int $companyId, int $fiscalYearId): array
{
    $snapshot = ['cash' => 0.0, 'receivables' => 0.0, 'payables' => 0.0, 'income' => 0.0, 'expenses' => 0.0, 'net' => 0.0];
    if ($companyId <= 0 || $fiscalYearId <= 0) {
        return $snapshot;
    }

    $stmt = db()->prepare('
        SELECT l.id, l.type, COALESCE(g.is_cash_or_bank, 0) AS is_cash_or_bank, COALESCE(g.legacy_code, g.code) AS group_code, g.name AS group_name,
               COALESCE(SUM(CASE WHEN ve.entry_type = \'debit\' THEN ve.amount ELSE 0 END), 0) AS debit_total,
               COALESCE(SUM(CASE WHEN ve.entry_type = \'credit\' THEN ve.amount ELSE 0 END), 0) AS credit_total
        FROM ledgers l
        LEFT JOIN ledger_groups g ON g.id = l.group_id
        INNER JOIN voucher_entries ve ON ve.ledger_id = l.id
        INNER JOIN vouchers v ON v.id = ve.voucher_id
            AND v.company_id = l.company_id
            AND v.fiscal_year_id = :fiscal_year_id
            AND v.status = \'posted\'
        WHERE l.company_id = :company_id
        GROUP BY l.id, l.type, g.is_cash_or_bank, g.code, g.legacy_code, g.name
    ');
    $stmt->execute(['company_id' => $companyId, 'fiscal_year_id' => $fiscalYearId]);

    // Receivables/payables are the Trade Receivables / Trade Payables GROUPS
    // (every party ledger inside them), with the mapped generic ledgers kept
    // for companies whose ledgers are not grouped yet.
    $receivableLedgerId = (int) (get_mapped_ledger($companyId, 'default_accounts_receivable')['id'] ?? 0);
    $payableLedgerId = (int) (get_mapped_ledger($companyId, 'default_accounts_payable')['id'] ?? 0);
    $receivableSum = 0.0;
    $payableSum = 0.0;

    foreach ($stmt->fetchAll() as $row) {
        $debit = (float) $row['debit_total'];
        $credit = (float) $row['credit_total'];
        $type = (string) $row['type'];
        $groupCode = (string) ($row['group_code'] ?? '');
        $groupName = (string) ($row['group_name'] ?? '');
        $natural = in_array($type, ['liability', 'equity', 'revenue'], true) ? $credit - $debit : $debit - $credit;

        if ((int) $row['is_cash_or_bank'] === 1) {
            $snapshot['cash'] += $debit - $credit;
        }
        if ($type === 'revenue') {
            $snapshot['income'] += $natural;
        } elseif ($type === 'expense') {
            $snapshot['expenses'] += $natural;
        }
        // Client-books companies carry the same groups under generated
        // numeric codes, so match by code OR name.
        if ($groupCode === 'RECEIVABLE' || $groupName === 'Trade Receivables' || ($groupCode === '' && (int) $row['id'] === $receivableLedgerId)) {
            $receivableSum += $natural;
        } elseif ($groupCode === 'PAYABLE' || $groupName === 'Trade Payables' || ($groupCode === '' && (int) $row['id'] === $payableLedgerId)) {
            $payableSum += $natural;
        }
    }

    $snapshot['receivables'] = max(0, $receivableSum);
    $snapshot['payables'] = max(0, $payableSum);
    $snapshot['net'] = $snapshot['income'] - $snapshot['expenses'];

    return $snapshot;
}

/**
 * Companies visible on the superadmin group dashboard and consolidated
 * report: the accounting firm itself plus Altiora and every company in
 * its group, each mapped to its fiscal year matching the reference FY.
 * Returns [['company' => row, 'fiscal_year_id' => int], ...].
 */
function group_dashboard_companies(int $referenceFiscalYearId): array
{
    $result = [];
    $seen = [];
    $candidates = [];

    $mbista = company_by_code('MBAACA');
    if ($mbista) {
        $candidates[] = $mbista;
    }
    $altiora = company_by_code('AGHPL');
    if ($altiora) {
        foreach (accounting_companies_for_group((int) $altiora['id']) as $groupCompany) {
            $candidates[] = $groupCompany;
        }
    }

    foreach ($candidates as $candidate) {
        $companyId = (int) ($candidate['id'] ?? 0);
        if ($companyId <= 0 || isset($seen[$companyId]) || (int) ($candidate['is_active'] ?? 1) !== 1) {
            continue;
        }
        $seen[$companyId] = true;
        $fiscalYearId = matching_fiscal_year_id_for_company($companyId, $referenceFiscalYearId);
        $result[] = ['company' => $candidate, 'fiscal_year_id' => $fiscalYearId];
    }

    return $result;
}

/**
 * Provision a dedicated accounting books space for a client: a flagged
 * companies row with seeded ledger groups, starter ledgers, AR/AP
 * mappings, and a fiscal year mirroring the serving company's.
 * Returns the books company id (existing or newly created).
 */
function provision_client_books(int $clientProfileId): int
{
    $profileStmt = db()->prepare('SELECT * FROM client_profiles WHERE id = :id LIMIT 1');
    $profileStmt->execute(['id' => $clientProfileId]);
    $profile = $profileStmt->fetch();
    if (!$profile) {
        return 0;
    }
    if ((int) ($profile['books_company_id'] ?? 0) > 0) {
        return (int) $profile['books_company_id'];
    }

    $code = 'CLB' . str_pad((string) $clientProfileId, 4, '0', STR_PAD_LEFT);
    db()->prepare('INSERT INTO companies (name, code, is_active, is_client_company) VALUES (:name, :code, 1, 1)')
        ->execute(['name' => (string) $profile['organization_name'], 'code' => $code]);
    $booksCompanyId = (int) db()->lastInsertId();
    if (column_exists('companies', 'inventory_accounting')) {
        db()->prepare("UPDATE companies SET inventory_accounting = 'periodic' WHERE id = ?")->execute([$booksCompanyId]);
    }

    // Fiscal year mirrors the serving company's default/active year.
    $servingCompanyId = (int) ($profile['company_id'] ?? 0);
    $fyRow = null;
    if ($servingCompanyId > 0) {
        $fyStmt = db()->prepare('SELECT label, start_date, end_date FROM fiscal_years WHERE company_id = :cid ORDER BY is_default DESC, is_active DESC, id DESC LIMIT 1');
        $fyStmt->execute(['cid' => $servingCompanyId]);
        $fyRow = $fyStmt->fetch();
    }
    db()->prepare('INSERT INTO fiscal_years (company_id, label, start_date, end_date, is_active, is_default) VALUES (:cid, :label, :sd, :ed, 1, 1)')
        ->execute([
            'cid' => $booksCompanyId,
            'label' => (string) ($fyRow['label'] ?? ('FY ' . date('Y'))),
            'sd' => (string) ($fyRow['start_date'] ?? date('Y-01-01')),
            'ed' => (string) ($fyRow['end_date'] ?? date('Y-12-31')),
        ]);

    // Seed the standard ledger group set (mirrors schema.sql seeds).
    $groupSeeds = [
        ['BANK', 'Bank', 'current_asset', 1], ['CASH_GRP', 'Cash in Hand', 'current_asset', 1],
        ['RECEIVABLE', 'Trade Receivables', 'current_asset', 0], ['PREPAID_GRP', 'Prepaid Expenses', 'current_asset', 0],
        ['INVEST_GRP', 'Investments', 'non_current_asset', 0], ['PAYABLE', 'Trade Payables', 'current_liability', 0],
        ['DUTIES_TAXES', 'Duties and Taxes', 'current_liability', 0], ['SHARE_CAPITAL_GRP', 'Share Capital', 'equity', 0],
        ['RESERVE_SURPLUS', 'Reserve & Surplus', 'equity', 0], ['DIRECT_INCOME_GRP', 'Sales / Service Income', 'direct_income', 0],
        ['INDIRECT_INCOME_GRP', 'Other Income', 'indirect_income', 0], ['ADMIN_EXP', 'Administrative Expenses', 'indirect_expense', 0],
        ['EMP_BENEFIT_EXP', 'Employee Benefit Expenses', 'indirect_expense', 0], ['SALES_MKT_EXP', 'Sales and Marketing Expenses', 'indirect_expense', 0],
        ['OTHER_NONOP_EXP', 'Other Non-operating Expenses', 'indirect_expense', 0], ['DIRECT_EXP_GRP', 'Direct Expenses', 'direct_expense', 0],
        ['TAX_EXP_GRP', 'Tax Expenses', 'indirect_expense', 0],
        ['PURCHASE_GRP', 'Purchase Accounts', 'purchases', 0],
        ['STOCK_GRP', 'Stock in Hand', 'current_asset', 0],
    ];
    $groupInsert = db()->prepare('INSERT INTO ledger_groups (company_id, code, name, master_key, is_cash_or_bank, is_system) VALUES (:cid, :code, :name, :mk, :cb, 1)');
    $groupIds = [];
    foreach ($groupSeeds as [$gCode, $gName, $gMaster, $gCashBank]) {
        $groupInsert->execute(['cid' => $booksCompanyId, 'code' => coa_next_group_code($booksCompanyId, $gMaster), 'name' => $gName, 'mk' => $gMaster, 'cb' => $gCashBank]);
        $groupIds[$gCode] = (int) db()->lastInsertId();
    }

    // Starter ledgers + default AR/AP mappings.
    $ledgerSeeds = [
        ['CASH', 'Cash and bank', 'asset', 'BANK'], ['AR', 'Accounts receivable', 'asset', 'RECEIVABLE'],
        ['AP', 'Accounts payable', 'liability', 'PAYABLE'], ['CAPITAL', 'Owner capital', 'equity', 'SHARE_CAPITAL_GRP'],
        ['SALES', 'Sales / service revenue', 'revenue', 'DIRECT_INCOME_GRP'], ['EXPENSES', 'General expenses', 'expense', 'ADMIN_EXP'],
        // The trading account, in three ledgers. Purchases collects what was
        // bought; Purchase Returns takes back what went out again; Stock in
        // Hand carries the opening figure through the year untouched and is
        // revalued to the closing figure once, at the year end.
        ['PURCHASES', 'Purchases', 'expense', 'PURCHASE_GRP'],
        ['PURCH_RET', 'Purchase returns', 'revenue', 'DIRECT_INCOME_GRP'],
        ['STOCK_HAND', 'Stock in hand', 'asset', 'STOCK_GRP'],
    ];
    $ledgerIds = [];
    foreach ($ledgerSeeds as [$lCode, $lName, $lType, $lGroup]) {
        $seedGroupId = $groupIds[$lGroup] ?? 0;
        $ledgerIds[$lCode] = coa_create_system_ledger($booksCompanyId, (int) $seedGroupId, $lCode, $lName, $lType, true);
    }
    if (table_exists('company_ledger_mappings')) {
        $mapInsert = db()->prepare('INSERT INTO company_ledger_mappings (company_id, map_key, ledger_id) VALUES (:cid, :k, :lid)');
        $mapInsert->execute(['cid' => $booksCompanyId, 'k' => 'default_accounts_receivable', 'lid' => $ledgerIds['AR']]);
        $mapInsert->execute(['cid' => $booksCompanyId, 'k' => 'default_accounts_payable', 'lid' => $ledgerIds['AP']]);
    }

    db()->prepare('UPDATE client_profiles SET books_company_id = :bid WHERE id = :id')
        ->execute(['bid' => $booksCompanyId, 'id' => $clientProfileId]);

    return $booksCompanyId;
}

/**
 * Access level of the current user for a client's accounting books:
 * 'direct' (post without client approval), 'approval' (edits need the
 * client's approval), or '' (no access).
 * Rules: Super Admins in the M.Bista portal reach every client
 * directly; admins reach clients served by their current portal
 * company directly; staff reach the clients assigned or granted to them,
 * directly too (their entries post without client approval).
 */
function client_books_access_level(array $clientProfile): string
{
    $user = current_user();
    if (!$user) {
        return '';
    }
    $role = (string) ($user['role'] ?? '');
    $portal = current_company() ?: (!empty($user['company_id']) ? company_by_id((int) $user['company_id']) : null);
    $portalCode = (string) ($portal['code'] ?? '');
    $servesFromPortal = (int) ($clientProfile['company_id'] ?? 0) === (int) ($portal['id'] ?? 0);
    $servingCompanyId = (int) ($clientProfile['company_id'] ?? 0);

    if ($role === 'admin') {
        // Super admins (M.Bista) reach every client's books directly.
        if (user_is_super_admin($user) || $portalCode === 'MBAACA') {
            return 'direct';
        }
        // Otherwise direct access only to clients SERVED BY a company this admin
        // controls (its own company tree + explicit memberships). The old rule
        // granted access to *any* client while inside *any* client-books portal,
        // which let one provider's admin hop into another provider's clients.
        if ($servesFromPortal) {
            return 'direct';
        }
        return ($servingCompanyId > 0 && user_can_access_company($servingCompanyId)) ? 'direct' : '';
    }
    if ($role === 'staff') {
        $assigned = (int) ($clientProfile['assigned_staff_user_id'] ?? 0) === (int) ($user['id'] ?? 0);
        // Admin-granted per-client accounting access (migration 049) opens the
        // same door as a direct client assignment.
        $granted = function_exists('staff_accounting_client_ids')
            && in_array((int) ($clientProfile['id'] ?? 0), staff_accounting_client_ids((int) ($user['id'] ?? 0)), true);
        // The Super Admin's assignment is the whole test: it no longer matters
        // which company the staff account was created under, and their entries
        // there post without waiting for the client (decided 2026-12-28).
        return ($assigned || $granted) ? 'direct' : '';
    }
    if ($role === 'customer') {
        // A client login works directly in its own books — owner or a portal
        // member added by the owner (voucher rights are enforced separately by
        // the portal member role in user_can()/user_can_do()).
        $ownProfile = client_profile_for_user((int) ($user['id'] ?? 0));
        return $ownProfile && (int) $ownProfile['id'] === (int) ($clientProfile['id'] ?? 0) ? 'direct' : '';
    }
    return '';
}

/** Client profiles visible in the current portal for the current user. */
function client_books_clients_for_scope(): array
{
    if (!table_exists('client_profiles')) {
        return [];
    }
    $user = current_user();
    $role = (string) ($user['role'] ?? '');
    $portal = current_company() ?: (!empty($user['company_id']) ? company_by_id((int) $user['company_id']) : null);
    $portalCode = (string) ($portal['code'] ?? '');
    $portalId = (int) ($portal['id'] ?? 0);

    $sql = 'SELECT cp.*, u.name AS user_name, u.email AS user_email, s.name AS staff_name, c.name AS serving_company
            FROM client_profiles cp
            LEFT JOIN users u ON u.id = cp.user_id
            LEFT JOIN users s ON s.id = cp.assigned_staff_user_id
            LEFT JOIN companies c ON c.id = cp.company_id
            WHERE cp.is_active = 1';
    $params = [];
    if ($role === 'admin') {
        if ($portalCode !== 'MBAACA') {
            $sql .= ' AND cp.company_id = :portal_id';
            $params['portal_id'] = $portalId;
        }
    } elseif ($role === 'staff') {
        $grantedClientIds = function_exists('staff_accounting_client_ids') ? staff_accounting_client_ids((int) ($user['id'] ?? 0)) : [];
        if ($grantedClientIds !== []) {
            $sql .= ' AND (cp.assigned_staff_user_id = :staff_id OR cp.id IN (' . implode(',', array_map('intval', $grantedClientIds)) . '))';
        } else {
            $sql .= ' AND cp.assigned_staff_user_id = :staff_id';
        }
        $params['staff_id'] = (int) ($user['id'] ?? 0);
        if ($portalCode !== 'MBAACA') {
            $sql .= ' AND cp.company_id = :portal_id';
            $params['portal_id'] = $portalId;
        }
    } else {
        return [];
    }
    $sql .= ' ORDER BY cp.organization_name ASC';
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll();
}

/**
 * Prepare chart data for financial dashboard
 */
function prepare_chart_data(int $companyId, int $fiscalYearId, array $subsidiaries, bool $isAltiora): array
{
    $finData = get_financial_summary($companyId, $fiscalYearId);
    
    return [
        'income' => (float) ($finData['total_income'] ?? 0),
        'expenses' => (float) ($finData['total_expenses'] ?? 0),
        'profit' => (float) ($finData['net_profit'] ?? 0),
    ];
}

/**
 * Get shareholding information between parent and subsidiary
 */
function get_company_shareholding(int $parentId, int $subsidiaryId): array
{
    if (table_exists('company_shareholdings')) {
        $stmt = db()->prepare('
            SELECT *
            FROM company_shareholdings
            WHERE investor_company_id = :parent_id
              AND investee_company_id = :subsidiary_id
            LIMIT 1
        ');
        $stmt->execute([
            'parent_id' => $parentId,
            'subsidiary_id' => $subsidiaryId,
        ]);
        $row = $stmt->fetch();
        if ($row) {
            return $row;
        }
    }

    $query = 'SELECT id FROM companies WHERE id = :subsidiary_id AND parent_company_id = :parent_id';
    $stmt = db()->prepare($query);
    $stmt->execute([
        ':subsidiary_id' => $subsidiaryId,
        ':parent_id' => $parentId,
    ]);
    
    if ($stmt->rowCount() > 0) {
        return [
            'ownership_percent' => 100,
            'relationship_type' => 'subsidiary',
            'consolidation_method' => 'full',
        ];
    }

    return [
        'ownership_percent' => 0,
        'relationship_type' => 'investment',
        'consolidation_method' => 'cost',
    ];
}

function company_shareholdings_for_parent(int $parentCompanyId): array
{
    if (!table_exists('company_shareholdings')) {
        return [];
    }

    $stmt = db()->prepare('
        SELECT sh.*, c.name AS investee_name, c.code AS investee_code
        FROM company_shareholdings sh
        INNER JOIN companies c ON c.id = sh.investee_company_id
        WHERE sh.investor_company_id = :company_id
        ORDER BY c.name ASC
    ');
    $stmt->execute(['company_id' => $parentCompanyId]);

    return $stmt->fetchAll() ?: [];
}

function accounting_companies_for_group(int $companyId): array
{
    $company = company_by_id($companyId);
    if (!$company) {
        return [];
    }

    $companies = [$company];
    foreach (child_companies_for_company($companyId, false) as $child) {
        $companies[] = $child;
    }

    if (table_exists('company_shareholdings')) {
        $stmt = db()->prepare('
            SELECT c.*
            FROM company_shareholdings sh
            INNER JOIN companies c ON c.id = sh.investee_company_id
            WHERE sh.investor_company_id = :company_id
            ORDER BY c.name ASC
        ');
        $stmt->execute(['company_id' => $companyId]);
        foreach ($stmt->fetchAll() as $investee) {
            $exists = false;
            foreach ($companies as $existing) {
                if ((int) $existing['id'] === (int) $investee['id']) {
                    $exists = true;
                    break;
                }
            }
            if (!$exists) {
                $companies[] = $investee;
            }
        }
    }

    return $companies;
}

/**
 * Get c$ledgerRows .= <<<HTML
        <tr>
            <td>{$ledger['code']}</td>
            <td>{$ledger['name']}</td>
            <td>{$ledger['type']}</td>
            <td style="text-align: right;">" . format_currency($debit) . "</td>
            <td style="text-align: right;">" . format_currency($credit) . "</td>
        </tr>
        HTML;
    }
    
    $printStyle = report_print_styles();
    $html = <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Ledger Report - {$company['name']}</title>
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; color: #333; padding: 20px; }
        .report { max-width: 1200px; margin: 0 auto; }
        .header { text-align: center; margin-bottom: 40px; border-bottom: 2px solid #2c3e50; padding-bottom: 20px; }
        .header h1 { color: #2c3e50; font-size: 28px; margin-bottom: 10px; }
        .header p { color: #7f8c8d; font-size: 14px; }
        table { width: 100%; border-collapse: collapse; margin: 20px 0; }
        table thead { background: #ecf0f1; }
        table th { padding: 12px; text-align: left; font-weight: 600; color: #2c3e50; font-size: 12px; text-transform: uppercase; }
        table td { padding: 10px 12px; border-bottom: 1px solid #ecf0f1; }
        table tbody tr:hover { background: #f9f9f9; }
        .total-row { background: #2c3e50; color: white; font-weight: bold; }
        .total-row td { padding: 12px; }
        .footer { text-align: center; color: #7f8c8d; font-size: 12px; margin-top: 40px; }
        @media print { body { padding: 0; } }
    </style>{$printStyle}
</head>
<body>
    <div class="report">
        <div class="header">
            <h1>General Ledger Report</h1>
            <p>{$company['name']} | Fiscal Year: {$fiscalYear['label']}</p>
            <p>Generated: " . date('Y-m-d H:i:s') . "</p>
        </div>

        <table>
            <thead>
                <tr>
                    <th>Code</th>
                    <th>Account Name</th>
                    <th>Type</th>
                    <th style="text-align: right;">Debit</th>
                    <th style="text-align: right;">Credit</th>
                </tr>
            </thead>
            <tbody>
                $ledgerRows
                <tr class="total-row">
                    <td colspan="3">Total</td>
                    <td style="text-align: right;">" . format_currency($totalDebit) . "</td>
                    <td style="text-align: right;">" . format_currency($totalCredit) . "</td>
                </tr>
            </tbody>
        </table>

        <div class="footer">
            <p>This report is for internal accounting purposes only.</p>
        </div>
    </div>
</body>
</html>
HTML;

    return $html;
}

/**
 * Export accounting ledger data to Excel/CSV format
 */
/** Shared FY balances for the ledger overview and exports. */
function ledger_report_balances(int $companyId, int $fiscalYearId): array
{
    $fy = fiscal_year_by_id($fiscalYearId);
    if (!$fy || (int) $fy['company_id'] !== $companyId) {
        return [];
    }
    require_once __DIR__ . '/reports_engine.php';
    $rows = rc_ledger_balances($companyId, (string) $fy['start_date'], (string) $fy['end_date'], '', 0, 0, [], (string) $fy['start_date']);
    foreach ($rows as &$row) {
        $row['debit_total'] = (float) $row['tx_dr'];
        $row['credit_total'] = (float) $row['tx_cr'];
    }
    unset($row);
    return $rows;
}

function ledger_closing_balance_text(float $balance): string
{
    $balance = round($balance, 2);
    return format_currency(abs($balance)) . ($balance > 0 ? ' Dr' : ($balance < 0 ? ' Cr' : ''));
}

function export_ledger_to_excel(int $companyId, int $fiscalYearId): array
{
    $company = company_by_id($companyId);
    $fiscalYear = fiscal_year_by_id($fiscalYearId);
    
    if (!$company || !$fiscalYear) {
        return [];
    }
    
    $ledgers = ledger_report_balances($companyId, $fiscalYearId);

    $rows = [
        ['General Ledger Report'],
        ['Company', $company['name']],
        ['Fiscal Year', $fiscalYear['label']],
        ['Generated', date('Y-m-d H:i:s')],
        [],
        ['Code', 'Account Name', 'Type', 'Debit (FY)', 'Credit (FY)', 'Closing Balance'],
    ];
    
    $totalDebit = 0;
    $totalCredit = 0;
    $totalClosing = 0.0;
    
    foreach ($ledgers as $ledger) {
        $debit = (float) ($ledger['debit_total'] ?? 0);
        $credit = (float) ($ledger['credit_total'] ?? 0);
        $totalDebit += $debit;
        $totalCredit += $credit;
        $totalClosing += (float) $ledger['closing_net'];
        
        $rows[] = [
            $ledger['code'],
            $ledger['name'],
            $ledger['type'],
            number_format($debit, 2),
            number_format($credit, 2),
            ledger_closing_balance_text((float) $ledger['closing_net']),
        ];
    }
    
    $rows[] = ['', '', 'TOTAL', number_format($totalDebit, 2), number_format($totalCredit, 2), ledger_closing_balance_text($totalClosing)];
    
    return [
        'filename' => 'Ledger-' . $company['code'] . '-' . date('YmdHis') . '.csv',
        'data' => $rows
    ];
}

/**
 * Export accounting ledger data as printable HTML.
 */
function export_ledger_html(int $companyId, int $fiscalYearId): string
{
    $company = company_by_id($companyId);
    $fiscalYear = fiscal_year_by_id($fiscalYearId);

    if (!$company || !$fiscalYear) {
        return '<!doctype html><html><body><p>Missing company or fiscal year context.</p></body></html>';
    }

    $ledgers = ledger_report_balances($companyId, $fiscalYearId);

    $totalDebit = 0.0;
    $totalCredit = 0.0;
    $totalClosing = 0.0;
    $rows = '';

    foreach ($ledgers as $ledger) {
        $debit = (float) ($ledger['debit_total'] ?? 0);
        $credit = (float) ($ledger['credit_total'] ?? 0);
        $totalDebit += $debit;
        $totalCredit += $credit;
        $totalClosing += (float) $ledger['closing_net'];

        $rows .= '<tr>'
            . '<td>' . e((string) $ledger['code']) . '</td>'
            . '<td>' . e((string) $ledger['name']) . '</td>'
            . '<td>' . e(ucfirst((string) $ledger['type'])) . '</td>'
            . '<td class="amount">' . e(format_currency($debit)) . '</td>'
            . '<td class="amount">' . e(format_currency($credit)) . '</td>'
            . '<td class="amount">' . e(ledger_closing_balance_text((float) $ledger['closing_net'])) . '</td>'
            . '</tr>';
    }

    if ($rows === '') {
        $rows = '<tr><td colspan="6" class="empty">No ledger rows found.</td></tr>';
    }

    $companyName = e((string) $company['name']);
    $companyCode = e((string) ($company['code'] ?? ''));
    $fiscalYearLabel = e((string) $fiscalYear['label']);
    $generatedAt = e(date('Y-m-d H:i:s'));
    $totalDebitText = e(format_currency($totalDebit));
    $totalCreditText = e(format_currency($totalCredit));
    $totalClosingText = e(ledger_closing_balance_text($totalClosing));

    $printStyle = report_print_styles();
    return <<<HTML
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>General Ledger - {$companyCode}</title>
    <style>
        body { font-family: Arial, sans-serif; color: #1f2933; margin: 0; padding: 32px; background: #f5f7fa; }
        .report { max-width: 1080px; margin: 0 auto; background: #fff; padding: 32px; border: 1px solid #d9e2ec; }
        h1 { margin: 0 0 8px; font-size: 26px; }
        .meta { margin: 0 0 24px; color: #52606d; line-height: 1.6; }
        table { width: 100%; border-collapse: collapse; }
        th, td { border: 1px solid #d9e2ec; padding: 10px 12px; font-size: 13px; }
        th { background: #eef2f7; text-align: left; }
        .amount { text-align: right; white-space: nowrap; }
        .total-row td { font-weight: 700; background: #f8fafc; }
        .empty { text-align: center; color: #6b7280; }
        .actions { margin-bottom: 18px; text-align: right; }
        button { border: 0; background: #0f3d5e; color: #fff; padding: 9px 14px; border-radius: 4px; cursor: pointer; }
        @media print {
            body { background: #fff; padding: 0; }
            .report { border: 0; max-width: none; padding: 0; }
            .actions { display: none; }
        }
    </style>{$printStyle}
</head>
<body>
    <div class="report">
        <div class="actions"><button type="button" onclick="window.print()">Print / Save PDF</button></div>
        <h1>General Ledger Report</h1>
        <p class="meta">
            Company: {$companyName} ({$companyCode})<br>
            Fiscal year: {$fiscalYearLabel}<br>
            Generated: {$generatedAt}
        </p>
        <table>
            <thead>
                <tr>
                    <th>Code</th>
                    <th>Account</th>
                    <th>Type</th>
                    <th class="amount">Debit (FY)</th>
                    <th class="amount">Credit (FY)</th>
                    <th class="amount">Closing Balance</th>
                </tr>
            </thead>
            <tbody>
                {$rows}
                <tr class="total-row">
                    <td colspan="3">Total</td>
                    <td class="amount">{$totalDebitText}</td>
                    <td class="amount">{$totalCreditText}</td>
                    <td class="amount">{$totalClosingText}</td>
                </tr>
            </tbody>
        </table>
    </div>
</body>
</html>
HTML;
}

/**
 * Helper function to get status badge class
 */
function get_status_badge_class(string $status): string
{
    return match($status) {
        'draft' => 'warning',
        'issued' => 'primary',
        'paid' => 'success',
        'cancelled' => 'danger',
        default => 'secondary'
    };
}

function compliance_effective_status(array $deadline): string
{
    $status = (string) ($deadline['status'] ?? 'not_started');
    $terminal = ['filed', 'completed', 'not_applicable', 'overdue'];

    if (in_array($status, $terminal, true)) {
        return $status;
    }

    $dueDate = (string) ($deadline['statutory_due_date'] ?? '');
    if ($dueDate === '') {
        return $status;
    }

    $today = new DateTimeImmutable('today');
    $due = DateTimeImmutable::createFromFormat('Y-m-d', $dueDate) ?: $today;

    if ($due < $today) {
        return 'overdue';
    }

    if ($due <= $today->modify('+14 days')) {
        return 'upcoming';
    }

    return $status;
}

function attendance_is_late(?string $checkInTime): bool
{
    if ($checkInTime === null || $checkInTime === '') {
        return false;
    }

    $workStart = (string) setting('work_start_time', '10:00');
    $checkIn = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $checkInTime) ?: DateTimeImmutable::createFromFormat('H:i:s', substr($checkInTime, -8));
    if (!$checkIn) {
        return false;
    }

    $threshold = DateTimeImmutable::createFromFormat('H:i', $workStart);
    if (!$threshold) {
        return false;
    }

    return $checkIn->format('H:i') > $threshold->format('H:i');
}

function attendance_is_early_departure(?string $checkOutTime): bool
{
    if ($checkOutTime === null || $checkOutTime === '') {
        return false;
    }

    $workEnd = (string) setting('work_end_time', '18:00');
    $checkOut = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $checkOutTime) ?: DateTimeImmutable::createFromFormat('H:i:s', substr($checkOutTime, -8));
    if (!$checkOut) {
        return false;
    }

    $threshold = DateTimeImmutable::createFromFormat('H:i', $workEnd);
    if (!$threshold) {
        return false;
    }

    return $checkOut->format('H:i') < $threshold->format('H:i');
}

function attendance_hours_worked(?string $checkInTime, ?string $checkOutTime): float
{
    if ($checkInTime === null || $checkOutTime === '' || $checkOutTime === null) {
        return 0.0;
    }

    $checkIn = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $checkInTime);
    $checkOut = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $checkOutTime);
    if (!$checkIn || !$checkOut || $checkOut < $checkIn) {
        return 0.0;
    }

    return round(($checkOut->getTimestamp() - $checkIn->getTimestamp()) / 3600, 2);
}

function leave_balance_remaining(int $staffUserId, int $leaveTypeId, int $defaultDaysPerYear): int
{
    $stmt = db()->prepare("SELECT COALESCE(SUM(total_days), 0) FROM leave_requests
        WHERE staff_user_id = :staff_user_id AND leave_type_id = :leave_type_id AND status = 'approved'
          AND YEAR(start_date) = YEAR(CURDATE())");
    $stmt->execute(['staff_user_id' => $staffUserId, 'leave_type_id' => $leaveTypeId]);
    $usedDays = (int) $stmt->fetchColumn();

    return max(0, $defaultDaysPerYear - $usedDays);
}

function handle_document_upload(array $file, int $companyId, int $clientId): array
{
    $errorCode = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($errorCode === UPLOAD_ERR_NO_FILE) {
        return ['ok' => false, 'error' => 'Choose a file to upload.'];
    }
    if ($errorCode !== UPLOAD_ERR_OK) {
        return ['ok' => false, 'error' => 'File upload failed.'];
    }

    $tmpPath = (string) ($file['tmp_name'] ?? '');
    $size = (int) ($file['size'] ?? 0);
    $maxSize = 10 * 1024 * 1024;

    if ($size <= 0 || $size > $maxSize || !is_uploaded_file($tmpPath)) {
        return ['ok' => false, 'error' => 'File must be a valid upload under 10 MB.'];
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = (string) $finfo->file($tmpPath);
    $extensions = [
        'application/pdf' => 'pdf',
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'application/msword' => 'doc',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
        'application/vnd.ms-excel' => 'xls',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
        'text/plain' => 'txt',
        'application/zip' => 'zip',
    ];

    if (!isset($extensions[$mime])) {
        return ['ok' => false, 'error' => 'Unsupported file type. Allowed: PDF, JPG, PNG, WEBP, DOC, DOCX, XLS, XLSX, TXT, ZIP.'];
    }

    $uploadDir = __DIR__ . '/../public_html/uploads/documents/' . $companyId . '/' . $clientId;
    if (!is_dir($uploadDir) && !mkdir($uploadDir, 0775, true) && !is_dir($uploadDir)) {
        return ['ok' => false, 'error' => 'Could not create upload directory.'];
    }

    $storedFileName = date('YmdHis') . '_' . bin2hex(random_bytes(8)) . '.' . $extensions[$mime];
    $targetPath = $uploadDir . '/' . $storedFileName;

    if (!move_uploaded_file($tmpPath, $targetPath)) {
        return ['ok' => false, 'error' => 'Could not save uploaded file.'];
    }

    $originalName = (string) ($file['name'] ?? $storedFileName);

    return [
        'ok' => true,
        'original_file_name' => $originalName,
        'stored_file_name' => $storedFileName,
        'file_path' => 'uploads/documents/' . $companyId . '/' . $clientId . '/' . $storedFileName,
        'file_type' => $mime,
        'file_size' => $size,
    ];
}

function handle_message_attachment_upload(array $file, string $subDir): array
{
    $errorCode = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($errorCode === UPLOAD_ERR_NO_FILE) {
        return ['ok' => true, 'file_path' => null, 'original_file_name' => null];
    }
    if ($errorCode !== UPLOAD_ERR_OK) {
        return ['ok' => false, 'error' => 'File upload failed.'];
    }

    $tmpPath = (string) ($file['tmp_name'] ?? '');
    $size = (int) ($file['size'] ?? 0);
    $maxSize = 10 * 1024 * 1024;

    if ($size <= 0 || $size > $maxSize || !is_uploaded_file($tmpPath)) {
        return ['ok' => false, 'error' => 'File must be a valid upload under 10 MB.'];
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = (string) $finfo->file($tmpPath);
    $extensions = [
        'application/pdf' => 'pdf',
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'application/msword' => 'doc',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
        'application/vnd.ms-excel' => 'xls',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
        'text/plain' => 'txt',
        'application/zip' => 'zip',
    ];

    if (!isset($extensions[$mime])) {
        return ['ok' => false, 'error' => 'Unsupported file type. Allowed: PDF, JPG, PNG, WEBP, DOC, DOCX, XLS, XLSX, TXT, ZIP.'];
    }

    $safeSubDir = preg_replace('/[^a-zA-Z0-9_\/-]/', '_', $subDir) ?: 'misc';
    $uploadDir = __DIR__ . '/../public_html/uploads/messages/' . $safeSubDir;
    if (!is_dir($uploadDir) && !mkdir($uploadDir, 0775, true) && !is_dir($uploadDir)) {
        return ['ok' => false, 'error' => 'Could not create upload directory.'];
    }

    $storedFileName = date('YmdHis') . '_' . bin2hex(random_bytes(8)) . '.' . $extensions[$mime];
    $targetPath = $uploadDir . '/' . $storedFileName;

    if (!move_uploaded_file($tmpPath, $targetPath)) {
        return ['ok' => false, 'error' => 'Could not save uploaded file.'];
    }

    return [
        'ok' => true,
        'file_path' => 'uploads/messages/' . $safeSubDir . '/' . $storedFileName,
        'original_file_name' => (string) ($file['name'] ?? $storedFileName),
    ];
}

function create_message_thread(int $companyId, ?int $clientId, string $subject, int $createdBy, string $firstMessageBody, array $uploadResult = [], array $explicitParticipantIds = []): int
{
    db()->beginTransaction();
    try {
        $stmt = db()->prepare('INSERT INTO message_threads (company_id, client_id, subject, created_by) VALUES (:company_id, :client_id, :subject, :created_by)');
        $stmt->execute([
            'company_id' => $companyId,
            'client_id' => $clientId,
            'subject' => $subject,
            'created_by' => $createdBy,
        ]);
        $threadId = (int) db()->lastInsertId();

        $participantIds = [$createdBy];

        if ($clientId !== null) {
            $clientStmt = db()->prepare('SELECT user_id, assigned_staff_user_id FROM client_profiles WHERE id = :id LIMIT 1');
            $clientStmt->execute(['id' => $clientId]);
            $clientProfile = $clientStmt->fetch();
            if ($clientProfile) {
                $participantIds[] = (int) $clientProfile['user_id'];
                if (!empty($clientProfile['assigned_staff_user_id'])) {
                    $participantIds[] = (int) $clientProfile['assigned_staff_user_id'];
                }
            }
            $adminStmt = db()->prepare("SELECT id FROM users WHERE role = 'admin' AND company_id = :company_id");
            $adminStmt->execute(['company_id' => $companyId]);
            foreach ($adminStmt->fetchAll() as $admin) {
                $participantIds[] = (int) $admin['id'];
            }
        } else {
            $participantIds = array_merge($participantIds, $explicitParticipantIds);
        }

        $participantIds = array_unique(array_filter($participantIds, static fn ($id): bool => (int) $id > 0));

        $participantStmt = db()->prepare('INSERT IGNORE INTO message_thread_participants (thread_id, user_id) VALUES (:thread_id, :user_id)');
        foreach ($participantIds as $participantId) {
            $participantStmt->execute(['thread_id' => $threadId, 'user_id' => $participantId]);
        }

        $messageStmt = db()->prepare('INSERT INTO messages (thread_id, sender_id, body, attachment_path, attachment_name) VALUES (:thread_id, :sender_id, :body, :attachment_path, :attachment_name)');
        $messageStmt->execute([
            'thread_id' => $threadId,
            'sender_id' => $createdBy,
            'body' => $firstMessageBody,
            'attachment_path' => $uploadResult['file_path'] ?? null,
            'attachment_name' => $uploadResult['original_file_name'] ?? null,
        ]);

        $readStmt = db()->prepare('UPDATE message_thread_participants SET last_read_at = NOW() WHERE thread_id = :thread_id AND user_id = :user_id');
        $readStmt->execute(['thread_id' => $threadId, 'user_id' => $createdBy]);

        db()->commit();
    } catch (Throwable $exception) {
        if (db()->inTransaction()) {
            db()->rollBack();
        }
        throw $exception;
    }
    notify_message_by_email($threadId, $createdBy);

    return $threadId;
}

/**
 * Tell everyone else in a chat, at their login email, that a message arrived.
 * Call it right after the message is saved: a mail problem is logged and never
 * loses the message. The emails go out before the page answers. Sending them
 * after litespeed_finish_request() lost them on the live server without an
 * error; LiteSpeed can end the process once the page is delivered.
 */
function notify_message_by_email(int $threadId, int $senderId): void
{
    ignore_user_abort(true);
    try {
        $stmt = db()->prepare('SELECT MAX(id) FROM messages WHERE thread_id = ? AND sender_id = ?');
        $stmt->execute([$threadId, $senderId]);
        $messageId = (int) $stmt->fetchColumn();
        if ($messageId > 0) {
            message_send_emails($messageId);
        }
    } catch (Throwable $exception) {
        error_log('message email, chat ' . $threadId . ': ' . $exception->getMessage());
    }
}

/**
 * Email one message to the other people in its chat. Every message is emailed.
 *
 * @return int how many emails were handed to the mail transport
 */
function message_send_emails(int $messageId): int
{
    $stmt = db()->prepare('SELECT m.id, m.thread_id, m.sender_id, m.body, m.attachment_name, m.created_at,
            t.company_id, t.client_id, t.subject, u.name AS sender_name, u.role AS sender_role,
            cp.organization_name, c.name AS firm_name
        FROM messages m
        INNER JOIN message_threads t ON t.id = m.thread_id
        INNER JOIN users u ON u.id = m.sender_id
        LEFT JOIN client_profiles cp ON cp.id = t.client_id
        LEFT JOIN companies c ON c.id = t.company_id
        WHERE m.id = ?');
    $stmt->execute([$messageId]);
    $message = $stmt->fetch();
    if (!$message) {
        return 0;
    }
    $peopleStmt = db()->prepare("SELECT u.id, u.name, u.email, u.role, u.password_hash
        FROM message_thread_participants p INNER JOIN users u ON u.id = p.user_id
        WHERE p.thread_id = :t AND u.id <> :s AND u.status = 'active'");
    $peopleStmt->execute(['t' => (int) $message['thread_id'], 's' => (int) $message['sender_id']]);
    $people = $peopleStmt->fetchAll();
    if ($people === []) {
        return 0;
    }
    if (!function_exists('send_app_email')) {
        require_once __DIR__ . '/mailer.php';
    }

    $sender = trim((string) preg_replace('/\s+/', ' ', (string) $message['sender_name']));
    if ($message['sender_role'] === 'customer' && !empty($message['organization_name'])) {
        $sender .= ' (' . $message['organization_name'] . ')';
    }
    $topic = (string) $message['subject'] === 'Direct message' ? '' : (string) $message['subject'];
    $text = trim((string) $message['body']);
    $text = mb_strlen($text) > 500 ? mb_substr($text, 0, 500) . '…' : $text;

    $previousScope = $GLOBALS['mail_settings_company_id'] ?? null;
    // Always the firm's own mail account, whoever is signed in.
    $GLOBALS['mail_settings_company_id'] = (int) $message['company_id'];
    // The sender is waiting for the page, so do not wait long for a dead server.
    $GLOBALS['mail_timeout'] = 8;
    $sent = 0;
    try {
        foreach ($people as $person) {
            $isClient = $person['role'] === 'customer';
            $from = $isClient && !empty($message['firm_name']) ? $sender . ', ' . $message['firm_name'] : $sender;
            $path = $isClient ? 'dashboard.php?view=messages&thread_id=' : 'admin/messages.php?thread_id=';
            $path .= (int) $message['thread_id'];
            $link = WORK_URL !== '' ? site_url('work', $path) : mail_public_url($path);
            // The reply page is served by the work portal only.
            $replyLink = WORK_URL !== ''
                ? site_url('work', 'message-reply.php?t=' . message_reply_token($messageId, (int) $person['id'], (string) $person['password_hash']))
                : '';
            $html = '<p>Hello ' . e((string) $person['name']) . ',</p>'
                . '<p><strong>' . e($from) . '</strong> sent you a message' . ($topic !== '' ? ' about <strong>' . e($topic) . '</strong>' : '') . ':</p>'
                . '<div style="background:#f2f6f9;border-left:4px solid #1676A3;border-radius:6px;padding:12px 16px;margin:14px 0;">' . nl2br(e($text)) . '</div>'
                . (!empty($message['attachment_name']) ? '<p>File attached: ' . e((string) $message['attachment_name']) . '</p>' : '')
                . '<p style="margin:22px 0 12px">'
                . ($replyLink !== '' ? '<a href="' . e($replyLink) . '" style="background:#1676A3;border:2px solid #1676A3;color:#ffffff;text-decoration:none;padding:10px 28px;border-radius:999px;font-weight:bold;display:inline-block;margin:0 10px 10px 0">Reply</a>' : '')
                . '<a href="' . e($link) . '" style="background:#ffffff;border:2px solid #1676A3;color:#1676A3;text-decoration:none;padding:10px 24px;border-radius:999px;font-weight:bold;display:inline-block;margin:0 0 10px 0">Open chat</a></p>'
                . '<p style="font-size:12px;color:#66748c">' . ($replyLink !== ''
                    ? 'The Reply button sends your answer to the chat without signing in. It works for ' . MESSAGE_REPLY_DAYS . ' days and answers in your name, so please do not forward this email.'
                    : 'Please reply in the portal.')
                . ' Answers sent with your email program\'s own Reply are not added to the chat.</p>';
            $result = send_app_email((string) $person['email'], 'New message from ' . $sender, branded_email_html('New message', $html, 'This is an automated message from the {brand} portal.'));
            if (!empty($result['ok'])) {
                $sent++;
            } else {
                error_log('message email ' . $messageId . ' to user ' . (int) $person['id'] . ': ' . (string) ($result['error'] ?? 'not sent'));
                if (str_starts_with((string) ($result['error'] ?? ''), 'SMTP connect failed')) {
                    break;
                }
            }
        }
    } finally {
        unset($GLOBALS['mail_timeout']);
        if ($previousScope === null) {
            unset($GLOBALS['mail_settings_company_id']);
        } else {
            $GLOBALS['mail_settings_company_id'] = $previousScope;
        }
    }
    return $sent;
}

/** How long the Reply button in a message email works. */
const MESSAGE_REPLY_DAYS = 7;
const MESSAGE_REPLY_MAX_LENGTH = 5000;

/** The key that signs reply links: made once, kept with the settings. */
function message_reply_secret(): string
{
    $read = static fn (): string => (string) db()->query("SELECT setting_value FROM settings
        WHERE company_id = 0 AND setting_key = 'message_reply_secret'")->fetchColumn();
    $secret = $read();
    if ($secret === '') {
        db()->prepare("INSERT IGNORE INTO settings (company_id, setting_key, setting_value) VALUES (0, 'message_reply_secret', ?)")
            ->execute([bin2hex(random_bytes(32))]);
        $secret = $read();
    }
    if (strlen($secret) < 64) {
        throw new RuntimeException('The key for reply links is missing.');
    }

    return $secret;
}

/**
 * The code in an email's Reply button: this person may answer this message,
 * until this date. Nothing is stored. The password hash is part of the
 * signature, so changing the password ends every link sent before it.
 */
function message_reply_token(int $messageId, int $userId, string $passwordHash, ?int $expires = null): string
{
    $expires ??= time() + MESSAGE_REPLY_DAYS * 86400;
    $signed = $messageId . '.' . $userId . '.' . $expires;

    return $signed . '.' . hash_hmac('sha256', 'message-reply|' . $signed . '|' . $passwordHash, message_reply_secret());
}

/**
 * Who may answer what with this code, or null when it is wrong, too old, or
 * the person has since left the chat or lost their account.
 */
function message_reply_context(string $token): ?array
{
    if (!preg_match('/^([1-9]\d{0,9})\.([1-9]\d{0,9})\.(\d{10})\.[0-9a-f]{64}$/', $token, $part) || (int) $part[3] < time()) {
        return null;
    }
    $stmt = db()->prepare("SELECT m.id AS message_id, m.thread_id, m.body, m.attachment_name, m.created_at,
            t.subject, t.client_id, s.name AS sender_name, u.id AS user_id, u.name AS user_name, u.role AS user_role, u.password_hash,
            (SELECT COUNT(*) FROM message_thread_participants x WHERE x.thread_id = t.id) AS people
        FROM messages m
        INNER JOIN message_threads t ON t.id = m.thread_id
        INNER JOIN users s ON s.id = m.sender_id
        INNER JOIN users u ON u.id = :u AND u.status = 'active'
        INNER JOIN message_thread_participants p ON p.thread_id = t.id AND p.user_id = u.id
        WHERE m.id = :m AND m.sender_id <> u.id
          AND (u.role <> 'customer' OR EXISTS (SELECT 1 FROM client_profiles cp WHERE cp.user_id = u.id AND cp.is_active = 1))");
    $stmt->execute(['u' => (int) $part[2], 'm' => (int) $part[1]]);
    $context = $stmt->fetch();
    if (!$context || !hash_equals(message_reply_token((int) $part[1], (int) $part[2], (string) $context['password_hash'], (int) $part[3]), $token)) {
        return null;
    }
    unset($context['password_hash']);

    return $context;
}

/** Add an answer given through an email's Reply button. Returns an error, or null. */
function message_reply_send(array $context, string $body): ?string
{
    $body = trim($body);
    if ($body === '') {
        return 'Please type your reply first.';
    }
    if (mb_strlen($body) > MESSAGE_REPLY_MAX_LENGTH) {
        return 'Please keep your reply under ' . number_format(MESSAGE_REPLY_MAX_LENGTH) . ' characters.';
    }
    $threadId = (int) $context['thread_id'];
    $userId = (int) $context['user_id'];
    $recent = db()->prepare('SELECT COUNT(*) FROM messages WHERE sender_id = ? AND created_at > DATE_SUB(NOW(), INTERVAL 10 MINUTE)');
    $recent->execute([$userId]);
    if ((int) $recent->fetchColumn() >= 20) {
        return 'Too many messages in a short time. Please wait 10 minutes, or reply in the portal.';
    }
    db()->prepare('INSERT INTO messages (thread_id, sender_id, body) VALUES (?, ?, ?)')->execute([$threadId, $userId, $body]);
    db()->prepare('UPDATE message_threads SET updated_at = NOW(), is_archived = 0 WHERE id = ?')->execute([$threadId]);
    // Read up to the message they answered. Anything newer stays unread.
    db()->prepare('UPDATE message_thread_participants SET last_read_at = GREATEST(COALESCE(last_read_at, ?), ?) WHERE thread_id = ? AND user_id = ?')
        ->execute([$context['created_at'], $context['created_at'], $threadId, $userId]);
    log_activity('message_thread', $threadId, 'replied', 'Message sent with the Reply button in an email.', $userId);
    notify_message_by_email($threadId, $userId);

    return null;
}

function unread_message_thread_count(int $userId): int
{
    if (!table_exists('message_thread_participants') || !table_exists('messages')) {
        return 0;
    }

    $stmt = db()->prepare('SELECT COUNT(DISTINCT mtp.thread_id)
        FROM message_thread_participants mtp
        INNER JOIN messages m ON m.thread_id = mtp.thread_id
        WHERE mtp.user_id = :user_id
          AND m.sender_id <> :user_id2
          AND (mtp.last_read_at IS NULL OR m.created_at > mtp.last_read_at)');
    $stmt->execute(['user_id' => $userId, 'user_id2' => $userId]);

    return (int) $stmt->fetchColumn();
}

function next_ticket_number(int $companyId): string
{
    return 'TKT-' . date('Ymd') . '-' . str_pad((string) $companyId, 3, '0', STR_PAD_LEFT) . '-' . strtoupper(bin2hex(random_bytes(3)));
}

function ticket_request_type_labels(): array
{
    return [
        'none' => 'General support',
        'invoice_request' => 'Invoice request',
        'discount_request' => 'Discount request',
        'credit_period_request' => 'Credit period request',
        'advance_payment_request' => 'Advance payment request',
        'partial_payment_request' => 'Partial payment request',
    ];
}

function next_receipt_number(int $companyId): string
{
    return 'RCP-' . date('Ymd') . '-' . str_pad((string) $companyId, 3, '0', STR_PAD_LEFT) . '-' . strtoupper(bin2hex(random_bytes(3)));
}

function get_payment_receipt_by_request(int $paymentRequestId, int $companyId): ?array
{
    if (!table_exists('invoice_payment_receipts')) {
        return null;
    }

    $stmt = db()->prepare('SELECT r.*, i.invoice_no, i.issued_on, c.name AS company_name, cp.organization_name AS client_name
        FROM invoice_payment_receipts r
        INNER JOIN task_invoices i ON i.id = r.invoice_id
        LEFT JOIN companies c ON c.id = r.company_id
        LEFT JOIN client_profiles cp ON cp.id = r.client_id
        WHERE r.payment_request_id = :payment_request_id
          AND r.company_id = :company_id
        LIMIT 1');
    $stmt->execute([
        'payment_request_id' => $paymentRequestId,
        'company_id' => $companyId,
    ]);

    $row = $stmt->fetch();
    return $row ?: null;
}

function export_payment_receipt_html(array $receipt): string
{
    $companyName = $receipt['company_name'] ?? app_name();
    $receiptNo = $receipt['receipt_no'] ?? 'N/A';
    $invoiceNo = $receipt['invoice_no'] ?? 'N/A';
    $clientName = $receipt['client_name'] ?? 'Client';
    $amount = format_currency((float) ($receipt['amount_received'] ?? 0));
    $paymentMethod = $receipt['payment_method'] ?? 'N/A';
    $paymentReference = $receipt['payment_reference'] ?? 'N/A';
    $receivedOn = $receipt['received_on'] ?? date('Y-m-d');
    $notes = trim((string) ($receipt['notes'] ?? ''));

    $notesHtml = $notes !== '' ? '<p><strong>Notes:</strong> ' . nl2br(e($notes)) . '</p>' : '';

    return '<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Payment Receipt ' . e($receiptNo) . '</title>
    <style>
        body { font-family: "Segoe UI", Arial, sans-serif; color: #111827; margin: 0; background: #f3f4f6; }
        .sheet { max-width: 760px; margin: 24px auto; background: #fff; border: 1px solid #e5e7eb; padding: 24px; }
        .head { display: flex; justify-content: space-between; border-bottom: 2px solid #1f2937; padding-bottom: 10px; margin-bottom: 14px; }
        h1 { margin: 0; font-size: 22px; }
        .meta p { margin: 5px 0; font-size: 14px; }
        .amount { font-size: 28px; font-weight: 700; color: #0f766e; margin: 10px 0; }
        .legal { margin-top: 16px; font-size: 12px; color: #4b5563; background: #f9fafb; border: 1px solid #e5e7eb; padding: 10px; }
        @media print { body { background: #fff; } .sheet { margin: 0; border: 0; } }
    </style>' . report_print_styles() . '
</head>
<body>
    <div class="sheet">
        <div class="head">
            <div>
                <h1>Payment Receipt</h1>
                <p><strong>' . e($companyName) . '</strong></p>
            </div>
            <div style="text-align:right;">
                <p><strong>Receipt No:</strong> ' . e($receiptNo) . '</p>
                <p><strong>Date:</strong> ' . e($receivedOn) . '</p>
            </div>
        </div>

        <div class="meta">
            <p><strong>Received From:</strong> ' . e($clientName) . '</p>
            <p><strong>Invoice:</strong> ' . e($invoiceNo) . '</p>
            <p><strong>Payment Method:</strong> ' . e($paymentMethod) . '</p>
            <p><strong>Reference:</strong> ' . e($paymentReference) . '</p>
        </div>

        <div class="amount">' . e($amount) . '</div>

        ' . $notesHtml . '

        <div class="legal">
            This receipt confirms payment acknowledgment for accounting and audit records.
            Maintain this receipt for taxation and compliance documentation.
        </div>
    </div>
</body>
</html>';
}

function staff_profile(int $userId): ?array
{
    if (!table_exists('staff_profiles')) {
        return null;
    }

    $stmt = db()->prepare('SELECT * FROM staff_profiles WHERE user_id = :user_id LIMIT 1');
    $stmt->execute(['user_id' => $userId]);

    return $stmt->fetch() ?: null;
}

/**
 * Public-safe team listing. Selects ONLY fields approved for public display —
 * never email, phone, documents, or any authentication/identity data.
 */
function public_team_members(?string $category = null, ?int $limit = null): array
{
    if (!table_exists('staff_profiles')) {
        return [];
    }

    $sql = "SELECT u.name, sp.job_title, sp.department, sp.education, sp.qualifications,
                sp.expertise, sp.bio, sp.photo_path, sp.team_category, c.name AS company_name
        FROM staff_profiles sp
        INNER JOIN users u ON u.id = sp.user_id
        LEFT JOIN companies c ON c.id = u.company_id
        WHERE sp.show_on_public_team = 1
          AND sp.employment_status = 'active'
          AND u.status = 'active'";
    $params = [];

    if ($category !== null && in_array($category, ['leadership', 'management', 'professional'], true)) {
        $sql .= ' AND sp.team_category = :category';
        $params['category'] = $category;
    }

    $sql .= " ORDER BY FIELD(sp.team_category, 'leadership', 'management', 'professional'), sp.display_order ASC, u.name ASC";
    if ($limit !== null && $limit > 0) {
        $sql .= ' LIMIT ' . (int) $limit;
    }

    $stmt = db()->prepare($sql);
    $stmt->execute($params);

    return $stmt->fetchAll() ?: [];
}

function team_member_initials(string $name): string
{
    $parts = preg_split('/\s+/', trim($name)) ?: [];
    $initials = '';
    foreach ($parts as $part) {
        if ($part !== '' && strlen($initials) < 2) {
            $initials .= strtoupper(substr($part, 0, 1));
        }
    }

    return $initials !== '' ? $initials : '?';
}

/** Categories of the public Insights section (key = subpage slug). */
function insight_categories(): array
{
    return [
        'articles' => 'Articles',
        'tax-updates' => 'Tax Updates',
        'audit-insights' => 'Audit Insights',
        'accounting-updates' => 'Accounting Updates',
        'business-advisory' => 'Business Advisory',
        'publications' => 'Publications',
        'news-events' => 'News and Events',
        'downloads' => 'Downloads',
    ];
}

/** Published insight posts, newest first; all categories when null. */
function insight_posts_published(?string $category = null, ?int $limit = null): array
{
    if (!table_exists('insight_posts')) {
        return [];
    }
    $sql = "SELECT p.*, u.name AS author_name FROM insight_posts p
        LEFT JOIN users u ON u.id = p.created_by
        WHERE p.status = 'published'";
    $params = [];
    if ($category !== null && isset(insight_categories()[$category])) {
        $sql .= ' AND p.category = :category';
        $params['category'] = $category;
    }
    $sql .= ' ORDER BY p.published_at DESC, p.id DESC';
    if ($limit !== null && $limit > 0) {
        $sql .= ' LIMIT ' . (int) $limit;
    }
    $stmt = db()->prepare($sql);
    $stmt->execute($params);

    return $stmt->fetchAll() ?: [];
}

function handle_staff_photo_upload(array $file): array
{
    $errorCode = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($errorCode === UPLOAD_ERR_NO_FILE) {
        return ['ok' => true, 'file_path' => null];
    }
    if ($errorCode !== UPLOAD_ERR_OK) {
        return ['ok' => false, 'error' => 'Photo upload failed.'];
    }

    $tmpPath = (string) ($file['tmp_name'] ?? '');
    $size = (int) ($file['size'] ?? 0);
    if ($size <= 0 || $size > 3 * 1024 * 1024 || !is_uploaded_file($tmpPath)) {
        return ['ok' => false, 'error' => 'Photo must be a valid upload under 3 MB.'];
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = (string) $finfo->file($tmpPath);
    $extensions = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    if (!isset($extensions[$mime])) {
        return ['ok' => false, 'error' => 'Photo must be a JPG, PNG, or WEBP image.'];
    }

    $uploadDir = __DIR__ . '/../public_html/uploads/staff-photos';
    if (!is_dir($uploadDir) && !mkdir($uploadDir, 0775, true) && !is_dir($uploadDir)) {
        return ['ok' => false, 'error' => 'Could not create photo directory.'];
    }

    $storedFileName = date('YmdHis') . '_' . bin2hex(random_bytes(8)) . '.' . $extensions[$mime];
    if (!move_uploaded_file($tmpPath, $uploadDir . '/' . $storedFileName)) {
        return ['ok' => false, 'error' => 'Could not save photo.'];
    }

    return ['ok' => true, 'file_path' => 'uploads/staff-photos/' . $storedFileName];
}

function kyc_storage_dir(): string
{
    return __DIR__ . '/../secure_uploads/kyc';
}

/**
 * Confidential KYC upload. Files are stored OUTSIDE the web root with random
 * names; MIME type is verified server-side, never trusted from the browser.
 */
function handle_kyc_upload(array $file): array
{
    $errorCode = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($errorCode !== UPLOAD_ERR_OK) {
        return ['ok' => false, 'error' => 'Choose a document file to upload.'];
    }

    $tmpPath = (string) ($file['tmp_name'] ?? '');
    $size = (int) ($file['size'] ?? 0);
    if ($size <= 0 || $size > 5 * 1024 * 1024 || !is_uploaded_file($tmpPath)) {
        return ['ok' => false, 'error' => 'Document must be a valid upload under 5 MB.'];
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = (string) $finfo->file($tmpPath);
    $extensions = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png'];
    if (!isset($extensions[$mime])) {
        return ['ok' => false, 'error' => 'KYC documents must be PDF, JPG, or PNG files.'];
    }

    $storageDir = kyc_storage_dir();
    if (!is_dir($storageDir) && !mkdir($storageDir, 0770, true) && !is_dir($storageDir)) {
        return ['ok' => false, 'error' => 'Could not access the secure document directory.'];
    }

    $storedFileName = bin2hex(random_bytes(16)) . '.' . $extensions[$mime];
    if (!move_uploaded_file($tmpPath, $storageDir . '/' . $storedFileName)) {
        return ['ok' => false, 'error' => 'Could not store the document securely.'];
    }

    return [
        'ok' => true,
        'stored_filename' => $storedFileName,
        'original_filename' => (string) ($file['name'] ?? $storedFileName),
        'mime_type' => $mime,
        'file_size' => $size,
    ];
}

/**
 * Computed KYC state: 'verified' needs one verified identity document plus a
 * verified PAN; 'submitted' means required documents are uploaded but not yet
 * verified; anything less is 'pending'.
 */
function staff_kyc_status(int $userId): string
{
    if (!table_exists('staff_kyc_documents')) {
        return 'pending';
    }

    $stmt = db()->prepare("SELECT document_type, verification_status FROM staff_kyc_documents WHERE staff_user_id = :user_id AND verification_status <> 'rejected'");
    $stmt->execute(['user_id' => $userId]);
    $docs = $stmt->fetchAll();

    $identityUploaded = false;
    $identityVerified = false;
    $panUploaded = false;
    $panVerified = false;

    foreach ($docs as $doc) {
        $isIdentity = in_array($doc['document_type'], ['citizenship', 'national_id', 'passport'], true);
        $isVerified = $doc['verification_status'] === 'verified';
        if ($isIdentity) {
            $identityUploaded = true;
            $identityVerified = $identityVerified || $isVerified;
        } elseif ($doc['document_type'] === 'pan') {
            $panUploaded = true;
            $panVerified = $panVerified || $isVerified;
        }
    }

    if ($identityVerified && $panVerified) {
        return 'verified';
    }
    if ($identityUploaded && $panUploaded) {
        return 'submitted';
    }

    return 'pending';
}

/**
 * Fetches and builds a hierarchical tree of ledger groups and ledgers.
 *
 * @param int $companyId The ID of the company.
 * @return array The hierarchical chart of accounts.
 */
function get_chart_of_accounts_tree(int $companyId): array
{
    if (!table_exists('ledger_groups') || !table_exists('ledgers')) {
        return [];
    }

    // Fetch all groups for the company
    $groupStmt = db()->prepare('SELECT * FROM ledger_groups WHERE company_id = :company_id ORDER BY name ASC');
    $groupStmt->execute(['company_id' => $companyId]);
    $groups = $groupStmt->fetchAll(PDO::FETCH_GROUP | PDO::FETCH_UNIQUE);

    // Fetch all ledgers for the company
    $ledgerStmt = db()->prepare('SELECT * FROM ledgers WHERE company_id = :company_id ORDER BY name ASC');
    $ledgerStmt->execute(['company_id' => $companyId]);
    $ledgers = $ledgerStmt->fetchAll();

    // Attach ledgers to their parent groups
    foreach ($ledgers as $ledger) {
        $groupId = (int) ($ledger['group_id'] ?? 0);
        if ($groupId > 0 && isset($groups[$groupId])) {
            if (!isset($groups[$groupId]['ledgers'])) {
                $groups[$groupId]['ledgers'] = [];
            }
            $groups[$groupId]['ledgers'][] = $ledger;
        }
    }

    // Build the hierarchy
    $tree = [];
    foreach ($groups as $id => &$group) {
        $parentId = (int) ($group['parent_group_id'] ?? 0);
        if ($parentId > 0 && isset($groups[$parentId])) {
            if (!isset($groups[$parentId]['children'])) {
                $groups[$parentId]['children'] = [];
            }
            // Add by reference to allow deep nesting
            $groups[$parentId]['children'][$id] = &$group;
        }
    }

    // Collect only the root-level groups (those without a parent in the set)
    foreach ($groups as $id => $group) {
        $parentId = (int) ($group['parent_group_id'] ?? 0);
        if ($parentId === 0 || !isset($groups[$parentId])) {
            $tree[$id] = $group;
        }
    }

    // Sort root groups by master key sort order
    uasort($tree, function ($a, $b) {
        return (LEDGER_MASTERS[$a['master_key']]['sort_order'] ?? 99) <=> (LEDGER_MASTERS[$b['master_key']]['sort_order'] ?? 99);
    });

    return $tree;
}

/**
 * Items that need the signed-in user's attention, for the topbar bell.
 * Returns rows of ['label' => string, 'count' => int, 'url' => string]
 * with count > 0 only. Every query is guarded so a missing table or a
 * missing company context simply omits that row.
 */
function attention_summary(): array
{
    $user = current_user();
    if (!$user) {
        return [];
    }
    $role = (string) ($user['role'] ?? '');
    $items = [];

    try {
        if ($role === 'admin' || $role === 'staff') {
            $companyId = current_company_id();
            if ($companyId > 0) {
                if (table_exists('support_ticket_requests')) {
                    $stmt = db()->prepare("SELECT COUNT(*) FROM support_ticket_requests tr INNER JOIN support_tickets st ON st.id = tr.ticket_id WHERE st.company_id = :cid AND tr.decision_status = 'pending'");
                    $stmt->execute(['cid' => $companyId]);
                    $items[] = ['label' => 'Billing requests to decide', 'count' => (int) $stmt->fetchColumn(), 'url' => url('admin/tickets.php')];
                }
                if (column_exists('invoice_payment_requests', 'client_declared_status')) {
                    $stmt = db()->prepare("SELECT COUNT(*) FROM invoice_payment_requests WHERE company_id = :cid AND client_declared_status <> 'none' AND status IN ('pending', 'partial')");
                    $stmt->execute(['cid' => $companyId]);
                    $items[] = ['label' => 'Client payments to verify', 'count' => (int) $stmt->fetchColumn(), 'url' => url('admin/invoice.php')];
                }
                if (column_exists('vouchers', 'approval_state')) {
                    $stmt = db()->prepare("SELECT COUNT(*) FROM vouchers WHERE company_id = :cid AND approval_state = 'pending_approval'");
                    $stmt->execute(['cid' => $companyId]);
                    $items[] = ['label' => 'Vouchers awaiting approval', 'count' => (int) $stmt->fetchColumn(), 'url' => url('admin/audit-trail.php')];
                }
                if (table_exists('document_requests')) {
                    $stmt = db()->prepare("SELECT COUNT(*) FROM document_requests WHERE company_id = :cid AND status = 'uploaded'");
                    $stmt->execute(['cid' => $companyId]);
                    $items[] = ['label' => 'Uploaded documents to review', 'count' => (int) $stmt->fetchColumn(), 'url' => url('admin/documents.php?view=requests')];
                }
            }
            // Staff-accountant / mirror vouchers waiting in the books of clients
            // this admin serves — visible from any company context so the admin
            // is notified without having to open each client's books first.
            if ($role === 'admin' && column_exists('vouchers', 'approval_state') && function_exists('client_books_company_ids_for_servers')) {
                $bookIds = array_values(array_unique(client_books_company_ids_for_servers(authorized_company_ids())));
                $bookIds = array_diff($bookIds, [$companyId]);
                if ($bookIds !== []) {
                    $placeholders = implode(',', array_fill(0, count($bookIds), '?'));
                    $stmt = db()->prepare("SELECT COUNT(*) FROM vouchers WHERE approval_state = 'pending_approval' AND company_id IN ($placeholders)");
                    $stmt->execute(array_values($bookIds));
                    $items[] = ['label' => 'Client-books vouchers awaiting approval', 'count' => (int) $stmt->fetchColumn(), 'url' => url('admin/client-books.php')];
                }
            }
        } elseif ($role === 'customer') {
            $profile = client_profile_for_user((int) $user['id']);
            if ($profile) {
                $clientId = (int) $profile['id'];
                $booksCompanyId = (int) ($profile['books_company_id'] ?? 0);
                if ($booksCompanyId > 0 && column_exists('vouchers', 'requires_client_approval')) {
                    $stmt = db()->prepare("SELECT COUNT(*) FROM vouchers WHERE company_id = :cid AND approval_state = 'pending_approval' AND requires_client_approval = 1");
                    $stmt->execute(['cid' => $booksCompanyId]);
                    $items[] = ['label' => 'Vouchers waiting for your approval', 'count' => (int) $stmt->fetchColumn(), 'url' => url('dashboard.php?view=accounting')];
                }
                if (table_exists('support_ticket_requests')) {
                    $stmt = db()->prepare("SELECT COUNT(*) FROM support_ticket_requests tr INNER JOIN support_tickets st ON st.id = tr.ticket_id WHERE st.client_id = :client_id AND tr.decision_status = 'negotiation'");
                    $stmt->execute(['client_id' => $clientId]);
                    $items[] = ['label' => 'Counter-offers to review', 'count' => (int) $stmt->fetchColumn(), 'url' => url('dashboard.php?view=tickets')];
                }
                $declaredGuard = column_exists('invoice_payment_requests', 'client_declared_status') ? " AND ipr.client_declared_status = 'none'" : '';
                // Task-linked invoices AND party-linked invoices (migration 046).
                $partyRoute = column_exists('accounting_parties', 'client_profile_id')
                    ? ' OR ti.party_id IN (SELECT ap.id FROM accounting_parties ap WHERE ap.client_profile_id = :party_client_id)'
                    : '';
                $stmt = db()->prepare("SELECT COUNT(*) FROM invoice_payment_requests ipr
                    INNER JOIN task_invoices ti ON ti.id = ipr.invoice_id
                    LEFT JOIN client_tasks ct ON ct.id = ti.task_id
                    WHERE (ct.client_id = :client_id{$partyRoute}) AND ipr.status = 'pending'" . $declaredGuard);
                $bellParams = ['client_id' => $clientId];
                if ($partyRoute !== '') {
                    $bellParams['party_client_id'] = $clientId;
                }
                $stmt->execute($bellParams);
                $items[] = ['label' => 'Payments requested from you', 'count' => (int) $stmt->fetchColumn(), 'url' => url('dashboard.php?view=invoices')];
            }
        }
    } catch (Throwable $exception) {
        return [];
    }

    return array_values(array_filter($items, static fn (array $row): bool => $row['count'] > 0));
}

/**
 * Adds a system/timeline note into a support ticket conversation.
 */
function ticket_request_note(int $ticketId, int $senderId, string $body): void
{
    if (!table_exists('support_ticket_messages') || $body === '') {
        return;
    }
    try {
        db()->prepare('INSERT INTO support_ticket_messages (ticket_id, sender_id, body) VALUES (:ticket_id, :sender_id, :body)')
            ->execute(['ticket_id' => $ticketId, 'sender_id' => $senderId, 'body' => $body]);
    } catch (Throwable $exception) {
        // The timeline note is best-effort; the decision itself must not fail.
    }
}

/**
 * Emails the ticket's client about a request update when the
 * "notify_client_email" setting is enabled. Failures are swallowed —
 * email is a convenience on top of the in-portal timeline.
 */
function notify_ticket_client_email(int $ticketId, string $subject, string $htmlBody): void
{
    $enabled = strtolower((string) setting('notify_client_email', '0'));
    if (!in_array($enabled, ['1', 'true', 'yes', 'on'], true)) {
        return;
    }
    try {
        if (!function_exists('send_app_email')) {
            require_once __DIR__ . '/mailer.php';
        }
        $stmt = db()->prepare('SELECT u.email FROM support_tickets st
            INNER JOIN client_profiles cp ON cp.id = st.client_id
            INNER JOIN users u ON u.id = cp.user_id
            WHERE st.id = :id LIMIT 1');
        $stmt->execute(['id' => $ticketId]);
        $email = (string) ($stmt->fetchColumn() ?: '');
        if ($email !== '') {
            $wrapped = function_exists('branded_email_html') ? branded_email_html($subject, $htmlBody) : $htmlBody;
            send_app_email($email, $subject, $wrapped);
        }
    } catch (Throwable $exception) {
        // Never let notification failures break the approval flow.
    }
}

/**
 * Applies an approved billing request (raised from a support ticket) to its
 * target: issues the invoice, writes the discount onto the invoice, extends
 * the due date, or creates the pending payment request. Shared by the admin
 * decision handler and the client's acceptance of a negotiated counter-offer.
 *
 * @return array{error: ?string, invoice_id: ?int}
 */
function apply_ticket_request_decision(array $request, int $companyId, ?float $approvedAmount, ?float $approvedPercent, ?string $approvedDueOn, int $actorId): array
{
    $requestType = (string) ($request['request_type'] ?? '');
    $appliedInvoiceId = null;

    if ($requestType === 'invoice_request') {
        if (!empty($request['target_invoice_id'])) {
            $appliedInvoiceId = (int) $request['target_invoice_id'];
        } else {
            $targetTaskId = (int) ($request['target_task_id'] ?? 0);
            $targetStageId = (int) ($request['target_stage_id'] ?? 0);
            $issueAmount = $approvedAmount ?? (is_numeric((string) ($request['requested_amount'] ?? '')) ? round((float) $request['requested_amount'], 2) : 0.0);

            if ($targetTaskId <= 0 || $issueAmount <= 0) {
                return ['error' => 'Invoice request needs target task and amount.', 'invoice_id' => null];
            }

            $taskStmt = db()->prepare('SELECT id, status FROM client_tasks WHERE id = :id AND company_id = :company_id LIMIT 1');
            $taskStmt->execute(['id' => $targetTaskId, 'company_id' => $companyId]);
            $task = $taskStmt->fetch();
            if (!$task || ($task['status'] ?? '') !== 'completed') {
                return ['error' => 'Invoice can be issued only for completed task.', 'invoice_id' => null];
            }

            if ($targetStageId > 0) {
                $stageStmt = db()->prepare('SELECT id, status FROM task_stages WHERE id = :id AND task_id = :task_id AND company_id = :company_id LIMIT 1');
                $stageStmt->execute(['id' => $targetStageId, 'task_id' => $targetTaskId, 'company_id' => $companyId]);
                $stage = $stageStmt->fetch();
                if (!$stage || ($stage['status'] ?? '') !== 'completed') {
                    return ['error' => 'Stage invoice can be issued only for completed stage.', 'invoice_id' => null];
                }
            }

            $invoiceNo = 'INV-REQ-' . date('Ymd') . '-' . str_pad((string) $targetTaskId, 5, '0', STR_PAD_LEFT) . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 4));
            $insertInvoice = db()->prepare('INSERT INTO task_invoices (company_id, task_id, stage_id, invoice_no, invoice_type, amount, status, issued_on, due_on, notes, issued_by) VALUES (:company_id, :task_id, :stage_id, :invoice_no, :invoice_type, :amount, :status, :issued_on, :due_on, :notes, :issued_by)');
            $insertInvoice->execute([
                'company_id' => $companyId,
                'task_id' => $targetTaskId,
                'stage_id' => $targetStageId > 0 ? $targetStageId : null,
                'invoice_no' => $invoiceNo,
                'invoice_type' => $targetStageId > 0 ? 'stage' : 'task',
                'amount' => $issueAmount,
                'status' => 'issued',
                'issued_on' => date('Y-m-d'),
                'due_on' => $approvedDueOn,
                'notes' => 'Issued from support ticket request #' . (int) ($request['ticket_id'] ?? 0),
                'issued_by' => $actorId,
            ]);
            $appliedInvoiceId = (int) db()->lastInsertId();

            try {
                $vatRate = 13.00;
                $vatAmount = round($issueAmount * ($vatRate / 100), 2);
                $totalAmount = round($issueAmount + $vatAmount, 2);
                db()->prepare('UPDATE task_invoices SET invoice_category = :category, vat_rate = :vat_rate, vat_amount = :vat_amount, taxable_amount = :taxable_amount, total_amount = :total_amount WHERE id = :id AND company_id = :company_id')
                    ->execute([
                        'category' => 'proforma',
                        'vat_rate' => $vatRate,
                        'vat_amount' => $vatAmount,
                        'taxable_amount' => $issueAmount,
                        'total_amount' => $totalAmount,
                        'id' => $appliedInvoiceId,
                        'company_id' => $companyId,
                    ]);
            } catch (Throwable $ignored) {
            }

            auto_post_task_invoice_voucher($appliedInvoiceId, $actorId);
        }
    }

    if ($requestType === 'discount_request') {
        $targetInvoiceId = (int) ($request['target_invoice_id'] ?? 0);
        if ($targetInvoiceId <= 0) {
            return ['error' => 'Discount request needs a target invoice.', 'invoice_id' => null];
        }
        $invoiceStmt = db()->prepare('SELECT * FROM task_invoices WHERE id = :id AND company_id = :company_id LIMIT 1');
        $invoiceStmt->execute(['id' => $targetInvoiceId, 'company_id' => $companyId]);
        $invoice = $invoiceStmt->fetch();
        if (!$invoice) {
            return ['error' => 'Target invoice not found.', 'invoice_id' => null];
        }

        $taxable = (float) ($invoice['taxable_amount'] ?? $invoice['amount'] ?? 0);
        $discountPercent = $approvedPercent ?? (is_numeric((string) ($request['requested_percent'] ?? '')) ? (float) $request['requested_percent'] : 0.0);
        $discountFixed = $approvedAmount ?? (is_numeric((string) ($request['requested_amount'] ?? '')) ? (float) $request['requested_amount'] : 0.0);
        $discountAmount = $discountFixed > 0
            ? $discountFixed
            : ($discountPercent > 0 ? round($taxable * ($discountPercent / 100), 2) : 0.0);

        if ($discountAmount <= 0 || $discountAmount >= $taxable) {
            return ['error' => 'Discount amount is invalid for selected invoice.', 'invoice_id' => null];
        }

        $newTaxable = round($taxable - $discountAmount, 2);
        $vatRate = (float) ($invoice['vat_rate'] ?? 13.00);
        $newVat = round($newTaxable * ($vatRate / 100), 2);
        $newTotal = round($newTaxable + $newVat, 2);
        $oldTotal = round((float) ($invoice['total_amount'] ?? ($taxable + (float) ($invoice['vat_amount'] ?? 0))), 2);
        db()->prepare('UPDATE task_invoices SET taxable_amount = :taxable_amount, vat_amount = :vat_amount, total_amount = :total_amount, discount_type = :discount_type, discount_value = :discount_value, discount_amount = :discount_amount, adjusted_on = NOW(), adjusted_by = :adjusted_by WHERE id = :id AND company_id = :company_id')
            ->execute([
                'taxable_amount' => $newTaxable,
                'vat_amount' => $newVat,
                'total_amount' => $newTotal,
                'discount_type' => $discountFixed > 0 ? 'fixed' : 'percent',
                'discount_value' => $discountFixed > 0 ? $discountFixed : $discountPercent,
                'discount_amount' => $discountAmount,
                'adjusted_by' => $actorId,
                'id' => $targetInvoiceId,
                'company_id' => $companyId,
            ]);
        $appliedInvoiceId = $targetInvoiceId;

        // The firm's own books must record the discount too — previously only
        // the invoice header shrank while the sales voucher kept the full
        // pre-discount receivable sitting in Accounts Receivable.
        $oldVat = round((float) ($invoice['vat_amount'] ?? 0), 2);
        auto_post_invoice_discount_voucher(
            (int) ($request['id'] ?? 0),
            $targetInvoiceId,
            $discountAmount,
            round($oldVat - $newVat, 2),
            round($oldTotal - $newTotal, 2),
            $actorId
        );

        // Mirror the benefit into the client's books as discount received.
        auto_post_client_mirror_discount((int) ($request['id'] ?? 0), $targetInvoiceId, $oldTotal - $newTotal, $actorId);
    }

    if ($requestType === 'credit_period_request') {
        $targetInvoiceId = (int) ($request['target_invoice_id'] ?? 0);
        $newDue = $approvedDueOn ?: ($request['requested_due_on'] ?? null);
        if ($targetInvoiceId <= 0 || !$newDue) {
            return ['error' => 'Credit period request needs target invoice and due date.', 'invoice_id' => null];
        }
        db()->prepare('UPDATE task_invoices SET due_on = :due_on, adjusted_on = NOW(), adjusted_by = :adjusted_by WHERE id = :id AND company_id = :company_id')
            ->execute([
                'due_on' => $newDue,
                'adjusted_by' => $actorId,
                'id' => $targetInvoiceId,
                'company_id' => $companyId,
            ]);
        $appliedInvoiceId = $targetInvoiceId;
    }

    if (in_array($requestType, ['advance_payment_request', 'partial_payment_request'], true)) {
        $targetInvoiceId = (int) ($request['target_invoice_id'] ?? 0);
        $requestAmount = $approvedAmount ?? (is_numeric((string) ($request['requested_amount'] ?? '')) ? round((float) $request['requested_amount'], 2) : 0.0);
        if ($targetInvoiceId <= 0 || $requestAmount <= 0) {
            return ['error' => 'Payment request needs target invoice and amount.', 'invoice_id' => null];
        }
        db()->prepare('INSERT INTO invoice_payment_requests (invoice_id, company_id, requested_by, amount_requested, payment_method, status, notes) VALUES (:invoice_id, :company_id, :requested_by, :amount_requested, :payment_method, :status, :notes)')
            ->execute([
                'invoice_id' => $targetInvoiceId,
                'company_id' => $companyId,
                'requested_by' => $actorId,
                'amount_requested' => $requestAmount,
                'payment_method' => 'Pending client payment',
                'status' => 'pending',
                'notes' => ucfirst(str_replace('_', ' ', $requestType)) . ' approved from support ticket #' . (int) ($request['ticket_id'] ?? 0),
            ]);
        $appliedInvoiceId = $targetInvoiceId;
    }

    return ['error' => null, 'invoice_id' => $appliedInvoiceId];
}

/**
 * The lines a purchase makes when VAT is recoverable and TDS is withheld.
 *
 *   Dr  what was bought       net          stock value, or an asset's cost
 *   Dr  VAT on purchase       vat          recoverable, so never part of the net
 *       Cr  counterparty      net+vat-tds  supplier, clearing, or opening equity
 *       Cr  TDS payable       tds          withheld, so not paid to the supplier
 *
 * VAT is a receivable from the tax office rather than part of what the thing
 * cost, so folding it into the net would overstate stock on the balance sheet
 * and every cost of sale struck off it afterwards — and, for an asset, every
 * depreciation charge for the rest of its life. TDS is money withheld from the
 * supplier and owed to the tax office instead, so the supplier's credit falls
 * by exactly what is withheld and the two credits together still equal the
 * bill.
 *
 * Shared by fixed-asset acquisitions and inventory purchases so the shape of a
 * taxed purchase is defined once. Throws rather than posting a half-entry when
 * a leg is missing the ledger it needs.
 */
function purchase_entry_lines(
    float $net,
    float $vat,
    float $tds,
    int $netLedgerId,
    int $creditLedgerId,
    int $vatLedgerId,
    int $tdsLedgerId,
    string $netMemo = ''
): array {
    $net = round(max(0.0, $net), 2);
    $vat = round(max(0.0, $vat), 2);
    $tds = round(max(0.0, $tds), 2);

    if ($netLedgerId <= 0 || $creditLedgerId <= 0) {
        throw new RuntimeException('A purchase needs both the ledger it is charged to and the ledger it is funded from.');
    }
    if ($vat > 0 && $vatLedgerId <= 0) {
        throw new RuntimeException('Choose the VAT on purchase ledger, or clear the VAT amount.');
    }
    if ($tds > 0 && $tdsLedgerId <= 0) {
        throw new RuntimeException('Choose the TDS deducted ledger, or clear the TDS amount.');
    }
    // Withholding more than the whole bill would leave the supplier owing money
    // on a purchase, which is never what was meant.
    if ($tds > round($net + $vat, 2)) {
        throw new RuntimeException('TDS cannot exceed the amount plus VAT.');
    }

    $lines = [['ledger_id' => $netLedgerId, 'entry_type' => 'debit', 'amount' => $net]];
    if ($netMemo !== '') {
        $lines[0]['memo'] = $netMemo;
    }
    if ($vat > 0) {
        $lines[] = ['ledger_id' => $vatLedgerId, 'entry_type' => 'debit', 'amount' => $vat, 'memo' => 'VAT on purchase — recoverable, not part of cost'];
    }
    $lines[] = ['ledger_id' => $creditLedgerId, 'entry_type' => 'credit', 'amount' => round($net + $vat - $tds, 2)];
    if ($tds > 0) {
        $lines[] = ['ledger_id' => $tdsLedgerId, 'entry_type' => 'credit', 'amount' => $tds, 'memo' => 'TDS withheld on purchase'];
    }

    return ['lines' => $lines, 'total' => round($net + $vat, 2)];
}

/**
 * TDS from a rate: applied to the amount alone, never to the VAT.
 *
 * Tax is not withheld on tax — VAT is collected for the tax office and passed
 * straight through, so a percentage of it would withhold against money the
 * supplier never earned.
 */
function tds_from_rate(float $net, float $ratePct): float
{
    if ($ratePct <= 0 || $net <= 0) {
        return 0.0;
    }

    return round($net * $ratePct / 100, 2);
}

/**
 * The next number in a prefixed voucher series, for one company.
 *
 * Modules used to name vouchers after whatever they were about - FA-ACQ-<asset
 * code>, INV-PURCHASE-<txn id> - which is not a number in a series: it cannot
 * be read in order, it says nothing about when the voucher was posted, and it
 * forced the thing being posted to already have a code. A draft waiting to be
 * posted has no business holding a number from the series either, so the
 * number is handed out by posting and a draft that is never posted leaves no
 * gap behind it.
 *
 * Per company, because vouchers are unique on (company_id, voucher_no) - two
 * companies may each hold FA-ACQ-0001. The caller retries on a duplicate key,
 * which is what actually settles a race between two people posting at once;
 * this only has to produce a sensible candidate.
 */
function next_voucher_no(int $companyId, string $prefix, int $pad = 4): string
{
    $skip = strlen($prefix) + 1;
    $stmt = db()->prepare(
        'SELECT COALESCE(MAX(CAST(SUBSTRING(voucher_no, ' . (int) $skip . ') AS UNSIGNED)), 0)
         FROM vouchers WHERE company_id = :cid AND voucher_no LIKE :pattern'
    );
    $stmt->execute(['cid' => $companyId, 'pattern' => $prefix . '%']);

    return $prefix . str_pad((string) ((int) $stmt->fetchColumn() + 1), $pad, '0', STR_PAD_LEFT);
}

/**
 * The company name as it belongs on a document somebody outside the office
 * reads - a statement, a payslip.
 *
 * Remove only legacy bookkeeping suffixes, never other parenthetical parts
 * of a legal name. New provisioning stores the organization name unchanged.
 */
function statement_company_name(string $name): string
{
    return trim((string) preg_replace('/\s*\(\s*(?:client[\s_-]*)?books\s*\)\s*$/i', '', trim($name)));
}

/**
 * How many records elsewhere belong to this client: tasks, contracts,
 * documents, messages, tickets, deadlines, receipts, and the vouchers in its
 * own books. Deleting a client makes the database delete many of these with
 * it, so a client with any of them is suspended instead of deleted.
 * Access links (portal logins, staff access, provider links) do not count.
 */
function client_profile_linked_record_count(int $clientId): int
{
    static $references = null;
    if ($references === null) {
        $references = [];
        $rows = db()->query("SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME = 'client_profiles'")->fetchAll(PDO::FETCH_NUM);
        foreach ($rows as [$table, $column]) {
            $table = (string) $table;
            $column = (string) $column;
            if (in_array($table, ['client_portal_users', 'client_service_provider_entities', 'staff_client_accounting_access'], true)
                || !preg_match('/^[A-Za-z0-9_]+$/', $table . $column)) {
                continue;
            }
            $references[] = [$table, $column];
        }
    }
    $count = 0;
    foreach ($references as [$table, $column]) {
        $check = db()->prepare('SELECT COUNT(*) FROM `' . $table . '` WHERE `' . $column . '` = ?');
        $check->execute([$clientId]);
        $count += (int) $check->fetchColumn();
    }
    $books = db()->prepare('SELECT books_company_id FROM client_profiles WHERE id = ?');
    $books->execute([$clientId]);
    $booksCompanyId = (int) $books->fetchColumn();
    if ($booksCompanyId > 0 && table_exists('vouchers')) {
        $vouchers = db()->prepare('SELECT COUNT(*) FROM vouchers WHERE company_id = ?');
        $vouchers->execute([$booksCompanyId]);
        $count += (int) $vouchers->fetchColumn();
    }
    return $count;
}

/** Suspend or re-activate a client and its sign-in together. */
function client_profile_set_status(int $clientId, bool $active, int $actorId): void
{
    $client = db()->prepare('SELECT user_id FROM client_profiles WHERE id = ?');
    $client->execute([$clientId]);
    $userId = $client->fetchColumn();
    if ($userId === false) {
        throw new RuntimeException('Client not found.');
    }
    db()->prepare('UPDATE client_profiles SET client_status = ?, is_active = ? WHERE id = ?')
        ->execute([$active ? 'active' : 'suspended', $active ? 1 : 0, $clientId]);
    db()->prepare('UPDATE users SET status = ? WHERE id = ?')->execute([$active ? 'active' : 'inactive', (int) $userId]);
    log_activity('client_profile', $clientId, $active ? 'activated' : 'suspended', 'Client status updated.', $actorId);
}

/**
 * Delete a client only when nothing else belongs to it; otherwise suspend it,
 * so no documents, messages, work or books are lost. Returns what happened.
 */
function client_profile_delete_or_suspend(int $clientId, int $actorId): string
{
    $client = db()->prepare('SELECT user_id FROM client_profiles WHERE id = ?');
    $client->execute([$clientId]);
    $userId = $client->fetchColumn();
    if ($userId === false) {
        throw new RuntimeException('Client not found.');
    }
    if (client_profile_linked_record_count($clientId) > 0) {
        client_profile_set_status($clientId, false, $actorId);
        return 'This client has records (work, documents, messages or books), so it was suspended instead of deleted. Nothing was lost.';
    }
    $ownTransaction = !db()->inTransaction();
    try {
        if ($ownTransaction) {
            db()->beginTransaction();
        }
        db()->prepare('DELETE FROM client_profiles WHERE id = ?')->execute([$clientId]);
        db()->prepare('DELETE FROM users WHERE id = ?')->execute([(int) $userId]);
        if ($ownTransaction) {
            db()->commit();
        }
    } catch (PDOException $exception) {
        if ($ownTransaction && db()->inTransaction()) {
            db()->rollBack();
        }
        // Something still points at this client or its sign-in: keep it, suspended.
        client_profile_set_status($clientId, false, $actorId);
        return 'This client is still linked to other records, so it was suspended instead of deleted. Nothing was lost.';
    }
    log_activity('client_profile', $clientId, 'deleted', 'Client permanently deleted.', $actorId);
    return 'Client deleted.';
}

/*
 * Permanent company delete, allowed ONLY for a company that holds no business
 * data (no vouchers, clients, staff, stock, payroll, documents...). A company
 * with any real data can only be switched off. Rows a brand-new company gets
 * automatically (settings, fiscal year, starter ledgers...) go with it, after
 * a JSON safety copy has been written outside the web folder.
 */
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

/** True when an owner login is anything more than the sign-in of this one company. */
function company_delete_login_used_elsewhere(int $userId, int $companyId, array $profileIds): bool
{
    $stmt = db()->prepare('SELECT role, company_id FROM users WHERE id = ?');
    $stmt->execute([$userId]);
    $user = $stmt->fetch();
    if (!$user || $user['role'] !== 'customer' || (int) $user['company_id'] !== $companyId) {
        return true;
    }
    $profiles = db()->prepare('SELECT id FROM client_profiles WHERE user_id = ?');
    $profiles->execute([$userId]);
    if (array_diff(array_map('intval', $profiles->fetchAll(PDO::FETCH_COLUMN)), $profileIds) !== []) {
        return true;
    }
    // Rows that would be deleted with the login, or would refuse to let it go.
    $links = db()->query("SELECT k.TABLE_NAME, k.COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE k JOIN information_schema.REFERENTIAL_CONSTRAINTS r ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME AND r.TABLE_NAME = k.TABLE_NAME WHERE k.TABLE_SCHEMA = DATABASE() AND k.REFERENCED_TABLE_NAME = 'users' AND r.DELETE_RULE <> 'SET NULL'")->fetchAll(PDO::FETCH_NUM);
    foreach ($links as [$table, $column]) {
        if (in_array($table, ['client_profiles', 'password_resets', 'user_remember_tokens'], true)
            || !preg_match('/^[A-Za-z0-9_]+$/', $table . $column)) {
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
 * @return array{company: ?array, blockers: list<string>, profiles: list<int>, users: list<int>}
 */
function company_delete_check(int $companyId): array
{
    $result = ['company' => null, 'blockers' => [], 'profiles' => [], 'users' => []];
    $stmt = db()->prepare('SELECT * FROM companies WHERE id = ?');
    $stmt->execute([$companyId]);
    $company = $stmt->fetch();
    if (!$company) {
        $result['blockers'][] = 'Company not found.';
        return $result;
    }
    $result['company'] = $company;

    $me = current_user();
    if ((int) ($me['company_id'] ?? 0) === $companyId || (int) ($_SESSION['company_id'] ?? 0) === $companyId || (int) ($_SESSION['selected_company_id'] ?? 0) === $companyId) {
        $result['blockers'][] = 'You are signed in to this company. Switch to another company first.';
    }

    // Sign-ins: only the company's own owner login(s) may go with it, and only
    // when that login is used for nothing else. Deleting a user cascades to
    // their client records, messages and staff files in EVERY company.
    if (column_exists('client_profiles', 'linked_books_company_id')) {
        $linked = db()->prepare('SELECT COUNT(*) FROM client_profiles WHERE linked_books_company_id = ?');
        $linked->execute([$companyId]);
        if ((int) $linked->fetchColumn() > 0) {
            $result['blockers'][] = 'A client is linked to these books.';
        }
    }
    $ownerProfiles = db()->prepare('SELECT id, user_id, company_id, organization_name FROM client_profiles WHERE books_company_id = ?');
    $ownerProfiles->execute([$companyId]);
    foreach ($ownerProfiles->fetchAll() as $profile) {
        if (!empty($profile['company_id'])) {
            $result['blockers'][] = 'These are the books of the client "' . $profile['organization_name'] . '". Delete that client first.';
            continue;
        }
        if (client_profile_linked_record_count((int) $profile['id']) > 0) {
            $result['blockers'][] = 'Its client record has linked work, messages, documents or tickets.';
            continue;
        }
        $result['profiles'][] = (int) $profile['id'];
        $result['users'][] = (int) $profile['user_id'];
    }
    $result['users'] = array_values(array_unique($result['users']));
    foreach ($result['users'] as $userId) {
        if (company_delete_login_used_elsewhere($userId, $companyId, $result['profiles'])) {
            $result['blockers'][] = 'Its owner login is also used for something else.';
        }
    }
    $users = db()->prepare('SELECT id FROM users WHERE company_id = ?');
    $users->execute([$companyId]);
    $others = array_diff(array_map('intval', $users->fetchAll(PDO::FETCH_COLUMN)), $result['users']);
    if ($others !== []) {
        $result['blockers'][] = count($others) . ' other login(s) belong to it.';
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
        $count = db()->prepare('SELECT COUNT(*) FROM `' . $table . '` WHERE `' . $column . '` = ?');
        $count->execute([$companyId]);
        $n = (int) $count->fetchColumn();
        if ($n > 0) {
            $found[] = ($table === 'companies' ? 'companies grouped under it' : str_replace('_', ' ', $table)) . ' (' . $n . ')';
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

/**
 * Delete an empty company for good. The typed code must match. Returns the
 * message to show; throws RuntimeException when nothing was deleted.
 */
function company_delete_permanently(int $companyId, string $typedCode, int $actorId): string
{
    if (!user_is_super_admin()) {
        throw new RuntimeException('Super admin required.');
    }
    $file = '';
    db()->beginTransaction();
    try {
        // Lock the company first: nobody can add records to it while it is
        // being checked, copied and deleted.
        db()->prepare('SELECT id FROM companies WHERE id = ? FOR UPDATE')->execute([$companyId]);
        $check = company_delete_check($companyId);
        $company = $check['company'];
        if (!$company) {
            throw new RuntimeException('Company not found.');
        }
        if (strcasecmp(trim($typedCode), trim((string) $company['code'])) !== 0) {
            throw new RuntimeException('The company code you typed does not match. Nothing was deleted.');
        }
        if ($check['blockers'] !== []) {
            throw new RuntimeException('This company cannot be deleted. Nothing was deleted.');
        }

        // Safety copy of every row that will go. No copy, no delete.
        $copy = ['deleted_at' => date('c'), 'deleted_by' => $actorId, 'company' => $company, 'tables' => []];
        $setup = array_values(array_filter(company_delete_setup_tables(), static fn (string $t): bool => table_exists($t) && column_exists($t, 'company_id')));
        foreach ($setup as $table) {
            $rows = db()->prepare('SELECT * FROM `' . $table . '` WHERE company_id = ?');
            $rows->execute([$companyId]);
            $copy['tables'][$table] = $rows->fetchAll(PDO::FETCH_ASSOC);
        }
        foreach (['client_profiles' => $check['profiles'], 'users' => $check['users']] as $table => $ids) {
            foreach ($ids as $id) {
                $row = db()->prepare('SELECT * FROM `' . $table . '` WHERE id = ?');
                $row->execute([$id]);
                $copy['tables'][$table][] = $row->fetch(PDO::FETCH_ASSOC);
            }
        }
        $json = json_encode($copy, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        $dir = company_delete_backup_dir();
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        $file = $dir . '/' . preg_replace('/[^A-Za-z0-9_-]/', '_', (string) $company['code']) . '-' . $companyId . '-' . date('Y-m-d-His') . '.json';
        if ($json === false || @file_put_contents($file, $json) !== strlen($json)) {
            throw new RuntimeException('Could not save a safety copy, so nothing was deleted.');
        }
        @chmod($file, 0600);

        foreach ($check['profiles'] as $profileId) {
            db()->prepare('DELETE FROM client_profiles WHERE id = ?')->execute([$profileId]);
        }
        foreach ($check['users'] as $userId) {
            db()->prepare('DELETE FROM users WHERE id = ? AND company_id = ?')->execute([$userId, $companyId]);
        }
        foreach (array_reverse($setup) as $table) {
            db()->prepare('DELETE FROM `' . $table . '` WHERE company_id = ?')->execute([$companyId]);
        }
        db()->prepare('DELETE FROM companies WHERE id = ?')->execute([$companyId]);
        db()->commit();
    } catch (Throwable $e) {
        if (db()->inTransaction()) {
            db()->rollBack();
        }
        if ($file !== '' && is_file($file)) {
            @unlink($file);
        }
        if ($e instanceof RuntimeException && !$e instanceof PDOException) {
            throw $e;
        }
        error_log('company_delete ' . $companyId . ': ' . $e->getMessage());
        throw new RuntimeException('The company could not be deleted, so nothing was changed.');
    }
    log_activity('company', $companyId, 'deleted', 'Company ' . $company['name'] . ' (' . $company['code'] . ') permanently deleted. Safety copy: ' . basename($file), $actorId);
    return 'Company "' . $company['name'] . '" was deleted. A safety copy was saved.';
}
