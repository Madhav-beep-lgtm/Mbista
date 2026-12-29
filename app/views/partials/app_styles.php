<?php
/**
 * The single global stylesheet entry point shared by every page shell.
 * Public, admin, staff and client pages now use the same component contract.
 */
?>
<link rel="stylesheet" href="<?= e(asset_url('assets/css/app.css')) ?>">
<?= theme_script_icons() ?>
