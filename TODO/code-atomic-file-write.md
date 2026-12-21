---
title: Support\AtomicFile — content writers rename a failed temp file over the live file
status: open
priority: high
area: code
created: 2026-12-21
related: [src/Service/ContentRepository.php, src/Service/CollectionRepository.php, src/Support/Revision.php, src/Plugin/Redirects/Store.php, src/Plugin/Redirects/Compiler.php, src/Service/ThumbService.php]
---

## Problem
"Write a temp file, rename it over the target" is written about 20 times.
The most important writers don't check the result of `file_put_contents()`
before `rename()`:

| file:line | checks write | lock | cleans tmp |
|---|---|---|---|
| `Service/ContentRepository.php:569` save, `:619` saveTranslation | no | none | no |
| `Service/CollectionRepository.php:383`, `:432` | no | none | no |
| `Support/Revision.php:103` write, `:128` mark | no | none | no |
| `Service/FileCache.php:30` | no | none | no |
| `Service/TaskRuns.php:183` | no | – | no |
| `Plugin/Redirects/Store.php:427` (`_redirects.yaml`) | no | `<compiled>.lock` | no |
| `Plugin/Redirects/Compiler.php:126` (+ opcache_invalidate) | no | (caller) | no |
| `Plugin/SettingsStore.php:86-88` | yes, throws | sys temp dir | yes |
| `Service/MediaMeta.php:319-323` | yes, throws | temp dir | yes |
| `Service/PageMoves.php:63-66` | yes, silent | `<file>.lock` | yes |
| `Service/ContentIndex.php:140-142`, `:610-619` | partly | non-blocking | partly |
| `Service/ImageShrink.php:159-161`, `:382`; `ThumbService.php:421-428`; `Support/Sqlite.php:98-100` | yes | yes | mostly |

Not atomic at all: `CollectionRepository::saveSchema()` (`:283`),
`ImageShrink.php:268` (job attempts).

On a full disk / quota `file_put_contents()` returns `false` after a short
write; the content writers then rename the empty or truncated temp file over
`page.txt`, `item.txt`, `page.en.txt`, `page.pending.txt` and report success.
The redirects store does the same with `_redirects.yaml`: an empty file
parses as `[]` (all rules gone, made permanent by the next admin write), a
truncated one is "broken" (no rules apply). Three temp naming schemes
(`f.tmp.<hex>`, `f.<hex>.tmp`, `f.tmp-<hex>`) and four lock locations.

Close relative: `ThumbService::loadOrCreateKey()` (`:81-98`), the key store
for thumbs, the 2FA box key (`Bootstrap.php:1763`) and IndexNow. A request
arriving between `fopen($file, 'x')` and `fwrite()` reads an empty key. Only
on the very first use; low probability, but for the 2FA key the result would
be a seed sealed with an empty key.

## Why it matters / why deferred
Data loss on shared hosting with a full disk, reported as a successful save.
The careful variants (SettingsStore, MediaMeta) exist; the core writers just
don't use the same pattern. Found in the core and plugin reviews of
2026-12-21 (C4, D2-9, C12).

## Proposed fix
- `Support\AtomicFile::write(string $path, string $data, ?int $mode = null,
  bool $opcache = false): void` — mkdir parent, dot-prefixed temp file in
  the same dir (one naming scheme, invisible to listings / globs), compare
  bytes written with `strlen($data)`, rename, unlink the temp file on any
  failure, throw `RuntimeException`; optional `opcache_invalidate`.
- `AtomicFile::locked(string $lockFile, \Closure $fn, bool $wait = true)`
  for the read-modify-write users (SettingsStore, MediaMeta, PageMoves,
  Redirects Store).
- Start with the six content writers + Revision, then Redirects
  Store / Compiler, FileCache, TaskRuns, then the rest mechanically.
- `Support\KeyFile::loadOrCreate()`: write a temp file, then `link()` it
  into place (atomic create-if-absent), or re-read until non-empty; keep
  `ThumbService::loadOrCreateKey()` as an alias.
- Controllers then see an exception instead of a silent success (500 from
  ErrorMiddleware — better than data loss); a friendly 507 notice can follow.

## Done when
- Unit test for `AtomicFile` with an unwritable dir / a simulated short
  write: the target file is unchanged and no temp file is left.
- All writers in the table use it (grep for `rename($tmp` finds only
  `AtomicFile`).
- A redirects test: a failed write leaves `_redirects.yaml` as it was.
- CHANGELOG entry.
