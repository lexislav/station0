---
title: Admin redesign — remaining screens and leftovers
status: open
priority: medium
area: admin
created: 2026-12-07
related: [TODO/admin-dark-mode.md, admin/assets/admin.css, admin/templates/layout.twig, admin/templates/pages/edit.twig, src/Service/TemplateBlocks.php, TODO/admin-translation-side-by-side.md]
---

## Problem
Phases 1–5 are done: design tokens + sidebar, the page edit layout
(header, tabs, meta column, add-block picker), the manifest layout
(`tabs:`, `tab:`, `section: meta`, `width:`, `type: info`), and the other
screens (tree columns, collection item form in the editor layout, lists,
profile page with own password), and the leftovers (page files list,
block header icons, `width:` everywhere, collection tabs). What is left is
below.

## Why it matters / why deferred
Editing pages is the most frequent admin task. Split into phases so each
lands as its own release; design mockup: claude.ai artifact
"Station0 admin — návrh nového UI" (Editace stránky, Struktura webu).

## Proposed fix
- **Phase 6 — dark mode** (last): per-user System | Dark | Light on the
  profile page; see `TODO/admin-dark-mode.md`.
- Changing one's own e-mail on the profile page (needs Delight's
  confirmation flow).
- Switching the template on a new page does not re-fetch the block palette
  (as before).
- The skeleton's `/guide` topic and AGENTS.md for the new manifest /
  collection keys (`tabs:`, `tab:`, `section: meta`, `width:`, `type: info`,
  block `icon:`) — once released.
- Optional: one sidebar entry per stream, ⌘K search (needs
  `TODO/content-search.md`).

## Done when
- The leftovers are released; this file is deleted with the
  last one.
