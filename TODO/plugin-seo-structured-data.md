---
title: SEO plugin phase 3 — structured data (JSON-LD @graph, breadcrumbs, template → type mapping)
status: open
priority: medium
area: plugin
created: 2026-12-03
related: [docs/seo.md, src/Plugin/Seo/Resolver.php, src/Plugin/Seo/Head.php, TODO/plugin-seo-ai.md, TODO/plugin-seo-admin.md]
---

## Problem

The `seo` plugin (0.15.0, `docs/seo.md`) writes meta, Open Graph and
hreflang tags, but no structured data. Sites have to hand-write JSON-LD in
their templates, or go without it. Search engines and AI answer engines use
it for entities (who publishes the site), breadcrumbs, article dates and
authors, products and events.

## Why it matters / why deferred

Phase 3 of the original plan (the former `TODO/plugin-seo.md`). Phase 2 (head, sitemap,
robots) came first because every site needs it. Structured data needs a
mapping from templates to schema.org types, which is a design question of
its own.

## Proposed fix

Everything comes from `Seo\Resolver`, and only for `indexable()` pages. The
graph is added to the `head()` contribution in `Head::render()`.

- **One graph.** One `<script type="application/ld+json">` with an
  `@graph` of objects with stable `@id`s: `{canonicalBase}/#website`,
  `#organization`, `{canonical}#webpage`. That way the entities link together.
  Encode with `JSON_HEX_TAG | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE`.
  Before encoding, recursively drop null and empty properties.
- **Site-wide, from options:**
  - `WebSite`: name, url, `inLanguage`, which lists all site languages on a
    multilingual site. Optional `SearchAction` when the site has search.
  - `Organization` **or** `Person`: name, logo, contact, and `sameAs` from a
    `social` option. The same list also feeds `rel="me"` links in the head.
  - Optionally a `LocalBusiness` subtype with address, geo, openingHours and
    telephone.
  - Name and description may be per-language maps, like the other options.
- **Per page:**
  - `WebPage`, or `AboutPage` / `ContactPage` / `CollectionPage` for
    streams, with `inLanguage` = the current language and
    `primaryImageOfPage` = the share image.
  - `description` only when it was written for the page (field or
    `Summary`), never the auto excerpt or the site default.
  - **`BreadcrumbList`** from the `Page::$parent` chain. Skip ancestors that
    are not indexable, and use the resolved SEO title without the site
    pattern. Not on the home page and not on 404/410.
- **Template → type mapping** in options, with field mapping:

  ```php
  'schema' => [
      'article' => ['type' => 'BlogPosting', 'image' => 'hero', 'author' => 'author'],
      'product' => ['type' => 'Product', 'map' => ['offers.price' => 'price', 'offers.priceCurrency' => 'EUR']],
      'event'   => ['type' => 'Event', 'map' => ['startDate' => 'date', 'location.name' => 'venue']],
  ],
  ```

  - Article-like types get `headline`, `datePublished` (`PublishedAt`),
    `dateModified` (`Updated` or the file mtime, never "now") and `image`.
  - `author` comes from `Author:` as a `Person`, or from a collection item
    via `options_from: collection:authors`.
  - `publisher` points to `#organization`.
- **`FAQPage` / `HowTo`** from optional block types (a `faq` block in the
  skeleton). Google shows FAQ rich results less often since 2023, but AI
  answer engines still use the question/answer structure.
- **Multilingual:**
  - `@id`s use each language's own canonical, so every translation is its
    own `WebPage`.
  - Optionally, behind an option, link translations with
    `workTranslation` / `translationOfWork` to the default-language page.
- **Escape hatches:**
  - `Seo_jsonld`: a raw JSON field in the admin-only "advanced" section,
    merged into the graph.
  - A Twig hook (`seo_schema(page)` or a `Registrar` callback) so site
    templates and other plugins can extend the graph.

## Done when

- Tests in `tests/Plugin/Seo/`:
  - every emitted type has its required properties;
  - output is valid JSON and contains no `</script>`;
  - there is no graph on noindex, preview or error pages;
  - breadcrumbs skip hidden ancestors;
  - multilingual `@id` / `inLanguage` are correct;
  - an author from a collection is resolved;
  - `Seo_jsonld` is merged.
- `docs/seo.md` gets a "Structured data" section, and the skeleton config
  lists the `organization` / `social` / `schema` options as comments.
- Validated on a real deployed page: Google Rich Results Test passes, and the
  Schema Markup Validator shows no errors.
