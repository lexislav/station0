---
title: A feed's Last-Modified does not move after a block schema edit
status: open
priority: low
area: plugin
created: 2026-12-22
related: [src/Plugin/Feed/Feeds.php, src/Service/PageRenderer.php]
---

## Problem
Since 0.60.5 a feed follows a block schema edit (`format`, `tools`,
`typography`) and gets a new `ETag`. `Last-Modified` is still the newest of
entry mtime, entry date and last cache flush, so it stays as it was.

## Why it matters / why deferred
A reader that sends only `If-Modified-Since` keeps getting 304 with the old
rendering until an entry changes or the cache is flushed. Most readers send
the `ETag` too, and `If-None-Match` wins. Found in the review of PR 179.

## Proposed fix
Include the newest mtime of the block schemas and template manifests (what
`PageRenderer::signature()` is built from) in `Last-Modified`.

## Done when
- A test: after a schema edit a request with only `If-Modified-Since` gets
  200 with the new rendering.
- CHANGELOG entry.
