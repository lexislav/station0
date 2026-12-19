// node --test tests/js/chips.test.mjs — the type-ahead picker of
// admin/assets/chips.js (multiple select), run by tests/Admin/ChipsJsTest.php
// when `node` exists: folding, filtering, the keyboard state machine and
// adding / removing chips. The DOM layer is checked in a browser (PR).
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';

const window = {};
const document = { readyState: 'complete', addEventListener() {}, querySelectorAll: () => [], body: null };
vm.runInNewContext(readFileSync(new URL('../../admin/assets/chips.js', import.meta.url), 'utf8'),
    { window, document, Event: class {}, setTimeout, clearTimeout, Set });
const { fold, matches, filter, move, Picker } = window.Station0Chips._pure;
const plain = v => JSON.parse(JSON.stringify(v));

const OPTIONS = [
    { value: 'film', label: 'Film', group: 'Arts' },
    { value: 'divadlo', label: 'Divadlo', group: 'Arts' },
    { value: 'hudba', label: 'Hudba a zpěv', group: 'Arts' },
    { value: 'zdravi', label: 'Zdraví', group: 'Life' },
    { value: 'cestovani', label: 'Cestování', group: 'Life' },
    { value: 'ceska', label: 'Česká kuchyně', group: 'Life' },
];
const values = list => plain(list.map(o => o.value));

test('fold: case and diacritics ignored, Czech and a few non-decomposing letters', () => {
    assert.equal(fold('Žluťoučký  KŮŇ'), 'zlutoucky kun');
    assert.equal(fold('Łódź'), 'lodz');
    assert.equal(fold('Straße'), 'strasse');
    assert.equal(fold(null), '');
});

test('matches: every typed word, in any order', () => {
    assert.ok(matches('Česká kuchyně', 'ces'));
    assert.ok(matches('Česká kuchyně', 'KUCH česk'));
    assert.ok(!matches('Česká kuchyně', 'kuchyne x'));
    assert.ok(matches('anything', '  '));
});

test('filter: picked options are left out, order and groups kept', () => {
    assert.deepEqual(values(filter(OPTIONS, ['divadlo'], '')), ['film', 'hudba', 'zdravi', 'cestovani', 'ceska']);
    assert.deepEqual(values(filter(OPTIONS, [], 'zdrav')), ['zdravi']);
    assert.deepEqual(values(filter(OPTIONS, [], 'xyz')), []);
});

test('filter: labels starting with the query first, within their group', () => {
    // "c": Cestování, Česká start with it; "Hudba a zpěv" does not contain c … Divadlo neither.
    assert.deepEqual(values(filter(OPTIONS, [], 'c')), ['cestovani', 'ceska']);
    // "a": Arts group: Divadlo (contains), Hudba a zpěv (contains) — no label starts with a; Life: Zdraví, Cestování, Česká.
    assert.deepEqual(values(filter(OPTIONS, [], 'a')), ['divadlo', 'hudba', 'zdravi', 'cestovani', 'ceska']);
    const mixed = [{ value: 'x', label: 'Radio', group: '' }, { value: 'y', label: 'Divadlo', group: '' }];
    assert.deepEqual(values(filter(mixed, [], 'di')), ['y', 'x']);
});

test('move: arrows wrap, page keys clamp, nothing to move to = -1', () => {
    assert.equal(move(-1, 'ArrowDown', 3), 0);
    assert.equal(move(2, 'ArrowDown', 3), 0);
    assert.equal(move(0, 'ArrowUp', 3), 2);
    assert.equal(move(-1, 'ArrowUp', 3), 2);
    assert.equal(move(1, 'PageDown', 30), 11);
    assert.equal(move(25, 'PageDown', 30), 29);
    assert.equal(move(5, 'PageUp', 30), 0);
    assert.equal(move(0, 'ArrowDown', 0), -1);
});

function picker(picked = []) {
    const chips = [...picked];
    const p = new Picker(OPTIONS, () => chips);
    // What the DOM layer does with key() answers.
    p.press = (key, opts) => {
        const r = p.key(key, opts);
        if (r.add) { chips.push(r.add); p.added(); }
        if (r.removeLast) chips.pop();
        return r;
    };
    return { p, chips };
}

test('typing opens the list and highlights the first match', () => {
    const { p } = picker();
    assert.equal(p.open, false);
    p.type('ces');
    assert.equal(p.open, true);
    assert.equal(p.current().value, 'cestovani');
    p.type('');
    assert.equal(p.active, -1, 'no query: nothing highlighted until an arrow');
    p.type('qqq');
    assert.equal(p.current(), null);
});

test('arrows open a closed list (↓ first, ↑ last), Alt+↓ opens without a highlight', () => {
    let { p } = picker();
    p.press('ArrowDown');
    assert.ok(p.open);
    assert.equal(p.current().value, 'film');
    p.press('ArrowDown');
    assert.equal(p.current().value, 'divadlo');
    p.press('ArrowUp');
    p.press('ArrowUp');
    assert.equal(p.current().value, 'ceska', 'wraps to the end');

    ({ p } = picker());
    p.press('ArrowUp');
    assert.equal(p.current().value, 'ceska');

    ({ p } = picker());
    p.press('ArrowDown', { alt: true });
    assert.ok(p.open);
    assert.equal(p.current(), null);
    p.press('ArrowUp', { alt: true });
    assert.equal(p.open, false, 'Alt+↑ closes');
});

test('Enter adds the highlighted option, clears the query, keeps the list open', () => {
    const { p, chips } = picker(['film']);
    p.type('zpev');
    const r = p.press('Enter');
    assert.equal(r.add, 'hudba');
    assert.deepEqual(chips, ['film', 'hudba']);
    assert.equal(p.query, '');
    assert.ok(p.open);
    assert.ok(!values(p.items()).includes('hudba'), 'no longer offered');
    assert.equal(p.current().value, 'divadlo', 'highlight stays at the same position');
});

test('Enter never submits the form, also with nothing highlighted', () => {
    const { p, chips } = picker();
    assert.deepEqual(plain(p.press('Enter')), { handled: true });
    p.type('nothing here');
    assert.deepEqual(plain(p.press('Enter')), { handled: true });
    assert.deepEqual(chips, []);
});

test('Esc closes, then clears the text, then lets the key go (dialogs)', () => {
    const { p } = picker();
    p.type('fi');
    assert.equal(p.press('Escape').handled, true);
    assert.equal(p.open, false);
    assert.equal(p.query, 'fi');
    assert.deepEqual(plain(p.press('Escape')), { handled: true, clear: true });
    assert.equal(p.query, '');
    assert.equal(p.press('Escape').handled, false);
});

test('Backspace in the empty input removes the last chip, not while typing', () => {
    const { p, chips } = picker(['film', 'zdravi']);
    p.type('a');
    assert.equal(p.press('Backspace').handled, false, 'deletes a typed character');
    p.type('');
    assert.equal(p.press('Backspace').removeLast, true);
    assert.deepEqual(chips, ['film']);
    assert.ok(values(p.items()).includes('zdravi'), 'offered again');
    p.press('Backspace');
    assert.deepEqual(chips, []);
    assert.equal(p.press('Backspace').handled, false, 'nothing left to remove');
});

test('Tab closes without picking; other keys are left to the input', () => {
    const { p, chips } = picker();
    p.type('film');
    assert.equal(p.press('Tab').handled, false);
    assert.equal(p.open, false);
    assert.deepEqual(chips, []);
    assert.equal(p.press('a').handled, false);
    assert.equal(p.press('PageDown').handled, false, 'closed: page keys scroll the page');
});

test('chips removed from outside (×) are offered again', () => {
    const { p, chips } = picker(['film', 'divadlo']);
    p.show();
    assert.ok(!values(p.items()).includes('film'));
    chips.splice(0, 1);
    assert.equal(values(p.items())[0], 'film');
});

test('every option picked: an open list is empty and Enter adds nothing', () => {
    const { p } = picker(OPTIONS.map(o => o.value));
    p.press('ArrowDown');
    assert.ok(p.open);
    assert.equal(p.items().length, 0);
    assert.equal(p.press('Enter').add, undefined);
});
