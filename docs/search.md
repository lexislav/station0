# Search

Station0 has full-text search over pages and collection items: a
`search()` Twig function for the site and a quick search in the admin
(**⌘K** / **Ctrl+K**, or `/` outside a text field). Both read one index,
`writable/cache/search.sqlite` (SQLite FTS5).

## What is indexed

One document per content file: the page's or item's file and each of its
translation files (`page.en.txt`, merged over the default file as the site
reads it). A document has four parts, weighted in this order when ranking:

| Part | From |
|---|---|
| title | `Title:` |
| path | the page's own slug (and translated slug); an item's collection, label and slug |
| fields | `Metatitle:`, page fields, item fields, plugin fields an editor sees (`Seo_description`), other front-matter text (`Summary:`) |
| body | Markdown as plain text (link text and image alt text included); block lists: the text of each block's fields (≥ 0.60 also blocks inside Layout columns) |

Field types count by what they hold: `text`, `textarea`, `markdown` (as text,
without the Markdown syntax) and the text inside
`list` rows are indexed; `select` (a stored slug or path), `image`, `file`,
`number`, `boolean`, `color` are not. Front-matter keys no schema declares
are indexed when the value reads as words — not when it looks like a file
name, a path, a URL, a number, a date or a flag.

Leave a field out with `search: false` in its schema:

```yaml
# site/templates/product.blocks.yaml, a block's schema.yaml or _collection.yaml
fields:
  internal_note:
    type: textarea
    label: Internal note
    search: false
```

**Fields of plugins** *(≥ 0.68.7)* follow the same rules: types, and
`search: false` in the plugin's schema. Fields of a section for a role above
`editor` (`chief-editor`, `admin`) are left out unless they say `search: true`,
so an internal value such as an account name can't be found on the site.
Before 0.68.7 every plugin value that read as words was indexed. While a plugin
is off, nothing says what its stored values are: they count as front-matter keys
no schema declares.

While a manifest or a block's `schema.yaml` cannot be read (a typo in the
YAML), none of the values it describes are indexed; `app.log` says which
file. They come back with the next search after the file is repaired.

## Matching

- **Diacritics don't matter**: `cesky` finds *česky*, `ČESKÝ` finds *český*
  (tokenizer `unicode61 remove_diacritics 2`).
- **Every word is a prefix** and all words must match: `stran` finds
  *stránky*, `ploch soub` finds *ploché soubory*.
- **No stemming**: Czech (and other) word endings are not reduced to a stem,
  so `kůň` does not find *koně* — type the common beginning (`kon`). SQLite
  has no Czech stemmer; prefixes cover most cases.
- What a visitor types is never passed to FTS5 as syntax: it is split into
  words (letters and digits), each searched as a quoted prefix, the first
  eight words only. Operators, quotes and column filters are just text.
- Ranking: BM25, title × 10, path × 4, fields × 2, body × 1.
- Of the best 500 matches, those the visitor may see are counted (`total`) and
  sliced to the page of results. The marked titles and snippets are the slow
  part, so they are made last and only for that page *(≥ 0.68.8)*: a
  small `limit` keeps a search for a common word fast.

## Search on the site: `search()`

```twig
{% set res = search(query.q, {limit: 10, offset: 0}) %}
{{ res.total }} results
{% for r in res.results %}
  <a href="{{ r.url }}">{{ r.titleHtml }}</a>
  <p>{{ r.snippet }}</p>
{% endfor %}
```

`search(query, options)` returns `{query, total, results}`. Options:

| Option | Default | |
|---|---|---|
| `limit` | 10 | 1–100 results |
| `offset` | 0 | for paging (`total` counts all results) |
| `kinds` | both | `'page'` or `'item'` (or a list) |
| `collections` | all searchable | item results only from these collections |

Each result has `kind` (`page` / `item`), `title`, `titleHtml` and
`snippet` (HTML: the text escaped, matched words in `<mark>`; print them
as they are — they are already safe), `url` (pages: the public URL in the
current language; items: `null`), `page` or `item` (the object, for dates,
fields, `page_fields()`), `collection` (items).

What the public search returns:

- **Live pages only** — no drafts, entries in review (`pending`, ≥ 0.52),
  scheduled, expired, archived pages or pages under a hidden parent.
  Scheduled content appears at its time (the index holds no visibility
  decisions). Pending revisions (`*.pending.txt`, ≥ 0.57) are never
  indexed: the live text is found until the change is published.
- **The current language.** A translated page is found by its
  translation's text. With `languageFallback: content`, untranslated pages
  are found by their default text; with `404` (default) they are not found
  in that language.
- **Members-only pages** (`Access: members`, `mode: members`) only for
  signed-in visitors, as in the listings.
- **Collection items only from collections that opt in** — collections are
  headless, so `search: true` in `_collection.yaml` is needed. They have no
  URL: the template links them where the site shows them. In
  `mode: members`, items are found by signed-in visitors only.

Page templates get `query` — the request's GET parameters (strings) — so a
search page reads `query.q` and `query.p`. A search page is a normal page
(e.g. `site/content/pages/search/search.txt` with a `search.twig`
template; the skeleton has one). A GET search form starts no session, so the
page keeps its public HTTP caching; results change with the content, which
already invalidates it.

## Search in the admin (⌘K)

The search box at the top of the sidebar, **⌘K** / **Ctrl+K** anywhere, or
`/` when not typing in a field opens the quick search: results as you type,
pages first, then collection items, each with its state (draft, in review, scheduled …),
language and path or collection. **↑ ↓** move, **Enter** opens the editor
(the translation's tab for a translated document; **⌘ / Ctrl + Enter** in
a new tab), **Esc** closes.

![Quick search in the admin, light](images/search-quick-light.jpg)
![Quick search in the admin, dark](images/search-quick-dark.jpg)

It finds every page and item the user may open, in every language and
state. Pages and collections whose menu group or own `roles` exclude the
user are left out (≥ 0.26), as their admin screens answer 403. A
contributor (≥ 0.52) finds live content and their own drafts and entries
in review, never other people's. Endpoint: `GET {adminPath}/search?q=` (JSON, `private,
no-store`).

## Search log

What visitors search for — and above all what they search for and do not
find — shows what content is missing. Turn the log on in
`site/config.php`:

```php
'search' => [
    'log'     => true,   // default false
    'logDays' => 365,    // keep this many days (default 365)
],
```

Every `search()` on the site then counts its query in the table
`station0_search_log` of its own database `writable/search-log.sqlite`
(WAL unless `sqlite.journal` says otherwise; up to 0.23.0 it was a table of the main `writable/db.sqlite`, moved
over automatically when the new file is created): one row
per query, language and day, with the number of searches and what the
latest one found. The query is stored normalized — lower-case, whitespace
collapsed, at most 100 characters. **No IP address, visitor, cookie or time
of day is stored**, only the words.

- Only the first results page counts (`offset: 0`), and a query once per
  request; the admin's ⌘K search is never logged. A template can leave a
  search out with `search(q, {log: false})` (e.g. a "related pages" box).
- **Only visitors count** *(≥ 0.60.18)*: no bots and tools (crawlers, `curl`, uptime
  monitors, Lighthouse, headless browsers), no requests without
  `Accept-Language`, no prefetches — the rule the
  [analytics plugin](analytics.md) uses — and no signed-in admin users. They
  get their results as usual. `Sec-GPC` / `DNT` make no difference here: the
  log says nothing about who searched. A bot that sends a real browser's
  headers is still counted.
- Rows older than `logDays` and rows above 20,000 are pruned on about
  every 50th write.
- Counting never slows down or breaks a page: the log has its own file,
  so its writes never wait for (or block) sign-ins and rate limits in the
  main database, and a write that cannot get the lock within 250 ms — a
  burst of searches — is skipped (one warning per request in
  `writable/logs/app.log`). The search itself is not affected.
- A browser that reloads a results page it already has may get a `304`
  without running the template — such repeats are not counted.

**Tools → Search log** (`{adminPath}/search-log`, every admin account): the
queries of the last 7 / 30 / 90 / 365 days, most searched first, with the
number of searches, the days they were searched on, the latest result count
and when; **Without results** lists only queries whose latest search found
nothing. "Search in admin" opens ⌘K with the query, so you see what an
editor would find (drafts included). Chief editors and admins can clear the log.

![Search log in the admin](images/search-log.jpg)

## Freshness

The index follows the [content index](content-index.md). Before the first
search of a request it compares each document's stored signature with the
content index's file signatures (already in memory), indexes new and
changed files and drops removed ones. So:

- saves in the admin and site tasks writing through the repositories show up
  in the next search;
- content edited by hand shows up on the next search with `index.check:
  mtime` (default), after `php vendor/bin/console cache:clear` with
  `version` — the same as listings;
- a change of a template manifest, a block schema, the languages or the
  index format re-indexes everything.

Indexing costs about 2 ms per document (Markdown → text); the first search
on a large site (thousands of pages) therefore waits for a full build. Build
it ahead — in a deploy script, after importing content:

```bash
php vendor/bin/console search:rebuild
```

The same full build happens once after an update that changes the index
format (the changelog says so): run the command after the deploy, or the
first visitor who searches waits for it. A full rebuild replaces the tables
in one transaction, so no search ever sees a half-built index, and then
compacts the file in place (`VACUUM`; skipped when another request
is using the file).

A search that finds the index being written by another request answers from
what is stored and catches up next time.

## When things go wrong

- **Damaged `search-log.sqlite`** *(≥ 0.64)*: repaired after the response:
  damaged indexes are rebuilt with every row kept (in a new file when that does
  not work in place); after worse damage the
  readable rows move to a new file and the damaged one stays as
  `search-log.sqlite.damaged-<date>` (README → "Shared hosting / network
  storage").
- **No FTS5 in PHP's SQLite**: search returns nothing, the admin dialog says
  so, `app.log` notes `Search unavailable`. Every mainstream PHP build has
  FTS5.
- **Damaged `search.sqlite`** (`file is not a database`, `malformed`):
  replaced by an empty file under a lock and rebuilt (it is disposable,
  like everything in `writable/cache/`). A foreign or old file is emptied by
  the fingerprint check.
- **Busy, locked or failing file** (`database is locked`, `disk I/O
  error`; bursts on shared hosting): `search()` finds nothing for that
  request (one warning in `app.log`), the file is kept *(≥ 0.40)*. On
  network storage set `'sqlite' => ['journal' => 'delete']` — README →
  "Shared hosting / network storage". When only the marks cannot be read, or a
  result's document has just been removed, the result has its plain title and
  an empty `snippet`.
- **A document that cannot be read** (broken YAML body…): logged as
  `Search: cannot index …` and skipped.
- **A schema that cannot be read** (broken YAML in a block's
  `schema.yaml`): logged as `Search: schema of … not readable`
  and treated like a missing schema; fixing the file re-indexes everything.
