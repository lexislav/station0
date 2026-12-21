---
title: Pending revisions — follow-ups after 0.57
status: open
priority: low
area: content
created: 2026-12-19
related: [src/Support/Revision.php, src/Support/ContentDiff.php, src/Controller/Admin/PageController.php, src/Controller/Admin/CollectionController.php, docs/admin-access.md, TODO/content-history.md, TODO/content-page-item-divergences.md]
---

## Problem
0.57 shipped pending revisions (a contributor proposes a change to their own
live page / item; an editor publishes, returns or discards it). Left out:

1. **Files of a discarded / returned proposal stay.** Uploads into a revised
   entry go straight into its folder (unlinked until published). Discarding
   the proposal leaves them there; the admin has no file delete.
2. **The editor can't edit the proposal itself** before publishing — only
   publish, return with a note, or discard. A small fix means publishing,
   then editing the live page (two saves, two `page.saved` events).
3. **Plugin panels show the live entry** while the author edits a
   proposal (the SEO preview panel resolves the saved page, not the
   proposal).
4. **Preview of the proposal** on the public site (a "preview this change"
   link rendering the revision over the live page) does not exist; the
   reviewer sees only the field diff.
5. **The block diff is per index**: moving a block shows every block after
   it as changed.

(Bugs of the revision flow — a draft revision can be published, a deleted
translation leaves its revision — are in `TODO/content-page-item-divergences.md`.)

## Why it matters / why deferred
None of these makes live content wrong; they are comfort for editors.
Deferred to keep 0.57 to the storage, rights, review and invisibility.

## Proposed fix
1. On discard / publish, list files in the folder that the live page and
   the proposal don't reference and were added after `RevisionAt` — offer
   to delete them (or a media library, `TODO/media-library.md`).
2. Reviewer mode of the form: open the proposal in the form (a
   `?revision=edit` view), save = publish with the editor's edits.
3. Pass the proposal as the panel entity when `revising`.
4. `PageController` preview route rendering `withRevision()` with the
   preview bar, for the author and reviewers.
5. Match blocks by type + content similarity before diffing (LCS over
   blocks, like `ContentDiff::words()` over words).

## Done when
Each point has its test in `tests/Admin/RevisionAppTest.php` and a line in
`docs/admin-access.md` ("Pending revisions").
