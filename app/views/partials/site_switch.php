<?php
// Super Admin only: a link to a page on another of our sites (admin, accounting,
// work) goes through open-site.php, so it opens already signed in. Without
// JavaScript the link still works and that site asks to sign in.
$switchSites = [];
foreach (SITE_PASS_SITES as $switchSite) {
    if (site_url($switchSite) !== site_url(current_site()) && preg_match('#^https?://[^/]+#i', site_url($switchSite), $switchOrigin)) {
        $switchSites[strtolower($switchOrigin[0])] = $switchSite;
    }
}
if ($switchSites === [] || !user_is_super_admin()) {
    return;
}
?>
<form id="siteSwitch" method="post" action="/open-site" hidden>
    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
    <input type="hidden" name="site"><input type="hidden" name="path">
</form>
<script>
(function () {
    var sites = <?= json_encode($switchSites, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES) ?>, form = document.getElementById('siteSwitch');
    document.addEventListener('click', function (event) {
        var link = event.target.closest && event.target.closest('a[href]');
        if (!link || event.defaultPrevented || event.button !== 0 || !sites[link.origin] || link.hasAttribute('download')) return;
        event.preventDefault();
        form.elements.site.value = sites[link.origin];
        form.elements.path.value = link.pathname.replace(/^\/+/, '') + link.search;
        form.target = event.ctrlKey || event.metaKey || event.shiftKey ? '_blank' : (link.target || '');
        form.submit();
    });
})();
</script>
