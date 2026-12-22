---
title: A page whose blocks were all removed shows "[]"
status: open
priority: medium
area: content
created: 2026-12-22
related: [src/Support/BodyBlocks.php]
---

## Problem
With every block removed the builder posts `jsyaml.dump([])` = `[]`, which is
saved as the body. `PageRenderer::blocksOf('[]')` is not a block list (no first
element), so it becomes a text block with the text `[]`: visitors see "[]" and
the form reopens with a text block saying `[]`. Posted value checked in
headless Chrome, `blocksOf()` in PHP (2026-12-22).

## Why it matters / why deferred
Visible on the site, rare (pages usually keep a block). Rendering was to stay
exactly as it was in the change that found it.

## Proposed fix
Post an empty body when there are no blocks, and let `BodyBlocks::parse()`
return `[]` for an empty YAML list so stored files are fixed too. Mind the
translation: an empty body there means "follow the default".

## Done when
Removing all blocks gives an empty page and an empty builder; tests for both.
