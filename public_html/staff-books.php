<?php
declare(strict_types=1);
require_once __DIR__ . '/../app/bootstrap.php';

// Accounting home for staff when the Work Portal has its own site: the client
// books this staff member may work on (assigned to them, or granted by an
// admin), each opening admin/client-books.php.
require_staff_or_admin();
$user = current_user();
if ((string) ($user['role'] ?? '') !== 'staff') {
    redirect(role_home_path($user));
}

$staffId = (int) ($user['id'] ?? 0);
$granted = staff_accounting_client_ids($staffId);
$where = 'cp.assigned_staff_user_id = ?';
$params = [$staffId];
if ($granted !== []) {
    $where .= ' OR cp.id IN (' . implode(',', array_fill(0, count($granted), '?')) . ')';
    $params = array_merge($params, $granted);
}
$booksSql = client_books_company_sql('cp');
$stmt = db()->prepare('SELECT cp.*, c.code AS books_code FROM client_profiles cp
    LEFT JOIN companies c ON c.id = ' . $booksSql . '
    WHERE (' . $where . ') AND cp.is_active = 1 AND ' . $booksSql . ' > 0
    ORDER BY cp.organization_name');
$stmt->execute($params);
$clients = array_values(array_filter(
    $stmt->fetchAll(),
    static fn (array $client): bool => client_books_access_level($client) !== ''
));

$pageTitle = 'My client books';
include __DIR__ . '/../app/views/partials/header.php';
?>

<section class="section portal-selector-page">
    <div class="container portal-directory">
        <section class="portal-company-section" aria-labelledby="staff-books-title">
            <div class="portal-section-heading">
                <div>
                    <span class="portal-section-label">Accounting</span>
                    <h2 id="staff-books-title">My client books</h2>
                </div>
                <p>You enter, approve and post entries in these books yourself.</p>
            </div>

            <?php if ($clients === []): ?>
                <div class="portal-empty-state">
                    <span class="portal-icon-shell portal-icon-shell-neutral" aria-hidden="true"><?= icon('companies') ?></span>
                    <h2>No client books yet</h2>
                    <p>No connected client is assigned to you. Ask your administrator to give you access.</p>
                    <a class="button portal-company-action" href="<?= e(url('logout.php')) ?>">Log out</a>
                </div>
            <?php else: ?>
                <div class="portal-company-grid">
                    <?php foreach ($clients as $client): ?>
                        <a class="card portal-company-card" href="<?= e(url('admin/client-books.php?client=' . (int) $client['id'])) ?>">
                            <div class="portal-card-topline">
                                <span class="portal-icon-shell portal-icon-shell-neutral" aria-hidden="true"><?= icon('companies') ?></span>
                                <span class="portal-type-pill">Client</span>
                            </div>
                            <div class="portal-card-content">
                                <p class="portal-company-code"><?= e((string) ($client['books_code'] ?? '')) ?></p>
                                <h3><?= e((string) ($client['organization_name'] ?? 'Client')) ?></h3>
                            </div>
                            <div class="portal-card-footer">
                                <span class="button portal-company-action portal-company-action-secondary">
                                    <span>Open books</span>
                                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12h14M13 6l6 6-6 6"/></svg>
                                </span>
                            </div>
                        </a>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>
    </div>
</section>

<?php include __DIR__ . '/../app/views/partials/footer.php'; ?>
