---
title: Side-by-side view of the default text on a translation tab
status: open
priority: low
area: admin
created: 2026-11-30
related: [docs/multilingual.md, admin/templates/pages/edit.twig, admin/templates/collections/form.twig]
---

## Problem
A translator on `?lang=en` sees only the translation. To compare with the
original they open the default tab in another window. Left over from the
multilingual extras (0.13), which added the tree filter and "Start from the
default text" but not a parallel view.

## Why it matters / why deferred
Translating long pages or many fields is easier with the source next to the
input. It is a layout question (two columns vs. a collapsible reference per
field, block editors in a narrow column) rather than a data one, so it was
left out of the extras PR.

## Proposed fix
- A toggle on translation tabs: "Show original". Server passes the default
  page / item (`in('')`) next to the translated one.
- Per field: a read-only reference under each translatable input (title,
  metatitle, page fields, collection fields); per block: the default block's
  text fields, matched by index + type like `BlockMerge`.
- Remember the toggle in `sessionStorage`, like the tree filter.

## Done when
- Translation tabs of pages and collection items can show the default text
  beside each translatable field, with tests for the rendered references.
