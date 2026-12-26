# Dashboard: quick actions

The cards on top of the admin dashboard are shortcuts: *New article*, *New
banner*, a link to the office manual. Without any setting they are the page
count, *New page* and *Users* (chief editors and admins).

## A card for a section *(≥ 0.65)*

Name the thing people add there, in the section itself.

A page, usually a stream:

```
# site/content/pages/articles/articles.txt
Title: Articles
AllowedChildTemplates: article
NewLabel: New article
```

A collection:

```yaml
# site/content/collections/banners/_collection.yaml
label: Banners
new_label: New banner
```

The card opens the form for a new page under that page, or for a new item.
With one allowed template the form is ready to write in; with several it asks
which one.

The label can differ per language of the **admin** (`admin_locale`):

```
NewLabel:
  cs: Nový článek
  en: New article
```

A language without a label of its own gets the first one.

- The label is written in the file, like `AllowedChildTemplates`; the admin has
  no field for it and keeps it when the page is saved.
- It is a **structure key**: on a multilingual site it is read from the
  default-language file only.
- It stays with the page when the page is renamed or moved.

Labelled pages come first (in the order of the page tree), then labelled
collections (by folder name), then the page count, *New page* and *Users*.

## Order, hiding, own links: `_dashboard.yaml`

```yaml
# site/content/_dashboard.yaml
actions:
  - page: /articles
  - collection: banners
  - new-page
  - link: https://example.com/manual
    label: { cs: Příručka, en: Manual }
```

With `actions:` the dashboard shows exactly these cards in this order. Anything
left out is hidden, labelled sections included. `actions: []` = no cards.

| Entry | Card |
|---|---|
| `page: /articles` | new page under `/articles` (the folder path, without a language prefix) |
| `collection: banners` | new item of the collection |
| `link: …` + `label:` | a link: `https://…`, `http://…` (opens in a new tab) or a path on this site (`/admin/redirects`) |
| `new-page` | *New page* |
| `page-count` | the number of pages, linked to *Pages* |
| `users` | *Users* |

A section listed without a label of its own shows its title.

The file is content: it is versioned and deployed with the site. When a page in
it is renamed or moved in the admin, its path (and the paths of pages below it)
is rewritten in the file; comments stay as long as the path is written like in
the page's address (`/articles`). After a move by hand, change it yourself.

## Who sees which card

Every card is checked for the signed-in user when the dashboard is shown:

- a page card needs the right to add a page there (`Roles:`, the roles of the
  menu group), a collection card the right to open the collection;
- a contributor gets no card for someone else's draft section;
- *Users* is for chief editors and admins only, whatever the file says.

The file and the labels grant nothing: they only choose among what the user may
do anyway.

## When something is missing or broken

- A page or collection that does not exist gives no card.
- An entry Station0 does not know, or a link that is not `http(s)` or a local
  path, is left out; `app.log` names it.
- A file that can't be read (a YAML error) counts as no file: the default cards
  show and `app.log` gets a line.
