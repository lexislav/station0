---
title: Collection item translations are not re-aligned to the default block structure
status: open
priority: low
area: collections
created: 2026-12-09
related: [src/Support/BlockMerge.php, src/Service/CollectionRepository.php, admin/templates/collections/form.twig, TODO/content-page-item-divergences.md, TODO/code-dry-core.md]
---

## Problem
Pages now keep a translation's block structure in step with the default body
when shared (`translate: false`) block fields exist (`BlockMerge::align()` in
`PageController::updateTranslation()` / `renderEditForm()`). Collection item
bodies merge shared block fields by position too, but the item form edits the
body as a raw textarea, and its translation save does not align — a translated
item body with blocks in another order loses its shared values.

## Why it matters / why deferred
Rare (block-list item bodies with shared fields are edited by hand in YAML);
out of scope of the page-editor fix.

## Proposed fix
Run `BlockMerge::align()` against the default item body in
`CollectionController`'s translation update (and show a notice when a stored
item opens re-aligned), as the page controller does.

## Done when
- A translated item body saved out of order keeps its shared block values; a
  test in `tests/Multilingual/`.
