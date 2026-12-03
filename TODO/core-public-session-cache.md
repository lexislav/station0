---
title: Public pages always start a session — Set-Cookie + no-store on every response
status: open
priority: medium
area: core
created: 2026-12-03
related: [TODO/plugin-seo-indexnow.md, src/Bootstrap.php, src/Middleware/VisitorMiddleware.php, src/Service/Visitor.php]
---

## Problem

`Bootstrap` calls `session_start()` (src/Bootstrap.php:152) for every
request. Every public page response therefore carries a `Set-Cookie:
station0=…` and PHP's session cache limiter headers (`Cache-Control: no-store,
no-cache, must-revalidate`, `Expires: 1981`, `Pragma: no-cache`). Checked on
the skeleton home page (2026-12-03).

## Why it matters / why deferred

- No CDN or reverse proxy will cache any page, even for anonymous visitors,
  and browsers won't reuse them either (Core Web Vitals, server load).
- Crawlers get no `Last-Modified` / `ETag` and no 304s (the SEO plugin
  wants them, `TODO/plugin-seo-indexnow.md`).
- A session file is written for every bot hit.

It works and is safe, which is why it hasn't come up. The session is needed
for CSRF (`Guard`), flash state (`ActionState`), visitor passes and the admin.

## Proposed fix

- Start the session lazily: only when the request already has the session
  cookie, or when something writes to it (CSRF token for a form on the page,
  `ActionState`, sign-in). Slim CSRF `Guard` takes a storage array; give it a
  lazy wrapper, or generate the token only when the `csrf` Twig global is
  actually used.
- `session_cache_limiter('')` and set cache headers explicitly: anonymous
  page responses without session use → `Cache-Control: public, max-age=0,
  must-revalidate` + `Last-Modified` (page mtime / cache entry), and 304 on
  `If-Modified-Since`. Signed-in, preview, members-only or form pages stay
  `private, no-store`.
- Make sure `PageRenderer`'s signed-in vs anonymous cache split still holds.

## Done when

- An anonymous GET of a page without a form gets no `Set-Cookie` and a
  cacheable `Cache-Control`. A page with a form still works (CSRF passes after
  the session starts on render). Admin, sign-in and actions are unchanged.
- Tests cover both cases. `CHANGELOG.md` notes the header change.
