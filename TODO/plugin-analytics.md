---
title: Analytics plugin — cookieless visitor statistics, admin page + dashboard widget
status: open
priority: medium
area: plugin
created: 2026-12-09
related: [TODO/plugin-admin-layer.md, docs/plugins.md, src/Plugin/Registrar.php, src/Controller/Admin/DashboardController.php, src/Plugin/Redirects/Charts.php, src/Plugin/Redirects/Log.php, src/Plugin/Seo/IndexNow.php, src/Plugin/Seo/AiBots.php, src/Service/SearchLog.php]
---

## Problem

Station0 has no visit statistics. Sites add Google Analytics / Matomo and
with them a cookie banner. Wanted: a bundled plugin `analytics` (off unless
listed in `plugins`, like every plugin) that needs **no consent banner under
EU law** and still gives the best possible overview and analysis:

- an admin page **"Návštěvnost" / "Traffic"** (`/admin/analytics`),
- a **dashboard widget** with the overview.

The admin dashboard (`DashboardController`, `admin/templates/dashboard.twig`)
has no plugin hook at all, so the widget needs a core extension first.

## Why it matters / why deferred

The number editors ask about most; a banner-free, first-party measurement is
a real selling point of a small CMS. Deferred: it needs a careful legal design
and a core dashboard hook; no site is blocked on it.

Decided (2026-12-09): **server-side collection by default + an optional
sendBeacon script**; enabled in `site/config.php`, options editable in
**Settings → Plugins** (`Registrar::settings()`); no admin on/off switch.

## Legal frame (design constraints)

- **ePrivacy Art. 5(3)** (CZ: § 89 odst. 3 zákona č. 127/2005 Sb.): consent
  is needed for storing / reading information on the visitor's device. So:
  no cookies, no localStorage / sessionStorage / IndexedDB, no fingerprinting
  (canvas, fonts, plugins list…). **Server mode** uses only the HTTP request
  the browser sends anyway to get the page — the safest position.
  **Beacon mode** is opt-in and documented as a gray zone: EDPB Guidelines
  2/2023 read Art. 5(3) as covering scripts that make the device send data.
  The site owner decides; default stays server-only.
- **GDPR**: an IP address is personal data → never stored. Legal basis
  legitimate interest (Art. 6(1)(f)). Visitor id = `sha256(dailySalt ‖
  truncated IP (/24, /48) ‖ UA ‖ host)`; the salt is random per day and
  deleted after the day's rollup → ids can't be reversed or linked across
  days, no profiles. Raw hits keep no IP, no full UA, no full referrer URL
  (host, + path for internal referrers; query dropped except `utm_*`).
- Benchmark: the **CNIL exemption for audience measurement** — first-party
  only, aggregate statistics, no cross-site tracking, no profiling, no data
  shared with third parties, data kept ≤ 25 months, opt-out possible.
  Respect `Sec-GPC: 1` and `DNT: 1` (option `respectGpc`, default on).
- The site still has to inform visitors (GDPR Art. 13): docs ship a
  privacy-policy paragraph in Czech and English.

## Proposed fix

### Phase 0 — core: dashboard widgets

`Registrar::dashboardWidget(string $id, string $label, string $template,
callable $data, ?string $role = null, string $size = 'half')`; `Plugins`
aggregates them, `DashboardController` renders those the user's role allows
(`data($user)` null ⇒ hidden), `dashboard.twig` gets a widget grid
(`_plugin_widgets.twig`, tokens only, dark mode). Document in
`docs/plugins.md`; tests in `tests/Plugin/` (fixture plugin). Independent of
analytics — usable by redirects (404 trend) and search log too.

### Phase 1 — collection (`src/Plugin/Analytics/`)

- **`Collector` middleware** (declared only when the plugin is on): GET of a
  public page answered by `PageController` with HTML 200 / 304. Not admin,
  `/media`, `/thumb`, site actions, plugin routes, previews, `.md`,
  sitemap / robots. Skips: signed-in staff (`countStaff` option, default
  off), GPC / DNT, `Sec-Purpose: prefetch` / `Purpose: prefetch`, HEAD, bots
  (UA list incl. `Seo\AiBots`, missing `Accept-Language`), `excludePaths`
  globs. The write happens after the response (defer like `Seo\IndexNow`:
  shutdown function + `fastcgi_finish_request`).
- **Per hit:** timestamp (site timezone), page folder path + language, daily
  visitor hash, referrer (host; host + path when internal), UTM source /
  medium / campaign, device class (mobile / tablet / desktop), browser and OS
  family (simple UA regexes, no versions), country only from a trusted proxy
  header (`CF-IPCountry`) or an optional local `.mmdb` (`geoip` path) — never
  an online lookup.
- **Visits:** same hash within 30 min = one visit ⇒ entry page, exit page,
  bounce, pages / visit (works server-side; engagement time only with the
  beacon).
- **Beacon** (`collect: server | beacon | both`): `head()` adds an inline
  script (≤ 1 kB) that calls `navigator.sendBeacon` to a reserved path
  (`/_s0/a`, `reservePaths()`): path, referrer, width class, engagement time
  on `pagehide` / `visibilitychange`. No storage API. CSRF-exempt route with
  same-origin check + `RateLimiter`. In `both` the beacon enriches the
  server hit (engagement, JS-confirmed human) instead of counting twice.
- **Storage:** `writable/analytics.sqlite` (outside `cache/`, survives
  `cache:clear`), WAL, short busy timeout — a hit is dropped rather than
  slowing a request. Tables: `hits` (raw, `rawDays` default 30), daily
  rollups (pages × lang, referrers, UTM, devices / browsers / OS, countries,
  totals with visitors / visits / bounces), `salt` (today only). Rollup,
  salt rotation and pruning run lazily on the first hit of a day and in
  `console analytics:rollup`. Rollups kept `retentionMonths` (default 25).

### Phase 2 — admin page (`/admin/analytics`, role editor)

- Tools nav item via `adminNav` (see `TODO/plugin-admin-layer.md` for
  placement).
- Period: today, 7 / 30 / 90 days, 12 months, custom; comparison with the
  previous period (Δ %).
- KPI row: unique visitors, visits, pageviews, views / visit, bounce rate,
  (beacon) average engagement time. Time series as inline SVG — reuse
  `Redirects\Charts`, ideally moved to a shared `Support\Charts`.
- Tables: top pages (title from `ContentIndex`, link to the edit form),
  entry / exit pages, referrers grouped (search, social, internal, direct),
  UTM campaigns, devices, browsers, OS, countries, languages.
- Clicking a row filters the whole report (query string, Plausible-style);
  realtime "now" (last 5 min); CSV export with defused formula cells
  (as `Redirects\Log` export).
- Links to Search log and the 404 log when those are enabled (no duplication).
- Strings `src/Plugin/Analytics/lang/{en,cs}.php`; design tokens, dark mode.

### Phase 3 — widget + content integration

- Dashboard widget: visitors today / last 7 days with a sparkline and Δ,
  top 5 pages, link to the full page.
- `contentPanel('page', …)`: views of this page over 30 days, sparkline, top
  referrers.
- `contentBadge`: views in the page tree / stream records (option `badges`,
  off by default for speed).

### Phase 4 — settings, console, docs

- `Registrar::settings`: `collect`, `countStaff`, `respectGpc`,
  `excludePaths`, `rawDays`, `retentionMonths`, `geoip`, `badges`.
- Console `analytics:rollup | purge | export | stats`.
- `docs/analytics.md`: setup, what is measured and what not, the legal
  reasoning above, privacy-policy text (CZ / EN), limits (a CDN / proxy page
  cache hides server hits → use the beacon; bots that fake a browser).
- README + CLAUDE.md rows; skeleton `AGENTS.md` / README mention and a
  commented `'analytics' => []` line in `site/config.php`.

## Done when

- `'plugins' => ['analytics' => []]` counts a public page view; no
  `Set-Cookie` on any public response and the beacon script uses no storage
  API (tests assert headers and script content).
- Bots, staff, GPC / DNT, prefetch, HEAD, excluded paths, admin / media /
  thumb requests are not counted.
- The DB holds no IP and no full UA; a past day's salt is gone after the
  rollup (test).
- Admin page and widget render with seeded data; filters and the period
  comparison are correct; CSV export is defused.
- Tests in `tests/Plugin/Analytics/` (+ a write-cost bench, `--group
  bench`); `docs/analytics.md`; CHANGELOG entry at release.
