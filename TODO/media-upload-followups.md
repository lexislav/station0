---
title: Large uploads (0.29) — follow-ups not done in the first round
status: open
priority: low
area: media
created: 2026-12-13
related: [docs/media.md, src/Service/UploadRules.php, src/Service/UploadChunks.php, admin/assets/upload.js, admin/assets/paste.js, TODO/media-upload-resize.md]
---

## Problem
0.29 added per-field `max_size` / `accept`, chunked uploads and Range
serving. Left out:

1. **Paste images** (`admin/assets/paste.js` `uploader()`) still send one
   request with the site-wide image cap — a pasted image above PHP's
   `post_max_size` fails (counted as "failed" in the notice). Rare
   (pasted images are small), but it could call `Station0Upload.send()`.
2. **Resume after a reload**: an upload id lives only in the page; after a
   reload the browser starts over and the old chunk directory waits for the
   24 h prune. Could keep `{file name, size, lastModified} → upload id` in
   sessionStorage and ask the server for `received`.
3. **Plugin field sections** (`Registrar::pageFields()`) get the site-wide
   defaults; their own `max_size` is ignored (no `uploadScope`). Needs a
   `plugin.<section>.<field>` scope resolved through `PluginFields`.
4. **Collection list fields**: collection forms have no `list` type, so
   `item.<list>.<sub>` resolves in `UploadRules` but no form uses it.
5. **Quotas**: nothing limits how many parallel uploads / how much chunk
   space one user may hold (only disk free space is checked).
6. **Web server sends files**: `/media` streams through PHP. An
   `X-Sendfile` / `X-Accel-Redirect` option (config) would hand big files to
   the web server.

## Why it matters / why deferred
None blocks the use case (videos / archives into fields); each is an
improvement for edge cases or very busy sites.

## Proposed fix
See the numbered items; each is independent. Keep the image shrinking
design (`TODO/media-upload-resize.md`) compatible: it runs inside
`MediaService::checkUpload()` after the size check, on assembled chunk
files too.

## Done when
Each item is implemented with a test, or dropped with a note here.
