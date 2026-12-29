<?php
declare(strict_types=1);

/**
 * A person of a chat allows or refuses the Super Admin to read a deleted or
 * edited message. Reached from the email and from the chat; the signed code in
 * the link is the permission. Opening it decides nothing, because mail scanners
 * open links too; only a button does. The text itself is never shown here.
 */
require_once __DIR__ . '/../bootstrap.php';

header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer', true);
header('X-Robots-Tag: noindex, nofollow');

$token = is_string($_POST['t'] ?? null) ? $_POST['t'] : (is_string($_GET['t'] ?? null) ? $_GET['t'] : '');
$context = message_view_context($token);
$problem = null;
if ($context && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && in_array($_POST['answer'] ?? '', ['yes', 'no'], true)) {
    $problem = message_view_answer($context, $_POST['answer'] === 'yes');
    $context = message_view_context($token);
}
if (!$context) {
    http_response_code(410);
}
$emailPageTitle = 'Permission to see a message';
$emailPageBody = static function () use ($context, $problem, $token): void {
    if (!$context) { ?>
        <h1>This link no longer works</h1>
        <p>Links stop when you change your password. Please sign in and open the request in Messages.</p>
        <?php return;
    }
    $request = $context['request'];
    $answer = $request['answer']; ?>
    <h1><?= $answer === null ? 'Allow this message to be seen?' : ($answer === 'yes' ? 'You allowed it' : 'You refused') ?></h1>
    <?php if ($problem !== null && $answer === null): ?><div class="reply-error" role="alert"><?= e($problem) ?></div><?php endif; ?>
    <?php if ($answer !== null): ?><div class="reply-ok" role="status"><?= $answer === 'yes' ? 'The text is shown only when everybody asked has allowed it.' : 'The text stays hidden.' ?> You can close this page.</div><?php endif; ?>
    <p><strong><?= e((string) $request['requester_name']) ?></strong> (Super Admin) asks to see <?= e(message_archive_line($context['archive'], (int) $request['user_id'])) ?>.</p>
    <div class="reply-quote"><small>Reason</small><?= nl2br(e((string) $request['reason'])) ?></div>
    <?php if ($answer === null && $context['state'] === 'waiting'): ?>
        <p>If everybody says yes, the Super Admin can read it for <?= MESSAGE_VIEW_DAYS ?> days. If you say no, it stays hidden.</p>
        <form method="post" action="<?= e(url('message-permission.php')) ?>">
            <input type="hidden" name="t" value="<?= e($token) ?>">
            <div class="reply-actions">
                <button type="submit" name="answer" value="yes" class="button">Allow</button>
                <button type="submit" name="answer" value="no" class="button secondary">Refuse</button>
            </div>
            <p style="margin-top:14px"><small>Answering as <?= e((string) $request['user_name']) ?>.</small></p>
        </form>
    <?php elseif ($answer === null): ?>
        <div class="reply-error" role="status">This request is closed. Nothing more is needed from you.</div>
    <?php endif;
};
require __DIR__ . '/../views/email_page.php';
