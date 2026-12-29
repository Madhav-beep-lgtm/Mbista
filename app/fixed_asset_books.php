<?php
declare(strict_types=1);

/**
 * Fixed assets in the books against fixed assets in the register.
 *
 * The register learns about an asset from a journal's asset details. An amount
 * that reached a fixed asset account any other way (opening balance, payment,
 * purchase, import, an old journal) is in the Trial Balance and nowhere in the
 * register. This file finds those amounts and adds the asset to the register.
 * Adding never writes a voucher: the money is in the books already.
 */

const FAB_ASSET_GROUP = '/fixed\s*asset|property|plant\s*(and|&)|\bppe\b|tangible\s*asset|capital\s*work/i';
const FAB_ASSET_NAME = '/furniture|fixture|vehicle|machin|computer|laptop|printer|equipment|building|\bland\b|motor|\bcar\b|\bbike\b|scooter|generator|air\s*condition|software|office\s*decor/i';
const FAB_CONTRA_NAME = '/accumulat|depreciation|amorti[sz]ation|impairment/i';

function fab_schema(): void
{
    if (table_exists('fixed_asset_book_links') || !table_exists('fixed_assets')) {
        return;
    }
    db()->exec("CREATE TABLE IF NOT EXISTS fixed_asset_book_links (
        asset_id INT UNSIGNED NOT NULL PRIMARY KEY,
        company_id INT UNSIGNED NOT NULL,
        ledger_id INT UNSIGNED NOT NULL,
        voucher_id INT UNSIGNED NULL,
        amount DECIMAL(18,2) NOT NULL DEFAULT 0.00,
        accumulated DECIMAL(18,2) NOT NULL DEFAULT 0.00,
        created_by INT UNSIGNED NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_fab_company (company_id, ledger_id),
        FOREIGN KEY (asset_id) REFERENCES fixed_assets(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

function fab_ready(): bool
{
    return table_exists('fixed_asset_book_links');
}

/** Assets whose cost reached the books without an FA-ACQ voucher: by journal details, or added from the books. */
function fab_posted_elsewhere(int $companyId): array
{
    $ids = [];
    if (fab_ready()) {
        $stmt = db()->prepare('SELECT asset_id FROM fixed_asset_book_links WHERE company_id = ?');
        $stmt->execute([$companyId]);
        $ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }
    if (table_exists('fixed_asset_journals')) {
        $stmt = db()->prepare('SELECT payload FROM fixed_asset_journals WHERE company_id = ? AND applied = 1');
        $stmt->execute([$companyId]);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $payload) {
            $data = json_decode((string) $payload, true);
            foreach ((array) ($data['events'] ?? [$data]) as $event) {
                if (($event['operation'] ?? '') === 'acquisition' && !empty($event['asset_id'])) {
                    $ids[] = (int) $event['asset_id'];
                }
            }
        }
    }

    return array_values(array_unique($ids));
}

/**
 * The company's fixed asset accounts. Each row has kind 'cost' or 'contra'
 * (accumulated depreciation), and marked: whether the account or a group above
 * it is ticked "Fixed Asset".
 */
function fab_accounts(int $companyId): array
{
    $stmt = db()->prepare('SELECT id, parent_group_id, name, master_key, is_fixed_asset, is_cash_or_bank FROM ledger_groups WHERE company_id = ?');
    $stmt->execute([$companyId]);
    $groups = array_column($stmt->fetchAll(PDO::FETCH_ASSOC), null, 'id');
    $stmt = db()->prepare("SELECT purpose, ledger_id FROM asset_ledger_mappings WHERE company_id = ? AND purpose IN ('ppe_cost','cwip','rou_asset','accumulated_depreciation','accumulated_amortization','accumulated_impairment')");
    $stmt->execute([$companyId]);
    $mapped = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $mapped[(int) $row['ledger_id']] = str_starts_with((string) $row['purpose'], 'accumulated') ? 'contra' : 'cost';
    }

    $stmt = db()->prepare("SELECT id, code, name, group_id, is_fixed_asset, status FROM ledgers WHERE company_id = ? AND type = 'asset' ORDER BY code, name");
    $stmt->execute([$companyId]);
    $accounts = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $ledger) {
        $id = (int) $ledger['id'];
        $marked = (bool) $ledger['is_fixed_asset'];
        $path = [];
        $cash = false;
        for ($groupId = (int) $ledger['group_id'], $depth = 0; $depth < 12 && isset($groups[$groupId]); $depth++) {
            $group = $groups[$groupId];
            $marked = $marked || (bool) $group['is_fixed_asset'];
            $cash = $cash || (bool) $group['is_cash_or_bank'];
            $path[] = (string) $group['name'];
            $groupId = (int) $group['parent_group_id'];
        }
        $nonCurrent = ($groups[(int) $ledger['group_id']]['master_key'] ?? '') === 'non_current_asset';
        $looksLike = preg_match(FAB_ASSET_GROUP, implode(' / ', $path)) || ($nonCurrent && preg_match(FAB_ASSET_NAME, $ledger['name'] . ' / ' . implode(' / ', $path)));
        if ($cash || (!$marked && !isset($mapped[$id]) && !$looksLike)) {
            continue;
        }
        $accounts[$id] = $ledger + [
            'marked' => $marked,
            'own_mark' => (bool) $ledger['is_fixed_asset'] || (bool) ($groups[(int) $ledger['group_id']]['is_fixed_asset'] ?? false),
            'group_name' => $path[0] ?? '',
            'kind' => $mapped[$id] ?? (preg_match(FAB_CONTRA_NAME, (string) $ledger['name']) ? 'contra' : 'cost'),
        ];
    }

    return $accounts;
}

/** Register cost per ledger, for assets still held. */
function fab_register_cost(int $companyId): array
{
    $stmt = db()->prepare('SELECT * FROM asset_ledger_mappings WHERE company_id = ? ORDER BY id');
    $stmt->execute([$companyId]);
    $map = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $scopeId = $row['scope'] === 'asset' ? (int) $row['asset_id'] : ($row['scope'] === 'category' ? (int) $row['category_id'] : 0);
        $map[$row['scope']][$scopeId][$row['purpose']] ??= (int) $row['ledger_id'];
    }
    $stmt = db()->prepare("SELECT * FROM fixed_assets WHERE company_id = ? AND status NOT IN ('disposed','held_for_sale')");
    $stmt->execute([$companyId]);
    $cost = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $asset) {
        $purpose = ['cwip' => 'cwip', 'rou' => 'rou_asset'][$asset['asset_class']] ?? 'ppe_cost';
        $ledgerId = $map['asset'][(int) $asset['id']][$purpose] ?? $map['category'][(int) $asset['category_id']][$purpose] ?? $map['global'][0][$purpose] ?? 0;
        $cost[$ledgerId] = ($cost[$ledgerId] ?? 0) + (float) $asset['cost'] + (float) $asset['directly_attributable_cost'] + (float) $asset['restoration_provision'];
    }

    return $cost;
}

/**
 * Every fixed asset account with its Trial Balance amount, the amount in the
 * register, and what is missing. Also the accumulated depreciation totals.
 */
function fab_compare(int $companyId, string $yearStart, string $yearEnd): array
{
    require_once __DIR__ . '/reports_engine.php';
    $accounts = fab_accounts($companyId);
    $register = fab_register_cost($companyId);
    $to = max(date('Y-m-d'), $yearEnd);
    $balance = [];
    foreach (rc_ledger_balances($companyId, $yearStart !== '' ? $yearStart : $to, $to) as $row) {
        $balance[(int) $row['id']] = round((float) $row['closing_net'], 2);
    }
    $out = ['rows' => [], 'missing' => 0.0, 'missing_count' => 0, 'books_depreciation' => 0.0];
    foreach ($accounts as $id => $account) {
        $books = $balance[$id] ?? 0.0;
        if ($account['kind'] === 'contra') {
            $out['books_depreciation'] -= $books;
            continue;
        }
        $held = round($register[$id] ?? 0.0, 2);
        $gap = round($books - $held, 2);
        $out['rows'][$id] = $account + ['books' => $books, 'register' => $held, 'gap' => $gap];
        if ($gap > 0.01) {
            $out['missing'] += $gap;
            $out['missing_count']++;
        }
    }
    uasort($out['rows'], static fn(array $a, array $b): int => [$b['gap'] > 0.01, abs($b['gap']), abs($b['books'])] <=> [$a['gap'] > 0.01, abs($a['gap']), abs($a['books'])]);

    return $out;
}

/** Posted debits in one asset account, to pick an asset from. used: already in the register. */
function fab_debits(int $companyId, int $ledgerId): array
{
    $used = [];
    if (fab_ready()) {
        $stmt = db()->prepare('SELECT voucher_id, SUM(amount) FROM fixed_asset_book_links WHERE company_id = ? AND voucher_id IS NOT NULL GROUP BY voucher_id');
        $stmt->execute([$companyId]);
        $used = array_map('floatval', $stmt->fetchAll(PDO::FETCH_KEY_PAIR));
    }
    $hasJournals = table_exists('fixed_asset_journals');
    $stmt = db()->prepare("SELECT v.id, v.voucher_no, v.voucher_date, v.narration, v.source_type, SUM(e.amount) AS amount" . ($hasJournals ? ', MAX(COALESCE(j.applied, 0)) AS by_journal' : ', 0 AS by_journal') . '
        FROM voucher_entries e INNER JOIN vouchers v ON v.id = e.voucher_id' . ($hasJournals ? ' LEFT JOIN fixed_asset_journals j ON j.voucher_id = v.id' : '') . "
        WHERE v.company_id = ? AND e.ledger_id = ? AND e.entry_type = 'debit' AND v.status = 'posted'
        GROUP BY v.id, v.voucher_no, v.voucher_date, v.narration, v.source_type ORDER BY v.voucher_date DESC, v.id DESC LIMIT 200");
    $stmt->execute([$companyId, $ledgerId]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$row) {
        $byRegister = (int) $row['by_journal'] === 1 || preg_match('/^(fixed_asset_|asset_|lease_)/', (string) $row['source_type']);
        $row['left'] = $byRegister ? 0.0 : max(0.0, round((float) $row['amount'] - ($used[(int) $row['id']] ?? 0), 2));
    }

    return $rows;
}

/** The next free code: FA-0001, FA-0002 and so on. */
function fab_next_code(int $companyId): string
{
    $stmt = db()->prepare("SELECT asset_code FROM fixed_assets WHERE company_id = ? AND asset_code REGEXP '^FA-[0-9]+$'");
    $stmt->execute([$companyId]);
    $last = 0;
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $code) {
        $last = max($last, (int) substr((string) $code, 3));
    }

    return 'FA-' . str_pad((string) ($last + 1), 4, '0', STR_PAD_LEFT);
}

/** The account to suggest for depreciation: the one used last, or one with a fitting name. */
function fab_default_ledger(int $companyId, string $purpose): int
{
    $stmt = db()->prepare("SELECT m.ledger_id FROM asset_ledger_mappings m INNER JOIN ledgers l ON l.id = m.ledger_id AND l.company_id = m.company_id AND l.status = 'active' WHERE m.company_id = ? AND m.purpose = ? ORDER BY m.scope = 'global' DESC, m.id DESC LIMIT 1");
    $stmt->execute([$companyId, $purpose]);
    if ($id = (int) $stmt->fetchColumn()) {
        return $id;
    }
    $sql = $purpose === 'accumulated_depreciation'
        ? "type = 'asset' AND name LIKE '%accumulat%' AND name LIKE '%depr%'"
        : "type = 'expense' AND name LIKE '%depreciation%'";
    $stmt = db()->prepare("SELECT id FROM ledgers WHERE company_id = ? AND status = 'active' AND $sql ORDER BY id LIMIT 1");
    $stmt->execute([$companyId]);

    return (int) $stmt->fetchColumn();
}

/** A chosen account, or a new one when "create it for me" was chosen (value 0). */
function fab_depreciation_ledger(int $companyId, string $purpose, int $chosen, int $costGroupId): int
{
    $type = $purpose === 'accumulated_depreciation' ? 'asset' : 'expense';
    if ($chosen > 0) {
        $stmt = db()->prepare("SELECT type FROM ledgers WHERE id = ? AND company_id = ? AND status = 'active'");
        $stmt->execute([$chosen, $companyId]);
        if ($stmt->fetchColumn() !== $type) {
            throw new RuntimeException($type === 'asset' ? 'The accumulated depreciation account must be an asset account.' : 'The depreciation expense account must be an expense account.');
        }

        return $chosen;
    }
    if ($found = fab_default_ledger($companyId, $purpose)) {
        return $found;
    }
    $groupId = $costGroupId;
    if ($type === 'expense') {
        $stmt = db()->prepare("SELECT id FROM ledger_groups WHERE company_id = ? AND is_active = 1 AND master_key = 'indirect_expense' ORDER BY parent_group_id IS NOT NULL, id LIMIT 1");
        $stmt->execute([$companyId]);
        $groupId = (int) $stmt->fetchColumn();
    }
    if ($groupId <= 0) {
        throw new RuntimeException('Create a ' . ($type === 'asset' ? 'accumulated depreciation' : 'depreciation expense') . ' account first, then choose it here.');
    }
    db()->prepare("INSERT INTO ledgers (company_id, group_id, code, name, type, is_system, status) VALUES (?, ?, ?, ?, ?, 0, 'active')")
        ->execute([$companyId, $groupId, coa_next_ledger_code($companyId, $groupId, null, $type), $type === 'asset' ? 'Accumulated Depreciation' : 'Depreciation Expense', $type]);

    return (int) db()->lastInsertId();
}

/** The asset part of both forms, checked. $cost is the amount before VAT. */
function fab_read_asset(array $input, float $cost): array
{
    $method = ($input['method'] ?? '') === 'diminishing_balance' ? 'diminishing_balance' : 'straight_line';
    $years = round((float) ($input['life_years'] ?? 0), 2);
    $rate = round((float) ($input['rate'] ?? 0), 3);
    $asset = [
        'code' => trim((string) ($input['code'] ?? '')),
        'name' => trim((string) ($input['name'] ?? '')),
        'method' => $method,
        'residual' => round((float) ($input['residual'] ?? 0), 2),
        'purchase_date' => (string) fa_valid_date($input['purchase_date'] ?? ''),
        'start_date' => (string) fa_valid_date($input['start_date'] ?? ''),
    ];
    if ($asset['name'] === '' || mb_strlen($asset['name']) > 190 || $asset['code'] === '' || mb_strlen($asset['code']) > 80) {
        throw new RuntimeException('Enter the asset code and name.');
    }
    if ($cost <= 0) {
        throw new RuntimeException('Enter the cost of the asset.');
    }
    if ($asset['purchase_date'] === '') {
        throw new RuntimeException('Enter the purchase date.');
    }
    $asset['start_date'] = $asset['start_date'] !== '' ? $asset['start_date'] : $asset['purchase_date'];
    if ($asset['start_date'] < $asset['purchase_date']) {
        throw new RuntimeException('Depreciation cannot start before the purchase date.');
    }
    if ($method === 'straight_line') {
        $asset['life_months'] = (int) round($years * 12);
        if ($asset['life_months'] < 1 || $asset['life_months'] > 1200) {
            throw new RuntimeException('Enter how many years the asset will be used.');
        }
        $asset['rate'] = round(1200 / $asset['life_months'], 3);
        // The journal check allows a rate up to 100% a year.
        if ($asset['rate'] > 100) {
            throw new RuntimeException('Useful life must be at least one year.');
        }
    } else {
        if ($rate <= 0 || $rate > 100) {
            throw new RuntimeException('Enter the yearly depreciation rate, between 0 and 100%.');
        }
        $asset['rate'] = $rate;
        $asset['life_months'] = max(12, min(1200, (int) round(1200 / $rate)));
    }
    if ($asset['residual'] < 0 || $asset['residual'] >= $cost) {
        throw new RuntimeException('Scrap value must be less than the cost.');
    }

    return $asset;
}

/** A cost account of this company; ticks "Fixed Asset" on it when nobody has. */
function fab_cost_ledger(int $companyId, int $ledgerId): array
{
    $stmt = db()->prepare("SELECT l.*, COALESCE(g.is_fixed_asset, 0) AS group_mark FROM ledgers l LEFT JOIN ledger_groups g ON g.id = l.group_id WHERE l.id = ? AND l.company_id = ? AND l.type = 'asset' AND l.status = 'active'");
    $stmt->execute([$ledgerId, $companyId]);
    $ledger = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$ledger) {
        throw new RuntimeException('Choose the asset account.');
    }
    if (!$ledger['is_fixed_asset'] && !$ledger['group_mark']) {
        db()->prepare('UPDATE ledgers SET is_fixed_asset = 1 WHERE id = ? AND company_id = ?')->execute([$ledgerId, $companyId]);
    }

    return $ledger;
}

/** Puts an asset that is already in the books into the register. No voucher is written. */
function fab_add_from_books(int $companyId, array $input, float $gap, int $userId): int
{
    if (!fab_ready()) {
        throw new RuntimeException('Run the deployment once more, then try again.');
    }
    $cost = round((float) ($input['cost'] ?? 0), 2);
    $asset = fab_read_asset($input, $cost);
    $used = round((float) ($input['accumulated'] ?? 0), 2);
    if ($cost > $gap + 0.01) {
        throw new RuntimeException('Only ' . number_format(max(0, $gap), 2) . ' of this account is not in the register yet.');
    }
    if ($used < 0 || $used > $cost - $asset['residual'] + 0.001) {
        throw new RuntimeException('Depreciation already charged cannot be more than the cost less the scrap value.');
    }
    if ($asset['purchase_date'] > date('Y-m-d')) {
        throw new RuntimeException('The purchase date is in the future.');
    }
    $voucherId = (int) ($input['voucher_id'] ?? 0);

    db()->beginTransaction();
    try {
        db()->prepare('SELECT id FROM companies WHERE id = ? FOR UPDATE')->execute([$companyId]);
        $stmt = db()->prepare('SELECT 1 FROM fixed_assets WHERE company_id = ? AND asset_code = ?');
        $stmt->execute([$companyId, $asset['code']]);
        if ($stmt->fetchColumn()) {
            throw new RuntimeException('Asset code ' . $asset['code'] . ' is already used.');
        }
        $ledger = fab_cost_ledger($companyId, (int) ($input['ledger_id'] ?? 0));
        if ($voucherId > 0) {
            $stmt = db()->prepare('SELECT 1 FROM voucher_entries e INNER JOIN vouchers v ON v.id = e.voucher_id WHERE v.id = ? AND v.company_id = ? AND e.ledger_id = ?');
            $stmt->execute([$voucherId, $companyId, (int) $ledger['id']]);
            $voucherId = $stmt->fetchColumn() ? $voucherId : 0;
        }
        $ledgers = ['ppe_cost' => (int) $ledger['id']];
        foreach (['accumulated_depreciation' => 'accumulated_ledger', 'depreciation_expense' => 'expense_ledger'] as $purpose => $field) {
            $ledgers[$purpose] = fab_depreciation_ledger($companyId, $purpose, (int) ($input[$field] ?? 0), (int) $ledger['group_id']);
        }
        if ($ledgers['accumulated_depreciation'] === $ledgers['ppe_cost']) {
            throw new RuntimeException('Accumulated depreciation needs its own account, not the asset account.');
        }
        $carrying = round($cost - $used, 2);
        db()->prepare("INSERT INTO fixed_assets (company_id, asset_code, name, purchase_date, available_for_use_date, depreciation_start_date, cost, accumulated_depreciation, carrying_amount, residual_value, useful_life_months, depreciation_method, diminishing_rate_pct, status, created_by) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)")
            ->execute([$companyId, $asset['code'], $asset['name'], $asset['purchase_date'], $asset['purchase_date'], $asset['start_date'], $cost, $used, $carrying, $asset['residual'], $asset['life_months'], $asset['method'], $asset['rate'], $carrying <= $asset['residual'] + 0.005 ? 'fully_depreciated' : 'active', $userId ?: null]);
        $assetId = (int) db()->lastInsertId();
        foreach ($ledgers as $purpose => $id) {
            db()->prepare("INSERT INTO asset_ledger_mappings (company_id, scope, asset_id, purpose, ledger_id, created_by) VALUES (?, 'asset', ?, ?, ?, ?)")->execute([$companyId, $assetId, $purpose, $id, $userId ?: null]);
        }
        db()->prepare('INSERT INTO fixed_asset_book_links (asset_id, company_id, ledger_id, voucher_id, amount, accumulated, created_by) VALUES (?,?,?,?,?,?,?)')
            ->execute([$assetId, $companyId, (int) $ledger['id'], $voucherId ?: null, $cost, $used, $userId ?: null]);
        db()->commit();
    } catch (Throwable $error) {
        if (db()->inTransaction()) {
            db()->rollBack();
        }
        throw $error;
    }
    log_activity('fixed_asset', $assetId, 'added_from_books', $asset['code'] . ' ' . $asset['name'] . ' added from ' . $ledger['name'] . ', ' . number_format($cost, 2) . '. No voucher was written.', $userId);

    return $assetId;
}

/**
 * A new purchase, turned into a filled-in journal: the person checks it on the
 * journal page and saves it there, so approval, bills and cost centres work as
 * they do for every other voucher. Nothing is posted here.
 */
function fab_journal_input(int $companyId, array $input, array $credit, ?int $partyId): array
{
    $cost = round((float) ($input['cost'] ?? 0), 2);
    $vat = round((float) ($input['vat'] ?? 0), 2);
    $asset = fab_read_asset($input, $cost);
    if ($vat < 0) {
        throw new RuntimeException('VAT cannot be negative.');
    }
    db()->beginTransaction();
    try {
        $ledger = fab_cost_ledger($companyId, (int) ($input['ledger_id'] ?? 0));
        $accumulated = fab_depreciation_ledger($companyId, 'accumulated_depreciation', (int) ($input['accumulated_ledger'] ?? 0), (int) $ledger['group_id']);
        $expense = fab_depreciation_ledger($companyId, 'depreciation_expense', (int) ($input['expense_ledger'] ?? 0), 0);
        db()->commit();
    } catch (Throwable $error) {
        if (db()->inTransaction()) {
            db()->rollBack();
        }
        throw $error;
    }
    $centre = 'General';
    $lines = [['debit', (int) $ledger['id'], $cost, $asset['name']]];
    if ($vat > 0) {
        $vatLedger = (int) ($input['vat_ledger'] ?? 0);
        $stmt = db()->prepare("SELECT 1 FROM ledgers WHERE id = ? AND company_id = ? AND status = 'active'");
        $stmt->execute([$vatLedger, $companyId]);
        if (!$stmt->fetchColumn()) {
            throw new RuntimeException('Choose the VAT account, or leave VAT empty.');
        }
        $lines[] = ['debit', $vatLedger, $vat, 'VAT on ' . $asset['name']];
    }
    $lines[] = ['credit', (int) $credit['id'], round($cost + $vat, 2), $asset['name']];
    $event = [
        'operation' => 'acquisition', 'asset_id' => 0, 'code' => $asset['code'], 'name' => $asset['name'],
        'journal_line' => 0, 'credit_line' => count($lines) - 1, 'amount' => $cost,
        'method' => $asset['method'], 'rate' => $asset['rate'], 'life_months' => $asset['life_months'], 'residual' => $asset['residual'], 'start_date' => $asset['start_date'],
        'cost_ledger' => (int) $ledger['id'], 'counter_ledger' => (int) $credit['id'], 'accumulated_ledger' => $accumulated, 'expense_ledger' => $expense,
    ];
    db()->beginTransaction();
    try {
        faj_bundle_plan($companyId, $event, $asset['purchase_date']);
    } finally {
        db()->rollBack();
    }
    $bill = mb_substr(trim((string) ($input['bill_no'] ?? '')), 0, 120);

    return [
        'voucher_type' => 'journal', 'voucher_date' => $asset['purchase_date'], 'posting_date' => $asset['purchase_date'],
        'party_id' => (int) $partyId, 'reference_no' => $bill,
        'narration' => 'Bought ' . $asset['name'] . ' (' . $asset['code'] . ')' . ($bill !== '' ? ', bill ' . $bill : ''),
        'entry_type' => array_column($lines, 0), 'ledger_id' => array_column($lines, 1), 'amount' => array_column($lines, 2), 'memo' => array_column($lines, 3),
        'line_cost_centre' => array_fill(0, count($lines), $centre), 'cost_centre' => $centre,
        'asset_payload' => json_encode($event, JSON_THROW_ON_ERROR), 'asset_event_index' => 0, 'asset_fields' => $event,
    ];
}

/** A voucher put money into a fixed asset account without asset details: what to tell the person, or ''. */
function fab_voucher_notice(int $companyId, int $voucherId): string
{
    if ($voucherId <= 0 || !company_module_enabled('fixed_assets', $companyId) || faj_link($voucherId)) {
        return '';
    }
    $stmt = db()->prepare("SELECT ledger_id FROM voucher_entries WHERE voucher_id = ? AND entry_type = 'debit'");
    $stmt->execute([$voucherId]);
    $ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    foreach ($ids === [] ? [] : fab_accounts($companyId) as $id => $account) {
        if ($account['kind'] === 'cost' && in_array($id, $ids, true)) {
            return 'This voucher adds to the fixed asset account ' . $account['name'] . '. Once it is posted, open Fixed Assets and add the asset to the register.';
        }
    }

    return '';
}
