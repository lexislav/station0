---
title: "`type: markdown` sub-fields of a list get no rich-text editor"
status: open
priority: low
area: admin
created: 2026-12-15
related: [admin/assets/markdown-field.js, admin/templates/pages/_fields.twig, admin/templates/pages/edit.twig]
---

## Problem
A `markdown` field is edited with the ToastUI editor in page fields, block
fields and collection fields (0.33), but inside a `list` (`item:` sub-field)
it is a plain multi-line textarea (`_fields.twig`, `createListItem()` in
`pages/edit.twig`). The value is still rendered to HTML in templates.

## Why it matters / why deferred
One ToastUI instance per row is heavy (a gallery-like list of ten rows ⇒ ten
editors) and rows are created, dragged (SortableJS) and removed by JS that
would have to init / destroy them. Left out of the first version.

## Proposed fix
- Render the `.md-field` markup for markdown sub-fields (server partial and
  `createListItem()`), with `data-subfield` on the hidden textarea.
- `Station0Markdown.init(row, opts)` after a row is added,
  `destroy(row)` before removal; check that dragging a row keeps the editor.
- Maybe init lazily (on focus of a preview) to keep long lists light.

## Done when
- Markdown sub-fields show the editor in existing and new rows; reorder and
  remove keep the values right (`collectFields()` reads the textarea).
- Test in `tests/Admin/MarkdownFieldAppTest.php`.
