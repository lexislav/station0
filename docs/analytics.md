# Analytics (bundled plugin `analytics`)

Visitor statistics without cookies and without a consent banner: counted on
the server from the request the browser sends anyway, kept in a database of
their own, shown in the admin under **Tools → Traffic** and on the
dashboard. Code: `src/Plugin/Analytics/`.

```php
// site/config.php
'plugins' => [
    'analytics' => [],                       // server-side counting (recommended)
    // 'analytics' => ['collect' => 'both'], // + a small script for time on page
],
```

Off unless listed, like every plugin. Most options can also be changed in
the admin (**Site Settings → Plugins → analytics**, admins only); a key set
in `site/config.php` wins there and shows read-only.

### Setup: a site behind a proxy

Visitors are told apart by their address (truncated) and browser. When the
host puts a proxy in front of PHP — common on shared hosting (Forpsi,
Wedos) and behind Cloudflare — PHP sees one address for everyone, and all
visitors with the same browser become one "visitor" with hundreds of page
views. Tell Station0 which proxy to trust (core setting, also used by rate
limits; full reference in `docs/routing.md`, "Behind a proxy"):

```php
// site/config.php — a proxy on the host's private network (Forpsi, Wedos …)
'proxy' => ['trusted' => 'auto'],

// Cloudflare: its ranges (https://www.cloudflare.com/ips/), the address it sends
'proxy' => ['trusted' => ['173.245.48.0/20', '103.21.244.0/22', /* … */], 'ipHeader' => 'CF-Connecting-IP'],
```

You don't need to know in advance: when, over the last 7 days, most
counted views came with `X-Forwarded-For` (or `X-Real-IP`, `Forwarded`,
`CF-Connecting-IP`, `True-Client-IP`) from an address nobody said to trust
— a private one, or nearly every view — **Tools → Traffic** shows a notice
with the exact line to add, and the dashboard widget links to it. Numbers
counted before the fix stay merged.

A header whose (nearest) address is the connecting address itself is not
a sign of a proxy *(0.38.1)*: the host has already put the visitor in
`REMOTE_ADDR` and passes the header on (Forpsi's `X-Real-IP`,
`mod_remoteip`). No notice then, and leave `proxy` unset — see
`docs/routing.md`. Updating to 0.38.1 empties the 7-day check, so a
notice shown before goes away and is shown again only if it still
applies.

## Options

| Option | Default | |
|---|---|---|
| `collect` | `server` | `server` — counted from the page request, no script. `beacon` — counted only by a script (pages served from a CDN / proxy cache). `both` — server count, the script adds time on page and marks the view as made by a real browser |
| `respectGpc` | `true` | browsers sending `Sec-GPC: 1` or `DNT: 1` are not counted (the script checks `navigator.globalPrivacyControl` / `doNotTrack` too) |
| `countStaff` | `false` | count admins / editors signed into the admin |
| `excludePaths` | — | globs never counted, one per line (or a list): `/internal/*`, `/thanks` |
| `rawDays` | `30` | days single page views are kept (filters reach this far back) |
| `retentionMonths` | `25` | months daily summaries are kept |
| `badges` | `false` | page views (30 days) as a badge in the page tree and stream records |
| `geoip` | — | path to a local GeoLite2-Country `.mmdb`; needs `composer require maxmind-db/reader`. Never an online lookup |
| `countryHeader` | — | a trusted proxy header with a country code, e.g. `CF-IPCountry` behind Cloudflare. Set it only when the proxy always sets it |
| `ipHeader` | — | **deprecated** *(0.37)*, removed in the next minor release: use the core `proxy` setting (above). While it is set, `app.log` gets a warning at most once a day. Still read when `proxy` does not resolve the address: the header's first value, trusted blindly (spoofable) |
| `db` | `writable/analytics.sqlite` | database file |

## What is counted

A **GET** of a **live public page** answered with HTML **200 / 304**. Not:

- the admin, `/media`, `/thumb`, site actions, the member sign-in path,
  plugin files (`/sitemap.xml`, `/robots.txt`, `*.md`, …), redirects, 404 /
  410 pages, previews of non-live pages, `HEAD` requests;
- bots: crawlers, tools and headless browsers by their user agent (incl. the
  AI crawlers the `seo` plugin knows), requests without `Accept-Language`;
- prefetches (`Sec-Purpose` / `Purpose: prefetch`);
- `Sec-GPC: 1` / `DNT: 1` (`respectGpc`), signed-in staff (`countStaff`),
  `excludePaths`.

The write happens **after** the response is sent (`Support\AfterResponse`:
`fastcgi_finish_request` under PHP-FPM, else the output is flushed first), with a short SQLite busy timeout: a
hit is dropped rather than waited for. Cost: about 0.1 ms per hit
(`tests/Plugin/Analytics/WriteBenchTest.php`, `--group bench`).

## What is stored

`writable/analytics.sqlite` (outside `cache/`, so `cache:clear` keeps it;
WAL journal unless the core `sqlite.journal` option says otherwise — set
`delete` on network storage, README → "Shared hosting / network storage"):

| Table | Holds | Kept |
|---|---|---|
| `hits` | per page view: time, page folder path + language, visitor id, visit start, entry flag, referrer (host; host + path for links within the site; no query), source / channel and `utm_source` / `utm_medium` / `utm_campaign` of the visit, device class, browser and OS family (no versions), country (only from `geoip` / `countryHeader`), beacon fields (page view id, engaged ms) | `rawDays` |
| `visits` | page views and last hit per visit | `rawDays` |
| `daily`, `daily_dim` | per day: visitors, visits, page views, bounces, time on page; the same per page, entry / exit page, source, channel, UTM, device, browser, OS, country, language (top 500 each; of the pages also the first 50 of every folder, at most 500 more, *0.65*) | `retentionMonths` |
| `daily_h`, `daily_dim_h` | the same over confirmed views (*0.37*, see "Confirmed views") | `retentionMonths` |
| `daily_b`, `daily_dim_b` | the same without probable bots (*0.38*, see "Probable bots") | `retentionMonths` |
| `proxy_check` | per day: counted views, how many came through an untrusted proxy, the header's name — no addresses (*0.37*) | `rawDays` |
| `beacon_limit` | per network hash (today's salt): beacon requests this minute, beacon views today (*0.39*, flood guard) | today |
| `marks` | when today's hits were last checked for probable bots (time, last hit id) (*0.41.1*) | one day |
| `salt` | today's random salt only | one day |

**Never stored:** IP addresses (not even truncated), the user agent, full
referrer URLs, query strings (except `utm_*` values), cookies or any other
identifier from the device.

**Visitor id** = the first 16 hex characters of
`sha256(daily salt | IP truncated to /24 (IPv4) or /48 (IPv6) | user agent | host)`.
The salt is random, made on the first hit of a day, and deleted with the
next day's first counted hit (rollup) or the first look at the Traffic
report that day, whichever comes first; run `analytics:rollup` from cron
shortly after midnight to delete it on time on a quiet site. From then on nobody — the site owner included —
can recompute an id from an IP address, and the same person gets a
different id every day: no profiles, no tracking across days or sites.

**Visit** = hits with the same id less than 30 minutes apart (a new UTM
campaign starts a new visit). Entry page = first hit, exit page = last,
bounce = a visit with one page view. Source and campaign belong to the
visit, so a filter by source shows the whole visits it brought.

**Visitors** of a period are the sum of daily unique visitors (ids differ
from day to day by design).

## Damaged database

*(≥ 0.64)* On storage whose file locks don't hold (some network storage),
two processes can write at once and damage `analytics.sqlite`. The plugin never
replaces it by an empty or partial file.

- **Only indexes damaged**: they are rebuilt after a response, every row stays
  and the page view that met the damage is counted. `app.log` says
  `analytics: analytics.sqlite had damaged indexes: rebuilt, … rows … all kept`
  and names the copy of the file as it was (`analytics.sqlite.before-repair-…`).
- **Only indexes damaged, but a rebuild in place does not help** (a page of an
  index is used twice): all rows move to a new file with new indexes and the
  damaged one is kept as `analytics.sqlite.damaged-…`. This happens only when
  every table is proven sound and every row arrived. Counting goes on, today's
  visitors are still recognized, and `app.log` says `with all … rows`.
- **Tables damaged**, or not provably sound: the file is kept, nothing is written to it any more (a
  write could overwrite sound pages) and page views are not counted. The
  Traffic page shows a notice and `app.log` has an ERROR line.
- **Two rows with the same key**, with sound pages: a rebuild would have to
  delete one, so the file is kept as it is. Counting goes on; the notice says
  that a repair by hand is needed.

- **The repair could not be done**, for example because other processes kept
  writing *(≥ 0.68.1)*: it is tried again by itself after 5 and then 30 minutes.
  After the third failure the Traffic page shows a notice, `app.log` has an
  ERROR line and page views are not counted for up to 24 hours. Then it
  starts over.

While other processes still write to the file, or on network storage, a repair
begins with a pause of a minute or more in which page views are not counted
(README → "Shared hosting / network storage").

To start again without the old numbers, rename `analytics.sqlite` over FTP; the
next page view creates a new one.

### Repair by hand

Without a pause, everything counted between the download and the upload is lost,
and a write can hit the exchange of the files. So stop the writes first. All of it
works over FTP:

1. Make the folder `writable/.sqlite-health/analytics.sqlite/hold/1` (with the
   folders above it that are missing). Station0 stops writing to the file. The
   pause ends by itself 15 minutes after the folder was made; if you need longer,
   start again.
2. Wait at least a minute, until the time of `analytics.sqlite` stands still and there is
   no `analytics.sqlite-journal` (or `-wal`) next to it. Other processes may see
   the pause late.
3. Download `analytics.sqlite` and repair the copy where Station0 is installed,
   outside its `writable/`:

   ```bash
   php vendor/bin/console sqlite:repair ~/Downloads/analytics.sqlite
   ```

   *(≥ 0.68.1)* It works like the automatic repair: the file is replaced only when
   every table is proven sound and every row arrived, the file as it was stays next to
   it, and the rows per table are printed. When it says `NEOPRAVENO`, use
   `sqlite3 analytics.sqlite ".recover" | sqlite3 new.sqlite` and compare the rows
   per table yourself: `.recover` saves what can be read.
4. Upload the result as `analytics.sqlite.new`. Rename the old file to
   `analytics.sqlite.damaged-<YYYYMMDD-HHMMSS>`, then the new one to
   `analytics.sqlite`.
5. Remove the folder `hold` with everything in it. Counting goes on.
6. When the Traffic page shows the right numbers, delete the renamed file from the
   server the same day. Unlike a copy Station0 makes itself, it still holds that day's salt.

A process that had the old file open during the exchange may log `attempt to write a
readonly database` once and lose that view: SQLite protects the renamed file.
Delete the copies on your computer afterwards; they hold visitor data and
today's salt. `redirects.sqlite` and `search-log.sqlite` are repaired the same way,
with their own name in step 1.

Damage that no error has shown yet is looked for once a day, with the first
page view (after the response; up to 128 MB, about 5 s at most), and by
`console analytics:rollup` without a size limit. A kept copy holds no salts and
is deleted after `rawDays` (30 at most), so it extends no retention period.
What the repair can't do: README → "Shared hosting / network storage".

## Collection modes and the beacon

`server` needs no script: nothing runs in the browser and nothing is read
from it.

`beacon` / `both` print an inline script (< 1 kB) through `{{ head_tags() }}`
(keep it in `layout.twig`). It sends, with
`fetch(…, {keepalive: true, credentials: 'omit'})` GETs to `/_s0/a`:

- `t=p` — the page view: folder path, language, `document.referrer`,
  viewport width, the page's `location.search` (only `utm_*` is read);
- `t=e` — the milliseconds the page was visible, on `visibilitychange` /
  `pagehide`.

No cookies are sent or set, no storage API, no fingerprinting; nothing is
sent when GPC / DNT is on. The endpoint answers `204` and ignores calls
that are not same-origin (`Sec-Fetch-Site`, else `Referer`). `both` uses a
page view id printed into the script to attach the beacon to the server's
hit instead of counting twice; `beacon` makes the id in the browser per
load, so a cached copy of the page still counts each view.

**Flood guard** *(0.39)*: the endpoint is public, so a script could send
it fake views. Per network (the visitor's address cut to /24, IPv6 /48 —
kept only as a hash with the day's salt) it takes at most **120 requests
a minute** and, in `beacon` mode, **5 000 new page views a day**; more are
dropped without a word (still `204`, one log line per network and
window). A household or an office stays far below that. The check runs
after the response, in `analytics.sqlite`, so it costs the visitor
nothing; `collect: server` never reaches it. Within those limits a flood
can still add views — the ids can't be signed, since in `beacon` mode the
HTML (and anything printed into it) may come from a cache.

Use `beacon` when a CDN or proxy cache serves the HTML (the server then
never sees most views). Use `both` for time on page — and to leave out
bots that pose as browsers (below).

### Confirmed views: bots posing as browsers *(0.37)*

Crawlers that send a real browser's user agent and `Accept-Language` pass
every server-side check. On a new site they can be most of the "traffic":
desktop browsers with no referrer, at night, one "visitor" walking hundreds
of pages a few seconds apart. They rarely run the page's script, so with
`collect: both` a view the script reports back is **confirmed** (`human`).

With `both`, Tools → Traffic, the dashboard widget, the page panel and the
badges count **confirmed views only**. One line above the figures says how
many views were not confirmed ("probably bots", with their share) and links
to *Include them* (`?views=all`, kept across period and filter links; the
CSV export follows it). A visitor with scripts blocked isn't confirmed
either — the toggle shows the difference. Days summarised before 0.37 have
no split and count every view; the report says from which day the split
starts. "Now" counts every view (a page just loaded may not be confirmed
yet). In `server` mode nothing is confirmed (no script), in `beacon` mode
every view is (counted by the script); those modes use the heuristics below.

### Probable bots without the script *(0.38)*

In `server` and `beacon` mode the reports leave out **probable bots**:
visits that walk the site at a machine's pace (`Bots`):

- **regular** — 20 or more page views whose gaps are nearly even
  (coefficient of variation ≤ 0.6) and short (median ≤ 60 s): a crawler at
  4–8 s a page;
- **fast and long** — 100 or more page views with a median gap ≤ 20 s,
  however irregular.

People read, go back and pause, so even a long visit has uneven gaps; a
slow regular pace (a slideshow at 2 minutes a page) is not flagged.
Nothing is deleted: the visit's hits get `bot = 1`, set when a finished day
is summarised (and for today when a report is opened — at most once a
minute and only after new views, writing only visits whose flag changed,
in one transaction; a busy database shows the last flags, *0.41.1*), and
the reports,
widget, page panel and badges use the rollup without them (`daily_b`,
`daily_dim_b`). The line above the figures says how many views were left
out and links to *Include them* (`?views=all`) — shown only when there are
any. Days summarised before 0.38 count every view; the report says from
which day, and does not compare a period with one of those days. With
`collect: both` the confirmed views (above) are used instead.

## The admin

- **Tools → Traffic** (`{adminPath}/analytics`, role editor): period
  (today, 7 / 30 / 90 days, 12 months, custom) compared with the previous
  period of the same length — a custom period is cut to the days kept
  (`retentionMonths`) and to 3 years back from its end, in the CSV and the
  console too; KPIs (visitors, visits, page views, views per
  visit, bounce rate, time on page with the beacon) with Δ % — the bounce
  rate, itself a percentage, changes in percentage points (p. b. / pp); a
  chart per hour / day / month with the previous period as a dashed line,
  switched between visitors, views per visit and bounce rate (`?metric=`
  `per_visit` / `bounce`, kept across period and filter links; a bucket
  without visits has no bar and breaks the line). A visit spanning two
  buckets counts in each, so a bucket's rates can differ slightly from the
  KPI over the whole period; tables of pages, entry and exit pages, channels (direct, search,
  social, other websites, internal), sources, campaigns, UTM source /
  medium, devices, browsers, OS, countries, languages. Clicking a row
  filters the whole report (query string; chips remove filters). Filters
  read the raw hits, so they reach back `rawDays`; the page says so when a
  period is longer. "Now" = visitors in the last 5 minutes. **Export CSV**:
  daily totals, or every table of a filtered report (cells starting with
  `= + - @` are prefixed with `'`). Links to the 404 log and the search log
  when those are on.
- **Dashboard widget** "Traffic": visitors today and in 7 days (Δ vs the 7
  before), sparkline, top 5 pages.
- **Dashboard box "Most read"** *(≥ 0.65)*: the pages with the most visitors, linked to
  their edit forms. Settings: section (a stream, all levels below it; or the whole
  site), period (7 days, 30 days, 90 days, 12 months) and number of pages (1–20). Add it
  with *Adjust* on the dashboard, once per section you care about
  ([dashboard.md](dashboard.md#settings-of-a-box--065)). Translations count together.
  Bots are left out as on the Traffic page. Views from before a rename or move count
  at the new address for 30 days after it; then they are left out, so a longer period
  can show a renamed page too low.
- **Page panel** "Traffic (30 days)" on the page edit form: views,
  visitors, Δ, sparkline, top sources, link to the filtered report.
- **Badge** `👁 n` (views in 30 days) in the page tree with `badges: true`.

## Console

```bash
php vendor/bin/console analytics:rollup                 # roll up finished days, rotate the salt, prune (cron-friendly)
php vendor/bin/console analytics:stats [--period=7d]    # totals, top pages, top sources
php vendor/bin/console analytics:export [--from=2026-01-01 --to=2026-01-31] > traffic.csv
php vendor/bin/console analytics:purge --before=2025-01-01   # or --all
```

Maintenance also runs by itself on the first hit of each day; the cron job
is only needed on a site without visits for days that wants old data gone
on time.

## Legal reasoning (EU)

Not legal advice — the reasoning behind the defaults, to help the site
owner decide.

- **ePrivacy Directive Art. 5(3)** (CZ: § 89 odst. 3 zákona č. 127/2005 Sb.)
  requires consent for storing information on, or reading it from, the
  visitor's device. Server mode does neither: it reads the HTTP request the
  browser sends to get the page, which every web server receives and logs.
  No cookies, no localStorage / sessionStorage / IndexedDB, no
  fingerprinting.
- **The beacon is a gray zone.** EDPB Guidelines 2/2023 on the technical
  scope of Art. 5(3) read it broadly: a script that makes the device send
  information may count as "gaining access" even when nothing is stored.
  Most data protection authorities exempt first-party audience measurement
  under conditions (below), but not all of them. That is why `server` is
  the default and the beacon is opt-in.
- **GDPR.** An IP address is personal data, so it is never stored. The
  daily visitor id is pseudonymous for one day; once the salt is deleted,
  the stored data is anonymous aggregate statistics. Legal basis for the
  processing of the request: legitimate interest (Art. 6(1)(f)) in
  measuring the use of one's own website.
- **CNIL exemption for audience measurement** (benchmark): first-party
  only, aggregate statistics, no cross-site tracking, no profiling, no
  sharing with third parties, data kept at most 25 months, an opt-out
  available. The plugin meets these by design: data stays on your server,
  ids change daily, `retentionMonths` defaults to 25, GPC / DNT is the
  opt-out.
- **Information duty (GDPR Art. 13)** still applies: say in the privacy
  policy that you measure traffic. Texts below.

### Privacy policy text — Czech

> **Měření návštěvnosti.** Návštěvnost webu měříme sami, na vlastním
> serveru, bez cookies a bez služeb třetích stran. Z požadavku, který váš
> prohlížeč posílá při načtení stránky, zaznamenáme navštívenou stránku,
> odkazující web (jen doménu), typ zařízení, prohlížeč a operační systém
> (bez verzí) a případné parametry kampaně (utm). Vaši IP adresu
> neukládáme. Abychom odlišili návštěvníky v rámci jednoho dne, vypočítáme
> z IP adresy a identifikace prohlížeče jednosměrný otisk s náhodným klíčem,
> který se každý den mění a poté maže; otisky z různých dnů proto nelze
> spojit ani zpětně přiřadit k osobě. Podrobné záznamy uchováváme nejvýše
> 30 dní, souhrnné denní statistiky nejvýše 25 měsíců. Právním základem je
> náš oprávněný zájem na zjištění, jak je web používán (čl. 6 odst. 1
> písm. f) GDPR). Pokud váš prohlížeč posílá signál Do Not Track nebo
> Global Privacy Control, návštěvu nezapočítáme.

### Privacy policy text — English

> **Audience measurement.** We measure visits to this website ourselves, on
> our own server, without cookies and without third-party services. From
> the request your browser sends to load a page we record the page
> visited, the referring website (domain only), the device type, browser
> and operating system (without versions) and campaign parameters (utm), if
> any. We do not store your IP address. To tell visitors apart within a
> single day we compute a one-way hash of the IP address and the browser's
> identification with a random key that changes every day and is then
> deleted, so hashes from different days cannot be linked or traced back to
> a person. Detailed records are kept for at most 30 days, daily aggregate
> statistics for at most 25 months. The legal basis is our legitimate
> interest in understanding how the website is used (Art. 6(1)(f) GDPR).
> If your browser sends a Do Not Track or Global Privacy Control signal, your
> visit is not counted.

With `collect: beacon | both` add: *"A small script on the page reports how
long the page was visible; it stores nothing in your browser."* / *„Malý
skript na stránce hlásí, jak dlouho byla stránka zobrazená; v prohlížeči
nic neukládá."* Adjust the 30 days / 25 months to your `rawDays` /
`retentionMonths`.

## Limits

- **Page caches in front of PHP** (CDN, reverse proxy, a static export)
  answer views the server never sees: use `collect: beacon`. Browser cache
  revalidations (`304`) are counted.
- **Bots that pose as browsers** (a real browser UA, `Accept-Language`
  set) pass every server-side check. `both` leaves them out (confirmed
  views); `server` / `beacon` leave out visits at a machine's pace
  (probable bots, above) — a bot that browses slowly and irregularly is
  still counted, and a person who clicks through 20+ pages at an even
  few-second pace is not.
- **Visitors are per day**: someone who comes on Monday and Tuesday is two
  visitors in a weekly total. Shared networks (one /24) with identical
  browsers count as one visitor per day.
- **Behind a proxy** set the core `proxy` setting (Setup, above), else
  every visitor has the proxy's address and visitors are told apart only
  by user agent. The admin warns when it sees this.
- **Countries** only with `geoip` or `countryHeader`.
- Collection items have no URL and are not counted.
