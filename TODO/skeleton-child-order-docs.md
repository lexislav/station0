---
title: Skeleton docs and demo for ChildOrder and the `order` Twig argument
status: open
priority: medium
area: skeleton
created: 2026-12-08
related: [docs/ordering.md, src/Support/PageOrder.php]
---

## Problem
Core now orders a page's children by `ChildOrder:` (streams default to
`date-desc`) and `child_pages()` / `nav_pages()` / `top_level_pages()` take
an `order` argument (see `docs/ordering.md`). The get-station0 skeleton does
not mention any of it yet.

## Why
Agents and site builders follow `AGENTS.md` / `README.md` and the `/guide`
stream. Without a mention they will keep setting `Sort:` on blog posts and
wonder why the admin hides the drag handles.

## Proposed fix
- `AGENTS.md`: `ChildOrder:` in the page front-matter block and the Stream
  bullet; the `order` argument in the Twig helper table; a "(≥ 0.18)" marker.
- `README.md`: the same in the Streams / Pages sections.
- `/guide`: a topic (or a paragraph in the streams topic) on ordering, with
  `ChildOrder:` set on the `/guide` stream itself (its topics are in a fixed
  order: `ChildOrder: custom`, otherwise they become newest-first after the
  upgrade).
- Check every demo stream: `/blog` can stay on the date default; `/guide`
  and other hand-ordered streams need `ChildOrder: custom`.
- Rebuild `site/tasks/_wipe-demo/manifest.php` after changing demo files.

## Done when
The skeleton docs mention `ChildOrder` and the `order` argument, the `/guide`
order is unchanged after upgrading core, and the manifest is rebuilt.
