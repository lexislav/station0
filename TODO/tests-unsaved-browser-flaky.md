---
title: UnsavedBrowserTest fails now and then
status: open
priority: medium
area: tests
created: 2026-12-24
related: [tests/Admin/UnsavedBrowserTest.php, admin/assets/unsaved.js]
---

## Problem

`testAnExpiredSessionKeepsTheTextAndALaterSaveStoresIt` fails in about one of
ten runs (2026-12-24, seven at a time: 6 of 60 on `main` at 259550e, 8 of 60 on
the branch of the editor pictures fix). After `window` gets `focus`, the dialog
is still `signedout` (`checks` is 3, not 4), so `button('continue')` is
undefined; sometimes the click on it posts nothing instead.

## Why

A red suite that means nothing hides one that does. Not known yet: whether only
the test's timing is at fault, or `look()` can really miss the return from the
sign-in tab.

## Proposed fix

Find out why `look(false)` did not ask on that `focus` (dialog not open yet, or
`looking` still set); then wait for the state instead of a fixed time.

## Done when

100 runs, seven at a time, pass.
