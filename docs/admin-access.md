# Admin access: menu groups, roles, sign-in

Who may open what in the admin (password reset, two-factor sign-in and the
admin's own assets: see the last sections). Three things decide it, checked together:

1. the **admin role ladder** — `admin` ⊃ `chief-editor` ⊃ `editor` ⊃
   `contributor` *(≥ 0.52)* (`Station0\Support\Roles`); a check for a role
   passes for every role above it, and `admin` passes every check;
2. the **roles of a menu group** — `roles:` in `site/content/_groups.yaml`;
3. **own roles** *(≥ 0.26)* — `roles:` in a collection's `_collection.yaml`,
   `Roles:` in a page's front matter.

A collection or page with neither group roles nor own roles is open to every
admin user (`admin.roles`), as before. When both are set, both must pass.

A file that cannot be read (a typo in the YAML) opens nothing: a collection
with a broken `_collection.yaml`, and every page and collection in a menu
group while `_groups.yaml` is broken, are for admins only until the file is
repaired. `writable/logs/app.log` names the file *(≥ 0.60.16)*.

Who may *publish*: every role from `editor` up. A `contributor` *(≥ 0.52)*
writes drafts and sends them for review — see
[Contributors and review](#contributors-and-review--052). Other fine-grained
rights (rights per item) are not part of this: an editor who may open a page
or collection may do everything an editor may with it.

## Menu groups

```yaml
# site/content/_groups.yaml
taxonomy: { label: Taxonomy, roles: [editor] }
sections: { label: Sections, roles: [chief-editor] }
```

Members join with `group: Taxonomy` (`_collection.yaml`) or `Group:
Taxonomy` (page front matter; the page and its subtree, the nearest
ancestor-or-self with `Group:` wins). `roles` accepts a list or a comma
list; omitted = everyone.

The older `site/content/collections/_groups.yaml` is deprecated and not read
from the next minor release on: move its groups (their `roles` too) to the
file above.

Since 0.26 the group's roles are **enforced for pages too**, not only for
the tab (before, an editor could still open a restricted group's pages
through the Structure tree).

## Own roles

A collection:

```yaml
# site/content/collections/rubrics/_collection.yaml
label: Rubrics
group: Taxonomy           # the editors' tab …
roles: [chief-editor]     # … but only chief editors (and admins) may open it
```

A page subtree:

```
# site/content/pages/magazine/archive/page.txt
Title: Archive
Roles: chief-editor
---
```

- `Roles:` is a comma list (or a YAML list) of role names from
  `config/roles.php`; the ladder applies (`Roles: editor` admits chief
  editors and admins).
- It covers the page and every page below it. The nearest ancestor-or-self
  that sets `Roles:` wins, so a sub-page may set its own. Like `Access:`, the
  **homepage's own value is not inherited**: `Roles:` on the homepage guards
  the homepage only, never the whole site.
- It is a structure key: read from the default-language file only (never a
  translation), not editable in the page form, reserved as a page-field name.
  Set it in the file, like `Group:` and `AllowedChildTemplates:`.

## What is enforced

`Station0\Service\NavGroups` has one check per kind — every admin action
uses it:

- `canAccessCollection($name)` — the collection's group roles and its own
  `roles`;
- `canAccessPage($urlPath)` — the roles of the page's group and its own
  `Roles:` (both inherited as above).

Pages (403 for a user who fails the check):

| Action | Checked |
|---|---|
| Edit form, save, save a translation | the page |
| Rename (slug change), delete | the page and every page below it |
| Delete a translation | the page |
| New page form, create, template list for a parent | a new child of the parent |
| Drag & drop move (`/pages/reorder` with `moved`) | the moved page with its subtree and the target parent (JSON 403) |
| Reorder, *Move to position…*, records window | the parent (JSON 403); a sibling the user may not open keeps its `Sort:` |
| Upload (`/upload`, `pagePath`) | the page (JSON 403) |
| Preview of a non-live page on the public site | the page (else 404 / 410 as for visitors) |
| SEO plugin preview (`/seo/resolve?path=`) | the page (JSON 403) |

Collections: list, items, forms, saves, deletes and uploads (`/upload-
collection`) — 403, as before for group roles; now the collection's own
`roles` count too.

What the user sees:

- **Menu:** a group tab lists only the members the user may open; a group
  without any gets no tab. The generic *Collections* and *Streams* tabs leave
  out what the user may not open.
- **Structure tree:** pages the user may not open are left out with their
  subtree. When a page below one of them is open to the user (its own
  `Group:` / `Roles:`), the hidden page stays as a *locked* row — title only,
  no link, no actions, no dragging, nothing can be dropped into it — so the
  path to the open page is kept. Stream previews and the stream records panel
  leave out records the user may not open. The *Parent* choice of the page
  form lists only pages the user may add children to.
- **Quick search (⌘K):** pages and items the user may not open are left out.
- **Used by** card and delete warning: a page or item that points here but
  that the user may not open is counted, shown as *Content you cannot open* —
  no title, path or link. The delete warning keeps the full count, so the
  user still learns that deleting breaks links.
- **Select fields** with `options_from: collection:x` / `pages:` keep
  working in forms of users who may not open `x`: they only choose a value,
  the options (titles) are listed as before.

Not covered: dashboard widgets of plugins (the analytics widget lists the
most visited public URLs, the redirects widget 404 paths — public data),
plugin admin pages other than the SEO preview (they check their own role),
the redirect rules (site-wide).

**Edits made meanwhile** *(≥ 0.44.1)*: the *Delete* buttons of the page and
collection-item edit forms send the version the form opened; when the file
changed since (another editor, a task, a deploy), nothing is deleted and
the form opens again with a notice. Drag & drop in the tree and stream
records checks the versions of the rows it would move or re-sort the same
way (409, the list reloads). This applies to every role.

## Contributors and review *(≥ 0.52)*

A `contributor` may **write but not publish**: outside or junior authors
(students, freelancers, a club's members) create pages and collection
items, save them as drafts and **submit them for review**; an editor (or
above) **publishes** them or **returns** them to the author with a note.

```bash
php vendor/bin/console user:create jana jana@example.com contributor
```

Contributors enter the admin with the default `admin.roles`. A site that
lists its own `admin.roles` must add `contributor` (a listed role admits
the roles *above* it, never below: `['admin', 'editor']` keeps contributors
out). Chief editors can create contributor accounts on **Users**.

### States

`Status: pending` (*In review*) is a third non-live state beside `draft`
and `archived`: 404 on the public site, left out of listings, navigation,
queries, search, the sitemap, `llms.txt` and IndexNow, like a draft.
A `PublishAt` / `ExpireAt` stored with it does nothing until an editor
publishes. Required fields (`required: true`, list `min:`) are checked when
an entry is submitted, not only on publish.

### What a contributor may do

Everything is decided on the server (`Station0\Service\ContentRights`), for
every route — the form only follows it:

- **Create** pages (under parents their groups / `Roles:` let them add to)
  and collection items. The new file gets `CreatedBy: <user id>`.
- **Edit, delete, upload into** only **their own** entries (`CreatedBy:`
  = their id) while **every language version** is `draft` or `pending`.
  Content without `CreatedBy:` — everything created before 0.52, by hand or
  by a task — belongs to nobody, so it stays an editor's.
- **Save draft** / **Submit for review** are the only two outcomes: the
  posted status and the schedule (`PublishAt`, `ExpireAt`) are ignored, an
  entry in review stays in review when they save it again (it can be taken
  back with *Save draft*). `force_overwrite`, the template switch and
  translations follow the same rule.
- **Propose changes to their own live entries** *(≥ 0.57)* — see
  [Pending revisions](#pending-revisions--057) below. Live content they
  did not create opens **read-only**, without save or delete buttons.
- **Never**: reorder, drag & drop moves, *Move to position…* (403 for any
  `/pages/reorder`), rename the slug of, or delete, a page with sub-pages
  they don't own (a delete takes every sub-page with it, *≥ 0.56*), delete
  or directly change live / archived content, edit `_media.yaml` defaults
  (live data) of live entries or of others' files, settings, Users,
  redirects, plugin pages for `editor`, tasks without `roles: [contributor]`.
- **Others' drafts are hidden**: other people's drafts and entries in
  review are left out of the Structure tree, stream records, the item
  lists and the quick search, their edit form is 403 and their preview
  on the public site a 404. Live content stays visible (read-only).

### Review

Editors and above see **Review** buttons on an entry in review: *Publish*
(status published, with the dates of the form) and *Return to author* (back
to draft, optional note shown to the author on the form and in the
e-mail). They may also simply save it with any status.

- **Dashboard:** *Waiting for review* lists every entry in review the user
  may open (pages and collection items, translations per language); the
  sidebar's Dashboard link shows the count. Contributors get *My drafts*
  instead (their own drafts and entries in review, returned ones marked).
- **E-mails** (`Service\ReviewNotice`, after the response, never break a
  save): on submit to every active account that may publish and open the
  entry (group / own roles count), not the author; on publish / return to
  the author (unless they did it themselves). Needs a working
  `mail.from` (Settings → E-mail).
- **Events** for tasks and plugins, after the save: `page.submitted`,
  `page.approved`, `page.returned` and `collection.item.submitted|approved|
  returned`. Payload = the `page.saved` / `collection.item.saved` payload +
  `by` (acting user id), `created_by`, `note` (the return note).

```php
// site/tasks/notify-slack.php
'on' => ['page.submitted:/blog'],
```

### Pending revisions *(≥ 0.57)*

A contributor can keep **their own published pages and items** up to date
without taking them offline. On an entry they created (`CreatedBy:`) that
is live or archived in some language, the form opens normally and a save
does not touch the live file: it stores a **proposed change** (a pending
revision) next to it. The live version stays on the site, unchanged, until
an editor publishes the change.

- **What a revision holds:** the text the form edits — title, meta title,
  page fields (template and plugin fields), body; for items the title,
  fields and body. Slug, template, sort, status and dates are never part
  of it (those inputs are not shown), so publishing can't move, retemplate
  or unpublish anything.
- **Author:** *Save draft* keeps the proposal to themselves, *Submit for
  review* sends it (reviewers get the e-mail *Change waiting for review*).
  Their form always opens the proposal, with a card *Proposed change* and
  *Discard my proposal*. Required fields are checked on submit. Uploads
  are allowed: files go next to the entry and stay unlinked until the
  change is published. Image defaults (`_media.yaml`) stay the editors'.
- **Reviewer:** the edit form shows the live version and above it the
  card with a **field-by-field diff** (words removed / added, blocks by
  their fields *(≥ 0.66)*; [how to read it](content-history.md#reading-a-comparison)) and
  *Publish changes*, *Return to author* (optional note; the proposal is
  kept as a draft with the note, the author gets an e-mail) and *Discard
  proposal*. Publishing lays the proposal over the current live entry and
  saves it once — structure and visibility stay as they are live — then
  deletes the proposal; events `page.saved` + `page.approved` (items:
  `collection.item.saved` + `.approved`), each with `revision: true`.
  Returning fires `page.returned`, submitting `page.submitted`, also with
  `revision: true`.
- **Conflicts** (`ContentVersion`): a proposal remembers the version of the
  live file it started from. When the live file changed since (an editor
  saved it, a deploy), the card warns, and *Publish changes* is refused with
  a *Publish anyway* button (publishing replaces those changes). It is also
  refused when the proposal changed after the reviewer opened it. Two tabs
  of the author's own proposal conflict like any edit form (409,
  *Overwrite anyway*).
- **Only a submitted, complete proposal goes live:** *Publish changes* and
  *Publish anyway* are refused while the proposal is a draft (its author took
  it back, or another editor returned it meanwhile), and when it leaves
  required fields empty on a published entry — a field may have become
  required after the submit. The card lists the gaps; return the proposal
  to its author.
- **Queue:** proposals waiting for review are listed in *Waiting for review*
  next to entries in review (tag *change*, count in the sidebar); the
  author's own proposals appear in *My drafts*.
- **Languages:** each language has its own proposal; publishing one
  writes only that language's file (a proposal on a translation not
  written yet creates it). Deleting a translation deletes its proposal.
- **Storage:** `page.pending.txt` next to `page.txt` (translations
  `page.pending.en.txt`; items `item.pending.txt` /
  `item.pending.en.txt`) — the same front matter format plus
  `RevisionState` (draft | pending), `RevisionBy`, `RevisionAt`,
  `RevisionBase` and `ReviewNote`. It travels with the folder (rename,
  move, delete) and sits in backups / git with the content. It is never a
  content file: the content index, search, relations, the sitemap and
  `llms.txt` don't see it, `/media` answers 404 for it, and an upload never
  takes its name. Don't edit it by hand while it waits; delete it to drop
  a proposal.

### Stored keys

| Key | Where | Meaning |
|---|---|---|
| `Status: pending` | page / item file, per language | in review |
| `CreatedBy: 7` | default file only (shared, never translated) | account id of the creator |
| `ReviewNote: …` | the language file that was returned | the reviewer's note; cleared on the next submit / publish |
| `*.pending.txt` *(0.57)* | next to the live file, per language | a proposed change (see Pending revisions) |

`CreatedBy` and `ReviewNote` are reserved page-field names and not editable
in the form; the revision file's `RevisionState`, `RevisionBy`,
`RevisionAt` and `RevisionBase` exist only there.

## Password reset and sign-in links *(≥ 0.26.2)*

The admin's **Forgot password** form (`{adminPath}/forgot-password`) and
the member sign-in link (`{loginPath}/link`) never tell whether an address
has an account:

- every well-formed address gets the same answer — a 303 to
  `?sent=1` ("If that e-mail exists you will receive a … link"), same
  headers, same page, same time;
- the account lookup, Delight's reset token / the sign-in link and the
  e-mail run **after the response** (`Support\AfterResponse`: shutdown
  function, `fastcgi_finish_request` under PHP-FPM, else an explicit flush
  of the `Content-Length: 0` redirect), so a known address is not slower;
- mail goes out only for a real (admin: verified, reset allowed; member:
  active) account. Everything else — unknown or unverified address, reset
  disabled, Delight's own throttle, a failed e-mail — is written to
  `writable/logs/app.log` (never the token) and never shown, so "I didn't
  get the mail" is answered from the log;
- only malformed input (422 "Please enter a valid e-mail address") and the
  rate limit (429 with `Retry-After`) answer differently — for every
  address alike.

Rate limits (`RateLimiter`, table `station0_throttle`, fixed window with
lockout for the rest of the window):

| Flow | Per client IP | Per address (any, known or not) |
|---|---|---|
| Admin forgot password | `admin-forgot:ip:<ip>` 5 / 15 min | `admin-forgot:mail:<sha1>` 3 / hour |
| Member sign-in link | `member-link:ip:<ip>` 10 / hour | `member-link:email:<sha1>` 3 / hour |

Addresses are stored hashed (sha1 of the lower-cased address). Delight's own
per-account reset throttle still applies on top, silently.

## Managing accounts *(≥ 0.68)*

**Users** (admins and chief editors) lists the accounts; a name or *Edit*
opens the account (`{adminPath}/users/{id}/edit`) with everything that can be
done to it. A chief editor reaches every account but admins.

| Action | What it does |
|---|---|
| Name, e-mail, role | Saved together. The e-mail must be free, a new user name too. A changed e-mail ends the links sent to the old one. |
| **Suspend** / **Restore access** | The account stays with its content, but cannot sign in to the admin or the site and is signed out everywhere with the next request. The sign-in answers as to a wrong password; no reset or sign-in link is sent. *Suspended (n)* above the list shows only these. Also `console user:suspend` / `user:restore <user\|email\|id>`. |
| **Sign in as** | Admins only, see below. |
| **Send link**, **Turn off 2FA** | See the next sections. |
| **Delete** | For good: the account and every row about it (sign-ins, links, passes, preferences, 2FA, rate limits). Pages and items it wrote stay. Event `user.deleted` ([plugins.md](plugins.md)) lets tasks and plugins erase their own data. |

Nobody changes their own role, suspends or deletes themself, and the last
admin who can sign in keeps the role and the access.

### Signing in as another user

An **admin** can continue as another account, to check what it sees or to look
into a problem, without knowing its password. Not possible for another admin, a
suspended account or oneself.

- **An account of the admin** (chief editor, editor, contributor): the
  administration as they have it, with a bar *You are signed in as …* on every
  screen. What is saved is saved under their name, history and review included.
  Their profile (password, 2FA) and the *Users* screen are closed.
- **A member** (only with `access.loginPath`): the public site as they see it,
  for at most an hour and until the browser closes; drafts are not shown. The
  admin stays signed in to the administration. The password cannot be changed
  and the account cannot be deleted (`login.error` = `impersonated`), but the
  site's own forms work and act for the member: a site action tells such a
  visit by `$ctx->visitor()->isImpersonated()`, a template by
  `visitor.impersonated`.

*Back to my account* in the bar ends it; signing out signs the admin out too.
It also ends by itself when the admin or the account is suspended, deleted or
signed out everywhere, or the admin loses the role. The visits are not counted
in the statistics or the search log, the account's *last sign-in* does not
change, and `app.log` records who signed in as whom and when they came back.
The account's owner is not told: if your rules require it, tell them.

## Sending a user a link *(≥ 0.28)*

**Users** (admins and chief editors) can help someone who lost access, and
create accounts without inventing a password:

- **"Send link"** on the account's screen (`POST
  {adminPath}/users/{id}/reset-link`, CSRF) mails the account a link:
  - **admin accounts** (a role in `admin.roles`): a link to the admin's
    **reset-password** form, the same one the *Forgot password* mail opens.
    Setting the password there ends the account's other sessions and
    remember cookies (Delight) and its visitor passes on the public site;
  - **members**: a one-time **sign-in link** to `{loginPath}/link` (the same
    e-mail as the self-service link, the site's `emails/login-link.twig` when
    present); the member can set a password on the site afterwards. Without
    `access.loginPath` members get no link (no button, 422).
- **"Send an invitation instead of setting a password"** on the *New user*
  form creates the account with a random password nobody knows and mails
  the same link with invitation wording (`email_invite_*`,
  `member_invite_*`; the reset form then says "Choose your password"). If
  the mail fails the account still exists — its screen opens and says so,
  and "Send link" tries again.

| | Valid for | Works |
|---|---|---|
| Reset / sign-in link | 6 hours (`AccountLinks::RESET_TTL`) | once |
| Invitation | 72 hours (`AccountLinks::INVITE_TTL`) | once |

- **Who for whom:** the same reach as deleting — a chief editor never sends
  a link to an admin account (no button, 403); editors and contributors have
  no Users screen.
- **Rate limit:** `admin-reset:<user id>` 5 links per account and hour
  (`UserController::LINK_MAX` / `LINK_WINDOW`), invitations included ⇒ 429
  with `Retry-After`. Unlike the self-service form, the admin's IP is not
  limited, so helping several people does not lock *Forgot password* for
  the office (the admin token is written to Delight's `users_resets`
  directly, not through `forgotPassword()`, whose per-IP throttle it would
  hit).
- **Feedback:** the mail is sent in the request; the screen shows "Link sent
  to …" or the mail error (502, the link is withdrawn). `app.log` records
  who sent which kind of link to whom — never the token.

**Trying it without a mail server:** `'mail' => ['transport' => 'log', …]`
in `site/config.php` writes every message (links included) to
`writable/logs/mail.log` instead of sending it — for development only.

## Changing your own password *(≥ 0.42)*

*Your profile* → *Password* asks for the current password (5 wrong tries
per 15 minutes, `admin-password:<user id>`). A change signs the account out
everywhere else: Delight's `logOutEverywhereElse()` ends its other sessions
and deletes its "remember me" cookies; the session that made the change
stays signed in. (A password reset through the mailed link did that
already.)

## Two-factor sign-in *(≥ 0.41)*

Admin accounts can add a second factor to the password: a six-digit code
from an authenticator app (TOTP, RFC 6238 — Google Authenticator,
Microsoft Authenticator, 1Password, Aegis …). No SMS, no e-mail codes.

**Turning it on** — *Your profile* → *Two-factor sign-in* → *Set up*: the
page shows a QR code (rendered on the server as inline SVG by
`bacon/bacon-qr-code`; the secret is never sent to another service) and the
key for manual entry. The setup waits 30 minutes for the first code from
the app; that code, with the **current password** *(≥ 0.42.1 — a stolen
session alone can't put someone else's app on the account and lock its
owner out)*, turns 2FA on and the page shows **six recovery codes,
once** (`XXXX-XXXX-XXXX-XXXX`, each signs in once). Turning it on ends the
account's other sessions and "remember me" cookies.

**Signing in** — after the right password the account is *not* signed in
yet: `{adminPath}/login/2fa` asks for the code (5 minutes; the admin stays
closed — `AuthMiddleware` sees no sign-in). A code is accepted one time step
(30 s) either side of the server's clock and only once; a recovery code
works too (then the profile says how many are left). "Remember me"
(14 days) is set only after the code; a device signed in that way is not
asked again until the cookie ends.

**Trust this device** *(≥ 0.44)* — the code step has a box *Trust this
device for 30 days*. Ticked, the browser gets a cookie and, for that
account, the next sign-ins there ask for the **password only**; the code
is skipped. Unlike "remember me" it survives signing out, and it never
replaces the password. One account per browser (trusting it for another
account replaces the cookie). It ends:

- after `admin.trustDays` (default 30, counted from the tick — using it
  does not extend it);
- when the account's password changes (profile, *Forgot password*, an
  admin's link, the console — any change of the stored password);
- when 2FA is turned off or reset (profile, *reset 2FA*, `console
  user:2fa-reset`), set up again, or new recovery codes are made;
- on the profile: *Two-factor sign-in* → *Trusted devices* lists the
  browsers (kind, since, last used, until; *This browser* marked) with
  *Forget* per row and *Forget all trusted devices* (no password needed —
  it only takes access away).

`'admin' => ['trustDays' => 0]` removes the box; existing cookies stop
working. The policy `require2fa` is unaffected: a trusted device belongs to
an account that has 2FA on.

The cookie `station0_trusted` = random selector + token, `Path` = the
admin path, `HttpOnly`, `SameSite=Strict`, `Secure` when `session.secure`.
The table `station0_trusted_devices` (created on first use) stores the
account, the selector, the token's SHA-256, the browser kind, the times
and a hash of the account's password hash and 2FA setup — a database copy
gives no usable cookie, and a password or 2FA change made around the admin
still ends the trust. `app.log`: `Trusted device added`, `Two-factor
sign-in skipped on a trusted device`, `Trusted devices forgotten` (count,
reason, who) — never a token.

**Turning it off** — on the profile, with the current password and a code
(or a recovery code). Recovery codes go with it.

**New recovery codes** *(≥ 0.42)* — *New recovery codes* on the profile,
with the current password and a code (or one of the old recovery codes):
six new codes, shown once; the old ones stop working. When two or fewer are
left, the profile says so and opens that form.

**The owner is told** *(≥ 0.42)* — an e-mail to the account's address when
2FA is turned on, turned off (by the owner, by an administrator — named —
or from the console) and when new recovery codes are made: what, when, and
"if this was not you, change your password". It never carries a code or the
secret. Sent after the response (in the console at once); a missing or
failing mail setup is logged (`Two-factor notice not sent`) and changes
nothing else.

**Lost phone** — in this order: a recovery code; an admin (or a chief
editor, for accounts below admin) clicks *Turn off* on the account's screen
(not for their own account); on the server
`php vendor/bin/console user:2fa-reset <user name | e-mail | id>`. The
account then signs in with the password alone and sets 2FA up again.
Resets and every turn-off are logged in `writable/logs/app.log` (who, how).

**Password reset does not turn 2FA off.** The *Forgot password* mail and
an admin's *send link* only set a new password; the next sign-in still asks
for the code. Someone who lost both the password and the phone needs a
recovery code, an admin's reset or the console.

**Public site (members-only access).** An account with 2FA on never signs
in through `access.loginPath` — the password form answers `two_factor`
(*sign in through the administration*), no sign-in link is mailed and an
older link is refused — so a password alone never opens a session for it.
Signed into the admin, the account counts as signed in on the site anyway
(`visitor.staff`). Site templates: add `two_factor` to the error texts of
`login.twig`.

**Requiring it** — `site/config.php`:

```php
'admin' => [
    'require2fa' => ['admin'],   // false (default) | true (every admin account) | role names
],
```

A role name covers that role and the roles above it (`['contributor']` =
every admin account, `['editor']` = all but contributors *(≥ 0.52)*; `true`
= every account entering the admin). An account it applies to and without
2FA reaches only its profile (and sign-out) until it sets 2FA up; it cannot
turn 2FA off.

| Limit | Key | Value |
|---|---|---|
| Codes at sign-in | `admin-2fa:<user id>` | 5 / 15 minutes ⇒ 429 + `Retry-After` |
| Wrong first code (or password, *≥ 0.42.1*) of a setup | `admin-2fa-setup:<user id>` | 5 / 15 minutes *(≥ 0.42)* |
| New setups (secrets) | `admin-2fa-start:<user id>` | 5 / hour *(≥ 0.42)* |
| Turning off (wrong password or code) | `admin-2fa-off:<user id>` | 5 / 15 minutes |
| New recovery codes (wrong password or code) | `admin-2fa-codes:<user id>` | 5 / 15 minutes *(≥ 0.42)* |

**How it is stored.** Delight\Auth's 2FA tables in the site database:
`users_2fa` (the secret; `expires_at` NULL = on, a time = setup waiting
until then) and `users_otps` (recovery codes hashed, used codes for 15
minutes as a denylist). Delight still runs the password step and keeps the
sign-in pending; `Station0\Service\TwoFactor` does the rest — setup,
recovery codes, the code check (±1 step; Delight alone allows ±2) and the
end of the sign-in through Delight's own sign-in bookkeeping, "remember me"
cookie included; `Service\TrustedDevices` the trusted browsers *(≥ 0.44)*.

**The secret is encrypted** *(≥ 0.42)* — libsodium `secretbox`
(`Support\SecretBox`, stored as `s0e1:…`), so a copy of
`writable/db.sqlite` alone no longer gives the secrets. The key, first
found wins:

1. `'admin' => ['twoFactorKey' => '…']` in `site/config.php`,
2. the environment variable `TWO_FACTOR_KEY` (`.env`; 32+ characters, e.g.
   `php -r 'echo bin2hex(random_bytes(32));'`),
3. `writable/2fa.key`, generated on first use (mode 0600, next to
   `thumbs.key`).

Secrets stored by 0.41 (plain Base32) are encrypted on the first admin
request after the update (logged `Two-factor secrets encrypted`); nobody
has to set 2FA up again. Keep the key **apart from the database backups**
and **with the site**: moving to another server, take `writable/2fa.key`
(or the env value) along. A lost or changed key makes the secrets
unreadable — `app.log` says `Two-factor secret cannot be decrypted`, the
app codes stop working, recovery codes still sign in (they are hashed, not
encrypted). Then: turn 2FA off and on again on the profile (password +
recovery code), or *reset 2FA* / `console user:2fa-reset`. Switching from
the file to `TWO_FACTOR_KEY` is a key change too — put the file's value in
the variable. Without libsodium in PHP (rare builds) secrets stay plain
text as before.

**Sites made before get-station0 v0.43.0: keep the key out of Git.** Newer
skeletons ignore the file, but `composer update` never changes a site's own
`.gitignore`, so an older site has to add the line itself:

```
/writable/2fa.key
```

`git check-ignore -v writable/2fa.key` prints the rule when it works, nothing
when it is missing or the key is already committed.
`git log --all --oneline -- writable/2fa.key` shows whether the key was ever
committed. If it was:

1. Copy the key aside on every server deployed from Git: a pull of the next
   commit deletes the file there, and app codes stop working without it.
2. `git rm --cached writable/2fa.key`, add the line above, commit, deploy, put
   the key back where it is missing.
3. The key stays in the Git history, so treat it as known. Alone it opens
   nothing (the secrets are in `writable/db.sqlite`), but whoever also gets
   the database can read them. To replace it, delete the file (a new one is
   generated) and have every account set 2FA up again, as after a lost key.

## Signed out while editing *(≥ 0.63)*

A page or collection item form can stay open longer than the sign-in lasts.
Before such a form is sent (save, publish, return, delete, template switch),
it asks `GET {adminPath}/login/status`:

| Answer | What the editor sees |
|---|---|
| signed in, same account | nothing, the form is sent with the session's current CSRF token |
| `{"signedIn": false}` | *You have been signed out*: sign in in a new tab, come back, save |
| another account | *Another account is signed in*: both e-mails, nothing is sent |
| no usable answer in 10 s | *The site is not answering*: try again, or *Save in a new tab* |

The text stays in the form in every case.

- **What the address tells.** Signed in: `user` (id), `email`, `csrf` (name and
  value of this session's token). Everyone a save would be turned away from
  gets `{"signedIn": false}` and no reason: signed out, waiting for the 2FA
  code, a member without an admin role, an account that `require2fa` holds on
  its profile. Always `private, no-store`. Another site cannot read the answer
  (no CORS headers), and every POST still needs the token.
- **Sessions don't last longer.** The form asks when it is sent, and when the
  editor returns to the tab while the dialog is open. It never asks on a timer,
  so an open form does not keep a sign-in alive. The question is an ordinary
  admin request: the "remember me" cookie signs the browser in again as it
  would on any page, and the save then goes through without a dialog.
- **Another account.** The forms post `form_user`, the id of the account that
  opened them. `AuthMiddleware` refuses a POST whose `form_user` is not the
  signed-in account with `409` and stores nothing. Requests without the field
  (scripts, plugins) are not affected.
- Uploads and pasted images from a form whose session expired still fail with
  an error until the next save; the text is not affected.

## Admin assets and Content-Security-Policy *(≥ 0.26.2)*

The admin loads no JS or CSS from other hosts. Its third-party libraries
ship in the package, pinned, in `admin/assets/vendor/` (versions, licences
and SHA-256 in its `README.md`):

| Library | Version | Used by |
|---|---|---|
| ToastUI Editor (`-all` bundle + CSS + dark theme) | 3.2.3 | text blocks and `type: markdown` fields (`admin/assets/markdown-field.js`, `Station0Markdown.create()`) |
| SortableJS | 1.15.2 | page tree (`pages/list.twig`), blocks and list rows |
| js-yaml | 4.1.0 | block bodies in the page editor |

They are served by `{adminPath}/assets/vendor/<file>` (only `.css` / `.js`)
with `?v={{ app.assetVersion }}` — package version + newest mtime under
`admin/assets/`; a request with the current `v` is cached for a year
(`immutable`), other requests for a day. Works from
`vendor/lexislav/station0/` like the rest of `admin/assets/`.

Every admin response carries `Content-Security-Policy: frame-ancestors
'none'; script-src 'self' 'nonce-<random>'; object-src 'none'; base-uri
'self'` (`SecurityHeadersMiddleware`, since 0.27; before: `'unsafe-inline'`).

- **No script from another host** — the libraries above are vendored, and a
  plugin's admin template must ship its scripts too (no CDN).
- **Inline scripts only with the nonce.** `Support\CspNonce` (container)
  holds one random value (16 bytes, base64) per request: the middleware
  resets it when an admin request comes in and names it in the header;
  templates print it with the Twig function `csp_nonce()` —
  `<script nonce="{{ csp_nonce() }}">`. An injected `<script>` without it
  does not run, which turns most stored-XSS payloads (a session in the
  admin can publish content and manage users) into dead text.
- **No inline handlers.** `on…=` attributes and `javascript:` URLs never
  run under this policy. The admin templates use `data-confirm` (forms, and
  single submit buttons *(≥ 0.57)*; with `data-page-delete` the redirects
  plugin's delete question *(≥ 0.53)*),
  `data-hide-broken` (images) and `data-mirror` (colour inputs), handled by
  `admin/assets/admin.js` (loaded synchronously in `<head>` of
  `layout.twig`, delegated listeners on `document`); everything else is
  wired with `addEventListener` in nonce'd blocks.
- `'unsafe-eval'` was never allowed (ToastUI's `new Function` fallback is
  not reached). `style-src` is not restricted — ToastUI and the templates
  use inline styles.

Plugin templates: see `docs/plugins.md` → "Scripts in admin templates".

**Upgrading a library** (library repository only): change the version in
`scripts/vendor_admin_assets.py`, run it (npm tarballs are checked against
the registry's integrity; the ToastUI bundle, which exists only on NHN's
CDN, against a pinned SHA-256 — the run prints the new values to paste
back), go through the check list in `admin/assets/vendor/README.md`
(editor modes, toolbar, image upload, dark theme, clean paste, drag & drop
in the tree, stream records, blocks and list rows), add a CHANGELOG entry.
`python3 scripts/vendor_admin_assets.py --check` compares the committed
files with fresh downloads.

## Tests

`tests/Admin/UnsavedAppTest.php` (sign-in check, form of another account),
`UnsavedBrowserTest.php` (the forms in headless Chrome).

`tests/Admin/GroupRolesAppTest.php`, `tests/Admin/ContributorAppTest.php`
(contributor limits on every route, review, queue, e-mails, events),
`tests/Admin/RevisionAppTest.php` + `tests/Support/ContentDiffTest.php`
+ `tests/Service/EntryDiffTest.php` (pending revisions, diff), `tests/Admin/ChiefEditorAppTest.php`,
`tests/Support/RolesTest.php`,
`tests/Admin/AccountEnumerationAppTest.php`,
`tests/Admin/AccountLinksAppTest.php` (reset / sign-in / invitation links),
`tests/Admin/AccountManagementAppTest.php` (edit, suspend, delete, member's own
deletion), `tests/Admin/ImpersonationAppTest.php` (signing in as another user),
`tests/Admin/TwoFactorAppTest.php` + `tests/Service/TwoFactorTest.php`
(two-factor sign-in, RFC 6238 test vectors, trusted devices),
`tests/Admin/VendorAssetsAppTest.php`, `tests/Admin/CspNonceAppTest.php`
(every inline script of the rendered admin screens carries the response's
nonce, no `on…=` in templates), `tests/Middleware/SecurityHeadersMiddlewareTest.php`.
