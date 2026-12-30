/*
 * Multiple select (`type: select`, `multiple: true`) — admin/templates/_multi_select.twig.
 *
 * .chip-select holds the picked values as .chip[data-value] (in pick order)
 * and a native <select class="chip-add"> offering the rest (the no-JS
 * picker). With JS the native select is hidden and a type-ahead combobox
 * (ARIA 1.2 combobox + listbox, `.chip-combo`) takes its place: typing
 * filters the options by folded label (case and diacritics ignored), option
 * groups stay as headings, ↓ / ↑ move, Enter adds, Esc closes, Backspace in
 * the empty input removes the last chip. A live region announces the number
 * of matches and every added / removed chip. The native select stays the
 * source of the options (and their labels).
 *
 * × (or Backspace / Delete on a focused chip button) removes a chip.
 * Collection forms post `name[]` hidden inputs inside the chips
 * (data-post-name); page and block forms read the chips with
 * Station0Chips.values().
 *
 * A single select with many options (`select[data-typeahead]`, set by the
 * server for options a plugin supplies) gets the same combobox: the native
 * select is hidden, keeps the value and fires its own `input` + `change`,
 * so everything that reads it goes on working. The input shows the chosen
 * label; typing filters, Enter / click chooses, Esc or leaving puts the label
 * back, emptying the text offers the empty choice.
 *
 * Delegated on document, and boxes added later (blocks) are enhanced by a
 * MutationObserver. Each change fires bubbling `input` + `change` events on
 * the .chip-select, so the editors' dirty tracking (Save enabled) sees it;
 * typing into the filter does not.
 */
(function () {
    'use strict';

    // ── Pure part (tests/js/chips.test.mjs) ──────────────────────────────
    const EXTRA = { 'ł': 'l', 'ø': 'o', 'đ': 'd', 'ß': 'ss', 'æ': 'ae', 'œ': 'oe', 'ı': 'i' };

    /** Lower case without diacritics, whitespace collapsed: "Žluťoučký  Kůň" → "zlutoucky kun". */
    function fold(s) {
        return String(s == null ? '' : s).normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase()
            .replace(/[łøđßæœı]/g, c => EXTRA[c]).replace(/\s+/g, ' ').trim();
    }

    /** Every word of the (folded) query occurs in the label, in any order. */
    function matches(label, query) {
        const q = fold(query);
        if (q === '') return true;
        const l = fold(label);
        return q.split(' ').every(w => l.includes(w));
    }

    /**
     * Options still on offer for a query, in their order: not picked, matching.
     * Labels starting with the query come first (within the same group).
     *
     * @param {{value: string, label: string, group: string}[]} options
     * @param {string[]} picked
     */
    function filter(options, picked, query) {
        const taken = new Set(picked);
        const q = fold(query);
        const left = options.filter(o => !taken.has(o.value) && matches(o.label, q));
        if (q === '') return left;
        const groups = [];
        left.forEach(o => { if (!groups.includes(o.group)) groups.push(o.group); });
        const starts = o => fold(o.label).startsWith(q) ? 0 : 1;
        return groups.flatMap(g => {
            const inGroup = left.filter(o => o.group === g);
            return inGroup.filter(o => starts(o) === 0).concat(inGroup.filter(o => starts(o) === 1));
        });
    }

    /** Next highlighted index for a key; -1 = none. Wraps around. */
    function move(index, key, count) {
        if (count <= 0) return -1;
        switch (key) {
            case 'ArrowDown': return index < 0 || index >= count - 1 ? 0 : index + 1;
            case 'ArrowUp': return index <= 0 ? count - 1 : index - 1;
            case 'PageDown': return Math.min(count - 1, Math.max(0, index) + 10);
            case 'PageUp': return Math.max(0, index - 10);
            default: return index;
        }
    }

    /**
     * The picker's state machine, without the DOM: query, open, highlighted
     * option. `picked()` reads the chips (they can change from outside: ×).
     * key() answers what the DOM layer should do: {handled, add, removeLast}.
     */
    class Picker {
        constructor(options, picked) {
            this.options = options;
            this.picked = picked;
            this.query = '';
            this.open = false;
            this.active = -1;
        }

        items() { return filter(this.options, this.picked(), this.query); }

        current() { return this.active >= 0 ? (this.items()[this.active] || null) : null; }

        /** Typing: filter, open, highlight the first match while there is a query. */
        type(query) {
            this.query = query;
            this.open = true;
            this.active = query.trim() !== '' && this.items().length ? 0 : -1;
        }

        show(active = -1) {
            this.open = true;
            const n = this.items().length;
            this.active = n ? (active < 0 ? -1 : Math.min(active, n - 1)) : -1;
        }

        close() { this.open = false; this.active = -1; }

        /** After a chip was added: empty query, list stays open, same position. */
        added() {
            this.query = '';
            const n = this.items().length;
            this.active = n ? Math.min(Math.max(this.active, 0), n - 1) : -1;
        }

        key(key, { alt = false } = {}) {
            const n = this.items().length;
            switch (key) {
                case 'ArrowDown':
                case 'ArrowUp':
                    if (!this.open) {
                        this.show();
                        if (!alt) this.active = key === 'ArrowDown' ? (n ? 0 : -1) : n - 1;
                    } else if (alt && key === 'ArrowUp') {
                        this.close();
                    } else {
                        this.active = move(this.active, key, n);
                    }
                    return { handled: true };
                case 'PageDown':
                case 'PageUp':
                    if (!this.open) return { handled: false };
                    this.active = move(this.active, key, n);
                    return { handled: true };
                case 'Enter': {
                    // Never submits the form from the picker.
                    const opt = this.open ? this.current() : null;
                    return opt ? { handled: true, add: opt.value } : { handled: true };
                }
                case 'Escape':
                    if (this.open) { this.close(); return { handled: true }; }
                    if (this.query !== '') { this.query = ''; return { handled: true, clear: true }; }
                    return { handled: false };
                case 'Backspace':
                    return this.query === '' && this.picked().length ? { handled: true, removeLast: true } : { handled: false };
                case 'Tab':
                    this.close();
                    return { handled: false };
                default:
                    return { handled: false };
            }
        }
    }

    // ── DOM ──────────────────────────────────────────────────────────────
    function changed(box) {
        box.dispatchEvent(new Event('input', { bubbles: true }));
        box.dispatchEvent(new Event('change', { bubbles: true }));
    }

    function nativeSelect(box) { return box.querySelector('select.chip-add'); }

    function optionFor(box, value) {
        const add = nativeSelect(box);
        if (!add) return null;
        return Array.from(add.options).find(o => o.value === value) || null;
    }

    function optionsOf(select, withEmpty = false) {
        return Array.from(select.options).filter(o => withEmpty || o.value !== '').map(o => ({
            value: o.value,
            label: o.textContent.trim(),
            group: o.parentElement && o.parentElement.tagName === 'OPTGROUP' ? o.parentElement.label : '',
        }));
    }

    function values(box) {
        return Array.from(box.querySelectorAll('.chip-list > .chip')).map(c => c.dataset.value);
    }

    function msg(box, key, arg) {
        return (box.dataset[key] || '').replace('%s', arg).replace('%d', arg);
    }

    function announce(box, text) {
        const live = box.querySelector('.chip-live');
        if (!live) return;
        // Same text twice is announced again only after a change.
        live.textContent = '';
        setTimeout(() => { live.textContent = text; }, 30);
    }

    function addChip(box, value) {
        if (value === '' || box.querySelector('.chip[data-value="' + CSS.escape(value) + '"]')) return;
        const opt = optionFor(box, value);
        const label = opt ? opt.textContent : value;
        const removeLabel = (box.dataset.removeLabel || 'Remove %s').replace('%s', label);

        const li = document.createElement('li');
        li.className = 'chip';
        li.dataset.value = value;
        const span = document.createElement('span');
        span.className = 'chip-label';
        span.textContent = label;
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'chip-remove';
        btn.textContent = '×';
        btn.setAttribute('aria-label', removeLabel);
        btn.title = removeLabel;
        li.append(span, btn);
        if (box.dataset.postName) {
            const input = document.createElement('input');
            input.type = 'hidden';
            input.name = box.dataset.postName + '[]';
            input.value = value;
            li.append(input);
        }
        box.querySelector('.chip-list').append(li);
        if (opt) { opt.hidden = true; opt.disabled = true; }
        // A publish check that marked this field (_required_fields.js.twig) is answered.
        const marked = box.closest('.req-missing');
        if (marked) {
            marked.classList.remove('req-missing');
            marked.querySelectorAll(':scope > .req-error').forEach(p => p.remove());
        }
        announce(box, msg(box, 'addedLabel', label));
        changed(box);
    }

    /** Removes a chip; `focusNext` keeps keyboard focus on the chips (× button), else it stays where it is. */
    function removeChip(chip, focusNext = true) {
        const box = chip.closest('.chip-select');
        const opt = optionFor(box, chip.dataset.value);
        if (opt) { opt.hidden = false; opt.disabled = false; }
        const label = chip.querySelector('.chip-label') ? chip.querySelector('.chip-label').textContent : chip.dataset.value;
        const next = chip.nextElementSibling || chip.previousElementSibling;
        chip.remove();
        if (focusNext) {
            const focus = next ? next.querySelector('.chip-remove') : (box.querySelector('.chip-input') || nativeSelect(box));
            if (focus) focus.focus();
        }
        announce(box, msg(box, 'removedLabel', label));
        if (box._chipPicker) box._chipPicker.render();
        changed(box);
    }

    let seq = 0;

    /** The ARIA combobox: `.chip-combo` > input + (hidden) listbox. */
    function buildCombo(id, label) {
        const combo = document.createElement('div');
        combo.className = 'chip-combo';
        const input = document.createElement('input');
        input.type = 'text';
        input.className = 'chip-input';
        input.setAttribute('role', 'combobox');
        input.setAttribute('aria-autocomplete', 'list');
        input.setAttribute('aria-expanded', 'false');
        input.setAttribute('aria-controls', id + '-list');
        input.setAttribute('aria-label', label);
        input.setAttribute('autocomplete', 'off');
        input.setAttribute('spellcheck', 'false');
        const list = document.createElement('div');
        list.className = 'chip-listbox';
        list.id = id + '-list';
        list.setAttribute('role', 'listbox');
        list.setAttribute('aria-label', label);
        list.hidden = true;
        combo.append(input, list);
        return { combo, input, list };
    }

    function liveRegion() {
        const live = document.createElement('div');
        live.className = 'chip-live visually-hidden';
        live.setAttribute('aria-live', 'polite');
        live.setAttribute('role', 'status');
        return live;
    }

    /**
     * Draws the picker's options under group headings. `none()` = the text of
     * an empty list; `selected` = the chosen value (single select; without it
     * aria-selected follows the highlighted option).
     */
    function drawList(picker, input, list, id, { none, selected }) {
        input.setAttribute('aria-expanded', picker.open ? 'true' : 'false');
        list.hidden = !picker.open;
        list.replaceChildren();
        if (!picker.open) { input.removeAttribute('aria-activedescendant'); return; }
        const items = picker.items();
        let group = null, holder = list, active = null;
        items.forEach((o, i) => {
            if (o.group !== group) {
                group = o.group;
                holder = list;
                if (group !== '') {
                    holder = document.createElement('div');
                    holder.setAttribute('role', 'group');
                    const head = document.createElement('div');
                    head.className = 'chip-group';
                    head.id = id + '-g' + i;
                    head.setAttribute('role', 'presentation');
                    head.textContent = group;
                    holder.setAttribute('aria-labelledby', head.id);
                    holder.append(head);
                    list.append(holder);
                }
            }
            const el = document.createElement('div');
            el.className = 'chip-option';
            el.id = id + '-o' + i;
            el.setAttribute('role', 'option');
            el.dataset.value = o.value;
            el.textContent = o.label;
            const on = i === picker.active;
            el.setAttribute('aria-selected', (selected === undefined ? on : o.value === selected) ? 'true' : 'false');
            if (on) { el.classList.add('is-active'); active = el; }
            holder.append(el);
        });
        if (!items.length) {
            const el = document.createElement('div');
            el.className = 'chip-none';
            el.textContent = none();
            list.append(el);
        }
        if (active) {
            input.setAttribute('aria-activedescendant', active.id);
            if (active.scrollIntoView) active.scrollIntoView({ block: 'nearest' });
        } else {
            input.removeAttribute('aria-activedescendant');
        }
    }

    /** Puts the type-ahead combobox in place of the native picker (once per box). */
    function enhance(box) {
        if (box._chipPicker || !box.isConnected) return;
        const select = nativeSelect(box);
        if (!select) return;
        const id = 'chip-' + (++seq);
        const picker = new Picker(optionsOf(select), () => values(box));

        const { combo, input, list } = buildCombo(id, select.getAttribute('aria-label') || '');
        if (select.id) { input.id = select.id; select.removeAttribute('id'); }
        input.placeholder = box.dataset.addLabel || '';
        const live = liveRegion();
        select.after(combo, live);
        select.hidden = true;
        select.tabIndex = -1;
        box.classList.add('is-enhanced');

        let countTimer = null;

        function render() {
            drawList(picker, input, list, id, {
                none: () => (picker.query.trim() === '' ? box.dataset.allLabel : box.dataset.noneLabel) || '',
            });
        }

        function announceCount() {
            clearTimeout(countTimer);
            countTimer = setTimeout(() => {
                if (!picker.open) return;
                const n = picker.items().length;
                announce(box, n ? msg(box, 'countLabel', String(n))
                    : (picker.query.trim() === '' ? box.dataset.allLabel : box.dataset.noneLabel) || '');
            }, 400);
        }

        function add(value) {
            addChip(box, value);
            picker.added();
            input.value = '';
            render();
        }

        input.addEventListener('input', e => {
            e.stopPropagation();        // filter text is not content: no dirty flag
            picker.type(input.value);
            render();
            announceCount();
        });
        input.addEventListener('change', e => e.stopPropagation());
        input.addEventListener('click', () => {
            if (picker.open) return;
            picker.show();
            render();
            announceCount();
        });
        input.addEventListener('keydown', e => {
            if (e.isComposing) return;
            const r = picker.key(e.key, { alt: e.altKey });
            if (!r.handled) { render(); return; }
            e.preventDefault();
            if (e.key === 'Escape') e.stopPropagation();   // a surrounding dialog stays open
            if (r.clear) input.value = '';
            if (r.add) { add(r.add); return; }
            if (r.removeLast) {
                const last = box.querySelector('.chip-list > .chip:last-child');
                if (last) removeChip(last, false);
            }
            render();
            if (e.key === 'ArrowDown' || e.key === 'ArrowUp') announceCount();
        });
        input.addEventListener('blur', () => {
            picker.close();
            picker.query = '';
            input.value = '';
            render();
        });
        // Keep the focus in the input while an option is clicked.
        list.addEventListener('mousedown', e => e.preventDefault());
        list.addEventListener('click', e => {
            const opt = e.target.closest('.chip-option');
            if (!opt) return;
            const i = picker.items().findIndex(o => o.value === opt.dataset.value);
            picker.active = i;
            add(opt.dataset.value);
            input.focus();
        });

        box._chipPicker = { render, input, picker };
    }

    /** Puts the combobox in place of a single native select, which keeps the value. */
    function enhanceSelect(select) {
        if (select._chipPicker || !select.isConnected) return;
        const id = 'chip-' + (++seq);
        const picker = new Picker(optionsOf(select, true), () => []);
        const field = select.closest('.field');
        const caption = field && field.querySelector('label');
        const { combo, input, list } = buildCombo(id, select.getAttribute('aria-label') || (caption ? caption.textContent.trim() : ''));
        combo.classList.add('chip-combo--single');
        const live = liveRegion();
        combo.append(live);
        select.after(combo);
        select.classList.add('is-enhanced');
        select.tabIndex = -1;
        input.disabled = select.disabled;
        let countTimer = null;

        const chosen = () => picker.options.findIndex(o => o.value === select.value);
        const render = () => drawList(picker, input, list, id, { none: () => select.dataset.noneLabel || '', selected: select.value });
        /** Closed: the text is the chosen option again. */
        function settle() {
            clearTimeout(countTimer);
            picker.close();
            picker.query = '';
            const o = picker.options[chosen()];
            input.value = o ? o.label : '';
            render();
            if (document.activeElement === input) input.select();   // typing starts a new search
        }
        function open() {
            if (picker.open) return;
            picker.query = '';
            picker.show(chosen());
            input.select();
            render();
        }
        function choose(value) {
            const changes = select.value !== value;
            select.value = value;
            settle();
            if (changes) changed(select);
        }

        input.addEventListener('input', e => {
            e.stopPropagation();        // filter text is not content
            picker.type(input.value);
            // Text deleted: Enter takes the empty choice.
            if (input.value.trim() === '' && picker.options.length && picker.options[0].value === '') picker.active = 0;
            render();
            clearTimeout(countTimer);
            countTimer = setTimeout(() => {
                const n = picker.items().length;
                live.textContent = n ? (select.dataset.countLabel || '').replace('%d', n) : select.dataset.noneLabel || '';
            }, 400);
        });
        input.addEventListener('change', e => e.stopPropagation());
        input.addEventListener('click', open);
        input.addEventListener('keydown', e => {
            if (e.isComposing) return;
            if (!picker.open) {
                if (e.key === 'ArrowDown' || e.key === 'ArrowUp') { e.preventDefault(); open(); }
                if (e.key === 'Enter') e.preventDefault();   // never submits the form
                return;
            }
            const r = picker.key(e.key, { alt: e.altKey });
            if (r.handled) e.preventDefault();
            if (e.key === 'Escape') e.stopPropagation();     // a surrounding dialog stays open
            if (r.add !== undefined) choose(r.add);
            else if (picker.open) render();
            else settle();
        });
        input.addEventListener('blur', settle);
        list.addEventListener('mousedown', e => e.preventDefault());
        list.addEventListener('click', e => {
            const opt = e.target.closest('.chip-option');
            if (opt) choose(opt.dataset.value);
        });
        select.addEventListener('change', () => { if (!picker.open) settle(); });

        select._chipPicker = { render, input, picker };
        settle();
    }

    function enhanceAll(root) {
        if (root.matches && root.matches('select[data-typeahead]')) enhanceSelect(root);
        if (root.querySelectorAll) root.querySelectorAll('select[data-typeahead]').forEach(enhanceSelect);
        if (root.matches && root.matches('.chip-select')) enhance(root);
        if (root.querySelectorAll) root.querySelectorAll('.chip-select').forEach(enhance);
    }

    // No-JS-shaped native picker (before enhance, or if it failed).
    document.addEventListener('change', e => {
        const add = e.target.closest && e.target.closest('.chip-select select.chip-add');
        if (!add) return;
        e.stopPropagation();
        const box = add.closest('.chip-select');
        const value = add.value;
        add.value = '';
        addChip(box, value);
    }, true);

    document.addEventListener('click', e => {
        const btn = e.target.closest && e.target.closest('.chip-select .chip-remove');
        if (!btn) return;
        e.preventDefault();
        if (btn.closest('[inert]')) return;
        removeChip(btn.closest('.chip'));
    });

    document.addEventListener('keydown', e => {
        if (e.key !== 'Backspace' && e.key !== 'Delete') return;
        const btn = e.target.closest && e.target.closest('.chip-select .chip-remove');
        if (btn) {
            e.preventDefault();
            removeChip(btn.closest('.chip'));
            return;
        }
        // Backspace on the native picker: focus the last chip.
        const add = e.target.closest && e.target.closest('.chip-select select.chip-add');
        if (add && e.key === 'Backspace') {
            const last = add.closest('.chip-select').querySelector('.chip:last-child .chip-remove');
            if (last) { e.preventDefault(); last.focus(); }
        }
    });

    function start() {
        enhanceAll(document);
        if (typeof MutationObserver === 'function' && document.body) {
            new MutationObserver(records => records.forEach(r => r.addedNodes.forEach(n => {
                if (n.nodeType === 1) enhanceAll(n);
            }))).observe(document.body, { childList: true, subtree: true });
        }
    }
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', start);
    } else {
        start();
    }

    window.Station0Chips = {
        /** Values of a .chip-select, in chip order. */
        values,
        /** Enhances the chip selects in root (done automatically for added nodes). */
        enhance: enhanceAll,
        _pure: { fold, matches, filter, move, Picker },
    };
})();
