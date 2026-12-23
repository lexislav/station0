---
title: Redirects — false "target is not a live page" for plugin and action addresses
status: open
priority: low
area: plugins
created: 2026-12-23
related: [src/Plugin/Redirects/AdminController.php]
---

## Problem
The rule list warns *The target is not a live page* for every local target that
`ContentRepository::find()` does not know (`AdminController::warnings()`). A
target served by something else is reported too: the demo's rule `/feed` →
`/feed.xml` (plugin `feed`) carries the warning although the feed answers 200.

## Why it matters / why deferred
Editors learn to ignore the warning, or "repair" a rule that works. Only the
list is wrong, the redirect itself is right. Noticed on the 0.62.0 guide
screenshots.

## Proposed fix
No warning when the target is one of `Plugins::reservedPaths()` (feeds,
sitemap, `*.md` …), a site action's path or `access.loginPath`. Check whether
`/media/…` targets are affected as well.

## Done when
- `/feed` → `/feed.xml` has no warning while the plugin is on; a target that
  nothing answers still has one. Test in `tests/Plugin/Redirects/`.
