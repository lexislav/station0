---
title: Admin redesign — remaining screens and leftovers
status: open
priority: medium
area: admin
created: 2026-12-07
related: [admin/assets/admin.css, admin/templates/layout.twig, admin/templates/pages/edit.twig, src/Service/TemplateBlocks.php, TODO/admin-translation-side-by-side.md]
---

## Problem
Phases 1–6 are done: design tokens + sidebar, the page edit layout
(header, tabs, meta column, add-block picker), the manifest layout
(`tabs:`, `tab:`, `section: meta`, `width:`, `type: info`), and the other
screens (tree columns, collection item form in the editor layout, lists,
profile page with own password), the leftovers (page files list,
block header icons, `width:` everywhere, collection tabs), and dark mode
(phase 6: per-user System | Dark | Light on the profile page). What is left is
below.

## Why it matters / why deferred
Editing pages is the most frequent admin task. Split into phases so each
lands as its own release; design mockup: claude.ai artifact
"Station0 admin — návrh nového UI" (Editace stránky, Struktura webu).

## Proposed fix
- Changing one's own e-mail on the profile page (needs Delight's
  confirmation flow).
- Switching the template on a new page does not re-fetch the block palette
  (as before).
- The skeleton's `/guide` topic and AGENTS.md for the new manifest /
  collection keys (`tabs:`, `tab:`, `section: meta`, `width:`, `type: info`,
  block `icon:`) — once released.
- Optional: one sidebar entry per stream; ⌘K actions beyond search
  (jump to admin screens, "new page") — the ⌘K search itself is in
  `docs/search.md`.

## Done when
- The leftovers are released; this file is deleted with the
  last one.
