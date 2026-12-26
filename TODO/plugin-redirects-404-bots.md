---
title: Redirects — tell bots from people in the 404 log
status: open
priority: medium
area: plugin
created: 2026-12-26
related: [plugin-redirects-self-referrer.md, plugin-redirects-log-clock.md, plugin-analytics-sqlite-network-storage.md, src/Support/BotCheck.php]
---

## Problem
The 404 log, its trend chart and the dashboard widget count every miss the
same. `Redirector::notFound()` hands `Log::record404()` only path, referrer and
host; `Support\BotCheck`, used by analytics and the search log, is not asked.

## Why it matters
On a live site (0.64.1, 2026-12-26) 114 misses in a day held one real link to
content; judging by addresses and times nearly all the rest were scanners (52
within seconds: `/wp`, `/old`, `/shop`, `/backup` …). The user saw the chart
rise and took it for a fault of the site. `ignore404` does not help: scanners
keep trying new addresses, and a person can ask for `/old` too.

## Proposed fix
Sort, never hide for good: nothing is deleted or ignored automatically.

- **Kind of a miss**, decided in `Redirector::notFound()` from the headers and
  passed on (only the kind is stored, never an IP or user agent):
  - `engine`: a search engine by its user agent (Googlebot, bingbot,
    SeznamBot, `AiBots::SEARCH`). Asked before `BotCheck`, which calls them
    bots. An old address Google still asks for is a reason for a redirect. The
    name can be faked, so the label says "says it is a search engine".
  - `bot`: `BotCheck::isAutomated()`, or the missing path as its own referrer
    (see plugin-redirects-self-referrer.md).
  - everything else: people. Missing `Sec-Fetch-*` headers alone prove nothing
    (older browsers, plain http), so leave them out of the first version. A
    bot that sends a browser's headers still passes as a person; say so in the
    docs.
- **Counts, not a flag**: the same path is tried by bots and people. New columns
  `bots` and `engines` (`INTEGER NOT NULL DEFAULT 0`) in `station0_404` and
  `station0_404_daily`; `hits` stays the total, people = `hits - bots - engines`.
  Rows from before the update therefore count as people / unknown. No extra
  write per request.
- **Log screen**: filter *People* (default) / *Search engines* / *Bots* / *All*, in
  the URL like the other filters and in the CSV with the counts per kind. A path
  shows under each kind that asked for it, with that kind's hits; sorting, the
  `min` filter, sparklines, `clusters()` and `internalCount()` follow the filter.
- **Trend and widget**: the main number and bar are people; bots as a lighter
  part of the bar (`Charts` `parts`).
- **Full log**: `prune()` drops paths only bots asked for first, then the oldest.
  In `recordDaily()` a bot's new path must not take the last places under the
  day's cap (own, lower limit before it goes to `OVERFLOW`).

## Watch out for
- **Schema step** on network storage with unreliable locks: `ALTER TABLE … ADD
  COLUMN` and the new `user_version` in one `Sqlite::transaction()`, version
  re-read inside it.
- `user_version` is read in more places than `pdo()`: `repairer()` accepts only
  `IMPORTED` / `SETTLED` and sets anything else to 0, which would run the import
  again.
- `Log::TABLES` is the column list of the **old main database** (import) and the
  table list of the repair. The import must keep the old columns.
- `SqliteRepair::salvage()` reads the **new** table's columns from the old file.
  A file damaged before its schema step has no `bots` column ⇒ SQL error 1,
  taken for "table not there", and every row of the table is left behind. Copy
  only the columns both files have.
- The skeleton's `demo-stats` seed writes these tables with its own SQL
  (get-station0 `site/tasks/_demo-stats/seed.php`): it keeps working through the
  defaults, but shows no bots. See plugin-redirects-log-clock.md.

## Done when
- Tests: each kind from real header sets; one path asked for by all three;
  filter, sort, CSV, trend and widget per kind; pruning drops bot-only paths
  first; upgrade of a 0.64 file, also a damaged one, keeps every readable row;
  a failed step leaves the old version and is retried.
- `docs/redirects.md` and CHANGELOG say what is stored and what the kinds can't
  tell. Minor release; the guide screenshots of the 404 log are checked.
