---
title: Shrink images on upload (max size, re-encode, optional WebP)
status: open
priority: medium
area: media
created: 2026-12-08
related: [src/Service/MediaService.php, src/Service/ThumbService.php, src/Controller/Admin/UploadController.php]
---

## Problem
`MediaService::storeForPage()` / `storeForCollection()` store the original
(cap 8 MB, so a large camera JPEG is refused outright). `|thumb` shrinks what
visitors download, but originals fill the disk and backups, and 20+ MP sources
are slow (or too large) for GD when thumbnails are generated.

## Why it matters / why deferred
A magazine with ~4,000 photos uploaded by non-technical editors on shared
hosting. Small sites never needed it.

## Proposed fix
- Config `'uploads' => ['maxWidth' => 2400, 'maxHeight' => 2400, 'quality' =>
  85, 'format' => 'original'|'webp', 'maxBytes' => 20 MB]`; off (= today) when
  `maxWidth` is absent. Applies to JPEG / PNG / WebP (never SVG / GIF).
- After the MIME check and before the move: decode with GD under the same
  memory guard as `ThumbService`, apply EXIF orientation, downscale (never
  upscale) via the geometry of `ThumbService::plan()`, re-encode to a tmp file,
  keep it only if smaller. WebP changes the extension (`resolveFilename()`).
- Raise the image upload cap when shrinking is on (the stored file is small).
- Console `assets:shrink [--dry-run]` for existing files (imports): same code,
  references are bare filenames, so only a WebP conversion would need content
  rewrites — keep the extension there.

## Done when
- Tests: 6000×4000 JPEG → ≤ maxWidth, orientation applied; PNG with alpha
  kept; smaller original left untouched; off by default.
- Docs (README media section, CLAUDE.md "File uploads & media").
