<?php
declare(strict_types=1);

/**
 * Where an attendance request email's Approve and Reject buttons lead: the same
 * rules as approve-leave.php. Opening the link shows the request and a box for
 * the reply; only the POST decides. The random code in the link is the
 * permission, for its own request, until it expires or the address is removed.
 */
require_once __DIR__ . '/../bootstrap.php';
action_email_load();

header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store');

$value = static fn(string $key): string => is_string($_POST[$key] ?? null) ? $_POST[$key] : (is_string($_GET[$key] ?? null) ? $_GET[$key] : '');
$token = $value('t');
$approve = $value('do') !== 'reject';
$link = attendance_request_link($token);
$request = $link ? attendance_request_detail((int) $link['request_id']) : null;
$actorId = $link ? approval_user_for_email((string) $link['email']) : 0;
$problem = null;
$done = null;

if (!$link || !$request) {
    $problem = 'This link is not valid.';
    $request = null;
} elseif ($actorId <= 0 || !in_array(strtolower((string) $link['email']), staff_request_email_addresses(), true)) {
    $problem = 'This email address no longer receives approvals.';
    $request = null;
} elseif (strtotime((string) $link['expires_at']) < time()) {
    $problem = 'This link has expired. Please open the attendance list in the Work Portal.';
} elseif ($request['status'] !== 'pending') {
    $problem = 'This request has already been ' . $request['status'] . '.';
} elseif (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $problem = attendance_request_decide((int) $request['id'], $approve ? 'approved' : 'rejected', is_string($_POST['remarks'] ?? null) ? $_POST['remarks'] : '', $actorId);
    if ($problem === null) {
        db()->prepare('UPDATE attendance_request_links SET used_at = NOW(), used_action = ? WHERE id = ?')->execute([$approve ? 'approved' : 'rejected', (int) $link['id']]);
        $done = ($approve ? 'Approved. ' : 'Rejected. ') . $request['staff_name'] . ' can see it in the app and by email.';
    }
}

$emailPageTitle = $approve ? 'Approve request' : 'Reject request';
$emailPageBody = static function () use ($request, $link, $problem, $done, $approve, $token): void {
    $open = $request && $problem === null && $done === null;
    ?>
    <h1><?= $open ? ($approve ? 'Approve this request?' : 'Reject this request?') : 'Attendance request' ?></h1>
    <?php if ($done !== null): ?><div class="reply-ok" role="status"><?= e($done) ?> You can close this page.</div><?php endif; ?>
    <?php if ($problem !== null): ?><div class="reply-error" role="alert"><?= e($problem) ?></div><?php endif; ?>
    <?php if ($request): ?>
        <dl><?php foreach (attendance_request_rows($request) as [$label, $text]): ?><dt><?= e($label) ?></dt><dd><?= nl2br(e($text)) ?></dd><?php endforeach; ?></dl>
    <?php endif; ?>
    <?php if ($open): ?>
        <form method="post" action="<?= e(url('approve-attendance.php')) ?>">
            <input type="hidden" name="t" value="<?= e($token) ?>">
            <input type="hidden" name="do" value="<?= $approve ? 'approve' : 'reject' ?>">
            <textarea name="remarks" maxlength="500" <?= $approve ? '' : 'required ' ?>aria-label="Reply" placeholder="<?= $approve ? 'Reply to the staff member (optional)' : 'Reason for rejecting' ?>"></textarea>
            <div class="reply-actions">
                <button type="submit" class="button" style="background:<?= $approve ? '#15803d' : '#b91c1c' ?>;border-color:<?= $approve ? '#15803d' : '#b91c1c' ?>"><?= $approve ? 'Yes, approve' : 'Yes, reject' ?></button>
                <a class="button secondary" href="<?= e(url('approve-attendance.php?t=' . $token . '&do=' . ($approve ? 'reject' : 'approve'))) ?>"><?= $approve ? 'Reject instead' : 'Approve instead' ?></a>
            </div>
            <p style="margin-top:14px"><small>Acting as <?= e((string) $link['email']) ?>.</small></p>
        </form>
    <?php endif; ?>
<?php };
require __DIR__ . '/../views/email_page.php';
