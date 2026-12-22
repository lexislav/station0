/*
 * Station0 — the Layout block (`type: columns`, 0.60) in the page builder
 * (pages/edit.twig): the rules behind its UI, without the DOM.
 *
 *   Station0Columns.parts(layout)        — [1, 2] for '1-2' (unknown ⇒ 1-1)
 *   Station0Columns.count(layout)        — number of columns
 *   Station0Columns.widthKind(layout, i) — 'narrow' | 'wide' | '' (equal)
 *   Station0Columns.layoutOf(id, n)      — a known id, else the equal layout of n columns
 *   Station0Columns.merge(from, to)      — switching to fewer columns: the
 *       moves [{from, to}] (blocks of dropped columns to the last kept one)
 *   Station0Columns.canPut(type, allowed) — may a block of `type` go into a column
 *   Station0Columns.data(layout, stack, columns) — the stored YAML map
 *   Station0Columns.summary(layout, blocks, i18n) — "1 : 2 · 3 bloky"
 *   Station0Columns.plural(n, i18n)      — "1 blok" / "3 bloky" / "5 bloků"
 *   Station0Columns.unwrapOrder(columns) — blocks of a deleted layout kept on
 *       the page: column after column (the rule for tests; removeLayout() in
 *       edit.twig moves the elements in the same order)
 */
(function () {
    'use strict';

    const LAYOUTS = {
        '1-1': [1, 1],
        '1-2': [1, 2],
        '2-1': [2, 1],
        '1-1-1': [1, 1, 1],
        '1-1-1-1': [1, 1, 1, 1],
    };

    function layoutOf(id, n) {
        if (Object.prototype.hasOwnProperty.call(LAYOUTS, id)) return id;
        return n >= 4 ? '1-1-1-1' : n === 3 ? '1-1-1' : '1-1';
    }

    function parts(id) { return LAYOUTS[layoutOf(id, 2)].slice(); }

    function count(id) { return parts(id).length; }

    function widthKind(id, i) {
        const p = parts(id);
        if (p.every(x => x === p[0])) return '';
        const v = p[i];
        return v === Math.max(...p) ? 'wide' : 'narrow';
    }

    function merge(from, to) {
        const out = [];
        for (let i = to; i < from; i++) out.push({ from: i, to: to - 1 });
        return out;
    }

    function canPut(type, allowed) {
        return type !== 'columns' && Array.isArray(allowed) && allowed.includes(type);
    }

    function data(layout, stack, columns) {
        const id = layoutOf(layout, columns.length);
        const out = { type: 'columns', layout: id };
        if (stack === 'reverse' && count(id) === 2) out.stack = 'reverse';
        out.columns = columns.map(blocks => ({ blocks }));
        return out;
    }

    function plural(n, i18n) {
        // Czech: 1 / 2–4 / 0, 5+ ; English uses one and few = many.
        const key = n === 1 ? 'one' : (n >= 2 && n <= 4 ? 'few' : 'many');
        return String((i18n && i18n[key]) || '%d').replace('%d', n);
    }

    function label(id, i18n) {
        const p = parts(id);
        if (p.length > 2) return String((i18n && i18n.equal) || '%d').replace('%d', p.length);
        return p.join(' : ');
    }

    function summary(id, blocks, i18n) {
        return label(id, i18n) + ' · ' + plural(blocks, i18n);
    }

    function unwrapOrder(columns) {
        return columns.reduce((all, col) => all.concat(col), []);
    }

    window.Station0Columns = {
        LAYOUTS, layoutOf, parts, count, widthKind, merge, canPut, data, plural, label, summary, unwrapOrder,
    };
})();
