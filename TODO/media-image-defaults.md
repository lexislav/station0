---
title: Per-file image defaults in `_media.yaml` (alt, caption, credit) — prefill + fallback
status: open
priority: medium
area: media
created: 2026-12-18
related: [admin/templates/_image_field.twig, admin/assets/image-field.js, src/Service/MediaService.php, src/Support/BlockMerge.php, TODO/media-library.md, docs/media.md]
---

## Problem
Alt text, captions etc. are ordinary fields next to an image field, per
usage (gallery rows: `src`, `caption`, `alt`; translations in
`page.en.txt`, `src` shared via `translate: false`). No data is tied to
the file: the same photo used twice gets its alt written twice, an upload
never prefills anything, and there is nowhere to keep a credit /
copyright line.

## Why it matters / why deferred
Decided 2026-12-18 (hybrid, below). The image field widget (0.46: drop
zone, preview, size / dimensions, lightbox) shipped first because it does
not depend on it.

Options considered: (1) per usage only — today; alt depends on context,
works with translations, but no reuse; (2) a sidecar per file per language
(`photo.jpg.en.yaml`) — many small files to carry on rename / move /
delete, refused by `/media` and `filesForPage()`; **(3) hybrid — chosen.**

## Proposed fix
- Per-usage fields stay the source of truth. Optional per-file defaults
  in one `_media.yaml` per content dir (page folder, collection item
  folder), keyed by file name, values per language:
  ```yaml
  team.jpg:
    alt: { cs: Tým ve studiu, en: The team in the studio }
    caption: { cs: …, en: … }
    credit: Foto Jan Novák
  ```
- Edited in the image field's large preview (lightbox gets a small form;
  saved through an admin route with CSRF, role = may edit the owner).
- **Prefill:** picking / uploading a file into a row with empty
  `alt` / `caption` sub-fields fills them from the defaults (JS, in the
  editor's language).
- **Fallback:** a render-time default for an empty alt — templates opt in
  (`|meta` filter or richer resolved values from
  `MediaService::resolveFieldRefs()`: `{url, alt, caption, credit, width,
  height}`), so existing templates don't change.
- Storage rules: `_media.yaml` moves / is deleted with its folder
  (`ContentRepository` rename / move / delete), `MediaService` refuses to
  serve `_*.yaml`, `filesForPage()` skips it; written via tmp + rename
  under a lock; bump the content index / search fingerprint if search uses
  it.
- Open: exact key set (focal point?), how a usage says "empty on purpose"
  (decorative image, `alt: ""`) vs. "not filled in", whether a file rename
  in the Files card renames its key.

## Done when
Defaults stored + edited, prefill and template fallback with tests
(`tests/Admin/ImageDefaultsAppTest.php`), docs `docs/media.md` + README,
skeleton gallery demo uses it.
