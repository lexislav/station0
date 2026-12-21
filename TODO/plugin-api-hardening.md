---
title: Plugin API hardening — migrations lock, settings validation, field prefix collisions
status: open
priority: low
area: plugin
created: 2026-12-21
related: [src/Plugin/Migrations.php, src/Plugin/PluginSettings.php, src/Plugin/PluginFields.php, src/Plugin/Registrar.php, src/Service/TemplateBlocks.php, TODO/plugin-admin-layer.md]
---

## Problem
From the plugin review of 2026-12-21 (D1-7, D1-8, D1-9):

1. **Migrations run without a lock or re-check** (`src/Plugin/Migrations.php:23-51`).
   The applied list is read once, outside a transaction; each migration runs
   in a deferred transaction. Two concurrent first requests both run the
   SQL; the loser fails on the DDL or the `station0_migrations` key and
   rolls back. Exactly-once holds, but a false `Migration '…' failed` error
   is logged. A migration that really fails is re-run and re-logged on every
   request (it runs in the PDO factory).
2. **Plugin settings validation is narrower than the schema suggests**
   (`src/Plugin/PluginSettings.php:197-201`). A `select` accepts `''` even
   when `''` is not an option; `number` `min` / `max` / `step` and `color`
   format are not checked (`PageFields::typed()` only trims / casts).
   Correctness rests on each plugin's `configure()`. Only admins (or the
   role a plugin declares) reach the form; bundled plugins check their own
   values, so no live impact today.
3. **Plugin field prefixes can collide** (`PluginFields::prefix()`
   `:39-42`; `Registrar::pageFields()` checks duplicates within one plugin
   only). `my-plugin` + field `x` and `my` + field `plugin_x` both store
   `my_plugin_x`; a template manifest field `seo_description` is not
   dropped and shares the key with the SEO field (last writer wins in one
   save). Docs say "don't"; nothing enforces it.

## Why it matters / why deferred
Log noise and data-integrity hardening for third-party plugins; no bundled
plugin is affected today.

## Proposed fix
1. `Sqlite::transaction()` (BEGIN IMMEDIATE) per migration, re-check the id
   inside it, skip silently when present. Optionally remember a failure for
   the rest of the request.
2. In `save()`: a select value must be an option (`''` only when declared or
   no default); enforce `min` / `max` (and `step`) for numbers;
   `/^#[0-9a-f]{6}$/i` for colors. 422 with the field label like today.
3. In `Plugins::load()` reject (log + skip) a plugin whose prefixed field
   names collide with an already loaded plugin's; in `TemplateBlocks` drop
   manifest fields starting with an enabled plugin's prefix, with a log
   line.

## Done when
- A migrations test with two PDO connections: one applies, no error logged.
- `PluginSettingsAppTest`: empty select, out-of-range number, bad color ⇒
  422, nothing stored.
- Tests for both collision cases; `docs/plugins.md` states the rules.
