---
title: Redirects Log — optional clock, so past 404s can be written through the class
status: open
priority: low
area: plugin
created: 2026-12-10
related: [lexislav/get-station0#52]
---

## Problem
`Station0\Plugin\Redirects\Log` reads the time itself: `record404()` and
`hit()` use `date('c')` / `date('Y-m-d')`, `search()` uses `time()`, and the
static `day()` (used by `prune()`, `trend()`, `series()`, the `recent` sort)
uses `strtotime()`. Nothing can record a miss at another moment.

The skeleton's `demo-stats` task (`site/tasks/_demo-stats/seed.php` in
get-station0, PR #52) needs a year of backdated misses. It therefore writes
`station0_404`, `station0_404_daily` and `station0_404_refs` itself with SQL
that copies what `record404()` does (path normalisation, referrer without
query, first `REFS_PER_PATH` referrers win, `internal` flag, `COALESCE` of the
last referrer). If `record404()` changes, the seed can drift from it. The
analytics plugin doesn't have this problem: `Analytics\Store` takes a
`?\Closure $clock`, and the seed writes every page view through `record()`.

## Why it matters / why deferred
It is only a maintenance risk for the demo seed (and for tests that want
dated 404 history; they insert rows by hand today too). No site behaviour
is wrong. The seed works against the current schema and was verified
against v0.21.0, so this was not worth a core change during the skeleton work.

## Proposed fix
- Add an optional last constructor parameter `?\Closure $clock = null`
  (`fn (): int`, default `time()`), like `Analytics\Store`. Add a public
  `now(): int`.
- Replace every `date(...)` / `time()` / `strtotime()` in `Log` with the
  clock: `date('c', $this->now())`, `date('Y-m-d', $this->now())`. Make
  `day()` an instance method that counts from `now()`.
- Keep `random_int(1, 50)` pruning in `record404()`. A seed calls `prune()`
  at the end anyway, so it does not need to be deterministic.
- The plugin service in `Redirects\Plugin` keeps passing no clock. Don't add
  a config option.
- Then switch the skeleton seed to `new Log($file, $ignore, $cap, $days, clock: fn () => $clock)`
  (`$file` = `writable/redirects.sqlite`, 0.60.19)
  and `record404($path, $ref, $host)` per miss, and drop its hand-written
  INSERTs. It still needs SQL only for the "closed" path (daily history
  without a log row: `forget()` after recording does that), and the
  `ignored` flag (`ignore()` does that).

- Same rewrite, three small date-offset helpers become one: `Log::day()`,
  `Analytics\Report::shift()` and the `strtotime($today . ' -N days')` lines
  in `Analytics\Store` (`maintain()`, `proxyCheck()`).

## Done when
- `Log` takes a clock; a unit test records misses on two different
  simulated days and checks `first_seen` / `last_seen`, the daily rows and
  `trend()` / `series()` against that clock.
- Existing redirects tests pass unchanged (default clock).
- CHANGELOG entry (Redirects: `Log` accepts a clock).
- get-station0: `seed.php` writes the 404 log through `record404()` /
  `forget()` / `ignore()`, and needs the new station0 version in
  `composer.json`.
