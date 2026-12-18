---
title: Choose the Markdown editor's buttons per field and for text blocks
status: open
priority: medium
area: admin
created: 2026-12-18
related: [admin/assets/markdown-field.js, src/Support/MarkdownFormat.php, src/Service/TemplateBlocks.php, src/Controller/Admin/PasteController.php, README.md]
---

## Problem
The toolbars are fixed per `format:` (`TOOLBARS` in `markdown-field.js`).
Two needs from a real site (a culture magazine) can't be met:

1. **A perex with bold, italic and link only.** `format: inline` is the
   narrowest choice. It also offers strikethrough and inline code, and the
   rendered HTML keeps `<s>` and `<code>`. Editors then use them where the
   house style has none.
2. **A smaller text-block toolbar.** The `text` block is always `full`:
   heading picker, bold, italic, strike, line, quote, lists, task list,
   indent / outdent, table, link, inline code, code block. A magazine needs
   neither the task list, the table nor the code block. Today
   `textBlock: {images}` is the only setting.

## Why it matters / why deferred
Every button an editor sees is one they will use. Content then needs
cleaning by hand, and the site CSS has to style markup it never wanted.
This was found while setting up the site, and the core was not changed
then.

## Proposed fix
- **Fields:** `tools: [bold, italic, link]` on a `type: markdown` field,
  next to `format:`. It narrows the format's set and never widens it.
  Unknown names are ignored. Names follow ToastUI / the picker: `heading`,
  `bold`, `italic`, `strike`, `code`, `quote`, `ul`, `ol`, `task`,
  `indent`, `outdent`, `table`, `link`, `codeblock`, `hr`, `image`.
- **Text blocks:** a `textBlock: {format, tools}` in the template manifest,
  with a site default in config, the same way as `images` (the manifest
  wins). For example: `textBlock: { tools: [heading, bold, italic, link,
  quote, ul, ol] }`.
- **Clean paste and render:** both follow the allowed set, not only the
  format. `MarkdownFormat::restrict()` takes the list: a dropped `strike`
  unwraps `~~`, dropped `code` keeps the text, a dropped `table` becomes
  paragraphs, as `basic` / `inline` already do. The stored Markdown is
  never rewritten.
- **Show original / Markdown tab:** unchanged.

## Done when
- A field with `format: inline, tools: [bold, italic, link]` shows three
  buttons. Pasted or hand-written `~~x~~` and `` `x` `` render as plain
  text.
- `textBlock: {tools: […]}` in a manifest and in config changes the text
  block's toolbar, and the manifest wins.
- Tests: `MarkdownFormatTest` (restrict by tools), `MarkdownFieldAppTest`
  (data attribute), `markdown-field.test.mjs` (toolbar built from tools),
  `PasteAppTest`.
- README "Rich-text fields" and the `textBlock` section, AGENTS.md field
  table, CHANGELOG.
