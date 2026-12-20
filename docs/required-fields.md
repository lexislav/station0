# Required fields

*(≥ 0.19)* Any input field — in a template manifest (`<template>.blocks.yaml`
`fields:`), a block `schema.yaml` or a collection `_collection.yaml` — can be
made mandatory:

```yaml
# site/templates/article.blocks.yaml
fields:
  summary:  { type: textarea, label: Summary, required: true }
  category: { type: select, label: Category, options_from: collection:categories, required: true }
  rights:   { type: boolean, label: Photo rights cleared, required: true }
  sources:
    type: list
    label: Sources
    min: 1                    # at least one row (required: true on a list = min: 1)
    item:
      title: { type: text, label: Title, required: true }   # checked in every row
```

```yaml
# site/templates/blocks/gallery/schema.yaml
fields:
  images:
    type: list
    required: true
    item:
      src: { type: image, label: Image }
      alt: { type: text, label: Alt text, required: true }
```

## Rules

- **Only when publishing.** A page or collection item saved with the status
  *Published* (also scheduled — a future *Publish at*) or submitted for
  review (*In review*, `Status: pending`, *≥ 0.52*; also a contributor's
  pending revision, *≥ 0.57*) must have every required value. *Draft* and *Archived* save incomplete: editors can keep
  work in progress. A published page that later loses a value can only be
  saved again once it is filled in, or as a draft.
- **Empty** = nothing but whitespace, no selection (the `—` choice of a
  select), no number (`0` counts as a value), no file / image. A required
  **`boolean` must be checked** (“I confirm …”).
- **Lists:** `required: true` = at least one row, `min: N` = at least N rows;
  `required` on an `item:` sub-field is checked in every row (e.g. `alt` of
  each gallery image).
- **Multiple selects** (`multiple: true`, *≥ 0.23*): the same count —
  `required: true` = at least one picked option, `min: N` = at least N.
- **Blocks** are checked one by one, in the order of the page; the message
  names the block (*Block 3 (Gallery) › Images › item 2 › Alt text*). The
  built-in `text` block has no schema and is never checked. *(≥ 0.60)*
  Blocks inside a Layout block's columns are checked too; the message names
  the layout and the column (*Block 2 (Layout) · column 1 · Gallery ›
  Images › item 1 › Alt text*). A nested block of a type the template does
  not allow in columns is not checked (it is not rendered either).
- **Translations:** a translation tab checks the fields it edits. Fields
  with `translate: false` (page, block and collection fields, also list
  sub-fields) are checked on the default language only. Each language is
  checked against its own status.
- `type: info` is never required. Plugin field sections (e.g. SEO) and site
  task params keep their own rules (task params already have `required`).
- Templates still get whatever is stored — content written by hand, by a
  task or before the field became required is not checked until its next
  save in the admin. Find it with the console *(≥ 0.19.1)*:

  ```bash
  php vendor/bin/console fields:check                      # every published page and item
  php vendor/bin/console fields:check --template=article   # only these page templates
  php vendor/bin/console fields:check --collection=people  # only these collections
  ```

  One line per page / item and language (`/blog/post [en] (article):
  Perex; blok 2 (Gallery) › Images › položka 1 › Alt text`), exit code 1
  when something is missing — usable in a deploy or import check.

## Admin

- Required fields carry a red `*` (tooltip *Required to publish*).
- While the status select says *Published* or *In review* — or for the
  *Submit for review* / *Publish* buttons *(≥ 0.52)*; *Save draft* doesn't
  — the inputs get the HTML `required` attribute, so the browser stops the save, opens the field's tab
  or collapsed block and points at the field. Switching to *Draft* lifts it.
- What the browser cannot check by itself — gallery images (hidden
  inputs), file fields (read-only) and the number of list rows — is checked
  by the form on submit *(≥ 0.19.1)*: the field gets a red outline and a
  *Required to publish* / *needs at least N items* line, its tab or block is
  opened and the save stops.
- The server checks everything again: a save that misses something is
  answered **422** with the form as the editor filled it and a list of what
  is missing; nothing is written. The Save button of that form starts
  enabled *(≥ 0.19.1)*.

## Code

`Station0\Support\RequiredFields` — `applies($status)`, `missing($fields,
$values, $skipShared)`, `missingInBlocks($blocks, $schemaOf, $skipShared)`,
`minItems()`. `Station0\Service\RequiredCheck` (container) applies it to a
page (manifest fields + blocks) or a collection item — used by
`PageController` / `CollectionController` (store, update, translation, only
when publishing) and `console fields:check`; the form shows
`requiredMissing` through `@admin/_required_missing.twig`. Markers and
`data-required` come from `pages/_fields.twig` / `collections/_fields.twig`,
the toggle and the submit check (hidden / read-only inputs,
`.list-field[data-min]`) from `_required_fields.js.twig`. Tests:
`tests/Support/RequiredFieldsTest.php`, `tests/Admin/RequiredFieldsAppTest.php`.
