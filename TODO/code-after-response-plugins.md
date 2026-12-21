---
title: IndexNow and Analytics re-implement AfterResponse without the non-FPM flush — responses wait for the job
status: open
priority: medium
area: code
created: 2026-12-21
related: [src/Support/AfterResponse.php, src/Plugin/Seo/IndexNow.php, src/Plugin/Analytics/Collector.php, TODO/plugin-seo-followups.md, TODO/plugin-analytics-sqlite-network-storage.md]
---

## Problem
`Support\AfterResponse` (`:37-61`) closes the session, calls
`fastcgi_finish_request()` **or else** flushes every output buffer and
`flush()`es, then runs the jobs and logs a throwing one. Two plugins have
their own copy without the else-branch:

- `src/Plugin/Seo/IndexNow.php:328-345`
- `src/Plugin/Analytics/Collector.php:331-353`

Both constructors already take a `?\Closure $defer`, but the service
factories never pass one (`Seo/Plugin.php:401-411`, `Analytics/Plugin.php`
around `:128-149`), so the `register_shutdown_function` fallback is always
used. Under mod_php or `php -S` PHP runs shutdown functions before the
output buffers are flushed, so the client waits: every counted page view
waits for the analytics SQLite write (up to the busy timeout under
contention), and an editor's save waits for the IndexNow POSTs (up to the
10 s timeout). The copies also don't catch / log a throwing job, two
shutdown functions race to finish the response, and the core test hooks
(`manual: true`, `pending()`, `run()`) don't cover them. Under PHP-FPM all
three behave the same.

## Why it matters / why deferred
Slower page views and admin saves on non-FPM hosting; duplicate code. Found
in the core and plugin reviews of 2026-12-21 (C5, D1-10, D2-14).
`TODO/plugin-seo-followups.md` (IndexNow) notes the open connection; this is
the fix for it.

## Proposed fix
Pass `defer: fn (callable $job) => $c->get(AfterResponse::class)->defer($job)`
in both service factories and delete the `register_shutdown_function`
fallback branches. Keep `flush()` for the tests that call it.
`TaskLauncher.php:175-185` uses `fastcgi_finish_request` only when it exists
— fine, leave it.

## Done when
- Both plugins defer through `AfterResponse`; no `register_shutdown_function`
  in `src/Plugin/`.
- A test with `AfterResponse` in `manual` mode: a counted view / an IndexNow
  ping is pending after the response and done after `run()`.
- The IndexNow bullet in `TODO/plugin-seo-followups.md` is updated.
- CHANGELOG entry.
