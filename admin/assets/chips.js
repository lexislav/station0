/*
 * Multiple select (`type: select`, `multiple: true`) — admin/templates/_multi_select.twig.
 *
 * .chip-select holds the picked values as .chip[data-value] (in pick order)
 * and a native <select class="chip-add"> offering the rest. Picking an option
 * appends a chip and hides the option; × (or Backspace / Delete on a focused
 * chip button) removes the chip and offers the option again. Collection
 * forms post `name[]` hidden inputs inside the chips (data-post-name); page
 * and block forms read the chips with Station0Chips.values().
 *
 * Delegated on document: chip selects in blocks added later work as well.
 * Each change fires a bubbling `input` event on the .chip-select, so the
 * editors' dirty tracking (Save enabled) sees it.
 */
(function () {
    'use strict';

    function changed(box) {
        box.dispatchEvent(new Event('input', { bubbles: true }));
        box.dispatchEvent(new Event('change', { bubbles: true }));
    }

    function optionFor(box, value) {
        const add = box.querySelector('.chip-add');
        if (!add) return null;
        return Array.from(add.options).find(o => o.value === value) || null;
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
        changed(box);
    }

    function removeChip(chip) {
        const box = chip.closest('.chip-select');
        const opt = optionFor(box, chip.dataset.value);
        if (opt) { opt.hidden = false; opt.disabled = false; }
        // Keep keyboard focus in the widget: next chip, else previous, else the picker.
        const next = chip.nextElementSibling || chip.previousElementSibling;
        chip.remove();
        const focus = next ? next.querySelector('.chip-remove') : box.querySelector('.chip-add');
        if (focus) focus.focus();
        changed(box);
    }

    document.addEventListener('change', e => {
        const add = e.target.closest && e.target.closest('.chip-select .chip-add');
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
        // Backspace on the picker with nothing chosen: focus the last chip.
        const add = e.target.closest && e.target.closest('.chip-select .chip-add');
        if (add && e.key === 'Backspace') {
            const last = add.closest('.chip-select').querySelector('.chip:last-child .chip-remove');
            if (last) { e.preventDefault(); last.focus(); }
        }
    });

    window.Station0Chips = {
        /** Values of a .chip-select, in chip order. */
        values(box) {
            return Array.from(box.querySelectorAll('.chip-list > .chip')).map(c => c.dataset.value);
        },
    };
})();
