---
title: Renaming to a taken slug — pages answer 500, collection items silently keep the old slug
status: open
priority: medium
area: content
created: 2026-12-21
related: [src/Controller/Admin/PageController.php, src/Controller/Admin/CollectionController.php, src/Service/ContentRepository.php, src/Service/CollectionRepository.php]
---

## Problem
Same operation, two wrong answers:

- **Pages:** `PageController::update()` (`src/Controller/Admin/PageController.php:1364-1369`)
  calls `ContentRepository::rename()`, which throws `RuntimeException("A page
  with slug … already exists here.")` (`ContentRepository.php:762`). Nothing
  catches it ⇒ ErrorMiddleware 500, the editor's input is lost.
- **Items:** `CollectionController::update()` (`:386-393`) catches the same
  exception from `CollectionRepository::rename()` (`:588`) and ignores it ⇒
  saved under the old slug, redirect to the list, no notice.

Scenario: edit `/blog/a`, type slug `b` while `/blog/b` exists (or `B` on a
case-insensitive file system), save. Minor: page `store()` and collection
`store()` make a new slug unique differently (random hex suffix vs `-2`,
`-3`).

## Why it matters / why deferred
Editors hit it by accident; a 500 loses typed work. Found in the core review
of 2026-12-21; untested.

## Proposed fix
Check before saving: a `slugAvailable()` on both repositories (the same
`is_dir` test `rename()` uses) and re-render the form with 422 + `errorKey`
`slug_taken` and the input kept, like `lang_slug_taken` for translated slugs
(`PageController.php:1446`). Keep the exception in `rename()` as the last
guard. New lang key in `admin/lang/en.php` and `cs.php`.

## Done when
- A test per controller: rename to an existing slug ⇒ 422, notice, input
  kept, nothing moved.
- CHANGELOG entry.
