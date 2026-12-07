---
title: Public search as you type (JSON route, rate-limited)
status: open
priority: low
area: content
created: 2026-12-07
related: [docs/search.md, plugin-content-api.md, src/Service/ContentSearch.php, src/Service/RateLimiter.php]
---

## Problem
The site search is a Twig function (`search()`), so a site gets a results
page but no endpoint for suggestions while the visitor types. The admin has
one (`GET {adminPath}/search`), the public site does not.

## Why it matters / why deferred
Search-as-you-type is expected on larger sites. Deferred from the first
search PR: a public JSON route needs rate limiting and a stable response
shape, and may belong to the content API plugin (`plugin-content-api.md`).

## Proposed fix
- Config `'search' => ['path' => '/search.json']` (off by default) →
  `ContentSearch::site()` as JSON (`title`, `url`, `snippetHtml`, `kind`),
  per-IP `RateLimiter` (`search:{ip}`, e.g. 30 / minute ⇒ 429), path
  reserved like action paths (`Rules::validate()`, `Plugins::isReserved()`).
- `private, no-store` only for signed-in visitors; anonymous responses
  `public, max-age=60`.
- Or: `GET /api/search?q=` in the content API plugin, with the same rules.

## Done when
- Route + rate limit + tests (live only, members-only hidden, 429).
- `docs/search.md`, skeleton example (small JS in `search.twig`).
