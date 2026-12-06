/* WhatsApp notifications on My Profile (3.31.178): the card's forms are sent in the background and the card is drawn again
   in place (no page load); while it waits for the START message it asks for itself every 10 seconds. Without JavaScript
   the forms still work as normal posts. */
(function () {
    'use strict';
    var busy = false;
    function card() { return document.getElementById('wfo-wa'); }
    function swap(html) {
        var old = card();
        if (!old || !html) return;
        var box = document.createElement('div');
        box.innerHTML = html;
        var fresh = box.querySelector('#wfo-wa');
        if (fresh) { old.parentNode.replaceChild(fresh, old); watch(); }
    }
    function fail(text) {
        var c = card();
        if (!c) return;
        var p = c.querySelector('.wfo-wa-msg[data-js]');
        if (!p) { p = document.createElement('p'); p.className = 'wfo-wa-msg is-bad'; p.setAttribute('data-js', '1'); p.setAttribute('role', 'alert'); c.appendChild(p); }
        p.textContent = text;
    }
    document.addEventListener('submit', function (e) {
        var f = e.target;
        if (!f || !f.matches || !f.matches('#wfo-wa form, form[id^="wfo-wa-"]') || !window.fetch || !window.FormData) return;
        e.preventDefault();
        if (busy) return;
        busy = true;
        var c = card();
        if (c) c.setAttribute('aria-busy', 'true');
        var data = new FormData(f);
        data.append('ajax', '1');
        fetch(f.getAttribute('action') || window.location.href, { method: 'POST', body: data, credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
            .then(function (r) { return r.json().catch(function () { throw new Error('HTTP ' + r.status); }); })
            .then(function (j) { if (j && j.html) swap(j.html); else fail((c && c.getAttribute('data-wfo-wa-error')) || 'Something went wrong. Try again.'); })
            .catch(function (err) { fail(((c && c.getAttribute('data-wfo-wa-error')) || 'Something went wrong. Try again.') + ' (' + err.message + ')'); })
            .then(function () { busy = false; var n = card(); if (n) n.removeAttribute('aria-busy'); });
    });
    var timer = null;
    function watch() {
        if (timer) { clearTimeout(timer); timer = null; }
        var c = card();
        var url = c && c.getAttribute('data-wfo-wa-status');
        if (!url || !window.fetch) return;
        timer = setTimeout(function () {
            if (document.hidden) { watch(); return; }
            fetch(url, { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
                .then(function (r) { return r.json(); })
                .then(function (j) { if (j && j.html) swap(j.html); else watch(); })
                .catch(function () { watch(); });
        }, 10000);
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', watch); else watch();
})();
