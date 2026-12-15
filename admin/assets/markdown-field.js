/**
 * Station0 admin — `type: markdown` fields (page fields, block fields,
 * collection item fields): the ToastUI editor of text blocks over a hidden
 * textarea, which keeps the Markdown (it is what the form serializes / posts).
 *
 * Markup (pages/_fields.twig, collections/_fields.twig):
 *   <div class="md-field"><textarea hidden …>markdown</textarea><div class="md-editor"></div></div>
 *
 * Station0Markdown.init(root, opts) — every not yet initialized .md-field
 * under root (document by default; skips <template> content):
 *   opts.dark()        — true ⇒ ToastUI dark theme
 *   opts.upload(blob)  — Promise<{filename}|null>: image dropped / pasted into
 *                        the editor; the bare filename goes into the Markdown
 *   opts.paste         — options for Station0Paste.editor() (admin/assets/paste.js)
 * Station0Markdown.destroy(root) — tears the editors under root down.
 *
 * Every change writes the Markdown into the textarea and fires a bubbling
 * `input` on it (Save button, required-field checks, computed titles).
 */
(function () {
    'use strict';

    const editors = new Map();   // .md-field element → ToastUI Editor

    function init(root, opts) {
        opts = opts || {};
        if (!window.toastui) return;
        (root || document).querySelectorAll('.md-field').forEach(box => {
            if (editors.has(box)) return;
            const ta     = box.querySelector('textarea');
            const holder = box.querySelector('.md-editor');
            if (!ta || !holder) return;

            const editor = new toastui.Editor({
                el: holder,
                height: 'auto',
                minHeight: '120px',
                initialEditType: 'wysiwyg',
                previewStyle: 'tab',
                theme: opts.dark && opts.dark() ? 'dark' : 'light',
                usageStatistics: false,
                autofocus: false,
                initialValue: ta.value,
                events: {
                    change: () => {
                        const md = editor.getMarkdown();
                        if (md === ta.value) return;
                        ta.value = md;
                        ta.dispatchEvent(new Event('input', { bubbles: true }));
                    }
                },
                hooks: {
                    addImageBlobHook: async (blob, callback) => {
                        const result = opts.upload ? await opts.upload(blob) : null;
                        // The bare filename: the reference survives a page move.
                        if (result) callback(result.filename, blob.name || 'image');
                    }
                }
            });
            editors.set(box, editor);
            box.classList.add('is-ready');
            if (window.Station0Paste && opts.paste) Station0Paste.editor(editor, holder, opts.paste);
        });
    }

    function destroy(root) {
        editors.forEach((editor, box) => {
            if (root && root !== box && !root.contains(box)) return;
            try { editor.destroy(); } catch (_) { /* already detached */ }
            editors.delete(box);
        });
    }

    window.Station0Markdown = { init, destroy };
})();
