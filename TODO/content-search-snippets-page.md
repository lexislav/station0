---
title: Search — build snippets only for the results shown
status: open
priority: medium
area: content
created: 2026-12-31
related: [src/Service/SearchIndex.php, src/Service/ContentSearch.php, docs/search.md, TODO/content-search-fuzzy.md, TODO/content-search-public-endpoint.md]
---

## Problem
`SearchIndex::search()` computes `highlight()` and two `snippet()` calls for every
row it returns. `ContentSearch::site()` and `admin()` ask for `CANDIDATES` (500)
rows, apply the visibility, language and access rules, and then show 10 (public
default) or 20 (⌘K). The snippets of the rest are thrown away.

It is computation, not reading. The SQL alone on a copy of a magazine's index
(~1,400 pages), MacBook, median of 9 runs, 31 Dec 2026:

| query | rows | now | without snippets | snippets of the first 10 |
|---|--:|--:|--:|--:|
| `tanec` | 500 | 97 ms | 3 ms | 5 ms |
| `současný tanec` | 185 | 34 ms | 2 ms | 6 ms |
| `laban` | 12 | 2 ms | < 1 ms | 2 ms |

So a common word would take about 8 ms instead of 97; the snippets of the first
10 were identical both ways.

## Why it matters / why deferred
Common words are the slowest pages of a site with many articles, and they
react most to a slow or busy CPU: on that magazine's shared hosting `tanec` takes
about 500 ms on the server, other pages about 200 ms. Nothing is broken, and
queries with few results gain nothing. Search as you type
(`content-search-public-endpoint.md`) would run this query on every pause.

## Proposed fix
Two steps:

1. `search()` returns the candidates in order without `titleHtml` /
   `snippetHtml`, with the `fts` rowid (`docs.id`).
2. A second method, e.g. `marks($query, array $ids)`, runs `highlight()` /
   `snippet()` with the same `MATCH` and `rowid IN (…)`, and is called for the
   page after `array_slice()` in `site()`, and for the rows `admin()` returns.

Mind:
- `highlight()` / `snippet()` need the `MATCH` in the second query too.
- `total` and the search log still count every candidate that passes the rules.
- The index may change between the two queries (another request's sync): a row
  that is gone gets the plain escaped title and an empty snippet, never an
  error. `damaged()` handles a failure of the second query like the first.
- Keep the choice between the body and the fields snippet, and the keys of the
  results: templates print `titleHtml` / `snippet`.
- No change of the tables, so no new `FORMAT`.

## Done when
- Results, order, `total` and marked text are the same as before for the public
  search (first and later pages, `kinds`, `collections`, translations) and for ⌘K; the
  tests in `tests/Service/SearchIndexTest.php` and `tests/Admin/SearchAppTest.php` cover it.
- A test shows that snippets are built only for the rows returned.
- `docs/search.md` and `CHANGELOG.md` updated, this file deleted.
