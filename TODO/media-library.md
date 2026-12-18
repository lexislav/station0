---
title: Media library — browse all files, categorize, reuse an image on other pages
status: open
priority: low
area: media
created: 2026-12-18
related: [src/Service/MediaService.php, src/Service/ContentIndex.php, src/Service/RelationIndex.php, src/Service/PageRenderer.php, TODO/media-image-defaults.md, TODO/media-upload-resize.md, docs/media.md]
---

## Problem
Files are stored page-locally (next to `page.txt` / `item.txt`), content
keeps a bare filename. That keeps pages self-contained and movable, but:

- there is no overview of all files on the site (only the page's own
  `#page-files` card, `MediaService::filesForPage()`);
- the same image (logo, portrait, product shot) used on several pages is
  uploaded again each time — duplicates on disk and in backups;
- reusing a file from another page today means typing an absolute
  `/media/other/x.jpg` URL, which breaks when that page is renamed or moved
  (assets travel with the dir, the URL does not; redirects plugin covers
  `/media` only for auto subtree rules);
- no categories / tags / search over files, no "where is this used".

## Why it matters / why deferred
Magazines and catalogs repeat images a lot; editors expect a library (WP,
Kirby files section). It is a large feature touching storage, references,
rendering, search and the admin; page-local storage must stay the default.

## Proposed fix (phases, each shippable)

1. **Read-only overview.** Admin *Media* screen: every file under
   `site/content/pages` and `collections` (walk with the `ContentIndex`
   folder list, file stats cached per dir sig), grid with thumbs, filter by
   kind / section / page, search by filename, sort by date / size, link to
   the owning page. Respects group / `Roles:` access (`NavGroups`).
2. **"Used by" for files.** Extend `RelationIndex` extraction: `image` /
   `file` fields + Markdown images ⇒ refs `kind=file`, target
   `<owner dir>/<file>`. Shows usage in the library, warns before deleting a
   used file, finds unused files (cleanup).
3. **Cross-page reference that survives moves.** A stable reference form
   instead of `/media/…` URLs, e.g. `@/about/team.jpg` (folder path) or a
   file id. Resolution in `MediaService::resolveRef()`; on page rename /
   move rewrite references (like redirects' `recordMove()`), or store an id
   in a sidecar so the path can change. Picker *Choose existing…* in the
   image field (0.46 widget, `admin/assets/image-field.js`).
4. **Shared library folder.** `site/content/media/<folder>/file.jpg` (no
   page, `/media/_library/…`), folders = categories, optional tags /
   metadata in `_media.yaml` (same format as the per-dir defaults decided in
   `TODO/media-image-defaults.md`). "Move to library" action for a
   page file (rewrites its usages via phase 2).
5. Optional: duplicate detection on upload (sha1 of content ⇒ offer the
   existing file), bulk upload into the library.

Pitfalls: access (members-only media follow their page — a library file
used on a public page needs its own rule), translations (alt stays per
usage), thumbs signatures use path + mtime (moving a file changes URLs —
fine), `wipe-demo` manifest, search index of filenames.

## Done when
Per phase: admin screen + tests (`tests/Admin/MediaLibraryAppTest.php`),
`RelationIndex` tests for file refs, docs `docs/media.md` + README, skeleton
`/guide` topic with screenshots. Phase 1–2 alone already close the
"overview" and "where is it used" part.
