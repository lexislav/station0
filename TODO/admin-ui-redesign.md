---
title: Admin redesign — page edit layout, manifest tabs / widths / info fields, remaining screens
status: open
priority: medium
area: admin
created: 2026-12-07
related: [admin/assets/admin.css, admin/templates/layout.twig, admin/templates/pages/edit.twig, src/Service/TemplateBlocks.php, TODO/admin-translation-side-by-side.md]
---

## Problem
Phase 1 (design tokens, components, sectioned / collapsible sidebar) is done.
The page edit form is still one long column: title, slug, template, meta
title, visibility, page fields, plugin sections and the builder one after
another. Fields cannot sit side by side, and a template cannot give editors
instructions inside the form.

## Why it matters / why deferred
Editing pages is the most frequent admin task. Split into phases so each
lands as its own release; design mockup: claude.ai artifact
"Station0 admin — návrh nového UI" (Editace stránky, Struktura webu).

## Proposed fix
- **Phase 2 — edit layout.** Header (breadcrumb, language switch, Preview,
  Save ⌘S), large title input with the state pill, tabs, right meta column
  (Publication: status / from / until / date / listing; URL + template;
  page files; last change + delete). Default tabs: Content (page fields +
  builder) and Visibility & SEO (plugin sections incl. the SEO preview).
  Move edit.twig's `<style>` / JS to `admin/assets/` files.
- **Phase 3 — manifest.** In `<template>.blocks.yaml`:
  `tabs: {id: {label, fields: [...], blocks: bool}}`; per field
  `width: 1/1 | 1/2 | 1/3 | 2/3 | 1/4` (12-column grid, also in block
  schemas, collections, plugin settings); `type: info` (Markdown text, never
  stored); `section: meta` (field in the right column). `TemplateBlocks` +
  `PageFields` + `FieldSchema`, docs, tests.
- **Phase 4 — other screens.** Structure tree (columns: status, template,
  updated), collections / items, tasks, settings, users, sign-in.
  A personal profile page (own e-mail / password) behind the user block
  at the bottom of the sidebar — there is none yet. Optional:
  one sidebar entry per stream, ⌘K search (needs `TODO/content-search.md`).

## Done when
- Each phase above is released, with `tests/Admin/` coverage for the
  manifest keys and the edit form structure; this file is deleted with the
  last one.
