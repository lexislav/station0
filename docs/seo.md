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
canonical, robots, alternates). The head tags, `sitemap.xml` and
`robots.txt` all use it, so they never disagree.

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
- `<link rel="canonical">`: always absolute on `canonicalBase`.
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
- On indexable pages: one JSON-LD `@graph` (see "Structured data").

Error pages get `<meta name="robots" content="noindex">` only.

## Page fields

Section **Search & sharing** in the page form (role editor), stored as
`Seo_*` front matter:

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

Answers are plain text (Markdown removed). The block type itself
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
templates in `sitemapExclude` and pages whose canonical points elsewhere.
On multilingual sites each `<url>` carries `xhtml:link` alternates and
`x-default`. `lastmod` is the page's `Updated:` (per translation), else the
content file's modification time — never "now". No `priority` /
`changefreq` (Google ignores them). The file is cached with the page cache
and rebuilt after any save, `cache:clear` or scheduled visibility change.
`/sitemap` redirects to it.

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

Both default to `true` (nothing blocked). The user-agent list lives in
`src/Plugin/Seo/AiBots.php` and is updated in patch releases.
robots.txt is a request, not enforcement: crawlers that ignore it must be
blocked at the web server.

A physical `public/robots.txt` is served by the web server before PHP runs
and hides the generated one — delete it when the plugin is on.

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

Share images: page-local JPEG and PNG files are cropped through the
thumbnail service in their own format; WebP, GIF and SVG are skipped
(social parsers handle them badly), so the next candidate is used.
Members-only media are never used.

## Console

```bash
php vendor/bin/console seo:robots    # the effective robots.txt
php vendor/bin/console seo:sitemap   # sitemap.xml
```

## Not yet

`llms.txt` / Markdown versions, IndexNow, the admin audit and previews are
later phases (see `TODO/`).
