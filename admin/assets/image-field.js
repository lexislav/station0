/**
 * Admin image field (0.46) — @admin/_image_field.twig.
 *
 *   Station0ImageField.init({
 *       upload: (file, fileInput, onProgress) => Promise<{filename, url, preview?, thumb?, size?, sizeLabel?, width?, height?} | null>,
 *       i18n:   {close, prev, next, count, missing},
 *       formatSize: bytes => '245 kB'          // optional (default: kB / MB / GB like upload.js)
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
 */
(function (window, document) {
    'use strict';

    var opts = { upload: null, i18n: {}, formatSize: null };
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
            return res;
        });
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
        box.addEventListener('keydown', function (e) {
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
            start();
        },
        open: open,
        upload: upload,
        clear: clearField,
        _pure: { resolveUrl: resolveUrl, metaText: metaText, isImageFile: isImageFile }
    };
})(window, document);
