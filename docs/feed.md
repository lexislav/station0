# Feeds (RSS / Atom) — bundled plugin `feed`

*(≥ 0.58)* RSS 2.0 and Atom 1.0 feeds of a site's streams, for feed
readers, aggregators and the RSS campaigns of newsletter services
(Ecomail, Mailchimp, …). Off unless listed:

```php
// site/config.php
'plugins' => [
    'feed' => [],
],
```

With no options every live **stream** (a page with
`AllowedChildTemplates`) gets a feed at `<stream>/feed.xml`
(`/blog/feed.xml`), and `/feed.xml` lists the newest entries of all of
them. Pages announce their feeds with `<link rel="alternate">` through
`{{ head_tags() }}`, so browsers and readers find them from the page URL.

Code: `src/Plugin/Feed/` (`Plugin`, `Feeds`, `Xml`). Tests:
`tests/Plugin/Feed/FeedAppTest.php`.

## What is in a feed

Entries are the stream's children as an **anonymous visitor** sees them —
the same rules as `pages()` (`ContentQuery::pages()`):

- live only: drafts, pending, scheduled (until their `PublishAt`),
  expired, archived and pages under a hidden parent are never listed;
- `Listing: unlisted` pages are left out (`includeUnlisted: true` keeps
  them);
- members-only pages (`Access: members`, members mode) are never listed,
  not even when a signed-in editor opens the feed;
- only the stream's child templates (`AllowedChildTemplates`).

Newest first, by the stream date: `PublishedAt` → `PublishAt` → `Updated`
→ file time. At most `limit` (20) entries.

Each entry has:

| | RSS 2.0 | Atom 1.0 |
|---|---|---|
| title | `<title>` | `<title>` |
| page URL (absolute, in the feed's language) | `<link>`, `<guid>` | `<id>`, `<link rel="alternate">` |
| date | `<pubDate>` | `<published>`; `<updated>` = `Updated:` or the file time |
| author (`Author:` front matter) | `<dc:creator>` | `<author><name>` (feed level: the site name) |
| summary (plain text) | `<description>` | `<summary type="text">` |
| full text (`fullContent: true`) | `<content:encoded>` (CDATA) | `<content type="html">` |
| image | `<enclosure>` (original) + `<media:content>` (1200 px wide) | `<link rel="enclosure">` |

**Imported content:** an import (a site task moving articles from WordPress
or another system) should write `PublishedAt:` and `Updated:` from the
source. Without them the order and the dates fall back to the file time,
so every imported entry carries the moment of the import (and Atom's
`<updated>` is the same for all of them).

- **Summary:** the first filled field of `summary` (default `perex`,
  `summary`, `excerpt`, `seo_description` — front-matter keys, Markdown
  turned into plain text), else the start of the rendered text without
  headings (`summaryLength` characters, 300).
- **Full text:** the page body as the site renders it (text blocks and
  every block template); links, images and `srcset` made absolute.
  Template page fields outside the body are not part of it.
- **Image:** the first filled field of `image` (default `image`, `hero`,
  `cover`, `photo`, `seo_image`), else the first image of the text. Only
  page-local JPEG / PNG / GIF / WebP; members-only media are never used.
  Newsletter tools use `<enclosure>` / `<media:content>` for the article
  picture (Mailchimp: `*|RSSITEM:IMAGE|*`).

The feed itself: title `<stream title> – <site name>` (the site feed: the
site name), link = the stream page, description = the feed's `description`
option, else the stream page's first filled `summary` field (`perex`,
`summary`, `excerpt`, `seo_description`; RSS falls back to the title,
Atom leaves `<subtitle>` out), language = the site language (`cs-cz`).

## Options

```php
'feed' => [
    'feeds'           => 'auto',   // or a list of feeds (below)
    'site'            => true,     // /feed.xml with the newest entries of every feed
    'format'          => 'rss',    // rss | atom — default of every feed
    'limit'           => 20,       // entries per feed (1–500)
    'fullContent'     => false,    // the whole text in each entry
    'summary'         => ['perex', 'summary', 'excerpt', 'seo_description'],
    'summaryLength'   => 300,
    'image'           => ['image', 'hero', 'cover', 'photo', 'seo_image'],
    'includeUnlisted' => false,
    'autodiscovery'   => true,     // <link rel="alternate"> in head_tags()
    'siteName'        => null,     // string | [lang => string]; default: config `name`
    'baseUrl'         => null,     // origin of every URL; default: seo `canonicalBase`, else config `baseUrl`
    'language'        => null,     // single-language site; default: config `locale`
],
```

`limit` and `fullContent` can also be changed by an admin under
**Settings → Plugins → feed** (a key set in `site/config.php` wins and is
shown read-only there).

**Host of the URLs.** With the SEO plugin on and its `canonicalBase` set,
feed URLs use that origin, so the feed and the pages' canonical URLs name
the same host; else config `baseUrl` (`BASE_URL`). The feed's own `baseUrl`
wins over both. The address of the request is never used, so one of them
must be set: with an empty `baseUrl` the links would be relative, which is
not a valid feed. The entry ids (`<guid>`, Atom `<id>`) stay on config
`baseUrl` (or the feed's own `baseUrl`): readers recognize an entry by its
id, so naming another host in `canonicalBase` does not show every entry as
new again. `<guid isPermaLink>` is `false` while the two differ.

**Own feeds.** A list replaces the automatic per-stream feeds:

```php
'feeds' => [
    ['source' => '/blog'],                                         // /blog/feed.xml, RSS
    ['source' => '/blog', 'path' => '/blog/atom.xml', 'format' => 'atom'],
    ['source' => '/', 'deep' => true, 'template' => 'article',     // every article of the site
     'path' => '/articles.xml', 'title' => ['cs' => 'Články', 'en' => 'Articles'], 'fullContent' => true],
    ['source' => ['/reviews', '/interviews'], 'path' => '/magazine.xml', 'limit' => 50],
],
```

- `source` — a page path (or a list): the feed lists its children;
  `deep: true` lists every descendant (default for `source: '/'`).
- `path` — default `<source>/feed.xml`; any path ending in a file name.
- `template` — a name or list; without it every child template.
- `limit`, `format`, `fullContent` — per feed; `title`, `description` —
  a string or a language map.

Automatic feeds list every child template the stream allows. A stream
that also allows an overview page (the skeleton's `/blog` allows
`blog-categories` for `/blog/categories`) would list it as an entry: name
the feed with `template` instead (`['source' => '/blog', 'template' =>
'article']`), or give that page `Listing: unlisted`.

The site feed (`site: true`) lists the newest entries of all other feeds;
it is skipped when a feed already takes `/feed.xml` or none exists.

A feed whose source page is not live (draft, members-only, untranslated)
does not exist: its URL answers 404.

## Languages

On a multilingual site every feed exists per language under the
language's prefix and translated slugs: `/blog/feed.xml`,
`/en/news/feed.xml` (the folder slug `/en/blog/feed.xml` works too).
Entries are the page versions of that language; in `languageFallback:
'404'` mode untranslated pages are left out, in `'content'` mode they
come with the default text (as in listings). Links in the feed point at
the language's URLs.

## Autodiscovery and templates

`{{ head_tags() }}` prints

```html
<link rel="alternate" type="application/rss+xml" title="Blog – Studio" href="https://example.com/blog/feed.xml">
```

on the home page (every feed), on the stream page and on every page under
it (its own feed). Error pages and previews get none. `autodiscovery:
false` turns it off.

The Twig function `feeds(page)` returns the same list (`title`, `url`,
`type`, `format`, `path`) for a visible link or icon; `feeds()` without a
page = every feed:

```twig
{% for f in feeds(page) %}<a href="{{ f.url }}" type="{{ f.type }}">RSS: {{ f.title }}</a>{% endfor %}
```

## HTTP caching

- `Content-Type: application/rss+xml; charset=utf-8` /
  `application/atom+xml; charset=utf-8`; `GET` and `HEAD`.
- `ETag` (a hash of the entry list, each entry's file time, the options,
  the block schemas / template manifests / typography the entries render
  with, and the last cache flush) and `Last-Modified`; `If-None-Match` (wins)
  or `If-Modified-Since` ⇒ `304`. `Cache-Control: public, max-age=300`.
- The entry list is read from the content index on each request; the XML
  is built only when it changed and kept in the FileCache. A hand edit is
  seen on the next request (`index.check: mtime`).
- Scheduled publishing: `VisibilityHorizon::check()` runs first, so a page
  whose `PublishAt` passed is in the feed on time.
- A signed-in visitor gets the anonymous feed, `private, no-store`, never
  cached.

## Paths and redirects

The plugin reserves the paths of the feeds that exist (the redirect
manager refuses rules from them). Other addresses stay free: a site moving
from WordPress can redirect `/feed` and `/category/x/feed` to the new
feeds with ordinary rules in `_redirects.yaml`. An unknown `…/feed.xml`
goes through the plugins' 404 handling (redirect rules), else a plain
404.

## Console

```bash
php vendor/bin/console feed:list [--lang=en]             # path, format, URL, entry count
php vendor/bin/console feed:show /blog/feed.xml [--lang=en]
```
