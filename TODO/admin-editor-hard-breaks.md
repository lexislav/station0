---
title: Text editor drops hard line breaks and joins the words around them; captions are written unasked
status: open
priority: high
area: admin
created: 2026-12-22
related: [admin/assets/markdown-field.js, admin/templates/pages/edit.twig, admin/assets/vendor/README.md, tests/js/markdown-field.test.mjs]
---

## Problem

Opening an existing page in the admin and saving it, with only the title
changed, alters its body. Seen on 0.60.3 and 0.60.5 with the same result
(tanecnizona.cz, content imported from WordPress). Two separate causes.

### 1. Hard line breaks are lost (data loss)

The WYSIWYG mode of ToastUI 3.2.3 has no node for a Markdown hard break. It is
dropped when the Markdown is loaded, without even a space in its place:

| Stored Markdown | `getMarkdown()` after `Station0Markdown.create()` |
|---|---|
| `first.\` + newline + `second` | `first.second` |
| `first.` + two spaces + newline + `second` | `first.second` |
| `**first.**\` + newline + `second` | `**first.**second` |
| `- a\` + newline + `  b` | `* ab` |
| `> a\` + newline + `> b` | `> ab` |
| `first.<br>second` | `first.` + newline + `second` |

- It happens on load, before the editor does anything:
  `Station0Markdown.create()` always starts in `initialEditType: 'wysiwyg'`
  (`admin/assets/markdown-field.js`).
- `syncTextEditors()` (`admin/templates/pages/edit.twig`) then copies
  `getMarkdown()` of every open text block into the form on save, so blocks
  nobody touched are rewritten too.
- A plain ToastUI editor without Station0's code does the same. Starting in
  Markdown mode keeps the break; switching to WYSIWYG loses it.
- `type: markdown` fields use the same `create()`. They write to their
  textarea only on `change`, so there the loss should need an edit of that
  field (read from the code, not tested).

### 2. Empty gallery captions are filled in on page load

`edit.twig`, "Pre-fill empty captions from image filename" (commit 60b529a):
every list row with a `src` and an empty `caption` gets
`filenameToCaption(src)` when the form opens. The next save stores it, and
the site shows captions such as "20140429 4058" that nobody wrote. An editor
who empties a caption on purpose gets it back on the next open and save.

### Minor: autolinks are rewritten

`<https://example.com/x>` is saved as
`[https://example.com/x](https://example.com/x)`. The page looks the same, but
the revision diff shows a change. Not worth a fix by itself.

## Why it matters

The text is damaged silently: there is no warning, and the editor changed
something else. On tanecnizona.cz (local copy, 2026-12-22) 641 of 1,221
articles contain a hard break, 6,226 breaks in total; each of these articles
loses its breaks on the first save. Joined words ("smutné.Nicméně") also hurt
search and typography. Any site with imported or hand-written Markdown is
affected.

The captions affect fewer pages (2 galleries on that site), but publish
text the editor never saw as a change.

## Steps to reproduce

1. Save a page file with a text block body of `first.\` + newline + `second`
   and a gallery block with one image (`src`, `alt`, no `caption`).
2. Open it in the admin, change only the title, save.
3. The file now has `first.second` and a `caption` made from the file name.

## Proposed fix

**Hard breaks**, one of:

- *Teach the editor the break* (preferred): keep it as a real line break in
  WYSIWYG and write it back as a hard break. To be explored: a ToastUI plugin
  or converter for the missing node. `customMarkdownRenderer` alone covers
  only the way out; the break is already gone on the way in.
- *Guard, as a safe first step*: write a block back only when the editor
  changed it (compare with `getMarkdown()` taken right after `create()`, else
  submit the stored text). This stops untouched blocks from being rewritten
  and also keeps autolinks. A block that is edited still loses its breaks, so
  a block with hard breaks could open in Markdown mode until the converter
  exists.

Pitfalls:

- Replacing the break with `<br>` before loading is not enough: ToastUI saves
  that as a plain newline, which CommonMark renders as a space, not `<br>`.
  The words no longer join, but the line break is still lost.
  Storing `<br>` doesn't work either: the renderer escapes HTML
  (`html_input: escape`), so visitors would see the tag.
- Don't edit `admin/assets/vendor/toastui-editor-all.min.js`; its checksum is
  in the vendor README.
- `\` + newline inside code blocks and code spans is not a break.
- Check the other users of the editor's Markdown: splitting a block
  (`block-split.js`), paste, Layout columns, lazy list fields and
  switching between Markdown and WYSIWYG.

**Captions:** remove the fill on page load. Keep the one after an upload,
where the editor sees the text appear (`edit.twig`, upload handlers).

## Done when

- Opening and saving a page without touching a text block leaves its body
  text byte for byte the same.
- Editing a paragraph next to a hard break keeps the break, in paragraphs,
  lists and quotes, for both `\` and two-space breaks, and after switching
  modes back and forth.
- An empty caption stays empty after open and save; a new upload still gets
  its suggested caption.
- Tests cover the round trip with the real ToastUI bundle (the current
  `tests/js` run on a minimal DOM without it, so this needs a browser or a
  fuller DOM) and the captions.
- `CHANGELOG.md` names the fix and warns that pages saved in the admin
  earlier may already have joined words. Lost breaks can't be restored from
  the file; they need a backup or the import source.
