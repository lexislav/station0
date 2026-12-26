/*
 * Edit mode of the dashboard (dashboard-edit.twig): two lists of tiles, cards
 * and boxes. Order by drag (SortableJS) or ↑ / ↓, × puts a tile back into the
 * "Add" list, boxes have one of three widths. The hidden `layout` input always
 * holds both lists as JSON; unsaved.js compares it.
 */
(function (window, document) {
    'use strict';

    var form = document.getElementById('dashboard-form');
    if (!form) return;
    // The site's file can't be read: nothing here could be saved.
    if (document.currentScript && document.currentScript.hasAttribute('data-locked')) {
        form.querySelectorAll('button, select, input').forEach(function (el) { el.disabled = true; });
        return;
    }
    var live  = document.getElementById('dash-live');
    var lists = { actions: form.querySelector('[data-list="actions"]'), boxes: form.querySelector('[data-list="boxes"]') };
    var adds  = { actions: form.querySelector('[data-add="actions"]'), boxes: form.querySelector('[data-add="boxes"]') };

    function tiles(kind) { return Array.prototype.slice.call(lists[kind].children); }
    function kindOf(tile) { return tile.parentElement === lists.boxes ? 'boxes' : 'actions'; }
    /** With the chosen stream: the same box can be there more than once. */
    function labelOf(tile) {
        var name = tile.querySelector('.dash-tile-label').textContent.trim();
        tile.querySelectorAll('select[data-names]').forEach(function (s) { if (s.value) name += ': ' + s.selectedOptions[0].textContent.trim(); });
        return name;
    }
    function say(what, values) {
        live.textContent = live.dataset[what].replace(/\{(\w+)\}/g, function (all, key) { return key in values ? values[key] : all; });
    }

    /** The stored form of a tile: a box without a width of its own keeps following the default. */
    function entryOf(tile) {
        if (!tile.dataset.box) return JSON.parse(tile.dataset.entry);
        var size = tile.querySelector('[data-size]').value, settings = settingsOf(tile), entry = { box: tile.dataset.box };
        if (size !== tile.dataset.default) entry.size = size;
        if (Object.keys(settings).length) entry.settings = settings;
        return Object.keys(entry).length === 1 ? tile.dataset.box : entry;
    }

    /** What differs from the box's defaults, by name; without inputs (its plugin is off) as stored. */
    function settingsOf(tile) {
        var inputs = tile.querySelectorAll('[data-setting]'), found = {}, out = {};
        if (!inputs.length) return JSON.parse(tile.dataset.settings || '{}');
        inputs.forEach(function (el) {
            var value = el.type === 'checkbox' ? el.checked : (el.type === 'number' ? (el.value === '' ? null : Number(el.value)) : el.value.trim());
            if (value !== null && value !== JSON.parse(el.dataset.unset)) found[el.dataset.setting] = value;
        });
        Object.keys(found).sort().forEach(function (name) { out[name] = found[name]; });
        return out;
    }

    function update() {
        form.elements.layout.value = JSON.stringify({ actions: tiles('actions').map(entryOf), boxes: tiles('boxes').map(entryOf) });
        ['actions', 'boxes'].forEach(function (kind) {
            var all = tiles(kind);
            all.forEach(function (tile, i) {
                tile.querySelector('[data-move="-1"]').disabled = i === 0;
                tile.querySelector('[data-move="1"]').disabled = i === all.length - 1;
                tile.querySelectorAll('[data-label]').forEach(function (el) {
                    var text = el.dataset.label + ': ' + labelOf(tile);
                    el.setAttribute('aria-label', text);
                    el.title = el.dataset.label;
                });
            });
            lists[kind].nextElementSibling.hidden = all.length > 0;
            adds[kind].hidden = adds[kind].querySelectorAll('option').length === 0;
        });
        if (window.Station0Unsaved) window.Station0Unsaved.touch();
    }

    function setSize(tile, size) {
        ['third', 'half', 'full'].forEach(function (s) { tile.classList.toggle('size-' + s, s === size); });
    }

    function move(tile, by) {
        var kind = kindOf(tile), all = tiles(kind), to = all.indexOf(tile) + by;
        if (to < 0 || to >= all.length) return;
        lists[kind].insertBefore(tile, by < 0 ? all[to] : all[to].nextSibling);
        update();
        // Moving the node drops the focus; at the end of the list the button is off.
        var btn = tile.querySelector('[data-move="' + by + '"]');
        (btn.disabled ? tile.querySelector('[data-move="' + -by + '"]') : btn).focus();
        say('moved', { name: labelOf(tile), n: to + 1, total: all.length });
    }

    function remove(tile) {
        var kind = kindOf(tile), next = tile.nextElementSibling || tile.previousElementSibling, name = labelOf(tile);
        // Own links and entries that are gone can't be picked again.
        var again = kind === 'boxes' || !('link' in Object(entryOf(tile)));
        if (tile.querySelector('[data-setting]')) again = false;   // always on offer
        if (again && !tile.querySelector('.tag.gone')) {
            var option = document.createElement('option');
            option.textContent = option.dataset.label = name;
            option.dataset.sub = tile.querySelector('.dash-tile-sub').textContent;
            if (kind === 'boxes') {
                option.dataset.box = tile.dataset.box;
                option.dataset.default = tile.dataset.default;
            } else {
                option.dataset.entry = tile.dataset.entry;
            }
            adds[kind].querySelector('select').append(option);
        }
        tile.remove();
        update();
        var focus = next ? next.querySelector('[data-remove]') : adds[kind].querySelector('select');
        if (focus) focus.focus();
        say('removed', { name: name });
    }

    function add(kind, data, name) {
        var own  = kind === 'boxes' ? document.querySelector('template[data-box-tpl="' + data.box + '"]') : null;
        var tpl  = own || document.getElementById(kind === 'boxes' ? 'dash-box-tpl' : 'dash-action-tpl');
        var tile = tpl.content.firstElementChild.cloneNode(true);
        tile.querySelector('.dash-tile-label').textContent = name;
        tile.querySelector('.dash-tile-sub').textContent = data.sub || '';
        if (kind === 'boxes') {
            tile.dataset.box = data.box;
            tile.dataset.default = data.default;
            tile.querySelector('[data-size]').value = data.default;
            setSize(tile, data.default);
        } else {
            tile.dataset.entry = data.entry;
        }
        lists[kind].append(tile);
        update();
        say('added', { name: name });
    }

    form.addEventListener('click', function (e) {
        var btn = e.target instanceof Element ? e.target.closest('button') : null;
        if (!btn) return;
        var tile = btn.closest('.dash-tile');
        if (tile && btn.dataset.move) move(tile, Number(btn.dataset.move));
        else if (tile && btn.hasAttribute('data-remove')) remove(tile);
        else if (btn.closest('[data-add]')) pick(btn.closest('[data-add]'));
        else if (btn.closest('[data-add-link]')) link(btn.closest('[data-add-link]'));
    });

    function pick(row) {
        var option = row.querySelector('select').selectedOptions[0];
        if (!option) return;
        if (!('many' in option.dataset)) option.remove();
        add(row.dataset.add, option.dataset, option.dataset.label || option.textContent.trim());
    }

    // http(s) or a path on this site, as DashboardLayout::isLink().
    function isLink(url) { return !/[\x00-\x20\x7F\\]/.test(url) && /^(https?:\/\/[^\/]|\/(?!\/))/i.test(url); }

    function link(row) {
        var url = row.querySelector('[data-link="url"]'), label = row.querySelector('[data-link="label"]');
        var value = url.value.trim(), text = label.value.trim();
        var twice = tiles('actions').some(function (t) { return Object(entryOf(t)).link === value; });
        url.setCustomValidity(!isLink(value) ? row.dataset.invalid : (twice ? row.dataset.twice : ''));
        if (!url.reportValidity()) return;
        add('actions', { entry: JSON.stringify(text ? { link: value, label: text } : { link: value }), sub: value },
            text || value.replace(/^https?:\/\//i, ''));
        url.value = label.value = '';
        url.focus();
    }
    form.querySelectorAll('[data-link]').forEach(function (input) {
        // Not part of the form: Enter adds the link instead of saving, a half-typed one doesn't hold up Save.
        input.addEventListener('keydown', function (e) {
            if (e.key !== 'Enter' || e.isComposing) return;
            e.preventDefault();
            link(input.closest('[data-add-link]'));
        });
        input.addEventListener('input', function () { form.querySelector('[data-link="url"]').setCustomValidity(''); });
    });

    form.addEventListener('change', function (e) {
        if (e.target instanceof Element && e.target.hasAttribute('data-setting')) update();
        if (!(e.target instanceof Element) || !e.target.hasAttribute('data-size')) return;
        var tile = e.target.closest('.dash-tile');
        setSize(tile, e.target.value);
        update();
        say('width', { name: labelOf(tile), width: e.target.selectedOptions[0].textContent });
    });

    form.addEventListener('input', function (e) {
        if (e.target instanceof Element && e.target.hasAttribute('data-setting')) update();
    });

    if (window.Sortable) {
        Object.keys(lists).forEach(function (kind) {
            new window.Sortable(lists[kind], { handle: '.dash-handle', animation: 150, forceFallback: true, onEnd: function (evt) {
                if (evt.oldIndex === evt.newIndex) return;
                update();
                say('moved', { name: labelOf(evt.item), n: evt.newIndex + 1, total: tiles(kind).length });
            } });
        });
    }

    update();
    if (window.Station0Unsaved) window.Station0Unsaved.start();
})(window, document);
