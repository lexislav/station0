---
title: PastePicturesBrowserTest fails now and then on a busy machine
status: open
priority: low
area: admin
created: 2026-12-25
related: [tests/js/browser/paste-pictures.html, tests/Admin/PastePicturesBrowserTest.php]
---

## Problem
`same text | ta: cut undone` got `''` instead of the text once, in a full suite
with six processes (2026-12-25); six runs alone passed.
`tests/js/browser/paste-pictures.html` (lines 103–106) undoes once in the plain
textarea, because "Chrome undoes a scripted paste right after a scripted cut in
one step". Probably that depends on time: when the paste comes later, it is a
step of its own and one undo leaves the text cut.

## Why it matters / why deferred
Only the test is affected, but a red suite costs a look at every release.

## Proposed fix
Do not count steps in the textarea: undo until the text is back, at most twice,
and fail only when it is not back then. Keep the exact steps for the editors.

## Done when
The test passes 50 runs, six at a time, and still fails when undo is broken.
