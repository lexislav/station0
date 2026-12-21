---
title: Dead code, missing Czech admin strings, dead lang keys and docs drift
status: open
priority: medium
area: code
created: 2026-12-21
related: [admin/lang/cs.php, admin/lang/en.php, CLAUDE.md, TODO/code-legacy-paths.md]
---

## Problem
Findings of the dead-code review of 2026-12-21 (PHPStan + shipmonk dead-code
detector, then grep over `src/ bin/ admin/ templates/`, tests and the
skeleton's `site/`). Controller actions, middleware `process()`, PSR-7 /
Twig interface methods, `ActionContext` / `TaskContext` (site API) and
`CollectionItem::publishTime/expireTime` (used from Twig) are live.

**1. User-visible: `admin/lang/cs.php` lacks 7 used keys** — the Czech admin
shows English: `collections_empty`, `collections_hint`,
`collections_items_empty`, `collections_delete_confirm`,
`collections_field_sort`, `collections_field_body`,
`collections_field_body_hint` (e.g. `collections/list.twig:10`,
`collections/form.twig:136, 224`). Plugin lang files are in parity.

**2. Dead methods / constants / properties** (0 callers outside the
definition, tests included unless noted):
- `MediaService::resolveCollectionRef()` — `src/Service/MediaService.php:379`
- `BlockRegistry::snippet()` + private `buildSnippetYaml()` —
  `src/Service/BlockRegistry.php:130`, `:161` (old `:::type` marker format);
  fix the doc refs at `:142`, `:201` and CLAUDE.md ("shares … with `snippet()`")
- `UploadRules::limitFor()` — `src/Service/UploadRules.php:92`
- `VisibilityHorizon::passed()` — `src/Service/VisibilityHorizon.php:98`
- `TwoFactor::encrypts()` — `src/Service/TwoFactor.php:117`
- `ClientIp::forwardHeaderOf()` (static, `:158`) and `ipHeader()` getter
  (`:95`) — `src/Support/ClientIp.php`; drop `forwardHeaderOf()` from the
  CLAUDE.md `ClientIp` row
- `Analytics\Store::rolledDays()` (`:547`), `file()` (`:98`), `rawDays()`
  getter (`:554`)
- `Feed\Feeds::base()` — `src/Plugin/Feed/Feeds.php:63`
- `SettingsStore::dir()` — `src/Plugin/SettingsStore.php:25`
- `Seo\Llms::option()` — `src/Plugin/Seo/Llms.php:40`
- `CollectionRepository::index()` getter — `:109`
- `ContentSearch::log()` getter — `src/Service/ContentSearch.php:41`
- `CspNonce::attribute()` — `src/Support/CspNonce.php:33` (keep only if
  meant for third-party plugins; then document it in `docs/plugins.md`)
- `Session::name()` — `src/Support/Session.php:49`
- private `MemberAuthController::t()` — `src/Controller/MemberAuthController.php:264`
- `TaskHooks::EVENTS` — `src/Service/TaskHooks.php:43` (also stale: lacks
  `visibility.changed`, review and translation events)
- `Typography::OPTIONS` — `src/Support/Typography.php:35` (or use it to
  validate config keys)
- `Roles::MEMBER` — `src/Support/Roles.php:31` (low value; keep or drop)
- Constructor args never read: `CollectionController` `$media`, `$thumbs`
  (`:39`, `:43`; wired `Bootstrap.php:1322`), `SettingsController`
  `$projectRoot`, `$station0Root` (`:33`, `:35`; wired `Bootstrap.php:1412`)
  — drop params and container args; check positional `new …Controller(` in
  tests.
- Keep (site-reachable API): `FileCache::forget()` (`$task->cache()`).
- Test-only, decide: `Visitor::isMember()` / `isGuest()` (`:136`, `:141`),
  `CollectionRepository::createCollection()` (`:290`),
  `Redirects\Log::forget()` (`:262`), `IndexNow::queued()` / `key()`
  (mark `@internal`), `admin/assets/columns.js` `unwrapOrder()` (`:79`).
  Keep `ContentIndex::parsedCount()` (bench instrumentation) and
  `upload.js` `_abortAll`.
- Small: `Analytics\Store::purge()` (`:528`) leaves the `marks` table.

**3. Dead lang keys** (en + cs where present): `pages_tab_structure`,
`pages_tab_streams`, `pages_all_records`, `page_field_published`,
`collections_th_item_title`, `collections_th_status`,
`collections_th_sort`, `plugin_settings_back` (`admin/lang/`), and
`redirects_test_none` (`src/Plugin/Redirects/lang/`). Dynamically built keys
(`role_*`, `order_*_title`, `list_col_*`, `email_*`, …) were checked and are
live.

**4. CSS leftovers** in `admin/assets/admin.css`: `.img-thumb-name`
(`:965-969`); `.btn-primary` alias (`:421-422`, maybe kept for third-party
plugins — decide).

**5. PHPStan real-but-small**: `AuthController.php:128` catches
`InvalidEmailException` that `loginWithUsername()` never throws;
`PageController.php:1733` closure `use ($label)` unused;
`ContentRepository.php:1522` dead `$path === ''` branch in
`normalizePath()`. Phpdoc drift: `PageController.php:21,25` `canPreview`
(called with the path), `MediaService.php:296` markdown closure (5 params
since 0.55), `Analytics/AdminController.php:34` `$t`, `Collector.php:41`
(`geoip`), `TemplateBlocks.php:103,148` (`textTypography`, `columns`),
`ProfileController.php:312` (`noticeArg`), `UserRepository.php:81-85`
(`username`), `FieldSchema.php:92`. Redundant `array_values()` / `is_array()`
/ `?->` are cosmetic — fix when touching the file.

**6. Docs drift**: CLAUDE.md "Common gotchas" still names `public/uploads/`
(see `TODO/code-legacy-paths.md`); `access.sessionHours`
(`Bootstrap.php:882`) is documented only in CLAUDE.md, not in
`docs/` / README / AGENTS.md (unlike `rememberDays`); `paths.shrinkQueue`
(`Bootstrap.php:1995`) undocumented (internal — say so or leave);
`ActionContext::method()`, `TaskContext::output()`, `$runId`, `$user` are
public but missing from the documented API lists.

## Why it matters / why deferred
Item 1 is a visible translation gap (five-minute fix). The rest is
maintenance: dead code misleads readers and reviewers. No behaviour change
expected, so it can go in one cleanup PR.

## Proposed fix
Add the Czech strings first. Then remove the dead items in one PR, update
the doc comments / CLAUDE.md rows that mention them, and fix the phpdoc
drift so PHPStan's list gets shorter.

## Done when
- `admin/lang/cs.php` has every key `en.php` has (a test that compares the
  key sets of en / cs, core and plugin lang files, would keep it so).
- The listed dead items are removed or explicitly kept with a reason in a
  comment; the full test suite and PHPStan pass.
- CLAUDE.md and docs updated as listed under 6.
