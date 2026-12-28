<?php
declare(strict_types=1);
require_once __DIR__ . '/../app/bootstrap.php';

// "Open books" on the admin site links here as portal.php?open=<company id>.
// Not signed in here yet: remember the company through the sign-in (the
// session keeps it; sign-in sends an admin back to this page).
$openCompanyId = (int) ($_GET['open'] ?? 0);
if ($openCompanyId > 0 && !current_user()) {
    $_SESSION['portal_open_company'] = $openCompanyId;
}

require_admin();

if ($openCompanyId <= 0 && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    $openCompanyId = (int) ($_SESSION['portal_open_company'] ?? 0);
}
unset($_SESSION['portal_open_company']);

// Opening books changes state, so it goes through the same POST (with CSRF)
// as the list below: a tiny page that submits itself.
if ($openCompanyId > 0 && $_SERVER['REQUEST_METHOD'] !== 'POST' && user_can_access_company($openCompanyId)) {
    $openCompany = company_by_id($openCompanyId);
    ?><!DOCTYPE html>
<html lang="en"><head><meta charset="utf-8"><title>Opening books…</title></head>
<body style="font-family:system-ui,sans-serif;padding:40px">
<form id="openBooks" method="post" action="<?= e(url('portal.php?choose=1')) ?>">
    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
    <input type="hidden" name="company_id" value="<?= $openCompanyId ?>">
    <p>Opening the books of <strong><?= e((string) ($openCompany['name'] ?? 'this company')) ?></strong>…</p>
    <button type="submit">Open books</button>
</form>
<script>document.getElementById('openBooks').submit();</script>
</body></html><?php
    exit;
}

// The Platform Admin chooses from the Companies list now, which says what each
// company IS and carries the clients under it. Forwarded here rather than
// rewired at every caller: role_home_path(), the PIN pages and half a dozen
// redirects all point at this file, and they should all keep working.
//
// Every other admin keeps this screen — for them it is still the only way in.
// Once the Platform has its own site (admin.mbca.com.np) the Super Admin stays
// here and picks a company like everyone else, client companies included.
if (user_is_super_admin() && site_url('admin') === site_url('account')) {
    redirect('platform/index.php');
}

if (current_company() && user_can_access_company(current_company_id()) && !isset($_GET['choose'])) {
    redirect('admin/index.php');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $companyId = (int) ($_POST['company_id'] ?? 0);
    handle_company_switch($companyId, 'portal.php');
}

// Signing in to accounting goes straight into the books: the admin's own
// company, else the firm's, else the first one they may open. The list below
// stays for switching ("All companies", portal.php?choose=1).
if ($_SERVER['REQUEST_METHOD'] !== 'POST' && !isset($_GET['choose']) && site_url('admin') !== site_url('account')) {
    // The Super Admin starts in the firm's own books; everyone else in their company.
    $homeOwn = (int) (current_user()['company_id'] ?? 0);
    $homeFirm = (int) (company_by_code('MBAACA')['id'] ?? 0);
    $homeCandidates = array_filter(user_is_super_admin() ? [$homeFirm, $homeOwn] : [$homeOwn, $homeFirm]);
    foreach (authorized_companies() as $homeCompany) {
        if ((int) ($homeCompany['is_client_company'] ?? 0) === 0) {
            $homeCandidates[] = (int) $homeCompany['id'];
        }
    }
    foreach (array_unique($homeCandidates) as $homeCompanyId) {
        if (user_can_access_company($homeCompanyId)) {
            handle_company_switch($homeCompanyId, 'portal.php?choose=1');
        }
    }
}

$authorizedCompanies = authorized_companies();
$authorizedById = [];
foreach ($authorizedCompanies as $authorizedCompany) {
    $authorizedById[(int) $authorizedCompany['id']] = $authorizedCompany;
}
$canOpen = static fn (?array $company): bool => $company !== null && isset($authorizedById[(int) $company['id']]);

$companies = array_values(array_filter($authorizedCompanies, static fn (array $c): bool => (int) ($c['is_client_company'] ?? 0) === 0));
// Client companies keeping their books here. The Super Admin reaches them from
// this list now that the Platform's company list lives on the admin site.
$clientCompanies = user_is_super_admin()
    ? array_values(array_filter($authorizedCompanies, static fn (array $c): bool => (int) ($c['is_client_company'] ?? 0) === 1))
    : [];

$mbistaCompany = company_by_code('MBAACA');
$altioraCompany = company_by_code('AGHPL');
if (!$canOpen($mbistaCompany)) {
    $mbistaCompany = null;
}
if (!$canOpen($altioraCompany)) {
    $altioraCompany = null;
}

$featuredIds = array_filter([
    (int) ($mbistaCompany['id'] ?? 0),
    (int) ($altioraCompany['id'] ?? 0),
]);
$otherCompanies = array_values(array_filter(
    $companies,
    static fn (array $company): bool => !in_array((int) $company['id'], $featuredIds, true)
));

include __DIR__ . '/../app/views/partials/header.php';
?>

<section class="section portal-selector-page">
    <div class="container portal-directory">
        <?php if ($mbistaCompany || $altioraCompany): ?>
            <section class="portal-company-section portal-company-section-featured" aria-labelledby="primary-workspaces-title">
                <div class="portal-section-heading">
                    <div>
                        <span class="portal-section-label">Primary access</span>
                        <h2 id="primary-workspaces-title">Administration workspaces</h2>
                    </div>
                    <p>Select a workspace to continue securely.</p>
                </div>

                <div class="portal-company-grid portal-company-grid-featured">
                    <?php if ($mbistaCompany): ?>
                        <form method="post" class="card portal-company-card portal-company-card-gold">
                            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                            <input type="hidden" name="company_id" value="<?= e((int) $mbistaCompany['id']) ?>">

                            <div class="portal-card-topline">
                                <span class="portal-icon-shell portal-icon-shell-gold" aria-hidden="true"><?= icon('admin') ?></span>
                                <span class="portal-type-pill portal-type-pill-gold">Superadmin portal</span>
                            </div>

                            <div class="portal-card-content">
                                <p class="portal-company-code"><?= e($mbistaCompany['code']) ?></p>
                                <h3><?= e($mbistaCompany['name']) ?></h3>
                                <p class="portal-card-description">Manage the M.Bista &amp; Associates workspace and continue to Altiora Global Holdings from its dashboard.</p>
                            </div>

                            <div class="portal-card-footer">
                                <button type="submit" class="button portal-company-action">
                                    <span>Open M.Bista</span>
                                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12h14M13 6l6 6-6 6"/></svg>
                                </button>
                            </div>
                        </form>
                    <?php endif; ?>

                    <?php if ($altioraCompany): ?>
                        <form method="post" class="card portal-company-card portal-company-card-blue">
                            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                            <input type="hidden" name="company_id" value="<?= e((int) $altioraCompany['id']) ?>">

                            <div class="portal-card-topline">
                                <span class="portal-icon-shell portal-icon-shell-blue" aria-hidden="true"><?= icon('companies') ?></span>
                                <span class="portal-type-pill portal-type-pill-blue">Company group</span>
                            </div>

                            <div class="portal-card-content">
                                <p class="portal-company-code"><?= e($altioraCompany['code']) ?></p>
                                <h3><?= e($altioraCompany['name']) ?></h3>
                                <p class="portal-card-description">Manage Altiora Global Holdings and its authorized subsidiaries, including EBCPL and MBTAS.</p>
                            </div>

                            <div class="portal-card-footer">
                                <button type="submit" class="button portal-company-action">
                                    <span>Open Altiora</span>
                                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12h14M13 6l6 6-6 6"/></svg>
                                </button>
                            </div>
                        </form>
                    <?php endif; ?>
                </div>
            </section>
        <?php endif; ?>

        <?php if (!empty($otherCompanies)): ?>
            <section class="portal-company-section" aria-labelledby="company-workspaces-title">
                <div class="portal-section-heading">
                    <div>
                        <span class="portal-section-label">Company directory</span>
                        <h2 id="company-workspaces-title">Other authorized workspaces</h2>
                    </div>
                    <p><?= e(count($otherCompanies)) ?> <?= count($otherCompanies) === 1 ? 'workspace' : 'workspaces' ?> available</p>
                </div>

                <div class="portal-company-grid portal-company-grid-directory">
                    <?php foreach ($otherCompanies as $company): ?>
                        <?php
                        $isSubsidiary = !empty($company['parent_company_name']);
                        ?>
                        <form method="post" class="card portal-company-card portal-company-card-neutral">
                            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                            <input type="hidden" name="company_id" value="<?= e((int) $company['id']) ?>">

                            <div class="portal-card-topline">
                                <span class="portal-icon-shell portal-icon-shell-neutral" aria-hidden="true"><?= icon($isSubsidiary ? 'companies' : 'staff') ?></span>
                                <span class="portal-type-pill"><?= $isSubsidiary ? 'Subsidiary' : 'Company' ?></span>
                            </div>

                            <div class="portal-card-content">
                                <p class="portal-company-code"><?= e($company['code']) ?></p>
                                <h3><?= e($company['name']) ?></h3>
                                <p class="portal-card-description">
                                    <?= $isSubsidiary
                                        ? 'Part of the ' . e($company['parent_company_name']) . ' group.'
                                        : 'Independent company administration workspace.' ?>
                                </p>
                            </div>

                            <div class="portal-card-footer">
                                <button type="submit" class="button portal-company-action portal-company-action-secondary">
                                    <span>Open workspace</span>
                                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12h14M13 6l6 6-6 6"/></svg>
                                </button>
                            </div>
                        </form>
                    <?php endforeach; ?>
                </div>
            </section>
        <?php endif; ?>

        <?php if ($clientCompanies !== []): ?>
            <section class="portal-company-section" aria-labelledby="client-workspaces-title">
                <div class="portal-section-heading">
                    <div>
                        <span class="portal-section-label">Client books</span>
                        <h2 id="client-workspaces-title">Client companies</h2>
                    </div>
                    <p><?= count($clientCompanies) ?> client <?= count($clientCompanies) === 1 ? 'company keeps' : 'companies keep' ?> their books here.</p>
                </div>
                <div class="portal-company-grid">
                    <?php foreach ($clientCompanies as $company): ?>
                        <form method="post" class="card portal-company-card">
                            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                            <input type="hidden" name="company_id" value="<?= e((int) $company['id']) ?>">
                            <div class="portal-card-topline">
                                <span class="portal-icon-shell portal-icon-shell-neutral" aria-hidden="true"><?= icon('companies') ?></span>
                                <span class="portal-type-pill">Client</span>
                            </div>
                            <div class="portal-card-content">
                                <p class="portal-company-code"><?= e((string) $company['code']) ?></p>
                                <h3><?= e((string) $company['name']) ?></h3>
                            </div>
                            <div class="portal-card-footer">
                                <button type="submit" class="button portal-company-action portal-company-action-secondary">
                                    <span>Open books</span>
                                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12h14M13 6l6 6-6 6"/></svg>
                                </button>
                            </div>
                        </form>
                    <?php endforeach; ?>
                </div>
            </section>
        <?php endif; ?>

        <?php if (!$mbistaCompany && !$altioraCompany && empty($companies) && $clientCompanies === []): ?>
            <div class="portal-empty-state">
                <span class="portal-icon-shell portal-icon-shell-neutral" aria-hidden="true"><?= icon('companies') ?></span>
                <h2>No organizations assigned yet</h2>
                <p>Your account is not linked to a company workspace. Ask your administrator to grant access.</p>
                <a class="button portal-company-action" href="<?= e(url('logout.php')) ?>">Log out</a>
            </div>
        <?php endif; ?>
    </div>
</section>


<?php include __DIR__ . '/../app/views/partials/footer.php'; ?>
