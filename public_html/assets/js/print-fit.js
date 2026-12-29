/* A table wider than the paper is made smaller just before printing, so its
   last columns are never cut off. Used by the portal pages and by every
   printed report. The screen is put back afterwards. */
(function () {
    function landscape(rules) {
        return Array.prototype.some.call(rules || [], function (rule) {
            if (/^@page/.test(rule.cssText)) { return /landscape/.test(rule.cssText); }
            if (rule.media && !/print|all/.test(rule.media.mediaText)) { return false; }
            return rule.cssRules ? landscape(rule.cssRules) : false;
        });
    }
    function paperWidth() {
        var wide = Array.prototype.some.call(document.styleSheets, function (sheet) {
            try { return landscape(sheet.cssRules); } catch (error) { return false; }
        });
        return wide ? 1000 : 670;
    }
    window.addEventListener('beforeprint', function () {
        var paper = paperWidth();
        var portal = document.querySelector('.admin-content') !== null;
        document.querySelectorAll('table').forEach(function (table) {
            var head = table.tHead && table.tHead.rows[table.tHead.rows.length - 1];
            if (!head || head.cells.length < 7 || table.parentElement.closest('table')) { return; }
            var probe = document.createElement('div');
            probe.className = portal ? 'print-probe' + (head.cells.length >= 12 ? ' is-dense' : '') : '';
            probe.style.cssText = 'position:absolute;left:-9999px;top:0;width:0;overflow:hidden';
            var copy = table.cloneNode(true);
            copy.style.width = 'min-content';
            copy.style.minWidth = '0';
            copy.style.tableLayout = 'auto';
            copy.querySelectorAll('.print-hide').forEach(function (cell) { cell.remove(); });
            probe.appendChild(copy);
            table.parentElement.appendChild(probe);
            var need = copy.offsetWidth;
            probe.remove();
            if (need > paper) {
                table.dataset.printFit = '';
                table.style.zoom = String(Math.max(0.35, Math.floor(paper / need * 100) / 100));
            }
        });
    });
    window.addEventListener('afterprint', function () {
        document.querySelectorAll('[data-print-fit]').forEach(function (table) {
            table.style.zoom = '';
            delete table.dataset.printFit;
        });
    });
})();
