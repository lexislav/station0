# Content queries and reverse relations

*(0.18)* Templates (and plugins) can ask for pages and collection items by
their fields — "articles in category X, newest first, 10 per page" — and
for the pages and items that point at something through a `select` field
("what links here", "articles by this author").

Queries run over the [content index](content-index.md): front matter only,
no content file is read (a body loads only when a template prints it).
Every result follows the same rules as the listings: **live** content only
(drafts, entries in review — `Status: pending`, ≥ 0.52 —, scheduled,
expired, archived and pages under a hidden parent never appear; pending
revisions, ≥ 0.57, are never read),
the **current language** (untranslated pages / items are left out in the
default `404` fallback mode), and **members-only** pages only for signed-in
visitors.

## `pages({...})`

```twig
{% set posts = pages({
    parent: '/blog',                  {# page or path; direct children #}
    template: 'article',              {# name or list #}
    where: {category: 'news'},
    sort: '-publishedat',             {# '-' = descending; or a list #}
    limit: 10,
    page: query.page ?? 1,            {# 1-based, with limit; or offset #}
}) %}

{% for p in posts %}
  <a href="{{ url(p) }}">{{ p.title }}</a>
{% endfor %}

{% if posts.pageCount > 1 %}
  {% if posts.hasPrevious %}<a href="?page={{ posts.page - 1 }}">Newer</a>{% endif %}
  Page {{ posts.page }} of {{ posts.pageCount }} ({{ posts.total }} articles)
  {% if posts.hasNext %}<a href="?page={{ posts.page + 1 }}">Older</a>{% endif %}
{% endif %}
```

| Option | Meaning |
|---|---|
| `parent` | Page or path. Its direct children; `deep: true` = all descendants. Without `parent`: every page of the site. |
| `deep` | See `parent`. |
| `template` | Template name or list. |
| `where` | Conditions, see below. All must hold. |
| `sort` | Field, `-field` (descending), a list (`['category', '-publishedat']`), or a [child order](ordering.md) mode: `date-desc`, `date-asc`, `title-asc`, `title-desc`, `custom` (same dates and locale-aware titles as `child_pages()`). Default: the parent's `ChildOrder` (with `deep` / no `parent`: the tree, each level in its parent's order). |
| `limit`, `offset`, `page` | Paging. `page` is 1-based and needs `limit`; a bad value counts as 1. |
| `includeUnlisted` | Also `Listing: unlisted` pages (default false; `nav-hidden` ones are always included, as in `child_pages()`). |
| `includeGated` | Keep members-only pages for anonymous visitors (teaser lists). |
| `references`, `via` | Only pages that point at a page / item, see [Relations](#relations). |
| `count` | `true`: only `total` (and `facets`) — no items are returned, nothing is sorted *(≥ 0.30)*. |
| `facets` | Field name(s): count the values of each field over the matches, see [Filter with counts](#filter-with-counts) *(≥ 0.30)*. |

## `collection(name, {...})`

`collection('people')` still returns the plain list of live items (sorted by
`Sort`, then title). With options it takes `where`, `sort`, `limit`,
`offset`, `page`, `references`, `via`, `count` and `facets`, and returns the same result object:

```twig
{% for person in collection('people', {where: {role: 'editor'}, sort: 'surname'}) %}
```

## The result

Loop over it directly; `|length` counts the entities on this page.

| Property | |
|---|---|
| `total` | Matches before paging |
| `items` | The entities of this page (a list) |
| `limit`, `offset` | As used (`limit` null = no limit) |
| `page`, `pageCount` | Current page (1-based) and number of pages (0 when nothing matched) |
| `hasNext`, `hasPrevious` | For pager links |
| `facets` | With the `facets` option: `{field: {value: count}}`, most frequent first *(≥ 0.30)* |
| `facet(field, value)` | One count from `facets`; the value is keyed the same way (a page / item stands for its path / slug) |

## Filter with counts

A filter menu that shows how many entries each choice gives ("Reviews (382)")
needs no query per choice: ask for `facets` in the same query as the
listing, or in one `count: true` query.

```twig
{% set filter = {} %}
{% if query.rubrika ?? false %}{% set filter = filter|merge({rubrika: query.rubrika}) %}{% endif %}
{% if query.zanr ?? false %}{% set filter = filter|merge({zanry: query.zanr}) %}{% endif %}

{% set articles = pages({
    parent: page, template: 'article',
    where: filter,
    facets: ['rubrika', 'zanry'],
    sort: '-publishedat', limit: 20, page: query.page ?? 1,
}) %}

{% for r in pages({parent: '/rubriky'}) %}
  <a href="?rubrika={{ r.urlPath }}">{{ r.title }} ({{ articles.facet('rubrika', r) }})</a>
{% endfor %}
{% for zanr, n in articles.facets.zanry %}
  <a href="?zanr={{ zanr }}">{{ zanr }} ({{ n }})</a>
{% endfor %}
```

Each facet is counted under **every `where` condition except those on its
own field**: with `?rubrika=/rubriky/recenze` the genre counts are those of
reviews, while the rubrika counts still cover every rubrika (under the
genre filter, if any) — so each count says what clicking that choice would
give. The listing itself (`items`, `total`) keeps every condition. With
no `where`, a facet counts all matches.

- List fields (a `multiple` select, tags) count each value once per entry.
- Values are keyed as `where` compares them: trimmed and lower-cased
  (`News` and `news` are one value); booleans as `true` / `false`. Look up
  with `facet(field, value)`, which keys the value the same way, rather than
  `facets.field[value]`.
- Only values that occur are listed; a choice with no entries gives `0` from
  `facet()`.

## Conditions (`where`)

```twig
where: {
    category: 'news',                     {# equal #}
    tags: ['php', 'twig'],                {# any of #}
    price: {'>=': 10, '<': 100},          {# operators #}
    publishedat: {'>=': '2026-01-01'},
    subtitle: {exists: true},
    author: item,                         {# an item stands for its slug, a page for its path #}
}
```

- **Fields** are front-matter keys, lower-cased (`PublishedAt` →
  `publishedat`, page fields by their name), plus `title`, `slug`, `path`,
  `parent`, `template`, `status`, `sort`, `listing`, `author`, `updated`
  (pages) and `title`, `slug`, `collection`, `sort` (items).
- **Equality** ignores letter case; numbers compare as numbers (`9,5` with a
  decimal comma = 9.5). A **list field** (tags, a multi-select list) matches
  when any of its values matches.
- **Operators**: `=` `!=` `<` `<=` `>` `>=` `in` `not in` `contains`
  `exists` (also `eq` `ne` `lt` `lte` `gt` `gte` `nin`). `contains` = a
  value of a list, or a part of a text. `{x: ''}` / `{x: null}` = empty.
- **Dates** compare as text, so store them ISO-style (`2026-03-01`,
  `2026-03-01 09:00`) — what the admin writes.

Sorting uses the same comparison; entities without a value go last.

## Relations

A `select` field with `options_from` stores a reference: `collection:people`
→ the item's slug, `collections:a,b` → `a/slug`, `pages:/blog` → the page's
path. Station0 keeps the reverse direction in
`writable/cache/relations.sqlite`, read from

- page fields (`<template>.blocks.yaml` `fields`),
- collection item fields (`_collection.yaml` `fields`),
- block fields in page and item bodies (`blocks/<type>/schema.yaml`),
  *(≥ 0.60)* also blocks inside a Layout block's columns (page bodies),

including selects inside `list` fields ("related articles" = a list whose
item has one select) and selects with `multiple: true` (every picked value).
Pending revision files (`*.pending.txt`, ≥ 0.57) are not read: a proposed
change counts once it is published.

```twig
{# "Articles by this author" on a person's page, or "what links here" #}
{% for p in referrers(person, {kind: 'page', template: 'article', sort: '-publishedat', limit: 5}) %}

{# The same as a filter of a query #}
{% set mine = pages({template: 'article', references: 'people/eva', via: 'author'}) %}
{% set related = collection('products', {references: page}) %}
```

`referrers(target, options)` — target: a page, an item, a path (`/blog/x`)
or `collection/slug` — returns live pages and items in the current language
(pages first, by title; items by collection, `Sort`, title — a child
order mode in `sort` orders the pages and leaves items out). Options:
`kind` (`page` / `item`), `collection`, `template`, `via`, `where`, `sort`,
`limit`, `offset`, `page`, `includeGated`. Use `p.collection is defined` to
tell an item from a page in a mixed list.

`via` limits the fields the reference sits in: a page / item field by name
(`author`), a block field as `<block type>.<field>` or just `<field>`
(matches it in any block). A select inside a list counts as the list field
(`related` / `links.items`).

**Languages:** a page or item counts through its translation when it has
one in the current language, otherwise through its default file. Shared
(`translate: false`) fields are in both.

**Freshness:** the store follows the content like the search index does:
the first relation lookup of a request compares each content file's
signature with what it stored and re-reads only what changed (bodies
included). A change of a template manifest or block schema re-reads
everything. `php vendor/bin/console relations:rebuild` reads everything in
one go (deploys of large sites); the file can be deleted at any time.
A block schema that can't be read (a YAML error) yields no relations for that
block; `app.log` names it.

**When the store fails** *(≥ 0.40)*: a busy, locked or failing
`relations.sqlite` (bursts on shared / network storage) never makes a page
fail — `referrers()` and `references` answer empty for that request and
`app.log` gets one warning; the file is kept. A damaged file is replaced
and rebuilt. On network storage set `'sqlite' => ['journal' => 'delete']`
(README → "Shared hosting / network storage").

### Admin

The page and item edit forms show a **Used by** card in the side column:
every page and item pointing at it (any state, the language of the tab),
with the field and a link to its form. Deleting a page or an item that is
used warns how many references will break.

## For plugins

`Station0\Service\ContentQuery` (container id):

```php
$q = $r->get(ContentQuery::class);
$result = $q->pages(['template' => 'article', 'limit' => 20], $authenticated);
$items  = $q->items('products', ['where' => ['category' => 'chairs']]);
$refs   = $q->referrers('products/chair', ['kind' => 'page'], $authenticated);
foreach ($result as $page) { /* … */ }  // QueryResult: total, page, pageCount, items, jsonSerialize()
```

`ContentQuery::usedBy($kind, $target, $lang)` lists referrers in any state
(admin use). `Station0\Service\RelationIndex::referrers()` returns raw
rows (`kind`, `path`, `collection`, `slug`, `fields`) without visibility.

## Speed

A query builds the page / item objects of its candidates from the index
(no file reads) and filters them in memory. With a `parent` (without
`deep`) the candidates are that folder's children, which the repository
keeps for the rest of the request *(≥ 0.30)*: the second and later queries
on the same stream build nothing, and the live / listed filter is reused
until the next page write or the next `PublishAt` / `ExpireAt` among them.
`where` keys are kept per page, members-only checks need no lookup on a
public site without `Access: members` (and are memoized per folder
otherwise). On a laptop, a stream of 1,200 children (bench
`tests/Service/ContentQueryBenchTest.php`, `--group bench`):

| | 0.29 | 0.30 |
|---|---|---|
| first query of the request (builds the children) | ≈ 21 ms | ≈ 8 ms |
| each further `pages({parent, template, where, limit})` | ≈ 25 ms | ≈ 0.5 ms |
| 20 such queries (a listing + 19 counts) | ≈ 500 ms | ≈ 18 ms |
| the same counts as one `facets` query | — | ≈ 2 ms |

Prefer a `parent` where you can: without it every page of the site is
built (≈ 10 ms for 2,000 pages). Collections of tens of thousands of items
pay mostly for building item objects — see `TODO/content-query-scale.md`.
