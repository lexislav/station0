---
title: Core duplication — block parsers, index base class, page/item twins, Bootstrap split, admin form partials
status: open
priority: low
area: code
created: 2026-12-21
related: [TODO/collections-translation-block-align.md, TODO/pages-computed-title.md, TODO/plugin-admin-layer.md]
---

## Problem
**Order (2026-12-22):** parts 1, 6 and 2 are done now, one PR each; 3, 4 and 5
wait until their area is next touched (3 with `TODO/content-history.md`).

Structure findings of the core DRY review of 2026-12-21 that are worth
acting on (the bugs from the same review have their own files, see
`related`). Each part is independent.

**1. Five "is this body a block list?" parsers** with different rules:
`PageRenderer::blocksOf()` (`:139-154`, list ∧ first element has `type`),
`BlockMerge::parse()` (`:37-58`, every element has `type`, else null),
`SearchIndex.php:507-525` (copy of `blocksOf()`), `RelationIndex.php:360-375`
(starts with `-` ∧ list, no `type` check), `Seo/Resolver.php:676-686`
`faq()` (any list). A body whose later element lacks `type` renders and is
indexed as blocks, but translations don't merge / align it
(`BlockMerge::parse()` null); a Markdown body that is a YAML list of maps is
walked by RelationIndex / SEO but rendered as text.
→ One `BodyBlocks::parse(string $body): ?array` (null = Markdown), one rule;
`blocksOf()` = `parse() ?? [text block]`; the other call sites use it.
Decide which rule wins (the stricter one renders a broken body as Markdown).
Tests: `BodyBlocksTest`, `BlockMarkdownTest` + the mixed case.

**2. SearchIndex / RelationIndex machinery twins** (~250 lines):
`SearchIndex.php:211-437` vs `RelationIndex.php:167-286, 484-586` — `sync()`
differs only in the row table / extraction / labels; `db()` / `damaged()` /
`open()` / `meta()` / `fingerprint()` / `warn()` are the same; the
extraction helpers are near twins (only RelationIndex logs a failing schema
lookup). The 0.60.1 fingerprint fix had to
be applied twice.
→ `abstract class DocumentIndex` (or a composed `Support\SyncedStore`)
owning open / replace / damaged / warn, meta, `fingerprint(extra)`, `sync()`
with hooks `schema(PDO)`, `extract(doc)`, `storeRows()`, `dropRows()`,
`label()`. Do it before a third document index appears. Coverage:
`SqliteFailureAppTest`, `SearchIndexTest`, `ContentQueryTest` /
`ContentQueryAppTest`.

**3. Page vs item twins** (repositories and controllers). Repositories:
save, saveTranslation, the revision API, deleteTranslation,
mergeTranslation, bodyOf, readBody / forgetDir / translationsOf /
newestRead are line-for-line twins (`ContentRepository.php:547-738,
1250-1460` vs `CollectionRepository.php:357-536, 648-789`). Controllers:
`revision()`, `revisionData()`, `saveRevision()`, `diffRows()`, review note
normalization (×4), `REVISION_NOTICES` (×2), version / conflict helpers,
delete flows (`PageController.php:1502-1843` vs
`CollectionController.php:311-775`).
→ Don't merge the repositories. Extract the pure parts:
`Support\Translation::mergeMeta()` / `::fields()`,
`Support\Fs::removeTree()` (exists; `ThumbService` and `UploadChunks` still
have their own),
`Support\ReviewNote::fromPost()`, `Service\RevisionWorkflow` (action switch,
stale / version checks, `revisionData()`) given closures per entity;
`REVISION_NOTICES` → `Support\Revision::NOTICES`. Coverage:
`RevisionAppTest`, `ContributorAppTest`, `EditConflictAppTest`, translation
tests.

**4. `src/Bootstrap.php` (2036 lines)**: `container()` is 1260 lines, of
which the Twig factory is ~460 (`:263-720`, ~45 functions / filters /
globals); routes ~180 (`:1459-1653`); console-shared statics `:1697-2036`.
→ Split mechanically, keeping public statics as facades:
(a) `src/Twig/SiteExtension.php` (core `AbstractExtension`, services
resolved lazily) — biggest win, makes the functions unit-testable;
(b) `Bootstrap/Routes.php`; (c) PHP-DI definition arrays by area;
(d) `Bootstrap/Factories.php` for `contentIndex()`, `searchIndex()`, …
(the console takes repositories and the PDO from the container). Keep the order of
`$container->set()` overrides (plugin `Registrar::service`, test
`config['container']`).

**5. Admin templates / JS.** Still copied between `pages/edit.twig` and
`collections/form.twig` (~80 lines): conflict notice (`edit.twig:63-72` /
`form.twig:53-61`), hidden `#revision-form` (`:357-363` / `:208-214`), delete
forms with `base_version` + csrf, dark-scheme detection +
`Station0Markdown.init` + paste options (`:496-512` / `:388-423`).
→ `_edit_conflict.twig`, a `csrf_inputs()` macro / `_hidden_post_form.twig`,
`_markdown_script.twig`. POST-with-CSRF in JS ×5: `station0.post` exists
only in `_plugin_panels.twig:20-31`; `paste.js:154-165`,
`image-field.js:199-206`, `pages/list.twig:873-887` have their own → move
`station0.post()` into `admin.js` and reuse (keep `upload.js` XHR).
Server logic mirrored in JS without a shared test: `Placeholders::fill()` ↔
`collections/form.twig:268-283` (move to `admin/assets/placeholders.js`
with one JSON case table read by both `PlaceholdersTest` and a
`tests/js/` test — `TODO/pages-computed-title.md` needs the same mirror);
`MarkdownFormat::TOOLS` / `FORMAT_TOOLS` ↔ `markdown-field.js:66-81` (a test
comparing the sets).

**6. Small controller helpers**: `csrfFields()` ×5, JSON writers ×5 with
different flags, `forbidden()` ×2, `labelFromName()` ×3, 429 answers in
`ProfileController.php:147, 191, 234, 270` without `Retry-After` (others
send it). Two writers pass an unchecked `json_encode()` result to
`write()` (`UploadController.php:195`, `PasteController.php:189`) — `false`
on invalid UTF-8 ⇒ TypeError under strict_types.
→ A trait `Controller\Admin\Responds` (`json()` with
`JSON_INVALID_UTF8_SUBSTITUTE` + `private, no-store`, `forbidden()`,
`csrfFields()`, `tooMany($r, $retry)`), `Slug::label()`. At least fix the
two `json_encode` calls and the missing `Retry-After` when touching those
files.

## Why it matters / why deferred
No confirmed bug beyond those split out; each copy costs double work on the
next change and lets the twins drift (they already have). Large, mostly
mechanical refactors — best done when the area is next touched.

## Proposed fix
As listed per part; one PR per part.

## Done when
Each part merged with the suite green and the listed tests added; delete
the part from this file when done, the file when all are done.
