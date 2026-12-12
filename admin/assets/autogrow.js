/*
 * Station0 admin — textareas that grow with their text.
 *
 * `textarea[data-autogrow]` (page / block / collection fields without `rows:`,
 * the collection body) is sized by CSS `field-sizing: content` (admin.css).
 * This file is the fallback for browsers without it: it sets the height from
 * scrollHeight on input, on focus (fields that started in a hidden tab) and
 * once on load. Delegated, so fields added later (new blocks) work too.
 */
(function () {
    'use strict';
    if (window.CSS && CSS.supports && CSS.supports('field-sizing', 'content')) return;

    function fit(el) {
        if (!el || !el.matches || !el.matches('textarea[data-autogrow]')) return;
        if (!el.offsetParent) return;   // hidden (closed tab, collapsed block): sized on focus
        const cs = getComputedStyle(el);
        const borders = parseFloat(cs.borderTopWidth) + parseFloat(cs.borderBottomWidth);
        el.style.height = 'auto';
        el.style.height = (el.scrollHeight + borders) + 'px';
    }

    document.addEventListener('input', e => fit(e.target));
    document.addEventListener('focusin', e => fit(e.target));
    const all = () => document.querySelectorAll('textarea[data-autogrow]').forEach(fit);
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', all);
    else all();
    window.addEventListener('load', all);
    window.addEventListener('hashchange', all);   // edit tabs switch via location.hash
})();
