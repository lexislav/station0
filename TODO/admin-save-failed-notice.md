---
title: Failed saves — a notice with the input kept instead of a 500; uploads on a full disk
status: open
priority: low
area: admin
created: 2026-12-22
related: [src/Support/AtomicFile.php, src/Controller/Admin/PageController.php, src/Controller/Admin/CollectionController.php, src/Service/UploadChunks.php, src/Service/MediaService.php]
---

## Problem
1. A page / item save that cannot be written (full disk, permissions) throws
   from `AtomicFile::write()`: nothing is changed, but the editor gets the
   plain 500 page and has to go back in the browser to reach their text.
2. Upload writers were not part of the AtomicFile change and still ignore a
   short write: the sanitized SVG written back to the upload's temp file
   (`MediaService::sanitizeSvgUpload()`), the pasted image's temp file
   (`PasteController::import()`), `UploadChunks` `meta.json`. They could store
   a truncated new file; no existing file is at risk. Not reproduced.

## Why it matters / why deferred
No data is lost on the server any more; this is comfort for a rare state.

## Proposed fix
1. Catch the exception around `save()` / `saveTranslation()` /
   `saveRevision()` in both controllers (after the rename is taken back) and
   re-render the form with the input, status 507, an `errorKey`
   `save_failed` (en / cs), the exception logged.
2. Check the written length (or `AtomicFile::write()`) and refuse the upload.

## Done when
- `FullDiskAppTest` expects 507 and the typed text in the form.
- Tests for the three upload writers with `tests/FullDisk.php`.
