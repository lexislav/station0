---
title: Content queries on very large collections (prefilter / SQLite mirror)
status: open
priority: low
area: content
created: 2026-12-08
related: [docs/content-query.md, src/Service/ContentQuery.php, src/Service/ContentIndex.php]
---

## Problem
`ContentQuery` builds a `Page` / `CollectionItem` object for every candidate
(from the index, no file reads) and filters in memory. With tens of
thousands of items, building the objects dominates (≈ 25 ms for 10,000
items in `version` mode), and every `pages()` without `parent` walks
`ContentRepository::all()`.

## Why it matters / why deferred
Fine for typical sites (hundreds to a few thousand entries); shipped without
it in 0.18 to keep the first version simple and exactly consistent with the
listings (translation merge, visibility, access per candidate).

## Proposed fix
- Prefilter on raw index meta for keys that cannot change through a
  translation (`template`, shared fields) before building objects.
- Or an SQLite mirror of front matter (`json_extract`) behind the same
  `ContentQuery` interface, synced like `RelationIndex`.

## Done when
- Bench (`ContentIndexBenchTest` style) shows a 10k-item `collection(name,
  {where, limit})` well under the cost of building all items; same results
  as today in the existing `ContentQueryTest`.
