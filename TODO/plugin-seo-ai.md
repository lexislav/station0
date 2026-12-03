---
title: SEO plugin phase 4 — llms.txt, llms-full.txt and Markdown versions of pages
status: open
priority: medium
area: plugin
created: 2026-12-03
related: [docs/seo.md, src/Plugin/Seo/Resolver.php, src/Plugin/Seo/Sitemap.php, src/Service/PageRenderer.php, TODO/plugin-seo-structured-data.md]
---

## Problem

AI answer engines (ChatGPT search, Perplexity, Claude, Google AI Overviews)
read pages better as clean text than as themed HTML. A small but growing
convention gives them that: `/llms.txt` (llmstxt.org) and a Markdown version
of each page. The `seo` plugin (0.15.0) already covers the AI *crawler
policy* (robots.txt, Content-Signal, TDM), but not this content side.

## Why it matters / why deferred

This is phase 4 of the original plan (the former `TODO/plugin-seo.md`).
The conventions are still changing, so they come after the stable basics
(head, sitemap, robots).

## Proposed fix

**Inclusion and caching**

- Inclusion rules are exactly the sitemap's: `Resolver::indexable()`, the
  same exclusions, and no gated content anywhere.
- Files are cached in `FileCache` like the sitemap, and flushed on page and
  collection-item saves, uploads, config changes and by `VisibilityHorizon`.
- One failing page (an exception in a block template or a `markdown.twig`)
  is logged and skipped. It never breaks the file.

**`/llms.txt`**

- Structure: an H1 with the site name, a `>` summary (option `llms.summary`,
  else the root page's `Summary`), then sections of
  `- [Title](url): description` built from the nav tree.
- Option `llms.sections` chooses and orders the subtrees.
- `llms.newestFirst: [/blog]` lists those sections by `PublishedAt`, newest
  first.
- An editable "about us for AI" intro (option `llms.intro` in Markdown, or a
  page field on the root page) states plain facts: what, for whom, location,
  contact. Its headings are demoted below H2.
- A line gets a description only when one was written for that page
  (`Seo_description` or `Summary`). Never the site default repeated on every
  line, and never the auto excerpt.

**`/llms-full.txt`**

- The full Markdown of every included page, with a size cap and cache.
- Options `llms.fullExclude` (templates) and `llms.fullLimit` (pages or
  bytes).

**Markdown version of each page**

- Served at `/{path}.md`, and/or by content negotiation on
  `Accept: text/markdown`. Same access and visibility rules as the HTML
  (404/410, members gate).
- The header carries the title, summary, dates and canonical. Text blocks are
  output as stored Markdown.
- Other blocks go through an optional `markdown.twig` beside the block's
  `template.twig`, else stripped HTML → text.
- All links are absolute on `canonicalBase`. Folder paths, `/media/…` and
  page-relative asset names go through `url()` / `MediaService::resolveRef()`.
- Duplicate lines and runs of blank lines are collapsed.
- Advertised with `<link rel="alternate" type="text/markdown" href="…">` in
  the head.

**Multilingual**

- `/llms.txt` lists the default language. Other languages follow under their
  own H2, with H3 sections.
- With `llms.perLanguage`, each language gets its own `/en/llms.txt` and
  `/en/llms-full.txt` instead.
- `.md` versions exist per language (`/en/about.md`) under the same
  translated rules, and the alternate link points to the current language's
  version.

**Routes and reserved paths**

- `/llms.txt`, `/llms-full.txt` and the `.md` suffix are claimed with
  `reservePaths()`.
- Check that the `.md` route does not shadow real `/media` files.

**Not doing**

- No `noai` / `noimageai` meta by default: they are not a standard. At most,
  they are a best-effort extra of `ai.training: false`.
- No tracking of AI referrals, and no LLM-generated descriptions.

## Done when

- Tests:
  - `llms.txt` structure and inclusion: drafts, members-only and noindex
    pages are left out.
  - A page that throws while rendering is skipped.
  - `.md` routes respect access and visibility, with absolute links and
    per-language variants.
  - `Accept: text/markdown` negotiation works, if it is built.
  - The cache is flushed on save.
- `docs/seo.md` gets an "llms.txt and Markdown" section. The skeleton guide
  page `/guide/seo` mentions the new files.
