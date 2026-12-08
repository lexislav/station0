---
title: Required fields — `required: true` in page, block and collection schemas
status: open
priority: high
area: content
created: 2026-12-08
related: [src/Support/FieldSchema.php, src/Service/PageFields.php, src/Controller/Admin/PageController.php, src/Controller/Admin/CollectionController.php, admin/templates/pages/_fields.twig]
---

## Problem
Field schemas (manifest `fields`, block `schema.yaml`, `_collection.yaml`)
have no `required` key — only task params do (`TaskRegistry`). An editor can
save an article without its category, author, summary or an image's `alt`.
`PageFields::apply()` just sanitizes what was posted.

## Why it matters / why deferred
A magazine migration (~1,200 articles, inexperienced editors) needs listings,
author pages and SEO that rely on those fields being set. Not needed by the
small sites so far.

## Proposed fix
- Schema key `required: true` on any input type (not `info` / `list` itself;
  `list` may take `min: 1`). Also on list item sub-fields (`alt` per image).
- Server: validate after sanitizing in `PageController` create/update and
  `CollectionController` create/update → 422 re-render with the input kept and
  an error per field (`errorKey` `field_required` + field label). Block fields
  validated per block. Only when the page/item is saved as **published** or
  scheduled? Decide: drafts may stay incomplete (recommended — editors save
  work in progress).
- Translations: shared (`translate: false`) fields are checked on the default
  tab only.
- Client: HTML `required` + marker in `_fields.twig`; a required field on a
  hidden tab already opens its tab (0.16.0) — reuse; JS-built list items get it
  too.
- Plugin field sections and task params keep their own rules.

## Done when
- Tests: missing required page field / block field / list sub-field / item
  field → 422 with the input kept; draft save allowed (if chosen); translation
  tab skips shared fields.
- CLAUDE.md "Block schema format" + skeleton AGENTS.md field table mention
  `required`.
