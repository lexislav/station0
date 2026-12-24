# Media: uploads, limits, large files

Reference for page-local assets — what the admin accepts, how big it may
be, how large files get through, and how `/media` serves them. Thumbnails
are in the README ("Thumbnails"), SVG sanitizing in the README ("Media &
uploads").

## Where files live

Assets are stored next to the content file they belong to and referenced
by **bare filename** (`team.jpg`), so a page can move without breaking them:

```
site/content/pages/about/page.txt
site/content/pages/about/team.jpg      → /media/about/team.jpg
site/content/pages/home.txt + logo.svg → /media/~/logo.svg
site/content/collections/people/ada/portrait.jpg → /media/_collections/people/ada/portrait.jpg
```

The admin's text editor (text blocks, `type: markdown` fields) shows such a
picture from its `/media/…` address, but the text keeps the reference exactly as
it was typed, title and spelling included. The same rule as on the site says
what is a file of the page: anything without `://` that does not start with `/`
or `#`. A page that has not been saved yet has no folder, so a bare name shows as
a broken picture with its description there.

## The image field in the admin (0.46)

Every `image` field — page fields, block fields, plugin field sections,
collection items — is one widget (`@admin/_image_field.twig`,
`admin/assets/image-field.js`):

- **Empty:** a drop zone. Drop an image file on it, or click it (Enter /
  Space with the keyboard) to choose one. **Upload** does the same.
- **Filled:** an uncropped preview (`|thumb(480, 480)`), the stored file
  name (editable: type another name in the folder, `/media/…` or an
  external URL), the size and pixel dimensions, **Replace**, **Enlarge**,
  **Remove**. A name that does not load shows *File not found*.
- **Enlarge** (or a double click on the preview) opens the image at full
  size with its name, dimensions and size; Esc or a click outside closes
  it. In a gallery (a `list` with an `image` sub-field) every row thumbnail
  has the same button, and ← / → step through the list's images.

Uploads go through the same code as before (field limits, chunks, the
tray), and the stored value is still the bare file name. The upload JSON
also carries `preview`, `size`, `sizeLabel`, `width` and `height` for
images (`MediaService::imageInfo()`, Twig `image_info(url)`). A page or
item that has not been saved yet has no folder: uploads ask to save first.

Alt text and captions stay ordinary fields next to the image (per usage,
translatable). A file can also carry its own defaults — see below.

## Image defaults per file: `_media.yaml` (0.49)

A photo used on several pages needs its alt text, title, caption and
copyright written once. They go in one `_media.yaml` in the folder that
holds the file (the page folder or the collection item folder), keyed by
file name:

```yaml
team.jpg:
  alt: { cs: Tým ve studiu, en: The team in the studio }
  title: Náš tým
  caption: { cs: Jaro 2026, en: Spring 2026 }
  copyright: Foto Jan Novák
```

- Keys: `alt`, `title`, `caption`, `copyright`. A plain value holds for
  every language; a map holds one value per language code. A language
  without its own value gets nothing (an English page never gets Czech alt
  text). `copyright` is one value for all languages.
- **Editing:** open the image with **Enlarge** (any image field or gallery
  thumbnail). The panel next to it edits the file's defaults in the
  language of the form (the translation tab you are on) and saves them
  with **Save defaults**. Whoever may edit the page (or the collection)
  may edit its files' defaults. The file is written by the admin; you can
  also write it by hand.
- **The fields stay the source of truth.** Defaults never overwrite what a
  field holds. They fill **empty** fields of that usage: when a file is
  uploaded or its name typed into an image field, after **Save defaults**,
  and with **Fill empty fields** in the panel. The fields filled are, in a
  `list` row, the sub-fields named `alt`, `title`, `caption`, `copyright`;
  for a single image field `hero`, the fields `hero_alt`, `hero_title`,
  `hero_caption`, `hero_copyright` next to it. The editor still saves the
  page to keep them.
- **Templates** can fall back to the defaults where the stored value is
  empty — opt in, existing templates are unchanged:

  ```twig
  {% for img in block.images %}
    {% set m = img.src|image_meta(img) %}   {# img's own non-empty values win #}
    <figure>
      <img src="{{ img.src|thumb(800) }}" alt="{{ m.alt }}"{% if m.title %} title="{{ m.title }}"{% endif %}>
      {% if m.caption or m.copyright %}<figcaption>{{ m.caption }} {% if m.copyright %}<small>© {{ m.copyright }}</small>{% endif %}</figcaption>{% endif %}
    </figure>
  {% endfor %}
  ```

  `image_meta(src, own = {})` (function) / `src|image_meta(own)` (filter):
  `src` = the `/media/…` URL a template gets for an image field; the
  answer always has the four keys ('' when unset), in the current
  language. For a single field: `fields.hero|image_meta({alt: fields.hero_alt})`.
- The file moves, is renamed and deleted with its folder, is never served
  by `/media` and is not listed among the page's files. A broken
  `_media.yaml` is ignored (warning in `app.log`) and never overwritten by
  the admin.

## Types

- **Images:** jpg, png, gif, webp, svg — recognised by their content (the
  stored extension follows the detected type), SVG sanitized.
- **Files:** pdf, Office / OpenDocument, csv, txt, rtf, md, json, xml, zip,
  gz, tar, 7z, rar, mp3, wav, ogg, m4a, **mp4, m4v, mov, webm** — by
  extension (the extension is kept). Pages refuse `.txt` (the content file
  is the `.txt` in the folder); collection items accept it.

## Size limits

Site-wide, in `site/config.php` (sizes as `45MB`, `512KB`, `1.5GB` or
bytes; binary units — 1 MB = 1024 × 1024 bytes):

```php
'media' => [
    'maxImageSize' => '8MB',   // images (default 8 MB)
    'maxSize'      => '32MB',  // other files (default 32 MB)
    'chunkSize'    => '8MB',   // admin upload chunk (default 8 MB, see below)
],
```

These apply to every upload that does not name a field: images dropped or
pasted into the text editors (where they take images: a `type: markdown`
field only with `images: true` since 0.43, a text block only with
`textBlock: {images: true}` since 0.43.1, README → *Images in text
blocks*), the page **Files** card, and fields without
their own limit.

### Per field: `max_size`, `accept`

An `image` or `file` field may set its own limit and narrow the types — in
a block `schema.yaml`, a page manifest (`<template>.blocks.yaml` `fields`),
`_collection.yaml` (`image` / `file` fields), and on list `item:` sub-fields:

```yaml
fields:
  video:
    type: file
    label: Product video
    max_size: 45MB          # this field only; may be above or below the site default
    accept: [mp4, webm]     # or "mp4, webm"; extensions, with or without the dot
  gallery:
    type: list
    item:
      src: { type: image, label: Photo, max_size: 20MB, accept: [jpg, png] }
```

- `max_size` replaces the site-wide default for uploads **into that field**.
  It does not raise the limit anywhere else.
- `accept` lists extensions the field takes (`jpeg` = `jpg`). Entries that
  are not an allowed type at all are ignored; an `image` field only takes
  image types. With no usable entry left the field keeps its type's list.
- An `image` field refuses non-images on the server, not only in the picker.
- The admin shows the effective limit under each field ("Max. 45 MB ·
  .mp4, .webm"), sets the file picker's `accept`, and refuses a file that is
  too large or of the wrong type **before** uploading it.
- An empty `file` field with `accept:` shows its first accepted type as
  the placeholder (`file.mp4`) *(0.60)*; without `accept:` it shows
  `document.pdf`.

The server never trusts a size from the browser. An upload names its field
(`field` = `page.video`, `page.gallery.src`, `block.<type>.<field>[.<sub>]`,
`item.<field>`), and `Service\UploadRules` looks the field up in the schema
of the page's template / the block type / the collection. A field that does
not resolve — unknown name, a block type the page's template does not allow
(`allowedBlocks`, `blocks: false`), a plugin field section — gets the
site-wide defaults, never more. A block inside a Layout block's column
(0.60) posts the same `block.<type>.<field>` id; a type the manifest allows
only in columns (`columns: {allowedBlocks}`) resolves too.

Content saves do not check file sizes: a filename typed or copied into a
field is stored as it is. The limits guard what reaches the disk through
the admin.

## Shrinking uploaded images (0.51)

Off by default: an uploaded image is stored exactly as it arrived, and
visitors get small versions through `|thumb`. A site that would rather not
keep 24-megapixel originals (disk, backups, slow thumbnails on shared
hosting) turns shrinking on:

```php
'media' => [
    'shrink' => true,              // = the defaults below
    // or
    'shrink' => [
        'maxWidth'    => 2560,     // box the image must fit (px); 0 = no limit on that side
        'maxHeight'   => 2560,
        'quality'     => 85,       // JPEG
        'webpQuality' => 80,       // WebP
        'onlySmaller' => true,     // keep the result only when the file got smaller
        'maxPixels'   => 50000000, // larger sources are left alone (decoding cost)
    ],
],
```

What happens:

- **The upload is not affected.** The original is stored and answered as
  before (the admin shows its size and pixel dimensions); a small job file
  goes to `writable/cache/media-shrink/`. After the response
  (`fastcgi_finish_request` under PHP-FPM, else a flush) the same PHP
  process shrinks it.
- **One at a time.** The jobs run under one lock: ten photos dropped into a
  gallery are shrunk one after another by whichever request got the lock;
  the others just leave their job. Jobs left behind by a process that
  stopped (time limit, crash) are finished after the next admin page, or by
  `console assets:shrink`; a job that failed three times is dropped.
- **Only JPEG, PNG and WebP** larger than the box. GIF, SVG and animated
  PNG / WebP are never touched; an image within the box stays
  byte-for-byte the same. Never upscales. The aspect ratio is kept.
- **Same file name, same format, same modification time**: content stores
  the bare file name, so nothing in the content changes, and `|thumb` URLs
  (signed with the file's mtime) and cached pages keep working. The new
  file is written next to the old one (a dot file) and renamed over it.
- A JPEG's **EXIF orientation** is applied to the pixels (the file is
  upright afterwards); its **ICC colour profile** is kept. Other metadata
  (EXIF camera data, GPS, copyright tags) is not — keep credits in the
  image defaults (`_media.yaml`) or fields. PNG and WebP **transparency**
  is kept.
- **Failures never reach the editor.** A source above `maxPixels`, too
  large to decode within the memory limit (raised up to 512 MB, as for
  thumbnails), or broken stays as it is, with a line in
  `writable/logs/app.log` (`Image shrink: …`). A successful shrink logs its
  sizes at info level.
- **Upload cap:** with shrinking on and no `maxImageSize` set, the default
  image cap is **20 MB** instead of 8 MB (camera photos fit; the stored
  copy ends up small). An explicit `maxImageSize` always wins. The cap
  stays because a file is first stored whole, and a shrink that cannot
  decode it keeps it.

**Per field:** an `image` field may set `shrink:` — `false` keeps that
field's originals (a print-quality download), a map changes the box for
it (`shrink: {maxWidth: 4000}`), `true` turns shrinking on for that field
alone on a site that has it off. `file` fields are never shrunk, even when
they hold an image. Uploads without a field (text editor, paste, the
**Files** card) follow the site setting.

**WebP:** shrinking keeps the format. Converting to WebP would change the
file name after the upload has answered, while the editor's form (and
maybe other pages) already hold the old name. For WebP to visitors use
`'thumbs' => ['format' => 'webp']`: every `|thumb` is converted, the
originals stay as they are.

**Existing files:** `php vendor/bin/console assets:shrink --dry-run` lists
what would be shrunk (pages and collection items, site settings — not the
per-field ones), then without `--dry-run` it does it (and first finishes
any queued upload jobs). Same code, same lock as the background jobs.
The console does not know which field a stored file belongs to, so it
ignores per-field `shrink:` — files of a `shrink: false` field are shrunk
too if they are larger than the site box. Run it on sites without such
fields, or move those files aside first.

## Large files: chunked uploads

PHP refuses a request above `upload_max_filesize` / `post_max_size` (often
2 MB / 8 MB on shared hosting), and web servers cap request bodies (nginx
`client_max_body_size`, default **1 MB**). The admin therefore sends a file
larger than one chunk in pieces:

1. `admin/assets/upload.js` (`Station0Upload`) slices the file into chunks of
   `chunkSize` — the configured value, but never more than PHP accepts in one
   request (`UploadRules::chunkSize()` = min(`media.chunkSize`,
   `upload_max_filesize`, `post_max_size`) minus 64 kB for the other form
   fields, at least 256 kB).
2. Each chunk is a normal `POST {adminPath}/upload` (or `/upload-collection`)
   with the CSRF fields, the target (`pagePath` / `collectionName` +
   `itemSlug`, `field`) and `upload` (id, empty on the first), `offset`,
   `total`, `name`, file part `chunk`. Access (menu-group and own roles) is
   checked on **every** chunk.
3. The first chunk is refused at once when `total` is above the field's
   limit (413) or the disk lacks room for it (507). The server appends each
   chunk to `writable/cache/upload-chunks/<id>/data` (`Service\UploadChunks`);
   an upload belongs to the admin user and target that started it.
4. A chunk at the wrong offset gets 409 with the server's `received`; the
   browser continues from there. A dropped request is retried three times
   (1 s, 3 s, 9 s).
5. After the last chunk the assembled file goes through exactly the checks
   of a single upload (type sniffing, `accept`, size, `.txt`, SVG
   sanitizing, name collisions) and is moved next to the page. The chunk
   directory is removed whether it was stored or refused.

Every upload shows in a tray (bottom right) with progress and **Cancel**,
which aborts the request and removes the partial file on the server.
Leaving the page while an upload runs asks first. Uploads untouched for 24
hours are deleted when the next one starts.

A file up to one chunk goes in a single request, as before.

**Who may upload.** Whoever may edit the page or item (menu-group and own
roles). A contributor (0.52) uploads only into their own entries while every
language version is a draft or in review; since 0.57 also into their own
live entry, for a pending revision — the files stay unlinked until the
revision is published. Editing a file's image defaults (`_media.yaml`)
still needs edit rights on the entry.

### Web-server settings

Chunks keep every request below PHP's limits, so PHP needs no change. The
web server must accept one chunk:

- **nginx:** `client_max_body_size` ≥ the chunk size (e.g. `16m`), else the
  admin reports "The web server refused a request of …". Either raise it or
  set `media.chunkSize` below it (e.g. `'900KB'` behind the 1 MB default).
- **Apache:** `LimitRequestBody` (default 1 GB since 2.4.54 — fine).
- **PHP-FPM / proxies:** timeouts apply per chunk, not per file.
- **Disk:** the file exists twice for a moment (chunk directory, then its
  place next to the page — a rename when both are on one file system).

## Serving: `/media`

`AssetController` streams the file (`Support\FileRangeStream`) — nothing is
read into memory — with `Content-Length`, `ETag`, `Last-Modified`,
`Cache-Control: public, max-age=31536000, immutable`, `nosniff` and
`Accept-Ranges: bytes`:

- `Range: bytes=a-b`, `a-` or `-n` ⇒ **206** with `Content-Range` (video and
  audio seeking, resumed downloads); several ranges or a stale `If-Range`
  ⇒ the whole file (200); a range past the end ⇒ 416.
- Images, audio and video are inline (`<video src="{{ fields.video }}">`
  plays and seeks); other documents are `Content-Disposition: attachment`.
- Content files are never served: `page.txt`, translations
  (`page.en.txt`), `item.txt` / `item.<code>.txt` and pending revisions
  (`*.pending[.<code>].txt`, 0.57) answer 404.
- Members-only gating is unchanged: `/media` follows the page's access
  (`AccessPolicy::mediaRequiresMember()`).

For very large or very popular files let the web server send them directly
(they are plain files in `site/content/`), or put a CDN in front of
`/media`.
