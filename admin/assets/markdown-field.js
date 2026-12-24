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
 *   opts.mediaBase     — `/media/<owner>`, where the bare file names of this text
 *                        live (mediaBase()); '' = not saved yet, no folder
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
 *                        heading picker
 *
 * Stored text is safe from ToastUI's own rewriting (guard()): getMarkdown() of
 * a text nobody changed returns exactly what was loaded, in either mode.
 *
 * Pictures: the text holds the bare file name (`![Lake](lake.jpg)`), the site
 * resolves it. pictures() shows the file from `mediaBase` and leaves the
 * document alone: the address is only in the `src` of the drawn <img>, never in
 * the ProseMirror node, the clipboard or the Markdown. The reference is written
 * back as it was typed (`<my pic.jpg>`, diacritics, a title), which ToastUI
 * would rewrite. Cut and paste between the page's texts: paste.js.
 *
 * Hard line breaks (`\` or two spaces at a line's end): ToastUI's WYSIWYG mode
 * has no node for them and joined the words. It shows every line of a
 * paragraph as a paragraph node of its own, so hardBreaks() marks the line
 * after a hard break (`data-hard-break`) and writes the mark back as `\`.
 * Shift+Enter makes one. Its paragraphs are written by writeLine(): no `<br>`
 * for empty lines (the site escapes HTML), and a line that starts like a list
 * item, heading or quote (`+ `, `1. `) is escaped.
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
 *   opts.dark / upload / mediaBase / paste / i18n as above. Every change writes the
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

    const I18N = { style: 'Text style', paragraph: 'Paragraph', heading: 'Heading %d' };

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

    // ── Hard line breaks in the WYSIWYG mode ───────────────────────────────

    const BREAK = 'data-hard-break';
    const breakAttrs = () => ({ htmlAttrs: { [BREAK]: '' } });
    const isParagraph = node => !!node && node.type.name === 'paragraph';
    const isBreakLine = node => isParagraph(node) && !!node.attrs.htmlAttrs && BREAK in node.attrs.htmlAttrs;

    const isEmptyLine = node => isParagraph(node) && node.childCount === 0;

    /**
     * Markdown at the start of a line that would read as a list item, heading,
     * quote or heading underline, escaped. ToastUI misses `+`, `1)`, `===` and
     * every marker whose text goes on in bold, a link …
     */
    function escapeLineStart(line) {
        return line
            .replace(/^(\s*)(\d{1,9})([.)])(?=\s|$)/, '$1$2\\$3')
            .replace(/^(\s*)(?=(?:[-+*]|#{1,6})(?:\s|$)|>|(?:=+|-+)\s*$)/, '$1\\');
    }

    /**
     * One line (paragraph node) of the WYSIWYG mode → Markdown. Replaces
     * ToastUI's convertor, which writes extra empty lines as `<br>`: the site
     * escapes HTML, so readers would see it and the Markdown after it.
     *
     * Empty lines write nothing themselves; the lines with text decide:
     *   a, b            → a⏎b            a, b(break)          → a\⏎b
     *   a, '', '', b    → a⏎⏎b           a, ''(break), b(break) → a\⏎\⏎b
     *   a, '', '', b(break) → a⏎⏎\⏎b     (a paragraph that starts with a break)
     */
    function writeLine(state, { node, parent, index = 0 }) {
        const at = i => (parent && i >= 0 && i < parent.childCount ? parent.child(i) : null);
        if (isEmptyLine(node)) {
            // The only line of a list item or quote: end its marker's line.
            if (!isParagraph(at(index + 1)) && !state.closed && parent && parent.type.name !== 'doc') state.closeBlock(node);
            return;
        }

        // Breaks at the start of the paragraph: the empty lines above, joined by
        // breaks. The first one may be just the gap after a paragraph.
        let first = index;
        while (isBreakLine(at(first)) && isEmptyLine(at(first - 1))) first--;
        const above = at(first - 1);
        const joined = isBreakLine(at(first)) && isParagraph(above);   // the line above wrote them
        const gap = !isBreakLine(at(first)) && isParagraph(above) && !isEmptyLine(above) ? 1 : 0;
        for (let i = joined ? index : first + gap; i < index; i++) state.write('\\\n');

        state.write();                       // closes the block above, indents
        const start = state.result.length;
        state.convertInline(node);
        state.result = state.result.slice(0, start) + escapeLineStart(state.result.slice(start));

        let next = index + 1, breaks = true;
        while (isEmptyLine(at(next))) breaks = isBreakLine(at(next++)) && breaks;
        if (!isParagraph(at(next))) state.closeBlock(node);
        else if (breaks && isBreakLine(at(next))) for (let i = index; i < next; i++) state.write('\\\n');
        else if (next === index + 1) state.write('\n');
        else state.closeBlock(node);
    }

    /** The block a Markdown inline node belongs to (through emphasis, links …). */
    function blockOf(node) {
        let p = node.parent;
        while (p && ['emph', 'strong', 'strike', 'link'].includes(p.type)) p = p.parent;
        return p;
    }

    /** Teaches one editor's converters, clipboard and keyboard the hard break. Before its text is loaded. */
    function hardBreaks(editor, holder) {
        const { toWwConvertors, toMdConvertors } = editor.convertor;
        const schema = editor.wwEditor.schema;
        const paragraph = schema.nodes.paragraph;

        // Markdown → WYSIWYG: a new line; bold, links … go on in it.
        const newLine = (state, node, attrs) => {
            const block = blockOf(node);
            if (!block || block.type !== 'paragraph') {
                state.addText(' ');        // a heading has one line: never join the words
                return;
            }
            const marks = state.marks;
            state.closeNode();
            state.openNode(paragraph, attrs);
            state.marks = marks;
        };
        const softbreak = toWwConvertors.softbreak;
        toWwConvertors.linebreak = (state, node) => newLine(state, node, breakAttrs());
        toWwConvertors.softbreak = (state, node, context) => {
            if (node.parent.type === 'paragraph') softbreak(state, node, context);
            else newLine(state, node, null);   // ToastUI joins the words here
        };

        // WYSIWYG → Markdown.
        const write = toMdConvertors.nodeTypeConvertors.paragraph;
        toMdConvertors.nodeTypeConvertors.paragraph = (state, info) => {
            if (state.stopNewline) write(state, info);   // inside a table or HTML block
            else writeLine(state, info);
        };

        // Copy / paste and typing re-read the DOM: keep the mark.
        paragraph.spec.parseDOM.forEach(rule => {
            rule.getAttrs = dom => (dom.hasAttribute && dom.hasAttribute(BREAK) ? breakAttrs() : null);
        });
        delete schema.cached.domParser;

        holder.addEventListener('keydown', e => {
            if (e.key !== 'Enter' || !e.shiftKey || e.ctrlKey || e.metaKey || e.altKey || e.isComposing) return;
            const view = editor.wwEditor.view;
            if (editor.isMarkdownMode() || !view.dom.contains(e.target)) return;
            const { $from, $to } = view.state.selection;
            // Tables write their lines as <br> themselves; headings and code have no hard break.
            for (let d = $from.depth; d > 0; d--) if (/^table/.test($from.node(d).type.name)) return;
            if (!isParagraph($from.parent) || !isParagraph($to.parent)) return;
            e.preventDefault();
            e.stopPropagation();
            const tr = view.state.tr.deleteSelection();
            tr.split(tr.selection.from, 1, [{ type: paragraph, attrs: breakAttrs() }]);
            view.dispatch(tr.scrollIntoView());
        }, true);
    }

    /**
     * Rendered HTML → the lines of the WYSIWYG mode, for a paste: an empty line
     * between two paragraphs (without it they are lines of one paragraph), and
     * each <br> of a paragraph or list item starts a marked line.
     */
    function pasteLines(root) {
        const doc = root.ownerDocument;
        root.querySelectorAll('p + p').forEach(p => {
            if (!p.closest('li, td, th')) p.before(doc.createElement('p'));
        });
        root.querySelectorAll('br').forEach(br => {
            if (br.closest('td, th, pre, h1, h2, h3, h4, h5, h6')) return;
            let p = br.closest('p, li');
            if (!p || !root.contains(p)) return;
            if (p.tagName === 'LI') {      // a tight list: its text has no <p> yet
                const line = doc.createElement('p');
                p.insertBefore(line, p.firstChild);
                while (line.nextSibling && !/^(UL|OL|P|BLOCKQUOTE|PRE|TABLE|H\d)$/.test(line.nextSibling.nodeName)) line.appendChild(line.nextSibling);
                if (!line.contains(br)) { line.replaceWith(...line.childNodes); return; }
                p = line;
            }
            const range = doc.createRange();
            range.setStartAfter(br);
            range.setEnd(p, p.childNodes.length);
            const next = doc.createElement('p');
            next.setAttribute(BREAK, '');
            next.appendChild(range.extractContents());
            const text = doc.createTreeWalker(next, 4).nextNode();   // the newline after <br>
            if (text) text.data = text.data.replace(/^\s+/, '');
            br.remove();
            p.after(next);
        });
    }

    // ── Pictures ───────────────────────────────────────────────────────────

    const SRC = 'data-md-src';   // drawn <img>: the reference its node holds
    const REF = 'data-md-ref';   // node (htmlAttrs) + clipboard: the reference as typed

    /** `/media/<owner>` of a page path ('' = not saved yet), as MediaService::urlFor(). */
    function mediaBase(pagePath) {
        if (!pagePath) return '';
        return '/media/' + (String(pagePath).replace(/^\/+|\/+$/g, '') || '~');
    }

    /**
     * The address a reference is shown from; what counts as a file of the page
     * is MediaService::resolveRef()'s rule (data: / blob: are left alone too).
     * No folder yet: '' — a broken picture without a request.
     */
    function pictureUrl(ref, base) {
        const v = String(ref || '').trim();
        if (base == null || v === '' || v.includes('://') || /^([/#]|data:|blob:)/i.test(v)) return v;
        return base === '' ? '' : base + '/' + v;
    }

    /** One spelling of a destination, to compare what was typed with ToastUI's. */
    function plainRef(ref) {
        const v = ref.replace(/&amp;/g, '&').replace(/\\([!-/:-@[-`{-~])/g, '$1');
        try { return decodeURI(v); } catch (_) { return v; }
    }

    /** `raw` (all between the brackets: destination, title) if it names `url`, else null. */
    function typedRef(raw, url) {
        const m = /^\s*(?:<([^<>\n]*)>|([^\s<]\S*))(?:\s+(?:"(?:[^"\\\n]|\\.)*"|'(?:[^'\\\n]|\\.)*'))?\s*$/.exec(raw || '');
        return m && plainRef(m[1] != null ? m[1] : m[2]) === plainRef(url) ? raw : null;
    }

    /** Teaches one editor to show the pictures stored next to the page. Before its text is loaded. */
    function pictures(editor, base) {
        const { toWwConvertors, toMdConvertors } = editor.convertor;
        const view = editor.wwEditor.view;
        const image = editor.wwEditor.schema.nodes.image;

        // Markdown → WYSIWYG: keep the reference as typed.
        const read = toWwConvertors.image;
        toWwConvertors.image = (state, node, context, attrs) => {
            const [[line, from], [endLine, to]] = node.sourcepos;
            const source = line === endLine ? (editor.toastMark.getLineTexts()[line - 1] || '').slice(from - 1, to) : '';
            const raw = typedRef(source.slice(source.lastIndexOf('](') + 2, -1), node.destination);
            read(state, node, context, raw === null || raw === node.destination ? attrs : { htmlAttrs: { [REF]: raw } });
        };

        // WYSIWYG → Markdown: write it back (a bare | would end a table cell).
        const write = toMdConvertors.nodeTypeConvertors.image;
        toMdConvertors.nodeTypeConvertors.image = (state, info) => {
            const { htmlAttrs, imageUrl } = info.node.attrs;
            const raw = htmlAttrs && htmlAttrs[REF];
            write(state, info);
            const end = '](' + imageUrl.replace(/&amp;/g, '&') + ')';
            if (!raw || !state.result.endsWith(end) || (state.inTable && /(^|[^\\])\|/.test(raw))) return;
            state.result = state.result.slice(0, -end.length) + '](' + raw + ')';
        };

        // Drawn from the real address; ToastUI's own node view does the rest (link icon).
        const draw = view.props.nodeViews.image;
        view.setProps({ nodeViews: Object.assign({}, view.props.nodeViews, {
            image: (node, ...rest) => {
                const drawn = draw(node, ...rest);
                const img = drawn.dom.tagName === 'IMG' ? drawn.dom : drawn.dom.querySelector('img');
                const ref = node.attrs.imageUrl.replace(/&amp;/g, '&');
                const url = pictureUrl(ref, base);
                if (img && url !== node.attrs.imageUrl) {
                    img.setAttribute('src', url);      // before the browser asks for the first one
                    img.setAttribute(SRC, ref);
                }
                return drawn;
            }
        }) });

        // Reading the DOM (clipboard, or a drawn <img> the browser copied): the reference, not the address.
        image.spec.parseDOM.forEach(rule => {
            const attrsOf = rule.getAttrs;
            rule.getAttrs = dom => {
                const attrs = attrsOf(dom);
                attrs.imageUrl = (dom.getAttribute(SRC) || attrs.imageUrl).replace(/&amp;/g, '&');
                const raw = typedRef(dom.getAttribute(REF), attrs.imageUrl);
                if (raw !== null) attrs.htmlAttrs = { [REF]: raw };
                return attrs;
            };
        });
        delete editor.wwEditor.schema.cached.domParser;

        // ToastUI's Markdown preview is never shown here, but would load its pictures
        // (from the reference): another empty element in their place.
        editor.on('beforePreviewRender', html => html.replace(/<img\b/gi, '<br'));
    }

    /**
     * Wraps getMarkdown() / setMarkdown() of one editor. `base` = the text as
     * stored and what ToastUI makes of it; while the editor still says
     * `loaded`, nobody changed it and `stored` is the answer.
     */
    function guard(editor) {
        const read = editor.getMarkdown.bind(editor);
        const write = editor.setMarkdown.bind(editor);
        let base = { stored: '', loaded: '' };

        function load(md, cursorToEnd) {
            write(md, cursorToEnd);
            base = { stored: md, loaded: read() };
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
                return;
            }
            // Back in Markdown unchanged: show the stored text, not the converted
            // one (after ToastUI has placed the cursor).
            setTimeout(() => {
                if (!editor.isMarkdownMode() || base.stored === base.loaded || read() !== base.loaded) return;
                load(base.stored, false);
            });
        });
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
            initialEditType: 'wysiwyg',
            previewStyle: 'tab',
            theme: opts.dark && opts.dark() ? 'dark' : 'light',
            usageStatistics: false,
            autofocus: false,      // keep the focus (and the scroll position) on the title
            initialValue: '',      // loaded below, once hard breaks are known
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

        hardBreaks(editor, holder);
        pictures(editor, opts.mediaBase);
        guard(editor);
        editor.setMarkdown(opts.value || '', false);
        ready = true;

        if (picker) {
            const refresh = () => { if (!picker.isOpen()) picker.show(currentLevel(editor)); };
            editor.on('caretChange', refresh);
            editor.on('changeMode', refresh);
            editor.on('change', refresh);
            refresh();
        }

        if (window.Station0Paste && opts.paste) {
            Station0Paste.editor(editor, holder, Object.assign({}, opts.paste, { mediaBase: opts.mediaBase },
                images && !tools ? {} : { format, images, tools }));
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
            mediaBase: opts.mediaBase,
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
        create, remove, init, activate, destroy, toolbar, toolsOf, syncTheme, pasteLines, mediaBase,
        // Pure helpers + the picker, for tests (tests/js/markdown-field.test.mjs, markdown-lazy.test.mjs).
        _pure: { formatOf, toolsOf, toolbar, TOOLS, levelOfLine, lineWithLevel, labelOf, moveIndex, headingPicker, previewText, pictureUrl, typedRef, LEVELS, I18N }
    };
})();
