<?php
declare(strict_types=1);

/**
 * Where an approval email's Approve and Reject buttons lead.
 *
 * Opening the link only SHOWS the voucher and asks again: mail scanners and
 * link previews open every link in an email, so nothing may happen on a GET.
 * The decision is the POST from this page, through approval_decide() - the
 * same checks and posting as the Audit Trail's buttons. No sign-in: the
 * random token in the link is the permission, it works only for its own
 * voucher, and it expires.
 */

require_once __DIR__ . '/../app/bootstrap.php';
require_once __DIR__ . '/../app/whatsapp.php';

header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store');

$token = (string) ($_POST['t'] ?? $_GET['t'] ?? '');
$action = (string) ($_POST['do'] ?? $_GET['do'] ?? '');
if (!in_array($action, ['approve', 'reject'], true)) {
    $action = 'approve';
}
$link = approval_link_row($token);
$voucher = $link ? approval_voucher((int) $link['voucher_id']) : null;
$problem = null;
$result = null;

if (!$link || !$voucher) {
    $problem = 'This link is not valid.';
} elseif (!in_array(strtolower((string) $link['email']), approval_email_addresses(), true)) {
    $problem = 'This email address no longer receives approvals.';
} elseif ($link['used_action'] === 'resubmitted') {
    $problem = 'This voucher was changed after this email. Please use the newer email, or the Audit Trail in the app.';
} elseif (strtotime((string) $link['expires_at']) < time()) {
    $problem = 'This link has expired. Please approve or reject the voucher from the Audit Trail in the app.';
} elseif ($voucher['approval_state'] !== 'pending_approval' || $voucher['status'] !== 'draft') {
    $problem = 'Voucher ' . $voucher['voucher_no'] . ' has already been decided: ' . str_replace('_', ' ', (string) $voucher['approval_state']) . '.';
}

if ($problem === null && $_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $actor = (int) ($link['user_id'] ?? 0) ?: approval_user_for_email((string) $link['email']);
    $result = approval_decide((int) $voucher['id'], $actor, $action, (string) ($_POST['reason'] ?? ''), 'email by ' . $link['email']);
    if ($result['ok']) {
        db()->prepare('UPDATE approval_links SET used_at = NOW(), used_action = :a WHERE id = :id')
            ->execute(['a' => $action, 'id' => (int) $link['id']]);
    }
}

$lines = $voucher ? approval_voucher_lines((int) $voucher['id']) : [];
$isApprove = $action === 'approve';
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?= $isApprove ? 'Approve' : 'Reject' ?> voucher</title>
<style>
    body { margin: 0; background: #eef2f7; font-family: 'Segoe UI', Arial, sans-serif; color: #0f1e33; }
    .wrap { max-width: 620px; margin: 0 auto; padding: 24px 14px; }
    .head { background: #0b1c36; color: #fff; border-radius: 12px 12px 0 0; padding: 16px 22px; font-family: Georgia, serif; font-weight: bold; border-bottom: 3px solid #d9a33a; }
    .card { background: #fff; border: 1px solid #e3e9f2; border-top: 0; border-radius: 0 0 12px 12px; padding: 22px; }
    h1 { font-family: Georgia, serif; font-size: 20px; margin: 0 0 12px; }
    table { width: 100%; border-collapse: collapse; font-size: 14px; margin: 14px 0; }
    th { text-align: left; background: #f4f7fb; padding: 7px 8px; }
    td { padding: 7px 8px; border-bottom: 1px solid #eef2f7; }
    .num { text-align: right; white-space: nowrap; }
    .btn { display: inline-block; border: 0; border-radius: 8px; padding: 12px 26px; color: #fff; font-size: 15px; font-weight: bold; cursor: pointer; }
    .approve { background: #15803d; } .reject { background: #b91c1c; }
    .note { padding: 12px 14px; border-radius: 8px; margin-bottom: 14px; }
    .ok { background: #ecfdf3; color: #14532d; } .bad { background: #fef2f2; color: #7f1d1d; }
    textarea { width: 100%; box-sizing: border-box; min-height: 70px; padding: 8px; border: 1px solid #cbd5e1; border-radius: 8px; font: inherit; }
    small { color: #667; }
    a { color: #1676A3; }
</style>
</head>
<body>
<div class="wrap">
    <div class="head">M. Bista &amp; Associates</div>
    <div class="card">
        <?php if ($result !== null): ?>
            <div class="note <?= $result['ok'] ? 'ok' : 'bad' ?>"><?= e($result['message']) ?></div>
            <p><small>You can close this page.</small></p>
        <?php elseif ($problem !== null): ?>
            <div class="note bad"><?= e($problem) ?></div>
        <?php endif; ?>

        <?php if ($voucher && $link): ?>
            <h1><?= $result === null && $problem === null ? ($isApprove ? 'Approve this voucher?' : 'Reject this voucher?') : 'Voucher' ?></h1>
            <p>
                <strong><?= e((string) $voucher['company_name']) ?></strong><br>
                <?= e(ucfirst(str_replace('_', ' ', (string) $voucher['voucher_type']))) ?>
                <strong><?= e((string) $voucher['voucher_no']) ?></strong>, <?= e(app_date((string) $voucher['voucher_date'])) ?><br>
                Amount: <strong>Rs <?= e(number_format((float) $voucher['total_amount'], 2)) ?></strong>
            </p>
            <?php if (!empty($voucher['narration'])): ?><p><?= nl2br(e((string) $voucher['narration'])) ?></p><?php endif; ?>
            <?php if ($lines !== []): ?>
                <table>
                    <thead><tr><th>Ledger</th><th class="num">Debit</th><th class="num">Credit</th></tr></thead>
                    <tbody>
                    <?php foreach ($lines as $line): ?>
                        <tr>
                            <td><?= e((string) $line['ledger_name']) ?><?php if (!empty($line['memo'])): ?><br><small><?= e((string) $line['memo']) ?></small><?php endif; ?></td>
                            <td class="num"><?= $line['entry_type'] === 'debit' ? e(number_format((float) $line['amount'], 2)) : '' ?></td>
                            <td class="num"><?= $line['entry_type'] === 'credit' ? e(number_format((float) $line['amount'], 2)) : '' ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>

            <?php if ($result === null && $problem === null): ?>
                <form method="post" action="<?= e(url('approve.php')) ?>">
                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="t" value="<?= e($token) ?>">
                    <input type="hidden" name="do" value="<?= e($action) ?>">
                    <?php if ($isApprove): ?>
                        <button type="submit" class="btn approve">Yes, approve and post</button>
                    <?php else: ?>
                        <p><label>Reason for rejecting<br><textarea name="reason" required placeholder="For example: wrong amount"></textarea></label></p>
                        <button type="submit" class="btn reject">Yes, reject</button>
                    <?php endif; ?>
                </form>
                <p style="margin-top:14px"><small>
                    <?php if ($isApprove): ?>Changed your mind? <a href="<?= e(url('approve.php?t=' . $token . '&do=reject')) ?>">Reject instead</a>.
                    <?php else: ?>Changed your mind? <a href="<?= e(url('approve.php?t=' . $token . '&do=approve')) ?>">Approve instead</a>.<?php endif; ?>
                    Acting as <?= e((string) $link['email']) ?>.
                </small></p>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</div>
</body>
</html>
