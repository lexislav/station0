---
title: SEO plugin phase 5 — admin previews, counters, badges and the site audit
status: open
priority: low
area: plugin
created: 2026-12-03
related: [docs/seo.md, src/Plugin/Seo/Resolver.php, src/Plugin/PluginFields.php, admin/templates/pages/edit.twig, TODO/plugin-admin-layer.md, TODO/plugin-seo-indexnow.md]
---

## Problem

The `seo` plugin (0.15.0) gives editors plain fields ("Search & sharing")
with no feedback:

- They don't see what the title, description or share card will look like.
- An empty field gives no hint of the value the resolver falls back to.
- Nothing points out pages with missing or duplicate titles, images without
  alt text, or broken internal links.

## Why it matters / why deferred

This is phase 5 of the original plan (the former `TODO/plugin-seo.md`).
The output had to be right first, and this phase shows it to editors.

## Proposed fix

**A resolver endpoint**

- An admin route `GET /admin/seo/resolve?path=…&lang=…` (plus the unsaved
  form values) returns the resolved title, description, share title,
  description and image, canonical and robots.
- It is built from `Resolver` itself, so the JS never re-implements the
  rules.

**The page form**

- Every empty SEO field gets a placeholder with the value that will be used,
  not only an "auto" badge.
- Length counters: title ~60 characters, description ~155. They are
  guidance shown as pixel width, not hard limits.
- A live **SERP preview** and **social card preview**, including the share
  image as a 1200×630 crop.

**Tree and list badges**

- An issue count (`⚠ 3`) in tree rows and stream records via
  `contentBadge`.
- A `noindex` marker on pages hidden from search.

**Site audit**

- Lives at `/admin/seo` (role editor) and in the console as
  `seo:audit [--json]`. Each issue links to the page edit form.
- Content checks:
  - missing or duplicate titles and descriptions;
  - titles or descriptions that are too long or too short;
  - a missing H1, or more than one;
  - images without alt text, in blocks and in Markdown;
  - large unthumbed images.
- Links and structure:
  - internal links to 404s or to redirected URLs (with the redirects plugin);
  - orphan pages (live, but not linked from the nav or any page);
  - noindex pages in the nav.
- Configuration:
  - `canonicalBase` missing, `localhost`, or different from `baseUrl` while
    indexing is on;
  - a verification tag that does not parse;
  - a static `public/robots.txt` that hides the generated one;
  - sitemap size.
- Multilingual:
  - translations without a description where the default has one;
  - `languageFallback: content` with untranslated pages;
  - translated slugs that collide with a language code;
  - with `languageDetect`, a fetched `/` whose `Vary: Accept-Language` is
    missing.
- JSON-LD missing required properties (`Seo\Schema::graph()`; the
  required sets are in `tests/Plugin/Seo/SeoSchemaAppTest::assertRequired()`),
  and an invalid `Seo_jsonld` (`Resolver::jsonLdError()`).

**A settings view**

- A read-only view of the effective config. Config itself stays in
  `site/config.php`.
- The AI toggles (`ai.training`, `ai.search`) are already editable at
  `/admin/seo/settings` (`Registrar::settings()`, 0.15.9); the read-only view
  can link there.

**Out of scope, kept on the list**

- Search Console data in the admin.
- A UTM share-link builder.
- AI drafting of descriptions or alt texts. That would be an opt-in button,
  never automatic.

## Done when

- Tests:
  - The resolve endpoint matches `Head` output (same values) and respects
    roles.
  - Each audit check has a fixture.
  - `seo:audit --json` output is stable.
  - Badge counts are correct.
- Browser check of the previews and placeholders in Czech and English.
- `docs/seo.md` gets an "Admin" section.
