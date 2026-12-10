---
title: Analytics — rate-limit the beacon endpoint /_s0/a
status: open
priority: low
area: plugin
created: 2026-12-10
related: [src/Plugin/Analytics/Collector.php, src/Plugin/Analytics/Plugin.php, src/Service/RateLimiter.php, docs/analytics.md]
---

## Problem
The beacon `GET /_s0/a` (`Analytics\Collector::beacon()`, route in
`Analytics\Plugin::register()`) is public and unthrottled. In `collect:
beacon` / `both` it queues a write for every valid request
(`handleBeacon()`): `t=p` records a hit in beacon mode (deduplicated only by
`hasPv($pv)`, and `pv` is any 16-hex value the client picks), `confirm()` in
both mode, `t=e` an `engage()` update. The only gate is `sameOrigin()`
(`Sec-Fetch-Site: same-origin` or a same-host Referer), which a non-browser
client sets at will. One IP can therefore keep PHP busy and, in beacon
mode, inflate `hits` (and the rollups) with fake views, each with a new
`pv`.

## Why it matters / why deferred
Low severity: writes run after the response with a short busy timeout in
their own DB (`writable/analytics.sqlite`), a failure never surfaces, and
the default `collect: server` returns 204 before touching anything. Fake
views distort the report but leak nothing. Deferred: no reported abuse,
and the limiter design needs a choice of storage (below).

## Proposed fix
1. **Server mode unchanged:** `collect === 'server'` keeps returning 204
   at once — no limiter, no DB, no session.
2. **Per-IP limit in beacon / both**, checked before any write is queued.
   - Key: a hash of the truncated IP (same truncation as the visitor hash,
     never stored raw).
   - Budget: generous enough that a visitor with several tabs, sending
     `t=p` + `t=e` per view, is never limited. For example 120 / minute,
     to be measured.
   - Over the limit: drop silently and still answer 204 (a 429 only helps
     an attacker tune the rate). Don't log normal noise; at most one log
     line per key and window.
3. **Storage choice:**
   - `Service\RateLimiter` lives in the main `db.sqlite` (`station0_throttle`).
     Using it would add a write to the main DB on every beacon, which is a
     lock contention risk.
   - Prefer a small bucket table in `analytics.sqlite`, written inside the
     same deferred job, or APCu when available.
   - The check may then run after the response, so it costs the visitor
     nothing.
4. **Optional, beacon mode:**
   - Make `pv` unforgeable: sign `pv|path|day` with an HMAC using a key
     from `writable/`. `head()` renders the signature into the script and
     `handleBeacon()` checks it before `record()`.
   - Or cap new `hits` rows per IP-hash per day.
   - Either way, a flood can then only replay real page views.

## Done when
- Tests in `tests/Plugin/Analytics/`:
  - a burst over the limit from one IP records no more than the budget;
  - another IP is unaffected;
  - `collect: server` never touches the limiter or the DB;
  - (if signing is done) a forged `pv` is not recorded.
- `docs/analytics.md` mentions the limit (and the signature) in the beacon
  section.
- CHANGELOG entry at release.
