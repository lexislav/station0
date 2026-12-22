---
title: An inline / fastcgi hook run from a public translated URL reads content in that language
status: open
priority: low
area: tasks
created: 2026-12-21
related: [src/Service/TaskRegistry.php, src/Service/TaskLauncher.php, src/Service/VisibilityHorizon.php]
---

## Problem
`visibility.changed` is dispatched by the first request after a scheduled
moment, public ones included. When that request is `/en/…` and the task runs
inside it (`runner` `inline` or `fastcgi`, or `'background' => false`),
`Languages::current()` is `en`, so `$task->pages()` / `$task->collections()`
read English: `find()` returns the translation (`lang` = `en`, null when
untranslated in `404` mode) and `save()` writes the translation file. The
`spawn` worker and `task:run` always start in the default language.

Checked on 2026-12-21: two-language site, `tasks.runner: inline`, a hook on
`visibility.changed`, GET `/en/about` ⇒ `$task->pages()->find('/about')->lang`
is `en`.

## Why it matters / why deferred
The result depends on which visitor came first. Narrow: multilingual site,
no `exec()`, a `visibility.changed` hook that doesn't name its language.
Found while making the console use the web app's container; the fix is in
`TaskRegistry`, which that change did not touch.

## Proposed fix
In `TaskRegistry::run()` set the current language to the default for the
`run` closure and restore it in the `finally` (the registry needs
`Languages`, or two closures). Restoring matters for `inline`: the page render
that triggered the hook goes on afterwards.

## Done when
- A test: an inline `visibility.changed` run triggered by `/en/…` reads the
  default language, and the response is still English.
- CHANGELOG entry.
