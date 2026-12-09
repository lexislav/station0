---
title: Retake the page-editor screenshots in the get-station0 /guide
status: open
priority: low
area: docs
created: 2026-12-09
related: [get-station0 #42 (screenshot refresh script), admin/templates/pages/edit.twig]
---

## Problem
The Content tab of the page editor changed (labelled "Page details" /
"Content blocks", empty state, ⠿ drag handles on blocks and list rows).
The `/guide` topics of the skeleton (admin tour, page fields, page builder,
editor layout) carry admin screenshots taken before that.

## Why it matters / why deferred
The skeleton runs on released versions; the shots can only be retaken once
the change is in a release the skeleton requires.

## Proposed fix
After the release: in get-station0 run the screenshot refresh script from
#42 for the editor shots, check them, small PR.

## Done when
- The guide shows the new editor; this file is deleted in that follow-up
  (or in the library PR that records it done).
