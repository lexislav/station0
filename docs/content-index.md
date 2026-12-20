# Content index

Station0 keeps a compiled index of the content tree in
`writable/cache/content-index.php`, so listings — the menu
(`top_level_pages()`, `nav_pages()`), `child_pages()`, `page()`,
`collection()`, `options_from`, the admin tree, the sitemap — don't read and
parse every content file on every request.

The files in `site/content/` stay the only source of truth. The index is
derived and disposable: delete it and the next request builds it again.

## What it holds

For every page folder: its content file, its sub-pages, its translation
files and the **front matter** of each file — not the body. For every
collection: the parsed `_collection.yaml` and each item's front matter and
translations. Plus a stat signature (mtime, ctime, size, inode) of each file
and folder.

A pending revision (`page.pending.txt`, `page.pending.en.txt`,
`item.pending.txt`, 0.57) is never taken as a page folder's content file
or a translation: it is not in the index, so listings, queries, search and
relations don't see it. Folders without a content file that still hold
pages (left behind by deletes before 0.56) are indexed as structure only;
`php vendor/bin/console pages:orphans [--delete]` lists / removes them.

Everything that depends on the moment or the visitor is still decided per
request: translation merging, `translate: false` fields, visibility
(`Status`, `PublishAt`, `ExpireAt`, inherited hiding), members-only access.
A scheduled page therefore goes live on time without touching the index.

A page's or item's **body** is read from its file only when it is used
(`page.body`, rendering, the SEO plugin). A listing that prints titles,
dates and page fields reads no `.txt` file at all.

Queries by field (`pages({where, sort, limit})`, `collection(name, {...})`)
and reverse relations (`referrers()`) build on the index:
[content-query.md](content-query.md).

## Freshness: `index.check`

```php
// site/config.php
'index' => [
    'check' => 'mtime',   // default; or 'version'
],
```

- **`mtime`** (default) — on the first listing of a request, every indexed
  folder and file is `stat()`ed; a changed folder is listed again, a changed
  file parsed again, the rest is reused. Content edited by hand, pulled with
  git or uploaded with rsync shows up on the next request, as before. Cost:
  two `stat` calls per page / item (≈ 20 ms for 5,000 pages, ≈ 40 ms for
  10,000 items on a laptop SSD) — only for the parts a request uses.
- **`version`** — the index is trusted as long as
  `writable/cache/content.version` is unchanged; no `stat` at all. Every save
  in the admin, every task writing through the repositories and
  `php vendor/bin/console cache:clear` replace that version. **Content
  changed outside the app needs `cache:clear`** (or `index:rebuild`) before
  listings show it — put it in the deploy script:

  ```bash
  git pull && php vendor/bin/console cache:clear
  ```

  Recommended for large sites (thousands of pages or items) whose content is
  edited in the admin.

Either way, a check that finds a change parses only what changed and writes
the index again (tmp file + rename, under a lock; a request that finds the
lock taken just uses its own result).

A file modified within the same second it was indexed is parsed again on the
next check ("racy" timestamps), so a quick edit right after a save is not
missed. A write that keeps the old mtime (`touch -r`, `rsync -t`) still
changes ctime or the inode.

## Commands

```bash
php vendor/bin/console index:rebuild   # parse everything again, write the index
php vendor/bin/console cache:clear     # also marks the content as changed (version mode)
```

## When things go wrong

- **Broken or foreign index file** (truncated, edited, from another
  version or another site path): ignored and rebuilt; logged as
  `Content index unreadable` / `malformed` in `writable/logs/app.log`.
- **`writable/cache/` not writable**: content is served correctly, scanned on
  every request (as before the index), logged once per request as
  `Content index not writable`.
- **A listing looks stale in `version` mode**: run `cache:clear`.

## Speed

A listing request (menu + one section listing + one collection) on a
generated site, PHP 8.5 with opcache (as under PHP-FPM):

| Site | Before (0.15.11) | `mtime` | `version` |
|---|---|---|---|
| 2,000 pages + 2,000 items | ≈ 290 ms | ≈ 20 ms | ≈ 4.5 ms |
| 5,000 pages + 10,000 items | ≈ 985 ms | ≈ 85 ms | ≈ 25 ms |

Most of what is left in `version` mode is building the item objects of a
10,000-item `collection()`. Without opcache the index file is compiled on
every request (≈ 38 ms for the larger site, a 3.6 MB file); PHP-FPM has
opcache on by default. A full `index:rebuild` of the larger site takes about
a second.

Reproduce: `BENCH_PAGES=5000 BENCH_ITEMS=10000 php -d opcache.enable_cli=1
vendor/bin/phpunit --group bench --filter ContentIndexBench`.

## For plugins and future features

`Station0\Service\ContentIndex` (container id) exposes the indexed structure
(`pageFile()`, `pageChildDirs()`, `pageMeta()`, `collectionNames()`,
`itemSlugs()`, `itemMeta()` …) and `onChange(fn (array $changes))`: after
each refresh, listeners get the files that were added, changed or removed
(`kind` page / item / schema, `op`, `path`, `lang`, `collection`, `slug`).
`documents()` lists every page / item content file and translation with a
signature that changes with the file (and, for a translation, its default
file; for an item, the collection schema) — the search index
([search.md](search.md)) compares it with what it stored, so it shares the
same freshness rules.
