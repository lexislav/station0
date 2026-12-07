---
title: Admin dark mode — per-user choice System | Dark | Light
status: open
priority: low
area: admin
created: 2026-12-07
related: [TODO/admin-ui-redesign.md, admin/assets/admin.css, admin/templates/profile.twig, "PRs #51–#55 (admin redesign phases 1–5)"]
---

## Problem
The admin has only a light theme. Users who work in a dark environment, or
who set their OS to dark, get a bright admin with no way to change it.

## Why it matters / why deferred
Comfort and accessibility (glare, long editing sessions). This is the last
phase of the admin redesign (phase 6). It needs the design tokens from
phase 1 and the profile page from phase 4, so it waits until those PRs land.

## Proposed fix
- **Setting:** on the profile page (`/admin/profile`), "Appearance":
  System (default) | Dark | Light. Store it per user, either in a small
  table such as `station0_user_prefs` (`user_id`, `key`, `value`) or as a
  `theme` column. Do not use a cookie only: the choice should follow the
  account to another browser. Optionally mirror it to localStorage so the
  first paint does not flash.
- **Applying it:** `layout.twig` sets `<html data-theme="dark|light">` when
  the user chose one. With *System*, no attribute is set and
  `@media (prefers-color-scheme: dark)` decides. Sign-in pages (no user
  yet) follow the system setting.
- **Tokens:** a dark set of the `:root` tokens in `admin.css`, under
  `[data-theme="dark"]` and under
  `@media (prefers-color-scheme: dark) { :root:not([data-theme="light"]) … }`.
  The tokens to cover are canvas, sidebar, surfaces, borders, text, the
  accent (bottle green needs a lighter variant for contrast on dark),
  status colours and shadows. Set `color-scheme: dark` so native inputs,
  date pickers and scrollbars follow.
- **Audit hard-coded colours.** Check for hex values left outside the tokens:
  - `#fff` backgrounds (blocks, cards), `.avatar` `#cfe3d6`, the task output
    `<pre>`, page-local `<style>` in `pages/list.twig`;
  - ToastUI (it has a dark theme class `toastui-editor-dark`; toggle it from
    the resolved theme);
  - plugin panels and templates (`seo` preview, `redirects`): they should use
    tokens only;
  - thumbnails, SVG icons (`currentColor`), focus rings.

## Done when
- The profile page offers System / Dark / Light; the choice is stored per
  user and applied on every admin page, with no light flash on load.
- With System, switching the OS theme switches the admin.
- Every admin screen (tree, page edit including ToastUI, collections, users,
  tasks, settings, plugin pages, sign-in) is readable in dark mode with AA
  contrast for text and the primary button.
- Tests: the profile saves the preference (422 for an unknown value);
  `layout.twig` renders `data-theme` for a stored choice and none for System.
- Docs: CHANGELOG, CLAUDE.md (Admin UI), `TODO/admin-ui-redesign.md` lists it
  as phase 6 until done.
