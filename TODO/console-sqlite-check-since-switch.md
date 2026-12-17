---
title: sqlite:check — judge only log errors since the current journal mode, and say when the WAL test is weak
status: open
priority: low
area: console
created: 2026-12-17
related: [src/Support/SqliteCheck.php, bin/console, README.md]
---

## Problem
`SqliteCheck::log($days)` counts every SQLite error in the last N days of
`app.log`, whatever journal mode was in force when it was logged.
`advice()` then judges those errors against the *current* mode. A site that
has just followed the advice (WAL → `journal: delete`) gets new advice
straight away:

- `busy-ms` ("Zámky čekají příliš krátce"): from `database is locked` lines
  logged under WAL;
- `ask-host` ("Chyby I/O i bez WAL"): from `disk I/O error` lines logged
  under WAL.

Seen on a production site (Forpsi, NFS) one hour after switching. All 150
errors in the window were older than the switch. Both suggestions were
wrong and would have sent the admin to the host for nothing.

Second, smaller: run from a task in the admin (PHP-FPM), `PHP_BINARY` is
not a CLI, so `wal()` falls back to two connections of one process. That
test passes even on NFS. It prints "OK — … (no second process available)",
which reads as a pass.

## Why it matters / why deferred
Misleading advice right after a correct fix. Found while checking a site,
so it was not fixed in the core then.

## Proposed fix
- Know when the mode changed: write the effective journal mode and a
  timestamp into a small marker (`writable/cache/.sqlite-mode`, or a `meta`
  row in the analytics DB) whenever `Sqlite::open()` sees the configured
  mode differ from the file's. `log()` counts only lines after that moment
  (or after `--since=`). The output says "od <switch time>, kdy se přešlo
  na <mode>"; errors before it are reported only as a separate "before the
  change" count.
- `advice()` judges `busy-ms` / `ask-host` only on errors after the switch.
- WAL test with one process: report it as "nelze ověřit (jen jeden proces)",
  not OK, and leave the storage line (fs type) to decide. Optionally, when
  `exec`/`proc_open` exist, find a CLI binary the way `TaskLauncher` does
  (`tasks.php` config, `PHP_BINDIR/php`).

## Done when
- A test: log errors before a recorded switch to `delete` produce no
  `busy-ms` / `ask-host`. The same errors after the switch still do.
- A test: `wal()` without a second process reports "not verified" and
  `advice()` doesn't count it as a pass on a network FS.
- README "Shared hosting / network storage" explains the counting window.
- CHANGELOG entry.
