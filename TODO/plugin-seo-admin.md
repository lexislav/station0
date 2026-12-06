---
title: SEO plugin phase 5 — tree badges, the site audit and the effective-config view
status: open
priority: low
area: plugin
created: 2026-12-03
related: [docs/seo.md, src/Plugin/Seo/Resolver.php, src/Plugin/PluginFields.php, admin/templates/pages/edit.twig, TODO/plugin-admin-layer.md, TODO/plugin-seo-indexnow.md]
---

## Problem

The `seo` plugin's page form shows previews, placeholders and length
meters since 0.15.10 (`Seo\Preview`, `/admin/seo/resolve`,
`docs/seo.md#admin`). Still missing:

- Nothing points out pages with missing or duplicate titles, images without
  alt text, or broken internal links.
- The page tree does not show which pages are hidden from search or have
  issues.
- There is no overview of the plugin's effective options.

## Why it matters / why deferred

This is phase 5 of the original plan (the former `TODO/plugin-seo.md`),
split into patch releases; the form previews shipped first.

## Proposed fix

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

- Form previews for a new, unsaved page (the endpoint needs a saved path)
  and from the unsaved body (re-rendering blocks on every keystroke) —
  decided against for 0.15.10; revisit if editors ask.
- Search Console data in the admin.
- A UTM share-link builder.
- AI drafting of descriptions or alt texts. That would be an opt-in button,
  never automatic.

## Done when

- Tests:
  - Each audit check has a fixture.
  - `seo:audit --json` output is stable.
  - Badge counts are correct (and share the audit's checks).
- Browser check in Czech and English.
- `docs/seo.md` "Admin" section covers badges, audit and the config view.
