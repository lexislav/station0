---
title: Multiple select (0.23) — type-ahead picker, title placeholders
status: open
priority: medium
area: admin
created: 2026-12-11
related: [docs/required-fields.md, README.md "Picking several options"]
---

## Problem
`select` + `multiple: true` shipped in core (chips, YAML list storage, old
shapes read); the skeleton uses it for the blog categories (get-station0
v0.23.0). What it left out:

1. **Picker for long lists:** the "+ Add…" picker is a native `<select>`
   (type-to-find only by first letters). With dozens of options (tags) a
   filtering text input would be better.
2. **Computed titles / `option_label`:** `Placeholders::fill()` turns a list
   value into '' (`{categories}` in `_collection.yaml` `title:` stays empty).

## Why it matters / why deferred
Both are polish; the native picker is accessible and works with optgroups as is.

## Proposed fix
1. Replace the native picker by an input + listbox (ARIA combobox), keep
   the native `<select>` as a no-JS fallback; filter by folded label.
2. `Placeholders::fill()`: a list of scalars → values joined with ", "
   (mirror in the JS of `collections/form.twig`).

## Done when
1. Typing filters the options; keyboard + screen-reader tested.
2. Test in `PlaceholdersTest` for a list value.
