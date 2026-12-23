---
title: Comparisons show a different order of keys in a block as a change
status: open
priority: low
area: content
created: 2026-12-23
related: [src/Support/ContentDiff.php, src/Controller/Admin/PageController.php, docs/content-history.md]
---

## Problem
`ContentDiff::text()` dumps structures as YAML in the order the keys are
stored. The form writes a list row in schema order, a hand-written file has
its own. The edit-conflict notice of `/guide/media` in the demo (gallery rows
written `src, alt, caption`) therefore lists every row as changed although
only the title differs.

## Why it matters / why deferred
An editor deciding whether to overwrite sees changes nobody made. Nothing
wrong is stored, and the history itself ignores key order when it decides
whether a save is a change. Found while taking the skeleton's screenshots for
0.61. Not checked: whether the History screen and the review of proposals show
it too; they use the same class.

## Proposed fix
Before comparing, bring both sides to the same key order (keep the order of
`$after`, append keys only `$before` has; lists keep their row order), at every
depth.

## Done when
- A test: rows that differ only in key order give no diff row, a real change
  in such a row shows only that change.
- CHANGELOG entry.
