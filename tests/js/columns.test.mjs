// node --test tests/js — admin/assets/columns.js (run by
// tests/Admin/ColumnsJsTest.php when a `node` binary is around): the rules of
// the Layout block's builder UI (0.60).
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';

const window = {};
vm.runInNewContext(readFileSync(new URL('../../admin/assets/columns.js', import.meta.url), 'utf8'), { window });
const C = window.Station0Columns;
// Values made in the vm context have its own prototypes: compare as JSON.
const same = (a, b) => assert.deepEqual(JSON.parse(JSON.stringify(a)), b);
const CS = { one: '%d blok', few: '%d bloky', many: '%d bloků', equal: '%d stejné' };

test('known layouts, unknown ones fall back by the column count', () => {
    same(C.parts('1-2'), [1, 2]);
    assert.equal(C.count('1-1-1-1'), 4);
    assert.equal(C.layoutOf('3-1', 3), '1-1-1');
    assert.equal(C.layoutOf('', 5), '1-1-1-1');
    assert.equal(C.layoutOf(undefined, 1), '1-1');
    same(C.parts('nope'), [1, 1]);
});

test('column width labels only for unequal layouts', () => {
    assert.equal(C.widthKind('1-2', 0), 'narrow');
    assert.equal(C.widthKind('1-2', 1), 'wide');
    assert.equal(C.widthKind('2-1', 0), 'wide');
    assert.equal(C.widthKind('1-1-1', 2), '');
});

test('fewer columns move the dropped columns into the last kept one', () => {
    same(C.merge(3, 2), [{ from: 2, to: 1 }]);
    same(C.merge(4, 2), [{ from: 2, to: 1 }, { from: 3, to: 1 }]);
    same(C.merge(2, 3), []);
});

test('a column takes allowed types, never a layout', () => {
    assert.equal(C.canPut('text', ['text', 'image']), true);
    assert.equal(C.canPut('gallery', ['text', 'image']), false);
    assert.equal(C.canPut('columns', ['columns', 'text']), false);
    assert.equal(C.canPut('text', undefined), false);
});

test('stored data: stack only for two columns', () => {
    same(C.data('1-2', 'reverse', [[{ type: 'text' }], []]),
        { type: 'columns', layout: '1-2', stack: 'reverse', columns: [{ blocks: [{ type: 'text' }] }, { blocks: [] }] });
    same(C.data('1-1-1', 'reverse', [[], [], []]),
        { type: 'columns', layout: '1-1-1', columns: [{ blocks: [] }, { blocks: [] }, { blocks: [] }] });
    assert.equal(C.data('1-1', '', [[], []]).stack, undefined);
});

test('summary and Czech plurals', () => {
    assert.equal(C.summary('1-2', 3, CS), '1 : 2 · 3 bloky');
    assert.equal(C.summary('1-1-1', 1, CS), '3 stejné · 1 blok');
    assert.equal(C.plural(0, CS), '0 bloků');
    assert.equal(C.plural(5, CS), '5 bloků');
});

test('a removed layout keeps its blocks column after column', () => {
    same(C.unwrapOrder([['a', 'b'], ['c'], []]), ['a', 'b', 'c']);
});
