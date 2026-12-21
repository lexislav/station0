---
title: SEO plugin — follow-ups deferred from the 0.15.0 MVP (inheritance, image conversion, sitemap extras)
status: open
priority: low
area: plugin
created: 2026-12-03
related: [docs/seo.md, src/Plugin/Seo/Resolver.php, src/Plugin/Seo/Head.php, src/Plugin/Seo/Sitemap.php, src/Service/ThumbService.php, TODO/code-after-response-plugins.md, TODO/plugin-seo-feed-bugs.md]
---

## Problem

The `seo` plugin MVP (0.15.0, `docs/seo.md`) left out several smaller items
that were in the plan (the former `TODO/plugin-seo.md`, sections 1, 2, 10 and
11). Each of them is independent and small.

## Why it matters / why deferred

None of them blocks a real site. They were cut to keep the MVP's scope
reviewable. Pick them up one at a time, as sites ask for them.

## Proposed fix

**Metadata**

- **Per-key inheritance.** Today only noindex / nofollow are inherited, via
  `Seo_subtree`. Add `Seo_inherit` on a parent: a list of keys its subtree
  inherits (`title_template`, `description`, `image`, `robots`), read up the
  `Page::$parent` chain like `Access:`, with `translate: false`.
  `Seo_subtree` stays as the robots shortcut.
- **Per-page title template.** `Seo_title_template` overrides the site
  pattern (today there is only `Seo_title_raw` and the site-wide
  `titleHome`).
- **`twitter:creator`** from a page's `Author:` or an author collection
  (`Resolver::author()` already resolves both for JSON-LD).

**Share images**

- WebP and AVIF sources are skipped today. Convert them to JPEG instead,
  which needs a `ThumbService` format option (`format: 'jpeg'`).
- A per-page crop switch (`Seo_image_crop`) next to the site-wide
  `imageCrop`.
- An image from template page fields via a template mapping (e.g.
  `fields.hero`). Today the order is: field, then first content image, then
  the site default.

**Twig and head**

- A `seo` Twig global with the resolved values (title, description, image,
  canonical, robots) for templates that want their own markup.
- Option `head: false` turns the automatic output off.
- Optional extras: `theme-color`, favicon / `apple-touch-icon` links
  (feed `<link rel="alternate">`: the `feed` plugin, 0.58).

**Sitemap**

- `image:image` entries for block and Markdown images.
- A sitemap index above 50,000 URLs or 10 MB. Option `sitemap.perLanguage`
  → `/sitemap-{code}.xml`.
- `Last-Modified` / `ETag` and a 304 on conditional requests for
  `sitemap.xml` (pages have them in core since 0.15.5, `PageCache`).
- A hook so other plugins and site code can add URLs (collection-driven
  pages, action pages), with their language.
- `seo:sitemap --write` for a static `public/sitemap.xml`.

**Robots and variant URLs**

- An option to disallow `/thumb/`, and site action paths.
- `x-default` → `/` for the home page when `languageDetect` is on. Today it
  points to the default-language URL.
- Pages rendered under another URL (site actions with `render()`, plugin
  public routes) are `noindex` without a canonical today. Give them a
  canonical to their page when they have one.
- An option to make paginated pages `noindex, follow`.

**Structured data** (left out of phase 3)

- **Validation on a real deployed page**: Google Rich Results Test passes
  and the Schema Markup Validator shows no errors (not possible from tests).
- **`HowTo`** from a block type. Left out: Google dropped HowTo rich results
  in 2023; a site can add it through `seo_schema` or `Seo_jsonld`.
- **Save-time validation of `Seo_jsonld`.** Today invalid JSON is ignored
  on render and flagged with a badge in the page tree. A 422 on save needs
  a validator hook for plugin page fields in core (`PluginFields::apply()`).
- **Author as a collection reference in `Author:`** (front matter, no
  template field) — today `Author:` is always a name.
- **`Organization` from a collection item** (several brands / branches,
  e.g. one `LocalBusiness` per branch page).
- A `seo_schema()` Twig function for templates that do not extend a layout
  (the `seo_schema` variable needs to be set before `head_tags()` runs).

**llms.txt and Markdown** (left out of phase 4)

- `noai` / `noimageai` meta as a best-effort extra of `ai.training: false`
  (not a standard — only if sites ask).

**IndexNow** (left out of 0.15.6)

- Scheduled publishing of a section (`PublishAt` on a parent with
  `Cascade`) submits the section page and its parent, not the subpages that
  go live with it.
- No debounce across requests: every save of a page pings again. A short
  "recently sent" memory (e.g. 10 minutes per URL) if engines complain.
- No retry: a failed POST is only logged. A small retry queue (file) that
  the next request or `seo:indexnow --retry` sends.
- Outside PHP-FPM the POST runs in a shutdown function, so the connection of
  the admin request stays open up to `timeout` seconds. First step: defer
  through `Support\AfterResponse` (flushes the response on non-FPM too) —
  `TODO/code-after-response-plugins.md`. Spawning a `console` worker like
  `TaskLauncher` would avoid holding the process at all.
- A rename or move judges the old URLs by the page's indexability now (and
  the old path's access rules), not by a snapshot like delete does.

**Docs**

- Say whether a `baseUrl` with a subpath is supported. Test it, or document
  that it is not.

## Done when

Each item that is done has a test in `tests/Plugin/Seo/` and a line in
`docs/seo.md` and `CHANGELOG.md`. Delete this file when the list is empty,
or move the leftovers to other files.
