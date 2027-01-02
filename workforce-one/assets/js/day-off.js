/* Work on a day off (3.31.237, docs/tasks/work-on-day-off.md): both sheets (templates/app/day-off-form.php, day-off-team.php). The next days off as
   buttons over the date field, the length of the hours, the last day of the substitute day, and for the manager the people who can be asked for the
   chosen day. "Take a substitute day" opens the leave form on that type. Every form works without this file, except the list of people. */
(function () {
    'use strict';
    var lang = document.documentElement.lang || undefined;
    function num(n) { try { return n.toLocaleString(lang); } catch (e) { return String(n); } }
    function utc(s) { var p = String(s || '').split('-'); return p.length === 3 ? new Date(Date.UTC(+p[0], +p[1] - 1, +p[2])) : null; }
    function day(d) { try { return d.toLocaleDateString(lang, { weekday: 'short', day: 'numeric', month: 'short', timeZone: 'UTC' }); } catch (e) { return d.toISOString().slice(0, 10); } }
    function minutes(t) { var m = /^(\d\d):(\d\d)/.exec(t || ''); return m ? +m[1] * 60 + +m[2] : null; }

    function people(form, date) {
        var box = form.querySelector('[data-dow-people]'), find = form.querySelector('[data-dow-find]'), send = form.querySelector('[data-dow-send]'), text = form.querySelector('[data-dow-send-t]');
        var most = parseInt(form.getAttribute('data-dow-most'), 10) || 100, asked = 0;
        function note(key) { box.textContent = ''; var p = document.createElement('p'); p.className = 'wfo-dow-quiet'; p.textContent = form.getAttribute(key); box.appendChild(p); }
        function count() {
            var all = box.querySelectorAll('input:checked').length;
            box.querySelectorAll('input:not(:checked)').forEach(function (i) { if (!i.hasAttribute('data-no')) i.disabled = all >= most; });
            text.textContent = form.getAttribute('data-t-send').replace('%s', num(all));
            send.disabled = !all;
        }
        function draw(list) {
            box.textContent = '';
            list.forEach(function (p) {
                var label = document.createElement('label'); label.className = 'wfo-dow-person' + (p.ok ? '' : ' is-off');
                var input = document.createElement('input'); input.type = 'checkbox'; input.name = 'dow_people[]'; input.value = String(p.id);
                if (!p.ok) { input.disabled = true; input.setAttribute('data-no', ''); }
                var av = document.createElement('span'); av.className = 'wfo-dow-av'; av.setAttribute('aria-hidden', 'true');
                av.textContent = String(p.name).trim().split(/\s+/).slice(0, 2).map(function (w) { return Array.from(w)[0] || ''; }).join(' ');
                var t = document.createElement('span'); t.className = 'wfo-dow-pt';
                var b = document.createElement('b'); b.dir = 'auto'; b.textContent = p.name;
                var s = document.createElement('small'); s.textContent = p.line;
                t.appendChild(b); t.appendChild(s); label.appendChild(input); label.appendChild(av); label.appendChild(t); box.appendChild(label);
            });
            if (!list.some(function (p) { return p.ok; })) { var n = document.createElement('p'); n.className = 'wfo-dow-quiet'; n.textContent = form.getAttribute('data-t-none'); box.insertBefore(n, box.firstChild); }
            find.hidden = list.length <= 10; find.value = '';
            count();
        }
        function load() {
            var d = date.value, mine = ++asked;
            send.disabled = true; text.textContent = form.getAttribute('data-t-send').replace('%s', num(0));
            if (!/^\d{4}-\d\d-\d\d$/.test(d)) { box.textContent = ''; find.hidden = true; return; }
            note('data-t-wait'); find.hidden = true;
            fetch(form.getAttribute('data-dow-people-url') + '&date=' + encodeURIComponent(d), { credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (j) {
                if (mine !== asked) return;   // another day was chosen meanwhile
                if (j && j.success && j.data && Array.isArray(j.data.people)) draw(j.data.people); else note('data-t-fail');
            }).catch(function () { if (mine === asked) note('data-t-fail'); });
        }
        box.addEventListener('change', count);
        find.addEventListener('input', function () {
            var q = find.value.trim().toLowerCase();
            box.querySelectorAll('.wfo-dow-person').forEach(function (l) { l.hidden = q !== '' && l.textContent.toLowerCase().indexOf(q) === -1; });
        });
        form.closest('dialog').addEventListener('wfo-sheet-open', function () { if (!box.firstChild) load(); });
        return load;
    }

    function setup(form) {
        var days = form.querySelector('[data-dow-days]'), date = form.querySelector('[data-dow-date]'), other = form.querySelector('[data-dow-other]');
        var from = form.querySelector('[data-dow-from]'), to = form.querySelector('[data-dow-to]'), total = form.querySelector('[data-dow-total]'), last = form.querySelector('[data-dow-last]');
        var load = form.hasAttribute('data-dow-people-url') ? people(form, date) : null;
        function press(b) { days.querySelectorAll('.wfo-dow-day').forEach(function (x) { x.setAttribute('aria-pressed', x === b ? 'true' : 'false'); }); date.hidden = b !== other; }
        function until() {
            if (!last) return;
            var d = utc(date.value); if (!d) { last.textContent = ''; return; }
            last.textContent = last.getAttribute('data-text').replace('%s', day(new Date(d.getTime() + parseInt(last.getAttribute('data-expire'), 10) * 864e5)));
        }
        function hours() {
            var a = minutes(from.value), b = minutes(to.value), min = parseInt(total.getAttribute('data-min'), 10) || 0, short = total.getAttribute('data-short');
            if (a === null || b === null) { total.textContent = ''; return; }
            if (b <= a) { total.textContent = total.getAttribute('data-bad'); total.classList.add('is-bad'); return; }
            var n = b - a, h = Math.floor(n / 60), m = n % 60, bad = short !== '' && n < min;
            total.classList.toggle('is-bad', bad);
            total.textContent = (m ? total.getAttribute('data-hm').replace('%1$s', num(h)).replace('%2$s', num(m)) : total.getAttribute('data-h').replace('%s', num(h))) + (bad ? ' · ' + short : '');
        }
        days.hidden = false;
        press(days.querySelector('.wfo-dow-day[aria-pressed="true"]') || other);
        days.addEventListener('click', function (e) {
            var b = e.target.closest('.wfo-dow-day'); if (!b) return;
            press(b);
            if (b === other) { date.focus(); return; }
            if (date.value !== b.getAttribute('data-date')) { date.value = b.getAttribute('data-date'); until(); if (load) load(); }
        });
        date.addEventListener('change', function () { until(); if (load) load(); });
        from.addEventListener('input', hours); to.addEventListener('input', hours);
        until(); hours();
    }

    function init() {
        document.querySelectorAll('form[data-dow-form]').forEach(setup);
        document.addEventListener('click', function (e) {
            var b = e.target.closest('[data-dow-take]'); if (!b) return;
            var s = document.querySelector('#wfo-new-leave select[name="leave_type_id"]');
            if (!s) return;
            s.value = b.getAttribute('data-dow-take'); s.dispatchEvent(new Event('change', { bubbles: true }));
        });
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
    else init();
})();
