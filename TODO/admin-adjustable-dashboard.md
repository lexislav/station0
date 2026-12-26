---
title: Adjustable admin dashboard — boxes, layouts per role and per person
status: open
priority: high
area: admin
created: 2026-12-26
related: [src/Controller/Admin/DashboardController.php, admin/templates/dashboard.twig, src/Plugin/Registrar.php, src/Plugin/TwigExtension.php, src/Service/UserPrefs.php, docs/plugins.md, docs/analytics.md, TODO/plugin-admin-layer.md]
---

Plan approved by the user on 2026-12-26. Phase 1 (quick actions: labels on
sections, `actions:` in `_dashboard.yaml`) is built, see `docs/dashboard.md`.
Phases 2–4 have not started.

## Problem
The dashboard is fixed (`DashboardController::index()`, `dashboard.twig`): page
count, *New page*, *Users*, the review queue or own drafts, then the plugin
widgets in plugin order.

- Boxes can't be ordered or hidden, and nothing can be set for a role or for a person
  (the action cards can, for the whole site).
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
| Nobody may adjust until the admin ticks a role | A site handed over looks the same for everyone |
| One layout for everyone + exceptions per role | Four layouts are four things to maintain; rights already filter |
| Fixed widths, no free placement | Works by keyboard, by touch and on a phone |

## Done when
- **Phases 2–4:** each its own PR with tests (failing and slow box, conflict,
  unticked role, two copies of one box, an old plugin's widget unchanged) and
  `docs/plugins.md`. This file shrinks with each one and goes with the last.
- **Skeleton `get-station0`** (separate PR after each release): for phase 1
  `NewLabel` on `/blog` and `/catalog`, `new_label` on `banners`, a `/guide/admin`
  paragraph, `AGENTS.md`, dashboard screenshots, the wipe-demo manifest.
