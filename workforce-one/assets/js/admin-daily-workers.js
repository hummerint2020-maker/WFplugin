/* wp-admin → Daily Workers → a worker (3.31.236, templates/admin/daily-workers.php): "Save it anyway" shows only
   when the daily rate is above the most for the trade and something changed. Without this file the box is always there. */
(function () {
    'use strict';

    var trade = document.querySelector('select[data-dw-trade]'), box = document.querySelector('[data-dw-over]');
    if (!trade || !box) return;
    var rate = document.getElementById('dw-rate'), sure = box.querySelector('input'), says = box.querySelector('[data-dw-over-says]');

    function show() {
        var o = trade.options[trade.selectedIndex], max = parseFloat(o ? o.getAttribute('data-max') : ''), v = parseFloat(rate.value);
        var same = v === parseFloat(rate.getAttribute('data-was')) && trade.value === rate.getAttribute('data-was-trade');
        var over = v > max && !same;
        box.hidden = !over;
        sure.required = over;
        if (!over) { sure.checked = false; return; }
        says.textContent = box.getAttribute('data-says').replace('%1$s', v.toLocaleString(document.documentElement.lang || undefined)).replace('%2$s', max.toLocaleString(document.documentElement.lang || undefined));
    }
    trade.addEventListener('change', show);
    rate.addEventListener('input', show);
    show();
})();
