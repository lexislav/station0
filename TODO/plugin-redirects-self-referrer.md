---
title: Redirects — a scanner's own address as referrer counts as "Linked from your site"
status: open
priority: medium
area: plugin
created: 2026-12-26
related: [plugin-redirects-404-bots.md, src/Plugin/Redirects/Log.php]
---

## Problem
Scanners often send the address they are trying as its own `Referer`
(`/shop` with `http://www.example.com/shop/`). `Log::isInternal()` compares
only the host (`www.` ignored), so `record404()` stores the referrer with
`internal = 1`. The 404 log then shows the path under *Linked from your site*
(`internalCount()`, filter `ref=@site`, the tag on the row and the CSV column):
a broken link on the site that does not exist.

## Why it matters
*Linked from your site* is the list an editor should act on first. Reported
from a live site (0.64.1, 2026-12-26): over 20 such paths in one day, none of
them linked on the site.

## Proposed fix
- In `record404()`: a referrer from this site whose path is the missing path
  itself is no referrer (store none). Compare normalized: scheme, `www.`,
  trailing slash, letter case, percent-encoding, query and fragment ignored.
  Compare with the path as logged (language prefix included). `Redirector`
  passes the path without its trailing slash, the referrer has it.
- Rows already stored: remove such referrers once, also from
  `station0_404.referrer`. Otherwise the false entries stay until the path
  leaves the log. Together with the bot split this belongs to its
  `user_version` step; alone, choose the smallest way that adds no work to a
  visitor's request.
- The site's root as referrer (`/swagger.json` from `/`) stays internal: it
  can be a real link on the home page.

## Done when
- Unit tests: self-referrer in each spelling is not internal and not counted;
  another page of the site still is; the root still is; a prefixed language
  path is recognized.
- Rows stored before the update no longer show up under `@site`.
- CHANGELOG entry. Patch release.
