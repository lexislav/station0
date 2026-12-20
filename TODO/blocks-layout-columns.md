---
title: Block "Layout" (columns) — 2–4 columns, each with its own blocks
status: open
priority: medium
area: blocks
created: 2026-12-20
related:
  - design canvas "Station0 admin — návrh nového UI", artboard Columns.dc.html (https://claude.ai/artifact/GPKxWhmFFwSiFYp5E5BTM4#artboard-Columns)
  - admin/assets/block-split.js (0.59 "Insert block" — a secondary way in only)
  - skeleton v0.59.0 blocks image / video (size content | wide | full)
---

## Problem

A page body is a flat YAML list of blocks (`PageRenderer::blocksOf()`).
Editors cannot put a text next to a photo, or three short columns side by
side: there is no container block. The 0.59 split-and-insert design left
"Layout" open because it needs nested blocks.

Wanted: a block **Layout** with 2, 3 or 4 columns (2 columns: 1:1, 1:2,
2:1), every column a small builder of its own (text, image, video…), the
types allowed in a column set by the template like `allowedBlocks`, and a
block in a column rendered at the column's width (image `sizes` / `|thumb`
included). Main criterion: an editor understands it at first sight.

## Why it matters / why deferred

Two-column "text + photo" is the most asked-for layout that the builder
cannot do today; sites work around it with special blocks (`features`,
`person`) that each re-implement columns. Deferred because nesting
touches every place that walks a body's blocks (render, admin JS,
translations, search, relations, required fields, SEO Markdown, paste,
revision diff) — none of them recurse today.

## Proposed fix

### Decisions

Decided with the user on 2026-12-20: one nesting level, drag between
page and columns, palette only where the template allows it, the layout
block can be deleted, pages only (no collections), unsupported nested
blocks kept as locked placeholders (variant c), gap and vertical
alignment left to the site's CSS. Nothing open.

- **Layout is a block of the builder of its own**, a sibling of Text,
  Image, Gallery: added with **+ Přidat blok** (top or end of the block
  list, `#block-add-menu`), its own card in `#block-list` with the usual
  block header (handle, ↑ ↓ ×), the columns inside its body. Moving or
  deleting the card moves / deletes the blocks in it. It is never part
  of a text block; the 0.59 "Insert block" in a text block is only a
  second way to add it (see block-split below).

- **One level only (decided).** A column holds blocks; a layout never
  holds a layout — the admin never offers it (column palette without
  `columns`, Sortable refuses the drop). A hand-written body with a
  nested layout gets the placeholder below. Covers the
  need, keeps every walker a two-level loop instead of a recursion with
  depth limits, and keeps the admin readable.
- **Unsupported blocks in a column = locked placeholder (decided,
  variant c).** A nested block whose type the template does not allow in
  columns (`columns.allowedBlocks`), an unknown type, or a layout inside a
  layout (hand-written file, import, a template changed later):
  - admin: a locked card "Šablona tento blok ve sloupci nepodporuje" with
    the block's type / label; not editable, not draggable (no handle,
    Sortable `filter: '.is-unsupported'`), only × to delete it on purpose;
  - save: written back **unchanged** — the whole YAML of the block, at the
    same place in the column; no 422, saving is never blocked;
  - site: not rendered (an HTML comment `<!-- block:<type> not supported
    in columns -->`, like an unknown type today);
  - details per area under "Admin builder", "Render" and "Rest of the
    system".
- **Gap and vertical alignment = site CSS (decided).** No block options
  and no gap / alignment modifier classes (only the layout and `reverse`
  classes). The `gap` used for `block_sizes()` comes from config
  (`blocks.gap`) and should match the site's CSS.
- **The look is entirely the designer's, CSS-framework agnostic
  (decided).** The core ships **no CSS and no inline styles** for the
  block — no grid, no CSS variables, no breakpoint. Its default template
  is bare markup with neutral classes; a site replaces it with its own
  `blocks/columns/template.twig` and may emit any markup and classes
  (Bootstrap `row` / `col-md-8`, Tailwind `grid md:grid-cols-3`, its own
  BEM…). The template gets everything needed to do that without
  hard-coding: `block.layout` (`1-2`), `layout.parts` (`[1, 2]`),
  `layout.count`, per column `fraction` / `span12` (span on a 12-column
  grid: 4 / 8), `index`, `empty`, `html`, and `block.stack`. The
  skeleton's `site.css` rules (below) are only the skeleton's demo look.
  Config `blocks.*` feeds only `block_sizes()` (image `sizes`); a
  designer whose grid differs passes their own `sizes` instead.
- **Layouts:** `1-1`, `1-2`, `2-1`, `1-1-1`, `1-1-1-1`. Three and four
  columns equal only: at the skeleton's 1040 px wide content a 1:2:1
  middle-heavy split leaves ~260 px side columns and 1:1:2 / 1:1:1:2 leave
  ~200 px — text breaks every two words, an image becomes a thumbnail.
  An uneven three-column need is rare and better as 1:2 with a list in
  the narrow column. The list is data (`Layout::LAYOUTS`), a template may
  narrow it (`columns.layouts`), adding more later is cheap.
- **Core block type `columns`**, built in like `text` (the builder needs
  special UI and the walkers need to know it); render template
  overridable by the site at `blocks/columns/template.twig`, else a core
  default (`@station0/blocks/columns.twig`). Label "Rozvržení" / "Layout"
  from the admin lang files.
- **Palette only where the template allows it (decided):** offered only
  when the template manifest's `allowedBlocks` lists `columns`.
  Recommendation for a template **without** `allowedBlocks` (= every
  block type): do **not** offer it there either — the layout only works
  with the site's CSS for the grid and the column-aware `sizes` of its
  image templates, so a designer turns it on per template on purpose.
  (The rule "no `allowedBlocks` ⇒ all blocks" then gets one exception;
  `TemplateBlocks` adds `columns` only when listed.) The skeleton lists it
  in its demo templates.
- **Pages only (decided):** page bodies; collection item bodies never
  offer it (`CollectionController` has no builder palette for it, a
  `columns` block in an item body renders like an unknown type).
- **Deletable (decided):** × on the layout card like any block. Empty
  layout ⇒ removed at once. With blocks ⇒ inline confirm (`role=
  alertdialog`): **Ponechat bloky na stránce** (default, Enter — the
  blocks are unwrapped at the layout's place, column after column, as
  normal top-level blocks), *Smazat i s N bloky*, *Zrušit*; both actions
  get the usual notice with *Vrátit zpět*. Recommended default = keep,
  because deleting content should never be the quick path.

### Storage (page body YAML)

```yaml
- type: text
  body: |
    # Naše pražírna
- type: columns
  layout: 1-2              # one of the layouts; unknown ⇒ 1-1 per count of columns
  stack: reverse           # optional, 2 columns only: column 2 first on phones
  columns:
    - blocks:
        - type: image
          src: prazirna.jpg
          alt: Pražicí buben
    - blocks:
        - type: text
          body: Pražíme v malých dávkách…
        - type: quote
          text: Dobrá káva se nepraží, ladí se.
```

- `columns` is a list of `{blocks: [...]}` maps (a map, not a bare list,
  leaves room for per-column keys later: `align`, `background`).
- Count of columns = count of the layout; extra entries are kept on read
  (never lost), rendered appended to the last column, removed by the next
  admin save (same rule as the admin's "3 → 2").
- Backward compatible: old bodies have no `columns` block; old Station0
  versions render it as `<!-- unknown block type: columns -->` (body
  content invisible but intact — note in the CHANGELOG).
- `FrontMatter` / body storage unchanged; `jsyaml.dump` already writes
  nested lists.

### A shared walker

New `Support\BodyBlocks`:
`each(array $blocks, callable $fn)` yields `[$block, $path]` for
top-level and nested blocks (`path` = `[3]` or `[3, 'columns', 1,
'blocks', 0]`), `nested(array $block): list<list<block>>`,
`isContainer($block)`, `flatten()`. Every consumer below uses it instead
of its own `foreach`, so the second level is written once.

### Render

- Unsupported nested blocks (see Decisions) are skipped:
  `BodyBlocks::supported($block, $columnsAllowed)` = type allowed in
  columns ∧ not `columns`; `renderBlock()` emits only the comment. The
  allow-list comes from `TemplateBlocks::columns($page->template)`, so the
  render key needs the template's manifest signature (already in
  `BlockRegistry::signature()` once manifests are added to it).
- `PageRenderer::renderBlock()`: `columns` ⇒ render each nested block with
  a **context** and hand the HTML to the columns template:
  `blocks/columns/template.twig` gets `block.layout`, `block.stack`,
  `columns` = `[{html, fraction, span12, index, empty, blocks}]`,
  `layout` = `{id, parts, count}`.
- Context for nested blocks: `BlockRegistry::render($type, $data,
  $pagePath, $context)` passes Twig var `container` = `{type: 'columns',
  layout: '1-2', column: 2, fraction: 0.667}` (`null` at top level).
  Templates that care read it; others are unaffected. So a block renders
  with its usual template inside a column too, and its template may look
  slightly different when nested (smaller heading, other `sizes`,
  no full-bleed) — or not at all.
- **Width / thumbnails:** new Twig function `block_sizes(map, default)`:
  at top level returns `map[size]`; inside a column returns a `sizes`
  string scaled by the fraction, e.g. 1/3 of 1040 px ⇒
  `(min-width: 1088px) 336px, (min-width: 720px) 31vw, calc(100vw - 3rem)`.
  Breakpoint + container width come from config
  `"blocks" => ["contentWidth" => 1040, "stackBelow" => 720, "gap" => 32]`
  (site CSS must agree; the skeleton documents it in `site.css`). Image /
  video / gallery templates in the skeleton switch to it; `|thumb(1200)`
  stays the fallback `src`. Text block `<img>` thumbnailing
  (`thumbnailImages()`) gets the column width as `thumbs.markdown`
  cap.
- **`size` select in a column:** a field key `columns: false` hides the
  field in a column (admin) and the renderer drops its value there, so
  `size: wide` from a block moved into a column cannot overflow. Image and
  video `size` get `columns: false` in the skeleton.
- Mobile: nothing in the core. Stacking, the breakpoint and `stack:
  reverse` (column 2 first on phones) are the site's CSS / template
  (the skeleton: `.columns--reverse` + `order`). An empty column is
  still passed to the template (`empty: true`), which decides whether to
  print it.
- Cache key unchanged (body mtime + schema signature already cover it);
  add the columns template mtime to `BlockRegistry::signature()`.

### Admin builder (`pages/edit.twig`)

Principle (decided 2026-12-20): **a block is one component, usable
anywhere** — in the page builder, nested in a layout column, later
perhaps elsewhere. The host (builder list, column) only provides the
place, the add menu and the move rules; the block brings its own header,
fields, editor and collect / render code. So the work here is mostly to
make the block item independent of `#block-list` (no global lookups in
`addBlock()` / `collectBlocks()` / `initTextEditor()`, the container is
passed in), not to build a second block UI.

Design: artboard Columns.dc.html. **A block in a column is the same block
as on the page (decided 2026-12-20)** — every type, not only text: the
same `_block_item.twig`, header, fields, image field, ToastUI editor,
*Vložit blok*, edited **in place** in its column. No cards, no separate
editor panel. Only differences: ← / → in the header (to the neighbouring
column), `size`-like fields with `columns: false` hidden. Narrow columns
(¼ of ~820 px ≈ 200 px) are handled by layout, not by another UI:
`.col .block-item` gets a container query — ToastUI toolbar items past
the width fold into its *more* menu, `width:` field cells
(`.fcell.w-1-2` …) stack to full width, the image field shows preview +
actions under it. ToastUI is built lazily in columns (preview until the
first click / focus, the `markdown-field.js` `lazy()` pattern of list
rows), so a page with many columns stays fast.

- Server render: `_block_item.twig` for `columns` = layout picker
  (`role=radiogroup`, buttons with ratio preview) + `.col-grid` of
  `.col` (`data-col`), each with `.col-blocks` (full
  `.block-item.is-nested` items, same partial) + "Přidat do sloupce".
- `collectBlocks()` today is `document.querySelectorAll('.block-item')` —
  would collect nested blocks twice. Change to `:scope > .block-item` of
  `#block-list`, and for a columns block build `columns: [{blocks:
  col.querySelectorAll(':scope > .block-item').map(collect)}]`.
  `blockItems()`, `updateBuilder()`, collapse memory, counters: top level
  only (`:scope >` is already used there).
- Unsupported nested block (placeholder): rendered server-side as
  `.block-item.is-unsupported[data-type]` with a hidden
  `<script type="application/json" class="block-raw">` holding the
  block's raw data (the whole parsed YAML map, `json_encode`, `JSON_HEX_TAG`
  — inside the admin CSP, not executed). `collectBlocks()` /
  `collectColumn()`: for `.is-unsupported` push
  `JSON.parse(el.querySelector('.block-raw').textContent)` as is, in DOM
  order — no `collectFields()`; so the save writes the block back
  byte-for-byte equal as YAML data (key order kept by `jsyaml.dump`).
  The placeholder has no inputs, no editor, no handle; × removes it after
  a confirm. `BlockMerge::align()` keeps it at its index.
- `addBlock(type, into = blockList, at = null)`: target container;
  `#block-tpl-*` templates reused; nested blocks get a `data-col-path`.
  Palette for a column = `columnsAllowed` (no `columns`).
- SortableJS (decided: drag between page and columns): one `group:
  'blocks'` shared by `#block-list` and every `.col-blocks`,
  `draggable: '.block-item'`, same `forceFallback`; `put` of a column
  refuses `data-type=columns` and types outside `columnsAllowed` (drop
  zone shows red), `#block-list` accepts everything. `onAdd` only toggles
  `.is-nested` (the block itself does not change), keeps its
  `data-block-id` (ToastUI survives), `updateBuilder()` + dirty.
  Structure-locked translations keep Sortable off everywhere. Keyboard:
  header buttons ← / → = to the end of the neighbouring column, ↑ / ↓ on the
  handle within a column; `announce()` "Přesunuto do sloupce 2, pozice 1".
- Layout switch to fewer columns: blocks of the dropped columns are
  appended to the last kept column, marked "přesunuto", notice with
  *Vrátit zpět* (keeps the previous DOM in memory for 15 s like
  block-split). Never deletes.
- Delete a layout: see Decisions (empty ⇒ at once; with blocks ⇒ keep /
  delete / cancel, undo).
- Main way in: `#block-add-menu` (`.builder-add-top` / `.builder-add-end`)
  lists `columns` like any block type; `addBlock('columns')` appends a
  top-level `.block-item[data-type=columns]` with an empty `1-1` layout.
- Secondary: `block-split.js`: `apply(anchor, type, cut, api)` already works with an
  anchor element; `api.addBlock(type)` must add into the anchor's
  container (`anchor.parentElement`). Palette passed per anchor:
  top-level text ⇒ page palette incl. `columns` (text split, a new empty
  `1-1` layout block inserted *between* the two text blocks — a sibling,
  never inside the text),
  text in a column ⇒ column palette.
- `initTextEditor()` / markdown fields / image-field / upload scope:
  `uploadScope` `block.<type>` must resolve the nested type — the posted
  `field` id gains no column info (rules are per type), but
  `UploadRules::forPage()` must accept a type allowed in columns even when
  not in the page palette.
- Paste as blocks (`paste-blocks.js` `plan()`): inside a column the new
  blocks go into the same column; `pasteTargets` filtered by the column
  palette.

### Template manifest

```yaml
allowedBlocks: [text, image, video, columns]
columns:
  allowedBlocks: [text, image, video, quote]   # default: page palette minus columns
  layouts: [1-1, 1-2, 2-1]                     # default: all
```

`TemplateBlocks::columns($template)`; `editorData()` → `columnsAllowed`,
`columnsLayouts`. Server-side: `PageController` drops / 422s nested
blocks of types not allowed in columns, like top-level unknown types
today (decide: drop silently vs 422 — today unknown types are kept).

### Rest of the system

- **BlockMerge (translations):** `apply()` / `align()` /
  `locksStructure()` / `matched()` recurse through `BodyBlocks`:
  a translated `columns` block matches the default's by index + type;
  `layout` and `stack` are always shared (structure); column *i* matches
  column *i*; nested blocks by index + type as today. `locksStructure()`
  true when any nested block has a `translate: false` field (then the
  whole page structure is locked, as today). `align()` aligns nested
  lists too. `sharedBlocks` for `lockShared` gets a nested key
  (`"3.1.0"`).
- **SearchIndex::bodyText()** and **RelationIndex::blockRefs()**: walk
  nested blocks (`fieldRefs()` with field prefix `<type>.<field>` as today
  — no column in the key, so `via: 'image.src'` still matches). Bump
  their `FORMAT` so sites rebuild. Unsupported nested blocks (placeholder)
  are **not indexed** — recommendation: what the site does not show must
  not be found by search (a hit would lead to a page without that text),
  nor count as a relation ("Used by" would point at invisible content).
  Both indexes need the columns allow-list per template, so the
  fingerprint includes the manifests (already the case).
- **RequiredFields / RequiredCheck:** `blocks()` checks nested blocks;
  messages say "Rozvržení 2 · sloupec 1 · Obrázek: Alternativní text".
  Client `_required_fields.js.twig`: the field is in place, so the
  usual "expand a collapsed block, focus" works unchanged. Placeholders are
  skipped — never checked, never block a publish (the site does not show
  them).
- **SEO** `Markdown` (llms / `.md`): placeholders left out; columns ⇒ the nested blocks in
  column order, no table (reading order = mobile order). `Resolver::faq()`
  finds FAQ blocks in columns. `Feeds` first image: unchanged (HTML).
- **MediaService / assets:** `resolveBlockAssets()` per nested block
  (schema of the nested type); `assets:relink` walks nested blocks;
  `MediaMeta` prefill works per block (DOM-local).
- **Revision diff** (`PageController::diffRows()`): rows per nested block
  ("Blok 3 · Rozvržení · sloupec 2 · Text").
- **ContentDiff / Used by / ContentQuery:** via RelationIndex, nothing
  else.
- **Collections:** not offered (decided) — page bodies only.

### Skeleton CSS (proposal)

Only the skeleton's own look (the core ships no CSS — see Decisions);
a real site's template and CSS replace all of it. The skeleton ships a
quiet default in `public/assets/site.css`, next to the image block rules
it builds on (text column 672 px, `wide` = `min(1040px, 100vw - 3rem)`).
The layout steps out to the wide width — four columns in the 672 px text
column would be 150 px each — and a nice side effect of the numbers: the
wide column of `1-2` / `2-1` is (1040 − 32) × ⅔ = 672 px, exactly the
text width, so text next to a photo reads like the rest of the page.

Core default template (`@station0/blocks/columns.twig`, bare markup,
replaced by the site's `blocks/columns/template.twig`):

```twig
<div class="columns columns--{{ block.layout }}{{ block.stack == 'reverse' ? ' columns--reverse' }}">
  {%- for col in columns %}
  <div class="columns__col">{{ col.html|raw }}</div>
  {%- endfor %}
</div>
```

The same block in a Bootstrap site (its own `blocks/columns/template.twig`,
no core CSS involved):

```twig
<div class="row g-4 my-5{{ block.stack == 'reverse' ? ' flex-column-reverse flex-md-row' }}">
  {%- for col in columns %}
  <div class="col-md-{{ col.span12 }}">{{ col.html|raw }}</div>
  {%- endfor %}
</div>
```

```css
/* ── Layout block (columns) ─────────────────────────────────────────────
   As wide as a `wide` image; the text column is centred, so a negative
   inline margin of (wide − column) / 2 centres it without a transform
   (a transform would trap position: sticky / fixed inside). */
.columns {
    --columns-w: min(1040px, 100vw - 3rem);
    --columns-gap: 2rem;              /* = config blocks.gap (32 px) for `sizes` */
    display: grid;
    grid-template-columns: var(--columns-tracks, repeat(2, minmax(0, 1fr)));
    gap: 1.5rem var(--columns-gap);
    align-items: start;               /* each column as tall as its content */
    width: var(--columns-w);
    margin: 2.5rem calc((100% - var(--columns-w)) / 2);
}
.columns--1-2     { --columns-tracks: minmax(0, 1fr) minmax(0, 2fr); }
.columns--2-1     { --columns-tracks: minmax(0, 2fr) minmax(0, 1fr); }
.columns--1-1-1   { --columns-tracks: repeat(3, minmax(0, 1fr)); }
.columns--1-1-1-1 { --columns-tracks: repeat(4, minmax(0, 1fr)); }

.columns__col { min-width: 0; }
/* Blocks inside keep their own spacing between each other, not at the
   column's edges, so the tops of the columns line up. */
.columns__col > :first-child { margin-top: 0; }
.columns__col > :last-child  { margin-bottom: 0; }
/* Smaller headings in narrow columns. */
.columns--1-1-1 h2, .columns--1-1-1-1 h2 { font-size: 1.2rem; }
.columns--1-1-1 h3, .columns--1-1-1-1 h3 { font-size: 1.05rem; }
/* A size stored before the block moved into a column never escapes it. */
.columns .image-block--wide, .columns .image-block--full {
    width: auto; left: auto; transform: none;
}
.columns .image-block--full img { border-radius: var(--radius); }

/* Phones (= config blocks.stackBelow 720 px): one column, in order;
   `stack: reverse` puts column 2 first; empty columns take no room. */
@media (max-width: 720px) {
    .columns {
        grid-template-columns: minmax(0, 1fr);
        gap: 1.5rem;
        width: auto;
        margin-inline: 0;
    }
    .columns--reverse > .columns__col:nth-child(2) { order: -1; }
    .columns__col:empty { display: none; }
}
```

Matching `sizes` (what `block_sizes()` computes from `blocks.contentWidth`
1040, `gap` 32, `stackBelow` 720): `1-1` ⇒ `(min-width: 1088px) 504px,
(min-width: 720px) calc(50vw - 2.5rem), calc(100vw - 3rem)`; `1-2` wide
column 672px, narrow 336px; thirds 325px; quarters 236px. One gap for every
layout keeps `block_sizes()` simple; a site that changes the gap
changes `blocks.gap` with it.
Not tried in a browser yet — check on the demo when implementing: text +
photo in `1-2` / `2-1` on `/guide/page-builder`, three videos in
`1-1-1`, an empty column, the reverse order on a phone.

### Steps (estimate)

1. `BodyBlocks` walker + storage + render (`PageRenderer`,
   `BlockRegistry` context, core template, `block_sizes()`, `columns:
   false`), unit tests. ~1 day.
2. Walkers: SearchIndex, RelationIndex, RequiredFields/Check, SEO
   Markdown + faq, assets relink, revision diff; tests per walker. ~1 day.
3. BlockMerge recursion + structure lock + align; `tests/Multilingual/`.
   ~1 day.
4. Admin builder: server render of the layout block, nested block items
   in place (container query for narrow columns, lazy ToastUI),
   `collectBlocks()` / `addBlock()` into containers, layout picker with
   3→2 merge + undo, Sortable between columns, keyboard, delete dialog;
   JS unit tests for the pure parts (`tests/js/columns.test.mjs`), app
   test for save round-trip. ~2–3 days.
5. block-split + paste-as-blocks into columns, manifest `columns:`,
   uploads of column-only types. ~1 day.
6. Skeleton: `image` / `video` / `gallery` templates with
   `block_sizes()`, `size` `columns: false`, site.css grid, demo page +
   `/guide/page-builder` topic, screenshots, wipe-demo manifest. ~1 day.

Total ≈ 7–8 working days, one minor release (0.60), skeleton release.
Release together with what already waits under `[Unreleased]` in
`CHANGELOG.md` (#170, file field placeholder follows `accept:`): keep
that entry in the 0.60.0 section. After the tag, raise the skeleton's
`composer.json` requirement (now `^0.59`) to the new version.

### Open questions

None — all decided on 2026-12-20.

### Possible extension (not part of this item)

- Action "Dát vedle obrázku" on a text block: wraps the text block and
  the image block after it into a new `1-1` layout. Only an idea; it
  needs no decision before the layout block is built.

## Done when

- A page with `type: columns` renders a grid, stacks on phones (reverse
  option for 2 columns), nested images get a `sizes` for the column width.
- The admin can add a layout as its own block (only in templates that
  list `columns`) ("+ Přidat blok"; also from
  a text block's "Vložit blok"), pick the layout, drag blocks between the
  page and columns, delete the layout keeping or deleting its blocks,
  add / edit / move / delete blocks in columns, switch 3 → 2 without
  losing blocks, and saves the YAML above.
- An unsupported nested block shows as a locked placeholder, survives a
  save unchanged, is not rendered, indexed or checked.
- Translations, search, relations, required fields, SEO Markdown, assets
  relink and revision diff see nested blocks (tests in each area).
- Docs: `docs/page-builder.md` (or the README block section), CLAUDE.md
  "Block schema format" + "Page edit form", CHANGELOG; skeleton guide
  topic + AGENTS.md.
