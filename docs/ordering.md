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

The records panel of a stream (Streams view and menu group views) has an
**Order** switch: Date ↓ · Date ↑ · A–Z · Z–A · Custom. It stores
`ChildOrder:` on the stream page (`POST {adminPath}/pages/child-order` with
`parent` and `mode`, CSRF, any admin role).

- Records can be dragged **only in Custom mode**. In the other modes the drag
  handles are hidden, and `POST /pages/reorder` answers 409 for that parent.
- **Switching to Custom** first writes the order shown until then as `Sort:`
  10, 20, 30… on every child, so nothing moves. Switching away from Custom
  leaves `Sort:` alone.
- In the structure tree, a list whose parent has a non-custom `ChildOrder`
  can still take pages dragged in from elsewhere (a move), but it can't be
  reordered by hand. The moved page lands in its computed place.

![Stream records ordered newest first, light](images/child-order-date.png)
![Custom order with drag handles, dark](images/child-order-custom.jpg)

Non-stream parents have no switch; set `ChildOrder:` in their front matter.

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
`childOrderOf($path)`, `setChildOrder($path, $mode)`, and
`Station0\Support\PageOrder` (`MODES`, `sort()`, `dateOf()`).

## Upgrading from before 0.18

Streams used to be ordered by `Sort:` and title. They are now newest first.
To keep a hand-made order, add `ChildOrder: custom` to the stream page, or
click **Custom** in its records panel. That writes `Sort:` from the date order,
so check the order after switching.
