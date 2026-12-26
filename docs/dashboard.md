# Dashboard: quick actions and boxes

The dashboard has cards on top (shortcuts) and [boxes](#boxes--065) below them.
Admins arrange both with [*Adjust*](#adjusting-in-the-admin--065); everything can
also be written in files.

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

## Boxes *(≥ 0.65)*

| Box | Shows | Width |
|---|---|---|
| `core:review` | *Waiting for review*, for editors and above, also when it is empty | full |
| `core:drafts` | *My drafts*, for contributors | full |
| `core:recent` | *Continue where you left off*: the last 10 pages and items the signed-in user saved | half |
| `core:upcoming` | *Coming up*: what goes live or expires by itself in the next 14 days | half |
| `<plugin>:<widget>` | a plugin's widget: `analytics:traffic`, `redirects:404-trend` | the plugin's |
| `analytics:most-read` | *Most read*, for one section or the whole site *(≥ 0.65)*; only where you add it | half |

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

### Settings of a box *(≥ 0.65)*

A box with settings can be there more than once, for example *Most read* for the
articles and again for the products:

```yaml
boxes:
  - box: analytics:most-read
    settings: { stream: /articles }
  - box: analytics:most-read
    size: third
    settings: { stream: /products, period: 7d, count: 10 }
```

In the admin, *Adjust* shows the settings on the tile, and *Add box* keeps offering
the box after it was added. Only what differs from the defaults is stored. The
settings of *Most read* are in [analytics.md](analytics.md#the-admin).

- The same box with the same settings counts once.
- A section is a page with `AllowedChildTemplates`. Its box carries its title and
  follows the page when it is renamed or moved in the admin.
- A box set to a section that is gone, or that the user may not open, does not show.
- A value the box does not allow counts as not set.

## Adjusting in the admin *(≥ 0.65)*

Admins have an *Adjust* button on the dashboard. It opens the cards and boxes as
tiles: drag them or use ↑ / ↓, × removes one, a box has one of three widths,
*Add action* / *Add box* bring them back, *Own link…* adds a link. *Add action*
offers streams, labelled pages and all collections; any other page can be written in
the file. Nothing changes until *Save*.

The pills on top say whose dashboard it is:

| | Who sees it |
|---|---|
| **Everyone** | everybody whose role has no dashboard of its own |
| a role | people whose **highest** role is this one |
| **Mine** | only you, when your role may adjust its own |

A person gets their own version, else that of their role, else the one for
everyone, else the dashboard Station0 comes with. Cards and boxes are decided
apart: a role with its own boxes still follows the cards for everyone.

**Who may adjust their own.** Nobody at first. Under *Everyone* tick the roles
that may; exactly those, so ticking *Editor* does not include chief editors. They
get the *Adjust* button for themselves and see there only what they may use.
Unticking a role brings back the dashboard set for it; the own versions stay
stored and return when the role is ticked again.

**When you change a dashboard** that somebody made their own version of, theirs
stays. They get a short note with *Back to default* and *Keep mine*.

- A box that appears later, with a new plugin or a new Station0, is in *Add box*
  marked *new*. It shows by itself only where no boxes are set.
- A section or a plugin that is gone shows as *not found* in the editor, and
  nowhere else.
- Two people changing the same dashboard: the second one is asked before
  overwriting.
- A file with a YAML mistake is never overwritten; the editor names the mistake.

### In the file

```yaml
# site/content/_dashboard.yaml
actions: [new-page]
boxes: ['core:review', 'core:recent']
hidden: ['core:upcoming']     # left out on purpose; a box in neither list is "new"
roles:
  contributor:                # admin | chief-editor | editor | contributor
    boxes: ['core:drafts']
may_adjust: [editor]
```

The admin writes only the parts that changed and keeps the comments outside them.
Own versions are in `writable/db.sqlite`, per account, and go with it.

The site is often deployed from Git: a dashboard adjusted on the live site changes
`_dashboard.yaml` there, like editing a page does.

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
