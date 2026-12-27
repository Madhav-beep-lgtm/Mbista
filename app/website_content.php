<?php
declare(strict_types=1);

/*
 * Content of the public website (mbca.com.np) that admin can change, on
 * admin.mbca.com.np > Platform > Website Content.
 *
 * It is kept in the settings table (company 0), under keys that start with
 * "web_". The table itself is not changed, and nothing is stored until an
 * admin saves something. An empty value means "use the standard text": the
 * standard page texts are in website_pages.php, the standard firm details in
 * web_firm_fields() below.
 *
 * Team profiles and insights have their own admin pages (Staff, Website
 * Insights) and are not repeated here.
 */

/** Every saved web_ value, read once per request. */
function web_values(bool $refresh = false): array
{
    static $values = null;
    if ($values === null || $refresh) {
        $values = [];
        try {
            $rows = db()->query("SELECT setting_key, setting_value FROM settings WHERE company_id = 0 AND setting_key LIKE 'web\\_%'")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $row) {
                $values[(string) $row['setting_key']] = (string) $row['setting_value'];
            }
        } catch (Throwable $exception) {
            // The website still shows its standard text without the database.
            $values = [];
        }
    }

    return $values;
}

function web_value(string $key): string
{
    return trim(web_values()[$key] ?? '');
}

/**
 * Save web_ values: key => text. An empty text removes the saved value, so
 * the standard text is used again. Only keys starting "web_" are accepted.
 */
function web_save(array $values): void
{
    $put = db()->prepare('INSERT INTO settings (company_id, setting_key, setting_value) VALUES (0, :k, :v)
        ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)');
    $remove = db()->prepare('DELETE FROM settings WHERE company_id = 0 AND setting_key = :k');
    foreach ($values as $key => $value) {
        $key = (string) $key;
        if (!str_starts_with($key, 'web_') || strlen($key) > 100) {
            throw new InvalidArgumentException('Not a website content key: ' . $key);
        }
        $value = trim((string) $value);
        if ($value === '') {
            $remove->execute(['k' => $key]);
        } else {
            $put->execute(['k' => $key, 'v' => $value]);
        }
    }
    web_values(true);
}

/** Firm details: key => [label, standard value, input type, hint]. */
function web_firm_fields(): array
{
    return [
        'phone' => ['Phone', '+977-9851177464', 'text', ''],
        'email' => ['Email', 'info@mbca.com.np', 'email', ''],
        'address' => ['Office address', 'Kathmandu, Nepal', 'textarea', 'Shown in the footer and on the contact pages.'],
        'hours' => ['Office hours', '', 'textarea', 'For example: Sunday to Friday, 10:00 to 17:00 (Nepal time). Leave empty to hide.'],
        'linkedin' => ['LinkedIn page', '', 'url', 'The full address, starting with https://. Leave empty to hide.'],
        'facebook' => ['Facebook page', '', 'url', ''],
        'instagram' => ['Instagram', '', 'url', ''],
        'x' => ['X (Twitter)', '', 'url', ''],
        'youtube' => ['YouTube', '', 'url', ''],
    ];
}

/** Firm details as the website shows them: saved value, else the standard one. */
function web_firm(): array
{
    $firm = [];
    foreach (web_firm_fields() as $key => [, $standard]) {
        $saved = web_value('web_firm_' . $key);
        $firm[$key] = $saved !== '' ? $saved : $standard;
    }
    foreach (['linkedin', 'facebook', 'instagram', 'x', 'youtube'] as $key) {
        if ($firm[$key] !== '' && !preg_match('#^https://#i', $firm[$key])) {
            $firm[$key] = '';
        }
    }

    return $firm;
}

/** A phone number as a tel: link wants it: digits and a leading +. */
function web_tel(string $phone): string
{
    return (string) preg_replace('/(?!^\+)[^0-9]/', '', trim($phone));
}

/** The website's pages and their standard texts: slug => label, title, description, h1, lead. */
function web_pages(): array
{
    static $pages = null;

    return $pages ??= require __DIR__ . '/website_pages.php';
}

/** The parts of a page admin can change: field => [label, hint]. */
function web_page_fields(): array
{
    return [
        'h1' => ['Main heading', 'The large heading at the top of the page.'],
        'lead' => ['Intro line', 'The sentence under the heading.'],
        'title' => ['Browser and Google title', 'Shown in the browser tab and as the link in Google. About 60 characters.'],
        'description' => ['Google description', 'The short text under the link in Google. About 150 characters.'],
    ];
}

function web_page_key(string $slug, string $field): string
{
    return 'web_page_' . $slug . '_' . $field;
}

/**
 * A page's texts for the website: what admin saved, else the standard text.
 * $extra carries what is not editable (section, current menu item, form).
 */
function web_page(string $slug, array $extra = []): array
{
    $standard = web_pages()[$slug] ?? [];
    $page = ['slug' => $slug];
    foreach (array_keys(web_page_fields()) as $field) {
        $saved = web_value(web_page_key($slug, $field));
        $page[$field] = $saved !== '' ? $saved : (string) ($standard[$field] ?? '');
    }

    return $extra + $page;
}

/** Lists admin fills in: name => label, hint and columns (column => label). */
function web_list_definitions(): array
{
    return [
        'examples' => [
            'label' => 'Examples of our work',
            'hint' => 'Shown on the outsourcing pages. Choose the type so each example appears on the right page. No client names without their permission.',
            'columns' => ['kind' => 'Type', 'title' => 'Title', 'text' => 'Short description', 'link' => 'Link (optional, https://...)'],
        ],
        'certifications' => [
            'label' => 'Certifications',
            'hint' => 'For example: QuickBooks Online ProAdvisor, Xero Advisor certified. Only add certificates someone in the firm actually holds.',
            'columns' => ['name' => 'Certificate', 'text' => 'Note (optional)'],
        ],
        'prices' => [
            'label' => 'Prices',
            'hint' => 'Shown on the Pricing page only when "Show these prices" is ticked. Otherwise the page says "Ask for a quote".',
            'columns' => ['service' => 'Service', 'price' => 'Price, for example "From USD 300 a month"', 'note' => 'Note (optional)'],
        ],
    ];
}

/** The types an example of work can have, and where it is shown. */
function web_example_kinds(): array
{
    return ['accounting' => 'Accounting', 'website' => 'Website', 'software' => 'Software'];
}

/** The rows of a list, each with every column as a string. */
function web_list(string $name): array
{
    $columns = array_keys(web_list_definitions()[$name]['columns'] ?? []);
    $decoded = json_decode(web_value('web_list_' . $name), true);
    $rows = [];
    foreach (is_array($decoded) ? $decoded : [] as $raw) {
        if (!is_array($raw)) {
            continue;
        }
        $row = [];
        foreach ($columns as $column) {
            $row[$column] = trim((string) ($raw[$column] ?? ''));
        }
        if (isset($row['link']) && $row['link'] !== '' && !preg_match('#^https://#i', $row['link'])) {
            $row['link'] = '';
        }
        $rows[] = $row;
    }

    return $rows;
}

/** Whether the Pricing page shows the price list (otherwise "Ask for a quote"). */
function web_prices_shown(): bool
{
    return web_value('web_prices_show') === '1' && web_list('prices') !== [];
}
