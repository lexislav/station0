---
title: SQLite stores fail under bursts on shared / network storage (500s, wiped indexes, masked errors)
status: open
priority: high
area: core
created: 2026-12-16
related: [src/Service/RelationIndex.php, src/Service/SearchIndex.php, src/Service/SearchLog.php, src/Service/ContentQuery.php, src/Plugin/Analytics/Store.php, src/Plugin/Redirects/Log.php, docs/content-query.md, docs/search.md, docs/analytics.md]
---

## Problem
A production site on Forpsi shared hosting (0.38.x, `/web/htdocs/…`, behind
the aruba proxy) logs SQLite failures in bursts. Each burst comes with a bot
crawling tens of pages in parallel. The storage is probably network / shared
between web nodes (not confirmed with the host). Errors seen in one day:
`10 disk I/O error`, `5 database is locked`, `26 file is not a database`,
`1 cannot rollback - no transaction is active`. They hit
`relations.sqlite`, `search.sqlite`, `analytics.sqlite` and once the main
`db.sqlite` (Redirects hit counter).

1. **Public 500s.** `pages({references: …, via: …})` / `referrers()`
   (`ContentQuery` → `RelationIndex`) throw the `PDOException` into Twig.
   The author page and the author box under every article answered 500
   (26 times in a day). The site has since switched to `where` on the
   stored path as a workaround.
2. **Index wiped by a transient error.** `RelationIndex::db()` (and
   `SearchIndex`, line ~335) treats *any* open failure as a broken file. It
   unlinks the file plus `-wal` / `-shm` and rebuilds, while other requests
   still have it open. Those requests then get `file is not a database` /
   I/O errors, and the burst feeds itself (several "unreadable, rebuilding"
   lines within a second).
3. **Masked cause.** After a failed statement inside `BEGIN`, SQLite has
   often already rolled back (IOERR, BUSY on COMMIT). The unconditional
   `exec('ROLLBACK')` (RelationIndex::sync, SearchIndex ~283, Analytics
   Store 211 / 276 / 391) then throws `cannot rollback - no transaction is
   active`, and that is what gets logged, not the real error.
4. **WAL on network storage.** Every SQLite store but the main DB sets
   `journal_mode = WAL`. SQLite's docs say WAL does not work over a network
   filesystem (shared memory `-shm` across hosts). There is no way to turn
   it off per site.

## Why it matters / why deferred
(1) costs real visitors pages, and cheap shared hosting is exactly the
target of a flat-file CMS. The site has a workaround in place. The core
changes need tests that simulate busy / IO errors, so they were not done
in the site session.

## Proposed fix
- **Degrade, don't throw (1):** `RelationIndex` read methods (`referrers()`,
  the `references` filter in `ContentQuery`) catch `PDOException`. They log
  once per request and answer empty / unfiltered-as-empty, never 500. Do the
  same audit for `SearchIndex` reads (`ContentSearch::site()` should return
  `available: false` rather than throw).
- **Rebuild only for real corruption (2):** unlink only on `SQLITE_NOTADB`
  (26) / `SQLITE_CORRUPT` (11), or a failed schema / integrity check. Never
  on BUSY (5), IOERR (10) or CANTOPEN. Before unlinking, take an exclusive
  `flock` on a sidecar `<file>.lock` (non-blocking; when it is taken, someone
  else is rebuilding, so answer without the index). Better still, rebuild
  into `<file>.tmp` and `rename()` over it, so open handles keep the old
  inode.
- **Guard ROLLBACK (3):** `if ($pdo->inTransaction()) $pdo->exec('ROLLBACK')`
  in a `try`, and rethrow / log the original exception. Add a shared helper
  (`Support\Sqlite::transaction(PDO, callable)`) so the four stores stop
  repeating it.
- **Journal mode config (4):** `'sqlite' => ['journal' => 'wal' | 'delete' |
  'truncate', 'busyMs' => …]` in `site/config.php`, read by one
  `Support\Sqlite::open($file, $config)` used by RelationIndex, SearchIndex,
  SearchLog, Analytics Store (and the main PDO factory for `busy_timeout`).
  Default stays `wal`. Docs: a "Shared hosting / network storage" section
  (symptoms above, set `journal: delete`, ask the host whether the web root
  is NFS / shared between nodes).
- Optional: `console doctor` / Settings line that tests WAL (open two
  connections, write in one, read in the other) and suggests `delete` when
  it fails.

## Done when
- Tests: a RelationIndex whose PDO throws IOERR / BUSY on open or query
  renders the page with an empty relation result (200), logs one warning,
  and does not unlink the file. A NOTADB file is rebuilt (via tmp + rename).
- Tests: a failed statement inside a store transaction logs the original
  message, not "cannot rollback".
- `sqlite.journal` is honoured by all four stores (`PRAGMA journal_mode`
  reads back the configured value). Documented in README / AGENTS (skeleton)
  and the docs pages listed above.
- CHANGELOG entry.
