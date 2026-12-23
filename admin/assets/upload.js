/*
 * Station0 admin uploads (0.29): one entry point for every upload of the
 * admin — field buttons, galleries, file lists, the page files card, images
 * dropped into or pasted into the text editors.
 *
 *   Station0Upload.configure({chunkSize, maxImage, maxFile, phpLimit, csrf, i18n})
 *   Station0Upload.send(file, {url, fields, field, rule, onProgress}) → Promise<{filename, url, thumb[, preview, size, sizeLabel, width, height]} | null>
 *   Station0Upload.targetOf(input)  → {field, rule} | null (from data-upload-* / the list's item fields)
 *
 * A file up to `chunkSize` goes in one POST; a larger one in chunks of
 * `chunkSize` (UploadChunks on the server: `upload`, `offset`, `total`,
 * `name`, part `chunk`), each below PHP's post_max_size, resumed from the
 * server's `received` after a 409 and retried after a dropped request.
 * `field` names the schema field (`page.hero`, `block.video.file`,
 * `item.image`); the server applies its own `max_size` / `accept` — `rule`
 * here only refuses early in the browser with a clear message.
 *
 * Every upload shows in a tray (bottom right): name, progress, Cancel
 * (aborts the request and drops the server's partial file). No inline
 * handlers (admin CSP).
 */
(function (window) {
    'use strict';

    var IMAGE_EXT = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'svg'];
    var RETRIES   = 3;

    var cfg = {
        chunkSize: 8 * 1024 * 1024,
        maxImage: 8 * 1024 * 1024,
        maxFile: 32 * 1024 * 1024,
        phpLimit: null,
        number: { decimal: '.', thousands: ',' },   // LocalFormat::separators(), the admin's language
        csrf: null,
        i18n: {
            failed: 'Upload failed: ',
            network: 'Upload failed: network error.',
            tooLarge: '{name} is {size} — larger than the {max} allowed here.',
            type: '{name}: this field takes {types}.',
            images: 'images (JPEG, PNG, GIF, WebP, SVG)',
            serverLimit: 'The web server refused a request of {size} (its request body limit, e.g. nginx client_max_body_size). Ask the site administrator to raise it or to lower media.chunkSize.',
            cancel: 'Cancel',
            uploading: 'Uploading',
            cancelled: 'Upload cancelled'
        },
        wait: function (ms) { return new Promise(function (r) { setTimeout(r, ms); }); },
        xhr: function () { return new XMLHttpRequest(); },
        alert: function (msg) { window.alert(msg); }
    };

    // ── Pure helpers (tests/js/upload.test.mjs) ─────────────────────────────

    /** "45MB", "512 KB", "1.5G", 20000000 → bytes (binary units, like ByteSize::parse); null = none. */
    function parseSize(value) {
        if (typeof value === 'number') return value > 0 ? Math.floor(value) : null;
        if (typeof value !== 'string') return null;
        var m = /^\s*(\d+(?:[.,]\d+)?)\s*([kmg]?)(?:i?b)?\s*$/i.exec(value);
        if (!m) return null;
        var unit = { '': 1, k: 1024, m: 1048576, g: 1073741824 }[m[2].toLowerCase()];
        var n = Math.round(parseFloat(m[1].replace(',', '.')) * unit);
        return n > 0 ? n : null;
    }

    /** 1234.5 → "1,234.5" / "1 234,5" (like LocalFormat::number()). */
    function formatNumber(n) {
        var parts = String(n).split('.');
        parts[0] = parts[0].replace(/\B(?=(\d{3})+$)/g, cfg.number.thousands);
        return parts.join(cfg.number.decimal);
    }

    /** 47185920 → "45 MB", in the admin's language, non-breaking (like LocalFormat::size()). */
    function formatSize(bytes) {
        var units = [['GB', 1073741824], ['MB', 1048576]];
        for (var i = 0; i < units.length; i++) {
            if (bytes >= units[i][1]) {
                var n = bytes / units[i][1];
                return formatNumber(Math.round(n * 10) / 10) + '\u00a0' + units[i][0];
            }
        }
        return formatNumber(Math.max(1, Math.round(bytes / 1024))) + '\u00a0kB';
    }

    function extOf(name) {
        var m = /\.([a-z0-9]+)$/i.exec(name || '');
        var ext = m ? m[1].toLowerCase() : '';
        return ext === 'jpeg' ? 'jpg' : ext;
    }

    function fill(text, params) {
        return String(text).replace(/\{(\w+)\}/g, function (all, k) { return params[k] !== undefined ? params[k] : all; });
    }

    /**
     * Why $file may not go into a field with $rule ({kind, max, accept}),
     * as a message — or null when it may. Mirrors MediaService::checkUpload()
     * as far as the browser can tell (images by extension / type).
     */
    function check(file, rule, i18n) {
        i18n = i18n || cfg.i18n;
        rule = rule || {};
        var ext     = extOf(file.name);
        var isImage = IMAGE_EXT.indexOf(ext) !== -1 || /^image\//.test(file.type || '');
        if (rule.kind === 'image' && !isImage) {
            return fill(i18n.type, { name: file.name, types: i18n.images });
        }
        if (rule.accept && rule.accept.length && rule.accept.indexOf(ext) === -1) {
            return fill(i18n.type, { name: file.name, types: '.' + rule.accept.join(', .') });
        }
        var max = rule.max || (isImage ? cfg.maxImage : cfg.maxFile);
        if (file.size > max) {
            return fill(i18n.tooLarge, { name: file.name, size: formatSize(file.size), max: formatSize(max) });
        }
        return null;
    }

    /** Byte offsets of the chunks of a file of $size: [[start, end), …]. */
    function plan(size, chunk) {
        var out = [];
        for (var start = 0; start < size; start += chunk) out.push([start, Math.min(size, start + chunk)]);
        return out;
    }

    // ── Target of an <input type=file> ───────────────────────────────────────

    function ruleOf(up) {
        if (!up) return null;
        return { kind: up.kind || 'file', max: up.own ? up.max : null, accept: up.accept || null, label: up.maxLabel };
    }

    /**
     * {field, rule} for a file input: its own data-upload-field (server-rendered
     * fields), else the list it sits in (data-upload-field of the list + the
     * sub-field of its row widget, or the list's first image / file sub-field
     * for the multi-upload inputs). null = no field (site-wide defaults).
     */
    function targetOf(el, kind) {
        if (!el || !el.closest) return null;
        var d = el.dataset || {};
        if (d.uploadField) {
            return {
                field: d.uploadField,
                rule: { kind: d.uploadKind || 'file', max: d.uploadOwn ? parseInt(d.uploadMax, 10) : null,
                        accept: d.uploadAccept ? d.uploadAccept.split(',') : null }
            };
        }
        var list = el.closest('.list-field');
        if (!list || !list.dataset.uploadField) return null;
        var subs = [];
        try { subs = JSON.parse(list.dataset.itemFields || '[]'); } catch (e) { subs = []; }
        var widget = el.closest('.img-thumb-upload, .file-upload-widget');
        var subEl  = widget && widget.querySelector('[data-subfield]');
        var sf = null;
        subs.forEach(function (s) {
            if (sf) return;
            if (subEl ? s.name === subEl.dataset.subfield : (s.type === (kind || 'image'))) sf = s;
        });
        if (!sf) return null;
        return { field: list.dataset.uploadField + '.' + sf.name, rule: ruleOf(sf.upload) };
    }

    // ── Tray ─────────────────────────────────────────────────────────────────

    var trayEl = null;
    var jobs = [];
    function tray() {
        if (trayEl && document.body.contains(trayEl)) return trayEl;
        trayEl = document.createElement('div');
        trayEl.className = 'upload-tray';
        trayEl.setAttribute('role', 'status');
        trayEl.setAttribute('aria-live', 'polite');
        document.body.appendChild(trayEl);
        return trayEl;
    }

    function trayItem(file, onCancel) {
        if (typeof document === 'undefined' || !document.body) {
            return { progress: function () {}, done: function () {} };
        }
        var row = document.createElement('div');
        row.className = 'upload-item';
        var name = document.createElement('span');
        name.className = 'upload-item-name';
        name.textContent = file.name + ' · ' + formatSize(file.size);
        var bar = document.createElement('progress');
        bar.max = 100;
        bar.value = 0;
        bar.setAttribute('aria-label', cfg.i18n.uploading + ' ' + file.name);
        var pct = document.createElement('span');
        pct.className = 'upload-item-pct';
        pct.textContent = '0 %';
        var btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'btn btn-sm upload-item-cancel';
        btn.textContent = cfg.i18n.cancel;
        btn.addEventListener('click', function () { btn.disabled = true; onCancel(); });
        row.appendChild(name);
        row.appendChild(bar);
        row.appendChild(pct);
        row.appendChild(btn);
        tray().appendChild(row);
        return {
            progress: function (frac) {
                var p = Math.max(0, Math.min(100, Math.floor(frac * 100)));
                bar.value = p;
                pct.textContent = p + ' %';
            },
            done: function () {
                row.remove();
                if (trayEl && !trayEl.children.length) trayEl.remove();
            }
        };
    }

    // ── Requests ─────────────────────────────────────────────────────────────

    function form(opts) {
        var fd = new FormData();
        var fields = opts.fields || {};
        Object.keys(fields).forEach(function (k) { fd.append(k, fields[k]); });
        if (opts.field) fd.append('field', opts.field);
        var csrf = opts.csrf || cfg.csrf;
        if (csrf) {
            fd.append(csrf.nameKey, csrf.name);
            fd.append(csrf.valueKey, csrf.value);
        }
        return fd;
    }

    /** One POST: resolves {status, json} (status 0 = network error, aborted = true when cancelled). */
    function post(url, body, onProgress, job) {
        return new Promise(function (resolve) {
            var xhr = cfg.xhr();
            job.xhr = xhr;
            xhr.open('POST', url);
            xhr.withCredentials = true;
            if (onProgress && xhr.upload) {
                xhr.upload.addEventListener('progress', function (ev) {
                    if (ev.lengthComputable) onProgress(ev.loaded / ev.total);
                });
            }
            xhr.addEventListener('load', function () {
                var json = null;
                try { json = JSON.parse(xhr.responseText); } catch (e) { json = null; }
                resolve({ status: xhr.status, json: json });
            });
            xhr.addEventListener('error', function () { resolve({ status: 0, json: null }); });
            xhr.addEventListener('abort', function () { resolve({ status: 0, json: null, aborted: true }); });
            xhr.send(body);
        });
    }

    function failure(res, bytes) {
        if (res.json && res.json.error) return cfg.i18n.failed + res.json.error;
        if (res.status === 413) return fill(cfg.i18n.serverLimit, { size: formatSize(bytes) });
        if (res.status === 0) return cfg.i18n.network;
        return cfg.i18n.failed + res.status;
    }

    function result(json) {
        var out = { filename: json.filename, url: json.url, thumb: json.thumb || json.url };
        // Images (0.46): uncropped preview + size / pixel dimensions for the image field.
        ['preview', 'size', 'sizeLabel', 'width', 'height'].forEach(function (k) {
            if (json[k] !== undefined && json[k] !== null) out[k] = json[k];
        });
        return out;
    }

    async function sendWhole(file, opts, job, progress) {
        var fd = form(opts);
        fd.append('file', file);
        var res = await post(opts.url, fd, progress, job);
        if (res.aborted) return null;
        if (res.status >= 200 && res.status < 300 && res.json && res.json.filename) return result(res.json);
        throw new Error(failure(res, file.size));
    }

    async function sendChunked(file, opts, job, progress) {
        var chunk = opts.chunkSize || cfg.chunkSize;
        var upload = '', offset = 0, tries = 0;
        while (true) {
            if (job.cancelled) break;
            var end = Math.min(file.size, offset + chunk);
            var fd = form(opts);
            fd.append('upload', upload);
            fd.append('offset', String(offset));
            fd.append('total', String(file.size));
            fd.append('name', file.name);
            fd.append('chunk', file.slice(offset, end), 'chunk');
            var base = offset;
            var res = await post(opts.url, fd, function (f) { progress((base + f * (end - base)) / file.size); }, job);
            job.upload = upload || (res.json && res.json.upload) || '';
            if (res.aborted || job.cancelled) break;
            var json = res.json || {};
            if (res.status === 200 && json.filename) return result(json);
            if ((res.status === 200 || res.status === 409) && typeof json.received === 'number') {
                upload = json.upload || upload;
                offset = json.received;
                tries = 0;
                progress(offset / file.size);
                continue;
            }
            if ((res.status === 0 || (res.status >= 500 && res.status !== 507)) && tries < RETRIES) {
                tries++;
                await cfg.wait(1000 * Math.pow(3, tries - 1));
                continue; // a 409 on the retry tells where the server is
            }
            throw new Error(failure(res, end - offset));
        }
        // Cancelled: drop what the server has so far.
        if (job.upload) {
            var fd2 = form(opts);
            fd2.append('cancel', '1');
            fd2.append('upload', job.upload);
            post(opts.url, fd2, null, {});
        }
        return null;
    }

    /**
     * Upload $file. Resolves {filename, url, thumb}, or null when refused /
     * failed (the message was shown) or cancelled.
     */
    async function send(file, opts) {
        opts = opts || {};
        var problem = check(file, opts.rule);
        if (problem) { cfg.alert(problem); return null; }

        var job = { cancelled: false, xhr: null, upload: '' };
        job.cancel = function () {
            job.cancelled = true;
            if (job.xhr) job.xhr.abort();
        };
        jobs.push(job);
        var ui = trayItem(file, job.cancel);
        var progress = function (f) {
            ui.progress(f);
            if (opts.onProgress) opts.onProgress(f);
        };
        try {
            var chunked = file.size > (opts.chunkSize || cfg.chunkSize);
            return await (chunked ? sendChunked : sendWhole)(file, opts, job, progress);
        } catch (e) {
            cfg.alert(e.message);
            return null;
        } finally {
            ui.done();
            jobs.splice(jobs.indexOf(job), 1);
        }
    }

    /** Cancel every running upload (also what leaving the page would do). */
    function abortAll() {
        jobs.slice().forEach(function (j) { j.cancel(); });
    }

    function configure(options) {
        Object.keys(options || {}).forEach(function (k) {
            if (k === 'i18n') Object.assign(cfg.i18n, options.i18n || {});
            else if (options[k] !== undefined && options[k] !== null) cfg[k] = options[k];
        });
    }

    // Leaving the page would drop a running upload: ask first.
    if (window.addEventListener) {
        window.addEventListener('beforeunload', function (e) {
            if (jobs.length) { e.preventDefault(); e.returnValue = ''; }
        });
    }

    window.Station0Upload = {
        configure: configure,
        send: send,
        targetOf: targetOf,
        formatSize: formatSize,
        _abortAll: abortAll,
        _pure: { parseSize: parseSize, formatSize: formatSize, check: check, plan: plan, extOf: extOf, cfg: cfg }
    };
})(window);
