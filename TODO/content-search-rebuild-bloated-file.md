---
title: A full search index rebuild leaves a bloated file that is slow on network storage
status: open
priority: medium
area: content
created: 2026-12-22
related: [src/Service/DocumentIndex.php, src/Service/SearchIndex.php, src/Support/Sqlite.php, TODO/plugin-analytics-sqlite-network-storage.md]
---

## Problem

A full rebuild of the search index happens inside the existing SQLite file.
`DocumentIndex::sync()` (origin/main; before the refactor `SearchIndex::sync()`)
sees a changed fingerprint (`FORMAT` bump, changed schema files, languages)
or `rebuild()` (`console search:rebuild`, which deletes the `fingerprint` meta
row). Then, in one transaction, it runs `DELETE FROM fts` / `DELETE FROM docs`
and inserts every document again. The rows are deleted one by one, and nothing
runs `VACUUM` afterwards. The file keeps the freed pages and the new data is
spread across the old file.

The same path serves every `DocumentIndex` (also `RelationIndex`).

Measured on a production site (Taneční zóna, Forpsi shared hosting, files on
NFS, 1 463 documents), 22 Dec 2026:

- Deploying 0.60.12 (index `FORMAT` changed in 0.60.11) rebuilt the index at
  17:08 inside the old file. The result was **21.2 MB, with 1 784 of 5 183
  pages free**. Nothing wrote to it after that.
- At 20:02 only `search.sqlite` was deleted. The index rebuilt from scratch:
  **14.8 MB, 162 of 3 625 pages free**, FTS segments 11 (was 7, so it was
  not fragmentation).
- A common word, "tanec" (200 results, `p=2`, server median): **585 ms
  before, 357 and 364 ms after**. Queries with few results did not change
  (136 → 144, 158 → 170, 211 → 212 ms). On 20 Dec the same delete-and-rebuild
  had brought "tanec" to 328 ms as well. The first search after deleting the
  file took 4.6 s.
- The same states measured locally (SSD, same content and version): 14.8 MB
  vs 21.2 MB after `search:rebuild`. The SQL query time is identical
  (36–38 ms ± 2 ms). Thousands of single-document re-indexes and
  `INSERT INTO fts(fts) VALUES('optimize')` change nothing either.

So the size and layout of the file make no difference locally and a large
one on NFS. The mechanism (scattered pages, more reads over the network) is
inferred, not measured. Server load at the time of the test cannot be fully
ruled out either: the test is one before/after pair (plus the 20 Dec delete).

Raw data: site repo `zonaperformance.cz`, `docs/rychlost.md` chapter 6d
(→ *Test na produkci*), commit 02728fb, `docs/rychlost/vysledky/*prestavb*`.

## Why it matters / why deferred

Every deploy that changes the index fingerprint can make search slower on
network storage until someone deletes the file by hand. origin/main is
already at `FORMAT = 6`, so the next deploy will repeat it. The slowdown is
largest for the most common queries, i.e. the ones visitors type most. It is
not visible in local development, so it goes unnoticed. It was found only
because the site measured search speed over several days.

## Proposed fix

- On a full rebuild (`!$fresh`), build the index into a **new file** and
  replace the old one, instead of deleting rows inside it. Or, simpler,
  **run `VACUUM` after a full rebuild** (outside the transaction). Either
  gives a compact file. `VACUUM` needs free space for a copy and holds a
  write lock for its duration. On 1 463 documents that is small, but other
  requests must not wait on it.
- **Careful on Forpsi:** replacing the file by rename is not reliable there.
  On 20 Dec 2026 replacing a damaged `search.sqlite` failed
  (`Sqlite::replace()` → `AtomicFile::write()` → `rename()`), and the file
  had to be deleted over FTP. A "build new file, rename over old" approach
  needs a fallback for when the rename fails or another request still has
  the old file open, e.g. `VACUUM` in place, or keep the old file and retry
  later. Related: `TODO/plugin-analytics-sqlite-network-storage.md`.
- Consider the same for `RelationIndex`, which shares the code.
- Optional: `search:rebuild --compact` / a `search:vacuum` console command,
  so a site can fix an existing bloated file without deleting it.

## Done when

- After a fingerprint change or `search:rebuild`, the index file is about the
  size of one built from scratch: the free-page share (`PRAGMA freelist_count`
  / `page_count`) is small, not ~35 %. A test covers it.
- The rebuild still works when the file cannot be renamed or replaced (the
  network storage case), and it never leaves search unavailable or the file
  empty.
- CHANGELOG notes it. `docs/` (search, deployment) says that the first search
  after a format change rebuilds the index and how long that takes.
