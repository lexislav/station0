// node --test tests/js — pure helpers of admin/assets/paste.js (run by
// tests/Admin/PasteJsTest.php when a `node` binary is around).
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';

const window = {};
vm.runInNewContext(readFileSync(new URL('../../admin/assets/paste.js', import.meta.url), 'utf8'), { window });
const { separated, messages } = window.Station0Paste._pure;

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
