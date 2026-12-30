---
title: Type-ahead picker for a single select with many options
status: open
priority: low
area: admin
created: 2026-12-19
related: [admin/assets/chips.js, admin/templates/pages/_fields.twig, admin/templates/collections/_fields.twig]
---

## Problem
Since 0.68.6 a single select whose options a plugin's function supplies has the
picker (`select[data-typeahead]`, `chips.js` `enhanceSelect()`: the native select
keeps the value). All others do not:

Since 0.54 a `select` with `multiple: true` has a filtering type-ahead
picker (`chips.js`). A single `select` is still a native `<select>`: with
dozens of options (`options_from: pages`, a long collection) the editor
finds an option only by its first letters.

## Why it matters / why deferred
Not cheap to share: a single select is read differently everywhere —
`collectFields()` takes `select[data-field]`'s `value`, collection forms
post the `<select name>`, `_required_fields.js.twig` uses the native
`required`, the computed-title preview and stream filters read
`.value`, and the "(not found)" option / placeholder `—` choice must
stay selectable. The multiple picker keeps its state in chips instead.

## Proposed fix
Set `typeahead` in `FieldOptions::resolveFields()` for every select with many
options, and print `data-typeahead` in `collections/_fields.twig` too. Left to
solve: native `required` on the hidden select (the browser can't focus it;
plugin sections have no `required`), and the collection form's readers above.
(The schema key `search` is taken: it means the search index.)

## Done when
A single select with many options filters as you type, the native select
still posts / validates / feeds the title preview, and a JS test covers it.
