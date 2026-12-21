---
title: SEO / Feed — sitemap misses translations live under a non-live default; derived caches ignore render signatures
status: open
priority: low
area: plugin-seo
created: 2026-12-21
related: [src/Plugin/Seo/Sitemap.php, src/Plugin/Feed/Feeds.php, src/Plugin/Seo/Markdown.php, src/Plugin/Seo/Llms.php, src/Service/PageRenderer.php, TODO/plugin-seo-followups.md]
---

## Problem
**1. Sitemap leaves out live translations of a non-live default page.**
`Sitemap::entries()` (`src/Plugin/Seo/Sitemap.php:44`) iterates
`$this->pages->in('')->all(false)` — pages live in the **default**
language. Status and dates are per translation, so `/o-nas` as a draft with
`page.en.txt` published makes `/en/about-us` live and indexable (head tags,
hreflang, IndexNow, `/llms.txt` — `Llms::sections()` iterates per language),
but it never appears in `sitemap.xml`. `seo:indexnow --all` takes its URLs
from `entries()` and misses it too. `docs/seo.md` promises every indexable
page in every language.

**2. Feed XML, `.md` and `llms-full` caches miss the render signatures.**
`PageRenderer::render()` keys its HTML with `BlockRegistry::signature()` and
the typography / text-block signature, so a block-schema edit (format,
tools, typography) needs no `cache:clear`. The derived caches don't:
`Feeds::document()` (`src/Plugin/Feed/Feeds.php:263-292`, signature ⇒ cache
key `feed:<hash>` **and ETag**), `Markdown.php:166` (`seo:md:` key),
`Llms.php:252` (`seo:llms-full:`). They keep the text rendered before the
edit until something flushes `FileCache`; feed readers get 304 for the
stale ETag.

## Why it matters / why deferred
Minor: 1 affects sites that publish a translation before the default; 2
self-heals on the next admin save. Found in the plugin review of
2026-12-21 (D1-2, D1-6).

## Proposed fix
1. Iterate `in('')->all(true)` (structure) and let `included()`
   (`discoverable()`) decide per language; alternates only among included
   entries (already so).
2. Expose one `PageRenderer::signature()` (blocks + typography + text-block
   options) and add it to the feed signature and the three cache keys.

## Done when
- `SeoAppTest`: a page with a draft default and a published translation is
  in `sitemap.xml` (and in `seo:indexnow --all --dry-run`), without an
  hreflang pair to the draft.
- A test changes a block schema's `format` and gets a new feed ETag / new
  `.md` output without `cache:clear`.
- CHANGELOG entry.
