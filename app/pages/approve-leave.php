<?php
declare(strict_types=1);

/**
 * Where a leave email's Approve and Reject buttons lead. Like approve.php for
 * vouchers: opening the link only shows the request and asks again, the POST
 * decides. The random code in the link is the permission; it works for its own
 * request only, expires, and stops when the address is taken off the list.
 */
require_once __DIR__ . '/../bootstrap.php';
action_email_load();

header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store');

$token = (string) (is_string($_POST['t'] ?? null) ? $_POST['t'] : (is_string($_GET['t'] ?? null) ? $_GET['t'] : ''));
$do = (string) (is_string($_POST['do'] ?? null) ? $_POST['do'] : (is_string($_GET['do'] ?? null) ? $_GET['do'] : ''));
$approve = $do !== 'reject';
$link = leave_link_row($token);
$leave = $link ? leave_request_detail((int) $link['leave_request_id']) : null;
$problem = null;
$done = null;

if (!$link || !$leave) {
    $problem = 'This link is not valid.';
    $leave = null;
} elseif (!in_array(strtolower((string) $link['email']), staff_request_email_addresses(), true)) {
    $problem = 'This email address no longer receives approvals.';
    $leave = null;
} elseif (strtotime((string) $link['expires_at']) < time()) {
    $problem = 'This link has expired. Please open the leave list in the Work Portal.';
} elseif ($leave['status'] !== 'pending') {
    $problem = 'This request has already been ' . $leave['status'] . '.';
} elseif (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $problem = leave_decide_by_email($link, $approve ? 'approved' : 'rejected', is_string($_POST['remarks'] ?? null) ? $_POST['remarks'] : '');
    if ($problem === null) {
        $done = $approve ? 'Approved. ' . $leave['staff_name'] . ' has been told by email.' : 'Rejected. ' . $leave['staff_name'] . ' has been told by email.';
    }
}

$emailPageTitle = $approve ? 'Approve leave' : 'Reject leave';
$emailPageBody = static function () use ($leave, $link, $problem, $done, $approve, $token): void {
    $open = $leave && $problem === null && $done === null;
    ?>
    <h1><?= $open ? ($approve ? 'Approve this leave?' : 'Reject this leave?') : 'Leave request' ?></h1>
    <?php if ($done !== null): ?><div class="reply-ok" role="status"><?= e($done) ?> You can close this page.</div><?php endif; ?>
    <?php if ($problem !== null): ?><div class="reply-error" role="alert"><?= e($problem) ?></div><?php endif; ?>
    <?php if ($leave): ?>
        <dl><?php foreach (leave_summary_rows($leave) as [$label, $value]): ?><dt><?= e($label) ?></dt><dd><?= nl2br(e($value)) ?></dd><?php endforeach; ?></dl>
    <?php endif; ?>
    <?php if ($open): ?>
        <form method="post" action="<?= e(url('approve-leave.php')) ?>">
            <input type="hidden" name="t" value="<?= e($token) ?>">
            <input type="hidden" name="do" value="<?= $approve ? 'approve' : 'reject' ?>">
            <textarea name="remarks" maxlength="500" <?= $approve ? '' : 'required ' ?>aria-label="Remarks" placeholder="<?= $approve ? 'Remarks for the staff member (optional)' : 'Reason for rejecting' ?>"></textarea>
            <div class="reply-actions">
                <button type="submit" class="button" style="background:<?= $approve ? '#15803d' : '#b91c1c' ?>;border-color:<?= $approve ? '#15803d' : '#b91c1c' ?>"><?= $approve ? 'Yes, approve' : 'Yes, reject' ?></button>
                <a class="button secondary" href="<?= e(url('approve-leave.php?t=' . $token . '&do=' . ($approve ? 'reject' : 'approve'))) ?>"><?= $approve ? 'Reject instead' : 'Approve instead' ?></a>
            </div>
            <p style="margin-top:14px"><small>Acting as <?= e((string) $link['email']) ?>.</small></p>
        </form>
    <?php endif; ?>
<?php };
require __DIR__ . '/../views/email_page.php';
