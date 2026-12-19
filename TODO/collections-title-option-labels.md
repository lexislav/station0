---
title: Option labels instead of stored values in computed titles
status: open
priority: low
area: collections
created: 2026-12-19
related: [src/Support/Placeholders.php, src/Service/CollectionRepository.php, docs/content-query.md]
---

## Problem
`{field}` in a collection's `title:` (and in `option_label`) is the stored
value: a select gives its slug / path (`news`), a multiple select its
values joined with ", " (`news, how-to`, 0.54) — not the labels the
editor picked (*News, How-to*).

## Why it matters / why deferred
Labels would read better, but `CollectionRepository::applyComputedTitle()`
runs on every save (tasks, imports) without `FieldOptions`; resolving
`options_from` there means loading other collections / pages per save,
a language for the label, and a stored title that changes when an option
is renamed elsewhere (nothing re-saves the item). Values are stable.

## Proposed fix
An opt-in placeholder form, e.g. `{categories:label}`: the repository
gets a label resolver closure (FieldOptions, default-language labels,
memoized per save); the JS mirror in `collections/form.twig` reads the
option text from the chips / `<option>`. Document that renamed options
need `console collections:retitle`.

## Done when
`{field:label}` fills option labels in PHP and the form preview, tests in
`PlaceholdersTest` / an app test, docs in README "Computed title".
