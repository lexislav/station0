---
title: Picture references in angle brackets are not resolved on the site
status: open
priority: medium
area: content
created: 2026-12-24
related: [src/Service/PageRenderer.php, admin/assets/markdown-field.js]
---

## Problem
`![Lake](<my lake.jpg>)` is valid Markdown for a name with a space, but the
regex of `PageRenderer::rewriteMarkdownAssets()` does not match it: the page gets
`<img src="my%20lake.jpg">`, a broken picture. `my%20lake.jpg` works. A title in single quotes
(`lake.jpg 'Lake'`) and a description with brackets (`![a [b] c](lake.jpg)`) miss
the regex the same way.

The admin's editor shows both (0.63), so an editor can't see that the site does
not. Before 0.63 any edit of the text in the WYSIWYG mode rewrote the brackets to
`%20` and so repaired the page by accident; now the reference stays as typed.

## Why it matters / why deferred
Only hand-written or imported content: uploads get names without spaces. Public
rendering was out of scope of the editor fix.

## Proposed fix
Resolve on the parsed document (`Image` nodes) instead of the source text, which
also covers the other two. Mind code blocks (the
regex rewrites inside them today) and the render cache.

## Done when
`<my lake.jpg>`, `lake.jpg 'title'` and `![a [b] c](lake.jpg)` render from `/media/…`, with
thumbnails, in pages and collection items; tests for each.
