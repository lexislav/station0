---
title: Collection item list — new item out of sight, history screen loses the list
status: open
priority: low
area: admin
created: 2026-12-23
related: [README.md "Collection item list"]
---

## Problem
1. Creating an item (or saving one so that it no longer matches the filter)
   leads back to the list page the editor came from. With paging the item may
   not be on that page and nothing says that it was saved
   (`CollectionController::store()` / `update()` → `redirectToItems()`).
2. The history screen and a restore drop the carried list (`list=`): *Cancel*
   on the form after them opens the plain list
   (`CollectionController::historyUrl()`, `ShowsHistory`).
3. Search looks at the default language only (title + slug), not at translated
   titles.

## Why it matters / why deferred
Before paging a new item was always somewhere on the page. 1 needs a "saved"
notice, which the item list has never had and which should look the same for
pages and items; 2 and 3 are rare.

## Proposed fix
1. Redirect with `saved=<slug>`; `items()` prints a notice with the title and a
   link to the item (only when the user may see it). Compare
   `redirects`' `?saved=<id>`, which opens the page showing the rule.
2. Wrap `historyUrl()` and the restore redirect in `keepList()`, pass `keep` to
   `history.twig`.
3. Match the titles of `translations` from the content index too.

## Done when
App tests for the notice (created, no longer matching, contributor) and for the
way back through History; README updated.
