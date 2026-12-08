---
title: Reverse relations from plugin page fields
status: open
priority: low
area: content
created: 2026-12-08
related: [docs/content-query.md, src/Service/RelationIndex.php, src/Plugin/PluginFields.php]
---

## Problem
`RelationIndex` reads selects with `options_from` from template manifests,
collection schemas and block schemas, but not from plugin page-field
sections (`Registrar::pageFields()`, stored as `{prefix}_{name}`).

## Why it matters / why deferred
No bundled plugin declares a relation select today (SEO fields are text /
image / boolean), so nothing is missing yet.

## Proposed fix
Pass `PluginFields` definitions (with their storage prefix) into the
RelationIndex schema closure for `template` documents; add plugin field
mtimes / versions to the fingerprint.

## Done when
A plugin field `select` with `options_from: collection:x` shows up in
`referrers()` and the admin "Used by" card; test in `tests/Plugin/`.
