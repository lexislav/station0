---
title: Cut and paste within a text loses its pictures when text images are off
status: open
priority: medium
area: admin
created: 2026-12-24
related: [admin/assets/paste.js, admin/assets/markdown-field.js, docs/editor-paste.md]
---

## Problem
With images off in text blocks (`textBlock.images`, the default) a pasted picture
is left out, also when it was cut from the same text: cutting a paragraph with
`![Lake](lake.jpg)` and pasting it back leaves the words, and the notice "1
image(s) left out". `clipboardHtml()` sends a ToastUI copy (`data-pm-slice`)
through `POST /paste` with `images=0` as soon as the target is restricted. A
target with `tools:` that takes images keeps the picture, but loses its title.

Dragging a picture inside the editor does nothing: ToastUI's drop handler returns
true, so ProseMirror never sees the drop.

## Why it matters / why deferred
Older than 0.63, but easier to run into now that the pictures show. Leaving
pictures out was decided for foreign content (0.43), so whether a page's own
pictures may move is a decision first. Undo brings the picture back.

## Proposed fix
Let a ToastUI copy keep the pictures the page already holds (bare reference, same
`mediaBase`), restricting the rest as before; e.g. mark the clipboard with the
base it came from. A copy from another page must not bring a bare name along: it
would point to a file that is not there.

## Done when
- Cut and paste in one text, and between two texts of a page, keeps the picture
  with its title in every text format that shows stored pictures.
- Foreign pictures are still left out where images are off.
