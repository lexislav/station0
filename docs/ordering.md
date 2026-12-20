# Ordering child pages

Station0 orders the children of a page by its `ChildOrder:` front-matter
key. The order applies everywhere: the admin tree and stream panels,
`child_pages()`, `nav_pages()`, `top_level_pages()` and every other
listing.

```
Title: Blog
AllowedChildTemplates: article
ChildOrder: date-desc      # date-desc | date-asc | title-asc | title-desc | custom
---
```

| Mode | Children ordered by |
|---|---|
| `date-desc` | Date, newest first. **Default for a stream** (a page with `AllowedChildTemplates`). |
| `date-asc` | Date, oldest first. |
| `title-asc` | Title, A to Z. |
| `title-desc` | Title, Z to A. |
| `custom` | `Sort:` (pages without one last), then title. **Default for every other page**, the behaviour from before 0.18. Only this mode is dragged by hand. |

An unknown value counts as missing, so the parent gets its default.

## Rules

- **Date** = `PublishedAt`, else `PublishAt`, else `Updated`, else the content
  file's modification time. With both date modes, pages without any date go last.
- **Ties** break on title, then on the folder slug.
- **Titles** are compared in the language they are read in. Comparison is
  locale-aware with ext-intl, so in Czech `Č` comes after `C`. Multilingual
  sites use each language's `locale` (or its code). Single-language sites use
  `locale` in `site/config.php`, else `admin_locale`. Without intl the
  comparison is case-insensitive byte order.
- `ChildOrder` is a **structure key**, like `Sort`. It is always read from the
  default-language file, so a translation's value is ignored. A title order
  still sorts by the titles of the language being read.
- On the homepage, `ChildOrder` orders the top-level pages (the main menu).
- Ordering uses the front matter held in the content index. No page body or
  content file is read to sort.

## Admin

The order is part of the **stream's definition**: `ChildOrder:` sits in the
stream page's front matter next to `AllowedChildTemplates`, and the site
builder sets it. Editors can't change it in the admin, just as they can't
change `AllowedChildTemplates`.

- The records panel of a stream (Streams view and menu group views) shows
  the mode, e.g. *Order: Newest first*.
- **Direction toggle (admin view only).** A date or title order shows both
  directions as pills (*Newest first* / *Oldest first*, *A–Z* / *Z–A*). An
  editor can flip the list they see; the kind of order can't be changed.
  - The direction is a URL parameter (`dir=reversed`); the browser
    remembers the last choice per stream (`localStorage`
    `s0_streamDirection`) and reopens the stream in it. Nothing is saved:
    the stream's `ChildOrder:` and the site's order stay as defined.
  - The flipped order is computed by the server with the same rules
    (`PageOrder::reversed()`), so undated records and ties land where the
    other direction puts them. It is not a mirror of the list.
  - Custom streams have no toggle.
- The panel shows **one page of records** (25, `per=50|100`), rendered by the
  server; see [Stream records view](#stream-records-view).
- Records can be dragged **only when the stream says `ChildOrder: custom`**.
  In the other modes the drag handles are hidden, and `POST /pages/reorder`
  answers 409 for that parent.
- In custom mode, children without `Sort:` follow title order. The first drag
  writes `Sort:` 10, 20, 30… on every child; later drags write only the
  children whose `Sort:` changes.
- Dragging works **within the page shown**: the records on it swap among the
  positions they hold in the whole stream (`scope=window`), the rest stays
  put — also when the list is filtered. Each record shows its position; its
  **Move to position…** action (row menu) moves it anywhere, e.g. to another
  page (`place` + `position`).
- **Changes made meanwhile** *(≥ 0.44.1)*: each row carries its page's
  version. When a page the drop would move or re-sort changed since the
  list was loaded (or was already moved away), nothing is written:
  `POST /pages/reorder` answers 409 with `conflict` and the pages, and the
  list reloads with a notice.
- **Contributors** *(≥ 0.52)* can't drag, move or use *Move to position…*
  (403); the handles are hidden for them.
- In the structure tree, a list whose parent has a non-custom `ChildOrder`
  can still take pages dragged in from elsewhere (a move), but it can't be
  reordered by hand. The moved page lands in its computed place.

![Stream records newest first: direction pills, filters (title, state, template, category), light](images/child-order-date.png)
![ChildOrder: custom — drag handles and positions, dark](images/child-order-custom.png)

## Stream records view

`GET {adminPath}/pages?view=streams&stream=/blog` (and each stream of a menu
group, `/groups/{id}?stream=/blog`) renders one page of a stream's records on
the server (`Service\StreamRecords`). Everything comes from the content
index — front matter only, no content file is read — so a stream of
thousands of records is still a page of HTML. The Structure tree shows only a
glimpse of a stream (count, drafts, the first three records) and links here.
Its **Compact** view (switch above the tree, or key `V`; remembered by the
browser) leaves out the three records: a stream is one row, and its
`stream · N` badge links here.

Parameters, all kept in the URL (pager and filter form carry them):

| Parameter | Meaning |
|---|---|
| `state` | `draft` · `pending` (in review, ≥ 0.52) · `scheduled` · `live` · `expired` · `archived` — the record's own state (counts in the select) |
| `template` | a child template (offered when the records use more than one) |
| `q` | title / slug contains (case- and accent-insensitive) |
| `f[<field>]` | a `select` page field of the child templates (static `options` or `options_from`); for a `list` whose item has a select: any row |
| `dir` | `reversed` — the other direction of a date / title order |
| `per` | `25` (default) · `50` · `100` |
| `page` | 1-based; past the end ⇒ the last page |
| `sort` | a column of the child template's `list:` (below), `-key` = descending; not in custom streams |

In a menu group the parameters apply to the stream named by `stream=`; the
group's other streams show their first page.

### Columns (≥ 0.50)

By default a record row shows title, state, template and updated date. A
`list:` in the manifest of the stream's **child template** picks the
columns instead — the same key and format as the collection item list
(`_collection.yaml`, see the README "Collection list columns"):

```yaml
# site/templates/article.blocks.yaml
fields:
  category: { type: select, label: Category, options_from: collection:categories }
list:
  columns: [title, category, publishedAt, status]
```

- **Columns:** the child templates' page fields, or the built-ins `title`,
  `slug`, `status`, `sort`, `publishAt`, `expireAt`, `updated`, plus for
  pages `template`, `publishedAt` and `author`. A stream with several child templates
  uses the first one (in `AllowedChildTemplates` order, then the records'
  templates) whose manifest has `list:`; a field another template doesn't
  have is an empty cell there. Template and updated date give way to the
  columns (add `template` / `updated` to keep them); the language badges and
  the actions menu stay.
- **Sorting** (date and title streams): every column header sorts the whole
  stream before paging (`?sort=category`, again for `-category`); filters,
  pager and the filter form keep it, the direction pills and "Stream order"
  go back to the stream's `ChildOrder`. Empty values go last either way.
  `list.sort` is not used here — the stream's own order stays the default.
- **Custom streams** show the columns without sort links: their order is
  `Sort:`, set by dragging, which stays.

## Templates

`child_pages()`, `nav_pages()` and `top_level_pages()` follow the parent's
mode. A template can override it with the `order` argument. Named arguments
work, and so does the positional form after the existing arguments:

```twig
{% for p in child_pages(page.urlPath) %}…{% endfor %}                      {# the parent's ChildOrder #}
{% for p in child_pages(page.urlPath, order: 'title-asc') %}…{% endfor %}
{% for p in child_pages(page.urlPath, true, false, 'date-asc') %}…{% endfor %}
{% for p in nav_pages('/docs', order: 'custom') %}…{% endfor %}
{% for p in top_level_pages(order: 'title-asc') %}…{% endfor %}
```

Signatures: `child_pages(parentUrl, includeUnlisted = false, includeGated =
false, order = null)`, `nav_pages(parentUrl = '/', includeGated = false, order
= null)`, `top_level_pages(includeGated = false, order = null)`. An unknown
`order` falls back to the parent's mode.

In PHP (site tasks, plugins): `ContentRepository::children($path,
$includeUnlisted, $order)`, `navChildren($path, $order)`,
`childOrderOf($path)`, and
`Station0\Support\PageOrder` (`MODES`, `sort()`, `dateOf()`).

## Upgrading from before 0.18

Streams used to be ordered by `Sort:` and title. They are now newest first.
To keep a hand-made order, add `ChildOrder: custom` to the stream page; its
existing `Sort:` values then apply again.

Station0 0.18.0 and 0.18.1 also had an **Order** switch in the stream panel
(`POST {adminPath}/pages/child-order`). It was removed, because the order
belongs to the stream's definition. A `ChildOrder:` value written by the
switch stays in the front matter and keeps working.
