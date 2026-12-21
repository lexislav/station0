---
title: Analytics (and redirect hit counts) drop writes on network storage — retry, wait longer, log less
status: open
priority: low
area: plugin
created: 2026-12-20
related: [CHANGELOG 0.60.1, docs/analytics.md, docs/redirects.md, src/Plugin/Analytics/Collector.php, src/Plugin/Redirects/Redirector.php, TODO/code-after-response-plugins.md, TODO/plugin-redirects-analytics-bugs.md]
---

## Problem
On a site whose storage is NFS (tanecnizona.cz on Forpsi, `"sqlite" =>
["journal" => "delete"]`, no `busyMs`), SQLite writes in two places fail
now and then, and each failure loses the write:

- **Analytics** — `Collector::flush()` (`src/Plugin/Analytics/Collector.php`,
  after the response) catches the exception and logs `analytics: write
  dropped: …`; the page view is gone. Production log, 20 Dec 2026:
  - `10 disk I/O error` spread over the day (6×, roughly one every few
    hours),
  - `5 database is locked` in a burst: 149× between 16:41 and 16:47 (a
    traffic spike; the Store's own busy wait is 250 ms, `Store::$busyMs`,
    because the site sets no `sqlite.busyMs`),
  - `14 unable to open database file` once (01:28).
  - 17 Dec: `1 cannot rollback - no transaction is active` (3×). Probably the
    same I/O failure surfacing in `BEGIN IMMEDIATE` / rollback; check whether
    `Store::record()` (raw `exec('BEGIN IMMEDIATE')`, then
    `Sqlite::rollBack()`) still lets it through.
- **Redirect hit counts** — `Redirector::respond()`
  (`src/Plugin/Redirects/Redirector.php`) writes `Log::hit()` to the main
  `db.sqlite` **inside the request**, before the redirect is answered,
  and logs a failure at ERROR level: `Redirects: hit counter failed: 10
  disk I/O error` (7× on 20 Dec). A lock wait here delays the visitor's
  redirect by up to the busy timeout.

Visitors never see an error. The cost is a few missing views or hit counts,
log noise (`verify-prod.sh` on that site lists them), and a Traffic report
that is slightly low during spikes.

## Why it matters / why deferred
Low: nothing breaks, and the numbers are off by a fraction of a percent.
Found while investigating the damaged search index of 20 Dec 2026 (fixed
in 0.60.1), which was the real problem; these errors are the background
noise of SQLite on network storage and were left for later.

## Proposed fix
- **Retry once in the after-response writers.** `Collector::flush()` runs
  after `fastcgi_finish_request()`, so it can afford a second attempt: on
  `Sqlite::code()` 5 (busy) / 10 (I/O) / 14 (cannot open), wait a short
  random time (50–300 ms), take a fresh `Store` / PDO and try the job
  again; drop and log only when the retry fails too. Never retry
  corruption (11 / 26), which stays with `Sqlite::isCorrupt()` handling.
- **Wait longer after the response.** The 250 ms busy wait is right for
  anything in the request path. An after-response write can wait longer
  (e.g. 2 000 ms) when the journal is not WAL. Either the Collector opens
  its Store with a longer `busyMs`, or the docs tell NFS sites to set
  `"sqlite" => ["busyMs" => 2000]` (the README "Shared hosting / network
  storage" section already mentions `busyMs`; say that it also covers
  analytics).
- **Move the redirect hit count after the response** (`AfterResponse`, or
  the same deferred-job pattern as the Collector) with the same single
  retry, logged at WARNING like analytics. The redirect is then never held
  up by a lock.
- **Log less.** Within one request one warning is enough. Consider a
  per-request summary (`analytics: N writes dropped (busy ×a, I/O ×b)`), so
  that a burst does not write 149 lines. `SqliteCheck::LOG_KINDS` must
  still match the message, so `console sqlite:check` keeps counting them.
- The Collector's after-response job should go through
  `Support\AfterResponse` first (`TODO/code-after-response-plugins.md`);
  the retry then lives in one place. A failed FORMAT upgrade on such
  storage is its own bug (`TODO/plugin-redirects-analytics-bugs.md`).
- Pitfalls: don't block the PHP-FPM worker for seconds in a burst (one
  retry, capped wait); keep `record()` idempotent enough that a retry
  after a failed COMMIT doesn't count a view twice (the transaction rolled
  back ⇒ nothing written, but check `ROLLBACK` on an I/O error).

## Done when
- Analytics: a test holds `BEGIN EXCLUSIVE` on `analytics.sqlite` from a
  second connection and releases it within the retry window, and the view
  is recorded. An injected store closure that throws a code-10
  `PDOException` once leads to one recorded view and no warning. Two
  failures give one warning and no view.
- Redirects: the hit is counted after the response (tests call the
  deferred job), and a failing count does not change the redirect
  response or its timing.
- No double counts after a failed COMMIT, covered by a test.
- `docs/analytics.md`, `docs/redirects.md` and the README network-storage
  section describe the retry and the `busyMs` advice. CHANGELOG entry.
