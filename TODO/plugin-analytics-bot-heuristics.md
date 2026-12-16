---
title: Analytics — flag probable bots in server mode (no beacon)
status: open
priority: low
area: plugin
created: 2026-12-16
related: [docs/analytics.md, src/Plugin/Analytics/Report.php, src/Plugin/Analytics/Aggregate.php]
---

## Problem

Since 0.37 `collect: both` leaves bots that pose as browsers out of the
reports (confirmed views). In the default `server` mode there is no such
signal: a crawler with a real browser user agent and `Accept-Language` is
counted as a visitor. On tanecnizona.cz (first day after launch) ~90 % of
the views were such bots: desktop-only Chrome / Edge / Firefox, no
referrer, 3–9 a.m., one "visitor" walking 500–1,700 pages 4–8 s apart.

## Why it matters / why deferred

Sites that keep the default (no script, no consent question) still read
inflated numbers. Deferred from the proxy / bots TODO (0.37): the beacon
split covers sites willing to run the script, and heuristics need real
data to tune without hiding people.

## Proposed fix

- Flag, don't drop: a visit with more than N page views (e.g. 100) at a
  steady interval (low variance of the gaps), or a day's visitor with many
  visits without a referrer, is "probable bot".
- Mark it at rollup time (raw hits still have `visits.n` and timestamps):
  a third rollup scope next to `daily_h` / `daily_dim_h`.
- Traffic report: the same one-line "probable bots" share and toggle as
  in `both` mode; never change the stored hits.

## Done when

- A server-mode site sees long, regular, referrer-less visits as one line
  ("probable bots: n views") and can leave them out of the figures.
- Tests with a synthetic crawler visit and a long human visit (irregular
  gaps) that stays counted.
