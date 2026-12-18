/*
 * Station0 admin — "Split into blocks" after a paste into an empty text block
 * (paste.js offers it, docs/editor-paste.md "Paste as blocks").
 *
 * Station0PasteBlocks.apply(anchorBlock, segments, target, api) turns the
 * segments of the paste (PasteMarkdown::segments(), images already stored by
 * paste.js: item.file = what the field stores, item.preview = a thumbnail
 * URL or null) into blocks at the place of the text block the paste went
 * into: text segments → `text` blocks (the first one reuses that block),
 * image segments → the target block type (Support\PasteTarget: `list` = one
 * row per image, else one block per image).
 *
 * api (pages/edit.twig): { addBlock(type) → blockEl, editorOf(blockEl),
 *   removeBlock(blockEl), createListItem(itemFields), preview(file) → URL,
 *   done() }
 */
(function () {
    'use strict';

    /** Blocks to build, in order: {type: 'text', markdown} | {type, items}. */
    function plan(segments, target) {
        const out = [];
        (segments || []).forEach(s => {
            if (s.kind === 'text') {
                if ((s.markdown || '').trim() !== '') out.push({ type: 'text', markdown: s.markdown });
                return;
            }
            const items = (s.items || []).filter(it => it.file);
            if (!items.length) return;
            if (target.list) out.push({ type: target.type, items });
            else items.forEach(it => out.push({ type: target.type, items: [it] }));
        });
        return out;
    }

    function esc(name) {
        return window.CSS && CSS.escape ? CSS.escape(name) : String(name).replace(/"/g, '\\"');
    }

    function setValue(el, value) {
        if (!el || value == null || value === '') return;
        el.value = value;
        el.dispatchEvent(new Event('input', { bubbles: true }));
    }

    function showPreview(wrap, url, alt) {
        const thumb = wrap && wrap.querySelector('.img-thumb-wrap');
        if (!thumb || !url) return;
        thumb.innerHTML = '';
        const img = document.createElement('img');
        img.src = url;
        img.alt = alt || '';
        img.loading = 'lazy';
        thumb.appendChild(img);
    }

    /** Own (not list-row) field of a block by its name. */
    function own(blockEl, name) {
        return Array.from(blockEl.querySelectorAll('[data-field="' + esc(name) + '"]'))
            .find(el => !el.closest('.list-item') && el.matches('input, textarea, select')) || null;
    }

    function fill(blockEl, items, target, api) {
        if (!target.list) {
            const it = items[0];
            setValue(own(blockEl, target.src), it.file);
            if (target.alt) setValue(own(blockEl, target.alt), it.alt);
            if (target.caption) setValue(own(blockEl, target.caption), it.caption);
            return;
        }
        const listEl = blockEl.querySelector('.list-field[data-field="' + esc(target.list) + '"]');
        if (!listEl) return;
        // Rows a new block starts with (schema defaults) that hold no image yet.
        listEl.querySelectorAll(':scope > .list-item').forEach(row => {
            const src = row.querySelector('[data-subfield="' + esc(target.src) + '"]');
            if (src && !src.value) row.remove();
        });
        const fields = JSON.parse(listEl.dataset.itemFields || '[]');
        const addBtn = listEl.querySelector(':scope > .list-item-add');
        items.forEach(it => {
            const row = api.createListItem(fields);
            const sub = name => row.querySelector('[data-subfield="' + esc(name) + '"]');
            setValue(sub(target.src), it.file);
            if (target.alt) setValue(sub(target.alt), it.alt);
            if (target.caption) setValue(sub(target.caption), it.caption);
            showPreview(sub(target.src) && sub(target.src).closest('.img-thumb-upload'), it.preview || api.preview(it.file), it.alt);
            listEl.insertBefore(row, addBtn);
        });
    }

    function apply(anchor, segments, target, api) {
        const blocks = plan(segments, target);
        if (!blocks.length) return 0;
        const mark = document.createComment('paste');
        anchor.before(mark);
        let anchorUsed = false;
        blocks.forEach(b => {
            let el;
            if (b.type === 'text' && !anchorUsed) {
                el = anchor;
                anchorUsed = true;
                const ed = api.editorOf(el);
                if (ed) ed.setMarkdown(b.markdown, false);
            } else {
                el = api.addBlock(b.type);
                if (!el) return;
                if (b.type === 'text') {
                    const ed = api.editorOf(el);
                    if (ed) ed.setMarkdown(b.markdown, false);
                } else {
                    fill(el, b.items, target, api);
                }
            }
            mark.before(el);
        });
        mark.remove();
        if (!anchorUsed) api.removeBlock(anchor);
        api.done();
        return blocks.length;
    }

    window.Station0PasteBlocks = { apply, _pure: { plan } };
})();
