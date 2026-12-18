/**
 * Station0 admin — `type: markdown` fields (page fields, block fields,
 * collection item fields): the ToastUI editor of text blocks over a hidden
 * textarea, which keeps the Markdown (it is what the form serializes / posts).
 *
 * Markup (pages/_fields.twig, collections/_fields.twig):
 *   <div class="md-field" data-format="full|basic|inline" [data-images]><textarea hidden …>markdown</textarea><div class="md-editor"></div></div>
 *
 * data-format = the field's `format:` (Station0\Support\MarkdownFormat):
 *   full   — the text block's toolbar without the image button; with
 *            data-images (`images: true`) the text block's toolbar as is
 *   basic  — bold, italic, strike, quote, lists, link
 *   inline — bold, italic, strike, link
 * Without images an image file dropped or pasted into the editor is ignored;
 * clean paste (paste.js) gets the format and drops what it does not allow.
 *
 * Station0Markdown.init(root, opts) — every not yet initialized .md-field
 * under root (document by default; skips <template> content):
 *   opts.dark()        — true ⇒ ToastUI dark theme
 *   opts.upload(blob)  — Promise<{filename}|null>: image dropped / pasted into
 *                        the editor; the bare filename goes into the Markdown
 *   opts.paste         — options for Station0Paste.editor() (admin/assets/paste.js)
 * Station0Markdown.destroy(root) — tears the editors under root down.
 * Station0Markdown.toolbar(format) — the toolbar groups of a format without
 *   images (the text block without images uses `full`, pages/edit.twig).
 *
 * Every change writes the Markdown into the textarea and fires a bubbling
 * `input` on it (Save button, required-field checks, computed titles).
 */
(function () {
    'use strict';

    const editors = new Map();   // .md-field element → ToastUI Editor

    // Toolbar groups per format; full with images = ToastUI's default (no toolbarItems).
    const TOOLBARS = {
        // ToastUI's default without 'image' (Markdown mode adds scrollSync itself).
        full:   [['heading', 'bold', 'italic', 'strike'], ['hr', 'quote'], ['ul', 'ol', 'task', 'indent', 'outdent'],
                 ['table', 'link'], ['code', 'codeblock']],
        basic:  [['bold', 'italic', 'strike', 'code'], ['quote'], ['ul', 'ol', 'indent', 'outdent'], ['link']],
        inline: [['bold', 'italic', 'strike', 'code'], ['link']]
    };

    function formatOf(box) {
        const f = (box.dataset.format || '').trim().toLowerCase();
        return TOOLBARS[f] ? f : 'full';
    }

    function init(root, opts) {
        opts = opts || {};
        if (!window.toastui) return;
        (root || document).querySelectorAll('.md-field').forEach(box => {
            if (editors.has(box)) return;
            const ta     = box.querySelector('textarea');
            const holder = box.querySelector('.md-editor');
            if (!ta || !holder) return;
            const format = formatOf(box);
            const images = format === 'full' && box.hasAttribute('data-images');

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
                ...(images ? {} : { toolbarItems: TOOLBARS[format] }),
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
                        // No images in this format: a dropped / pasted file goes nowhere.
                        if (!images) return;
                        const result = opts.upload ? await opts.upload(blob) : null;
                        // The bare filename: the reference survives a page move.
                        if (result) callback(result.filename, blob.name || 'image');
                    }
                }
            });
            editors.set(box, editor);
            box.classList.add('is-ready');
            if (window.Station0Paste && opts.paste) {
                Station0Paste.editor(editor, holder, images ? opts.paste : Object.assign({}, opts.paste, { format, images: false }));
            }
        });
    }

    function destroy(root) {
        editors.forEach((editor, box) => {
            if (root && root !== box && !root.contains(box)) return;
            try { editor.destroy(); } catch (_) { /* already detached */ }
            editors.delete(box);
        });
    }

    /** Toolbar groups of a format without images — the text block uses `full` (edit.twig). */
    function toolbar(format) {
        return TOOLBARS[format] || TOOLBARS.full;
    }

    window.Station0Markdown = { init, destroy, toolbar };
})();
