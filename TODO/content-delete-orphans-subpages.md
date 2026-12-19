---
title: Deleting a page leaves its sub-pages on disk, unreachable
status: open
priority: medium
area: content
created: 2026-12-19
related: [src/Service/ContentRepository.php (delete), src/Controller/Admin/PageController.php (delete), admin/templates/pages/list.twig (delete confirm)]
---

## Problem

`ContentRepository::delete()` removes the page's content file and its
assets but never sub-directories ("those belong to child pages"), while
`PageController::delete()` says "the page and its whole subtree go". After
deleting `/blog` (seen 2026-12-19 on the demo, 0.53 work) the folders
`blog/categories/`, `blog/editing-basics/` … keep their `page.txt`, yet
they are gone from the Structure tree and answer 404 publicly: the parent
folder has no content file, so the chain breaks. They come back if someone
creates a page at `/blog` again — with old content, statuses and `Sort:`.

## Why it matters

Hidden content the editor believes deleted (personal data, drafts), disk
use, and a surprise resurrection. The confirm does not say that sub-pages
are affected either.

## Proposed fix

- Decide: delete the whole subtree (recursive, with translations and
  assets; events per page or one event with the list), or refuse to delete
  a page with sub-pages until they are moved / deleted.
- Say it in the confirm ("… and its N sub-pages").
- A console check that lists folders with content files under a folder
  without one (`ContentIndex` `e` entries).

## Done when

- No page file is left unreachable by an admin delete; tests cover a page
  with sub-pages; docs say what happens.
