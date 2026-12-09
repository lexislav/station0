---
title: Collection form — image preview of a `section: meta` field loads a relative URL (404)
status: open
priority: low
area: admin
created: 2026-12-09
related: [admin/templates/collections/_fields.twig, admin/templates/collections/form.twig]
---

## Problem
Skeleton demo `/admin/collections/people/ada-novak/edit`: the `photo` field
(`section: meta`) renders `<img id="prev-photo" src="photo.jpg">`, which the
browser requests as `/admin/collections/people/ada-novak/photo.jpg` → 404.
The file exists next to `item.txt`. Seen while checking 0.19.0; not caused by it
(the plain GET of the form shows it too).

## Why it matters / why deferred
Only a broken preview thumbnail; out of scope of the required-fields work.

## Proposed fix
Find what sets the bare filename (the meta-card include context or the upload
JS) and build the `/media/_collections/…` + `|thumb` URL like the main-column
image fields do.

## Done when
The preview shows the photo; an app test asserts the `src` of `#prev-photo`.
