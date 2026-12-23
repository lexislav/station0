---
title: Admin in more languages (sk, de, then fr, pl, es) and a language per account
status: open
priority: low
area: admin
created: 2026-12-23
related: [admin/lang/en.php, src/Bootstrap.php, src/Service/UserPrefs.php, admin/assets/markdown-field.js, TODO/admin-date-format-locale.md]
---

## Problem
The admin exists in English and Czech only. The language is one setting for
the whole site (`admin_locale`), not a choice of the account.

## Why it matters / why deferred
Editors abroad need their own language. The user decided on 2026-12-23 to wait
until the current admin UX round is done, because the texts still change.
Russian is not wanted.

State on 2026-12-23: about 1,100 strings (core 767, bundled plugins 326), some
6,200 English words. A language is a file `admin/lang/<code>.php` plus one per
plugin (their `Plugin.php` lists the languages by hand); a missing string falls
back to English.

## Proposed fix
1. **Groundwork:** language per account in the profile (`UserPrefs`, default
   `admin_locale`); plural forms through one helper (now only
   `columns_blocks_*` has one / few / many); ToastUI's own tooltips (no
   `language` is passed to the editor, so they are probably English in the
   Czech admin — read from the code, not checked in a browser); plugins load
   their language files by name.
2. **Trial:** Slovak and German, each read by a native speaker; check long
   words in buttons, tabs and narrow columns.
3. French, Polish, Spanish.
4. A test that lists missing and extra keys per language; new languages may
   lag behind (English fallback), en and cs may not.

## Done when
- An account can pick its admin language; sk and de are complete and checked;
  the key test exists. The other languages have their own item or are done.
