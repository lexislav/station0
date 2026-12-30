# Station0

Lightweight flat-file CMS built on PHP 8.4+. Pages are stored as plain text files on disk — no database migrations, fully Git-friendly. SQLite holds no content: only runtime data (accounts, sign-ins, rate limits, logs) and indexes that rebuild from the files (search, relations).

## Stack

- **Framework**: Slim 4
- **Templates**: Twig 3
- **Markdown**: League/CommonMark (GFM + front matter)
- **Auth**: Delight\Auth (SQLite)
- **DI**: PHP-DI 7

## Requirements

- PHP ≥ 8.4.1 (with `pdo_sqlite` extension)
- Composer

## Installation

```bash
composer create-project lexislav/get-station0 mysite
cd mysite
php -S localhost:8080 -t public public/index.php
```

On first visit to `http://localhost:8080/admin`, a setup form lets you create the first admin account in the browser.

## Apache deployment

If you're serving via Apache (Homebrew `httpd`, XAMPP, system Apache, …):

1. Point your vhost `DocumentRoot` at the project's `public/` directory.
2. Allow `.htaccess` overrides for that directory and ensure `mod_rewrite` is loaded.

Example vhost (Homebrew `httpd` at `/opt/homebrew/etc/httpd/extra/httpd-vhosts.conf`):

```apache
<VirtualHost *:80>
    ServerName mysite.local
    DocumentRoot "/path/to/mysite/public"

    <Directory "/path/to/mysite/public">
        AllowOverride All
        Require all granted
    </Directory>
</VirtualHost>
```

In `httpd.conf` make sure this line is uncommented:

```
LoadModule rewrite_module lib/httpd/modules/mod_rewrite.so
```

Restart: `brew services restart httpd`.

**Symptom of misconfiguration:** Apache's default "Not Found — The requested URL
was not found on this server." page on `/admin` (or any sub-path) means the
rewrite isn't being applied — check `AllowOverride` and `mod_rewrite`.

## Another web root (`www/` instead of `public/`)

Hosts whose document root has a fixed name (often `www/` on shared hosting)
can use it instead of `public/` *(≥ 0.31)*: rename the folder
(`mv public www`) — `index.php` finds `vendor/` and `.env` one level up
either way. Station0 takes the web root from, in order:

1. `paths.public` in `site/config.php` (absolute, or relative to the project root);
2. env `PUBLIC_DIR` in `.env` (`PUBLIC_DIR=www`, absolute or relative);
3. the first of `public/`, `www/` that holds an `index.php`;
4. `public/`.

It is used for static thumbnails (`thumbs.static`, `thumbs:clear`) and the
SEO plugin's image sizes; `Bootstrap::publicDir($config)` returns it and the
loaded config carries it as `paths.public`. The dev server then runs with
`php -S localhost:8080 -t www www/index.php`.

**One host, HTTPS:** Station0 normalizes the path of a page (see below), but
choosing `www` or not and `http` → `https` is the web server's job. Rules for
Apache and nginx: [docs/routing.md → Host and scheme](docs/routing.md#host-and-scheme).

**Security headers:** every response under the admin path already carries
`X-Frame-Options: DENY`, `Content-Security-Policy: frame-ancestors 'none';
script-src 'self' 'nonce-…'` (scripts only from the site itself, inline
scripts only with the request's nonce — since 0.27, see
[docs/admin-access.md](docs/admin-access.md)), `Referrer-Policy: same-origin`
and `X-Content-Type-Options: nosniff`, sent by station0 itself. Public pages get none of these from station0. Set the ones you
want in the vhost (e.g. `Header always set X-Content-Type-Options "nosniff"`
with `mod_headers`), because only you know whether the site is meant to be
framed or embedded elsewhere.

## Shared hosting / network storage (`sqlite`)

Besides the main `writable/db.sqlite` (accounts), Station0 keeps a few
disposable SQLite files: `writable/cache/relations.sqlite`,
`writable/cache/search.sqlite`, `writable/search-log.sqlite`, the analytics
plugin's `writable/analytics.sqlite` and the redirect manager's
`writable/redirects.sqlite` *(≥ 0.60.19)*. The two in `cache/` are rebuilt
from the content when deleted; the other three hold statistics, which a
deleted file loses. They use WAL journaling by
default, which needs shared memory between every process that opens the
file. On network storage (NFS, a web root shared between several web
nodes — common on cheap shared hosting) that does not hold, and bursts of
parallel requests (a crawler) end in `disk I/O error`, `database is locked`
or `file is not a database` in `writable/logs/app.log`.

*(≥ 0.40)*

```php
// site/config.php
'sqlite' => [
    'journal' => 'delete',   // wal (default) | delete | truncate | persist
    'busyMs'  => 2000,       // wait for a lock (default: each store's own; also the main db)
],
```

*(≥ 0.40)* Whatever the journal mode, such errors no longer reach visitors:
a relation or search lookup that hits a busy or failing file answers empty
for that request (one warning in the log, never a 500), and the file is left
alone. A damaged file (`file is not a database`, `malformed`) is dealt with
as described below. If you see those log lines, ask
the host whether the web root is on network storage and set
`journal: delete`. Switching an existing file out of WAL needs a moment
without other readers; it happens on the next quiet request.

**What `journal: delete` does not solve.** It removes one problem, WAL's
memory shared between processes. SQLite still relies on the storage's file
locks to keep two processes from writing at once, and on some network storage
those locks do not always hold. Two writes at the same moment then damage the
file, usually an index first, and nothing in Station0's settings can rule that
out. It is less likely with little traffic and more likely in bursts. Where the
host offers local (non-network) storage, put `writable/` there.

**Damaged statistics files repair themselves** *(≥ 0.64)*.
`analytics.sqlite`, `redirects.sqlite` and `search-log.sqlite` hold data that
can't be rebuilt from content. When one is found damaged, by an error or by the
check that runs once a day after a response:

| Damage | What happens |
|---|---|
| only indexes (the rows are all readable) | the file is copied, its indexes are rebuilt and checked, and only then is the repair committed: no row is lost |
| only indexes, but rebuilding them in place does not help (one page used twice) | every row moves to a new file and the damaged one is kept next to it. Only when it is proven that no table is damaged and every row arrived |
| more than that, `analytics.sqlite` | the file stays as it is, never replaced by an empty or partial one. While its pages are damaged nothing more is written to it (visits are not counted), and the Traffic page says so |
| more than that, `redirects.sqlite`, `search-log.sqlite` | the readable rows move to a new file and the damaged one is kept next to it |

- Every case writes one line to `writable/logs/app.log` with the name of the
  kept copy: `<file>.before-repair-<date>` (the last 2, at most 30 days) or
  `<file>.damaged-<date>` (the last 3; of `analytics.sqlite` at most 30 days). Notes about checks and repairs are in
  `writable/.sqlite-health/`; it can be deleted.
- At most 3 repairs per file in 24 hours. Locks and I/O errors never start one.
- *(≥ 0.68.1)* While a file is repaired, the other processes stop writing to it. When some
  go on writing (on network storage they may see the repair late), or the storage
  is known to be a network one, the repair waits: nothing is written for a minute, and
  the first write after that repairs the file, once it has stood still for 10 seconds.
  No process waits meanwhile. Views, misses and searches of that time are not
  counted. It is usually one to two minutes; the attempt is given up when writes still go
  on after 5 minutes, and a pause nobody ends is over after 15.
- *(≥ 0.68.1)* A repair of a damaged file that could not be done is tried again after
  5 and then 30 minutes, with the next write. After the third failure `app.log` gets
  an ERROR, *Settings → Databases* (and the Traffic page for `analytics.sqlite`) say so, and
  nothing is written to the file for up to 24 hours, so that the damage can't spread.
  Then it starts over. By hand: `docs/analytics.md`, "Repair by hand".
- What is not verified: the minute is a default, not a measured limit. On one hosting a
  write came 18 s after the pause began; why other processes saw it that late is
  not known, and the repair was tested with writers that ignore the pause, not on
  real NFS. Storage that never shows a change of a file's time can still lose a
  write made during the repair.
- Files over 128 MB are not checked daily in a web request. Use
  `console sqlite:check`, *Settings → Databases*, or `analytics:rollup` in cron.
- The two files in `writable/cache/` are still replaced by an empty one and
  rebuilt from the content.
- A repair is no protection against the next damage. It can't bring back rows
  from damaged pages or rows that another process overwrote before, and on storage without working locks another web node can
  write during the repair itself.

**Back up `writable/db.sqlite` regularly.** It holds the accounts, sign-ins and
two-factor settings, depends on the same locks and is **never** repaired
automatically: Station0 only reports damage. For damaged indexes, copy the file
first and then run `sqlite3 writable/db.sqlite 'REINDEX; PRAGMA integrity_check;'`;
for anything worse restore the backup.

**Check it:** `php vendor/bin/console sqlite:check [--days=7] [--since=…]` *(≥ 0.41.2)*
writes and reads a WAL test file from two PHP processes in
`writable/cache/`, names the file system it is on (Linux; NFS, SMB, Ceph…
are flagged as network storage) and counts SQLite errors in `app.log` of
the last days (locked, I/O, damaged file). It prints the setting to use and
exits with 1 when something should change. A passing WAL test on one web
node does not prove WAL works between several nodes that share the storage
— the file system line and the log are the better hint there. When no PHP
CLI binary is found (run from PHP-FPM; the CLI is looked up like the
`tasks.php` setting), the test runs with two connections of one process,
which passes on network storage too: it is reported as `NEOVĚŘEN`
(not verified) and decides nothing.

*(≥ 0.43.2)* The log is judged only **since the current journal mode took
effect**: a store that really changes its mode (say WAL → `delete` after
you changed the config) notes the moment in `.sqlite-journal` next to it,
and errors logged before it — they belong to the old mode — are only
counted on a separate line ("Před tím"), so a site that has just followed
the advice is not sent to the host over its old WAL errors. The `Soubory`
line shows the mode each store file is in; while one is still in WAL (the
switch out of it waits for a moment without other readers) the errors are
not judged at all. `--since='2026-12-17 14:30'` sets the start by hand.

*(≥ 0.64)* The command also runs SQLite's `integrity_check` on every
database, `writable/db.sqlite` included, and exits with 1 when one is damaged
or could not be checked. It only reads. Without a console, an admin can run the
same check at *Settings → Databases*.

## This package

`lexislav/station0` is the **core library** — it contains the PHP classes, admin templates, and CLI binary. It is installed into `vendor/` by the skeleton project.

For a ready-to-use project skeleton, see [lexislav/get-station0](https://github.com/lexislav/get-station0).

## Public URLs and HTTP caching

**One URL per page** *(0.15.4)*: a `GET` / `HEAD` page request whose path is
not the page's canonical form gets a single `301` to it, query kept — no
trailing slash (except `/`), lower-case slugs, no `//`, and on multilingual
sites the lower-case language prefix plus the translated slug
(`/EN/O-Nas/` → `/en/about-us`). Missing and hidden pages stay 404 / 410;
`/media`, `/thumb`, the admin, actions and plugin routes are left alone;
`/page.html` and `/index.php` are not aliases (404).

**Cacheable public pages** *(0.15.5)*: the PHP session starts only when
something needs it — a session cookie, the admin, member sign-in routes,
unsafe methods, site actions, or a template printing a CSRF token
(`csrf.name` / `csrf.value`). Anonymous page views get no cookie,
`Cache-Control: public, max-age=0, must-revalidate`, `Vary: Cookie`,
`Last-Modified` (the page, everything the render read, templates, the last
cache flush) and a `304` on `If-Modified-Since`. Form pages and signed-in
visitors get `private, no-store`. `'httpCache' => false` in
`site/config.php` sends `no-cache` instead. A layout that prints the CSRF
token on every page (a sign-out form) should wrap it in
`{% if visitor.authenticated %}`.

Reference: [docs/routing.md](docs/routing.md).

## Content index

Listings (menus, `child_pages()`, `collection()`, `options_from`, the admin
tree) read a compiled index in `writable/cache/content-index.php` instead of
parsing every content file per request — tens of times faster on sites with
thousands of pages or items. Files stay the source of truth. By default
(`'index' => ['check' => 'mtime']`) content edited by hand is picked up on
the next request; `'check' => 'version'` skips the per-request `stat` walk
and needs `php vendor/bin/console cache:clear` after edits outside the
admin (deploys). Reference: [docs/content-index.md](docs/content-index.md).

## Content queries and relations

*(0.18)* `pages({parent, template, where, sort, limit, page})` and
`collection(name, {where, sort, limit, page})` filter, sort and page live
content over the content index (no file reads) and return an iterable
result with `total`, `page`, `pageCount`, `hasNext`:

```twig
{% set posts = pages({parent: '/blog', template: 'article', where: {category: 'news'},
                      sort: '-publishedat', limit: 10, page: query.page ?? 1}) %}
{% for p in posts %}<a href="{{ url(p) }}">{{ p.title }}</a>{% endfor %}
```

Reverse relations of `select` fields with `options_from` (page fields, item
fields, block fields, selects in lists) are kept in
`writable/cache/relations.sqlite`: `referrers(item)` lists the live pages
and items that point at a page or item ("articles by this author", "what
links here"); `references: item` does the same as a query filter. The admin
edit forms show a **Used by** card and warn before deleting something that
is used. Reference: [docs/content-query.md](docs/content-query.md).

## Search

Full-text search over pages and collection items (SQLite FTS5 in
`writable/cache/search.sqlite`, kept in step with the content index):
`search(query.q, {limit, offset})` in templates — live pages in the current
language, members-only pages only for signed-in visitors, items of
collections with `search: true` — and **⌘K / Ctrl+K** in the admin (every
page and item, drafts and translations included). Diacritics-insensitive,
every word a prefix. `php vendor/bin/console search:rebuild` builds it
ahead (deploys, large sites). *(0.17.1)* `'search' => ['log' => true]`
counts what visitors search for (words only, no visitor data) — **Tools →
Search log** shows top queries and those without results. Reference:
[docs/search.md](docs/search.md).

## Unsaved changes

*(≥ 0.63)* The page and collection-item forms ask before unsaved text is
left behind (closing the tab, a link, another language tab), and check the
sign-in before they save: an editor who was signed out meanwhile signs in in a
new tab and saves the same form. A form opened by one account is never saved
under another. Reference: [docs/admin-access.md](docs/admin-access.md)
"Signed out while editing".

## Edit conflicts

*(0.15.7)* The page and collection-item edit forms carry the version of the
content file they opened (`base_version`). If the file changed in the
meantime — another editor, a site task, an import, a `git pull` — the save
is refused with `409`: the form comes back with the editor's input and
offers **Overwrite with my version** or **Reload**. On a translation tab only
the translation file counts. Requests without `base_version` (scripts) save
as before.

*(0.44.1)* The same guard covers the rest of the editing:

- **Delete** on an edit form (page, item, translation) is refused when the
  file changed since the form opened — the form comes back with the current
  content and a notice. The tree's and item list's delete buttons are not
  checked.
- **Drag & drop** in the page tree and stream records: a drop that would
  move or re-sort a page changed (or moved away) since the list loaded
  changes nothing; the list reloads with a notice.
- **A page moved or renamed while it was open:** its save comes back at the
  new address with the editor's input and a "moved from … to …" notice
  instead of *Not found*; a collection item renamed meanwhile does the same.
  Admin moves and renames are kept for 30 days in `writable/page-moves.json`
  (safe to delete).
- **A slug that is already taken** — by a page at the same level or an item of
  the same collection — is refused with `422`: nothing is saved or renamed,
  the form keeps the input and says so.

*(≥ 0.61)* The conflict notice also shows what the other person changed (from the
[content history](docs/content-history.md)), or how your form differs from the
saved text.

## Content history

*(≥ 0.61)* Every save that changes the text of a page or a collection item keeps
the version it replaced. **History** on the edit form lists the versions with
author and time, shows what each would change and restores it; the restore can
be undone the same way. Status, dates, address, template and order are never
restored. A save that changes nothing makes no version.

On by default, 20 versions per entry and language:

```php
'history' => ['keep' => 20],   // site/config.php; false = off
```

The versions are in `writable/history/` — back it up with `site/content/`. Images
have no history, and deleting a page deletes its versions.
Reference: [docs/content-history.md](docs/content-history.md).

## Page visibility

Publication and listing are separate (station0 ≥ 0.9, full reference in
[docs/visibility.md](docs/visibility.md)):

```
Status: published          # draft | pending (≥ 0.52, in review) | published | archived (legacy: Published: true|false)
PublishAt: 2026-06-01 09:00
ExpireAt: 2026-09-30 23:59 # archived / expired → 410 Gone
Listing: nav-hidden        # listed | nav-hidden | unlisted
Cascade: false             # when not live, keep the subpages live
---
```

A page is live only when its parents are (homepage excluded). Menus use
`nav_pages()` / `top_level_pages()`, listings `child_pages()`.

Children are ordered by the parent's `ChildOrder:` (`date-desc` · `date-asc`
· `title-asc` · `title-desc` · `custom`). Streams default to newest first,
other pages to `custom` (`Sort:`, then title). The stream panel in the admin
shows the mode (set in the stream page, not in the admin). Editors can flip
a date or title list's direction for their own view, and only `custom` can be
dragged. The panel shows one page of records with filters by state,
template, select fields and title, so large streams stay light. Templates override it
with `child_pages(page.urlPath, order: 'title-asc')`. Reference:
[docs/ordering.md](docs/ordering.md). Signed-in
editors preview non-live pages with a "not public" bar. Set `timezone` in
`site/config.php`; dates are stored in it.

**Deleting a page** *(≥ 0.56)* removes its folder with everything in it —
translations, files and every sub-page (the confirm says how many go).
Before 0.56 the sub-pages stayed on disk, unreachable:
`php vendor/bin/console pages:orphans` lists them, `--delete` removes them
(exit 1 while there are any).

## Pasting from Word, Google Docs and web pages

Text pasted into a `text` block or a collection item body is cleaned on the
way in: headings, bold / italic, lists (Word's too), links, tables, quotes
and code stay; styles, Office and Google Docs markup, `&nbsp;` runs and
tracking parameters go. Pasted `data:` images are uploaded next to the page
where the editor takes images (a text block with `textBlock: {images: true}`,
a markdown field with `images: true` — *Images in text blocks*); elsewhere
they are left out with a notice. Images Word can't hand over get a notice;
remote images (Google Docs' expire) can be imported with a button in the
notice *(≥ 0.45, `'admin' => ['pasteImport' => false]` turns it off)*. An
article pasted into an empty text block can be split into text and image
blocks — the image block type says so with `paste: images` in its
`schema.yaml` *(≥ 0.45)*. Plain-text
paste (Cmd/Ctrl + Shift + V) is unchanged. Details:
[docs/editor-paste.md](docs/editor-paste.md). Pictures already stored with the
page may be moved between its texts by cut and paste, also where the text takes
no new images *(≥ 0.63)*.

## Media & uploads

Uploaded assets are stored **next to the page** they belong to:

```
site/content/pages/about/
  page.txt
  team-photo.jpg          ← uploaded asset
```

Filenames are slugified on upload (`Team Photo.JPG` → `team-photo.jpg`) and
collisions resolve as `team-photo-2.jpg`, `-3`, … Allowed types: images
(jpg, png, gif, webp, svg — default max 8 MB, 20 MB with `media.shrink`) and files (pdf, Office, zip,
mp3, mp4, webm, mov … — default max 32 MB). Pages do not accept `.txt`
uploads, because a page's content file is the `.txt` in its folder; use
`.md` or `.pdf` instead.

**Limits per field** *(≥ 0.29)*: an `image` / `file` field can set its own
maximum and types, and the defaults are configurable:

```yaml
video: { type: file, label: Video, max_size: 45MB, accept: [mp4, webm] }
```

```php
'media' => ['maxImageSize' => '8MB', 'maxSize' => '32MB', 'chunkSize' => '8MB'],
```

The admin shows the limit under the field and refuses a larger file before
uploading. Large files (videos, archives — hundreds of MB) are sent in
chunks, so PHP's `upload_max_filesize` / `post_max_size` no longer cap
them; the web server must accept one chunk (nginx `client_max_body_size`).
Uploads show progress and can be cancelled. `/media` streams files and
answers `Range` requests, so videos seek. Details:
[docs/media.md](docs/media.md).

**Shrinking uploads** *(≥ 0.51, off by default)*: `'media' => ['shrink' =>
true]` (or `['maxWidth' => 2560, 'maxHeight' => 2560, 'quality' => 85]`)
shrinks uploaded JPEG / PNG / WebP images larger than the box **after**
the upload has answered — one at a time, same file name, format and mtime,
orientation applied, never upscaled, GIF / SVG untouched; anything that
fails keeps the original. Per field: `shrink: false` / `shrink: {maxWidth:
4000}`. With shrinking on and no `maxImageSize`, the image upload cap is
20 MB. Stored files: `php vendor/bin/console assets:shrink [--dry-run]`.
Details: [docs/media.md](docs/media.md#shrinking-uploaded-images-051).

**Image field** *(≥ 0.46)*: in the admin an `image` field is a drop zone
when empty; filled, it shows an uncropped preview with the file's size and
pixel dimensions, **Replace / Enlarge / Remove**, and *File not found* when
a typed name doesn't load. **Enlarge** opens the image at full size;
gallery rows have the same button and ← / → step through the gallery.
Content still stores the bare file name. See
[docs/media.md](docs/media.md#the-image-field-in-the-admin-046).

**Image defaults** *(0.49)*: a file's alt text, title, caption and
copyright can be stored once, per language, in a `_media.yaml` next to it
(edited in the **Enlarge** view). They fill empty fields where the file is
used (gallery `alt` / `caption` sub-fields, `hero_alt` next to `hero`), and
templates may fall back to them: `{% set m = img.src|image_meta(img) %}`.
See [docs/media.md](docs/media.md#image-defaults-per-file-_mediayaml-049).

SVG uploads are **sanitized**: scripts, `on*` handlers, `<foreignObject>` and
other embeds, links that are not `#fragment` or a raster `data:image/…`, and
external `url()` / `@import` are removed before the file is stored. A file
that is not a valid SVG, or declares entities in a DOCTYPE, is rejected.
`/media` serves SVG inline under a sandbox CSP. To clean SVGs stored before
this (or copied in by hand), run `php vendor/bin/console assets:sanitize-svg
[--dry-run]`.

In stored content, asset references are **page-relative** — bare filenames:

```yaml
- type: gallery
  images:
    - src: team-photo.jpg
      alt: The team
```

At render time, the bare filename is resolved against the current page
(`/media/about/team-photo.jpg`). Move or rename the page directory and the
references still work — they were never absolute.

To migrate any older absolute `/media/{path}/file.ext` references in stored
pages to the new bare-filename form (**deprecated**, removed in the next minor
release — run it once before that update; pages in the default language only,
and unconverted references keep working until the page moves):

```bash
php vendor/bin/console assets:relink           # apply
php vendor/bin/console assets:relink --dry-run # preview
```

Public asset URLs follow the page URL: `/media/{page-path}/{filename}`.
The root page uses `/media/~/{filename}`.

### Thumbnails

Resize images in templates with the `thumb` filter. It takes the resolved
`/media/...` URL and returns a URL to a smaller copy; the copy is generated with
GD on first request and cached in `writable/cache/thumbs/`.

```twig
<img src="{{ image.src|thumb(600) }}"                         {# max width 600 px #}
     srcset="{{ image.src|thumb_srcset([400, 800, 1200]) }}"
     sizes="(min-width: 900px) 33vw, 100vw" loading="lazy" alt="">
{{ hero|thumb(0, 400) }}                                       {# max height 400 px #}
{{ photo|thumb(300, 300) }}                                    {# fit inside the box #}
{{ photo|thumb(300, 300, 'cover') }}                           {# crop to fill the box #}
{{ photo|thumb(600, format='webp') }}                          {# convert to WebP #}
```

- Images are never upscaled. External URLs, SVG, GIF, documents, missing files
  and sizes that are not smaller than the original come back unchanged, so the
  filter is safe to apply everywhere. Without `ext-gd` it returns the original.
- JPEG, PNG (with transparency) and WebP keep their format. EXIF rotation of
  phone photos is applied (needs `ext-exif`); EXIF metadata such as GPS is
  dropped from the thumbnail.
- URLs are signed (`/thumb/600x0/{signature}/{page-path}/{file}`) so nobody can
  request arbitrary sizes. The signing key is created in `writable/thumbs.key`
  (override with `'thumbs' => ['secret' => ...]` in `site/config.php`).
  Replacing the source image changes the URL.
- Markdown images in text blocks are thumbnailed automatically: `src` is capped
  at 1200 px with a 2x candidate in `srcset`, plus `loading="lazy"`.
- The admin shows thumbnails, not originals: 160 px squares in list rows and
  collection lists; an `image` field an uncropped preview (≤ 480 px) with the
  file's size and pixel dimensions *(≥ 0.46)*.

Optional settings in `site/config.php`:

```php
'thumbs' => [
    'format'   => 'webp', // convert all thumbnails to WebP ('original' per call keeps the format)
    'markdown' => 1200,   // max width of markdown images; 0 = leave them alone
    'static'   => true,   // write thumbnails to public/thumb/ so the web server serves them
    'secret'   => '…',    // signing key; default: generated into writable/thumbs.key
],
```

With `static`, each thumbnail is written to the path of its own URL under
`public/thumb/`, so after the first request the web server sends the file
without starting PHP (the stock `.htaccess`, nginx `try_files $uri …` and
`php -S … public/index.php` all serve existing files first). A copy stays
reachable after its source image is deleted until `thumbs:clear`.

```bash
php vendor/bin/console thumbs:warm   # pre-generate thumbnails of all published pages (server must run)
php vendor/bin/console thumbs:clear  # delete generated thumbnails
```

## Per-template block restrictions

A template can restrict which block types its pages may use, and pre-seed a new
page with starter blocks. Drop an optional manifest beside the template file:

```
site/templates/gallery.twig         ← the template
site/templates/gallery.blocks.yaml  ← its block manifest (optional)
```

```yaml
# site/templates/gallery.blocks.yaml
allowedBlocks:        # the "+ Add block" palette shows only these, in order
  - text
  - gallery
defaultBlocks:        # a NEW page of this template opens with these inserted
  - gallery
```

Both keys are optional and compose:

- **`allowedBlocks`** — restricts the editor palette. No declaration ⇒ all
  blocks are available (the default).
- **`defaultBlocks`** — pre-inserts blocks into **new** pages only, at their
  schema default field values. No declaration ⇒ a single empty `text` block.
  Pre-seeded blocks must be a subset of the allow-list.

Unknown block names are ignored, and an allow-list that filters down to nothing
falls back to the full palette. This mirrors how a page's `AllowedChildTemplates`
front-matter field restricts which child *templates* a page accepts — here it is
the block types inside a page that are restricted, keyed by template.

A stored block of a type the template does not offer, or that has no
`schema.yaml` on the site, is a locked part of the page form: it can be removed
but not edited, and saving keeps it unchanged. Keys of a block that its schema
does not declare are kept too.

### Template names for editors

`label:` in the manifest is the name editors see instead of the file name —
on the page form, in the page tree and stream records (also the filter and
the `template` column), in messages:

```yaml
# site/templates/blog-categories.blocks.yaml
label: Category overview
```

Without it the admin shows the file name. Only the display changes: content
files, `AllowedChildTemplates`, URLs and queries keep the template name.

**The page form asks only where there is a choice.** A new record in a stream
shows its place as text ("In News") and the template only when the stream
allows several; the heading says what is being made ("New Article in News").
*Add child* under an ordinary page fills in the parent, with *Change* to pick
another one. On an existing page both are text, with *Change* next to the
template when another one is allowed; a page is moved in the page tree.

A page whose stored template its parent does not allow (changed by hand, or
`AllowedChildTemplates` changed later) keeps it: the form names it in a warning
and a save is refused until an editor picks an allowed template or the parent
allows this one. A template without a `.twig` file is named too, but saves.

### Images in text blocks

*(≥ 0.43.1)* The built-in `text` block's editor has **no image button**,
and an image file dropped or pasted into it is ignored (clean paste leaves
images out with a notice). Pictures go in a **gallery block** or an `image`
field, which have alt text, captions and sizes. Images a text block already
holds keep rendering — only the editor changes.

To offer images in text blocks again (button, upload, drop, paste, as before
0.43.1), turn them on for one template in its manifest:

```yaml
# site/templates/article.blocks.yaml
textBlock:
  images: true
```

or for the whole site in `site/config.php` (a template's `textBlock` still
wins, so `images: false` there turns them off again):

```php
'textBlock' => ['images' => true],
```

`type: markdown` fields have their own switch, `images: true` on the field
(see *Rich-text fields*).

**Format and buttons of text blocks** *(≥ 0.48)* — the same `format:` and
`tools:` as a markdown field (see *Rich-text fields*), for a magazine that
needs neither tables, task lists nor code blocks:

```yaml
# site/templates/article.blocks.yaml
textBlock:
  tools: [heading, bold, italic, link, quote, ul, ol]
```

```php
// site/config.php — the site default
'textBlock' => ['tools' => ['heading', 'bold', 'italic', 'link', 'quote', 'ul', 'ol']],
```

The manifest wins over the config key by key (`format`, `tools`, `images`).
The text block's toolbar, its clean paste and the rendered page follow the
set; `image` also needs `images: true`. Without either, a text block keeps
the full toolbar.

### Inserting a block into a text block

*(≥ 0.59)* A text block's header has **Insert block**: the text splits at
the cursor and the block picked from the usual palette (the same
`allowedBlocks`) goes between the two parts — a picture, a video, a quote
in the middle of an article without cutting and pasting text. A dashed line
shows where the text splits:

- after the **line** of text that holds the cursor (in the WYSIWYG editor
  every line is its own paragraph; Enter starts a new one),
- after the whole **list, quote, table or code block** — the cursor never
  cuts Markdown apart,
- **before** the line or block when the cursor sits at its start.

No empty text block is left at either end: with the cursor at the very
start the block goes above the text, at the very end below it. *Text* in
the menu only splits the block in two. *Undo* in the notice under the new
block puts the text back together. The button is missing on a translation
whose block structure follows the default language, and when the template
does not allow text blocks.

### Layout block: blocks side by side (columns)

*(≥ 0.60)* The core block **Layout** (`type: columns`) puts other blocks
next to each other — a photo beside text, three feature boxes in a row. It
appears in the "+ Add block" palette only where the template lists it:

```yaml
# site/templates/topic.blocks.yaml
allowedBlocks: [text, columns, image, quote]
columns:                       # optional
  allowedBlocks: [text, image] # what a column takes (default: the palette, minus Layout)
  layouts: [1-1, 1-2, 2-1]     # offered layouts (default: all five)
```

Layouts: `1-1`, `1-2`, `2-1`, `1-1-1`, `1-1-1-1`. A column holds a list of
ordinary blocks, edited in place like on the page (one level only — no
layout inside a layout). Stored in the body:

```yaml
- type: columns
  layout: 1-2
  stack: reverse          # optional, two columns only: column 2 first on phones
  columns:
    - blocks:
        - type: image
          src: photo.jpg
    - blocks:
        - type: text
          body: Text beside the photo.
```

**The core ships no CSS for it.** Its default template
(`vendor/lexislav/station0/templates/blocks/columns.twig`) prints bare markup
— `<div class="columns columns--1-2 [columns--reverse]">` with one
`<div class="columns__col">` per column — and the site's CSS lays it out.
A site's own `site/templates/blocks/columns/template.twig` replaces it and
gets `block.layout`, `block.stack`, `layout` (`id`, `parts`, `count`) and
`columns` (`html`, `fraction`, `span12` for 12-column grids, `index`,
`empty`, `blocks`). A block inside a column gets `container` (`type`,
`layout`, `column`, `count`, `fraction`; `null` at top level), so its
template may render differently there.

**Image sizes in columns:** `block_sizes({wide: '…', full: '100vw'},
'(min-width: 720px) 672px, 100vw')` returns the `sizes` value for the
block's `size` at top level, and a column-wide value inside a column,
from config `"blocks" => ["contentWidth" => 1040, "gap" => 32,
"stackBelow" => 720, "edge" => 48]` (keep it in step with the site's CSS).
A field with `columns: false` (e.g. an image's `size`) is not offered in a
column and its stored value is ignored there. Text block images get
thumbnails no wider than their column.

A nested block of a type the template no longer allows in columns stays in
the file, shown in the admin as a locked placeholder, and is not rendered
(`<!-- block:<type> not supported in columns -->`). Search, relations
(*Used by*), required fields, the SEO plugin's Markdown / FAQ and
translations (`translate: false` fields, block structure) all see the
blocks inside columns. Collection items do not render layouts. Station0
before 0.60 renders a stored layout as `<!-- unknown block type: columns -->`.

### Block types you delete

When `site/templates/blocks/<type>/` is gone, stored blocks of that type are
not shown on the site or found by search, and no save removes them. The page
form shows each as a locked **Unknown block**; an editor can remove it there
with ×. **Settings → Block types → Unknown blocks in content** (admins, ≥ 0.60.17) lists
them all with their data and removes a type from the pages and items you
select, in every language. This cannot be undone. Put the folder back instead
and the blocks show again. Contributors' pending revisions are not listed.

## Editor layout: tabs, side column, widths, instructions

The same manifest arranges the page form. All keys are optional:

```yaml
# site/templates/product.blocks.yaml
tabs:                       # content tabs, in this order (SEO & sharing is always last)
  content: { label: Description, blocks: true }   # blocks: true = the builder sits here
  details: { label: Details, fields: [specs, datasheet] }
fields:
  howto:
    type: info              # instructions for editors: Markdown, no input, never stored
    label: How to fill in a product
    text: Price and stock are in the **right column**.
  subtitle: { type: text, label: Subtitle, width: 2/3 }
  badge:    { type: text, label: Badge, width: 1/3 }
  price:    { type: number, label: Price, section: meta }   # right column
  accent:   { type: color, label: Accent, tab: details }
  teaser:   { type: text, label: Teaser, tab: seo }         # on the SEO & sharing tab
  perex:    { type: textarea, label: Perex, rows: 4 }       # fixed height (default: grows)
  specs:    { type: list, label: Specifications, item: { label: { type: text } } }
  datasheet: { type: file, label: Datasheet }
```

- **Tabs:** a field goes to `section: meta` (the right column, under
  publication and address), else to its own `tab:`, else to the tab whose
  `fields:` lists it, else to the first tab. `tab: seo` puts it on the SEO &
  sharing tab. The builder sits on the first tab with `blocks: true`, else on
  the first tab. A tab with no fields and no builder is not shown. Without
  `tabs:` there is one *Content* tab, as before.
- **`width`** (`1/2`, `1/3`, `2/3`, `1/4`, `3/4`; default full) places fields
  side by side on a 12-column grid — in page fields, block schemas,
  collection schemas, plugin settings and task params. On list item
  sub-fields it is the share of the row. Below 760 px, and in the right
  column, every field takes the full row.
- **Textarea height:** a `textarea` field grows with its text (from three
  lines up), like the page builder's text blocks. `rows: N` (1–99) keeps it
  at a fixed height of N lines — it scrolls and can be resized by hand —
  e.g. for a perex that should look as short as it must be. Works in page
  fields, block schemas and collection schemas; the collection item body
  grows too.
- **`type: info`** shows `label` (optional heading) and `text` (Markdown) in
  the form. It is never posted, stored or given to templates; it works in
  page fields, block schemas and collection schemas.
- Block schemas may set `icon:` (inline `<svg>` or an emoji), shown in the
  "Add block" list and in the block's header.
- **Collections** take the same `tabs:`, `tab:` and `section: meta` in
  `_collection.yaml`; a tab holds the item's body with `body: true` (else
  the first tab). There is no SEO tab, so `seo` is an ordinary tab id there.

```yaml
# site/content/collections/products/_collection.yaml
tabs:
  main:  { label: Product, body: true }
  specs: { label: Specs, fields: [weight, size] }
fields:
  price: { type: number, label: Price, section: meta }
```

The page form's right column also lists the page's files (images and
documents next to the content file): open, copy the file name (what fields
and Markdown store), or upload more.

## Rich-text fields (`type: markdown`)

*(≥ 0.33)* A field that is edited like a `text` block of the page builder —
the same editor (WYSIWYG / Markdown, toolbar, clean paste from Word and
Google Docs; images only with `images: true` since 0.43) — but is a single field of
its own: a perex, a product story, the text of a block next to its other
fields. Works in page fields (`<template>.blocks.yaml`), block schemas and
`_collection.yaml`.

```yaml
fields:
  intro: { type: markdown, label: Intro, required: true }
```

- **Stored** as Markdown in the front matter (a YAML block), the same as a
  `textarea` — switching a `textarea` to `markdown` keeps the content.
  Images in the text are bare filenames next to the page / item.
- **In templates** the value is rendered HTML (page-local images resolved,
  thumbnails, raw HTML escaped — like text blocks): `{{ fields.intro }}`,
  `{{ block.intro }}`, `{{ page_fields(child).intro }}`. The Markdown is
  `{{ fields.intro.markdown }}` (and `page.extra.intro`). An empty field is
  `''`, so `{% if fields.intro %}` works. `{{ fields.intro|markdown }}` (the
  textarea way) still works: the filter returns rendered values unchanged.
- **Collections:** item fields stay raw in `item.extra` — print them with
  `{{ item.extra.story|markdown(item) }}` (with a format:
  `|markdown(item, 'inline')`, see below).
- **List rows** (`item:` sub-fields) *(≥ 0.44.2)* get the same editor,
  with the sub-field's `format:` / `images:`. Each row first shows a light
  preview of its text; the editor is built when the editor clicks or tabs
  into it, so a list of many rows stays quick. Rows keep their text when
  dragged, moved with the arrow keys or removed. A markdown sub-field
  without `width:` takes a row of its own. (Until 0.44.1 a plain textarea.)
  `textarea` sub-fields are multi-line (until 0.32 they were one-line
  inputs).
- **Line breaks:** Shift+Enter in the WYSIWYG mode, `\` at the line's end in
  Markdown *(≥ 0.60.9)*. In a table cell it is Enter, stored as `<br>` — the
  only HTML that is not escaped on the page *(≥ 0.60.13)*. Text blocks too.
- **Search** indexes the text without Markdown syntax; `required: true`
  counts an empty or whitespace-only text as missing.

**Allowed formatting** *(≥ 0.43)* — `format:` limits what the field
offers, for a perex or a caption that should not have headings or images:

```yaml
fields:
  perex: { type: markdown, label: Perex, format: inline }
```

| `format` | Toolbar | Images |
|---|---|---|
| `full` (default) | everything a text block has: text style (paragraph, heading 2–4 *(≥ 0.45.1)*), lists, quote, table, code, link | only with `images: true` |
| `basic` | bold, italic, strikethrough, inline code, quote, bullet / numbered list, indent, link | no |
| `inline` | bold, italic, strikethrough, inline code *(≥ 0.43.1)*, link (paragraphs and line breaks) | no |

**Single buttons** *(≥ 0.48)* — `tools:` keeps only the listed buttons of
the format, for a perex with bold, italic and link and nothing else:

```yaml
fields:
  perex: { type: markdown, label: Perex, format: inline, tools: [bold, italic, link] }
```

Names: `heading` (the text style menu), `bold`, `italic`, `strike`,
`code`, `quote`, `ul`, `ol`, `task`, `indent`, `outdent`, `table`, `link`,
`codeblock`, `hr`, `image`. The list **narrows the format, never widens
it** (`format: inline, tools: [heading]` has no text style menu), unknown
names are ignored, and an empty or all-unknown list means no option. Toolbar
groups left empty disappear with their separator. `image` also needs
`images: true`.

Rendering and clean paste follow the same set, so markup the toolbar
doesn't offer never shows up on the site: `~~gone~~` renders as `gone`,
`` `code` `` as plain `code`, an unlisted list kind or quote is unwrapped,
headings, code blocks and table rows become paragraphs, rules and task-list
boxes go — and with `tools:`, stored images render only when `image` is
listed. The stored Markdown is never changed. Collection items:
`{{ item.extra.perex|markdown(item, 'inline', ['bold', 'italic', 'link']) }}`.
The `text` block takes the same choice in `textBlock:` (see *Images in
text blocks*).

**Images are off by default** *(≥ 0.43)*: a picture is better placed in an
`image` field or a gallery block, which have alt text, captions and sizes.
To keep the image button (upload, drop and paste of images into the text,
as in 0.33–0.42), set `images: true` on a `full` field:

```yaml
story: { type: markdown, label: Story, images: true }
```

**One editor** *(≥ 0.45.1)*: text blocks and `markdown` fields are the same
editor (`admin/assets/markdown-field.js`), so their toolbars look and work
alike. Headings come from a *text style* menu — Paragraph, Heading 2,
Heading 3, Heading 4, each shown in its style with its Markdown marker
(`##`) — not from a single button; there is no Heading 1, which is the
page title. The menu is keyboard-accessible (↓ opens it, arrows move,
Esc closes). Pages written with `# Heading` keep it; the menu shows such a
line as "Heading 1".

Images already stored in a `full` field are still rendered without it —
only the editor stops adding them. Without images an image file dropped or
pasted into the editor is ignored.
Clean paste keeps only what the format allows: a pasted heading arrives as
a paragraph, images are left out with a notice. The rendered HTML follows
the format as well, whatever the stored Markdown holds (written by hand, by
a task, typed in the Markdown tab or saved before the option was set):
headings, list items, quotes, code blocks and table rows become paragraphs,
and images, rules and task-list boxes are left out
(in `basic` / `inline`; `full` renders everything, images included).
No text is lost and the stored Markdown is never changed — `.markdown`
still returns it as written. Collection items are printed with the filter,
which does not read the schema: pass the format there,
`{{ item.extra.story|markdown(item, 'inline') }}` (or
`|markdown(format: 'inline')`). An unknown value means `full`.

## Typography

*(≥ 0.32)* `'typography' => true` in `site/config.php` (or `'cs'`, a list,
or per language) gives rendered Markdown the language's quotes,
non-breaking spaces and dashes; `|typo` does the same for plain strings
(titles, fields). Output only — stored text never changes. *(≥ 0.55)* Off
for some text: `typography: false` on a `markdown` field (also list
sub-fields), `textBlock: {typography: false}` in a template manifest or the
config, `{{ x|markdown(typography: false) }}` for one call. See
[docs/typography.md](docs/typography.md).

## Field schemas: dict or list

`fields:` in a page manifest (`<template>.blocks.yaml`), a block's
`schema.yaml` and `_collection.yaml`, the `item:` of a `list` field and a
task's `params` are normally a **dict** keyed by field name. A **list** of
fields with a `name` each means the same:

```yaml
fields:                                       # dict (used throughout the docs)
  subtitle: { type: text, label: Subtitle }
  price:    { type: number, label: Price }
```

```yaml
fields:                                       # list
  - { name: subtitle, type: text, label: Subtitle }
  - { name: price, type: number, label: Price }
```

Both keep the written order. Give every entry of a list its `name`.

## Required fields

*(≥ 0.19)* `required: true` makes a field mandatory — in page fields
(`<template>.blocks.yaml`), block schemas and `_collection.yaml`:

```yaml
fields:
  summary: { type: textarea, label: Summary, required: true }
  rights:  { type: boolean, label: Photo rights cleared, required: true }   # must be checked
  sources:
    type: list
    min: 1                                    # at least one row (required: true = min: 1)
    item:
      title: { type: text, label: Title, required: true }   # in every row
```

Checked only when the page / item is saved as **Published** (scheduled
too): drafts and archived entries may stay incomplete. The admin marks the
fields with `*`, the browser stops a publishing save on an empty one, and
the server answers a save that misses something with 422 and a list of the
gaps (block, row, sub-field). On a translation tab, `translate: false`
fields are checked in the default language only. Published content that
predates a required field: `php vendor/bin/console fields:check
[--template=a,b] [--collection=c]` *(≥ 0.19.1)*. Details:
[docs/required-fields.md](docs/required-fields.md).

## Select options from a collection

A `select` field — in a block schema, in a list item, or in a collection
schema — can take its options from a collection instead of a static list:

```yaml
# site/templates/blocks/route/schema.yaml
label: Route
fields:
  from:
    type: select
    label: From
    options_from: collection:points   # one option per published item
    group_by: river                   # optional: item field → <optgroup>
    sort_by: -km                      # optional: item field, "-" = descending
    option_label: "{title} (km {km})" # optional: {title}, {slug}, {<field>}
    placeholder: "— choose a point —" # optional, defaults to "—"
```

The stored value is the item **slug**; resolve it in the block template with
`collection_item('points', block.from)`. Numeric sort values accept a decimal
comma (`318,5`); items without the field sort last. If a stored slug no longer
exists, the editor keeps it as a "(not found)" option instead of dropping it.

### Letting the editor pick the collection

`options_from: collections` offers the items of **every** collection (or
`collections:banners,shared-blocks` for just those, in that order), one
`<optgroup>` per collection. The stored value is `<collection>/<slug>`:

```twig
{% set item = collection_item(block.ref) %}   {# one-arg form: "banners/summer-sale" #}
{% if item %}{{ render_collection_item(item) }}{% endif %}
```

`{collection}` is available in `option_label` / `sort_by` next to the item fields.

## Picking several options (`multiple: true`)

A `select` with `multiple: true` lets the editor pick any number of options —
several categories, tags, sizes. The editor sees one field: the picked
options as chips (× removes one) and a "+ Add…" list with the rest. Chips
keep the order they were picked in; there are no rows and nothing to drag.

*(≥ 0.54)* "+ Add…" is a type-ahead field: typing filters the options
(case and diacritics don't matter — `cest` finds *Cestování*; labels that
start with the text come first; option groups stay as headings), ↓ / ↑ move
through the list, Enter adds, Esc closes it and Backspace in the empty field
removes the last chip. Screen readers hear the number of matches and every
added or removed chip. Without JavaScript it is a plain drop-down list.

```yaml
categories:
  type: select
  label: Categories
  multiple: true
  min: 1                              # optional: at least 1 to publish (required: true = 1)
  options_from: collection:categories # or options: / pages: / collections — as for any select
```

The value is a plain list of option values, stored as a YAML list:

```
Categories:
  - news
  - how-to
```

```twig
{% for slug in fields.categories %}
  {% set c = collection_item('categories', slug) %}
  {% if c %}<a href="{{ url('/blog/categories/' ~ c.slug) }}">{{ c.title }}</a>{% endif %}
{% endfor %}
```

It works in page fields, block schemas and collection schemas (not inside a
`list` item — a list is already "several"). Relations (`referrers()`, `pages({references,
via})`, the admin's "Used by"), `where: {categories: 'news'}` (matches any
value) and the stream records filter all read every value.

**Switching an existing field:** a field that used to be a single `select`,
or a `list` whose item had one `select` (the older way to pick several),
keeps its content — Station0 reads both old shapes as values and writes the
list on the next save. Templates then iterate values (`slug`) instead of rows
(`row.category`). Back from `multiple` to a single select reads the first value.

In a collection's computed title (`title: "{name} ({categories})"`) a
multiple select gives its values joined with ", " — the stored values
(`news, how-to`), not the option labels *(≥ 0.54)*.

## Select options from pages

Relations between pages ("article → related article") use `options_from: pages`:

```yaml
related:
  type: list
  label: Related articles
  item:
    page:
      type: select
      label: Article
      options_from: pages:/blog         # descendants of /blog; plain "pages" = all
      template: article                 # optional: string or list of templates
      sort_by: -date
      option_label: "{title} ({path})"
```

Only live pages are offered (unlisted ones included). The stored value is the page's URL path;
`page(value)` returns the page (or `null` if it is missing or not live):

```twig
{% for rel in fields.related %}
  {% set p = page(rel.page) %}
  {% if p %}<a href="{{ url(p) }}">{{ p.title }}</a> {{ page_fields(p).subtitle }}{% endif %}
{% endfor %}
```

Label/sort/group fields: `title`, `slug`, `path`, `template`, `sort`, `date`,
`parent`, `parent_title`, plus the page's own fields. Renaming or moving a page
does not rewrite references to it — the editor then shows the old path as
"(not found)".

Static `options` also accept richer forms now — `{value: label}` maps and
`[{value, label, group}]` entries — next to the plain string list.

## Computed collection titles

A collection can build each item's title from its fields instead of having
editors type it:

```yaml
# site/content/collections/people/_collection.yaml
label: People
title: "{name} {surname}"            # shorthand: input readonly
fields:
  name:    { type: text, label: Name }
  surname: { type: text, label: Surname }
```

```yaml
title:
  from: "{brand} – {model} ({year})" # any text around the placeholders is kept
  input: editable                    # readonly (default) | editable | hidden
```

- **Placeholders:** schema fields, `{slug}` and `{collection}`. When a field is
  empty, the separator next to it (`- – — , ; : | / ·`) and empty `()` / `[]`
  are dropped. `{brand} - {model}` without a model gives `Škoda`, not `Škoda -`.
- **`readonly`:** the title input fills itself while the editor types; a posted
  title is ignored. **`hidden`:** no title input, only a preview line.
- **`editable`:** the title follows the fields until the editor types their
  own; that title is then kept even when the fields change. Clearing it, or
  the "Use built title" button, makes it follow the fields again.
- The title is **stored** in the item's `Title:` on save (also when a site
  task saves the item), so `item.title`, lists, `option_label` and hooks work
  as before. The slug of a new item comes from the built title. If every
  referenced field is empty, the form refuses to save.
- `{field}` is the stored value: a select gives its slug / path, an image its
  filename, a boolean `true` / `false`.
- Existing items change on their next save, or all at once with
  `php vendor/bin/console collections:retitle [name…] [--dry-run]` (in
  `editable` mode only items without a title of their own).

## Collection item list

The admin list of a collection's items is one page of 25, 50 or 100 items,
with a search box and filters above it:

- **Search** finds text in the title or slug, ignoring case and diacritics
  (`caj` finds *Čajovna*).
- **Filters:** the item's own state (draft, in review, scheduled, published,
  expired, archived) and every `select` field of `_collection.yaml`, single or
  `multiple: true`. A select offers only the values the items have, with their
  number; one that could not narrow the list (every item has the same value) is
  left out.
- **Short collections stay quiet:** up to 10 items there is no search and no
  filter, and the pager appears only when there is more than one page.
- Everything is in the URL, so a view can be bookmarked or sent to a colleague:
  `?q=lamp&state=draft&f[category]=garden&sort=title&dir=asc&per=50&page=2`.
  Unknown values are ignored; changing a filter or the order starts at page 1.
- An item opened from a filtered list leads back to the same page of it after
  *Save*, *Delete* and *Cancel*.

Contributors get counts and filter values only of the items they may see.

## Collection list columns *(≥ 0.47)*

The admin list of a collection's items shows title, status and sort. A
`list:` key in `_collection.yaml` picks other columns and a default order:

```yaml
# site/content/collections/banners/_collection.yaml
label: Banners
fields:
  position: { type: select, label: Position, options: { top: Top bar, side: Sidebar } }
list:
  columns: [title, position, publishAt, expireAt, status]
  sort: -publishAt                 # "-" = descending; omitted = Sort, then title
```

- **Columns:** the collection's own fields, or the built-ins `title`,
  `slug`, `status`, `sort`, `publishAt`, `expireAt`, `updated` (case does
  not matter). `title` is always the first column. Unknown names and `info`
  fields are left out. A field named like a built-in (`status`) is the
  field.
- **Dict form** for one column: `{field: position, label: Placement,
  sortable: false, align: right}`.
- **Cells** follow the field type: a select shows its option labels (a
  stored value that is no longer an option is marked "not found"), dates
  the date and time, a boolean ✓, a colour a swatch, an image a thumbnail,
  a file its name, textarea / markdown the first 80 characters as plain
  text, a list its row count.
- **Sorting:** with `list:` every column header sorts (click again for
  the other direction, `?sort=position&dir=desc` in the URL). Empty values
  go last either way; selects sort by label, ties by title. Sorting only
  changes the view — it never writes `Sort:`. `sortable: false` turns it
  off for one column.
- Without `list:` the list stays as it was (no sort links).
- **Streams (≥ 0.50):** the same `list:` in the manifest of a stream's child
  template (`site/templates/article.blocks.yaml`) sets the columns of the
  stream's records panel; headers sort the whole stream in date / title
  streams (`?sort=category`, `-category` = descending), custom streams keep
  dragging and have no sort links. See `docs/ordering.md` → "Columns".

## Menu groups (admin menu tabs)

Collections and page subtrees can be grouped into their own tab in the admin
menu. For a collection, it is one key in its `_collection.yaml`:

```yaml
# site/content/collections/products/_collection.yaml
label: Products
group: Shop
```

Every collection with `group: Shop` moves out of the generic **Collections** tab
into a **Shop** tab. For pages, put `Group:` into the front matter of the page
that roots a section — the page and everything below it join the group:

```
# site/content/pages/downloads/page.txt
Title: Downloads
Group: Downloads
---
```

The **Downloads** tab then shows that subtree (drag & drop works as in the
Structure tree; a stream shows all its records). The pages stay in the
Structure tree too, marked with a group badge; grouped streams leave the
Streams tab. A nested page with its own `Group:` starts a separate group.
Pages and collections can share a group — `Group: Shop` on `/shop` and
`group: Shop` on the products collection make one tab with both. A group of a
single collection links straight to its items.

When a group needs more settings, declare it centrally (optional):

```yaml
# site/content/_groups.yaml
shop:                 # id — `group: shop` and `group: Shop` both match
  label: E-shop       # overrides the inline label
  icon: "🛒"          # text/emoji, or inline <svg …> markup
  roles: [editor]     # who may open its members; admins always may; omit = everyone
```

The old place, `site/content/collections/_groups.yaml`, is **deprecated**:
still read (with a warning in `app.log`, at most once a day), but not from the
next minor release on — move its groups to `site/content/_groups.yaml`.

Tabs follow the order of `_groups.yaml`, then inline-only groups alphabetically.
A central group without any member produces no tab. `roles` is enforced
server-side for collections and pages alike (≥ 0.26; before, it only hid the
tab for pages): forms, saves, deletes, moves, new sub-pages, uploads, previews
of non-live pages return 403 for users without the role, and the Structure
tree, stream records, the quick search and the group tab leave those pages and
collections out.

A single collection or page subtree can restrict itself on top of its group
(≥ 0.26) — `roles: [chief-editor]` in `_collection.yaml`, `Roles:
chief-editor` in a page's front matter (comma list, inherited by the
subtree; the homepage's own value is not inherited). Both must pass. So a
"Taxonomy" tab for editors can hold a "Rubrics" collection only chief editors
may open. Selects with `options_from` still offer such a collection's items
in other forms. Details: [docs/admin-access.md](docs/admin-access.md).

## Quick actions on the dashboard

A section gets its own *New …* card on the admin dashboard *(≥ 0.65)* when it
says what people add there: `NewLabel: New article` in the front matter of a
page (a stream), `new_label: New banner` in a `_collection.yaml`. The label may
be a map per admin language. Order, hidden cards and own links are set in
`site/content/_dashboard.yaml`:

```yaml
actions:              # exactly these cards, in this order
  - page: /articles
  - collection: banners
  - new-page
  - link: https://example.com/manual
    label: { cs: Příručka, en: Manual }
```

Everyone sees only the cards for what they may do.

Below the cards are boxes: *Waiting for review*, *Continue where you left off*,
*Coming up* and the widgets of plugins, such as *Most read* for one
section. `boxes:` in the same file orders,
resizes and hides them.

Admins can do all of this with *Adjust* on the dashboard, for everyone or per
role, and may let roles keep a version of their own. Details:
[docs/dashboard.md](docs/dashboard.md).

## Admin roles

| Role | May |
|---|---|
| `admin` | everything: site settings, plugin settings, tasks without `roles`, every account |
| `chief-editor` | what an editor may, plus **Users** (create and delete editors, chief editors, contributors and members — never admins; *reset 2FA* for them), clearing the search log, every kind of redirect rule (patterns, regex, force) and the 404 log's bulk actions |
| `editor` | content, collections, uploads, plugin pages and tasks for `editor` |
| `contributor` *(≥ 0.52)* | writes new pages and collection items as drafts and **submits them for review**; edits and deletes only own entries while not live, and *proposes changes* to own live ones *(≥ 0.57)*; never publishes, reorders or sees other people's drafts ([details](docs/admin-access.md#contributors-and-review--052)) |
| `member` | no admin — public-site sign-in only ([Members-only access](#members-only-access)) |

Roles form a ladder, `admin` ⊃ `chief-editor` ⊃ `editor` ⊃ `contributor`:
whatever is open to a role is open to the roles above it — `roles: [editor]`
on a task or a menu group, a plugin page for `editor`, and `admin.roles`
(`['admin', 'editor']` lets chief editors in too, but not contributors: a
site with its own list adds `contributor`). Code: `Station0\Support\Roles`.

**Review** *(≥ 0.52)*: a contributor's *Submit for review* sets `Status:
pending` (in review — never live); editors see it under *Waiting for review*
on the dashboard (count in the sidebar), get an e-mail, and *Publish* it or
*Return to author* with a note (e-mail to the author). Events
`page.submitted|approved|returned` (+ `collection.item.…`) for tasks.

**Proposed changes** *(≥ 0.57)*: a contributor's save of their own live (or
archived) entry is stored as a proposal next to it (`page.pending.txt`,
`page.pending.en.txt`, `item.pending.txt`); the live file stays until an
editor publishes it from the form's diff card (or returns / discards it).
Publishing is refused when the live file or the proposal changed meanwhile
(*Publish anyway*). Proposal files are never content (index, search,
relations, sitemap, `/media` skip them) — don't write them by hand or name a
template `pending`. Details:
[docs/admin-access.md → Pending revisions](docs/admin-access.md#pending-revisions--057).

**Users** *(≥ 0.68)*: a name in the list opens the account, where its name,
e-mail and role are changed and access is suspended and restored, or the
account deleted for good. A suspended account keeps its content but cannot sign
in anywhere. An admin can also sign in as another user, to see the
administration or the site as they do. Details:
[docs/admin-access.md → Managing accounts](docs/admin-access.md#managing-accounts--068).

**Users** can also mail an account a one-time link instead of handing out a
password *(≥ 0.28)*: "Send link" on the account's screen (admin accounts: set a new
password, 6 h; members: sign in on the site), and "Send an invitation
instead of setting a password" on the new-user form (72 h). A chief editor
never sends one to an admin. Details:
[docs/admin-access.md → Sending a user a link](docs/admin-access.md#sending-a-user-a-link--028).

**Two-factor sign-in** *(≥ 0.41)*: every admin account can add a code from
an authenticator app (TOTP) in *Your profile* — QR code, six one-time
recovery codes; the sign-in then asks for the code after the password.
Turning it on asks for the current password and a code *(≥ 0.42.1)*.
`'admin' => ['require2fa' => ['admin']]` (or `true`, or other roles) makes
it compulsory. A lost phone: a recovery code, *Turn off* on the account's screen
(admins; chief editors for accounts below admin) or
`console user:2fa-reset <user>`. A password reset never turns 2FA off.
*(≥ 0.42)* The secrets are stored encrypted (key: `TWO_FACTOR_KEY` in
`.env`, else `writable/2fa.key` — keep it with the site, apart from
database backups; a lost key leaves only the recovery codes), the profile
makes new recovery codes (password + code), and the account owner gets an
e-mail whenever 2FA is turned on or off or new codes are made. Changing the
password on the profile signs the account out on other devices.
*(≥ 0.44)* *Trust this device for 30 days* on the code step: that browser
then asks that account for the password only (`'admin' => ['trustDays' =>
30]`, 0 = off). A password change, 2FA off / reset or new recovery codes
end it; the profile lists trusted browsers with *Forget*.
Details: [docs/admin-access.md → Two-factor sign-in](docs/admin-access.md#two-factor-sign-in--041).

## Members-only access

Gate the whole public site (or parts of it) behind a sign-in — `site/config.php`:

```php
'access' => [
    'mode'      => 'members',       // 'public' (default) | 'members'
    'public'    => ['/'],           // always-public paths; `*` = prefix
    'redirect'  => '/',             // where anonymous visitors are sent
    'media'     => true,            // also gate /media + /thumb
    'loginPath' => '/login',        // member sign-in: password, e-mail link, new password, sign-out
    'rememberDays' => 365,          // "remember me" sign-in: days, renewed by visits (default)
    'sessionHours' => 12,           // without "remember me": hours at most, ends with the browser (default)
],
```

`Access: public` / `Access: members` in a page's front matter overrides the
mode for that page and its sub-pages — `Access: members` on `/blog` gates just
the blog on a public site, its media included. Anonymous visitors don't see
gated pages in `top_level_pages()`, `nav_pages()`, `child_pages()` or `page()`;
pass `includeGated=true` for a public teaser list. With `thumbs.static: true`,
thumbnails of gated media are kept out of `public/thumb/` and served through
PHP; run `console thumbs:clear` after gating a section that already has static
thumbnails. Templates get a `visitor` global
(`{% if visitor.authenticated %}…{{ visitor.label }}`) and an `access` global
with the sign-in paths. Member accounts have the `member` role
(`console user:create <user> <email> member`) and cannot enter the admin.
Provide `site/templates/login.twig` for a sign-in page in the site's design.
Accounts with two-factor sign-in can't sign in at `loginPath` *(≥ 0.41)*
(`login.error` = `two_factor`, no sign-in link is mailed) — they sign in
through the admin, which counts on the site as well.

**A member deletes their own account** *(≥ 0.68)*: a form posting
`confirm=1` and `password` (with the `csrf` fields) to `access.deletePath`
(`{loginPath}/delete`); within 20 minutes of signing in the password is not
needed, so a member without one follows a new sign-in link first. In your own
`login.twig` show it when `login.canDelete`, with the password field when
`login.deleteNeedsPassword`; copy it from the default
`admin/templates/member-login.twig`. New `login.notice`: `account_deleted`; new
`login.error`: `delete_password`, `delete_unconfirmed`, `delete_staff`,
`impersonated`. Everything about the account goes and the event `user.deleted`
lets your tasks erase what they keep about the person
(`'on' => ['user.deleted']`).

**A member changes their own e-mail address** *(≥ 0.68.2)*: a form posting
`email` and `password` (with the `csrf` fields) to `access.emailPath`
(`{loginPath}/email`); no password within 20 minutes of signing in, as above.
Nothing changes yet: the new address gets a link, valid for an hour, to a page
with a button that confirms the change (on any device, signed in or not). The
old address is then told about it. An address that already has an account gets
no link and the member the same answer, so nobody learns who has one. A new
password, a suspension or an address set by an admin cancels the change.

In your own `login.twig`, copy **both** parts from the default
`admin/templates/member-login.twig`: the form, shown when
`login.canChangeEmail` (password field when `login.emailNeedsPassword`), and the
confirmation, shown when `login.confirmEmail` (`email`, `selector`, `token`,
posted to `login.paths.emailConfirm`). New `login.notice`: `email_link_sent`,
`email_changed`; new `login.error`: `email_invalid`, `email_same`,
`email_password`, `email_staff`, `email_link_invalid`. The mails can be your own
like the sign-in link's: `emails/email-change.twig` (`url`, `minutes`, `email`,
`member`, `site`) and `emails/email-changed.twig` (`email` = the new one,
`member`, `site`), each with blocks `subject` and `body`.

## Site actions

`site/actions/<name>.php` adds a form handler or small endpoint to the site:

```php
return [
    'path'    => '/newsletter',
    'handler' => function (Station0\Service\ActionContext $ctx) {
        $ctx->state()->flash('thanks', true);   // {{ action_state('newsletter').thanks }}
        return $ctx->back();
    },
];
```

Forms post with the `csrf` fields. A handler can grant a time-limited guest
pass (`$ctx->visitor()->grantPass(...)`), e.g. after its own verification.

## Plugins (experimental)

Optional features are enabled per site in `site/config.php`. A plugin that
is not listed is never loaded.

```php
'plugins' => [
    'redirects' => ['log404' => true],          // bundled with station0
    \Acme\Station0Sitemap\Plugin::class => [],  // from a Composer package
],
```

A plugin can add routes, admin pages and menu tabs, middleware, content
event listeners, 404 handling, Twig functions, console commands, SQLite
tables, and panels and badges on pages and collection items. See
[docs/plugins.md](docs/plugins.md).

### Redirects (`'redirects' => []`)

The bundled redirect manager adds a 301 automatically when a page's slug
changes or the page moves, covering its whole subtree. It also answers
exact, pattern (`/blog/{year}/{slug}`, `/docs/{path*}`) and regex rules and
`410 Gone` from `site/content/_redirects.yaml`, and logs 404s. The admin
gets a Redirects tab, a 404 log, and a panel on each page listing the old
URLs that lead to it. Rules are consulted only on the 404 path, so pages
that exist pay nothing. Moving a page to another parent asks whether to add
the redirect *(≥ 0.28.1, `askOnMove`)*. Deleting a live page asks what its
address does *(≥ 0.53)*: redirect to the parent (one 301 for the subtree),
410 Gone, or keep a 404; rules that led to the page follow the choice
(options `askOnDelete`, `onDelete`: `parent` | `gone` | `keep`, also in
*Settings → Plugins*). See [docs/redirects.md](docs/redirects.md).

### SEO (`'seo' => [...]`)

Titles, meta description, canonical, Open Graph / X cards and `hreflang`
through `{{ head_tags() }}`; structured data (one JSON-LD `@graph`);
`/sitemap.xml`, `/robots.txt` with an AI crawler policy; `/llms.txt`,
`/llms-full.txt` and Markdown versions of pages (`/{path}.md`); optional
IndexNow pings on publish, rename, move, delete and scheduled changes
*(≥ 0.15.6)*. Editors get a "Search & sharing" section in the page form. Only
indexable pages (live, public, translated, not noindex) are ever listed or
submitted. See [docs/seo.md](docs/seo.md).

### Analytics (`'analytics' => []`)

Cookieless visitor statistics that need no consent banner: page views are
counted on the server from the page request (optionally also by a small
script for time on page), no IP or user agent is stored, and visitors are
told apart by a hash whose salt changes daily and is deleted. Bots,
prefetches, GPC / DNT and signed-in editors are left out. The admin gets
**Tools → Traffic** (periods with comparison, KPIs, pages, sources,
campaigns, devices, click-to-filter, CSV), a dashboard widget and a panel
on each page. Data lives in `writable/analytics.sqlite`. See
[docs/analytics.md](docs/analytics.md) (with privacy-policy texts).

### Feeds (`'feed' => []`)

*(≥ 0.58)* RSS 2.0 / Atom feeds: every live stream gets `<stream>/feed.xml`
(per language under its prefix), `/feed.xml` lists the newest entries of
all of them. Entries are what an anonymous visitor may see — live, listed,
never members-only — newest first, with summary (or full text), author and
image. `<link rel="alternate">` autodiscovery through `{{ head_tags() }}`,
Twig `feeds(page)`, ETag / 304. Own feeds (source, template, path, format)
in the options. See [docs/feed.md](docs/feed.md).

## Multilingual sites

`'languages' => ['cs' => […], 'en' => […]]` (two or more) turns it on: the
first language has no URL prefix, the others live under `/{code}`.
Translations are `page.en.txt` / `item.en.txt` next to the default file,
with their own status and dates and optional translated slugs; fields and
block fields marked `translate: false` are shared. Twig gets `lang`,
`languages`, `url()`, `translations(page)` and `t()`. In the admin,
translation tabs have *Show original* *(≥ 0.44.3)*: each translatable input
shows the default-language value under it, read-only. See
[docs/multilingual.md](docs/multilingual.md).

## E-mail

The site sends mail for password resets, sign-in links, invitations,
two-factor changes *(≥ 0.42)* and review notices *(≥ 0.52)*
(`mail` in `site/config.php`, `MAIL_*` in the skeleton's `.env`):

- **SMTP** when `mail.host` is set and not `localhost`, or `mail.username` is
  set. A username without a host is an error (nothing is sent).
- **PHP `mail()`** (the server's sendmail) otherwise — e.g. the skeleton's
  defaults or an empty `MAIL_HOST=`. There is no fallback: when a configured SMTP server fails, the
  mail fails (logged), it is not retried with `mail()`.
- **`transport: log`** (development): nothing is sent, every message goes to
  `writable/logs/mail.log`.

`mail.from` must be a valid address (`noreply@localhost` is refused, so no
mail leaves). **Settings → E-mail** (admins) shows which of these is in use
and sends a test e-mail to any address — the error and the SMTP
conversation (password hidden) are shown when it fails; at most 10 per hour
per account. The same from the command line:
`php vendor/bin/console mail:test <email>` (exit 1 on failure).

## CLI (via skeleton)

```bash
php vendor/bin/console user:create <username> <email> [role]   # role: admin | chief-editor | editor | contributor | member
php vendor/bin/console user:reset-password <email>
php vendor/bin/console user:2fa-reset <user|email|id>   # turn two-factor sign-in off (lost phone)
php vendor/bin/console user:suspend <user|email|id>     # no sign-in anywhere, nothing deleted
php vendor/bin/console user:restore <user|email|id>     # the suspended account may sign in again
php vendor/bin/console cache:clear              # also marks content as changed for the content index
php vendor/bin/console index:rebuild              # re-read every content file into the content index
php vendor/bin/console relations:rebuild          # re-read every content file into the relation store
php vendor/bin/console search:rebuild             # rebuild the full-text search index
php vendor/bin/console fields:check [--template=a,b] [--collection=c]   # published content missing required fields
php vendor/bin/console pages:orphans [--delete]   # sub-page folders left behind by deletes before 0.56
php vendor/bin/console sqlite:check [--days=7] [--since=…]  # are the databases sound? does WAL work on this storage? SQLite errors in app.log since the journal switch
php vendor/bin/console assets:relink [--dry-run]         # deprecated: absolute /media links → bare filenames
php vendor/bin/console assets:sanitize-svg [--dry-run]   # clean stored SVGs
php vendor/bin/console assets:shrink [--dry-run]         # shrink stored images (media.shrink, 0.51)
php vendor/bin/console thumbs:warm [baseUrl]      # pre-generate thumbnails (server must run)
php vendor/bin/console thumbs:clear
php vendor/bin/console collections:retitle [name…] [--dry-run]   # recompute computed titles
php vendor/bin/console mail:test <email>          # send a test e-mail with the site's mail settings
php vendor/bin/console task:list                  # site tasks (site/tasks/)
php vendor/bin/console task:run <name> [--param=value]
php vendor/bin/console plugins:list               # enabled plugins, their commands and migrations
php vendor/bin/console redirects:test <url>       # redirects plugin: also list|add|import|compile|404
php vendor/bin/console seo:sitemap                # seo plugin: also seo:robots, seo:llms [--full] [--lang=…]
php vendor/bin/console seo:indexnow [path…|--all] [--dry-run]   # submit URLs to IndexNow
php vendor/bin/console feed:list                  # feed plugin: also feed:show <path> [--lang=…]
php vendor/bin/console analytics:stats [--period=7d]   # analytics plugin: also rollup|export|purge
```

## Package structure

```
admin/templates/   Admin Twig templates
bin/console        CLI binary (exposed via composer bin)
config/roles.php   Role definitions
src/               PHP source (namespace Station0\)
src/Plugin/        Plugin API and bundled plugins
docs/              Reference docs (docs/*.md: admin access, content index / query, editor paste, media, multilingual,
                   ordering, required fields, routing, search, typography, visibility; plugins: redirects, seo, analytics, feed)
```

## License

MIT
