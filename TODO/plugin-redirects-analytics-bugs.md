---
title: Redirects / Analytics — non-atomic FORMAT upgrade, import skips the loop check, custom range not clamped
status: open
priority: low
area: plugin
created: 2026-12-21
related: [src/Plugin/Analytics/Store.php, src/Plugin/Analytics/Report.php, src/Plugin/Redirects/Store.php, TODO/plugin-analytics-sqlite-network-storage.md, TODO/code-legacy-paths.md]
---

## Problem
From the plugin review of 2026-12-21 (D2-8, D2-10, D2-11):

1. **Analytics FORMAT upgrade is not atomic** (`src/Plugin/Analytics/Store.php:108-117`,
   `upgrade()` `:186-211`). `pdo()` runs `SCHEMA`, sets `PRAGMA user_version`
   to the new FORMAT, then calls `upgrade()`; `ALTER TABLE hits ADD COLUMN
   bot` runs outside a transaction. If it fails (busy timeout 250 ms with
   concurrent first requests after a deploy, or network storage), the
   version is already current and the column never comes: `rollup()` /
   `markBots()` / `daily_b` then throw `no such column: bot`, `salt()` →
   `maintain()` throws on each new day and every hit is dropped. Only
   databases at FORMAT < 3 (sites from ≤ 0.37) can hit it.
2. **`redirects:import` skips the loop check.** `Store::save()` (`:182`)
   rejects loops with `loopIn()`; `import()` (`:346-379`) does not. A CSV
   with two rules pointing at each other is accepted; visitors get "too many
   redirects".
3. **Analytics custom period is not clamped** (`Report::range()`
   `:126-153`; `bucketed()` and `days()` loop per day; `AdminController`
   `:124-127`). A custom `from` far in the past is accepted as is, so the
   Traffic report and especially the CSV export (two queries per day) can
   run for minutes, holding a worker and the SQLite read lock. Editors
   only.

## Why it matters / why deferred
1 can silently stop analytics on an old site after an update; 2 lets a
console import create a broken redirect; 3 is an editor-triggered slow
request. All minor and independent.

## Proposed fix
1. Wrap schema + upgrade + `PRAGMA user_version` in one
   `Sqlite::transaction()` (SQLite DDL is transactional) and set the version
   last.
2. Run `loopIn($rules, $rule)` for each imported row; report it as that
   line's error.
3. Clamp `from` to `max(from, first stored day or today − retentionMonths)`
   and the span to a sane maximum (e.g. 3 years); same for the export.

## Done when
- A test where `upgrade()` fails once: `user_version` stays old and the next
  open completes the upgrade.
- An import test with a loop ⇒ that line reported, no rule added.
- A `Report::range()` test with an out-of-range custom period ⇒ clamped.
- CHANGELOG entry.
