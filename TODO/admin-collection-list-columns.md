---
title: Content listings — configurable columns and sorting (`list:`), collection items first
status: open
priority: medium
area: admin
created: 2026-12-18
related: [admin/templates/collections/items.twig, admin/templates/pages/list.twig, TODO/admin-ui-redesign.md, TODO/content-query-scale.md, src/Service/StreamRecords.php, docs/content-query.md]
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

### Where content is listed today (no shared component)
`.data-table` is only a CSS class; every screen writes its own markup:

| Listing | Template | Markup |
|---|---|---|
| Collection items | `collections/items.twig` | own `<table>`, 3 hand-written cells |
| Collections overview / group view | `collections/_table.twig` | `<table>` of collections (not items) |
| Stream records panel (Streams tab, groups) | `pages/list.twig` | `<ul>` of `.stream-record-row`, fixed CSS grid (`grid-template-columns: 7rem 5rem 6rem…`), drag & drop in custom streams, keyboard reorder, filters, pager |
| Stream preview in the tree | `pages/list.twig` | `.stream-preview-row`, first three records |

So "columns in content listings" is two targets with different UIs: the
collection item table (this item) and the stream records rows (follow-up
below). A single shared listing component would be a refactor of its own
and is **not** proposed — the column *model* is shared instead.

## Proposed fix

**Shape:** one generic column model (`Service\ListColumns`) + one cell
partial (`@admin/_list_cell.twig`), working for `CollectionItem` and
`Page` alike; the collection item table adopts it now, stream records
later without redoing value / label / sort rules.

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

### Cell rendering (by field type, one partial `@admin/_list_cell.twig`)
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
- `Service\ListColumns` (new, container): entity-agnostic — works on
  `CollectionItem` and `Page` through one accessor per built-in key
  (`title`, `slug`, `status` = own state, `sort`, `publishAt`,
  `expireAt`, `updated` = index mtime; pages add `template`,
  `publishedAt`) and `extra` for schema fields.
  `columns(array $list, array $fields, string $kind)` (normalize +
  validate against the field schema: `_collection.yaml` fields, or for
  pages the child templates' manifest fields via `TemplateBlocks::fields()`),
  `rows(iterable $entities, $columns)` (display value + sort key per cell;
  select labels resolved **once per column** with `FieldOptions`, then a
  map lookup per row — never per row, `options_from: pages` would rebuild
  the option list each time), `sort($rows, $key, $dir)` (`SortKey`).
  Keeps the controllers thin, unit-testable without HTTP.
- `@admin/_list_cell.twig`: renders one cell by column type (value,
  label, swatch, thumb, date, state pill); used by the table now and by
  the stream rows later.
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
- A shared listing component for tables and stream rows (refactor of its
  own, see "Where content is listed today").
- Editor-chosen columns (per-user column picker).

### Follow-up: stream records (after this item lands)
Same `list:` key in the stream's child template manifest
(`<template>.blocks.yaml`; several child templates ⇒ the first that
declares one, columns of a field missing in a template = empty cells).
`StreamRecords` passes its rows through `ListColumns`; sorting by a
column only for date / title streams (a `custom` stream's order is
`Sort:`, dragging stays the only reorder — a column sort there would be a
view that disables the handles). Cost: roughly **half again** this item —
the rows are a flex / grid list, not a table (fixed grid columns, narrow
screen wrapping in `pages/list.twig` @media, position numbers, drag
handles, the tree preview), and the filter / pager query strings must
carry `sort` / `dir`. Write a separate TODO when starting it.

## Done when
- `ListColumns` + `_list_cell.twig` exist and are entity-agnostic (a unit
  test feeds it `Page` objects too), the collection item table is built
  from them.
- `_collection.yaml` `list.columns` / `list.sort` work as above; no `list:`
  = identical HTML to today (app test asserts the header row).
- Unit tests (`tests/Service/ListColumnsTest.php`) for column normalization (unknown key, `info`, clash with a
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
