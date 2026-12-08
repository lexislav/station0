---
title: Query helper and reverse relations on top of the content index
status: open
priority: medium
area: content
created: 2026-12-07
related: [docs/content-index.md, src/Service/ContentIndex.php, docs/search.md, plugin-content-api.md, src/Service/FieldOptions.php]
---

## Problem
The content index (`ContentIndex`) makes listings cheap, but templates
and the planned API can still only ask for "children of X" or "all items of a
collection" and filter / sort / page in Twig. There is no way to ask "articles
in category X, newest first, 10 per page", and no reverse lookup ("which pages
/ items point at this item through an `options_from` select").

## Why it matters / why deferred
Deferred from `content-index.md` to keep that change to the storage and
freshness layer. Needed by `plugin-content-api.md` (list endpoints with
filters) and useful for any blog / catalog template.

## Proposed fix
- `pages({parent, template, where, sort, limit, offset, includeUnlisted})` and
  `collection(name, {where, sort, limit, offset})` Twig functions (the latter
  backward compatible with `collection(name)`), evaluated over the index's
  raw front matter in memory; Visibility + AccessPolicy + translations applied
  per candidate exactly like `children()` / `items()` (build `Page` /
  `CollectionItem` only for the slice returned). `where` on front-matter keys
  (lower-cased), `sort` `-field` = desc with the numeric-aware compare of
  `FieldOptions`.
- Reverse relation map, computed from the index when first asked (not stored):
  select fields with `options_from` (block schemas, manifests, collection
  schemas) → value ⇒ referrers. Admin: "Used by" on an item / page; delete
  warnings.
- Very large collections (≫ 10k items, where building objects dominates):
  consider an SQLite mirror with `json_extract`, keeping the repository
  interface.

## Overlap: child order (0.18)
`Station0\Support\PageOrder` already sorts pages by date (`PublishedAt` →
`PublishAt` → `Updated` → mtime), title (Collator) or `Sort:`, with the
title → slug tie-break. `child_pages(…, order: 'title-asc')` takes one of its
modes. A `pages({sort})` helper should accept these mode names too, defaulting
to the parent's `ChildOrder`, and reuse `PageOrder::sort()` /
`dateOf()` instead of a second comparator.

## Done when
- Tests: filtering, sorting, paging, drafts / members-only excluded publicly,
  translations; no `.txt` parsed (`ContentIndex::parsedCount()` 0 on a fresh
  index).
- README + `docs/content-index.md` section, skeleton example (blog paging).
