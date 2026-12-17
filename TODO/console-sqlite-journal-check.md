---
title: Check whether WAL works on the site's storage and suggest `sqlite.journal: delete`
status: open
priority: low
area: console
created: 2026-12-17
related: [src/Support/Sqlite.php, README.md]
---

## Problem
0.40 added `'sqlite' => ['journal' => …]` and made the stores survive busy /
I/O errors, but nothing tells a site owner that their storage breaks WAL.
They only see `disk I/O error` / `database is locked` lines in `app.log`.

## Why it matters / why deferred
Optional part of the shared-hosting fix (former
`TODO/core-sqlite-concurrency-shared-storage.md`); the failures no longer
reach visitors, so it is a convenience, not a fix.

## Proposed fix
`console doctor` (or a line in admin Settings): open two connections to a
temp file in `writable/cache/` in WAL, write in one, read in the other
(ideally from a second process); on failure suggest `journal: delete`.
Also count `Relation index unavailable` / `Search index unavailable`
warnings of the last days for the Settings line.

## Done when
- The check runs from the console and reports OK / the suggested config.
- Documented in README → "Shared hosting / network storage".
