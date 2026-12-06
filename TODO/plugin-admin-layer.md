---
title: Plugin admin layer — menu placement, plugin kinds, site-local plugins, form helpers, richer settings
status: open
priority: low
area: plugin
created: 2026-12-06
related: [docs/plugins.md, src/Plugin/Registrar.php, src/Plugin/PluginSettings.php, src/Plugin/Plugins.php, admin/templates/pages/_fields.twig, src/Service/FieldOptions.php]
---

## Problem

Plugin settings (`Registrar::settings()`, the Site Settings → Plugins list)
shipped in 0.15.9. The rest of the original admin-layer plan did not:

1. **Menu placement.** `adminNav()` only adds top-level tabs. There is no
   way to put a plugin item under a "Settings" / "Plugins" section or into a
   `NavGroups` group, so many plugins crowd the menu. Settings pages with an
   `editor` role have no link of their own (Site Settings is admin-only);
   plugins have to add an `adminNav()` tab for them.
2. **Plugin kinds.** All plugins are equal. No `Plugin::kind()`
   (`system` = config only, `feature` = editor-visible with settings).
3. **Site-local plugins.** Only bundled or Composer classes. No
   `site/plugins/<Name>/Plugin.php` convention like `site/tasks/`.
4. **Form helpers for custom plugin screens.** No supported way to render
   fields with `pages/_fields.twig` (+ `collectFields()`), resolve selects via
   `FieldOptions`, use the upload endpoints or follow the 422 + `errorKey`
   pattern; the redirects plugin rebuilt its own forms. The settings page
   renders its own small form for the same reason.
5. **Richer settings.** Setting types `image` / `file` (where would uploads
   live?), `list`, and `select` with `options_from` are refused for now.
   No per-field role.

## Why it matters / why deferred

Settings were the part the `seo` plugin needed (AI toggles,
`TODO/plugin-seo-admin.md`). The rest has no plugin asking for it yet —
design it against the first one that does.

## Proposed fix

- `adminNav(..., section: 'main'|'settings'|<group id>)`; a settings item
  automatically in the chosen section when the role allows it.
- Optional `Plugin::kind()`; show it in the Plugins list.
- Site-local plugins: either autoload `site/plugins/<Name>/` under a site
  namespace, or document PSR-4 in the skeleton's `composer.json`. Keep
  "unlisted plugin is never loaded" either way.
- A helper (Twig partial + PHP) to render a field set and parse / validate
  posted values; the settings page then uses it too.
- Uploads for settings: store files in `site/content/_plugins/<name>/`,
  served through `/media/_plugins/…` or similar.

## Done when

- Each item above is implemented or explicitly rejected in `docs/plugins.md`
  ("Not in this version"), with `tests/Plugin/` coverage for what lands.
