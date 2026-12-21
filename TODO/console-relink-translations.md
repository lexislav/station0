---
title: assets:relink skips translation files
status: open
priority: low
area: console
created: 2026-12-21
related: [bin/console, TODO/code-legacy-paths.md]
---

## Problem
`console assets:relink` rewrites `/media/<page>/x.jpg` to `x.jpg` only in each
page's default file (`$page->filePath`). `page.<lang>.txt` keeps the absolute
references. Checked on 2026-12-21 on a two-language site.

## Why it matters / why deferred
Those references break when the page is moved. It is a one-off migration
command and `TODO/code-legacy-paths.md` lists it as a candidate for removal,
so it may not be worth fixing. Found next to the console container change.

## Proposed fix
Decide on removal first. If it stays, also rewrite the translation files of
every page (`$repo->in($code, true)`, `translationFile`).

## Done when
- The command is removed, or a console test shows `page.en.txt` relinked.
