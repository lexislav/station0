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
| `ipHeader` | — | a trusted proxy header with the client IP (`X-Forwarded-For`, first value) when PHP only sees the proxy's address |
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

The write happens **after** the response is sent (shutdown function +
`fastcgi_finish_request`, as IndexNow), with a short SQLite busy timeout: a
hit is dropped rather than waited for. Cost: about 0.1 ms per hit
(`tests/Plugin/Analytics/WriteBenchTest.php`, `--group bench`).

## What is stored

`writable/analytics.sqlite` (outside `cache/`, so `cache:clear` keeps it):

| Table | Holds | Kept |
|---|---|---|
| `hits` | per page view: time, page folder path + language, visitor id, visit start, entry flag, referrer (host; host + path for links within the site; no query), source / channel and `utm_source` / `utm_medium` / `utm_campaign` of the visit, device class, browser and OS family (no versions), country (only from `geoip` / `countryHeader`), beacon fields (page view id, engaged ms) | `rawDays` |
| `visits` | page views and last hit per visit | `rawDays` |
| `daily`, `daily_dim` | per day: visitors, visits, page views, bounces, time on page; the same per page, entry / exit page, source, channel, UTM, device, browser, OS, country, language (top 500 each) | `retentionMonths` |
| `salt` | today's random salt only | one day |

**Never stored:** IP addresses (not even truncated), the user agent, full
referrer URLs, query strings (except `utm_*` values), cookies or any other
identifier from the device.

**Visitor id** = the first 16 hex characters of
`sha256(daily salt | IP truncated to /24 (IPv4) or /48 (IPv6) | user agent | host)`.
The salt is random, made on the first hit of a day, and deleted when the
next day starts (rollup). From then on nobody — the site owner included —
can recompute an id from an IP address, and the same person gets a
different id every day: no profiles, no tracking across days or sites.

**Visit** = hits with the same id less than 30 minutes apart (a new UTM
campaign starts a new visit). Entry page = first hit, exit page = last,
bounce = a visit with one page view. Source and campaign belong to the
visit, so a filter by source shows the whole visits it brought.

**Visitors** of a period are the sum of daily unique visitors (ids differ
from day to day by design).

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

Use `beacon` when a CDN or proxy cache serves the HTML (the server then
never sees most views). Use `both` for time on page.

## The admin

- **Tools → Traffic** (`{adminPath}/analytics`, role editor): period
  (today, 7 / 30 / 90 days, 12 months, custom) compared with the previous
  period of the same length; KPIs (visitors, visits, page views, views per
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
  set) are counted. `both` marks views confirmed by the script (`human`),
  which a future report may use.
- **Visitors are per day**: someone who comes on Monday and Tuesday is two
  visitors in a weekly total. Shared networks (one /24) with identical
  browsers count as one visitor per day.
- **Behind a proxy** set `ipHeader`, else every visitor has the proxy's
  address and visitors are told apart only by user agent.
- **Countries** only with `geoip` or `countryHeader`.
- Collection items have no URL and are not counted.
