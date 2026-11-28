/* Schedule planner on the Attendance page (3.31.170, templates/app/planner.php).
   A day of the draft (td[data-sp]) is changed with the grid's own picker (attendance-grid.js sends "ews:cellset"); the change
   is kept in the draft on the server, one at a time, and the panel's numbers and warnings come back. Apply waits for them and
   refuses while the grid has changes of its own that are not saved. */
(function () {
    'use strict';

    function planClass(value) { return 'ews-plan-' + (value || 'not-set').toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, ''); }

    function init() {
        var form = document.getElementById('ews-grid-form');
        var queue = Promise.resolve();
        var pending = 0;
        // The grid script leaves a draft's days out of its own list: their value is set here, so a refused change can be put back.
        document.querySelectorAll('td[data-sp]').forEach(function (td) { td.dataset.value = td.getAttribute('data-planned') || ''; });

        function panel() { return document.querySelector('[data-sp-draft]'); }

        function say(text) {
            var root = document.querySelector('[data-sp-root]');
            if (!root) return;
            var box = root.querySelector('.wfo-sp-msg');
            if (!box) { box = document.createElement('div'); box.setAttribute('role', 'alert'); root.insertBefore(box, root.firstChild); }
            box.className = 'ews-notice wfo-sp-msg is-error';
            box.textContent = text;
        }

        function put(td, value) {
            td.setAttribute('data-planned', value);
            td.dataset.value = value;
            Array.prototype.slice.call(td.classList).forEach(function (c) { if (c.indexOf('ews-plan-') === 0) td.classList.remove(c); });
            td.classList.add(planClass(value));
            var b = td.querySelector('.wfo-attg-chip b');
            var notSet = (document.querySelector('#wfo-attg-picker [data-value=""]') || {}).textContent || '';
            if (b) b.textContent = value || notSet;
        }

        if (form) form.addEventListener('ews:cellset', function (e) {
            var td = e.target.closest('td[data-sp]');
            var p = panel();
            if (!td || !p) return;
            td.classList.remove('is-changed');
            var before = e.detail.before;
            var value = e.detail.value;
            td.setAttribute('data-sp', 'manual');
            pending++;
            queue = queue.then(function () {
                var body = new FormData();
                body.append('action', 'ews_sp_edit');
                body.append('_wpnonce', p.getAttribute('data-nonce'));
                body.append('week', p.getAttribute('data-week'));
                body.append('rev', p.getAttribute('data-rev'));
                body.append('employee', td.getAttribute('data-employee'));
                body.append('date', td.getAttribute('data-sp-date'));
                body.append('status', value);
                return fetch(p.getAttribute('data-url'), { method: 'POST', body: body, credentials: 'same-origin' })
                    .then(function (r) { return r.json(); })
                    .then(function (j) {
                        if (!j || !j.ok) throw new Error((j && j.message && j.message.text) || p.getAttribute('data-failed'));
                        var wrap = document.createElement('div');
                        wrap.innerHTML = j.html;
                        var fresh = wrap.querySelector('[data-sp-draft]');
                        var now = panel();
                        if (fresh && now) { now.parentNode.replaceChild(fresh, now); bind(); }
                        else if (now) now.setAttribute('data-rev', String(j.rev));
                    })
                    .catch(function (err) {
                        put(td, before || '');
                        say(err && err.message ? err.message : p.getAttribute('data-failed'));
                    })
                    .then(function () { pending--; });
            });
        });

        function bind() {
            var apply = document.querySelector('[data-sp-apply]');
            if (apply && !apply.dataset.bound) {
                apply.dataset.bound = '1';
                apply.addEventListener('submit', function (e) {
                    var p = panel();
                    if (form && form.classList.contains('has-changes')) { e.preventDefault(); say(p.getAttribute('data-unsaved')); return; }
                    if (pending > 0) {
                        e.preventDefault();
                        say(p.getAttribute('data-saving'));
                        // The panel (and its Apply form) is replaced when the change comes back: submit the form that is on the page then (review 1).
                        queue.then(function () { var now = document.querySelector('[data-sp-apply]'); if (now) { now.querySelector('[name=rev]').value = panel().getAttribute('data-rev'); now.submit(); } });
                    }
                });
            }
            document.querySelectorAll('[data-sp-confirm]').forEach(function (f) {
                if (f.dataset.bound) return;
                f.dataset.bound = '1';
                f.addEventListener('submit', function (e) { if (!window.confirm(f.getAttribute('data-sp-confirm'))) e.preventDefault(); });
            });
        }
        bind();
    }

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init); else init();
})();
