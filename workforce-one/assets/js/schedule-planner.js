/* Schedule planner on the Attendance page (3.31.170, templates/app/planner.php).
   A day of the draft (td[data-sp]) is changed with the grid's own picker (attendance-grid.js sends "ews:cellset"); the change
   is kept in the draft on the server, one at a time, and the panel's numbers and warnings come back. Apply waits for them and
   refuses while the grid has changes of its own that are not saved.
   Gemini (3.31.171): a question and Undo are sent without reloading the page; the panel comes back with the answer, and the
   grid's draft days are set to what the draft now holds. Every change goes through one queue, one at a time: a day changed on the
   grid while Gemini thinks is saved after its answer, so the hand value wins (owner, 2026-11-29), and the revision never races. */
(function () {
    'use strict';

    function planClass(value) { return 'ews-plan-' + (value || 'not-set').toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, ''); }

    function init() {
        var form = document.getElementById('ews-grid-form');
        var queue = Promise.resolve();
        var pending = 0;
        var waiting = {};   // employee|date => hand changes queued, not yet saved: an answer from the server leaves those days as shown
        // The grid script leaves a draft's days out of its own list: their value is set here, so a refused change can be put back
        // (data-saved: what the server holds).
        document.querySelectorAll('td[data-sp]').forEach(function (td) { td.dataset.value = td.dataset.saved = td.getAttribute('data-planned') || ''; });
        function keyOf(td) { return td.getAttribute('data-employee') + '|' + td.getAttribute('data-sp-date'); }

        function panel() { return document.querySelector('[data-sp-draft]'); }

        var asking = false;

        function say(text, type) {
            var root = document.querySelector('[data-sp-root]');
            if (!root) return;
            var box = root.querySelector('.wfo-sp-msg');
            if (!box) { box = document.createElement('div'); root.insertBefore(box, root.firstChild); }
            type = type || 'error';
            box.setAttribute('role', type === 'error' ? 'alert' : 'status');
            box.className = 'ews-notice wfo-sp-msg is-' + type;
            box.textContent = text;
        }

        function replacePanel(html) {
            var wrap = document.createElement('div');
            wrap.innerHTML = html || '';
            var fresh = wrap.querySelector('[data-sp-draft]');
            var now = panel();
            if (fresh && now) { now.parentNode.replaceChild(fresh, now); bind(); return true; }
            return false;
        }

        // The draft's days as the server now holds them, on the grid (the minimum's numbers follow data-planned).
        function showCells(cells) {
            if (!form || !cells) return;
            cells.forEach(function (c) {
                var td = form.querySelector('td[data-sp][data-employee="' + c.employee + '"][data-sp-date="' + c.date + '"]');
                if (!td) return;
                td.dataset.saved = c.status;
                if (waiting[keyOf(td)]) return;   // changed by hand meanwhile: saved next, the hand value stays
                if ((td.getAttribute('data-planned') || '') !== c.status) put(td, c.status);
                td.setAttribute('data-sp', c.src);
            });
        }

        function setRev(rev) {
            var p = panel();
            if (!p || !rev) return;
            p.setAttribute('data-rev', String(rev));
            p.querySelectorAll('input[name=rev]').forEach(function (i) { i.value = String(rev); });
        }

        // A question to Gemini or an Undo, without reloading the page.
        function send(f, onDone) {
            var body = new FormData(f);
            body.append('ajax', '1');
            return fetch(panel().getAttribute('data-url'), { method: 'POST', body: body, credentials: 'same-origin' })
                .then(function (r) { return r.json().catch(function () { return null; }); })
                .then(function (j) {
                    if (!j) throw new Error('');
                    if (j.html) replacePanel(j.html);
                    if (j.cells) showCells(j.cells);
                    if (j.message && j.message.text) say(j.message.text, j.ok ? (j.message.type || 'success') : 'error');
                    onDone(!!j.ok);
                });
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
            if (!td || !panel()) return;
            td.classList.remove('is-changed');
            var value = e.detail.value;
            var key = keyOf(td);
            td.setAttribute('data-sp', 'manual');
            pending++;
            waiting[key] = (waiting[key] || 0) + 1;
            queue = queue.then(function () {
                var p = panel();   // the panel on the page now: an answer or an Undo may have replaced it (review 3.31.171, 5)
                if (!p) throw new Error('');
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
                        td.dataset.saved = value;
                        if (!replacePanel(j.html)) setRev(j.rev);
                    });
            }).catch(function (err) {
                put(td, td.dataset.saved || '');
                var p = panel();
                say(err && err.message ? err.message : (p ? p.getAttribute('data-failed') : ''));
            }).then(function () { pending--; waiting[key]--; });
        });

        // While Gemini thinks the draft stays: Plan again, Discard, Refresh and Apply wait for its answer (review 3.31.171, 1).
        document.addEventListener('submit', function (e) {
            var f = e.target;
            if (!asking || !f.closest || !f.closest('[data-sp-root]') || f.hasAttribute('data-sp-ask')) return;
            e.preventDefault();
            e.stopImmediatePropagation();
            var ask = document.querySelector('[data-sp-ask]');
            say(ask ? ask.getAttribute('data-thinking') : '');
        }, true);

        function bind() {
            var apply = document.querySelector('[data-sp-apply]');
            if (apply && !apply.dataset.bound) {
                apply.dataset.bound = '1';
                apply.addEventListener('submit', function (e) {
                    var p = panel();
                    if (form && form.classList.contains('has-changes')) { e.preventDefault(); say(p.getAttribute('data-unsaved')); return; }
                    var ask = document.querySelector('[data-sp-ask]');
                    if (asking) { e.preventDefault(); say(ask ? ask.getAttribute('data-thinking') : ''); return; }
                    if (pending > 0) {
                        e.preventDefault();
                        say(p.getAttribute('data-saving'));
                        // The panel (and its Apply form) is replaced when the change comes back: submit the form that is on the page then (review 1).
                        queue.then(function () { var now = document.querySelector('[data-sp-apply]'); if (now) { now.querySelector('[name=rev]').value = panel().getAttribute('data-rev'); now.submit(); } });
                    }
                });
            }
            var ask = document.querySelector('[data-sp-ask]');
            if (ask && !ask.dataset.bound && window.fetch && window.FormData) {
                ask.dataset.bound = '1';
                ask.addEventListener('submit', function (e) {
                    e.preventDefault();
                    if (asking) return;
                    var input = ask.querySelector('input[name=text]');
                    var text = input ? input.value.trim() : '';
                    if (!text) return;
                    asking = true;
                    var status = ask.querySelector('[data-sp-status]');
                    var button = ask.querySelector('button[type=submit]');
                    if (status) { status.textContent = ask.getAttribute('data-thinking'); status.hidden = false; }
                    if (button) button.disabled = true;
                    if (input) input.readOnly = true;
                    ask.setAttribute('aria-busy', 'true');
                    var failed = ask.getAttribute('data-failed');
                    function reset() {
                        if (status) status.hidden = true;
                        if (button) button.disabled = false;
                        if (input) input.readOnly = false;
                        ask.removeAttribute('aria-busy');
                    }
                    // In the queue: a change made on the grid just before is saved first, so the question carries the draft's latest
                    // revision; one made while Gemini thinks is saved after its answer.
                    queue = queue.then(function () {
                        var rev = ask.querySelector('input[name=rev]');
                        if (rev && panel()) rev.value = panel().getAttribute('data-rev');
                        return send(ask, function (ok) {
                            asking = false;
                            if (document.querySelector('[data-sp-ask]') === ask) reset();   // no new panel came back
                            // On a refusal the question stays in the box, to send again.
                            var box = document.querySelector('[data-sp-ask] input[name=text]');
                            if (box && !ok) box.value = text;
                            if (box && ok) { box.value = ''; box.focus({ preventScroll: true }); }
                        });
                    }).catch(function () { asking = false; reset(); say(failed); });
                });
            }
            document.querySelectorAll('[data-sp-undo], [data-sp-reset]').forEach(function (f) {
                if (f.dataset.bound || !window.fetch) return;
                f.dataset.bound = '1';
                f.addEventListener('submit', function (e) {
                    e.preventDefault();
                    if (asking) return;
                    if (f.hasAttribute('data-sp-confirm') && !window.confirm(f.getAttribute('data-sp-confirm'))) return;
                    var button = f.querySelector('button');
                    if (button) button.disabled = true;
                    queue = queue.then(function () {
                        var rev = f.querySelector('input[name=rev]');
                        if (rev && panel()) rev.value = panel().getAttribute('data-rev');
                        return send(f, function () { if (button && document.contains(button)) button.disabled = false; });
                    }).catch(function () { if (button) button.disabled = false; var p = panel(); say(p ? p.getAttribute('data-failed') : ''); });
                });
            });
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
