// node --test tests/js/image-field.test.mjs — pure helpers of admin/assets/image-field.js
// (run by tests/Admin/ImageFieldJsTest.php when `node` exists). The DOM part is
// covered by the browser check in the PR; here: URL resolution and the meta line.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';

const window = {};
const document = { addEventListener() {} };
vm.runInNewContext(readFileSync(new URL('../../admin/assets/image-field.js', import.meta.url), 'utf8'),
    { window, document, Promise, Math, String, parseInt, Array, Event: class {} });
const F = window.Station0ImageField;
const { resolveUrl, metaText, isImageFile } = F._pure;

test('a bare name resolves under the media folder', () => {
    assert.equal(resolveUrl('hero.jpg', '/media/about'), '/media/about/hero.jpg');
    assert.equal(resolveUrl(' hero.jpg ', '/media/about/'), '/media/about/hero.jpg');
    assert.equal(resolveUrl('hero.jpg', '/media/~'), '/media/~/hero.jpg');
});

test('absolute and external values stay as they are; unsaved owner = no URL', () => {
    assert.equal(resolveUrl('/media/other/x.png', '/media/about'), '/media/other/x.png');
    assert.equal(resolveUrl('https://cdn.example.test/a.jpg', '/media/about'), 'https://cdn.example.test/a.jpg');
    assert.equal(resolveUrl('hero.jpg', ''), '');
    assert.equal(resolveUrl('', '/media/about'), '');
});

test('meta line: dimensions and size when known (same units as upload.js / ByteSize)', () => {
    assert.equal(metaText(1600, 1000, 58000), '1600 × 1000 px · 57 kB');
    assert.equal(metaText(0, 0, 3 * 1048576), '3 MB');
    assert.equal(metaText(800, 600, 0), '800 × 600 px');
    assert.equal(metaText(0, 0, 0), '');
});

test('image files by type or .svg name', () => {
    assert.ok(isImageFile({ name: 'a.png', type: 'image/png' }));
    assert.ok(isImageFile({ name: 'logo.SVG', type: '' }));
    assert.ok(!isImageFile({ name: 'doc.pdf', type: 'application/pdf' }));
    assert.ok(!isImageFile(null));
});

test('init is idempotent and keeps strings when only upload is passed', () => {
    let calls = 0;
    const doc = { addEventListener() { calls++; } };
    const w = {};
    vm.runInNewContext(readFileSync(new URL('../../admin/assets/image-field.js', import.meta.url), 'utf8'),
        { window: w, document: doc, Promise, Math, String, parseInt, Array, Event: class {} });
    w.Station0ImageField.init({ i18n: { close: 'Zavřít' } });
    const after = calls;
    w.Station0ImageField.init({ upload: () => null });
    assert.equal(calls, after, 'listeners added once');
});
