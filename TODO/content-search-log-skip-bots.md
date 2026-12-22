---
title: Search log counts bots and measuring tools — skip them like analytics does
status: open
priority: medium
area: content
created: 2026-12-22
related: [src/Service/SearchLog.php, src/Service/ContentSearch.php, src/Plugin/Analytics/Detect.php]
---

## Problem

The search log (`'search' => ['log' => true]`, admin **Tools → Search log**)
records every first-page search, from anyone. `ContentSearch.php:114–115`
calls `$this->log->record(...)` whenever `$offset === 0`, and
`SearchLog::record()` (`src/Service/SearchLog.php:128`) checks only for an
empty or repeated query. There is no check of who is asking.

The analytics plugin does filter this traffic. `Collector::counts()` skips a
request when `Detect::isBot($ua)` matches (`src/Plugin/Analytics/Detect.php:26`:
empty or short UA, the `BOT` regex with `curl`, `lighthouse`, `check`,
`monitor`…, AI crawlers) or when `Accept-Language` is empty. The two
statistics an editor reads side by side therefore treat robots differently.

Seen on a production site (Taneční zóna, 0.60.12), 15–22 Dec 2026: speed
measurements added about **330 entries** to its search log. They came from
`curl` (UA `rychlost-bench/1.0`, no `Accept-Language`), PageSpeed Insights
(Lighthouse UA) and headless Chrome. None of these were counted in analytics.
Any uptime monitor, SEO crawler or scraper that follows a `/search?q=…` link
does the same. Search engines do too: they crawl search result URLs linked
from the site, e.g. a "search for this author" link.

## Why it matters / why deferred

The log exists so editors can see what visitors look for. Robot queries
inflate counts and push measured queries to the top of the list. Monitoring a
search page cannot be done without polluting the log. The current workaround
is to measure page 2 (`&p=2`, `offset > 0`, not logged), which is not the same
request: it renders a different slice and skips the log write. Low severity,
but every site with the log on is affected, and nothing in the admin shows the
pollution.

## Proposed fix

- Before `record()`, skip the write when the request looks automated: use the
  same rules as `Collector::counts()`, i.e. `Detect::isBot($ua)` or an empty
  `Accept-Language`. Probably also `Sec-Purpose` / `Purpose: prefetch` (`Detect::isPrefetch()`), as
  analytics does.
- `ContentSearch` has no request today. Either pass a "countable" flag in
  from where the Twig `search()` helper is built (`Bootstrap.php` ~636), or
  give `SearchLog` the server request / a small detector service.
  `{log: false}` already exists for a single call.
- Move `Detect::isBot()` (or a shared `RequestKind` helper) out of the
  analytics plugin into core, so the search log does not depend on an
  optional plugin being enabled.
- Do not log signed-in staff either? Analytics skips editors. Worth deciding
  together, and documenting next to the log option.

## Done when

- A first-page search with a bot UA (`curl/8`, `…Lighthouse…`, `…HeadlessChrome…`)
  or without `Accept-Language` does not change
  `search-log.sqlite`; a normal browser request still adds +1. Tests cover both.
- Search log and analytics share one bot rule (one place to update).
- `docs/` (search log section) and `CHANGELOG.md` say which requests are not
  counted.
