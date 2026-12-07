---
title: Search — typo tolerance, Czech word forms, fallback without FTS5
status: open
priority: low
area: content
created: 2026-12-07
related: [docs/search.md, src/Service/SearchIndex.php]
---

## Problem
`SearchIndex` matches word prefixes without diacritics. It does not find
words with a typo (`stranka` vs `strnaka`), other Czech word forms whose
beginning differs (`kůň` / `koně`), and returns nothing when PHP's SQLite has
no FTS5.

## Why it matters / why deferred
Prefixes cover most Czech queries; the rest needs more machinery. Deferred
from the first search PR.

## Proposed fix
- **Did you mean**: a vocabulary table (`fts5vocab`) + edit distance (PHP
  `levenshtein()` over terms with the same first letter) when a query finds
  nothing; return `suggestion` from `ContentSearch::site()`.
- **Word forms**: optional trigram column (`tokenize = 'trigram'`, SQLite ≥
  3.34) used as a second pass for queries of ≥ 3 characters, or a small
  Czech stemmer (e.g. the "light" stemmer from Dolamic & Savoy) applied to
  both indexed text and queries in a separate column.
- **No FTS5**: a `LIKE` fallback over a plain table of normalized text
  (lower-case, diacritics removed) — slow but working on small sites.

## Done when
- Each part behind tests; docs updated with what matches.
