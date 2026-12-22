---
title: Saving a page empties a top-level block whose type has no schema
status: open
priority: medium
area: admin
created: 2026-12-22
related: [admin/templates/pages/_block_item.twig, TODO/code-dry-core.md]
---

## Problem
A top-level block of a type the site has no `schema.yaml` for (renamed or
removed block directory, a typo in a hand-written file) opens in the builder
as a header without inputs. `collectBlocks()` then posts only `{type: …}`, so
any save of the page drops the block's data: `- type: ghost` / `text: Keep me`
is saved as `- type: ghost`. Reproduced 2026-12-22 with the real form in
headless Chrome. Extra keys of a known type (not in its schema) go the same
way — `collectFields()` builds the block from the inputs alone.

## Why it matters / why deferred
Silent content loss, but only for content whose block type is gone. Older than
the change that found it (`BodyBlocks::parse()`), so not part of it.

## Proposed fix
Show it as the locked `.is-unsupported` placeholder with `.block-raw` (as
nested unsupported blocks and elements without a type already are) with its own
note. For undeclared keys of a known type: keep the raw block next to the
inputs and lay the collected fields over it.

## Done when
A block of an unknown type and undeclared keys survive open + save (browser or
JS test + app test of the placeholder).
