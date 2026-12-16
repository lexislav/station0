---
title: Analytics — no "behind a proxy" notice when the header only repeats REMOTE_ADDR
status: open
priority: medium
area: plugin
created: 2026-12-16
related: [src/Plugin/Analytics/Collector.php, src/Plugin/Analytics/Store.php, src/Plugin/Analytics/Report.php, src/Support/ClientIp.php, docs/analytics.md, docs/routing.md]
---

## Problem
`Collector::proxySignal()` counts a hit as "forwarded" whenever
`ClientIp::forwardHeaderOf()` finds any forwarding header and the resolved
address equals the peer. It never compares the header's value with the
peer. Some hosts already rewrite `REMOTE_ADDR` to the visitor (mod_remoteip
or the like) and still pass the header on. Forpsi is one (seen on a
production site, 0.38.0): every request carries `X-Real-IP`, there is no
`X-Forwarded-For`, and `REMOTE_ADDR` is the real client. The admin's Delight
audit log shows visitors' own networks, and analytics sees hundreds of
distinct visitors a day.

`proxy_check` then counts forwarded = hits, and `Report::proxyNotice()`
(forwarded ≥ 80 %) shows `#an-proxy` on Tools → Traffic plus the widget
link. The notice tells the admin to add `'proxy' => ['trusted' => …]`. That
is wrong advice here. The peer is a public address, so `auto` does nothing.
`'*'` (one hop) would make the site read `X-Real-IP` from whoever connects,
which lets a client choose its address and weakens the sign-in and
password-reset rate limits.

## Why it matters / why deferred
It is a false alarm on a common host, and following its advice makes things
worse. Found while setting up the core `proxy` option on a site; the site
leaves `proxy` unset and lives with the notice for now.

## Proposed fix
- In `proxySignal()`, read the header's addresses (`ClientIp::addresses()`,
  `Forwarded` syntax for that header). When the right-most address (or the
  only one) equals the peer, return '' instead of the header. The host has
  already put the visitor in `REMOTE_ADDR`.
- Optionally add a third counter to `proxy_check` (`same` = header equals
  peer), so the notice can say "your host already passes the visitor's
  address" instead of staying silent. This needs a `FORMAT` bump and an
  `upgrade()` step.
- `docs/routing.md` "Behind a proxy": a short note that a forwarding header
  alone does not mean `REMOTE_ADDR` is the proxy. Compare the header's value
  with `REMOTE_ADDR` before trusting anything, and never use `'*'` when the
  two are equal.

## Done when
- A test in `tests/Plugin/Analytics/ProxyAndBotsAppTest.php`: requests with
  `X-Real-IP` equal to `REMOTE_ADDR` (public address) record no forwarded
  hit, and no `#an-proxy` notice after ≥ 20 hits.
- The existing case (header carries a different address than a public or
  private peer) still shows the notice.
- The docs are updated as above.
