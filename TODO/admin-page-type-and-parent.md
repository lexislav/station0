---
title: New record — a menu of types when the stream allows several templates
status: open
priority: medium
area: admin
created: 2026-12-23
related: [admin/templates/pages/edit.twig, admin/templates/pages/list.twig, src/Controller/Admin/PageController.php, src/Service/TemplateBlocks.php]
---

## Problem
*New record* in a stream with several templates opens the form with the first
one. Picking another type asks and reloads the form, because fields, tabs and
blocks belong to the template.

## Why it matters / why deferred
An editor who wants the second type always starts with the wrong fields. Left
out of the first round of the admin UX work (2026-12-23), which shows parent
and template as text when there is nothing to choose.

## Proposed fix
With several templates *New record* is a menu of types (`label:` of the
manifest, `template_label()`); each item opens the form with that template,
e.g. `?parent=/news&template=article`, checked like a posted one
(`safeTemplate()`, `assertChildTemplateAllowed()`). One template = the plain
button as now. *Add child* under an ordinary page can do the same.

## Done when
- The form opens with the picked type's fields and heading; an unknown or not
  allowed `template` falls back to the default one.
- Keyboard and screen-reader use of the menu, en + cs, light + dark, below
  761 px.
- Tests; README / CLAUDE.md / CHANGELOG; this file deleted.
