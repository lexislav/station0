---
title: Better image field in the admin (drop zone, real preview, large preview) + where image metadata lives
status: open
priority: medium
area: media
created: 2026-12-18
related: [admin/templates/pages/_fields.twig, admin/templates/collections/_fields.twig, admin/templates/pages/edit.twig, admin/assets/upload.js, src/Service/MediaService.php, src/Support/BlockMerge.php, TODO/admin-collection-image-preview.md, TODO/media-upload-resize.md, TODO/media-library.md]
---

## Problem
A single `image` field (block, page field) is a text input with the bare
filename, an *Upload* button and a hint (`pages/_fields.twig` `field.type ==
'image'`). There is:

- no drop zone — drag & drop works only on image **lists**
  (`.list-field--images`, `galleryDropZone()` in `pages/edit.twig`);
- no thumbnail next to a single image (list rows have `.img-thumb-wrap`), so
  the editor sees `photo.jpg`, not the photo;
- no large preview (lightbox) of a chosen image, in single fields or lists;
- no *Remove* / *Replace* action, no file size / dimensions;
- collection forms have their own markup (`collections/_fields.twig`,
  `.upload-image-btn`) with a broken meta-card preview
  (`TODO/admin-collection-image-preview.md`).

## Why it matters / why deferred
Images are the most used field after text; editors pick the wrong file or
don't notice a missing one. The widget grew piece by piece with the upload
work (0.29), never designed as one component.

## Proposed fix

### Widget (one partial for pages, blocks, list rows, collections)
- `@admin/_image_field.twig` + `admin/assets/image-field.js` (delegated, like
  `chips.js`), used by `pages/_fields.twig`, list sub-fields and
  `collections/_fields.twig` (fixes the collection preview item too).
- Empty state = a drop zone (click = file dialog, drop = upload through
  `Station0Upload.send()`, so chunks / limits / `data-upload-field` stay).
  Filled state = thumbnail (`|thumb(320, 0)`, `ADMIN_PREVIEW` for rows),
  filename, size + pixel dimensions (from the upload JSON / server render),
  buttons *Replace*, *Remove*, *Enlarge*.
- Large preview: one `<dialog>` per form (`.choice-dialog` style), original
  (or `|thumb(1600)`), Esc / click outside, arrow keys between images of the
  same list. The filename input stays (hidden or `<details>`) for typing an
  absolute URL.
- Keep the stored value a bare filename; keep `[data-required]` handling and
  `collectFields()` reading the same input.
- CSP: no inline handlers (`data-*` + `admin.js` / the new script).
- Later (needs `TODO/media-library.md`): *Choose existing…* opens the page's
  files (`MediaService::filesForPage()`), then the library.

### Image metadata — decided 2026-12-18: hybrid (`_media.yaml`)
Today `alt`, `caption` etc. are **not tied to the file**: they are ordinary
fields next to the image field in the content (gallery: `src`, `caption`,
`alt` per row). Translations: the row lives in `page.en.txt`, `src` is
`translate: false` (`BlockMerge`), so caption / alt are per language; no
sidecar file exists. Consequences: the same photo used twice gets its alt
written twice; uploading never prefills alt.

Options:
1. **Keep per-usage only** (today). Alt depends on context (WCAG), works
   with translations, nothing new to store. Downside: no reuse.
2. **Per-file sidecar per language** (`photo.jpg.en.yaml`…): one place per
   file, but many small files, has to travel with rename / move / delete,
   must be refused by `/media` and by `filesForPage()`, and conflicts with
   the "one URL-less content file per dir" rules.
3. **Hybrid (chosen):** per-usage fields stay the source of truth;
   optional per-file *defaults* (alt, caption, credit / copyright, focal
   point) in one `_media.yaml` per content dir (keyed by filename, values
   per language: `alt: {cs: …, en: …}`), edited in the image widget's
   large preview. Used to **prefill** a new usage and as a render fallback
   when the usage leaves alt empty (`MediaService::resolveFieldRefs()`
   could expose `{url, alt, caption, credit, width, height}` behind a
   `|meta` filter so templates opt in). `ContentRepository::delete()`,
   rename / move carry it with the dir automatically; `MediaService`
   refuses to serve `_*.yaml`. A media library (`TODO/media-library.md`)
   would read the same data.

**Decision (2026-12-18): option 3.** Per-usage fields stay the source of
truth; `_media.yaml` per content dir holds optional per-file defaults.
Still open for the implementation: exact key set (alt, caption, credit,
focal point?), how a usage tells "empty on purpose" (decorative image,
`alt: ""`) from "not filled in" (fallback), whether prefill happens in the
widget (JS, on pick / upload) or on save, and the shape of the Twig API
(`|meta` filter vs. richer resolved field values). The widget itself (drop
zone, preview, lightbox) doesn't depend on it and can ship first.

## Done when
- One image widget in page fields, block fields, list rows and collection
  forms: drop zone, thumbnail, size / dimensions, replace / remove, large
  preview dialog; uploads still go through `upload.js` with field limits.
- App tests (`PageEditLayoutAppTest`-style) for the markup per context,
  JS test for the widget (`tests/js/`), CSP guard passes.
- `_media.yaml` defaults: stored per dir, edited in the large preview,
  prefill of new usages, render fallback for empty alt, carried by rename /
  move / delete, refused by `/media` and `filesForPage()`; tests for each.
- Docs `docs/media.md` + README updated; skeleton `/guide` screenshots
  re-taken.
