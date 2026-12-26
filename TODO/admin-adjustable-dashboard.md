---
title: Adjustable admin dashboard — quick actions, boxes, layouts per role and per person
status: open
priority: high
area: admin
created: 2026-12-26
related: [src/Controller/Admin/DashboardController.php, admin/templates/dashboard.twig, src/Plugin/Registrar.php, src/Plugin/TwigExtension.php, src/Service/UserPrefs.php, docs/plugins.md, docs/analytics.md, TODO/plugin-admin-layer.md]
---

Plan approved by the user on 2026-12-26. Building has not started; phase 1 is
meant for 0.65.0, together with the 404 log change (PR 223). That release
waits for phase 1, so keep it small.

## Problem
The dashboard is fixed (`DashboardController::index()`, `dashboard.twig`): page
count, *New page*, *Users*, the review queue or own drafts, then the plugin
widgets in plugin order.

- An editor who writes only articles has no direct way to a new one: *New page*
  makes them pick a parent and a template. The form already does the right thing
  with `/pages/new?parent=/articles`; only the link is missing
  (a real site: its editors create almost only articles and print issues).
- Nothing can be ordered or hidden, for a role or for a person.
- A plugin widget has no settings and can't be placed twice (most read articles
  *and* most read products).

## Why it matters / why deferred
It is the first screen of every editor. Most people never rearrange a dashboard,
so the parts that help without arranging come first and the edit mode is built
on a layout format that has already been used.

## Proposed fix

### Model
- **Layout** = an ordered list of actions and an ordered list of boxes, each box
  with a width (`third | half | full`) and, from phase 4, settings.
- **Which layout a user gets:** own copy (only when their role may adjust) →
  layout of their highest role (`Roles::top()`) → layout for everyone → built-in
  (today's dashboard).
- **Rights are checked when shown, never stored.** An action or box the user may
  not use is left out, whatever a layout says.
- **Who designs:** admins. A list of roles says who may adjust their own copy;
  empty at the start. Unticking a role keeps the stored copies unused.
- **When the admin changes a layout,** a personal copy stays as it is; its owner
  sees a short note (hash of the layout it was copied from) and can always go
  *Back to default* (= delete the copy). A new plugin's box shows by itself only
  where no layout lists boxes; elsewhere it waits, marked new, in *Add box*.

### Storage
- Site layouts: `site/content/_dashboard.yaml`, next to `_groups.yaml` and
  `_redirects.yaml`: versioned and deployed with the site, writable by the admin
  (`AtomicFile::locked()`). Not `site/config.php`: the edit mode could not write
  it.
- Personal copies: `UserPrefs` key `dashboard` (JSON). Account ids differ between
  environments, so they don't belong in content. `forget()` already covers a
  deleted account.
- A broken file ⇒ built-in dashboard + one line in `app.log`, never an error page.

### Phase 1 — quick actions (0.65.0)
- **Label on the section itself:** front matter `NewLabel:` on a stream page,
  `new_label:` in `_collection.yaml`. A string, or a map per *admin* language
  (`cs: Nový článek`), falling back to the first entry. It can't be derived from
  the title (Czech gender and number), and on the section it survives renames and
  moves with no path stored. A structure key: `RESERVED_KEYS`, `SHARED_KEYS`,
  `TemplateBlocks::RESERVED_FIELD_NAMES`, kept by a save in the admin, front
  matter only (like `AllowedChildTemplates`).
- **A labelled section gets a card** to `/pages/new?parent=…` or
  `/collections/{name}/new`. Several allowed templates: the form asks.
- **Order and hiding:** `_dashboard.yaml`

  ```yaml
  actions:              # exactly these, in this order; absent = labelled sections, then the built-in cards
    - page: /articles
    - collection: banners
    - new-page
    - link: https://example.com/manual
      label: { cs: Příručka, en: Manual }
    # left out = hidden: new-page, page-count, users
  ```

  A section listed without a label of its own uses its title.
- **Rights:** the check of `PageController::mayCreateUnder()` moved to a shared
  place (not copied), `CollectionController::canAccess()` for collections; the
  Users card for chief editors and above. Links: `http(s)` or a local path only.
- **Moves:** the page's own label moves with it. Paths in `_dashboard.yaml` are
  rewritten on `page.saved` with `previous_path` and `page.moved`, subtrees
  included (`PageMoves` keeps only 200 moves / 30 days, so it is no substitute). A
  missing section ⇒ no card, no error.
- **No key and no file ⇒ the dashboard is exactly today's.**

### Phase 2 — boxes
- Core boxes and plugin widgets become one kind (`core:recent`,
  `analytics:traffic`), ordered and hidden by `boxes:` in the same file.
- *Continue where you left off*: the user's last ~10 saved entries, from the
  content events, stored as `UserPrefs` key `recent`. `Updated:` / mtime don't say
  who, and the history can be off. Follows moves, drops deleted entries. A
  contributor's revision saves (`saveRevision()`) dispatch no `*.saved` event and
  need their own call.
- *Waiting for review* / *My drafts*: as now.
- *Coming up*: entries going live or expiring in the next 14 days (index only,
  like `VisibilityHorizon::scan()`).
- **Speed:** core boxes render with the page; a plugin widget may ask to load
  after it (own request per box, `private, no-store`, role checked again,
  placeholder of the same width, *Try again*). A failing box is logged and
  skipped, as today.
- Not built: page counts and other totals nobody acts on, a notes box, an
  activity feed of all users.

### Phase 3 — edit mode
- *Adjust* on the dashboard; one editor for everyone, a role, or oneself.
- Drag with the vendored SortableJS plus ↑ / ↓ / × buttons (keyboard, touch), an
  `aria-live` note, three widths, *Add box* / *Add action*. One column below
  761 px, same order.
- Explicit *Save* / *Cancel*, `Station0Unsaved` for leaving, a version of the
  layout posted back ⇒ 409 when someone else changed it.
- Saved boxes or sections that no longer exist show as *not found* here only.

### Phase 4 — box settings, most read per stream
- `Registrar::dashboardWidget(…, array $settings = [])`: dict-form fields like
  `settings()` (static select, number, boolean, text) + `options_from: streams`.
  `data($user, array $values)`: PHP closures ignore an extra argument, so existing
  widgets keep working; callables that refuse one (internal functions) get only
  the user. An instance has its own id, so a box can be placed twice.
- Analytics box *Most read* (stream, period, count). The path stored with a hit is
  the folder path, so translations count together; the bot scope is the widget's
  (`Plugin::scopeOf()`). Query: `dim = 'page'` and a value range `/blog/` … `/blog0`
  on `daily_dim*_value` + unrolled raw hits. Ask for more rows than shown, then
  drop deleted, foreign and not accessible pages. Old paths of moved pages are
  added through `PageMoves` (30 days, so the default period is 30 days).
- **Top-500 cut:** `Store::ROLLUP_LIMIT` keeps 500 pages per day. A site with fewer
  pages viewed a day loses nothing. Simulation (6,000 pages, 5,000 views and about
  2,500 different pages a day): 50 % of the views cut; the top 5 of a 100-page
  stream kept their order, some with up to 30 % too few views. Raise the limit to
  2,000 for `page` only; finished days can be redone only while raw hits exist
  (`rawDays`). Measured on 760 days × 500 rows (plain SQLite, 48 MB): 1 ms for the
  small stream and 26 ms for a 4,000-page one over 30 days, 152 ms over a year.
  Measure again with 2,000 rows before choosing.

## Decisions
| Decision | Why |
|---|---|
| Quick actions alone first | Solve a real site's need; the 404 change waits for them |
| Unconfigured site unchanged in phase 1 | Cards for every stream would crowd it, and template names read badly as labels |
| Nobody may adjust until the admin ticks a role | A site handed over looks the same for everyone |
| One layout for everyone + exceptions per role | Four layouts are four things to maintain; rights already filter |
| Fixed widths, no free placement | Works by keyboard, by touch and on a phone |

## Done when
- **Phase 1:** app tests for labels (string, per language, fallback), several
  templates, order and hiding, own links; rights (`Roles:`, group roles,
  contributor, collection roles); moved, renamed, deleted and missing sections;
  broken file; the key kept by a save and shared by translations; and no key + no
  file ⇒ the dashboard as before. Docs, `README.md`, `CHANGELOG.md`, `CLAUDE.md`.
- **Phases 2–4:** each its own PR with tests (failing and slow box, conflict,
  unticked role, two copies of one box, an old plugin's widget unchanged) and
  `docs/plugins.md`. This file shrinks with each one and goes with the last.
- **Skeleton `get-station0`** (separate PR after each release): phase 1
  `NewLabel` on `/blog` and `/catalog`, `new_label` on `banners`, a `/guide/admin`
  paragraph, `AGENTS.md`, dashboard screenshots, the wipe-demo manifest.
