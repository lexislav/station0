---
title: Turn typography off for one field, block or Markdown call
status: open
priority: low
area: content
created: 2026-12-15
related: [docs/typography.md]
---

## Problem
Typography (`Support\Typography`, 0.32) is on or off per language only.
It runs on every Markdown render: page bodies, `text` blocks, collection
item bodies, `markdown` fields (`PageRenderer::richText()`) and the
`|markdown` filter (`PageRenderer::markdown()` → `toHtml()`). Some content
should stay exactly as typed, for example a table of figures, code-like
text outside backticks, or button labels. Today such content can't opt out.

Template output (menus, `{{ page.title }}`) is never touched unless the
template uses `|typo`, so a Twig `{% notypography %}` tag would have no
effect: the Markdown is already converted before Twig prints it.

## Why it matters / why deferred
Nobody has hit it yet. The user decided on 2026-12-15 to wait until someone
reports it.

## Proposed fix
- Schema key `typography: false` on a field (block `schema.yaml`, template
  manifest, `_collection.yaml`), honoured by
  `PageRenderer::resolveFields()` / `richText()`. A `text` block could take
  `typography: false` in its stored data or in its schema.
- Filter option `{{ text|markdown(typography: false) }}`.
- Cache: the render key already carries the rules signature. A per-field
  switch changes the output only through the schema, so a schema change
  must still invalidate it (manifest / schema mtimes are already part of
  `Last-Modified`; check `FileCache` keys).
- Maybe later: page front matter `Typography: false`.

## Done when
- Tests: a field and a block with `typography: false` render the raw
  Markdown output; `|markdown(typography: false)` too; other fields are
  still typeset.
- `docs/typography.md` and the CLAUDE.md typography section describe the
  switch.
