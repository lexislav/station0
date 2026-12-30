---
title: Analytics on network storage — fewer writers at once (spool), retry, log less
status: open
priority: medium
area: plugin
created: 2026-12-20
updated: 2026-12-30
related: [CHANGELOG 0.60.1, src/Support/SqliteRepair.php, docs/analytics.md, docs/redirects.md, src/Plugin/Analytics/Collector.php, src/Plugin/Redirects/Redirector.php]
---

## State (2026-12-30)
Solved: a **damaged** file. Damaged indexes are rebuilt with every row kept, any
other damaged file is kept, a daily check finds silent damage, and errors are
logged with their extended code (`Support\SqliteRepair`, README "Shared hosting /
network storage"). Found on a live NFS site: `analytics.sqlite` with surplus
entries in `hits_pv`, `hits_visitor` and `sqlite_autoindex_visits_1`, probably
from two processes that held the write lock at once.

Priority raised from low on 2026-12-30: `analytics.sqlite` of one live site was
damaged on 25, 27 and 30 December. Each time some views were overwritten, which no
repair brings back. The first two were on NFS; the storage of the third (another
hosting) was not checked. The repair now pauses the writes and comes back by itself,
which does not make the damage any rarer.

Open: the **cause** (many processes writing to one file on storage whose locks
don't hold), see "Step 2" below, and the lost writes described next.

## Problem
On a site whose storage is NFS (tanecnizona.cz on Forpsi, `"sqlite" =>
["journal" => "delete"]`, no `busyMs`), SQLite writes fail now and then, and
each failure loses the write:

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

The redirect manager's half of this (hit counts and the 404 log written inside
the request, to the main database) was solved in 0.60.19: own file, after the
response, one WARNING. It drops a busy count without a retry, too; a retry
built here could serve both (`Redirector::count()`).

Visitors never see an error. The cost is a few missing views,
log noise (`verify-prod.sh` on that site lists them), and a Traffic report
that is slightly low during spikes.

## Why it matters / why deferred
For the lost writes alone: nothing breaks, and the numbers are off by a fraction of a percent.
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
- **Log less.** Within one request one warning is enough. Consider a
  per-request summary (`analytics: N writes dropped (busy ×a, I/O ×b)`), so
  that a burst does not write 149 lines. `SqliteCheck::LOG_KINDS` must
  still match the message, so `console sqlite:check` keeps counting them.
- The Collector's job runs through `Support\AfterResponse`, a failed FORMAT
  upgrade is rolled back and retried on the next open; the retry of a hit
  belongs in `Collector::flush()`.
- Codes are extended now (5898 = 10 | 23 << 8): compare `Sqlite::code()`, which
  masks them. A retry must run inside `Store::guard()` and not on `SqliteOnHold`.
- Pitfalls: don't block the PHP-FPM worker for seconds in a burst (one
  retry, capped wait); keep `record()` idempotent enough that a retry
  after a failed COMMIT doesn't count a view twice (the transaction rolled
  back ⇒ nothing written, but check `ROLLBACK` on an I/O error).

## Step 2: spool the hits
Every request writes its hits to a small file of its own; one process at a time
takes the files over into `analytics.sqlite`. Few writers instead of one per page
view, so far fewer chances for two at once, and a busy database loses nothing.
It would replace the retry above. Pitfalls:

- **The visitor fingerprint must not reach the disk.** `Collector` hands `Store`
  address + user agent, hashed with the day's salt only there. The spool may hold
  the hash at most, so the salt has to be read before (or the hits lose visits).
- **The hit's time comes from the file**, not from the take-over: day, visit
  gap (30 min), order within a visit, and a take-over after midnight, when that
  day's salt and rollup are already gone.
- **No double count after a crash** between COMMIT and removing the file: record
  the file's id in the same transaction, or accept the loss of one file.
- **Take over by an atomic `rename` / `mkdir`**, not `flock`: locks are what
  doesn't work there. A dead process's claim has to expire
  (`SqliteRepair::claim()` shows one way).
- Limits: number and size of files when nothing takes them over; beacon jobs
  (`confirm()`, `engage()`) need their page view to be in the database first.

## Done when
- Analytics: a test holds `BEGIN EXCLUSIVE` on `analytics.sqlite` from a
  second connection and releases it within the retry window, and the view
  is recorded. An injected store closure that throws a code-10
  `PDOException` once leads to one recorded view and no warning. Two
  failures give one warning and no view.
- No double counts after a failed COMMIT, covered by a test.
- `docs/analytics.md` and the README network-storage
  section describe the retry and the `busyMs` advice. CHANGELOG entry.
