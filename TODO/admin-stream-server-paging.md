---
title: Stream records view — server-side paging and filtering for large streams
status: open
priority: medium
area: admin
created: 2026-12-08
related: [admin/templates/pages/list.twig, src/Controller/Admin/PageController.php, docs/content-query.md, src/Service/ContentQuery.php]
---

## Problem
The stream records view renders every child as HTML and pages it client-side
(`stream-pagination` JS in `pages/list.twig`). A stream of ~1,200 articles
(magazine) means a heavy admin page, and there is no filter by state,
template, category or author — only the global ⌘K search.

## Why it matters / why deferred
Fine for streams of tens / hundreds. Becomes the editors' daily screen on a
magazine.

## Proposed fix
- `GET {adminPath}/streams/{path}?page=N&state=draft&q=…&<field>=…` rendering
  one page of records from the content index (no file reads), sorted by the
  stream's `ChildOrder`.
- Filters: state (draft / scheduled / live / expired / archived), template,
  select page fields of the child template (`options_from` values), text
  filter on title (reuse `ContentSearch` admin mode).
- Builds on `ContentQuery` (0.18, `docs/content-query.md`: where / sort / limit / offset)
  or share the implementation.

## Done when
- A 2,000-child stream view is one page of HTML; filters + paging keep in the
  URL; tests in `tests/Admin/`.
