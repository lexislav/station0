---
title: Search log — what visitors search for and do not find
status: open
priority: low
area: content
created: 2026-12-07
related: [docs/search.md, src/Service/ContentSearch.php, src/Plugin/Redirects/Log.php]
---

## Problem
Nobody sees what visitors search for on the site, in particular queries
with no results — the most useful signal for missing content.

## Why it matters / why deferred
Comparable search plugins (Relevanssi) offer it; it was out of scope for the
first search PR (the core + ⌘K).

## Proposed fix
- Option `'search' => ['log' => true]`: `ContentSearch::site()` records the
  normalized query (lower-case, trimmed, max 100 chars), result count, day
  and language in a SQLite table (`station0_search_log`, counters per
  query + day, capped and pruned like the redirects 404 log).
- Admin screen "Search log" (Tools): top queries, queries without results,
  filter by period; link "search this in ⌘K".
- Never store IPs or visitor identity.

## Done when
- Log table + pruning + admin screen + tests; `docs/search.md`.
