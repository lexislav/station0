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
`Seo_noarchive`, `Seo_nosnippet`, `Seo_noimageindex`.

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

Structured data (JSON-LD), `llms.txt` / Markdown versions, IndexNow, the
admin audit and previews are later phases (see `TODO/`).
