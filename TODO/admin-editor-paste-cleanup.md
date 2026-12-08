---
title: Clean pasted Word / Google Docs content in the Markdown editor
status: open
priority: low
area: admin
created: 2026-12-08
related: [admin/templates/pages/edit.twig]
---

## Problem
Pasting from Word / Google Docs into ToastUI's WYSIWYG mode brings
`&nbsp;`, empty paragraphs, spans with inline styles, `<b style=…>` wrappers
and smart-quote / soft-hyphen leftovers into the Markdown. Rendering is safe
(`html_input: escape`), but the stored text gets noisy and stray HTML shows
up escaped.

## Why it matters / why deferred
Editors of a magazine paste from Docs daily. Cosmetic, nothing breaks.

## Proposed fix
ToastUI paste hook (`beforeConvertWysiwygToMarkdown` / custom paste handler)
in `edit.twig`: strip `style` / `class` / Office namespaces, unwrap spans and
fonts, collapse `&nbsp;` runs and empty paragraphs, drop soft hyphens and
zero-width chars, keep headings, lists, links, bold / italics. Server side
optionally normalize the same whitespace in `PageController` on save.

## Done when
- Manual check with a Word and a Docs sample; JS unit or browser test if the
  admin JS gets a test setup.
