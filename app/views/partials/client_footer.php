        </div>
        <footer class="admin-foot">
            <span>&copy; <?= e(date('Y')) ?> <?= e(setting('brand_name', 'M. Bista & Associates')) ?>. All rights reserved.</span>
            <?= powered_by_mbworld() ?>
        </footer>
    </section>
</div>
<script src="<?= e(asset_url('assets/js/mbw-charts.js')) ?>"></script>
<?= office_calendar_script() ?>
<script src="<?= e(asset_url('assets/js/nepali-date.js')) ?>"></script>
<script src="<?= e(asset_url('assets/js/main.js')) ?>"></script>
<script src="<?= e(asset_url('assets/js/print-fit.js')) ?>"></script>
<script src="<?= e(asset_url('assets/js/searchable-select.js')) ?>"></script>
<script src="<?= e(url('i18n-dict.php')) ?>?v=20261228"></script>
<script src="<?= e(asset_url('assets/js/i18n.js')) ?>"></script>
</body>
</html>
