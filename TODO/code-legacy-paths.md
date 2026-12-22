---
title: Legacy / back-compat code paths — deprecate and remove what was decided
status: open
priority: low
area: code
created: 2026-12-21
related: [TODO/code-dead-code.md, CHANGELOG.md, docs/visibility.md]
---

## Problem
The dead-code review of 2026-12-21 found 17 paths that only exist for older
content, configs or sites. None is broken; each costs reading time and
tests.

**Decided by the maintainer on 2026-12-22:**
- **Remove now:** 12 (`paths.uploads`, also in the skeleton); 13 = fix the
  comment only.
- **Deprecate now** (CHANGELOG "Deprecated"; 5 and 8 also log a warning, 14
  prints one), **remove in the next minor after that:** 3, 5, 6, 8, 14.
  `assets:relink` is therefore not taught about translation files.
- **Keep:** 1, 2, 4, 7, 9, 10, 11, 15, 16, 17 (17: document the list form
  and fix the phpdoc).

| # | What | Supports | Since | Where | Removal path |
|---|---|---|---|---|---|
| 1 | `Published: true/false` read when `Status:` is missing | content before 0.9 | 0.9.0 | `Support/Visibility.php:52`, `Page` / `CollectionItem` `$published` arg | console migration (`Status:` from `Published:`), then drop |
| 2 | `Published:` mirror written on every save | pre-0.9 readers / downgrade | 0.9.0 | `ContentRepository.php:598, 1475`, `CollectionRepository.php:796` | stop writing; old files keep a harmless key |
| 3 | `$page->published` / `$item->published` magic `__get/__set/__isset` | pre-0.9 templates | 0.9.0 | `Page.php:230ff`, `CollectionItem.php:127ff` | unused in core + skeleton; deprecate, remove |
| 4 | Future `PublishedAt` schedules while `PublishAt` is absent | pre-0.9 scheduling | 0.9.0 | `Visibility::publishTimestamp()` `:237`, `_visibility_fields.twig:7` | migrate future `PublishedAt` → `PublishAt` |
| 5 | `site/content/collections/_groups.yaml` still read | 0.7.x group file | replaced 0.8.2 | `NavGroups.php:25, 67, 402` | warn, then drop |
| 6 | `/admin/collection-groups/{group}` → 301 | old bookmarks | 0.8.2 | `Bootstrap.php:1529`, `CollectionController::group()` `:112`, `Plugins::RESERVED_NAMES` | drop route + method, keep the reserved name a while |
| 7 | Search-log rows moved from the main PDO (`legacy:` closure) | ≤ 0.23 sites | 0.23.1 | `SearchLog.php:27, 57-96`, `Bootstrap.php:1095` | once every site ran ≥ 0.23.1 with the log on |
| 8 | Analytics option `ipHeader` | sites before the core `proxy` config | deprecated 0.37.0 | `Analytics/Plugin.php:51, 76, 79, 138`, `Collector.php:232-236, 277` | remove option + branch |
| 9 | Plain 2FA seeds sealed on start (`sealStored()`) | seeds from 0.41 | 0.42.0 | `Bootstrap.php:1008`, `TwoFactor.php:37, 393` | keep while "no libsodium ⇒ plain" is supported |
| 10 | Analytics `Store::upgrade()` FORMAT 1→7 | `analytics.sqlite` from 0.21–0.41 | 0.37–0.41.1 | `Store.php:110-116, 186-211` | drop the `< 3` branch once no pre-0.38 file exists |
| 11 | Analytics "unsplit" rollup days | days rolled before 0.37 | 0.37 | `Report::unsplitBefore()` `:104, 183`, `traffic.twig:62, 75`, lang `analytics_bots_since`, `analytics_not_comparable_split` | ages out with `retentionMonths` (25) — after ~2029 |
| 12 | `paths.uploads` mkdir | old `public/uploads` | legacy since page-local media | `Bootstrap.php:1982-2013`; skeleton `site/config.php:235`, `.gitignore:12, 16`; CLAUDE.md "Common gotchas" | nothing reads it — remove from Bootstrap, skeleton config, `.gitignore`, CLAUDE.md |
| 13 | `/uploads` absolute refs passed through | content linking `/uploads/…` | pre page-local media | `MediaService.php:255` (comment only; generic `/…` passthrough) | nothing to remove; fix the comment |
| 14 | `assets:relink` console command | absolute `/media/<page>/x` refs | 0.x | `bin/console:338` | one-off migration; candidate for removal |
| 15 | `pages:orphans [--delete]` | sub-page folders left by deletes before 0.56 | 0.56 | `ContentRepository::orphans()` `:888-893`, `bin/console:521` | keep a few releases, then remove |
| 16 | Content without `CreatedBy:` = nobody's | pre-0.52 content | 0.52 | `ContentRights.php:29` | a rule, not removable — document only |
| 17 | List-form schema (`- name: x`) accepted by `FieldSchema::normalize()` | undocumented | – | `FieldSchema.php:92` | document or drop; fix the phpdoc either way |

(Plain Markdown body = one text block, `PageRenderer.php:152`, is a
documented feature, not legacy.)

## Why it matters / why deferred
Removing back-compat can break old sites on update, so it needs a decision
and usually a CHANGELOG deprecation first. Nothing here is urgent.

## Proposed fix
1. One PR: remove 12, fix 13 and 17, add the deprecations. A separate
   skeleton PR for 12 (`site/config.php`, `.gitignore`).
2. In the next minor release: remove 3, 5, 6, 8 and 14 (keep the reserved
   plugin name of 6 a while).

Start after `TODO/code-dead-code.md` is merged (same files).

## Done when
- Step 1 released with its CHANGELOG lines and tests for the two warnings.
- Step 2: the code of 3, 5, 6, 8, 14 is gone, with CHANGELOG "Removed"
  lines; then delete this file.
