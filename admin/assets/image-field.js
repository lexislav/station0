/**
 * Admin image field (0.46) — @admin/_image_field.twig.
 *
 *   Station0ImageField.init({
 *       upload: (file, fileInput, onProgress) => Promise<{filename, url, preview?, thumb?, size?, sizeLabel?, width?, height?} | null>,
 *       i18n:   {close, prev, next, count, missing, meta*},
 *       formatSize: bytes => '245 kB',         // optional (default: kB / MB / GB like upload.js)
 *       meta:   {url: '/admin/media-meta', lang: 'en' | '', csrf: {nameKey, valueKey, name, value}}  // optional (0.49)
 *   })
 *
 * Delegated on `document`, so fields added later (blocks, list rows) work
 * without another call. No inline handlers (admin CSP).
 *
 * - `.img-field`: drop zone / preview (`.img-field-stage`, click / Enter /
 *   Space = choose a file, a dropped image file is uploaded), Replace,
 *   Enlarge, Remove, a typed name updates the preview. The value input
 *   (`.img-field-name`) gets bubbling `input` + `change` after each change,
 *   so dirty tracking, computed titles and plugin previews follow.
 * - Lightbox: Enlarge, a double click on the preview, or `.img-thumb-zoom`
 *   on a list row thumb (`.img-thumb-upload`). In a list, ← / → step through
 *   the list's images. One `<dialog class="img-lightbox">`, built on first use.
 * - Image defaults (0.49, `opts.meta`): the lightbox edits the file's
 *   `_media.yaml` entry (alt, title, caption, copyright — Service\MediaMeta)
 *   in the editor's language; picking a file (upload, typed name) and saving
 *   the defaults fill the usage's EMPTY fields with them: list rows by
 *   sub-field name (`alt`, `title`, `caption`, `copyright`), a single field
 *   by `<field>_alt` … next to it. Values already there are never replaced.
 */
(function (window, document) {
    'use strict';

    var opts = { upload: null, i18n: {}, formatSize: null, meta: null };
    var KEYS = ['alt', 'title', 'caption', 'copyright'];
    var started = false;

    function t(key, fallback) { return (opts.i18n && opts.i18n[key]) || fallback; }

    /** Same units as upload.js formatSize() and ByteSize::format(): kB, MB, GB. */
    function fmtSize(bytes) {
        if (opts.formatSize) return opts.formatSize(bytes);
        var units = [['GB', 1073741824], ['MB', 1048576]];
        for (var i = 0; i < units.length; i++) {
            if (bytes >= units[i][1]) {
                var n = bytes / units[i][1];
                return (n % 1 === 0 ? String(n) : String(Math.round(n * 10) / 10)) + ' ' + units[i][0];
            }
        }
        return Math.max(1, Math.round(bytes / 1024)) + ' kB';
    }

    /** "1920 × 1080 px · 245 kB" (parts that are known). */
    function metaText(width, height, size) {
        var parts = [];
        if (width && height) parts.push(width + ' × ' + height + ' px');
        if (size) parts.push(fmtSize(size));
        return parts.join(' · ');
    }

    /** URL of a stored value: external / absolute as is, a bare name under `base` ('' = unknown). */
    function resolveUrl(value, base) {
        value = String(value || '').trim();
        if (value === '') return '';
        if (/^[a-z][a-z0-9+.-]*:\/\//i.test(value) || value.charAt(0) === '/') return value;
        return base ? base.replace(/\/+$/, '') + '/' + value : '';
    }

    function isImageFile(f) {
        return !!f && ((f.type || '').indexOf('image/') === 0 || /\.svg$/i.test(f.name || ''));
    }

    function isFileDrag(e) {
        return !!e.dataTransfer && Array.prototype.indexOf.call(e.dataTransfer.types || [], 'Files') !== -1;
    }

    // Our own events: listeners elsewhere follow them, typed() must not.
    var firing = false;
    function fire(input) {
        firing = true;
        try {
            input.dispatchEvent(new Event('input', { bubbles: true }));
            input.dispatchEvent(new Event('change', { bubbles: true }));
        } finally { firing = false; }
    }

    // ── One field ──────────────────────────────────────────────────────────

    function parts(field) {
        return {
            stage:   field.querySelector('.img-field-stage'),
            img:     field.querySelector('.img-field-img'),
            input:   field.querySelector('.img-field-name'),
            meta:    field.querySelector('.img-field-meta'),
            file:    field.querySelector('.img-field-file'),
            replace: field.querySelector('.img-field-replace'),
            prog:    field.querySelector('.img-field-progress'),
            bar:     field.querySelector('.img-field-progress-bar')
        };
    }

    /** Empty / filled state: class, Upload ↔ Replace label, preview visibility. */
    function setState(field, filled) {
        var p = parts(field);
        field.classList.toggle('is-empty', !filled);
        if (!filled) field.classList.remove('is-missing');
        if (p.replace) p.replace.textContent = filled ? p.replace.dataset.labelFilled : p.replace.dataset.labelEmpty;
        if (p.img) p.img.hidden = !filled || !p.img.getAttribute('src');
    }

    /** Show `src` in the preview (`full` = original for the lightbox). */
    function showImage(field, src, full) {
        var p = parts(field);
        field.classList.remove('is-missing');
        if (p.img) {
            p.img.dataset.full = full || src || '';
            if (src) p.img.setAttribute('src', src); else p.img.removeAttribute('src');
        }
        setState(field, true);
    }

    function clearField(field) {
        var p = parts(field);
        if (p.img) { p.img.removeAttribute('src'); p.img.dataset.full = ''; }
        if (p.meta) { p.meta.textContent = ''; delete p.meta.dataset.size; }
        if (p.input.value !== '') { p.input.value = ''; fire(p.input); }
        setState(field, false);
    }

    /** A typed / pasted value: preview from the resolved URL, no meta until it loads. */
    function typed(field) {
        var p = parts(field);
        var url = resolveUrl(p.input.value, field.dataset.mediaBase || '');
        if (p.meta) { p.meta.textContent = ''; delete p.meta.dataset.size; }
        if (p.input.value.trim() === '') { setState(field, false); if (p.img) p.img.removeAttribute('src'); return; }
        showImage(field, url, url);
        if (!url) field.classList.remove('is-missing');
    }

    function chooseFile(field) {
        if (field.classList.contains('is-uploading')) return;
        var p = parts(field);
        if (p.file) p.file.click();
    }

    function upload(field, file) {
        if (!opts.upload || !file || field.classList.contains('is-uploading')) return;
        var p = parts(field);
        var before = { src: p.img ? p.img.getAttribute('src') : null, full: p.img ? p.img.dataset.full : '', meta: p.meta ? p.meta.textContent : '', empty: field.classList.contains('is-empty') };
        var blob = window.URL && URL.createObjectURL ? URL.createObjectURL(file) : '';
        if (blob) showImage(field, blob, blob);
        field.classList.add('is-uploading');
        if (p.prog) p.prog.hidden = false;
        if (p.bar) p.bar.style.width = '0';

        return Promise.resolve(opts.upload(file, p.file, function (frac) {
            if (p.bar) p.bar.style.width = Math.round(frac * 100) + '%';
        })).then(function (res) {
            return res;
        }, function () { return null; }).then(function (res) {
            field.classList.remove('is-uploading');
            if (p.prog) p.prog.hidden = true;
            if (blob) URL.revokeObjectURL(blob);
            if (!res || !res.filename) {
                // Refused / failed: back to what was there.
                if (before.empty) { if (p.img) p.img.removeAttribute('src'); setState(field, false); }
                else showImage(field, before.src, before.full);
                if (p.meta) p.meta.textContent = before.meta;
                return null;
            }
            showImage(field, res.preview || res.thumb || res.url, res.url);
            if (p.meta) {
                p.meta.textContent = metaText(res.width, res.height, res.size);
                if (res.size) p.meta.dataset.size = res.size;
            }
            p.input.value = res.filename;
            fire(p.input);
            return Promise.resolve(prefill(field, res.url)).then(function () { return res; });
        });
    }

    // ── Image defaults (`_media.yaml`) ─────────────────────────────────────

    /** `/media/…` path of a URL (other hosts, blobs: ''). */
    function mediaPath(url) {
        var m = /^(?:https?:\/\/[^\/]+)?(\/media\/[^?#]+)/i.exec(String(url || ''));
        if (!m) return '';
        if (/^https?:/i.test(url) && url.indexOf(window.location.origin + '/') !== 0) return '';
        return m[1];
    }

    function metaGet(url) {
        var path = mediaPath(url);
        if (!opts.meta || !path) return Promise.resolve(null);
        var q = '?url=' + encodeURIComponent(path) + (opts.meta.lang ? '&lang=' + encodeURIComponent(opts.meta.lang) : '');
        return fetch(opts.meta.url + q, { credentials: 'same-origin', headers: { Accept: 'application/json' } })
            .then(function (r) { return r.ok ? r.json() : null; }, function () { return null; });
    }

    function metaSave(url, values) {
        var fd = new FormData();
        fd.append('url', mediaPath(url));
        fd.append('lang', opts.meta.lang || '');
        KEYS.forEach(function (k) { if (k in values) fd.append('values[' + k + ']', values[k]); });
        var c = opts.meta.csrf || {};
        if (c.nameKey) { fd.append(c.nameKey, c.name); fd.append(c.valueKey, c.value); }
        return fetch(opts.meta.url, { method: 'POST', body: fd, credentials: 'same-origin', headers: { Accept: 'application/json' } })
            .then(function (r) { return r.json().then(function (j) { return r.ok ? j : Promise.reject(j); }); });
    }

    /**
     * The inputs of one usage that take defaults: {alt: el, …}. `el` = a
     * list row's thumb (`.img-thumb-upload`, its `.list-item`) or an
     * `.img-field` (siblings `<name>_alt` … in the same block / form).
     */
    function targetsFor(el) {
        var out = {};
        var row = el.closest('.list-item');
        if (row && el.closest('.img-thumb-upload')) {
            KEYS.forEach(function (k) {
                var input = row.querySelector('[data-subfield="' + k + '"]');
                if (input && input.closest('.list-item') === row) out[k] = input;
            });
            return out;
        }
        var field = el.closest('.img-field');
        var input = field && field.querySelector('.img-field-name');
        if (!input) return out;
        var name = input.dataset.field || input.getAttribute('name') || '';
        if (!name) return out;
        var scope = field.closest('[data-block-id], .block-item') || field.closest('form') || document;
        KEYS.forEach(function (k) {
            var n = name + '_' + k;
            var t = scope.querySelector('[data-field="' + n + '"], [name="' + n + '"]');
            if (t) out[k] = t;
        });
        return out;
    }

    /** Set an empty input (plain, or the textarea of a lazy Markdown field). */
    function fillOne(input, value) {
        if (!value || String(input.value || '').trim() !== '' || input.readOnly || input.disabled || input.closest('[inert]')) return false;
        var md = input.closest('.md-field');
        if (md) {
            if (md.classList.contains('is-ready')) return false;   // a live editor owns the value
            var prev = md.querySelector(':scope > .md-preview');
            if (prev) { prev.textContent = value; prev.classList.remove('is-empty'); }
        } else if (input.type === 'hidden') {
            return false;
        }
        input.value = value;
        input.dispatchEvent(new Event('input', { bubbles: true }));
        input.dispatchEvent(new Event('change', { bubbles: true }));
        return true;
    }

    /** Fill the empty fields of `el`'s usage from the defaults of `url`. */
    function fillFrom(el, defaults) {
        var n = 0;
        var targets = targetsFor(el);
        KEYS.forEach(function (k) { if (targets[k] && fillOne(targets[k], defaults && defaults[k])) n++; });
        return n;
    }

    function prefill(el, url) {
        if (!opts.meta || !el) return Promise.resolve(0);
        var targets = targetsFor(el);
        if (!Object.keys(targets).length) return Promise.resolve(0);
        return metaGet(url).then(function (json) { return json ? fillFrom(el, json.defaults) : 0; });
    }

    // ── Lightbox ───────────────────────────────────────────────────────────

    var box = null;
    var items = [];
    var index = 0;

    function build() {
        if (box) return box;
        box = document.createElement('dialog');
        box.className = 'img-lightbox';
        box.setAttribute('aria-label', t('enlarge', 'Image'));
        box.innerHTML =
            '<figure class="img-lightbox-figure"><img class="img-lightbox-img" alt="">'
            + '<figcaption class="img-lightbox-caption"><span class="img-lightbox-name"></span>'
            + '<span class="img-lightbox-meta"></span><span class="img-lightbox-count"></span></figcaption></figure>'
            + '<form class="img-lightbox-panel" hidden novalidate>'
            + '<h2 class="img-lightbox-panel-title"></h2><p class="img-lightbox-panel-hint"></p>'
            + KEYS.map(function (k) {
                return '<label class="img-lightbox-field"><span data-label="' + k + '"></span>'
                    + (k === 'caption' ? '<textarea class="input" rows="3" name="' + k + '"></textarea>' : '<input class="input" type="text" name="' + k + '">')
                    + '</label>';
            }).join('')
            + '<div class="img-lightbox-panel-actions"><button type="submit" class="btn btn-sm primary img-lightbox-save"></button>'
            + '<button type="button" class="btn btn-sm img-lightbox-apply"></button></div>'
            + '<p class="img-lightbox-status" role="status" aria-live="polite"></p></form>'
            + '<button type="button" class="img-lightbox-close"></button>'
            + '<button type="button" class="img-lightbox-prev"></button>'
            + '<button type="button" class="img-lightbox-next"></button>';
        var close = box.querySelector('.img-lightbox-close');
        var prev  = box.querySelector('.img-lightbox-prev');
        var next  = box.querySelector('.img-lightbox-next');
        close.textContent = '×'; close.title = close.ariaLabel = t('close', 'Close');
        prev.textContent  = '‹'; prev.title  = prev.ariaLabel  = t('prev', 'Previous image');
        next.textContent  = '›'; next.title  = next.ariaLabel  = t('next', 'Next image');
        close.addEventListener('click', function () { box.close(); });
        prev.addEventListener('click', function () { step(-1); });
        next.addEventListener('click', function () { step(1); });
        // A click on the backdrop (the dialog itself, outside the figure) closes it.
        box.addEventListener('click', function (e) { if (e.target === box) box.close(); });
        var panel = box.querySelector('.img-lightbox-panel');
        panel.querySelector('.img-lightbox-panel-title').textContent = t('metaTitle', 'Defaults for this file');
        panel.querySelector('.img-lightbox-panel-hint').textContent = t('metaHint', 'Filled into empty fields wherever this file is used.');
        KEYS.forEach(function (k) {
            panel.querySelector('[data-label="' + k + '"]').textContent = t('meta_' + k, k);
        });
        panel.querySelector('.img-lightbox-save').textContent = t('metaSave', 'Save defaults');
        panel.querySelector('.img-lightbox-apply').textContent = t('metaApply', 'Fill empty fields');
        panel.addEventListener('submit', function (e) { e.preventDefault(); saveMeta(); });
        panel.querySelector('.img-lightbox-apply').addEventListener('click', function () {
            var it = items[index];
            if (!it) return;
            var n = fillFrom(it.el, readPanel());
            status(n ? t('metaFilled', 'Filled: %d').replace('%d', n) : t('metaNothing', 'No empty field to fill.'));
        });
        box.addEventListener('keydown', function (e) {
            if (e.target.closest && e.target.closest('.img-lightbox-panel')) return;
            if (e.key === 'ArrowLeft')  { e.preventDefault(); step(-1); }
            if (e.key === 'ArrowRight') { e.preventDefault(); step(1); }
        });
        box.querySelector('.img-lightbox-img').addEventListener('load', function () {
            var it = items[index];
            if (!it) return;
            var img = this;
            box.querySelector('.img-lightbox-meta').textContent =
                metaText(it.svg ? 0 : img.naturalWidth, it.svg ? 0 : img.naturalHeight, it.size);
        });
        document.body.appendChild(box);
        return box;
    }

    function render() {
        var it = items[index];
        var img = box.querySelector('.img-lightbox-img');
        box.querySelector('.img-lightbox-name').textContent = it.name;
        box.querySelector('.img-lightbox-meta').textContent = it.size ? fmtSize(it.size) : '';
        var many = items.length > 1;
        box.querySelector('.img-lightbox-count').textContent = many
            ? t('count', '%1$d / %2$d').replace('%1$d', index + 1).replace('%2$d', items.length) : '';
        box.querySelector('.img-lightbox-prev').hidden = !many;
        box.querySelector('.img-lightbox-next').hidden = !many;
        img.alt = it.name;
        img.src = it.url;
        loadMeta(it);
    }

    function readPanel() {
        var panel = box.querySelector('.img-lightbox-panel');
        var out = {};
        KEYS.forEach(function (k) { out[k] = panel.elements[k].value.trim(); });
        return out;
    }

    function status(text, bad) {
        var el = box.querySelector('.img-lightbox-status');
        el.textContent = text || '';
        el.classList.toggle('is-error', !!bad);
    }

    var loading = 0;
    function loadMeta(it) {
        var panel = box.querySelector('.img-lightbox-panel');
        var my = ++loading;
        status('');
        if (!opts.meta || !mediaPath(it.url)) { panel.hidden = true; box.classList.remove('has-panel'); return; }
        panel.hidden = false;
        box.classList.add('has-panel');
        panel.classList.add('is-loading');
        KEYS.forEach(function (k) { panel.elements[k].value = ''; panel.elements[k].disabled = true; });
        metaGet(it.url).then(function (json) {
            if (my !== loading) return;
            panel.classList.remove('is-loading');
            if (!json) { panel.hidden = true; box.classList.remove('has-panel'); return; }
            var lang = json.lang ? ' (' + String(json.lang).toUpperCase() + ')' : '';
            var shared = json.shared || [];
            KEYS.forEach(function (k) {
                panel.elements[k].value = (json.defaults && json.defaults[k]) || '';
                panel.elements[k].disabled = false;
                panel.querySelector('[data-label="' + k + '"]').textContent = t('meta_' + k, k)
                    + (json.languages && json.languages.length > 1 && shared.indexOf(k) === -1 ? lang : '');
            });
        });
    }

    function saveMeta() {
        var it = items[index];
        if (!it || !opts.meta) return;
        var btn = box.querySelector('.img-lightbox-save');
        var values = readPanel();
        btn.disabled = true;
        metaSave(it.url, values).then(function () {
            var n = fillFrom(it.el, values);
            status(t('metaSaved', 'Saved.') + (n ? ' ' + t('metaFilled', 'Filled: %d').replace('%d', n) : ''));
        }, function (err) {
            status((err && err.error) || t('metaError', 'Could not save.'), true);
        }).then(function () { btn.disabled = false; });
    }

    function step(d) {
        if (items.length < 2) return;
        index = (index + d + items.length) % items.length;
        render();
    }

    /** Lightbox items of a list (`.list-field`) or of one field. */
    function itemsFor(el) {
        var list = el.closest('.list-field');
        var base = (list || el.closest('[data-media-base]') || document.body).dataset.mediaBase || '';
        var out = [];
        if (list) {
            Array.prototype.forEach.call(list.querySelectorAll('.img-thumb-upload'), function (w) {
                var input = w.querySelector('[data-subfield]');
                var url = resolveUrl(input && input.value, base);
                if (url) out.push({ el: w, url: url, name: input.value, svg: /\.svg(\?|$)/i.test(url) });
            });
            return out;
        }
        var field = el.closest('.img-field');
        if (field) {
            var p = parts(field);
            var url = (p.img && p.img.dataset.full) || resolveUrl(p.input.value, base);
            if (url && !/^blob:/.test(url)) {
                out.push({ el: field, url: url, name: p.input.value, svg: /\.svg(\?|$)/i.test(url),
                           size: p.meta && p.meta.dataset.size ? parseInt(p.meta.dataset.size, 10) : 0 });
            }
        }
        return out;
    }

    function open(el) {
        var list = itemsFor(el);
        if (!list.length) return;
        var own = el.closest('.img-thumb-upload, .img-field');
        index = -1;
        list.forEach(function (it, i) { if (it.el === own) index = i; });
        if (index < 0) return;
        items = list;
        build();
        render();
        if (box.showModal) box.showModal(); else box.setAttribute('open', '');
    }

    // ── Wiring ─────────────────────────────────────────────────────────────

    function start() {
        if (started) return;
        started = true;

        document.addEventListener('click', function (e) {
            var zoom = e.target.closest('.img-thumb-zoom');
            if (zoom) { e.preventDefault(); e.stopPropagation(); open(zoom); return; }
            var field = e.target.closest('.img-field');
            if (!field) return;
            if (e.target.closest('.img-field-enlarge')) { open(field); return; }
            if (e.target.closest('.img-field-remove'))  { clearField(field); return; }
            if (e.target.closest('.img-field-replace') || e.target.closest('.img-field-stage')) {
                // A click on a filled preview opens the picker too; double click enlarges.
                if (e.detail > 1) return;
                chooseFile(field);
            }
        }, true);

        document.addEventListener('dblclick', function (e) {
            var stage = e.target.closest('.img-field-stage');
            if (stage && !stage.closest('.img-field').classList.contains('is-empty')) open(stage);
        });

        document.addEventListener('keydown', function (e) {
            var stage = e.target.closest && e.target.closest('.img-field-stage');
            if (!stage || (e.key !== 'Enter' && e.key !== ' ')) return;
            e.preventDefault();
            chooseFile(stage.closest('.img-field'));
        });

        document.addEventListener('change', function (e) {
            if (e.target.matches('.img-field-file')) {
                var file = e.target.files && e.target.files[0];
                var field = e.target.closest('.img-field');
                e.target.value = '';
                if (file && field) upload(field, file);
            }
        });

        // A typed / pasted name (committed): fill empty fields from its defaults.
        document.addEventListener('change', function (e) {
            if (firing || !e.target.matches('.img-field-name')) return;
            var field = e.target.closest('.img-field');
            var url = field && resolveUrl(e.target.value, field.dataset.mediaBase || '');
            if (url) prefill(field, url);
        });

        document.addEventListener('input', function (e) {
            if (!firing && e.target.matches('.img-field-name')) {
                var field = e.target.closest('.img-field');
                if (field && !field.classList.contains('is-uploading')) typed(field);
            }
        });

        // A preview that does not load (typed name, file gone) = "File not found".
        document.addEventListener('error', function (e) {
            if (e.target.matches && e.target.matches('.img-field-img') && e.target.getAttribute('src')) {
                var field = e.target.closest('.img-field');
                if (field && !field.classList.contains('is-empty')) {
                    field.classList.add('is-missing');
                    e.target.hidden = true;
                }
            }
        }, true);

        document.addEventListener('dragover', function (e) {
            var field = e.target.closest && e.target.closest('.img-field');
            if (!field || !isFileDrag(e) || field.closest('[inert]')) return;
            e.preventDefault();
            e.stopPropagation();
            e.dataTransfer.dropEffect = 'copy';
            field.classList.add('is-dragover');
        });
        document.addEventListener('dragleave', function (e) {
            var field = e.target.closest && e.target.closest('.img-field');
            if (field && !field.contains(e.relatedTarget)) field.classList.remove('is-dragover');
        });
        document.addEventListener('drop', function (e) {
            var field = e.target.closest && e.target.closest('.img-field');
            if (!field || !isFileDrag(e)) return;
            e.preventDefault();
            e.stopPropagation();
            field.classList.remove('is-dragover');
            var files = Array.prototype.filter.call(e.dataTransfer.files || [], isImageFile);
            if (files.length) upload(field, files[0]);
        });
    }

    window.Station0ImageField = {
        init: function (o) {
            o = o || {};
            if (o.upload) opts.upload = o.upload;
            if (o.i18n) opts.i18n = o.i18n;
            if (o.formatSize) opts.formatSize = o.formatSize;
            if (o.meta) opts.meta = o.meta;
            start();
        },
        open: open,
        upload: upload,
        clear: clearField,
        prefill: prefill,
        _pure: { resolveUrl: resolveUrl, metaText: metaText, isImageFile: isImageFile, mediaPath: mediaPath, targetsFor: targetsFor, fillOne: fillOne }
    };
})(window, document);
