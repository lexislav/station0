# SEO plugin (`seo`)

Bundled plugin for search engines, social cards and AI crawlers. It is off
unless listed in `site/config.php`:

```php
'plugins' => [
    'seo' => [
        'canonicalBase' => 'https://example.com',   // production origin, also on staging
        'locale'        => 'cs_CZ',                 // og:locale of a single-language site
        'twitter'       => '@studio',
        'ai'            => ['training' => false],   // keep AI search, refuse model training
    ],
],
```

The site layout needs `{{ head_tags() }}` in `<head>` (station0 ≥ 0.14). If
the layout prints its own `<title>`, wrap it so the plugin's title wins:

```twig
<head>
    <meta charset="utf-8">
    {% if not ((seo.title ?? false) and page is defined and page and (status ?? 200) == 200) %}
        <title>{% block title %}{{ app.name }}{% endblock %}</title>
    {% endif %}
    {{ head_tags() }}
</head>
```

`seo` is a Twig global that exists only while the plugin is on, so the layout
works with and without it. The plugin writes the title only for a page
rendered with status 200; error pages (404 / 410), the member sign-in page
and pages an action renders keep the template's title — the condition above
matches that rule.

One `Resolver` decides everything (indexable?, title, description, image,
canonical, robots, alternates). The head tags, `sitemap.xml`,
`robots.txt`, `llms.txt` and the Markdown versions all use it, so they
never disagree.

## What it outputs

On a page (`head_tags()`):

- `<title>` from the pattern `title` (`{title} · {site}`; `titleHome` for the
  home page). `{title}` is the page's **Meta title**, else its Title. A page
  can turn the pattern off ("Title without the site name").
- `<meta name="description">`: the page's description field, else its
  `Summary` field, else the start of the rendered text, else the site
  default (`description`). Plain text, about 160 characters.
- `<meta name="robots">`: `index`/`noindex`, `follow`/`nofollow`, plus
  `noarchive`, `nosnippet`, `noimageindex` when set, and
  `max-image-preview:large` on indexable pages.
- `<link rel="canonical">`: always absolute on `canonicalBase`. Core
  already 301s other forms of a page's path (case, trailing slash, `//`,
  folder slug) to it, see [routing.md](routing.md).
- `hreflang` alternates (+ `x-default`) on multilingual sites.
- Open Graph: `og:type` (`article` for `articleTemplates`, with
  `article:published_time` / `modified_time`), `og:site_name`, `og:title`,
  `og:description`, `og:url`, `og:locale` (+ `og:locale:alternate`),
  `og:image` with type, width, height and alt.
- Twitter / X: `twitter:card` (`summary_large_image` with an image), `site`,
  `title`, `description`, `image`, `image:alt`.
- On the home page: search console verification tags.
- With `ai.training: false`: `<meta name="tdm-reservation" content="1">`.
- `<link rel="me">` for each `social` profile URL.
- On indexable pages: one JSON-LD `@graph` (see "Structured data") and
  `<link rel="alternate" type="text/markdown">` to the page's Markdown
  version (see "llms.txt and Markdown").

Error pages get `<meta name="robots" content="noindex">` only.

## Page fields

Section **Search & sharing** in the page form (role editor — contributors,
station0 ≥ 0.52, don't see it and their saves keep the stored values),
stored as `Seo_*` front matter:

| Field | Key | Notes |
|---|---|---|
| Meta description | `Seo_description` | |
| Share title / description | `Seo_og_title`, `Seo_og_description` | fall back to Meta title / description |
| Share image + alt | `Seo_image`, `Seo_image_alt` | page-local file; alt falls back to the title |
| Title without site name | `Seo_title_raw` | |
| noindex / nofollow | `Seo_noindex`, `Seo_nofollow` | |
| Apply to subpages | `Seo_subtree` | the page's noindex / nofollow also cover its subtree; shared by all languages |

Section **Search – advanced** (role admin): `Seo_canonical` (a path or an
absolute URL, for duplicate content; shared by all languages),
`Seo_noarchive`, `Seo_nosnippet`, `Seo_noimageindex`, `Seo_jsonld` (extra
JSON-LD, see "Structured data").

Everything except `Seo_subtree` and `Seo_canonical` is translated per
language. The existing **Meta title** field (`Metatitle:`) stays the page's
search title.

## Admin

### Previews in the page form (station0 ≥ 0.15.10)

The edit form of a saved page shows a panel **Search & sharing preview**
right under the "Search & sharing" fields (role editor):

- a search result: site name, URL, `<title>` and meta description;
- a share card: the share image cropped to 1200×630, host, share title and
  description;
- a warning when the page is hidden from search (noindex, not live, members
  only, untranslated);
- a placeholder in every empty field with the value that will be used
  instead ("Auto: …") — description, share title, description, image and
  alt, canonical URL;
- length meters under **Meta title** (the whole `<title>`, site name
  included) and **Meta description**: characters and the width in pixels
  against what Google shows (about 580 px for a title, 920 px for a
  description). They are guidance, not limits; an automatic description is
  measured but not flagged, and a typed one longer than `descriptionLength`
  says that it will be shortened.

The previews update as you type, with the unsaved title, Meta title, page
fields and SEO fields. A description or image taken from the page text
comes from the **saved** body, so a changed body shows after the save. New
pages get the panel after their first save.

Everything is decided by the same code that prints the head tags: the panel
asks `GET|POST {adminPath}/seo/resolve?path=/about&lang=en` (role editor;
POST `title`, `metatitle`, `fields` = the form's JSON) and only displays
the answer:

```json
{
  "url": "https://example.com/about", "siteName": "Studio",
  "title": "About us · Studio", "description": "…",
  "shareTitle": "…", "shareDescription": "…",
  "image": {"url": "https://example.com/thumb/1200x630-c/…", "src": "/thumb/…", "source": "/media/about/hero.png", "width": 1200, "height": 630, "type": "image/png", "alt": "…"},
  "robots": "index, follow, max-image-preview:large", "indexable": true,
  "descriptionCut": false,
  "placeholders": {"seo_description": "…", "seo_og_title": "…", "seo_og_description": "…", "seo_image": "/media/…", "seo_image_alt": "…", "seo_canonical": "…"},
  "limits": {"titlePx": 580, "descriptionPx": 920, "descriptionLength": 160}
}
```

Fields of a section the user does not see (an editor and "Search –
advanced") are not taken from the request. Unknown page ⇒ 404
`{"error": "not_found"}`.

### Settings

Admins switch the AI crawler policy at `/admin/seo/settings` (see
[robots.txt and AI crawlers](#robotstxt-and-ai-crawlers)).

## Indexable pages

A page is indexable when all of these hold:

- indexing is on (`indexing`, env `STATION0_NOINDEX`),
- the page is live (published, in its time window, no hidden parent),
- it is translated (in `languageFallback: content` mode an untranslated page
  is noindex, with its canonical pointing at the default language),
- an anonymous visitor may see it (members-only pages never are),
- its template is not in `noindexTemplates`,
- it is not `Listing: unlisted` while `unlistedIndex` is false (unlisted
  pages are indexable by default: they are only left out of menus),
- neither it nor an ancestor with "Apply to subpages" says noindex.

Previews of non-live pages are `noindex, nofollow` and have no canonical.

**Variant URLs.** A query string other than pagination (`utm_*`, `gclid`,
sort and filter parameters — anything not in `paginationParams`, default
`['page']`) makes the request a variant: `noindex, follow`, canonical to the
page URL, no alternates. `?page=2` keeps a self-referencing canonical
(`/blog?page=2`) and stays indexable.

## Structured data (JSON-LD)

Every indexable page gets one `<script type="application/ld+json">` with a
schema.org `@graph`. Its nodes link to each other through stable `@id`s on
`canonicalBase`:

| Node | `@id` | |
|---|---|---|
| `WebSite` | `{base}/#website` | name, url, description (site default), `inLanguage` (all site languages), `publisher`, optional `SearchAction` |
| `Organization` / `Person` | `{base}/#organization` / `{base}/#person` | the publisher, from the `organization` option |
| `WebPage` (or a subtype) | `{canonical}#webpage` | name (the page's search title), url, `inLanguage`, `isPartOf`, `primaryImageOfPage` (the share image), `breadcrumb` |
| `BreadcrumbList` | `{canonical}#breadcrumb` | |
| main entity (`Article`, `Product`, `Event` …) | `{canonical}#main` | from the `schema` option |

The graph is left out on noindex pages, previews, error pages, variant URLs
(`?utm_…`), pages whose canonical points elsewhere, and with
`'jsonld' => false`. Values are encoded with `JSON_HEX_TAG`, so text can
never close the `<script>`; empty properties are dropped.

**Description.** The `WebPage` (and main entity) gets a `description` only
when one was written for the page — the description field or `Summary` —
never the start of the text or the site default.

**Breadcrumbs** follow the page tree: the home page, every ancestor, the
page itself, each under its own search title (Meta title, else Title —
without the site name pattern). Ancestors that are not indexable are
skipped. No breadcrumbs on the home page.

### Publisher, social profiles, search

```php
'organization' => [
    'type'      => 'Organization',          // or Person, LocalBusiness, Restaurant, Dentist …
    'name'      => ['cs' => 'Studio', 'en' => 'Studio Ltd'],   // default: siteName
    'legalName' => 'Studio s.r.o.',
    'logo'      => '/assets/logo.png',      // /media/…, a site path or a URL
    'email'     => 'hello@example.com',
    'telephone' => '+420 123 456 789',
    'address'   => ['streetAddress' => 'Dlouhá 1', 'addressLocality' => 'Praha',
                    'postalCode' => '110 00', 'addressCountry' => 'CZ'],
    // LocalBusiness types: also
    'geo'          => ['latitude' => 50.09, 'longitude' => 14.42],
    'openingHours' => ['Mo-Fr 09:00-17:00'],
    'priceRange'   => '$$',
    'image'        => '/assets/front.jpg',
],
'social'    => ['https://www.linkedin.com/company/studio', 'https://mastodon.social/@studio'],
'searchUrl' => '/search?q={query}',
```

- Without the option the publisher is an `Organization` named `siteName`;
  `'organization' => false` leaves it out.
- `name`, `alternateName`, `legalName`, `description`, `slogan`,
  `jobTitle` may be per-language maps. Any other key (`vatID`,
  `foundingDate`, `contactPoint` …) is copied as written — use schema.org
  property names.
- A `Person` gets `image` instead of `logo` and the `@id` `/#person`.
- `social` profile URLs become the publisher's `sameAs` and
  `<link rel="me">` tags in the head (profile verification on Mastodon and
  others). Only `http(s)` URLs are kept.
- `searchUrl` adds a `SearchAction` to the `WebSite`; `{query}` marks the
  search term.

### Templates → schema.org types

```php
'schema' => [
    'article' => ['type' => 'BlogPosting', 'image' => 'hero', 'author' => 'writer'],
    'product' => ['type' => 'Product', 'map' => ['offers.price' => 'price', 'offers.priceCurrency' => 'EUR']],
    'event'   => ['type' => 'Event', 'map' => ['startDate' => 'date', 'location.name' => 'venue']],
    'contact' => 'ContactPage',
],
```

- **Page types** (`WebPage`, `AboutPage`, `ContactPage`, `CollectionPage`,
  `FAQPage`, `ProfilePage`, `ItemPage`, …) replace the `@type` of the page
  node. Anything else becomes the page's main entity (`#main`) with `name`,
  `url`, `description`, `image` and `mainEntityOfPage`.
- Without an entry, templates in `articleTemplates` are `Article`, streams
  (pages with `AllowedChildTemplates`) are `CollectionPage`, the rest
  `WebPage`.
- **Article types** (`Article`, `BlogPosting`, `NewsArticle`, `TechArticle`
  …) also get `headline`, `datePublished` (`PublishedAt`, else `PublishAt`),
  `dateModified` (`Updated`, else the content file's modification time —
  never "now"), `author` and `publisher` (→ the publisher node).
- **`image`**: a template page field (`hero`) with the entity's image; else
  the page's share image.
- **`author`**: a template page field. A select with
  `options_from: collection:authors` (or `collections…`) points to a
  collection item, which becomes a `Person` with `@id`
  `{base}/#person-{collection}-{slug}`: its title as `name`, and the item
  fields `url`, `same_as` (a list or space-separated URLs), `job_title`,
  `description`, `image`. Any other value is a name. Without the key (or
  when the field is empty) the page's `Author:` is used; `false` = no author.
- **`map`**: dotted schema.org property ⇒ source. A source is a template
  page field or front-matter key of the page (its value), `@title`,
  `@summary`, `@published`, `@modified`, `@url`, or otherwise a literal
  (`'EUR'`). Nested objects get a type where it is obvious (`offers` →
  `Offer`, `location` → `Place`, `address` → `PostalAddress`, `geo`,
  `brand`, `organizer`, `aggregateRating` …; set `offers.@type` to override).
  Dates with a time (`2026-12-24 19:00`) in `…Date` / `…Time` properties
  become ISO 8601 in the site timezone; `/media/…` values become absolute.

### FAQ blocks

Questions from `faq` blocks make the page a `FAQPage` (alongside its own
type, e.g. `["ContactPage", "FAQPage"]`) with `Question` / `Answer` nodes.
Expected block shape (field names configurable):

```yaml
- type: faq
  items:
    - question: Do you ship abroad?
      answer: Yes, to the whole EU.
```

```php
'faq' => ['block' => 'faq', 'items' => 'items', 'question' => 'question', 'answer' => 'answer'],   // false = off
```

Answers are plain text (Markdown removed). `faq` blocks inside a Layout
block's columns count too (station0 ≥ 0.60). The block type itself
(`site/templates/blocks/faq/`) belongs to the site.

### Languages

Every translation is its own `WebPage` under its own canonical
(`https://example.com/en/about-us#webpage`) with its `inLanguage`; the
`WebSite` lists all languages; per-language `organization` names are
picked for the page's language. With `'workTranslation' => true` the
default-language page lists its translations (`workTranslation`) and each
translation points back (`translationOfWork`).

### Extending the graph

Three ways, applied in this order; nodes with an `@id` already in the graph
are merged into it (their properties win), others are appended:

1. **Other plugins**: the plugin class implements
   `Station0\Plugin\Seo\SchemaExtension` —
   `extendSchema(array $graph, Page $page, Resolver $seo, array $context): array`
   returns the whole graph (add, change or remove nodes).
2. **Templates**: a `seo_schema` variable (one node or a list), set at the
   top of a template that extends the layout:

   ```twig
   {% extends 'layout.twig' %}
   {% set seo_schema = {'@type': 'Recipe', '@id': '#recipe', 'name': page.title,
                        'recipeIngredient': fields.ingredients|column('name')} %}
   ```

3. **The page**: the field **Extra structured data** (`Seo_jsonld`, section
   "Search – advanced", admins only) takes raw JSON-LD — an object, a list
   or `{"@graph": […]}`; `@context` is dropped. Invalid JSON, or a node
   without `@type` / `@id`, is ignored and flagged with a `JSON-LD ✕` badge
   in the admin page tree.

In 2. and 3., `@id`s may be relative: `#webpage` means this page's node
(`{canonical}#webpage`), `/#organization` the site's.

Check the result with Google's Rich Results Test and the Schema Markup
Validator (validator.schema.org).

## sitemap.xml

`/sitemap.xml` lists every indexable page in every language, except
templates in `sitemapExclude` and pages whose canonical points elsewhere. A
translation published before its default page is listed too (`Status:` is per
language), without a link to the default page.
On multilingual sites each `<url>` carries `xhtml:link` alternates and
`x-default`. `lastmod` is the page's `Updated:` (per translation), else the
content file's modification time — never "now". No `priority` /
`changefreq` (Google ignores them). The file is cached with the page cache
and rebuilt after any save, `cache:clear` or scheduled visibility change.
`/sitemap` redirects to it.

Pages themselves answer crawlers' conditional requests: core sends
`Last-Modified` and a `304` for anonymous page views (0.15.5, see
[routing.md](routing.md#http-caching-0155)). The plugin's own routes keep their
`Cache-Control: public, max-age=3600`.

## llms.txt and Markdown

For AI answer engines and agents, which read clean text better than themed
HTML. All on by default; the pages are exactly the sitemap's — indexable
(live, public, not noindex, translated), their own canonical, not a
`sitemapExclude` template. Drafts, pages in review, members-only and
noindex pages never appear in the files.

**`/llms.txt`** ([llmstxt.org](https://llmstxt.org)):

```
# Studio

> Chairs and tables from Brno.

## Pages

- [Home](https://example.com/index.md): Chairs and tables from Brno.
- [About](https://example.com/about.md): Who we are.

## Blog

- [Blog](https://example.com/blog.md)
- [First post](https://example.com/blog/first-post.md): What we learned.
```

- The H1 is `siteName`; the summary is `llms.summary`, else the home
  page's description (`Seo_description` or `Summary`), else the site
  `description`.
- Sections follow the page tree: first the home page and the top-level
  pages without sub-pages ("Pages" — "Stránky" on a Czech site), then one
  section per top-level page with sub-pages, headed by its title. Pages in
  tree order.
- A line gets `: description` only when one was written for that page
  (`Seo_description` or `Summary`) — never the site default or a text
  excerpt.
- Links point to the Markdown versions (`links: 'html'` for the pages).

**`/llms-full.txt`**: the H1 and summary, then the Markdown version of every
page of llms.txt in the same order (page titles as H2, `* * *` between
pages), without `fullExclude` templates, up to `fullLimit` (a page count
or a size such as `'2MB'`; default 5 MB; `0` = none).

**Markdown version of a page**: `/{path}.md` (`/about.md`, `/blog/post.md`;
the home page is `/index.md`), and the page URL itself for a request that
prefers it (`Accept: text/markdown`, answered with `Vary: Accept`):

```
# About

> Who we are.

- URL: https://example.com/about
- Published: 2026-01-05
- Updated: 2026-11-30

## Our story
…
```

- Text blocks as stored Markdown; headings below the title are shifted so
  the title stays the only H1.
- A Layout block (`columns`, station0 ≥ 0.60) is written as its blocks one
  after another, column by column; a nested type the template doesn't allow
  in columns is left out, as on the page.
- Other blocks: an optional `markdown.twig` beside the block's
  `template.twig` (same variables: `block`, `page_path`, plus `page`; the
  output is entity-decoded, so autoescaping does not matter), else the
  rendered block HTML converted to Markdown (headings, lists, links,
  images, emphasis, tables; scripts, forms, `nav` and SVG dropped).

  ```twig
  {# site/templates/blocks/quote/markdown.twig #}
  > {{ block.text }}
  >
  > — {{ block.author }}
  ```

- Page fields: an optional `<template>.markdown.twig` beside the page
  template (`product.markdown.twig` next to `product.twig`) lays out the
  body below the header, with `page`, `fields` (typed, images as `/media`
  URLs) and `content` (the body as Markdown). Without it, a fields-only
  page has just the header.

  ```twig
  {# site/templates/product.markdown.twig #}
  Price: {{ fields.price }} CZK

  ![{{ page.title }}]({{ fields.photo }})

  {{ content }}
  ```

- Every link is absolute on `canonicalBase`: site paths in the page's
  language (prefix, translated slugs), `/media/…`, page-local file names
  (`price-list.pdf`, `team.jpg`). Code blocks are left as written.
- Runs of blank lines and a line repeating the one before are collapsed.
- Same rules as the HTML page: 404 for a missing, draft or in-review (`pending`) page, 410 for an
  archived / expired one (no preview), members-only pages redirect
  anonymous visitors to `access.redirect` and are `private, no-store` for
  members. A live page that is not indexable is served with
  `X-Robots-Tag: noindex` and is not advertised. Every response has
  `Link: <canonical>; rel="canonical"`.
- `/media` and `/thumb` win: an uploaded `notes.md` is served as the file,
  and a `page.md` inside a page folder is never a page (`/about/page.md` →
  404). Content negotiation leaves out the admin, `/media`, `/thumb`, the
  sign-in routes, site actions, other plugins' paths and paths with a file
  extension. The plugin reserves `/llms.txt`, `/llms-full.txt` and `*.md`,
  so the redirect manager refuses rules from them.
- A page whose block fails to render (an exception in `template.twig` or
  `markdown.twig`) answers 500 as `.md`, and is logged and left out of
  `llms-full.txt`; the file itself never breaks.

**Languages:** `/llms.txt` lists the default language, then each other
language under its own H2 (its `label`) with H3 sections. With
`perLanguage: true` each language has its own `/en/llms.txt` and
`/en/llms-full.txt` instead (`/llms.txt` is the default language). Markdown
versions exist per translation (`/en/about-us.md`; the folder slug
`/en/o-nas.md` redirects 301), and the head links the current language's.

```php
'llms' => [
    'summary'     => 'Chairs and tables from Brno.',          // string or [lang => string]
    'intro'       => "We are a furniture studio in Brno.\n\n## Contact\n\nhello@example.com",  // Markdown, headings shown below H2
    'sections'    => ['/blog' => 'Articles', '/shop', '/'],    // which subtrees, in order ('/' = home + single pages)
    'newestFirst' => ['/blog'],                                // by PublishedAt, newest first
    'fullExclude' => ['legal'],                                // templates left out of llms-full.txt
    'fullLimit'   => '2MB',                                    // or a page count
    'perLanguage' => false,
    'links'       => 'markdown',                               // or 'html'
],
'markdown' => true,   // .md versions, Accept negotiation, the head link
```

`'llms' => false` turns off both files. The intro states plain facts
(what, for whom, where, contact); it goes between the summary and the
sections. Editors write it on the home page ("AI readers (llms.txt)" in the
page form, per language); the `intro` option is the fallback. All files are cached with the page cache (per visitor kind for
`llms-full.txt` and `.md`, since blocks may list members-only pages) and
rebuilt after any save, `cache:clear` or scheduled visibility change;
`llms-full.txt` and `.md` also after an edit of a block schema or template
manifest.

No `noai` / `noimageai` meta (not a standard; `ai.training: false` is the
signal), no AI referral tracking, no generated descriptions.

## robots.txt and AI crawlers

`/robots.txt` is generated:

```
User-agent: *
Disallow: /admin/
Disallow: /login
Content-Signal: search=yes, ai-input=yes, ai-train=no
Allow: /

User-agent: GPTBot
Disallow: /
…

Sitemap: https://example.com/sitemap.xml
```

With indexing off, or a members-only site (`access.mode: members`), it is
`Disallow: /` for everyone, without a `Sitemap:` line.

AI crawlers come in two groups, because they mean different things to a
business:

```php
'ai' => [
    'training' => true,   // GPTBot, ClaudeBot, Google-Extended, Applebot-Extended, Meta-ExternalAgent, CCBot, Bytespider
    'search'   => true,   // OAI-SearchBot, ChatGPT-User, Claude-SearchBot, Claude-User, PerplexityBot, Perplexity-User
    'agents'   => ['CCBot' => 'allow', 'SomeBot' => 'block'],   // per-agent overrides
    'contentSignal' => true,   // the Content-Signal line
    'tdmPolicy'     => '',     // URL of your TDM licence policy (tdmrep.json)
],
```

- **`training: false`** blocks the crawlers that collect pages for model
  training. Classic search and AI answers are not affected. It also adds the
  EU text-and-data-mining reservation (DSM Directive art. 4):
  `<meta name="tdm-reservation" content="1">` and `/.well-known/tdmrep.json`.
- **`search: false`** blocks AI search indexes and fetches users ask for.
  The site then disappears from AI answers and their source links — usually
  not what a business wants.

Both default to `true` (nothing blocked). Admins can switch `training` and
`search` in the admin too: **Site Settings → Plugins → seo**
(`/admin/seo/settings`, station0 ≥ 0.15.9), with the explanations above.
The admin's choice is saved in `site/content/_plugins/seo.yaml`; a key set
here in `site/config.php` wins and is shown read-only there. The user-agent list lives in
`src/Plugin/Seo/AiBots.php` and is updated in patch releases.
robots.txt is a request, not enforcement: crawlers that ignore it must be
blocked at the web server.

A physical `public/robots.txt` is served by the web server before PHP runs
and hides the generated one — delete it when the plugin is on.

## IndexNow

[IndexNow](https://www.indexnow.org) tells Bing, Yandex, Seznam, Naver and
the other participating engines right away that a URL changed, instead of
waiting for their next crawl of the sitemap. It matters most for Czech sites
(Seznam). Google does not take part; for Google the sitemap's `lastmod`
stays the signal.

```php
'seo' => [
    'canonicalBase' => 'https://example.com',
    'indexnow'      => true,     // or ['endpoint' => …, 'batchSize' => …]
],
```

**Key.** Env `INDEXNOW_KEY` (8–128 characters `a-z A-Z 0-9 -`), else a key
generated once into `writable/indexnow.key` (like `thumbs.key`). The plugin
serves it at `/{key}.txt`; only the real key answers, any other `*.txt` stays
a 404. The path is reserved for the redirect manager. Keep the key the same
on every server of one site (set the env, or deploy the file).

**What is submitted.** Absolute URLs on `canonicalBase`:

- `page.saved` / `page.moved`: every indexable translation of the page and
  its parent listing page (the home page for a top-level page). After a
  rename or move also the old URLs — of the page and of its subpages — and
  the old parent; after a translated slug change (`previous_public_path`)
  the translation's old URL.
- `page.deleted` / `page.translation.deleted`: the URLs the page (and,
  for a page delete, its sub-pages, which go with it — station0 ≥ 0.56,
  event payload `subpages`) had just
  before the delete (the plugin notes them when the delete request comes
  in), so the engine sees the 404, plus the parent listing.
- Scheduled publishing: core's `visibility.changed` event (a `PublishAt` /
  `ExpireAt` passed, see [visibility.md](visibility.md)) submits the page
  that went live, or the one that expired (judged just before its expiry),
  plus its parent.

`Resolver::indexable()` is the only rule, the same as for the head and the
sitemap: drafts, pages in review (`pending`), scheduled / expired pages,
pages under a hidden parent,
members-only pages, `Seo_noindex` (also inherited through `Seo_subtree`),
`noindexTemplates`, untranslated translations — none of them is ever
submitted. Sort-only reorders and asset uploads fire no event; a share-image
change is a page save.

**Never from.** Nothing is sent while indexing is off (`indexing: false`,
`STATION0_NOINDEX`), when `canonicalBase` is a local host (`localhost`,
`127.0.0.1`, `::1`, private IP ranges, `*.local`, `*.test`, `*.localhost`)
or when the key is not valid. So a staging copy with production's
`canonicalBase` must keep `indexing: false`.

**When.** Events only queue URLs (deduplicated). The queue is sent once, at
the end of the request, after the response (`Support\AfterResponse`): under
PHP-FPM the connection is closed first (`fastcgi_finish_request`), elsewhere
the response is flushed first and the connection may stay open until the POST
ends (at most `timeout` seconds each). Up to `batchSize` URLs go in one POST. A
failure never breaks the admin save; it is written to
`writable/logs/indexnow.log` (and `app.log`). The log is cut to its newer
half above `logLimit`.

| `indexnow` option | Default | |
|---|---|---|
| `endpoint` | `https://api.indexnow.org/indexnow` | shared with every engine; or e.g. `https://search.seznam.cz/indexnow` |
| `batchSize` | `10000` | URLs per POST (the protocol's maximum) |
| `timeout` | `5` | seconds per POST |
| `parents` | `true` | also the parent listing page |
| `logLimit` | `256KB` | bytes, or a size such as `'1MB'` |

```bash
php vendor/bin/console seo:indexnow /blog/post /en/about-us   # those pages, every indexable translation
php vendor/bin/console seo:indexnow --all                     # every URL of the sitemap
php vendor/bin/console seo:indexnow --all --dry-run           # print, send nothing
```

After switching IndexNow on for an existing site, `seo:indexnow --all` once
is enough; the engines also keep crawling the sitemap.

## Staging

Set `'indexing' => false` (or env `STATION0_NOINDEX=1`) on staging and
preview hosts. Then every response — pages, `/media` files, PDFs — gets
`X-Robots-Tag: noindex, nofollow`, every page `noindex`, the sitemap is empty
and robots.txt disallows everything. `canonicalBase` keeps pointing at
production.

## Options

| Option | Default | |
|---|---|---|
| `canonicalBase` | config `baseUrl` | production origin for every absolute URL |
| `siteName` | config `name` | string or `[lang => string]` |
| `indexing` | `true` | |
| `title`, `titleHome` | `{title} · {site}`, `null` | patterns, string or per language |
| `titleTag` | `true` | print `<title>`; Twig global `seo.title` tells the layout |
| `description` | `''` | site default, string or per language |
| `descriptionLength` | `160` | |
| `image` | `''` | default share image (`/media/…`, `/assets/og.jpg` or absolute), string or per language |
| `imageCrop` | `true` | crop to 1200×630; false = at most 1200 wide |
| `locale` | `''` | `og:locale` on a single-language site (`cs_CZ`); multilingual sites use each language's `locale` |
| `twitter` | `''` | X account |
| `verification` | `[]` | `google`, `bing`, `seznam`, `yandex`, `facebook`, `pinterest` or any meta name ⇒ code or the whole `<meta>` tag |
| `noindexTemplates` | `[]` | |
| `unlistedIndex` | `true` | |
| `articleTemplates` | `['article']` | `og:type` article |
| `paginationParams` | `['page']` | |
| `hreflang`, `xDefault` | `true`, default language | |
| `maxImagePreview` | `large` | `none`, `standard`, `large`, `''` |
| `sitemap`, `sitemapExclude` | `true`, `[]` | |
| `robots`, `robotsLines`, `disallow` | `true`, `[]`, `[]` | extra lines / Disallow paths for `User-agent: *` |
| `ai` | see above | |
| `jsonld` | `true` | the JSON-LD graph |
| `organization` | `null` | publisher; `null` = Organization named `siteName`, `false` = none |
| `social` | `[]` | profile URLs: `sameAs` + `rel="me"` |
| `searchUrl` | `''` | `/search?q={query}` ⇒ `SearchAction` |
| `schema` | `[]` | template ⇒ schema.org type or `[type, image, author, map]` |
| `faq` | `faq` block, `items` / `question` / `answer` | `false` = off |
| `workTranslation` | `false` | link language versions in the graph |
| `markdown` | `true` | `/{path}.md`, `Accept: text/markdown`, the head link |
| `llms` | `[]` | `/llms.txt` + `/llms-full.txt`: `summary`, `intro`, `sections`, `newestFirst`, `full`, `fullExclude`, `fullLimit`, `perLanguage`, `links`; `false` = off |
| `indexnow` | `false` | `true` or `[endpoint, batchSize, timeout, parents, logLimit]`, see [IndexNow](#indexnow) |

Share images: page-local JPEG and PNG files are cropped through the
thumbnail service in their own format; WebP, GIF and SVG are skipped
(social parsers handle them badly), so the next candidate is used.
Members-only media are never used.

## Console

```bash
php vendor/bin/console seo:robots    # the effective robots.txt
php vendor/bin/console seo:sitemap   # sitemap.xml
php vendor/bin/console seo:llms      # llms.txt (--full: llms-full.txt, --lang=en: one language)
php vendor/bin/console seo:indexnow [path…|--all] [--dry-run]   # submit to IndexNow
```

## Not yet

Issue badges in the page tree, the site audit (`/admin/seo`,
`seo:audit`) and a read-only view of the effective options are later
phases (see `TODO/plugin-seo-admin.md`).
