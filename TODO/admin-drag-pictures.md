---
title: A picture in the text editor can't be dragged or selected with a click
status: open
priority: low
area: admin
created: 2026-12-24
related: [admin/assets/markdown-field.js, admin/assets/paste.js]
---

## Problem
In the WYSIWYG mode a stored picture shows, but dragging it does nothing and a
click on it only places the caret next to it. To move it, an editor selects it
with the text around it (or with Shift + arrow) and uses cut and paste, which
keeps the picture since 0.63.

## Why it matters / why deferred
Dragging is the first thing people try. It is blocked in three places of
ToastUI 3.2.3, so it is no small fix: the image node view answers
`stopEvent() { return true }` (ProseMirror sees no mouse or drag event from the
picture), the image node is not `draggable`, and ToastUI's drop plugin returns
true for every `drop` (ProseMirror never moves the slice).

## Proposed fix
In `pictures()`: the wrapped node view gives `stopEvent` for link icon clicks
only, `image.spec.draggable = true`, and the drop plugin's handler steps aside
when `view.dragging` is set (a drag that began in this editor). A drop from
another editor or page must follow the paste rules (`takeOver()` in paste.js:
no bare file name from elsewhere). Check with a real mouse: linked pictures,
table cells, undo, an image file dropped from the desktop with images on / off.

## Done when
- A click selects the picture, Cut / Delete act on it.
- Dragging moves it within the text, with its reference and title as typed.
- Tests in headless Chrome.
