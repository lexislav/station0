---
title: Re-take the stream records screenshots after server-side paging
status: open
priority: low
area: docs
created: 2026-12-09
related: [docs/ordering.md, docs/images/child-order-date.png, docs/images/child-order-custom.png, ../get-station0/scripts/screenshots/README.md]
---

## Problem
The stream records panel gained a filter bar, a server-rendered pager, record
positions (custom order) and direction links. `docs/images/child-order-date.png`
/ `child-order-custom.png` and the skeleton's `/guide` admin screenshots still
show the old panel.

## Why it matters / why deferred
Cosmetic; the screenshots are made by the skeleton's `scripts/screenshots/shoot.py`
against a released library version, so they follow the release.

## Proposed fix
After the release, run the skeleton's shot list (`scripts/screenshots/README.md`),
copy the two ordering shots into `docs/images/`, rebuild the wipe-demo manifest.

## Done when
- The ordering doc and the `/guide` topics show the panel with filters and pager.
