// node --test tests/js — pure helpers of admin/assets/paste.js (run by
// tests/Admin/PasteJsTest.php when a `node` binary is around).
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';

const window = {};
vm.runInNewContext(readFileSync(new URL('../../admin/assets/paste.js', import.meta.url), 'utf8'), { window });
vm.runInNewContext(readFileSync(new URL('../../admin/assets/paste-blocks.js', import.meta.url), 'utf8'), { window });
const { separated, messages, remoteUrls, replaceUrls } = window.Station0Paste._pure;
const { plan } = window.Station0PasteBlocks._pure;

test('inline text goes into the sentence as it is', () => {
    assert.equal(separated('**bold** word', 'Before ', '', ' after'), '**bold** word');
});

test('blocks get blank lines around them in Markdown source', () => {
    assert.equal(separated('# H\n\ntext', 'Some text', '', ''), '\n\n# H\n\ntext');
    assert.equal(separated('- a\n- b', '', '| x | y |', ''), '\n- a\n- b');
    assert.equal(separated('## Only heading', '', '', 'rest of line'), '## Only heading\n\n');
    assert.equal(separated('a\nb', '', '', ''), 'a\nb');
});

test('notices list what happened to images', () => {
    const i18n = { stored: '{n} saved', remote: '{n} remote', failed: '{n} failed' };
    assert.deepEqual(Array.from(messages({ stored: 2, failed: 0, unsaved: 1, dropped: 0, remote: 3 }, i18n)), ["2 saved", "3 remote"]);
});

test('a field without images says how many it left out', () => {
    const i18n = { skipped: '{n} left out' };
    assert.deepEqual(Array.from(messages({ stored: 0, failed: 0, unsaved: 0, dropped: 0, remote: 0, skipped: 2 }, i18n)), ["2 left out"]);
});

test('remote image URLs of pasted Markdown, once each, links left alone', () => {
    const md = '![a](https://lh3.googleusercontent.com/docsz/x) [link](https://x.example/p.png)\n\n'
        + '![b \\] c](http://cdn.example/b.jpg) ![](team.jpg) ![again](https://lh3.googleusercontent.com/docsz/x)';
    assert.deepEqual(Array.from(remoteUrls(md)), ['https://lh3.googleusercontent.com/docsz/x', 'http://cdn.example/b.jpg']);
});

test('imported images replace their URLs in the Markdown', () => {
    const md = 'x ![a](https://a.example/1.png) ![b](https://a.example/1.png) ![c](https://a.example/2.png) [l](https://a.example/1.png-not)';
    assert.equal(replaceUrls(md, { 'https://a.example/1.png': 'pasted-image.png' }),
        'x ![a](pasted-image.png) ![b](pasted-image.png) ![c](https://a.example/2.png) [l](https://a.example/1.png-not)');
});

test('split plan: text blocks, one list block per image run, or one block per image', () => {
    const segs = [
        { kind: 'text', markdown: 'Intro' },
        { kind: 'images', items: [{ file: 'a.png', alt: 'A' }, { file: 'b.png' }, { file: null }] },
        { kind: 'text', markdown: '  ' },
        { kind: 'text', markdown: 'End' },
    ];
    assert.deepEqual(JSON.parse(JSON.stringify(plan(segs, { type: 'gallery', list: 'images', src: 'src' }))), [
        { type: 'text', markdown: 'Intro' },
        { type: 'gallery', items: [{ file: 'a.png', alt: 'A' }, { file: 'b.png' }] },
        { type: 'text', markdown: 'End' },
    ]);
    assert.deepEqual(Array.from(plan(segs, { type: 'figure', list: null, src: 'photo' }), b => b.type), ['text', 'figure', 'figure', 'text']);
});
