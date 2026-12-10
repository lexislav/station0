---
title: "Paste as blocks: split pasted content into text and image / gallery blocks"
status: open
priority: low
area: admin
created: 2026-12-10
related: [docs/editor-paste.md, admin/assets/paste.js, src/Support/PasteMarkdown.php, src/Service/BlockRegistry.php, src/Service/TemplateBlocks.php, TODO/blocks-markdown-field-type.md]
---

## Problem
Clean paste (0.22, `docs/editor-paste.md`) puts everything pasted into the
one `text` block at the caret, images included as Markdown images. A
magazine article copied from Google Docs is text with photos in between;
on a builder page the editor then cuts it into blocks by hand (text, image
or gallery, text …) and re-uploads the photos into the image fields.

## Why it matters / why deferred
Worth it for long articles, but it needs a design decision the core can't
guess: which block type of a site is "the image block" and which of its
fields take the file, alt and caption. The skeleton's `gallery` has
`images: list` of `{src, caption, alt}`, other sites have a single-image
`figure` block, some none. Deferred from the paste-cleanup change
(2026-12-10) rather than hard-coding the demo's gallery.

## Proposed fix
The converter already knows the structure; split its output into segments
`[{kind: 'text', markdown}, {kind: 'images', items: [{src, alt, caption}]}]`
(`PasteMarkdown::segments()`, consecutive images / a figure with
figcaption = one images segment). The admin offers it as an explicit
action — a "Paste as blocks" button in the builder head (reads
`navigator.clipboard.read()`, needs a secure context) or a choice in the
paste notice ("Split into blocks") after a normal paste into an empty text
block — never as the default paste.

Mapping a segment to a block type, options:

1. **Schema hint (recommended):** a block declares itself the paste target
   in `schema.yaml`:
   ```yaml
   paste: images          # or paste: { images: images, src: src, alt: alt, caption: caption }
   ```
   The short form maps by field type: the first `list` whose item has an
   `image` field (else the first `image` field), `alt` / `caption` by name.
   Only types in the page's effective `allowedBlocks` count;
   `PageController::blockTypeData()` passes `pasteTargets` to the JS.
2. **Convention only:** the first allowed block with an `image` field (or a
   list of them). No schema change, but surprising on sites with several
   image blocks (hero, person, …).
3. **Template manifest:** `paste: {images: gallery}` in
   `<template>.blocks.yaml` — per template instead of per block type; more
   control, more to configure.

Without a target the images stay in the text block (today's behavior).
Text segments always go into `text` blocks (built in); if `text` is not in
`allowedBlocks`, the action is not offered.

JS: `addBlock(type)` + fill the fields (the same path as a manual add, so
defaults, collapse state and dirty flag stay right); images uploaded as in
clean paste. A translation tab with `structureLocked` never offers it.

## Done when
- A Google Docs article with photos pasted via "Paste as blocks" into a
  builder page yields text / gallery / text blocks with the photos uploaded
  into the gallery's image fields (alt, caption filled when present).
- No action offered when the template allows no `text` block or the
  structure is locked; images stay in text without a target.
- Converter tests for `segments()`, an app test for `pasteTargets`, docs
  (`docs/editor-paste.md`, CLAUDE.md block schema format) and the skeleton's
  gallery schema + `/guide` topic updated.
