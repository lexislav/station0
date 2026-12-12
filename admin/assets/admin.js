/*
 * Behaviour the admin templates declare with data-* attributes instead of
 * inline on…= handlers, which the admin CSP (script-src 'self' 'nonce-…')
 * never runs. Loaded synchronously in <head> of layout.twig, so the
 * listeners on `document` exist before the body is parsed.
 *
 *   <form data-confirm="Delete it?">   confirm() before submitting; cancel
 *                                      stops the submit and later listeners
 *   <img data-hide-broken>             hidden when it fails to load
 *   <input data-mirror="other-id">     copies its value into #other-id on input
 */
(function () {
    'use strict';

    document.addEventListener('submit', function (e) {
        var form = e.target;
        if (!(form instanceof HTMLFormElement) || !form.hasAttribute('data-confirm')) return;
        if (!window.confirm(form.getAttribute('data-confirm'))) {
            e.preventDefault();
            e.stopImmediatePropagation();
        }
    }, true);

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
})();
