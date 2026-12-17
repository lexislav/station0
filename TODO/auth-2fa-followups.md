---
title: Two-factor sign-in — follow-ups after 0.41 (secret at rest, new recovery codes, notices)
status: open
priority: low
area: auth
created: 2026-12-16
related: [src/Service/TwoFactor.php, src/Controller/Admin/ProfileController.php, docs/admin-access.md]
---

## Problem
0.41 shipped TOTP two-factor sign-in on top of Delight\Auth's own 2FA
(`users_2fa`, `users_otps`). Left out of the first version:

1. **Secret at rest.** Delight stores the TOTP seed as Base32 text in
   `users_2fa.seed` and reads it there at sign-in, so it cannot be
   encrypted without taking the code check away from Delight
   (`provideOneTimePasswordAsSecondFactor()`). A copy of `writable/db.sqlite`
   gives the secrets (the passwords stay hashed).
2. **New recovery codes.** Only by turning 2FA off and on again (new
   secret too). No "generate new codes" button; no warning when few are left
   besides the count on the profile.
3. **Notice to the account owner.** Turning 2FA off (own, admin's reset,
   console) is only logged; the person is not e-mailed.
4. **"Trust this device for 30 days"** separate from "remember me" (today
   the 14-day remember cookie, set after the code, plays that part).
5. **Delight workaround.** `TwoFactor::completeSignIn()` creates the
   remember cookie through Delight's private `createRememberDirective()`
   because 9.0.0 clears the duration first. It checks whether Delight made
   one, so a fixed Delight release is safe; drop the workaround then.
6. Noticed on the way, not 2FA: a password change on the profile
   (`UserRepository::updatePassword()`) does not end the account's other
   sessions / remember cookies (the reset form does, via Delight).

## Why it matters / why deferred
1 is the TODO's original wish (encrypted secret, key in `writable/` or
env); it needs an own verification path (own denylist, own pending state)
and was not worth the risk in the first version. 2–4 are convenience /
awareness. 6 is a small separate hardening.

## Proposed fix
1. Own column / table for the encrypted seed (sodium secretbox, key file
   like `thumbs.key`), verify in `TwoFactor` and finish the sign-in with
   `Administration::logInAsUserById()` + the remember workaround — i.e. stop
   using Delight's 2FA tables for TOTP. Migrate existing rows.
2. `POST /profile/2fa/recovery` (password + code) → delete the account's
   `users_otps` recovery rows, insert six new ones (selector
   `sha1("<id>#<code>")[0..24]`, `TokenHash::from()`), show them once.
3. Mail via `MailerService` from `TwoFactor::disable()` (who / how), wording
   in lang en + cs.
4. Signed cookie per user, revoked on password change / 2FA reset; only if
   editors ask for it.
6. `logOutEverywhereElse()` after `updatePassword()` (keeps the current
   session).

## Done when
Each point has its test in `tests/Admin/TwoFactorAppTest.php` /
`ProfileAppTest.php`, and `docs/admin-access.md` → "Two-factor sign-in" is
updated.
