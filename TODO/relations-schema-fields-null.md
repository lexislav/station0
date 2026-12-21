---
title: RelationIndex drops relations inside Layout blocks when a schema lookup fails
status: open
priority: low
area: content
created: 2026-12-21
related: [src/Service/RelationIndex.php, src/Service/SearchIndex.php, TODO/code-dry-core.md]
---

## Problem
`RelationIndex::schemaFields()` (`src/Service/RelationIndex.php:465-475`)
returns `[]` when there is no schema closure, the name is empty or the
closure throws. `columnsAllowed()` (`:346-350`) documents "null = unknown ⇒
every nested block but a layout", but never gets null, so `bodyRefs()` treats
`[]` as "no block allowed in columns" and drops every nested block of a
Layout container. `SearchIndex::schemaFields()` (`:659`) returns `?array`
and does what the doc says — the two indexes disagree. PHPStan flags the
`=== null` check as always false.

## Why it matters / why deferred
Production always passes a closure, so it only bites when a schema lookup
throws (broken manifest YAML): relations from blocks inside columns are then
missing from `referrers()` / *Used by* without any log line. Found in the
dead-code review of 2026-12-21.

## Proposed fix
Return `?array` from `RelationIndex::schemaFields()` (null for no closure /
throw) like SearchIndex; callers that need a list use `?? []`. Better, as
part of the shared index base (`TODO/code-dry-core.md`, SearchIndex /
RelationIndex), have one implementation. Log the throw once.

## Done when
- A test in `tests/Service/` with a throwing schema closure: a relation in a
  block inside a Layout column is still indexed.
- PHPStan no longer reports the always-false comparison.
