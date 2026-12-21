---
title: bin/console builds bare repositories — tasks run by the spawn worker see a different site than inline runs
status: open
priority: medium
area: console
created: 2026-12-21
related: [bin/console, src/Bootstrap.php, src/Service/TaskLauncher.php, TODO/code-dry-core.md]
---

## Problem
Several commands build the repositories by hand without the wiring the web
container has (Languages, shared page / plugin fields, `blockFields()`,
collation, role checker):

- `bin/console:653-654` (`task:list|run|worker`):
  `new ContentRepository(…, null, null, null, null, $taskIndex)` (no logger,
  no Languages, no shared fields, no block fields),
  `new CollectionRepository(…, $taskLanguages, null, $taskIndex)` (no block
  fields); no `collated()`; `TaskRegistry` without the role checker.
- `bin/console:297` (`thumbs:warm`), `:340` (`assets:relink`), `:480`
  (`collections:retitle`, block fields null).
- The real wiring: `src/Bootstrap.php:747-762`, `:1235-1240`, `:1352-1361`.

`TaskLauncher` runs admin / hook tasks with `spawn` (`console task:worker`)
by default when `exec()` exists; `fastcgi` / `inline` run inside the web
container. So one task behaves differently per runner:
`$task->pages()->in('en')` returns the default-language repository
unchanged (`ContentRepository::in()` returns `$this` without Languages),
pages have `lang = ''`, `translate: false` page fields are not shared,
title order is not collated. Collection translations saved from the CLI
(tasks, `collections:retitle`) skip `BlockMerge::stripBody()`. AGENTS.md
tells site authors to use `in('en')` in tasks.

Related: the main PDO is opened twice — `Bootstrap.php:230-252` (`busyMs`,
plugin migrations) and `bin/console:50-59` (neither), so `user:*` commands
don't wait on a lock the web app holds.

## Why it matters / why deferred
Wrong results in multilingual tasks, only in the default runner, with no
error. No test runs `task:run` / `task:worker`. Found in the core review of
2026-12-21.

## Proposed fix
Take the services from `Bootstrap::container()` in these commands, as
`cache:clear`, `search:rebuild`, `user:2fa-reset` and plugin commands already
do. A background worker can afford the container. If a command must avoid
Twig, add `Bootstrap::contentRepository($config, $c)` /
`collectionRepository()` statics used by both the container and the console,
and one `Bootstrap::pdo($config, $plugins)` for the main PDO.
Pitfall: the container in CLI needs the same env as the web
(`TemplateBlocks` → Twig for the shared-field closure; keep it lazy).

## Done when
- A console test on a two-language `TestSite`: a task reading
  `pages()->in('en')` gets the English page; a task saving a collection
  translation strips shared block fields.
- No `new ContentRepository(` / `new CollectionRepository(` left in
  `bin/console`; one PDO factory.
- CHANGELOG entry.
