// node --test tests/js — admin/assets/block-split.js (run by
// tests/Admin/BlockSplitJsTest.php when a `node` binary is around): where a
// text block splits at the cursor, and the blocks put at its place.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';

const window = {};
vm.runInNewContext(readFileSync(new URL('../../admin/assets/block-split.js', import.meta.url), 'utf8'), { window });
const { split, apply, mark } = window.Station0BlockSplit;
const M = 'SZEROSPLITABC123X';
const cut = (md) => split(md, M);

test('splits after the line of text that holds the cursor', () => {
    const r = cut(`First para.\n\nSecond ${M}para\ngoes on.\n\nThird.`);
    assert.equal(r.before, 'First para.\n\nSecond para');
    assert.equal(r.after, 'goes on.\n\nThird.');
    assert.equal(r.atStart, false);
    assert.equal(r.original, 'First para.\n\nSecond para\ngoes on.\n\nThird.');
    const end = cut(`One\ntwo ${M}line\n\nThree.`);
    assert.deepEqual([end.before, end.after], ['One\ntwo line', 'Three.']);
});

test('cursor at the start of a block inserts before it', () => {
    const r = cut(`One.\n\n${M}Two.\n\nThree.`);
    assert.deepEqual([r.before, r.after, r.atStart], ['One.', 'Two.\n\nThree.', true]);
});

test('heading and list markers count as the start', () => {
    assert.equal(cut(`A\n\n## ${M}Title\n\nB`).after, '## Title\n\nB');
    assert.equal(cut(`A\n\n- ${M}item\n- two`).after, '- item\n- two');
    assert.equal(cut(`A\n\n> ${M}quote`).after, '> quote');
});

test('a list, a loose list item and a table stay whole', () => {
    const list = `- one\n- t${M}wo\n\n  more of two\n- three\n\nAfter.`;
    assert.deepEqual([cut(list).before, cut(list).after], ['- one\n- two\n\n  more of two\n- three', 'After.']);
    const table = `| a | b |\n| --- | --- |\n| 1 | 2${M} |\n\nEnd`;
    assert.equal(cut(table).after, 'End');
    const quote = `> one\n> t${M}wo\n\nEnd`;
    assert.deepEqual([cut(quote).before, cut(quote).after], ['> one\n> two', 'End']);
});

test('a code fence with blank lines stays whole', () => {
    const md = `Intro\n\n\`\`\`js\nconst a = 1;\n\nconst b${M} = 2;\n\`\`\`\n\nOutro`;
    const r = cut(md);
    assert.equal(r.before, 'Intro\n\n```js\nconst a = 1;\n\nconst b = 2;\n```');
    assert.equal(r.after, 'Outro');
});

test('cursor at the very start / end and on an empty paragraph', () => {
    assert.deepEqual([cut(`${M}Only.`).before, cut(`${M}Only.`).after], ['', 'Only.']);
    assert.deepEqual([cut(`Only.${M}`).before, cut(`Only.${M}`).after], ['Only.', '']);
    const r = cut(`One.\n\n${M}\n\nTwo.`);
    assert.deepEqual([r.before, r.after], ['One.', 'Two.']);
    assert.equal(cut('no marker'), null);
});

// ── apply() on a fake builder ────────────────────────────────────────────
function builder(md) {
    const list = [];
    const eds = new Map();
    const el = type => {
        const e = { type, before(x) { move(x, list.indexOf(this)); }, after(x) { move(x, list.indexOf(this) + 1); } };
        eds.set(e, { md: '', setMarkdown(v) { this.md = v; }, getMarkdown() { return this.md; } });
        return e;
    };
    const move = (x, i) => {
        const from = list.indexOf(x);
        if (from >= 0) { list.splice(from, 1); if (from < i) i--; }
        list.splice(i, 0, x);
    };
    const anchor = el('text');
    eds.get(anchor).md = md;
    list.push(anchor);
    const api = {
        addBlock: t => { const e = el(t); list.push(e); return e; },
        removeBlock: e => list.splice(list.indexOf(e), 1),
        editorOf: e => (e.type === 'text' ? eds.get(e) : null),
        done: () => { api.dones++; },
        dones: 0
    };
    const view = () => list.map(e => (e.type === 'text' ? 'text:' + eds.get(e).md : e.type));
    return { anchor, api, view };
}

test('apply puts the block between the two parts and undoes it', () => {
    const md = `A\n\nB${M}\n\nC`;
    const b = builder(md);
    const res = apply(b.anchor, 'image', { markdown: md, marker: M }, b.api);
    assert.deepEqual(b.view(), ['text:A\n\nB', 'image', 'text:C']);
    assert.equal(res.inserted.type, 'image');
    res.undo();
    assert.deepEqual(b.view(), ['text:A\n\nB\n\nC']);
});

test('apply at the start / end adds no empty text block', () => {
    let md = `${M}A\n\nB`;
    let b = builder(md);
    apply(b.anchor, 'video', { markdown: md, marker: M }, b.api);
    assert.deepEqual(b.view(), ['video', 'text:A\n\nB']);
    md = `A\n\nB${M}`;
    b = builder(md);
    apply(b.anchor, 'video', { markdown: md, marker: M }, b.api);
    assert.deepEqual(b.view(), ['text:A\n\nB', 'video']);
});

test('Text only splits', () => {
    const md = `A${M}\n\nB`;
    const b = builder(md);
    apply(b.anchor, 'text', { markdown: md, marker: M }, b.api);
    assert.deepEqual(b.view(), ['text:A', 'text:B']);
});

test('mark collapses the selection and inserts the marker', () => {
    const calls = [];
    const ed = {
        getSelection: () => [3, 7],
        setSelection: (a, b) => calls.push(['sel', a, b]),
        insertText: t => calls.push(['ins', t]),
        getMarkdown: () => 'md'
    };
    const r = mark(ed);
    assert.deepEqual(calls[0], ['sel', 7, 7]);
    assert.equal(calls[1][1], r.marker);
    assert.match(r.marker, /^SZEROSPLIT[A-Z0-9]+X$/);
});
