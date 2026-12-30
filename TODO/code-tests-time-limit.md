---
title: The whole test suite in one process stops at PHP's 120 s limit
status: open
priority: low
area: code
created: 2026-12-30
related: [src/Controller/Admin/SettingsController.php, tests/Admin/DatabaseCheckAppTest.php]
---

## Problem
`vendor/bin/phpunit tests/Admin` (and so `composer test`) ends with "Maximum
execution time of 120 seconds exceeded" near its end, on `main` (0.67.0) too.
`SettingsController` calls `set_time_limit(120)` for the database check;
`DatabaseCheckAppTest` runs that inside the PHPUnit process, and the limit then
holds for all tests after it.

## Why it matters / why deferred
Nothing is wrong on a site. But the suite has no result in one run; per file every
test passes. Found while working on the SQLite repair, unrelated to it.

## Proposed fix
Reset the limit after each test that boots the app (`set_time_limit(0)` in
`BootsApp`'s tear-down), or leave the limit alone when `PHP_SAPI === 'cli'`
(`SqliteRepair::run()` and `check()` set one too).

## Done when
`composer test` runs to its end in one process.
