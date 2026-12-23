---
title: Unsaved text – local drafts, uploads after an expired session
status: open
priority: low
area: admin
created: 2026-12-23
related: [admin/assets/unsaved.js, admin/assets/upload.js, admin/assets/paste.js, docs/admin-access.md, admin-save-failed-notice.md]
---

## Problem
1. The edit forms ask before unsaved text is left behind, but a crash of the
   browser, a killed tab or an empty battery still loses it. Browsers also show
   no question when the page was never clicked or typed into, and phones often
   close a tab without asking.
2. The sign-in is checked before the form is sent, not before an upload, a paste
   or the "Defaults for this file" panel. After a long pause those fail with
   their own error (the CSRF token of the old session) until the next save
   renews the token. The text itself is safe.
3. Checked in Chrome only. `beforeunload`, `<dialog>` and `requestSubmit()`
   exist in Safari 16+ and Firefox, but nobody has tried the forms there.

## Why it matters / why deferred
1 is rare and needs decisions first: drafts in `localStorage` are readable to
everyone who uses the same browser, have to be tied to the account, language
and `base_version`, and need a way to compare and discard. Drafts on the server
would overlap with content history and pending revisions.

## Proposed fix
1. Keep `state()` in `localStorage` per account + entry + language, written when
   typing pauses, removed on a successful save and on sign-out; on opening offer
   it only when it differs, with a comparison (`ContentDiff`).
2. Export the check from `unsaved.js` and run it before `Station0Upload.send()`,
   `/paste` and `/media-meta` when the last answer is older than a few minutes.
3. Walk through the forms in Safari and Firefox.

## Done when
- A tab closed by force offers its text again on the next opening of the form,
  never to another account.
- An upload after an expired session leads to the same dialog as a save.
