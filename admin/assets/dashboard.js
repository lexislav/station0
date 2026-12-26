/*
 * Dashboard boxes that load after the page (plugin widgets declared `lazy`,
 * @admin/_dashboard_boxes.twig): each `[data-box-src]` body asks for its own
 * HTML. 200 ⇒ shown, 204 ⇒ nothing to show, the box goes; anything else — also
 * a redirect to the sign-in page — ⇒ a note with "Try again". One slow or
 * failing box never holds the page or the others.
 */
(function () {
    'use strict';

    var section = document.querySelector('.dashboard-widgets');
    if (!section) return;

    function note(body, text, button) {
        var p = document.createElement('p');
        p.className = 'muted';
        p.textContent = text;
        body.replaceChildren(p);
        if (button) p.append(' ', button);
    }

    function load(body) {
        body.setAttribute('aria-busy', 'true');
        body.classList.add('is-loading');
        return fetch(body.dataset.boxSrc, { credentials: 'same-origin', redirect: 'manual', cache: 'no-store' })
            .then(function (res) {
                if (res.status === 204) return null;
                if (res.status !== 200) throw new Error('HTTP ' + res.status);
                return res.text();
            })
            .then(function (html) {
                if (html === null) {
                    body.closest('.dashboard-widget').remove();
                    return;
                }
                body.innerHTML = html;
                done(body);
            })
            .catch(function () {
                var again = document.createElement('button');
                again.type = 'button';
                again.className = 'btn btn-sm';
                again.textContent = section.dataset.retry;
                again.addEventListener('click', function () {
                    note(body, section.dataset.loading);
                    load(body);
                });
                note(body, section.dataset.failed, again);
                done(body);
            });
    }

    function done(body) {
        body.removeAttribute('aria-busy');
        body.classList.remove('is-loading');
    }

    section.querySelectorAll('[data-box-src]').forEach(load);
})();
