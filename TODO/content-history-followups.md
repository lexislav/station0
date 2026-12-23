---
title: Content history — trash for deleted pages, age limit, git mode
status: open
priority: low
area: content
created: 2026-12-23
related: [docs/content-history.md, src/Service/ContentHistory.php, TODO/media-library.md]
---

## Problem
0.61 shipped the history (versions, restore, conflict diff). Left out:

1. **A deleted page or item can't be brought back.** Its history goes with it.
2. **No age limit** (`history.days`): versions leave by number only.
3. **No history of files**: a version may name an image that is gone; the
   screen says so, nothing more.
4. **Git mode**: commit on save when `site/content` is a repository.
5. **Two saves at the same moment** (no lock around read + write in the
   repositories): the text of the first may be in neither the file nor the
   history. The admin forms are guarded by `base_version`; tasks aren't.

## Why it matters / why deferred
(1) is the one editors will miss. It needs its own decisions: whole folder
with assets and sub-pages, how long, disk use, who may restore, a taken
address, redirects recorded on delete.

## Proposed fix
1. `delete()` moves the folder to `writable/trash/<stamp>/` with a JSON note
   (path, account, title) instead of removing it; a *Recently deleted* list with
   restore, pruned by age. Take the history dir along.
2. `history: {keep, days}`, pruned in `ContentHistory::prune()`; always keep
   the newest version.
3. With the trash or the media library.
4. A listener on the content events.
5. `AtomicFile::locked()` around the repositories' read-modify-write.

## Done when
- Delete → restore of a page with files and sub-pages is tested, with the
  rights of `docs/admin-access.md`; docs and README updated.
