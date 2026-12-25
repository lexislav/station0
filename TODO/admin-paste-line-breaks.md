---
title: Line breaks and paragraphs change when text goes through clean paste
status: open
priority: low
area: admin
created: 2026-12-25
related: [admin/assets/paste.js, admin/assets/markdown-field.js, src/Support/PasteMarkdown.php]
---

## Problem
Two small faults of clean paste, the same in Chrome 159 and Firefox 161 (found
while testing the Firefox paste with real key presses):

1. A hard line break copied in the WYSIWYG mode becomes a new paragraph when the
   copy goes through the server (a limited format, Markdown mode, a collection
   item's body, an unsaved page): `a\` + `b` arrives as `a`, empty line, `b`.
   ToastUI's copy holds the second line as `<p data-hard-break>` and
   `PasteMarkdown` does not know the mark.
2. Paragraphs pasted in the WYSIWYG mode with the caret at the end of a text join
   it as a line of the same paragraph: `Before` + `<p>one</p><p>two</p>` ⇒
   `Before` / `one`, empty line, `two`. `pasteLines()` puts empty lines only
   between the pasted paragraphs. Markdown mode adds the empty line
   (`separated()`).

## Why it matters / why deferred
No text is lost and it is easy to correct by hand; neither belongs to the
Firefox fault.

## Proposed fix
1. `PasteMarkdown`: a `<p data-hard-break>` right after a `<p>` continues it after
   a hard break.
2. In `editor()`: when the pasted content is more than one block (or a block at
   all) and the caret's line is not empty, an empty paragraph before / after it,
   as `separated()` does. Not inside lists and tables.

## Done when
- Both cases give the same Markdown in WYSIWYG and Markdown mode; tests in
  `PasteMarkdownTest` and with `tests/js/browser/paste-keys.html`.
