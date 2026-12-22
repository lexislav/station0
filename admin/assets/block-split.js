/*
 * Station0 — split a text block at the cursor and insert a block between
 * the two parts (page builder, pages/edit.twig).
 *
 * The cursor never cuts Markdown apart: the text splits after the line of
 * plain text that holds the cursor (ToastUI shows every line of a paragraph
 * as its own paragraph, Enter makes a new line), after the whole list,
 * quote, table, code fence or HTML block, or before it when the cursor sits
 * at its very start.
 *
 *   Station0BlockSplit.mark(editor)  — puts a unique marker at the cursor
 *       (the selection collapsed to its end) and returns {markdown, marker}.
 *   Station0BlockSplit.split(markdown, marker) — pure: {before, after,
 *       atStart, original}; null when the marker is missing.
 *   Station0BlockSplit.apply(anchor, type, cut, api) — the blocks at the
 *       anchor's place; api = {addBlock(type), removeBlock(el), editorOf(el),
 *       done()}. Returns {inserted, created, undo()}.
 */
(function () {
    'use strict';

    const FENCE = /^ {0,3}(`{3,}|~{3,})/;
    // Markdown that may come before the text of a block's first line.
    const LEAD = /^\s*(?:>\s*)*(?:#{1,6}(?:\s+|$)|[-*+]\s+(?:\[[ xX]\]\s+)?|\d{1,9}[.)]\s+)?/;
    // A line that is not plain paragraph text: such a block stays whole.
    const STRUCTURE = /^(?: {4,}|\t| {0,3}(?:>|[-*+](?:\s|$)|\d{1,9}[.)](?:\s|$)|\||<|`{3}|~{3}))/;

    /** Top-level blocks as [start, end] line ranges (end inclusive). */
    function blocks(lines) {
        const out = [];
        let start = -1;
        let fence = null;
        for (let i = 0; i < lines.length; i++) {
            const line = lines[i];
            if (fence) {
                const m = line.match(FENCE);
                if (m && m[1][0] === fence[0] && m[1].length >= fence.length && line.trim() === m[1]) fence = null;
                continue;
            }
            const m = line.match(FENCE);
            if (m) {
                if (start < 0) start = i;
                fence = m[1];
                continue;
            }
            if (line.trim() === '') {
                if (start < 0) continue;
                // A blank line followed by an indented one continues the
                // block (loose list items, their paragraphs and code).
                let j = i + 1;
                while (j < lines.length && lines[j].trim() === '') j++;
                if (j < lines.length && /^(?: {2,}|\t)/.test(lines[j])) continue;
                out.push([start, lastFilled(lines, start, i - 1)]);
                start = -1;
                continue;
            }
            if (start < 0) start = i;
        }
        if (start >= 0) out.push([start, lastFilled(lines, start, lines.length - 1)]);
        return out;
    }

    function lastFilled(lines, from, to) {
        while (to > from && lines[to].trim() === '') to--;
        return to;
    }

    function tidy(text) {
        return text.replace(/^(?:[ \t]*\n)+/, '').replace(/\s+$/, '');
    }

    function split(markdown, marker) {
        const at = markdown.indexOf(marker);
        if (!marker || at < 0) return null;
        const original = markdown.slice(0, at) + markdown.slice(at + marker.length);
        const lines = markdown.split('\n');
        let line = markdown.slice(0, at).split('\n').length - 1;
        const col = at - markdown.lastIndexOf('\n', at - 1) - 1;
        const strip = l => l.split(marker).join('');

        const found = blocks(lines).find(([s, e]) => line >= s && line <= e);
        let cut;      // the first line of the second part
        let atStart = false;
        if (!found) {
            // The marker alone on a blank-looking line: split right there.
            cut = line;
            atStart = true;
        } else {
            let [s, e] = found;
            // Plain text: one line is the unit (a paragraph line, a heading).
            if (!STRUCTURE.test(lines[s]) && !STRUCTURE.test(lines[line])) { s = line; e = line; }
            const head = lines.slice(s, line).concat(lines[line].slice(0, col));
            atStart = head.every((l, i) => (i === 0 ? l.replace(LEAD, '') : l).trim() === '');
            cut = atStart ? s : e + 1;
        }
        const clean = lines.map(strip);
        let before = tidy(clean.slice(0, cut).join('\n'));
        // Cut at a hard line break: its `\` would show as text (two spaces are trimmed).
        if ((clean[cut] || '').trim() !== '') before = before.replace(/(^|[^\\])((?:\\\\)*)\\$/, '$1$2');
        return {
            before,
            after: tidy(clean.slice(cut).join('\n')),
            atStart,
            original
        };
    }

    function mark(editor) {
        const marker = 'SZEROSPLIT' + Math.random().toString(36).slice(2, 10).toUpperCase().replace(/[^A-Z0-9]/g, '') + 'X';
        const sel = editor.getSelection && editor.getSelection();
        if (Array.isArray(sel) && sel.length === 2) {
            try { editor.setSelection(sel[1], sel[1]); } catch (_) { /* keep it */ }
        }
        editor.insertText(marker);
        return { markdown: editor.getMarkdown(), marker };
    }

    /**
     * Puts the block of `type` at the cut. Text = only split. No empty text
     * block is left at either end: the cursor at the start inserts before
     * the anchor, at the end after it.
     */
    function apply(anchor, type, cut, api) {
        const ed = api.editorOf(anchor);
        const r = cut ? split(cut.markdown, cut.marker) : null;
        const original = r ? r.original : (ed ? ed.getMarkdown() : '');
        const before = r ? r.before : original.replace(/\s+$/, '');
        const after = r ? r.after : '';
        const created = [];

        const add = t => {
            const el = api.addBlock(t);
            if (el) created.push(el);
            return el;
        };
        const setText = (el, md) => { const e = api.editorOf(el); if (e) e.setMarkdown(md, false); };

        let inserted = null;
        if (before === '' && after !== '') {
            inserted = add(type);
            if (inserted) anchor.before(inserted);
            setText(anchor, after);
        } else if (after === '') {
            inserted = add(type);
            if (inserted) anchor.after(inserted);
            setText(anchor, before);
        } else if (type === 'text') {
            inserted = add('text');
            if (inserted) { anchor.after(inserted); setText(inserted, after); }
            setText(anchor, before);
        } else {
            inserted = add(type);
            if (inserted) {
                anchor.after(inserted);
                const rest = add('text');
                if (rest) { inserted.after(rest); setText(rest, after); }
            }
            setText(anchor, before);
        }
        if (!inserted) setText(anchor, original);
        if (api.done) api.done();

        return {
            inserted,
            created,
            undo() {
                created.forEach(el => api.removeBlock(el));
                setText(anchor, original);
                if (api.done) api.done();
            }
        };
    }

    window.Station0BlockSplit = { mark, split, apply, _pure: { blocks, split } };
})();
