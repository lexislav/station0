---
title: Full-page cache for anonymous visitors
status: open
priority: low
area: content
created: 2026-12-07
related: [docs/content-index.md, docs/routing.md, src/Service/PageCache.php]
---

## Problem
Every anonymous page view still runs the outer Twig template (menu, listings,
collections). With the content index those are cheap, but a stored HTML
response would skip PHP rendering altogether.

## Why it matters / why deferred
Optional extra speed, deferred from `content-index.md`. Correctness first:
Last-Modified / 304 already make repeat views cheap for caches in front.

## Proposed fix
Cache the rendered response of anonymous, session-less `200` page views keyed
by public path + language + access level, invalidated by the same signals as
`Last-Modified` (`content.version` / index refresh, `FileCache::flushedAt()`,
templates' mtime, `VisibilityHorizon`). Never for previews, forms (session
used), signed-in visitors or `httpCache: false`. Off by default.

## Done when
- Tests: hit / miss, invalidation by save, hand edit (mtime mode), scheduled
  publish, template change; never served to signed-in visitors.
- Benchmark next to `ContentIndexBenchTest`; docs in `docs/routing.md`.
