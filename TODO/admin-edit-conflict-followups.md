---
title: Edit conflict guard — follow-ups (deletes, drag & drop moves, showing what changed)
status: open
priority: low
area: admin
created: 2026-12-03
related: [src/Support/ContentVersion.php, src/Controller/Admin/PageController.php, src/Controller/Admin/CollectionController.php, content-history.md]
---

## Problem

The edit forms of pages and collection items refuse a stale save (409,
`ContentVersion`, 0.15.7). Three cases are not covered yet:

- **Delete** of a page / item / translation that someone changed after the
  list or form was opened deletes their changes too.
- **Drag & drop moves and reorders** (`/admin/pages/reorder`) carry no
  version; a move of a page another editor is just editing makes their
  save a 404.
- The conflict notice says *that* the file changed, not *what* changed.

## Why it matters / why deferred

All three are rarer than two saves of one form, and the fix for the common
case was small. A diff view is easier once content history exists.

## Proposed fix

- Delete forms post `base_version` too; mismatch ⇒ back to the edit form
  with a notice.
- The page tree sends the versions of moved pages with the reorder JSON;
  mismatch ⇒ 409 JSON, the tree reloads.
- A save whose page was moved / renamed meanwhile: find it by its old path
  in the redirect rules (or a move log) and show "moved to …" instead of 404.
- Conflict notice: a field-by-field diff of theirs vs. yours (with
  `content-history.md`, the version the form was opened with is available).

## Done when

Tests for each case in `tests/Admin/EditConflictAppTest.php`.
