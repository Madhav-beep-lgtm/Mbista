<?php
$pageTitle = $pageTitle ?? 'Staff Portal';
$pageSubtitle = $pageSubtitle ?? '';
$bodyClass = trim('admin-layout admin-workspace staff-portal ' . ($bodyClass ?? ''));
$currentUser = current_user();
$headerStaffCompany = !empty($currentUser['company_id']) ? company_by_id((int) $currentUser['company_id']) : null;
remember_theme_here(current_theme());
?>
<!doctype html>
<html lang="en"<?= theme_attribute() ?>>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e($pageTitle) ?> | <?= e(app_name()) ?></title>
    <meta name="theme-color" content="<?= e(theme_bar_color()) ?>">
    <?php require __DIR__ . '/pwa_head.php'; ?>
    <link rel="icon" type="image/svg+xml" href="/assets/img/favicon.svg">
    <link rel="apple-touch-icon" href="/assets/img/favicon.svg">
    <link rel="mask-icon" href="/assets/img/favicon.svg" color="#1676A3">
    <?php require __DIR__ . '/app_styles.php'; ?>
</head>
<body class="<?= e($bodyClass) ?>" data-date-mode="<?= e(date_mode()) ?>">
<?php require __DIR__ . '/sidebar_boot.php'; ?>
<div class="admin-shell">
    <aside class="admin-sidebar" id="adminSidebar">
        <a class="brand brand-admin" href="<?= e(url('staff/index.php')) ?>">
            <?= sidebar_logo() ?>
        </a>
        <?php if ($headerStaffCompany): ?>
            <div class="admin-sidebar-context">
                <span>Current company</span>
                <strong><?= e($headerStaffCompany['name'] ?? 'Company') ?></strong>
            </div>
        <?php endif; ?>
        <nav class="admin-nav">
            <span class="admin-nav-group">Workspace</span>
            <a href="<?= e(url('staff/index.php?view=home')) ?>"><?= icon('dashboard') ?>Dashboard</a>
            <a href="<?= e(url('staff/index.php?view=clients')) ?>"><?= icon('clients') ?>My Clients</a>
            <a href="<?= e(url('staff/index.php?view=tasks')) ?>"><?= icon('tasks') ?>My Tasks</a>
            <?php if (user_can_do('messages', 'view')): ?>
                <a href="<?= e(url('admin/messages.php')) ?>"><?= icon('messages') ?>Messages</a>
            <?php endif; ?>
            <?php if (user_can_do('clients', 'view')): ?>
                <span class="admin-nav-group">Manage Clients</span>
                <a href="<?= e(url('admin/manage-clients.php')) ?>"><?= icon('clients') ?>Client Accounting</a>
            <?php endif; ?>
            <?php if (user_can_do('documents', 'view') || user_can_do('compliance', 'view')): ?>
                <span class="admin-nav-group">Documents &amp; Compliance</span>
                <?php if (user_can_do('documents', 'view')): ?>
                    <a href="<?= e(url('admin/documents.php?view=requests')) ?>"><?= icon('documents') ?>Documents</a>
                <?php endif; ?>
                <?php if (user_can_do('compliance', 'view')): ?>
                    <a href="<?= e(url('admin/compliance.php?view=deadlines')) ?>"><?= icon('compliance') ?>Compliance</a>
                <?php endif; ?>
            <?php endif; ?>
            <?php if (user_can_do('tickets', 'view')): ?>
                <span class="admin-nav-group">Communication</span>
                <a href="<?= e(url('admin/tickets.php')) ?>"><?= icon('tickets') ?>Tickets</a>
            <?php endif; ?>
            <span class="admin-nav-group">HR &amp; Time</span>
            <?php if (page_open('admin/hr.php')): ?>
            <a href="<?= e(url('admin/hr.php?view=attendance')) ?>"><?= icon('attendance') ?>Attendance</a>
            <a href="<?= e(url('admin/hr.php?view=leave')) ?>"><?= icon('leave') ?>Leave</a>
            <a href="<?= e(url('admin/hr.php?view=timesheets')) ?>"><?= icon('timesheets') ?>Timesheets</a>
            <?php endif; ?>
            <a href="<?= e(url('my-payslips.php')) ?>"><?= icon('wallet') ?>My Payslips</a>
            <span class="admin-nav-group">System</span>
            <a href="<?= e(url('staff/profile.php')) ?>"><?= icon('profile') ?>My Profile</a>
            <a href="<?= e(url('logout.php')) ?>"><?= icon('logout') ?>Logout</a>
        </nav>
    </aside>
    <section class="admin-main">
        <header class="admin-topbar">
            <?php require __DIR__ . '/sidebar_toggle.php'; ?>
            <form method="get" action="<?= e(url('search.php')) ?>" class="admin-topbar-search" role="search">
                <span class="mbw-search-glyph"><?= icon('search') ?></span>
                <label class="sr-only" for="staff-global-search">Search</label>
                <input id="staff-global-search" type="search" name="q" placeholder="Search" value="<?= e((string) ($_GET['q'] ?? '')) ?>">
                <button type="submit" aria-label="Search" title="Search"><?= icon('search') ?></button>
            </form>
            <?php if ($headerStaffCompany): ?>
                <div class="admin-context-chip" aria-label="Current staff context">
                    <span class="admin-context-icon"><?= icon('staff') ?></span>
                    <span>
                        <strong><?= e($headerStaffCompany['name'] ?? 'Company') ?></strong>
                        <small>Staff portal</small>
                    </span>
                </div>
            <?php endif; ?>
            <span class="mbw-pill tone-amber" title="Bikram Sambat (today)" style="align-self:center"><?= e(bs_format(date('Y-m-d'))) ?> BS</span>
            <div class="admin-topbar-actions">
                <form method="post" action="<?= e(url('set-date-mode.php')) ?>" style="align-self:center;margin:0">
                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="return" value="<?= e($_SERVER['REQUEST_URI'] ?? '') ?>">
                    <select name="date_mode" onchange="this.form.submit()" title="Date display: English / Nepali" style="min-height:40px;border:1px solid var(--mbw-border);border-radius:10px;background:var(--mbw-card);color:var(--mbw-heading);font-size:12px;font-weight:700;padding:4px 8px;cursor:pointer">
                        <option value="ad" <?= date_mode() === 'ad' ? 'selected' : '' ?>>AD</option>
                        <option value="bs" <?= date_mode() === 'bs' ? 'selected' : '' ?>>BS</option>
                    </select>
                </form>

                <?php include __DIR__ . '/theme_picker.php'; ?>
                <?php include __DIR__ . '/attention_bell.php'; ?>
                <a class="admin-profile-avatar" href="<?= e(url('staff/profile.php')) ?>" title="My profile" aria-label="My profile"><?= user_face((int) ($currentUser['id'] ?? 0), team_member_initials((string) ($currentUser['name'] ?? ''))) ?></a>
            </div>
        </header>
        <div class="admin-content">
            <nav class="admin-breadcrumb" aria-label="Breadcrumb"><a href="<?= e(url('staff/index.php')) ?>">Dashboard</a> <span aria-hidden="true">&#8250;</span> <strong><?= e($pageTitle) ?></strong></nav>
            <div class="cr-head page-head"><div><h2><?= e($pageTitle) ?></h2></div></div>
            <?php if ($message = flash('success')): ?>
                <div class="notice success flash-notice"><?= e($message) ?></div>
            <?php endif; ?>
            <?php if ($message = flash('error')): ?>
                <div class="notice error flash-notice"><?= e($message) ?></div>
            <?php endif; ?>
