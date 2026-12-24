// node --test tests/js — lazy list-row editors of admin/assets/markdown-field.js
// (run by tests/Admin/MarkdownLazyJsTest.php when a `node` binary is around).
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';

const source = readFileSync(new URL('../../admin/assets/markdown-field.js', import.meta.url), 'utf8');

/** A tiny DOM: just what markdown-field.js touches. */
class El {
    constructor(tag, attrs = {}) {
        this.tagName = tag.toUpperCase(); this.attrs = { ...attrs }; this.children = []; this.parent = null;
        this.listeners = {}; this.value = attrs.value ?? ''; this.textContent = '';
        this.dataset = new Proxy({}, {
            get: (_, k) => this.attrs['data-' + String(k).replace(/[A-Z]/g, c => '-' + c.toLowerCase())],
        });
        const cls = new Set((attrs.class || '').split(/\s+/).filter(Boolean));
        this.classList = {
            add: c => cls.add(c), remove: c => cls.delete(c), contains: c => cls.has(c),
            toggle: (c, on) => (on ? cls.add(c) : cls.delete(c)),
        };
        this._cls = cls;
    }
    set className(v) { this._cls.clear(); v.split(/\s+/).filter(Boolean).forEach(c => this._cls.add(c)); }
    get firstChild() { return this.children[0] || null; }
    hasAttribute(n) { return n in this.attrs; }
    setAttribute(n, v) { this.attrs[n] = v; }
    appendChild(c) { c.parent = this; this.children.push(c); return c; }
    insertBefore(c, ref) { c.parent = this; const i = ref ? this.children.indexOf(ref) : -1; i < 0 ? this.children.push(c) : this.children.splice(i, 0, c); return c; }
    remove() { if (this.parent) this.parent.children.splice(this.parent.children.indexOf(this), 1); this.parent = null; }
    contains(o) { for (let n = o; n; n = n.parent) if (n === this) return true; return false; }
    addEventListener(t, f) { (this.listeners[t] ||= []).push(f); }
    dispatchEvent(e) { (this.listeners[e.type] || []).forEach(f => f(e)); return true; }
    fire(t) { this.dispatchEvent({ type: t }); }
    *all() { for (const c of this.children) { yield c; yield* c.all(); } }
    matches(sel) {
        if (sel === 'textarea') return this.tagName === 'TEXTAREA';
        if (sel.startsWith('.')) return this._cls.has(sel.slice(1));
        throw new Error('selector ' + sel);
    }
    querySelectorAll(sel) { return [...this.all()].filter(n => n.matches(sel)); }
    querySelector(sel) {
        if (sel.startsWith(':scope > ')) { const s = sel.slice(9); return this.children.find(n => n.matches(s)) || null; }
        return this.querySelectorAll(sel)[0] || null;
    }
}

function setup() {
    const created = [];
    class Editor {
        constructor(o) { this.o = o; this.md = o.initialValue; this.focused = false; this.destroyed = false; created.push(this); }
        // What hardBreaks() and pictures() hook into; the real thing: tests/js/browser/*.html
        convertor = { toWwConvertors: {}, toMdConvertors: { nodeTypeConvertors: {} } };
        wwEditor = {
            schema: { nodes: { paragraph: { spec: { parseDOM: [] } }, image: { spec: { parseDOM: [] } } }, cached: {} },
            view: { props: { nodeViews: {} }, setProps() {} },
        };
        getMarkdown() { return this.md; }
        setMarkdown(md) { this.md = md; }
        isMarkdownMode() { return false; }
        focus() { this.focused = true; }
        moveCursorToEnd(f) { this.atEnd = f; }
        destroy() { this.destroyed = true; }
        on() {}   // caretChange / changeMode / change (heading picker)
        type(md) { this.md = md; this.o.events.change(); }
    }
    const window = { toastui: { Editor } };
    const document = {
        createElement: tag => new El(tag),
        querySelectorAll: () => [],
        addEventListener() {},   // the heading picker closes its menu on outside clicks
    };
    vm.runInNewContext(source, { window, document, setTimeout, toastui: window.toastui, Event: class { constructor(t) { this.type = t; } } });
    return { md: window.Station0Markdown, created };
}

function row(value, attrs = {}) {
    const row = new El('div', { class: 'list-item' });
    const box = row.appendChild(new El('div', { class: 'md-field', 'data-format': 'basic', 'data-lazy': '', 'data-empty': 'Empty', 'data-edit': 'Edit', ...attrs }));
    const ta = box.appendChild(new El('textarea', { 'data-subfield': 'answer', hidden: '', value }));
    box.appendChild(new El('div', { class: 'md-editor' }));
    return { row, box, ta };
}

test('a lazy field shows a preview and builds no editor', () => {
    const { md, created } = setup();
    const { row: r, box } = row('**Bold** [link](/x) and ![pic](a.jpg)');
    md.init(r, {});
    md.init(r, {}); // twice: still one preview
    assert.equal(created.length, 0);
    const previews = box.querySelectorAll('.md-preview');
    assert.equal(previews.length, 1);
    assert.equal(previews[0].textContent, 'Bold link and pic');
    assert.equal(previews[0].title, 'Edit');
    assert.ok(box.classList.contains('is-lazy'));
});

test('an empty field says so', () => {
    const { md } = setup();
    const { row: r, box } = row('');
    md.init(r, {});
    const p = box.querySelector('.md-preview');
    assert.equal(p.textContent, 'Empty');
    assert.ok(p.classList.contains('is-empty'));
});

test('a press builds the editor once, with the format, and puts the caret in it', async () => {
    const { md, created } = setup();
    const { row: r, box, ta } = row('- a\n- b');
    md.init(r, { dark: () => true });
    const p = box.querySelector('.md-preview');
    let prevented = false;
    p.dispatchEvent({ type: 'mousedown', preventDefault: () => { prevented = true; } });
    p.fire('focus');
    assert.ok(prevented, 'the click moves no selection');
    assert.equal(created.length, 1);
    const ed = created[0];
    assert.equal(ed.md, '- a\n- b');
    assert.equal(ed.o.theme, 'dark');
    assert.deepEqual(JSON.parse(JSON.stringify(ed.o.toolbarItems)), JSON.parse(JSON.stringify(md.toolbar('basic'))));
    await new Promise(r => setTimeout(r));
    assert.equal(ed.atEnd, true, 'caret at the end, focused');
    assert.equal(box.querySelector('.md-preview'), null);
    assert.ok(box.classList.contains('is-ready'));
    assert.ok(!box.classList.contains('is-lazy'));
    // Typing writes the textarea and tells the form.
    let inputs = 0;
    ta.addEventListener('input', () => inputs++);
    ed.type('- a\n- c');
    assert.equal(ta.value, '- a\n- c');
    assert.equal(inputs, 1);
    // A later init() (new block, new row) leaves it alone.
    md.init(r, {});
    assert.equal(created.length, 1);
});

test('images only in full format with data-images', () => {
    const { md, created } = setup();
    const a = row('', { 'data-format': 'full', 'data-images': '' });
    md.init(a.row, {});
    md.activate(a.box);
    assert.ok(created[0].o.toolbarItems.flat().includes('image'), 'the image button');
});

test('destroy() of a removed row tears its editor down; a lazy one never had one', () => {
    const { md, created } = setup();
    const a = row('one'), b = row('two');
    md.init(a.row, {}); md.init(b.row, {});
    md.activate(a.box);
    md.destroy(a.row);
    md.destroy(b.row);
    assert.equal(created.length, 1);
    assert.ok(created[0].destroyed);
});

test('previewText strips Markdown, keeps escapes and shortens', () => {
    const { md } = setup();
    const t = md._pure.previewText;
    assert.equal(t('## Head\n\n> quote\n\n1. one\n- [x] done\n\n`code` ~~old~~ __u__'), 'Head quote one done code old u');
    assert.equal(t('2 \\* 3 \\_ok\\_'), '2 * 3 _ok_');
    assert.equal(t('<b>html</b> text'), 'html text');
    const long = t('word '.repeat(100), 30);
    assert.ok(long.length <= 30 && long.endsWith('…'), long);
});
