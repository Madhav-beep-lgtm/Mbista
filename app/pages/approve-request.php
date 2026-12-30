<?php
declare(strict_types=1);

/**
 * The "Approve or reject" button of a request in Messages: leave, attendance or
 * a voucher. The signed code in the link is the permission (chat_approvals.php).
 * Opening it only shows the request; a button decides.
 */
require_once __DIR__ . '/../bootstrap.php';

header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer', true);
header('X-Robots-Tag: noindex, nofollow');

$token = is_string($_POST['t'] ?? null) ? $_POST['t'] : (is_string($_GET['t'] ?? null) ? $_GET['t'] : '');
$context = chat_approval_context($token);
$request = $context ? chat_approval_load($context['ref']) : null;
$problem = null;
$done = false;
$remarks = is_string($_POST['remarks'] ?? null) ? trim($_POST['remarks']) : '';
if ($request && $request['status'] === 'pending' && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && in_array($_POST['decision'] ?? '', ['approved', 'rejected'], true)) {
    if (!hash_equals(chat_approval_mark($request), is_string($_POST['seen'] ?? null) ? $_POST['seen'] : '')) {
        $problem = 'This request was changed a moment ago. Please read it again before you decide.';
    } else {
        $problem = chat_approval_decide($context['ref'], $_POST['decision'], $remarks, $context['user_id']);
        $done = $problem === null;
        $request = chat_approval_load($context['ref']);
    }
}
if (!$request) {
    http_response_code(410);
}
$emailPageTitle = $request['title'] ?? 'Request';
$emailPageBody = static function () use ($context, $request, $problem, $done, $remarks, $token): void {
    if (!$request) { ?>
        <h1>This link no longer works</h1>
        <p>Links work for one day. Please open the request again in Messages.</p>
        <?php return;
    }
    $open = $request['status'] === 'pending'; ?>
    <h1><?= e($request['title']) ?></h1>
    <?php if ($problem !== null): ?><div class="reply-error" role="alert"><?= e($problem) ?></div><?php endif; ?>
    <?php if (!$open): ?><div class="reply-ok" role="status"><?= $done ? '' : 'Already decided: ' ?><?= e(ucfirst(str_replace('_', ' ', $request['status']))) ?>.<?= $done ? ' The answer was sent in Messages.' : '' ?> You can close this page.</div><?php endif; ?>
    <dl><?php foreach ($request['rows'] as [$label, $value]): ?><dt><?= e($label) ?></dt><dd><?= nl2br(e((string) $value)) ?></dd><?php endforeach; ?></dl>
    <?php if ($request['lines'] !== []): ?>
        <div style="overflow-x:auto"><table style="width:100%;border-collapse:collapse;font-size:14px">
            <thead><tr><th style="text-align:left;padding:6px 8px">Ledger</th><th style="text-align:right;padding:6px 8px">Debit</th><th style="text-align:right;padding:6px 8px">Credit</th></tr></thead>
            <tbody><?php foreach ($request['lines'] as $line): $amount = e(number_format((float) $line['amount'], 2)); ?>
                <tr style="border-top:1px solid var(--color-border)"><td style="padding:6px 8px"><?= e((string) $line['ledger_name']) ?><?php if (!empty($line['memo'])): ?><br><small><?= e((string) $line['memo']) ?></small><?php endif; ?></td><td style="text-align:right;padding:6px 8px"><?= $line['entry_type'] === 'debit' ? $amount : '' ?></td><td style="text-align:right;padding:6px 8px"><?= $line['entry_type'] === 'credit' ? $amount : '' ?></td></tr>
            <?php endforeach; ?></tbody>
        </table></div>
    <?php endif; ?>
    <?php if ($open): ?>
        <form method="post" action="<?= e(url('approve-request.php')) ?>" style="margin-top:16px">
            <input type="hidden" name="t" value="<?= e($token) ?>">
            <input type="hidden" name="seen" value="<?= e(chat_approval_mark($request)) ?>">
            <textarea name="remarks" maxlength="<?= $request['kind'] === 'voucher' ? 250 : 500 ?>" aria-label="Remarks" placeholder="<?= $request['kind'] === 'voucher' ? 'Reason, needed only to reject' : 'Remarks. A reason is needed to reject.' ?>"><?= e($remarks) ?></textarea>
            <div class="reply-actions">
                <button type="submit" name="decision" value="approved" class="button" style="background:#15803d;border-color:#15803d"><?= $request['kind'] === 'voucher' ? 'Approve and post' : 'Approve' ?></button>
                <button type="submit" name="decision" value="rejected" class="button" style="background:#b91c1c;border-color:#b91c1c">Reject</button>
            </div>
            <p style="margin-top:14px"><small>Acting as <?= e($context['user_name']) ?>.</small></p>
        </form>
    <?php endif; ?>
<?php };
require __DIR__ . '/../views/email_page.php';
