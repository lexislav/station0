/*
 * Behaviour the admin templates declare with data-* attributes instead of
 * inline on…= handlers, which the admin CSP (script-src 'self' 'nonce-…')
 * never runs. Loaded synchronously in <head> of layout.twig, so the
 * listeners on `document` exist before the body is parsed.
 *
 *   <form data-confirm="Delete it?">   confirm() before submitting; cancel
 *                                      stops the submit and later listeners
 *                                      (+ data-page-delete="/path": the
 *                                      redirects plugin's question first,
 *                                      page-delete.js, when loaded)
 *   <button data-confirm="…">          the same for one submit button (also
 *                                      a button outside its form, form=…)
 *   <img data-hide-broken>             hidden when it fails to load
 *   <input data-mirror="other-id">     copies its value into #other-id on input
 *   <button data-save-shortcut>         Cmd+S (Mac) / Ctrl+S submits its form
 *                                      (also a button outside it, form=…)
 *   <button data-orig-toggle>          "Show original" on translation tabs:
 *                                      html.show-original reveals the
 *                                      [data-orig-ref] references; kept in
 *                                      sessionStorage `s0_showOriginal`
 *   <select data-autosubmit>           submits its form on change
 *   <form data-skip-empty>             leaves empty fields out of a GET
 *                                      form's URL
 */
(function () {
    'use strict';

    document.addEventListener('submit', function (e) {
        var form = e.target;
        if (!(form instanceof HTMLFormElement)) return;
        // A submit button may ask on its own (<button data-confirm>, e.g. discard a revision).
        var btn = e.submitter;
        if (btn && btn.hasAttribute && btn.hasAttribute('data-confirm')) {
            if (!window.confirm(btn.getAttribute('data-confirm'))) {
                e.preventDefault();
                e.stopImmediatePropagation();
            }
            return;
        }
        if (!form.hasAttribute('data-confirm')) return;
        // A page delete with the redirects plugin's question (page-delete.js):
        // it asks (dialog, or this confirm for drafts) and submits itself.
        if (form.hasAttribute('data-page-delete') && window.Station0PageDelete
            && window.Station0PageDelete.ask(form)) {
            e.preventDefault();
            e.stopImmediatePropagation();
            return;
        }
        if (!window.confirm(form.getAttribute('data-confirm'))) {
            e.preventDefault();
            e.stopImmediatePropagation();
        }
    }, true);

    // "Show original" (@admin/_original.twig): set before the body is
    // parsed, so the references do not flash in; only they react to it.
    var ORIG_KEY = 's0_showOriginal';
    function origStored() {
        try { return window.sessionStorage.getItem(ORIG_KEY) === '1'; } catch (err) { return false; }
    }
    function setOriginal(on) {
        document.documentElement.classList.toggle('show-original', on);
        document.querySelectorAll('[data-orig-toggle]').forEach(function (b) {
            b.setAttribute('aria-pressed', on ? 'true' : 'false');
        });
    }
    if (origStored()) document.documentElement.classList.add('show-original');
    document.addEventListener('DOMContentLoaded', function () { setOriginal(origStored()); });
    document.addEventListener('click', function (e) {
        var btn = e.target instanceof Element ? e.target.closest('[data-orig-toggle]') : null;
        if (!btn) return;
        var on = !document.documentElement.classList.contains('show-original');
        setOriginal(on);
        try { window.sessionStorage.setItem(ORIG_KEY, on ? '1' : '0'); } catch (err) { /* private mode */ }
    });

    function hide(img) { img.style.display = 'none'; }

    // `error` does not bubble: listen in the capture phase.
    document.addEventListener('error', function (e) {
        var el = e.target;
        if (el instanceof HTMLImageElement && el.hasAttribute('data-hide-broken')) hide(el);
    }, true);
    // An image that failed before this ran (cached failure, late script).
    document.addEventListener('DOMContentLoaded', function () {
        document.querySelectorAll('img[data-hide-broken]').forEach(function (img) {
            if (img.complete && img.naturalWidth === 0 && img.getAttribute('src')) hide(img);
        });
    });

    document.addEventListener('input', function (e) {
        var el = e.target;
        if (!(el instanceof HTMLElement) || !el.hasAttribute('data-mirror')) return;
        var other = document.getElementById(el.getAttribute('data-mirror'));
        if (other) other.value = el.value;
    });

    // Filters of a listing (@admin/_list_filters.twig).
    document.addEventListener('change', function (e) {
        var el = e.target;
        if (!(el instanceof HTMLSelectElement) || !el.hasAttribute('data-autosubmit') || !el.form) return;
        if (typeof el.form.requestSubmit === 'function') el.form.requestSubmit(); else el.form.submit();
    });
    document.addEventListener('formdata', function (e) {
        var form = e.target;
        if (!(form instanceof HTMLFormElement) || !form.hasAttribute('data-skip-empty')) return;
        Array.from(e.formData.entries()).forEach(function (entry) {
            if (entry[1] === '') e.formData.delete(entry[0]);
        });
    });

    // Cmd+S / Ctrl+S: save the form of the page's [data-save-shortcut] button
    // instead of the browser's "Save page as…". Works while typing (ToastUI
    // included); a disabled button (nothing changed yet) still saves.
    document.addEventListener('keydown', function (e) {
        if (!(e.metaKey || e.ctrlKey) || e.altKey || e.shiftKey || (e.key !== 's' && e.key !== 'S')) return;
        var btn = document.querySelector('[data-save-shortcut]');
        if (!btn || !btn.form) return;
        e.preventDefault();
        if (e.repeat) return;
        var form = btn.form;
        if (typeof form.requestSubmit === 'function') form.requestSubmit(); else form.submit();
    });
})();
