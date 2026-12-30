---
title: Plugins can set the default of a page field for the signed-in user (Registrar::fieldDefault)
status: open
priority: medium
area: plugin
created: 2026-12-30
related: [src/Plugin/Registrar.php, src/Controller/Admin/PageController.php, src/Service/PageFields.php, docs/plugins.md]
---

## Problem

A field's `default` in `<template>.blocks.yaml` is static. A site can't open the
new-page form with a value that depends on who is signed in: the author of an
article, the editor's branch or department.

As of 0.66.0:

- `PageController::createForm()` builds an empty `Page`; `PageFields::values()`
  gives a new page only `BlockRegistry::fieldDefault()`.
- A plugin can't reach that value. `pageFields()` adds fields of its own, it
  doesn't touch the template's.
- `page.saved` with `created: true` comes too late: the editor doesn't see the
  value, and an empty field may be empty on purpose.
- A script in a `contentPanel` could fill the input, but it depends on the
  form's markup.

## Why it matters / why deferred

Nothing is broken; it saves editors a choice on every new entry, more so when
the field is `required`. Asked for by a magazine site: a new article should
open with the signed-in editor's author page selected. The site can't do it
without a script tied to the form's markup, so it waits for this.

## Proposed fix

One declaration:

```php
$r->fieldDefault('page@article', 'autor',
    fn (array $user): ?string => $r->get(AuthorAccounts::class)->profileOf($user['id']));
```

- **Target:** `page` or `page@template`, matched against the template the form
  opens with. `Plugins::targets()` never matches a narrowed target without an
  entity, so pass it the unsaved `Page`, as `PluginFields::sectionsFor()` does.
  Path targets are refused: a new page has no path yet.
- **Callback:** gets the `admin.user` array (`id`, `email`, `roles`, …).
  `null` = no opinion, the static `default` applies. With several plugins the
  first non-null value wins.
- **When:** only for a new page, and only where the static default would apply,
  i.e. the field's key is not in `Page::$extra`:
  - the fresh form (`createForm()`);
  - a template switch in `store()` (`retemplate`), for fields the previous
    template didn't have.
  A re-render after a 422 has the posted key, even when empty, so a field the
  editor cleared stays empty.
- **Never:** on an existing page, a translation, a revision, on the save itself,
  or for content written by tasks or by hand.
- **Value:** goes through `PageFields::typed()`. For a `select`, a value that is
  not among the resolved options is dropped, otherwise the form would show it
  as a missing option.
- **Required fields:** `required: true` works as before. A prefilled value
  satisfies it; without one (`null`, dropped value, cleared by the editor) a
  draft saves and publishing gets the usual 422.
- **Errors:** a callback that throws is logged and skipped; the form opens.
- The prefilled value is part of the form as it opens, so it is not an unsaved
  change.

Out of scope: collection items, block fields, extra columns on accounts. Which
account belongs to which value is the plugin's business.

## Done when

- Tests: fresh form; template switch; cleared field after a 422 stays empty;
  required field with and without a prefilled value;
  existing page untouched; `null`; unknown select value; throwing callback;
  no plugin declares it ⇒ the form is unchanged.
- `docs/plugins.md` (Registrar table + a short section) and `CHANGELOG.md`.
