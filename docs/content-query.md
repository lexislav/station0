# Content queries and reverse relations

*(0.18)* Templates (and plugins) can ask for pages and collection items by
their fields — "articles in category X, newest first, 10 per page" — and
for the pages and items that point at something through a `select` field
("what links here", "articles by this author").

Queries run over the [content index](content-index.md): front matter only,
no content file is read (a body loads only when a template prints it).
Every result follows the same rules as the listings: **live** content only
(drafts, scheduled, expired and pages under a hidden parent never appear),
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

## `collection(name, {...})`

`collection('people')` still returns the plain list of live items (sorted by
`Sort`, then title). With options it takes `where`, `sort`, `limit`,
`offset`, `page`, `references` and `via`, and returns the same result object:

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

including selects inside `list` fields ("related articles" = a list whose
item has one select) and selects with `multiple: true` (every picked value).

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
(no file reads) and filters them in memory. On a generated site of 2,000
pages, once the index is loaded (which every listing needs anyway),
`pages({template, where, sort, limit})` over the whole site takes ≈ 10 ms on
a laptop; with a `parent` (without `deep`) only that folder's children are
built — well under 1 ms for 100 of them. Prefer a `parent` where you can. Collections of tens of thousands of items
pay mostly for building item objects — see `TODO/content-query-scale.md`.
