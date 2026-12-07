---
title: Skeleton docs for the content index (AGENTS.md, README, config example)
status: open
priority: medium
area: docs
created: 2026-12-07
related: [docs/content-index.md]
---

## Problem
The content index (`index.check`, `index:rebuild`, `cache:clear` in deploy
scripts for `version` mode) is documented in this library only. The skeleton
(`lexislav/get-station0`) AGENTS.md / README and the commented
`site/config.php` don't mention it.

## Why it matters / why deferred
Separate repository; the default (`mtime`) needs no action, so existing sites
are unaffected. Sites that switch to `version` must add `cache:clear` to
their deploy step.

## Proposed fix
After the release that ships the index: AGENTS.md "Ground rules" / "Verify
your work" (writable/cache/content-index.php is runtime state; `version`
mode + deploy line), README deploy section, a commented `'index' => ['check'
=> 'mtime']` in `site/config.php`, map row for `writable/`.

## Done when
Skeleton PR merged, referencing the released version (≥ x.y).
