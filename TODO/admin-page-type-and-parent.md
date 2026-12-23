---
title: Page form — show template and parent as text when there is nothing to choose
status: open
priority: high
area: admin
created: 2026-12-23
related: [admin/templates/pages/edit.twig, admin/templates/pages/list.twig, src/Controller/Admin/PageController.php, src/Service/ContentRepository.php, src/Service/TemplateBlocks.php]
---

## Problem
The page form always offers template and parent as selects:

- *New record* in a stream passes `?parent=` and the server narrows the
  templates (`availablePageTemplates()`), yet the form shows a select with one
  option and a select of every page the user may add children to. Changing the
  parent by accident can change the template and with it the whole form.
- An existing page has the template select open next to its address, although
  changing it is rare and swaps the fields.
- Editors see file names (`blog-categories`), not readable names.
- **Possible bug, read from the code 2026-12-23, not reproduced:** a page whose
  stored template its parent does not allow (hand edit) has no matching
  `<option>`; the browser selects the first one and the next save changes the
  template without a word.

## Why it matters / why deferred
Creating and editing records is the most frequent editor task. First item of
the admin UX round agreed with the user on 2026-12-23.

## Proposed fix
Rule: one possible answer = text, not a question.

| Situation | Parent | Template |
|---|---|---|
| New record, stream with one template | text "In News" | hidden (still posted) |
| New record, stream with several | text | choice of the allowed ones |
| *Add child* under an ordinary page | text + *Change* | choice; text if only one fits |
| General *New page* | choice | follows the parent |
| Existing page | text, linked to the parent | text; *Change* only if another template is allowed |

- In a stream the parent has no *Change*: the editor chose the stream; a page
  is moved later in the tree.
- The heading names the thing: "New Article in News".
- Optional `label:` in `<template>.blocks.yaml` (string), shown wherever the
  admin names a template to editors; fallback = the file name.
- A stored template that is not allowed stays selected / shown with a warning
  and is never changed unasked.
- Server checks (`mayCreateUnder()`, `safeTemplate()`,
  `assertChildTemplateAllowed()`) stay as they are.

Later, not in the first round: with several templates *New record* opens a
menu of types, so the form starts with the right fields.

## Done when
- Each row of the table has a test, for 422 re-renders and the template switch
  too; the mismatch is reproduced first, then covered.
- Works without the parent select in the DOM (parent → template script), in
  en + cs, light + dark, below 761 px.
- README / CLAUDE.md / CHANGELOG describe `label:`; the skeleton demo has it.
- What is left (the type menu) stays here, or this file is deleted.
