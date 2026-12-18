// node --test tests/js — the shared Markdown editor toolbar of
// admin/assets/markdown-field.js (run by tests/Admin/MarkdownFieldJsTest.php
// when a `node` binary is around): toolbars per format, heading levels and
// the heading picker on a minimal DOM.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';

const window = {};
vm.runInNewContext(readFileSync(new URL('../../admin/assets/markdown-field.js', import.meta.url), 'utf8'), { window });
const { toolbar, toolsOf, TOOLS, levelOfLine, lineWithLevel, labelOf, moveIndex, headingPicker, LEVELS, I18N } = window.Station0Markdown._pure;

// ── A DOM just big enough for the picker ─────────────────────────────────
class El {
    constructor(doc, tag) {
        this.ownerDocument = doc; this.tagName = tag.toUpperCase(); this.children = []; this.parent = null;
        this.attrs = {}; this.dataset = {}; this.hidden = false; this.listeners = {}; this.textContent = '';
        this.className = '';
        const self = this;
        this.classList = {
            add: c => { if (!self.classList.contains(c)) self.className = (self.className + ' ' + c).trim(); },
            remove: c => { self.className = self.className.split(' ').filter(x => x !== c).join(' '); },
            toggle: (c, on) => { (on ?? !self.classList.contains(c)) ? self.classList.add(c) : self.classList.remove(c); },
            contains: c => self.className.split(' ').includes(c)
        };
    }
    setAttribute(k, v) { this.attrs[k] = String(v); }
    getAttribute(k) { return k in this.attrs ? this.attrs[k] : null; }
    appendChild(c) { c.parent = this; this.children.push(c); return c; }
    contains(n) { for (; n; n = n.parent) if (n === this) return true; return false; }
    addEventListener(t, fn) { (this.listeners[t] ||= []).push(fn); }
    focus() { this.ownerDocument.activeElement = this; }
    fire(type, props = {}) {
        let prevented = false;
        const e = { type, target: this, ...props, preventDefault() { prevented = true; }, stopPropagation() { this.stopped = true; } };
        for (let n = this; n && !e.stopped; n = n.parent) (n.listeners[type] || []).forEach(fn => fn(e));
        if (!e.stopped) (this.ownerDocument.listeners[type] || []).forEach(fn => fn(e));
        return prevented;
    }
}
function makeDoc() {
    const doc = { activeElement: null, listeners: {}, addEventListener(t, fn) { (this.listeners[t] ||= []).push(fn); } };
    doc.createElement = tag => new El(doc, tag);
    return doc;
}
function makePicker(start = 0) {
    const doc = makeDoc();
    const applied = [];
    let level = start;
    const p = headingPicker(doc, I18N, { current: () => level, apply: l => { applied.push(l); level = l; } });
    return { doc, p, applied, setLevel: l => { level = l; } };
}

// ── Toolbars per format ──────────────────────────────────────────────────
test('full: heading picker first, blockquote, no image unless images are on', () => {
    const full = toolbar('full');
    assert.equal(full[0][0], 'heading');
    assert.deepEqual(Array.from(full[1]), ['hr', 'quote']);
    assert.ok(!full.flat().includes('image'));
    const withImages = toolbar('full', true).flat();
    assert.equal(withImages.indexOf('image'), withImages.indexOf('link') - 1, 'image before link');
});

test('basic and inline follow the field format', () => {
    const basic = toolbar('basic').flat();
    assert.ok(!basic.includes('heading'));
    assert.ok(basic.includes('quote') && basic.includes('ul') && basic.includes('link') && basic.includes('code'));
    assert.deepEqual(Array.from(toolbar('inline').flat()), ['bold', 'italic', 'strike', 'code', 'link']);
    assert.ok(!toolbar('inline', true).flat().includes('image'), 'images only in full');
    assert.ok(!toolbar('basic', true).flat().includes('image'));
    assert.deepEqual(toolbar('nonsense'), toolbar('full'), 'unknown ⇒ full');
});

test('tools narrow the toolbar and drop empty groups', () => {
    assert.deepEqual(JSON.parse(JSON.stringify(toolbar('inline', false, ['bold', 'italic', 'link']))), [['bold', 'italic'], ['link']]);
    assert.deepEqual(JSON.parse(JSON.stringify(toolbar('inline', false, 'link bold'))), [['bold'], ['link']], 'a string list');
    assert.deepEqual(JSON.parse(JSON.stringify(toolbar('inline', false, ['heading', 'table', 'bold']))), [['bold']], 'never widens');
    assert.deepEqual(toolbar('full', false, ['nope']), toolbar('full'), 'nothing valid = no option');
    const mag = toolbar('full', false, ['heading', 'bold', 'italic', 'link', 'quote', 'ul', 'ol']);
    assert.deepEqual(JSON.parse(JSON.stringify(mag)), [['heading', 'bold', 'italic'], ['quote'], ['ul', 'ol'], ['link']]);
    assert.ok(!toolbar('full', true, ['bold', 'link']).flat().includes('image'), 'image must be listed');
    assert.ok(toolbar('full', true, ['bold', 'image', 'link']).flat().includes('image'));
    assert.equal(toolsOf(['Bold', 'x', 'bold']).join(), 'bold');
    assert.equal(toolsOf(null), null);
    assert.equal(TOOLS.length, 16);
});

test('toolbar() returns a copy', () => {
    toolbar('inline')[0].push('x');
    assert.ok(!toolbar('inline')[0].includes('x'));
});

// ── Heading levels ───────────────────────────────────────────────────────
test('heading level of a Markdown line', () => {
    assert.equal(levelOfLine('## Title'), 2);
    assert.equal(levelOfLine('#### x'), 4);
    assert.equal(levelOfLine('#hashtag'), 0);
    assert.equal(levelOfLine('Text'), 0);
    assert.equal(levelOfLine(undefined), 0);
});

test('a line rewritten to another level', () => {
    assert.equal(lineWithLevel('## Title', 0), 'Title');
    assert.equal(lineWithLevel('Title', 3), '### Title');
    assert.equal(lineWithLevel('#### Title', 2), '## Title');
});

test('menu levels: paragraph and headings 2–4, no H1', () => {
    assert.deepEqual(Array.from(LEVELS), [0, 2, 3, 4]);
    assert.equal(labelOf(0, I18N), 'Paragraph');
    assert.equal(labelOf(3, { ...I18N, heading: 'Nadpis %d' }), 'Nadpis 3');
});

test('arrow keys wrap around the menu', () => {
    assert.equal(moveIndex(3, 'ArrowDown', 4), 0);
    assert.equal(moveIndex(0, 'ArrowUp', 4), 3);
    assert.equal(moveIndex(2, 'Home', 4), 0);
    assert.equal(moveIndex(1, 'End', 4), 3);
});

// ── Heading picker ───────────────────────────────────────────────────────
test('the picker is an accessible menu button', () => {
    const { p } = makePicker();
    assert.equal(p.button.getAttribute('aria-haspopup'), 'menu');
    assert.equal(p.button.getAttribute('aria-expanded'), 'false');
    assert.equal(p.menu.getAttribute('role'), 'menu');
    assert.equal(p.menu.hidden, true);
    assert.deepEqual(Array.from(p.items.map(i => i.getAttribute('role'))), ['menuitemradio', 'menuitemradio', 'menuitemradio', 'menuitemradio']);
    assert.deepEqual(Array.from(p.items.map(i => i.children[1].textContent)), ['', '##', '###', '####'], 'Markdown marker as a hint');
    assert.deepEqual(Array.from(p.items.map(i => i.children[0].className)), [
        'md-heading-sample md-heading-sample--p', 'md-heading-sample md-heading-sample--h2',
        'md-heading-sample md-heading-sample--h3', 'md-heading-sample md-heading-sample--h4']);
});

test('opening checks the current level and focuses it', () => {
    const { doc, p } = makePicker(3);
    p.button.fire('click');
    assert.equal(p.button.getAttribute('aria-expanded'), 'true');
    assert.equal(p.menu.hidden, false);
    assert.deepEqual(Array.from(p.items.map(i => i.getAttribute('aria-checked'))), ['false', 'false', 'true', 'false']);
    assert.equal(doc.activeElement, p.items[2]);
    assert.equal(p.button.children[0].textContent, 'Heading 3');
});

test('arrows move, Escape closes and returns to the button', () => {
    const { doc, p } = makePicker(0);
    p.button.fire('click');
    assert.equal(doc.activeElement, p.items[0]);
    p.menu.fire('keydown', { key: 'ArrowDown' });
    assert.equal(doc.activeElement, p.items[1]);
    p.menu.fire('keydown', { key: 'ArrowUp' });
    p.menu.fire('keydown', { key: 'ArrowUp' });
    assert.equal(doc.activeElement, p.items[3], 'wraps');
    p.menu.fire('keydown', { key: 'Escape' });
    assert.equal(p.menu.hidden, true);
    assert.equal(p.button.getAttribute('aria-expanded'), 'false');
    assert.equal(doc.activeElement, p.button);
});

test('ArrowDown on the button opens the menu', () => {
    const { doc, p } = makePicker(0);
    p.button.fire('keydown', { key: 'ArrowDown' });
    assert.equal(p.menu.hidden, false);
    assert.equal(doc.activeElement, p.items[0]);
});

test('picking an item applies the level and shows it', () => {
    const { p, applied } = makePicker(0);
    p.button.fire('click');
    p.items[1].fire('click');
    assert.deepEqual(applied, [2]);
    assert.equal(p.menu.hidden, true);
    assert.equal(p.button.children[0].textContent, 'Heading 2');
    assert.ok(p.button.classList.contains('is-heading'));
    p.button.fire('click');
    p.items[0].fire('click');
    assert.deepEqual(applied, [2, 0]);
    assert.equal(p.button.children[0].textContent, 'Paragraph');
    assert.ok(!p.button.classList.contains('is-heading'));
});

test('mousedown on the picker keeps the editor focus', () => {
    const { p } = makePicker(0);
    assert.equal(p.button.fire('mousedown'), true, 'default prevented');
});
