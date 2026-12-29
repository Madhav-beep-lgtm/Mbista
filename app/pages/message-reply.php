<?php
declare(strict_types=1);

/**
 * Answer a chat message from the Reply button in its email, without signing in.
 *
 * The signed code in the link is the permission (message_reply_context()): one
 * person, one message, a few days. So the page shows only the message that was
 * already in the email, never the chat. Opening the link sends nothing, because
 * mail scanners open links too; only the Send button does. No session token is
 * asked for: another site cannot know the code, and mail apps often open pages
 * without cookies.
 */
require_once __DIR__ . '/../bootstrap.php';

header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer', true);
header('X-Robots-Tag: noindex, nofollow');

$token = (string) (is_string($_POST['t'] ?? null) ? $_POST['t'] : (is_string($_GET['t'] ?? null) ? $_GET['t'] : ''));
$context = message_reply_context($token);
$body = '';
$error = null;
if ($context && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $body = is_string($_POST['body'] ?? null) ? $_POST['body'] : '';
    $error = message_reply_send($context, $body);
    if ($error === null) {
        redirect('message-reply.php?sent=1&t=' . rawurlencode($token));
    }
}
$sent = $context && isset($_GET['sent']) && $error === null;

$chatLink = '';
$to = '';
if ($context) {
    $chatLink = url(($context['user_role'] === 'customer' ? 'dashboard.php?view=messages&thread_id=' : 'admin/messages.php?thread_id=') . (int) $context['thread_id']);
    $to = (int) $context['people'] > 2 ? 'everyone in “' . $context['subject'] . '”' : (string) $context['sender_name'];
} else {
    http_response_code(410);
}
$emailPageTitle = 'Reply';
$emailPageBody = static function () use ($context, $sent, $error, $body, $token, $to, $chatLink): void { ?>
        <?php if (!$context): ?>
            <h1>This reply link no longer works</h1>
            <p>Reply links work for <?= MESSAGE_REPLY_DAYS ?> days and stop when you change your password. Please sign in and answer in Messages.</p>
            <div class="reply-actions"><a class="button" href="<?= e(url('login.php')) ?>">Sign in</a></div>
        <?php elseif ($sent): ?>
            <h1>Your reply was sent</h1>
            <p>It is now in the chat with <?= e($to) ?>. You can close this page.</p>
            <div class="reply-actions">
                <a class="button" href="<?= e($chatLink) ?>">Open chat</a>
                <a class="button secondary" href="<?= e(url('message-reply.php?t=' . rawurlencode($token))) ?>">Write another</a>
            </div>
        <?php else: ?>
            <h1>Reply to <?= e($to) ?></h1>
            <p>You are replying as <strong><?= e((string) $context['user_name']) ?></strong>.</p>
            <div class="reply-quote">
                <small><?= e((string) $context['sender_name']) ?> wrote:</small>
                <?= trim((string) $context['body']) !== '' ? nl2br(e((string) $context['body'])) : e(MESSAGE_DELETED_TEXT) ?>
                <?php if (!empty($context['attachment_name'])): ?><small>File attached: <?= e((string) $context['attachment_name']) ?>. Open the chat to see it.</small><?php endif; ?>
            </div>
            <?php if ($error !== null): ?><div class="reply-error" role="alert"><?= e($error) ?></div><?php endif; ?>
            <form method="post" action="<?= e(url('message-reply.php')) ?>" id="reply-form">
                <input type="hidden" name="t" value="<?= e($token) ?>">
                <textarea name="body" style="min-height:130px" required maxlength="<?= MESSAGE_REPLY_MAX_LENGTH ?>" aria-label="Your reply" placeholder="Type your reply" autofocus><?= e($body) ?></textarea>
                <div class="reply-actions">
                    <button type="submit" class="button">Send reply</button>
                    <a class="button secondary" href="<?= e($chatLink) ?>">Open chat</a>
                </div>
            </form>
            <script>
                (function () {
                    var form = document.getElementById('reply-form'), button = form.querySelector('button'), sending = false;
                    form.addEventListener('submit', function (e) {
                        if (sending) { e.preventDefault(); return; }
                        sending = true;
                        setTimeout(function () { button.disabled = true; button.textContent = 'Sending…'; }, 0);
                    });
                    window.addEventListener('pageshow', function () { sending = false; button.disabled = false; button.textContent = 'Send reply'; });
                })();
            </script>
        <?php endif; ?>
<?php };
require __DIR__ . '/../views/email_page.php';
