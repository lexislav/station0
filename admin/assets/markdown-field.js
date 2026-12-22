/**
 * Station0 admin — the one Markdown editor (ToastUI) of the admin: text
 * blocks of the page builder and `type: markdown` fields (page fields, block
 * fields, collection item fields) are both made by Station0Markdown.create(),
 * so they share the toolbar, the heading picker, paste, uploads and the
 * dark theme.
 *
 * Station0Markdown.create(holder, opts) → ToastUI Editor in `holder`:
 *   opts.value         — initial Markdown
 *   opts.format        — full | basic | inline (Station0\Support\MarkdownFormat)
 *   opts.tools         — the toolbar buttons (list / 'bold italic link'): narrows
 *                        the format's toolbar, never widens it; unknown names
 *                        ignored, none valid = no option (0.48)
 *   opts.images        — image button + dropped / pasted image files (full only)
 *   opts.minHeight     — CSS height, default 120px
 *   opts.dark()        — true ⇒ ToastUI dark theme
 *   opts.upload(blob)  — Promise<{filename}|null>: image dropped / pasted into
 *                        the editor; the bare filename goes into the Markdown
 *   opts.paste         — options for Station0Paste.editor() (admin/assets/paste.js)
 *   opts.onChange(md)  — after every change
 *   opts.modeSwitch    — {parent, before}: move ToastUI's Markdown / WYSIWYG
 *                        switch there (text blocks: the block header)
 *   opts.insert        — {label, title, onClick(editor, button), parent,
 *                        before}: an "Insert block" button (text blocks of the
 *                        page builder, admin/assets/block-split.js) in
 *                        `parent` (before the moved mode switch, else
 *                        `before`); without a parent at the toolbar's end
 *   opts.i18n          — {style, paragraph, heading: 'Heading %d'} for the
 *                        heading picker, {breaksNote, breaksConfirm} for hard
 *                        line breaks (below)
 *
 * Stored text is safe from ToastUI's own rewriting (guard()): getMarkdown() of
 * a text nobody changed returns exactly what was loaded, in either mode. Hard
 * line breaks (`\` or two spaces at a line's end) have no node in ToastUI's
 * WYSIWYG mode, which drops them and joins the words: a text with one opens
 * in Markdown mode with a note, and switching it to WYSIWYG asks first.
 *
 * Toolbars per format (TOOLBARS): full = the heading picker (Paragraph,
 * Heading 2–4; no H1 — the page title is the H1), bold, italic, strike · hr,
 * quote · lists, indent · table, link (+ image with images) · code, code
 * block; basic = bold, italic, strike, code · quote · lists · link; inline =
 * bold, italic, strike, code · link. Without images an image file dropped or
 * pasted into the editor is ignored; clean paste gets the format and drops
 * what it does not allow. `tools` keeps only the listed buttons (empty
 * groups and their separators go); `image` still needs images. Clean paste
 * then gets format + tools and the server drops the rest the same way.
 *
 * `type: markdown` fields — markup (pages/_fields.twig, collections/_fields.twig):
 *   <div class="md-field" data-format="full|basic|inline" [data-tools="bold italic link"] [data-images]><textarea hidden …>markdown</textarea><div class="md-editor"></div></div>
 * Station0Markdown.init(root, opts) — every not yet initialized .md-field
 *   under root (document by default; skips <template> content), with
 *   opts.dark / upload / paste / i18n as above. Every change writes the
 *   Markdown into the textarea and fires a bubbling `input` on it (Save
 *   button, required-field checks, computed titles).
 *   .md-field[data-lazy] (list sub-fields, pages/_fields.twig + createListItem()
 *   in pages/edit.twig): no editor yet — a light `.md-preview` button with the
 *   text (previewText(), or data-empty when empty) that builds the editor
 *   with the same opts on its first focus / click and focuses it, so a list
 *   of many rows stays light. Rows dragged by SortableJS keep their editor
 *   (the DOM node moves); call destroy(row) before a row is removed.
 * Station0Markdown.activate(box) — builds a lazy field's editor now.
 * Station0Markdown.destroy(root) — tears the .md-field editors under root down.
 * Station0Markdown.syncTheme(dark) — toggles ToastUI's dark class on every editor.
 */
(function () {
    'use strict';

    const editors = new Map();     // .md-field element → ToastUI Editor
    const waiting = new WeakMap(); // lazy .md-field → its init opts (until activated)

    // Toolbar groups per format; 'heading' = the Station0 heading picker,
    // 'image' only when images are on (imageGroups()).
    const TOOLBARS = {
        full:   [['heading', 'bold', 'italic', 'strike'], ['hr', 'quote'], ['ul', 'ol', 'task', 'indent', 'outdent'],
                 ['table', 'link'], ['code', 'codeblock']],
        basic:  [['bold', 'italic', 'strike', 'code'], ['quote'], ['ul', 'ol', 'indent', 'outdent'], ['link']],
        inline: [['bold', 'italic', 'strike', 'code'], ['link']]
    };

    // Heading picker: 0 = paragraph. No H1 — the page title is the page's H1.
    const LEVELS = [0, 2, 3, 4];

    const I18N = { style: 'Text style', paragraph: 'Paragraph', heading: 'Heading %d',
        breaksNote: 'This text has line breaks inside paragraphs, which the visual editor cannot keep, so it opened as Markdown.',
        breaksConfirm: 'The visual editor cannot keep the line breaks inside paragraphs: once you edit the text there, they are lost and the words around them join. Switch anyway?' };

    // Every button name `tools:` may list (Station0\Support\MarkdownFormat::TOOLS).
    const TOOLS = ['heading', 'bold', 'italic', 'strike', 'hr', 'quote', 'ul', 'ol', 'task',
                   'indent', 'outdent', 'table', 'image', 'link', 'code', 'codeblock'];

    function formatOf(value) {
        const f = String(value || '').trim().toLowerCase();
        return TOOLBARS[f] ? f : 'full';
    }

    /** A `tools:` value (list or 'a b' / 'a,b') → known names in TOOLS order; null = no option. */
    function toolsOf(value) {
        if (typeof value === 'string') value = value.split(/[\s,]+/);
        if (!Array.isArray(value)) return null;
        const names = value.filter(v => typeof v === 'string').map(v => v.trim().toLowerCase());
        const out = TOOLS.filter(t => names.includes(t));
        return out.length ? out : null;
    }

    /**
     * Toolbar groups (item names) of a format; images only in `full`; `tools`
     * keeps only the listed buttons and drops the groups left empty.
     */
    function toolbar(format, images, tools) {
        let groups = TOOLBARS[formatOf(format)].map(g => g.slice());
        if (images && formatOf(format) === 'full') {
            const g = groups.find(x => x.includes('link'));
            g.splice(g.indexOf('link'), 0, 'image');
        }
        const only = toolsOf(tools);
        if (only) groups = groups.map(g => g.filter(n => only.includes(n))).filter(g => g.length);
        return groups;
    }

    /** Heading level written at the start of a Markdown source line (0 = none / paragraph). */
    function levelOfLine(line) {
        const m = /^(#{1,6})(?:[ \t]|$)/.exec(String(line || ''));
        return m ? m[1].length : 0;
    }

    /** A line with its ATX heading marker replaced by `level` (0 = paragraph). */
    function lineWithLevel(line, level) {
        const text = String(line || '').replace(/^#{1,6}(?:[ \t]+|$)/, '');
        return level > 0 ? '#'.repeat(level) + ' ' + text : text;
    }

    /** Picker label of a level; a level outside the menu (H1, H5, H6) reads as its own heading. */
    function labelOf(level, i18n) {
        return level > 0 ? i18n.heading.replace('%d', String(level)) : i18n.paragraph;
    }

    /** Menu index after a key press (ArrowUp / ArrowDown / Home / End), wrapping. */
    function moveIndex(index, key, count) {
        if (key === 'Home') return 0;
        if (key === 'End') return count - 1;
        if (key === 'ArrowDown') return (index + 1) % count;
        if (key === 'ArrowUp') return (index - 1 + count) % count;
        return index;
    }

    // ── Heading picker (ToastUI custom toolbar item) ──────────────────────

    /**
     * The picker's element: a button (aria-haspopup="menu") and a menu of
     * menuitemradio items, each shown in its style with the Markdown marker.
     * `api.apply(level)` changes the current block; `api.current()` reads it.
     */
    function headingPicker(doc, i18n, api) {
        const wrap = doc.createElement('div');
        wrap.className = 'md-heading';

        const btn = doc.createElement('button');
        btn.type = 'button';
        btn.className = 'md-heading-btn';
        btn.setAttribute('aria-haspopup', 'menu');
        btn.setAttribute('aria-expanded', 'false');
        btn.setAttribute('title', i18n.style);
        const label = doc.createElement('span');
        label.className = 'md-heading-label';
        label.textContent = i18n.paragraph;
        btn.appendChild(label);
        const caret = doc.createElement('span');
        caret.className = 'md-heading-caret';
        caret.setAttribute('aria-hidden', 'true');
        btn.appendChild(caret);

        const menu = doc.createElement('div');
        menu.className = 'md-heading-menu';
        menu.setAttribute('role', 'menu');
        menu.setAttribute('aria-label', i18n.style);
        menu.hidden = true;
        const items = LEVELS.map(level => {
            const item = doc.createElement('button');
            item.type = 'button';
            item.className = 'md-heading-item';
            item.setAttribute('role', 'menuitemradio');
            item.setAttribute('aria-checked', 'false');
            item.setAttribute('tabindex', '-1');
            item.dataset.level = String(level);
            const text = doc.createElement('span');
            text.className = 'md-heading-sample md-heading-sample--' + (level ? 'h' + level : 'p');
            text.textContent = labelOf(level, i18n);
            item.appendChild(text);
            const kbd = doc.createElement('kbd');
            kbd.textContent = level ? '#'.repeat(level) : '';
            item.appendChild(kbd);
            menu.appendChild(item);
            return item;
        });
        wrap.appendChild(btn);
        wrap.appendChild(menu);

        let level = 0;
        function show(l) {
            level = l;
            label.textContent = labelOf(l, i18n);
            btn.classList.toggle('is-heading', l > 0);
            items.forEach(it => it.setAttribute('aria-checked', String(Number(it.dataset.level) === l)));
        }
        function isOpen() { return !menu.hidden; }
        function open(focusIndex) {
            show(api.current());
            menu.hidden = false;
            btn.setAttribute('aria-expanded', 'true');
            wrap.classList.add('is-open');
            const i = focusIndex != null ? focusIndex : Math.max(0, LEVELS.indexOf(level));
            items[i].focus();
        }
        function close(focusButton) {
            if (!isOpen()) return;
            menu.hidden = true;
            btn.setAttribute('aria-expanded', 'false');
            wrap.classList.remove('is-open');
            if (focusButton) btn.focus();
        }
        function pick(l) {
            close(false);
            api.apply(l);
            show(l);
        }

        // ToastUI's editors take the focus on mousedown; keep it on the picker.
        wrap.addEventListener('mousedown', e => e.preventDefault());
        btn.addEventListener('click', e => {
            e.stopPropagation();
            isOpen() ? close(true) : open();
        });
        btn.addEventListener('keydown', e => {
            if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
                e.preventDefault();
                open(e.key === 'ArrowUp' ? items.length - 1 : 0);
            }
        });
        items.forEach(it => it.addEventListener('click', e => {
            e.stopPropagation();
            pick(Number(it.dataset.level));
        }));
        menu.addEventListener('keydown', e => {
            const i = items.indexOf(doc.activeElement);
            if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); close(true); return; }
            if (e.key === 'Tab') { close(false); return; }
            if (['ArrowDown', 'ArrowUp', 'Home', 'End'].includes(e.key)) {
                e.preventDefault();
                items[moveIndex(i < 0 ? 0 : i, e.key, items.length)].focus();
            }
        });
        doc.addEventListener('click', e => { if (!wrap.contains(e.target)) close(false); });

        return { el: wrap, show, close, isOpen, items, button: btn, menu };
    }

    /** Current heading level at the caret (0 = not a heading). */
    function currentLevel(editor) {
        try {
            if (editor.isMarkdownMode()) {
                const [start] = editor.getSelection();
                const line = editor.getMarkdown().split('\n')[start[0] - 1];
                return levelOfLine(line);
            }
            const view = editor.wwEditor && editor.wwEditor.view;
            const node = view && view.state.selection.$from.parent;
            return node && node.type.name === 'heading' ? node.attrs.level : 0;
        } catch (_) {
            return 0;
        }
    }

    /** Sets the current block to a heading of `level` (0 = paragraph). */
    function applyLevel(editor, level) {
        if (editor.isMarkdownMode() && level === 0) {
            // ToastUI's Markdown heading command leaves a leading space for
            // level 0: rewrite the line itself.
            const view = editor.mdEditor && editor.mdEditor.view;
            if (view) {
                const { state } = view;
                const $from = state.selection.$from;
                const text = $from.parent.textContent;
                const next = lineWithLevel(text, 0);
                if (next !== text) {
                    const start = $from.start();
                    view.dispatch(state.tr.delete(start, start + (text.length - next.length)));
                }
                editor.focus();
                return;
            }
        }
        editor.exec('heading', { level });
        editor.focus();
    }

    // ── Stored text vs. ToastUI's rewriting ────────────────────────────────

    // What may be a hard break; hasHardBreak() then asks the parser (code has none).
    const MAYBE_BREAK = /(?:\\| {2})\r?\n/;

    /** The Markdown last loaded into `editor` has a hard line break (not one in code). */
    function hasHardBreak(editor) {
        const root = editor.toastMark && editor.toastMark.getRootNode();
        if (!root) return false;
        const walker = root.walker();
        for (let step = walker.next(); step; step = walker.next()) {
            if (step.entering && step.node.type === 'linebreak') return true;
        }
        return false;
    }

    /**
     * Wraps getMarkdown() / setMarkdown() of one editor. `base` = the text as
     * stored and what ToastUI makes of it; while the editor still says
     * `loaded`, nobody changed it and `stored` is the answer.
     */
    function guard(editor, holder, i18n) {
        const read = editor.getMarkdown.bind(editor);
        const write = editor.setMarkdown.bind(editor);
        let base = { stored: '', loaded: '' };
        let note = null;

        /** After a text was written: Markdown mode only for a real hard break. */
        function settle(md, wasMarkdown) {
            if (editor.isMarkdownMode() && !wasMarkdown) {
                if (hasHardBreak(editor)) showNote();
                else editor.changeMode('wysiwyg', true);
            }
            base = { stored: md, loaded: read() };
        }
        function load(md, cursorToEnd) {
            const wasMarkdown = editor.isMarkdownMode();
            // Before writing, so that Undo never brings up a converted text.
            if (!wasMarkdown && MAYBE_BREAK.test(md)) editor.changeMode('markdown', true);
            write(md, cursorToEnd);
            settle(md, wasMarkdown);
        }
        function showNote() {
            if (note) return;
            note = holder.ownerDocument.createElement('p');
            note.className = 'md-breaks-note';
            note.textContent = i18n.breaksNote;
            holder.after(note);
        }

        editor.getMarkdown = () => {
            const md = read();
            return md === base.loaded ? base.stored : md;
        };
        editor.setMarkdown = (md, cursorToEnd) => load(md || '', cursorToEnd);

        // Switching the mode converts the text; that alone is not a change.
        editor.on('changeMode', mode => {
            const source = editor.mdEditor.getMarkdown();
            if (mode === 'wysiwyg') {
                base = { stored: source === base.loaded ? base.stored : source, loaded: read() };
                if (note) { note.remove(); note = null; }
                return;
            }
            // Back in Markdown unchanged: show the stored text, not the converted
            // one (after ToastUI has placed the cursor).
            setTimeout(() => {
                if (!editor.isMarkdownMode() || base.stored === base.loaded || read() !== base.loaded) return;
                load(base.stored, false);
            });
        });

        const sw = holder.querySelector('.toastui-editor-mode-switch');
        if (sw) sw.addEventListener('click', e => {
            const tab = e.target.closest('.tab-item');
            if (!tab || tab !== sw.querySelectorAll('.tab-item')[1]) return;
            if (!editor.isMarkdownMode() || !hasHardBreak(editor)) return;
            if (!window.confirm(i18n.breaksConfirm)) { e.preventDefault(); e.stopPropagation(); }
        }, true);

        return { settle };
    }

    // ── Editor ─────────────────────────────────────────────────────────────

    function create(holder, opts) {
        opts = opts || {};
        const format = formatOf(opts.format);
        const tools = toolsOf(opts.tools);
        const images = format === 'full' && !!opts.images && (!tools || tools.includes('image'));
        const i18n = Object.assign({}, I18N, opts.i18n || {});
        const doc = holder.ownerDocument || document;

        let editor = null;
        let ready = false;     // loading the text is not a change
        let picker = null;
        const items = toolbar(format, images, tools).map(group => group.map(name => {
            if (name !== 'heading') return name;
            picker = headingPicker(doc, i18n, {
                current: () => (editor ? currentLevel(editor) : 0),
                apply: level => { if (editor) applyLevel(editor, level); }
            });
            return { name: 's0heading', el: picker.el };
        }));
        let insertBtn = null;
        if (opts.insert) {
            insertBtn = doc.createElement('button');
            insertBtn.type = 'button';
            insertBtn.className = 'md-insert-block';
            insertBtn.setAttribute('aria-haspopup', 'menu');
            insertBtn.setAttribute('aria-expanded', 'false');
            insertBtn.setAttribute('title', opts.insert.title || opts.insert.label);
            const plus = doc.createElement('span');
            plus.className = 'md-insert-plus';
            plus.setAttribute('aria-hidden', 'true');
            insertBtn.appendChild(plus);
            const text = doc.createElement('span');
            text.textContent = opts.insert.label;
            insertBtn.appendChild(text);
            // Keep the focus (and the cursor) in the text while clicking.
            insertBtn.addEventListener('mousedown', e => e.preventDefault());
            insertBtn.addEventListener('click', e => {
                e.preventDefault();
                e.stopPropagation();
                opts.insert.onClick(editor, insertBtn);
            });
            if (!opts.insert.parent) items.push([{ name: 's0insert', el: insertBtn }]);
        }

        editor = new toastui.Editor({
            el: holder,
            height: 'auto',        // grows with the text; the toolbar stays sticky (admin.css)
            minHeight: opts.minHeight || '120px',
            initialEditType: MAYBE_BREAK.test(opts.value || '') ? 'markdown' : 'wysiwyg',   // settled by guard()
            previewStyle: 'tab',
            theme: opts.dark && opts.dark() ? 'dark' : 'light',
            usageStatistics: false,
            autofocus: false,      // keep the focus (and the scroll position) on the title
            initialValue: opts.value || '',
            toolbarItems: items,
            events: {
                change: () => { if (ready && opts.onChange) opts.onChange(editor.getMarkdown()); }
            },
            hooks: {
                addImageBlobHook: async (blob, callback) => {
                    // No images in this format: a dropped / pasted file goes nowhere.
                    if (!images) return;
                    const result = opts.upload ? await opts.upload(blob) : null;
                    // The bare filename: the reference survives a page move.
                    if (result) callback(result.filename, blob.name || 'image');
                }
            }
        });

        guard(editor, holder, i18n).settle(opts.value || '', false);
        ready = true;

        if (picker) {
            const refresh = () => { if (!picker.isOpen()) picker.show(currentLevel(editor)); };
            editor.on('caretChange', refresh);
            editor.on('changeMode', refresh);
            editor.on('change', refresh);
            refresh();
        }

        if (window.Station0Paste && opts.paste) {
            Station0Paste.editor(editor, holder, images && !tools ? opts.paste
                : Object.assign({}, opts.paste, { format, images, tools }));
        }

        // The Markdown / WYSIWYG switch: moved next to the block's own actions.
        const ms = opts.modeSwitch;
        const sw = ms && holder.querySelector('.toastui-editor-mode-switch');
        if (sw && ms.parent) ms.parent.insertBefore(sw, ms.before || null);
        if (insertBtn && opts.insert.parent) {
            const at = sw && sw.parentNode === opts.insert.parent ? sw : (opts.insert.before || null);
            opts.insert.parent.insertBefore(insertBtn, at);
        }

        return editor;
    }

    /** Tears an editor down (ToastUI throws when its mode switch was moved). */
    function remove(editor) {
        try { editor.destroy(); } catch (_) { /* node already detached */ }
    }

    // ── `type: markdown` fields ────────────────────────────────────────────

    function init(root, opts) {
        opts = opts || {};
        if (!window.toastui) return;
        (root || document).querySelectorAll('.md-field').forEach(box => {
            if (editors.has(box)) return;
            if (box.hasAttribute('data-lazy')) lazy(box, opts);
            else build(box, opts);
        });
    }

    /** The editor of one .md-field over its textarea (shared create()). */
    function build(box, opts) {
        const ta     = box.querySelector('textarea');
        const holder = box.querySelector('.md-editor');
        if (!ta || !holder) return null;
        const editor = create(holder, {
            value: ta.value,
            format: box.dataset.format,
            tools: box.dataset.tools || null,
            images: box.hasAttribute('data-images'),
            minHeight: '120px',
            dark: opts.dark,
            upload: opts.upload,
            paste: opts.paste,
            i18n: opts.i18n,
            onChange: md => {
                if (md === ta.value) return;
                ta.value = md;
                ta.dispatchEvent(new Event('input', { bubbles: true }));
            }
        });
        editors.set(box, editor);
        box.classList.add('is-ready');
        return editor;
    }

    /** Plain one-line text of Markdown for the lazy preview. */
    function previewText(md, max) {
        max = max || 240;
        // Escaped characters stay as they are: hidden from the stripping, put back at the end.
        let s = String(md || '')
            .replace(/\\([\\`*_{}\[\]()#+\-.!>~|])/g, (_, c) => '' + c.charCodeAt(0) + '')
            .replace(/```[^\n]*\n?/g, '')                       // code fences
            .replace(/!\[([^\]]*)\]\([^)]*\)/g, '$1')            // images → alt
            .replace(/\[([^\]]*)\]\([^)]*\)/g, '$1')             // links → text
            .replace(/<[^>]+>/g, '')                             // inline HTML
            .replace(/^\s{0,3}(#{1,6}\s+|>\s?|[-*+]\s+(\[[ xX]\]\s+)?|\d+[.)]\s+)/gm, '') // block markers
            .replace(/(\*\*|__|~~|\*|_|`)/g, '')                  // emphasis, code
            .replace(/\s+/g, ' ')
            .trim()
            .replace(/(\d+)/g, (_, n) => String.fromCharCode(Number(n)));
        if (s.length > max) s = s.slice(0, max - 1).replace(/\s+\S*$/, '') + '…';
        return s;
    }

    function lazy(box, opts) {
        if (waiting.has(box)) return;
        waiting.set(box, opts);
        const ta = box.querySelector('textarea');
        const btn = document.createElement('div');
        btn.className = 'md-preview';
        btn.setAttribute('role', 'button');
        btn.tabIndex = 0;
        if (box.dataset.edit) btn.title = box.dataset.edit;
        const text = previewText(ta ? ta.value : '');
        btn.textContent = text || box.dataset.empty || '';
        btn.classList.toggle('is-empty', !text);
        box.insertBefore(btn, box.firstChild);
        box.classList.add('is-lazy');
        // Pointer: before the browser moves focus / selection (a click on a node that is
        // about to go would leave the caret in the editor used last). Keyboard: on focus.
        btn.addEventListener('mousedown', e => { e.preventDefault(); activate(box); });
        btn.addEventListener('focus', () => activate(box));
    }

    function activate(box) {
        const opts = waiting.get(box);
        if (!opts || editors.has(box)) return;
        waiting.delete(box);
        const btn = box.querySelector(':scope > .md-preview');
        if (btn) btn.remove();
        box.classList.remove('is-lazy');
        const editor = build(box, opts);
        // The caret into the new editor once it is laid out (focus() alone keeps
        // the window selection where it was).
        if (editor) setTimeout(() => (editor.moveCursorToEnd ? editor.moveCursorToEnd(true) : editor.focus()));
    }

    function destroy(root) {
        editors.forEach((editor, box) => {
            if (root && root !== box && !root.contains(box)) return;
            remove(editor);
            editors.delete(box);
        });
    }

    function syncTheme(dark) {
        document.querySelectorAll('.toastui-editor-defaultUI')
            .forEach(el => el.classList.toggle('toastui-editor-dark', !!dark));
    }

    window.Station0Markdown = {
        create, remove, init, activate, destroy, toolbar, toolsOf, syncTheme,
        // Pure helpers + the picker, for tests (tests/js/markdown-field.test.mjs, markdown-lazy.test.mjs).
        _pure: { formatOf, toolsOf, toolbar, TOOLS, levelOfLine, lineWithLevel, labelOf, moveIndex, headingPicker, previewText, LEVELS, I18N }
    };
})();
