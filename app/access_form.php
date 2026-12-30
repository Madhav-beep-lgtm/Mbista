<?php
declare(strict_types=1);

/**
 * "What this person may do": the staff access screen.
 *
 * One choice for each area (None, View, Work, Full) instead of a tick for
 * every action, job types that fill in everything at once, and copying from
 * another staff member. Only rights a page really checks are offered here, so
 * every choice does something. Saved as before, in staff_permissions.
 */

/** The voucher types somebody can be limited to, in the order people think of them. */
const ACCESS_VOUCHER_TYPES = ['sales' => 'Sales', 'purchase' => 'Purchase', 'receipt' => 'Receipt', 'payment' => 'Payment', 'contra' => 'Contra', 'journal' => 'Journal', 'debit_note' => 'Debit note', 'credit_note' => 'Credit note'];

const ACCESS_LEVEL_WORDS = ['none' => 'None', 'view' => 'View', 'work' => 'Work', 'full' => 'Full'];

/**
 * group => area => [label, what is in it, rights]. A right is
 * "module.action" => [the level that includes it, how it reads under Details].
 */
function access_areas(): array
{
    return [
        'Books' => [
            'accounting' => ['Vouchers and accounts', 'All vouchers, ledgers, customers and suppliers, opening balances, fixed assets', [
                'accounting.view' => ['view', 'Open the books'],
                'accounting.create' => ['work', 'Enter vouchers'],
                'accounting.edit' => ['work', 'Change vouchers and accounts'],
                'sales.edit' => ['work', 'Add and change customers and suppliers'],
                'purchases.create' => ['work', 'Record supplier bills and payments on the Parties page'],
                'accounting.export' => ['work', 'Download lists'],
                'accounting.approve' => ['full', 'Approve'],
                'accounting.post' => ['full', 'Post'],
                'accounting.firm' => ['full', 'Approve and post in the firm\'s own books too'],
            ]],
            'inventory' => ['Inventory', 'Items, stock and production', [
                'inventory.view' => ['view', 'Open inventory'],
                'inventory.create' => ['work', 'Add items and stock entries'],
                'inventory.edit' => ['work', 'Change items and settings'],
                'inventory.export' => ['work', 'Download lists'],
            ]],
            'payroll' => ['Payroll', 'Full also changes, approves and pays salary', [
                'payroll.view' => ['view', 'See salaries'],
                'payroll.create' => ['work', 'Prepare runs, change employees'],
                'payroll.adjust' => ['full', 'Change a prepared run and the settings'],
                'payroll.approve' => ['full', 'Approve'],
                'payroll.post' => ['full', 'Post and record payment'],
            ]],
            'reports' => ['Reports', 'Full also downloads. Everybody who can open the books can see reports', [
                'reports.view' => ['view', 'See reports'],
                'reports.export' => ['full', 'Download and email reports'],
            ]],
        ],
        'Office' => [
            'clients' => ['Clients', 'Client list and records', [
                'clients.view' => ['view', 'See clients'],
                'clients.edit' => ['work', 'Change client books settings'],
            ]],
            'documents' => ['Documents', 'Open, ask for and upload', [
                'documents.view' => ['work', 'Open, ask for and upload'],
            ]],
            'compliance' => ['Compliance', 'Due dates and filings', [
                'compliance.view' => ['view', 'See due dates'],
                'compliance.edit' => ['work', 'Change them'],
            ]],
            'tickets' => ['Support tickets', 'Open, answer and close', [
                'tickets.view' => ['work', 'Open, answer and close'],
            ]],
            'hr' => ['HR and attendance', 'Everybody\'s attendance and leave. Full also marks attendance', [
                'hr.view' => ['view', 'See everybody\'s attendance'],
                'hr.approve' => ['full', 'Mark attendance'],
            ]],
            'agreements' => ['Service agreements', 'Full also approves and issues them', [
                'agreements.view' => ['view', 'See agreements'],
                'agreements.create' => ['work', 'Write new ones'],
                'agreements.edit' => ['work', 'Change drafts'],
                'agreements.review' => ['full', 'Review'],
                'agreements.approve' => ['full', 'Approve'],
                'agreements.issue' => ['full', 'Issue to the client'],
                'agreements.manage' => ['full', 'Templates and ending agreements'],
            ]],
        ],
        'Special businesses' => [
            'hospitality' => ['Hospitality', 'Restaurant and hotel clients', [
                'hospitality.view' => ['view', 'Open hospitality'],
                'hospitality.create' => ['work', 'Work out cost, enter sales'],
                'hospitality.edit' => ['work', 'Change menu, recipes and settings'],
                'hospitality.export' => ['work', 'Download reports'],
                'hospitality.adjust' => ['full', 'Recalculate old days'],
                'hospitality.post' => ['full', 'Post and delete sales'],
            ]],
            'jewellery' => ['Jewellery', 'Jewellery shop clients', [
                'jewellery.view' => ['view', 'Open jewellery'],
                'jewellery.edit' => ['work', 'Enter and change'],
                'jewellery.export' => ['work', 'Download reports'],
                'jewellery.post' => ['full', 'Post to the books'],
            ]],
        ],
    ];
}

/** Job types: name, what it means, and the level for each area (areas not named: None). */
function access_jobs(): array
{
    $entry = ['accounting' => 'work', 'inventory' => 'work', 'reports' => 'view', 'clients' => 'view', 'documents' => 'work', 'tickets' => 'work', 'hospitality' => 'work', 'jewellery' => 'work'];
    $accountant = array_merge($entry, ['reports' => 'full', 'clients' => 'work', 'compliance' => 'work', 'agreements' => 'view']);
    $all = [];
    foreach (access_areas() as $areas) {
        foreach (array_keys($areas) as $area) {
            $all[$area] = 'full';
        }
    }

    return [
        'viewer' => ['View only', 'Sees the work, changes nothing. No payroll or HR', ['accounting' => 'view', 'inventory' => 'view', 'reports' => 'view', 'clients' => 'view', 'compliance' => 'view', 'agreements' => 'view', 'hospitality' => 'view', 'jewellery' => 'view']],
        'entry' => ['Data entry', 'Enters vouchers and stock. Somebody else approves', $entry],
        'accountant' => ['Accountant', 'Data entry, plus downloads, compliance and client records', $accountant],
        'senior' => ['Senior accountant', 'Accountant who also approves, and prepares payroll', array_merge($accountant, ['accounting' => 'full', 'payroll' => 'work', 'agreements' => 'work', 'hospitality' => 'full', 'jewellery' => 'full'])],
        'hr' => ['HR and payroll', 'Salary, attendance and documents. No vouchers', ['payroll' => 'full', 'hr' => 'full', 'reports' => 'view', 'documents' => 'work']],
        'all' => ['Everything', 'All areas in full', $all],
    ];
}

/** Drawings beside the areas. */
const ACCESS_ICONS = ['accounting' => 'journal', 'inventory' => 'inventory', 'payroll' => 'wallet', 'reports' => 'reports', 'clients' => 'clients', 'documents' => 'documents', 'compliance' => 'compliance', 'tickets' => 'tickets', 'hr' => 'attendance', 'agreements' => 'contracts', 'hospitality' => 'home', 'jewellery' => 'award'];

/** Each area with the level these rights add up to; 'mixed' when they match none. */
function access_levels_now(array $keys): array
{
    $order = array_keys(ACCESS_LEVEL_WORDS);
    $found = [];
    foreach (access_areas() as $areas) {
        foreach ($areas as $area => [$label, , $rights]) {
            $level = 'mixed';
            foreach ($order as $place => $word) {
                $fits = true;
                foreach ($rights as $right => [$from]) {
                    // An area that is always open counts its first right as given.
                    $has = in_array($right, $keys, true) || $right === 'reports.view';
                    $fits = $fits && $has === (array_search($from, $order, true) <= $place);
                }
                if ($fits) {
                    $level = $word;
                    break;
                }
            }
            $found[$area] = [$label, $level];
        }
    }

    return $found;
}

/** The job type these rights belong to, or 'Own choice'. */
function access_job_name(array $keys): string
{
    if (preg_grep('/^voucher_off\./', $keys)) {
        return 'Own choice';
    }
    $now = array_map(static fn (array $row): string => $row[1], access_levels_now($keys));
    foreach (access_jobs() as [$name, , $levels]) {
        $job = array_map(static fn (string $area): string => $levels[$area] ?? ($area === 'reports' ? 'view' : 'none'), array_combine(array_keys($now), array_keys($now)));
        if ($job === $now) {
            return $name;
        }
    }

    return 'Own choice';
}

/** Every right shown on the screen. */
function access_shown_keys(): array
{
    $keys = [];
    foreach (access_areas() as $areas) {
        foreach ($areas as [, , $rights]) {
            $keys = array_merge($keys, array_keys($rights));
        }
    }

    return $keys;
}

/** The rights somebody has with no list of their own. */
function access_usual_keys(string $level, int $companyId): array
{
    $caps = access_level_capabilities($companyId)[$level] ?? [];

    return array_values(array_filter(access_shown_keys(), static fn (string $key): bool => !empty($caps[access_level_capability_for_action(explode('.', $key)[1])])));
}

/**
 * The posted choice as a list for set_staff_permissions(). An empty list means
 * "follow the access level", so somebody given nothing at all still gets the
 * messages rights every staff member has: None must stay None.
 */
function access_posted_grants(): array
{
    if ((string) ($_POST['access_mode'] ?? '') !== 'own') {
        return [];
    }
    $grants = array_values(array_intersect(array_filter((array) ($_POST['perm'] ?? []), 'is_string'), access_shown_keys()));

    // Types left unticked are taken away; without the boxes on the form nothing is.
    if (!empty($_POST['voucher_types_shown'])) {
        foreach (array_diff(array_keys(ACCESS_VOUCHER_TYPES), array_filter((array) ($_POST['voucher_types'] ?? []), 'is_string')) as $type) {
            $grants[] = 'voucher_off.' . $type;
        }
    }

    return array_merge($grants, ['messages.view', 'messages.create']);
}

/**
 * Save one person's access. Entering vouchers also needs an access level that
 * may enter (a Viewer or Approver may not), so that is put right here.
 * Returns a sentence to add to the message, or ''.
 */
function access_save(int $userId, array $grants, int $companyId, int $actorId): string
{
    set_staff_permissions($userId, $grants, $actorId);
    if (!in_array('accounting.create', $grants, true) || !column_exists('users', 'access_level')) {
        return '';
    }
    $stmt = db()->prepare("SELECT access_level FROM users WHERE id = ? AND role = 'staff'");
    $stmt->execute([$userId]);
    $level = (string) $stmt->fetchColumn();
    if ($level === '' || $level === 'accountant' || !empty(access_level_capabilities($companyId)[$level]['create'])) {
        return '';
    }
    db()->prepare("UPDATE users SET access_level = 'accountant' WHERE id = ? AND role = 'staff'")->execute([$userId]);

    return ' The access level is now Accountant, because ' . (ACCESS_LEVELS[$level] ?? $level) . ' cannot enter vouchers.';
}

/**
 * The boxes themselves, for inside a form.
 * $others: other staff to copy from, [id, name, access_level] rows.
 */
function access_fields(array $keys, bool $own, string $level, int $companyId, array $others, array $levels): string
{
    static $number = 0;
    $id = 'acc' . (++$number);
    $usual = [];
    foreach (array_unique(array_merge($levels, [$level])) as $one) {
        $usual[$one] = access_usual_keys((string) $one, $companyId);
    }
    $now = $own ? array_keys($keys) : ($usual[$level] ?? []);
    $jobs = access_jobs();
    $copy = [];
    $copyOff = [];
    $offTypes = static fn (array $all): array => array_values(array_filter(array_keys(ACCESS_VOUCHER_TYPES), static fn (string $type): bool => in_array('voucher_off.' . $type, $all, true)));
    $off = $own ? $offTypes(array_keys($keys)) : [];
    foreach ($others as $other) {
        $theirs = array_keys(staff_permission_keys((int) $other['id']));
        $copy[(int) $other['id']] = $theirs !== [] ? array_values(array_intersect($theirs, access_shown_keys())) : access_usual_keys((string) ($other['access_level'] ?? 'accountant'), $companyId);
        $copyOff[(int) $other['id']] = $offTypes($theirs);
    }
    $data = ['usual' => $usual, 'jobs' => array_map(static fn (array $job): array => $job[2], $jobs), 'copy' => (object) $copy, 'copyOff' => (object) $copyOff];

    $html = '<div class="acc" data-acc="' . e((string) json_encode($data, JSON_UNESCAPED_UNICODE)) . '" data-acc-level="' . e($level) . '">'
        . '<input type="hidden" name="access_mode" value="' . ($own ? 'own' : 'usual') . '">'
        . '<div class="acc-steps" role="tablist">';
    foreach (array_merge(['Kind of work'], array_keys(access_areas())) as $step => $name) {
        $html .= '<button type="button" role="tab" data-acc-step="' . $step . '" aria-selected="' . ($step === 0 ? 'true' : 'false') . '">' . e($name) . '</button>';
    }
    $html .= '</div><div data-acc-page="0"><p class="acc-key">Choose what fits this person and save. To change a single area, open the next pages.</p><div class="acc-jobs">'
        . '<button type="button" class="acc-job" data-acc-job="usual"><strong>Usual</strong><small>Follows the access level: <span data-acc-levelname>' . e(ACCESS_LEVELS[$level] ?? $level) . '</span></small></button>';
    foreach ($jobs as $key => [$name, $text]) {
        $html .= '<button type="button" class="acc-job" data-acc-job="' . e($key) . '"><strong>' . e($name) . '</strong><small>' . e($text) . '</small></button>';
    }
    $html .= '</div>';
    if ($others !== []) {
        $html .= '<label class="acc-copy"><span>Or the same as</span><select data-acc-copy class="no-search"><option value="">Choose a staff member</option>';
        foreach ($others as $other) {
            $html .= '<option value="' . (int) $other['id'] . '">' . e((string) $other['name']) . '</option>';
        }
        $html .= '</select></label>';
    }
    $html .= '</div><p class="acc-key" data-acc-page="areas" hidden><b>View</b> only looks. <b>Work</b> enters and changes. <b>Full</b> also approves and posts. Everybody can use Messages. In the books of clients given to them, staff approve what they enter.</p>';
    $page = 0;
    foreach (access_areas() as $group => $areas) {
        $html .= '<section class="acc-group" data-acc-page="' . (++$page) . '" hidden><header><strong>' . e($group) . '</strong><span class="acc-all">Set all:';
        foreach (ACCESS_LEVEL_WORDS as $key => $word) {
            $html .= ' <button type="button" data-acc-all="' . $key . '">' . $word . '</button>';
        }
        $html .= '</span></header>';
        foreach ($areas as $area => [$label, $text, $rights]) {
            $has = array_unique(array_column($rights, 0));
            $html .= '<div class="acc-row" data-acc-area="' . e($area) . '"><span class="acc-icon">' . icon(ACCESS_ICONS[$area] ?? 'layers') . '</span><div class="acc-name"><strong>' . e($label) . '</strong> <span class="mbw-pill tone-amber" data-acc-mix hidden>Mixed, see Details</span><small>' . e($text) . '</small></div>'
                . '<div class="acc-pick" role="radiogroup" aria-label="' . e($label) . '">';
            foreach (ACCESS_LEVEL_WORDS as $key => $word) {
                // Reports open with the books, so there is no "None" to choose there.
                $offered = $key === 'none' ? $area !== 'reports' : in_array($key, $has, true);
                $html .= $offered ? '<label class="is-' . $key . '"><input type="radio" name="' . $id . '_' . e($area) . '" value="' . $key . '"><span>' . $word . '</span></label>' : '';
            }
            $html .= '</div><button type="button" class="acc-more" data-acc-more aria-expanded="false">Details</button><div class="acc-rights" hidden>';
            foreach ($rights as $right => [$from, $reads]) {
                $html .= '<label><input type="checkbox" name="perm[]" value="' . e($right) . '" data-from="' . e($from) . '"' . (in_array($right, $now, true) ? ' checked' : '') . '><span>' . e($reads) . '</span></label>';
            }
            $html .= '</div>';
            if ($area === 'accounting') {
                $html .= '<div class="acc-types" data-acc-types><input type="hidden" name="voucher_types_shown" value="1"><strong>Voucher types</strong>';
                foreach (ACCESS_VOUCHER_TYPES as $type => $name) {
                    $html .= '<label><input type="checkbox" name="voucher_types[]" value="' . $type . '"' . (in_array($type, $off, true) ? '' : ' checked') . '><span>' . e($name) . '</span></label>';
                }
                $html .= '<button type="button" class="acc-more" data-acc-alltypes>All</button><small>Untick a type to stop this person entering, changing and approving it. They can still see it in registers and reports.</small></div>';
            }
            $html .= '</div>';
        }
        $html .= '</section>';
    }

    return $html . '</div>' . ($number === 1 ? access_script() : '');
}

function access_script(): string
{
    return <<<'HTML'
<script>
(function () {
  const order = ['none', 'view', 'work', 'full'];
  const start = (box) => {
    const data = JSON.parse(box.dataset.acc);
    const mode = box.querySelector('[name="access_mode"]');
    const form = box.closest('form');
    const levelPick = form.querySelector('select[name="access_level"]');
    const rows = Array.from(box.querySelectorAll('[data-acc-area]'));
    const ticks = (row) => Array.from(row.querySelectorAll('.acc-rights input'));
    const wanted = (tick, level) => order.indexOf(tick.dataset.from) <= order.indexOf(level);
    const types = Array.from(box.querySelectorAll('[data-acc-types] input[type="checkbox"]'));
    const setOff = (off) => types.forEach((type) => { type.checked = !off.includes(type.value); });
    const level = () => (levelPick ? levelPick.value : box.dataset.accLevel);
    const setRow = (row, to) => ticks(row).forEach((tick) => { tick.checked = to !== 'none' && wanted(tick, to); });
    // The choice a row's ticks add up to, or '' when they match none of them.
    const rowLevel = (row) => {
      const found = Array.from(row.querySelectorAll('.acc-pick input')).map((pick) => pick.value)
        .find((to) => ticks(row).every((tick) => tick.checked === (to !== 'none' && wanted(tick, to))));
      return found || '';
    };
    const now = () => rows.flatMap(ticks).filter((tick) => tick.checked).map((tick) => tick.value).sort().join();
    const jobKeys = (job) => rows.flatMap((row) => ticks(row).filter((tick) => {
      const to = data.jobs[job][row.dataset.accArea] || 'none';
      return to !== 'none' && wanted(tick, to);
    })).map((tick) => tick.value).sort().join();
    const show = () => {
      rows.forEach((row) => {
        // An area without "None" is always open.
        if (!row.querySelector('.acc-pick input[value="none"]')) ticks(row)[0].checked = true;
        const to = rowLevel(row);
        row.querySelectorAll('.acc-pick input').forEach((pick) => { pick.checked = pick.value === to; });
        row.querySelector('[data-acc-mix]').hidden = to !== '';
        row.dataset.level = to;
      });
      // Types matter only to somebody who enters, changes or approves.
      box.querySelector('[data-acc-types]').hidden = !ticks(rows.find((row) => row.dataset.accArea === 'accounting'))
        .some((tick) => tick.checked && ['accounting.create', 'accounting.edit', 'accounting.approve', 'accounting.post', 'purchases.create'].includes(tick.value));
      const all = now();
      const everyType = types.every((type) => type.checked);
      let marked = false;
      box.querySelectorAll('[data-acc-job]').forEach((button) => {
        const job = button.dataset.accJob;
        const on = !marked && (mode.value === 'usual' ? job === 'usual' : job !== 'usual' && everyType && jobKeys(job) === all);
        marked = marked || on;
        button.setAttribute('aria-pressed', on ? 'true' : 'false');
      });
    };
    const usual = () => {
      mode.value = 'usual';
      setOff([]);
      const keys = data.usual[level()] || [];
      rows.flatMap(ticks).forEach((tick) => { tick.checked = keys.includes(tick.value); });
    };
    box.addEventListener('click', (event) => {
      const button = event.target.closest('button');
      if (!button) return;
      if (button.dataset.accJob === 'usual') {
        usual();
      } else if (button.dataset.accJob) {
        mode.value = 'own';
        setOff([]);
        rows.forEach((row) => setRow(row, data.jobs[button.dataset.accJob][row.dataset.accArea] || 'none'));
      } else if (button.dataset.accAll) {
        mode.value = 'own';
        button.closest('.acc-group').querySelectorAll('[data-acc-area]').forEach((row) => setRow(row, button.dataset.accAll));
      } else if ('accStep' in button.dataset) {
        box.querySelectorAll('[data-acc-step]').forEach((step) => step.setAttribute('aria-selected', step === button ? 'true' : 'false'));
        box.querySelectorAll('[data-acc-page]').forEach((page) => {
          page.hidden = page.dataset.accPage === 'areas' ? button.dataset.accStep === '0' : page.dataset.accPage !== button.dataset.accStep;
        });
        return;
      } else if ('accAlltypes' in button.dataset) {
        setOff([]);
      } else if ('accMore' in button.dataset) {
        const rights = button.parentNode.querySelector('.acc-rights');
        rights.hidden = !rights.hidden;
        button.setAttribute('aria-expanded', rights.hidden ? 'false' : 'true');
        return;
      } else {
        return;
      }
      const copy = box.querySelector('[data-acc-copy]');
      if (copy) copy.value = '';
      show();
    });
    box.addEventListener('change', (event) => {
      const input = event.target;
      if (input.matches('[data-acc-copy]')) {
        if (!input.value) return;
        mode.value = 'own';
        const keys = data.copy[input.value] || [];
        setOff(data.copyOff[input.value] || []);
        rows.flatMap(ticks).forEach((tick) => { tick.checked = keys.includes(tick.value); });
      } else if (input.type === 'radio') {
        mode.value = 'own';
        setRow(input.closest('[data-acc-area]'), input.value);
      } else if (input.name === 'voucher_types[]') {
        mode.value = 'own';
      } else if (input.type === 'checkbox') {
        mode.value = 'own';
        // Nothing works in an area that cannot be opened.
        const first = ticks(input.closest('[data-acc-area]'));
        if (input.checked) first[0].checked = true;
        else if (input === first[0]) first.forEach((tick) => { tick.checked = false; });
      }
      show();
    });
    if (levelPick) levelPick.addEventListener('change', () => {
      box.querySelector('[data-acc-levelname]').textContent = levelPick.selectedOptions[0].textContent;
      if (mode.value === 'usual') { usual(); show(); }
    });
    show();
  };
  document.addEventListener('DOMContentLoaded', () => document.querySelectorAll('[data-acc]').forEach(start));
})();
</script>
HTML;
}
