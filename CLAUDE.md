# Station0 — CLAUDE.md

## Project overview

This repo is the **core library** (`lexislav/station0`, type: library).
It ships into `vendor/lexislav/station0/` when the skeleton project runs `composer install`.

The companion skeleton is at `lexislav/get-station0` (separate repo).

Flat-file CMS built on **Slim 4**, **Twig 3**, **League/CommonMark**, and **Delight\Auth** (SQLite).

## Key directories (this repo)

| Path | Purpose |
|---|---|
| `src/` | PHP source (namespace `Station0\`) |
| `src/Plugin/` | Plugin API (`Plugin`, `Registrar`, `Plugins`); bundled plugins in `src/Plugin/<Name>/` |
| `admin/templates/` | Admin Twig templates |
| `bin/console` | CLI binary — exposed via `composer bin`, runs as `php vendor/bin/console` |
| `config/roles.php` | Role definitions |
| `TODO/` | Open work items, one Markdown file each — format in `TODO/README.md` |

## TODO workflow

Deferred work, follow-ups and known gaps go into `TODO/<area>-<slug>.md`
(front matter `title` / `status` / `priority` / `area` / `created` /
`related`, then Problem · Why · Proposed fix · Done when). When you defer
something, add a file there instead of only mentioning it. Check `TODO/` before
starting related work. Delete the file in the PR that resolves it.

Changes to `TODO/` alone (adding, editing, deleting items) are bookkeeping:
commit them directly to `main` as `chore(todo): …` — no branch / PR, no
version bump, no `CHANGELOG.md` entry, no tag. Only the code fix that resolves
an item goes through the normal release process.

## PR screenshots (`pr-assets` branch)

Screenshots for a pull request description go on the branch `pr-assets`
(no history in common with `main`, so never in a tag or the package), in
a folder `pr-<number>/`, linked as
`https://raw.githubusercontent.com/lexislav/station0/pr-assets/pr-<number>/<file>`.
Add a commit on top of the branch (a worktree on `pr-assets`, or
`git read-tree --prefix` + `commit-tree` on its tip); never rewrite or
delete it — merged PRs load their images from it. No other `pr-assets/*`
branches (git can't have both).

## Work log (required)

Every session that changes something in this repo writes its entry
`sessions/<start date>-<session id, 8 chars>.md` as its **last** step (so the
numbers cover all the work): run `python3 scripts/session_stats.py`, then fill
the format in `sessions/README.md` (When / duration, Model, What in 1–3
sentences for a human, Scope from git, Claude numbers). Commit it with the
session's work (in its branch / PR; a `TODO/`-only session commits it to
`main` with the `chore(todo)` commit). Update the entry when the session goes
on after it. A session that also changes the skeleton (`../get-station0`)
writes an entry there too (its own `sessions/`, same format; the Scope of each
entry counts only that repo's files). A Stop hook (`.claude/settings.json` →
`scripts/hooks/require_session_log.py`, which also runs the skeleton's copy)
blocks finishing without them. Then refresh the dashboard (artifact "Station0 –
development stats", https://claude.ai/artifact/YS8fdWgs6t4pyssbRVUKWT, shared
with the skeleton): `python3 scripts/export_stats.py` (writes
`.stats/sessions.json`), upload the JSON as an asset, point
`datasets/sessions` `source.url` at the new `/_blob/…` with `updated: {at,
by}`, delete the old asset. Question-only sessions write nothing. `scripts/`,
`sessions/` and `.claude/` are `export-ignore`d (not in the package).

## Architecture

**Request flow:** `public/index.php` (skeleton) → dotenv → `Bootstrap::createApp()` → Slim app with PHP-DI container → middleware stack → controller → Twig response.

**Path resolution:** `Bootstrap::findProjectRoot()` checks if `basename(dirname(dirname($packageRoot))) === 'vendor'` (real Composer install → 3 levels up). For symlinked dev installs and direct clones falls back to `getcwd()`, which resolves to the skeleton root when the server is started from there. `bin/console` mirrors the same logic (walking up from `getcwd()` to the first dir with `vendor/` + `composer.json`), so run it from the skeleton dir.

**Console services:** `bin/console` builds one lazy `Bootstrap::container()` for every command and takes repositories, `PDO`, `TaskRegistry` … from it — never `new ContentRepository(…)` there (guard + multilingual task tests: `tests/Multilingual/TaskConsoleTest.php`). `task:*` opens the PDO first (creates the DB, applies plugin migrations).

**Web root:** `Bootstrap::publicDir($config)` = `paths.public` (absolute / relative to projectRoot) → env `PUBLIC_DIR` → first of `PUBLIC_DIRS` (`public`, `www`) with an `index.php` → `public`. `preparePaths()` (createApp + bin/console) sets `paths.public` and creates runtime dirs. Used by static thumbs, `thumbs:clear`, SEO image sizes. Tests: `tests/Routing/PublicDirTest.php`.

**Config factory:** The skeleton provides `site/config.php` as `fn(string $station0Root, string $siteRoot, string $projectRoot): array`. Called by both Bootstrap and bin/console.

**Content** is stored in `site/content/pages/{slug}/page.txt` with Kirby-style front matter:

```
Title: Page title
Status: published
Summary: |
  A multi-line value is a YAML literal block
Features:
  - title: Arrays are indented YAML
---
Markdown body (or YAML block list)
```

`Station0\Support\FrontMatter` is the one codec for pages and collection
items. A single-line `Key: value` is read verbatim (no YAML typing, so colons
and quotes in titles are safe); a key followed by indented lines is parsed as
YAML. Keys are lower-cased on read. Serializing omits `null` / `''` / `[]`.

**Block system:** Each block type lives in `site/templates/blocks/{type}/` (skeleton) with `schema.yaml` and `template.twig`.

**Caching:** `FileCache` (SHA-1 keyed `.cache` files in `writable/cache/`). Invalidated on page save, `cache:clear`, or when a scheduled PublishAt / ExpireAt passes (`VisibilityHorizon`).

**Content index:** `Service\ContentIndex` (container, shared by
`ContentRepository` + `CollectionRepository`; repositories built without one
get an in-memory index). `writable/cache/content-index.php` (compact
`var_export`, opcache) holds per page folder (relative path ⇒ `f` content
file, `c` sub-pages, `e` folders without one, `m` raw front matter, `t`
translations by code, `s` stat sig `[mtime, ctime, size, ino]`, `at` parse
time, `d` / `dat` folder mtime / listing time) and per collection (`y`
schema, `i` items, `e`). No bodies (`Page::$body` / `CollectionItem::$body`
are hooked properties loaded by `deferBody()` closures), nothing time- or
visitor-dependent (merging, visibility, access stay in the repositories).
Freshness `index.check`: `mtime` (default: stat walk per section on first
use per request, reuse by sig; racy rule = reparse when mtime ≥ parse
second) | `version` (trusted while `content.version` token equals the
stored `pt` / `ct`). Repository writes → `pagesChanged($dir)` /
`collectionChanged($name, $slug)`: token bumped, in-memory map fixed before
the next read (`relistPage()` lists the folder + parent again, trusts other
entries); written before load ⇒ stored copy distrusted. Persist = tmp +
rename under a non-blocking lock (skipped when taken), `opcache_invalidate`;
broken / foreign (`fp` = paths + languages) / old-`FORMAT` file ⇒ rebuilt.
`children()` builds only the parent chain + siblings (no `all()`);
`newestRead()` uses index mtimes (+ folders listed by `children()`).
`onChange()` gets change sets; `documents()` = every content file with a sig (SearchIndex sync). Console `index:rebuild`;
`cache:clear` bumps the token. Reference: `docs/content-index.md`. Tests:
`tests/Service/ContentIndexTest.php`, bench `ContentIndexBenchTest`
(`--group bench`).

**Document indexes (`Service\DocumentIndex`):** abstract base of `SearchIndex`
and `RelationIndex` (`Bootstrap::documentIndex()` builds both), one document
per content file. Owns the constructor, `meta` + `docs` tables, `db()` /
`damaged()` (open, replace a corrupt file, warnings once per instance),
`fingerprint()` (FORMAT, dirs, languages, manifest + block schema contents
(xxh128, 0.60.1)), `sync()` (before the first query per instance:
`ContentIndex::documents()` sigs vs stored, same sig but mtime ≥ `at` ⇒
again; other fingerprint ⇒ everything; `BEGIN IMMEDIATE`, busy ⇒ stale
answer), full rebuild = DROP + `createTables()` in the transaction (never
`DELETE FROM fts`: FTS5 delete markers grow the file, VACUUM keeps them),
then `compact()` (VACUUM in place, wait ≤ `COMPACT_WAIT_MS` 250, best
effort, no rename: NFS), `rebuild()`, `count()`, `schemaFields()` (null = unknown: no
schemas / lookup threw, logged once per schema), `columnsAllowed()`,
`shownBlocks()` (Layout columns flattened). A subclass gives the constants
`FORMAT` `FILE` `NAME` `SUBJECT` `VERB` `TABLE` `TABLE_DOC` `COUNTED`
`DOC_COLUMNS` and `createTable()`, `writer()`, `extractPage()`,
`extractItem()`, `unsupported()`. Tables + fingerprint recipe are frozen by
`tests/Service/DocumentIndexTest.php`: a change without a new FORMAT breaks
or rebuilds every site's index.

**Search:** `Service\SearchIndex` (container; `Bootstrap::searchIndex()`,
shared with `console search:rebuild`) — SQLite FTS5 in
`writable/cache/search.sqlite`: `docs` (key `page:<path>:<lang>` /
`item:<coll>/<slug>:<lang>`, sig, `at`) + `fts(title, path, fields, body)`,
tokenizer `unicode61 remove_diacritics 2`, bm25 10/4/2/1. One document per
content file (translations merged via `in($lang, true)`). Sync / storage:
`DocumentIndex`. Text: Markdown → CommonMark → text; blocks / fields by schema
type (text, textarea, list), `search: false` skips, unknown keys by
`looseText()`; plugin page fields by `Plugins::searchFields()` (0.68.7: ctor
`$pluginFields`, in the fingerprint; section role above editor ⇒ out unless
`search: true`; tests `PluginFieldsSearchAppTest`); no values at all while their manifest / block schema is not
readable (`schemaText()`, 0.60.15: `BlockRegistry::unreadable()`,
`TemplateBlocks::unreadable()`; `schema()` never throws, such a block renders
as the error comment, tests `tests/Routing/BrokenSchemaAppTest.php`).
`matchExpression()` = quoted prefix terms (no FTS syntax from
input); `markedHtml()` = escaped + `<mark>`. `search()` = ranked matches without marks;
`marks($query, $hits)` = `highlight()` / `snippet()` in a second query, called by
`site()` / `admin()` for the returned rows only (cost grows with the text; by
`docs.key`, never by row id: ids are reused, another document's text could show;
gone / failed ⇒ plain title, '' snippet). `Service\ContentSearch`:
`site()` (live, current language + content fallback, `AccessPolicy`, items
only with `search: true` in `_collection.yaml`, gated in members mode) →
Twig `search(q, {limit, offset, kinds, collections})`; `admin()` → `GET
{adminPath}/search?q=` (`SearchController`, JSON) for the ⌘K dialog
(`admin/templates/_quick_search.twig`, trigger `.sidebar-search` /
`.topbar-search` `[data-qs-open]`, `data-qs-query` = search that text).
Search log (`search.log`, `logDays`): `Service\SearchLog` — table
`station0_search_log` (query normalized, lang, day, hits, latest results;
no visitor data) in its own `writable/search-log.sqlite` (lazy open, WAL,
`BUSY_MS` 250; ≤ 0.23.0 rows moved from the main PDO via `legacy` when the
file is created, then dropped there), written by `site()` (offset 0, option
`log` ≠ false, once per query + lang per instance; ctor `counts` closure in
Bootstrap: `CurrentRequest` set, not `Support\BotCheck::isAutomated()`, not
staff), pruned ~1/50 writes
(age, cap 20 000); `record()` never throws (busy / error ⇒ not counted,
one warning per instance); `SearchLogController` `GET {adminPath}/search-log`
(`?days=7|30|90|365`, `show=none`, `p`), `POST /search-log/clear` (admin),
Tools nav via `search_log_enabled()`. Page templates get `query` (GET params,
strings). No FTS5 ⇒ empty results + `available: false`. Reference:
`docs/search.md`. Tests: `tests/Service/SearchIndexTest.php`,
`tests/Admin/SearchAppTest.php`.

**Content query & relations (0.18):** `Service\ContentQuery` (container)
— `pages($opts, $authenticated)` (candidates: `children()` for `parent`
without `deep`, else `all(false)` under the prefix; unlisted out unless
`includeUnlisted`; `template`; `AccessPolicy::visiblePages()` unless
`includeGated`), `items($name, $opts)` (`CollectionRepository::items()`),
`referrers($target, $opts, $auth)` (pages by title, then items),
`sort` = a `PageOrder` mode ⇒ `ContentRepository::orderPages()` /
`children(…, $mode)` (default: the parent's ChildOrder),
`usedBy($kind, $target, $lang)` (admin, any state). Shared pipeline
`finish()`: `where` (value = eq, list = in, dict of ops `OPS`; list fields
match any element; `field()` = entity properties then `extra`) → `sort`
(`Support\SortKey`, shared with FieldOptions `sort_by`; missing last,
stable) → slice (`limit`, `offset` / 1-based `page`) → `QueryResult`
(IteratorAggregate + Countable: `items`, `total`, `limit`, `offset`,
`page`, `pageCount`, `hasNext()`, `hasPrevious()`, `facets`, `facet()`).
0.30: `count: true` (total only), `facets` (`facetPass()`: one pass, each
facet under every `where` field but its own, keys `QueryResult::facetKey()`);
`where` compiled (`compile()` / `condition()`: eq / in as key sets,
`equalityKey()`), keys of shared pages in the `keyMemo` WeakMap;
`pages({parent})` uses `ContentRepository::sharedChildren()` (read-only
memo) and clones the slice. `ContentRepository::directChildren()` memo
`childCache` (shared with `in()` views, keyed lang / locale / dir / order,
dropped when `ContentIndex::pagesGeneration()` changes; filtered lists
until `nextTransition()`); `children()` / `records()` return copies.
`AccessPolicy` (3rd arg `ContentIndex`, Bootstrap): `nothingGated()` =
public mode ∧ no `hasPageMeta('access', 'members')`; else memo per path,
pages in hand used only with the index. Bench
`tests/Service/ContentQueryBenchTest.php`. Twig `pages()`,
`collection(name, opts)` (no opts ⇒ old plain list), `referrers()`.
`Service\RelationIndex` (`Bootstrap::relationIndex()`, console
`relations:rebuild`) — plain SQLite `writable/cache/relations.sqlite`:
`docs` (same keys / sigs as SearchIndex) + `refs(doc, kind, target,
field)`; sync / storage: `DocumentIndex`.
Extraction by schema: page fields (`TemplateBlocks::fields()`), item
fields (`_collection.yaml`), block fields (body YAML, `<type>.<field>`),
selects in lists named after the list. `schemaFields()` null
(unknown) ⇒ Layout columns: every nested type. `target()`: `collection:x` ⇒ item
`x/<v>`, `collections` ⇒ item `<v>`, `pages` ⇒ page `/<v>`.
`referrers($kind, $target, $lang)`: translation doc wins over the default
doc per entity. Query option `references` + `via` (field or `.field`
suffix). Admin: `usedBy` closure in `PageController` / `CollectionController`
→ `@admin/_used_by.twig` (`#used-by`) + delete-confirm warning
(`used_by_delete_warning`). Reference: `docs/content-query.md`. Tests:
`tests/Service/ContentQueryTest.php`, `tests/Routing/ContentQueryAppTest.php`.

**`<br>` in table cells (0.60.13):** `Support\TableBreaks::register($env)`
(`DocumentParsedEvent`) turns an attribute-less `<br>` inside a `TableCell`
into a hard `Newline`; on the shared `MarkdownConverter` environment (pages,
fields, paste preview) and SearchIndex's own (since FORMAT 4). Other HTML stays
escaped. Tests: `tests/Routing/TableBreaksAppTest.php`.

**Typography (0.32):** `Support\Typography` (config `typography`: `true` =
site languages / `locale`, `'cs'`, list, or code ⇒ options `quotes` `nbsp`
`words` `dashes` `ellipsis` `numbers` `punctuation`; `fromConfig()` null =
off; built-in `LANGUAGES`; `numbers` default on for cs / sk (0.33.4:
5+ digits grouped, typed group spaces bound, `ids` words skipped)). `document()` walks the parsed CommonMark AST and
changes only `Text` nodes (skips `Code`, autolinks; previous node's last
char carried for quotes / one-letter words); `text()` = plain string.
`PageRenderer::toHtml()` parses with its own `MarkdownParser` /
`HtmlRenderer` over the shared environment (the shared
`MarkdownConverter` stays plain — paste, others), language =
`Languages::current()` closure, cache key `:t<signature>`; Twig `|typo` →
`PageRenderer::typo()`. Never inserts spaces except fr punctuation.
Opt-out (0.55): `Typography::allows($field)` (`typography: false` | off |
no | 0) ⇒ `MediaService::resolveFieldRefs()` passes it as the 5th arg of
the markdown closure ⇒ `richText()` / `markdown()` / `toHtml()` `bool
$typography` (block + manifest fields, list sub-fields; `_collection.yaml`
fields stay raw); text blocks `textBlock: {typography: false}` (manifest,
config default, `TemplateBlocks::textBlock()['typography']`, ctor
`$textTypography`, render key `:x….n`); Twig `|markdown(…, typography:
false)` (6th param, `Typography::flag()`). Render key also `:s` +
`BlockRegistry::signature()` (block `schema.yaml` names + mtimes), so a
schema edit (format / tools / typography) needs no cache:clear; the whole
part is `PageRenderer::signature($template)` ('' = site-wide), also in the
feed ETag / key and the `seo:md:` / `seo:llms-full:` keys. No page
switch (`TODO/content-typography-page-switch.md`).
Reference: `docs/typography.md`. Tests: `tests/Support/TypographyTest.php`,
`tests/Routing/TypographyAppTest.php`, `TypographyOptOutAppTest.php`.

**Sessions & HTTP caching (0.15.5):** `Support\Session` (container) — no
`session_start()` per request; `configure()` in `createApp()` (name, cookie
params, `session_cache_limiter('')`), `start()` on use: `SessionMiddleware`
(cookie / admin / loginPath), `SessionGuard` (unsafe methods, `tokenPair()`
for a rendered `csrf`), site actions, the `Auth` factory (Delight starts
sessions itself — `Members`, `RoleMiddleware` take an Auth closure so public
requests never build it; `canPreview` / `action_state()` return early
without a session). CLI: `start()` only marks it used. `PageController` →
`Service\PageCache::respond()` after the render: session used or
`Visitor::isAuthenticated()` ⇒ `private, no-store`; else `public,
max-age=0, must-revalidate`, `Vary: Cookie`, `Last-Modified` = max(page
mtime, `ContentRepository` / `CollectionRepository::newestRead()` (files
parsed this request + their parent folder), templates + lang dirs,
`FileCache::flushedAt()` (`.flushed` marker)), 304 on `If-Modified-Since`.
`httpCache: false` ⇒ `no-cache`. Reference: `docs/routing.md`. Tests:
`tests/Routing/PublicCacheAppTest.php` (BootsApp starts the session for a
signed-in role).

**Password reset / sign-in links (0.26.2):** `AuthController::forgotPassword()`
and `MemberAuthController::requestLink()` answer every well-formed address
with the same 303 (`Content-Length: 0`) and defer the lookup + token / link
+ mail to `Support\AfterResponse` (container; shutdown function,
`fastcgi_finish_request` or a flush; tests: `manual: true`, `pending()` /
`run()`). Admin: `Service\PasswordReset::send()` (Delight `forgotPassword`
closure, every outcome only logged), `RateLimiter` keys
`admin-forgot:ip:` 5 / 15 min + `admin-forgot:mail:<sha1>` 3 / h
(`FORGOT_*` constants) ⇒ 429 + `Retry-After`; malformed ⇒ 422
`err_invalid_email`. Member: `member-link:email:<sha1>`. `MailerService`
takes an optional `$transport` closure (tests capture mail). Reference:
`docs/admin-access.md`. Tests: `tests/Admin/AccountEnumerationAppTest.php`.

**Admin-sent links (0.28):** `UserController::sendLink()` (`POST
{adminPath}/users/{id}/reset-link`, route role chief-editor, same reach as
delete: `Roles::assignable()`) and `store()` with `invite=1` (random
password) → `Service\AccountLinks::send($user, $invite, $by)`: `kindOf()` =
`admin` (role in expanded `admin.roles`: Delight token written straight to
`users_resets` — `TokenHash`, 20-char selector — not `forgotPassword()`,
whose per-IP throttle would lock the office; URL
`/reset-password?…[&invite=1]`) | `member` (`LoginLinks` →
`{loginPath}/link`, `Service\MemberLinkMail`, shared with
`MemberAuthController`) | null (member, no loginPath ⇒ 422). TTL
`RESET_TTL` 6 h / `INVITE_TTL` 72 h. Sent in the request; mail failure ⇒
link withdrawn, 502 (invite: account kept, `?invite_failed=`). Limit
`admin-reset:<id>` `LINK_MAX` 5 / `LINK_WINDOW` h. Notices `?sent=` /
`?invited=`. `AuthController::resetPassword()` also ends `PassStore`
passes. `mail.transport: log` ⇒ `writable/logs/mail.log` (Bootstrap).
Tests: `tests/Admin/AccountLinksAppTest.php` (real Delight `Auth` on the
site DB).

**Accounts (0.68):** list `@admin/users/list.twig` = overview only; every action on
`GET {adminPath}/users/{id}/edit` (`UserController::renderAccount()`, POST `update` |
`suspend` | `restore` | `delete` | `reset-link` | `2fa-reset` | `impersonate`, ⇒ 303
`?done=<DONE>`; `refuse()` = reach, `isSelf()`, `isLastAdmin()` counts only admins
who can sign in). Suspended = Delight `status` ≠ NORMAL (`setSuspended()` writes
SUSPENDED + `force_logout`, remember rows, links, passes). `Bootstrap::auth()` = resync
interval 0, so status / role / deletion hold from the next request.
`UserRepository::delete($id, $by)` = the one delete (all `users_*` tables, passes,
links, prefs, devices, limiter keys, event `user.deleted`; `TaskRuns` drops the address
from finished records). Member self-delete `POST {loginPath}/delete`
(`MemberAuthController::deleteAccount()`, `FRESH` 1200 s without password). Tests:
`tests/Admin/AccountManagementAppTest.php`.
**Member e-mail change (0.68.2):** `POST {loginPath}/email` (`requestEmail()`: `ownAccount()`,
password unless fresh, limits `member-email:<id>` 5 / h + `member-email:to:<sha1>` 3 / h;
lookup, link and mail in `AfterResponse`; taken address ⇒ same answer, no mail) ⇒
`Service\EmailChanges` (table `station0_email_changes`, one row per account, `TTL` 3600,
hashed token) ⇒ `GET …/email/confirm` only shows the button (`login.confirmEmail`;
scanners open links), `POST` = `consume()` + `UserRepository::update()` + notice to the
old address. Dropped by `dropLinks()` (suspension, new address), a new password, delete.
Mails: `MemberLinkMail::sendEmailChange()` / `sendEmailChanged()`, site templates
`emails/email-change.twig`, `emails/email-changed.twig`. Tests:
`tests/Admin/MemberEmailChangeAppTest.php`.
**Sign in as (0.68):** `Service\Impersonation` (container) — `kindOf()` admin | site |
null (role admin only; never self, suspended, admins), `start()`, `stop()`
(`POST {adminPath}/impersonation/stop`, outside the authed group). admin: Delight
`logInAsUserById()` + the account's real `force_logout`; `$_SESSION[SESSION]` = the
admin {id, email, force, remembered, as}, checked by static `guard()` in
`Bootstrap::auth()`. site: `Visitor::signInAs()`, pass `PASS_TTL` with meta
`impersonated_by`, checked on load (`valid()`). Closed meanwhile: `/profile*`, `/users*`
(`AuthMiddleware::isPersonal()` ⇒ 403), `login()`, member password / delete; 2FA policy
skipped. `Visitor::isOffice()` (staff or impersonated) = not counted by analytics /
search log; `canPreview` false for a site pass. Bars: `#as-bar` (`layout.twig`),
`#station0-as-bar` (`ImpersonationBarMiddleware`, `Support\PageBar`, shared with the
preview bar). Tests: `tests/Admin/ImpersonationAppTest.php`.

**Two-factor sign-in (0.41, 0.42):** `Service\TwoFactor` (container) on
Delight\Auth's 2FA tables (`users_2fa` seed / `expires_at` NULL = on, a time
= setup pending; `users_otps` recovery codes + used-code denylist
`DENY_TTL` 900 s). Delight keeps only the password step (a `users_2fa` row ⇒
`SecondFactorRequiredException`, pending sign-in in the session
`UserManager::SESSION_FIELD_AWAITING_2FA_*`); the rest is here because the
seed is sealed (`Support\SecretBox`: sodium secretbox, `s0e1:` prefix, key
hashed with a context; `Bootstrap::twoFactorBox()` = config
`admin.twoFactorKey` → env `TWO_FACTOR_KEY` → `writable/2fa.key` via
`KeyFile::loadOrCreate()`; no libsodium ⇒ null = plain). `start($id)`
(own secret, `SETUP_TTL` 1800), `confirm()` (±1 step, earlier codes
dropped, `RECOVERY_CODES` 6 = Delight's format / selector,
`logOutEverywhereElse()`), `renewRecoveryCodes()`, `verify()` (TOTP ±1
`WINDOW_STEPS` + denylist or recovery code, spent), `completeSignIn()`
(`verify()` of the pending account, then Delight's protected
`onLoginSuccessful()` + private `createRememberDirective()` through bound
closures — no public Delight API; duration read before it is cleared),
`disable()` (also `users_otps`), `sealStored()` (plain 0.41 seeds; run by
the container factory, also on read), `required()` = config
`admin.require2fa` (`Bootstrap::require2fa()`, `Roles::allows()`). Changes
logged without secrets; `$notify` ⇒ `Service\TwoFactorNotice::send()`
(events on / off / codes, lang `email_2fa_*`, never throws; web via
`AfterResponse`, CLI at once). `AuthController::login()` catches
`SecondFactorRequiredException` ⇒ 303 `{adminPath}/login/2fa`
(`showSecondFactor()` / `secondFactor()`, `@admin/login-2fa.twig`,
RateLimiter `admin-2fa:<id>` `CODE_MAX` 5 / `CODE_WINDOW` 900; recovery
code ⇒ `/profile?saved=recovery`). Profile `#two-factor`: `POST
/profile/2fa/start|confirm|cancel|disable|recovery` (QR `Support\QrSvg`;
codes shown once in the response; `admin-2fa-start:` 5 / h,
`admin-2fa-setup:` wrong confirm codes / passwords — confirm asks for
`current_password` (0.42.1); disable / recovery =
`reconfirm()` password + code, `admin-2fa-off:` / `admin-2fa-codes:`; every
profile limit counts with `hit()` before the check, 0.60.14;
disable refused under the policy; `RECOVERY_LOW` 2 ⇒ `#recovery-low`).
Profile password change ⇒ `UserRepository::endOtherSessions()`.
`completeSignIn()` checks `method_exists($auth, 'onLoginSuccessful')`
before spending the code (missing ⇒ RuntimeException, 500, signed out);
`createRememberDirective()` missing / failing ⇒ signed in without the
cookie, warning logged (0.42.1).
Trusted devices (0.44): `Service\TrustedDevices` (container; config
`admin.trustDays` → `Bootstrap::trustDays()`, default 30, 0 = off) — table
`station0_trusted_devices` (lazy schema; selector, SHA-256 token, `stamp` =
hash of the password hash + `users_2fa` id / created_at, agent label,
created / last used / expires; `MAX_PER_USER` 10), cookie `station0_trusted`
(`selector.token`, Path = adminPath, HttpOnly, SameSite=Strict, Secure per
`session.secure`; one per browser, `fromRequest()` also parses the Cookie
header). `login-2fa.twig` box `trust` ⇒ `secondFactor()` `issue()`;
`toSecondStep()` ⇒ `TwoFactor::completeTrusted($cookie)` (`check()`, then
the shared `finishSignIn()`), else the code step (a stale cookie of this
account cleared). `forget()`: `TwoFactor::disable()` / `renewRecoveryCodes()`
(`forgetDevices()`), `UserRepository::updatePassword()` / `setPassword()` /
`delete()`, `AuthController::resetPassword()`; profile `#trusted-devices`
list + `POST /profile/2fa/trusted/forget` (`device` or all; clears this
browser's cookie when it went).
`AuthMiddleware` (policy, 2FA off) ⇒ 303 `/profile?2fa=required` except
`/profile*` and `/logout`. `UserController::resetTwoFactor()` (`POST
/users/{id}/2fa-reset`, reach = `Roles::assignable()`, not self); console
`user:2fa-reset` (container service). `MemberAuthController` refuses 2FA
accounts (`two_factor`). Password reset keeps 2FA. Reference:
`docs/admin-access.md`. Tests: `tests/Admin/TwoFactorAppTest.php` (real
Delight Auth, mail captured), `tests/Service/TwoFactorTest.php` (RFC 6238
vectors), `tests/Support/SecretBoxTest.php`.

**Contributor & review (0.52):** role `contributor` (`Role::CONTRIBUTOR`,
below editor; default `admin.roles` includes it, an own list must name it).
`Service\ContentRights` (container; `admin.user` closure + roles map) is the
one guard: `PageController` / `CollectionController` (ctor `rights:`) ask
`maySee*()` (tree `accessibleTree()`, `StreamRecords` `canOpen($path,
$page)`, item list, edit form 403), `mayEdit*()` (update / translation /
delete 403; rename ⇒ `mayEditSubtree()`), `reorder()` 403 when
`restricted()`; Upload / Paste / MediaMeta (write) closures combine NavGroups
+ rights (`canCollection($name, $slug)`); `canPreview` + `mayPreviewPath()`;
`SearchController` `visible` closure ⇒ `ContentSearch::admin(…, $visible)`.
Status: `statusFor($action, $posted)` — posted `review` = `draft` | `submit`
| `publish` | `return`; restricted ⇒ draft / pending only (stored status
kept when absent, dates dropped: `PageController::reviewedVisibility()`,
`CollectionController::applyVisibility()`). `Visibility::PENDING` = non-live
like draft (`RequiredFields::applies()` true). Keys `CreatedBy:` (int,
`SHARED_KEYS`, set on store = `rights->userId()`, `ContentRepository::userIdOf()`)
and `ReviewNote:` (per language, set by `return`, cleared otherwise;
default's note never merged into a translation) — both reserved, also in
`TemplateBlocks::RESERVED_FIELD_NAMES`. `transition($before, $after)` ⇒
events `page.submitted|approved|returned` / `collection.item.…` (payload +
`by`, `created_by`, `note`) ⇒ Events listener in Bootstrap ⇒
`ReviewNotice::send()` (CLI at once, else `AfterResponse`). UI:
`@admin/_review.twig` macros `buttons()` / `notices()` (`#submit-review-btn`,
`#review-card`, `review_note`, `#read-only-tag`), `_visibility_fields.twig`
`contributor` (no status / dates), `pages/list.twig` `noReorder`, dashboard
`#review-queue` / `#my-drafts` (`ReviewQueue`), sidebar `#review-count`
(Twig `review_count()`).
Pending revisions (0.57): `Support\Revision` — `fileFor($contentFile,
$lang)` = `page.pending.txt` / `page.pending.en.txt` / `item.pending…`,
`isRevisionFile()`, `read()` (meta, body, `state` draft | pending, `by`,
`at`, `base` = ContentVersion of the live file it began from, `note`),
`write()`, `mark()` (return), `delete()`. Repositories: `revisionFile()`,
`revision()`, `saveRevision($entry, $state, $by, $base, $note)` (title,
metatitle, extra minus SHARED_KEYS — translation also minus `translate:
false` fields —, body), `withRevision($live)` (clone with the text laid
over; structure / visibility / shared keys live), `deleteRevision()`.
`ContentRights::mayRevisePage/Item()` = restricted ∧ owns ∧ not editable;
`mayUploadPagePath()` / `mayUploadItemRef()` (Upload + Paste closures;
MediaMeta write stays `mayEdit…`). Controllers: `update()` /
`updateTranslation()` ⇒ `saveRevision()` for a reviser (base_version vs
the revision file, else the live file; submit checks required fields;
`page.submitted` + `revision: true`); `editForm()` opens the revision for
its author; `revisionData()` ⇒ `revising`, `revision` {state, at, note,
version, stale, diff}, `revisionAction`; `POST {adminPath}/pages/{path}/revision`
/ `collections/{name}/{slug}/revision` (`revision_action` publish |
force-publish | return | discard; publish checks `revision_version` +
`base`, ⇒ `?revision=conflict`; save of `withRevision()` + delete, events
`*.saved` + `*.approved`); notices `?revision=` (`REVISION_NOTICES`).
Only state `pending` with no required gaps is
published (`requiredMissing()` of `withRevision()`; also force-publish) ⇒ else
`?revision=unsubmitted` / `incomplete` (`revision.missing` listed on the card).
`deleteTranslation()` (both repositories) deletes that language's revision.
`diffRows($before, $after, $lang)` in both controllers = `Service\EntryDiff`
(see "Comparisons").
Template `@admin/_revision.twig` (`#revision`, `#revision-publish`,
`#revision-return`, `#revision-discard`, `#revision-force`,
`.revision-diff`) + hidden `#revision-form`; `revising` hides the address
card / template select / delete. Invisible: `ContentIndex::pickContentFile()`
skips revision files, `MediaService` refuses them (`CONTENT_SOURCE_PATTERN`
`item(\.x)*\.txt`, page `<base>(\.x)+\.txt` + `isRevisionFile()`).
`ReviewQueue` rows `revision: true` (status = state, url `#revision`),
`ReviewNotice` `email_revision_*` when `revision`. admin.js: a submit
button's own `data-confirm`. Reference: `docs/admin-access.md` "Contributors
and review" / "Pending revisions". Tests: `tests/Admin/ContributorAppTest.php`,
`tests/Admin/RevisionAppTest.php`, `tests/Support/ContentDiffTest.php`,
`tests/Support/RolesTest.php`, `tests/Support/VisibilityTest.php`.

**Content history (0.61):** `Service\ContentHistory` (container; config
`history` → `keepFrom()`: absent / true ⇒ `DEFAULT_KEEP` 20, false / 0 = off,
int or `{keep}`, ≤ `MAX_KEEP`) — `writable/history/pages/<path>/.v/` and
`…/collections/<name>/<slug>/.v/`: `<_|lang>.<17-digit ms stamp>-<hash16>.txt`
= JSON line (`at`, `by`, `action`) + the replaced file's bytes,
`<_|lang>.head` = the same facts of the live text (hash differs ⇒ `outside`).
Written by both repositories (last ctor arg `$history`): `save()` /
`saveTranslation()` ⇒ `snapshot()` before, `saved($file, $lang, $before,
$after, $same)` after the content write; `deleteTranslation()`, `rename()` /
`move()` ⇒ `moved()`, `delete()` ⇒ `deleted()`; `UnknownBlocks::remove()`.
Never throws (one warning per instance), prunes only after a version is
stored. `$same` = `sameText()` ⇒ `Support\TextState::same()` (semantic: key
order, `3` / `"3"`, absent ≡ '' / [] / false, line ends, Markdown body ≡ one
text block, Markdown rendering the same; ignored keys = status, dates,
structure, order, slug, author, updated) ⇒ no version, the head's hash
follows. A new form default that changes stored files must pass it:
`tests/Admin/HistoryUnchangedBrowserTest.php`. `during($action, $fn)` labels
restore / revision. `withVersion($live, $version)` (both repositories) = clone
with the version's text over the live entry (a deleted translation ⇒ draft).
Admin: trait `ShowsHistory` in both controllers; `GET …/history` (`?v=`,
`?lang=`, `?history=` notice), `POST …/restore` (`version`, `base_version`; ⇒
conflict | gone | same | incomplete, else an ordinary save + event with
`restored: true`, `?restored=1`), `edit?version=<id>` fills the form. Rights =
those of the form's save (revisers get 403); plugin fields the user can't edit
stay live (`PluginFields::hiddenKeys()`); off ⇒ 404. 409 conflicts show
`conflictDiff()` (`theirs` when `versionByHash(base_version)` is known, else
`yours`).
Templates `@admin/history.twig`, `_history_link.twig`, `_history_notices.twig`,
`_diff.twig`, `_conflict_diff.twig`. Reference: `docs/content-history.md`. Tests:
`tests/Service/ContentHistoryTest.php`, `tests/Support/TextStateTest.php`,
`tests/Admin/HistoryAppTest.php`.

**Comparisons (0.66):** `Service\EntryDiff` (container; BlockRegistry,
FieldOptions, admin strings; required ctor arg of both controllers) — the one
source of rows for the revision card, history, loaded version, 409:
`heading()`, `entryFields($defs, …)`, `body()` / `itemBody()`. Row = `{key, label,
kind changed|added|removed|moved, html, rows, list, tag, was}`, nested; drawn by the
recursive `@admin/_diff.twig` (`rows`, `t`; `.diff-parts` fields, `.diff-rows`
list rows). Display only: what counts as a change stays `TextState::same()`; two
texts it calls different must give a row (random-change test). Nothing hidden:
undeclared keys, unknown types, unfitting values ⇒ stored form (`stored()`); two
values that read the same ⇒ stored form too. `align()` pairs blocks / rows of a type
by content (identical first, then shared words; above `MAX_PAIRS` by position),
`withMoves()` finds a block gone here and new there (into / out of a column).
`Support\ContentDiff` = the text half: `words()`, `items()`, `mark()`, `text()`,
`sameMarkdown()` (strict when the HTML has `<pre`). Reference:
`docs/content-history.md` "Reading a comparison". Tests:
`tests/Service/EntryDiffTest.php`, `tests/Support/ContentDiffTest.php`.

**Mail (0.36):** `Service\MailerService` — SMTP when `mail.host` ≠
`localhost` / empty or `mail.username` set (username without a host ⇒
RuntimeException), else PHP `mail()` (no fallback from a
failing SMTP to `mail()`); `mail.transport: log` = closure writing
`writable/logs/mail.log` (Bootstrap). `describe()` (method smtp | mail | log
| custom, host / port / encryption / username, `fromValid` =
`PHPMailer::validateAddress`), `test()` (never throws; SMTP `TEST_TIMEOUT`
15 s, `SMTPDebug` transcript, password redacted). Admin: Settings section
`#mail` (`SettingsController::testMail()`, `POST {adminPath}/settings/test-mail`,
role admin, `RateLimiter` `admin-mail-test:<id>` `TEST_MAX` 10 / h, renders
200 / 502 / 422 / 429). Console `mail:test <email>`. Tests:
`tests/Admin/MailTestAppTest.php`.

**File writes (`Support\AtomicFile`):** the only temp file + rename in the
code — every new writer uses it. `write($path, $data, $mode, $opcache,
$before)`: mkdir, temp `.s0-<hex>.tmp` in the same folder, bytes written
checked, perms of the replaced file kept (new = umask), rename; on failure
RuntimeException ("Cannot write page.txt: …", no server path), target
untouched, temp + a folder made for it removed. `$before($tmp)` false ⇒
called off (ImageShrink: changed check + mtime). `tryWrite()` = false
instead (FileCache — then forgets the key —, TaskRuns, `content.version`,
Compiler, `.sqlite-journal`); PageMoves, ContentIndex `persist()`,
`Sqlite::replace()` catch. Content writers (pages, items, translations,
revisions, `_collection.yaml`, `_redirects.yaml`, `_media.yaml`, plugin
settings) throw ⇒ 500, nothing changed. `locked($file, $fn, $wait)` =
flock around a read-modify-write (null = held, `$wait` false). Images: GD
returns true for a file cut short by a full disk ⇒ `ThumbService::encode()`
(in memory) + `write()`. `Support\KeyFile::loadOrCreate()` (thumbs.key,
2fa.key, indexnow.key; alias `ThumbService::loadOrCreateKey()`): temp +
`link()` (else lock + write), empty file ⇒ new key, unreadable ⇒ exception,
never replaced. Controllers: a save failing after a rename / move takes it
back (`PageController::undoMove()`, `undoReorder()`,
`CollectionController::update()`), moves are recorded after the save. Tests:
`tests/FullDisk.php` (a `file` wrapper that runs out of space),
`tests/Support/AtomicFileTest.php`, `KeyFileTest.php`,
`tests/Service/FullDiskWritersTest.php`, `tests/Admin/FullDiskAppTest.php`.

**SQLite stores (0.40):** `Support\Sqlite` — `options($config)` (config
`sqlite`: `journal` wal | delete | truncate | persist, default wal;
`busyMs`, null = each store's default), `open($file, $opts, $defaultBusyMs)`
(mkdir, exceptions, timeout + `busy_timeout`, journal, synchronous NORMAL;
null = memory), `transaction($pdo, fn)` (BEGIN IMMEDIATE, ROLLBACK only if
`inTransaction()`, original exception rethrown), `rollBack()`, `code()`
(errorInfo or the constructor's message), `isCorrupt()` = NOTADB 26 /
CORRUPT 11, `identity($file)` (inode, taken before a store opens it),
`replace($file, $seen)` (non-blocking `flock` on `<file>.lock`; another
inode under it ⇒ `ALREADY`, else empty tmp renamed over the file ⇒
`REPLACED`, 0 = lock taken / not writable — 0.60.1: no open() probe, a file
damaged past its header opens fine; `-wal` / `-shm` /
`-journal` removed). Used by `DocumentIndex` (`RelationIndex` / `SearchIndex`, last ctor arg
`$sqlite`; open failure: corrupt ⇒ replace + reopen, else warn once + no
index this request; statement failures ⇒ `damaged()`: warn once, corrupt ⇒
replace; `referrers()` / `search()` / `count()` never throw PDOException),
`SearchLog` (`sqlite:`), Analytics `Store` (`sqlite:`, via `Plugin`),
`Redirects\Log`, main PDO (`busyMs` only). Own file only for visitor-driven,
frequent, disposable writes; other plugin tables = `Registrar::migration()`
in the main DB (`docs/plugins.md` "Migrations"). Tests: `tests/Support/SqliteTest.php`,
`tests/Routing/SqliteFailureAppTest.php`. `open()` sets
`ATTR_EXTENDED_RESULT_CODES` (not the main PDO: Delight reads SQLSTATE 23000):
`extendedCode()`, `code()` = masked primary.
**Damaged stores (0.64):** `Support\SqliteRepair` for data that can't be
rebuilt (Analytics `Store`, `Redirects\Log`, `SearchLog`; the indexes in `cache/`
keep `Sqlite::replace()`). Store side: `guard($work, $release)` (corrupt ⇒ close,
`run()`, `$work` once more), `assertWritable()` before every write (one stat;
`SqliteOnHold` ⇒ callers stay silent), `check()` daily. `run()`: claim =
`mkdir hold/<n>` (fresh `STALE` 900 s, a dead one overtaken by `n + 1`), attempt
noted first (`ATTEMPTS` 3 / `WINDOW` 24 h), integrity check → copy
`.before-repair-<stamp>` → BEGIN IMMEDIATE, stat signature unchanged since the
copy, REINDEX, `integrity_check`, row counts, COMMIT only when clean. Else
`moveAll()` ⇒ MOVED (all stores): `onlyIndexesDamaged()` on a scratch copy
(indexes struck from `sqlite_master`, tables declared bare, `integrity_check`
= tables only; rows that need overflow pages, wrong column types, views,
WITHOUT ROWID ⇒ not proven), all rows via `ATTACH` into a new file (counts,
`integrity_check`, `sqlite_sequence`, `user_version`; DETACH before the check,
it covers attached files), old one `.damaged-<stamp>`, `secrets:` (today's
salts, kept in the new file) wiped from it by bytes. Not proven ⇒ with
`rebuild:` = `salvage()` into a new file (columns both files have, so an
older schema's rows survive), old one `.damaged-<stamp>` ⇒ REPLACED
(redirects, search log); without (analytics) ⇒ KEPT, pages damaged ⇒
`hold/stopped.json` (signature of the file; another file ⇒ lifted). Put-off repairs (0.68.1): `hold/postponed.json` (`postponed()`: `file`
identity, `next`, `paused`, `halted`, `failed`, `slow`, `why`; written as soon as
damage is found, `settle()` removes it). Network storage (`network:` null ⇒
`SqliteCheck::mountOf()`) or CHANGED three times ⇒ pause: the run ends, HOLD_DUE
after `PAUSE` 60 s ⇒ `assertWritable()` throws, `guard()` ⇒ `resume()` ⇒ `run()`
(same attempt) once `quiet()` (10 s), given up after `MAX_PAUSE` 300, expired after
`STALE`. BUSY with damage ⇒ `RETRY` 300 / 1800 s, after `ATTEMPTS` `halt()`
(HOLD_HALTED, ERROR, < 24 h; `$scrub` first; `signature` changed ⇒ DUE, a sound
file is released at once). So `assertWritable()` must run inside `guard()`.
`settledSignature()` null = never at rest ⇒ CHANGED. `copyOf()` = `console
sqlite:repair`. Never verified on real NFS. `scrub:`
empties analytics salts in copies. State in `<dir>/.sqlite-health/<file>/`.
Never open, copy or read a database file with PHP functions while this process
has it open through SQLite: closing it drops SQLite's POSIX locks (hence the
WeakReference check and stat-only signatures). `Support\SqliteIntegrity` =
`integrity_check` judged `ok | indexes | damaged | unchecked` (I/O and lock
messages ⇒ unchecked). `SqliteCheck::integrity($budget)` over `databases()`
(accounts `paths.db` read-only, never repaired) ⇒ `sqlite:check` and Settings
`#databases` (`POST /settings/check-databases`, admin). Tests:
`tests/Support/SqliteRepairTest.php`, `SqliteRepairPauseTest.php`, trait `DamagesSqlite` (exact damage),
`tests/Plugin/Analytics/DamagedDatabaseAppTest.php`, `LogFileTest`,
`SearchLogTest`, `tests/Admin/DatabaseCheckAppTest.php`. `Support\SqliteCheck` (0.41.2,
`console sqlite:check [--days=N] [--since=…]`): `wal()` (test file in the
cache dir, second process `-r` via `TaskLauncher::detectPhp()` / `tasks.php`,
else two connections ⇒ `verified` false, "NEOVĚŘEN"), `storage()`
(`/proc/mounts` longest prefix, `NETWORK_FS`), `stores()` (header byte 18
of `*.sqlite` in cache + writable, not `db.sqlite`), `switched()` (0.43.2:
`Sqlite::open()` notes a real mode change of an existing file in
`<dir>/.sqlite-journal` — first store wins until the mode changes again;
`Sqlite::switchedAt()`), `log($days, $now, $from)` (`LOG_KINDS` in
`app.log`, last 8 MB; before `$from` only `before`), `run()` (`from` =
`--since` ?? switch to the configured mode; `pending` = configured out of
WAL but a store file still in WAL), static `advice()` ⇒ `journal-delete` |
`busy-ms` | `ask-host` (the last two not while `pending`); exit 1 when any. Tests: `tests/Support/SqliteCheckTest.php`.

**First-run setup:** `AuthMiddleware` detects empty `users` table → redirects to `/admin/setup`. `SetupController` creates the first admin account and logs them in. Once any user exists, `/admin/setup` redirects to `/admin/login`.

**Deprecations** (removed in the next minor release, `TODO/code-legacy-paths.md`):
`$page->published` / `$item->published` (PHP only; Twig falls back to
`isPublished()`; never logged), `collections/_groups.yaml` (`NavGroups`
`$onLegacyFile`) and analytics `ipHeader` (`Collector` `$onIpHeader`, on a
counted hit) — both logged through `Support\Deprecation::warn()` —,
`{adminPath}/collection-groups/{group}`, console `assets:relink` (stderr).
Tests: `tests/Support/DeprecationTest.php`, `tests/Admin/DeprecatedGroupsFileAppTest.php`,
`ProxyAndBotsAppTest`, `PluginConsoleTest`.

## PHP namespace & package

- Namespace: `Station0\`
- Composer package: `lexislav/station0` (type: library)
- PHP ≥ 8.4.1 required (floor set by symfony/yaml 8)

## Middleware stack

Global, outermost first (Slim runs the last-added first):

0. `ClientIp::apply()` closure — only with config `proxy` (0.37): request
   attributes `station0.clientIp` (right-most untrusted address of
   `ipHeader` when `REMOTE_ADDR` is a trusted proxy) / `station0.peerIp`,
   URI scheme https from `protoHeader`. Readers: `ClientIp::fromRequest()`
   (AuthController forgot limit, MemberAuthController, `ActionContext::ip()`,
   analytics `Collector`), `fromServer($_SERVER)` (Delight `Auth`, `Visitor`).
   Reference `docs/routing.md` "Behind a proxy"; tests
   `tests/Support/ClientIpTest.php`
1. `SecurityHeadersMiddleware` — admin paths only: `X-Frame-Options: DENY`,
   `Content-Security-Policy: frame-ancestors 'none'; script-src 'self' 'nonce-…'; object-src 'none'; base-uri 'self'`
   (no third-party scripts in the admin; 0.27: inline scripts only with the
   request's nonce — `Support\CspNonce`, reset per admin request, Twig
   `csp_nonce()`; no `on…=` / `javascript:` in templates — `data-confirm`,
   `data-hide-broken`, `data-mirror` via `admin/assets/admin.js`; guard
   `tests/Admin/CspNonceAppTest.php`, plugins: `docs/plugins.md`), `Referrer-Policy: same-origin`,
   `X-Content-Type-Options: nosniff` (outermost, so error pages get them too;
   headers a controller set are kept)
2. `ErrorMiddleware`
3. `SessionMiddleware` — starts the session only for a session / admin remember cookie, the admin
   and `access.loginPath`; afterwards `Cache-Control: private, no-store` on responses of a request
   that used it (unless set). Everything else starts it on use: `Support\Session::start()`
4. `LanguageMiddleware` — multilingual sites only: strips `/{lang}` from the
   path (not admin / `/media` / `/thumb`), resolves translated slugs to the
   folder path (`ContentRepository::resolvePublicPath()`),
   `Languages::setCurrent()`, refreshes the `lang` / `languages` Twig
   globals, request attributes `station0.lang` / `station0.langPrefix` /
   `station0.publicPath` (unprefixed path as requested), `station0.requestPath`
   (raw path, `Support\RequestPath::raw()` keeps a leading `//`); with
   `languageDetect` a 302 from `/` to the best `Accept-Language` match
   (`detect()`, `Languages::negotiate()`; not for same-host Referers)
5. `SessionGuard` (Slim CSRF `Guard` subclass, container id `Guard::class` — every POST/PUT/PATCH/DELETE,
   public routes included; starts the session for unsafe methods; safe methods without a session: no token)
6. `VisitorMiddleware` — loads the public-site visitor (pass cookie), `visitor` Twig global, writes pass cookies
   (a response setting one → `private, no-store`)
   (inside it `ImpersonationBarMiddleware`: bar on public HTML while signed in as someone else)
7. `CsrfTwigGlobalMiddleware` — `csrf` Twig global, lazy (`Support\CsrfToken`: reading
   `csrf.name` / `csrf.value` calls `SessionGuard::tokenPair()`, which starts the session)
8. Plugin middleware (`Registrar::middleware()`), first declared outermost;
   only those whose boot-time `when` returned true
9. `TwigMiddleware`
10. `RoutingMiddleware`

Route middleware:

- `AccessMiddleware` — page routes and `/media` + `/thumb`: members-only access (`access` config)
- `AuthMiddleware` — admin group: redirects to `/admin/setup` (no users) or `/admin/login` (not logged in); 403 for accounts without an `admin.roles` role (members); with `admin.require2fa` an account without 2FA ⇒ its profile
- `RoleMiddleware` — role check by name; passes for the role and every role
  above it (`Support\Roles::grantingMasks()`: `admin` ⊃ `chief-editor` ⊃ `editor` ⊃ `contributor`)

## Key classes

| Class | File | Purpose |
|---|---|---|
| `Bootstrap` | `src/Bootstrap.php` | DI setup, routing, middleware, path resolution |
| `Responds` (trait) | `src/Controller/Admin/Responds.php` | Shared answers of the admin controllers: `json()` (invalid UTF-8 substituted, `private, no-store`; escaping per controller = own `jsonFlags()`), `forbidden()`, `tooMany($response, $retryAfter)` (429 + `Retry-After`), `csrfFields()` — use it, no own copies |
| `SetupController` | `src/Controller/Admin/SetupController.php` | First-run admin account creation |
| `ContentRepository` | `src/Service/ContentRepository.php` | Flat-file CRUD, front-matter parsing |
| `ContentIndex` | `src/Service/ContentIndex.php` | Compiled index of pages + collections (structure, front matter, translations), freshness `mtime` / `version`, change sets |
| `DocumentIndex` | `src/Service/DocumentIndex.php` | Base of `SearchIndex` / `RelationIndex`: SQLite file (open, replace when corrupt, warnings), fingerprint, sync against `ContentIndex::documents()`, schema lookups |
| `SearchIndex` | `src/Service/SearchIndex.php` | FTS5 index `writable/cache/search.sqlite`: text extraction, ranked matches |
| `ContentQuery` | `src/Service/ContentQuery.php` | `pages()` / `collection(name, {...})` / `referrers()`: where, sort, paging over the index; visibility, language, access per candidate |
| `StreamRecords` | `src/Service/StreamRecords.php` | Admin stream records view: one page of a stream's children in any state, filters (state, template, select fields, title), direction |
| `ItemList` | `src/Service/ItemList.php` | Admin collection item list: search, state / select filters, sort, one page |
| `ListFilters` | `src/Service/ListFilters.php` | Shared by `StreamRecords` + `ItemList`: text match, select filters, page slice, query string, pager |
| `ListColumns` | `src/Service/ListColumns.php` | Columns of an admin content listing (`list:` in `_collection.yaml`, or a stream child template's manifest): normalize, cell values + sort keys, sort; items and pages |
| `QueryResult` | `src/Service/QueryResult.php` | Iterable page of a query: `items`, `total`, `page`, `pageCount`, `hasNext()` |
| `RelationIndex` | `src/Service/RelationIndex.php` | Reverse relations of `options_from` selects in `writable/cache/relations.sqlite` |
| `SearchLog` | `src/Service/SearchLog.php` | Opt-in log of public search queries (`writable/search-log.sqlite`): best-effort record, prune, report for the admin "Search log" |
| `ContentSearch` | `src/Service/ContentSearch.php` | Search rules: public `site()` (live, language, access, collections opt-in), admin `admin()` (all states, group roles) |
| `Page` | `src/Service/Page.php` | Page entity |
| `PageRenderer` | `src/Service/PageRenderer.php` | Markdown + block rendering, cache |
| `BlockRegistry` | `src/Service/BlockRegistry.php` | Block schema/template loading; `defaults()` builds a seeded block from schema defaults |
| `TemplateBlocks` | `src/Service/TemplateBlocks.php` | Resolves per-template `allowedBlocks` / `defaultBlocks` / `fields` / `blocks` / `textBlock` from `<template>.blocks.yaml` |
| `PageFields` | `src/Service/PageFields.php` | Page-level fields: typed read, sanitized write into `Page::$extra`, asset-resolved values for templates; `sanitizeValue()` also for collection items |
| `Languages` | `src/Service/Languages.php` | `languages` config: codes, default, current request language, prefixes / `url()`, translation file names |
| `LanguageMiddleware` | `src/Middleware/LanguageMiddleware.php` | Strips the language prefix before routing, sets the current language + Twig globals |
| `SiteStrings` | `src/Service/SiteStrings.php` | `t('key')` site strings from `site/lang/<lang>.yaml` (fallback default language) |
| `Visibility` | `src/Support/Visibility.php` | Status / PublishAt / ExpireAt / Listing rules shared by pages and collection items: state, next transition, 404 vs 410, admin form input |
| `VisibilityHorizon` | `src/Service/VisibilityHorizon.php` | Stores the next scheduled transition as a cache entry; flushes `FileCache` when it passes (checked once per request in `PageRenderer::render()`); each scan dispatches `visibility.changed` for what passed since the previous scan (marker `cache/.visibility-scanned`, survives flushes) |
| `ContentVersion` | `src/Support/ContentVersion.php` | Optimistic locking of the page / collection-item edit forms: `base_version` (16-hex sha1 of the content file, `none` = no file) checked on update ⇒ 409 + "overwrite anyway" (`force_overwrite=1`) |
| `PageMoves` | `src/Service/PageMoves.php` | Record of admin page moves / renames (`writable/page-moves.json`): a save to an old address finds the page's new one; item renames too (keys `item:<name>/<slug>`) |
| `FrontMatter` | `src/Support/FrontMatter.php` | Front-matter codec (pages + collection items); single-line values verbatim, YAML blocks for multi-line / arrays |
| `FieldSchema` | `src/Support/FieldSchema.php` | `normalize()` schema fields, dict or list form (README "Field schemas") → list with `name`, `item` → `item_fields`; every reader of a raw schema goes through it |
| `Deprecation` | `src/Support/Deprecation.php` | `warn($logger, $dir, $id, $message)`: `app.log` line at most once a day per id (marker `cache/.deprecated-<id>`) |
| `RequiredFields` | `src/Support/RequiredFields.php` | `required: true` / list `min:` check of page, block and collection fields when publishing |
| `RequiredCheck` | `src/Service/RequiredCheck.php` | Required fields of a page (manifest + blocks) or collection item — admin saves and `console fields:check` |
| `PasswordReset` | `src/Service/PasswordReset.php` | Admin password-reset e-mail after the response; outcomes logged, never shown |
| `AfterResponse` | `src/Support/AfterResponse.php` | Jobs run after the response is sent (reset / sign-in link mail) |
| `TwoFactor` | `src/Service/TwoFactor.php` | Admin two-factor sign-in (TOTP) on Delight's 2FA tables: encrypted seed, setup, code check ±1, sign-in end, recovery codes, disable, policy `admin.require2fa` |
| `TrustedDevices` | `src/Service/TrustedDevices.php` | "Trust this device" after the 2FA code: hashed tokens per account, cookie, check, list, forget |
| `TwoFactorNotice` | `src/Service/TwoFactorNotice.php` | E-mail to the owner when 2FA is turned on / off or recovery codes are renewed |
| `SecretBox` | `src/Support/SecretBox.php` | libsodium secretbox for small stored secrets (`s0e1:` values) |
| `QrSvg` | `src/Support/QrSvg.php` | Inline SVG QR code (bacon/bacon-qr-code) for the 2FA setup |
| `AccountLinks` | `src/Service/AccountLinks.php` | Reset / sign-in / invitation links an admin sends to another account (Users screen) |
| `MemberLinkMail` | `src/Service/MemberLinkMail.php` | The member sign-in link e-mail (site `emails/login-link.twig` or lang strings), self-service + admin-sent |
| `UserRepository` | `src/Service/UserRepository.php` | Wrapper around Delight\Auth |
| `FileCache` | `src/Service/FileCache.php` | File-based cache (get/set/flush; `flushedAt()`) |
| `CspNonce` | `src/Support/CspNonce.php` | Admin CSP nonce per request (`SecurityHeadersMiddleware`, Twig `csp_nonce()`) |
| `Session` | `src/Support/Session.php` | Lazily started PHP session (see "Sessions & HTTP caching") |
| `PageCache` | `src/Service/PageCache.php` | Cache-Control / Last-Modified / 304 of public pages |
| `MediaService` | `src/Service/MediaService.php` | Page-local asset storage + ref resolution; also serves collection assets via `_collections/` prefix |
| `MediaMeta` | `src/Service/MediaMeta.php` | Per-file image defaults (`_media.yaml`: alt, title, caption, copyright per language), admin editor + prefill, Twig `image_meta()` |
| `UploadRules` | `src/Service/UploadRules.php` | Upload limits: site-wide `media` config, field `max_size` / `accept` looked up by the posted field id, chunk size, admin display |
| `UploadChunks` | `src/Service/UploadChunks.php` | Chunked admin uploads: append in order, resume offset, assemble, prune |
| `AssetController` | `src/Controller/AssetController.php` | Serves `/media/{path:.+}` and `/thumb/{spec}/{sig}/{path:.+}` |
| `ThumbService` | `src/Service/ThumbService.php` | `\|thumb` / `\|thumb_srcset` Twig filters: signed thumbnail URLs, lazy GD generation into `cache/thumbs/` |
| `Slug` | `src/Support/Slug.php` | URL slug + filename slugification; `label()` = folder name → readable label |
| `CollectionItem` | `src/Service/CollectionItem.php` | Headless content item entity (no URL) |
| `CollectionRepository` | `src/Service/CollectionRepository.php` | CRUD for Collections + items, reads `_collection.yaml` schemas |
| `CollectionController` | `src/Controller/Admin/CollectionController.php` | Admin CRUD for collections and items |
| `NavGroups` | `src/Service/NavGroups.php` | Admin menu groups: collections (`group:`) + page subtrees (`Group:` front matter), `_groups.yaml`, role access |
| `TaskRegistry` | `src/Service/TaskRegistry.php` | Site tasks (`site/tasks/*.php`): load, role access, param validation, run in-process (lock, output capture), run status |
| `TaskRuns` | `src/Service/TaskRuns.php` | Run records in `writable/logs/tasks/runs/` (meta JSON + live JSONL output), pruning |
| `TaskLauncher` | `src/Service/TaskLauncher.php` | Background start of a run: spawn `console task:worker` / fastcgi_finish_request / inline |
| `TaskHooks` | `src/Service/TaskHooks.php` | Content events → tasks subscribed via `on` |
| `TaskContext` | `src/Service/TaskContext.php` | What a task's `run` closure gets: params, event, output, content services |
| `TaskController` | `src/Controller/Admin/TaskController.php` | Admin list / form / run page with live output / run-status JSON |
| `AccessPolicy` | `src/Service/AccessPolicy.php` | `access` config: which pages / media need a signed-in visitor, front-matter `Access:` inheritance |
| `Visitor` | `src/Service/Visitor.php` | Public-site identity: guest passes, member sign-ins, staff; queues the pass cookie |
| `PassStore` | `src/Service/PassStore.php` | `station0_passes` table (hashed tokens, expiry, sliding renewals) |
| `Members` | `src/Service/Members.php` | Accounts for the public site: find, verify password, create (`member` role), set password |
| `LoginLinks` | `src/Service/LoginLinks.php` | One-time sign-in links (`station0_login_links`) |
| `RateLimiter` | `src/Service/RateLimiter.php` | Fixed-window limiter with lockout (`station0_throttle`); `hit()` in one write transaction, `release()` gives an attempt back (count before the check, 0.60.4) |
| `MemberAuthController` | `src/Controller/MemberAuthController.php` | Public sign-in routes under `access.loginPath` |
| `ActionRegistry` | `src/Service/ActionRegistry.php` | Site actions (`site/actions/*.php`): load + validate definitions |
| `ActionContext` / `ActionState` | `src/Service/Action*.php` | What an action handler gets; session-backed per-action state + flash |
| `Events` | `src/Support/Events.php` | Content event dispatcher (`page.saved` …); admin controllers dispatch, plugins + `TaskHooks` listen |
| `Plugins` | `src/Plugin/Plugins.php` | Loads enabled plugins from `plugins` config, aggregates their declarations, notFound chain, target matching |
| `Registrar` | `src/Plugin/Registrar.php` | What a plugin's `register()` declares; `get()` = container access at runtime |
| `BasePlugin` | `src/Plugin/BasePlugin.php` | Options merged over `defaults()`, checked in `configure()`, `config()` |
| `TwigExtension` (plugin) | `src/Plugin/TwigExtension.php` | Plugin Twig functions/filters/globals + `head_tags()`, `plugin_nav()`, `plugin_panels()`, `plugin_badges()` |
| `PluginFields` | `src/Plugin/PluginFields.php` | Plugin page-field sections (`Registrar::pageFields()`): form sections, `placement` seo \| meta \| content (0.68.4, `@admin/pages/_plugin_fields.twig`), apply, prefixed storage, select `options` closure ⇒ `Support\LazyOptions` (0.68.6: once per request, null = failed + logged; resolved only by `FieldOptions` for sections the user sees ⇒ `options_failed`, `typeahead` ≥ `TYPEAHEAD_MIN` 15 ⇒ `select[data-typeahead]`, chips.js `enhanceSelect()`; tests `PluginSelectOptionsAppTest`), `values()` / `resolved()` |
| `FieldDefaults` | `src/Plugin/FieldDefaults.php` | `Registrar::fieldDefault()`: start values of a template's page fields on the new-page form, per signed-in user |
| `Migrations` | `src/Plugin/Migrations.php` | Plugin SQLite migrations, once each, tracked in `station0_migrations` |
| `PluginSettings` / `SettingsStore` | `src/Plugin/PluginSettings.php`, `SettingsStore.php` | Admin-editable plugin options (`Registrar::settings()`): form, save + validation, merge into options; `site/content/_plugins/{name}.yaml` |
| `Redirects\Store` / `Matcher` / `Redirector` | `src/Plugin/Redirects/` | Redirect manager: rules file + compile, lookup, 404/410 + force responses |
| `Analytics\Collector` / `Store` / `Report` | `src/Plugin/Analytics/` | Cookieless analytics: count page views after the response, `writable/analytics.sqlite`, rollups, Traffic report |
| `ContentRights` | `src/Service/ContentRights.php` | Contributor rules (0.52): `mayPublish()`, `restricted()`, own = `CreatedBy:` + every language version draft / pending; `maySeePage/Item`, `mayEditPage/Item(Ref)`, `mayEditSubtree`, `mayPreviewPath`, `statusFor($action, $posted)`, `transition()` |
| `ReviewQueue` | `src/Service/ReviewQueue.php` | Entries in review (all languages) the user may open, own drafts of a contributor — dashboard + sidebar count |
| `ReviewNotice` | `src/Service/ReviewNotice.php` | Review e-mails: reviewers on submit, the author on publish / return; never throws |
| `Revision` | `src/Support/Revision.php` | Pending revisions (0.57): `*.pending[.lang].txt` next to the live file — name, read, write, mark, delete |
| `Csv` | `src/Support/Csv.php` | Admin CSV downloads: `response($response, $filename, $rows)`, `write()`, `cell()` defuses formulas (visitor-supplied text) |
| `Text` | `src/Support/Text.php` | HTML / Markdown → one-line plain text, cut at a word (`plain()`, `fromMarkdown()` with its own converter: raw HTML dropped, not escaped); old name `Plugin\Seo\Text` = deprecated subclass |
| `ContentDiff` | `src/Support/ContentDiff.php` | Word diff of two texts / lists, escaped HTML — used by `EntryDiff` |
| `EntryDiff` | `src/Service/EntryDiff.php` | Comparison of two versions of an entry in the form's words: fields, list rows, blocks (added / removed / moved) — revision review, history, edit conflicts |
| `ContentHistory` | `src/Service/ContentHistory.php` | Previous versions of pages / items per language in `writable/history/`: record, prune, move, delete, read |
| `TextState` | `src/Support/TextState.php` | "Did this save change the text?" — semantic comparison of two content files |
| `TimeLimit` | `src/Support/TimeLimit.php` | `start($seconds)` / `restore($before)` around long work: the only caller of `set_time_limit()` (guard `tests/Support/TimeLimitTest.php`) |
| `Roles` | `src/Support/Roles.php` | Role ladder `admin` ⊃ `chief-editor` ⊃ `editor` ⊃ `contributor` (`INCLUDES`); `mayPublish()` = editor or above, or no contributor role: `granting()` / `grantingMasks()` for every role check (`RoleMiddleware`, `admin.can` → plugins, `NavGroups`, `TaskRegistry`), `expand()` for `admin.roles`, `assignable()` (UserController: chief editor = every role but admin), `top()` (sidebar / profile label). Chief editor adds: `/users` (route role `chief-editor`), `search-log/clear`, all redirect rules (`isChief` in `admin.user`). Tests: `tests/Support/RolesTest.php`, `tests/Admin/ChiefEditorAppTest.php` |
| `BotCheck` | `src/Support/BotCheck.php` | Bot user agents, missing `Accept-Language`, prefetch — the one rule of analytics and the search log |
| `ClientIp` | `src/Support/ClientIp.php` | Client address / https behind trusted proxies (config `proxy`: `trusted` auto \| `*` \| CIDRs, `ipHeader`, `protoHeader`); `fromRequest()`, `isPrivate()` |
| `Charts` | `src/Support/Charts.php` | Inline SVG `spark()` / `bars()` (comparison line) for admin screens + plugins; `bars()` = `div.s0-chart` > stretched svg + HTML labels (0.60.2, text in a stretched svg is distorted), `dayLabel($day, t.chart_day)` = day in the admin's language, `parts` = stacked bar (0.60.3: the 404 trend `Redirects\Charts::trend()` uses it); look in `admin.css` "Charts" |
| `LocalFormat` | `src/Support/LocalFormat.php` | Dates, numbers, sizes in the admin's language (container; core strings `date_day`, `date_time`, `number_decimal`, `number_thousands`; unknown locale ⇒ English; every space = nbsp): `date()`, `dateTime()`, `number($v, ?$decimals)`, `size()`; Twig `\|admin_date` `\|admin_datetime` `\|admin_number` `\|admin_size`, JS via `admin_separators()` ⇒ `Station0Upload.formatSize()`. Admin templates (core + plugins) never use `\|date('…')` / `\|number_format` for display — guard `tests/Support/LocalFormatTest.php`; also `UploadRules` `maxLabel`, upload JSON `sizeLabel`, `Charts::bars(format:)`, preview bar. Not for the public site (`image_info().sizeLabel` = `ByteSize::format()`). App test `tests/Admin/LocalFormatAppTest.php` |
| `Typography` | `src/Support/Typography.php` | Language rules for rendered text (quotes, non-breaking spaces, dashes): Markdown AST + `\|typo` |
| `PasteMarkdown` | `src/Support/PasteMarkdown.php` | Clipboard HTML (Word, Google Docs, web) → clean Markdown for the admin editors (`POST {adminPath}/paste`, `PasteController`); `segments()` for "paste as blocks" |
| `PasteTarget` | `src/Support/PasteTarget.php` | Block schema `paste:` hint → the fields that take pasted images (`pasteTargets`) |
| `RemoteImageFetcher` | `src/Service/RemoteImageFetcher.php` | SSRF-guarded download of a paste's remote images (`POST {adminPath}/paste/import`) |

## Local development

To test the library against a real skeleton:

```bash
# In skeleton's composer.json, use path repository:
{
  "repositories": [{"type": "path", "url": "../station0"}],
  "require": {"lexislav/station0": "*@dev"}
}
composer install
```

## Block schema format

`site/templates/blocks/{type}/schema.yaml` uses a dict of fields keyed by name. `PageController::normalizeFields()` converts it to an array with `name` injected, and `item:` to `item_fields:` for list fields.

```yaml
label: Gallery
icon: "🖼"        # optional: add-block list icon (inline <svg> or text / emoji)
paste: images     # optional (0.45): target of "Split into blocks" (Support\PasteTarget)
fields:
  columns:
    type: number
    label: Columns
    default: 3
  images:
    type: list
    label: Images
    item:
      src:
        type: image   # renders upload button in admin
        label: Image
      alt:
        type: text
        label: Alt text
```

Supported field types: `text`, `textarea`, `markdown`, `image`, `file`, `number`, `select`, `boolean`, `color`, `list`,
and the display-only `info` (Markdown `text`, never stored).
**`markdown` (0.33, rich text):** stored like `textarea` (`PageFields`
sanitize `rtrim`); admin = ToastUI over a hidden `<textarea>` in
`.md-field` (`_fields.twig`, `collections/_fields.twig`),
`admin/assets/markdown-field.js` `Station0Markdown.init(root, {dark,
upload, paste, i18n})` (edit.twig: on load + `addBlock()`, `destroy()` in
`removeBlock()`; collection form loads ToastUI only when a schema has the
type), every change → textarea + bubbling `input`; `_required_fields.js.twig`
treats `[hidden]` like `type=hidden`. Render: `PageRenderer::resolveFields()`
= `MediaService::resolveFieldRefs(…, $markdown)` with `richText()` ⇒
`Support\RichText` (`html`, `markdown`, `text()`; '' when empty), used for
block data, `PageFields::resolved()` (renderer injected), SEO `Markdown`
blocks; Twig safe class (`EscaperRuntime::addSafeClass`, Bootstrap), the
`markdown` filter returns `RichText::$html`. Collection items keep raw
`extra`. List sub-fields: `textarea` = plain textarea; `markdown`
(0.44.2) = `.md-field[data-lazy]` (`_fields.twig` macro `mdAttrs()`,
`createListItem()` / `mdAttrs()` in edit.twig, `.field--md` = own row
unless `width:`) — `markdown-field.js` `lazy()` puts a `.md-preview`
(`previewText()`, `data-empty` / `data-edit` = `list_md_*`) and builds the
editor on `mousedown` (default prevented, else the caret stays in the last
editor) / `focus`, caret via `moveCursorToEnd(true)` after a tick;
`init(div)` in `createListItem()` (works detached), `destroy(row)` before
`.list-item-remove`; SortableJS moves the node, so editors survive.
Tests: `MarkdownFieldAppTest`, `tests/js/markdown-lazy.test.mjs` via
`MarkdownLazyJsTest`.
SearchIndex: `markdownText()`. **`format:` (0.43)** `inline | basic | full`
(default; unknown ⇒ full) — `Support\MarkdownFormat` (`of()`,
`normalize()`, `allowsImages($field)` = full + `images: true` (the
default has no image button since 0.43; stored images still render),
`restrict(Document, $format, $images)`: reverse-order AST pass, headings /
code / HTML blocks / table rows ⇒ paragraphs, lists + quotes unwrapped
unless basic, inline code kept (0.43.1), images / rules / task boxes dropped,
emptied links / paragraphs removed). Render: `resolveFieldRefs` passes
`MarkdownFormat::of($field)` ⇒ `richText(…, $format)` ⇒ `markdown(…,
$format)` ⇒ `toHtml()` parses (not `convert()`) when restricted; Twig
`|markdown(base, format)`. Admin: `.md-field[data-format][data-images]` ⇒
`markdown-field.js` `TOOLBARS` (`toolbar(format, images)`: `heading` =
the text-style picker, `image` before `link` only in full + images), no
image hook action without images, `paste.js`
`opts.format` + `images: false` ⇒ `POST /paste` `format`, `images=0` (PasteController:
convert, render restricted, convert again; `skippedImages`), data:/blob:
images not uploaded, ToastUI copies (`data-pm-slice`) cleaned too. Stored
Markdown never rewritten. **`tools:` (0.48)** narrows the format to the
listed buttons (`MarkdownFormat::TOOLS`, `tools()` / `normalizeTools()`:
known names in TOOLS order, none valid ⇒ null = no option; `allowed($format,
$tools, $images)` = format set ∩ tools; `allowsImages()` also needs `image`
listed; `attributes()` = Twig `markdown_attrs(field)` ⇒ `data-format`,
`data-tools`, `data-images` in both `_fields.twig`, edit.twig `mdAttrs()`
via `Station0Markdown.toolsOf()`). `restrict($doc, $format, $images,
$tools)`: one node pass over the allowed set (Strong / Emphasis /
Strikethrough / Link unwrapped, Code ⇒ Text, ListItem / ListBlock by
`ul` / `ol`, BlockQuote, Heading, code blocks, Table, hr, task, Image;
HtmlBlock only below full). Callers: `PageRenderer::markdown()` /
`richText()` (4th arg), `MediaService::resolveFieldRefs()`
(`MarkdownFormat::tools($field)`), Twig `|markdown(base, format, tools)`,
`PasteController` (`tools` posted ⇒ restricted, images kept when allowed).
JS: `toolbar(format, images, tools)` filters groups, drops empty ones;
`create()` `opts.tools`; paste.js `restricted()` (no images or tools) vs
`noImages()`. Tests: `tests/Admin/MarkdownFieldAppTest.php`,
`tests/Support/RichTextTest.php`, `tests/Support/MarkdownFormatTest.php`,
`PasteAppTest`. Any field may set
`width: 1/2 | 1/3 | 2/3 | 1/4 | 3/4` (admin form grid).
`required: true` (any input type; also list `item:` sub-fields) and `min: N`
on a `list` (rows; `required` on a list = `min: 1`) — `Support\RequiredFields`
(reference `docs/required-fields.md`): checked only when the page / item is
saved as published (`applies()`; drafts / archived save incomplete), by
`PageController` store / update / `updateTranslation()` (page fields +
blocks of `parseBlocks()`, builder only; translation skips `translate: false`)
and `CollectionController` store / update / translation → 422 with the input
kept, `requiredMissing` → `@admin/_required_missing.twig` (block, row,
sub-field, `min`). A required `boolean` must be checked; `info` never counts;
plugin field sections (`ignoreRequired`) and task params keep their own rules.
Forms: `_fields.twig` / `collections/_fields.twig` add `.req-mark` +
`data-required` (lists `data-min`); `_required_fields.js.twig` sets
`required` while `#visibility-status` = published (not hidden / read-only
inputs), opens a collapsed block on `invalid`, and on submit (capture) checks
hidden / read-only `[data-required]` + row counts itself (`.req-missing`,
`.req-error`, opens tab / block); JS-built list rows (`reqAttr()` in
`edit.twig`) too. `Service\RequiredCheck` (container; `page()` / `item()` /
static `itemMissing()`, blocks via static `PageRenderer::blocksOf()`) is
shared by the controllers and `console fields:check [--template=a,b]
[--collection=c]` (published content per language, exit 1 on gaps). A 422
re-render of the page form starts with Save enabled (`rerendered`). Tests: `tests/Support/RequiredFieldsTest.php`,
`tests/Admin/RequiredFieldsAppTest.php`.
Rich text in a block = a `textarea` rendered with `{{ block.body|markdown }}`
(alias `markdown_to_html`): `PageRenderer::markdown()`, the text-block path —
page-local images resolved against `page_path` (passed by
`BlockRegistry::render()`) or `page`, plus thumbnails; an explicit page /
collection item / path argument overrides. A template that throws renders as
`<!-- block:<type> render error -->` and is logged (message in the comment
with `debug`).
`number` accepts decimals by default (`step="any"`); optional `step`, `min`, `max`
keys map to the input attributes.
`textarea` grows with its text (`data-autogrow`: CSS `field-sizing: content`,
fallback `admin/assets/autogrow.js`, min 3 lines, no resize handle) unless the
schema sets `rows: N` (1–99, else ignored) = fixed `rows="N"`, resizable
(`pages/_fields.twig`, `collections/_fields.twig`; the collection `#f-body`
grows too). Text blocks: ToastUI `height: 'auto'`, `minHeight: '160px'`, toolbar
sticky under `.edit-head` (`--edit-head-h`). Tests:
`tests/Admin/TextareaAutogrowAppTest.php`.
**Layout block (0.60, `type: columns`):** core block, no schema dir;
offered only when the template's `allowedBlocks` lists `columns`
(`TemplateBlocks::columns($t)` = `{enabled, allowed, layouts}`; manifest
`columns: {allowedBlocks, layouts}`; `allowed` default = palette minus
`columns`; a list of only `columns` ⇒ unrestricted). Body: `layout`
(`Support\Layout::LAYOUTS` 1-1 1-2 2-1 1-1-1 1-1-1-1, unknown ⇒ by count),
`stack: reverse` (2 cols), `columns: [{blocks: […]}]`, extra columns
folded into the last. `Support\BodyBlocks::parse($body)` = the one "is this
body a block list?" rule (YAML list whose first element has a `type`, `[]` =
no blocks, else null = Markdown; `PageRenderer::blocksOf()` = `parse() ?? [text block]`);
later elements come as stored, `typeOf()` = the type one renders as (no
`type` ⇒ `text`, scalar ⇒ null = skipped). Writers never drop them:
`BlockMerge::align()` puts left-over elements at the end when a list has an
untyped one, `PageController::formBlocks()` opens `{body: …}` as text,
others as the `.is-unsupported` placeholder. Walkers there (`isContainer()`,
`columns()`, `each()` paths `[i, 'columns', c, 'blocks', j]`, `flatten($b,
$allowed)`, `supported()`) — used by SearchIndex / RelationIndex (FORMAT
3; items skip containers), `RequiredFields::missingInBlocks()` (+
`layoutLabel`, `column`), `BlockMerge` (nested keys `i.c.j`, layout /
stack shared, `alignColumns()`), SEO `Markdown` / `Resolver::faq()`,
`diffRows()`, `UploadRules::forPage()`. Render: `PageRenderer::renderColumns()`
(ctor `columns` closure + `BlockSizes`), template = site
`blocks/columns/template.twig` else `@station0/blocks/columns.twig`
(namespace `station0` = `templates/`); vars `layout`, `columns` (`html`
Markup, `fraction`, `span12`, `index`, `empty`, `blocks`); nested blocks get
Twig `container`; unsupported nested ⇒ `<!-- block:x not supported in
columns -->`; `columns: false` fields dropped when nested; text images
capped at the column width. `Support\BlockSizes` (config `blocks`
contentWidth / gap / stackBelow / edge) ⇒ Twig `block_sizes(map,
default)`. `BlockRegistry::available()` never lists `columns`;
`signature()` adds `*.blocks.yaml` + the site columns template. Admin:
`_block_item.twig` (`nested`, `.is-layout` picker / `.col-grid` /
`.col-blocks` recursion, `.is-unsupported` placeholder with `.block-raw`
JSON, `.layout-remove` question). Data without an input survives a save:
a top-level type not in `blockTypesMap` (no schema, or not offered by the
template: `siteBlockTypes` picks the note) is the same placeholder; a known
block with undeclared keys carries `.block-raw` (Layout: its own keys only),
list rows / `.col` carry `data-raw`, and `blockData()` / `collectFields()` lay
the inputs over it (`parseRaw()`). In a shared list `BlockMerge::stripData()`
drops undeclared row keys equal to the default's. No blocks ⇒ `EMPTY_BODY`:
`''`, on a translation of a page with blocks `[]` (an empty body there follows
the default). Tests: `tests/Admin/BuilderRoundTripBrowserTest.php` (the real
form in headless Chrome, trait `HeadlessChrome`), `BuilderKeptDataAppTest.php`.
Also edit.twig `#col-add-menu`
(`columnTypes`), `addBlock(type, into, before)`, `blockData()` /
`collectBlocks()` (top level), Sortable group `blocks` (`initBlockSortable()`,
put = `Station0Columns.canPut()`), ← / → `moveToColumn()`, `setLayout()`
(merge + Undo), `removeLayout(keep)`, lazy nested text (`lazyText()`),
`admin/assets/columns.js` (`Station0Columns`, pure). Tests:
`tests/Routing/ColumnsRenderAppTest.php`, `tests/Support/BodyBlocksTest.php`,
`tests/Admin/ColumnsAdminAppTest.php`, `tests/js/columns.test.mjs` via
`ColumnsJsTest`.
**Unknown blocks (0.60.17):** a type with neither schema nor template
(`BlockRegistry::typeKnown()` / `known()`; `text`, `columns` always known) is
not rendered (comment), not searched (`SearchIndex::bodyText()`), a locked
placeholder in the form (`unknownBlockTypes`, `block_gone`) and never dropped
by a save (`BlockMerge::align(…, $known)` keeps leftovers at the end). Data
goes only by × in the form or `Service\UnknownBlocks::remove()` —
`UnknownBlocksController` `GET {adminPath}/settings/unknown-blocks`, `POST
…/remove` (admin; `type`, `entries[]`, `versions[]` = ContentVersion of all
the entry's files, changed ⇒ skipped). All languages at once (blocks pair by
index), body only (`FrontMatter::replaceBody()`, other blocks' text kept), an
emptied translation ⇒ `[]`, no event. `find()` reads every body: that screen
only. Pending revisions are not listed. Tests:
`tests/Admin/UnknownBlocksAppTest.php`.
**Pictures in the editor (0.63):** `markdown-field.js` `pictures(editor,
base)`, `create()` / `init()` opt `mediaBase` (`Station0Markdown.mediaBase(
pagePath)`: `/media/<path>`, home `/media/~`, '' = unsaved ⇒ empty `src`; item
= `/media/_collections/<name>/<slug>`). The ProseMirror node and the Markdown
hold the stored reference; only the drawn `<img src>` (node view wrapped by
`view.setProps()`) is `pictureUrl(ref, base)` = `MediaService::resolveRef()`'s
rule. Never put the address into the node: `htmlAttrs.src` or ToastUI's
`customHTMLRenderer` leak it. `data-md-src` on the drawn `<img>` = the reference,
read back by `parseDOM`; `data-md-ref` (node `htmlAttrs`, clipboard) =
destination + title as typed (`typedRef()` checks it against the url), written
back by the `image` convertor. Hidden Markdown preview: `beforePreviewRender` turns `<img` into `<br` (loads nothing).
Tests: `tests/js/browser/pictures.html` via `PicturesBrowserTest` (+ the
rendered forms).
**One editor (0.45.1):** text blocks and markdown fields are both
`Station0Markdown.create(holder, {value, format, images, minHeight, dark,
upload, paste, onChange, modeSwitch: {parent, before}, i18n})` — the only
`new toastui.Editor` (edit.twig `initTextEditor()` passes the block header
as `modeSwitch`; `remove()` swallows ToastUI's destroy error after the
move; `syncTheme(dark)`). Toolbar = ToastUI items restyled in `admin.css`
"Markdown editor" (icons = CSS masks `--md-i-*` over currentColor, letters
for B / I / S / quote; `.active` = `--accent-soft` / `--accent-strong`) +
the custom item `s0heading` = `headingPicker()` (`.md-heading`: button
`aria-haspopup="menu"`, `menuitemradio` items for `LEVELS` 0 / 2 / 3 / 4,
no H1; level read from the WYSIWYG selection / the Markdown line,
`applyLevel()` = `exec('heading')`, level 0 in Markdown mode rewrites the
line). Labels: lang `md_text_style`, `md_paragraph`, `md_heading`.
**Stored text (`guard()`):** wraps `getMarkdown()` / `setMarkdown()` per
editor: unchanged since loading ⇒ the stored text, in either mode.
**Hard breaks (`hardBreaks()`):** ToastUI's WYSIWYG has no node for them
(joined the words); its lines of a paragraph are paragraph nodes, so the
line after a break carries `htmlAttrs` `data-hard-break`. Hooks per editor,
before the text is loaded: `convertor.toWwConvertors.linebreak` (+
`softbreak` inside bold / links), `toMdConvertors…paragraph` =
`writeLine()` (0.60.12, replaces ToastUI's outside tables: `\` only with
text after it, also for a paragraph starting with a break; empty lines never
`<br>`, the site escapes HTML; `escapeLineStart()` = `+ `, `1. `, `# `, `>`,
`===` … stay text), `parseDOM` keeps the mark on copy /
paste, Shift+Enter makes one (not in tables, headings, code). Paste:
`Station0Markdown.pasteLines()` (paste.js) = `<br>` ⇒ marked line, an
empty line between paragraphs. `block-split.js` drops the `\` at the cut.
Real bundle in headless Chrome: `tests/js/browser/hard-breaks.html` via
`HardBreaksBrowserTest` (skipped without Chrome). Tests:
`tests/js/markdown-field.test.mjs` (minimal DOM) via
`tests/Admin/MarkdownFieldJsTest.php`, `MarkdownFieldAppTest`.
Inputs are rendered by the shared `admin/templates/pages/_fields.twig` partial
(used for blocks and page fields); `collectFields()` in `pages/edit.twig`
serializes them.

### Select options (`FieldOptions`)

`select` options are resolved by `Station0\Service\FieldOptions::resolveFields()`
(called from `PageController::blockTypeData()` and `CollectionController`'s form
actions, recursing into list `item_fields`). Each select gets `options`
(`[{value,label,group}]`) and `option_groups` (`[{label, options}]`); the admin
renders them through `admin/templates/_select_options.twig` (server) and
`selectOptionsHtml()` in `pages/edit.twig` (new list items, JS).

- Static: `options: [a, b]` | `{a: A}` | `[{value, label, group}]`.
- Data source: `options_from: collection:<name>` + optional `group_by`,
  `sort_by` (`-field` = desc, numeric-aware incl. decimal comma),
  `option_label` (`{title}`, `{slug}`, `{<extra field>}`), `placeholder`.
  Value stored = item slug. Data-source selects get an empty `—` choice by default.
- `options_from: collections` (all) | `collections:a,b` (listed, in order) —
  the editor picks the collection too: one `<optgroup>` per collection
  (schema `label`), value `<collection>/<slug>`, looked up with the one-arg
  `collection_item('a/slug')`. Extra label/sort field: `{collection}`.
- `options_from: pages` | `pages:/blog` (descendants of /blog, never /blog
  itself) + optional `template: article` (string or list). Published (live)
  pages only; value = URL path, looked up with `page(value)` (null when
  missing / not live). Label/sort/group fields: `title`, `slug`, `path`,
  `template`, `sort`, `date`, `parent`, `parent_title` + page fields
  (`page.extra`). Stored paths are not rewritten on page rename/move — the
  admin then shows the value as "(not found)".
- Multiple relations ("related articles") = a `list` field whose item has
  one `select` subfield, or a `select` with `multiple: true` (0.23): value
  = a list of option values (YAML list), `FieldSchema::isMultiple()` /
  `multiValues()` (trimmed, unique, order kept; also reads a single value
  and the rows of a one-select list, so a switched manifest keeps its
  content; single select reading a list = first value). Admin: chips,
  `@admin/_multi_select.twig` + `admin/assets/chips.js` (delegated; page /
  block forms: `collectFields()` reads `.chip-select[data-multi-field]` via
  `Station0Chips.values()`; collection forms post `name[]` + empty `name`
  marker, `CollectionController::extractExtraFields()`). Picker (0.54):
  `chips.js` hides the native `select.chip-add` (no-JS fallback, source of
  the options + labels) and adds `.chip-combo` = `input.chip-input`
  (`role=combobox`, `aria-activedescendant`) + `.chip-listbox` (groups =
  `role=group` + `.chip-group`), `.chip-live` (polite, strings in
  `data-*-label` of `_multi_select.twig`, lang `chip_*`); boxes added later
  via a MutationObserver (`Station0Chips.enhance()`); filter input events
  stop at the input (no dirty flag). Pure part `_pure` (`fold()`,
  `matches()`, `filter()` — prefix matches first per group, `move()`,
  `Picker` state machine: Enter adds / never submits, Esc closes then
  clears, Backspace in the empty input removes the last chip), tests
  `tests/js/chips.test.mjs` via `ChipsJsTest`. `Placeholders::fill()`: a
  list of scalars = values joined with ", " (JS mirror in
  `collections/form.twig` reads `name[]` chips). `required` / `min`
  count values (`RequiredFields`, client `.chip-select[data-min]`).
  `PageFields`, `BlockRegistry::fieldDefault()` (list), `RelationIndex`,
  `StreamRecords` filters (any value) and `ContentQuery` `where` handle it.
  Not inside list `item:` sub-fields. Tests: `tests/Support/MultiSelectTest.php`,
  `tests/Admin/MultiSelectAppTest.php`.
- `FieldOptions::initialValue()` is the select default used by
  `BlockRegistry::fieldDefault()`: explicit `default`, else `''` for
  data-source/placeholder selects, else the first static option.
- A stored value missing from the options is kept as a "(not found)" option.

## Multilingual content (`languages`)

Reference: `docs/multilingual.md`. Pages and collection items. Off unless `'languages' => ['cs' => [...], 'en' => [...]]` lists
two or more; first = default, no prefix; others under `/{code}`.
`languageFallback`: `404` (default) | `content`.

- **Storage:** `page.en.txt` next to `page.txt` (`Languages::translationFile()`),
  never a content file of its own (`contentFileIn()` skips it); `/media`
  refuses it. `ContentRepository::buildPage()` merges it over the default
  file (`mergeTranslation()`): translated keys win, `SHARED_KEYS` (template,
  sort, allowedchildtemplates, childorder, newlabel, group, listing, cascade, access) and
  `translate: false` page fields (`TemplateBlocks::sharedFields()`, closure
  wired in Bootstrap) always from the default; empty body → default body.
  Status / dates per translation (inherited when absent).
- **Language of a repository:** `ContentRepository::language()` = fixed by
  `in($lang, $withFallback)` (memoized clone) or `Languages::current()`.
  `in('')` = default. `'404'` mode: untranslated pages are null in `find()`
  and left out of `all()` / listings (translated sub-pages stay; the parent
  is structure). Admin uses `in($lang, true)` (default text, `translated`
  false). `AccessPolicy` reads `Access:` via `in('')`.
- **Translated slugs:** `Slug:` in a translation (not merged into `extra`)
  → `Page::$translatedSlug`; `Page::$publicPath` = parent's publicPath +
  translated-or-folder slug (= `urlPath` in the default language).
  Prefix matched case-insensitively (`Languages::split()`).
  `resolvePublicPath()` (public → folder, segment by segment, `slugMap()`
  per dir + lang in the shared `$slugMaps`, cleared on every write),
  `publicPathOf()` (folder → public, per segment, so untranslated pages
  and non-page paths keep their ancestors' slugs), `translatedSlugAvailable()` (admin
  422 `lang_slug_taken`). `PageController` 301s a live page asked by a
  non-canonical URL (folder slug, case, slash — see "Public URLs"). `url()` / `translations()` / `localize()` map folder
  paths to public ones; `url()` and `localize()` share
  `LanguageMiddleware::localizeTo()` (external, relative, prefixed, admin,
  `/media`, `/thumb` left alone). `page.saved` from a translation carries
  `public_path` (+ `previous_public_path` when the slug changed).
- **Page:** `lang`, `translated`, `translationFile`, `translations` (codes),
  `translatedSlug`, `publicPath`. `urlPath` = folder path (identity) —
  templates link with `url(page)`.
  `save()` of a page read in another language → `saveTranslation()`
  (title, metatitle, status/dates, author, updated, body, extra minus shared).
  `deleteTranslation()`; `delete()` removes translations with the dir;
  `rename()` / `move()` carry them; `mtime()` = max of both files.
- **Twig:** globals `lang`, `languages`; functions `url()`, `translations(page)`,
  `t(key, params, default)` (function — the admin `t.key` global is separate).
- **Cache:** `PageRenderer` key + `:{lang}`; `VisibilityHorizon` scans every language.
  `in()` views share `$parsedCache`, `$warnedDirs` and `$translationsOf`
  (per-file language list) with the base by reference; `forgetDir()` on
  rename / move / delete. `translations()` is memoized per request and
  filtered by AccessPolicy like the listings.
- **Redirects after routing:** `LanguageMiddleware::localize($request, $path)`
  (request attribute closure) keeps a local path in the request's language;
  used by `Redirector::respond()` for neutral rules (folder-path targets;
  `lang:` rules match `station0.publicPath` and get the prefix only —
  `Compiler` puts them in `lang[code]` maps, `Matcher::match(..., $lang,
  $publicPath)` tries them first; auto rules via `recordMove(..., $lang)`;
  404 log stores the prefixed path),
  `AccessMiddleware` (`access.redirect`), `ActionContext::redirect()` / `back()`.
  Skips already prefixed paths, external URLs, admin / `/media` / `/thumb`.
  The preview bar's edit link carries `?lang=`.
- **Admin:** `?lang=en` on `/pages/{path}/edit|update|delete` (delete = the
  translation only, event `page.translation.deleted`); `page.saved` gets
  `lang`. Partials `pages/_language_tabs.twig`, `_language_badges.twig`;
  `_visibility_fields.twig` hides listing / cascade with `translation`.
  `?from=default` on a translated tab reloads the form with the default text
  (`fromDefault`, pages + collection items). Tree filter "Not translated:
  <lang>" is client-side JS in `pages/list.twig` on `.badge-lang.missing[data-lang]`.
  **Show original (0.44.3):** toggle `[data-orig-toggle]` in
  `_language_tabs.twig` (translation tabs) ⇒ `html.show-original`
  (`admin.js`, sessionStorage `s0_showOriginal`, set in `<head>`) reveals
  `[data-orig-ref]` references from the macro `@admin/_original.twig`
  `ref(value, field, base, t)` (markdown rendered via `|markdown(base,
  format)`, select = option labels, empty = `lang_original_empty`; never
  posted). Data: `PageController::originalValues()` → `original` (title,
  metatitle, `fields` = `PageFields::values()` of `in('')` for the
  translatable fields, `plugins` keyed `<plugin>.<id>`, `blocks` =
  `parseBlocks()`; edit.twig passes `originalBlock` only when the type at
  that index matches, like BlockMerge) — `pages/_fields.twig` param
  `originals` (no ref for `info`, `translate: false`; list rows by index,
  text-like sub-fields only); `CollectionController::languageData()` →
  `originalItem` (`collections/_fields.twig`, title only for an `editable`
  computed title, body as text). Tests: `tests/Multilingual/ShowOriginalAppTest.php`.
- **Shared block fields:** `Station0\Support\BlockMerge` — block schema
  fields with `translate: false` (top level, or `list` item subfields: the
  list then follows the default's length/order) come from the default
  body's block at the same index and type. `mergeBody()` on read
  (`ContentRepository` / `CollectionRepository` `mergeTranslation()`, via the
  `blockFields` closure from `Bootstrap::blockFields()`), `stripBody()` in
  `saveTranslation()`, `matched()` → `sharedBlocks` in
  `PageController::editorData()` → `_fields.twig` `lockShared` (inert
  shared fields, `list-field--shared`). Markdown bodies are left alone.
  Block structure: when the default body has a block with shared fields
  (`BlockMerge::locksStructure()`), `editorData()` sets `structureLocked`
  (builder `.is-structure-locked[data-structure-locked]`, `_block_item.twig`
  `lockStructure`: no handle / ↑ ↓ / ×, no add toggles or menu, block
  Sortable skipped, hint `lang_block_structure`); `updateTranslation()`
  runs `BlockMerge::align()` (default order, same type first-unused, else a
  default copy, extras dropped) on the posted body; `renderEditForm()`
  aligns a stored out-of-step translation (+ `mergeBody()`) and shows
  `structureAligned` (notice `lang_block_structure_aligned`, Save enabled).
  Block fields from `blockFieldsOf()` (any type, not only the palette).
  Tests: `tests/Multilingual/BlockStructureAlignTest.php`,
  `SharedBlockFieldsAppTest.php`.
- **Admin select labels:** `FieldOptions` `$labelLang` =
  `Bootstrap::adminContentLanguage()` (`admin_locale` when it is a
  non-default site language): offered set + values from `in('')`, labels from
  `in($labelLang, true)`.
- **Redirects panel:** `Compiler` `langByTarget` / `langBySubtree` (VERSION 3),
  `Matcher::incoming($publicPath, $lang)`, `Redirects\Plugin::incoming()`
  merges neutral + per-translation `lang` rules for the panel and badge.
- **Collections:** `item.en.txt` next to `item.txt`, merged by
  `CollectionRepository` (constructed with `Languages`) like pages:
  `in($lang, $withFallback)` views share `$parsedCache` / `$translationsOf`,
  `language()` = fixed or `Languages::current()`, `'404'` mode hides
  untranslated items from `items()` / `find()`. Shared = `SHARED_KEYS`
  (`sort`) + schema fields with `translate: false` (`sharedFields($name)`).
  `CollectionItem`: `lang`, `translated`, `translationFile`, `translations`.
  `save()` of an item read in another language → `saveTranslation()`
  (computed title from the merged fields; `editable` compares against the
  merged stored state, default file for a new translation);
  `deleteTranslation()`; `rename()` / `delete()` carry them; `mtimeOf()`
  counts the translation (used by `render_collection_item()`, which sets
  `Page::$lang` for the cache key). Admin: `?lang=` on
  `/collections/{name}/{slug}/edit|update|delete` (slug/sort hidden,
  shared fields posted as hidden inputs and ignored), `_language_tabs.twig`
  / `_language_badges.twig` take `editUrl` (+ `kind: 'item'`). Events:
  `collection.item.saved` + `lang`, `collection.item.translation.deleted`.
  `MediaService` refuses `item(.<code>)?.txt` (any case) for serving and as
  an upload name. `VisibilityHorizon` and `collections:retitle` walk every
  language.
- **Tests:** `tests/Multilingual/` (`TestSite::configure()` sets config).

## Public URLs (one URL per page)

Reference: `docs/routing.md`. `PageController::renderPage()`, GET/HEAD only:
`findCaseless()` tries the lower-cased public path first
(`resolvePublicPath()` + `find()`), then the routed path; after the
live / preview check, `canonicalPath()` (prefix + `publicPath`, `/en` for a
prefixed home) is compared with the decoded raw request path
(`station0.requestPath` or `RequestPath::raw()` — Slim's `getPath()` drops a
leading `//`) → one 301, query kept. Covers trailing slash, case, `//`,
language prefix case and folder slugs. Non-page routes (media, thumb, admin,
actions, loginPath, plugin routes) never reach it; missing / hidden pages
are not redirected; `.html` / `index.php` = 404. Host / scheme = web server.
Tests: `tests/Routing/CanonicalUrlAppTest.php`.

## Page visibility

Reference: `docs/visibility.md`. Two axes:

- **Publication** — `Status: draft|pending|published|archived` (legacy `Published:`
  → published/draft), `PublishAt`, `ExpireAt`. Own state
  (`Page::ownState()`, `Visibility::state()`): draft · archived · scheduled ·
  expired · live. Draft ignores dates. `PublishedAt` = display date; it
  schedules only while `PublishAt` is absent (legacy).
- **Inheritance** — `Page::$parent` is set by `ContentRepository`
  (`scanDir()` passes it down, `find()` builds the chain through the
  memoized parse cache). The root page is never a parent. `isLive()` =
  own live and no `blockingAncestor()` (outermost non-live ancestor with
  `Cascade` ≠ false); else state `hidden`. `httpStatus()`: archived /
  expired (own or blocker) → 410, else 404.
- **Listing** — `Listing: listed|nav-hidden|unlisted`, not inherited.
  `ContentRepository::children($path, $includeUnlisted)` → `child_pages()`;
  `navChildren($path)` → `nav_pages()` / `top_level_pages()`.
- **Public controller** — non-live: 404/410 (`410.twig` if present), or a
  preview with an injected bar for a signed-in admin/editor
  (`canPreview` closure wired in Bootstrap; private/no-store, noindex).
- **Admin** — `_visibility_fields.twig` (inputs `visibility_status`,
  `visibility_publish_at`, `visibility_expire_at`, `visibility_listing`,
  `visibility_cascade[]` with hidden `0`) parsed by `Visibility::fromForm()`;
  `Visibility::validate()` → 422 with `errorKey`. Badges:
  `_visibility_status.twig`.
- **Storage** — always `Status:` plus a `Published:` mirror; `Listing` /
  `Cascade` only when non-default. Reserved page-field names include
  `status`, `publishat`, `expireat`, `listing`, `cascade`.
- **Collections** — `CollectionItem` has status / publishAt / expireAt
  (no listing / inheritance); `collection_item()` is live-only. A schema
  field named `status` / `publishAt` / `expireAt` wins over the
  visibility key (`CollectionRepository::claimedVisibilityKeys()`).
- **Timezone** — `config['timezone']`, applied by
  `Bootstrap::applyTimezone()` (also bin/console).

## Child order (`ChildOrder`)

Reference: `docs/ordering.md`. `Station0\Support\PageOrder`: modes
`date-desc` | `date-asc` | `title-asc` | `title-desc` | `custom`;
`effective()` = valid stored value, else `date-desc` for a stream
(`AllowedChildTemplates`), `custom` otherwise (`Sort:` then title). Date =
`PublishedAt` → `PublishAt` → `Updated` → index mtime (`ContentIndex::mtimeOf()`),
undated last. Ties: title, then slug. Titles via `Collator`
(`collationLocale()`: `Languages::locale()` of the repository language, else
`setCollation()` = config `locale` / `admin_locale`, wired in
`Bootstrap::collated()`).

- **Repository:** `Page::$childOrder` (raw) / `childOrderMode()`; reserved +
  `SHARED_KEYS` key `childorder`, also in `TemplateBlocks::RESERVED_FIELD_NAMES`.
  `siblings()` sorts by `childOrderOfDir($dir)` (meta of the content file in
  `$dir` from the index; homepage for the top level), so `all()`,
  `children()`, `navChildren()` follow it. `children($p, $unlisted, $order)`
  / `navChildren($p, $order)` re-sort for an override. `childOrderOf()`.
- **Admin:** the mode is part of the stream definition (front matter only,
  like `AllowedChildTemplates`) — no admin setting (the 0.18.0 switch +
  `POST /pages/child-order` were removed). `reorder()` → 409 when the parent
  is not `custom` (a move into it is kept, no resequencing). `buildTree()`
  (index only, via `ContentRepository::records()` per level; no `all()`)
  nodes carry `childOrder`, `childCount`, `draftCount`; a stream node is not
  expanded — `preview` = its first three records. `pages/list.twig`:
  `div.stream-order` (`order_<mode>_title`) in the stream records panel;
  date / title streams get `.filter-pills.stream-direction` links
  (`data-dir` defined | reversed ⇒ URL `dir=reversed`; localStorage
  `s0_streamDirection` reopens a stream in the last direction). Handles +
  Sortable only on `.stream-records-list[data-order=custom]`; tree
  `ul[data-order]` non-custom ⇒ Sortable `sort: false`; `rootOrder` for the
  top-level list. Tree view (0.34): `.tree-view` pills `[data-tree-view]`
  compact | detailed, `html.pages-compact` (head script, localStorage
  `s0_pagesView`, key `V` outside inputs / open dialogs) hides
  `.stream-preview` + `.stream-see-all`; `a.badge-stream` links to the records. Lang keys `order_*`, `pages_drag_move`, `records_*`.
- **Stream records view** (`Service\StreamRecords`, reference
  `docs/ordering.md` "Stream records view"): `query($stream, $params)` =
  `ContentRepository::records()` (every child, any state, index only) →
  filters `state` (own state), `template`, `q` (title / slug, folded),
  `f[<field>]` (select page fields of the child templates, also a list of
  selects: any row; options via `FieldOptions`) → slice (`per` 25 | 50 |
  100, `page` clamped) ⇒ `QueryResult` + counts. `PageController::withRecords()`
  adds rows (index mtime), custom `positions`, pager / direction / clear
  URLs (`StreamRecords::queryString()`, `pagerNumbers()`), anchor
  `#records-<path>`. Streams tab renders only the selected stream (selector =
  links); a group renders each stream, `?stream=` picks the one the params
  apply to. `reorder()`: `scope=window` + `order[]` (shown records swap among
  their positions, `windowOrder()`), `place` + `position` (Move to
  position…); only changed `Sort:` values are written. Tests:
  `tests/Admin/StreamRecordsAppTest.php`, bench
  `tests/Admin/StreamRecordsBenchTest.php` (`--group bench`).
- **Twig:** `child_pages(url, includeUnlisted, includeGated, order)`,
  `nav_pages(url, includeGated, order)`, `top_level_pages(includeGated, order)`.
- Tests: `tests/Service/ChildOrderTest.php`, `tests/Admin/ChildOrderAppTest.php`.

## Per-template block restrictions

A template can restrict which block types its pages may use, and pre-seed a new
page with starter blocks. Configuration is a **per-template manifest** that sits
beside the template file:

```
site/templates/gallery.twig         ← the template
site/templates/gallery.blocks.yaml  ← its block manifest (optional)
```

```yaml
# site/templates/gallery.blocks.yaml
allowedBlocks:        # restrict the "+ Add block" palette to these types, in order
  - text
  - gallery
defaultBlocks:        # pre-insert these into a NEW page of this template, in order
  - gallery
```

Both keys are optional and **compose**:

- **`allowedBlocks`** — the "+ Add block" palette (and the JS block templates /
  schemas it emits) shows only these types, in declared order. Applied at every
  `PageController::blockTypeData()` call site (new / create-error / edit /
  update-error). **No `allowedBlocks` ⇒ all blocks available** (the historic
  behavior). Unknown block names are dropped; if filtering empties the list,
  it falls back to the full palette rather than rendering an empty one.
- **`defaultBlocks`** — applied **only to new pages**: each listed type is
  pre-inserted using its schema's default field values (via
  `BlockRegistry::defaults()`), so a seeded block matches a manually added one. **No
  `defaultBlocks` ⇒ a single empty `text` block** (the historic default).
  Unknown names are dropped, and any default block **must be a member of the
  effective allow-list** — non-members are dropped.
- **`textBlock: {images: true}`** *(0.43.1)* — the text block's image button
  (upload, drop, paste). Off by default; site default `"textBlock" =>
  ["images" => bool]` (Bootstrap passes it to the `TemplateBlocks`
  constructor), the manifest wins. `textImages($template)` ⇒ `editorData()`
  `textImages` ⇒ edit.twig `initTextEditor` ⇒ `Station0Markdown.create(…,
  {format: 'full', images: textImages})`: without images no `image`
  button, `addImageBlobHook` no-op, paste opts `{format: 'full', images:
  false}`. Rendering unchanged.
- **`textBlock: {format, tools}`** *(0.48)* — the text block's format and
  buttons (as a markdown field's `format:` / `tools:`); site default
  `"textBlock" => ["format", "tools"]` (Bootstrap ⇒ ctor), the manifest
  wins key by key. `TemplateBlocks::textBlock($template)` = `{format,
  tools, images}` ⇒ `editorData()` `textBlock` ⇒ edit.twig `textFormat` /
  `textTools`; `PageRenderer` (closure `textBlock`, Bootstrap) renders
  text blocks of the page with it (cache key `:x<format>.<tools>`).

Resolution lives in `Station0\Service\TemplateBlocks` (keyed/cached by template
name). This is the block-level analogue of a page's **`AllowedChildTemplates`**
front-matter field: `AllowedChildTemplates` restricts which *templates* a child
*page* may use; `allowedBlocks` restricts which *block types* a page *body* may
contain. The former is per-page front matter (parent → child); the latter is
per-template manifest, which is why pre-seeding (inherently a property of the
template, evaluated before the page exists) lives there too.

**Worked example — a gallery-oriented template.** `site/templates/gallery.blocks.yaml`
with `allowedBlocks: [text, gallery]` and `defaultBlocks: [gallery]` means: a new
gallery page opens with one `gallery` block already inserted (columns/images at
their schema defaults), and the palette offers only "text" and "gallery".

**Template names:** manifest `label:` (string) ⇒ `TemplateBlocks::label($t)`
(fallback = name), Twig `template_label(name)`, `ListColumns` ctor
`$templateLabel`. Use it wherever the admin shows a template to editors;
stored / posted values stay names. `PageController::childTemplateError()` =
`assertChildTemplateAllowed()` in the admin's words (lang
`template_not_allowed`).

**Parent + template on the page form (`#page-address`):** a question only
where there is a choice. `PageController::newPlacement($tpl, $parentUrl,
$parent, $given)` / `editPlacement()` ⇒ Twig `placement` {`heading`, `given`,
`parent` {choice, url, title, editUrl, options}, `template` {choice, name,
options, problem}}; `choice` = `fixed` | `hidden` | `text` | `change` |
`select` | `input`. `$given` = opened with `?parent=` (posted back as
`parent_given`, kept over 422 / `retemplate`): in a stream
(`effectiveAllowedChildTemplates()` ≠ []) the parent has no select at all
(hidden input), one template ⇒ hidden input too. Otherwise `.placement-text` +
a `hidden` `.placement-choice` with the select; `[data-reveal]` (*Change*)
swaps them and empties `parent_given`. The parent → template script needs the
parent select (`GET /pages/templates` ⇒ `templates`, `labels`, `headings`).
`parentOptions($current)`: a stream (homepage included) is one entry, pages
below it are left out unless they have their own `AllowedChildTemplates` (not
the implicit `stream` rule) or are the form's current parent; a save accepts
any parent.
Existing page: `problem` `not_allowed` (the save stays refused, 422) |
`missing` (no `.twig`; saves) ⇒ `#template-problem`, the stored template is
always an `<option>`. `newHeading()` ⇒ `#new-heading` + `<title>`; Czech
strings avoid declension ("Nová stránka: X v sekci Y"). Tests:
`tests/Admin/PagePlacementAppTest.php`.

Template switch: the fields, tabs and palette are server-rendered for the
template the form opens with. Another value in `#template-select` opens
`#template-switch-dialog` (`.choice-dialog`, `pages/edit.twig`); confirmed,
the form is posted with `retemplate=1` (`novalidate`, `data-no-required`
skips `_required_fields.js.twig`) and `PageController::update()` / `store()`
(`switchingTemplate()`) re-render it with the posted input under the new
template — nothing saved, no required / title check, 200, `templateSwitched`
(notice `#template-switched`, Save enabled, `baseVersion` kept). A new page
whose builder is unchanged since load posts `reseed=1` ⇒ the new template's
`defaultBlocks`. Cancel / Esc restores the previous value. Tests:
`tests/Admin/TemplateSwitchAppTest.php`.

## Page fields

A template can give its pages **single fields** (subtitle, price, hero image,
a list of features…) instead of, or alongside, the block page builder. They
are declared in the same `<template>.blocks.yaml` manifest:

```yaml
# site/templates/product.blocks.yaml
fields:
  subtitle:
    type: text
    label: Subtitle
  price:
    type: number
    label: Price
  hero:
    type: image
    label: Hero image
  features:
    type: list
    label: Features
    item:
      title:
        type: text
        label: Title
blocks: false        # optional: hide the page builder (fields-only template)
allowedBlocks:       # optional, as before, when the builder stays on
  - text
```

- **Layout** (`TemplateBlocks::layout()` → `fieldLayout` in
  `PageController::editorData()`): `tabs:` dict (`label`, `fields: [...]`,
  `blocks: true`), per field `tab:`, `section: meta` (aside card
  `#page-fields-meta`), `tab: seo` (SEO tab); see README "Editor layout".
  `width:` (`1/2` `1/3` `2/3` `1/4` `3/4`) → `.fcell.w-1-2` in the
  12-column `.block-fields` grid (`_fields.twig`, `collections/form.twig`).
  `type: info` (`label`, Markdown `text`) = `FieldSchema::DISPLAY_TYPES`:
  no input, skipped by `PageFields::values()` / `apply()`,
  `BlockRegistry::defaults()`, `CollectionController::extractExtraFields()`
  (`FieldSchema::isDisplay()` / `stored()`). Template field fieldsets carry
  `.template-fields` (the SEO preview reads them).
- **Combinations:** `fields` only + `blocks: false` ⇒ fields-only page;
  `fields` + builder (default) ⇒ both; no `fields` ⇒ historic behavior.
- **Schema:** same format and types as block schemas, including select
  `options_from`. Names must be valid front-matter keys; names reserved for
  page metadata (`TemplateBlocks::RESERVED_FIELD_NAMES`: title, template,
  published, body, …) and case-insensitive duplicates are dropped. Prefer
  snake_case names — keys are case-insensitive on disk.
- **Storage:** page front matter (`Page::$extra`, lower-cased keys), via
  `FrontMatter` (multi-line strings / lists as YAML blocks). Only declared
  fields are written; other extra keys are left untouched. Booleans are stored
  as `true`/`false`, numbers as numeric strings.
- **Admin:** a "Page fields" panel above the builder; JS posts the values as a
  JSON object in the `fields` input, `PageFields::apply()` sanitizes them per
  type. A new page starts from schema defaults; a saved page shows what it
  stores. With `blocks: false` the body is not posted, so an existing body is
  kept as-is.
- **Templates:** the public page gets `fields` — typed values (bool, int/float)
  with `image`/`file` refs (also in list items) resolved to `/media/...` URLs.
  For other pages (e.g. children in a listing) use `page_fields(page)`.
  Raw stored strings remain available as `page.extra.<lowercased name>`.

```twig
<h2>{{ fields.subtitle }}</h2>
{% if fields.hero %}<img src="{{ fields.hero }}" alt="">{% endif %}
{% for f in fields.features %}<li>{{ f.title }}</li>{% endfor %}
{% for child in child_pages(page.urlPath) %}{{ page_fields(child).price }}{% endfor %}
```

## File uploads & media

Assets are stored **page-locally** — directly inside the page's content directory:

```
site/content/pages/about/
  page.txt
  team-photo.jpg
```

`MediaService` owns the storage logic; `UploadController` is a thin HTTP layer
that delegates to it. Uploads accept: **jpg, png, gif, webp, svg** (default
max 8 MB) and documents by extension (`DOCUMENT_EXT`, default max 32 MB;
audio / video served inline, others `attachment` — `isDownload()`).

**Limits & large files (0.29, reference `docs/media.md`):** config `media`
`maxImageSize` / `maxSize` / `chunkSize` (`Support\ByteSize::parse()`:
`45MB`, binary units) → `Service\UploadRules` (container; `fromConfig()`,
also feeds `MediaService`'s caps). Field `max_size` / `accept` on `image` /
`file` (blocks, manifest, `_collection.yaml`, list sub-fields):
`ruleOf()` = `{kind, max, accept}`; the upload posts `field`
(`page.<f>[.<sub>]`, `block.<type>.<f>[.<sub>]` — type must be allowed by
the page's template —, `item.<f>`), resolved by `forPage()` /
`forCollection()`; unresolved ⇒ defaults. `MediaService::checkUpload()`
(shared by `storeForPage()` / `storeForCollection(…, $rule)`): error →
type (image by MIME / document by ext) → field kind + accept → size →
`.txt` on pages → SVG sanitize. `UploadController` handles both routes
(`store()`, `storeCollection()` — access closures `canPage` /
`canCollection` first, every request): whole file (`file` / `image`) or a
chunk (`chunk` + `upload`, `offset`, `total`, `name`; `cancel=1`) →
`Service\UploadChunks` (`writable/cache/upload-chunks/<32 hex>/meta.json +
data`, owner = admin user id, target = page/item + field, flock, 409 +
`received` out of order, 413 above `UploadRules::ceilingFor()`, 507 disk,
`prune()` TTL 24 h on each new upload, `discard()` after store / refusal).
Admin JS `admin/assets/upload.js` (`Station0Upload.send/targetOf/
configure`, included with its settings by `@admin/_upload_script.twig`;
`upload_config()` = `clientConfig()`, `chunkSize()` ≤ PHP per-request limit
− 64 kB): single POST up to a chunk, else chunks with retry (3×) and
resume, tray `.upload-tray` with progress + Cancel, early refusal by
`check()`, `beforeunload` guard. Twig `upload_rule(field)` (= `display()`:
max, maxLabel, accept, acceptAttr) and `upload_fields(fields)` (adds
`upload` to (sub-)fields for JS-built rows); `_fields.twig` takes
`uploadScope` (`page`, `block.<type>`, '' = plugin sections) and renders
`data-upload-field` / `-kind` / `-max` / `-own` / `-accept` + `.field-limit`.
`paste.js` image uploads stay single requests (defaults). `/media`:
`AssetController::send()` streams `Support\FileRangeStream`, `Accept-Ranges`,
`ETag`, `Last-Modified`, single `Range` ⇒ 206, unsatisfiable ⇒ 416
(`parseRange()`). Tests: `tests/Admin/LargeUploadsAppTest.php`,
`tests/Support/ByteSizeTest.php`, `tests/js/upload.test.mjs` via
`tests/Admin/UploadJsTest.php`.
**Image field (0.46):** `@admin/_image_field.twig` (params `value`,
`valueAttrs` raw, `mediaBase` `/media/<owner>` or '' unsaved, `up`,
`uploadId`, `required`, `t`) is every single `image` field
(`pages/_fields.twig` incl. plugin sections, `collections/_fields.twig`):
`.img-field[.is-empty|.is-missing|.is-uploading|.is-dragover]`,
`.img-field-stage` (drop zone / preview `|thumb(ADMIN_FIELD_PREVIEW)`,
`data-full`), `.img-field-name` (the posted / collected input),
`.img-field-meta` (`image_info()` = `MediaService::imageInfo()`: size,
`sizeLabel`, width / height, SVG without), Replace / Enlarge / Remove,
`.img-field-file` (`data-upload-*`). `admin/assets/image-field.js`
(`@admin/_image_field_script.twig` = script + strings; the form calls
`Station0ImageField.init({upload(file, input, onProgress)})`): delegated,
own `input` + `change` after a change, lightbox `<dialog
class="img-lightbox">` (Enlarge, double click, `.img-thumb-zoom` on list
row thumbs, ← / → within a `.list-field[data-media-base]`). Upload JSON +
`preview` / `size` / `sizeLabel` / `width` / `height` (passed on by
`Station0Upload.send()`). Tests: `tests/Admin/ImageFieldAppTest.php`,
`tests/js/image-field.test.mjs` via `ImageFieldJsTest`.
SVG detection sniffs file content for `<svg xmlns` because `mime_content_type()`
misidentifies SVGs as `text/plain`/`text/html`.
**SVG uploads are sanitized** (page + collection, `MediaService::sanitizeSvgUpload()`
→ `Station0\Support\SvgSanitizer`): DOM allow-list of SVG elements (others
dropped with their content — `script`, `foreignObject`, `iframe`, editor
namespaces), `on*` / foreign-namespace attributes dropped, `href` /
`xlink:href` kept only for `#fragment` / raster `data:image/…;base64`,
attributes and `<style>` with external `url()`, `@import`, CSS hex escapes or
`javascript:` dropped, animations targeting `href` / `on*` dropped, PIs
dropped. A plain `<!DOCTYPE svg PUBLIC …>` is removed; one with an internal
subset / `<!ENTITY>`, or a file that is not an `<svg>` root in the SVG
namespace → `RuntimeException` (`SVG rejected: …`, 422). Unchanged files keep
their bytes. `/media` serves SVG **inline** with `Content-Security-Policy:
default-src 'none'; img-src data:; style-src 'unsafe-inline'; sandbox` (for
files not uploaded through the admin); documents are `attachment`; every
asset gets `nosniff` (`tests/Plugin/MediaHeadersAppTest.php`). Existing files:
`php vendor/bin/console assets:sanitize-svg [--dry-run]` (pages + collections;
rejected files are listed, left alone, exit 1).
`.txt` documents are rejected for pages (collection items keep them): the
content file is the `*.txt` in the page dir. When a dir still holds several,
`ContentRepository::contentFileIn()` picks the one named after a template
(`paths.templates`), then `page.txt`, and logs a warning.

**Image shrinking (0.51, reference `docs/media.md`):** off unless config
`media.shrink` (`true` | map `maxWidth` `maxHeight` `quality` `webpQuality`
`onlySmaller` `maxPixels`, `ImageShrink::DEFAULTS`) or a field's `shrink:`
(`false` | `true` | map, carried as `rule['shrink']` by
`UploadRules::ruleOf()`, image fields only; `file` fields never) —
`ImageShrink::settings($site, $field)`. `MediaService` ctor `$stored`
closure (Bootstrap ⇒ `ImageShrink::queue($path, $rule)`) after an image is
moved into place (never fails the upload) ⇒ job `{cache}/media-shrink/<sha1
rel>.json` (`path` relative to `paths.content`, settings, `attempts`) +
`AfterResponse::defer(drain)` once per instance. `drain($wait)`: non-blocking
`flock` on `.lock` (one decoder), oldest job first, `attempts` written before
the work (`MAX_ATTEMPTS` 3 ⇒ dropped + warning), re-checked after unlock.
`resume()` = admin group middleware after the response (one glob).
`process($path, $settings, $dryRun)`: JPEG / PNG / WebP, not animated
(`isAnimated()`: APNG `acTL`, WebP VP8X flag), `ThumbService::plan()` box
(no upscale, within ⇒ `kept` byte-identical), `maxPixels` + memory guard
(512 MB) ⇒ `skipped` + warning, decode, EXIF orientation baked, alpha kept,
JPEG ICC APP2 copied, dot tmp next to the file, `onlySmaller`, unchanged
size / mtime re-checked, perms + **mtime kept** (`|thumb` signatures),
rename; never throws. Format / name never change (WebP = `thumbs.format`).
`UploadRules::fromConfig()`: on + no `maxImageSize` ⇒ `UPLOAD_CAP` 20 MB.
`Bootstrap::imageShrink()` shared with `console assets:shrink [--dry-run]`
(queue first, walk under the lock, exit 1 on failures). Tests:
`tests/Service/ImageShrinkTest.php`, `tests/Admin/ImageShrinkAppTest.php`.

**Image defaults (0.49):** `Service\MediaMeta` (container; MediaService,
Languages, Logger) — `_media.yaml` per content dir (page / collection item
folder), file name ⇒ `alt` / `title` / `caption` / `copyright` (`KEYS`),
a string = every language, a map = per language code (no cross-language
fallback), `copyright` shared (`SHARED`). `locate($url)` (`/media/…` ⇒ dir
+ file via `resolveAsset()`), `forUrl()` / `forFile($dir, $file, $lang)`
(current language), `allLanguages()`, `save()` (one language, empty =
removed, entry / file dropped when empty, keys in `KEYS` order, values
whitespace-collapsed ≤ `MAX_LENGTH`, flock in the temp dir, `AtomicFile`,
broken YAML ⇒ RuntimeException, never overwritten; on read ignored + one
warning), `forget()` / `rename()`, static `merge($defaults, $own)`. Not an
asset extension ⇒ never served, not in `filesForPage()`; travels with the
folder. Admin `MediaMetaController` `GET|POST {adminPath}/media-meta`
(`url`, `lang`, `values[…]`; access = `canPage` / `canCollection` of the
owner from the URL; JSON `file`, `languages`, `shared`, `values`,
`defaults`, `lang`, `saved`). `_image_field_script.twig` passes `meta`
{url, lang = editLang, csrf}; `image-field.js` lightbox `.img-lightbox-panel`
(`.has-panel`), `prefill(el, url)` (exported, awaited by edit.twig before
the filename caption) fills EMPTY targets — list row `[data-subfield=alt…]`,
single field `<name>_alt` (`[data-field]` / `[name]` in the block / form),
lazy markdown only before its editor exists, hidden / readonly / inert
never — after upload, a typed name (`change`), Save, *Fill empty fields*.
Twig `image_meta(src, own)` function + filter (own non-empty values win).
Reference `docs/media.md`. Tests: `tests/Service/MediaMetaTest.php`,
`tests/Admin/MediaMetaAppTest.php`, `tests/js/image-field.test.mjs`.

**Stored references are page-relative.** Image fields and markdown image links
hold a bare filename (`team-photo.jpg`), not a URL. `PageRenderer` resolves
them at render time:

- For block image fields: walks the block schema, finds `image` fields
  (including those nested in list `item_fields`), and rewrites bare values via
  `MediaService::resolveRef()`.
- For markdown image links in `text` blocks: regex rewrite of `![alt](src)`
  before CommonMark conversion.

This keeps content stable across page moves — when the directory is renamed,
the assets travel with it and references still resolve.

**Public asset URL:** `/media/{page-url-path}/{filename}` (root page uses
`/media/~/{filename}`). Served by `AssetController` with proper Content-Type
and `Cache-Control: immutable`. Route registered just before the catch-all
page route in `Bootstrap`.

**Upload contract:** `POST /admin/upload` requires the form field `pagePath`
(URL path of the target page), optional `field`; chunks see above. Response:
`{ filename, url, thumb }` (chunk in between: `{ upload, received }`). The admin JS
stores `filename` in image inputs and inserts it into ToastUI markdown so
references stay page-local.

**Migration command (deprecated, see "Deprecations"):**
`php vendor/bin/console assets:relink [--dry-run]` walks every page and replaces `/media/{this-page-path}/file.ext` → `file.ext`.
Cross-page references (`/media/other-page/...`) are left intact.

Deleting a page (0.56): `ContentRepository::delete()` removes the page's
folder with everything in it — translations, assets and every sub-page
(`Support\Fs::removeTree()`: no symlink followed; also
`CollectionRepository::delete()`); the homepage folder is the pages
root, so only its own file goes. `subtreePaths($page)` (index only) =
the sub-pages it takes: `page.deleted` payload `subpages`, the confirm
`page_delete_subpages` (tree / records `subtreeCount`, edit form), the
SEO IndexNow snapshot. Before 0.56 sub-pages stayed on disk unreachable:
`orphans()` / `deleteOrphan()` ⇒ console `pages:orphans [--delete]`
(exit 1 while any). Tests: `tests/Admin/DeleteSubtreeAppTest.php`.

### Thumbnails (`ThumbService`)

`{{ src|thumb(w, h = 0, fit = 'contain') }}` and `{{ src|thumb_srcset([400, 800]) }}`
(Twig filters registered in `Bootstrap`). The filter only builds a URL —
nothing is resized during page render:

```
/media/album/foto.jpg|thumb(600)  →  /thumb/600x0/{sig}/album/foto.jpg
```

- `spec` = `{w}x{h}` (0 = unconstrained), `-c` suffix = `cover` crop, `-webp`
  suffix = convert (the URL path then ends in `.webp`, which `resolve()`
  requires and strips); max 3000. Format: filter arg `format` (`webp` /
  `original`), default from `config['thumbs']['format']`.
  `sig` = first 12 hex of HMAC-SHA256(`spec|path|source mtime`), so replacing
  the source changes the URL and responses stay `immutable`.
- Key: `config['thumbs']['secret']`, else `writable/thumbs.key` (generated
  once, outside `cache/` so `cache:clear` never invalidates rendered URLs;
  unusable file ⇒ fixed stand-in, `Bootstrap::thumbKey()`, never a 500).
- Config lives in `Bootstrap::thumbService()` (shared with bin/console):
  `thumbs.secret`, `thumbs.static`, `thumbs.format`, `thumbs.markdown`.
- `AssetController::thumb()` → `ThumbService::resolve()` validates spec + sig,
  finds the source through `MediaService::resolveAsset()` (same traversal /
  source-file guards as `/media`), then generates under `flock` into
  `cache/thumbs/{aa}/{sha1}.{ext}` (encoded in memory, `AtomicFile`). If generation fails
  (e.g. source too large to decode within the 512 MB ceiling) it 302s to the
  original with `no-store`.
- Passthrough (returns `src` unchanged): not a `/media/` URL, query string,
  SVG/GIF/documents, missing file, no GD, or a size that would neither shrink
  nor crop (never upscales). `ThumbService::plan()` holds the geometry.
- JPEG q82 progressive, PNG with alpha, WebP q80; EXIF orientation applied
  (`ext-exif`, JPEG only), dimensions for the no-upscale check use the rotated size.
- **Static mode** (`thumbs.static`): the file is written to
  `{public}/thumb/{spec}/{sig}/{path}` (= its URL; `paths.public`, default
  `{projectRoot}/public`), so the web server serves it from then on. `php -S`
  needs the router arg (`public/index.php`) — without it, a missing file inside
  the existing `public/thumb/` dir is a 404 instead of reaching the app.
- **Markdown**: `PageRenderer::thumbnailImages()` post-processes `<img>` in
  converted text blocks → `src` = `thumb(thumbs.markdown)` (default
  `PageRenderer::MARKDOWN_THUMB_WIDTH` = 1200, 0 = off), `srcset` 1x/2x,
  `loading="lazy"`. Untouched when `thumb()` returns the source unchanged.
- **Admin**: list image previews (`pages/_fields.twig`) and collection image
  previews use `|thumb(160, 160, 'cover')` (`ThumbService::ADMIN_PREVIEW`);
  both upload endpoints add `thumb` to their JSON, which the JS shows.
- Console: `thumbs:clear` (`ThumbService::purge()`, not part of `cache:clear`;
  clears `public/thumb/` only in static mode),
  `thumbs:warm [baseUrl]` fetches each published page over HTTP and resolves
  every `/thumb/...` URL in the HTML.

## Collections (headless content stores)

**Collections** are content stores with no public URL and no place in the page tree. Editors manage items through the admin; webdesigners load them in Twig templates via `collection()` and `collection_item()`.

**Key distinction from Streams:** Streams are routable content sections (a page with `AllowedChildTemplates`). Collections are headless — they have no URL at all.

**Storage layout:**
```
site/content/collections/
  banners/
    _collection.yaml      ← optional schema + label
    summer-sale/
      item.txt            ← same Kirby front matter format as pages
      bg.jpg              ← page-local assets
  shared-blocks/
    intro-cta/
      item.txt
```

**`_collection.yaml` schema format** (mirrors block `schema.yaml`):
```yaml
label: Banners
fields:
  subtitle:
    type: text
    label: Subtitle
  cta_url:
    type: text
    label: CTA URL
  image:
    type: image
    label: Background Image
```
Supported field types: `text`, `textarea`, `image`, `file` (0.29), `number`, `select`, `boolean`, `color`. Schema is optional — without it, items are free-form (title + body only).
Multilingual sites: `item.en.txt` translations, `translate: false` on shared
fields (see "Multilingual content").

### Computed title (`title` in `_collection.yaml`)

```yaml
title: "{name} {surname}"          # shorthand = from + input: readonly
title:
  from: "{brand} – {model} ({year})"
  input: editable                  # readonly (default) | editable | hidden
```

- Placeholders: schema fields, `{slug}`, `{collection}` (case-insensitive);
  literal text is kept. `Station0\Support\Placeholders::fill()` (also used
  for select `option_label`): whitespace collapsed; when a placeholder is
  empty, the separators it leaves (`- – — , ; : | / ·`) and empty `()` / `[]`
  are cleaned up (`{brand} - {model}` without model → `Škoda`).
- **Stored, not computed on read**: `CollectionRepository::save()`
  (`applyComputedTitle()`) writes the result to `Title:`, so tasks and imports
  get it too. Empty result → current title, else the slug.
- `readonly` — input shown, filled live by JS, posted value ignored.
  `hidden` — no input, a preview line instead.
  `editable` — **override by comparison**: the item follows the fields while
  its stored title equals what the pattern built from the stored fields;
  a different typed title is an override and is kept. Clearing the title or
  the "Use built title" button (`titleInSync()` false) returns to following.
- Admin: `CollectionController::resolveTitle()` fills the title before the
  slug is derived from it; an empty result with no typed title → 422
  `collections_title_from_empty`. Form gets `titleSpec` (+ field `labels`) and
  `titleInSync`; the JS in `collections/form.twig` mirrors `Placeholders`.
- Limits: `{field}` is the stored value (select = slug/path, image = filename,
  boolean = `true`/`false`). Existing items change on their next save or with
  `php vendor/bin/console collections:retitle [name…] [--dry-run]` (in
  `editable` mode only items without an own title).

### Item list: search, filters, paging

`CollectionController::items()` = visible items (`maySeeItem()`) →
`Service\ItemList::query($items, $schema, $params)` (front matter only) →
`collections/items.twig`. Params `q`, `state`, `f[<select>]`, `sort` + `dir`,
`per`, `page`; invalid ⇒ ignored, a filter value no item has ⇒ no match, option
kept (`missing`). `controls` = more than `QUIET_MAX` (10) items or filtered;
`stateCounts` / a filter only when it can narrow the list
(`withUsedOptions()`: used values + counts). Shared with `StreamRecords`:
`Service\ListFilters` (`ofField()`, `values()`, `fold()`, `slice()`,
`queryString()`, `pager()`), `ListColumns::order()`,
`@admin/_list_filters.twig`, `@admin/_list_pager.twig` (`perUrls` = collections
only), CSS `.list-filters` / `.list-pager`, admin.js `data-autosubmit` /
`data-skip-empty`. Way back: edit / new links carry `list=<query>`, forms post
`list_query` ⇒ `redirectToItems()` / `keepList()` (language tabs, conflicts,
revisions; not the history screen), always rebuilt by
`ItemList::cleanQuery()`. Tests: `tests/Admin/CollectionItemListAppTest.php`.

### List columns (`list:` in `_collection.yaml`, 0.47)

`list: {columns: [title, position, publishAt, expireAt, status], sort:
-publishAt}` → admin item list (`CollectionController::items()`).
`Service\ListColumns` (entity-agnostic: `CollectionItem` and `Page`;
built in the controller with `FieldOptions` + an mtime closure):
`columns($list, $fields, $kind)` (built-ins `BUILTIN` + `PAGE_BUILTIN`
for pages, schema fields win over built-ins, `info` / unknown dropped,
title first, dict form `{field, label, sortable, align}`, select label
maps resolved once per column; no `list` ⇒ `DEFAULT_COLUMNS`, not
sortable), `rows()` (cell `value` / `sort` / `missing` by type: select ⇒
labels, date ⇒ timestamp, boolean, number, list ⇒ count, textarea /
markdown ⇒ plain text cut at `TEXT_MAX`), `sortOf()`, `sort()` (`SortKey`,
empty last both ways, ties title → slug, stable; status by
`STATE_ORDER`). Query `?sort=<key>&dir=asc|desc`, invalid ⇒ `list.sort`.
Cells: `@admin/_list_cell.twig` (CSS `.list-table`, `.table-scroll`,
`.th-sort`, `.cell-*`), lang `list_col_<key>`, `list_sort_reset`. Stream
records (0.50): `list:` in the child template's manifest
(`TemplateBlocks::listColumns()`, first allowed / seen template with one,
fields of all child templates) ⇒ `StreamRecords` `columns` / `cells`
(page shown only) / `sort` (`?sort=key|-key`, whole stream before the
slice, none in custom streams, `list.sort` unused; ctor `$mtime`);
`withRecords()` `sortUrls` / `sortResetUrl`, `formFixed` keeps `sort`,
dir pills drop it; `pages/list.twig` `.rec-head` / `.rec-cols` grid
(`--rec-cols`), macro `recHead()`, lang `records_sort_reset`. Tests:
`tests/Service/ListColumnsTest.php`,
`tests/Admin/CollectionListColumnsAppTest.php`,
`tests/Admin/StreamListColumnsAppTest.php`.

**Twig functions (registered in Bootstrap):**
```twig
collection('banners')                    {# → CollectionItem[]  (published only) #}
collection_item('banners', 'summer-sale') {# → ?CollectionItem #}
collection_item('banners/summer-sale')    {# same, one-arg form (options_from: collections value) #}
render_collection_item(item)             {# → HTML string (markdown or blocks, is_safe html) #}
```

**Item saves:** `CollectionController::update()` lays the declared, posted
fields (`extractExtraFields()`, lower-cased keys, `PageFields::sanitizeValue()`,
no `list`) over the stored `extra`, so undeclared keys survive.

**Item body:** Same markdown or YAML block-list format as pages. `render_collection_item()` reuses `PageRenderer` internally, using a virtual URL path `_collections/{name}/{slug}` for asset resolution.

**Asset URLs:** `/media/_collections/{collection}/{slug}/{filename}`. Served by `AssetController` via the extended `MediaService::resolveAsset()` which detects the `_collections/` prefix. Upload endpoint: `POST /admin/upload-collection` (fields: `collectionName`, `itemSlug`, `file`).

**Admin routes:**
```
GET  /admin/collections                           → list ungrouped collections
GET  /admin/groups/{group}                        → menu group (page subtrees + collections)
GET  /admin/collection-groups/{group}             → 301 → /admin/groups/{group} (deprecated)
GET  /admin/collections/{name}                    → item list
GET  /admin/collections/{name}/new                → create form
POST /admin/collections/{name}/create             → store
GET  /admin/collections/{name}/{slug}/edit        → edit form
POST /admin/collections/{name}/{slug}/update      → update
POST /admin/collections/{name}/{slug}/delete      → delete
POST /admin/upload-collection                     → asset upload
```

### Menu groups (collections + pages)

A group is an own admin menu tab. Members:

- **Collections:** `group: Shop` in `_collection.yaml`. Grouped collections
  leave the generic "Collections" tab (which disappears when none are left).
- **Pages:** `Group: Downloads` in a page's front matter (`Page::$group`,
  front matter only — no admin field, like `AllowedChildTemplates`). The page
  **and its subtree** join; a page belongs to its nearest grouped
  ancestor-or-self (`NavGroups::groupOfPage()`). Grouped pages stay in the
  Structure tree (with a group badge); the tab is a shortcut. A member inside
  its own group's subtree is not listed as another root. Grouped streams leave
  the "Streams" tab (fallback for ungrouped streams only). `group` is a
  reserved page-field name.

Group id = `Slug::sanitize(group)`, shared by both kinds, so one "Shop" tab can
hold `/shop` and the `products` collection. Optional central
`site/content/_groups.yaml` (deprecated `collections/_groups.yaml` still read; the
site-wide file wins per id), keyed by id, adds `label`, `icon` (text/emoji or
inline `<svg>`), `roles` (list of role names from `config/roles.php`; admin
always passes) and tab order (declaration order, inline-only groups after, by
label). Empty groups get no tab.

- `NavGroups` builds the groups; its role checker closure is wired in
  `Bootstrap` from `Auth` + `$roles` (null = unrestricted, used in tests).
- `nav_groups()` Twig function feeds `layout.twig`; each group gets a `url`
  (`NavGroups::path()`) — straight to `/collections/{name}` for a group of a
  single collection and no pages, else `/groups/{id}`.
- `/admin/groups/{id}` = `PageController::group()` rendering `pages/list.twig`
  in `group` mode: subtrees of non-stream roots (drag & drop as in Structure,
  roots fixed), a records panel (one page) for stream roots, then the collections
  table (`collections/_table.twig`).
- **Roles (0.26, reference `docs/admin-access.md`):** group `roles` + own
  roles (`roles:` in `_collection.yaml`, `Roles:` page front matter in
  `Page::$extra['roles']`, comma list, nearest ancestor-or-self, homepage's
  own value not inherited; `SHARED_KEYS` + `RESERVED_FIELD_NAMES`) — both
  must pass. Unreadable file ⇒ admins only (`UNKNOWN_ROLES`, 0.60.16):
  `_collection.yaml` (`CollectionRepository::schemaUnreadable()`,
  ContentIndex key `ye`), `_groups.yaml` (`$centralBroken`: every group not
  defined in a file read before). One check per kind:
  `NavGroups::canAccessCollection()` /
  `canAccessPage()` (memoized; `hasRole` null = unrestricted; paths via
  `NavGroups::pagePath()` = find()'s spelling, `~` = `/`, bad segment ⇒
  deny — Upload / Paste store the normalized path; collection names via
  `Slug::sanitize()`, 0.60.4).
  `CollectionController::canAccess()` on every `{name}` action; admin
  `PageController` `mayOpen()` (edit / update / translation / delete
  translation), `mayOpenSubtree()` (rename, delete, moved page),
  `mayCreateUnder()` (= `canAccessPage(parent/*)`: new form, store,
  templates, reorder target) → 403 (reorder JSON); reorder skips
  inaccessible siblings. `accessibleTree()` prunes the Structure tree
  (`locked` row = hidden page above an open one, `data-locked`), streams,
  stream previews, `StreamRecords` `canOpen`; `accessibleMembers()` filters
  group members (`visible()`, group view, badges, `navContext()`).
  Also: `UploadController` `canPage`, public preview (`canPreview($path)`),
  `ContentSearch::admin($q, $canCollection, $limit, $canPage)`, SEO
  `/seo/resolve`, `has_streams` / `has_collections`. Used by:
  `withEditUrls(…, $groups)` ⇒ `hidden` rows (`used_by_hidden`). Selects
  (`FieldOptions`) don't check. Tests: `tests/Admin/GroupRolesAppTest.php`.
- Page forms get `activeNav` = `group-{id}` and `cancelUrl` = the group view
  (`PageController::navContext()`); deleting a page inside a group returns
  there. `CollectionController` passes `activeNav` + `backUrl`/`backLabel`.

## Site tasks (custom scripts) and hooks

A site's own scripts (imports, syncs, exports…) live in `site/tasks/`, one
PHP file per task; the file name is the task name. Files starting with `_` are
ignored (shared helpers). Each file returns a definition:

```php
<?php // site/tasks/import-products.php
use Station0\Service\TaskContext;

return [
    'label'       => 'Import products',
    'description' => 'Reads a CSV into the products collection.',
    'roles'       => ['editor'],          // admin always may; omitted = admins only
    'confirm'     => 'Run the import?',   // optional JS confirm in the admin
    'params'      => [                    // dict form, like block fields
        'file'    => ['type' => 'file', 'label' => 'CSV', 'required' => true, 'accept' => '.csv'],
        'dry_run' => ['type' => 'boolean', 'label' => 'Dry run'],
    ],
    'on'          => ['collection.item.saved:suppliers'],  // optional hooks
    'background'  => true,                // admin / hook runs in the background (default)
    'run' => function (TaskContext $task): int {
        foreach (file($task->param('file')) as $line) { /* … */ }
        $task->success('Done.');           // also info / warn / error; plain echo is captured
        return 0;                           // int exit code; false = 1; null/true = 0
    },
];
```

- **Console:** `php vendor/bin/console task:list`,
  `php vendor/bin/console task:run import-products --file=data.csv --dry_run`
  (`--name=value`, bare `--flag` = true). Always in the foreground, output
  streams live; exit code = task's. `task:worker <run-id>` is internal.
- **Admin:** "Tasks" menu tab (shown when the user may run any task) →
  `/admin/tasks`, `/admin/tasks/{name}` (param form, current/last run, recent
  runs), `POST /admin/tasks/{name}/run` → 303 to `/admin/tasks/{name}?run={id}`,
  which polls `GET /admin/tasks/{name}/runs/{id}?offset=N` (JSON: status,
  new output lines) and reloads when the run finishes. A task that is already
  running cannot be started again (form error, button disabled).
- **Param types:** `text`, `textarea`, `number` (`min`/`max`/`step`),
  `boolean`, `select` (static `options` or `options_from`, via `FieldOptions`),
  `file` (value = local path). `required`, `default`, `help` optional.
- **`TaskContext`:** `param()`, `params()`, `event()` / `event('path')`,
  `info/success/warn/error()`, `pages()` (ContentRepository), `collections()`
  (CollectionRepository), `cache()`, `config()`, `path('projectRoot')`,
  `source` (`cli`/`admin`/`hook`), `user` (e-mail of who started it, null
  from the CLI), `runId`, `output()` (lines written so far).
  `CollectionRepository::save()` on a new item (no `filePath`) writes
  `<collection>/<slug>/item.txt`.

### Background runs (`TaskLauncher`)

An admin or hook run gets a queued record and is started by a runner:
`spawn` (detached `php bin/console task:worker <id>`, cwd = project root;
needs `exec()` + a PHP CLI binary), `fastcgi` (same PHP-FPM worker after the
response, `fastcgi_finish_request`), `inline` (synchronously, before the
response). Configure in `site/config.php`:

```php
'tasks' => [
    'runner' => 'auto',          // auto | spawn | fastcgi | inline
    'php'    => '/usr/bin/php',  // CLI binary for spawn; detected otherwise
],
```

`auto` = spawn → fastcgi → inline. `'background' => false` on a task forces
inline. File params are moved into the run's `-files/` dir and removed after
the run. A queued run that never starts within 30 s is reported `failed`
with the worker's stderr (`<id>.err`) — usually a wrong `php` path.
The worker and `task:run` use the web app's container, so languages, shared
fields and collation are the same in every runner. `TaskRegistry::run()`
makes the default language current for the `run` closure and restores the
request's in `finally`, so a hook run inside a `/en/…` request (`inline`,
`fastcgi`) reads the same content (`$task->pages()->in('en')` for a
translation). Tests: `tests/Multilingual/InlineTaskLanguageAppTest.php`.

### Run records & semantics

- One run per task at a time (flock on `writable/logs/tasks/<name>.lock`);
  a second run ends as `skipped`.
- Statuses: `queued`, `running`, `done`, `failed`, `skipped`, `interrupted`
  (record says running but the lock is free → the process died).
- Records: `writable/logs/tasks/runs/<name>--<Ymd-His>-<hex>.{json,out,err}`,
  newest 30 per task kept; one line per run in `writable/logs/tasks/tasks.log`.
- `set_time_limit` from `timeout` (default 0 = unlimited); content cache
  flushed after a successful run unless `'flush_cache' => false`; exceptions
  become an error line + exit 1.
- Task files are `require`d whenever tasks are listed (every admin page, for
  the menu) — keep their top level free of side effects; do the work in `run`.
- Tasks dir override: `paths.tasks` in `site/config.php`.

### Hooks (`TaskHooks`)

`on` takes `<event>[:<filter>]` patterns; the event part may use wildcards
(`page.*`, `*`). Filter = page path prefix for page events (`/blog` matches
`/blog` and below, `previous_path` too), collection name (wildcards) for
collection events. Fired by the admin controllers after the change is stored:

| Event | Payload (`$task->event()`) |
|---|---|
| `page.saved` | `path`, `title`, `template`, `created`, `previous_path` (renamed) |
| `page.moved` | `path`, `previous_path` (drag & drop to another parent) |
| `page.deleted` | `path`, `title`, `template` |
| `collection.item.saved` | `collection`, `slug`, `title`, `created`, `previous_slug` (renamed) |
| `collection.item.deleted` | `collection`, `slug`, `title` |
| `visibility.changed` | `pages` (`path`, `lang`, `transition` publish/expire, `at`), `items` (`collection`, `slug`, …) — from `VisibilityHorizon`, in the first request after a scheduled moment (public ones too); the first scan only sets the marker |

Every payload has `event`; `lang` only when it is about a translation. Hook runs use param defaults (a task with a
required param without default is skipped, logged to `app.log`), source
`hook`, the admin user as `user`. A failing hook never breaks the admin
action. Changes made by tasks (via repositories) fire no events, so hooks
cannot loop. Sort-only reorders fire nothing.

## Dashboard quick actions (0.65)

Reference: `docs/dashboard.md`. `DashboardController` ⇒ `cards` from
`Service\QuickActions::cards($mayManageUsers)` (container): entries of
`Service\DashboardLayout::actions()` (`site/content/_dashboard.yaml` `actions:`;
null = not set, `[]` = none), else `defaults()` = labelled pages (tree order),
labelled collections, `page-count`, `new-page`, `users`. Labels: `NewLabel:`
(`Page::$newLabel`, raw text | map; in `RESERVED_KEYS`, `SHARED_KEYS`,
`RESERVED_FIELD_NAMES`; front matter only), `new_label:` in
`_collection.yaml`; `QuickActions::text($label, $locale)` = exact code →
language → first text. Rights per card, never stored:
`NavGroups::canCreateUnder()` (also behind `PageController::mayCreateUnder()`)
+ `ContentRights::maySeePage()`, `canAccessCollection()`, chief editor for
`users`. Links: http(s) or a local path (`isLink()`). Unknown entry / broken
file ⇒ `app.log` warning, default cards. `page.saved` + `previous_path` /
`page.moved` listener in Bootstrap ⇒ `UserDashboard::pageMoved()` ⇒
`DashboardLayout::pageMoved()` (subtree;
replaced in the text, comments kept, else dumped anew). Tests: `tests/Admin/QuickActionsAppTest.php`.

## Dashboard boxes (0.65)

Reference: `docs/dashboard.md`. `Service\DashboardBoxes::all($widgets)`: ids
`core:review|drafts|recent|upcoming` (`CORE` ⇒ default width) and
`<plugin>:<widget>`, order / size from `DashboardLayout::boxes()` (`boxes:`; null
= not set ⇒ core, then `TwigExtension::widgets()` = metas the user may see).
Core rows null ⇒ no box (recent / upcoming when empty). `DashboardController`
renders plugin bodies (`renderWidget()`: null = nothing, throws after logging);
`lazy` ⇒ `html` null ⇒ `[data-box-src]` filled by `admin/assets/dashboard.js` from
`GET {adminPath}/dashboard/box/{plugin}/{id}?size=` (`box()`: role again, 200 / 204 /
404 / 500, session closed before the render; a redirect = failure). Template
`@admin/_dashboard_boxes.twig` (`data-box`, `#review-queue`, `#my-drafts`,
`#recent-entries`, `#upcoming`, `#widget-<plugin>-<id>`).
`Service\RecentEntries`: `UserPrefs` key `recent` (JSON `{e, l, t}`, `KEEP` 20,
`SHOW` 10), fed by `onEvent()` (saved / moved / deleted listeners in Bootstrap;
moves + deletes rewrite every account's list via `UserPrefs::all()`) and by
`record()` in both controllers' `saveRevision()` (no `*.saved` event there); never
throws. `Service\Upcoming::entries()`: `DAYS` 14, published only, a blocker other
than a scheduled parent ⇒ left out, a translation's same date once. Tests:
`tests/Admin/DashboardBoxesAppTest.php`.

## Dashboard edit mode (0.65)

Reference: `docs/dashboard.md`. `Service\UserDashboard` (used by `QuickActions` +
`DashboardBoxes`) = layout of the signed-in user, per part (`actions`, `boxes`):
own copy (`UserPrefs` key `dashboard`, JSON as in the file + `base` hashes; only
while `Roles::top()` is in `may_adjust`, exact role) → `DashboardLayout::actions($role)` /
`boxes($role)` (role, else everyone) → null = default. `outdated()` (base ≠ now ∧ part
differs) ⇒ `#dashboard-outdated`, `keep()` / `reset()`. `UserDashboard::pageMoved()` =
file + every copy, bases carried over. `DashboardLayout::save()` under the lock:
`version($role)` = hash of that part only; `withKey()` replaces single top-level
keys in the text (checked by parsing, else dumped anew), empty ⇒ file removed,
unreadable ⇒ RuntimeException, never overwritten. `raw()` / `read…()` = the one codec.
`Service\DashboardEditor`: scopes `everyone` | role | `me`; a posted part equal to
what is followed ⇒ not stored; `hidden` = available boxes left out ⇒ others `new`;
`me` shows inherited entries only when usable (no foreign titles / paths).
`DashboardEditController`: `GET|POST {adminPath}/dashboard/edit`, `POST …/reset|keep`,
`scope()` = the only rights check (admin | may adjust), 422 / 409 / 500 re-render.
UI `@admin/dashboard-edit.twig` + `admin/assets/dashboard-edit.js` (hidden input
`layout` always current, `Station0Unsaved`). Tests: `tests/Admin/DashboardEditAppTest.php`.

## Dashboard box settings (0.65)

`Registrar::dashboardWidget(…, settings:, optional:)`: fields via `settingFields($schema,
true)` (`WIDGET_SETTING_TYPES`; select `options` or `options_from: streams`).
`Plugin\WidgetSettings` (static): `values()` (typed, not allowed ⇒ default), `changed()`
(= the stored form), `usable()` (streams among the options). Layout entry
`{box, size, settings}` (`DashboardLayout::readSettings()`: names ⇒ scalars, sorted;
identity = box + settings, no instance id). `DashboardBoxes::widget($meta, $settings)` ⇒
`settings` / `values` / `about` or null (stream gone / closed ⇒ no box, 404 from the
lazy route, which takes `settings[…]` in the query and checks them again); streams =
pages with `allowedChildTemplates` the user may open. `data($user, $values)` only for
widgets with settings. Renames: `DashboardLayout::moved()` (cards + setting values that
are the path). Edit mode: inputs `[data-setting]` (`data-unset` = default JSON),
`template[data-box-tpl]` per box with settings, `option[data-many]` stays on offer.
Analytics `MostRead` (`analytics:most-read`, optional): `Report::pages($from, $to, $under,
$also)` (range `/x/` … `/x0` on the `(dim, value, day)` index) + `PageMoves::sources()` /
`resolve()` for old addresses. `Store::keptPages()`: day rows of `page` = top
`ROLLUP_LIMIT` + `PAGES_PER_FOLDER` 50 per folder, ≤ `PAGES_EXTRA` 500 (measured:
as right as a limit of 2,000 at a quarter of the size). Tests:
`tests/Admin/DashboardBoxSettingsAppTest.php`, `tests/Plugin/Analytics/MostReadAppTest.php`.

## Members-only access (`access`)

Off by default. In `site/config.php`:

```php
'access' => [
    'mode'         => 'members',          // 'public' (default) | 'members'
    'public'       => ['/', '/info/*'],   // always public; `*` = prefix
    'redirect'     => '/',                // anonymous visitors of gated pages go here (always public)
    'media'        => true,               // members mode: also gate /media + /thumb (403)
    'loginPath'    => '/login',           // enables the member sign-in routes (always public)
    'rememberDays' => 365,                // "remember me" sign-ins (sliding)
    'sessionHours' => 12,                 // sign-ins without "remember me"
],
'admin' => ['roles' => ['admin', 'editor']],  // who may enter the admin
```

- **Per page:** `Access: public|members` in front matter overrides the mode for the page and its sub-pages (the homepage's own setting is not inherited). This also gates a section of an otherwise public site (`Access: members` on `/blog`).
- **Media follow their page** (`AccessPolicy::mediaRequiresMember()`): `/media/blog/post/x.jpg` and its thumbnails are gated exactly when `/blog/post` is; collection assets follow the mode; `media: false` leaves all media public.
- **Listings:** for anonymous visitors `top_level_pages()`, `nav_pages()`, `child_pages()` and `page()` leave out members-only pages (`AccessPolicy::visiblePages()`), so titles and teasers don't leak. `includeGated=true` (last argument) keeps them, e.g. a public teaser list. Because blocks may list pages, `PageRenderer` caches signed-in and anonymous renders apart.
- **Preview** of non-live pages is limited to `admin.roles` — members never see drafts.
- **Who counts as signed in** (`Visitor`): a guest with a pass from a site action (`$ctx->visitor()->grantPass($identity, $ttl, $label, $meta)`), a member signed in at `loginPath`, or an admin/editor signed into the admin. Cookie `station0_pass` (HttpOnly, `Secure` from `session.secure`), token hashed in `station0_passes`; deleting or deactivating a user ends their passes on the next request.
- **Templates:** `visitor` global (`authenticated`, `guest`, `member`, `staff`, `label`, `email`, `expiresAt`, `meta`), `access` global (`loginPath`, `linkPath`, `passwordPath`, `logoutPath`). Sign-out is a POST (with `csrf` fields) to `access.logoutPath`.
- **Sign-in routes** (`MemberAuthController`): `GET/POST {loginPath}`, `POST/GET {loginPath}/link` (one-time e-mail link, 20 min), `POST {loginPath}/password`, `POST {loginPath}/logout`. The page is the site's `login.twig` (else `@admin/member-login.twig`) with a `login` variable: `error` (`invalid`, `throttled`, `link_invalid`, `password_short`, `password_mismatch`, `not_signed_in`), `notice` (`link_sent`, `password_set`, `signed_out`), `email`, `retryAfter`, `next`, `paths`. Optional e-mail template `emails/login-link.twig` with blocks `subject` and `body` (vars `url`, `minutes`, `member`, `site`). Requires a valid `mail.from`.
- **Accounts:** role `member` (`Role::SUBSCRIBER`); create in the admin, with `console user:create <user> <email> member`, or from an action (`$ctx->members()->create()`). Public sign-ins never touch the delight-im session; members are refused at the admin login (`admin.roles`).
- Static thumbnails (`thumbs.static`): `Bootstrap::thumbService($config, $media, $access)` (container and `console thumbs:warm`) gives `ThumbService` a `staticAllowed` callback (`!mediaRequiresMember()`), so thumbnails of members-only media stay in `cache/thumbs/` and are always served through PHP and the gate. Copies written to `public/thumb/` *before* a page was gated stay public — run `console thumbs:clear` after gating a section.

## Site actions (`site/actions/*.php`)

The site's own request handlers — one file per action, `_*.php` files are helpers. Same loading model as site tasks (`ActionRegistry`, isolated `require`, broken definitions logged and skipped):

```php
return [
    'path'    => '/contact/send',   // static path; not under the admin, /media, /thumb or loginPath
    'methods' => ['POST'],          // default
    'access'  => 'public',          // 'members' = signed-in visitors only (403)
    'handler' => function (ActionContext $ctx) {
        if (!$ctx->throttle()->hit('contact:' . $ctx->ip(), 5, 3600)['allowed']) {
            $ctx->state()->flash('error', 'throttled');
            return $ctx->back();
        }
        $ctx->state()->flash('sent', true);   // template: action_state('contact').sent
        return $ctx->redirect('/contact');
    },
];
```

- `ActionContext`: `input()` (trimmed; read passwords from `request()->getParsedBody()`), `method()`, `ip()`, `state($ns = action name)` → `ActionState` (`get/set/forget/flash/clear`, session-backed), `visitor()`, `members()`, `throttle()`, `pages()`, `collections()`, `mail()`, `log()`, `config('a.b')`, `redirect()` (local paths only), `back()`, `render()`, `json()`. Returning null = `back()`.
- Forms post with the `csrf` fields (global `Guard`; printing them starts the session, so a form page is `private, no-store`). Every action request starts the session. An action path shadows a page with the same path.
- `action_state('<ns>')` in Twig returns the state and consumes flashed values — read it once per render.

## Plugins (`plugins` config) — experimental

Reference: `docs/plugins.md`. Optional features enabled per site; an
unlisted plugin is never loaded (no classes, routes, middleware, services).

```php
'plugins' => [
    'redirects' => ['log404' => true],          // bundled: Station0\Plugin\Redirects\Plugin
    \Acme\Station0Sitemap\Plugin::class => [],  // Composer package (FQCN)
],
```

- **Loading:** `Bootstrap::plugins($config, $logger)` → `Plugins::load()`,
  shared by `createApp()` and `bin/console`. Short name ⇒
  `Station0\Plugin\<Studly>\Plugin`, else FQCN. Config order = registration
  order. Unknown name / missing class / not a `Plugin` / constructor or
  `register()` throws / `extra.station0.requires` mismatch ⇒ logged
  (`Plugin '…' skipped`) and left out; a half-registered plugin leaves nothing.
- **Contract:** `Plugin::name()` (`[a-z][a-z0-9-]*`, not a core admin segment — `Plugins::RESERVED_NAMES`) + `register(Registrar)`,
  constructed as `new $class($options)` (`BasePlugin` merges over
  `defaults()`). `register()` only declares (runs every request) — no I/O.
  Runtime callbacks reach services via `$r->get()` (bound once the container
  is built). Slim binds route / middleware closures to the container, so
  `$this` there is not the plugin.
- **Registrar → Bootstrap:** `service` (container; core ids not replaceable),
  `publicRoutes` (before actions + catch-all), `adminRoutes(fn, role)` (group
  `{adminPath}/{name}` in the authed group + `RoleMiddleware`), `middleware(mw,
  when)` (see stack), `on` (Events), `notFound` (`PageController::notFound()`
  and the `/media` 404 in `AssetController`; first Response wins),
  `twigFunction/Filter/Global`, `templates(ns, dir)`, `adminNav` (`plugin_nav()`
  in `layout.twig`, `data-nav="plugin-{name}"`), `contentPanel` / `contentBadge`,
  `dashboardWidget` (boxes of the dashboard, see "Dashboard boxes"; role,
  `data($user)` null ⇒ hidden, throw ⇒ logged + skipped, `lazy` ⇒ own request;
  redirects `404-trend`, analytics `traffic`, both lazy; tests
  `tests/Plugin/DashboardWidgetsAppTest.php`),
  `command` (bin/console default branch; `$r->get()` = the console's container),
  `migration` (applied in the `PDO` factory, `station0_migrations`; each in
  `Sqlite::transaction()` with the id re-checked inside),
  `translations` (under core keys in `lang`), `head` (core Twig function
  `head_tags()` in `TwigExtension::headTags()`, always defined; context from
  the template + `CurrentRequest`, set by a middleware only when some plugin
  declares `head` or `search.log` is on), `pageFields` (`PluginFields`: sections in
  `pages/edit.twig` posted in the same `fields` JSON, stored as
  `{prefix}_{name}` in `Page::$extra`, `translate: false` keys added to
  `ContentRepository`'s shared fields; pages only; one owner per stored key:
  `Plugins::checkFieldKeys()` skips the later plugin, `TemplateBlocks` drops
  a manifest field in `Plugins::pageFieldKeys()`, both logged), `fieldDefault`
  (`FieldDefaults::values()`, laid over `PageFields::values()` in
  `PageController::editorData()`: unsaved page ∧ key not in `Page::$extra`;
  first value that `fit()`s the field wins, a misfit / throw is logged; null
  service when nothing is declared; tests `FieldDefaultAppTest`), `settings` (see
  Settings below), `reservePaths`
  (`Plugins::reservedPaths()` → `Plugins::systemPaths($c)` = adminPath,
  `/thumb`, loginPath, action paths + those: the one list for redirects,
  analytics, SEO Markdown negotiation;
  `*.ext` = suffix, `Plugins::isReserved()`, `Rules::validate()` checks a
  regex's ending; a Closure = paths known at runtime, resolved in
  `Plugins::reservedPaths()`).
- **Settings:** `Registrar::settings(schema, role, label)` — dict-form, keys
  = option dot paths (`ai.training`), types `Registrar::SETTING_TYPES`
  (text, textarea, number, boolean, color, static select). Stored by
  `SettingsStore` in `site/content/_plugins/{name}.yaml` (flat path ⇒ value,
  lock in the temp dir, `AtomicFile`, empty ⇒ file removed); dir passed by
  `Bootstrap::plugins()` (`paths.content`). `Plugins::load()` builds the
  plugin from config, then — when it declares settings and a file exists —
  `PluginSettings::applicable()` (declared, not set in config, typed via
  `PageFields::typed()`) + `merge()` (config keys win) and builds + registers
  it again; a throwing rebuild ⇒ logged (`saved settings ignored`), config-only
  build kept. `Plugins` keeps `className()`, `options()` (config),
  `base()` (config-only instance), `storedSettings()`, `settingsOf()`, `info()`
  (overview rows, `packageOf()` shared with `checkRequires()`).
  `PluginSettings` service: `form()` (value = posted / `config()` path /
  config / stored / default; `locked` = path set in config), `save()` (stores
  only values ≠ the config-only build, each checked by `fits()`: select
  option, number `min` / `max` / `step`, `#rrggbb`; plugin constructed with
  the result ⇒ its exception = 422 message, then `FileCache::flush()`).
  Routes `{adminPath}/{name}/settings` GET/POST per plugin in Bootstrap
  (before plugin admin groups, `RoleMiddleware(role)`) →
  `PluginSettingsController` (`@admin/plugin-settings.twig`, form names
  `settings[<path>]`, booleans with a hidden `0`, 303 `?saved=1`).
  `SettingsController` lists `Plugins::info()` in a "Plugins" section
  (`#plugins`) with links for `PluginSettings::editable()`. `seo` declares
  `ai.training` / `ai.search` (admin). Tests:
  `tests/Plugin/PluginSettingsAppTest.php` (fixture `SettingsPlugin`),
  `tests/Plugin/Seo/SeoSettingsAppTest.php`.
- **Panels:** `@admin/_plugin_panels.twig` after the page / collection-item
  edit `<form>` (not inside — self-contained, act via the plugin's admin routes
  with `station0.post()`); `data(?entity, $user)` null ⇒ hidden; new entity ⇒
  `null`; targets `page`, `page:/path` (+ subtree), `page:=/path` (that page only), `page@template`, `collectionItem[:name]`
  (`Plugins::targets()`). Badges: `@admin/_plugin_badges.twig` in tree rows,
  stream records and collection item rows.
- **Events:** `Station0\Support\Events`; admin controllers take `?Events`
  (was `?TaskHooks`). Container wires plugin listeners first, then one `*`
  listener → `TaskHooks::dispatch()`. Matching = `Events::matches()`
  (`TaskHooks::matches()` delegates).
- **Tests:** `tests/Plugin/` — `TestSite` builds a temp skeleton;
  `PluginAppTest` boots `Bootstrap::container()` + `app()` with a fake signed-in
  user in `$_SESSION` (Auth is final); `PluginConsoleTest` runs `bin/console`
  with `SITE_PATH`.

## SEO plugin (bundled plugin `seo`)

Reference: `docs/seo.md`. Code: `src/Plugin/Seo/`. Off unless
`'plugins' => ['seo' => [...]]`.

- **`Resolver`** decides everything (indexable, title, description, image,
  canonical, robots flags, alternates); `Head` (the `head()` contribution),
  `Sitemap` (FileCache `seo:sitemap:{base}`; walks `all()`, live per language), `Robots`, `Llms` and
  `Markdown` only format its answers. `discoverable()` = indexable ∧ own
  canonical ∧ not `sitemapExclude` (sitemap + llms files);
  `markdownUrl()` (`/about.md`, home `/index.md`, per language). Per-page values = `PluginFields::values('seo', $page)` memoized in
  a `WeakMap` (not `spl_object_id` — ids are reused).
- **Indexable** = `indexing` (+ env `STATION0_NOINDEX`) ∧ `isLive()` ∧
  `translated` ∧ not `AccessPolicy::pageRequiresMember()` ∧ template not in
  `noindexTemplates` ∧ (`unlistedIndex` or not unlisted) ∧ no own /
  `Seo_subtree` ancestor noindex.
- **Head:** error pages / non-200 → robots noindex only (template keeps its
  `<title>`); preview → `noindex, nofollow`, no canonical; a query parameter
  outside `paginationParams` = variant (noindex, canonical without query, no
  alternates). Twig global `seo.title` = `titleTag`; the layout skips its own
  `<title>` only when `seo.title` ∧ `page` ∧ `status` 200 (same rule as Head).
- **Images:** JPEG / PNG only, through `ThumbService::url(…, 1200, 630,
  'cover', 'original')` + `plan()` dimensions; members-only media skipped.
- **Fields:** sections `seo` (editor) and `seo-advanced` (admin, incl. `jsonld`);
  `subtree` and `canonical` are `translate: false`. Labels are lang keys
  (`lang/en.php`, `cs.php`); `PluginFields` translates them via the admin
  `lang` closure from Bootstrap.
- **Structured data:** `Schema` builds one `@graph` (`Head::render()`,
  only when `Resolver::hasStructuredData()` = indexable ∧ own canonical,
  not preview / variant / error). `@id`s `{base}/#website`,
  `/#organization` (`/#person`), `{canonical}#webpage` / `#breadcrumb` /
  `#primaryimage` / `#main`. Facts come from `Resolver`
  (`schemaOf()` = option `schema` / `articleTemplates` → Article / streams
  → CollectionPage, `breadcrumbs()`, `published()` / `modified()`,
  `author()` incl. `options_from: collection:` items, `faq()` from `faq`
  blocks, `translations()` shared with `alternates()`, `ownDescription()`).
  Extensions in order: plugins implementing `Seo\SchemaExtension`, the
  template variable `seo_schema`, the admin field `Seo_jsonld`
  (`Schema::parseCustom()`, invalid ⇒ ignored + `JSON-LD ✕` badge);
  same-`@id` nodes merge, `#x` / `/#x` ids are relative. `Schema::prune()`
  drops empty values, `encode()` uses `JSON_HEX_TAG`. `social` also feeds
  `<link rel="me">`.
- **llms / Markdown:** `Llms` — `/llms.txt` (`sections()`: option
  `sections` or home + single top-level pages, then one per top-level page
  with sub-pages; `newestFirst`; description only from `ownDescription()`;
  other languages as H2 + H3 sections, or `perLanguage` ⇒ `/en/llms.txt`,
  `languageFor()`), `/llms-full.txt` (`Markdown::page($p, 2)`, `fullExclude`,
  `fullLimit` → `fullPages` / `fullBytes`, failures logged + skipped).
  Cache keys `seo:llms:{base}:{lang}`, `seo:llms-full:{base}:{lang}:{variant}{render signature}`,
  `seo:md:{base}:{lang}:{path}:{variant}{render signature}` (variant = signed-in / anonymous;
  gated `.md` not cached). `Markdown::serve()` — route `/{path:.+}.md`
  (registered after `/media` / `/thumb`, so files win; resolves translated
  slugs itself, 301 from the folder slug) and the `Accept: text/markdown`
  middleware (`prefersMarkdown()`, `Plugin::negotiable()`; returns null ⇒
  the HTML route answers). Body: text blocks as stored (`absolutize()`:
  inline / reference links, HTML `href` / `src`, outside code fences;
  `link()` = localizeTo + base, page-local files via `resolveRef()`), other
  blocks `blocks/<type>/markdown.twig` (entity-decoded) else
  `HtmlToMarkdown::convert()` of `BlockRegistry::render()` (its error
  comment ⇒ exception). `demote()`, `tidy()`.
  Intro: home-page field `Seo_llms_intro` (section `seo-llms`, target
  `page:=/`) else option `llms.intro`. `<template>.markdown.twig` (page,
  fields, content) replaces the body part.
- **IndexNow** (option `indexnow`, off by default): `IndexNow` service —
  key = env `INDEXNOW_KEY` else `writable/indexnow.key`
  (`KeyFile::loadOrCreate()`), route `/{key}.txt` (exact path,
  reserved via a closure). Listens to `page.saved` / `page.moved` (every
  indexable translation + parent; after a rename / move old URLs of the page
  and subpages, `previous_public_path`), `page.deleted` /
  `page.translation.deleted` (URLs noted by a middleware on the admin delete
  POST, `snapshot()`), `visibility.changed` (`Resolver::indexable($page,
  $now)` — expiry judged at `at - 1`). Queue deduplicated, sent once per
  request through `AfterResponse` (required ctor `defer:`), `batchSize`
  per POST through `HttpClient` (`StreamHttpClient`: curl / stream; tests
  `set()` a fake in the container). `blocked()`: indexing off, local
  `canonicalBase` host (`isLocalHost()`), no valid key. Never throws;
  `writable/logs/indexnow.log`, cut to its newer half above `logLimit`.
  Console `seo:indexnow [path…|--all] [--dry-run]`.
- **Routes** (reserved): `/llms.txt`, `/llms-full.txt`, `*.md` (suffix form
  of `reservePaths()`, `Plugins::isReserved()`), `/robots.txt`, `/sitemap.xml` (runs
  `VisibilityHorizon::check()`), `/sitemap` → 301, `/.well-known/tdmrep.json`
  (404 unless `ai.training` is false). Staging middleware adds
  `X-Robots-Tag: noindex, nofollow`. AI user agents: `AiBots`.
- **Admin previews:** `Preview::resolve($path, $lang, $input)` — the
  saved page (`in($lang, true)`) with the form's `title` / `metatitle` /
  `fields` JSON laid over a clone (`PluginFields::apply()`, so only sections
  the user sees; a `summary` key too), body = saved render
  (`PageRenderer::render()`); returns Resolver's title / description /
  share values / image (+ local `src`) / robots / indexable and
  `placeholders` (each own field emptied on a second clone). Route
  `GET|POST {adminPath}/seo/resolve` (adminRoutes, editor, JSON, `private,
  no-store`). Panel `preview` (`@seo/preview.twig`, saved pages only) moves
  itself after `#plugin-fields-seo-seo`, posts on input (debounced, via
  `station0.post` after `DOMContentLoaded`), sets placeholders and pixel
  meters (canvas Arial 20 / 14 px vs `Preview::TITLE_PX` / `DESCRIPTION_PX`).
- **Tests:** `tests/Plugin/Seo/` (`SeoPreviewAppTest`: resolve = head values).

## Analytics (bundled plugin `analytics`)

Reference: `docs/analytics.md`. Code: `src/Plugin/Analytics/`. Off unless
`'plugins' => ['analytics' => [...]]`. No cookies / storage API / IP / UA
stored (legal design in the doc, with CZ / EN privacy-policy texts).

- **`Collector`** (plugin middleware, every request; cheap exits first):
  GET, 200 / 304, HTML (or no Content-Type), path not `skipPaths()`
  (`Plugins::systemPaths()`, `/media`, `/_s0`), `ContentRepository::find()` live (preview /
  404 never), not `BotCheck::isAutomated()` (bot UA / no `Accept-Language` / prefetch) /
  GPC-DNT (`respectGpc`) / staff (`Visitor::current()['staff']`,
  `countStaff`) / `excludePaths` globs (folder + `station0.publicPath`).
  The hit (classes only + `fingerprint` = truncated
  `ClientIp::fromRequest()` (deprecated `ipHeader` = first header value,
  only when that did not resolve) | UA | host, `proxy` =
  `proxySignal()`: forwarding header present while the address is the peer,
  `!` = private peer) is queued and written after the response (`AfterResponse`,
  required ctor `defer:`, like IndexNow); `flush()` writes it (tests
  call it). Beacon: `GET /_s0/a` (`beacon()`, reserved path, 204, no-store,
  `sameOrigin()`): `t=p` (beacon mode: records with the script's `pv`,
  dedup `hasPv()`; both: `confirm()` = human), `t=e` (`engage()` ms).
  `Beacon::script()` via `head()` when `collect` ≠ server (both: server
  `pv()` printed; beacon: random per load in JS). GET + `credentials:
  'omit'` instead of sendBeacon: no CSRF guard, no session, no cookie.
- **`Store`**: own PDO (WAL, `busy_timeout` 250 ms, `user_version` =
  `FORMAT`). Tables `hits` (visitor = sha256(salt|fingerprint)[0..16],
  `vstart` 30-min visits, entry, source / channel / utm of the visit copied
  from its last hit), `visits` (n, last — bounces / exits, written in the
  same transaction), `daily` / `daily_dim` (`DIMS`, top `ROLLUP_LIMIT`),
  `salt` (today), `daily_h` / `daily_dim_h` (FORMAT 2, 0.37: the rollup
  over `human = 1`, a row per rolled day even with zeros — a `daily` day
  without one = rolled before the split; `upgradeFrom1()` re-rolls days
  with raw hits), `daily_b` / `daily_dim_b` (FORMAT 3, 0.38: over
  `bot = 0`; `hits.bot` set by `markBots($day)` = `Bots::isSuspect()` per
  visit with `n ≥ REGULAR_MIN` — regular: CV of gaps ≤ `MAX_CV`, median ≤
  `REGULAR_MEDIAN`; fast: `FAST_MIN` views, median ≤ `FAST_MEDIAN` —
  in `rollup()` and `markBotsToday()` (0.41.1: marker `bots:<day>` = `at|max hit id` in table `marks` (FORMAT 6), skipped when no new hit or younger than `MARK_EVERY` 60 s; `markBots()` writes only changed visits, one transaction); `upgrade()` adds the
  column and re-rolls days with raw hits; `pdo()` runs schema + upgrade +
  `user_version` (last) in one `Sqlite::transaction()`, a failure keeps the
  old version; FORMAT 7: a current version without `bot` is upgraded again), `proxy_check` (per day hits /
  forwarded / private / header, `proxyCheck()`; FORMAT 4, 0.38.1:
  emptied on upgrade — `proxySignal()` skips a header whose nearest
  address equals the peer), `beacon_limit` (FORMAT 5, 0.39: `k` =
  hash of salt + `Detect::truncateIp()`, minute window `n` ≤
  `BEACON_PER_MINUTE`, `views` today ≤ `BEACON_VIEWS_PER_DAY` (beacon
  mode `t=p`); `beaconAllowed()` 0 / 1 / 2 = first drop, logged once by
  `Collector::underLimit()` inside the deferred job; pruned with the
  salts). `salt()` missing ⇒ `maintain()`: rollup finished
  unrolled days (`Aggregate`), delete past salts, prune `rawDays` /
  `retentionMonths`.
- **`Aggregate`** (raw SQL over a WHERE of fixed columns: `f` CTE joined to
  `visits`), **`Report`**: `range()` (today / 7d / 30d / 90d / 12m = 12
  months from the 1st / custom, cut to `Store::oldestKeptDay()` and `MAX_DAYS`; prev = same length before; bucket hour /
  day / month), `run()` = totals + previous + `delta` (Δ %, `bounceRate`
  in percentage points) + series (per bucket visits / bounces +
  `viewsPerVisit` / `bounceRate`, null without visits, `prev…`) + dims;
  unfiltered = rollups + unrolled raw days, filtered (`FILTERS`) = raw
  only (`coverage` = first raw day when the period is longer).
  `scoped()` (`SCOPES`: '' | `h` = `human = 1` | `b` = `bot = 0`;
  `confirmed()` = `h`) = clone over `daily_{h,b}` ∪ unsplit `daily` days
  + raw rows with the condition (`unsplitBefore()`; `b` runs
  `markBotsToday()`); default `Plugin::scopeOf()` = `h` for `both`, else
  `b` (Traffic unless `?views=all` — in `keep`, export too; widget
  `bots` note, panel, badges); left-out share line `#an-bots` (`b`: only
  when > 0), `unsplit` notice + no comparison. `proxyNotice()` (7 days,
  ≥ 20 hits, private ≥ 50 % or forwarded ≥ 80 %) ⇒ `#an-proxy` with the
  config line, widget link.
  Visitors = sum of daily uniques.
- **Admin:** `AdminController` `{adminPath}/analytics` (editor,
  `@analytics/traffic.twig`, click-to-filter = `FILTER_OF`, `Charts::bars`;
  `?metric=` = `METRICS` visitors | per_visit | bounce, `rateChart()`,
  kept in `base` / `keep`),
  `/export` (daily totals or `what=tables`, `Support\Csv` defuses). Widget
  `traffic` (`Plugin::widget()`), panel `traffic` (30d, `page` filter),
  badge (`badges`, `Report::pageViews()` memoized). Settings (admin).
  Console `analytics:rollup|stats|export|purge`.
- **Tests:** `tests/Plugin/Analytics/` (`ProxyAndBotsAppTest`: notice,
  configured proxy, confirmed views, FORMAT upgrade; `BotHeuristicsTest`:
  rules, rollup, Traffic in server mode; `BootsAnalytics` keeps the
  container + optional Store clock); bench `WriteBenchTest` (`--group bench`).

## Feeds (bundled plugin `feed`, 0.58)

Reference: `docs/feed.md`. Code: `src/Plugin/Feed/`. Off unless
`'plugins' => ['feed' => [...]]`.

- **`Feeds`** (service): `definitions()` per current language (memo) —
  `feeds: auto` = live streams (`ContentQuery::pages(deep)` with
  `allowedChildTemplates`) at `<stream>/feed.xml` (`defaultPath()`), or the
  configured list (`Plugin::feedList()`: `source` path(s), `path`,
  `template`, `deep`, `limit`, `format`, `title` / `description` string or
  lang map, `fullContent`; source not live ⇒ no feed); `site` adds
  `/feed.xml` over every feed's sources. `match($path)` (prefix already
  stripped; translated slugs via `resolvePublicPath()` of the folder part —
  LanguageMiddleware leaves `…/feed.xml` untranslated), `url()`
  (`publicPathOf()` + `Languages::url()`), `linksFor($page)` (home = all,
  else feeds whose source is the page or an ancestor), `entries()` =
  `ContentQuery::pages(parent, date-desc, limit)` anonymous (live, listed
  unless `includeUnlisted`, members-only out), several sources merged by
  `PageOrder::sort()`. `document($def, $signedIn)`: signature (def, lang,
  base, flushedAt, options, each entry path + index mtime + title) ⇒ ETag,
  FileCache key `feed:<sha1>` (not for signed-in), Last-Modified = max
  entry mtime / date / flushedAt. Entry: `PageRenderer::render()` (summary
  fallback, `fullContent` + `absolutize()`), summary fields
  (`Support\Text::fromMarkdown`), image fields / first `<img>` (`/thumb` ⇒ `/media`),
  page-local raster only, `mediaRequiresMember` skipped. Origin = option
  `baseUrl` → plugin `seo`'s `canonicalBase` → config `baseUrl` (never the
  request); ids (`<guid>`, Atom `<id>`, `idOf()`) stay on option / config
  `baseUrl` (`$idBase`), `isPermaLink="false"` when they differ.
- **`Xml`**: `rss()` (atom:link self, content:encoded CDATA — `]]>` split,
  dc:creator, enclosure + media:content) / `atom()` (feed author = site
  name, summary text, content html escaped, enclosure link); `esc()` drops
  characters XML 1.0 forbids.
- **Plugin:** routes `/{file}` + `/{dir:.+}/{file}` (GET + HEAD; file names
  = `feed.xml` + configured basenames), `VisibilityHorizon::check()`
  first, unknown ⇒ `Plugins::resolveNotFound()` else plain 404;
  `notModified()` (If-None-Match wins); `public, max-age=300`, signed-in
  ⇒ `private, no-store`. `reservePaths(Closure)` = existing feed paths
  only. `head()` autodiscovery (no preview / non-200), Twig `feeds(page)`,
  settings `limit` / `fullContent` (admin), console `feed:list` /
  `feed:show`. Lang `src/Plugin/Feed/lang/`.
- **Tests:** `tests/Plugin/Feed/FeedAppTest.php`.

## Redirect manager (bundled plugin `redirects`)

Reference: `docs/redirects.md`. Code: `src/Plugin/Redirects/`. Off unless
`'plugins' => ['redirects' => [...]]` (options `auto`, `log404`, `ignore404`,
`maxAge`, `logLimit`). Default `ignore404` = `Plugin::IGNORE404` (`fnmatch`,
casefold, `*` crosses `/`; a config list replaces it), never stored;
`Log::patterns()` → the `?ignored=1` view lists them (`#ignore-globs`).

- **Rules:** `site/content/_redirects.yaml` (list of `from`/`to`/`status`/
  `type: regex`/`force`/`caseless`/`query: drop`/`count`/`auto`/`note`).
  `Rules` normalizes + validates (reserved sources: adminPath, `/thumb`,
  loginPath, action paths; regex anchored, compiles, no named groups;
  placeholders only in path/query of an absolute `to`; local targets
  normalized against `//host`), builds targets (`Rules::target()`), detects
  auto subtree rules (`Rules::subtree()`).
- **Compiled:** `Compiler` → `writable/cache/redirects.php` (exact hash maps,
  one combined `(?|…(*MARK:i)|…)` regex delimited by `\x01`, force maps,
  `byTarget` / `bySubtree` / `byFrom` admin indexes) + `redirects.force.php`
  (force subset). `Matcher::match($path, $query, $force)`: exact (incl.
  caseless map, lower index wins) then one `preg_match` with a lowered
  backtrack limit.
- **Store:** YAML read / write under `flock` (`AtomicFile`; a failed write
  keeps the old rules) then recompile (`Compiler::write()` best effort:
  not writable ⇒ both compiled files removed, compiled per lookup);
  `matcher()` recompiles when the YAML is newer (stat — 404 path / admin
  only); `forceMatcher()` reads only the force file, no stat (per-request
  `when` of `ForceMiddleware`). `recordMove($old, $new)`: drop rules from
  `$new` (rename back), flatten targets under `$old`, drop self-redirects,
  add `/old/{path*}` → `/new/{path}` with `auto` date. Broken YAML ⇒ no rules,
  writes refused (`RuntimeException`). Invalid rules kept, appended at the
  end. `Store::forConfig($config)` for site tasks:
  loads with adminPath / `/thumb` / loginPath reserved, new rules (`save()`,
  `import()`) are checked against `Plugins::systemPaths()` (`refused()`,
  container built on first use; `ActionRegistry` keeps a file's definition
  per process, so it is never `require`d twice).
- **Safety (0.60.4):** reserved paths (`Store::reserved()`) are never
  redirected (`Redirector::reserved()`, checked on a hit, force + notFound);
  Compiler VERSION 5 = each body `(?:…)`; `Rules::combines()` canary check,
  `(*…)` and control characters refused; `Matcher::failure()` + per-rule
  retry (`oneByOne()`) when the combined regex fails; `Log::recordDaily()`
  caps a day at `cap` paths (overflow row `Log::OVERFLOW` `*`, open in the
  trend); external referrers stored as origin only.
- **Runtime:** `Redirector::notFound()` is the plugin's notFound resolver
  (GET/HEAD; `/media/old/…` follows auto subtree rules), logs misses via
  `Log` (`station0_404`, ignore globs, cap with pruning, hit counters in
  `station0_redirect_hits`). Both writes go through `count()`: deferred
  (`AfterResponse`, required 4th ctor arg `$defer`), a failure = one WARNING,
  count dropped. 410 renders `410.twig`/`404.twig`. Permanent
  redirects `Cache-Control: public, max-age={maxAge}`, others `no-store`.
- **Log file (0.60.19):** `writable/redirects.sqlite` (`Log::FILE`; before,
  main DB + plugin migrations). `Log(PDO|string $db, …, legacy:, sqlite:,
  logger:)`: a PDO gets the tables (`SCHEMA`), a path is opened on first use,
  `BUSY_MS` 250 | `patient()` 5000 (admin, console). `settle()`: tables + rows
  of the main DB (`legacy`, own connection) + `user_version` `IMPORTED` in one
  IMMEDIATE transaction, then `dropLegacy()` (tables + their
  `station0_migrations` rows) ⇒ `SETTLED`, retried on the next open.
  `guard()`: corrupt ⇒ `SqliteRepair` + once more; `write()` = one
  transaction per call. `CURRENT` 3 (0.65): `addKindColumns()` (`bots`,
  `engines` in `station0_404` + `_daily`) in the same transaction as the
  version; a file still `IMPORTED` gets the columns too. Tests: `LogFileTest`.
- **Kinds of a miss (0.65):** `MissKind::of($request, $path)` in
  `Redirector::notFound()` ⇒ people | engines | bots: own address as referrer
  (`Log::isSelfReferrer()`) ⇒ bots, engine UA (`SEARCH` + `AiBots::SEARCH`) ⇒
  engines, `BotCheck::isAutomated()` ⇒ bots. `hits` = total, people = the
  rest (`hitsOf()`), other rows from before = people. Only the kind is stored, no
  IP / UA; referrers and `last_seen` have none. `search()` / `series()` /
  `clusters()` / `internalCount()` take a kind (default `all`),
  `kindCounts()` (+ `others` = no person asked); URL `?kind=` (none = people,
  ignored view = all). `prune()` drops bots-only paths first, bots start at
  most `cap` / 2 rows a day. `sortSelfReferrers()` (log view, CSV,
  widget, console): stored self-referrers (≤ 0.64.1) deleted, their hits ⇒
  `bots` (`peopleToBots()`; days only when no people hit is left). Tests:
  `MissKindTest`, `LogTest`, `LogFileTest`, `RedirectsAppTest`.
- **Events:** `page.saved` with `previous_path` and `page.moved` →
  `recordMove()` (note "Renamed/Moved in admin by {email}") when `auto`;
  `page.moved` with `redirect: false` is skipped. `askOnMove` (default true,
  admin setting) ⇒ Twig global `redirects_on_move` = `ask` (else `auto`):
  `pages/list.twig` renders `#move-redirect-dialog` (`.choice-dialog`) and
  `onTreeEnd()` asks before a cross-parent move (cancel / Esc ⇒ reload),
  posting `redirect=1|0`; `PageController::reorder()` puts it in the event
  (absent ⇒ true).
- **Deleted pages (0.53):** `PageController::delete()` (not a translation)
  reads `deletedUrls()` before the files go and dispatches `page.deleted`
  + `live` (live in any language), `public_paths` (code ⇒ public path,
  every non-default language it resolves in) and `on_delete` (posted,
  `[a-z0-9-]{1,32}`, else ''). Listener: `live` only; choice
  `Store::DELETE_CHOICES` parent | gone | keep, none ⇒ `askOnDelete` ?
  keep : `onDelete` (options + admin settings) → `Plugin::recordDelete()`
  ⇒ `Store::recordDelete($path, $parent, $choice, $note, $lang,
  $addRule)`: rules whose local target is the path or under it
  (`pointingInto()`, same language) ⇒ `to` = parent (410 ⇒ 301, exact
  self-redirect dropped) or 410; + `/path/{path*}` → parent | 410 (`auto`).
  Per language: `lang` rule from the public path when it differs from the
  folder path (parent = nearest ancestor found `in($code)`, else `/`), else
  retarget only. The sub-pages are deleted with the page (0.56), so the
  subtree rule covers their URLs. Twig global `redirects_on_delete` {ask,
  default} ⇒ `@admin/pages/_delete_redirect_dialog.twig`
  (`#delete-redirect-dialog`, list.twig + edit.twig) + `admin/assets/page-delete.js`
  (`Station0PageDelete.ask(form)`, called by admin.js for
  `form[data-page-delete]` before `data-confirm`; `GET
  {adminPath}/redirects/delete-info?path=` ⇒ `ask` / `incoming` / `parent`,
  not live or failure ⇒ plain confirm; answer posted as `on_delete`).
  Tests: `tests/Plugin/Redirects/DeleteRedirectsAppTest.php`, `StoreTest`.
- **Admin:** `AdminController` under `/admin/redirects` (role editor; editors
  only exact non-force rules — `mayEdit()`); rule list: `listFilter()` (`q`
  over from / to / note / lang / status, `kind` = `KINDS`, `sort` =
  `RULE_SORTS`), `RULES_PER_PAGE` pages (`p`), form closed unless `new` /
  `edit` / `from` prefill / 422 (then above the list), posted `list` =
  the list's query (`postedList()`), save ⇒ `?saved=<id>` opens the page
  showing that rule (`.is-current`). Hits: rule `count` (?bool, stored only when ≠ the
  option) else option `countAll` (default true, admin setting; Compiler VERSION 4), `Redirector::respond()` → `Log::hit()`; `/redirects/404` log
  (`Log::search()` filters / sort / paging, `Log::forgetResolved()` drops
  paths a rule or live page now answers on each view, `Suggester` target,
  bulk `paths[]` ignore, `back` = log query kept through the rule form), JSON
  responses for `Accept: application/json` (panel). Panel `@redirects/panel.twig`
  (incoming / blocking force / shadowed, "Add old URL"), badge `↪ n` / `↪ ✕`.
  404 insights: `Log` keeps `station0_404_daily` (`logDays`, kept for paths
  that left the log — `trend()` people open vs closed, engines, bots) and `station0_404_refs`
  (`REFS_PER_PATH`, `internal` = same host as the request, `www.` ignored;
  `ref=@site` filter); `series()`, `referrers()`, `clusters()`, sort
  `recent`. `Charts` renders the inline SVG (trend bars, sparklines).
  Routes `/404/export` (CSV, formula cells defused), `/404/redirect` (bulk
  exact 301s). `AdminController::sourcePage()` maps an internal referrer to
  its page's edit form.
  Strings in `src/Plugin/Redirects/lang/{en,cs}.php`.
- **Console:** `redirects:list|test|add|import|compile|404` (`Console`);
  `Store::import()` skips the row that closes a loop (`closingLoops()`).
- **Tests:** `tests/Plugin/Redirects/` (+ `--group bench`, excluded by default
  in `phpunit.xml`). `BootsApp::reboot()` = next request on the same site
  (Twig globals freeze after the first render).

## Admin UI (design system)

`admin/assets/admin.css` = tokens (`:root`: `--canvas`, `--surface`,
`--surface-sunken`, `--border(-strong|-subtle)`, `--text(-muted|-subtle)`,
`--accent` bottle green + `-strong` / `-soft` / `-ring`, `--ok|warn|danger|info`
+ `-soft`, `--radius(-sm|-lg)`, `--s-1…8`, `--text-xs…2xl`; widths (0.60):
`--content-max: clamp(1200px, 82vw, 1840px)` on `.admin-main` (unchanged
below ~1460 px), `--edit-aside-w` 300 px → 340 px `@media (min-width:
1800px)` (`.edit-page` grid), `--measure` 52rem = max line of
`.edit-main .field textarea`, `.field-info`, `.page-fields-hint` and of
ToastUI text (`.ProseMirror` `padding-right: max(25px, calc(100% -
var(--measure)))`, editor box stays full width); test
`AdminLayoutAppTest::testContentWidthGrowsOnWideMonitorsOnly`; legacy aliases
`--fg`, `--muted`, `--panel`, `--bg`) + components (`.btn` `.primary`
`.danger` `.btn-sm`, `.field`, `.tag`, tables, `.error` / `.notice-ok` /
`.notice`, `.card`, `.toolbar(.sticky)`). Templates use tokens, never hex
(a screen-specific `<style>` block in `pages/list.twig` too; the page
editor's styles are in `admin.css`, "Page edit"). `layout.twig`: sidebar = brand (`app.name`, else `station0`) ·
sections Content (core links, `nav_groups()`, collections last with a "no URL" hint) / Tools (`plugin_nav()`,
tasks, Users + Settings for admins) · footer: `admin_user()`, `station0 ·
app.version`. Icons: `_icons.twig` (`icons.icon(name)`, `icons.navIcon()`).
Collapse = `html.sidebar-collapsed` (localStorage `s0_sidebar`), drawer
below 761 px = `html.sidebar-open`. Stylesheet links carry
`?v={{ app.assetVersion }}` (`Bootstrap::assetVersion()`: package version +
newest mtime under `admin/assets/`; route `{adminPath}/assets/(vendor/)?<file>`,
`.css` / `.js` only, current `v` ⇒ `max-age=31536000, immutable`).
**Third-party libraries (0.26.2)** are vendored in `admin/assets/vendor/`
(no CDN): ToastUI Editor 3.2.3 (`toastui-editor-all.min.js`, `.min.css`,
`toastui-editor-dark.min.css`), SortableJS 1.15.2 (`sortable.min.js`),
js-yaml 4.1.0; licences + SHA-256 in its `README.md`. Upgrade:
`scripts/vendor_admin_assets.py` (version in `LIBS`; npm integrity /
pinned sha256; `--check`), then the check list in the README. Reference:
`docs/admin-access.md`. Tests: `tests/Admin/VendorAssetsAppTest.php`. Next phases: `TODO/admin-ui-redesign.md`.

**Page edit form** (`pages/edit.twig`): `.edit-page` grid = `.edit-head`
(sticky: breadcrumb, Preview = `url(page, editLang)`, Cancel, `#save-btn`
`data-save-shortcut` — Cmd/Ctrl+S in `admin.js`, also the collection form) ·
`.edit-main` (notices, language tabs, `#page-title` + state pill, tabs
`.edit-tab[data-tab]`, panels `[data-tab-panel]` `content` / `seo`) ·
`.edit-aside` (`_visibility_fields.twig` stacked by CSS, `#page-address`
parent / slug / template (text or select, see "Per-template block restrictions"), `section: meta` fields, updated + delete via `form=` to the hidden
`#delete-page-form` / `#delete-translation-form` outside the form). The
`<form>` is `display: contents`, so plugin panels (outside the form,
`.edit-panels[data-tab-panel=seo]`, `_plugin_panels.twig` with a
precomputed `panels`) share the grid. Content tabs come from
`fieldLayout.tabs` (manifest `tabs:`), `seo` always last. Tab in
`location.hash` (`#tab-<id>`, none for the first; also appended to the form
`action`, so the redirect after saving keeps it); `invalid` (capture) opens
the field's tab. A tab with fields and the builder: `fieldset.page-fields`
legend `page_fields` ("Page details") + `.page-fields-hint` (template name in
`.page-fields-template`, follows `#template-select`), then
`div#page-builder.page-builder` (`.is-empty` ⇒ `.block-empty` box,
`.builder-head`: `#page-builder-title` `page_blocks` + `.builder-count`,
hint, `.builder-add-top`) — fields-only tabs stay plain (`.is-plain`).
Add-block picker: two `.block-add-toggle`s (`.builder-add-top`,
`.builder-add-end`) share `#block-add-menu` of `.block-type-btn` (schema
`icon` from `PageController::blockTypeData()`); `setAddMenu(open, toggle)`
moves it under the used toggle (`.is-top`). Reordering: `.block-handle`
(⠿, SortableJS 1.15.2 `forceFallback`, same vendored build as
`pages/list.twig`), ↑ / ↓ keys on a focused handle, `.block-up` /
`.block-down` (disabled at the ends, `updateBuilder()`); `afterReorder()`
= count, collapse state (`remember`), dirty, `#block-live` announcement
(`block_moved`). The DOM node moves, so ToastUI instances (keyed by
`data-block-id`) survive; `collectBlocks()` reads DOM order. List rows:
`.list-item-handle` (`_fields.twig`, `createListItem()`),
`initListSortables()`, none on `.list-field--shared`. A translation tab with
`structureLocked` has no block handles / ↑ ↓ / × / add (see "Shared block fields").
**Insert block (0.59):** `Station0Markdown.create()` option `insert`
`{label, title, onClick(editor, btn), parent, before}` ⇒ `.md-insert-block`
in the block header before the moved mode switch (no parent ⇒ toolbar item
`s0insert`); edit.twig `insertOpts` (only with `#block-add-menu` +
`#block-tpl-text`), `openInsert()` moves `#block-add-menu` under the
block's `.block-editor` (`.is-insert`, `.block-add-menu-hint`), `splitLine()`
= `.split-line` (z-index over ProseMirror's 20) after / before the
caret's top-level element (Markdown mode: structure lines run to the next
blank line), `insertAt(type)` ⇒ `admin/assets/block-split.js`
`Station0BlockSplit.mark(editor)` (marker `SZEROSPLIT…X` inserted at the
collapsed selection, `getMarkdown()`) + `apply(anchor, type, cut, api)`
(pure `split()`: plain text = the marker's line, `STRUCTURE` lines = the
blank-line block incl. fences / indented continuations, `atStart` ⇒ before;
no empty text at the ends; `text` = split only) ⇒ `.split-notice` with
Undo (15 s). `removeBlock()` closes an insert menu inside the block. Tests:
`tests/js/block-split.test.mjs` via `BlockSplitJsTest`,
`PageBuilderLayoutAppTest`. File-drop zones
ignore non-file drags (`isFileDrag()`). Inline JS stays (Twig
values). Tests: `tests/Admin/AdminLayoutAppTest.php`,
`tests/Admin/PageEditLayoutAppTest.php`, `tests/Admin/PageBuilderLayoutAppTest.php`.

**Collection item form** (`collections/form.twig`): the same grid
(`.edit-page.collection-edit`): head (breadcrumb `backUrl` › collection ›
`#item-heading`, `#save-btn`), main (`#f-title` or computed `#title-field`,
fields grid, `#f-body`), aside (visibility, `#item-address` slug / sort,
delete via `form=` to `#delete-item-form` / `#delete-translation-form`
outside the form), plugin panels in `.edit-panels`.
**Profile:** `ProfileController` — `GET {adminPath}/profile`, `POST
/profile/password` (current password via `UserRepository::verifyPassword()`,
`RateLimiter` key `admin-password:{id}` 5 / 15 min, min length
`Members::MIN_PASSWORD`, 303 `?saved=1`); `profile` is a reserved plugin
name. `POST /profile/appearance` (`theme` = system | dark | light, else
422; 303 `?saved=appearance`) → `Service\UserPrefs` (table
`station0_user_prefs` `user_id` / `key` / `value`, `CREATE IF NOT EXISTS`
on construction; `theme()` / `setTheme()`, System = no row; `forget()` from
`UserRepository::delete()`). Twig `admin_theme()` = `''` | `dark` | `light`
→ `<html data-theme>` in `layout.twig` (sign-in / setup pages have none).
**Dark mode:** dark tokens in `admin.css` twice — `:root[data-theme="dark"]`
and `@media (prefers-color-scheme: dark) { :root:not([data-theme="light"]) }`
— keep them in step; new colours go into both token sets, never as hex in a
rule (plugin templates: tokens, or local vars overridden the same two ways,
see `seo/preview.twig`). ToastUI: `toastui-editor-dark.min.css` + class
`toastui-editor-dark` from `editorDark()` in `pages/edit.twig`.
Sidebar user block = `.sidebar-user-link`. Shared list styles:
`.cell-code`, `.cell-sub`, `td.row-links`, `.filter-pills`, `.user-cell`,
`.badge-lang`. Tests: `tests/Admin/ProfileAppTest.php`.
**Phase 5:** page files card `#page-files` in the edit aside
(`MediaService::filesForPage()` = files of the content dir minus dirs, dot
files, `*.txt`, unknown extensions; `PageController` gets `?MediaService`,
`pageFiles`; rows `pages/_file_row.twig`, `<template id="page-file-row-tpl">`
for uploads via `uploadFile()`). Block icon partial `pages/_block_icon.twig`
(picker + `.block-label-icon` in `_block_item.twig`). Tab script shared:
`_edit_tabs.js.twig` (expects `form`). Collections: `fieldLayout` =
`TemplateBlocks::arrange($schema['tabs'], fields, true, false)` (static,
also behind `layout()`; `body: true` = `blocks: true`), fields partial
`collections/_fields.twig` (`subset`), meta card `#item-fields-meta`.
`.form-grid` = 12-col grid for plugin settings / task params; list
sub-field `.field.w-*` = flex share (JS `widthClass()`). Tests:
`tests/Admin/EditorExtrasAppTest.php`.
**Clean paste (0.22):** reference `docs/editor-paste.md`.
`admin/assets/paste.js` (`Station0Paste.editor(ed, root, opts)` in
`initTextEditor()`, `.textarea()` on the collection `#f-body`; `opts` =
adminPath, csrf, `upload` {url, fields} | null when unsaved, i18n
`paste_*`, `mediaBase`) takes a paste with `text/html` (not plain text, not
ToastUI's own `data-pm-slice` copy into a full-format WYSIWYG, not a lone copied
image file; `takeOver()`) in the capture phase: `data:` / `blob:` images → existing upload endpoint
(`pasted-image.<ext>`, bare filename), then `POST {adminPath}/paste`
(`PasteController`, JSON `{markdown, html, remoteImages, droppedImages}`,
4 MB cap, stores nothing) → `Support\PasteMarkdown::convert()`
(`Dom\HTMLDocument`; normalize: comments / DROP / hidden out, Word
`mso-list` paragraphs → nested lists, styled spans → strong / em / s /
code, Docs `font-weight:normal` `<b>` unwrapped, monospace `white-space:
pre` blocks → pre, runs merged; render: escaped text, line-start escapes,
GFM tables, one-column tables flattened, links without Google redirect /
`utm_*`, images `http(s)` kept (counted), `data:` / `file:` … dropped
(counted), lone nbsp kept). Markdown mode / textarea: inserted at the
caret, blocks padded with blank lines (`separated()`); WYSIWYG: `html`
(site CommonMark) dispatched as a paste of its own with `data-pm-slice="0 0
[]"`: `pasteEvent()` = a plain `Event('paste')` with its own `clipboardData`
object — never `new ClipboardEvent(…, {clipboardData})`, Firefox hands it on
empty. `arrived()` compares the ProseMirror document: not taken ⇒ plain text
(`paste_plain`), else `paste_nothing`; `insert()` returns what was lost. Notice `.paste-notice` after the editor, action buttons
`.paste-notice-actions` (`actionsFor()`; the notice then stays).
**Own pictures (0.63):** `markCopies()` puts `application/x-station0-owner` =
`location.origin + mediaBase` on every copy / cut (editors, `#f-body`; none
while unsaved). `isOwn(ref, from, opts)` = mark equals the target's own ∧ a bare
name (or a file directly in that folder). `ownImages()`: own ones stay when
`showsImages()` (full, `tools` with `image`), also with `images: false`; a bare
name from elsewhere ⇒ `addressOf()` (same site, target takes images) or out
(`skipped` / `dropped`). WYSIWYG → full-format WYSIWYG = the slice re-dispatched
(`{slice}`); else through the server with `owned` tokens (`S0PIC…E` text, put
back by `putBack()`: the server never sees the reference); marked Markdown
source = `sourceText()` / `replacePictures()` (skips code, escapes). Server
unchanged. Tests: `tests/js/browser/paste-pictures.html` via
`PastePicturesBrowserTest` (two runs: requests collected, answered by the app).
Scripted paste events prove nothing about Firefox: `PasteKeysFirefoxTest` =
real key presses in headless Firefox (trait `HeadlessFirefox`: Marionette over a
socket, own clipboard checked, `FIREFOX_BIN`, skipped without one) on
`tests/js/browser/paste-keys.html`; `PasteRefusedBrowserTest` = an emptied
event and a refusing editor, in Chrome.
Dragging a picture: `TODO/admin-drag-pictures.md`.
**Remote image import (0.45):** "Import N images" (`remoteUrls()` of the
pasted Markdown; `opts.import` = Twig `app.pasteImport` =
`Bootstrap::pasteImport()` = config `admin.pasteImport` ≠ false, needs
`upload`, not with `images: false`) → `POST {adminPath}/paste/import`
(`PasteController::import()`: `urls[]` ≤ `MAX_IMPORT` 30, `pagePath` |
`collectionName` + `itemSlug`, `field` ⇒ `UploadRules` rule, kind image;
canPage / canCollection; off ⇒ 404) → `Service\RemoteImageFetcher`
(container factory `fn (int $max)`, tests set `paste.fetcher` via
`\DI\value()`; ctor `$resolve` / `$transport` closures: http(s) only,
no userinfo, all A + AAAA public (`isPublic()`: NO_PRIV | NO_RES |
GLOBAL_RANGE, multicast, v4-mapped / NAT64 / 6to4 judged by the v4),
curl `CURLOPT_RESOLVE` pin, manual redirects ≤ `MAX_REDIRECTS` 3 each
rechecked, `TIMEOUT` 10, no proxy, body cut at `$maxBytes`, finfo sniff
jpeg / png / gif / webp / svg (`SvgSanitizer`), name = URL basename with
an image ext else `pasted-image`) → temp file → Slim `UploadedFile` →
`MediaService::storeForPage()` / `storeForCollection()`; answer
`{images: [{url, filename, src, thumb} | {url, error}]}`; JS
`replaceUrls()` + `setMarkdown()` (ToastUI both modes, textarea).
**Paste as blocks (0.45):** block `schema.yaml` `paste: images` | `{images,
src, alt, caption}` → `Support\PasteTarget::of()` (short = first list
with an image item field, else first image field; alt / caption by name,
text / textarea) → `blockTypeData()` entry `paste` →
`editorData()` `pasteTargets` (palette order, non-text types; [] without
`text` in the palette or with `structureLocked`) → edit.twig `const
pasteTargets`, `pasteSplit` (`split` opt of text blocks only).
`PasteMarkdown::convert($html, true)` / `segments()`: `{kind: text,
markdown}` | `{kind: images, items: [{src, alt, caption}]}` — image-only
paragraphs (hard breaks allowed) and figures (`figure()` marks the first
block `FIG<caption>FIG`, caption blocks `CAP`, `plain()` strips them),
consecutive runs merged, rules trimmed per text run. `PasteController`
`segments=1` (with `images=0`: text runs restricted, image runs kept).
JS: restricted + split ⇒ `data:` / `blob:` become `s0-pending:N`
(uploaded only on split); "Split into blocks" only when the text block
was empty before the paste; `storeSegmentImages()` (pending upload,
remote import with `field` `block.<type>[.<list>].<src>`, else URL kept)
→ `admin/assets/paste-blocks.js` `Station0PasteBlocks.apply(anchor,
segments, target, api)` (`plan()`: list target = one block per run, else
one per image; first text run reuses the anchor, others `addBlock()`,
placed at the anchor; api from edit.twig). Tests:
`tests/Support/PasteMarkdownTest.php` (fixtures
`tests/Support/fixtures/paste/`, segments), `PasteTargetTest`,
`tests/Service/RemoteImageFetcherTest.php`, `tests/Admin/PasteAppTest.php`
(pasteTargets, import), `tests/js/paste.test.mjs` (also paste-blocks.js)
via `tests/Admin/PasteJsTest.php`.

## Common gotchas

- Content edited outside the app is seen on the next request in the default
  `index.check: mtime`; with `version` it needs `console cache:clear` (or
  `index:rebuild`). Code that writes content files directly (not through
  the repositories) must bump the index the same way.
- `writable/` lives in the **skeleton project root**, not in `vendor/` (uploads are page-local). Paths come from `$projectRoot` in `site/config.php`.
- `bin/console` is exposed via `composer bin` — users run `php vendor/bin/console`.
- CSRF token: pass `csrf.nameKey / csrf.valueKey / csrf.name / csrf.value` from controllers to templates.
- Non-live pages (draft / scheduled / expired / archived / under a hidden parent) are 404/410 on the public site, previewable by signed-in editors, always visible in admin.
- Block types are defined in the skeleton's `site/templates/blocks/`, not in the library.
- The setup route (`/admin/setup`) self-disables once any user exists.
- **Edit conflicts:** page and collection-item edit forms post `base_version`
  (`ContentVersion::of()` of the file the save writes — the translation file
  on a `?lang=` tab, so a default-text change never blocks a translation).
  `update` compares before validation: mismatch ⇒ 409, form re-rendered with
  the editor's input, the opened version kept, `conflict` notice with a
  `force_overwrite` submit button and `reloadUrl`. 422 re-renders keep the
  posted version too. No `base_version` posted ⇒ no check (scripts, old
  forms, the tree / item-list delete buttons). 0.44.1: the edit forms'
  delete forms (`#delete-page-form`, `#delete-item-form`,
  `#delete-translation-form`) post `base_version` too ⇒ mismatch = 303 to
  the edit form `?conflict=delete` (`deleteConflict` notice), nothing
  deleted. Reorder: tree rows / custom records rows carry `data-version`
  (`treeNode()` / `withRecords()` `version`), the JS posts
  `versions[<slug>]`; the moved page and every page whose `Sort:` would be
  written are checked before anything changes ⇒ 409 JSON `conflict`,
  `pages` (also a moved source that is gone); the list reloads and shows
  `#reorder-conflict` (sessionStorage `s0_reorderConflict`); a success
  returns the written pages' new `versions`. Moved pages:
  `Service\PageMoves` (`writable/page-moves.json`, `KEEP` 200, `MAX_AGE`
  30 d, recorded by `update()` renames and `reorder()` moves; `resolve()`
  = newest move of the path or an ancestor, followed through later moves)
  ⇒ `update()` / `updateTranslation()` of a missing path re-render the
  form at the new address (`movedForm()`, 409, `movedFrom` / `movedUrl`,
  `.edit-moved`, + `conflict` when the file changed). Renamed items the same
  (`CollectionController::movedItem()` / `movedForm()`). Taken slug
  (`slugAvailable()` of both repositories) ⇒ 422 `slug_taken` /
  `slug_taken_item` before anything is written; new entries get `-2`, `-3`. The notice
  shows a field-by-field diff (0.61, see "Content history"). Tests:
  `tests/Admin/EditConflictAppTest.php`, `tests/Admin/ContentEditingAppTest.php`,
  `tests/Service/PageMovesTest.php`.
- **Unsaved text:** `admin/assets/unsaved.js` (`Station0Unsaved`, included by
  `@admin/_unsaved.twig`, form attributes `_unsaved_attrs.twig`) = the one
  answer for `#save-btn` and `beforeunload` in both edit forms. Unsaved =
  `state()` (FormData + the form's own state fn) ≠ the state at `start()`
  (called last), or `data-unsaved="1"` (Twig `rerendered`: 422, 409,
  template switch, moved). `offered` = Save on without a change (missing
  translation, a loaded version, …), no warning. No dirty flags: code that
  changes the form without an event calls `touch()`, one that calls
  `form.submit()` calls `leave(form)` first. `data-unsaved-discard` (form /
  button / link) = the text goes on purpose; `data-unsaved-note` = another form with
  a note field. Every guarded submit is held, `GET {adminPath}/login/status`
  (`AuthMiddleware::STATUS_PATH`, `AuthController::status()`; refused ⇒ 200
  `{"signedIn":false}`) asked, then `requestSubmit()` again ⇒ other submit
  listeners run once, with the current token (`useToken()`; pass own csrf
  objects in `start({csrf: […]})`). `#session-dialog` states signedout |
  other | failed | ok; closed ⇒ event `s0:submit-cancelled` on the form.
  Buttons act through `shut()`, never through the dialog's `close` event (it comes
  with a frame, maybe after the next `showModal()`; only Esc uses it, `asking`);
  a `look()` during a running check is repeated after it (`next`).
  Posted `form_user` ≠ signed-in id ⇒ 409 `@admin/other-account.twig`
  (AuthMiddleware). Tests: `tests/Admin/UnsavedAppTest.php`,
  `UnsavedBrowserTest.php` (`HeadlessChrome::signedInStub()` for other
  browser tests that submit a form).
- For local dev with symlinked library: always start the server from the skeleton dir — `findProjectRoot()` relies on `getcwd()`.
