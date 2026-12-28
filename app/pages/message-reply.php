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
$brand = (string) setting('brand_name', 'M.Bista & Associates');
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Reply | <?= e($brand) ?></title>
    <link rel="icon" type="image/svg+xml" href="/assets/img/favicon.svg">
    <?php require __DIR__ . '/../views/partials/app_styles.php'; ?>
    <style>
        body.reply-page { margin: 0; min-height: 100vh; background: #eef2f7; display: block; }
        .reply-wrap { max-width: 600px; margin: 0 auto; padding: 24px 14px; }
        .reply-top { background: #0b1c36; border-bottom: 3px solid #d9a33a; border-radius: 16px 16px 0 0; padding: 18px 24px; color: #fff; font: bold 17px Georgia, serif; }
        .reply-top span { display: inline-block; border: 2px solid #d9a33a; padding: 5px 9px; margin-right: 12px; }
        .reply-card { background: #fff; border-radius: 0 0 16px 16px; padding: 24px; box-shadow: 0 12px 30px rgba(15, 30, 51, .08); }
        .reply-card h1 { margin: 0 0 4px; font-size: 21px; color: #0f1e33; }
        .reply-card p { margin: 0 0 14px; color: #4d5d76; font-size: 14px; line-height: 1.55; }
        .reply-quote { background: #f2f6f9; border-left: 4px solid #1676a3; border-radius: 8px; padding: 12px 16px; margin: 16px 0; color: #26344c; font-size: 15px; line-height: 1.55; overflow-wrap: anywhere; max-height: 240px; overflow-y: auto; }
        .reply-quote small { display: block; color: #66748c; font-size: 12px; margin-bottom: 4px; }
        .reply-card textarea { display: block; width: 100%; box-sizing: border-box; min-height: 130px; padding: 12px 14px; border: 1px solid #b9c7d6; border-radius: 14px; font: 16px/1.5 inherit; font-family: inherit; resize: vertical; }
        .reply-actions { display: flex; flex-wrap: wrap; align-items: center; gap: 12px; margin-top: 16px; }
        .reply-error { background: #fdecec; color: #9b1c1c; border-radius: 10px; padding: 10px 14px; font-size: 14px; margin: 0 0 12px; }
    </style>
</head>
<body class="reply-page">
<main class="reply-wrap">
    <div class="reply-top"><span>MB</span><?= e($brand) ?></div>
    <div class="reply-card">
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
                <?= nl2br(e((string) $context['body'])) ?>
                <?php if (!empty($context['attachment_name'])): ?><small>File attached: <?= e((string) $context['attachment_name']) ?>. Open the chat to see it.</small><?php endif; ?>
            </div>
            <?php if ($error !== null): ?><div class="reply-error" role="alert"><?= e($error) ?></div><?php endif; ?>
            <form method="post" action="<?= e(url('message-reply.php')) ?>" id="reply-form">
                <input type="hidden" name="t" value="<?= e($token) ?>">
                <textarea name="body" required maxlength="<?= MESSAGE_REPLY_MAX_LENGTH ?>" aria-label="Your reply" placeholder="Type your reply" autofocus><?= e($body) ?></textarea>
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
    </div>
</main>
</body>
</html>
