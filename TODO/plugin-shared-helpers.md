---
title: Bundled plugins — shared helpers (Seo\Text to Support, CSV, system paths, date labels)
status: open
priority: low
area: plugin
created: 2026-12-21
related: [src/Plugin/Feed/Feeds.php, src/Plugin/Seo/Resolver.php, src/Plugin/Redirects/Store.php, src/Plugin/Analytics/Plugin.php, src/Plugin/Redirects/Plugin.php, TODO/code-dry-core.md, TODO/code-after-response-plugins.md]
---

## Problem
From the plugin reviews of 2026-12-21 (D1-11, D2-12, D2-13, D2-16):

1. **Feed depends on the SEO plugin's namespace.** `Feed/Feeds.php:7` uses
   `Station0\Plugin\Seo\Text` (`plain()`, `fromMarkdown()`, which builds its
   own `GithubFlavoredMarkdownConverter`). Also duplicated:
   `Feeds::fromThumb()` (`:404-410`) = `Resolver::mediaFromThumb()`
   (`:420-427`, same regex); `Feeds::pick()` (`:478-486`) =
   `Resolver::pick()`; site name / origin resolution
   (`Feed/Plugin.php:179-187`, `Seo/Plugin.php:319-323`); `Feeds::absolutize()`
   vs `Markdown::absolutize()` / `link()` (the latter also localizes). The
   feed ignores `seo.canonicalBase`, so feed URLs and canonicals can name
   different hosts. `Feed/Plugin.php:59` says "else the request's" — there
   is no request fallback; an empty `baseUrl` gives relative `<link>`s
   (invalid RSS).
2. **CSV export twice**: `csvCell()` is byte-identical in
   `Redirects/AdminController.php:404-407` and
   `Analytics/AdminController.php:147-150`, with the same `php://temp` +
   `fputcsv` + header boilerplate (`:373-407` / `:117-150`).
3. **"System paths" built three times**: `Analytics/Plugin.php:265-289`
   (`skipPaths`), `Redirects/Plugin.php:307-320` (`reservedPrefixes`),
   `Redirects/Store.php:42-50` (`forConfig`). Each collects adminPath,
   `/thumb` (+ `/media`, `/_s0`), `Plugins::reservedPaths()`, loginPath,
   action paths with its own try / catch. `Store::forConfig()` (for site
   tasks) has only adminPath, `/thumb` and loginPath, so a task can add
   rules the admin would refuse (action paths, `/robots.txt`,
   `/sitemap.xml`). Check what the 0.60.4 reserved-path fix added before
   writing a fourth copy.
4. **Date labels / strings**: `date('j. n.', …)` in `Redirects/Charts.php:27`
   and `Analytics/AdminController.php:217` — Czech style in the English
   admin. 19 plugin strings repeat core admin strings (Edit, Delete,
   Cancel, Filter, …), several repeated across both plugins. Three small
   date-offset helpers (`Log::day()`, `Report::shift()` / `isDay()`,
   `Store` `strtotime(… -N days)`).

## Why it matters / why deferred
Maintenance, plus two small bugs (incomplete `forConfig()`, feed host /
relative links). Nothing urgent.

## Proposed fix
1. Move `Text` to `Station0\Support\Text` (keep a `class_alias` in the SEO
   namespace), let it use the core converter;
   `ThumbService::sourceOf(string $thumbUrl)` next to the URL builder; one
   `pick()`; feed base = `seo.canonicalBase` when the SEO plugin is on, and
   fix the comment / docs (or add a request fallback).
2. `Support\Csv::cell()` + `Csv::response($response, $filename, iterable
   $rows)`; both plugins (and core CSVs) use it.
3. One core helper, e.g. `Plugins::systemPaths(ContainerInterface)`
   memoized per request, used by both plugins and by `forConfig()` (pass
   the container or the list).
4. `Charts::dayLabel()` by admin locale; plugins use core lang keys for
   generic words; merge the date helpers with `TODO/plugin-redirects-log-clock.md`.

## Done when
- Feed no longer imports from `Station0\Plugin\Seo`; a test with
  `canonicalBase` checks feed URLs.
- One `csvCell` in `src/`; one system-path list; a test that
  `Store::forConfig()` refuses an action path.
- English admin chart labels in English date format.
