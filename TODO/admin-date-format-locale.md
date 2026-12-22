---
title: Admin dates and decimals follow the admin language
status: open
priority: low
area: admin
created: 2026-12-22
related: [admin/templates/_list_cell.twig, admin/templates/profile.twig, src/Plugin/Analytics/AdminController.php]
---

## Problem
Chart day labels follow the admin language since the string `chart_day`
(`Support\Charts::dayLabel()`). Every other date in the admin is still Czech
style in the English admin: `|date('j. n. Y')` / `'j. n. Y H:i'` is written
out in about ten templates (item and stream lists, profile, users, search
log, tasks, revision card, page form). The Traffic page's rate chart prints
decimals with a comma (`AdminController::rateChart()`, `number_format()`).

## Why it matters / why deferred
Cosmetic; it touches many core templates, so it is not part of the plugin
cleanup that fixed the charts.

## Proposed fix
Core strings `date_day` / `date_time` (`date()` formats) next to `chart_day`,
used by the templates through `t.date_day`; the decimal separator the same
way.

## Done when
- No `j. n.` in `admin/templates` or `src/Plugin/*/templates`; an English
  admin shows English dates, the Czech one is unchanged (test on the item
  list and the profile).
