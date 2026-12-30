---
title: Members change their own e-mail on the site
status: open
priority: low
area: auth
created: 2026-12-30
related: [src/Controller/MemberAuthController.php, src/Service/UserRepository.php, src/Service/LoginLinks.php]
---

## Problem
A member can set a password and delete their account on the public site, but
not change their e-mail address; an admin does it on the account's screen
(`UserController::update()`).

## Why it matters / why deferred
Members move between addresses, and the sign-in link goes to the stored one.
Deferred from the account management work (0.68): the new address has to be
confirmed first, which needs its own link, mail and page state.

## Proposed fix
`POST {loginPath}/email`: password or a fresh sign-in (as `deleteAccount()`),
a one-time link to the **new** address, a notice to the old one; following the
link calls `UserRepository::update()`. Same answer for a taken address (no
enumeration). Refused for staff and for an impersonated pass.

## Done when
- Tests: confirmed change, taken address, expired link, staff, impersonated.
- Docs: README "Members-only access"; CHANGELOG entry.
