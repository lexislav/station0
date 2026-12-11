---
title: Users — two-factor sign-in (TOTP) for admin accounts
status: open
priority: medium
area: auth
created: 2026-12-11
related: [src/Controller/Admin/AuthController.php, src/Controller/Admin/ProfileController.php, src/Service/UserPrefs.php, src/Middleware/AuthMiddleware.php, auth-admin-reset-link.md]
---

## Problem
Admin sign-in is password only (`AuthController::login()`, Delight
`login()` / remember cookie). A leaked or reused password gives full
control of the site: content, users, tasks (site tasks run PHP), plugin
settings. There is no second factor, and nothing on the profile page
(`ProfileController`) to set one up.

## Why it matters / why deferred
The admin is the most valuable target on a Station0 site, often reachable
at the default `/admin` path. Deferred so far because it touches the
sign-in flow, recovery and the "remember me" cookie, and needs a TOTP
implementation choice.

## Proposed fix
1. **TOTP (RFC 6238)**, authenticator apps — no SMS. Either a small
   dependency (e.g. `spomky-labs/otphp`, check PHP 8.4 support and license)
   or ~60 lines of own code (HMAC-SHA1, 30 s step, ±1 step window, constant
   time compare, reject reuse of the last accepted step).
2. **Storage:** table `station0_user_2fa` (`user_id`, encrypted secret,
   `confirmed_at`, `last_step`) + `station0_user_recovery` (hashed one-time
   codes). Secret encrypted with a key from `writable/` (like
   `thumbs.key`) or env, so a leaked `db.sqlite` alone is not enough.
3. **Setup on the profile page:** show secret + `otpauth://` QR (inline SVG
   QR generator, no external service), confirm with a code, then show 10
   recovery codes once. Disable = current password + code.
4. **Sign-in:** after a correct password, if 2FA is on, don't complete the
   login — keep a short-lived pending state in the session, render
   `@admin/login-2fa.twig`, then finish. "Remember me" only after both
   steps; optionally "trust this device 30 days" cookie (signed, per user,
   revoked on password change / 2FA reset).
   Rate-limit code attempts (`RateLimiter`, key `admin-2fa:{id}`).
   Check how Delight's own `login()` sets the session so the pending step
   can't be skipped by opening `/admin` directly (`AuthMiddleware`).
5. **Policy:** config `admin.require2fa` (`false` | list of roles, e.g.
   `['admin']`): affected users without 2FA are sent to the setup screen
   after sign-in and can't use the admin until done.
6. **Recovery by an admin:** users list action "Reset 2FA" (admin only,
   not for self without the code), logged. Console `user:2fa-reset <user>`
   for the last admin.
7. Members (public site) out of scope for v1.

## Done when
- Tests: setup + confirm, login needs the code, wrong / reused code
  refused, recovery code works once, rate limit, `require2fa` forces setup,
  admin reset, remember-me cookie alone does not skip 2FA.
- Profile UI in both themes; lang keys en / cs.
- Docs (README "Users" / security section), CHANGELOG entry.
