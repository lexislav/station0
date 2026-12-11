---
title: Admin forgot-password — don't reveal which e-mails have accounts, own rate limit
status: open
priority: medium
area: auth
created: 2026-12-11
related: [src/Controller/Admin/AuthController.php, admin/templates/forgot-password.twig, src/Service/RateLimiter.php, src/Controller/MemberAuthController.php]
---

## Problem
`AuthController::forgotPassword()` (`AuthController.php:143`) answers an
unknown or unverified e-mail with 422 + `err_email_not_found`, and a known
one with "sent". Anyone can test which e-mails have admin / editor
accounts. The only throttle is Delight's built-in one
(`TooManyRequestsException`), not the `RateLimiter` used elsewhere
(profile password change: `admin-password:{id}`).

Also: the mail is sent synchronously inside the request, so response time
differs between known and unknown e-mails (timing side channel).

## Why it matters / why deferred
Account enumeration narrows password guessing and phishing to real staff
addresses. Low effort to fix; found while reviewing account flows.

## Proposed fix
1. Always render the same "If an account exists for this e-mail, we sent a
   link" state (200) for valid-looking input, whatever happened —
   `InvalidEmailException`, `EmailNotVerifiedException`,
   `ResetDisabledException` included. Keep real errors only for malformed
   input and for the rate limit.
2. Log the real outcome to `app.log` (no token) so an admin can debug
   "I didn't get the mail" — including mail send failures, which today
   are shown to the visitor (`err_email_send_failed`).
3. `RateLimiter` keys `admin-forgot-ip:{ip}` (e.g. 5 / 15 min) and
   `admin-forgot-mail:{sha1(lower(email))}` (e.g. 3 / hour), checked
   before Delight.
4. Optionally reduce the timing difference: send the mail after the
   response (shutdown function + `fastcgi_finish_request`, like IndexNow).
5. Check the member flow (`MemberAuthController::requestLink()`) for the
   same leak and align it.

## Done when
- Tests: known and unknown e-mail get the same status and body; rate limit
  per IP and per e-mail; mail failure logged, not shown.
- Lang keys updated (en / cs); CHANGELOG entry (security).
