# Changelog

All notable changes to `lexislav/station0` are documented here.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [0.68.8] - 2026-12-31

Searching a common word is much faster on a site with many pages.

Nothing to do on update.

### Changed
- **Searching a common word is much faster**, on the site and in the admin (⌘K): the
  marked titles and snippets are made only for the results shown, not for up to 500
  matches. On a test index of 1,400 pages a word with about 480 results takes 10 ms
  instead of 208. Results, order and marked text are the same; the index is not
  made anew.

## [0.68.7] - 2026-12-31

The public search no longer finds internal values of plugins, such as account names.

Nothing to do on update: with a plugin that has page fields (`seo` too), the search
index is made anew with the first search. On a large site run
`php vendor/bin/console search:rebuild` after the update.

### Security
- **Values of plugin page fields for chief editors and admins** could be found with
  the site's search by anybody who typed them, for example a login name. They are
  no longer in the index, unless the plugin says `search: true` on the field.

### Fixed
- **`search: false` on a plugin's page field** was ignored. The values of a plugin's
  selects are no longer indexed either, as in a template's own fields.

## [0.68.6] - 2026-12-31

A plugin can fill a select on the page form with its own data.

Nothing to do on update.

### Added
- **Options of a plugin's select from a function** (`Registrar::pageFields()`):
  `'options' => fn (): array => …` offers, for example, the site's user accounts,
  also in groups. The function runs only when a form or a comparison needs it, and
  never for people without the section's role. A stored value that is no longer
  offered is marked and kept; when the function fails, the form opens and the value
  stays. See `docs/plugins.md`, "Options from a function".
- **Such a select is searched by typing** when it has 15 or more options, without
  regard to case and diacritics.
- **The `placeholder` of a plugin's select** may be a key of the plugin's
  translations, like its label.

## [0.68.5] - 2026-12-30

A time limit set for one long job no longer applies to what runs after it.

Nothing to do on update.

### Fixed
- **PHP's time limit is given back after a job.** The check and repair of the databases
  and a site task with a `timeout` set a limit and left it on. The rest of the same
  process (a long console command, for example) could then be stopped by it.
- **Hosts that disable `set_time_limit()`**: site tasks and the check and repair of the
  databases no longer fail there; they run with the limit the host gives.

### Development
- `composer test` runs to its end in one process: no limit left behind by the database
  check, 512 MB of memory for the tests (`phpunit.xml`).

## [0.68.4] - 2026-12-30

A plugin chooses where the page form shows its fields.

Nothing to do on update.

### Added
- **`placement` of a plugin's page fields** (`Registrar::pageFields()`, last argument):
  `'meta'` = a card in the right column, `'content'` = the first content tab, above the
  content blocks, `'seo'` = the *SEO & sharing* tab as before (default). Until now every
  section was on that tab, where nobody looks for, say, an author's account. See
  `docs/plugins.md`, "Page fields".

## [0.68.3] - 2026-12-30

An empty `MAIL_HOST=` means PHP `mail()`, not a broken SMTP setup.

Nothing to do on update.

### Fixed
- **An empty `MAIL_HOST=` in `.env` counts as "no SMTP".** The site tried to reach an
  SMTP server without a name, so no e-mail left (`Could not connect to SMTP host`);
  now it sends with PHP `mail()`, as with `MAIL_HOST=localhost`. When `MAIL_USERNAME`
  is set and the host is empty, the error says that `MAIL_HOST` is missing.

## [0.68.2] - 2026-12-30

Members can change their own e-mail address on the site.

**On update:** a site with its own `login.twig` has to add the form and the
confirmation to it: see README, "Members-only access". Nothing else to do.

### Added
- **Members change their e-mail address themselves** (`access.emailPath`). The new
  address gets a link and has to confirm the change; the old one is told about it.
  Until now only an administrator could do it. A site can word both mails itself in
  `emails/email-change.twig` and `emails/email-changed.twig`.

## [0.68.1] - 2026-12-30

The automatic repair of damaged statistics also works while visitors keep coming.

Nothing to do on update.

### Added
- **`console sqlite:repair <copy.sqlite>`** repairs a downloaded copy of a damaged
  database and prints the rows per table. It refuses the site's own files.
- `docs/analytics.md`, "Repair by hand": how to pause the writes over FTP, so that
  nothing is lost between download and upload.

### Changed
- **A failed repair of statistics or logs is no longer silent.** After the third failed
  attempt `app.log` gets an ERROR and *Settings → Databases* and the Traffic page say
  so. Nothing is written to the damaged file for up to 24 hours then, so that the damage
  can't spread; after that the repair starts over.

### Fixed
- **A repair no longer gives up because others keep writing.** Where other processes
  see the repair late, or on network storage, writing is now paused for at least a minute and
  the first write after it does the repair. Nothing waits meanwhile, and the
  views of that time are not counted. On a local disk the repair is as quick as before.
- **A repair that was put off comes back by itself**, after 5 and then 30 minutes.
  Before, it took another error or the daily check, and counting went on into the
  damaged file.
- A file that is written to without a break is no longer copied or replaced: a write
  in the same second could have gone unnoticed.

## [0.68.0] - 2026-12-30

Suspend an account instead of deleting it, change its details, and sign in as
another user.

**On update:** a site with its own `login.twig` can offer members to delete
their account: see README, "Members-only access". Nothing else to do.

### Added
- **Accounts can be suspended.** A suspended user keeps the account and everything
  they wrote, but cannot sign in to the administration or the site and is signed out
  everywhere at once. *Restore access* undoes it. The Users list marks and filters
  suspended accounts; on the server there is `console user:suspend` and
  `user:restore`.
- **Name, e-mail and role of an account can be changed.** Until now a new role meant
  deleting the account and making it again. Nobody can change their own role, and the
  last admin stays an admin.
- **An admin can sign in as another user** to check what they see or to look into a
  problem: as an editor in the administration, as a member on the site (for up to an
  hour). A bar says whose account it is and leads back. The user's password and
  profile stay closed, and the log records who signed in as whom.
- **Members can delete their own account** on the site (`access.deletePath`).
- Event `user.deleted` for tasks and plugins that keep data about people.

### Changed
- **The Users list only shows the accounts;** sending a link, turning off two-factor
  sign-in and deleting moved to the account's own screen, each with a line on what it
  does.
- A changed role, a suspension or a deletion takes effect with the user's next click,
  not up to five minutes later.

### Fixed
- Deleting an account also removes its sign-in links, visitor passes, sign-in
  history and rate limits, which used to stay in the database.
- After a changed e-mail address, a member who stayed signed in on the site no longer
  shows the old one.

## [0.67.1] - 2026-12-30

How to keep the two-factor key out of Git on older sites.

**On update:** a site made before get-station0 v0.43.0 should add
`/writable/2fa.key` to its `.gitignore`. Nothing to do on newer ones.

### Documentation
- Sites made before get-station0 v0.43.0 should add `/writable/2fa.key` to their
  `.gitignore`; how to check it, and what to do when the key was already committed,
  is in `docs/admin-access.md`, "Two-factor sign-in".

## [0.67.0] - 2026-12-30

Plugins can prefill a new page for the person who is signed in.

Nothing to do on update.

### Added
- **Plugins can fill in a page field for the signed-in user.** With
  `Registrar::fieldDefault('page@article', 'author', fn (array $user) => …)` a new
  page opens with, say, the editor's own author page selected. Only the form of a new
  page is filled; the editor can change or clear the value, and existing pages are
  never touched. See `docs/plugins.md`, "Field defaults".

## [0.66.1] - 2026-12-30

Clearer colours in the 404 log's chart.

Nothing to do on update.

### Changed
- The 404 log's daily chart draws people's misses that were resolved or ignored since in
  a light grey-green instead of grey, so they stand apart from bots and read as the
  settled half of the green *still open* ones.

## [0.66.0] - 2026-12-27

Comparisons that read like the form: what changed in a block, field by field.

Nothing to do on update.

### Changed
- **Comparisons read like the form.** Where the admin shows what changed (a proposed
  change to review, the history, an edit conflict), a changed block lists only its
  changed fields under their labels, instead of the whole block as YAML.
  A select shows its option's label, a checkbox *yes* / *no*, a Layout block its
  columns in words. Page and collection fields read the same way.
- **Added, removed and moved blocks and list rows are named as such.** Before, one
  block inserted at the top showed every block below it as changed.
  See `docs/content-history.md`, "Reading a comparison".

### Fixed
- A different order of keys in a block or list row no longer shows as a change.
- A comparison now shows a change of indentation inside a code block; before, it was
  left out.

## [0.65.0] - 2026-12-27

A dashboard you can arrange: cards for what editors add most, such as *New article*,
boxes to order and hide, per role or per person. And a 404 log that tells people from
search engines and bots.

Nothing to do on update. Cards appear only when you label a section (`NewLabel:`
in a page, `new_label:` in a `_collection.yaml`) or add them with *Adjust*; two new
boxes appear by themselves and can be hidden there. If a template has a page field named
`newlabel`, rename it: the name is now reserved. `writable/redirects.sqlite` gets its new
columns by itself. Of the misses recorded before the update, those that named the missing
address as their own referrer count as bots; the rest can't be sorted and count
as people.

### Added
- **Quick actions on the dashboard.** A page with `NewLabel: New article` or a
  collection with `new_label: New banner` gets a card that opens the form for a
  new page or item right there. The label can differ per admin language.
- **`site/content/_dashboard.yaml`** sets which cards show and in what order,
  and adds own links. Paths in it follow pages renamed or moved in the admin.
  Everyone sees only the cards for what they may do. See `docs/dashboard.md`.
- **404 log: People · Search engines · Bots · All.** The log opens on the misses
  of people and says how many paths it leaves out. Bots are recognized by the
  rule analytics and the search log use, plus requests that name the missing
  address as their own referrer; search engines have a filter of their own,
  because the old addresses they try are often worth a redirect. The filter is
  kept in the URL, the CSV export (new columns `people`, `engines`, `bots` at the
  end) and through the rule form. No IP address or user agent is stored.
- The daily chart shows bots and search engines as separate parts.
- `redirects:404 --kind=people|engines|bots|all`.
- **Boxes on the dashboard: *Continue where you left off* and *Coming up*.** The first
  lists the last 10 pages and items you saved, the second what goes live or expires in
  the next 14 days. They show by themselves once they have something to list.
- **`boxes:` in `_dashboard.yaml`** orders, resizes and hides the dashboard's boxes,
  core ones and plugin widgets alike.
- ***Adjust* on the dashboard.** Admins arrange cards and boxes by dragging or with
  buttons, for everyone or for one role, and choose which roles may keep a version
  of their own (none at first). See `docs/dashboard.md`.
- **Box *Most read*** (analytics): the pages with the most visitors in one section or on
  the whole site. Add it with *Adjust*, as many times as you have sections.
- Statistics keep the first 50 pages of every folder per day besides the top 500, so
  small sections stay right on big sites. It applies to days summarized after the update.
- Plugins: `dashboardWidget(…, lazy: true)` loads a widget after the page.
- Plugins: `dashboardWidget(…, settings: […])` gives every placed box its own settings and
  lets a widget be placed more than once; `optional: true` only offers it in *Add box*.

### Changed
- *Traffic* and *Not found (404)* on the dashboard load after the page, so a slow
  statistics database does not hold it up. A box that fails offers *Try again*.
- *Waiting for review* and *My drafts* look like the other boxes.
- `dashboard` is a reserved plugin name.
- The **Not found (404)** dashboard widget and `redirects:404` count the misses
  of people. The widget names the others in a line below.
- A full 404 log drops paths only bots asked for first, and bots can take at
  most half of a day's rows in the history.
- Repairing a damaged `redirects.sqlite` or `search-log.sqlite` also works when
  the file is from an older version with fewer columns.

### Fixed
- **404 log: "Linked from your site" no longer lists scanners' guesses.** Many
  scanners send the address they try as its own `Referer`, which looked like a
  broken link on the site. Such a referrer is not stored any more, however it is
  spelled (`www.`, `http`, trailing slash, letter case, percent-encoding). The
  ones already stored are removed when the dashboard, the log or
  `redirects:404` shows the log's numbers, and their misses count as bots. A link from another
  page, the home page included, counts as before.

## [0.64.1] - 2026-12-25

The Parent list of a new page is short again on sites with a blog. Nothing to
do on update.

### Fixed
- **Parent page: a stream is one entry.** The list on the new page form offered
  every record of a stream (each blog post) as a parent. It now offers the
  stream page only; a page below it is listed when it is a stream by its own
  `AllowedChildTemplates`. A record the form was opened for (*Add child page*)
  stays selected. What a save accepts did not change.
- `?parent=/blog/post/` with a trailing slash selected the top level in that
  list, not the page the form named.

## [0.64.0] - 2026-12-25

A damaged statistics database is repaired, or kept and reported. Before, the
redirect log and the search log were replaced by an empty file, and analytics
went on failing. Nothing to do on update; on network storage, read "Shared
hosting / network storage" in the README again.

### Added
- **Statistics databases repair themselves.** When `analytics.sqlite`,
  `redirects.sqlite` or `search-log.sqlite` has damaged indexes, they are
  rebuilt after the response and no row is lost. The file as it was stays next
  to it as `….before-repair-<date>`; `app.log` gets one line.
- **When only indexes are damaged but a rebuild in place does not help, every row
  moves to a new file** and the damaged one is kept as `….damaged-<date>`. It
  happens only when all tables are proven sound, so analytics keeps counting
  without a repair by hand.
- **A daily check finds damage before an error does** (files up to 128 MB, after
  the response; `analytics:rollup` checks without a limit).
- **Settings → Databases** (admins): an integrity check of every SQLite file on
  request, the last automatic check, repairs and kept copies. It only reads.
- `console sqlite:check` runs the same check, accounts included, and exits with
  1 on damage.

### Changed
- **Damage beyond the indexes never loses the file.** `analytics.sqlite` is kept
  (never replaced by a partial file), nothing more is written to it while its pages are damaged, and the Traffic
  page says so. For the redirect log and the search log the readable rows move
  to a new file, and the damaged one is kept as `….damaged-<date>`.
- The Traffic page answers with a notice when it meets a damaged file, instead
  of an error 500.
- SQLite errors of these stores and of the content indexes are logged with their
  extended code (`5898 disk I/O error` instead of `10`), which tells a failed
  read from a failed lock.

### Documentation
- `"sqlite" => ["journal" => "delete"]` is no longer described as the whole
  solution on network storage: it does not replace working file locks. New: what
  is repaired and what isn't, and that `writable/db.sqlite` (accounts), which is
  never repaired automatically, needs regular backups.

## [0.63.1] - 2026-12-25

Pasting formatted text works in Firefox. Nothing to do on update.

### Fixed
- **Formatted text pasted in Firefox no longer disappears.** In the WYSIWYG mode
  of a text block or rich-text field, a paste from a web page, Word or Google
  Docs inserted nothing and said nothing; the same went for text moved between
  the admin's own texts when the target allows less formatting, on a page not
  saved yet, or with a picture from another page. After a cut the text was gone
  from the form. Firefox now gives the same result as Chrome: headings, lists,
  links, tables, line breaks and the page's own pictures, taken back by one undo.
- **A paste is never lost silently, in any browser.** When the editor does not
  take the formatted content, the plain text goes in and a notice says that the
  formatting was left out; when even that fails, the notice says that the content
  is still on the clipboard. The same when the cleaned content comes back empty,
  or when the clipboard has no plain-text version and the server does not answer.

## [0.63.0] - 2026-12-24

Editing is safer: typed text no longer disappears from the page and collection
item forms without a question, and the text editor shows the pictures stored
next to a page and keeps them on cut and paste. Nothing to do on update.

### Added
- **Leaving a form with unsaved changes asks first**: closing the tab,
  reloading, Back, a menu link, another language tab, *History*. The browser
  asks in its own words. Saving, publishing and a confirmed delete don't ask;
  neither does a form where nothing changed.
- **A save after the sign-in expired keeps the text.** Before the form is sent
  the admin asks the server who is signed in. When the editor was signed out, a
  dialog offers to sign in in a new tab, and the same form then saves. Before,
  the save ended on a blank page saying "Failed CSRF check!" and the text was
  gone. When the browser remembers the account, the save simply goes through.
- When the site does not answer, the dialog says so and keeps the text; *Save
  in a new tab* sends the form anyway without closing it.
- `GET {adminPath}/login/status`, the check behind it: see
  `docs/admin-access.md` "Signed out while editing".

### Changed
- **Save is on exactly when there is something to save**, in both forms.
  Removing or adding a row, and moving a row or a block, now turn it on.
  Taking the change back turns it off again. In the collection item form Save
  used to be always on; an item without a change now has it off.

### Fixed
- **Pictures stored next to a page show in the text editor.** A picture in a
  text block or rich-text field (`![Lake](lake.jpg)`) was drawn as a broken
  image in the admin, although the site showed it. The editor now takes it from
  its `/media/…` address: pages, translations, Layout columns, list rows and
  collection items. The saved text still holds only the file name.
- **Editing a text no longer rewrites its picture references.** A change
  anywhere in the text used to turn `![](jezírko.jpg)` into
  `![](jez%C3%ADrko.jpg)`, `<my pic.jpg>` into `my%20pic.jpg`, and to drop a
  picture's title (`"…"`). They are now saved as they were typed.
- **Cut and paste keeps the page's own pictures.** A picture stored with the
  page can be moved within a text and between the texts of that page (text
  blocks, rich-text fields, list rows, a collection item's body; WYSIWYG and
  Markdown mode), with its file name, description and title as they were. Before,
  it was left out where text images are off, which is the default. Pictures from
  Word, the web or another page are still left out there, with the notice.
  Formats that never show pictures (`inline`, `basic`) still drop them. See
  `docs/editor-paste.md` "The page's own pictures".
- **A copy from another page no longer brings a file name that isn't there.**
  Where a text takes images, such a picture now points to the other page's file.
- Formatted text copied in the WYSIWYG mode keeps its formatting and pictures
  when pasted into Markdown mode or a collection item's body, also where images
  are on. It used to arrive as plain text.
- Line breaks and spacing stay as they were when text is moved between texts
  without images on the same site.
- **The sign-in dialog could stop answering** when a save was tried again right
  after *Back to the form*: it stayed open and its buttons did nothing. A click on
  its *Save* made while it was still checking the sign-in was lost, too.
- **A form opened by one account is not saved under another.** After signing
  out and in as somebody else in the same browser, an older form was saved
  under the new name without a word. It is now refused (`409`), and the dialog
  names both accounts.

## [0.62.0] - 2026-12-23

The admin asks editors less and finds more: a page form without needless
choices, search and filters in collection item lists, dates and numbers in the
admin's language. Nothing to do on update. Optional: `label:` in a template's
manifest gives it a name editors understand.

### Added
- **`label:` in a template's manifest** (`<template>.blocks.yaml`): the name
  editors see for the template in the admin, instead of the file name.
- **Search, filters and paging in the collection item list.** Editors find an
  item by title or slug (case and diacritics don't matter), filter by state and
  by the collection's `select` fields (single and multiple), and page through
  25 / 50 / 100 items. It works like the stream records view: rendered on the
  server, everything in the URL, together with the column sort. Collections of
  up to 10 items look as before; see README "Collection item list".
- Saving, deleting or cancelling an item opened from a filtered list leads back
  to the same page of that list.
- **Shared formats for admin screens**: Twig filters `|admin_date`,
  `|admin_datetime`, `|admin_number` and `|admin_size`, and the service
  `Support\LocalFormat`, print dates, numbers and file sizes in the admin's
  language. Plugins can use them too, see `docs/plugins.md`. `Charts::bars()`
  takes the service as `format:`.

### Changed
- **The page form asks for parent and template only where there is a choice.**
  A new record in a stream shows "In News" as text, and the template only when
  the stream allows several. *Add child* fills in the parent, with *Change*. On
  an existing page both are text: the parent links to its form, the template
  has *Change* when another one is allowed.
- The form of a new page says what is being made: "New Article in News".
- Picking a parent that does not offer the current template now selects `page`
  when it is offered, not the first template by name.
- The item list shows 25 items per page instead of all of them.
- **Dates and numbers follow the admin's language.** An English admin shows
  `Dec 23, 2026 19:42` and `1,234.5` instead of the Czech forms, everywhere
  from lists and history to Traffic and the 404 log. The Czech admin keeps
  `23. 12. 2026 19:42`. Dates, numbers and sizes no longer break across two
  lines.

### Fixed
- **Saving a page could change its template without a word.** When the parent
  did not allow the stored template (a hand edit, a changed
  `AllowedChildTemplates`), or its `.twig` file was gone, the form selected
  another one and the next save wrote it. The form now keeps the stored
  template and shows a warning. Where the parent does not allow it, the save is
  refused until an editor picks an allowed template or the parent allows it.
- Czech admin: the redirects list showed dates as `2026-12-23`; file sizes,
  upload limits and chart values had a decimal point (`2.5 MB`, now
  `2,5 MB`).

## [0.61.0] - 2026-12-23

Editors can go back: previous versions of pages and collection items. It is on
after the update; versions are kept from the first save on. Turn it off with
`'history' => false` in `site/config.php`. Back up `writable/history/`
together with `site/content/`.

### Added
- **Content history.** Every save that changes the text keeps the version it
  replaced, 20 per page / item and language (`'history' => ['keep' => 50]`).
  **History** on the edit form lists them with author and time, compares each
  with the current text and restores it. A restore is an ordinary save, so it
  can be undone too, and it never changes status, dates, address, template or
  order. A save that changes nothing makes no version and pushes none
  out. Renames and moves take the history along, deleting a page deletes it. See
  `docs/content-history.md`.
- A deleted translation can be restored from its history, as a draft.
- `page.saved` / `collection.item.saved` carry `restored: true` after a restore.

### Changed
- **The edit-conflict notice shows what changed**: the other person's
  changes, or how your form differs from the saved text.
- The comparison of a proposed change leaves out empty values of blocks.

## [0.60.19] - 2026-12-23

Sites with the `redirects` plugin get a new file, `writable/redirects.sqlite`.
Nothing to do for the data: the 404 log and the hit counts move there on the
first use. When the site's repository tracks `writable/`, add
`/writable/redirects.sqlite*` to `.gitignore`. Site code that reads the
`station0_404*` / `station0_redirect_hits` tables in `db.sqlite` directly has to
open the new file.

### Fixed
- **The 404 log no longer writes into the database with the accounts.** Every
  logged 404 and every counted redirect wrote to `writable/db.sqlite` before
  the response was sent. A burst of bots could hold up sign-ins, and a locked
  database could hold up the 404 or the redirect itself (up to 60 s per
  write). The log and the hit counters now have their own file and are written
  after the response, in one transaction, waiting at most 250 ms; a count that
  can't be written is dropped with a warning in `app.log`. A damaged file is
  replaced by an empty one — it holds statistics only, never the rules.
- The old tables are dropped from `db.sqlite` once their rows are moved. A
  site put back to an older version gets empty ones again.

### Docs
- `docs/plugins.md`: when a plugin's data belongs in the main database and
  when in a file of its own. README: which SQLite files can be deleted.

## [0.60.18] - 2026-12-22

Nothing to change on a site. An index file that has already grown gets small
with the next rebuild; to do it now, run `php vendor/bin/console
search:rebuild` and `relations:rebuild` (or delete
`writable/cache/search.sqlite`).

### Fixed
- **The search index no longer grows with every full rebuild.** After an
  update or a schema change the old content was deleted row by row inside the
  file, which left it larger and scattered. On network storage (NFS) a site
  measured searches for common words about 1.6× slower until the file was
  deleted by hand. A full rebuild now replaces the tables and compacts the
  file afterwards; when another request is using it, it stays larger and
  works as before. The same goes for the relation index.
- **The search log counts visitors only.** Bots, measuring and monitoring
  tools (`curl`, Lighthouse, headless browsers …), requests without
  `Accept-Language` and prefetches are left out, by the same rule as in the
  `analytics` plugin, and so are signed-in admin users. Searches counted
  before stay in the log.

### Docs
- README: line breaks in `markdown` fields and text blocks, table cells
  included.

## [0.60.17] - 2026-12-22

Blocks whose type the site no longer has: an overview, removed only on request.

### Added
- **Settings → Block types → Unknown blocks in content** (admins): every
  stored block whose type has neither a schema nor a template on the site any
  more, by type, with the pages and collection items that hold it and its
  data. *Remove from selected* deletes the blocks of that type from the ticked
  entries, after a confirmation, in every language at once. An entry that
  changed in the meantime is left alone. Front matter, `Updated:` included,
  stays as it is, and no content event is fired.

### Changed
- The page form calls such a block **Unknown block: …**, in a Layout column
  too, says that it is not shown on the site, and links admins to the overview.

### Fixed
- **Saving a translation could drop a block of an unknown type** when the
  block structure follows the default language: a block the default does not
  have was removed without a word. It is kept at the end now.
- **Search** found pages by the text of blocks that are not on them, because
  their type no longer exists. The search index is rebuilt once, on first use
  after the update.

## [0.60.16] - 2026-12-22

Nothing to change on a site. The content index is rebuilt once, with the first
request after the update.

### Fixed
- **A typo in a file with `roles:` no longer lifts the restriction.** With
  broken YAML in a collection's `_collection.yaml` or in `_groups.yaml` its
  `roles` were not known and every admin user could open what they limit.
  Such a collection, and the pages and collections of menu groups, are now
  for admins only until the file is repaired; `app.log` names the file. If an
  editor suddenly misses a collection or a menu tab, look there.

## [0.60.15] - 2026-12-22

Nothing to change on a site. The search index is rebuilt once, with the first
search after the update.

### Fixed
- **A typo in a block's `schema.yaml` no longer takes the page down.** Every
  page with such a block, and its form in the admin, answered with a server
  error. Now only the block is missing from the page (an HTML comment, like a
  block whose template fails), the form shows it as a block that can't be
  edited and keeps its data, and `app.log` names the file.
- **Search leaves out values whose schema it cannot read.** With broken YAML
  in a block's `schema.yaml` or a template's `.blocks.yaml` the `search:
  false` of its fields was not known, and their text could be found on the
  site. None of those values are indexed until the file is repaired.

### Changed
- **Search says when it cannot read a schema.** `app.log` has one warning per
  schema (`Search: schema of block '…' not readable: …`), as the relation
  index already did.
- Internal: the search index and the relation index share one base class
  (`Service\DocumentIndex`) for opening and repairing their files and for
  following the content, so a fix there is made once.

## [0.60.14] - 2026-12-22

Small fixes in the admin's answers; nothing to change on a site.

### Fixed
- **Uploads and pasted images: an answer that could not be written.** When the
  message contained text that is not valid UTF-8 (an image address with
  broken characters in a pasted article, for example), the admin answered with
  a server error, and with it the result for every other image of the paste
  was lost. The broken characters are shown as `�` now, the rest is unaffected.
  The same goes for the other background answers of the admin (page tree,
  quick search, image details, task output).
- **Too many attempts on the profile** (password change, turning two-factor
  sign-in on or off, new recovery codes): the 429 answer now says how long to
  wait (`Retry-After`), like the other limits in the admin. The page itself
  looks the same.
- **The limit of attempts on the profile also holds for requests sent at the
  same time.** Each attempt is counted before the password or code is checked,
  as on the sign-in. The right current password clears the count.

### Changed
- Internal: the admin controllers share one trait for JSON, 403, 429 and CSRF
  fields (`Controller\Admin\Responds`), and `Slug::label()` replaces three
  copies of the same function.

## [0.60.13] - 2026-12-22

Line breaks in table cells show on the page.

### Fixed
- **A line break in a table cell was shown as a literal `<br>`.** Markdown has
  no other way to break a line in a table, so that is how the editor saves
  Enter in a cell. The page now breaks the line there. All other HTML, and
  `<br>` outside tables, is still escaped. Pages already in the page cache
  keep their old output until `php vendor/bin/console cache:clear` or the
  next save.
- **Search** joined the words around such a break (`c<br>d` was found only as
  `cd`). The search index is rebuilt once, on first use after the update.

## [0.60.12] - 2026-12-22

Editing in WYSIWYG mode no longer turns line starts into `<br>` or lists.

### Fixed
- **A paragraph that starts with a hard break (a line with only `\`) was saved
  with a literal `<br>`** once its text was edited in WYSIWYG mode. The site
  escapes HTML, so readers saw the `<br>` and the `\` and `**` after it. The
  line is saved as `\` again.
- Extra empty lines (Enter pressed several times) and a second paragraph in a
  list item were written as `<br>` too. They are saved as one blank line.
  Outside tables, a line holding only a `<br>` that an older version wrote
  goes away the next time its text is edited in WYSIWYG mode; until then it
  stays in the file.
- **A line starting with `+ ` or `1) ` became a list item**, after a hard break
  or at the start of a paragraph, and a line of `===` made the text above it a
  heading. The same happened to `- `, `1. ` and `# ` when bold text or a link
  followed. Such a start is now escaped (`\+ `, `1\. `) and stays text.

## [0.60.11] - 2026-12-22

One rule decides whether a body is a list of blocks: what the page renders.
Saving a page no longer drops block data the form has no input for.

### Fixed
- **Saving a page emptied blocks the form could not edit.** A block whose type
  has no `schema.yaml` on the site, or is not in the template's
  `allowedBlocks` (after a template switch, for example), lost everything but
  its type. It is now a locked part with a note, saved back unchanged; it can
  still be removed.
- **Keys a block's schema does not declare** (`id: intro` written by hand) are
  kept when the page is saved, also in list rows, in Layout blocks, their
  columns and the blocks inside. What the editor changes or empties in the
  form still wins.
- **A page whose blocks were all removed showed `[]`.** It is saved with an
  empty body now, and a stored `[]` is an empty page. In a translation, where
  an empty body means "follow the default language", removing every block is
  stored as `[]`: that language's page is empty, the others are not affected.
- **A block list with an element that has no `type`** (written by hand) is
  now treated as blocks everywhere, as on the page. Before, a translation of
  such a page did not get the shared (`translate: false`) block fields, and
  its blocks were not kept in step with the default language.
  - An element without a `type` counts as the text block it renders as. It
    stays in the file: translations keep everything that has no counterpart at
    the end of the list instead of dropping it.
  - In the page form an element with only a `body` opens as a text block
    (before, saving the page emptied it); any other one is shown as a locked
    part and saved back unchanged.
  - A bare value in the list (`- some words`) no longer ends in an error page;
    it is skipped.
- **Relations and FAQ structured data** read a body the way it renders: a
  Markdown body that happens to be a YAML list no longer counts as blocks.
  Relations are also found in a list written in brackets (`[{type: …}]`).

### Changed
- The search and relation indexes are rebuilt once, on first use after the
  update. Pages already in the page cache keep their old output until
  `php vendor/bin/console cache:clear` or the next save.
- New `Station0\Support\BodyBlocks::parse()` (null = Markdown) and
  `BodyBlocks::typeOf()`; `BlockMerge::parse()` is gone.

## [0.60.10] - 2026-12-22

Helpers the bundled plugins had copies of are now in the core.

### Changed
- **Feed URLs use the SEO plugin's `canonicalBase`** when that plugin is on
  and the option is set, so a feed and the pages' canonical URLs name the
  same host. Links, images, the feed's own address and the autodiscovery
  `<link>` change on sites where `canonicalBase` differs from `baseUrl`.
  The entry ids (`<guid>`, Atom `<id>`) stay as they were, on `baseUrl`, so
  subscribers don't get every entry again; `<guid>` then says
  `isPermaLink="false"`. The feed's own `baseUrl` option still wins.
- Feed `siteName` as a language map: a language missing from it gets the
  default language's name (before, the first entry of the map).
- For plugin authors: `Station0\Plugin\Seo\Text` moved to
  `Station0\Support\Text`; the old name works and is deprecated. New
  `ThumbService::sourceOf()` (thumbnail URL ⇒ its `/media` URL) and
  `Languages::pick()` (a string or a language map), `Station0\Support\Csv`
  (CSV download with cells safe for spreadsheet apps) and
  `Plugins::systemPaths($container)` (admin, `/thumb`, sign-in, site actions,
  plugin files), which replaces `Redirects\Plugin::reservedPrefixes()`.
- The redirects and analytics screens use the core admin strings for generic
  words (Edit, Cancel, Filter …); 14 copies are gone. The texts are the same.

### Fixed
- Charts in the admin (Traffic, 404 trend) label days in the admin's
  language: `Mar 5` in the English admin, `5. 3.` in the Czech one (was
  Czech style in both). Core string `chart_day`.
- Redirects: a site task could add a rule from a site action or a file a
  plugin serves (`/robots.txt`, `/sitemap.xml`) through
  `Store::forConfig()`; `save()` and `import()` now refuse it, as the admin
  does. Such rules already in `_redirects.yaml` still load there.
- Docs: the feed's `baseUrl` never fell back to the address of the request,
  as a comment said. Set `BASE_URL`; without it feed links are relative.

## [0.60.9] - 2026-12-22

The editor's WYSIWYG mode keeps hard line breaks.

### Added
- **Hard line breaks work in the editor's WYSIWYG mode** (text blocks and
  `markdown` fields): in paragraphs, lists and quotes they show as line
  breaks, can be edited around and are saved as `\` at the line's end.
  Shift+Enter makes one. Texts with breaks open in WYSIWYG again; the note
  and the question that 0.60.8 showed instead are gone. Editing a text with
  the two-space form writes its breaks as `\`, which renders the same.

### Fixed
- A line break inside bold, italic or link text joined the words around it
  once the text was edited in WYSIWYG mode.
- Pasting into WYSIWYG mode ran neighbouring paragraphs together into one;
  they stay separate, and a line break in the pasted text stays a line break.
- *Insert block* at a hard line break left a visible `\` at the end of the
  text before the block.

## [0.60.8] - 2026-12-22

Saving a page in the admin no longer damages text nobody edited.

### Fixed
- **Hard line breaks (`\` or two spaces at a line's end) were lost** when a
  page was opened and saved in the admin, even with only the title changed:
  the editor's WYSIWYG mode dropped them and joined the words around them
  (`first.second`). Text that nobody edits is now saved exactly as stored
  (autolinks and list markers too). A text with hard breaks opens in Markdown
  mode with a note, and switching it to WYSIWYG asks first, because editing
  it there still loses the breaks. Text blocks and `markdown` fields.
  **Pages saved in the admin earlier may already have joined words**; the
  breaks can't be restored from the file, only from a backup or the import
  source.
- Empty image captions in galleries are no longer filled in from the file
  name when the page form opens. An upload still suggests one.

## [0.60.7] - 2026-12-22

Cleanup of dead code found by the review of the core and the bundled plugins,
and the first step of dropping old back-compat paths.

### Deprecated
Everything below works as before and is **removed in the next minor release**.
- `$page->published` / `$item->published` in PHP (site tasks, actions,
  plugins): read `isPublished()` or `$page->status`, write
  `$page->status = 'published'` / `'draft'`. Twig templates need no change:
  `page.published` goes on working through `isPublished()`.
- `site/content/collections/_groups.yaml`: move its groups to
  `site/content/_groups.yaml`. While the old file exists, the admin logs a
  warning to `app.log`, at most once a day.
- `{adminPath}/collection-groups/{group}`: link to
  `{adminPath}/groups/{group}`, where it already redirects.
- Analytics option `ipHeader` (deprecated since 0.37.0): remove it and set
  the core `proxy` config (`docs/routing.md`, "Behind a proxy"). While it is
  set, a counted page view logs a warning to `app.log`, at most once a day.
- Console `assets:relink`: run it once more before that release if old
  content still holds absolute `/media/<page>/…` links to its own files. It
  prints a notice to stderr.

### Changed
- `analytics:purge --all` also clears the marker of the last check for
  probable bots (table `marks`), which belonged to the deleted hits.
- README: `access.rememberDays` and `access.sessionHours` documented, and the
  list form of schema fields (`- {name: subtitle, type: text}`).

### Fixed
- A block whose `schema.yaml` lists its fields (`- name: …`) starts with its
  default values when a new page is seeded with it (`defaultBlocks`); before,
  only the dict form did.

### Removed
- `paths.uploads` (`public/uploads`, unused since files live next to their
  page): the folder is no longer created and the key in `site/config.php` is
  ignored, so it can be deleted. An existing folder and its files are left
  alone.
- Unused internals, no replacement needed: `BlockRegistry::snippet()` (the
  old `:::type` format), `UploadRules::limitFor()`,
  `VisibilityHorizon::passed()`, `TwoFactor::encrypts()`,
  `ClientIp::forwardHeaderOf()` / `ipHeader()`, `ContentSearch::log()`,
  `Session::name()`, `SettingsStore::dir()`, `TaskHooks::EVENTS`,
  `Typography::OPTIONS`, analytics `Store::file()` / `rolledDays()` /
  `rawDays()`, `Feeds::base()`, `Llms::option()`. Methods that site tasks,
  actions or plugins may use stay.
- Constructor arguments nothing read: `CollectionController` (`$media`,
  `$thumbs`), `SettingsController` (`$projectRoot`, `$station0Root`).
- Nine unused admin strings and the CSS class `.img-thumb-name`.

## [0.60.6] - 2026-12-22

### Fixed
- **A hook task run inside a request reads the default language.** With the
  `inline` / `fastcgi` runner or `'background' => false`, a
  `visibility.changed` task triggered by a visitor of `/en/…` read and saved
  the English translations; it now sees the same content as `task:run` and
  the background worker. The page goes on in the visitor's language.
- **A full disk no longer destroys content.** Saving a page, collection item,
  translation, pending revision or redirect rule on a full disk (or over a
  quota) replaced the file with an empty or truncated one and reported
  success. The write is now checked first: the old file stays, the save
  answers 500, and no temp file is left. The same goes for `_collection.yaml`,
  `assets:relink` and `assets:sanitize-svg`. Replaced files keep their
  permissions.
- **Image shrinking and thumbnails are safe on a full disk too.** GD reports
  success for an image cut short, so shrinking could replace an original
  with a damaged file.
- **A save that fails after a rename or a move takes it back:** the page or
  item keeps its address, no redirect is recorded, and a new entry that
  could not be written leaves its slug free.
- **An unwritable cache doesn't break public pages:** no truncated cache
  entries, and redirect rules apply even when their compiled copy cannot be
  written.
- **Generated keys** (`thumbs.key`, `2fa.key`, `indexnow.key`) appear complete
  or not at all, so a request during the very first one can't read an empty
  key. An empty key file gets a new key; an unreadable one is left alone.

## [0.60.5] - 2026-12-22

The bugs found by the review of the core and the bundled plugins (the
security part was 0.60.4).

### Fixed
- **Saving a collection item no longer deletes front-matter keys the schema
  does not declare** (a sync key written by an import task, a field dropped
  from `_collection.yaml`, any key in a free-form collection). The saved
  form is laid over the stored keys, like on pages. A stored `list` field,
  which the item form has no input for, is kept too.
- **Item fields are sanitized like page fields** (`PageFields::sanitizeValue()`):
  a `markdown` / `textarea` field keeps its leading indentation, single-line
  fields lose line breaks. **Note:** a `number` field that is not a number
  (`cheap`, `1,5` posted by a script) is now stored empty. Item fields whose
  schema name has capitals show their stored value in the form again.
- **Renaming to a taken slug** answers 422 with a notice and the input kept.
  Pages answered 500 and lost the input; collection items kept the old slug
  without a word. A folder that cannot be renamed is reported the same way.
- **A page created under a taken slug** gets `-2`, `-3`, … like a collection
  item (was a random suffix).
- **Saving an item someone renamed meanwhile** shows the form at its new slug
  with the input and a notice (409), like a moved page; it was a bare 404.
  A contributor's proposal posted to a moved page keeps its input too (was 403).
- **A proposal (pending revision) its author has not submitted cannot be
  published**, nor one that leaves required fields empty — also not with
  *Publish anyway*. The review card lists the gaps.
- **Deleting a collection item removes its whole folder**, sub-folders and dot
  files included; a new item never takes over a leftover folder's files.
- **Deleting a translation deletes its pending revision**, which stayed in the
  review queue and could bring the translation back.
- **Event `lang` means a translation, for pages too.** On multilingual sites
  `page.*` events of the default language carried its code (and
  `page.translation.deleted` the default code instead of the deleted one);
  now they carry none, as `collection.item.*` always did. **Note:** a task
  or plugin that tests `lang` for the default language's code must test for
  its absence.
- The Czech admin translates the seven collection strings it showed in English.
- **Site tasks see the same site in every runner.** `task:run` and the
  background worker built their own repositories without the site's languages
  and shared fields, so on a multilingual site `$task->pages()->in('en')`
  returned the default language, `translate: false` fields were not shared
  and a saved collection translation kept a copy of shared block fields. The
  console now uses the web app's services. In a console task on a multilingual
  site `$page->lang` is now the default language's code (it was empty).
- `collections:retitle` no longer writes shared block fields into
  translations.
- `user:*` console commands use the site's database settings
  (`sqlite.busyMs`) and connection; commands that don't need the database no
  longer open it.
- Relations of blocks inside a Layout block are kept when the schema lookup
  for its columns fails. A block schema that can't be read (a YAML error in
  `schema.yaml`) still yields no relations, but is now logged.
- **Analytics writes and IndexNow pings no longer hold the response outside
  PHP-FPM.** Both plugins had their own copy of the "after the response" step
  without the flush for mod_php / `php -S`; they now use the core's
  `Support\AfterResponse`, so the page is sent before the statistics write
  or the ping starts.
- **A failed upgrade of the analytics database is retried.** The new format
  version was stored before the upgrade ran, so one that failed (a busy or
  slow disk right after an update from 0.37 or older) left a database without
  the `bot` column and every later view was dropped. Schema, upgrade and
  version are now one transaction (format 7); a database left half upgraded
  is repaired.
- **`redirects:import` refuses redirect loops** like the admin form does: the
  row that closes one is reported and skipped.
- **A custom Traffic period is cut** to the days the statistics keep and to
  3 years, so a date far in the past can't make the report or its CSV run for
  minutes.
- **The sitemap lists translations that are live while the default page is
  not** (`Status:` is per language); `seo:indexnow --all` submits them too.
- **Feeds, `.md` pages and `llms-full.txt` follow a block schema edit**
  (`format`, `tools`, `typography`) without `cache:clear`, like the HTML
  pages; a feed also gets a new `ETag`.
- **Plugin migrations no longer log a false failure** when two first requests
  after an update meet: each runs under the write lock and is skipped when
  the other request has applied it.
- **Plugin settings are checked against their fields on save:** a select value
  outside its options (an empty one too), a number outside `min` / `max` or
  off its `step`, and a color that is not `#rrggbb` are a 422.
- **Two page fields can't share a front-matter key.** A plugin whose stored
  field key another enabled plugin already uses is logged and skipped; a
  template page field with such a key (`seo_description` with the `seo`
  plugin) is logged and dropped.

## [0.60.4] - 2026-12-21

Fixes from a review of the core and the bundled plugins.

### Security
- **Group and page roles hold for every spelling of a path.** The admin's
  access check read ` /shop/x`, `/shop//x` or `~` differently from the page
  lookup, so an editor outside a group (or below a `Roles:` subtree) could
  upload files into such a page, import pasted images into it or read its
  SEO preview. `NavGroups::pagePath()` now spells a path the way
  `ContentRepository::find()` does, for the check and the store.
- **Collection roles hold for every spelling of a collection name.**
  `/admin/collections/PRODUCTS` (or `products-`) opened `products` without
  its menu group's `roles`; the group lookup now sanitizes the name like
  the repository.
- **Admin security headers on encoded admin paths.** `/%61dmin/…` reached
  the admin without the CSP, `X-Frame-Options` and `nosniff` headers.
- **No redirect rule can lock you out of the admin.** A pattern or regex
  that starts at the root (`/{path*}` with `force`, for a domain move)
  redirected the admin, `/thumb` and the sign-in too. Reserved paths are now
  never redirected by any rule.
- **One regex rule can no longer break or change the other rules.** Each
  pattern / regex sits in its own group in the compiled regex (format 5,
  recompiled on its own); a regex that does not compile next to the others
  (`\Q` without `\E`, `(?x)#`, `(*…)` verbs) is refused. When a rule runs
  out of its backtracking budget, the rules are tried one by one and a
  warning is logged, so only that rule misses. `from` / `to` with a
  control character (`/\t/evil.com`) are refused.
- **The 404 history cannot grow without bound.** A day keeps at most
  `logLimit` paths in `station0_404_daily`; further misses that day are
  counted in one row `*` (shown as still open in the trend).
- **The minimum password length is checked on the server** for password
  reset links and accounts created on the Users screen (was only the
  form's `minlength`).
- **A password change ends the account's other public sign-ins** (member
  passes): at the sign-in page, in the admin profile and with
  `console user:reset-password`.
- **Rate limits count parallel requests.** `RateLimiter::hit()` reads and
  writes in one transaction; the member sign-in counts an attempt before
  the password check (`release()` gives it back on success).
- A page's content file is never served from `/media` on a
  case-insensitive file system (`/media/x/PAGE.TXT`).
- `llms.txt` takes the home page's description and intro, and section
  titles, only from pages visitors may open.
- The HTML answer of a page varies by `Accept` when the SEO plugin
  negotiates Markdown (`Vary: Accept`), so a shared cache cannot serve the
  Markdown version to browsers.
- Smaller hardening: `session.use_strict_mode`; the local-use NAT64 prefix
  `64:ff9b:1::/48` is refused by the paste image import; a sign-in link is
  spent by one request only; list sub-field labels are escaped in the page
  editor; plugin names `paste` and `media-meta` are reserved.

### Changed
- **The 404 log keeps another site's referrer as its origin only**
  (`https://example.com/`): its path may name a person or carry a token.
  Referrers from the site itself keep their path. Older rows age out.
- **Analytics deletes past days' salts when the Traffic report is built**,
  not only with the next counted hit, so a quiet day does not keep
  yesterday's salt.
- Dependencies: twig/twig ^3.32.1, slim/slim ^4.16.3, slim/psr7 ^1.9
  (advisories that did not reach Station0's code).

### Fixed
- **The test suite runs to the end again.** Shrinking an image set a 120 s
  time limit for the rest of the process; it now restores the limit it
  found.

## [0.60.3] - 2026-12-21

### Fixed
- **The 404 log's trend chart no longer stretches its labels either.** It
  drew the dates and the top value as `<text>` in an svg stretched to the
  width, like the Traffic chart before 0.60.2.

### Changed
- **One bar chart for the admin.** `Redirects\Charts::trend()` is now built
  on `Support\Charts::bars()`, which takes `parts` (a bar stacked from the
  bottom up, each part a rect `.ch-bar.{class}`): the 404 trend's answered /
  open days. The chart's look (axis, bars, hover, comparison line, labels)
  moved from the plugin templates into `admin.css` "Charts", so both charts
  share it; labels are 11 px in both. The 404 chart is
  `<div class="s0-chart r404-chart">` (was `svg.r404-trend`).

## [0.60.2] - 2026-12-20

### Fixed
- **Chart labels are no longer stretched.** The Traffic chart's svg is
  stretched to the card's width (`preserveAspectRatio="none"`), and its
  axis labels and top value were `<text>` inside it, so on a wide screen
  the letters came out wide. `Support\Charts::bars()` now wraps the svg in
  `<div class="s0-chart {class}">` and prints the labels as HTML laid over
  it (`.ch-labels`, `.ch-max`, `.ch-label`, styles in `admin.css`
  "Charts"); the bars, comparison line and tooltips stay in the svg. A
  plugin that styled `.{class} text` styles `.{class} .ch-labels` instead.

## [0.60.1] - 2026-12-20

### Fixed
- **A damaged search or relation index is really replaced.** The check
  before the replacement opened the file, and a file whose header and
  `docs` table were sound but whose FTS pages were damaged opened fine —
  so "Search index damaged, replaced" was logged on every search while
  the damaged file stayed, and search answered empty until the file was
  deleted by hand (seen on a site on NFS storage). `Sqlite::replace()` now
  compares the file's identity (inode) with the one the failing request
  opened: still the same file ⇒ replaced, another one ⇒ someone already
  did it. When the lock is taken it says so in the log instead of
  claiming a replacement.
- **A deploy no longer rebuilds both indexes from scratch.** Their
  fingerprint took the mtimes of `*.blocks.yaml` and block `schema.yaml`
  files; an upload of unchanged files (FTP deploys) changed them and
  forced a full rebuild — on network storage the moment the index got
  damaged. The fingerprint now hashes their contents. After the update
  both indexes are rebuilt once.

### Docs
- Documentation checked against 0.41–0.60: README gains *Typography*,
  deleting pages with sub-pages (`pages:orphans`), proposed changes
  (pending revisions), the redirect question on delete, *Show original* and
  missing console commands; `docs/*.md` add `pending` / contributors,
  Layout-block columns (search, relations, required fields, translations,
  uploads, SEO), the full plugin events table and corrected roles (chief
  editors in redirects, the search log, `require2fa`). Version marks fixed.

## [0.60.0] - 2026-12-20

### Added
- **Layout block — blocks side by side.** A core block type `columns`
  ("Layout" / "Rozvržení") holds two to four columns of ordinary blocks:
  layouts `1-1`, `1-2`, `2-1`, `1-1-1`, `1-1-1-1`, optional `stack:
  reverse` (two columns: column 2 first on phones). Offered only where a
  template's `allowedBlocks` lists `columns`; `columns: {allowedBlocks,
  layouts}` in the manifest narrows what a column takes and which layouts
  are offered. One level only. In the admin a block in a column is the
  same block as on the page, edited in place: drag between the page and
  the columns, ← / → to the neighbouring column, "+ Add to column", layout
  picker (fewer columns move the blocks to the last kept one, with Undo),
  a delete question (keep the blocks on the page or delete them, with
  Undo), text editors built on the first click. A nested block of a type
  the template does not allow in columns stays in the file as a locked
  placeholder and is not rendered.
- **No CSS in the core:** the default template
  `templates/blocks/columns.twig` prints `.columns.columns--<layout>` and
  `.columns__col`; a site's `blocks/columns/template.twig` replaces it
  (vars `layout`, `columns` with `html`, `fraction`, `span12`, `empty`).
  Nested blocks get a Twig `container` variable.
- **`block_sizes(map, default)`** Twig function: `sizes` for an image at
  top level or scaled to its column (config `"blocks" => ["contentWidth",
  "gap", "stackBelow", "edge"]`). A field with `columns: false` is hidden
  in a column and ignored there. Text block images are thumbnailed no
  wider than their column.
- Search, relations (*Used by*), required fields, translations (shared
  fields, block structure), the revision diff, the SEO plugin's Markdown /
  FAQ and uploads all include blocks inside columns.

### Changed
- Station0 before 0.60 renders a stored layout as `<!-- unknown block
  type: columns -->` (content kept, not shown) — upgrade before using it.
  The search and relation indexes are rebuilt once (new FORMAT).
- **Wider admin on large monitors.** The admin content area no longer stops
  at 1200 px: it grows with the window (`--content-max: clamp(1200px, 82vw,
  1840px)`), so on a 1920 px screen the page editor gets ~1140 px instead of
  ~820 px, and lists, stream records, collections, dashboard, settings,
  Traffic and Redirects use the room too. The edit form's right column
  widens from 300 to 340 px from a 1800 px window. Text keeps a readable
  line: text blocks and markdown fields wrap at `--measure` (52rem) inside
  a full-width editor, as do textareas and hints on the edit forms. Below
  ~1460 px nothing changes; sign-in, setup and narrow forms stay narrow.

### Fixed
- **File field placeholder.** An empty `file` field with `accept:` shows
  its first accepted type (`file.mp4` for a video) instead of
  `document.pdf` — in page fields, blocks, list rows and collections.
  Fields without `accept:` keep `document.pdf`.

## [0.59.0] - 2026-12-20

### Added
- **Insert a block into a text block.** The header of every text block in
  the page builder has *Insert block*: the text splits at the cursor and
  the block picked from the palette (`allowedBlocks` apply) goes between
  the two parts. A dashed line shows the cut — after the line of text with
  the cursor, after a whole list / quote / table / code block, or before it
  when the cursor is at its start; never inside Markdown syntax. No empty
  text block is left at either end; *Text* only splits; *Undo* in the
  notice joins the text again. Works in WYSIWYG and Markdown mode; not on a
  structure-locked translation. Code: `admin/assets/block-split.js`
  (`Station0BlockSplit`), `Station0Markdown.create()` option `insert`.

## [0.58.0] - 2026-12-19

### Added
- **RSS / Atom feeds — bundled plugin `feed`** (`'plugins' => ['feed' =>
  []]`, off unless listed). Every live stream gets `<stream>/feed.xml`
  and `/feed.xml` lists the newest entries of all of them; on a
  multilingual site each language has its own under its prefix and
  translated slugs (`/en/news/feed.xml`). Entries are what an anonymous
  visitor may see (live, listed, never members-only; scheduled pages
  appear on time), newest first by the stream date, with the page URL,
  date, author, a summary (perex / summary field, else the start of the
  text) or the full text with absolute links (`fullContent`), and the
  article image as enclosure. RSS 2.0 by default, Atom with `format:
  atom`; own feeds by `source`, `template`, `deep`, `path`, `limit`,
  `title`. `<link rel="alternate">` autodiscovery through
  `{{ head_tags() }}` (home page, stream and its pages), Twig
  `feeds(page)`, ETag / Last-Modified with 304, admin settings (entries
  per feed, full text), console `feed:list` / `feed:show`. Reference:
  `docs/feed.md`.

## [0.57.0] - 2026-12-19

### Added
- **Pending revisions — contributors propose changes to their own live
  content.** On a published (or archived) page or collection item they
  created, a contributor's save no longer gets a 403: it stores a
  *proposed change* next to the live file (`page.pending.txt`,
  `page.pending.en.txt`, `item.pending.txt`, …) and the live version stays
  on the site, unchanged. The author's form opens the proposal (*Save
  draft* / *Submit for review*, *Discard my proposal*); slug, template,
  sort, status and dates are not part of it.
- **Reviewing a change:** the edit form shows editors a card with a
  field-by-field, word-level diff against the live version and *Publish
  changes* (one save of the live file, structure and visibility kept),
  *Return to author* (with a note; the proposal is kept) and *Discard
  proposal*. Publishing is refused when the live file changed since the
  proposal began or the proposal changed since the editor opened it
  (*Publish anyway*). Proposals waiting for review are listed in *Waiting
  for review* (tag *change*) and counted in the sidebar; the author's in
  *My drafts*. E-mails *Change waiting for review* / *Change published* /
  *Change returned*; events `page.submitted|approved|returned` and
  `collection.item.…` carry `revision: true`.
- Each language has its own proposal. Uploads into a revised entry are
  allowed (the files stay unlinked until published).
- `<button data-confirm="…">` asks before that one submit (admin.js).

### Changed
- Proposal files are never content: the content index skips
  `*.pending.txt` when picking a page folder's content file, `/media`
  answers 404 for them (pages and items, all languages), and item uploads
  never take an `item.*.txt` name. Search, relations, the sitemap and
  `llms.txt` don't see them.

## [0.56.0] - 2026-12-19

### Changed
- **Deleting a page deletes its sub-pages too.** Until now only the page's
  own files went: its sub-pages stayed on disk, invisible in the admin and
  answering 404, and came back if a page was created at the same address
  again. The page folder now goes with everything in it (translations,
  files, every sub-page below; symlinks are removed, never followed). The
  delete confirm in the tree, stream records and edit form says how many
  sub-pages go with it. Site tasks calling `$task->pages()->delete()` get
  the same.
- `page.deleted` carries `subpages` (folder paths of the sub-pages deleted
  with it); the SEO plugin's IndexNow submits their URLs too.

### Added
- `console pages:orphans [--delete]` lists (removes) folders left behind by
  earlier deletes — page folders without a content file that still hold
  pages. Exit 1 while there are any.

## [0.55.0] - 2026-12-19

### Added
- **Typography opt-out** (`docs/typography.md` → "Turning it off for some
  text"): `typography: false` on a `markdown` field (block `schema.yaml`,
  template manifest `fields:`, list sub-fields) renders that field without
  the site's typography; `textBlock: { typography: false }` in a template
  manifest (or `"textBlock" => ["typography" => false]` in the config) does
  it for the template's `text` blocks; `{{ text|markdown(typography: false) }}`
  for one filter call. The rest of the page is still typeset; stored
  content is never changed.

### Fixed
- The page render cache now follows the block schemas (file names and
  times): editing a block `schema.yaml` (a markdown field's `format:`,
  `tools:` or `typography:`) shows on the next request without
  `console cache:clear`.

## [0.54.0] - 2026-12-19

### Added
- **Type-ahead picker for `select` + `multiple: true`**: the "+ Add…" field
  filters the options as you type (case and diacritics ignored, labels
  starting with the text first, option groups kept as headings), ↓ / ↑ /
  Page keys, Enter adds, Esc closes, Backspace in the empty field removes
  the last chip; matches and added / removed chips are announced to screen
  readers (ARIA combobox). Without JS the native drop-down stays. Blocks
  added later get it too; typing a filter doesn't mark the form changed.

### Changed
- **Computed titles / `option_label`**: a list value (a multiple select)
  fills its placeholder with the values joined with ", " instead of
  nothing (`{name} ({categories})` → `Kit (news, how-to)`); the title
  preview of the item form does the same.

## [0.53.0] - 2026-12-19

### Added
- **Redirects: deleting a page asks what its address does.** With the
  `redirects` plugin on, deleting a live page (Structure tree row menu,
  stream records, edit form) opens a dialog instead of the plain confirm:
  *Redirect to the parent* (one 301 rule `/page/{path*}` → parent),
  *Answer 410 Gone* (the same rule as 410) or *Keep as 404*, and says how
  many redirect rules lead into the page. Those rules follow the choice:
  retargeted to the parent (no chains) or made 410. Translated slugs get a
  `lang` rule from the page's public path in that language. Drafts and
  other non-live pages are never asked about; deleting a translation asks
  nothing. Options `askOnDelete` (default `true`) and `onDelete` (`parent`
  | `gone` | `keep`, default `parent` — the highlighted choice, or the one
  applied when not asking), both also in *Settings → Plugins → redirects*.
  `Store::recordDelete()` for tasks. See `docs/redirects.md` "Deleted pages".
- `page.deleted` carries `live`, `public_paths` (language ⇒ public path)
  and `on_delete` (the answer posted with the delete form) for listeners.

### Changed
- The Structure tree's and stream records' delete confirm uses the
  translated text (was "Delete /path?" in English).

## [0.52.0] - 2026-12-19

### Added
- **Role `contributor`** (below `editor`): writes new pages and collection
  items as drafts and **submits them for review**; it never publishes.
  Assignable on **Users** (chief editors too) and with `console user:create
  … contributor`. The default `admin.roles` lets contributors in; a site
  with its own `admin.roles` list must add `contributor`.
- **State `pending` (in review)**: `Status: pending` is not live anywhere
  (404, listings, navigation, queries, search, sitemap, `llms.txt`,
  IndexNow), ignores `PublishAt` / `ExpireAt` like a draft, and checks
  required fields when submitted. Badge *In review*, a stream-records and
  quick-search state.
- **Review buttons**: contributors get *Save draft* / *Submit for review*
  (no status or schedule inputs); editors and above get *Publish* and
  *Return to author* with an optional note (`ReviewNote:`, shown to the
  author) on an entry in review.
- **Contributor limits, enforced on the server** (`Service\ContentRights`)
  for every route: a contributor edits, deletes, uploads into and edits
  image defaults of only **their own** entries (`CreatedBy:`, written on
  create — content without it belongs to nobody) while every language
  version is a draft or in review; live and archived content opens
  read-only; reorder / move / *Move to position…* are refused (403); a
  posted status, schedule, `force_overwrite` or template switch can't make
  anything live. Other people's drafts and entries in review are hidden
  from contributors (tree, stream records, item lists, quick search, edit
  form 403, preview 404).
- **Review queue**: *Waiting for review* on the dashboard and a count on
  the sidebar's Dashboard link for editors and above (entries they may
  open, per language); *My drafts* for contributors.
- **E-mails** to reviewers on submit and to the author on publish / return
  (after the response, never break a save), and events `page.submitted`,
  `page.approved`, `page.returned` + `collection.item.submitted|approved|
  returned` for tasks and plugins (payload + `by`, `created_by`, `note`).

## [0.51.0] - 2026-12-19

### Added
- **Shrinking uploaded images** (off by default): `'media' => ['shrink' =>
  true]` or a map (`maxWidth` / `maxHeight` 2560, `quality` 85,
  `webpQuality` 80, `onlySmaller` true, `maxPixels` 50 MP) shrinks uploaded
  JPEG, PNG and WebP images larger than the box. The upload stores the
  original and answers as before; the shrink runs **after the response**
  (`fastcgi_finish_request`, else a flush), one image at a time under a
  lock, from a job queue in `writable/cache/media-shrink/` that the next
  admin page or the console finishes if a process stopped. Same file name,
  format and modification time (content references, `|thumb` URLs and
  cached pages stay valid); EXIF orientation applied, PNG / WebP
  transparency and a JPEG's ICC profile kept, never upscaled, GIF / SVG /
  animated images untouched, an image within the box left byte-identical,
  the result kept only when smaller. Anything that fails (too large to
  decode, broken file) keeps the original and logs a line — never an error
  for the editor.
- An `image` field may set `shrink: false` (keep originals), `shrink:
  {maxWidth: 4000}` (own box) or `shrink: true` (on for that field only).
  `file` fields are never shrunk.
- `php vendor/bin/console assets:shrink [--dry-run]` shrinks stored images
  of pages and collection items with the site settings (same code and lock
  as the upload jobs; finishes queued jobs first).

### Changed
- With shrinking on and no `media.maxImageSize`, the default image upload
  cap is 20 MB instead of 8 MB.

## [0.50.0] - 2026-12-18

### Added
- **Columns in the stream records panel**: `list: {columns: [...]}` in the
  manifest of a stream's child template (`article.blocks.yaml`) shows those
  page fields and built-ins (`title`, `slug`, `status`, `sort`,
  `publishAt`, `expireAt`, `updated`, and for pages `template`,
  `publishedAt`, `author`) in each
  record row instead of template + updated date — the same key, cells and
  labels as the collection item list (0.47). Several child templates: the
  first with a `list:` sets the columns.
- In date and title streams every column header sorts the whole stream
  before paging (`?sort=category`, `-category` = descending); filters,
  pager and the filter form keep the sort, the direction pills and
  "Stream order" leave it. Custom streams show the columns without sorting
  (dragging stays). Without `list:` the panel is unchanged.

## [0.49.0] - 2026-12-18

### Added
- Image defaults per file (`_media.yaml`): a file's alt text, title,
  caption and copyright, stored once in the folder that holds it (page or
  collection item), per language (copyright shared). Edited in the image
  field's **Enlarge** view (panel next to the image, in the form's
  language; `GET|POST {adminPath}/media-meta`, access as for the owner).
  Uploading a file, typing its name, saving the defaults or **Fill empty
  fields** fill the usage's EMPTY fields from them — gallery rows by
  sub-field name (`alt`, `title`, `caption`, `copyright`), a single image
  field `hero` by `hero_alt` … next to it; the defaults come before the
  caption made from the file name. Templates may fall back to them:
  `image_meta(src, own)` / `src|image_meta(own)` (own non-empty values
  win). The file travels with its folder, is never served and not listed
  among the page's files; a broken one is ignored and never overwritten.

## [0.48.0] - 2026-12-18

### Added
- **Choose single toolbar buttons** of a `type: markdown` field:
  `tools: [bold, italic, link]` next to `format:` keeps only those buttons
  (names: `heading`, `bold`, `italic`, `strike`, `code`, `quote`, `ul`,
  `ol`, `task`, `indent`, `outdent`, `table`, `link`, `codeblock`, `hr`,
  `image`). It narrows the format and never widens it; unknown names are
  ignored; `image` still needs `images: true`. Empty toolbar groups go
  with their separator.
- **The text block's format and buttons**: `textBlock: { format, tools }`
  in a template manifest, with a site default `"textBlock" => [...]` in the
  config (the manifest wins, key by key), next to the existing `images`.
- Rendering and clean paste follow the chosen buttons, not only the format:
  `~~x~~` renders as `x`, `` `x` `` as plain text, a dropped list kind or
  quote is unwrapped, a dropped table / code block / heading becomes
  paragraphs, rules and task boxes go (`MarkdownFormat::restrict()` takes
  the list). Stored Markdown is never rewritten. Twig:
  `|markdown(base, format, tools)`.

### Changed
- With `tools:` set, stored images in a field or text block render only
  when `image` is listed (without `tools:` nothing changes).
## [0.47.0] - 2026-12-18

### Added
- **Columns and sorting in the collection item list.** `list:` in
  `_collection.yaml` picks the columns of the admin list — the
  collection's own fields and the built-ins `title`, `slug`, `status`,
  `sort`, `publishAt`, `expireAt`, `updated` — and a default order
  (`sort: -publishAt`). Cells follow the field type (select labels, dates,
  ✓, colour swatches, thumbnails, short plain text); every header sorts
  (`?sort=…&dir=…`, empty values last, a view only — `Sort:` is never
  written). Without `list:` the list is unchanged. The column logic
  (`Service\ListColumns`, `@admin/_list_cell.twig`) works for pages too,
  for stream records later.

## [0.46.0] - 2026-12-18

### Added
- **New image field in the admin.** Every `image` field (page and block
  fields, plugin sections, collection items) is now one widget: an empty
  field is a drop zone (drop an image or click), a filled one shows an
  uncropped preview with the file's size and pixel dimensions and
  **Replace / Enlarge / Remove** buttons. **Enlarge** opens the image at
  full size; gallery rows get the same button, and ← / → step through the
  gallery. The stored value is unchanged (bare file name); a typed name
  that doesn't exist shows *File not found*.
- Upload responses for images carry `preview`, `size`, `sizeLabel`,
  `width`, `height`; Twig `image_info(url)` (admin) gives size and
  dimensions of a `/media` image.

## [0.45.1] - 2026-12-18

### Changed
- **One Markdown editor for text blocks and `type: markdown` fields.**
  The page builder's `text` block and markdown fields (page fields, block
  fields, collection items) are now made by the same code
  (`Station0Markdown.create()` in `admin/assets/markdown-field.js`), so
  they share the toolbar, paste, uploads and the dark theme. Field formats
  (`format: inline | basic | full`, `images: true`) and the text block's
  `textBlock: { images }` work as in 0.43.0–0.43.1.
  Markdown sub-fields of a list (0.44.2) get the same editor when their
  lazy preview is opened.
- **New toolbar look**: flush with the block / field frame, plain surface
  with a thin bottom line, 30 px buttons with line icons; active formatting
  is highlighted in the accent colour, and so is the selected Markdown /
  WYSIWYG mode. Light and dark admin schemes alike. A markdown field's mode
  switch matches the text block's.
- **Text style menu instead of the heading button**: Paragraph, Heading 2,
  Heading 3, Heading 4 — each shown in its style with its Markdown marker
  (`##`), the current one checked. No Heading 1: the page title is the
  page's H1. Keyboard: ↓ / ↑ on the button opens it, arrows move, Esc
  closes. Shown in `full` fields and text blocks.

## [0.45.0] - 2026-12-18

### Added
- **Paste as blocks.** An article (text with photos) pasted into an empty
  text block of the page builder can be split with **Split into blocks**
  in the paste notice: text blocks, and for each run of photos a block of
  the site's image type with the photos in its image fields, alt text and
  captions filled in. A block type offers itself with `paste: images` in
  its `schema.yaml` (mapped by field type) or a long form naming the
  fields (`paste: {images, src, alt, caption}`); only types the template
  allows count, nothing is offered without a `text` block or on a
  translation with a locked block structure. Without a target the images
  stay in the text block. Works also where text blocks take no images —
  the photos go to the image block. `PasteMarkdown::segments()`,
  `Support\PasteTarget`, `admin/assets/paste-blocks.js`; editor data
  `pasteTargets`.
- **Import remote images of a paste.** Images that still point to another
  website (Google Docs' links expire) get an **Import N images** button in
  the paste notice: `POST {adminPath}/paste/import` downloads them with a
  guarded client (`Service\RemoteImageFetcher`: http(s) only, the host
  resolved once and the connection pinned, private / loopback /
  link-local / reserved addresses refused also after each of at most 3
  redirects, 10 s, the image size cap, image types sniffed, SVG
  sanitized) and stores them next to the page or collection item; the
  editor's Markdown gets the file names. Never automatic; off with
  `'admin' => ['pasteImport' => false]`.

## [0.44.3] - 2026-12-18

### Added
- **Show original on translation tabs.** Pages and collection items edited
  in another language (`?lang=en`) get a *Show original* button: each
  translatable input then shows the default-language value under it, read
  only — title, meta title, page and plugin fields, collection fields and
  body, and the fields of every block. Blocks are paired with the default
  body by position and type (as shared block fields are), list rows such as
  gallery captions by index; `translate: false` fields show nothing.
  Markdown is shown rendered, selects with their labels. The choice is kept
  for the browser session (`sessionStorage`).

## [0.44.2] - 2026-12-18

### Changed
- **`type: markdown` sub-fields of a list get the rich-text editor** — in
  rows rendered with the page and in rows added with "+ Add item", with the
  sub-field's `format:` / `images:`. A row shows a light preview of its
  text until it is clicked or tabbed into; only then is its editor built,
  so lists of many rows stay quick. Dragged rows (and rows moved with the
  arrow keys) keep their editor and text; a removed row's editor is torn
  down. Without `width:` such a sub-field takes a row of its own. Until now
  these were plain textareas; stored content is unchanged.

## [0.44.1] - 2026-12-18

### Fixed
- **Deleting a page, an item or a translation no longer takes someone
  else's newer changes with it.** The *Delete* buttons of the page and
  collection-item edit forms send the version the form opened; when the
  file changed since (another editor, a task, a deploy), nothing is
  deleted and the form opens again with the current content and a notice.
  The delete buttons in the page tree and item lists are not checked (they
  have no opened version), nor are scripts.
- **Drag & drop in the page tree and stream records checks for changes
  made meanwhile.** Each row carries its page's version; when a page the
  drop would move or re-sort changed since the list was loaded — or was
  already moved away — nothing is changed and the list reloads with a
  notice.
- **Saving a page that was moved or renamed while you edited it** no
  longer ends in a blank *Not found*: the form comes back at the page's new
  address with your input and a "moved from … to …" notice, so *Save*
  stores it there (with the conflict notice too when the file itself
  changed). Admin moves and renames — also of a parent — are remembered
  for 30 days in `writable/page-moves.json`.

## [0.44.0] - 2026-12-18

### Added
- **"Trust this device" on the two-factor sign-in.** The code step has a
  box *Trust this device for 30 days*: that browser then asks the account
  for its password only — the code is skipped, the password never is.
  Unlike "remember me" it survives signing out. Days: `'admin' =>
  ['trustDays' => 30]` (0 = no box, existing cookies stop working). The
  trust ends with any password change (profile, reset, admin link,
  console), when 2FA is turned off, reset or set up again, and with new
  recovery codes. *Your profile* → *Two-factor sign-in* → *Trusted
  devices* lists the browsers (kind, since, last used, until) with
  *Forget* per row and *Forget all*. Cookie `station0_trusted` (random,
  stored as SHA-256 in `station0_trusted_devices`; HttpOnly,
  `SameSite=Strict`, admin path, `Secure` per `session.secure`); one
  account per browser. Logged without tokens.

## [0.43.2] - 2026-12-18

### Fixed
- **`console sqlite:check` judges only errors since the current journal
  mode took effect.** Right after switching a site from WAL to
  `journal: delete` it used to read the old WAL errors in `app.log` as new
  ones and suggest a longer `busyMs` and a question for the host. A store
  file that really changes its mode now notes the moment
  (`.sqlite-journal` next to it); the check counts errors from then on and
  lists older ones apart ("Před tím"). A new `Soubory` line shows each
  store file's mode; while one is still in WAL (the switch waits for a
  moment without other readers) nothing is judged. `--since=` sets the
  start by hand.
- **A WAL test without a second process is reported as not verified**
  (`NEOVĚŘEN`) instead of OK: two connections of one process pass on
  network storage too. The PHP CLI for the second process is now found
  like the task runner finds it (`tasks.php`, then next to PHP), so the
  test also works when started from PHP-FPM.

## [0.43.1] - 2026-12-18

### Changed
- **The `text` block's editor has no image button by default**, like
  `type: markdown` fields since 0.43.0: an image file dropped or pasted into
  it is ignored and clean paste leaves images out with a notice. Pictures
  belong in a gallery block or an `image` field (alt text, captions, sizes).
  Images already in text blocks keep rendering; only the editor changes.
  To turn them back on — button, upload, drop and paste, as before — set
  `textBlock: { images: true }` in a template's `.blocks.yaml`, or
  `"textBlock" => ["images" => true]` in `site/config.php` for the whole
  site (the template's setting wins).
- **Inline code in `format: inline` and `format: basic` fields.** The
  editor has a code button next to bold / italic / strikethrough, clean
  paste keeps `` `code` ``, and the rendered HTML keeps `<code>` (0.43.0
  printed it as plain text, so a perex with `` `article` `` lost its
  styling on the site). Code blocks still become paragraphs.

## [0.43.0] - 2026-12-18

### Added
- **`format:` on `type: markdown` fields** — what formatting the field
  allows: `full` (default), `basic` (bold, italic,
  strikethrough, quote, lists, link) or `inline` (bold, italic,
  strikethrough, link). In page fields, block schemas and
  `_collection.yaml`: `perex: { type: markdown, label: Perex, format: inline }`.
  - The editor shows only those toolbar buttons; an image file dropped or
    pasted into a field without images is ignored.
  - Clean paste keeps only what the field allows (a pasted heading becomes
    a paragraph); images are left out with a notice. A copy from a text
    block is cleaned too.
  - The rendered HTML follows the format whatever the stored Markdown
    holds (hand edits, the Markdown tab, content saved before): headings,
    list items, quotes, code blocks and table rows become paragraphs,
    inline code plain text; images, rules and task-list boxes are left
    out. No text is lost and the stored Markdown is never rewritten.
  - The `markdown` filter takes the format for collection item fields:
    `{{ item.extra.story|markdown(item, 'inline') }}`.

### Changed
- **`type: markdown` fields have no image button by default.** Pictures
  belong in an `image` field or a gallery block (alt text, captions, sizes).
  A field that should still take images into its text — upload, drop,
  paste, as in 0.33–0.42 — needs `images: true` (with `format: full`, the
  default): `story: { type: markdown, label: Story, images: true }`. Images
  already stored in such a field keep rendering without it; only the editor
  changes. Clean paste into a field without images leaves them out with a
  notice.

### Fixed
- **The link button of the Markdown editors shows its icon.** The admin's
  `button.link` style emptied ToastUI's toolbar button of the same class
  (in the text block's "more" menu it was a blank square).

## [0.42.1] - 2026-12-17

### Security
- **Turning two-factor sign-in on asks for the current password.** Until
  now the confirm step took only the code from the app, so someone with a
  stolen session could put their own app on the account, end the owner's
  other sessions and lock them out. A wrong password counts against the
  same limit as a wrong code (5 / 15 minutes).

### Fixed
- **The code step no longer depends blindly on Delight\Auth internals.**
  Its sign-in method is checked before the code is spent (missing ⇒ an
  error, still signed out). When the "remember me" cookie can't be made,
  the sign-in now finishes without it (logged) instead of showing an error
  to an account that was already signed in.

## [0.42.0] - 2026-12-17

### Added
- **New recovery codes for two-factor sign-in.** *Your profile* →
  *New recovery codes* (current password + a code or a recovery code; 5
  wrong tries per 15 minutes): six new codes, shown once, the old ones stop
  working. With two or fewer left the profile warns and opens the form.
- **E-mail to the account owner** when two-factor sign-in is turned on,
  turned off (by the owner, by a named administrator, from the console) or
  new recovery codes are made — "if this was not you…", never a code.
  Sent after the response; a mail failure is only logged.

### Changed
- **Two-factor secrets are stored encrypted** (libsodium secretbox, `s0e1:`
  prefix in `users_2fa.seed`). Key: `admin.twoFactorKey` in the config, else
  env `TWO_FACTOR_KEY`, else `writable/2fa.key` (generated, 0600). Secrets
  from 0.41 are encrypted on the first admin request; nobody sets 2FA up
  again. **Keep the key with the site** — without it the app codes stop
  working and only recovery codes sign in (then turn 2FA off and on, or
  reset it). PHP without libsodium keeps plain secrets as before.
- The code step, the setup and the recovery codes are handled by station0
  instead of Delight\Auth (which cannot read an encrypted secret); the
  sign-in still ends through Delight's own bookkeeping and "remember me"
  cookie. Setups are limited to 5 per hour, wrong setup codes to 5 per
  15 minutes; used codes leave the denylist after 15 minutes.
- **Changing the password on the profile signs the account out on its other
  devices** (other sessions and "remember me" cookies end; this one stays).

## [0.41.2] - 2026-12-17

### Added
- **`console sqlite:check [--days=7]`**: does SQLite's WAL journal work on
  the site's storage? A WAL file written and read by two PHP processes in
  `writable/cache/`, the file system it is on (Linux `/proc/mounts`;
  network / cluster file systems flagged), SQLite errors in `app.log` of the
  last days. Prints the `sqlite` setting to use (`journal: delete`, a longer
  `busyMs`, or a question for the host) and exits with 1 when something
  should change.

## [0.41.1] - 2026-12-17

### Fixed
- **Analytics: switching Traffic views no longer stalls the site.** The
  report without probable bots re-checked today's visits for bots on every
  page load (the "once a minute" limit only held within one request) and
  wrote every flagged visit as its own transaction — on shared hosting, on a
  day with a crawler, hundreds of slow writes fighting the page-view
  counter for the lock. The check now runs only when new views came in and
  the last run is a minute old (remembered in the database), writes only
  visits whose flag changes, in one transaction, and a busy database shows
  the last flags instead of waiting.

### Changed
- Analytics database format 6 (table `marks`).

## [0.41.0] - 2026-12-17

### Added
- **Two-factor sign-in for the admin (TOTP).** *Your profile* → *Two-factor
  sign-in*: scan the QR code (rendered on the server, no outside service)
  with an authenticator app, confirm with a code, save six one-time
  recovery codes. The sign-in then asks for a code after the password
  (`{adminPath}/login/2fa`): one time step either side, each code once,
  5 tries per 15 minutes; "remember me" only after the code. Turning it on
  ends the account's other sessions; turning it off asks for the password
  and a code. Built on Delight\Auth's own 2FA tables.
- `'admin' => ['require2fa' => ['admin']]` (`true` = every admin account, or
  role names incl. the roles above): accounts it applies to reach only their
  profile until 2FA is on, and cannot turn it off.
- *reset 2FA* on the users list (admins; chief editors for accounts below
  admin; never one's own) and `console user:2fa-reset <user|email|id>` for a
  lost phone. Logged in `app.log`.
- Users list: a *2FA* column.

### Changed
- Accounts with two-factor sign-in no longer sign in on the public site
  through `access.loginPath` (password: error `two_factor`; no sign-in link
  is mailed, an older one is refused) — they sign in through the admin, which
  counts on the site as well. Site `login.twig` templates may add a text for
  `two_factor`.
- A password reset (self-service or an admin's link) keeps 2FA on.
- New dependency `bacon/bacon-qr-code` ^3.1 (BSD-2-Clause, with
  `dasprid/enum`; needs `ext-iconv`).

## [0.40.0] - 2026-12-17

### Added
- **`sqlite` config: journal mode and lock wait for the SQLite stores.**
  `'sqlite' => ['journal' => 'wal' | 'delete' | 'truncate' | 'persist',
  'busyMs' => …]` in `site/config.php`, used by the relation index, the
  search index, the search log and the analytics plugin (`busyMs` also by
  the main database). Default stays WAL; on network / shared storage (a
  web root shared between nodes) set `delete`. README → "Shared hosting /
  network storage".

### Fixed
- **No 500 when the relation index is busy or failing.** `referrers()` and
  `pages({references: …})` answer empty for that request and log one
  warning when `relations.sqlite` is locked or the storage reports an I/O
  error (bursts of parallel requests on shared hosting); the search index
  likewise.
- **A passing error no longer wipes the relation / search index.** Only a
  damaged file (`file is not a database`, `malformed`) is replaced — under
  a lock, by renaming an empty file over it, so requests that still have
  it open keep working. Busy, locked, I/O and cannot-open errors leave the
  file alone (before, any open failure deleted it plus `-wal` / `-shm`
  while other requests used it, which fed further errors).
- **The real error is logged, not "cannot rollback".** A failed statement
  inside a transaction of the relation index, the search index or the
  analytics store is rolled back only when SQLite still has the
  transaction open, and the original exception is rethrown.

## [0.39.0] - 2026-12-16

### Added
- **Analytics: flood guard on the beacon `/_s0/a`.** Per network (the
  address cut to /24, IPv6 /48, kept only as a hash with the day's salt)
  at most 120 beacon requests a minute and, with `collect: beacon`, 5 000
  new page views a day; more are dropped silently (still `204`, logged
  once per network and window). The check runs after the response in
  `analytics.sqlite`; `collect: server` is untouched.

### Changed
- Analytics database format 5 (table `beacon_limit`).

## [0.38.1] - 2026-12-16

### Fixed
- **Analytics: no "behind a proxy" notice when the forwarding header only
  repeats the connecting address.** Hosts that already put the visitor in
  `REMOTE_ADDR` and still pass `X-Real-IP` on (Forpsi) got the notice,
  and with it the advice to set `'trusted' => '*'`, which would have let
  clients pick their own address. A header whose nearest address equals
  `REMOTE_ADDR` is no longer counted. Updating empties the 7-day check
  (analytics database format 4), so the notice goes away at once.
  `docs/routing.md` says how to tell the two cases apart.

## [0.38.0] - 2026-12-16

### Added
- **Analytics: probable bots left out in `server` / `beacon` mode.**
  Crawlers posing as browsers walk a site in one long visit at a machine's
  pace; a visit of 20+ page views with nearly even, short gaps (or 100+ a
  few seconds apart) is flagged as a probable bot. The Traffic report,
  dashboard widget, page panel and badges leave those views out; one line
  above the figures says how many and links to *Include them*
  (`?views=all`). Nothing is deleted. `collect: both` keeps using the
  views the page's script confirmed. Days summarised before this version
  count every view, and the report says so.

### Changed
- Analytics database format 3: column `hits.bot`, tables `daily_b`,
  `daily_dim_b`; on upgrade, days whose raw hits are still kept are
  flagged and split.

## [0.37.0] - 2026-12-16

### Added
- **Trusted proxies (core).** `'proxy' => ['trusted' => 'auto' | '*' |
  [CIDRs…], 'ipHeader' => 'X-Forwarded-For', 'protoHeader' =>
  'X-Forwarded-Proto']` in `site/config.php`: behind a proxy the visitor's
  address is taken from the header — read from the right, the first
  address that is not one of your proxies, so a browser can't choose it —
  and `https` from the proto header. Used by the sign-in and password-reset
  rate limits, member sign-in links, `ActionContext::ip()` (site actions),
  Delight Auth, visitor passes and analytics. Off unless configured
  (`REMOTE_ADDR` as before). `Station0\Support\ClientIp::fromRequest()` for
  your own code. See `docs/routing.md`, "Behind a proxy".
- **Analytics: "behind a proxy" notice.** When most page views of the last
  7 days come with `X-Forwarded-For` (or a similar header) from an address
  nobody said to trust, Tools → Traffic shows a notice with the config line
  to add, and the dashboard widget links to it — visitors are otherwise
  merged into one per browser.
- **Analytics: confirmed views.** With `collect: both` the Traffic report,
  dashboard widget, page panel and badges count only views the page's
  script confirmed; bots posing as browsers (real browser user agent, no
  script) are one line above the figures with their share and an *Include
  them* link (`?views=all`). Days summarised before this version count
  every view, and the report says so.

### Changed
- Analytics option `ipHeader` is deprecated in favour of the core `proxy`
  setting (still read when `proxy` does not resolve the address).
- Analytics database format 2: tables `daily_h`, `daily_dim_h`,
  `proxy_check`; on upgrade, days whose raw hits are still kept are split
  into confirmed views.

## [0.36.0] - 2026-12-16

### Added
- **Settings → E-mail: test e-mail.** The admin Settings page shows how the
  site sends mail — SMTP server (host, port, encryption, user name, never the
  password), PHP `mail()` when no SMTP is set, or `writable/logs/mail.log`
  with `MAIL_TRANSPORT=log` — and the sender, with a warning when it is not a
  valid address (`noreply@localhost` makes every mail fail). *Send test
  e-mail* sends one to the admin's address (or another one) in the request
  and shows the outcome: on failure the error and the SMTP conversation,
  password hidden. SMTP waits at most 15 s; 10 test e-mails per hour per
  account.
- `php vendor/bin/console mail:test <email>` — the same test from the command
  line (exit 1 on failure).
- `MailerService::describe()` and `MailerService::test()` (sends and reports
  instead of throwing).

## [0.35.0] - 2026-12-16

### Added
- **Analytics: views per visit and bounce rate in the chart.** The Traffic
  chart has a switch above it — *Visitors* (as before), *Views / visit*,
  *Bounce rate* — each with the previous period as the dashed line and a
  tooltip per hour / day / month. The choice is in the URL (`?metric=`) and
  stays when you change the period or a filter.

### Changed
- **Analytics: bounce rate change in percentage points.** The bounce rate
  KPI compares with the previous period as a difference (40 % → 44 % =
  ▲ 4 p. b. / pp), not as a relative change (it showed ▲ 10 %). The other
  KPIs keep Δ %.
- `Support\Charts::bars()` takes a unit for the scale label, and a null
  `prev` value breaks the comparison line instead of drawing it to zero.

## [0.34.3] - 2026-12-15

### Fixed
- **Pages tree: even row spacing.** A page without sub-pages kept an empty,
  half-line-high drop list under its row, so rows were spaced unevenly
  (most visible in the Compact view). The empty list now takes no height
  and stays a drop target (Sortable `emptyInsertThreshold`), so a page can
  still be dragged under a page that has no children yet.

## [0.34.2] - 2026-12-15

### Changed
- **Pages screen toolbar:** the Compact / Detailed switch sits in the middle;
  *New page* stays alone at the right end (after the translation filter on
  multilingual sites), the same place as the other screens' add buttons.

## [0.34.1] - 2026-12-15

### Fixed
- **Pages screen toolbar:** with the new view switch (0.34.0) the *New page*
  button floated in the middle of the toolbar. The switch, the translation
  filter and *New page* now sit together on the right, the button last.

## [0.34.0] - 2026-12-15

### Added
- **Pages tree: Compact / Detailed view.** A switch above the Structure tree
  (and a menu group's pages) shows each stream as one row with its record
  count (*Compact*) or with its first three records under it (*Detailed*,
  as before). Key `V` toggles it; the browser remembers the choice. The
  `stream · N` badge now links to the stream's records.
- **Cmd+S / Ctrl+S saves the collection item form** too, as it already did
  the page form. The shortcut now lives in `admin.js`: any submit button
  with `data-save-shortcut` gets it.

## [0.33.4] - 2026-12-15

### Changed
- **Typography: Czech and Slovak group digits by default.** With
  `"typography"` on, `cs` / `sk` text gets `1250000` → `1 250 000`, and the
  spaces an editor types inside numbers (`1 500 Kč`, `12 345,50`,
  `777 123 456`) become non-breaking, so a number never wraps. Years,
  4-digit numbers, dates, versions and times stay as typed, and so does a
  number after `PSČ`, `IČO`, `IČ`, `DIČ`, `tel.`, `mob.` or `č. ú.`. Turn it
  off with `"typography" => ["cs" => ["numbers" => false]]`. Other
  languages keep grouping opt-in; there, too, typed spaces between digit
  groups are now bound when the separator is a space.

## [0.33.3] - 2026-12-15

### Fixed
- **Template lists in the admin** (page form, Settings) no longer offer
  companion files such as `product.markdown.twig` (the SEO plugin's
  Markdown version of a template) as page templates. Only plain names
  (letters, digits, `-`, `_`) count, the same rule the page save already
  applied — picking such an entry used to fall back to `page` silently.

## [0.33.2] - 2026-12-15

### Changed
- **Page form: switching the template reloads the form.** Picking another
  template in the page form now asks first (*Switch the template?*); when
  confirmed, the form comes back with the new template's fields, tabs and
  block palette and everything typed so far — nothing is saved until
  *Save*. Required fields don't block the switch. A new page whose blocks
  are still untouched starts with the new template's default blocks.
  Cancel (or Esc) keeps the previous template. Before, the form kept the
  old template's fields until the page was saved and opened again.

## [0.33.1] - 2026-12-15

### Fixed
- **Typography:** a space after inline code or emphasis ending in a letter
  that is also a one-letter word (`` `languages` in ``) no longer becomes
  non-breaking.

## [0.33.0] - 2026-12-15

### Added
- **Rich-text fields: `type: markdown`.** A page field, block field or
  collection field edited like a `text` block — the same ToastUI editor
  (WYSIWYG / Markdown, images dropped or pasted into the text go next to
  the page / item, clean paste from Word and Google Docs) — but a single,
  non-repeatable field. Stored as Markdown in the front matter, like a
  `textarea`, so switching a field's type keeps its content. In templates
  the value is rendered HTML (`Station0\Support\RichText`, printed
  unescaped): `{{ fields.intro }}`, `{{ block.intro }}`,
  `{{ page_fields(p).intro }}`, page-local images resolved and thumbnailed;
  the source is `{{ fields.intro.markdown }}`; an empty field is `''`.
  The `markdown` filter returns rendered values unchanged, so templates
  written for a `textarea` + `|markdown` keep working. Collection items:
  `{{ item.extra.x|markdown(item) }}` as before. Search indexes the text
  without Markdown syntax; `required: true` works as for any field.
  List row sub-fields of the type get a plain multi-line textarea.
  New `admin/assets/markdown-field.js` (`Station0Markdown.init()` /
  `.destroy()`); `PageRenderer::richText()` / `resolveFields()`,
  `MediaService::resolveFieldRefs()` takes an optional converter.
  The SEO plugin's JSON-LD mapping reads such a field as plain text.

### Fixed
- **`textarea` sub-fields of a list are multi-line.** List rows rendered
  them as one-line inputs, which dropped line breaks.

## [0.32.0] - 2026-12-15

### Added
- **Typography per language** (config `typography`, off by default).
  Rendered Markdown (text blocks, Markdown bodies, collection items, the
  `|markdown` filter) gets the language's quotes (`„…“`, `« … »`, `“…”`),
  apostrophes, non-breaking spaces after one-letter words (cs, sk, pl, hu,
  ru, uk), between a number and its unit, after `§` / `č.` and in dates,
  spaced dashes, `…` and, in French, spacing before `; : ! ?`. Optional
  digit grouping (`numbers`). Built-in rules for cs, sk, pl, de, fr, en, es,
  it, pt, nl, hu, ru, uk, sv, da, fi; each rule can be switched per
  language. The new `|typo` Twig filter does the same for plain strings
  (`{{ page.title|typo }}`). Only the output changes — stored content keeps
  what the editor typed; code, URLs and raw HTML are never touched; rendered
  pages stay cached. Reference: `docs/typography.md`.

## [0.31.0] - 2026-12-15

### Added
- **Another web root than `public/`** (e.g. `www/` on shared hosting).
  `Bootstrap::publicDir()` takes `paths.public` (absolute or relative to
  the project root), else env `PUBLIC_DIR`, else the first of `public/`,
  `www/` holding an `index.php`, else `public/`. New
  `Bootstrap::preparePaths()` (createApp + `bin/console`) stores it in
  `paths.public`; the SEO plugin uses it too (it hard-coded `public/`).
  The legacy `paths.uploads` is created only while its parent exists, so a
  config naming `public/uploads` no longer brings `public/` back after a
  rename. README → "Another web root".

## [0.30.0] - 2026-12-14

### Added
- **Counts and facets in content queries.** `pages({…, count: true})` and
  `collection(name, {…, count: true})` return only `total` — no items, no
  sorting. `facets: ['rubrika', 'zanry']` counts the values of those fields
  over the matches in the same pass: `result.facets.rubrika` =
  `{'/rubriky/recenze': 382, …}`, most frequent first, and
  `result.facet('rubrika', page)` reads one count. Each facet is counted
  under every `where` condition except those on its own field, so a filter
  menu shows what each choice would give. List fields count each value;
  values are keyed like `where` compares them (trimmed, lower-cased).
  Recipe: "Filter with counts" in `docs/content-query.md`.

### Changed
- **Content queries are fast on large streams.** A filter listing over a
  1,200-child stream (a listing + 19 counts) went from ≈ 500 ms to ≈ 18 ms
  per request; the same counts as one facet query take ≈ 2 ms
  (`tests/Service/ContentQueryBenchTest.php`, `--group bench`).
  - `AccessPolicy`: on a public site where no page says `Access: members`
    every check answers without a lookup (`ContentIndex::hasPageMeta()`,
    once per index generation); otherwise the resolved setting is memoized
    per folder until the next page write, and pages in hand use their own
    front matter and parent chain instead of `find()` per ancestor.
  - `ContentRepository::children()` / `records()` (and `child_pages()`,
    `nav_pages()`, `pages({parent})`) keep the ordered children of a folder
    for the request, and the live / listed selection until the next page
    write or the next `PublishAt` / `ExpireAt` among the children and their
    ancestors. Callers get copies; `ContentQuery` works on the shared
    instances and copies only the slice it returns.
  - `where` is compiled once per query (equality / `in` as key sets) and the
    keys of the memoized pages are kept per field; `SortKey::of()` and
    `Visibility::timestamp()` (absolute dates, per timezone) are memoized.
- New `ContentIndex::pagesGeneration()` (bumped on every page write and
  rebuild) keys these memos.

## [0.29.0] - 2026-12-13

### Added
- **Upload limits per field.** `image` / `file` fields take `max_size`
  (`45MB`, `512KB`, `1.5GB`, bytes) and `accept` (extensions, e.g.
  `[mp4, webm]`) — in block schemas, page manifests, `_collection.yaml` and
  list `item:` sub-fields. The upload names its field (`field` =
  `page.video`, `block.<type>.<field>`, `item.<field>`, `.<sub>`); the
  server looks the rule up in the schema (`Service\UploadRules`), never
  trusting the browser. An `image` field now refuses non-images on the
  server too. The admin shows "Max. 45 MB · .mp4, .webm" under each upload
  field and refuses a too large / wrong file before sending it.
- **Site-wide limits** in `site/config.php`: `'media' => ['maxImageSize' =>
  '8MB', 'maxSize' => '32MB', 'chunkSize' => '8MB']` (defaults = the
  previous fixed caps).
- **Chunked uploads for large files** (`admin/assets/upload.js`,
  `Service\UploadChunks`): files above one chunk go in pieces below PHP's
  `post_max_size`, assembled in `writable/cache/upload-chunks/`, then
  checked like any upload. Out-of-order chunks resume from the server's
  offset (409), dropped requests are retried, access and CSRF are checked
  on every chunk, abandoned uploads are pruned after 24 h. Every admin
  upload shows progress in a tray with **Cancel**; a web-server body limit
  (nginx `client_max_body_size`) is reported as such.
- **`/media` streams files and answers `Range` requests** (206 / 416,
  `Accept-Ranges`, `ETag`, `Last-Modified`), so videos seek and large
  downloads resume; nothing is read into memory any more.
- Collection forms support `file` fields (upload button, limit).
- Upload types `m4a`, `m4v`, `mov`. Audio and video are served inline
  (other documents stay `attachment`).
- Reference: `docs/media.md`.

### Changed
- `POST {adminPath}/upload-collection` is handled by `UploadController`
  (`storeCollection()`); `CollectionController::upload()` was removed.
- `POST {adminPath}/upload` checks page access before looking at the file
  (403 instead of 400 for a request without a file to a page you may not
  change).

## [0.28.2] - 2026-12-13

### Fixed
- **Profile → Change password accepts the current password again.** The
  check used plain `password_verify()`, while Delight\Auth stores its
  hashes with a `$pa01` prehash prefix — so it refused the current password
  of every account created by the setup, **Users → New user**,
  `console user:create`, a member sign-up or a password reset.
  `UserRepository::verifyPassword()` now uses `PasswordHash::verify()`
  (both formats) and `updatePassword()` stores `PasswordHash::from()`.

## [0.28.1] - 2026-12-13

### Added
- **Redirects: a page move asks first.** Dropping a page under another
  parent in the Structure tree opens a dialog (old → new address): *Move
  and redirect*, *Move without redirect* or *Cancel the move* (Esc). Until
  now every move added the subtree redirect silently. New plugin option
  `askOnMove` (default `true`, also at Settings → Plugins → redirects);
  `false` restores the silent rule. `POST {adminPath}/pages/reorder` takes
  `redirect=0|1` with `moved`, and `page.moved` carries `redirect` (bool).
  Slug changes in the page form still add the rule automatically.

## [0.28.0] - 2026-12-13

### Added
- **Users: send a link.** "send link" in the users list mails an account a
  one-time link — admin accounts to the reset-password form (6 h), members a
  sign-in link to `{loginPath}/link`. The new-user form can **send an
  invitation instead of setting a password**: the account gets a random
  password and a 72-hour link to choose its own. Admins and chief editors
  (never for an admin account), 5 links per account and hour, the result
  (or the mail error) shown in the list, sender and recipient logged
  without the token. `Service\AccountLinks`; see `docs/admin-access.md` →
  "Sending a user a link".
- `mail.transport: log` (development): mail is appended to
  `writable/logs/mail.log` instead of being sent.

### Changed
- A password reset also ends the account's visitor passes on the public
  site (Delight already ended its other sessions and remember cookies).
- The member sign-in e-mail is built by `Service\MemberLinkMail`, shared
  with the admin's links; a site `emails/login-link.twig` also gets
  `invite` (true for an invitation).

## [0.27.0] - 2026-12-12

### Security
- **Admin CSP without `'unsafe-inline'`.** Admin responses now send
  `script-src 'self' 'nonce-…'` with a new random nonce on every request
  (`Support\CspNonce`, Twig function `csp_nonce()`). Every inline
  `<script>` of the admin and the bundled plugins (SEO preview, redirects,
  analytics …) carries it; an injected script, `on…=` attribute or
  `javascript:` URL no longer runs, so a stored-XSS payload in content or
  a plugin's data stays dead text in the admin.
- Inline handlers are gone from the templates: delete / clear forms use
  `data-confirm`, image previews `data-hide-broken`, colour pickers
  `data-mirror` — handled by the new `admin/assets/admin.js` (delegated,
  loaded in `<head>`). The "Delete {path}?" prompt of the page tree no
  longer builds JavaScript from the page path.

### Breaking (third-party plugins)
- **A plugin admin template with an inline `<script>` must add
  `nonce="{{ csp_nonce() }}"`**, and replace `onclick=` / `onsubmit=` …
  with listeners (or `data-confirm`). Without it the browser blocks the
  script — panels, buttons and settings forms stop working, with a CSP
  error in the console. Scripts written from PHP:
  `$r->get(CspNonce::class)->attribute()`. Public pages are not affected.
  See `docs/plugins.md` → "Scripts in admin templates".

### Fixed
- Collection item form: the image preview of a stored filename pointed at
  the bare name (a Twig precedence slip in `not … starts with`) and was
  always hidden as broken; it shows the thumbnail again.

## [0.26.3] - 2026-12-12

### Changed
- **Text blocks: no Write / Preview tabs in Markdown mode.** The preview was
  ToastUI's own rendering — the same as the WYSIWYG mode, not the site's
  output — so the editor now offers only the Markdown / WYSIWYG switch.

## [0.26.2] - 2026-12-12

### Security
- **Forgot password no longer reveals which e-mails have accounts.** The
  admin form answered an unknown address with "E-mail address not found"
  and a known one with "sent" — anyone could test which addresses belong to
  staff. Now every well-formed address gets the same 303 to
  `?sent=1` ("If that e-mail exists …"): same status, headers, page and
  time. The account lookup, Delight's reset token and the e-mail run after
  the response (`Support\AfterResponse`), mail goes only to real accounts,
  and every outcome (unknown / unverified address, reset disabled, a failed
  e-mail, Delight's own throttle) is written to `app.log` instead of being
  shown — the token never is. Malformed input still gets 422, for every
  address alike.
- **Own rate limit on forgot password** (`RateLimiter`): 5 requests per IP
  per 15 minutes and 3 per address per hour, any address, known or not;
  then 429 with `Retry-After` until the window ends.
- **Member sign-in links:** the answer was already the same, but a known
  address answered slower (link + e-mail inside the request). Lookup, link
  and e-mail now run after the response too; the per-address throttle key
  stores a hash, not the address.
- **No third-party CDNs in the admin.** ToastUI Editor was loaded from
  `uicdn.toast.com/editor/latest/` — any upstream release reached every
  site unannounced — plus SortableJS from jsDelivr and js-yaml from cdnjs.
  They now ship in the package, pinned, in `admin/assets/vendor/`
  (ToastUI 3.2.3, SortableJS 1.15.2, js-yaml 4.1.0 — byte-identical to
  what the admin loaded until now; licences and SHA-256 in its README) and
  are served from `{adminPath}/assets/vendor/`. The admin works offline /
  on an intranet and contacts no third party.
- Admin `Content-Security-Policy` adds `script-src 'self' 'unsafe-inline';
  object-src 'none'; base-uri 'self'`: no admin page may load a script
  from another host — a plugin's admin templates must ship their own
  scripts. (Nonces instead of `'unsafe-inline'`:
  `TODO/admin-csp-nonces.md`.)

### Changed
- Admin assets requested with the current `?v=` cache-buster are cached for
  a year (`immutable`); the cache-buster now follows every file under
  `admin/assets/` (was `admin.css` only). The asset route serves only
  `.css` / `.js`.
- `MailerService` takes an optional transport closure (tests).
- Lang keys `err_email_not_found` and `err_email_send_failed` removed.

## [0.26.1] - 2026-12-12

### Added
- **Fixed-height textareas:** `rows: N` on a `textarea` field (page fields,
  block schemas, `_collection.yaml`) keeps it N lines high — it scrolls and
  can be resized by hand. Handy for a perex that should stay short.

### Changed
- **Text areas grow with their text.** Page-builder text blocks are no longer
  a fixed 280 px box with their own scrollbar: they fit their content (at
  least 160 px) and the formatting toolbar stays pinned under the header
  while you scroll a long block. `textarea` fields without `rows:` and the
  collection item body grow the same way (from three lines up), via CSS
  `field-sizing: content` with a small script for browsers without it
  (`admin/assets/autogrow.js`).

## [0.26.0] - 2026-12-11

### Changed
- **Menu group `roles` are enforced for pages** (security): before, they only
  hid the group's tab, and an editor could still open, save, delete or move
  the group's pages through the Structure tree. Now every admin action on a
  page checks `NavGroups::canAccessPage()` — edit form, save (and
  translations), rename and delete (the whole subtree), new sub-page and its
  template list, drag & drop moves (source subtree and target), reordering
  and *Move to position…*, uploads, the public preview of non-live pages and
  the SEO plugin's preview endpoint — and answers 403 (JSON for the JSON
  endpoints). Admins always pass; the role ladder applies (`roles: [editor]`
  admits chief editors).
- The Structure tree leaves out pages the user may not open (a page above
  an open one stays as a locked row, title only); the Streams tab, stream
  records and previews, the quick search, the *Parent* choice and the
  generic *Collections* tab leave them out too. A group tab lists only the
  members the user may open and disappears when none is left.
- *Used by* card: a referrer the user may not open is counted but shown as
  "Content you cannot open", without title, path or link (the delete
  warning keeps the full count).
- `roles` in `_groups.yaml` also takes a comma list.

### Added
- Own roles of a collection and a page subtree, checked on top of the
  group's (both must pass): `roles: [chief-editor]` in `_collection.yaml`,
  `Roles: chief-editor` in page front matter (comma list; inherited by
  sub-pages, nearest wins; the homepage's own value is not inherited). A
  structure key like `Group:` — default-language file only, reserved as a
  page-field name. Lets one editors' tab hold a collection only chief
  editors may open. Selects with `options_from` keep offering its items.
- `NavGroups::canAccessPage()`, `rolesOfPage()`, `collectionRoles()`,
  `accessibleMembers()`; `docs/admin-access.md`.

## [0.25.3] - 2026-12-11

### Fixed
- Stream records filter: the *Filter* button is as tall as the search box
  and selects next to it (was the small button size).

## [0.25.2] - 2026-12-11

### Changed
- Redirects: "Count hits" is back in the rule form, checked by default —
  untick it to stop counting one rule (`count: false` in
  `_redirects.yaml`). The plugin option `countAll` (admin setting "Count
  hits of rules by default") is now the default for rules without their
  own choice; `count: true` still counts a rule while it is off.

## [0.25.1] - 2026-12-11

### Fixed
- Admin select boxes now match the inputs and buttons next to them: every
  single-choice `<select>` (forms, category / state / template filters, the
  redirect and 404 log filters, the language filter) gets the same 36 px
  height, border and radius, with a chevron that follows dark mode, instead
  of the smaller native control. Buttons (`.btn`) grow from 34 to 36 px to
  line up; new token `--control-h`.

## [0.25.0] - 2026-12-11

### Added
- Role **`chief-editor`** (Šéfredaktor) between `admin` and `editor`. A chief
  editor may do everything an editor may, plus manage the editorial accounts
  (**Users**: create and delete editors, chief editors and members — admin
  accounts and the `admin` role stay out of reach), clear the search log and
  manage every kind of redirect rule (patterns, regex, force, 404-log bulk
  actions). Site settings, plugin settings and tasks without `roles` stay
  with admins. Create one in **Users** or with
  `console user:create <user> <email> chief-editor`.
- `Station0\Support\Roles`: the role ladder `admin` ⊃ `chief-editor` ⊃
  `editor`. Every role check (routes, plugin pages, panels, badges,
  widgets, menu groups, tasks, `admin.roles`) passes for the roles above the
  one asked for. `admin.user` gives `role` and `isChief`.
- Users: role names are translated, the new-user form keeps its input after
  an error and selects `editor` by default.

### Changed
- `admin.roles` (who may enter the admin) also lets in the roles above the
  listed ones: the usual `['admin', 'editor']` admits chief editors. Default
  is now `['admin', 'chief-editor', 'editor']`.

## [0.24.0] - 2026-12-11

### Added
- Redirects plugin, rule list: **+ Add a rule** button above the list (the
  form opens at the top, no more scrolling past every rule), search over
  source / target / note / language / status, a kind filter (by hand,
  automatic, patterns, force, 410), sorting by source, hits or last hit,
  and paging (50 rules per page). After a save the list returns to the
  page that shows the rule, highlighted; edit / delete keep the filter and
  page. "Test a URL" is a collapsible box under the toolbar.
- Redirects plugin: hits and the last hit date of every rule. New option
  `countAll` (default `true`, also an admin setting at
  `/admin/redirects/settings`); `false` = only rules with `count: true`
  as before.

### Changed
- Redirects plugin: hits are counted for every rule by default (one SQLite
  write per redirect). Set `'countAll' => false` for the previous opt-in.

## [0.23.1] - 2026-12-11

### Fixed
- The search log can no longer slow down or break the site under a burst
  of searches. It now has its own database, `writable/search-log.sqlite`
  (WAL), instead of a table in the main database shared with sign-ins and
  rate limits, which waited up to PDO's 60 s for its lock. A write that
  cannot get the lock within 250 ms is skipped. Any error while counting is
  logged once per request and never reaches the page. Rows already in the
  main database move to the new file when it is created.

## [0.23.0] - 2026-12-11

### Added
- `multiple: true` on a `select` field: the editor picks any number of
  options as chips (× removes one, "+ Add…" offers the rest, Backspace /
  Delete on a chip) — one plain field instead of a list of rows with drag
  handles. The value is a YAML list of option values; templates iterate it
  (`{% for slug in fields.categories %}`). Works with static `options` and
  every `options_from`, in page fields, blocks and collection items;
  `required` / `min: N` count the picked options when publishing (server
  and browser). Relations (`referrers()`, `references` / `via`, "Used by"),
  `where` (any value) and the stream records filter read every value.
  Switching a manifest keeps the content: a former single value or the rows
  of a list whose item had one select are read as values and written as
  the new list on the next save. `Support\FieldSchema::isMultiple()` /
  `multiValues()`, `@admin/_multi_select.twig`, `admin/assets/chips.js`.

## [0.22.0] - 2026-12-10

### Added
- Clean paste into the admin editors: HTML pasted from Word, Google Docs,
  web pages or mail into a `text` block (WYSIWYG and Markdown mode) or a
  collection item body becomes clean Markdown. Kept: headings, bold /
  italic / strikethrough (also as styled spans), nested lists (incl. Word's
  `mso-list` paragraphs and Google Docs nesting), links (Google redirects
  unwrapped, `utm_*` / `fbclid` / `gclid` … removed, `javascript:` links
  dropped), GFM tables, quotes, code. Dropped: Office markup, conditional
  comments, Docs wrappers, styles, classes, `&nbsp;` runs, soft hyphens,
  scripts and handlers. Pasted `data:` / `blob:` images are uploaded next to
  the page; `file:` images (Word) and remote images get a notice under the
  editor. Plain-text paste is unchanged. Converter
  `Station0\Support\PasteMarkdown`, endpoint `POST {adminPath}/paste`,
  script `admin/assets/paste.js`. Reference: `docs/editor-paste.md`.

## [0.21.0] - 2026-12-10

### Added
- Dashboard widgets for plugins: `Registrar::dashboardWidget(id, label,
  template, data, role, size)` puts a box on the admin dashboard (sizes
  `third` / `half` / `full`, one column on phones). `data($user)` returning
  null hides it; a failing widget is logged and left out. Reference:
  `docs/plugins.md` → "Dashboard widgets".
- The redirect manager shows the 404 misses of the last 14 days on the
  dashboard (sparkline, still open, new paths, link to the 404 log) while
  `log404` is on.
- Bundled plugin `analytics`: cookieless visitor statistics that need no
  consent banner (`'plugins' => ['analytics' => []]`). Page views are
  counted on the server from the page request after the response is sent;
  no cookies, no storage API, no IP or user agent stored; visitors are told
  apart within a day by a hash with a daily salt that is deleted when the
  day is rolled up. Bots, prefetches, `Sec-GPC` / `DNT`, signed-in editors
  and `excludePaths` are not counted. Optional script (`collect: beacon |
  both`) for time on page and CDN-cached sites. Admin **Tools → Traffic**
  (periods with comparison, KPIs, chart, pages / entry / exit / channels /
  sources / campaigns / devices / browsers / OS / countries / languages,
  click-to-filter, CSV export with defused cells), a dashboard widget, a
  page panel, optional tree badges, settings in the admin, console
  `analytics:rollup|stats|export|purge`. Data in
  `writable/analytics.sqlite` (raw hits `rawDays` 30, daily rollups
  `retentionMonths` 25). Reference with privacy-policy texts (CZ / EN):
  `docs/analytics.md`.
- `Station0\Support\Charts`: inline SVG sparkline and bar chart (with a
  comparison line) for admin screens and plugins; the redirect manager's
  sparkline uses it.

## [0.20.0] - 2026-12-09

### Changed
- The admin's stream records view is rendered on the server, one page at a
  time (25 records; 50 / 100 on request), from the content index — no
  content file is read. A 1,500-record stream is now a ~120 kB page instead
  of 4 MB, and the Structure tree no longer carries every record (it shows
  the count, drafts and three records). Before / after on a 1,500-article
  stream (local, opcache): Structure 96 → 42 ms, stream view 98 → 51 ms
  (`tests/Admin/StreamRecordsBenchTest.php`, `--group bench`).
- The Streams tab renders only the selected stream; the stream selector is a
  set of links.

### Added
- Filters in the stream records view, kept in the URL: state (draft /
  scheduled / live / expired / archived, with counts), template, every
  `select` page field of the child templates (also a list of selects —
  categories), and a title search (case- and accent-insensitive). The
  date / title direction toggle is a URL parameter now (`dir=reversed`),
  still remembered per stream in the browser.
- Custom-ordered streams: dragging on a page swaps the shown records among
  their places in the whole stream (also in a filtered list); each record
  shows its position and has **Move to position…** to move it to another
  page. Reordering writes only the records whose `Sort:` changes.
- `ContentRepository::records($parent, $order)` — every direct child in any
  state, from the index.

## [0.19.4] - 2026-12-09

### Added
- The **Ignored paths** view of the 404 log (redirects plugin) now starts
  with the `ignore404` patterns in force — the misses that are never logged
  at all (by default `/wp-*`, `*.php`, `/.env*` …) — marked as the default
  list or the one from `site/config.php`, with how to change it. Paths
  ignored by hand follow under their own heading.

### Changed
- `docs/redirects.md` lists the default `ignore404` patterns with what they
  skip and how they match (`*` also matches `/`, case ignored, anchored),
  and how to log WordPress probes again (the option replaces the whole list).

## [0.19.3] - 2026-12-09

### Fixed
- A collapsed text block in the page builder no longer shows the WYSIWYG /
  Markdown switch in its header; it appears only while the block is expanded.

## [0.19.2] - 2026-12-09

### Fixed
- Translation tabs of the page editor can no longer put blocks out of step
  with the default language when shared (`translate: false`) block fields
  exist — those match the default body by position, so a reordered, added
  or removed block lost its shared values. On such a page the translation's
  block structure follows the default: no drag handle, ↑ ↓, remove or
  **Add block** there, plus a hint. The server re-aligns a posted
  translation body to the default structure (`BlockMerge::align()`, same
  type in order, else a copy of the default block), and a translation stored
  out of step opens re-aligned with a notice. Pages without shared block
  fields are unchanged.

## [0.19.1] - 2026-12-09

### Added
- Drag & drop of blocks in the page editor: a ⠿ handle in each block header
  (SortableJS 1.15.2, the pinned build the page tree uses), a dashed drop
  slot, ToastUI editors kept while moving. Keyboard: ↑ / ↓ on a focused
  handle moves the block, the move is announced to screen readers; the ↑ ↓
  buttons stay and are disabled at the ends. Rows of `list` fields
  (galleries, features…) get the same handle; shared lists on a
  translation tab don't.
- `console fields:check [--template=a,b] [--collection=c]`: lists published
  pages and collection items (every language) whose required fields are
  empty — content from before a field became required, written by hand or
  by a task. Exit code 1 when something is missing.
  `Station0\Service\RequiredCheck` (shared with the admin saves) and
  `PageRenderer::blocksOf()`.

### Changed
- Page editor, Content tab: the template's fields and the block builder are
  now two labelled parts. **Page details** (card, hint "Fixed fields of the
  “…” template") and **Content blocks** (header with the block count, a hint
  on ordering and its own *Add block* button). An empty builder shows "No
  blocks yet" with the add button in a dashed box. Fields-only templates
  (`blocks: false`) are unchanged. The aside card of `section: meta` fields
  is called *Page details* too; the collection item's is *Details*.
- Admin: what the browser could not check for required fields — gallery
  images, file fields and the number of list rows (`min:`) — is now checked
  by the form before it is sent: the field is outlined with a message, its
  tab or block opens and the save stops (the server still checks
  everything).

### Fixed
- Admin: after a refused save (422) the page form's Save button starts
  enabled; it no longer needs an edit first.

## [0.19.0] - 2026-12-09

### Added
- Required fields: `required: true` on any input field of a page-field
  manifest, block `schema.yaml` or `_collection.yaml`, and on list `item:`
  sub-fields; `min: N` on a `list` (rows; `required` on a list = `min: 1`).
  See `docs/required-fields.md`.
  - Checked only when the page / collection item is saved as **Published**
    (scheduled too). Drafts and archived entries save incomplete.
  - A save that misses something is answered 422 with the editor's input
    kept and a list of the gaps (block, row, sub-field); nothing is written.
  - A required `boolean` must be checked.
  - Translation tabs check what they edit; `translate: false` fields are
    checked in the default language.
  - Admin: a `*` marker on required fields; while the status is
    *Published* the inputs carry HTML `required`, so the browser opens the
    field's tab or collapsed block. Gallery images, file fields and row
    counts are checked by the server only.
  - `Station0\Support\RequiredFields`.

## [0.18.3] - 2026-12-09

### Added
- Admin: a stream ordered by date or title shows both directions as pills
  (*Newest first* / *Oldest first*, *A–Z* / *Z–A*), and an editor can flip
  the list they see.
  - It is a view preference, remembered per stream in this browser; the
    stream's `ChildOrder:` and the site's order don't change.
  - The other direction follows the same rules as the site (undated records
    last, ties by title).
  - `PageOrder::reversed()`.

## [0.18.2] - 2026-12-09

### Removed
- Admin: the **Order** switch in a stream's records panel and its endpoint
  `POST {adminPath}/pages/child-order`, together with
  `ContentRepository::setChildOrder()`. The order is part of the stream's
  definition: `ChildOrder:` in the stream page's front matter, set by the
  site builder like `AllowedChildTemplates`. The panel now shows the mode
  read-only. Records stay draggable only with `ChildOrder: custom`, and the
  first drag writes `Sort:`. Values the switch already wrote keep working.

## [0.18.1] - 2026-12-08

### Fixed
- Admin group view (`/admin/groups/{id}`): page subtrees, every stream and
  the collections share one section layout (heading row with its actions,
  even spacing), so a stream header no longer sits on the pages card and
  its "New record" button no longer overlaps it. Every stream of a group is
  shown as its own section (the Streams tab keeps its selector); a single
  subtree's "New page" button moves into the Pages heading row.
- Stream records get the column head of the pages card; the "Updated"
  column falls back to the content file's modification time when a page
  has no `Updated:` value.
- Empty child lists in the page tree no longer draw a dashed guide line.
- Czech admin: the collections table headings and "Manage" link are
  translated.

## [0.18.0] - 2026-12-08

### Added
- **Child order** (`ChildOrder:` front matter): `date-desc`, `date-asc`,
  `title-asc`, `title-desc` or `custom` orders a page's children everywhere,
  in the admin, `child_pages()`, `nav_pages()` and `top_level_pages()`.
  - Date = `PublishedAt`, else `PublishAt`, else `Updated`, else file mtime.
    Undated pages go last.
  - Ties break on title, then slug. Titles collate locale-aware (ext-intl):
    each language's `locale`, or `locale` / `admin_locale` on single-language
    sites.
  - A structure key shared across translations, like `Sort`.
  - See `docs/ordering.md`.
- Admin: an **Order** switch in a stream's records panel (Date ↓ / Date ↑ /
  A–Z / Z–A / Custom), `POST {adminPath}/pages/child-order`. Switching to
  Custom writes the order shown as `Sort:` 10, 20… first, so nothing moves.
- Twig: `order` argument on `child_pages()`, `nav_pages()` and
  `top_level_pages()`, e.g. `child_pages(page.urlPath, order: 'title-asc')`.
  The positional arguments are unchanged.
- **Content queries**: Twig `pages({parent, deep, template, where, sort,
  limit, offset, page, includeUnlisted, includeGated, references, via})` and
  `collection(name, {where, sort, limit, offset, page, references, via})`
  (`collection(name)` unchanged). `sort` also takes the child order modes
  (`date-desc` …); pages default to their parent's `ChildOrder`. `where` takes values, lists (any of) and
  operators (`=` `!=` `<` `<=` `>` `>=` `in` `not in` `contains` `exists`);
  case-insensitive, numeric-aware (decimal comma), list fields match any
  value. Results are iterable with `total`, `page`, `pageCount`, `hasNext`,
  `hasPrevious`. Evaluated over the content index — no content file is
  read; live content in the current language, members-only pages for
  signed-in visitors only. PHP: `Station0\Service\ContentQuery`.
- **Reverse relations** of `select` fields with `options_from` (page fields,
  collection item fields, block fields, selects inside lists), kept in
  `writable/cache/relations.sqlite` in step with the content (per language).
  Twig `referrers(page | item | path | 'collection/slug', {kind, collection,
  template, via, where, sort, limit, page})` and the `references` query
  option. Console `relations:rebuild`.
- Admin: **Used by** card on page and collection-item edit forms (any state,
  links to the referrers); deleting a used page or item warns how many
  references break.

### Changed
- **Streams (pages with `AllowedChildTemplates`) now list their records
  newest first** by default, in the admin and in `child_pages()`. Add
  `ChildOrder: custom` to a stream page, or click *Custom* in its records
  panel, to keep ordering by `Sort:`. Other pages keep `Sort:`, then title.
- Records of a stream can be dragged only in Custom mode. `POST
  {adminPath}/pages/reorder` answers 409 for children of a parent with an
  automatic order; a page moved into such a parent lands in its computed
  place.
- Titles in the `custom` order (`Sort:` ties, pages without `Sort:`) are
  compared locale-aware instead of by lower-cased bytes.
- Select `sort_by` and query sorting share one comparison
  (`Support\SortKey`); boolean values now sort as `true` / `false` text.

### Fixed
- Admin pages list with `?stream=` (the "All records" link, now also the
  order switch): the value was printed HTML-escaped into the script, which
  stopped all of the list's JavaScript (drag & drop, pagination), and the
  requested stream was not pre-selected. It is now a script-safe JSON string,
  selected once the pill handlers are bound.

## [0.17.3] - 2026-12-08

### Fixed
- 404 log: before any daily history exists (e.g. right after upgrading)
  the chart says so instead of drawing an empty frame, and rows without
  recent hits show `—` instead of a flat sparkline.
- 404 log table fits a laptop-width admin: tighter cells, narrower
  sparkline and referrer column, action links stacked, suggested targets
  wrap at sensible points; on narrower windows the table scrolls inside
  its own box instead of the whole page.

## [0.17.2] - 2026-12-08

### Added
- **404 insights** (redirects plugin): daily counts per path
  (`station0_404_daily`, new option `logDays`, default 90) and up to 10
  referrers per path (`station0_404_refs`), flagged internal when they come
  from the site itself. No IPs or user agents. The 404 log gains:
  - a *Misses per day* chart (7 / 30 / 90 / 365 days), each bar split into
    still open and answered or ignored since;
  - a 30-day sparkline per path and a *Last 30 days* sort by 7-day hits;
  - *new* and *rising* tags;
  - *Linked from your site* (`ref=@site`), with each internal referrer
    linking to the edit form of the page it came from;
  - *Misses that share a folder*, with a prefilled `/folder/{path*}` rule
    for admins;
  - *Redirect selected* to one target (exact 301s, editors too);
  - *Export CSV*.
  Charts are server-rendered inline SVG.

### Changed
- `ignore404` defaults also skip common scanner probes (`/.env*`, `/.git*`,
  `/cgi-bin/*`, `/phpmyadmin*`, `*.asp(x)`, `*.jsp`, `*.sql`, `*.bak`, …),
  and its globs now ignore letter case.

## [0.17.1] - 2026-12-07

### Added
- **Search log** (opt-in, `'search' => ['log' => true, 'logDays' => 365]`):
  public `search()` queries are counted per normalized query, language and
  day in `station0_search_log` (no IP or visitor data; first results page
  only, once per request, `{log: false}` per call), pruned by age and a
  20,000-row cap. Admin **Tools → Search log** (`{adminPath}/search-log`):
  top queries and queries without results over 7 / 30 / 90 / 365 days,
  "Search in admin" opens ⌘K with the query; admins can clear it.
- `search` and `search-log` are reserved plugin names.

## [0.17.0] - 2026-12-07

### Added
- **Full-text search** (SQLite FTS5, `writable/cache/search.sqlite`) over
  pages and collection items — titles, text, page / item / plugin fields,
  block fields; diacritics-insensitive, every word a prefix. Kept in step
  with the content index (saves, tasks, hand edits); `console
  search:rebuild`. `search: false` on a schema field leaves it out.
  Reference: `docs/search.md`.
- Twig `search(q, {limit, offset, kinds, collections})` for the site: live
  pages in the current language, members-only pages for signed-in visitors,
  items of collections with `search: true`; snippets escaped with `<mark>`.
  Page templates get `query` (the GET parameters).
- **Admin quick search: ⌘K / Ctrl+K** (or `/`) anywhere, or the search box
  in the sidebar — pages and items in every language and state, keyboard
  navigation, Enter opens the editor; collections hidden by group roles are
  left out. `GET {adminPath}/search?q=` (JSON).

## [0.16.0] - 2026-12-07

### Changed
- `child_pages()` / `nav_pages()` build only the listed pages and their
  ancestors instead of the whole tree, and a page's or item's body is read
  from its file only when it is used (`Page::$body` / `CollectionItem::$body`
  are loaded lazily). `Last-Modified` counts the folders a listing read.
- **Admin: new look and sidebar (design system, phase 1).** `admin.css` is
  rebuilt on design tokens (`--canvas`, `--surface`, `--border`, `--text`,
  `--text-muted`, `--accent` = bottle green `#2e6a4e`, status colours,
  radii, spacing); buttons, inputs, tags, tables, alerts and cards share
  them. The old short names (`--fg`, `--muted`, `--panel`, `--bg`) stay as
  aliases, so plugin templates keep working; hard-coded colours in the admin
  templates now use the tokens.
- The sidebar shows the site name (`name` in `site/config.php`, `station0`
  when empty) and groups the menu into sections: Content (dashboard, pages,
  streams, the menu groups, then collections marked "no URL"), Tools (plugin
  tabs, tasks, and for admins Users + Site Settings); the bottom holds only
  the signed-in user (role + sign-out). Station0 branding is only a small footer line with
  the version. The sidebar collapses to icons (remembered per browser) and
  becomes a drawer behind a menu button on narrow screens.
- The page tree is a card, and its rows wrap on narrow screens.
- `/admin/assets/admin.css` is linked with a `?v=` cache-buster (version +
  file time), so an update is picked up despite `max-age`.
- **Admin: page edit layout (phase 2).** A sticky header holds the
  breadcrumb, Preview (opens the public page), Cancel and Save (⌘S / Ctrl+S
  as before); the bottom toolbar is gone. The title is a large input with
  the page's state pill. Below it two tabs — *Content* (page fields + block
  builder) and *SEO & sharing* (meta title, plugin field sections, plugin
  panels) — kept in the URL hash (`#tab-seo`); a required field on a hidden
  tab opens its tab. A right column holds Publication (the visibility
  fields), Address & template (slug, parent, template; the translated slug
  on a language tab), the last change and *Delete page* / *Delete
  translation*. Below 1080 px the column moves under the content.
- The "+ Add block" bar is a centred button that opens the list of block
  types (with icons) and closes after adding one. Adding, moving or removing
  a block now enables Save.
- Text blocks no longer take the focus (and scroll the form) on load.

- **Admin: editor layout from the template manifest (phase 3).** In
  `<template>.blocks.yaml`: `tabs:` (content tabs with `label`, `fields:`,
  `blocks: true` for the builder), per field `tab:` (`seo` = the SEO &
  sharing tab) and `section: meta` (right column). Without `tabs:` the form
  is as before. The open tab survives saving.
- The page editor's right column no longer sticks while scrolling (it can
  now be taller than the screen).

- **Admin: other screens (phase 4).** The Structure tree gets column
  headings (status, template, updated), a template column, grip handles
  like the builder's, a home icon for the root, a "more" icon for row
  actions; stream records under a stream are a quieter preview with a
  "Manage stream · n records" link. The collection item form uses the page
  editor's layout: header with breadcrumb, Cancel and Save, the title and
  fields in the main column, Visibility, slug / sort and *Delete item* (new)
  / *Delete translation* in the right column. Collections, items, tasks
  and users lists share table styles; users get role filter pills and
  avatars. Primary "New …" buttons carry a plus icon (the `+` is gone from
  their labels).
- The admin's neutral greys (canvas, sidebar, borders, muted text) are
  cooler — near-neutral instead of warm cream.
- Block headers in the builder show the block type's icon. Task detail and
  plugin settings pages get a breadcrumb and the shared form styles; the
  sign-in pages a small station0 line under the card.

### Added
- **Content index.** `writable/cache/content-index.php` holds the page tree,
  translations, collection schemas and the front matter of every page and
  item (no bodies), so menus, `child_pages()`, `collection()`,
  `options_from` and the admin lists no longer read and parse every content
  file on each request: a listing request on 2,000 pages + 2,000 items went
  from ≈ 290 ms to ≈ 20 ms (default `mtime` check) or ≈ 4.5 ms
  (`'index' => ['check' => 'version']`); 5,000 pages + 10,000 items from
  ≈ 985 ms to ≈ 85 / 25 ms. In the default mode content edited by hand
  still shows up on the next request; `version` mode trusts the index until
  an admin save, a task or `php vendor/bin/console cache:clear` (add it to
  deploy scripts). New command `index:rebuild`. A broken index is rebuilt,
  an unwritable cache dir only costs speed. See `docs/content-index.md`.
- **Admin: dark mode (phase 6).** Profile page → Appearance: System
  (default) | Dark | Light, stored per account in the new SQLite table
  `station0_user_prefs` (`Service\UserPrefs`; created on first use, rows
  removed with the account; System is not stored). `layout.twig` renders
  `<html data-theme="dark|light">` for a stored choice — server-side, so no
  light flash; with System (and on sign-in / setup pages) the OS decides
  through `prefers-color-scheme`. `admin.css` has a dark token set
  (`:root[data-theme="dark"]` + the media query), lightened bottle green
  for text and buttons on dark, `color-scheme` for native controls; the
  remaining hard-coded colours (sidebar links, avatar, sticky bars, row
  hover, blocks, ToastUI mode switch, language tabs, page tree, task
  output, redirects forms, SEO preview incl. dark search-result colours) use
  tokens. ToastUI follows with its `toastui-editor-dark` theme, live on an
  OS switch. New tokens: `--row-hover`, `--canvas-glass`, `--surface-glass`,
  `--overlay`, `--terminal-bg`, `--sidebar-text`, `--avatar-bg`.
- Field option `width: 1/2 | 1/3 | 2/3 | 1/4 | 3/4` puts fields side by side
  on a 12-column grid (page fields, block schemas, collection schemas; full
  width on narrow screens and in the right column).
- Field type `info`: Markdown instructions for editors (`label`, `text`) in
  page fields, block schemas and collection schemas — no input, never stored.
- Twig function `admin_user()` (admin templates): the signed-in user's
  `id`, `email`, `roles`, `isAdmin`; global `app.version`.
- **Page files** in the page editor's right column: the images and
  documents next to the content file, with thumbnails, size, a link, copying
  the file name, and upload (`MediaService::filesForPage()`).
- `_collection.yaml` takes `tabs:` (a tab holds the body with `body: true`),
  per field `tab:` and `section: meta` like page manifests
  (`TemplateBlocks::arrange()`).
- `width:` also works on list item sub-fields (share of the row), plugin
  settings (`Registrar::settings()`) and task params.
- **Profile page** `/admin/profile` (the user block at the bottom of the
  sidebar): account facts and changing one's own password (current
  password required, 5 wrong tries per 15 minutes, then a pause).
- Block schemas take an optional `icon:` (inline `<svg>` or text / emoji)
  shown in the add-block list; without it a generic icon is used.

### Fixed
- Page editor: the floating Markdown (ToastUI) toolbar no longer overhangs
  its block into the meta column; buttons that don't fit go into ToastUI's
  ⋯ menu, which now opens above the text instead of under it.

## [0.15.11] - 2026-12-07

### Fixed
- `seo`: FAQ answers in the `FAQPage` JSON-LD are rendered through
  CommonMark before they become plain text, so `**bold**` or `*italics*`
  spanning a line break no longer keep their asterisks, and escaped
  characters (`\*`) and underscores inside words (`snake_case`) stay as
  written.

## [0.15.10] - 2026-12-06

### Added
- **`seo`: previews in the page form.** A panel "Search & sharing preview"
  under the SEO fields shows the search result (title, URL, description)
  and the share card (image cropped to 1200×630, title, description), and
  warns when the page is hidden from search. Empty SEO fields get the value
  that will be used as a placeholder ("Auto: …"); Meta title and Meta
  description get length meters in characters and pixels (≈580 / 920 px).
  Everything updates as you type, from the new endpoint
  `{adminPath}/seo/resolve?path=…&lang=…` (role editor), which answers with
  the plugin's own resolver — the same values as the head tags. A
  description or image taken from the page text follows the saved body.
  See `docs/seo.md#admin`.

### Changed
- `seo`: `Resolver::image()` also returns `source`, the candidate the share
  image came from.
- Page form: an image uploaded into a top-level image field fires a
  `change` event on its input.

## [0.15.9] - 2026-12-06

### Added
- **Plugin settings in the admin.** A plugin declares the options an admin
  may change with `Registrar::settings($schema, $role = 'admin', $label)`;
  keys are option paths (`ai.training`), types `text`, `textarea`, `number`,
  `boolean`, `color` and `select`. The core serves the form at
  `{adminPath}/{name}/settings` (role guard, CSRF, 422 with the plugin's own
  `configure()` message) and saves the values that differ from the plugin's
  defaults to `site/content/_plugins/{name}.yaml`. Precedence: `defaults()` ←
  saved settings ← `site/config.php`; a key set in the config wins and is
  shown read-only. Saved values are merged before the plugin is constructed,
  so `config()` and `register()` see them; saving flushes the content cache.
  See `docs/plugins.md#settings`.
- **Site Settings → Plugins** lists the enabled plugins (bundled or Composer
  package and version) with a link to their settings.
- **`seo`: AI crawler toggles in the admin.** `ai.training` and `ai.search`
  can be switched at `/admin/seo/settings` (admins), with the explanations
  from `docs/seo.md`; an `ai` key in `site/config.php` still wins.

## [0.15.8] - 2026-12-05

### Security
- **Dependency floors raised past published advisories.** Composer can no
  longer resolve a vulnerable version; existing sites get the fixes with
  `composer update lexislav/station0` (or just
  `composer update phpmailer/phpmailer twig/twig symfony/yaml`).
  - `phpmailer/phpmailer` `^7.4.1` (was `^7.0`) — 8 advisories fixed in 7.4.0,
    among them address injection with `mail()` (Station0's fallback when no
    SMTP host is set), malformed punycode IDN addresses, `Priority` header
    injection and data read after STARTTLS.
  - `twig/twig` `^3.31.1` (was `^3.27`) — CVE-2026-133771, missing
    autoescaping for a variable named like a macro import alias of another
    scope; plus sandbox bypasses (Station0 itself doesn't use the sandbox).
  - `symfony/yaml` `^8.1.11` (was `^8.1.6`) — CVE-2026-123792, exponential /
    quadratic parse times: one YAML document (front matter, a schema) could
    hold a PHP process.

## [0.15.7] - 2026-12-03

### Added
- **Edit conflict guard.** Saving a page or a collection item that someone
  else changed since the form was opened — another editor, a site task, an
  import, a `git pull` — no longer silently overwrites their changes. The
  form carries the version of the content file (`base_version`); on a
  mismatch the save is refused (`409`), the form comes back with your input
  and a notice offering **Overwrite with my version** or **Reload**. On a
  translation tab only the translation file counts. Forms posted without a
  version (scripts) are saved as before. `Support\ContentVersion`.

## [0.15.6] - 2026-12-03

### Added
- **IndexNow in the `seo` plugin** (`'indexnow' => true`, off by default).
  Publishing, saving, renaming, moving and deleting a page tells Bing,
  Yandex, Seznam, Naver … right away (`docs/seo.md`, "IndexNow"). Every
  indexable translation of the page and its parent listing page are
  submitted; after a rename or move also the old URLs (page and subpages),
  after a delete the URLs the page had. Scheduled publishing and expiry
  submit too. `Resolver::indexable()` is the only rule, so drafts,
  members-only, noindex and untranslated pages are never sent.
  - Key from env `INDEXNOW_KEY`, else generated into `writable/indexnow.key`;
    served at `/{key}.txt` (only the real key answers).
  - Sent once per request after the response, in batches; never from a
    local `canonicalBase` host or while indexing is off. Failures never
    break the save and go to `writable/logs/indexnow.log` (size-capped).
  - Options `endpoint`, `batchSize`, `timeout`, `parents`, `logLimit`.
    Console `seo:indexnow [path…|--all] [--dry-run]`.
- **Event `visibility.changed`** from `VisibilityHorizon`: the pages and
  collection items whose `PublishAt` / `ExpireAt` passed since the previous
  scan, for plugins and site-task hooks (`docs/visibility.md`). The scan
  time is kept in `writable/cache/.visibility-scanned`, which cache flushes
  leave alone.
- `Registrar::reservePaths()` accepts a closure for paths known only at
  runtime. `Resolver::indexable()` takes an optional `$now`.

## [0.15.5] - 2026-12-03

### Changed
- **No session for anonymous page views; cacheable pages.** The PHP session
  is no longer started on every request (`Support\Session`): only for a
  request with the session (or admin remember) cookie, the admin, member
  sign-in routes, unsafe methods, site actions and when a template prints a
  CSRF token (`csrf.name` / `csrf.value` — the `csrf` global is lazy; the
  form still posts back fine). PHP's cache limiter is off.
  - Anonymous pages that used no session: no `Set-Cookie`,
    `Cache-Control: public, max-age=0, must-revalidate`, `Vary: Cookie`,
    `Last-Modified` (newest of the page, every page / collection item the
    render read, templates, site strings, last content-cache flush) and an
    empty `304` on `If-Modified-Since`.
  - Form pages, signed-in visitors (admin, member, pass) and responses that
    set a pass cookie: `Cache-Control: private, no-store`. Other responses
    that used the session and set no header of their own: the same.
  - `'httpCache' => false` in `site/config.php` sends `no-cache` without a
    validator instead.
  - `Guard::class` in the container is now `Middleware\SessionGuard`
    (`tokenPair()`); `Members` and `RoleMiddleware` accept an Auth closure.
    `FileCache::flushedAt()`, `ContentRepository` /
    `CollectionRepository::newestRead()`. Docs: `docs/routing.md`
    ("HTTP caching").

### Upgrade notes
- A layout that prints `{{ csrf.name }}` on every page (e.g. a sign-out
  form) makes every page private; wrap it in `{% if visitor.authenticated %}`.
- Templates showing the time or outside data: set `'httpCache' => false`
  or run `cache:clear` when it changes.

## [0.15.4] - 2026-12-03

### Changed
- **One URL per public page.** A `GET` / `HEAD` page request whose path is
  not the page's canonical form answers a single `301` to it, query kept:
  no trailing slash (except `/`), lower-case slugs (`/GUIDE` → `/guide`,
  tried lower-cased first on every filesystem), no `//`, and on
  multilingual sites the lower-case language prefix plus translated slug
  (`/EN/O-Nas/` → `/en/about-us`, merged with the folder-slug redirect;
  `/en/` → `/en`). Missing and hidden pages stay 404 / 410; `/media`,
  `/thumb`, the admin, site actions, member sign-in routes and plugin
  routes are untouched; `POST` is never redirected. `/page.html` and
  `/index.php` stay 404 (no aliases). New `docs/routing.md`, with example
  nginx / Apache rules for host and HTTPS.
- `Languages::split()` matches the language prefix case-insensitively.
  `LanguageMiddleware` sets `station0.requestPath` (the raw request path).

### Upgrade notes
- Links with a trailing slash or capitals now cost a redirect; templates
  that build URLs with `url(page)` are already canonical.

## [0.15.3] - 2026-12-03

### Added
- **Plugins:** `reservePaths('*.md')` reserves every path with a file
  suffix (`Plugins::isReserved()`); the redirect manager refuses such
  sources, regex rules included. Content targets take an exact form,
  `page:=/path` (that page only; `page:=/` = the home page).
- **SEO plugin:** the `*.md` suffix is reserved; the llms.txt intro can be
  written on the home page (field "AI readers (llms.txt)", per language;
  `llms.intro` is the fallback); an optional `<template>.markdown.twig`
  lays out page fields in a page's Markdown version. In Markdown, a line of
  only `>` (a blank line inside a blockquote) is no longer collapsed as a
  duplicate.

## [0.15.2] - 2026-12-03

### Added
- **SEO plugin: llms.txt and Markdown versions of pages.** `/llms.txt`
  (site name, summary, optional `intro`, sections of
  `- [Title](url): description` from the page tree; options `sections`,
  `newestFirst`, `links`), `/llms-full.txt` (every listed page as Markdown,
  `fullExclude`, `fullLimit`) and `/{path}.md` (home `/index.md`) plus
  `Accept: text/markdown` negotiation, advertised with
  `<link rel="alternate" type="text/markdown">`. Same pages as the sitemap;
  drafts, members-only and noindex pages never listed. Text blocks as stored
  Markdown, other blocks through an optional `markdown.twig` or converted
  from their HTML; all links absolute on `canonicalBase`. `.md` follows the
  page rules (404 / 410, members gate) and never shadows `/media`. Other
  languages under their own H2, or per language with `perLanguage`
  (`/en/llms.txt`). A page that fails to render is logged and skipped.
  Console `seo:llms [--full] [--lang=…]`. Options `llms` (false = off) and
  `markdown`.

## [0.15.1] - 2026-12-03

### Added
- **SEO plugin: structured data (JSON-LD).** One `@graph` script on every
  indexable page (not on noindex, preview, error or variant pages): `WebSite`
  (+ optional `SearchAction`, option `searchUrl`), the publisher as
  `Organization`, `Person` or a `LocalBusiness` type (option
  `organization`: logo, contact, address, geo, opening hours; per-language
  names), `WebPage` with `inLanguage` and `primaryImageOfPage`,
  `BreadcrumbList` from the page tree (non-indexable ancestors skipped).
  Option `schema` maps templates to schema.org types with field mapping
  (`map: {'offers.price': 'price'}`); Article types get headline, dates
  (`Updated` or file mtime), author (`Author:` or a collection item through
  an `options_from: collection:` field) and publisher. Streams are
  `CollectionPage`, `faq` blocks make a `FAQPage`. Multilingual `@id`s per
  translation, optional `workTranslation` links. Extensions: other plugins
  (`Seo\SchemaExtension`), the template variable `seo_schema` and the
  admin-only field `Seo_jsonld` (invalid JSON flagged in the page tree).
  Option `social` also prints `<link rel="me">`. See `docs/seo.md`.

## [0.15.0] - 2026-12-03

### Added
- **SEO plugin (`seo`, bundled, off unless listed in `plugins`).** Head tags
  through `{{ head_tags() }}`: title pattern, meta description (field →
  Summary → page text → site default), robots, absolute canonical,
  `hreflang` + `x-default`, Open Graph and X cards with a 1200×630 share
  image (field → first image → site default), `og:locale`, article dates,
  search console verification. Variant URLs (`utm_*`, filters) are
  `noindex, follow` with the canonical on the page URL; pagination keeps
  its own. Page form sections "Search & sharing" (editor) and "Search –
  advanced" (admin), stored as `Seo_*`. `/sitemap.xml` with only indexable
  pages (live, translated, public, not noindex) and language alternates,
  `lastmod` from `Updated:` or the file. `/robots.txt` with an AI crawler
  policy in two groups (`ai.training`, `ai.search`, per-agent overrides,
  `Content-Signal`), EU TDM reservation (`tdm-reservation`,
  `/.well-known/tdmrep.json`). `indexing: false` / `STATION0_NOINDEX=1` for
  staging (`X-Robots-Tag` on every response). Console `seo:robots`,
  `seo:sitemap`. See `docs/seo.md`.

### Changed
- Plugin page-field section and field labels are translation keys of the
  admin `t` (`Registrar::translations()`), like `adminNav` labels.
- Plugin page fields: a `boolean` that is off is no longer written to front
  matter (missing reads as `false`); translations still store it.

## [0.14.0] - 2026-12-03

### Added
- **Plugin head slot.** `{{ head_tags() }}` is a core Twig function for the
  site layout's `<head>`: it prints what plugins contribute with
  `Registrar::head()` (title, meta and link tags, JSON-LD …) and nothing
  without them, so a layout keeps compiling when a plugin is turned off.
  Contributors get the page, its fields, the status (404 / 410 pages too),
  the request and the template context.
- **Plugin page fields.** `Registrar::pageFields()` adds a section of fields
  to the page edit form, saved with the page in front matter under the
  plugin's prefix (`Seo_description`). Same field types as template page
  fields, per-language editing with `translate: false` for shared values,
  role-limited sections. Read them with `PluginFields::values()` /
  `resolved()`.
- **Reserved plugin paths.** `Registrar::reservePaths()` declares the public
  paths a plugin answers (`/robots.txt`); the redirect manager refuses rules
  from them.

## [0.13.0] - 2026-11-30

### Added
- **Shared block fields across languages.** `translate: false` in a block's
  `schema.yaml` now works like in page fields: on a translation the value
  comes from the default body's block at the same position (same type).
  `list` items with `translate: false` subfields follow the default list, so
  a gallery's photos are shared and only the captions are translated; a
  photo added later appears in every language. Shared values are not stored
  in translation files, and the admin shows them read-only on a translation
  tab. Works for collection item bodies too.
- **`languageDetect`** (opt-in): a first visit of `/` is sent (302, `Vary:
  Accept-Language`) to the home page in the browser's preferred site
  language. Visits from the site itself (the language switcher) are never
  redirected. `Languages::negotiate()` does the matching.
- **Admin helpers for translators:** a "Not translated: <language>" filter
  above the page tree; "Start from the default text" on a translated tab
  (`?from=default`, pages and collection items).
- **`options_from` labels in the admin language:** select options from pages
  and collections are labelled in `admin_locale` when it is a site language.
- **Redirects panel and badges** list the `lang:` rules leading to a page's
  translated URLs too (`/en/company`, with a language tag).

### Changed
- The redirect rules cache format changed (`Compiler::VERSION` 3); it is
  rebuilt automatically.

## [0.12.0] - 2026-11-30

### Added
- **Multilingual collections.** On a multilingual site a collection item can
  have a translation next to it (`item.en.txt`), merged over `item.txt` like
  page translations. `collection()`, `collection_item()` and
  `render_collection_item()` read in the request's language; in the default
  `404` fallback mode untranslated items are left out. Mark shared schema
  fields with `translate: false` (prices, images…); `Sort` is always shared.
  Visibility and computed titles work per language. The admin item form gets
  language tabs (`?lang=en`) and "Delete translation", the item list
  translation badges. Events `collection.item.saved` carry `lang`; deleting a
  translation fires `collection.item.translation.deleted`. PHP:
  `CollectionRepository::in('en')`, `saveTranslation()`, `deleteTranslation()`.
  Sites without `languages` are unchanged.

### Security
- `/media` no longer serves a collection item's translation source
  (`item.en.txt`) or `ITEM.TXT` on case-insensitive file systems, and an
  upload to a collection item can no longer take the name `item.txt`.

## [0.11.1] - 2026-11-27

### Fixed
- **`url()` leaves `/media`, `/thumb` and the admin alone.** In a prefixed
  language `url('/media/x.pdf')` returned `/en/media/x.pdf` (a 404). External
  and relative URLs, `#…` / `?…` and paths that already carry a language
  prefix are returned unchanged too, so editor-entered links can safely go
  through `url()`. `url()` and redirects built by `localize()` (actions,
  members-only access, redirect rules) now share one rule
  (`LanguageMiddleware::localizeTo()`).
- **Untranslated pages under a translated parent.** `url('/blog/categories')`
  in English gave `/en/blog/categories` (served only via a 301) when
  `categories` has no English translation. Ancestors' translated slugs are now
  applied segment by segment: `/en/clanky-co/categories`.

## [0.11.0] - 2026-11-27

### Added
- **Multilingual pages.** Add `'languages' => ['cs' => […], 'en' => […]]` to
  `site/config.php`. The first language is the default and has no URL
  prefix. The others are served under `/en/…` from the same content tree.
  A translation is a file next to the page (`page.en.txt`). It holds the
  translated title, fields and body, and anything it leaves out falls back
  to the default file. Assets and sub-pages are shared. Page fields marked
  `translate: false` (price, image) keep one value for every language.
  Status and publish dates can differ per translation. By default an
  untranslated page returns 404 in that language;
  `'languageFallback' => 'content'` serves the default text instead.
- Twig: `lang` and `languages` globals, plus the `url(page)`,
  `translations(page)` (language switcher, `hreflang`) and `t('key')`
  functions. `t()` reads site strings from `site/lang/<lang>.yaml`. Listings
  (`nav_pages()`, `child_pages()`, `page()`) return pages in the current language.
- Admin: language tabs on the page edit form, translation badges in the page
  tree, and a "Delete translation" button.
- **Translated slugs.** `Slug: about-us` in `o-nas/page.en.txt` serves the
  English page at `/en/about-us`. Set it on the translation tab. The folder
  slug (`/en/o-nas`) answers `301` to it, and `url()`, the language switcher
  and the nav helpers link to it. The folder path stays the page's identity
  for `page()`, access rules and media.
- Redirect rules apply in every language and keep the visitor's language
  prefix on local targets, with translated slugs. `lang: en` scopes a rule
  to one language. Renaming a translated slug adds such a rule automatically,
  and the 404 log keeps the language prefix of each miss.
- `thumbs:warm` fetches every page in every language.

Sites without `languages` are unchanged. See `docs/multilingual.md`.

### Security
- **SVG uploads are sanitized.** Page and collection uploads of an SVG are
  cleaned before they are stored: scripts, `on*` event handlers,
  `<foreignObject>` / `<iframe>` / `<embed>` / `<object>`, editor metadata in
  other namespaces, links that are not a `#fragment` or a raster
  `data:image/…`, external `url()` / `@import` in CSS, and animations that
  rewrite a link or a handler are removed. A file that is not a valid SVG
  (e.g. HTML named `.svg`), or that declares entities in a DOCTYPE, is
  rejected with an error in the admin. Clean files are stored unchanged.
  Until now `/media` was the only protection, so a stored script could run
  wherever the raw file was opened.
- **`assets:sanitize-svg [--dry-run]`** cleans SVGs that were stored earlier
  (pages and collections) and lists files it cannot use.

### Changed
- **SVGs open in the browser.** A direct link to `/media/…/x.svg` shows the
  image instead of downloading it. It is still served under the sandbox CSP
  (now with `img-src data:`, so embedded raster images show).

## [0.10.3] - 2026-10-27

### Added
- **`markdown` Twig filter** for block templates and page templates
  (`{{ block.body|markdown }}`). It works like a text block: the same
  CommonMark converter (raw HTML escaped), page-local images resolved to
  `/media/…` and thumbnails. Images resolve against the page being
  rendered; pass a page, collection item or URL path to resolve against
  another one (`{{ item.extra.intro|markdown(item) }}`). `markdown_to_html`
  is an alias, so the skeleton's `text` template no longer breaks when
  copied (#27).

### Fixed
- **Broken block templates are logged.** A block whose template throws
  still renders as `<!-- block:<type> render error -->`, but the error now
  goes to `app.log` with the page path, and with `debug` on the message is
  shown in the comment.

## [0.10.2] - 2026-10-27

### Added
- **Redirects: a 404 log you can work through.** The log at
  `/admin/redirects/404` now has:
  - **Filters:** path contains, referrer contains (`-` = no referrer),
    minimum hits, seen in the last 24 h / 7 / 30 / 90 days.
  - **Sortable columns** (path, hits, first seen, last seen) and paging
    (100 per page). It also shows the first-seen date.
  - **A suggested target** per path: a live page with the same last segment
    (`/old/hello-world` → `/blog/hello-world`, `.html` stripped), else a page
    a few typos away, else the nearest live parent. It never suggests the
    homepage. **Redirect** creates the 301 in one click; **Create redirect**
    opens the form with both fields filled. Either way you return to the log
    with your filters kept.
  - **Bulk ignore / show again** for the checked rows.
  - **Resolved paths are dropped.** Opening the log removes the paths that a
    rule or a live page now answers, wherever the rule came from (admin,
    YAML, console, automatic).

## [0.10.1] - 2026-10-26

### Added
- **Redirect manager**, the first bundled plugin. Turn it on with
  `'plugins' => ['redirects' => []]`.
  - **Automatic redirects.** Renaming a page's slug or moving it in the
    Structure tree adds one 301 rule for the whole subtree
    (`/old/{path*}` → `/new/{path}`). Its media files follow too. Chains are
    flattened, and renaming a page back removes the rule.
  - **Rules** in `site/content/_redirects.yaml`: exact paths, patterns
    (`{name}` = one segment, `{name*}` = several segments), anchored regexes
    with `$1`, `410 Gone`, and `force` rules that apply even over an
    existing page. Options per rule: case-insensitive matching, dropping the
    query string, and hit counting.
  - **Cost.** Rules are consulted only on the 404/410 path. They are compiled
    to `writable/cache/redirects.php`: exact rules are a hash lookup, and all
    patterns share one `(*MARK)` regex. The force middleware exists only
    while force rules do.
  - **Validation.** Captures never reach the host of a target, so the rules
    can't be used as an open redirect. Sources under the admin path,
    `/thumb`, the member sign-in path or a site action are rejected, and so
    are bad regexes and redirect loops.
  - **404 log** (`station0_404`). It ignores noise globs, stores paths
    without their query string, and keeps a capped number of rows.
  - **Admin.** A Redirects tab with the rule list, a form, "Test a URL" and
    the 404 log with "Create redirect". Each page's edit form gets a
    Redirects panel listing the old URLs that lead to it, with "Add old
    URL". The Structure tree shows a badge with the number of redirects.
    Editors manage exact rules; patterns, regexes and force rules need an
    admin.
  - **Console:** `redirects:list`, `redirects:test`, `redirects:add`,
    `redirects:import` (CSV), `redirects:compile` and `redirects:404`.
  - See `docs/redirects.md`.

## [0.10.0] - 2026-10-26

### Added
- **Computed collection titles.** `_collection.yaml` can build an item's
  title from its fields: `title: "{name} {surname}"`, or
  `title: {from: "{brand} – {model}", input: editable}`. Literal text
  between placeholders is kept, and separators left by an empty field are
  cleaned up. The title input is `readonly` (the default: filled
  automatically), `hidden`, or `editable`. In editable mode a typed title is
  kept as an override; the item follows the fields again once the title is
  cleared or the "Use built title" button is used. The title is stored in
  `Title:` on save, also for items saved by tasks, so templates, lists and
  hooks are unchanged. New console command `collections:retitle` updates
  existing items. Select `option_label` uses the same placeholder rules.
- **Plugins (experimental).** Optional features can be enabled per site in
  `site/config.php` under `'plugins' => [...]`. A short name loads a plugin
  bundled with station0 (`src/Plugin/<Name>`), and a class name loads one
  from a Composer package. A plugin that is not listed is never loaded, so
  a site without plugins runs as before. A plugin implements
  `Station0\Plugin\Plugin` (`name()`, `register(Registrar)`) and can declare
  services, public and admin routes, middleware that is added only when it
  is needed, content event listeners, 404/410 resolvers, Twig functions,
  filters, globals and templates, admin menu tabs, console commands, SQLite
  migrations (`station0_migrations`) and admin translations. It can also add
  **panels** to the page and collection-item edit forms and **badges** to
  their list rows. A plugin that fails to load is logged and skipped, and the
  site keeps running. New console command `plugins:list`. See
  `docs/plugins.md`.
- **Content events dispatcher** `Station0\Support\Events`. The admin's
  `page.*` and `collection.item.*` events now go through it. Site task hooks
  (`TaskHooks`) are one listener of it and plugins can be others. Event names,
  payloads and the hook behavior are unchanged.

### Changed
- The admin `PageController` and `CollectionController` take an
  `?Events` dispatcher where they took `?TaskHooks`.
- `RoleMiddleware` always lets the `admin` role through, so a route that
  needs `editor` also works for admins. Core routes only check `admin`, so
  they behave as before.

### Security
- **Admin pages could be framed by another site (clickjacking).** Every
  response under the admin path, including login, setup, error pages and
  admin assets, now sends `X-Frame-Options: DENY`,
  `Content-Security-Policy: frame-ancestors 'none'`,
  `Referrer-Policy: same-origin` and `X-Content-Type-Options: nosniff`
  (`SecurityHeadersMiddleware`). Public routes are unchanged. They stay up
  to the site or the web server.

### Fixed
- **A crafted POST could give a page a child-only template.** Templates
  listed only in some page's `AllowedChildTemplates` are hidden from the
  template select, but the server still accepted them anywhere. Saving a
  page now keeps such a template only under a parent that lists it; elsewhere
  it falls back (`page` for a new page, the current template on edit), as
  for an unknown template. Correctly placed child pages save as before.
  New `ContentRepository::templateAllowedUnder()`.

## [0.9.3] - 2026-10-22

### Fixed
- **A `.txt` upload could replace a page's content.** The content file was
  the first `*.txt` in the page folder, so an uploaded `a.txt` beside
  `page.txt` became the page: it rendered the upload, switched template, and
  the real `page.txt` (front matter included) could be downloaded through
  `/media`. Pages, the homepage included, now reject `.txt` uploads (use
  `.md` or `.pdf`); collection items still accept them. When a page folder
  already holds several `.txt` files, the one named after a template wins,
  then `page.txt`, and `app.log` gets a warning naming the folder.
  `ContentRepository` takes the templates dir and a logger as optional
  constructor arguments for this.

## [0.9.2] - 2026-10-22

### Changed
- The required PHP version is now `^8.4.1` (was `^8.2`). Nothing new is
  needed at runtime: `symfony/yaml` 8 already required PHP 8.4.1, so
  installing on 8.2 or 8.3 already failed. It failed while Composer resolved
  dependencies; now station0 reports the requirement itself. README and
  CLAUDE.md say the same.

## [0.9.1] - 2026-10-22

### Security
- **Uploads could keep a disallowed extension.** A document upload was
  accepted when *either* its extension or its sniffed MIME type was on the
  allow-list, and the client extension was kept on disk — so a `%PDF-` or
  plain-text file named `shell.php` was stored as `shell.php` in the page
  (or collection item) folder. Only admins / editors can upload, but on hosts
  that serve the project root it was code execution. The extension must now
  be on the document allow-list (`MediaService::DOCUMENT_EXT`).
- **`..` in page paths escaped the pages tree.** `ContentRepository::find()`
  used URL segments as directory names, and Slim URL-decodes `%2e%2e`, so
  `GET /%2e%2e` could render a `.txt` file above `site/content/pages/`, and
  `POST /admin/pages/%2e%2e/delete` could delete a file there together with
  every other file in its folder. `find()` now rejects `.`, `..`, backslashes
  and control bytes (which also turns a NUL byte from a 500 into a 404).
- Dependency floors raised past published advisories: `twig/twig` ^3.27
  (code injection via `{% use %}` / `_self` macro names, sandbox bypasses),
  `league/commonmark` ^2.10.4 (GFM table DoS and other parser DoS),
  `symfony/yaml` ^8.1.6 (recursion / alias-expansion crashes),
  `slim/slim` ^4.15.3 (reflected XSS in `HtmlErrorRenderer`).
  Sites should run `composer update` to pick them up.

## [0.9.0] - 2026-10-09

### Added
- **Page visibility model** (see `docs/visibility.md`). Two independent axes:
  - Publication: `Status: draft | published | archived`, `PublishAt` (published
    page is scheduled until then), `ExpireAt` (published page expires then).
    Archived and expired pages answer **410 Gone** (`410.twig` when the site
    has one, else `404.twig` with status 410); draft / scheduled stay 404.
  - Listing: `Listing: listed | nav-hidden | unlisted`. Nav-hidden pages
    stay in `child_pages()` but leave menus; unlisted pages are reachable
    by URL (and `page()`) only.
- **Parent inheritance.** A page is live only when all its ancestors are;
  the homepage is not an ancestor. `Cascade: false` on a parent hides only
  the parent itself (e.g. a blog index taken down while posts stay live).
- `nav_pages(path = '/')` Twig function for menus and submenus;
  `child_pages(path, includeUnlisted = false)` gained its second argument.
- Twig: `page.status`, `page.state`, `page.isLive`, `page.inNav`,
  `page.isListed`, `page.listing`, `page.publishAt`, `page.expireAt`.
- **Preview for editors.** A signed-in admin / editor sees non-live pages
  with a "not public" bar (private, no-store, noindex); templates get a
  `preview` flag.
- **Time-aware cache.** `VisibilityHorizon` flushes cached HTML when the
  next PublishAt / ExpireAt passes, so listings rendered inside blocks
  never lag behind a schedule.
- Site `timezone` config (`site/config.php`), used for all front-matter
  datetimes; missing = PHP default.
- Collection items: `Status`, `PublishAt`, `ExpireAt`.
- Admin: Visibility fieldset (status, publish / expire at, listing, display
  date, cascade) for pages, status + schedule for collection items;
  validation that ExpireAt is after PublishAt; state badges in the page
  tree, stream records and item lists (published / scheduled / expired /
  archived / draft / hidden by parent, not in menu / unlisted); en + cs.
- `page.saved` / `page.deleted` hook payloads carry `status`.
- **Members-only access.** New `access` section in `site/config.php`:
  `mode: members` gates every public page (anonymous visitors are redirected
  to `access.redirect`) and — unless `media: false` — `/media` + `/thumb`
  (403). `public` lists always-public paths (`*` = prefix). A page can
  override it with `Access: public|members` in its front matter, inherited by
  its sub-pages — also to gate just a section of a public site. Media follow
  their page. For anonymous visitors `top_level_pages()`, `nav_pages()`,
  `child_pages()` and `page()` leave out members-only pages
  (`includeGated=true` keeps them for teasers). Gated responses are sent
  `private` (never cached publicly). With `thumbs.static`, thumbnails of
  members-only media are not written to `public/thumb/` — neither by the app
  nor by `console thumbs:warm` — but served through PHP (run `thumbs:clear`
  after gating a section that already had static thumbnails). Default `mode: public` changes nothing.
- **Visitors and passes.** `Visitor` service + `visitor` Twig global
  (`authenticated`, `guest`, `member`, `staff`, `label`, `email`,
  `expiresAt`, `meta`…). A guest pass (`grantPass()`) lets a browser in for a
  fixed time without an account; a member sign-in (`signInMember()`) lasts
  for the browser session or, remembered, `access.rememberDays` (sliding).
  Tokens live in the `station0_passes` table (hashed); an admin/editor signed
  into the admin counts as a member on the site.
- **`member` role** and **public member sign-in** at `access.loginPath`:
  e-mail + password (+ remember), one-time sign-in links by e-mail
  (`/link`), set a new password (`/password`), sign out (`/logout`). The page
  is the site's `login.twig` (fallback: a minimal built-in page); the e-mail
  can be customised with `emails/login-link.twig`.
- **Site actions** (`site/actions/*.php`): the site's own request handlers
  (form posts, small endpoints) on static paths, CSRF-protected, optionally
  members-only. The handler gets an `ActionContext` (input, session-backed
  state + flash, visitor, members, rate limiter, collections, mail, redirect /
  render / json). Templates read the state with `action_state('<name>')`.
- `RateLimiter` (fixed window + lockout, table `station0_throttle`), used by
  the member sign-in and available to actions.
- Users list: filter by role.

### Changed
- `PublishedAt` is the date shown to readers. It still schedules a page
  while `PublishAt` is absent (unchanged behavior for existing content);
  the admin moves such a schedule into `PublishAt` on the next save.
- Saving writes `Status:` plus a `Published:` mirror (true only for
  `published`), so older versions never expose drafts / archived pages.
- `top_level_pages()` skips nav-hidden and unlisted pages; `child_pages()`
  skips unlisted ones.
- `collection_item()` returns live items only, like `collection()`
  (it used to return drafts too).
- Stream counters in the admin count non-live records, not just drafts.
- `Page::$published` / `CollectionItem::$published` became `$status`;
  reading or writing `->published` (PHP and Twig) still works.
- The admin is limited to `admin.roles` (default `admin`, `editor`): other
  accounts (members) are refused at the admin login and get 403 inside.
  Previewing non-live pages is limited to the same roles.

### Notes
- `status`, `publishAt`, `expireAt`, `listing`, `cascade` and `access` are
  reserved page-field names now. A collection schema field with one of the first
  three names keeps working; that collection's visibility then uses
  `Published`.

## [0.8.2] - 2026-09-27

### Added
- **Page groups.** `Group: Downloads` in a page's front matter gives that page
  and its subtree an own admin menu tab, like `group:` does for collections.
  The tab shows the subtree (drag & drop as in Structure; streams with all
  their records); the pages also stay in the Structure tree, marked with a
  group badge. A page belongs to its nearest grouped ancestor-or-self. Page
  forms keep the group's tab highlighted and "Cancel" / delete return to it.
- Pages and collections share group ids, so one tab can hold both (e.g. the
  `/shop` subtree and the `products` collection).

### Changed
- Central group settings moved to `site/content/_groups.yaml`; the old
  `site/content/collections/_groups.yaml` is still read (the new file wins
  per group id).
- Group tabs live at `/admin/groups/{id}`; `/admin/collection-groups/{id}`
  redirects there.
- The Streams tab lists only ungrouped streams (grouped ones live in their
  group's tab) and disappears when none are left.
- `CollectionGroups` is now `NavGroups` (`groupOf()` → `groupOfCollection()`,
  new `groupOfPage()`); the `collection_groups()` Twig function is now
  `nav_groups()`.
- `group` is a reserved page-field name (it is the page's menu group). A page
  field named `group` in a template manifest is now dropped.

## [0.8.1] - 2026-09-25

### Fixed
- `bin/console` crashed on a fresh project without `writable/db.sqlite`
  ("Undefined variable $projectRoot", then a `PDO::exec()` TypeError), so
  every console command failed before the first admin setup. It now creates
  the database.
- An empty `writable/db.sqlite` (left behind by that crash) is treated as a
  new database by both the console and the web app, so the schema gets
  loaded instead of failing with a missing `users` table.

## [0.8.0] - 2026-09-25

### Added
- **Site tasks.** The site's own scripts (imports, syncs, exports…) as PHP
  files in `site/tasks/`, runnable from the console (`task:list`,
  `task:run <name> --param=value`) and from the admin (new "Tasks" tab:
  parameter form incl. file upload, live output, run history). Per-task
  `roles`, typed `params` (`text`, `textarea`, `number`, `boolean`, `select`,
  `file`), `confirm`, `timeout`; one run at a time; cache flush after
  success; run records and log in `writable/logs/tasks/`.
- **Background runs.** Admin and hook runs start in the background — a
  detached `console task:worker` process, else `fastcgi_finish_request`, else
  inline (`tasks.runner` / `tasks.php` in `site/config.php`). The run page
  streams the output while it runs.
- **Hooks.** A task with `on: ['page.saved:/blog', 'collection.item.*:products', …]`
  runs on content events (`page.saved`, `page.moved`, `page.deleted`,
  `collection.item.saved`, `collection.item.deleted`) and gets the event
  payload via `$task->event()`.
- `CollectionRepository::save()` stores a new item without `filePath` at
  `<collection>/<slug>/item.txt`.

## [0.7.8] - 2026-09-25

### Added
- **Image thumbnails.** New Twig filters `|thumb(width, height = 0, fit)` and
  `|thumb_srcset([widths])` return signed `/thumb/...` URLs; the resized copy
  is generated with GD on first request and cached in `writable/cache/thumbs/`.
  Never upscales; SVG, GIF, external and non-media URLs pass through unchanged.
  `fit: 'cover'` crops to fill the box. EXIF rotation is applied (`ext-exif`).
- WebP output: `|thumb(600, format='webp')`, or `thumbs.format: 'webp'` in
  `site/config.php` for all thumbnails.
- Static thumbnails: with `thumbs.static: true` they are written to
  `public/thumb/…` (their own URL path), so the web server serves them without
  PHP after the first request.
- Console commands `thumbs:warm [baseUrl]` and `thumbs:clear`.
- The admin editor shows small previews in image lists and collection forms
  instead of the full-size originals; upload responses carry a `thumb` URL.

### Changed
- Markdown images in text blocks are served as thumbnails (max 1200 px wide,
  2x `srcset`, `loading="lazy"`). Set `thumbs.markdown` to another width, or
  `0` to keep the originals.

## [0.7.7] - 2026-09-25

### Fixed
- **Decimal numbers in collection items.** The `number` input in the
  collection item form had no `step`, so browsers rejected values like
  `96.1` on submit. Number inputs now default to `step="any"` everywhere.
- A `number` field whose stored value uses a decimal comma (`96,1`, e.g.
  after switching a `text` field to `number`) is shown as `96.1` instead of
  an empty input.

### Added
- Optional `step` key on `number` fields (block, page and collection
  schemas), alongside `min` / `max`.

## [0.7.6] - 2026-09-25

### Added
- **Page references in selects.** `options_from: pages` offers published
  pages (`pages:/blog` = descendants of `/blog`, optional `template:` filter,
  string or list). The stored value is the page's URL path; the new `page()`
  Twig function returns the live page or `null`. Label/sort/group fields:
  `title`, `slug`, `path`, `template`, `sort`, `date`, `parent`,
  `parent_title` and the page's own fields.
- **Editor-chosen collection.** `options_from: collections` (or
  `collections:a,b`) offers the items of several collections, one
  `<optgroup>` per collection; the stored value is `<collection>/<slug>`.
- `collection_item()` accepts a single `"<collection>/<slug>"` argument.
- Unit tests for both sources.

### Changed
- `FieldOptions` resolves every data source into one record shape, so
  `sort_by`, `group_by` and `option_label` behave the same for all of them.

## [0.7.5] - 2026-09-25

### Added
- **Page fields.** A template's `<template>.blocks.yaml` manifest can declare
  `fields:` (same schema format as block schemas: `text`, `textarea`, `image`,
  `file`, `number`, `select`, `boolean`, `color`, `list` with `item:`). They are
  edited in a "Page fields" panel above the page builder, stored in the page's
  front matter and exposed to the public template as typed, asset-resolved
  `fields` (plus a `page_fields(page)` Twig function for other pages).
- `blocks: false` in the manifest hides the page builder — a fields-only
  template. Fields and the builder combine freely.
- `Station0\Service\PageFields`, `Station0\Support\FrontMatter`,
  `Station0\Support\FieldSchema`, `MediaService::resolveFieldRefs()`; unit
  tests included.
- Block schemas now render `number` and `color` fields in the editor (they
  were previously skipped, so their values were lost on save).

### Changed
- Front matter supports YAML block values: a multi-line string is written as
  a literal block (`Key: |`) and arrays as indented YAML. Single-line values
  are unchanged and still read verbatim. Shared by pages and collection items.
- Block field inputs live in the shared `admin/templates/pages/_fields.twig`
  partial. A block field explicitly saved empty no longer reverts to its
  schema default in the editor.

### Fixed
- A collection `textarea` value containing line breaks corrupted the item
  file (only its first line survived).

## [0.7.4] - 2026-09-24

### Fixed
- `bin/console` failed with a symlinked dev install (path repository): it
  resolved the project root from the library's real path and required a
  non-existent `vendor/autoload.php`. It now mirrors
  `Bootstrap::findProjectRoot()` and walks up from the working directory.
- The item list page title of a grouped collection named the generic
  "Collections" section instead of its group.

## [0.7.3] - 2026-09-24

### Added
- **Collection groups.** `group: <Name>` in a collection's `_collection.yaml`
  moves it from the generic "Collections" tab into its own admin menu tab
  (`/admin/collection-groups/{id}`; a single-collection group links straight
  to its items). Optional `site/content/collections/_groups.yaml` sets
  per-group `label`, `icon` and `roles` (admins always have access; enforced
  on every collection route and the upload endpoint) and the tab order.
- `Station0\Service\CollectionGroups`, `collection_groups()` admin Twig
  function, `CollectionRepository::names()`; unit tests included.

## [0.7.2] - 2026-09-24

### Added
- **Select options from a collection.** A `select` field (block schemas, list
  item fields and collection schemas) can declare `options_from: collection:<name>`
  to offer one option per published collection item (value = item slug).
  Optional `group_by` (item field rendered as `<optgroup>`), `sort_by`
  (`-field` for descending; numeric-aware, decimal comma accepted),
  `option_label` template (`{title}`, `{slug}`, `{<field>}`) and `placeholder`.
- Static select `options` accept `{value: label}` maps and
  `[{value, label, group}]` entries besides the plain string list.
- `select` fields inside `list` items are now rendered as selects (previously
  they fell back to a text input).
- `Station0\Service\FieldOptions` resolves select options; unit tests included.

### Changed
- A stored select value that is no longer among the options is shown as a
  "(not found)" option instead of being silently replaced on save.
- Selects backed by a data source or declaring `placeholder` start empty
  instead of pre-selecting the first option.

## [0.7.1] - 2026-06-18

### Added
- **Per-template block restrictions.** A template can now declare which block
  types its pages may use and which blocks a new page starts with, via an
  optional sibling manifest `site/templates/<template>.blocks.yaml`:
  - `allowedBlocks: [...]` restricts the "+ Add block" palette to the listed
    types, in declared order. No declaration ⇒ all blocks (unchanged).
  - `defaultBlocks: [...]` pre-inserts those blocks into a **new** page of the
    template, each using its schema default field values. No declaration ⇒ a
    single empty `text` block (unchanged).
  - The two compose; pre-seeded blocks must be a subset of the allow-list.
    Unknown block names are ignored; an allow-list that filters empty falls
    back to the full palette rather than rendering an empty one.

  This is the block-level analogue of a page's `AllowedChildTemplates`
  (which restricts which child *templates* a page accepts).
- `Station0\Service\TemplateBlocks` resolves and caches the manifest per template.
- `BlockRegistry::defaults()` builds a seeded block from a block schema's default
  field values (shares per-field default logic with `snippet()`).
- PHPUnit test infrastructure (`phpunit.xml`, `composer test`) plus unit tests
  covering the allow-list, pre-seeding, and `BlockRegistry::defaults()`.

### Notes
- Backward compatible: templates without a manifest behave exactly as before.
- The new-page palette is server-rendered for the template the form opens with;
  switching the template `<select>` does not re-fetch it.

## [0.7.0] - 2026-06-13

### Security
- Fix path traversal in collection uploads (`MediaService` sanitizes
  `collectionName`/`itemSlug` and asserts containment in `collectionsDir`).
- Sanitize route-supplied collection `{name}`/`{slug}`.
- Escape raw HTML and drop unsafe links in CommonMark.
- Serve SVG with sandbox CSP + attachment disposition.
- Stop leaking exception text on setup; log instead.
- Block deleting your own account or the last admin.

### Changed
- **BREAKING:** Markdown raw HTML in text blocks is now escaped and
  `javascript:`/`data:` links are dropped. Audit existing page content that
  relied on inline HTML.
- Full i18n of controller messages (en/cs); removed dead code.

[0.68.8]: https://github.com/lexislav/station0/compare/v0.68.7...v0.68.8
[0.68.7]: https://github.com/lexislav/station0/compare/v0.68.6...v0.68.7
[0.68.6]: https://github.com/lexislav/station0/compare/v0.68.5...v0.68.6
[0.68.5]: https://github.com/lexislav/station0/compare/v0.68.4...v0.68.5
[0.68.4]: https://github.com/lexislav/station0/compare/v0.68.3...v0.68.4
[0.68.3]: https://github.com/lexislav/station0/compare/v0.68.2...v0.68.3
[0.68.2]: https://github.com/lexislav/station0/compare/v0.68.1...v0.68.2
[0.68.1]: https://github.com/lexislav/station0/compare/v0.68.0...v0.68.1
[0.68.0]: https://github.com/lexislav/station0/compare/v0.67.1...v0.68.0
[0.67.1]: https://github.com/lexislav/station0/compare/v0.67.0...v0.67.1
[0.67.0]: https://github.com/lexislav/station0/compare/v0.66.1...v0.67.0
[0.66.1]: https://github.com/lexislav/station0/compare/v0.66.0...v0.66.1
[0.66.0]: https://github.com/lexislav/station0/compare/v0.65.0...v0.66.0
[0.65.0]: https://github.com/lexislav/station0/compare/v0.64.1...v0.65.0
[0.64.1]: https://github.com/lexislav/station0/compare/v0.64.0...v0.64.1
[0.64.0]: https://github.com/lexislav/station0/compare/v0.63.1...v0.64.0
[0.63.1]: https://github.com/lexislav/station0/compare/v0.63.0...v0.63.1
[0.63.0]: https://github.com/lexislav/station0/compare/v0.62.0...v0.63.0
[0.62.0]: https://github.com/lexislav/station0/compare/v0.61.0...v0.62.0
[0.61.0]: https://github.com/lexislav/station0/compare/v0.60.19...v0.61.0
[0.60.19]: https://github.com/lexislav/station0/compare/v0.60.18...v0.60.19
[0.60.18]: https://github.com/lexislav/station0/compare/v0.60.17...v0.60.18
[0.60.17]: https://github.com/lexislav/station0/compare/v0.60.16...v0.60.17
[0.60.16]: https://github.com/lexislav/station0/compare/v0.60.15...v0.60.16
[0.60.15]: https://github.com/lexislav/station0/compare/v0.60.14...v0.60.15
[0.60.14]: https://github.com/lexislav/station0/compare/v0.60.13...v0.60.14
[0.60.13]: https://github.com/lexislav/station0/compare/v0.60.12...v0.60.13
[0.60.12]: https://github.com/lexislav/station0/compare/v0.60.11...v0.60.12
[0.60.11]: https://github.com/lexislav/station0/compare/v0.60.10...v0.60.11
[0.60.10]: https://github.com/lexislav/station0/compare/v0.60.9...v0.60.10
[0.60.9]: https://github.com/lexislav/station0/compare/v0.60.8...v0.60.9
[0.60.8]: https://github.com/lexislav/station0/compare/v0.60.7...v0.60.8
[0.60.7]: https://github.com/lexislav/station0/compare/v0.60.6...v0.60.7
[0.60.6]: https://github.com/lexislav/station0/compare/v0.60.5...v0.60.6
[0.60.5]: https://github.com/lexislav/station0/compare/v0.60.4...v0.60.5
[0.60.4]: https://github.com/lexislav/station0/compare/v0.60.3...v0.60.4
[0.60.3]: https://github.com/lexislav/station0/compare/v0.60.2...v0.60.3
[0.60.2]: https://github.com/lexislav/station0/compare/v0.60.1...v0.60.2
[0.60.1]: https://github.com/lexislav/station0/compare/v0.60.0...v0.60.1
[0.60.0]: https://github.com/lexislav/station0/compare/v0.59.0...v0.60.0
[0.59.0]: https://github.com/lexislav/station0/compare/v0.58.0...v0.59.0
[0.58.0]: https://github.com/lexislav/station0/compare/v0.57.0...v0.58.0
[0.57.0]: https://github.com/lexislav/station0/compare/v0.56.0...v0.57.0
[0.56.0]: https://github.com/lexislav/station0/compare/v0.55.0...v0.56.0
[0.55.0]: https://github.com/lexislav/station0/compare/v0.54.0...v0.55.0
[0.54.0]: https://github.com/lexislav/station0/compare/v0.53.0...v0.54.0
[0.53.0]: https://github.com/lexislav/station0/compare/v0.52.0...v0.53.0
[0.52.0]: https://github.com/lexislav/station0/compare/v0.51.0...v0.52.0
[0.51.0]: https://github.com/lexislav/station0/compare/v0.50.0...v0.51.0
[0.50.0]: https://github.com/lexislav/station0/compare/v0.49.0...v0.50.0
[0.49.0]: https://github.com/lexislav/station0/compare/v0.48.0...v0.49.0
[0.48.0]: https://github.com/lexislav/station0/compare/v0.47.0...v0.48.0
[0.47.0]: https://github.com/lexislav/station0/compare/v0.46.0...v0.47.0
[0.46.0]: https://github.com/lexislav/station0/compare/v0.45.1...v0.46.0
[0.45.1]: https://github.com/lexislav/station0/compare/v0.45.0...v0.45.1
[0.45.0]: https://github.com/lexislav/station0/compare/v0.44.3...v0.45.0
[0.44.3]: https://github.com/lexislav/station0/compare/v0.44.2...v0.44.3
[0.44.2]: https://github.com/lexislav/station0/compare/v0.44.1...v0.44.2
[0.44.1]: https://github.com/lexislav/station0/compare/v0.44.0...v0.44.1
[0.44.0]: https://github.com/lexislav/station0/compare/v0.43.2...v0.44.0
[0.43.2]: https://github.com/lexislav/station0/compare/v0.43.1...v0.43.2
[0.43.1]: https://github.com/lexislav/station0/compare/v0.43.0...v0.43.1
[0.43.0]: https://github.com/lexislav/station0/compare/v0.42.1...v0.43.0
[0.42.1]: https://github.com/lexislav/station0/compare/v0.42.0...v0.42.1
[0.42.0]: https://github.com/lexislav/station0/compare/v0.41.2...v0.42.0
[0.41.2]: https://github.com/lexislav/station0/compare/v0.41.1...v0.41.2
[0.41.1]: https://github.com/lexislav/station0/compare/v0.41.0...v0.41.1
[0.41.0]: https://github.com/lexislav/station0/compare/v0.40.0...v0.41.0
[0.40.0]: https://github.com/lexislav/station0/compare/v0.39.0...v0.40.0
[0.39.0]: https://github.com/lexislav/station0/compare/v0.38.1...v0.39.0
[0.38.1]: https://github.com/lexislav/station0/compare/v0.38.0...v0.38.1
[0.38.0]: https://github.com/lexislav/station0/compare/v0.37.0...v0.38.0
[0.37.0]: https://github.com/lexislav/station0/compare/v0.36.0...v0.37.0
[0.36.0]: https://github.com/lexislav/station0/compare/v0.35.0...v0.36.0
[0.35.0]: https://github.com/lexislav/station0/compare/v0.34.3...v0.35.0
[0.34.3]: https://github.com/lexislav/station0/compare/v0.34.2...v0.34.3
[0.34.2]: https://github.com/lexislav/station0/compare/v0.34.1...v0.34.2
[0.34.1]: https://github.com/lexislav/station0/compare/v0.34.0...v0.34.1
[0.34.0]: https://github.com/lexislav/station0/compare/v0.33.4...v0.34.0
[0.33.4]: https://github.com/lexislav/station0/compare/v0.33.3...v0.33.4
[0.33.3]: https://github.com/lexislav/station0/compare/v0.33.2...v0.33.3
[0.33.2]: https://github.com/lexislav/station0/compare/v0.33.1...v0.33.2
[0.33.1]: https://github.com/lexislav/station0/compare/v0.33.0...v0.33.1
[0.33.0]: https://github.com/lexislav/station0/compare/v0.32.0...v0.33.0
[0.32.0]: https://github.com/lexislav/station0/compare/v0.31.0...v0.32.0
[0.31.0]: https://github.com/lexislav/station0/compare/v0.30.0...v0.31.0
[0.30.0]: https://github.com/lexislav/station0/compare/v0.29.0...v0.30.0
[0.29.0]: https://github.com/lexislav/station0/compare/v0.28.2...v0.29.0
[0.28.2]: https://github.com/lexislav/station0/compare/v0.28.1...v0.28.2
[0.28.1]: https://github.com/lexislav/station0/compare/v0.28.0...v0.28.1
[0.28.0]: https://github.com/lexislav/station0/compare/v0.27.0...v0.28.0
[0.27.0]: https://github.com/lexislav/station0/compare/v0.26.3...v0.27.0
[0.26.3]: https://github.com/lexislav/station0/compare/v0.26.2...v0.26.3
[0.26.2]: https://github.com/lexislav/station0/compare/v0.26.1...v0.26.2
[0.26.1]: https://github.com/lexislav/station0/compare/v0.26.0...v0.26.1
[0.26.0]: https://github.com/lexislav/station0/compare/v0.25.3...v0.26.0
[0.25.3]: https://github.com/lexislav/station0/compare/v0.25.2...v0.25.3
[0.25.2]: https://github.com/lexislav/station0/compare/v0.25.1...v0.25.2
[0.25.1]: https://github.com/lexislav/station0/compare/v0.25.0...v0.25.1
[0.25.0]: https://github.com/lexislav/station0/compare/v0.24.0...v0.25.0
[0.24.0]: https://github.com/lexislav/station0/compare/v0.23.1...v0.24.0
[0.23.1]: https://github.com/lexislav/station0/compare/v0.23.0...v0.23.1
[0.23.0]: https://github.com/lexislav/station0/compare/v0.22.0...v0.23.0
[0.22.0]: https://github.com/lexislav/station0/compare/v0.21.0...v0.22.0
[0.21.0]: https://github.com/lexislav/station0/compare/v0.20.0...v0.21.0
[0.20.0]: https://github.com/lexislav/station0/compare/v0.19.4...v0.20.0
[0.19.4]: https://github.com/lexislav/station0/compare/v0.19.3...v0.19.4
[0.19.3]: https://github.com/lexislav/station0/compare/v0.19.2...v0.19.3
[0.19.2]: https://github.com/lexislav/station0/compare/v0.19.1...v0.19.2
[0.19.1]: https://github.com/lexislav/station0/compare/v0.19.0...v0.19.1
[0.19.0]: https://github.com/lexislav/station0/compare/v0.18.3...v0.19.0
[0.18.3]: https://github.com/lexislav/station0/compare/v0.18.2...v0.18.3
[0.18.2]: https://github.com/lexislav/station0/compare/v0.18.1...v0.18.2
[0.18.1]: https://github.com/lexislav/station0/compare/v0.18.0...v0.18.1
[0.18.0]: https://github.com/lexislav/station0/compare/v0.17.3...v0.18.0
[0.17.3]: https://github.com/lexislav/station0/compare/v0.17.2...v0.17.3
[0.17.2]: https://github.com/lexislav/station0/compare/v0.17.1...v0.17.2
[0.17.1]: https://github.com/lexislav/station0/compare/v0.17.0...v0.17.1
[0.17.0]: https://github.com/lexislav/station0/compare/v0.16.0...v0.17.0
[0.16.0]: https://github.com/lexislav/station0/compare/v0.15.11...v0.16.0
[0.15.11]: https://github.com/lexislav/station0/compare/v0.15.10...v0.15.11
[0.15.10]: https://github.com/lexislav/station0/compare/v0.15.9...v0.15.10
[0.15.9]: https://github.com/lexislav/station0/compare/v0.15.8...v0.15.9
[0.15.8]: https://github.com/lexislav/station0/compare/v0.15.7...v0.15.8
[0.15.7]: https://github.com/lexislav/station0/compare/v0.15.6...v0.15.7
[0.15.6]: https://github.com/lexislav/station0/compare/v0.15.5...v0.15.6
[0.15.5]: https://github.com/lexislav/station0/compare/v0.15.4...v0.15.5
[0.15.4]: https://github.com/lexislav/station0/compare/v0.15.3...v0.15.4
[0.15.3]: https://github.com/lexislav/station0/compare/v0.15.2...v0.15.3
[0.15.2]: https://github.com/lexislav/station0/compare/v0.15.1...v0.15.2
[0.15.1]: https://github.com/lexislav/station0/compare/v0.15.0...v0.15.1
[0.15.0]: https://github.com/lexislav/station0/compare/v0.14.0...v0.15.0
[0.14.0]: https://github.com/lexislav/station0/compare/v0.13.0...v0.14.0
[0.13.0]: https://github.com/lexislav/station0/compare/v0.12.0...v0.13.0
[0.12.0]: https://github.com/lexislav/station0/compare/v0.11.1...v0.12.0
[0.11.1]: https://github.com/lexislav/station0/compare/v0.11.0...v0.11.1
[0.11.0]: https://github.com/lexislav/station0/compare/v0.10.3...v0.11.0
[0.10.3]: https://github.com/lexislav/station0/compare/v0.10.2...v0.10.3
[0.10.2]: https://github.com/lexislav/station0/compare/v0.10.1...v0.10.2
[0.10.1]: https://github.com/lexislav/station0/compare/v0.10.0...v0.10.1
[0.10.0]: https://github.com/lexislav/station0/compare/v0.9.3...v0.10.0
[0.9.3]: https://github.com/lexislav/station0/compare/v0.9.2...v0.9.3
[0.9.2]: https://github.com/lexislav/station0/compare/v0.9.1...v0.9.2
[0.9.1]: https://github.com/lexislav/station0/compare/v0.9.0...v0.9.1
[0.9.0]: https://github.com/lexislav/station0/compare/v0.8.2...v0.9.0
[0.8.2]: https://github.com/lexislav/station0/compare/v0.8.1...v0.8.2
[0.8.1]: https://github.com/lexislav/station0/compare/v0.8.0...v0.8.1
[0.8.0]: https://github.com/lexislav/station0/compare/v0.7.8...v0.8.0
[0.7.8]: https://github.com/lexislav/station0/compare/v0.7.7...v0.7.8
[0.7.7]: https://github.com/lexislav/station0/compare/v0.7.6...v0.7.7
[0.7.6]: https://github.com/lexislav/station0/compare/v0.7.5...v0.7.6
[0.7.5]: https://github.com/lexislav/station0/compare/v0.7.4...v0.7.5
[0.7.4]: https://github.com/lexislav/station0/compare/v0.7.3...v0.7.4
[0.7.3]: https://github.com/lexislav/station0/compare/v0.7.2...v0.7.3
[0.7.2]: https://github.com/lexislav/station0/compare/v0.7.1...v0.7.2
[0.7.1]: https://github.com/lexislav/station0/compare/v0.7.0...v0.7.1
[0.7.0]: https://github.com/lexislav/station0/compare/v0.6.1...v0.7.0
