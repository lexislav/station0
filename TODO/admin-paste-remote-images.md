---
title: Import remote images of a paste into the page (opt-in, SSRF-safe)
status: open
priority: low
area: admin
created: 2026-12-10
related: [docs/editor-paste.md, src/Support/PasteMarkdown.php, src/Controller/Admin/PasteController.php, src/Service/MediaService.php]
---

## Problem
Clean paste keeps `http(s)://` images as remote Markdown images and shows a
notice. Google Docs image URLs (`lh*.googleusercontent.com/docsz/…`) are
signed and expire, so an article pasted from Docs loses its pictures some
time later; web images are hotlinked.

## Why it matters / why deferred
Fetching a URL the editor's clipboard names from the server is an SSRF
surface (internal hosts, cloud metadata, redirects to them, huge or slow
responses). The browser can't fetch them either (CORS). Left out of the
paste-cleanup change (2026-12-10) on purpose: it needs its own guarded
fetcher and a decision whether it runs automatically.

## Proposed fix
- An "Import N images" button in the paste notice (not automatic).
- `POST {adminPath}/paste/import` with the page / item target and the URLs
  of the pasted Markdown: fetch each with a guarded client — `http`/`https`
  only, DNS resolved once and the connection pinned to that IP, private /
  loopback / link-local / reserved ranges refused (also after every
  redirect, max 3), timeout ~10 s, `Content-Length` and streamed size ≤
  `MediaService::MAX_BYTES`, image MIME sniffed, SVG through
  `SvgSanitizer` — then stored with `MediaService` like an upload.
- The JS replaces each imported URL in the editor content with the stored
  filename (both ToastUI modes).
- Optional config `admin.pasteImport: false` to turn it off.

## Done when
- Importing a Docs image stores it next to the page and the Markdown
  references the bare filename.
- Tests: private / redirect-to-private / oversized / non-image URLs refused;
  docs updated.
