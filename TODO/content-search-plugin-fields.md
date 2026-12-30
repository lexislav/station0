---
title: Plugin page fields end up in the public search index
status: open
priority: medium
area: content
created: 2026-12-30
related: [src/Service/SearchIndex.php, src/Plugin/PluginFields.php, docs/search.md]
---

## Problem
`SearchIndex::fieldText()` knows only the template's own fields. A plugin's page
field is an undeclared key, so `looseText()` indexes its value. A visitor who
searches for a login name stored by a plugin (`Ucet_login: jana`) finds the page,
though the field is shown only to chief editors. `search: false` in the plugin's
schema has no effect.

## Why it matters / why deferred
The value may be personal data. It has been so since plugin fields exist; found
while adding options from a function (0.68.6). A fix changes the index's
fingerprint / FORMAT, so it rebuilds every site's index.

## Proposed fix
Give the index the definitions of plugin fields (stored keys): honour
`search: false` and leave out fields of sections with a `role` and, as for template
fields, selects.

## Done when
The value of a role-restricted plugin field is not found by `search()`, a plugin's
plain text field still is, and a test covers both.
