# Dashboard: quick actions and boxes

The dashboard has cards on top (shortcuts) and [boxes](#boxes--066) below them.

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

## Boxes *(≥ 0.66)*

| Box | Shows | Width |
|---|---|---|
| `core:review` | *Waiting for review*, for editors and above, also when it is empty | full |
| `core:drafts` | *My drafts*, for contributors | full |
| `core:recent` | *Continue where you left off*: the last 10 pages and items the signed-in user saved | half |
| `core:upcoming` | *Coming up*: what goes live or expires by itself in the next 14 days | half |
| `<plugin>:<widget>` | a plugin's widget: `analytics:traffic`, `redirects:404-trend` | the plugin's |

Without any setting they show in this order, plugin widgets last. *Continue where
you left off* and *Coming up* stay away while they have nothing to list.

Order, width and hiding go into the same file as the cards:

```yaml
# site/content/_dashboard.yaml
boxes:
  - core:recent
  - core:upcoming
  - box: analytics:traffic
    size: full            # third | half | full
  - core:review
```

With `boxes:` the dashboard shows exactly these. A box left out is hidden, also
one of a plugin you turn on later. `boxes: []` = none. `actions:` and `boxes:`
are independent: setting one leaves the other at its default. A box of a
plugin that is off is skipped without a note.

- **Continue where you left off** counts saves in the admin from the update on, per
  language, and a contributor's proposed changes. Entries follow renames and
  moves; deleted ones and those the user may not open any more are left out.
  The list is stored per account in `writable/db.sqlite` (addresses and times only).
- **Coming up** lists published entries by `PublishAt` / `ExpireAt`. A page under a
  draft or archived parent is left out, because nothing changes for visitors. A
  translation is listed only when its date differs from the default language's.
- The boxes of the bundled plugins load after the page, so a slow statistics
  database does not hold up the dashboard. A box that fails offers *Try again*.

## Who sees which card

Every card is checked for the signed-in user when the dashboard is shown:

- a page card needs the right to add a page there (`Roles:`, the roles of the
  menu group), a collection card the right to open the collection;
- a contributor gets no card for someone else's draft section;
- *Users* is for chief editors and admins only, whatever the file says.

The file and the labels grant nothing: they only choose among what the user may
do anyway. The same goes for boxes: a plugin's role is checked again when its box
loads.

## When something is missing or broken

- A page or collection that does not exist gives no card.
- An entry Station0 does not know, or a link that is not `http(s)` or a local
  path, is left out; `app.log` names it.
- A file that can't be read (a YAML error) counts as no file: the default cards and
  boxes show and `app.log` gets a line.
