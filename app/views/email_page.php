<?php
/**
 * The small standalone page an email's button opens: the firm's name on top and
 * one card. Expects $emailPageTitle and $emailPageBody, a callable that prints
 * the card.
 */
$emailPageBrand = (string) setting('brand_name', 'M.Bista & Associates');
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title><?= e($emailPageTitle) ?> | <?= e($emailPageBrand) ?></title>
    <link rel="icon" type="image/svg+xml" href="/assets/img/favicon.svg">
    <?php require __DIR__ . '/partials/app_styles.php'; ?>
    <style>
        body.reply-page { --firm-navy: #0b1c36; --firm-gold: #d9a33a; margin: 0; min-height: 100vh; background: var(--color-bg); display: block; }
        .reply-wrap { max-width: 600px; margin: 0 auto; padding: 24px 14px; }
        .reply-top { background: var(--firm-navy); border-bottom: 3px solid var(--firm-gold); border-radius: 16px 16px 0 0; padding: 18px 24px; color: var(--color-surface); font: bold 17px Georgia, serif; }
        .reply-top span { display: inline-block; border: 2px solid var(--firm-gold); padding: 5px 9px; margin-right: 12px; }
        .reply-card { background: var(--color-surface); border-radius: 0 0 16px 16px; padding: 24px; box-shadow: 0 12px 30px rgba(15, 30, 51, .08); }
        .reply-card h1 { margin: 0 0 4px; font-size: 21px; color: var(--color-text); }
        .reply-card p { margin: 0 0 14px; color: var(--color-text-muted); font-size: 14px; line-height: 1.55; }
        .reply-card dl { display: grid; grid-template-columns: max-content 1fr; gap: 8px 18px; margin: 16px 0; padding: 14px 16px; background: var(--color-surface-muted); border-radius: 10px; font-size: 14px; }
        .reply-card dt { color: var(--color-text-muted); } .reply-card dd { margin: 0; color: var(--color-text); overflow-wrap: anywhere; }
        .reply-quote { background: var(--color-surface-muted); border-left: 4px solid var(--color-primary); border-radius: 8px; padding: 12px 16px; margin: 16px 0; color: var(--color-text); font-size: 15px; line-height: 1.55; overflow-wrap: anywhere; max-height: 240px; overflow-y: auto; }
        .reply-quote small { display: block; color: var(--color-text-muted); font-size: 12px; margin-bottom: 4px; }
        .reply-card textarea { display: block; width: 100%; box-sizing: border-box; min-height: 90px; padding: 12px 14px; border: 1px solid var(--color-border-strong, var(--color-border)); border-radius: 14px; font-size: 16px; line-height: 1.5; font-family: inherit; resize: vertical; }
        .reply-actions { display: flex; flex-wrap: wrap; align-items: center; gap: 12px; margin-top: 16px; }
        .reply-error, .reply-ok { border-radius: 10px; padding: 10px 14px; font-size: 14px; margin: 0 0 12px; }
        .reply-error { background: var(--color-danger-soft); color: var(--color-danger); } .reply-ok { background: var(--color-success-soft); color: var(--color-success); }
    </style>
</head>
<body class="reply-page">
<main class="reply-wrap">
    <div class="reply-top"><span>MB</span><?= e($emailPageBrand) ?></div>
    <div class="reply-card"><?php $emailPageBody(); ?></div>
</main>
</body>
</html>
