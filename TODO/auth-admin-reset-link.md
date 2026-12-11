---
title: Users — admin sends a password reset / invite link to another user
status: open
priority: medium
area: auth
created: 2026-12-11
related: [src/Controller/Admin/UserController.php, src/Controller/Admin/AuthController.php, src/Service/UserRepository.php, src/Service/LoginLinks.php, src/Controller/MemberAuthController.php, auth-account-management.md]
---

## Problem
An admin cannot help a user who lost access. `UserController` only lists,
creates (with a password the admin types) and deletes accounts — routes
`/admin/users`, `/users/new`, `POST /users`, `POST /users/{id}/delete`
(`Bootstrap.php` ~1205). The only ways to regain access:
- the user runs `/admin/forgot-password` themselves (admin / editor; needs a
  working `mail.from`);
- a member requests a one-time sign-in link at `{loginPath}/link`
  (`MemberAuthController::requestLink()`);
- someone runs `console` on the server.

New accounts have the same gap: the admin has to invent a password and pass
it on by another channel.

## Why it matters / why deferred
Common support case on every site with more than one editor. A typed-in
password shared over chat / e-mail is weaker than a one-time link. Not
deferred for a reason — it was simply never built.

## Proposed fix
1. **Row action "Send reset link"** in the users list (admin role only,
   CSRF, `POST /admin/users/{id}/reset-link`):
   - admin / editor accounts → Delight `forgotPassword()` for the user's
     e-mail, the same mail + `/admin/reset-password` route as the
     self-service flow (share one private helper in `AuthController` or a
     small `PasswordResetMailer` service, so the texts don't drift);
   - member accounts → `LoginLinks::create()` + the member e-mail
     (`emails/login-link.twig`), pointing at `{loginPath}/link`, so they land
     on the public site and can set a password there; hidden when
     `access.loginPath` is off.
   - Notice "Link sent to x@…" / error when mail fails; rate-limit per target
     user (`RateLimiter`, key `admin-reset:{id}`, e.g. 5 / hour).
2. **Invite on create:** in `users/new`, an option "Send an invitation
   instead of setting a password" — create the account with a random
   unusable password and send the same link (with a longer TTL, e.g. 72 h,
   and invite wording: subject / intro lang keys `email_invite_*`).
3. **Optional "Copy link"** for sites without mail: generate the link and
   show it once to the admin (no e-mail). Decide whether that is acceptable
   (the admin then knows a valid reset token — same trust level as setting
   the password directly).
4. After a successful reset, end the user's other sessions / remember
   cookies and visitor passes (`PassStore`), so a compromised account is
   closed by the reset. Check what Delight `resetPassword()` already does.
5. Log who sent a link to whom (`app.log`, no token).

## Done when
- Tests (`tests/Admin/`): admin sends a link to an editor → mail captured,
  link works, old password stops working after the reset; editor role gets
  403 on the route; member account gets a login link; invite creates an
  account that can't sign in until the link is used; rate limit kicks in.
- Users list shows the action; lang keys in `lang/en.php` + `cs.php`.
- README / docs section on user management mentions it; CHANGELOG entry.
