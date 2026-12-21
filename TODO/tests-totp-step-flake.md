---
title: TwoFactorAppTest fails when a 30 s step passes between two codes
status: open
priority: low
area: tests
created: 2026-12-21
related: [tests/Admin/TwoFactorAppTest.php, src/Service/TwoFactor.php]
---

## Problem
`testTrustedDeviceSkipsTheCodeButNotThePassword` signs in with
`Otp::generateTotp($secret)` and then calls `trust($app, $secret,
Otp::generateTotp($secret))` to say "this code is used". The second call
computes the code again: when a 30 s step passed in between, it names the new
code as used, and `otherCode()` can pick the old one, which really is used ⇒
422 instead of 302. Seen once in a full run on 2026-12-21; the test passed in
six runs on its own. Other tests that call `generateTotp()` twice may share it.

## Why it matters / why deferred
A rare red suite with no bug behind it; the local suite is the only check.
Found while working on content editing, unrelated to it.

## Proposed fix
Keep the code in a variable and pass that one; check the other double calls
in the file.

## Done when
- No test computes "the code used before" a second time.
