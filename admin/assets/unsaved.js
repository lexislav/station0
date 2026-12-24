/*
 * "Unsaved" for the page and collection item forms (@admin/_unsaved.twig):
 * one answer for the Save button and the warning on leaving, and a sign-in
 * check before every save, so typed text never goes without being asked.
 *
 * UNSAVED = what the form would post differs from what it held when it
 * opened (`state()`), or the server re-rendered it with input it did not
 * store (`data-unsaved="1"`: 422, 409, template switch, moved page). It is a
 * comparison, not a flag set by events: opening a block, switching tabs or a
 * filter box changes nothing in it, and a change made by a script that fires
 * no event still counts. touch() only says "look again".
 *
 * LEAVING = the browser's own beforeunload question. Not for a save of this
 * form, nor for forms / buttons / links marked `data-unsaved-discard` (a
 * confirmed delete, "discard my changes"). Another form that would drop the
 * text (publishing a proposal while the form itself was edited) does ask.
 * upload.js has its own beforeunload listener; the browser asks once.
 *
 * SESSION = a submit is held, GET {adminPath}/login/status asks who is signed
 * in, and only then the submit goes on (all other submit listeners run once,
 * in that second round) with the session's current CSRF token. Signed out,
 * another account or no answer: a dialog, the form stays as it is.
 *
 *   Station0Unsaved.start({ state, isNew, csrf: [obj, …] })   after the form's scripts
 *   Station0Unsaved.touch()       something may have changed
 *   Station0Unsaved.leave(form)   before a form.submit() (fires no event)
 *   event `s0:submit-cancelled` on the form: the editor closed the dialog
 */
(function (window, document) {
    'use strict';

    var LEAVE_MS = 15000;     // a sent form that did not replace the page by then is over
    var CHECK_MS = 10000;

    var form = document.querySelector('form[data-unsaved]');
    if (!form) return;
    var dialog  = document.getElementById('session-dialog');
    var saveBtn = document.getElementById('save-btn');
    var opts    = {};
    var base    = null;       // state at the start
    var ready   = false;      // Save is offered without a change (a translation not created yet, …)
    // Input the server did not store, or typed / restored by the browser before the scripts ran.
    var preset  = form.dataset.unsaved === '1' || Array.prototype.some.call(form.elements, function (el) {
        return (el.tagName === 'TEXTAREA' || (el.tagName === 'INPUT' && el.type === 'text')) && el.name !== ''
            && el.value.replace(/[\r\n]/g, '') !== el.defaultValue.replace(/[\r\n]/g, '');
    });

    // ── Unsaved ────────────────────────────────────────────────────────────

    // Posted names that are not the editor's content.
    var SKIP = ['base_version', 'body', 'fields', 'form_user', 'list_query', 'parent_given'];

    function state() {
        var own = opts.state ? opts.state() : '';
        var out = [];
        new FormData(form).forEach(function (value, name) {
            if (typeof value !== 'string' || name === form.dataset.csrfName || name === form.dataset.csrfValue) return;
            if (opts.state && SKIP.indexOf(name) !== -1) return;
            if (name === 'base_version' || name === 'parent_given') return;
            out.push([name, value]);
        });
        return JSON.stringify([out, own]);
    }

    function changed() { return preset || (base !== null && state() !== base); }

    /** A note typed into another form of the screen (returning a proposal). */
    function noteTyped(except) {
        return Array.prototype.some.call(document.querySelectorAll('form[data-unsaved-note]'), function (f) {
            return f !== except && Array.prototype.some.call(f.elements, function (el) {
                return el.tagName === 'TEXTAREA' && el.value !== el.defaultValue;
            });
        });
    }

    var shown = false;        // what the Save button says now
    var timer = null;
    function refresh() {
        clearTimeout(timer);
        timer = null;
        if (base === null) return;
        shown = changed();
        if (!saveBtn) return;
        var title = form.querySelector('input[name="title"]');
        saveBtn.disabled = !(ready || (opts.isNew ? !title || title.value.trim() !== '' : shown));
    }
    // The first change shows at once; after that it is enough to look when typing pauses.
    function touch() {
        if (base === null) return;
        if (timer !== null && !shown) return;
        clearTimeout(timer);
        timer = setTimeout(refresh, shown ? 400 : 0);
    }

    function start(options) {
        opts  = options || {};
        ready = !!saveBtn && !saveBtn.disabled;
        base  = state();
        ['input', 'change', 'click'].forEach(function (type) { document.addEventListener(type, touch); });
        refresh();
    }

    // ── Leaving ────────────────────────────────────────────────────────────

    var leaving = null;       // {form, discard} – a submit on its way
    function leave(f, submitter) {
        var mine = leaving = {
            form: f,
            discard: f === form || f.hasAttribute('data-unsaved-discard')
                || !!(submitter && submitter.hasAttribute('data-unsaved-discard')),
        };
        setTimeout(function () { if (leaving === mine) leaving = null; }, LEAVE_MS);
    }

    window.addEventListener('beforeunload', function (e) {
        var going = leaving;
        if (going && going.discard) return;
        if (!changed() && !noteTyped(going && going.form)) return;
        leaving = null;       // "Stay": the form can be sent again
        e.preventDefault();
        e.returnValue = '';
    });
    // Typing on after a submit that did not replace the page.
    document.addEventListener('input', function (e) { if (e.isTrusted) leaving = null; });
    window.addEventListener('pageshow', function (e) { if (e.persisted) { leaving = null; busy = null; } });
    document.addEventListener('click', function (e) {
        var a = e.target instanceof Element ? e.target.closest('a[data-unsaved-discard]') : null;
        if (!a || e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
        var mine = leaving = { form: null, discard: true };
        setTimeout(function () { if (leaving === mine) leaving = null; }, LEAVE_MS);
    });

    // ── Session ────────────────────────────────────────────────────────────

    var busy    = null;       // {form, submitter} waiting for the check or the dialog
    var passing = null;       // the form whose submit goes through now

    function guarded(f) {
        return f === form || f.hasAttribute('data-unsaved-note') || f.hasAttribute('data-unsaved-discard');
    }

    // Capture on window: before the confirm() of admin.js, the required
    // fields and the serialization, which then run once, in the second round.
    window.addEventListener('submit', function (e) {
        var f = e.target;
        if (!(f instanceof HTMLFormElement) || f === passing || !guarded(f)) return;
        if (!dialog || !dialog.showModal || !f.requestSubmit || !window.fetch) return;   // old browser: as without this file
        e.preventDefault();
        e.stopImmediatePropagation();
        if (busy || (leaving && leaving.form === f)) return;                             // a double click
        busy = { form: f, submitter: e.submitter || null };
        var btn = busy.submitter || (f === form ? saveBtn : null);
        if (btn) btn.setAttribute('aria-busy', 'true');
        check().then(function (answer) {
            if (btn) btn.removeAttribute('aria-busy');
            if (answer.state === 'ok') go(); else ask(answer);
        });
    }, true);
    window.addEventListener('submit', function (e) {
        if (e.target === passing && !e.defaultPrevented && passing.target !== '_blank') leave(passing, e.submitter);
    });

    /** {state: ok | signedout | other | failed, email} */
    function check() {
        var abort = window.AbortController ? new AbortController() : null;
        var late  = setTimeout(function () { if (abort) abort.abort(); }, CHECK_MS);
        return window.fetch(form.dataset.statusUrl, {
            credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json' },
            signal: abort ? abort.signal : undefined,
        }).then(function (r) {
            if (!r.ok) throw new Error('status ' + r.status);
            return r.json();
        }).then(function (me) {
            if (me && me.signedIn === false) return { state: 'signedout' };
            if (!me || me.signedIn !== true || !me.csrf) throw new Error('unexpected answer');
            if (String(me.user) !== form.dataset.user) return { state: 'other', email: String(me.email || '') };
            useToken(me.csrf);
            return { state: 'ok' };
        }).catch(function () {
            return { state: 'failed' };
        }).then(function (answer) { clearTimeout(late); return answer; });
    }

    /** The session's CSRF token for everything on the screen that posts. */
    function useToken(csrf) {
        [['csrfName', csrf.name], ['csrfValue', csrf.value]].forEach(function (pair) {
            document.querySelectorAll('input[type="hidden"][name="' + form.dataset[pair[0]] + '"]').forEach(function (el) { el.value = pair[1]; });
        });
        document.querySelectorAll('.content-panels').forEach(function (el) {
            el.dataset.csrfName = csrf.name;
            el.dataset.csrfValue = csrf.value;
        });
        (opts.csrf || []).forEach(function (o) { o.name = csrf.name; o.value = csrf.value; });
        if (window.Station0Upload) {
            window.Station0Upload.configure({ csrf: {
                nameKey: form.dataset.csrfName, name: csrf.name, valueKey: form.dataset.csrfValue, value: csrf.value,
            } });
        }
    }

    function go(newTab) {
        var job = busy;
        var was = job.form.getAttribute('target');
        busy = null;
        passing = job.form;
        if (newTab) job.form.target = '_blank';
        try {
            if (job.submitter && job.submitter.form === job.form) job.form.requestSubmit(job.submitter);
            else job.form.requestSubmit();
        } finally {
            passing = null;
            if (newTab) { if (was === null) job.form.removeAttribute('target'); else job.form.setAttribute('target', was); }
        }
    }

    // ── Dialog ─────────────────────────────────────────────────────────────

    function part(name) { return dialog.querySelector('[data-session="' + name + '"]'); }

    function show(answer) {
        dialog.dataset.state = answer.state;
        dialog.querySelectorAll('[data-for]').forEach(function (el) {
            el.hidden = el.dataset.for.split(' ').indexOf(answer.state) === -1;
        });
        if (answer.state === 'other') part('other-email').textContent = answer.email;
        // The button that goes on carries the name of what was clicked: Save, Publish, Delete…
        var btn = part('continue');
        btn.textContent = busy.submitter ? busy.submitter.textContent.trim() : btn.dataset.label;
        part('again').textContent = '';
        var first = dialog.querySelector('.choice-actions .primary:not([hidden])');
        if (first) first.focus();
    }

    var asking = false;       // the dialog waits for its answer
    function ask(answer) {
        asking = true;
        next = null;
        dialog.returnValue = '';
        dialog.showModal();
        show(answer);
    }

    /** What the closed dialog said: go on, or back to the form. */
    function closed(what) {
        asking = false;
        if (!busy) return;
        if (what === 'go') { go(); return; }
        if (what === 'new-tab') { go(true); return; }
        var f = busy.form;
        busy = null;
        f.dispatchEvent(new CustomEvent('s0:submit-cancelled'));
    }
    // Answered here, not in the dialog's `close` event: the browser fires that one with
    // a frame, which may be after the next save opened the dialog again.
    function shut(what) {
        dialog.close(what);
        closed(what);
    }

    var looking = false;
    var next    = null;       // asked again while an answer was on its way: null, or `clicked`
    function look(clicked) {
        if (!busy || !dialog.open) return;
        // That answer may be older than the sign-in, and a click must not get lost.
        if (looking) { next = !!(next || clicked); return; }
        looking = true;
        part('again').textContent = '';
        check().then(function (answer) {
            looking = false;
            if (!busy || !dialog.open) return;
            if (next !== null) { var again = next; next = null; look(again || clicked); return; }
            if (answer.state === 'ok' && clicked) { shut('go'); return; }
            // Back from the sign-in tab: say so, saving stays the editor's click.
            if (answer.state === 'ok') answer = { state: 'ok' };
            if (answer.state !== dialog.dataset.state) show(answer);
            else if (clicked) part('again').textContent = part('again').dataset.label;
        });
    }

    if (dialog) {
        dialog.addEventListener('click', function (e) {
            var btn = e.target instanceof Element ? e.target.closest('[data-session]') : null;
            var what = btn ? btn.dataset.session : '';
            if (what === 'back') shut('');
            if (what === 'retry' || what === 'continue') look(true);
            if (what === 'new-tab') shut('new-tab');
        });
        // Closed by the browser (Esc). A late event of a dialog already answered changes nothing.
        dialog.addEventListener('close', function () { if (asking && !dialog.open) closed(''); });
        window.addEventListener('focus', function () { look(false); });
        window.addEventListener('online', function () { look(false); });
        document.addEventListener('visibilitychange', function () { if (!document.hidden) look(false); });
    }

    window.Station0Unsaved = { start: start, touch: touch, leave: leave, isUnsaved: changed };
})(window, document);
