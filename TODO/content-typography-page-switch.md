---
title: Turn typography off for a whole page (front matter)
status: open
priority: low
area: content
created: 2026-12-19
related: [docs/typography.md, src/Service/PageRenderer.php]
---

## Problem
Since 0.55 typography can be switched off per field (`typography: false`),
for the text blocks of a template (`textBlock: {typography: false}`) and
per `|markdown` call. There is no switch for one page, e.g. a price list
page in an otherwise typeset site.

## Why it matters / why deferred
Not trivial: a page-wide `Typography: false` would have to reach the page
body render (cache key), page fields (`PageFields::resolved()`), every
`|markdown` / `|typo` call of the page's templates (Twig context of the
current page) and the reserved field names / `SHARED_KEYS` question for
translations. Nobody has asked for it; the template-level switch covers a
page type.

## Proposed fix
- Reserved front-matter key `Typography: false` (shared or per language —
  decide), read in `PageRenderer::render()` (key part like `:x…n`) and set
  as a "current page" flag that `markdown()` / `typo()` honour while the
  page renders (page controller sets it before rendering the template).

## Done when
- A page with `Typography: false` renders body, fields and filters
  untypeset; other pages unchanged; cache keys differ; docs updated.
