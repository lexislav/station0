---
title: Collection item list — configurable columns and sorting (`list:` in `_collection.yaml`)
status: open
priority: medium
area: admin
created: 2026-12-18
related: [TODO/admin-ui-redesign.md, TODO/content-query-scale.md, src/Service/StreamRecords.php, docs/content-query.md]
---

## Problem
`/admin/collections/{name}` (`CollectionController::items()` →
`admin/templates/collections/items.twig`) always shows the same three
columns: title (+ slug, language / plugin badges), status, sort. Rows come
from `CollectionRepository::items($name, true)`, fixed order `Sort:` then
title; no column can be sorted, no paging.

An editor of a `banners` collection wants to see at a glance **title,
position, release and due date** (publish / expire) and sort by any of
them — today they open each item.

## Why it matters / why deferred
Collections are used for scheduled content (banners, events, offers) whose
key facts live in schema fields and visibility dates. Without columns the
list is just names. Not done yet: the list was never touched beyond the
0.16 restyle.

## Proposed fix

### Configuration (per collection, `_collection.yaml`)

```yaml
label: Banners
fields:
  position: { type: select, label: Position, options: {top: Top bar, side: Sidebar} }
  …
list:
  columns: [title, position, publishAt, expireAt, status]
  sort: -publishAt          # default order of the list; omitted = Sort, then title
```

- `columns`: list of keys; a key is either a **built-in** — `title`
  (always present, first, carries slug + badges as today; listed only to
  place it), `slug`, `status` (visibility pill), `sort`, `publishAt`,
  `expireAt`, `updated` (index mtime) — or a **schema field name**. A dict
  form for overrides: `{field: position, label: Placement, sortable:
  false, align: right}`. Unknown keys / display-only (`info`) fields
  dropped with one warning in `app.log` (like `allowedBlocks`).
- No `list:` ⇒ today's columns (title, status, sort), so nothing changes
  for existing sites.
- Name clash: a schema field named `status` / `publishAt` / `expireAt`
  already wins over the visibility key
  (`CollectionRepository::claimedVisibilityKeys()`); the column follows the
  same rule.
- Keys case-insensitive (front-matter keys are lower-cased on read).

### Cell rendering (by field type, one partial `collections/_cell.twig`)
- `text` / `number`: as stored (number right-aligned, tabular figures).
- `select`: the option **label**, not the stored slug — reuse
  `FieldOptions` (resolve once per request for the column, not per row;
  `options_from` labels via the existing lookup; missing value = "(not
  found)" like the form). `multiple: true` ⇒ labels joined / small tags.
- `boolean`: ✓ / —. `color`: swatch + hex. `image`: small
  `|thumb(48, 48, 'cover')` of `/media/_collections/…`. `file`: filename.
- `textarea` / `markdown`: plain text (`RichText::text()` for markdown),
  truncated with `title=` full text.
- Dates (`publishAt`, `expireAt`, `updated`): admin locale format, the
  state colour of `_visibility_status.twig` where it helps (scheduled /
  expired). Empty = `—`.
- `list`: row count.

### Sorting
- Column headers are links `?sort=<key>&dir=asc|desc` (state in the URL,
  like `StreamRecords::queryString()`); `aria-sort` on the active header.
- Comparison with `Support\SortKey` (shared with `FieldOptions` `sort_by`
  and `ContentQuery`): numeric-aware, missing values last in both
  directions, stable, ties by title (Collator). Selects sort by **label**,
  dates by timestamp (`publishTime()` / `expireTime()`), status by the
  state order draft · scheduled · live · expired · archived.
- Default order = `list.sort` (`-field` = descending), else today's
  `Sort` → title. Remember the last chosen sort per collection in
  localStorage (`s0_collectionSort:<name>`) only if cheap; URL wins.
- The sort is a **view** only — never writes `Sort:`.

### Where the code goes
- `Service\CollectionList` (new, small; or a static helper beside
  `StreamRecords`): `columns($schema)` (normalize + validate), `rows($items,
  $columns)` (cell values + sort keys), `sort($rows, $key, $dir)`. Keeps
  the controller thin and is unit-testable without HTTP.
- `CollectionController::items()` passes `columns`, `rows`, `sort`, `dir`,
  sort URLs. Index only — no item bodies read (`CollectionItem::$body` is
  deferred; don't touch it).
- Translations: list stays in the default language (`in('')`), select
  labels via `FieldOptions` `$labelLang` as in the forms.
- Narrow screens: extra columns wrap / scroll horizontally in the existing
  `.data-table` container; title column sticky.

### Out of scope (separate items if wanted)
- Paging / filters for large collections (state, select fields, title
  search) — the stream records view already has them; a later step can
  move the collection list onto the same `QueryResult` + pager partials.
- The same `list.columns` for **stream records** (child template manifest
  `<template>.blocks.yaml` → `list:`) — different UI (row list, drag in
  custom streams); design once this one has settled.
- Editor-chosen columns (per-user column picker).

## Done when
- `_collection.yaml` `list.columns` / `list.sort` work as above; no `list:`
  = identical HTML to today (app test asserts the header row).
- Unit tests for column normalization (unknown key, `info`, clash with a
  visibility key, dict form) and sorting (numeric, select by label, dates,
  missing last, stable, desc).
- App test (`tests/Admin/CollectionListColumnsAppTest.php`): banners-like
  fixture with a `position` select + publish / expire dates — cells show
  labels and dates, `?sort=expireAt&dir=desc` orders rows, invalid `sort`
  falls back to the default, `aria-sort` set.
- Docs: `_collection.yaml` reference (README / `docs/` collections section),
  CLAUDE.md "Collections"; skeleton: `banners` demo gets a `position`
  field + `list:` with dates, AGENTS.md Collections section, `/guide`
  topic, wipe-demo manifest rebuilt.
