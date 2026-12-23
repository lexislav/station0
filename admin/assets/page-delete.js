/*
 * Page delete question of the redirects plugin (askOnDelete), see
 * admin/templates/pages/_delete_redirect_dialog.twig.
 *
 * admin.js hands a submitted `form[data-page-delete]` to ask() before its
 * `data-confirm`. ask() asks the plugin about the page
 * (GET {adminPath}/redirects/delete-info?path=…): a live page gets the
 * dialog — its answer is posted as `on_delete` (parent | gone | keep) —, a
 * draft (or a failed lookup) the form's plain confirm().
 */
(function () {
    'use strict';

    var dialog = document.getElementById('delete-redirect-dialog');
    if (!dialog || typeof dialog.showModal !== 'function') return;

    function fillPath(el, template, values) {
        el.textContent = '';
        template.split(/(\{path\}|\{parent\})/).forEach(function (part) {
            var key = part === '{path}' ? 'path' : (part === '{parent}' ? 'parent' : null);
            if (key) {
                var code = document.createElement('code');
                code.textContent = values[key];
                el.append(code);
            } else {
                el.append(part);
            }
        });
    }

    // submit() fires no submit event: admin.js does not ask again, and the
    // edit form's warning (unsaved.js) has to be told.
    function send(form) {
        if (window.Station0Unsaved) window.Station0Unsaved.leave(form);
        form.submit();
    }

    function submitWith(form, choice) {
        var input = form.querySelector('input[name="on_delete"]');
        if (!input) {
            input = document.createElement('input');
            input.type = 'hidden';
            input.name = 'on_delete';
            form.append(input);
        }
        input.value = choice;
        send(form);
    }

    function plainConfirm(form) {
        var text = form.getAttribute('data-confirm');
        if (!text || window.confirm(text)) send(form);
    }

    function show(form, info) {
        var path = form.getAttribute('data-page-delete');
        dialog.querySelector('[data-delete-confirm]').textContent = form.getAttribute('data-confirm') || '';
        var text = dialog.querySelector('[data-delete-text]');
        fillPath(text, text.dataset.template, { path: path, parent: info.parent || '/' });
        var incoming = dialog.querySelector('[data-delete-incoming]');
        var n = Number(info.incoming) || 0;
        incoming.hidden = n === 0;
        incoming.textContent = n === 1 ? incoming.dataset.one : incoming.dataset.many.replace('{n}', String(n));
        dialog.querySelectorAll('[data-delete-choice="parent"]').forEach(function (b) {
            b.title = info.parent || '/';
        });
        dialog.returnValue = 'cancel';
        dialog.addEventListener('close', function () {
            var choice = dialog.returnValue || 'cancel';
            if (choice !== 'cancel') submitWith(form, choice);
        }, { once: true });
        dialog.showModal();
    }

    window.Station0PageDelete = {
        /** Takes the submit over (true) for a page delete form. */
        ask: function (form) {
            var path = form.getAttribute('data-page-delete');
            if (!path) return false;
            var url = dialog.getAttribute('data-info-url') + '?path=' + encodeURIComponent(path);
            fetch(url, { credentials: 'same-origin', headers: { Accept: 'application/json' } })
                .then(function (r) { return r.ok ? r.json() : null; })
                .catch(function () { return null; })
                .then(function (info) {
                    if (info && info.ask) show(form, info); else plainConfirm(form);
                });
            return true;
        },
    };
})();
