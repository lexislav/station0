/*
 * Station0 admin — clean paste into the Markdown editors.
 *
 * Takes over a paste that carries HTML (Word, Google Docs, web pages, mail):
 * `data:` / `blob:` images are uploaded through the page's (or collection
 * item's) upload endpoint first and replaced by the stored filename, then
 * `POST {adminPath}/paste` (Station0\Support\PasteMarkdown) turns the HTML
 * into clean Markdown. ToastUI's Markdown mode gets the Markdown, its
 * WYSIWYG mode the same Markdown rendered back to plain HTML (a synthetic
 * paste event, so ToastUI's own paste handling places it), a textarea the
 * Markdown at the caret.
 *
 * Left alone: plain-text paste (no HTML — also Cmd/Ctrl+Shift+V), a copy
 * inside a ToastUI editor (ProseMirror's `data-pm-slice`) and a copied image
 * file (ToastUI's addImageBlobHook uploads it).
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
 *         i18n: {stored, failed, unsaved, remote, dropped, skipped, error, busy,
 *                import, imported, importFailed, split, splitDone} with {n} }
 */
(function () {
    'use strict';

    const PENDING = 's0-pending:';
    const MIME_EXT = { 'image/png': 'png', 'image/jpeg': 'jpg', 'image/gif': 'gif', 'image/webp': 'webp', 'image/svg+xml': 'svg' };

    function clipboardHtml(e, opts) {
        const dt = e.clipboardData;
        if (!dt || e.s0Paste) return null;
        const html = dt.getData('text/html');
        // A copy from a ToastUI editor is left to ToastUI — unless this field
        // allows less than the editor it came from may have had.
        if (!html || (/data-pm-slice/.test(html) && !restricted(opts))) return null;
        const hasImage = Array.from(dt.files || []).some(f => f.type.startsWith('image/'));
        if (hasImage && parse(html).body.textContent.trim() === '') return null;
        return html;
    }

    /** The target allows less than a text block: the server restricts the result. */
    function restricted(opts) {
        return opts.images === false || !!opts.tools;
    }

    /** The target takes no images. */
    function noImages(opts) {
        return opts.images === false;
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

    async function convert(html, opts) {
        const counts  = { stored: 0, failed: 0, unsaved: 0, skipped: 0 };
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
        const out = await res.json();
        out.counts = Object.assign(counts, {
            remote: out.remoteImages || 0,
            dropped: out.droppedImages || 0,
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

    /** One paste: take it over, convert, hand the result to insert(). */
    function handle(e, anchor, opts, insert, ctx) {
        const html = clipboardHtml(e, opts);
        if (html === null) return;
        e.preventDefault();
        e.stopPropagation();
        const plain = e.clipboardData.getData('text/plain');
        ctx = Object.assign({}, ctx, { wasEmpty: ctx.getMarkdown().trim() === '' });
        anchor.classList.add('is-pasting');
        convert(html, opts)
            .then(out => {
                if (out.markdown) insert(out);
                notify(anchor, messages(out.counts, opts.i18n || {}), actionsFor(out, opts, ctx));
            })
            .catch(() => {
                if (plain) insert({ markdown: plain, html: null });
                notify(anchor, [(opts.i18n || {}).error || 'Paste failed.']);
            })
            .finally(() => anchor.classList.remove('is-pasting'));
    }

    function editor(ed, root, opts) {
        root.addEventListener('paste', e => handle(e, root, opts, out => {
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
                ed.insertText(md);
                return;
            }
            const pm = root.querySelector('.toastui-editor-ww-container .ProseMirror');
            try {
                // A closed slice: whole blocks, so a pasted heading does not
                // melt into the paragraph at the caret (ProseMirror's own marker).
                const doc = parse(out.html);
                if (window.Station0Markdown) Station0Markdown.pasteLines(doc.body);
                if (doc.body.firstElementChild) doc.body.firstElementChild.setAttribute('data-pm-slice', '0 0 []');
                const dt = new DataTransfer();
                dt.setData('text/html', doc.body.innerHTML);
                dt.setData('text/plain', out.markdown);
                const ev = new ClipboardEvent('paste', { clipboardData: dt, bubbles: true, cancelable: true });
                ev.s0Paste = true;
                if (pm && ev.clipboardData) {
                    pm.focus();
                    pm.dispatchEvent(ev);
                    return;
                }
            } catch (_) { /* no DataTransfer constructor */ }
            ed.insertText(out.markdown);
        }, {
            getMarkdown: () => ed.getMarkdown(),
            setMarkdown: md => ed.setMarkdown(md, false),
            blockEl: root.closest('.block-item')
        }), true);
    }

    function textarea(ta, opts) {
        ta.addEventListener('paste', e => handle(e, ta, opts, out => {
            ta.focus();
            const v = ta.value, s = ta.selectionStart, end = ta.selectionEnd;
            const lineStart = v.lastIndexOf('\n', s - 1) + 1;
            const lineEnd   = v.indexOf('\n', end);
            const md = separated(out.markdown, v.slice(lineStart, s),
                lineStart > 0 ? v.slice(v.lastIndexOf('\n', lineStart - 2) + 1, lineStart - 1) : '',
                v.slice(end, lineEnd < 0 ? v.length : lineEnd));
            if (!document.execCommand('insertText', false, md)) {
                ta.setRangeText(md, ta.selectionStart, ta.selectionEnd, 'end');
                ta.dispatchEvent(new Event('input', { bubbles: true }));
            }
        }, {
            getMarkdown: () => ta.value,
            setMarkdown: md => { ta.value = md; ta.dispatchEvent(new Event('input', { bubbles: true })); },
            blockEl: null
        }));
    }

    window.Station0Paste = { editor, textarea, _pure: { separated, messages, remoteUrls, replaceUrls } };
})();
