---
title: Two-factor sign-in — "trust this device for 30 days" apart from "remember me"
status: open
priority: low
area: auth
created: 2026-12-17
related: [src/Service/TwoFactor.php, src/Controller/Admin/AuthController.php, docs/admin-access.md]
---

## Problem
An account with two-factor sign-in is asked for a code at every sign-in,
unless it ticked "remember me" (14-day cookie set after the code, 0.41).
There is no way to skip only the code on a known device while still asking
for the password (a "trust this device" cookie).

## Why it matters / why deferred
Convenience only; "remember me" already covers daily use. Left out of the
0.42 follow-ups (encrypted secret, new recovery codes, owner notices,
password change ends other sessions) because nobody has asked for it and it
adds a second long-lived credential to revoke.

## Proposed fix
After the code step, an optional checkbox sets a signed, HttpOnly cookie
per account (`HMAC(key, user id | device token | expiry)`, token row in a
`station0_trusted_devices` table so it can be revoked). `AuthController`:
with a valid cookie for the pending account, finish the sign-in without a
code (`TwoFactor::completeSignIn()` minus `verify()`). Revoke all of an
account's rows on password change, 2FA off / reset, new recovery codes and
"sign out everywhere"; list / revoke on the profile.

## Done when
Only if editors ask for it: tests in `tests/Admin/TwoFactorAppTest.php`
(trusted cookie skips the code, revoked by each event above, other account's
cookie ignored) and `docs/admin-access.md` → "Two-factor sign-in" updated.
