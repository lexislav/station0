---
title: Contributor role — writes drafts, a higher role approves and publishes
status: open
priority: medium
area: auth
created: 2026-12-18
related: [src/Support/Roles.php, config/roles.php, src/Support/Visibility.php, src/Controller/Admin/PageController.php, src/Controller/Admin/CollectionController.php, TODO/content-history.md, TODO/auth-account-management.md]
---

## Problem
Every admin role can publish. A site that wants outside or junior authors
(students, freelancers, a club's members) has no role that may *write* but
not *publish*: a `contributor` would create a draft and send it for review,
and an editor (or above) approves = publishes it.

Today nothing in the admin is role-gated for content: `/pages/*`,
`/collections/*`, `/upload*`, `/paste`, `/pages/reorder` sit in the authed
group without `RoleMiddleware` (`Bootstrap.php`, admin routes). Rights come
only from `admin.roles` (who enters) and group / page / collection `roles`
(where). There is also no record of who created a page or item.

## Analysis — how hard

Small part (≈ 1–2 days): the role itself.
- `config/roles.php` `'contributor' => Role::CONTRIBUTOR` (Delight has it,
  bit 32); `Roles`: `CONTRIBUTOR`, `INCLUDES[EDITOR] = [CONTRIBUTOR]`,
  `RANKED`; `admin.roles` default + `expand()` (listing `contributor` lets
  everyone above in — already how `expand()` works); `assignable()` covers it;
  lang `role_contributor` (en / cs); Users screen, `console user:create`.
- Because of the ladder, `roles: [contributor]` on a group / task means
  "contributors and up" for free.

Medium part (≈ 3–5 days): "may not publish" enforced on the server.
One capability check, e.g. `Roles::mayPublish($held)` (= editor or above),
consulted everywhere a live state can arise:
- `PageController::store()` / `update()` / `updateTranslation()` and
  `CollectionController` store / update / translation: a contributor's
  `Visibility::fromForm()` result is forced to `draft` (or `pending`, below);
  `PublishAt` / `ExpireAt` ignored. Not just hidden in the form — the POST
  must be refused / clamped.
- Edits of **already live** content: this is the real design question (next
  section). Until it is solved a contributor must not save a live page / item
  at all (403 on update, read-only form).
- Structure actions that change the live site: `reorder` (drag & drop, move to
  another parent, Move to position…), rename of the slug, delete, delete
  translation, template switch of a live page — refused for contributors
  unless the page is their own draft.
- Uploads (`UploadController`) to a live page put files on `/media` at once —
  allow only into own drafts (or accept it; files are not linked until
  publish).
- Tasks (only with `roles` that include them), redirects plugin (exact rules
  are editor+ already via `editor` route role — contributor must get 403
  there: plugin admin groups registered for `editor` stay closed by the
  ladder), SEO / analytics routes: check every plugin route role.
- Preview: `canPreview` lets every `admin.roles` account preview every
  non-live page; a contributor should preview only own drafts (+ those in
  review?). Search (`ContentSearch::admin()`), tree, stream records show all
  drafts — decide whether a contributor sees other people's drafts.

Large part (≈ 1–2 weeks): the review workflow.
1. **State `pending` (in review).** A third non-live state beside draft /
   archived: `Status: pending` in `Visibility` (+ `ownState()`, badges
   `_visibility_status.twig`, `StreamRecords` state filter, lang keys,
   `RequiredFields::applies()` — required fields should be checked when
   *submitted for review*, not only on publish). Contributor buttons: "Save
   draft" / "Submit for review"; reviewer: "Publish" / "Return to author"
   (back to draft, optional note).
2. **Authorship.** Pages and items need `CreatedBy:` (user id) written on
   create (a shared, reserved key like `Group:`; never translated) so "own
   draft" can be decided; `Author:` is a display field and can't be trusted.
   Existing content has none ⇒ not the contributor's.
3. **Live content edited by a contributor** — three options:
   a. *Not allowed* (v1, simplest): contributors create new content and edit
      only their own non-live entries. Covers the typical case (articles in a
      blog stream).
   b. *Pending revision*: the change is stored beside the live file
      (`page.pending.txt` / `writable/revisions/…`), the live page stays;
      the reviewer sees a diff and publishes = replaces the file. Touches
      `ContentRepository` (`contentFileIn()` / `Languages::translationFile()`
      must skip it, `/media` must refuse it, `ContentIndex` and
      `SearchIndex` must not index it), the edit form (open the pending
      version), `ContentVersion` conflicts. Shares storage and diff with
      `TODO/content-history.md` — do them together or after it.
   c. Unpublish on edit — rejected: takes the page offline.
4. **Notifications & queue.** "Waiting for review" dashboard widget / list
   (`pages({where: {status: pending}})` is index-only, cheap; collections the
   same), a count in the sidebar, e-mail to reviewers on submit and to the
   author on publish / return (`MailerService`, `AfterResponse`, like
   `TwoFactorNotice`). Events `page.submitted`, `page.approved`,
   `page.returned` (+ collection variants) for tasks / plugins.
5. **Who reviews**: editor and above (simple), optionally a group's / page's
   `roles` decide where (already enforced by `NavGroups`).

Total estimate: v1 (role + server-side clamp + `pending` + `CreatedBy` +
queue, option 3a) ≈ 1.5–2 weeks with tests; pending revisions of live
content (3b) another ≈ 1–2 weeks, best on top of content history.

## Proposed fix
Ship in two steps.
- **v1:** role `contributor`, `Roles::mayPublish()`, `CreatedBy:`, state
  `pending`, contributor limited to own non-live pages / items (create, edit,
  submit, delete own draft, upload into own), review buttons for editor+,
  dashboard queue + e-mail. Server-side checks in every content controller,
  with one guard helper so a new route can't forget it.
- **v2:** pending revisions of live content (3b), together with
  `TODO/content-history.md`.

Pitfalls: the form is not the guard — every POST (store, update, translation,
reorder, delete, upload, template switch, `force_overwrite`) must check;
hooks / tasks writing through repositories stay unrestricted; a scheduled
`PublishAt` set by a contributor must not publish later; `pending` must stay
non-live everywhere (`isLive()`, sitemap, search, IndexNow, `nav_pages()`).

## Done when
- `contributor` assignable on Users / `user:create`, label en / cs, docs
  (`docs/admin-access.md`, README roles, skeleton AGENTS.md / README).
- An app test (`tests/Admin/ContributorAppTest.php`) shows a contributor
  cannot make anything live by any route (store / update / translation /
  reorder / rename / delete / upload / scheduled dates), can create, edit and
  submit own drafts, and cannot see / open other people's drafts if that is
  the chosen rule; an editor publishes and returns.
- `pending` state covered in `Visibility` tests, badges, filters, sitemap /
  search exclusion.
- Review queue widget + notification e-mails, with tests capturing mail.
