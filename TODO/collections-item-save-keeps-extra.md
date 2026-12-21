---
title: Admin save of a collection item deletes front-matter keys outside the schema
status: open
priority: high
area: collections
created: 2026-12-21
related: [src/Controller/Admin/CollectionController.php, src/Service/PageFields.php, TODO/code-dry-core.md]
---

## Problem
`CollectionController::update()` replaces the item's extra fields with what
the form posted:

- `src/Controller/Admin/CollectionController.php:373`
  `$item->extra = $this->extractExtraFields($data, $schema);`

`extractExtraFields()` (`:924-958`) returns only schema fields, and `[]` for
a collection without `_collection.yaml`. Every other key in `item.txt` is
gone after the first admin save. Pages keep undeclared keys
(`PageFields::apply()` writes only declared fields, `PageFields.php:90-100`),
and the item's own translation (`:432`) and revision (`:482`) paths merge
too. Only the default-language update replaces.

Second, smaller difference: the two sanitizers disagree. Pages use
`PageFields::sanitize()` / `sanitizeList()` (`:120-189`: `number` must be
numeric, `textarea` / `markdown` `rtrim`, single-line types lose newlines,
select list ⇒ first value, multi ⇒ `multiValues()`); items use
`extractExtraFields()` (plain `trim`, number unchecked, leading indentation
of a Markdown field lost). The item body is `trim`med too (`:370`, `:428`,
`:479`); page bodies are not.

## Why it matters / why deferred
Silent data loss. Typical cases: a site task imports items with a sync key
(`External_id: 4711`) that is not a schema field; a schema field is removed
for a while; a free-form collection. Found in the core review of
2026-12-21; no test has an undeclared-key case
(`tests/Admin/*Collection*`, `tests/Multilingual/CollectionTranslationTest.php`).

## Proposed fix
- In `update()` merge into `$item->extra` (`foreach … $item->extra[$key] =
  $value`) like the translation / revision paths.
- Make the page sanitizer reusable: static `PageFields::sanitizeValue(array
  $field, mixed $value)` (or `Support\FieldValue`), called per field by
  `extractExtraFields()`. Keep the collection-only parts in the controller
  (boolean from checkbox presence, the `name[]` chip marker).
- Pitfall: a non-numeric `number` value is stored today and becomes `''`
  afterwards; mention it in the CHANGELOG. Decide whether the item body
  keeps leading whitespace like pages (`rtrim` only).

## Done when
- A test: an item with an undeclared key keeps it after an admin save, in a
  collection with a schema and in a free-form one.
- Items and pages sanitize field values with the same code; a test for
  `number` and a Markdown field with leading indentation.
- CHANGELOG entry.
