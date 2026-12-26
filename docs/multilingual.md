# Multilingual content

Station0 (≥ 0.11) can serve one content tree in several languages. Each
page keeps its folder, assets and sub-pages. A translation is one more file
next to the page's content file.

It covers **pages** (including translated slugs) and **collection items**
(since 0.12), with shared fields in page fields, collection schemas and
blocks (since 0.13).

## Turning it on

```php
// site/config.php
'languages' => [
    'cs' => ['label' => 'Čeština'],                     // first = default language
    'en' => ['label' => 'English', 'locale' => 'en_GB'],
],
'languageFallback' => '404',   // '404' (default) | 'content'
'languageDetect'   => false,   // true: send first visits of / to the browser's language (0.13)
```

- The **first** language is the default. It has no URL prefix: `/about`.
- Every other language is served under its code: `/en/about`, `/en` (home).
- Codes are 2–3 letters, optionally with a region (`pt-br`). A top-level page
  slug that equals a language code is shadowed by that language.
- If `languages` is missing, or lists only one language, the site behaves
  exactly as before.

`/cs/about` (the default code as a prefix) is an ordinary path and returns
404. The admin, `/media` and `/thumb` never take a prefix.

## Storage

```
site/content/pages/
  page.txt            ← home, default language
  page.en.txt         ← home, English
  about/
    page.txt
    page.en.txt
    team.jpg          ← shared by every language
```

A translation file is named after the content file: `<template>.<code>.txt`.
It holds the translated keys and its own body:

```
Title: About us
Slug: about-us
Subtitle: Who we are
Status: published
---
English body (markdown or block list)
```

When a page is read in English, `page.en.txt` is merged over `page.txt`:

- Keys in the translation win. Keys it doesn't have fall back to the default file.
- An empty translated body falls back to the default body. A body of `[]` (no
  blocks) is an empty page in that language: the admin stores it when an
  editor removes every block on the translation tab.
- **Structure keys always come from the default file:** `Template`, `Sort`,
  `AllowedChildTemplates`, `ChildOrder`, `NewLabel`, `Group`, `Listing`, `Cascade`
  and `Access`.
- **Shared page fields:** a template field with `translate: false` is read
  from the default file only. Use it for prices, images and similar values.

```yaml
# site/templates/product.blocks.yaml
fields:
  subtitle:
    type: text          # translated (default)
  price:
    type: number
    translate: false    # one value for every language
```

### Shared block fields *(0.13)*

A block's `schema.yaml` can mark fields `translate: false` too. A translated
body keeps its own block list; each block is matched to the default body's
block **at the same position and of the same type**, and then:

- a `translate: false` field comes from the default block;
- a `list` field whose item has `translate: false` subfields follows the
  default list — same items in the same order, shared subfields from the
  default item, the other subfields from the translated item at that
  position (or the default item when the translation has fewer items).

A body is a block list when its first element has a `type`. A later element
without one (written by hand) counts as the text block it renders as.

```yaml
# site/templates/blocks/gallery/schema.yaml
fields:
  title:   { type: text, label: Title }
  columns: { type: number, label: Columns, translate: false }
  images:
    type: list
    item:
      src: { type: image, label: Image, translate: false }   # one set of photos
      alt: { type: text, label: Alt text }                   # captions per language
```

A photo added to the gallery in the default language shows up in every
translation (with the default caption until it is translated). A block whose
type differs at that position, or that has no default counterpart, is used
as it is. Saving a translation does not store the shared values in it. In the
admin, shared fields of matched blocks are read-only on a translation tab, and
a list with shared subfields cannot get or lose items there. Collection item
bodies merge the same way (no block editor for them in the admin).

**The block structure follows the default language** *(0.19.2)*. Because
blocks are matched by position, a page whose default body has at least one
block with shared fields (`BlockMerge::locksStructure()`) keeps the default's
block order, count and types in every translation:

- On a translation tab the builder has no drag handle, no ↑ ↓ or remove
  buttons, no **Add block**, no **Insert block** *(0.59)* and no *Split
  into blocks* after a paste *(0.45)*; a hint under "Content blocks" says why.
  Blocks are added, removed and reordered on the default tab.
- Saving a translation re-aligns the posted body to the default structure
  (`BlockMerge::align()`): for each default block, in order, the first unused
  translated block of the same type, else a copy of the default block
  (default text, as in a new translation). Extra blocks are dropped (kept at
  the end when either list has an element without a `type`, or when their type
  no longer exists on the site); a Markdown body
  counts as one text block. A body posted from the form passes unchanged.
- A translation stored out of step (before this rule, by hand, or after
  blocks were added to the default) opens re-aligned, with a notice, and Save
  enabled — check the text and save.

Pages whose blocks have no shared fields are not locked: their translations
may have their own blocks.

**Layout block** *(0.60)*: a `columns` block's `layout` and `stack` always
come from the default body. The blocks inside each column are matched to
the default's by position and type like top-level blocks, so their
`translate: false` fields are shared, and a shared field inside a column
locks the structure as well. On a locked page `BlockMerge::align()` aligns
each column's blocks to the default's too.

A translation file is never a page of its own. A folder that holds only
`page.en.txt` is not a page. A translation file is never served from `/media`.
Neither is a pending revision (`page.pending.txt`, `page.pending.en.txt`,
*0.57*): the content index, search, relations and `/media` skip it.

## Translated slugs

`Slug:` in a translation file gives the page its own URL segment in that
language. With `o-nas/page.en.txt` holding `Slug: about-us`, the English
page is `/en/about-us`. A translation without `Slug:` uses the folder name.

- Lookup goes segment by segment. At each level a translated slug wins,
  else the folder of that name. `/en/about-us/historie` works while
  `historie` has no English slug of its own.
- **The folder path stays the page's identity.** `page.urlPath`, `page()`,
  `Access:` inheritance, `access.public` globs, `options_from: pages` values,
  `/media` URLs and language-neutral redirect rules all use folder paths.
  `LanguageMiddleware` resolves `/en/about-us` to `/o-nas` before routing,
  so routes, access rules and actions see the folder path.
- **The folder slug redirects.** `/en/o-nas` answers `301` → `/en/about-us`
  (query kept), so links made before the slug was set keep working. It is
  the same single hop that fixes case, trailing slashes and `//`
  (`/EN/O-Nas/` → `/en/about-us`, see [routing.md](routing.md)). Pages
  that are not live are not redirected: they return 404, so a hidden page
  doesn't reveal its slug.
- The default language has no translated slugs: its URLs are folder paths.
- Slugs are sanitized like folder names. Within one parent a slug must be
  unique per language: it can't match a sibling's folder or a sibling's
  slug in the same language. At the top level it can't be a language code.
  The admin refuses a clash (422). A hand-written duplicate goes to the first
  sibling in folder order.

## Visibility per translation

`Status`, `PublishAt`, `ExpireAt` and `PublishedAt` can differ per
translation. A translation without its own `Status` inherits the page's.
The admin always writes `Status` into a translation.

A page that exists in the default language but has **no translation file**:

| `languageFallback` | `/en/page` | in English listings, `translations()` |
|---|---|---|
| `404` (default) | 404 | left out |
| `content` | the default text (`page.translated` false) | included |

Translated sub-pages of an untranslated page still work. The parent acts
as structure: its status and `Access:` still apply to them.

Members-only access, inheritance and previews work the same in every
language, on unprefixed paths. A signed-in editor can preview a draft
translation at its URL.

## Language detection *(0.13)*

`'languageDetect' => true` sends a visitor who opens `/` to `/en` when
English is the best match of their browser's `Accept-Language` among the
site's languages. Only `/` (GET / HEAD), and only when:

- the best match is not the default language,
- the home page is live in that language (with `'404'` fallback: translated),
- the visit does not come from the site itself (`Referer` on the same host) —
  so a visitor who picks the default language in the switcher stays there.

The redirect is a 302 with `Vary: Accept-Language` and
`Cache-Control: private, no-store`; the home page itself also gets
`Vary: Accept-Language` while detection is on. Other URLs are never
redirected. The query string is kept (`/?utm=x` → `/en?utm=x`).
Off by default: a page cache or CDN in front of the site must honour `Vary`.

## Templates

| | |
|---|---|
| `lang` | current language code (`''` on a one-language site) — `<html lang="{{ lang }}">` |
| `languages` | `[{code, label, locale, default, url, current}]`, where `url` is each language's home |
| `url(page)` / `url('/o-nas')` | public URL in the current language, translated slugs included (`/en/about-us`). A path that isn't a page keeps its ancestors' slugs (`/o-nas/kontakt/send` → `/en/about-us/kontakt/send`), as does a page without a translation. Left as they are: external and relative URLs, `#…` / `?…`, paths that already have a prefix, `/media`, `/thumb` and the admin — so editor-entered links can go through `url()` too. `url(page, 'en')` picks the language |
| `translations(page)` | languages the page is live in: `[{code, label, locale, default, url, current}]` |
| `t('key', {name: …}, 'fallback')` | site strings, see below |
| `page.lang`, `page.translated`, `page.translations` | the page's language, whether a translation exists, and its language codes |
| `page.publicPath`, `page.translatedSlug` | unprefixed path with translated slugs (`/about-us/team`); the translation's own `Slug:` or null |

`page()`, `child_pages()`, `nav_pages()` and `top_level_pages()` return pages
in the current language. **Links must use `url()`.** `page.urlPath` is the
folder path that identifies the page in every language.

```twig
<html lang="{{ lang }}">
{% for l in translations(page) %}
  <link rel="alternate" hreflang="{{ l.code }}" href="{{ app.baseUrl ~ l.url }}">
{% endfor %}

<nav>
  {% for p in nav_pages() %}<a href="{{ url(p) }}">{{ p.title }}</a>{% endfor %}
</nav>

<ul class="switcher">
  {% for l in translations(page) %}
    <li><a href="{{ l.url }}" {% if l.current %}aria-current="true"{% endif %}>{{ l.label }}</a></li>
  {% endfor %}
</ul>
```

### Site strings

Interface text that isn't content goes in `site/lang/<code>.yaml`. Override
the directory with `paths.lang`.

```yaml
# site/lang/en.yaml
nav:
  menu: Menu
greeting: Hello {name}
```

`{{ t('nav.menu') }}` and `{{ t('greeting', {name: user}) }}` look up the
current language, then the default language, then the third argument, then
the key itself. A one-language site reads `site/lang/default.yaml`.

`t('…')` (a function) is separate from the admin's `t.key` global.

## Collections

Collection items translate the same way as pages:

```
site/content/collections/products/
  _collection.yaml
  chair/
    item.txt        ← default language
    item.en.txt     ← English: only what differs
    chair.jpg
```

- `item.en.txt` is merged over `item.txt`. Translated keys win; the rest
  comes from `item.txt`. An empty translated body keeps the default body.
- **Shared fields.** `Sort` and schema fields with `translate: false` are
  always read from `item.txt`. Use it for prices, images, numbers, selects:

  ```yaml
  # _collection.yaml
  fields:
    subtitle: { type: text, label: Subtitle }
    price:    { type: number, label: Price, translate: false }
    photo:    { type: image, label: Photo, translate: false }
  ```
- **Visibility per translation.** `Status`, `PublishAt` and `ExpireAt` in a
  translation apply to that language only; absent ⇒ inherited.
- **Fallback.** `languageFallback: '404'` (default): an untranslated item does
  not exist in that language — `collection()` leaves it out and
  `collection_item()` returns `null`. `'content'`: it shows the default text.
- **Computed title** (`title:` in `_collection.yaml`) is built per language
  from that language's fields, shared ones included. `editable` mode: a new
  translation whose title is left as the default one follows the pattern.
  `collections:retitle` recomputes every translation too.
- **Twig.** `collection()`, `collection_item()` and `render_collection_item()`
  read in the request's language — nothing to change in templates. Items
  carry `lang`, `translated`, `translations` (codes) and `translationFile`.
  `render_collection_item()` caches per language.
- **PHP** (site tasks, actions): `$task->collections()->in('en')` reads in
  English; `in('en', true)` keeps untranslated items with the default text.
  `save()` on an item read in another language writes its translation file;
  `deleteTranslation($item, 'en')` removes one. `$task->pages()->in('en')`
  does the same for pages. Tasks run from the console or the background
  worker start in the default language.
- `/media` never serves `item.txt` or `item.<code>.txt` (any case), and an
  upload never takes those names.
- Uploaded assets are shared by all languages (they live in the item folder).
- Collections have no URL, so there are no translated slugs.

## Admin

- The page edit form has **language tabs**. The default tab is the usual
  form. A translation tab (`?lang=en`) edits the title, metatitle, body,
  translatable page fields, display date, the translation's visibility and
  its **slug** (empty = the folder slug). Template, listing, cascade and
  `translate: false` fields stay on the default tab. With shared block fields
  the block structure stays there too (see "Shared block fields").
- An untranslated page opens with the default text and a notice. Saving it
  creates `page.en.txt`.
- **Delete translation** removes only that file (and its pending revision,
  a proposed change of the deleted text). Deleting the page removes
  every translation with it (and, since 0.56, its sub-pages).
- The page tree shows a badge per language. A dashed badge means not translated yet.
  A **filter** above the tree ("Not translated: English") shows only the
  pages missing that translation, with their ancestors dimmed for context
  (in the browser, remembered for the session).
- An untranslated tab already starts from the default text. On a translated
  tab, **Start from the default text** (`?from=default`) reloads the form with
  the default-language title, body and translatable fields; nothing changes
  until it is saved.
- **Show original** *(0.44.3)*: a button on every translation tab (pages
  and collection items) shows the default-language value under each
  translatable input — title, meta title, page fields, plugin fields
  (SEO description …), collection fields and body, and the fields of each
  block. Blocks are paired by position and type, like shared block fields:
  a block whose default counterpart at that index has another type shows
  none; list rows (gallery captions) are paired by index. `translate:
  false` fields show none (they are the same in every language). Markdown
  appears rendered, selects with their option labels. The references are
  read-only and never saved; the button's state is kept for the browser
  session.
- **Pending revisions** *(0.57)*: each language has its own proposal
  (`page.pending.en.txt`, `item.pending.en.txt`). A contributor's save on
  a live translation tab proposes a change to that language only; the
  reviewer publishes, returns or discards it per language. A contributor
  owns an entry only while every language version is a draft or in review
  ([admin-access.md → Pending revisions](admin-access.md#pending-revisions--057)).
- Select fields with `options_from: pages` / `collection(s)` label their
  options in the admin's language (`admin_locale`) when that is one of the
  site's languages; values and the offered pages / items don't change.
- **Collection items** get the same tabs (`/admin/collections/{name}/{slug}/edit?lang=en`).
  A translation tab edits the title, body, translatable fields and the
  translation's visibility. Slug, sort and `translate: false` fields stay on
  the default tab. **Delete translation** removes `item.en.txt` only. The
  item list shows a badge per language.

## Other parts of the system

- **Render cache.** Keys include the language and the translation's mtime.
- **Scheduling.** `VisibilityHorizon` watches the dates of every translation.
- **Redirects plugin.**
  - A rule without `lang` is language-neutral. It matches the folder path in
    every language: `/en/old` matches the rule for `/old`. A local target is
    a folder path; the visitor gets it in their language, translated slugs
    included (`/o-nas` → `/en/about-us`). External targets are left alone.
  - `lang: en` scopes a rule to English requests. Its `from` and `to` are
    public paths in that language (translated slugs, no prefix); the prefix
    is added to a local target. Such a rule can't be `force`. The admin rule
    form has a language select.
  - Renaming or moving a folder adds a neutral rule. It covers every
    language, because the folder moves with all its translations.
    Changing a translated slug adds a rule in that language:
    `/about-us/{path*}` → `/who-we-are/{path}` with `lang: en`.
  - The 404 log records the visited path with its prefix (`/en/x`), so misses
    per language stay apart. A rule created from such an entry gets `lang`.
  - The page panel and badges list the neutral rules that lead to the page
    and the `lang` rules of each language it is translated into (shown with
    the prefix, `/en/company`, and a language tag).
- **`thumbs:warm`** fetches every live page in every language.
- **Events / task hooks.** `page.saved` from a translation tab carries `lang`
  (and `translation_created`). Deleting a translation fires
  `page.translation.deleted` with `lang`. Collections: `collection.item.saved`
  with `lang` / `translation_created`, `collection.item.translation.deleted`
  with `lang`. An event about the default language carries no `lang`.
- **Site actions** can be posted to under a prefix (`/en/contact/send`).
  The language is then current for the handler. `$ctx->redirect('/contact')`
  goes to `/en/contact`, and `back()` keeps the referring URL. The request
  attributes are `station0.lang` and `station0.langPrefix`.
- **Members-only redirect.** An anonymous visitor of a gated `/en/…` page is
  sent to `access.redirect` in English (`/` → `/en`).
- All of these use `LanguageMiddleware::localize($request, $path)`. It leaves
  alone external URLs, paths that already carry a language prefix, and
  admin, `/media` and `/thumb`.

## Limits of this release

- Blocks are matched by position. On a page without shared block fields,
  reordering blocks in a translation pairs them with different default
  blocks; pages with shared block fields keep the default's structure (see
  "Shared block fields").
- `options_from: pages` stores folder paths (not public paths).
