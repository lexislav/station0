---
title: A line break in a table cell is shown as a literal <br>
status: open
priority: low
area: admin
created: 2026-12-22
related: [admin/assets/markdown-field.js, src/Service/PageRenderer.php, src/Bootstrap.php]
---

## Problem
Enter in a table cell of the WYSIWYG editor is saved as `<br>` (Markdown has no
other way to break a line in a table). The site renders with `html_input:
escape`, so readers see `c<br>d`.

## Why
Same cause as the `<br>` lines fixed in 0.60.12, but here the `<br>` can't be
left out or written as `\`.

## Proposed fix
Render an `HtmlInline` that is exactly `<br>` / `<br/>` / `<br />` inside a
table cell as a line break (AST pass before rendering); all other HTML stays
escaped. Same in the paste preview.

## Done when
- A two-line table cell made in the editor shows two lines on the page.
- Any other inline HTML in a table is still escaped.
