---
title: Adjustable admin dashboard — box settings, most read per stream
status: open
priority: high
area: admin
created: 2026-12-26
related: [src/Controller/Admin/DashboardController.php, admin/templates/dashboard.twig, src/Plugin/Registrar.php, src/Plugin/TwigExtension.php, src/Service/UserPrefs.php, docs/plugins.md, docs/analytics.md, TODO/plugin-admin-layer.md]
---

Plan approved by the user on 2026-12-26. Phases 1–3 (quick actions, boxes, the edit
mode with layouts per role and per person) are built, see `docs/dashboard.md`.
Phase 4 has not started.

## Problem
- A plugin widget has no settings and can't be placed twice (most read articles
  *and* most read products).

## Why it matters / why deferred
It is the first screen of every editor, and "what do people read in my section" is
the question the boxes don't answer yet. It needs settings per box, which came
after the layout format and the edit mode.

## Proposed fix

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

## Done when
- **Phase 4:** its own PR with tests (two copies of one box, an old plugin's widget
  unchanged, settings in the edit mode) and `docs/plugins.md`. This file goes with it.
- **Skeleton `get-station0`** (separate PR after each release): for phase 1
  `NewLabel` on `/blog` and `/catalog`, `new_label` on `banners`, a `/guide/admin`
  paragraph, `AGENTS.md`, dashboard screenshots, the wipe-demo manifest. For phase 2 an example `boxes:` in the same
  paragraph and `AGENTS.md`, and the dashboard screenshots again.
  For phase 3 *Adjust* in `/guide/admin` and `AGENTS.md`.
