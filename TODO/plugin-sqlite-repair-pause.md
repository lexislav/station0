---
title: SQLite self-repair on network storage — the write pause must be seen before the repair starts, and a postponed repair must come back
status: open
priority: medium
area: plugin
created: 2026-12-30
related: [src/Support/SqliteRepair.php, src/Plugin/Analytics/Store.php, src/Plugin/Analytics/templates/_health.twig, docs/analytics.md, TODO/plugin-analytics-sqlite-network-storage.md]
---

## Problem

On a live NFS site (Station0 0.66.0, `"sqlite" => ["journal" => "delete"]`)
`analytics.sqlite` was damaged on 30 Dec 2026 at 09:36: one page shared by the
indexes `hits_day` and `hits_visitor`, every table sound. This is the case
`moveAll()` is made for. It gave up, and the file stayed damaged and in use for
eight hours, until it was repaired by hand.

`repairs.json`: one attempt at 09:36:41, finished 09:36:54, result `busy`,
"… not moved to a new file: other processes kept writing to it".

**1. The pause does not stop the other processes in time.** `run()` waits
`graceMs` = 500 ms after `claim()`.

- In the automatic run 14 hits have a time of 09:36:42 to 09:36:46, after the
  claim. Some at :42 may fall within the grace time, the 7 at :45 and :46 do not.
- In the repair by hand the same `hold/1` was made over FTP by 17:50:24, and
  a hit was still written at 17:50:42, 18 s later. None after that until the
  hold was removed at 17:53:40.

Likely cause, not proven: the NFS client caches "`hold` does not exist"
(attribute / negative lookup cache, by default up to 60 s for directories), so
`is_dir($hold)` in `onHold()` keeps saying no in processes on another node or
with a warm cache. `clearstatcache()` clears only PHP's own cache.

**2. `moveAll()` tries once.** `reindex()` is repeated up to three times when
the file changed meanwhile; `moveAll()` returns `BUSY` at the first change.

**3. Nothing brings a postponed repair back.** After `BUSY` the next run needs
another corruption error or the daily check. Here no write met the damaged page
again, so there was one attempt all day, while up to three are allowed. Writing
went on into a file known to be damaged, which can turn index damage into table
damage.

**4. Nobody is told.** `_health.twig` shows a notice only for `stopped` and
`kept`. With `busy` the Traffic page looks fine; the only trace is one WARNING.

## Why it matters

Only statistics are affected and visitors notice nothing. But the self-repair
fails exactly on the storage it was written for, and most likely during a
traffic spike, which is also when the damage happens. On the same site
`analytics.sqlite` was damaged on 25, 27 and 30 Dec.

The cause (many writers at once) stays with "Step 2: spool the hits" in
`plugin-analytics-sqlite-network-storage.md`. Three cases in six days may be a
reason to raise its priority from low. This item is smaller and useful anyway:
the redirect log and the search log use the same repair.

## Proposed fix

1. **Wait for silence, not for a fixed time.** After `claim()` poll
   `signature()` and start only when the file has not changed for a while and no
   `-journal` exists. Silence alone is weak on a quiet site (nobody happened to
   write), so also wait a minimum on network storage: `SqliteCheck` already
   recognises it. Suggested: 500 ms on a local disk as now; on network storage
   at least 60 s in all.
   - The wait runs after the response but keeps a PHP worker busy, and a host
     may kill it (`request_terminate_timeout`). Safer: split it. The first
     request only makes the claim and ends; a later request that finds a claim
     older than 60 s does the repair. `STALE` (900 s) then has to count from the
     start of the repair, and exactly one request may take over (`mkdir`, as in
     `claim()`).
2. **Let writers see the pause sooner.** Try `opendir()` / `scandir()` of
   `.sqlite-health/<file>/` in `onHold()` instead of `is_dir()` on a path that
   did not exist: NFS checks a directory again when it is opened. To be measured
   on real NFS; it also costs one call to the server per write. If it works, the
   minimum in 1 can be shorter.
3. **Repeat `moveAll()`** up to three times when only the signature changed,
   like `reindex()`.
4. **Bring a postponed repair back.** When `run()` ends with `BUSY` *after
   damage was found*, note it (e.g. `hold/pending.json`, so a healthy site still
   pays one stat) and let the next write after a few minutes call `run()`, within
   `ATTEMPTS`. `BUSY` because the file could not be checked is no damage and must
   not set the note.
5. **After the last attempt** treat it like the other unrepaired cases: a notice
   on the Traffic page and under Settings → Databases, and an ERROR in
   `app.log`. Whether writing should stop then is a decision: the tables are
   sound, but each further write may damage them.
6. **Document the repair by hand with the pause.** `docs/analytics.md` says
   download, `.recover`, upload; without a pause everything written meanwhile is
   lost and a write can hit the swap. What worked:
   1. make `writable/.sqlite-health/analytics.sqlite/hold/1` (two folders; it
      expires after 15 min),
   2. wait about a minute, until the file's time stands still and there is no
      `-journal`,
   3. download, repair the copy, compare the row counts,
   4. upload as `analytics.sqlite.new`, rename the old one to
      `analytics.sqlite.damaged-<Ymd-His>`, then the new one into place,
   5. remove `hold/1` and `hold`.

   A console command `sqlite:repair <file>` for a downloaded copy would replace
   the hand-written script used here: `SqliteRepair::run()` did it in 2 s, with
   all 125,363 rows.

## Pitfalls

- A longer pause means more uncounted views (3 min in the repair by hand). That
  is cheaper than a damaged file, but the pause must always end by itself.
- The existing guarantees stay: nothing is replaced unless every table is proven
  sound, every row arrived and the file did not change since the copy.
- A process that still has the old file open after the swap got `1032 attempt to
  write a readonly database` once and dropped that write. That is SQLite
  protecting the moved file, not a new fault.

## Done when

- A test with a writer that ignores the pause for a while (as a stale cache
  would) and then stops ends in `MOVED` with every row, not in `BUSY`.
- A writer that never stops: `BUSY`, the file unchanged, a new attempt follows
  without a new corruption error, at most `ATTEMPTS` in 24 hours, then the
  notice and the ERROR.
- A healthy site makes no more file calls per write than today, or the added
  one is measured and noted.
- On a local disk the repair takes no longer than today.
- `docs/analytics.md`, README "Shared hosting / network storage" and CHANGELOG
  describe it.
