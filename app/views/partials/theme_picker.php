<?php
/**
 * Top-bar button to choose the look (app/themes.php). Shown to every signed-in
 * person; the choice is theirs alone and follows them to all the sites.
 */
$pickerTheme = current_theme();
?>
<details class="attn-bell theme-picker">
    <summary class="admin-icon-button" aria-label="Choose theme" title="Choose theme"><?= icon('palette') ?></summary>
    <form class="attn-menu" method="post" action="<?= e(url('set-theme.php')) ?>">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="return" value="<?= e($_SERVER['REQUEST_URI'] ?? '') ?>">
        <strong class="attn-title">Theme</strong>
        <?php foreach (APP_THEMES as $pickerKey => $pickerLook): ?>
            <button type="submit" name="theme" value="<?= e($pickerKey) ?>" class="theme-option"<?= $pickerKey === $pickerTheme ? ' aria-current="true"' : '' ?>>
                <span class="theme-swatch" aria-hidden="true"><?php foreach ($pickerLook['swatch'] as $pickerColor): ?><i style="background:<?= e($pickerColor) ?>"></i><?php endforeach; ?></span>
                <span><?= e($pickerLook['label']) ?></span>
                <?= $pickerKey === $pickerTheme ? icon('badge-check') : '' ?>
            </button>
        <?php endforeach; ?>
    </form>
</details>
