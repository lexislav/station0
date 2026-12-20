---
title: Focus mode for the page editor (quiet, Gutenberg-like writing view)
status: open            # draft plan — scope to be agreed before work starts
priority: low
area: admin
created: 2026-12-21
related: [admin-ui-redesign.md, admin/templates/pages/edit.twig, admin/templates/pages/_block_item.twig, admin/assets/admin.css, admin/assets/markdown-field.js, admin/templates/layout.twig]
---

## Problem
The page form (`pages/edit.twig`) always shows the whole admin: sidebar,
sticky `.edit-head`, the `.edit-aside` column (visibility, address, meta
fields, files), language tabs, editor tabs, and every block as a framed
card with its `.block-header` (handle, label + icon, ↑ ↓ ← →, ×, mode
switch, *Insert block*) plus the ToastUI toolbar of each text block and the
add-block toggles. For writing a longer text this is noise: the content is
a narrow strip between controls.

Wanted: a **focus mode** that hides as much of the interface as possible —
block frames, headers, toolbars, side columns — so the page reads like a
document, close to the WordPress block editor (Gutenberg): content in one
centred column, controls appearing only on the block you are in.

## Why it matters / why deferred
Writing is the most frequent editor task; the page editor is built for
structure, not for reading flow. Not urgent — nothing is broken — and the
full Gutenberg look depends on block previews (phase 3), which is a larger
piece of work. Phases 1–2 are realistic as one release each.

**Is the Gutenberg look reachable?** Partly, cheaply; fully, only with
previews:
- Text blocks (ToastUI WYSIWYG) can look like the page almost for free:
  no frame, no toolbar until focused, site-like typography → most of the
  Gutenberg feel for text-heavy pages (phases 1–2).
- Other blocks are **forms** built from `schema.yaml` (inputs, image
  fields, lists), not visual blocks. Gutenberg shows each block as it will
  look on the site and edits in place / in a side panel. Matching that
  needs a rendered preview of each block in the admin with its fields in a
  popover / panel — phase 3, the expensive part.

## Proposed fix

### Phase 1 — quiet mode (CSS + a little JS, no server change)
- Toggle `html.edit-focus` (button in `.edit-head`, shortcut e.g.
  Cmd/Ctrl+Shift+F, outside inputs; Esc leaves when no dialog / menu is
  open). Remembered per browser (`localStorage s0_editFocus`), set in
  `<head>` like `s0_sidebar` / `s0_pagesView` to avoid a flash.
- In focus mode:
  - sidebar and `.edit-aside` hidden (aside reachable via a "Page
    settings" button that slides it in as a drawer — required-field errors
    and conflicts may point there);
  - `.edit-head` reduced to breadcrumb-less minimum: Save (+ dirty dot),
    exit focus, maybe Preview; fades while typing, returns on mouse move /
    scroll up (keep `--edit-head-h` correct for the sticky ToastUI
    toolbars);
  - content column centred at `--measure` (title bigger, as the page
    heading); editor tabs stay but quiet; page fields fieldset quiet
    (no legend box);
  - blocks without border / background / padding box; `.block-header`
    and the ToastUI toolbar visible only on `:hover` / `:focus-within`
    of that block (**opacity + pointer-events, not `display: none`**, so
    keyboard focus still reaches the controls and Sortable handles keep
    working); empty space between blocks for a hover "+" inserter
    (reuse `#block-add-menu` via `setAddMenu()` / `addBlock(type, into,
    before)`) instead of the two `.block-add-toggle` bars;
  - optional "dim others": blocks other than the focused one at reduced
    opacity (sub-option, off by default).
- Must keep working: Cmd+S, dirty flag / `beforeunload`, `invalid`
  handler opening tabs and collapsed blocks (also when the field is in the
  hidden aside → open the drawer), `structureLocked` translations, Layout
  block (`.is-layout`, nested `.col-blocks` — columns side by side but
  frameless, column gutters visible on hover), paste notices, split /
  insert notices, upload tray, image field lightbox, dark mode (tokens
  only, both token sets), drawer layout below 761 px.
- Collection item form (`collections/form.twig`) gets the same class for
  free where markup matches; check, don't force.

### Phase 2 — editor typography (optional site stylesheet)
- Text in ToastUI WYSIWYG and markdown fields styled like the site:
  config `admin.editorStyles` (path to a site CSS, e.g.
  `public/assets/editor.css`) loaded only in focus mode, rules scoped
  under `.edit-focus .ProseMirror` (document the scoping; never load the
  whole `site.css` unscoped into the admin). Fallback = a neutral serif /
  reading style in `admin.css`.
- Admin CSP: a stylesheet is fine (`style-src` not restricted), fonts from
  third parties are the site's choice.

### Phase 3 — block previews (the real Gutenberg feel), separate decision
- Non-text block shown as its rendered HTML; click / Enter = edit its
  fields in a popover or the drawer, Esc = back to preview.
- Server: `POST {adminPath}/pages/{path}/block-preview` (block JSON +
  page path + lang) → `BlockRegistry::render()` with the posted, unsaved
  data (`resolveFields()` for media refs, page-local images resolved
  against the page), no cache, returns HTML.
- Isolation: render into a sandboxed `<iframe srcdoc>` (no scripts — keeps
  the admin CSP intact) or a shadow root with the site's block CSS
  (`admin.editorStyles` again). Iframe = safe but needs auto-height;
  shadow root = lighter but site CSS that targets `body` / globals breaks.
- Cost / pitfalls: debounce re-render on field change, a page with many
  blocks = many requests (batch endpoint), blocks whose template needs
  page context (`page`, `fields`, `container` in columns), templates that
  throw (`<!-- block:x render error -->` → show the form instead),
  Twig globals of the public site (`url()`, `t()`, current language) in an
  admin request, members-only media.
- Only after phases 1–2 are in use and the need is confirmed.

## Done when
- Phase 1: toggle + shortcut + remembered state; sidebar / aside / block
  chrome hidden, controls on hover / focus-within and keyboard-reachable;
  hover inserter; save, dirty flag, required-field errors, conflicts,
  translations with locked structure and the Layout block all work in
  focus mode. Tests: `PageBuilderLayoutAppTest` / `PageEditLayoutAppTest`
  (markup: toggle, head script, drawer button), a JS test for the toggle /
  inserter logic if it is not trivial (`tests/js/…` via a `*JsTest`).
  Docs: README admin section + CHANGELOG; skeleton `/guide/admin`
  topic + screenshot re-take (`scripts/screenshots/`).
- Phase 2: `admin.editorStyles` documented (scoping rules), demo
  `editor.css` in the skeleton.
- Phase 3: own TODO / design note before implementation.
