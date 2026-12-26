# Redirects

The redirect manager is a plugin bundled with station0 ≥ 0.10.1. It is off
by default. It does four things:

- It adds a redirect when an editor renames a page's slug, or moves it in
  the Structure tree and confirms the question it asks then. The rule covers
  the page's whole subtree, so old links and search results keep working.
- When an editor deletes a live page it asks what the page's address should
  do: redirect to the parent page, answer `410 Gone` or stay a plain 404
  (≥ 0.53).
- It answers redirect rules you write: exact paths, patterns, regexes and
  `410 Gone`.
- It keeps a log of the URLs visitors asked for that don't exist (404s).

```php
// site/config.php
'plugins' => [
    'redirects' => [
        'auto'      => true,     // add a rule when a page's URL changes
        'askOnMove' => true,     // a drag & drop move asks first (false: always add the rule)
        'askOnDelete' => true,   // deleting a live page asks what its address does (≥ 0.53)
        'onDelete'  => 'parent', // parent | gone | keep: offered first; applied when not asking
        'log404'    => true,     // record misses for the admin 404 log
        'ignore404' => ['/wp-*', '*.php', '/.well-known/*', '/favicon.ico', '/apple-touch-icon*',
            '/.env*', '/.git*', '/.aws*', '/.ds_store', '/cgi-bin/*', '/phpmyadmin*', '/xmlrpc*',
            '*.asp', '*.aspx', '*.jsp', '*.cgi', '*.sql', '*.bak', '*.old', '*.swp'],
        'maxAge'    => 3600,     // Cache-Control max-age of 301 / 308 responses
        'logLimit'  => 5000,     // rows kept in the 404 log
        'logDays'   => 90,       // days of daily counts (trend chart, sparklines), 7–730
        'countAll'  => true,     // count hits of rules without their own `count` (false: only `count: true` rules)
    ],
],
```

All options are optional; the values above are the defaults. `'redirects'
=> []` turns the plugin on with them. An admin can switch `countAll`, `askOnMove`,
`askOnDelete` and `onDelete` at
**Settings → Plugins → redirects** (`/admin/redirects/settings`) unless
`site/config.php` sets it.

## Cost

A request for a page that exists does not pay for the plugin. It reads no
rules file, runs no regex and opens no database. The rules are consulted
only when a request is already going to be a 404 or 410.

- `site/content/_redirects.yaml` is compiled to `writable/cache/redirects.php`,
  a plain PHP array that opcache serves.
- An exact rule is one hash lookup.
- All pattern and regex rules are combined into one regex with `(*MARK)`
  alternatives, so a missing path costs at most one `preg_match`. With
  10 000 exact rules and 500 patterns, a lookup for a path that matches
  nothing takes a few microseconds (`vendor/bin/phpunit --group bench`).
- `force` rules (below) are the exception. Their middleware is added only
  while at least one force rule exists. It reads a small separate file,
  `redirects.force.php`, and costs one hash lookup per request, plus one
  `preg_match` if there are force patterns.

The compiled file is rebuilt after every change in the admin or console.
When you edit the YAML by hand, it is rebuilt on the next 404, because the
YAML is then newer than the compiled file, or when you run
`console redirects:compile`.

## Rules file — `site/content/_redirects.yaml`

The rules file is content, not config. It sits beside `_groups.yaml`, goes
into backups and git with the content, and editors change it through the
admin.

```yaml
- from: /old-page                    # exact
  to: /new-page                      # status defaults to 301
- from: /blog/{year}/{slug}          # pattern: {name} = one segment
  to: /articles/{slug}
- from: /docs/{path*}                # {name*} = zero or more segments
  to: https://docs.example.com/{path}
- from: '^/p/(\d+)$'                 # regex (explicit type), captures as $1…
  type: regex
  to: /products/$1
  status: 302
- from: /discontinued                # 410 Gone, no target
  status: 410
- from: /about-us
  to: /about
  force: true                        # applies even when /about-us exists as a page
- from: /team/{path*}                # written automatically on a slug change
  to: /about/team/{path}
  auto: '2026-10-26'
  note: Renamed in admin by lexa@example.com
```

| Key | Meaning |
|---|---|
| `from` | Source path. A `{…}` in it makes it a pattern; otherwise the rule is exact. |
| `type` | Only `regex` needs to be written. A regex must be anchored (`^…$`) and can't use named groups. |
| `to` | A local path (`/…`) or an `http(s)://` URL. `{name}` and `$1` take values from the source. |
| `status` | `301` (default), `302`, `307`, `308`, or `410` (no `to`). |
| `force` | `true`: redirect even when a live page exists at `from`. |
| `caseless` | `true`: match regardless of letter case. Matching is case-sensitive by default. |
| `query` | `drop`: don't append the request's query string to the target. By default it is appended. |
| `count` | `false`: don't count this rule's hits; `true`: count them even with `countAll: false`. Absent = follow `countAll` (default: counted). |
| `lang` | Multilingual sites: the rule applies only to requests in this language. `from` and `to` are then public paths in that language (translated slugs, no prefix). Can't be combined with `force`. See `docs/multilingual.md`. |
| `auto`, `note` | Information only. `auto` is the date of an automatic rule. |

**Matching.** The query string is ignored when matching, so `/index.php?id=12`
and `/index.php?id=13` are the same source. A trailing slash is ignored too.
Exact rules are checked before patterns and regexes. Within each group, the
first rule in the file wins.

**Fallback.** A rule applies only where no live page answers. Draft, in
review (`pending`), scheduled, expired and archived pages count as missing. A live page at `from`
**shadows** the rule, and the admin list marks such rules. Use `force` to
redirect away from an existing page.

**Writes.** The admin and console rewrite the file, so comments in it are
lost. Rules they can't parse are kept as written, moved to the end of the
file, and listed in the admin. If the file is not valid YAML, no rules
apply and nothing writes to it until you fix it. The error is in
`writable/logs/app.log`.

### Safety checks

Every rule is validated when it is saved.

- **Sources.** `from` must be a local path. It can't be under the admin
  path, `/thumb`, the member sign-in path or a site action's path. A pattern
  or regex that starts at the root (`/{path*}`, `/{slug}`, `^/(.*)$`) is
  allowed, but **never applies to those paths**: the admin, `/thumb`, the
  sign-in, action and plugin paths are not redirected by any rule, `force`
  included, so a rule cannot lock you out of the admin (0.60.4).
- **Regexes.** A regex must be anchored, must compile, and must compile
  next to the other rules too (all patterns and regexes are matched by one
  combined regex, each in its own group): `\Q` without `\E`, `(?x)` with a
  `#` comment and control verbs `(*…)` are refused. Matching runs with a
  lowered `pcre.backtrack_limit`, so a pathological pattern can't hang a
  request; when it runs out, the rules are tried one by one (and a warning
  logged), so only the pathological rule misses.
- **Characters.** `from` and `to` may not contain control characters (tab,
  line break): a browser drops them, so `/\t/evil.com` would lead off-site.
- **Targets.** Captured values are URL-encoded and only go into the path or
  query of a target, never into its scheme or host. That means
  `to: https://{host}/` and `to: //{x}` are rejected, and a local target is
  normalized so `//evil.com` can't appear in it.
- **Loops.** A rule whose target leads back to its source within 10 hops is
  rejected.

### Responses

- **301 and 308** send `Location` and `Cache-Control: public, max-age={maxAge}`.
  Browsers otherwise cache permanent redirects forever.
- **302 and 307** send `Location` and `Cache-Control: no-store`.
- **410** renders the site's `410.twig` (or `404.twig`) with status 410.

## Automatic rules

The plugin listens to the admin's `page.saved` event when it carries
`previous_path` (a slug change) and to `page.moved` (drag and drop).

- **One rule per change covers the subtree.** `/old/{path*}` → `/new/{path}`
  redirects the old page URL and every URL below it.
- **Chains are flattened.** Rules whose target pointed into the old location
  are rewritten to the new one. A→B followed by B→C leaves A→C and B→C, not a
  chain.
- **Renaming back** (B→A) removes the rules from A, because a live page
  answers there again. It adds B→A.
- **Media follow their page.** `/media/old/photo.jpg` redirects to
  `/media/new/photo.jpg`, because assets move with the page folder.
  Thumbnails are not redirected: their signature covers the path, and the
  page renders new thumbnail URLs anyway.
- **Not covered: changes made outside the admin.** Renames done by site
  tasks through the repositories fire no events, so they add no rule, the
  same as for task hooks. A task can add the rule itself:

  ```php
  \Station0\Plugin\Redirects\Store::forConfig($task->config())
      ->recordMove('/old-path', '/new-path', 'Renamed by the import task');
  ```

  Rules a task adds with `save()` or `import()` are checked like in the
  admin: not from the admin, `/thumb`, the sign-in, a site action or a file
  a plugin serves (`/robots.txt`, `/sitemap.xml`). Rules already stored are
  kept as they are.
- **Translated slugs** (multilingual sites): changing a page's slug on a
  translation tab adds the same kind of subtree rule with `lang`, between the
  old and new public paths in that language.
- **A move asks first** (`askOnMove`, default on): when an editor drops a
  page under another parent in the Structure tree, a dialog shows the old
  and the new address and offers *Move and redirect* (the subtree rule
  above), *Move without redirect* (e.g. a page that was never public, or an
  old address that should end in 404) and *Cancel the move* (also Esc —
  nothing changes). The tree posts `redirect=1|0` with the move; the
  `page.moved` event carries it as `redirect` (bool), and the plugin skips
  the rule for `false`. A move posted without `redirect` (scripts, older
  admin pages) adds the rule. With `askOnMove: false` every move adds it
  without asking. A slug change in the page form always adds it.
- `'auto' => false` turns this off (no question, no rule).

## Deleted pages

*(≥ 0.53)* Deleting a page used to leave its URL — and every rule that led
to it — as a plain 404. With the plugin on, deleting a **live** page asks
first (`askOnDelete`, default on). The dialog replaces the usual confirm in
the Structure tree's row menu, the stream records and the edit form, says
how many rules lead into the page, and offers:

- **Redirect to the parent** — one rule `/page/{path*}` → `/parent` (301,
  marked `auto`, note *Deleted in admin by …*): the page's address and
  every address below it (the sub-pages are deleted with the page, ≥ 0.56;
  before, they stayed on disk unreachable — `console pages:orphans`) go to
  the parent page; the homepage for a top-level page. Rules whose local
  target was the page or anything under it now point to the parent too, so
  there is no chain (an alias `/old` → `/page` becomes `/old` → `/parent`).
- **Answer 410 Gone** — the same `/page/{path*}` rule with `status: 410`,
  and those rules become 410 as well (`410.twig` if the site has one).
  Search engines drop a 410 sooner than a 404.
- **Keep as 404** — nothing changes; the rules leading there stay (the rule
  list marks them "target is not a live page").
- *Cancel* (also Esc) deletes nothing.

The button for `onDelete` (default `parent`) is the highlighted one. With
`askOnDelete: false` nobody is asked and `onDelete` applies to every delete
of a live page. A delete posted without an answer while asking is on
(scripts, a browser without JavaScript) changes no rule.

- **Live pages only.** A draft, a page in review, a scheduled, expired or
  archived page never had a public URL: deleting it asks nothing and adds
  no rule, whatever is posted. "Live" means live in at least one language.
- **Rules from the address win.** A rule you already had *from* the page's
  address (an exact rule shadowed while the page was live) is kept and,
  being exact, answers before the new subtree rule.
- **Translated slugs** (multilingual sites): the neutral rule matches folder
  paths, so in a language where the page's public path differs (its own
  `Slug:` or an ancestor's) the plugin adds the same rule with `lang`, from
  that public path to the parent's public path there (the nearest ancestor
  that exists in the language, else the homepage). That language's `lang`
  rules pointing into the page are retargeted / made 410 the same way.
- **Deleting a translation** (the *Delete translation* button) asks nothing:
  the page stays, and in `languageFallback: content` mode its address keeps
  answering with the default text. In `404` mode that language's URL ends
  in 404 — add a rule by hand if it had links.
- **Who.** Only editors and above delete live pages (a contributor deletes
  only own unpublished ones, which are never asked about).

How it works, for plugin authors: the delete form posts `on_delete`
(`parent` | `gone` | `keep`; any short `[a-z0-9-]` word); core passes it
on in the `page.deleted` event together with `live` (bool) and
`public_paths` (language code ⇒ the page's public path in every other
language, read before the files went). The dialog gets the numbers from
`GET {adminPath}/redirects/delete-info?path=/page` (JSON `ask`, `live`,
`incoming`, `parent`). A task can do the same:

```php
\Station0\Plugin\Redirects\Store::forConfig($task->config())
    ->recordDelete('/shop/chair', '/shop', 'gone', 'Removed by the import task');
```

## Admin

The admin has a **Redirects** menu tab (`{adminPath}/redirects`) for admins,
chief editors and editors (not contributors).

- **Rules.** The tab lists the rules with their type, status and flags, 50
  per page in file order. It warns when a rule is shadowed or its target is
  not a live page. **Search** looks in source, target, note, language and
  status; the **kind** filter shows rules added by hand, automatic rules,
  patterns and regexes, force rules or 410s. Click **From**, **Hits** or
  **Last hit** to sort by it (again: back to file order). **+ Add a rule**
  above the list opens the form at the top; editing opens it there too.
  After a save the list opens on the page that shows the rule, highlighted
  (without the filter when the filter would hide it).
- **Hit counts.** Each redirect adds one to its rule's counter
  (`station0_redirect_hits`: hits, last hit) — one SQLite write per
  redirect, after the response is sent (0.60.19). The list shows hits and the date of the last hit. "Count
  hits" in the rule form starts checked (the `countAll` default); untick it
  to stop counting one rule (`count: false`), the list then says "not
  counted". With `countAll: false` the box starts unchecked and only rules
  with `count: true` are counted. Only a choice that differs from
  `countAll` is stored. Counters are keyed by
  the rule's id (type, language, source): changing a rule's source starts
  a new counter.
- **Test a URL.** Shows which rule answers a URL and where it leads,
  including the query string.
- **404 log** (`/redirects/404`). Misses with hits, first and last time
  seen and the referrer, 100 per page. Sorted by hits by default; click a
  column header (path, hits, first / last seen) to sort by it. Filter by
  path, by referrer (`-` = no referrer), by minimum hits and by how recently
  the path was seen. Each path gets a **suggested target** when one is
  likely (see below). **Redirect** adds a 301 to the suggestion right away;
  **Create redirect** opens the form with the path and the suggestion filled
  in. Either way you come back to the log with your filters kept. **Ignore**
  hides a path; tick several rows to ignore them at once (or, in the ignored
  view, to show them again). The **Ignored paths** view starts with the
  `ignore404` patterns in force (never logged, see below), then the paths
  ignored by hand. **Clear** (admins and chief editors) empties the log.
- **Roles.** Editors can add, edit and delete exact rules. Patterns, regexes
  and force rules redirect broadly or hide pages, so only admins and chief
  editors can manage them.

### On the page itself

The page edit form gets a **Redirects** panel. It shows:

- the old URLs that lead to the page: exact rules, rules with this page as a
  static target, and the automatic subtree rules that cover it (shown as
  "/old-section/… via /old-section/{path*}")
- a warning when a force rule makes the page unreachable
- the fallback rules the page shadows
- **Add old URL**, which creates an exact 301 from a typed path to this page

The panel saves through the plugin's own admin routes, not through the page
form. A new page shows "Available after the first save".

In the Structure tree, a badge shows how many redirects lead to each page
(`↪ 2`). It turns red (`↪ ✕`) when a force rule blocks the page.

On a multilingual site both also count the `lang:` rules leading to the
page's public path in each language it is translated into
(`/en/company` → `/about-us/team`, shown with the prefix and a language tag).

Rules with captured targets (`/articles/{slug}`, `$1`) can't be attributed to
a single page. They appear only in the Redirects tab.

## 404 log

Misses are stored in SQLite, in the `station0_404` table. This happens only
for GET/HEAD requests that end in a 404 and that no rule answered.

*(0.60.19)* The log and the hit counters have a file of their own,
`writable/redirects.sqlite`; before, they were in the main database with the
accounts, where a burst of bots could hold up sign-ins. A miss or a hit is
written after the response, in one transaction, and waits at most 250 ms
(`sqlite.busyMs` when set) for the file: when it is busy or not writable, that
one count is dropped with a warning in `app.log` and the visitor gets the same
answer. A damaged file is repaired *(≥ 0.64)*: damaged indexes are rebuilt
with every row kept (in a new file when that does not work in place); after worse damage the readable rows, *Ignore* marks and
counts included, move to a new file and the damaged one stays as
`redirects.sqlite.damaged-<date>` (README → "Shared hosting / network
storage"). The file holds statistics
only — deleting it loses the log, the *Ignore* marks and the counts, never a
rule. The first use after the update moves the rows over from the main
database and then drops the old tables there; when that database is busy, the
next miss or hit tries again.

- The path is stored without its query string and cut to 512 characters.
  A referrer from your own site is stored without its query string; one
  from another site as its origin only (`https://example.com/`), since its
  path may name a person or carry a token (0.60.4; older rows age out).
- `ignore404` globs are never logged — not even as ignored rows; the visitor
  still gets the normal 404. The defaults cover scanners probing for other
  software and leaked files:

  | Pattern | Skips |
  |---|---|
  | `/wp-*` | WordPress probes: `/wp-admin`, `/wp-login.php`, `/wp-content/…` |
  | `*.php`, `*.asp`, `*.aspx`, `*.jsp`, `*.cgi`, `/cgi-bin/*` | other server software |
  | `/phpmyadmin*`, `/xmlrpc*` | admin tools, XML-RPC |
  | `/.env*`, `/.git*`, `/.aws*`, `/.ds_store` | leaked config and repository files |
  | `*.sql`, `*.bak`, `*.old`, `*.swp` | dumps and backup copies |
  | `/.well-known/*`, `/favicon.ico`, `/apple-touch-icon*` | browser and client lookups |

  Matching is `fnmatch()` without path semantics: `*` also matches `/`, so
  `/wp-*` covers `/wp-content/uploads/x.jpg` too, and letter case is ignored
  (`/WP-Admin`). A pattern is anchored at both ends: `/wp-*` does not match
  `/blog/wp-x`, `*.php` matches any path ending in `.php`. Hyphens and other
  characters in a path have no special meaning. Mind your own URLs under a
  default pattern: with a section at `/wp-tips`, broken links into it are
  not logged.
- Setting `ignore404` **replaces the whole list**. To log WordPress probes
  but keep the rest, copy the defaults without `/wp-*`; `'ignore404' => []`
  logs every miss. The list in force is shown in the admin's **Ignored
  paths** view (`Plugin::IGNORE404` = the defaults).
- No IP addresses or user agents are stored.
- On a multilingual site the path keeps its language prefix (`/en/x`).
- Opening the log drops the paths that something now answers: a rule
  (from the admin, the YAML file, the console or an automatic one) or a
  live page created at that path. Ignored paths are dropped too.
- **Suggested target**, in this order: a live page whose last segment is
  the same (case-insensitive, a legacy `.html` / `.php` / `.aspx` extension
  stripped), the closest one if there are several; else a live page whose
  path is a few typos away (edit distance up to about a fifth of the path);
  else the nearest live ancestor. The homepage is never suggested, since
  sending misses there is a soft 404.
- The table keeps `logLimit` paths. When it is full, paths only bots asked for
  go first, then the ones not seen for longest.

### People, search engines and bots

*(≥ 0.65)* Most misses on a public site come from scanners guessing addresses.
Every miss is counted as one of three kinds, and the log opens on **People**:

| Kind | Which requests |
|---|---|
| **People** | everything else: a browser that says which language it wants |
| **Search engines** | Googlebot, Bing, Seznam, DuckDuckGo, Yandex, Apple, Baidu, Qwant and the search crawlers of AI assistants, by their user agent. They try old addresses other sites still link to, so a rule often pays off |
| **Bots** | other bots and tools by their user agent, requests without `Accept-Language`, prefetches (the rule analytics and the search log use), and requests naming the missing address as their own referrer |

- Nothing is deleted or ignored for you: bots' misses are in the log under
  **Bots** and **All**. Above the list, *Not shown: n paths … Show all* says how
  many paths no person asked for.
- A path all three asked for is listed under each of them, with the hits of that
  kind. Hits, sparkline, tags, sorting, *Min. hits*, folders and *Linked from your site* follow
  the filter; **All** shows the split under the total. Last / first seen, the
  "seen in" filter and the referrers of a path are those of any kind.
- The filter is part of the URL (`?kind=engines|bots|all`), of the CSV export
  and of the way back from the rule form. *Ignored paths* shows every kind.
- The daily chart always shows all three. The dashboard widget counts people;
  bots and search engines are one line below.
- A day keeps at most `logLimit` / 2 paths first asked for by bots, so a scan
  can't push people's misses out of the daily history.

What it can't tell: a bot that sends a browser's headers counts as a person,
and a bot may call itself Googlebot (the address is not verified). Only the kind
is stored, never the user agent or the IP address, so most of what was recorded
before the update can't be sorted afterwards and counts as people.

One sort of old miss can: a stored referrer that is the missing address itself.
Its hits move from people to bots, once; a path real visitors asked for too
keeps their hits under **People**. The daily counts don't know the referrer:
a path's days become bots' only when all its misses were of this sort, otherwise
they stay as they are. Such a referrer known only as the path's last one (its
own count was not kept) is removed, and the hits stay with people.

The columns are added to `writable/redirects.sqlite` in one short transaction,
with the first miss, hit or log view after the update; when the file is busy, the next one
tries again.

### History, referrers and tools

- **Daily counts** (`station0_404_daily`, day + path + hits, split by kind) are kept for
  `logDays` days. They stay when a path leaves the log, so the trend
  still shows misses you have fixed. A day keeps at most `logLimit` paths;
  further misses that day are counted in one row `*` (shown as still open),
  so a scanner cannot grow the database without bound.
- **Referrers** (`station0_404_refs`): up to 10 per path, the first ones
  seen, each with its own hit count. A referrer from the request's own host
  (`www.` ignored) is flagged **internal**: a broken link on your site.
  The missing address itself as referrer is not one: scanners send it, no
  page links there. It is not stored *(≥ 0.65)*; older ones are removed when
  the dashboard, the log or `redirects:404` shows the log's numbers, and their
  misses count as bots (see above).
- The admin log shows:
  - **Misses per day** for 7 / 30 / 90 / 365 days (capped at `logDays`).
    Each bar splits into people's misses *still open* (in the log, not
    ignored) and *answered or ignored since*, search engines and bots. Hover
    a bar for that day's counts, including new paths.
  - **Linked from your site: n** opens the filter `ref=@site`. In the
    referrer column an internal referrer links to the edit form of the
    page it came from, so you can fix the link there.
  - **Last 30 days** column: a sparkline and the hits of the last 7 days
    (sortable). Tags: *new* (first seen within 7 days), *rising* (at least
    3 hits in the last 7 days and twice the 7 days before).
  - **Misses that share a folder**: folders holding at least 3 logged
    paths, narrowest first when a subfolder covers the same paths. Admins
    and chief editors get a link to the rule form prefilled with `/folder/{path*}` and a
    suggested target. Editors only see the list, because pattern rules
    need one of them.
  - **Redirect selected**: one exact 301 rule per checked path, all to the
    typed target. Editors may use it. Paths that can't become an exact
    rule are skipped and counted.
  - **Export CSV** of the filtered log: path, hits, hits in the last 7 days,
    first / last seen, linked from the site, referrers, and the total by
    people, search engines and bots. Cells that start
    like a spreadsheet formula get a leading `'`.

## Console

```bash
php vendor/bin/console redirects:list
php vendor/bin/console redirects:test '/old/url?x=1'
php vendor/bin/console redirects:add /old /new [--status=302] [--force] [--regex]
php vendor/bin/console redirects:import rules.csv     # from,to,status per line (header optional)
php vendor/bin/console redirects:compile
php vendor/bin/console redirects:404 [--kind=people|engines|bots|all] [--limit=50] [--clear]
```

`redirects:import` is meant for migrating an existing site. Rows whose source
already has a rule, invalid rows and rows that would close a redirect loop
(with each other or with an existing rule) are reported and skipped.

## Files

| Path | What |
|---|---|
| `site/content/_redirects.yaml` | the rules |
| `writable/cache/redirects.php`, `redirects.force.php` | compiled rules (generated) |
| `writable/redirects.sqlite` (up to 0.60.18 the main database, `paths.db`) → `station0_404`, `station0_404_daily`, `station0_404_refs`, `station0_redirect_hits` | 404 log, daily counts, referrers, hit counters |
