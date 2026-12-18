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
 *         format: 'full' | 'basic' | 'inline', images: false — a `markdown`
 *                 field that takes no images or less than a text block; the
 *                 server drops what it does not allow, images are not
 *                 uploaded (counted as `skipped`), and a copy from another
 *                 ToastUI editor is cleaned too. Unset = a text block,
 *         i18n: {stored, failed, unsaved, remote, dropped, skipped, error, busy} with {n} }
 */
(function () {
    'use strict';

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

    function restricted(opts) {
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
    async function storeImages(doc, opts, counts) {
        const imgs = Array.from(doc.querySelectorAll('img'))
            .filter(img => /^(data|blob):/i.test((img.getAttribute('src') || '').trim()));
        const upload = uploader(opts);
        for (const img of imgs) {
            if (restricted(opts)) { img.remove(); counts.skipped++; continue; }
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
        const counts = { stored: 0, failed: 0, unsaved: 0, skipped: 0 };
        const doc = parse(html);
        if (await storeImages(doc, opts, counts)) html = '<!DOCTYPE html>' + doc.documentElement.outerHTML;

        const fd = new FormData();
        fd.append('html', html);
        if (restricted(opts)) { fd.append('format', opts.format || 'full'); fd.append('images', '0'); }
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
        return out;
    }

    function messages(counts, i18n) {
        return ['stored', 'failed', 'unsaved', 'dropped', 'remote', 'skipped']
            .filter(k => counts[k] > 0 && i18n[k])
            .map(k => i18n[k].replace('{n}', counts[k]));
    }

    function notify(anchor, list) {
        const prev = anchor.nextElementSibling;
        if (prev && prev.classList.contains('paste-notice')) prev.remove();
        if (!list.length) return;
        const box = document.createElement('div');
        box.className = 'notice paste-notice';
        box.setAttribute('role', 'status');
        list.forEach(text => { const p = document.createElement('p'); p.textContent = text; box.appendChild(p); });
        const close = document.createElement('button');
        close.type = 'button';
        close.className = 'paste-notice-close';
        close.setAttribute('aria-label', '×');
        close.textContent = '×';
        close.addEventListener('click', () => box.remove());
        box.appendChild(close);
        anchor.insertAdjacentElement('afterend', box);
        setTimeout(() => box.remove(), 15000);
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
    function handle(e, anchor, opts, insert) {
        const html = clipboardHtml(e, opts);
        if (html === null) return;
        e.preventDefault();
        e.stopPropagation();
        const plain = e.clipboardData.getData('text/plain');
        anchor.classList.add('is-pasting');
        convert(html, opts)
            .then(out => {
                if (out.markdown) insert(out);
                notify(anchor, messages(out.counts, opts.i18n || {}));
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
        }));
    }

    window.Station0Paste = { editor, textarea, _pure: { separated, messages } };
})();
