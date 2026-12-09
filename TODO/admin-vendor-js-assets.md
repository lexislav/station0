---
title: Admin JS libraries from third-party CDNs (ToastUI on `latest`)
status: open
priority: low
area: admin
created: 2026-12-07
related: [admin/templates/pages/edit.twig, admin/templates/pages/list.twig, admin/assets/admin.css, TODO/blocks-markdown-field-type.md, "PR #56 (dark mode, ToastUI dark theme + toolbar fix)"]
---

## Problem
The admin loads its third-party JS/CSS from CDNs at runtime:

- **ToastUI Editor** (NHN Cloud, MIT) in `pages/edit.twig`:
  `toastui-editor.min.css`, `theme/toastui-editor-dark.min.css` and
  `toastui-editor-all.min.js` from `uicdn.toast.com/editor/latest/`.
  Unpinned: a new ToastUI release reaches every site without a Station0
  change.
- **SortableJS** in `pages/list.twig` (tree) and `pages/edit.twig` (blocks,
  list rows) from `cdn.jsdelivr.net`, pinned to `1.15.2`.

## Why it matters / why deferred
- `latest` + our CSS on ToastUI's internal classes
  (`.toastui-editor-defaultUI-toolbar`, `.toastui-editor-mode-switch`,
  `.toastui-editor-dark …`, the re-parented mode switch, z-index 21 above
  its content) can break the editor silently after an upstream release.
- The admin needs these hosts: offline / intranet installs, a blocked or
  down CDN, or a strict CSP ⇒ no editor or no drag & drop.
- Privacy: every admin page load contacts third parties.
- Nothing is broken today; deferred as "consider on a long winter evening".

## Proposed fix
Options, cheapest first:
1. **Pin** ToastUI to an exact version (`/editor/3.x.y/`) and add SRI
   `integrity` + `crossorigin` to both libraries. Upgrades become a
   deliberate change.
2. **Bundle** the files into `admin/assets/vendor/` (served by the existing
   `/admin/assets` route, `?v=` cache-buster) — no third-party hosts at all.
   Record versions + licences (MIT) in a `README` there; a small script or
   console command to refresh them.
3. Either way: an upgrade check list — page editor (Markdown/WYSIWYG switch,
   image upload hook, toolbar ⋯ overflow, dark theme), tree drag & drop,
   block / list-row drag & drop in the page editor.

## Done when
- No `latest` URL in the admin; versions are pinned (and preferably
  bundled), with SRI if still loaded from a CDN.
- Page editor and tree work without access to `uicdn.toast.com` /
  `cdn.jsdelivr.net` (if bundled).
- CHANGELOG + CLAUDE.md (Admin UI) say where the libraries come from and
  how to upgrade them.
