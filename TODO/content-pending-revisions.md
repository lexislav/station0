---
title: Pending revisions — a contributor proposes a change to live content
status: open
priority: low
area: content
created: 2026-12-19
related: [TODO/content-history.md, src/Service/ContentRights.php, src/Service/ContentRepository.php, src/Controller/Admin/PageController.php, src/Controller/Admin/CollectionController.php, docs/admin-access.md]
---

## Problem
Since 0.52 a `contributor` writes new pages / collection items as drafts and
submits them for review (`Status: pending`); an editor publishes or returns
them. Live (and archived) content is **read-only** for a contributor
(`ContentRights::mayEditPage()` needs every language version of the page to
be draft / pending), so a contributor can't fix a typo in a published
article — they must ask an editor.

## Why
The typical outside author writes new articles (covered), but sites with
contributors also want them to keep their own published pieces up to date,
with an editor approving each change without taking the live page offline.

## Proposed fix
A **pending revision** stored beside the live file (option 3b of the
original analysis; "unpublish on edit" was rejected — it takes the page
offline):
- Storage: `page.pending.txt` / `page.pending.en.txt` next to the content
  file, or `writable/revisions/…` — shared with `TODO/content-history.md`
  (snapshots + diff); do them together or after it.
- `ContentRepository::contentFileIn()`, `Languages::translationFile()`,
  `ContentIndex`, `SearchIndex`, `RelationIndex` skip it; `/media` and
  uploads refuse the name.
- The contributor's save of a live page they created (`CreatedBy:`) writes
  the revision; the form opens the revision when one exists; uploads go
  into a staging place or are accepted (files are unlinked until publish).
- Reviewer: field-by-field diff (from content history), *Publish revision*
  = replace the file (one write, events `page.approved`), *Return*
  = keep the revision with a note; `ContentVersion` conflicts when the live
  file changed meanwhile.
- Queue (`ReviewQueue`) lists revisions beside pending entries.

## Done when
- A contributor can propose a change to their own live page / item; the
  live version stays as is until an editor publishes the revision.
- Indexes, search, sitemap, `/media` never see the revision file.
- App tests for propose / publish / return / conflict; docs in
  `docs/admin-access.md` ("Contributors and review").
