---
title: Legacy / back-compat code paths — remove what was deprecated
status: open
priority: low
area: code
created: 2026-12-21
related: [CHANGELOG.md, docs/visibility.md]
---

## Problem
The review of 2026-12-21 found 17 paths that only exist for older content,
configs or sites. The maintainer decided on 2026-12-22 which go. Step 1
(`paths.uploads` removed, the rest below deprecated with CHANGELOG
"Deprecated" lines) is done; the removals are left. Row numbers are those of
the original review.

| # | What | Where | Use instead |
|---|---|---|---|
| 3 | `$page->published` / `$item->published` magic `__get/__set/__isset` | `Page.php`, `CollectionItem.php` (end of class, `@property` in the docblock) | `isPublished()`, `$status` |
| 5 | `site/content/collections/_groups.yaml` still read | `NavGroups::central()`, `$onLegacyFile` + its closure in `Bootstrap` | `site/content/_groups.yaml` |
| 6 | `/admin/collection-groups/{group}` → 301 | route in `Bootstrap`, `CollectionController::group()` | `/admin/groups/{group}` |
| 8 | Analytics option `ipHeader` | `Analytics/Plugin.php` (default, `configure()`, `Collector` options + warning closure), `Collector::hit()` + `$onIpHeader`, `proxySignal()` comment | core `proxy` config |
| 14 | Console `assets:relink` | `bin/console` (case + help line) | – |

**Kept by decision** (don't reopen): 1 `Published:` read, 2 `Published:`
mirror written, 4 future `PublishedAt` schedules, 7 search-log rows moved
from the main PDO, 9 plain 2FA seeds sealed, 10 analytics `Store::upgrade()`,
11 analytics "unsplit" days, 15 `pages:orphans`, 16 content without
`CreatedBy:`, 17 list-form schemas (documented in the README).

## Why it matters / why deferred
Sites need one minor release with the warnings before the code goes.

## Proposed fix
In the next minor release after the one with the deprecations, one PR:
- Remove the code of 3, 5, 6, 8 and 14. Keep `collection-groups` in
  `Plugins::RESERVED_NAMES` a while.
- 3: Twig's `page.published` then resolves to `isPublished()` by itself; add
  a test for it. Writing the undeclared property in PHP must still fail
  loudly (today `__set` throws for unknown names) — final classes without
  `__set` would only raise PHP's dynamic-property deprecation.
- 5: `NavGroupsTest::central()` writes the old location; move it to the new.
- 8: an `ipHeader` left in a config must not stop the plugin from loading.
- `Support\Deprecation` stays for the next deprecation.
- Docs: README, CLAUDE.md ("Deprecations"), `docs/visibility.md`,
  `docs/analytics.md`, `docs/admin-access.md`. Skeleton: `assets:relink` in
  `README.md` and `site/content/pages/guide/console/topic.txt` (+ wipe-demo
  manifest), `ipHeader` note in `AGENTS.md`.

## Done when
The code of 3, 5, 6, 8, 14 is gone, with CHANGELOG "Removed" lines; then
delete this file.
