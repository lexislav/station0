---
title: Admin redesign — remaining screens and leftovers
status: open
priority: medium
area: admin
created: 2026-12-07
related: [admin/assets/admin.css, admin/templates/layout.twig, admin/templates/pages/edit.twig, src/Service/TemplateBlocks.php, TODO/admin-translation-side-by-side.md]
---

## Problem
Phases 1–3 are done: design tokens + sidebar, the page edit layout
(header, tabs, meta column, add-block picker), and the manifest layout
(`tabs:`, `tab:`, `section: meta`, `width:`, `type: info`). Collection item
forms keep the old one-column layout (with the field grid), and the other
screens still use the phase-1 styling only.

## Why it matters / why deferred
Editing pages is the most frequent admin task. Split into phases so each
lands as its own release; design mockup: claude.ai artifact
"Station0 admin — návrh nového UI" (Editace stránky, Struktura webu).

## Proposed fix
- **Phase 2 leftovers.** Page files list in the meta column; the same
  layout for collection items (`collections/form.twig`); block icons in the
  block headers; switching the template on a new page does not re-fetch
  the palette (as before).
- **Phase 3 leftovers.** `width` in list item sub-fields, plugin settings
  and task params; `tabs` for collections (`_collection.yaml`); the
  skeleton's `/guide` topic and AGENTS.md for the new manifest keys.
- **Phase 4 — other screens.** Structure tree (columns: status, template,
  updated), collections / items, tasks, settings, users, sign-in.
  A personal profile page (own e-mail / password) behind the user block
  at the bottom of the sidebar — there is none yet. Optional:
  one sidebar entry per stream, ⌘K search (needs `TODO/content-search.md`).

## Done when
- The leftovers and phase 4 are released; this file is deleted with the
  last one.
