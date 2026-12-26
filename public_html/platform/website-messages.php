<?php
declare(strict_types=1);

/**
 * Messages sent through the website's contact form (mbca.com.np/contact).
 *
 * The website saves each message in the `contacts` table; until this page
 * nothing ever showed them. The Super Admin reads them here, replies by email,
 * and marks each one read or replied so the inbox shows what is still open.
 */

require_once __DIR__ . '/../../app/bootstrap.php';

require_admin();

if (!user_is_super_admin()) {
    redirect('admin/index.php');
}

$filter = (string) ($_GET['show'] ?? 'open');
if (!in_array($filter, ['open', 'new', 'read', 'replied', 'all'], true)) {
    $filter = 'open';
}
$returnTo = 'platform/website-messages.php' . ($filter !== 'open' ? '?show=' . $filter : '');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $messageId = (int) ($_POST['message_id'] ?? 0);
    $action = (string) ($_POST['action'] ?? '');
    $statusFor = ['mark_new' => 'new', 'mark_read' => 'read', 'mark_replied' => 'replied'];

    if ($messageId > 0 && isset($statusFor[$action])) {
        $update = db()->prepare('UPDATE contacts SET status = :status WHERE id = :id');
        $update->execute(['status' => $statusFor[$action], 'id' => $messageId]);
        flash('success', 'Message marked ' . $statusFor[$action] . '.');
    } elseif ($messageId > 0 && $action === 'delete') {
        // For spam. A real enquiry is marked replied instead, so it stays on record.
        $delete = db()->prepare('DELETE FROM contacts WHERE id = :id');
        $delete->execute(['id' => $messageId]);
        flash('success', 'Message deleted.');
    }
    redirect($returnTo);
}

$counts = ['new' => 0, 'read' => 0, 'replied' => 0];
foreach (db()->query('SELECT status, COUNT(*) AS total FROM contacts GROUP BY status')->fetchAll(PDO::FETCH_ASSOC) as $row) {
    $counts[(string) $row['status']] = (int) $row['total'];
}
$counts['open'] = $counts['new'] + $counts['read'];
$counts['all'] = $counts['open'] + $counts['replied'];

$where = match ($filter) {
    'open' => "WHERE status IN ('new', 'read')",
    'all' => '',
    default => 'WHERE status = ' . db()->quote($filter),
};
$messages = db()->query("SELECT id, name, email, subject, message, status, created_at
    FROM contacts $where ORDER BY created_at DESC, id DESC LIMIT 500")->fetchAll(PDO::FETCH_ASSOC);

$filterLabels = [
    'open' => 'Open',
    'new' => 'New',
    'read' => 'Read',
    'replied' => 'Replied',
    'all' => 'All',
];
$statusTone = ['new' => 'tone-blue', 'read' => 'tone-amber', 'replied' => 'tone-green'];

$platformShell = true;
$pageTitle = 'Website Messages';
$pageBreadcrumb = [['Platform', 'platform/index.php']];
$pageHero = false;
include __DIR__ . '/../../app/views/partials/admin_header.php';
?>
<p class="frm-optional" style="margin:0 0 12px">
    Messages people send through the contact form on the website. Reply by email,
    then mark the message <strong>Replied</strong> so only open ones stay in the list.
</p>

<div class="actions" style="margin-bottom:12px">
    <?php foreach ($filterLabels as $key => $label): ?>
        <a class="button <?= $filter === $key ? '' : 'secondary' ?>"
           href="<?= e(url('platform/website-messages.php' . ($key !== 'open' ? '?show=' . $key : ''))) ?>">
            <?= e($label) ?> (<?= (int) $counts[$key] ?>)
        </a>
    <?php endforeach; ?>
</div>

<section class="mbw-card">
    <div class="mbw-tablewrap">
        <table>
            <thead>
                <tr>
                    <th>Received</th>
                    <th>From</th>
                    <th>Subject and message</th>
                    <th>Status</th>
                    <th>Action</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($messages === []): ?>
                    <tr><td colspan="5"><?= $filter === 'open' ? 'No open messages. Everything has been replied to.' : 'No messages here.' ?></td></tr>
                <?php endif; ?>
                <?php foreach ($messages as $message): ?>
                    <?php
                    $status = (string) $message['status'];
                    $replySubject = 'Re: ' . (string) $message['subject'];
                    $mailto = 'mailto:' . rawurlencode((string) $message['email']) . '?subject=' . rawurlencode($replySubject);
                    ?>
                    <tr>
                        <td style="white-space:nowrap"><?= e(app_date(substr((string) $message['created_at'], 0, 10))) ?><br><small><?= e(substr((string) $message['created_at'], 11, 5)) ?></small></td>
                        <td>
                            <strong><?= e((string) $message['name']) ?></strong><br>
                            <a href="<?= e($mailto) ?>"><?= e((string) $message['email']) ?></a>
                        </td>
                        <td style="max-width:460px">
                            <details>
                                <summary><strong><?= e((string) $message['subject']) ?></strong></summary>
                                <div style="white-space:pre-wrap;margin-top:6px"><?= e((string) $message['message']) ?></div>
                            </details>
                        </td>
                        <td><span class="mbw-pill <?= e($statusTone[$status] ?? 'tone-gray') ?>"><?= e(ucfirst($status)) ?></span></td>
                        <td>
                            <div class="actions" style="flex-wrap:nowrap">
                                <a class="button secondary" href="<?= e($mailto) ?>">Reply</a>
                                <form method="post" action="<?= e(url($returnTo)) ?>">
                                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                    <input type="hidden" name="message_id" value="<?= (int) $message['id'] ?>">
                                    <?php if ($status === 'new'): ?>
                                        <button type="submit" class="button secondary" name="action" value="mark_read">Mark read</button>
                                    <?php endif; ?>
                                    <?php if ($status !== 'replied'): ?>
                                        <button type="submit" class="button" name="action" value="mark_replied">Mark replied</button>
                                    <?php else: ?>
                                        <button type="submit" class="button secondary" name="action" value="mark_new">Reopen</button>
                                    <?php endif; ?>
                                    <button type="submit" class="button secondary" name="action" value="delete"
                                            onclick="return confirm('Delete this message for good? Use this for spam only.')">Delete</button>
                                </form>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <p class="frm-optional" style="margin:10px 0 0"><?= count($messages) ?> shown</p>
</section>

<?php include __DIR__ . '/../../app/views/partials/admin_footer.php'; ?>
