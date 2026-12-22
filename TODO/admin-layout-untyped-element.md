---
title: Saving a page drops an element without a type inside a Layout column
status: open
priority: low
area: admin
created: 2026-12-22
related: [admin/templates/pages/_block_item.twig, src/Support/BlockMerge.php]
---

## Problem
`_block_item.twig` skips column entries without a `type`
(`{% if nb.type is defined %}`), so they are not in the form and the next save
drops them. At top level the same element is a locked placeholder and
survives. Read from the code 2026-12-22, not reproduced.

## Why it matters / why deferred
Content loss, but only for a mistake in a hand-written file: such an element
is not rendered in a column either. Showing it shifts the indexes that pair
translated blocks with the default's: `BlockMerge::matched()` counts typed
entries only, `applyList()` and the form's originals count all of them.

## Proposed fix
Include it as the untyped placeholder, and use one way of counting in
`matched()`, `applyList()` and the template.

## Done when
An untyped element in a column survives open + save, with shared fields and
"Show original" still paired correctly on a translation tab.
