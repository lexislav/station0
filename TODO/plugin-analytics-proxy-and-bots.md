---
title: Analytics behind a proxy (silent visitor merging) and bots posing as browsers
status: open
priority: medium
area: plugin
created: 2026-12-16
related: [plugin-analytics-beacon-rate-limit.md, docs/analytics.md, docs/routing.md, src/Plugin/Analytics/Collector.php]
---

## Problem

Found on a live site (tanecnizona.cz, Forpsi hosting behind a TLS-terminating
proxy), first day after launch:

1. **Behind a proxy every visitor has the proxy's IP.** `ipHeader` is off by
   default (`Collector::pageView()`, `REMOTE_ADDR`), so the daily visitor
   hash is effectively hash(UA): everyone with the same browser build is one
   "visitor". On that site one "visit" had 1,692 page views. Nothing tells
   the admin; `docs/analytics.md` mentions it only under *Limits*.
2. **Bots posing as browsers are counted as people.** A real browser UA plus
   `Accept-Language` passes the bot filter. On that site ~90 % of the first
   day was this: desktop-only Chrome/Edge/Firefox on macOS/Windows, no
   referrer, at 3–9 a.m., single "visitors" walking 500–1,700 pages at
   4–8 s per page, almost no mobile. The Traffic report shows them as
   visitors; with `collect: both` the hits get `human`, but no report uses it
   yet.
3. **No shared notion of a trusted proxy in the core.** Analytics has its own
   `ipHeader` / `countryHeader`; HTTPS behind a proxy is solved per site in
   `.htaccess` (`docs/routing.md`, `X-Forwarded-Proto`). Each plugin that
   needs the client IP (rate limits, throttle, analytics) would have to
   re-solve it.

## Why it matters / why deferred

Shared hosting behind a proxy is common (Forpsi, Wedos, Cloudflare). Site
owners read the Traffic numbers as audience and draw wrong conclusions
("why so many visitors at night?"). Deferred: a site-level workaround exists
(`ipHeader: X-Forwarded-For`, `collect: both`), and the core change touches
config shape and several plugins.

## Proposed fix

- **Detect and warn.** When the analytics store sees (most) hits from one
  private or identical `REMOTE_ADDR` while requests carry `X-Forwarded-For`,
  show a notice on Tools → Traffic (and the dashboard widget) with the exact
  config line to add. Cheap check: keep a counter per request of
  "XFF present / REMOTE_ADDR private" in memory of the collector, persist a
  flag daily.
- **Core `trustedProxies` setting** (`"proxy" => ["trusted" => [...cidrs] | "auto", "ipHeader" => "X-Forwarded-For", "protoHeader" => "X-Forwarded-Proto"]`),
  exposed as a service (`ClientIp`) used by analytics, `Throttle`, the
  redirects 404 log and HTTPS detection. Take the right-most untrusted
  address from `X-Forwarded-For`, not blindly the first (spoofable). Keep
  `analytics.ipHeader` as a deprecated alias.
- **Bots.** With `collect: both` / `beacon`, let the Traffic report default to
  confirmed views (`human = 1`) with a toggle "include unconfirmed"; show
  the unconfirmed share as a separate line ("probable bots"). Optional
  heuristics for server mode: a visit with > N pages at a steady interval,
  desktop-only no-referrer bursts — flag, don't drop.
- Docs: move the proxy note from *Limits* to *Setup*, with Forpsi /
  Cloudflare examples.

## Done when

- A site behind a proxy without `ipHeader` gets a visible admin notice with
  the fix; tests cover the detection.
- One core client-IP service, used by analytics and throttling, with tests
  for spoofed / multi-hop `X-Forwarded-For`.
- Traffic report can show confirmed-only numbers when the beacon is on;
  `docs/analytics.md` updated (setup, privacy text unchanged).
