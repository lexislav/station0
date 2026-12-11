---
title: Multiple select (0.23) — skeleton demo, type-ahead picker, title placeholders
status: open
priority: medium
area: admin
created: 2026-12-11
related: [docs/required-fields.md, README.md "Picking several options"]
---

## Problem
`select` + `multiple: true` shipped in core (chips, YAML list storage, old
shapes read). What it left out:

1. **Skeleton demo:** get-station0's blog `categories` (article.blocks.yaml)
   is still a `list` whose item has one `select` — rows with drag handles,
   the thing this feature replaces. `/guide` (page-fields / queries topics),
   AGENTS.md "Field types" and README don't mention `multiple: true` yet.
2. **Picker for long lists:** the "+ Add…" picker is a native `<select>`
   (type-to-find only by first letters). With dozens of options (tags) a
   filtering text input would be better.
3. **Computed titles / `option_label`:** `Placeholders::fill()` turns a list
   value into '' (`{categories}` in `_collection.yaml` `title:` stays empty).

## Why it matters / why deferred
1 is the release step of the skeleton (needs the tagged core). 2 and 3 are
polish; the native picker is accessible and works with optgroups as is.

## Proposed fix
1. Skeleton: `categories: {type: select, multiple: true, min: 1,
   options_from: collection:blog-categories}`; templates iterate slugs
   (`article.twig`, `blog.twig`, `blog-categories` listing, related block if
   it reads them); `referrers(..., via: 'categories')` keeps working. Update
   the `/guide` topic, AGENTS.md field-type table, README; rebuild the
   wipe-demo manifest and the guide screenshots.
2. Replace the native picker by an input + listbox (ARIA combobox), keep
   the native `<select>` as a no-JS fallback; filter by folded label.
3. `Placeholders::fill()`: a list of scalars → values joined with ", "
   (mirror in the JS of `collections/form.twig`).

## Done when
1. The skeleton's article form shows chips; `/blog?category=` and
   `/blog/categories/*` still list the right articles.
2. Typing filters the options; keyboard + screen-reader tested.
3. Test in `PlaceholdersTest` for a list value.
