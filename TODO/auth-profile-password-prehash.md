---
title: Profile password change refuses the current password of Delight-created accounts
status: open
priority: high
area: auth
created: 2026-12-13
related: [src/Service/UserRepository.php, src/Controller/Admin/ProfileController.php, tests/Admin/ProfileAppTest.php]
---

## Problem
`UserRepository::verifyPassword()` checks with plain `password_verify()`, and
`updatePassword()` stores plain `password_hash()`. Delight\Auth
(`PasswordHash::from()`) stores bcrypt hashes with its own prefix
`$pa01` (HMAC-SHA-512 prehash) — every account made by `/admin/setup`,
**Users → New user**, `console user:create`, `Members::create()` or set by
a password reset has one. `password_verify('secret', '$pa01$2y…')` is false,
so **Profile → Change password** answers "current password is wrong" for
those accounts. `ProfileAppTest` does not catch it: it inserts users with
`password_hash()`.

Found while building the admin-sent reset links (0.28); not fixed there.

## Why it matters
Editors cannot change their own password in the admin (only through
*Forgot password*).

## Proposed fix
Use `Delight\Auth\PasswordHash::verify()` in `verifyPassword()` and
`PasswordHash::from()` in `updatePassword()` (or Delight's
`changePasswordForUserById()`), so both kinds of stored hash work. Insert
test users with `PasswordHash::from()` in `ProfileAppTest` (and add a case
with a plain `password_hash()` row for older data).

## Done when
- A user created through the admin can change their password on the
  profile page; the old one stops working, the new one signs in.
- Tests cover both hash formats.
