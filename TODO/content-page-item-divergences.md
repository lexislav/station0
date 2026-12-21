---
title: Pages vs collection items — review, rename, delete and event differences that are bugs
status: open
priority: medium
area: content
created: 2026-12-21
related: [src/Controller/Admin/PageController.php, src/Controller/Admin/CollectionController.php, src/Service/CollectionRepository.php, TODO/content-revision-followups.md, TODO/collections-translation-block-align.md, TODO/code-dry-core.md]
---

## Problem
The page and item flows are written twice (see `TODO/code-dry-core.md`) and
have drifted. Bugs found in the core review of 2026-12-21:

1. **A draft revision can be published.** The revision action
   (`PageController.php:1631-1647`, `CollectionController.php:568-585`)
   never checks the revision's `state`. The UI offers *Publish* only for
   `pending` (`admin/templates/_revision.twig:62-64`), but *force-publish*
   is shown to reviewers for any revision (`:15`). Required fields are
   checked only on submit, so a draft revision with gaps goes live.
2. **Item renamed in another tab ⇒ bare 404 on save.** `CollectionController::update()`
   (`:353-355`) returns 404 when the slug is gone; the editor's input is
   lost. Pages re-render at the new address (`PageMoves`, `movedForm()`).
3. **Event `lang` means different things.** `PageController::pagePayload()`
   (`:1867-1871`) adds `lang` whenever `$page->lang !== ''` — on a
   multilingual site every default-language `page.*` event carries the
   default code; `collection.item.*` events carry `lang` only for
   translations. Hooks filtering on `lang` see different semantics.
4. **Item delete leaves folders.** `CollectionRepository::delete()`
   (`:541-571`) unlinks only top-level non-dot files and `rmdir`s only an
   empty folder; a sub-folder or dotfile keeps the folder (without
   `item.txt`). A later item with the same slug (`store()` uniqueness uses
   `find()`, which needs `item.txt`) writes into it and inherits the files.
   Pages use `removeTree()` (`ContentRepository.php:944-959`).
5. **Deleting a translation leaves its pending revision** (both
   `deleteTranslation()`): `page.pending.en.txt` stays and `ReviewQueue`
   keeps listing it; publishing it recreates the translation.
   `ReviewQueue.php:97` suggests revisions of an unwritten translation are
   intended — confirm, then either delete it with the translation or
   document it.
6. Small: `applyReviewNote` requires `$this->rights !== null` for a return
   note on items, not on pages (`CollectionController.php:729-738` vs
   `PageController.php:160-170`) — only matters without ContentRights.

## Why it matters / why deferred
1 lets incomplete content go live past the review rules; 2 loses typed work;
3 confuses task hooks; 4–5 leave stale files. Each is small; they were found
together and are cheapest to fix together, ideally while extracting the
shared review code.

## Proposed fix
1. `publish` / `force-publish` require `state = pending`, or run
   `requiredMissing()` on `withRevision()` before saving and refuse with the
   gaps (`?revision=missing`).
2. Record item renames (a `PageMoves`-like record keyed `collection/slug`,
   or reuse `PageMoves` with an `item:` prefix) and re-render at the new
   slug with 409; at least 409 "renamed" with the input kept.
3. Pick one rule (`lang` only for translations, or always) for both kinds;
   document it in the README event table; CHANGELOG note for hooks.
4. Share `removeTree()` (`Support\Fs::removeTree()`, also used by
   `ThumbService::removeTree()` and `UploadChunks::removeDir()`) and use it
   in `CollectionRepository::delete()`.
5. Decide, then implement or document.

## Done when
- Tests in `tests/Admin/RevisionAppTest.php` (draft revision not
  publishable / required gaps refused), `EditConflictAppTest` (item renamed
  elsewhere), an event payload test for both kinds, an item delete test
  with a sub-folder and a dotfile.
- `docs/admin-access.md` ("Pending revisions") and CHANGELOG updated.
