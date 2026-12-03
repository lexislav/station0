---
title: Normalize public page URLs — one URL per page (trailing slash, case)
status: open
priority: medium
area: content
created: 2026-12-03
related: [docs/seo.md, src/Controller/PageController.php, src/Middleware/LanguageMiddleware.php, docs/redirects.md]
---

## Problem

The same page answers 200 on several URLs. Checked on the skeleton
(2026-12-03): `/guide`, `/guide/` and `/GUIDE` all render the guide page,
without a redirect. Since 0.15.0 the `seo` plugin puts a canonical tag on
them (`docs/seo.md`), but only where the plugin is on, and the duplicate
URLs still answer 200.

## Why it matters / why deferred

Duplicate URLs split ranking signals and crawl budget, and a page can be
indexed under a form editors never linked to. Found by the discoverability
audit. It is a routing question, not SEO markup, so it belongs in core rather
than in the plugin.

## Proposed fix

- In `PageController` (or a small middleware before routing), for GET/HEAD
  page requests: when the requested path differs from the canonical form,
  301 to it in **one hop**, keeping the query string. Canonical form:
  no trailing slash (except `/`), slugs as stored (lower-case), with the
  language prefix and translated slug (combine with the existing
  non-canonical `publicPath` 301, so `/EN/About/` doesn't take two hops).
- Leave `/media`, `/thumb`, the admin, action paths and plugin public routes
  alone. Asset filenames may be case-sensitive.
- Collapse `//` runs. Decide on `index.php` / `.html` suffixes (probably 404).
- Host / scheme (www → non-www, http → https) stay with the web server.
  Document example nginx / Apache rules in the skeleton README.

## Done when

- `/guide/`, `/GUIDE`, `/en/About/` → one 301 to the canonical URL, query
  kept. `/` unchanged. Media and admin untouched.
- Tests in `tests/` for single- and multi-language sites.
- Mentioned in `docs/visibility.md` or a routing doc, and in `CHANGELOG.md`.
