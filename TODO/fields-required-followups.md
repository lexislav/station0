---
title: Required fields — follow-ups (client checks the browser can't do, incomplete-content report)
status: open
priority: low
area: content
created: 2026-12-09
related: [src/Support/RequiredFields.php, admin/templates/_required_fields.js.twig, admin/templates/pages/edit.twig]
---

## Problem
0.19.0 checks `required` / list `min:` on the server for everything, but the
browser only for visible, editable inputs. Gallery image sub-fields (hidden
inputs), `file` fields (read-only input) and list row counts are reported only
after the round trip (422). Content published before a field became required
(or written by hand / tasks) is not flagged anywhere until its next save.
After a 422 re-render the Save button starts disabled (pre-existing: the form
counts as unchanged until the editor edits something).

## Why it matters / why deferred
Fine for the first version — the server message names the block, row and
sub-field. Matters for the magazine migration (~1,200 imported articles).

## Proposed fix
- `_required_fields.js.twig`: on submit while Published, check `[data-required]`
  hidden / read-only inputs and list `min` (`data-min` on `.list-field`) with
  `setCustomValidity()` on a visible proxy (the thumb label / upload button).
- A console command `fields:check [--template=…]` (and/or a tree badge) listing
  published pages / items whose required values are missing
  (`RequiredFields::missing()` over the index).
- Enable Save on a 422 re-render (`requiredMissing` / `errorKey` set).

## Done when
- Empty gallery `alt` / image, file and too few rows stop the save in the browser.
- `console fields:check` lists incomplete published content; test.
