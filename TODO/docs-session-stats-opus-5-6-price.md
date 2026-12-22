---
title: session_stats.py has no price for Claude Opus 5.6
status: open
priority: low
area: docs
created: 2026-12-21
related: [scripts/session_stats.py, sessions/README.md]
---

## Problem
`PRICES` in `scripts/session_stats.py` has no `claude-opus-5-6`, so sessions
on that model report `≈ $0.00` (e.g. `sessions/2026-12-21-7d7f551f.md`).

## Why it matters / why deferred
The dashboard's cost total is too low. The price has to come from the
official price list, not a guess.

## Proposed fix
Add the model here and in get-station0 (the same file in both repos), then
correct the cost in the entries written with it. Consider printing "unknown"
for a model without a price instead of $0.00.

## Done when
- Both copies know the model and no Opus 5.6 entry says `$0.00`.
