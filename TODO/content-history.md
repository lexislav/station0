---
title: Content history — previous versions of pages and items, restore from the admin
status: open
priority: low
area: content
created: 2026-10-27
related: [src/Support/ContentDiff.php, src/Support/ContentVersion.php, src/Service/ContentRepository.php, src/Service/CollectionRepository.php]
---

## Problem
A save replaces the content file; the previous version is gone unless the
site keeps `site/content/` in git and someone commits. Editors cannot see
what changed or undo a bad edit / delete from the admin.

## Why it matters / why deferred
Flat files make this easier than in a database CMS, so it is a cheap
advantage to claim. Low priority: developers already get history from git.

## Proposed fix
- Before `save()` / `delete()` overwrites a content file, copy it to
  `writable/history/<kind>/<path-hash>/<Ymd-His>-<user>.txt` (plus a small
  JSON line: user, action, original path). Assets are not versioned in v1.
- Retention: keep last N versions and/or D days (`history.keep`,
  `history.days`), pruned on write; `history: false` disables.
- Admin: "History" on the edit page — list of versions, plain-text diff
  against current, *Restore* (= a normal save, so it is itself versioned and
  fires `page.saved`). Deleted pages/items: a "Recently deleted" list with
  restore while the copy exists (page dir assets are deleted today — decide
  whether delete should move the dir to history instead).
- Optional git mode later: commit on save when `site/content` is a repo.
- Edit conflicts (moved here from `admin-edit-conflict-followups.md`, the
  rest of which shipped in 0.44.1): the 409 notice says *that* the file
  changed, not *what*. With the version the form was opened with in the
  history, show a field-by-field diff of theirs vs. yours (title, fields,
  blocks) next to *Overwrite* / *Reload*. The diff exists since 0.57:
  `Support\ContentDiff` + `diffRows()` in Page/CollectionController (the
  pending-revision review) — reuse it here.

## Done when
- Tests: save keeps the previous version, retention prunes, restore writes
  the old content and records a new version, delete → restore; a 409 edit
  conflict shows the diff (`tests/Admin/EditConflictAppTest.php`).
- CLAUDE.md note; `writable/history/` documented for backups.
