---
title: Hard line breaks are lost when a text is edited in the editor's WYSIWYG mode
status: open
priority: medium
area: admin
created: 2026-12-22
related: [admin/assets/markdown-field.js, admin/assets/vendor/README.md, tests/js/browser/hard-breaks.html, tests/Admin/HardBreaksBrowserTest.php]
---

## Problem

The WYSIWYG mode of ToastUI 3.2.3 has no node for a Markdown hard break
(`\` or two spaces at a line's end). It is dropped when the Markdown is
converted, without even a space in its place: `first.\` + newline + `second`
becomes `first.second`, in paragraphs, lists and quotes.

The guard in `markdown-field.js` (`guard()`) keeps untouched text as stored,
opens a text with hard breaks in Markdown mode with a note and asks before
switching it to WYSIWYG. What is left: such a text can't be edited visually
without losing its breaks.

## Why it matters

On tanecnizona.cz (imported from WordPress, 2026-12-22) 641 of 1,221 articles
contain a hard break, so their editors work in Markdown mode.

## Proposed fix

Keep the break as a real line break in WYSIWYG and write it back as a hard
break: a ToastUI plugin or converter for the missing node.
`customMarkdownRenderer` alone covers only the way out; the break is already
gone on the way in.

Pitfalls:

- Replacing the break with `<br>` before loading is not enough: ToastUI saves
  that as a plain newline, which renders as a space. Storing `<br>` doesn't
  work either: the renderer escapes HTML (`html_input: escape`).
- Don't edit `admin/assets/vendor/toastui-editor-all.min.js`; its checksum is
  in the vendor README.
- `\` + newline inside code blocks and code spans is not a break.
- Check the other users of the editor's Markdown: `block-split.js`, paste
  (HTML with `<br>` pasted in WYSIWYG mode, not tested yet), Layout columns,
  lazy list fields, mode switching.

## Done when

- Editing a paragraph next to a hard break in WYSIWYG keeps the break, in
  paragraphs, lists and quotes, for both `\` and two-space breaks, and after
  switching modes back and forth.
- Texts with hard breaks open in WYSIWYG again; the note, the question and
  their strings (`md_breaks_*`) are gone.
- `tests/js/browser/hard-breaks.html` covers it.
