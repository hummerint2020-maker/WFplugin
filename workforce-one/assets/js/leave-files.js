/*
 * Leave attachments (3.31.174, docs/tasks/leave-attachments.md): the files field of the leave forms
 * (templates/app/leave-files-field.php) and "Add a file" / remove on My requests (templates/app/leave-files.php).
 * Loaded only while the feature is on. The server checks everything again; this only helps before sending:
 *  - the field shows for the leave type chosen (its <option data-files="optional|required">);
 *  - a photo is made smaller on the phone (at most 2000 px, JPEG): faster on mobile data, under the host's limits;
 *  - up to 3 files, each under the size limit, photos or PDFs only; a required type cannot be sent without one.
 * Translated texts come from the field's data-* attributes.
 */
(function () {
    'use strict';

    var MAX_SIDE = 2000;
    var canCarry = (function () { try { return typeof DataTransfer === 'function' && !!new DataTransfer().items; } catch (e) { return false; } })();

    function isPdf(f) { return f.type === 'application/pdf' || /\.pdf$/i.test(f.name); }
    function isHeic(f) { return /image\/hei[cf]/i.test(f.type) || /\.hei[cf]$/i.test(f.name); }
    function isImage(f) { return /^image\/(jpeg|png|hei[cf])$/i.test(f.type) || /\.(jpe?g|png|hei[cf])$/i.test(f.name); }

    function sizeLabel(n) {
        return n >= 1048576 ? (Math.round(n / 104857.6) / 10) + ' MB' : Math.max(1, Math.round(n / 1024)) + ' KB';
    }

    /* A photo drawn again at most MAX_SIDE px as a JPEG (also drops its EXIF); the file as it is when the browser cannot read it. */
    function shrink(file) {
        return new Promise(function (resolve) {
            if (!isImage(file) || file.size < 900 * 1024 || !window.URL || !document.createElement('canvas').toBlob) { resolve({ file: file, resized: false }); return; }
            var url = URL.createObjectURL(file);
            var img = new Image();
            img.onload = function () {
                var w = img.naturalWidth, h = img.naturalHeight, k = Math.min(1, MAX_SIDE / Math.max(w, h));
                var c = document.createElement('canvas');
                c.width = Math.max(1, Math.round(w * k)); c.height = Math.max(1, Math.round(h * k));
                c.getContext('2d').drawImage(img, 0, 0, c.width, c.height);
                URL.revokeObjectURL(url);
                c.toBlob(function (blob) {
                    if (!blob || blob.size >= file.size) { resolve({ file: file, resized: false }); return; }
                    var name = file.name.replace(/\.[^.]+$/, '') + '.jpg';
                    try { resolve({ file: new File([blob], name, { type: 'image/jpeg' }), resized: true }); } catch (e) { resolve({ file: file, resized: false }); }
                }, 'image/jpeg', 0.85);
            };
            img.onerror = function () { URL.revokeObjectURL(url); resolve({ file: file, resized: false }); };
            img.src = url;
        });
    }

    function icon(name) {
        var p = name === 'close' ? '<path d="M18 6 6 18M6 6l12 12"/>' : (name === 'alert' ? '<circle cx="12" cy="12" r="9"/><path d="M12 8v5M12 16h.01"/>' : '<rect x="2" y="5" width="20" height="14" rx="2"/><circle cx="8" cy="12" r="2.5"/><path d="M14 10h5M14 14h3"/>');
        return '<svg class="wfo-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' + p + '</svg>';
    }

    function field(box) {
        var form = box.closest('form');
        if (!form) return;
        var type = form.querySelector('select[name="leave_type_id"]');
        var need = box.querySelector('[data-lf-need]');
        var chips = box.querySelector('[data-lf-chips]');
        var err = box.querySelector('[data-lf-err]');
        var pickers = box.querySelectorAll('[data-lf-input]');
        var max = parseInt(box.getAttribute('data-max'), 10) || 10485760;
        var most = parseInt(box.getAttribute('data-count'), 10) || 3;
        var list = [];   // {file, resized}
        var busy = 0, waiting = false;   // photos still being made smaller; a send asked meanwhile goes once they are ready
        var carrier = null;
        if (canCarry) {
            // One hidden input carries the files picked with either button, so a chip can be removed.
            carrier = document.createElement('input');
            carrier.type = 'file'; carrier.name = 'leave_files[]'; carrier.multiple = true; carrier.hidden = true;
            box.appendChild(carrier);
            pickers.forEach(function (p) { p.removeAttribute('name'); });
        }
        function rule() {
            var opt = type && type.options[type.selectedIndex];
            return opt ? (opt.getAttribute('data-files') || 'none') : 'none';
        }
        function say(text) { err.textContent = text || ''; err.hidden = !text; }
        function sync() {
            if (carrier) {
                var dt = new DataTransfer();
                list.forEach(function (x) { dt.items.add(x.file); });
                carrier.files = dt.files;
            }
            chips.innerHTML = '';
            list.forEach(function (x, i) {
                var li = document.createElement('li');
                li.className = 'wfo-lf-chip';
                var kind = isPdf(x.file) ? 'PDF' : box.getAttribute('data-photo');
                li.innerHTML = icon('id') + '<span><b dir="auto"></b><small></small></span>' + (carrier ? '<button type="button">' + icon('close') + '</button>' : '');
                li.querySelector('b').textContent = x.file.name;
                li.querySelector('small').textContent = kind + ' · ' + sizeLabel(x.file.size) + (x.resized ? ' · ' + box.getAttribute('data-resized') : '');
                var rm = li.querySelector('button');
                if (rm) { rm.setAttribute('aria-label', box.getAttribute('data-remove') + ' ' + x.file.name); rm.addEventListener('click', function () { list.splice(i, 1); say(''); sync(); }); }
                chips.appendChild(li);
            });
        }
        function show() {
            var r = rule();
            box.hidden = r === 'none';
            if (need) need.textContent = box.getAttribute(r === 'required' ? 'data-required' : 'data-optional');
            if (r === 'none') { list = []; pickers.forEach(function (p) { p.value = ''; }); say(''); sync(); }
        }
        pickers.forEach(function (p) {
            p.addEventListener('change', function () {
                var picked = Array.prototype.slice.call(p.files || []);
                if (!carrier) { list = []; pickers.forEach(function (q) { Array.prototype.forEach.call(q.files || [], function (f) { list.push({ file: f, resized: false }); }); }); sync(); return; }
                p.value = '';
                say('');
                busy++;
                var jobs = picked.map(function (f) {
                    if (!isImage(f) && !isPdf(f)) { say(box.getAttribute('data-msg-kind')); return Promise.resolve(null); }
                    return isHeic(f) ? Promise.resolve({ file: f, resized: false }) : shrink(f);
                });
                Promise.all(jobs).then(function (done) {
                    done.forEach(function (x) {
                        if (!x) return;
                        if (x.file.size > max) { say(box.getAttribute('data-msg-size')); return; }
                        if (list.length >= most) { say(box.getAttribute('data-msg-count')); return; }
                        list.push(x);
                    });
                    sync();
                    busy--;
                    if (!busy && waiting) { waiting = false; if (form.requestSubmit) form.requestSubmit(); else form.submit(); }
                });
            });
        });
        if (type) type.addEventListener('change', show);
        form.addEventListener('submit', function (e) {
            if (busy) { e.preventDefault(); e.stopImmediatePropagation(); waiting = true; return; }
            var r = rule();
            var n = carrier ? list.length : Array.prototype.reduce.call(pickers, function (s, p) { return s + ((p.files && p.files.length) || 0); }, 0);
            if (r === 'required' && n === 0) { e.preventDefault(); e.stopImmediatePropagation(); say(box.getAttribute('data-msg-required')); box.scrollIntoView({ block: 'center', behavior: 'smooth' }); }
        });
        show();
    }

    /* My requests: "Add a file" sends the file as soon as it is picked (made smaller first). */
    function addForm(form) {
        var input = form.querySelector('[data-lf-addinput]');
        if (!input) return;
        input.addEventListener('change', function () {
            var f = input.files && input.files[0];
            if (!f) return;
            var go = function (x) {
                if (x && x.resized && canCarry) { var dt = new DataTransfer(); dt.items.add(x.file); input.files = dt.files; }
                form.classList.add('is-sending');
                if (form.requestSubmit) form.requestSubmit(); else form.submit();
            };
            if (isImage(f) && !isHeic(f)) shrink(f).then(go); else go(null);
        });
    }

    function ready() {
        document.querySelectorAll('[data-lf-field]').forEach(field);
        document.querySelectorAll('[data-lf-add]').forEach(addForm);
        document.addEventListener('submit', function (e) {
            var f = e.target;
            if (f && f.matches && f.matches('[data-lf-confirm]') && !window.confirm(f.getAttribute('data-lf-confirm'))) { e.preventDefault(); e.stopImmediatePropagation(); }
        }, true);
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', ready); else ready();
})();
