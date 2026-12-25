/*
 * Station0 admin — clean paste into the Markdown editors.
 *
 * Takes over a paste that carries HTML (Word, Google Docs, web pages, mail):
 * `data:` / `blob:` images are uploaded through the page's (or collection
 * item's) upload endpoint first and replaced by the stored filename, then
 * `POST {adminPath}/paste` (Station0\Support\PasteMarkdown) turns the HTML
 * into clean Markdown. ToastUI's Markdown mode gets the Markdown, its
 * WYSIWYG mode the same Markdown rendered back to plain HTML (a paste event of
 * our own that carries the content itself, so ToastUI's own paste handling places
 * it: pasteEvent()), a textarea the Markdown at the caret. A paste is never lost
 * silently: what the editor did not take goes in as plain text, with a notice.
 *
 * Left alone: plain-text paste (no HTML — also Cmd/Ctrl+Shift+V), a copy
 * from a ToastUI editor (ProseMirror's `data-pm-slice`) into a WYSIWYG mode
 * with the same formatting, and a copied image file (ToastUI's
 * addImageBlobHook uploads it).
 *
 * The page's own pictures: every copy made here is marked with the folder its
 * bare file names belong to (OWNER). Pasted into a text of the same page (item),
 * its pictures stay, references as typed, wherever stored pictures show — also
 * with images: false. From anywhere else a bare name never comes along: it would
 * name a file that is not there. Another page of this site gives its picture's
 * address where the target takes images, everything else is left out and counted.
 *
 * Station0Paste.editor(toastEditor, rootEl, opts) / .textarea(el, opts)
 * opts: { adminPath, csrf: {nameKey, name, valueKey, value},
 *         upload: {url, fields} | null (null = not saved yet),
 *         format: 'full' | 'basic' | 'inline', images: false, tools: [...] — a
 *                 target that takes no images or less than a text block; the
 *                 server drops what it does not allow, images are not
 *                 uploaded (counted as `skipped`), and a copy from another
 *                 ToastUI editor is cleaned too. Unset = a text block,
 *         import: true — offer "Import N images" for remote images (POST
 *                 {adminPath}/paste/import, config admin.pasteImport); needs upload,
 *         split: {targets: [...], apply(blockEl, segments, target)} — a text block
 *                 of the page builder with "paste as blocks" targets (pasteTargets):
 *                 a paste into an empty block offers "Split into blocks"; the
 *                 images are stored (data: uploaded, remote imported when import
 *                 is on) before apply() builds the blocks (paste-blocks.js),
 *         mediaBase: '/media/<owner>' of the bare names in this text ('' = not
 *                 saved yet: no picture counts as its own),
 *         i18n: {stored, failed, unsaved, remote, dropped, skipped, error, plain,
 *                nothing, import, imported, importFailed, split, splitDone} with {n} }
 */
(function () {
    'use strict';

    const PENDING = 's0-pending:';
    const MIME_EXT = { 'image/png': 'png', 'image/jpeg': 'jpg', 'image/gif': 'gif', 'image/webp': 'webp', 'image/svg+xml': 'svg' };

    /**
     * How one paste is taken over: null = left to the browser / ToastUI, else
     *   {html}         through the server (convert()),
     *   {slice}        a ToastUI copy as HTML for the WYSIWYG mode,
     *   {text}         Markdown source, as it is,
     * with `owned` ({token: {alt, ref}}, put back after the server) and `counts`.
     */
    function takeOver(e, opts, wysiwyg) {
        const dt = e.clipboardData;
        if (!dt || e.s0Paste) return null;
        const html = dt.getData('text/html');
        const from = dt.getData(OWNER);
        if (!html) return from ? sourceText(dt.getData('text/plain'), from, opts, wysiwyg) : null;
        const doc = parse(html);
        const hasImage = Array.from(dt.files || []).some(f => f.type.startsWith('image/'));
        if (hasImage && doc.body.textContent.trim() === '' && !from) return null;

        const slice = /data-pm-slice/.test(html);
        // ToastUI takes its own copies best — unless this field allows less formatting
        // than the editor it came from may have had. Without images a copy from
        // another program that uses ProseMirror is cleaned like any other.
        if (slice && wysiwyg && !limited(opts) && (!noImages(opts) || (from && from.startsWith(location.origin + '/')))) {
            const counts = {};
            const changed = ownImages(doc, from, opts, counts, null);
            return changed ? { slice: doc.body.innerHTML, counts } : null;
        }
        const counts = {}, owned = {};
        const changed = ownImages(doc, from, opts, counts, owned);
        return { html: changed ? '<!DOCTYPE html>' + doc.documentElement.outerHTML : html, counts, owned };
    }

    /** The target allows less than a text block: the server restricts the result. */
    function restricted(opts) {
        return opts.images === false || !!opts.tools;
    }

    /** The target allows less formatting (images aside). */
    function limited(opts) {
        return !!opts.tools || (opts.format || 'full') !== 'full';
    }

    /** The target takes no images. */
    function noImages(opts) {
        return opts.images === false;
    }

    // ── The page's own pictures ────────────────────────────────────────────

    const OWNER = 'application/x-station0-owner';   // clipboard: origin + mediaBase of the text it came from
    const REF = 'data-md-ref', SRC = 'data-md-src'; // markdown-field.js: the reference as typed / of a drawn <img>
    // Markdown source: code and escaped characters (left alone), or a picture ![alt](destination "title").
    const PICTURE = /(`+)(?!`)[\s\S]*?[^`]\1(?!`)|\\[\s\S]|!\[((?:[^\[\]\\]|\\[\s\S]|\[(?:[^\[\]\\]|\\[\s\S])*\])*)\]\((\s*(?:<[^<>\n]*>|(?:[^\s<>()\\]|\\.|\([^\s()]*\))+)(?:\s+(?:"(?:[^"\\]|\\[\s\S])*"|'(?:[^'\\]|\\[\s\S])*'))?\s*)\)/g;

    function ownerOf(opts) {
        return opts.mediaBase ? location.origin + opts.mediaBase : '';
    }

    /** Stored pictures show in this target, whether or not it takes new ones (MarkdownFormat::allowed()). */
    function showsImages(opts) {
        return (opts.format || 'full') === 'full' && (!opts.tools || [].concat(opts.tools).join(' ').split(/[\s,]+/).includes('image'));
    }

    /** A file name of the page, as MediaService::resolveRef() (no scheme, no leading slash). */
    function isBare(ref) {
        return ref !== '' && !/^([/#]|[a-z][a-z0-9+.-]+:)/i.test(ref) && !ref.includes('://');
    }

    /** Is this reference, copied `from` there, a file of the target's own folder? */
    function isOwn(ref, from, opts) {
        const base = opts.mediaBase;
        if (!base || from !== ownerOf(opts)) return false;
        return isBare(ref) || (ref.startsWith(base + '/') && !ref.slice(base.length + 1).includes('/'));
    }

    /** Another page's file by its address ('' = not of this site, or not known). */
    function addressOf(ref, from) {
        if (!from || !from.startsWith(location.origin + '/media/') || /[\s?#"'<>()\\]/.test(from)) return '';
        return from.slice(location.origin.length) + '/' + ref.replace(/ /g, '%20').replace(/\(/g, '%28').replace(/\)/g, '%29');
    }

    /** `lake.jpg "Title"` → [destination, ' "Title"']. */
    function splitRef(raw) {
        const m = /^\s*(?:<([^<>\n]*)>|(\S+))([\s\S]*)$/.exec(raw) || [];
        return [m[1] != null ? m[1] : (m[2] || '').replace(/\\([!-/:-@[-`{-~])/g, '$1'), (m[3] || '').trimEnd()];
    }

    function count(counts, key) { counts[key] = (counts[key] || 0) + 1; }

    /**
     * The <img>s of a clipboard document: own ones stay, bare names from elsewhere
     * become an address or go. `owned` collects what stays as tokens, so that the
     * server neither drops nor rewrites it. Without it (no server) foreign pictures
     * go here where images are off. Returns whether anything was changed.
     */
    function ownImages(doc, from, opts, counts, owned) {
        let changed = false;
        const id = 'S0PIC' + Math.random().toString(36).slice(2).replace(/[^a-z]/g, '') + 'N';
        doc.querySelectorAll('img').forEach((img, n) => {
            const ref = (img.getAttribute(SRC) || img.getAttribute('src') || '').trim().replace(/&amp;/g, '&');
            const raw = img.getAttribute(REF) || ref;
            const own = isOwn(ref, from, opts) && showsImages(opts);
            const address = own || noImages(opts) || !isBare(ref) ? '' : addressOf(ref, from);
            if (own && !owned) return;
            if (owned && (own || address)) {
                owned[id + n + 'E'] = { alt: img.getAttribute('alt') || '', ref: own ? raw : address + splitRef(raw)[1] };
                img.replaceWith(doc.createTextNode(id + n + 'E'));
            } else if (address) {
                img.setAttribute('src', address);
                img.removeAttribute(SRC);
                img.setAttribute(REF, address + splitRef(raw)[1]);
            } else if (noImages(opts) ? !owned || isBare(ref) : isBare(ref)) {
                const link = img.closest('a');
                img.remove();
                if (link && link.textContent.trim() === '' && !link.querySelector('img')) link.remove();
                count(counts, noImages(opts) ? 'skipped' : 'dropped');
            } else return;
            changed = true;
        });
        return changed;
    }

    /** A copy of Markdown source (Markdown mode, a textarea), marked with its owner. */
    function sourceText(text, from, opts, wysiwyg) {
        const counts = {};
        const own = raw => isOwn(splitRef(raw)[0], from, opts);
        if (wysiwyg) {
            // ToastUI shows source as text; only the page's own pictures are taken out of it.
            let found = false;
            const html = replacePictures(text, (whole, alt, raw) => {
                if (!own(raw) || !showsImages(opts)) return null;
                found = true;
                return imgHtml(alt.replace(/\\([!-/:-@[-`{-~])/g, '$1'), raw.trim());
            }, escapeHtml);
            const lines = html.split(/\r\n?|\n/);
            return found ? { slice: '<p data-pm-slice="1 1 []">' + lines.join('</p><p>') + '</p>', counts } : null;
        }
        if (from === ownerOf(opts)) return null;
        const out = replacePictures(text, (whole, alt, raw) => {
            const [ref, title] = splitRef(raw);
            if (!isBare(ref)) return null;
            const address = noImages(opts) ? '' : addressOf(ref, from);
            if (!address) count(counts, noImages(opts) ? 'skipped' : 'dropped');
            return address ? '![' + alt + '](' + address + title + ')' : '';
        });
        return out === text ? null : { text: out, counts };
    }

    /** `swap(whole, alt, ref)` for each picture of Markdown source (null = as it is); `rest` for all other text. */
    function replacePictures(text, swap, rest) {
        rest = rest || (s => s);
        let out = '', at = 0;
        for (const m of text.matchAll(PICTURE)) {
            const by = m[3] === undefined ? null : swap(m[0], m[2], m[3]);
            if (by === null) continue;
            out += rest(text.slice(at, m.index)) + by;
            at = m.index + m[0].length;
        }
        return out + rest(text.slice(at));
    }

    function escapeHtml(s) {
        return s.replace(/[&<>"]/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' })[c]);
    }

    function imgHtml(alt, raw) {
        return '<img src="' + escapeHtml(splitRef(raw)[0]) + '" alt="' + escapeHtml(alt) + '" ' + REF + '="' + escapeHtml(raw) + '">';
    }

    /** The server's answer with the own pictures back in place of their tokens. */
    function putBack(out, owned) {
        const swap = (s, by) => Object.keys(owned || {}).reduce((t, token) => t.split(token).join(by(owned[token])), s);
        const picture = p => '![' + p.alt.replace(/[\\[\]]/g, '\\$&').replace(/\s+/g, ' ') + '](' + p.ref + ')';
        const inMarkdown = md => (md || '').split('\n').map(line => swap(line,
            p => (/^\s*\|/.test(line) ? picture(p).replace(/(^|[^\\])\|/g, '$1\\|') : picture(p)))).join('\n');   // a table row
        out.markdown = inMarkdown(out.markdown);
        out.html = out.html == null ? out.html : swap(out.html, p => imgHtml(p.alt, p.ref));
        (out.segments || []).forEach(s => { if (s.kind === 'text') s.markdown = inMarkdown(s.markdown); });
        return out;
    }

    /** Copy and cut in `root` say whose file names they carry (after the editor filled the clipboard). */
    function markCopies(root, opts) {
        ['copy', 'cut'].forEach(type => root.addEventListener(type, e => {
            if (e.defaultPrevented && e.clipboardData && ownerOf(opts)) e.clipboardData.setData(OWNER, ownerOf(opts));
        }));
    }

    function parse(html) {
        return new DOMParser().parseFromString(html, 'text/html');
    }

    function uploader(opts) {
        if (!opts.upload) return null;
        return async function (file) {
            const fd = new FormData();
            fd.append('file', file);
            Object.entries(opts.upload.fields || {}).forEach(([k, v]) => fd.append(k, v));
            fd.append(opts.csrf.nameKey, opts.csrf.name);
            fd.append(opts.csrf.valueKey, opts.csrf.value);
            try {
                const res  = await fetch(opts.upload.url, { method: 'POST', body: fd, credentials: 'same-origin' });
                const json = await res.json();
                return res.ok && json.filename ? json : null;
            } catch (_) {
                return null;
            }
        };
    }

    /** data: / blob: images → stored page-local files (or removed). */
    async function storeImages(doc, opts, counts, pending) {
        const imgs = Array.from(doc.querySelectorAll('img'))
            .filter(img => /^(data|blob):/i.test((img.getAttribute('src') || '').trim()));
        const upload = uploader(opts);
        for (const img of imgs) {
            if (noImages(opts) && opts.split) {
                // Not for the text, maybe for an image block: uploaded only on "Split into blocks".
                pending.push(img.getAttribute('src').trim());
                img.setAttribute('src', PENDING + (pending.length - 1));
                continue;
            }
            if (noImages(opts)) { img.remove(); counts.skipped++; continue; }
            if (!upload) { img.remove(); counts.unsaved++; continue; }
            let stored = null;
            try {
                const blob = await (await fetch(img.getAttribute('src').trim())).blob();
                const ext  = MIME_EXT[blob.type];
                if (ext) stored = await upload(new File([blob], 'pasted-image.' + ext, { type: blob.type }));
            } catch (_) { /* foreign blob: URL, broken data: URI */ }
            if (stored) { img.setAttribute('src', stored.filename); counts.stored++; }
            else { img.remove(); counts.failed++; }
        }
        return imgs.length > 0;
    }

    async function convert(taken, opts) {
        let html = taken.html;
        const counts  = Object.assign({ stored: 0, failed: 0, unsaved: 0, skipped: 0, dropped: 0 }, taken.counts);
        const pending = [];
        const doc = parse(html);
        if (await storeImages(doc, opts, counts, pending)) html = '<!DOCTYPE html>' + doc.documentElement.outerHTML;

        const fd = new FormData();
        fd.append('html', html);
        if (restricted(opts)) {
            fd.append('format', opts.format || 'full');
            fd.append('images', noImages(opts) ? '0' : '1');
            if (opts.tools) fd.append('tools', [].concat(opts.tools).join(' '));
        }
        if (opts.split) fd.append('segments', '1');
        fd.append(opts.csrf.nameKey, opts.csrf.name);
        fd.append(opts.csrf.valueKey, opts.csrf.value);
        const res = await fetch(opts.adminPath + '/paste', { method: 'POST', body: fd, credentials: 'same-origin' });
        if (!res.ok) throw new Error('paste ' + res.status);
        const out = putBack(await res.json(), taken.owned);
        out.counts = Object.assign(counts, {
            remote: out.remoteImages || 0,
            dropped: counts.dropped + (out.droppedImages || 0),
            skipped: counts.skipped + (out.skippedImages || 0)
        });
        out.pending = pending;
        return out;
    }

    /** http(s) image targets of Markdown, in order, once each. */
    function remoteUrls(md) {
        const out = [];
        const re = /!\[(?:[^\]\\]|\\.)*\]\((https?:\/\/[^()\s]+)\)/gi;
        let m;
        while ((m = re.exec(md || '')) !== null) if (!out.includes(m[1])) out.push(m[1]);
        return out;
    }

    /** Markdown with image targets swapped: {url: filename}. */
    function replaceUrls(md, map) {
        Object.entries(map).forEach(([url, name]) => { md = md.split('](' + url + ')').join('](' + name + ')'); });
        return md;
    }

    function post(url, fields, opts) {
        const fd = new FormData();
        Object.entries(fields).forEach(([k, v]) => {
            if (Array.isArray(v)) v.forEach(x => fd.append(k + '[]', x)); else if (v != null) fd.append(k, v);
        });
        fd.append(opts.csrf.nameKey, opts.csrf.name);
        fd.append(opts.csrf.valueKey, opts.csrf.value);
        return fetch(url, { method: 'POST', body: fd, credentials: 'same-origin' })
            .then(res => res.json().then(json => res.ok ? json : Promise.reject(json)));
    }

    /**
     * Remote images → stored next to the page: {url: {filename, src, thumb}}
     * for the ones that worked. `field` = the schema field they go into
     * (UploadRules), none = the site's image limits.
     */
    async function importImages(urls, opts, field) {
        if (!urls.length || !opts.import || !opts.upload) return {};
        const done = {};
        try {
            const json = await post(opts.adminPath + '/paste/import',
                Object.assign({}, opts.upload.fields || {}, { urls, field: field || null }), opts);
            (json.images || []).forEach(r => { if (r.filename) done[r.url] = r; });
        } catch (_) { /* refused as a whole: none imported */ }
        return done;
    }
    function messages(counts, i18n) {
        return ['stored', 'failed', 'unsaved', 'dropped', 'remote', 'skipped']
            .filter(k => counts[k] > 0 && i18n[k])
            .map(k => i18n[k].replace('{n}', counts[k]));
    }

    /** actions: [{label, run(button, box)}] — buttons under the text; the notice then stays until closed. */
    function notify(anchor, list, actions) {
        const prev = anchor.nextElementSibling;
        if (prev && prev.classList.contains('paste-notice')) prev.remove();
        actions = actions || [];
        if (!list.length && !actions.length) return;
        const box = document.createElement('div');
        box.className = 'notice paste-notice';
        box.setAttribute('role', 'status');
        list.forEach(text => { const p = document.createElement('p'); p.textContent = text; box.appendChild(p); });
        if (actions.length) {
            const row = document.createElement('p');
            row.className = 'paste-notice-actions';
            actions.forEach(a => {
                const b = document.createElement('button');
                b.type = 'button';
                b.className = 'btn btn-sm';
                b.textContent = a.label;
                b.addEventListener('click', async () => {
                    box.querySelectorAll('.paste-notice-actions button').forEach(x => { x.disabled = true; });
                    anchor.classList.add('is-pasting');
                    try { await a.run(b, box); } finally { anchor.classList.remove('is-pasting'); }
                });
                row.appendChild(b);
            });
            box.appendChild(row);
        }
        const close = document.createElement('button');
        close.type = 'button';
        close.className = 'paste-notice-close';
        close.setAttribute('aria-label', '×');
        close.textContent = '×';
        close.addEventListener('click', () => box.remove());
        box.appendChild(close);
        anchor.insertAdjacentElement('afterend', box);
        if (!actions.length) setTimeout(() => box.remove(), 15000);
    }

    /** Replace a notice's text (after an action ran). */
    function report(box, list) {
        box.querySelectorAll('p').forEach(p => p.remove());
        list.forEach(text => { const p = document.createElement('p'); p.textContent = text; box.prepend(p); });
        setTimeout(() => box.remove(), 15000);
    }

    function say(i18n, key, n) {
        return (i18n[key] || key).replace('{n}', n);
    }

    /**
     * The actions a paste's notice offers. `ctx`: {getMarkdown, setMarkdown,
     * wasEmpty, blockEl} of the field it went into.
     */
    function actionsFor(out, opts, ctx) {
        const i18n = opts.i18n || {};
        const list = [];
        const segs = out.segments || [];
        const target = opts.split && (opts.split.targets || [])[0];
        if (target && ctx.wasEmpty && ctx.blockEl && segs.some(s => s.kind === 'images')) {
            const n = segs.reduce((sum, s) => sum + (s.kind === 'images' ? s.items.length : 0), 0);
            list.push({ label: say(i18n, 'split', n), run: async (btn, box) => {
                const failed = await storeSegmentImages(segs, out.pending || [], opts, target);
                opts.split.apply(ctx.blockEl, segs, target);
                report(box, [say(i18n, 'splitDone', segs.length)].concat(failed ? [say(i18n, 'importFailed', failed)] : []));
            } });
        }
        const urls = remoteUrls(out.markdown);
        if (urls.length && opts.import && opts.upload && !noImages(opts)) {
            list.push({ label: say(i18n, 'import', urls.length), run: async (btn, box) => {
                const done = await importImages(urls, opts, null);
                const map = {};
                Object.entries(done).forEach(([url, r]) => { map[url] = r.filename; });
                if (Object.keys(map).length) ctx.setMarkdown(replaceUrls(ctx.getMarkdown(), map));
                const ok = Object.keys(map).length;
                report(box, [ok ? say(i18n, 'imported', ok) : null, ok < urls.length ? say(i18n, 'importFailed', urls.length - ok) : null].filter(Boolean));
            } });
        }
        return list;
    }

    /**
     * The images of "split into blocks" stored before the blocks are built:
     * pending data: / blob: images uploaded, remote ones imported (when import
     * is on), bare file names (uploaded during the paste) kept. Each item gets
     * `file` (what the field stores) and `preview`. Returns how many failed
     * (those keep their remote URL, or are left out when they had none).
     */
    async function storeSegmentImages(segs, pending, opts, target) {
        const upload = uploader(opts);
        const field  = 'block.' + target.type + (target.list ? '.' + target.list : '') + '.' + target.src;
        const remote = [];
        segs.forEach(s => (s.items || []).forEach(it => { if (/^https?:\/\//i.test(it.src)) remote.push(it.src); }));
        const imported = await importImages(Array.from(new Set(remote)), opts, field);
        let failed = 0;
        for (const s of segs) {
            if (s.kind !== 'images') continue;
            const kept = [];
            for (const it of s.items) {
                if (it.src.startsWith(PENDING)) {
                    let stored = null;
                    const src = pending[Number(it.src.slice(PENDING.length))];
                    if (upload && src) {
                        try {
                            const blob = await (await fetch(src)).blob();
                            const ext  = MIME_EXT[blob.type];
                            if (ext) stored = await upload(new File([blob], 'pasted-image.' + ext, { type: blob.type }));
                        } catch (_) { /* gone */ }
                    }
                    if (!stored) { failed++; continue; }
                    kept.push(Object.assign(it, { file: stored.filename, preview: stored.thumb || stored.url }));
                } else if (imported[it.src]) {
                    const r = imported[it.src];
                    kept.push(Object.assign(it, { file: r.filename, preview: r.thumb || r.src }));
                } else {
                    if (/^https?:\/\//i.test(it.src) && opts.import && opts.upload) failed++;
                    kept.push(Object.assign(it, { file: it.src, preview: null }));
                }
            }
            s.items = kept;
        }
        return failed;
    }

    /**
     * Blank lines around block Markdown inserted into Markdown source, so it
     * neither joins the paragraph (or table) at the caret nor the text after it.
     */
    function separated(md, before, prevLine, after) {
        if (!md.includes('\n') && !/^(#{1,6} |> |- |\d+\. |---$)/.test(md)) return md;
        const pre = before.trim() !== '' ? '\n\n' : (prevLine.trim() !== '' ? '\n' : '');
        return pre + md + (after.trim() !== '' ? '\n\n' : '');
    }

    /** The text of clipboard HTML, for a clipboard without a plain-text version. */
    function plainOf(html) {
        const doc = parse(html);
        doc.querySelectorAll('script, style').forEach(el => el.remove());
        return doc.body.textContent.trim();
    }

    /**
     * One paste: take it over, convert, hand the result to insert(out, plain).
     * That answers what was lost: undefined = nothing, 'plain' = the formatting
     * (the plain text went in), 'nothing' = all of it.
     */
    function handle(e, anchor, opts, insert, ctx) {
        const taken = takeOver(e, opts, !!ctx.isWysiwyg && ctx.isWysiwyg());
        if (taken === null) return;
        e.preventDefault();
        e.stopPropagation();
        const i18n  = opts.i18n || {};
        const plain = e.clipboardData.getData('text/plain') || plainOf(e.clipboardData.getData('text/html'));
        if (taken.html === undefined) {
            const lost = insert(taken, plain);
            notify(anchor, lost ? [say(i18n, lost)] : messages(taken.counts, i18n));
            return;
        }
        ctx = Object.assign({}, ctx, { wasEmpty: ctx.getMarkdown().trim() === '' });
        anchor.classList.add('is-pasting');
        convert(taken, opts)
            .then(out => {
                const list = messages(out.counts, i18n);
                let lost;
                if (out.markdown) lost = insert(out, plain);
                else if (plain.trim() && !list.length) lost = insert({ markdown: plain, html: null }, plain) || 'plain';
                // Plain text holds no pictures to import; splitting still brings everything.
                notify(anchor, lost ? [say(i18n, lost)] : list, actionsFor(lost ? Object.assign({}, out, { markdown: '' }) : out, opts, ctx));
            })
            .catch(() => {
                const lost = plain ? insert({ markdown: plain, html: null }, plain) : 'nothing';
                notify(anchor, [say(i18n, lost === 'nothing' ? lost : 'error')]);
            })
            .finally(() => anchor.classList.remove('is-pasting'));
    }

    /**
     * A paste event that carries its content itself. Not a ClipboardEvent: Firefox
     * hands on none of the data given to its constructor (`clipboardData` is there,
     * its `types` are empty), so the editor would see an empty clipboard.
     */
    function pasteEvent(html, text) {
        const data = { 'text/html': html, 'text/plain': text };
        const ev = new Event('paste', { bubbles: true, cancelable: true });
        Object.defineProperty(ev, 'clipboardData', {
            value: { types: Object.keys(data), items: [], files: [], getData: type => data[type] || '' }
        });
        ev.s0Paste = true;
        return ev;
    }

    function editor(ed, root, opts) {
        markCopies(root, opts);
        const view = () => ed.wwEditor.view;
        /** `change` ran in the WYSIWYG mode: did it put anything into the text? */
        const arrived = change => {
            const before = view().state.doc;
            try { change(); } catch (_) { /* judged by the text */ }
            return view().state.doc !== before;
        };
        /** As a paste of its own, so ToastUI places it; else the plain text. → what was lost, see handle(). */
        const pasteHtml = (html, text, plain) => {
            if (arrived(() => { view().dom.focus(); view().dom.dispatchEvent(pasteEvent(html, text)); })) return undefined;
            return plain && arrived(() => ed.insertText(plain)) ? 'plain' : 'nothing';
        };
        root.addEventListener('paste', e => handle(e, root, opts, (out, plain) => {
            if (out.text !== undefined) { ed.insertText(out.text); return undefined; }
            if (out.slice !== undefined) return pasteHtml(out.slice, '', plain);
            if (ed.isMarkdownMode() || out.html === null) {
                let md = out.markdown;
                const sel = ed.isMarkdownMode() ? ed.getSelection() : null;
                if (Array.isArray(sel) && Array.isArray(sel[0])) {
                    // [[line, ch], [line, ch]], both 1-based
                    const lines = ed.getMarkdown().split('\n');
                    const [[line, ch], [endLine, endCh]] = sel;
                    md = separated(md, (lines[line - 1] || '').slice(0, ch - 1), lines[line - 2] || '',
                        (lines[endLine - 1] || '').slice(endCh - 1));
                }
                if (!ed.isMarkdownMode()) return arrived(() => ed.insertText(md)) ? undefined : 'nothing';
                ed.insertText(md);
                return undefined;
            }
            // A closed slice: whole blocks, so a pasted heading does not
            // melt into the paragraph at the caret (ProseMirror's own marker).
            const doc = parse(out.html);
            if (window.Station0Markdown) Station0Markdown.pasteLines(doc.body);
            if (doc.body.firstElementChild) doc.body.firstElementChild.setAttribute('data-pm-slice', '0 0 []');
            return pasteHtml(doc.body.innerHTML, out.markdown, plain);
        }, {
            isWysiwyg: () => ed.isWysiwygMode(),
            getMarkdown: () => ed.getMarkdown(),
            setMarkdown: md => ed.setMarkdown(md, false),
            blockEl: root.closest('.block-item')
        }), true);
    }

    function textarea(ta, opts) {
        // The browser fills the clipboard only after this event: done here, to add the mark.
        ['copy', 'cut'].forEach(type => ta.addEventListener(type, e => {
            const text = ta.value.slice(ta.selectionStart, ta.selectionEnd);
            if (!text || !e.clipboardData || !ownerOf(opts)) return;
            e.clipboardData.setData('text/plain', text);
            e.preventDefault();
            if (type === 'cut' && !document.execCommand('delete')) write('');
        }));
        markCopies(ta, opts);
        const write = text => {
            if (document.execCommand('insertText', false, text)) return;
            ta.setRangeText(text, ta.selectionStart, ta.selectionEnd, 'end');
            ta.dispatchEvent(new Event('input', { bubbles: true }));
        };
        ta.addEventListener('paste', e => handle(e, ta, opts, out => {
            ta.focus();
            if (out.text !== undefined) { write(out.text); return; }
            const v = ta.value, s = ta.selectionStart, end = ta.selectionEnd;
            const lineStart = v.lastIndexOf('\n', s - 1) + 1;
            const lineEnd   = v.indexOf('\n', end);
            const md = separated(out.markdown, v.slice(lineStart, s),
                lineStart > 0 ? v.slice(v.lastIndexOf('\n', lineStart - 2) + 1, lineStart - 1) : '',
                v.slice(end, lineEnd < 0 ? v.length : lineEnd));
            write(md);
        }, {
            getMarkdown: () => ta.value,
            setMarkdown: md => { ta.value = md; ta.dispatchEvent(new Event('input', { bubbles: true })); },
            blockEl: null
        }));
    }

    window.Station0Paste = { editor, textarea, _pure: { replacePictures, separated, messages, remoteUrls, replaceUrls } };
})();
