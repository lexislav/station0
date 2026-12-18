---
title: Stream records — configurable columns and sorting (`list:` in the child template manifest)
status: open
priority: low
area: admin
created: 2026-12-18
related: [src/Service/ListColumns.php, admin/templates/_list_cell.twig, src/Service/StreamRecords.php, admin/templates/pages/list.twig]
---

## Problem
0.46 gave the collection item list configurable columns (`list:` in
`_collection.yaml`, `Service\ListColumns`, `@admin/_list_cell.twig`). The
stream records panel (`pages/list.twig`, `StreamRecords`) still shows its
fixed set: title, template, state, updated, languages, position.

## Why it matters / why deferred
Streams (blog, news, products as pages) have the same need — a category, a
price, a publish date at a glance. Deferred because the records are not a
table: `.stream-record-row` flex / grid rows with fixed grid columns
(`grid-template-columns: 7rem 5rem 6rem…`), narrow-screen wrapping in the
`@media` rules of `pages/list.twig`, position numbers, drag handles and
keyboard reorder in custom streams, the tree preview (first three
records). Roughly half the work of the collection list again.

## Proposed fix
- Same `list:` key in the stream's child template manifest
  (`<template>.blocks.yaml`); several child templates ⇒ the first that
  declares one; a field missing in a record's template = empty cell.
  Fields via `TemplateBlocks::fields()`; `ListColumns::columns(…, 'page')`
  already knows the page built-ins (`template`, `publishedAt`).
- `StreamRecords` / `PageController::withRecords()` run the shown rows
  through `ListColumns::rows()` (after the slice — only the page shown),
  cells via `_list_cell.twig` (mtime closure = `ContentIndex::mtimeOf()`).
- Sorting by a column only for date / title streams; a `custom` stream's
  order is `Sort:` and dragging stays the only reorder (a column sort
  there would have to disable the handles). The sort must happen before
  the slice, so it goes into `StreamRecords::query()`; `queryString()`
  carries `sort` / `dir` through filters and the pager.
- Layout: extra grid columns in `.right-meta`, hidden below the narrow
  breakpoint like `.tpl` / `.updated` today; or switch the records panel to
  a `.list-table` when a `list:` is configured.

## Done when
- A stream with a `list:` in its child manifest shows those columns in the
  records panel and the group view; sorting works in date / title streams
  and keeps filters + pager; custom streams keep dragging.
- App test next to `StreamRecordsAppTest`; docs `ordering.md` "Stream
  records view", README, CLAUDE.md; skeleton blog demo + `/guide` topic.
