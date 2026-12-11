---
title: Users — edit, deactivate and self-delete accounts
status: open
priority: low
area: auth
created: 2026-12-11
related: [src/Controller/Admin/UserController.php, src/Service/UserRepository.php, src/Service/Members.php, src/Service/PassStore.php, src/Service/UserPrefs.php, auth-admin-reset-link.md]
---

## Problem
Account management in the admin is create + delete only
(`UserController`; delete blocks self and the last admin,
`UserController.php:93`). Missing:
- **Edit** an existing user: change role, e-mail, username. Today a role
  change means delete + recreate (and losing prefs, passes).
- **Deactivate** without deleting: Delight has `users.status`
  (`Status::NORMAL`, `ARCHIVED`, `BANNED`, …) and `Members` / `Visitor`
  already treat a non-normal status as inactive, but nothing in the admin
  sets it.
- **Self-service deletion for members** (public site): a member can't
  delete their own account; GDPR erasure requests are handled by an admin
  by hand. Same for a member's own e-mail change.

## Why it matters / why deferred
Daily admin chores on sites with members. Self-deletion is a legal
expectation (GDPR art. 17) for sites that collect member accounts.
Deferred: the basic create / delete was enough for the first sites.

## Proposed fix
1. **`/admin/users/{id}/edit`** (admin role): e-mail (unique, Delight
   `admin()` / direct update), username, role (keep the last-admin guard:
   no demoting the last admin, no demoting yourself), status
   active / deactivated. Deactivate = `status = ARCHIVED` (or BANNED) +
   end sessions / remember tokens + `PassStore` passes of the user.
2. Users list: status column + filter, "Deactivated" badge; sign-in shows
   the generic invalid message for deactivated accounts (no enumeration).
3. **Member self-delete** at `{loginPath}/delete` (POST, CSRF, current
   password or a fresh one-time link for link-only members): deletes the
   account, passes, login links, `UserPrefs`; flash `account_deleted`;
   template hook in `login.twig` / an optional `account.twig`. Fire an
   event `user.deleted` (`Events`) so site tasks / plugins can erase their
   own data (e.g. form submissions).
4. Admin delete uses the same cleanup path (one `UserRepository` /
   `Members` method), so nothing is left behind (passes, login links,
   prefs, throttle rows keyed by user id).

## Done when
- Tests: edit role / e-mail, last-admin guards, deactivated user can't sign
  in and loses passes, member self-delete removes all rows, `user.deleted`
  fires.
- Docs: users section, members section (self-delete route + template
  variables); CHANGELOG entry.
