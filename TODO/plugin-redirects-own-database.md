---
title: Redirects plugin in its own SQLite file — keep bot-driven writes out of the accounts database
status: open
priority: medium
area: plugin
created: 2026-12-20
related: [TODO/plugin-analytics-sqlite-network-storage.md, CHANGELOG 0.23.1 (search log split), docs/redirects.md, src/Plugin/Redirects/Plugin.php, src/Plugin/Redirects/Log.php, src/Bootstrap.php]
---

> Recommendation from the tanecnizona.cz site (404 log review, 20 Dec 2026).
> **For the CMS architect to decide**. Nothing here has been started.

## Problem
The redirects plugin keeps its runtime tables in the main site database
(`writable/db.sqlite`, `paths.db`): `station0_404`, `station0_404_daily`,
`station0_404_refs`, and `station0_redirect_hits`. `Plugin.php:90` takes
the shared `PDO::class`. User accounts, 2FA, remember tokens, sign-in links,
passes and rate limits live in the same file.

Nearly all of the plugin's writes come from bots and scanners: every logged
404 (several upserts) and every redirect hit, which is counted *inside the
request* (see the related TODO). On tanecnizona.cz (Forpsi, NFS, `journal:
delete`), 259 404s were logged and thousands of redirect hits counted in
three days, while accounts change a few times a week.

On 20 Dec 2026, `PRAGMA integrity_check` of the production `db.sqlite`
reported `wrong # of entries in index sqlite_autoindex_station0_redirect_hits_1`
in three separate downloads. The index had one entry more than the table
(2479 vs 2478 rows) and no duplicate rules. `app.log` has 21× `Redirects:
hit counter failed: 10 disk I/O error` since 16 Dec. Visitors see no harm,
but the file that is getting damaged is the one holding the accounts. A
damaged accounts database can't simply be deleted the way
`search.sqlite` or `search-log.sqlite` can: it needs a console
`REINDEX`, which FTP-only hosting doesn't have.

## Proposed fix (to be weighed)
Two directions, same goal: the file written by anonymous traffic is never
the one holding the accounts.

1. **Redirects plugin gets its own file** (e.g. `writable/redirects.sqlite`,
   WAL unless `sqlite.journal` says otherwise), following the search-log
   split in 0.23.1: its own PDO and `Store`, a short busy wait, errors
   logged once per request and never shown on the page, and existing rows
   moved over when the file is created. If it is damaged, delete it and
   start again: only stats are lost, the rules stay in `_redirects.yaml`.
   This change is the smallest and fits the pattern that analytics and the
   search log already use.
2. **Or the reverse: accounts in their own file** (`users*`,
   `station0_login_links`, `station0_passes`, `station0_user_prefs`),
   with `db.sqlite` left for runtime data. This protects accounts from
   *any* future plugin that writes from the request path, but it is a
   bigger migration: auth library tables, `user:*` console, the deploy
   step that ships `db.production.sqlite`, and backups.

Open questions for the decision:
- Should `station0_throttle` (rate limits, written on every sign-in attempt and
  on bot traffic to forms) stay with the accounts or move with the logs?
- Should a plugin be able to say "my data is disposable", so that core
  recreates its file automatically when `Sqlite::isCorrupt()`, as search
  does?
- Does this land together with moving the hit count after the response
  (`TODO/plugin-analytics-sqlite-network-storage.md`) or separately?

## Done when
- Decided which direction (or neither) and why, noted here or in the
  CHANGELOG.
- If (1): redirects data lives in its own file, existing rows are migrated
  on first use, and a damaged file is replaced without touching
  `db.sqlite`. Tests cover the migration and the corruption path. The
  storage table in `docs/redirects.md` is updated, and the README network
  storage section says which files can be deleted safely.
