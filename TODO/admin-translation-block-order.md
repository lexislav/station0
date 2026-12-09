---
title: Block order can be changed on a translation tab (shared block fields match by index)
status: open
priority: medium
area: admin
created: 2026-12-09
related: [src/Support/BlockMerge.php, admin/templates/pages/edit.twig, admin/templates/pages/_block_item.twig, docs/multilingual.md]
---

## Problem
On a `?lang=` tab of the page editor, blocks can be reordered (↑ ↓ buttons,
and since the drag & drop handles also by dragging) and added / removed.
`Support\BlockMerge` takes `translate: false` block fields from the default
body's block **at the same index and type**. A translation whose blocks are
in another order than the default's loses the shared values on those
blocks (they no longer match), and `stripBody()` on save strips them by the
same rule. `docs/multilingual.md` only says "keep block order equal across
languages".

## Why it matters / why deferred
Pre-existing (the ↑ ↓ buttons always allowed it); drag & drop makes it a
one-gesture mistake. Found while adding block drag & drop; out of that
change's scope.

## Proposed fix
- When the page has shared block fields (`sharedBlocks` non-empty) and the
  tab is a translation: no handle / ↑ ↓ / remove on blocks, no add-block
  (the structure follows the default language), plus a one-line hint why.
- Or: match by a stable block id instead of the index (bigger change,
  touches the body format).

## Done when
- A translation tab cannot put blocks out of step with the default body, or
  reordering keeps shared values; a test in `tests/Multilingual/`.
