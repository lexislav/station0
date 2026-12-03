---
title: SEO plugin — IndexNow pings on publish, rename, move and delete
status: open
priority: low
area: plugin
created: 2026-12-03
related: [docs/seo.md, src/Plugin/Seo/Resolver.php, src/Support/Events.php, src/Service/TaskLauncher.php, src/Service/VisibilityHorizon.php, TODO/core-public-session-cache.md]
---

## Problem

When a page is published or changes, search engines learn about it only when
they next crawl the sitemap. IndexNow (Bing, Yandex, Seznam, Naver) lets a
site tell them right away. The `seo` plugin (0.15.0) has no such signal.

## Why it matters / why deferred

This was part of phase 5 of the original plan (the former
`TODO/plugin-seo.md`), and it is split out because it stands on its own.
For Czech sites it matters most because of Seznam. Google does not support
IndexNow, so for Google the sitemap's `lastmod` remains the signal.

## Proposed fix

**Setup**

- Option `indexnow: true` turns it on.
- The key is env `INDEXNOW_KEY` if set, else a generated
  `writable/indexnow.key` (made like `thumbs.key`).
- Only `/{key}.txt` with the real key answers. Any other `*.txt` stays a 404.
  The route is reserved via `reservePaths()` once the key is known.

**What gets submitted**

- Listen to `page.saved`, `page.moved` and `page.deleted`.
- Submit every indexable translation of the page, plus its parent listing
  page.
- After a rename or move, also submit the old URLs (`previous_path`,
  `previous_public_path`).
- A deleted page is submitted, so the engine sees the 404/410.

**When it runs**

- Batched and in the background (`TaskLauncher` or a shutdown hook). It never
  blocks the admin save and never throws: failures are logged.
- Scheduled publishing submits too: `VisibilityHorizon` passing a transition
  should trigger it.
- Sort-only reorders and asset uploads fire no event today. A share-image
  change counts as a page save, which is enough.

**Never ping**

- from local hosts (`localhost`, `127.0.0.1`, `*.local`, `*.test`,
  `*.localhost`);
- while indexing is off;
- for pages that are not indexable.

**Console and log**

- `seo:indexnow [path…|--all]`.
- `writable/logs/indexnow.log`, with a size cap like the 404 log.

**Related**

- `Last-Modified` / 304 handling on page responses helps crawl efficiency.
  It belongs with `TODO/core-public-session-cache.md` (core), not here.

## Done when

- Tests use a faked HTTP client and cover:
  - batching;
  - the old URLs after a rename;
  - no pings from local hosts, while indexing is off, or for noindex,
    members-only and draft pages;
  - the key route returns only the real key;
  - a failure is logged and does not throw;
  - scheduled publishing triggers a ping.
- `docs/seo.md` gets an "IndexNow" section, and the skeleton config lists the
  option as a comment.
