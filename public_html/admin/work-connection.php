<?php
declare(strict_types=1);
require_once __DIR__ . '/../../app/bootstrap.php';

/*
 * Work portal connection, from the accounting company's side.
 *
 * The company's owner (or administrator) issues a one-time code here and hands
 * it to the firm that serves them. Entering it on the firm's work client links
 * the two, so the firm's billing posts into these books. The owner can cancel
 * an unused code or disconnect the firm at any time. See work_connection.php.
 */
require_login();
require_company_context();
if (!company_can_manage_settings()) {
    deny_access('Company owner or administrator access required.');
}

$companyId = current_company_id();
$company = company_by_id($companyId);
if (!$company) {
    deny_access('Company not found.');
}

$newCode = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string) ($_POST['action'] ?? '');
    try {
        if ($action === 'issue') {
            // Shown on this response only, never stored readable.
            $newCode = company_work_code_issue($companyId);
        } elseif ($action === 'revoke') {
            company_work_code_revoke($companyId);
            flash('success', 'The connection code was cancelled. It can no longer be used.');
            redirect('admin/work-connection.php');
        } elseif ($action === 'disconnect') {
            $clientId = (int) ($_POST['client_id'] ?? 0);
            // Only a client connected to THIS company can be disconnected here.
            $owned = array_filter(company_work_connections($companyId), static fn (array $c): bool => (int) $c['id'] === $clientId);
            if ($owned === [] || !work_client_disconnect($clientId)) {
                throw new RuntimeException('That connection was not found.');
            }
            flash('success', 'Disconnected. The firm can no longer post billing into these books.');
            redirect('admin/work-connection.php');
        } else {
            throw new RuntimeException('Unknown action.');
        }
    } catch (Throwable $exception) {
        flash('error', $exception instanceof PDOException ? 'Could not save the change.' : $exception->getMessage());
        redirect('admin/work-connection.php');
    }
}

$codeStatus = company_work_code_status($companyId);
$connections = company_work_connections($companyId);

$pageTitle = 'Work Portal Connection';
$pageHero = false;
$bodyClass = 'admin-layout company-settings-page';
include __DIR__ . '/../../app/views/partials/admin_header.php';
?>
<div class="actions" style="margin-bottom:16px"><a class="button secondary" href="<?= e(url('admin/company-settings.php')) ?>">Company details</a></div>

<section class="mbw-card">
    <div class="mbw-card-head"><h2>Connect to a work portal</h2></div>
    <p>
        If an accounting firm handles work for <strong><?= e((string) $company['name']) ?></strong>
        (tasks, billing, contracts), you can connect them to these books. Their invoices to you are then
        entered here automatically, as purchases waiting for your approval.
    </p>
    <ol>
        <li>Create a connection code below.</li>
        <li>Give the code to the firm. They enter it on your client record in their work portal.</li>
        <li>The code works once. You can disconnect the firm here at any time.</li>
    </ol>

    <?php if ($newCode !== null): ?>
        <div class="notice success">
            <p><strong>Your connection code:</strong></p>
            <p style="font-size:1.6rem;letter-spacing:.08em;font-family:monospace;margin:.25rem 0"><?= e($newCode) ?></p>
            <p>Copy it now: for your security it is not shown again. If you lose it, create a new one.</p>
        </div>
    <?php elseif ($codeStatus['has_code']): ?>
        <p class="notice">
            A code was created on <?= e(app_date((string) $codeStatus['created_at'], 'd M Y H:i')) ?> and has not been used yet.
            Creating a new code replaces it.
        </p>
    <?php endif; ?>

    <div class="actions">
        <form method="post" class="inline-form">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="issue">
            <button class="button" type="submit"><?= icon('key') ?><?= $codeStatus['has_code'] || $newCode !== null ? 'Create a new code' : 'Create connection code' ?></button>
        </form>
        <?php if ($codeStatus['has_code'] || $newCode !== null): ?>
            <form method="post" class="inline-form" onsubmit="return confirm('Cancel the unused connection code?');">
                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                <input type="hidden" name="action" value="revoke">
                <button class="button secondary" type="submit">Cancel the code</button>
            </form>
        <?php endif; ?>
    </div>
</section>

<section class="mbw-card">
    <div class="mbw-card-head"><h2>Connected firms</h2></div>
    <div class="table-responsive"><table>
        <thead><tr><th>Firm</th><th>Your client record there</th><th>Connected</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($connections as $connection): ?>
            <tr>
                <td><?= e((string) ($connection['firm_name'] ?? '')) ?></td>
                <td><?= e((string) $connection['organization_name']) ?><?= !empty($connection['client_code']) ? ' (' . e((string) $connection['client_code']) . ')' : '' ?></td>
                <td><?= e(app_date((string) $connection['linked_books_at'])) ?><?= !empty($connection['linked_by_name']) ? ' by ' . e((string) $connection['linked_by_name']) : '' ?></td>
                <td>
                    <form method="post" class="inline-form" onsubmit="return confirm('Disconnect this firm? Their billing will no longer reach these books.');">
                        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                        <input type="hidden" name="action" value="disconnect">
                        <input type="hidden" name="client_id" value="<?= (int) $connection['id'] ?>">
                        <button class="button secondary" type="submit">Disconnect</button>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
        <?php if ($connections === []): ?>
            <tr><td colspan="4">No firm is connected to these books.</td></tr>
        <?php endif; ?>
        </tbody>
    </table></div>
</section>
<?php include __DIR__ . '/../../app/views/partials/admin_footer.php'; ?>
