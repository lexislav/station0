---
title: Image shrinking (0.51) — follow-ups
status: open
priority: low
area: media
created: 2026-12-19
related: [src/Service/ImageShrink.php, docs/media.md, src/Service/MediaService.php]
---

## Problem
0.51 shrinks uploaded images in the background (`media.shrink`). Left out:

1. **WebP originals.** Shrinking keeps the format, because a new extension
   would change the stored bare file name after the upload answered (the
   editor's open form, other pages, Markdown may already hold the old
   name). WebP reaches visitors via `thumbs.format: webp`. Real WebP
   originals would need either a synchronous conversion before the
   answer (heavy, against the "never endanger the upload" rule) or a
   content rewrite of references (pages, collections, translations, open
   forms ⇒ conflicts).
2. **Metadata.** EXIF / XMP (camera, GPS, copyright tags) is dropped; only
   the JPEG ICC profile is copied. An option to keep a copyright / artist
   tag (or strip GPS only) would need a small EXIF writer.
3. **Admin feedback.** The upload answer describes the original (size,
   pixels); the image field shows the shrunk size only after a reload. A
   later `image_info()` refresh (or a note "will be shrunk") would help.
4. **Per-field settings in `assets:shrink`.** The console uses the site
   settings only; it does not know which field a stored file belongs to
   (a file could be used by several). `shrink: false` fields are not
   protected from a console run — documented; a `--path=` filter or an
   exclusion list would make it safer.
5. **Spawned worker.** Jobs run in the uploading request's process after
   the response. Hosts that kill the process right after the response (rare
   outside PHP-FPM) leave the queue to the next admin request; a
   `TaskLauncher`-style detached `console assets:shrink --queue` could
   start sooner.

## Why it matters / why deferred
None blocks the use case (large camera photos uploaded by editors); each
is a refinement.

## Proposed fix
Each item is independent; see above.

## Done when
Each item is implemented with a test, or dropped with a note here.
