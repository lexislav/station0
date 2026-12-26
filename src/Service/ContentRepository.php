<?php

declare(strict_types=1);

namespace Station0\Service;

use Psr\Log\LoggerInterface;
use Station0\Support\AtomicFile;
use Station0\Support\BlockMerge;
use Station0\Support\FrontMatter;
use Station0\Support\Fs;
use Station0\Support\PageOrder;
use Station0\Support\Revision;
use Station0\Support\Slug;
use Station0\Support\TextState;
use Station0\Support\Visibility;

/**
 * Manages hierarchical flat-file content stored as .txt files.
 *
 * File format (Kirby-style front matter):
 *   Title: My Page
 *   Metatitle: SEO title (optional, falls back to Title)
 *   Template: article (optional – also derivable from filename)
 *   Status: published        (draft | published | archived; legacy `Published: true|false`)
 *   PublishAt: 2026-05-12 08:00   (optional: scheduled until then)
 *   ExpireAt: 2026-06-30 23:59    (optional: expired / 410 from then on)
 *   Listing: nav-hidden      (optional: listed | nav-hidden | unlisted)
 *   Cascade: false           (optional: when not live, hide only this page, not its subpages)
 *   Author: lexislav
 *   Updated: 2026-04-20 21:00:00
 *   ---
 *
 *   Body in **Markdown**.
 *
 * Directory structure:
 *   content/pages/
 *     page.txt               → URL: /         (root page, named after template)
 *     about/
 *       page.txt             → URL: /about
 *       team/
 *         page.txt           → URL: /about/team
 *     blog/
 *       article.txt          → URL: /blog      (different template)
 *       first-post/
 *         article.txt        → URL: /blog/first-post
 *
 * Slug  = directory name (never stored in the file)
 * Template = filename without .txt (authoritative; front-matter Template: is kept for readability)
 *
 * A directory should hold one content file. When it holds several `*.txt`
 * (e.g. a stray upload), ContentIndex picks the one named after a template.
 *
 * Translations (multilingual sites, see Languages): `page.en.txt` next to
 * `page.txt` holds the English version of the page's text. It is never a
 * content file of its own; buildPage() merges it over the default file for
 * the repository's language — translated keys win, the rest falls back,
 * SHARED_KEYS (structure) always come from the default file.
 */
final class ContentRepository
{
    /** Front-matter keys mapped to Page properties (everything else lands in Page::$extra). */
    public const RESERVED_KEYS = [
        'title', 'metatitle', 'published', 'publishedat', 'author', 'updated', 'template', 'sort',
        'allowedchildtemplates', 'group', 'status', 'publishat', 'expireat', 'listing', 'cascade',
        'childorder', 'createdby', 'reviewnote', 'newlabel',
    ];

    /**
     * Keys that describe the page's place in the tree, not its text: always
     * read from the default-language file, never from a translation.
     */
    public const SHARED_KEYS = [
        'template', 'sort', 'allowedchildtemplates', 'group', 'listing', 'cascade', 'access',
        'childorder', 'roles', 'createdby', 'newlabel',
    ];

    /**
     * Bodies read this request (file ⇒ body), shared with the in() views.
     * Front matter comes from the ContentIndex; a body only when a page's
     * $body is used.
     *
     * @var array<string, string>
     */
    private array $bodies = [];

    /** Collation locale when the site is not multilingual; see setCollation(). */
    private string $collation = '';

    /** @var (\Closure(Page): ?int)|null file mtime from the index, the last date fallback */
    private ?\Closure $mtimeOf = null;

    /**
     * Content files and listed folders read this request (newestRead()),
     * shared with the in() views.
     *
     * @var array<string, true>
     */
    private array $readPaths = [];

    /**
     * Children per "<lang>\0<locale>\0<dir>\0<order>": `all` (every state,
     * ordered) and per filter [kept, valid until], shared with the in()
     * views; valid while the index's pagesGeneration() equals
     * $childGeneration[0] — any page write through a repository drops it.
     * children() / records() hand out clones.
     *
     * @var array<string, array<string, mixed>>
     */
    private array $childCache = [];

    /** @var array{0: int} boxed, so the in() views share it by reference */
    private array $childGeneration = [-1];

    private ContentIndex $index;

    /** Fixed language of this instance (see in()); null = the request's current language. */
    private ?string $lang = null;

    /** Untranslated pages serve the default text even in '404' fallback mode (admin editing). */
    private bool $forceFallback = false;

    /** @var array<string, self> */
    private array $languageViews = [];

    /**
     * Translated slugs per directory and language: "<lang>\0<dir>" ⇒
     * [translated slug ⇒ folder name]. Shared with the in() views; cleared on
     * every write (a sibling set or a slug may have changed).
     *
     * @var array<string, array<string, string>>
     */
    private array $slugMaps = [];

    /**
     * @param ?string $templatesDir site templates; lets the index tell the
     *                              content file (`<template>.txt`) from other `.txt` files
     */
    public function __construct(
        private readonly string $pagesDir,
        private readonly ?string $templatesDir = null,
        private readonly ?LoggerInterface $logger = null,
        private readonly ?Languages $languages = null,
        /**
         * Page fields of a template that are shared across languages
         * (`translate: false`), lower-cased; never read from a translation.
         *
         * @var (\Closure(string): list<string>)|null
         */
        private readonly ?\Closure $sharedFields = null,
        /**
         * Normalized schema fields of a block type, for block fields shared
         * across languages (`translate: false`, see BlockMerge).
         *
         * @var (\Closure(string): list<array<string, mixed>>)|null
         */
        private readonly ?\Closure $blockFields = null,
        /** Shared compiled index (Bootstrap); null = an in-memory one for this repository. */
        ?ContentIndex $index = null,
        /** Previous versions (0.61); null = none kept. Shared with the in() views. */
        private readonly ?ContentHistory $history = null,
    ) {
        if (!is_dir($this->pagesDir)) {
            @mkdir($this->pagesDir, 0775, true);
        }
        $this->index = $index ?? new ContentIndex($this->pagesDir, null, $this->languages, $this->templatesDir, $this->logger);
    }

    /** The index this repository reads its structure and front matter from. */
    public function index(): ContentIndex
    {
        return $this->index;
    }

    /** Previous versions of the pages; null when this repository keeps none. */
    public function history(): ?ContentHistory
    {
        return $this->history;
    }

    /**
     * Do two raw files of $page in its language say the same? Compared is
     * what a restore brings back (title, metatitle, fields, body) — not the
     * status, dates, slug or structure. A translation is compared with the
     * default text under it, as it is shown.
     */
    private function sameText(Page $page, string $lang, string $a, string $b): bool
    {
        $ignore  = [...array_diff(self::RESERVED_KEYS, ['title', 'metatitle']), ...self::SHARED_KEYS, 'slug', ...Revision::KEYS];
        [$ma, $ba] = FrontMatter::parse($a);
        [$mb, $bb] = FrontMatter::parse($b);
        if ($lang !== '') {
            $ignore = [...$ignore, ...$this->sharedFieldsOf($page->template)];
            [$meta, $body] = FrontMatter::parse((string) @file_get_contents($page->filePath));
            $merge = fn (string $t): string => trim($t) === '' ? $body
                : ($this->blockFields !== null ? BlockMerge::mergeBody($body, $t, $this->blockFields) : $t);
            [$ma, $ba, $mb, $bb] = [$ma + $meta, $merge($ba), $mb + $meta, $merge($bb)];
        }
        return TextState::same($ma, $ba, $mb, $bb, $ignore);
    }

    // ─────────────────── Languages ───────────────────

    /**
     * This repository in a fixed language ('' = the default one). With
     * $withFallback, pages without a translation are returned with the
     * default text (Page::$translated false) instead of being left out —
     * what the admin edits. Not multilingual ⇒ $this.
     */
    public function in(string $lang, bool $withFallback = false): self
    {
        if ($this->languages === null || !$this->languages->enabled()) {
            return $this;
        }
        $lang = $this->languages->has($lang) ? $lang : $this->languages->default();
        $key  = $lang . ($withFallback ? '+' : '');
        if (!isset($this->languageViews[$key])) {
            $view = clone $this;
            $view->lang          = $lang;
            $view->forceFallback = $withFallback;
            $view->languageViews = [];
            // One parse cache for every view: a write through any of them
            // (or the base) is seen by all.
            $view->bodies    = &$this->bodies;
            $view->readPaths = &$this->readPaths;
            $view->slugMaps  = &$this->slugMaps;
            $view->childCache      = &$this->childCache;
            $view->childGeneration = &$this->childGeneration;
            $this->languageViews[$key] = $view;
        }
        return $this->languageViews[$key];
    }

    /** Language this repository reads in; '' when the site is not multilingual. */
    public function language(): string
    {
        if ($this->languages === null || !$this->languages->enabled()) {
            return '';
        }
        return $this->lang ?? $this->languages->current();
    }

    /** True when reading a non-default language. */
    private function translating(): bool
    {
        $lang = $this->language();
        return $lang !== '' && !$this->languages->isDefault($lang);
    }

    /** Untranslated pages are left out (404, not listed) in this language. */
    private function hidesUntranslated(): bool
    {
        return $this->translating() && !$this->forceFallback
            && $this->languages->fallback() === Languages::FALLBACK_404;
    }

    // ─────────────────── Public API ───────────────────

    /**
     * Find a page by its URL path (e.g. "/about/team").
     */
    public function find(string $urlPath): ?Page
    {
        $urlPath = $this->normalizePath($urlPath);

        if ($urlPath === '/') {
            $root = $this->findRoot($this->pagesDir, '/');
            return $root !== null && $this->hidesUntranslated() && !$root->translated ? null : $root;
        }

        $segments = array_values(array_filter(explode('/', $urlPath)));
        foreach ($segments as $segment) {
            // Segments become directory names: `.` / `..` (Slim URL-decodes
            // `%2e%2e`), backslashes and control bytes must never reach the
            // filesystem, or a lookup — and delete() — escapes the pages tree.
            if ($segment === '.' || $segment === '..' || str_contains($segment, '\\')
                || preg_match('/[\x00-\x1F]/', $segment)) {
                return null;
            }
        }
        $page = $this->findBySegments($this->pagesDir, $segments, '');
        return $page !== null && $this->hidesUntranslated() && !$page->translated ? null : $page;
    }

    /**
     * The folder path ($urlPath, the page's identity) of a public path in this
     * repository's language: segment by segment a translated slug wins, else
     * the folder of that name. `/about-us/team` ⇒ `/o-nas/team` in English.
     * Null when no page answers. In the default language every path is its
     * own folder path.
     *
     * The result can be a different public path than asked for (the folder
     * slug of a page that has a translated one) — PageController redirects
     * such requests to Page::$publicPath.
     */
    public function resolvePublicPath(string $publicPath): ?string
    {
        $publicPath = $this->normalizePath($publicPath);
        if (!$this->translating() || $publicPath === '/') {
            return $publicPath;
        }
        $dir    = rtrim($this->pagesDir, '/');
        $folder = '';
        foreach (array_values(array_filter(explode('/', $publicPath), 'strlen')) as $segment) {
            if ($segment === '.' || $segment === '..' || str_contains($segment, '\\')
                || preg_match('/[\x00-\x1F]/', $segment)) {
                return null;
            }
            $name = $this->slugMap($dir)[$segment] ?? $segment;
            if ($this->findFileBySlug($dir, $name) === null) {
                return null;
            }
            $dir    .= '/' . $name;
            $folder .= '/' . $name;
        }
        return $folder === '' ? '/' : $folder;
    }

    /**
     * Public path (unprefixed, translated slugs) of the folder path $urlPath
     * in this language. Segment by segment: a folder whose translation has a
     * `Slug:` gets it, every other segment is kept. So a page without a
     * translation, or a path that is no page at all (`/blog/categories`,
     * `/contact/send`), still gets its ancestors' slugs (`/clanky-co/categories`).
     */
    public function publicPathOf(string $urlPath): string
    {
        $urlPath = $this->normalizePath($urlPath);
        if (!$this->translating() || $urlPath === '/') {
            return $urlPath;
        }
        $dir    = rtrim($this->pagesDir, '/');
        $public = '';
        foreach (array_values(array_filter(explode('/', $urlPath), 'strlen')) as $segment) {
            $safe = $dir !== '' && $segment !== '.' && $segment !== '..'
                && !str_contains($segment, '\\') && !preg_match('/[\x00-\x1F]/', $segment);
            $slug = $safe ? array_search($segment, $this->slugMap($dir), true) : false;
            $public .= '/' . ($slug !== false ? $slug : $segment);
            // Below a segment that is no folder nothing can be translated.
            $dir = $safe && is_dir($dir . '/' . $segment) ? $dir . '/' . $segment : '';
        }
        return $public === '' ? '/' : $public;
    }

    /**
     * Whether $slug is free as a translated slug of the page at $urlPath in
     * this language: no sibling folder (other than the page's own) and no
     * sibling's translated slug uses it. A top-level slug may not be a
     * language code either (the prefix would shadow it).
     */
    public function translatedSlugAvailable(Page $page, string $slug): bool
    {
        if ($page->urlPath === '/' || !$this->translating()) {
            return false;
        }
        $parentDir = dirname(rtrim(dirname($page->filePath), '/'));
        $own       = $page->slug;
        if ($slug !== $own && $this->findFileBySlug($parentDir, $slug) !== null) {
            return false;
        }
        if (($this->slugMap($parentDir)[$slug] ?? $own) !== $own) {
            return false;
        }
        return !(rtrim($parentDir, '/') === rtrim($this->pagesDir, '/') && $this->languages->has($slug));
    }

    /**
     * Return ALL pages as a flat list, depth-first in sibling sort order.
     * $includeUnpublished = false keeps only live pages (own state live and
     * every ancestor live — see Page::isLive()).
     *
     * @return list<Page>
     */
    public function all(bool $includeUnpublished = true): array
    {
        $pages = $this->scanDir($this->pagesDir, '', true);

        // An untranslated page does not exist in this language ('404' mode);
        // its translated sub-pages still do.
        if ($this->hidesUntranslated()) {
            $pages = array_values(array_filter($pages, fn (Page $p) => $p->translated));
        }

        if (!$includeUnpublished) {
            $pages = array_values(array_filter($pages, fn (Page $p) => $p->isLive()));
        }

        return $pages;
    }

    /**
     * Live direct children of $parentUrl, in the parent's ChildOrder (or
     * $order, a PageOrder mode, when given) — a content listing: nav-hidden
     * pages are included, unlisted ones only on request.
     *
     * @return list<Page>
     */
    public function children(string $parentUrl, bool $includeUnlisted = false, ?string $order = null): array
    {
        return self::copies(...$this->directChildren($parentUrl, $includeUnlisted ? 'c1' : 'c0', $order));
    }

    /**
     * children() without the copies: the memoized instances, shared by
     * every call until the next page write or scheduled transition.
     * Read-only — ContentQuery filters these and copies only the slice it
     * returns.
     *
     * @internal
     * @return list<Page>
     */
    public function sharedChildren(string $parentUrl, bool $includeUnlisted = false, ?string $order = null): array
    {
        return $this->directChildren($parentUrl, $includeUnlisted ? 'c1' : 'c0', $order)[0];
    }

    /**
     * Every direct child of $parentUrl in any state (drafts, scheduled,
     * archived…, unlisted too), in the parent's ChildOrder or $order — the
     * admin's stream records. Built from the index: no content file is read.
     *
     * @return list<Page>
     */
    public function records(string $parentUrl, ?string $order = null): array
    {
        return self::copies(...$this->directChildren($parentUrl, 'r', $order));
    }

    /**
     * Copies of memoized pages with this call's parent chain — callers may
     * change what they get.
     *
     * @param list<Page> $pages
     * @return list<Page>
     */
    private static function copies(array $pages, ?Page $parent): array
    {
        $out = [];
        foreach ($pages as $cached) {
            $page = clone $cached;
            $page->parent = $parent;
            $out[] = $page;
        }
        return $out;
    }

    /**
     * The children of $parentUrl through a filter — 'c0' / 'c1' live
     * (listed / with unlisted), 'r' every state — and the parent built for
     * this call. Both the ordered children (every state) and the filtered
     * list are memoized: the first until the index's pagesGeneration()
     * changes (any page write), the second also only until the next
     * PublishAt / ExpireAt of a child or an ancestor.
     *
     * @return array{0: list<Page>, 1: ?Page}
     */
    private function directChildren(string $parentUrl, string $filter, ?string $order): array
    {
        $parentUrl = $this->normalizePath($parentUrl);
        if ($parentUrl === '/') {
            $parent = null;
            $dir    = rtrim($this->pagesDir, '/');
        } else {
            $segments = array_values(array_filter(explode('/', $parentUrl), 'strlen'));
            foreach ($segments as $segment) {
                if ($segment === '.' || $segment === '..' || str_contains($segment, '\\')
                    || preg_match('/[\x00-\x1F]/', $segment)) {
                    return [[], null];
                }
            }
            // The parent itself may be untranslated ('404' mode) — its translated children still count.
            $parent = $this->findBySegments($this->pagesDir, $segments, '');
            if ($parent === null) {
                return [[], null];
            }
            $dir = dirname($parent->filePath);
        }
        $this->readPaths[$dir] = true;

        $order = PageOrder::normalize($order);
        $generation = $this->index->pagesGeneration();
        if ($this->childGeneration[0] !== $generation) {
            $this->childCache         = [];
            $this->childGeneration[0] = $generation;
        }
        $key = $this->language() . "\0" . $this->collationLocale() . "\0" . $dir . "\0" . ($order ?? '');
        if (!isset($this->childCache[$key])) {
            $all = $this->siblings($dir, $parentUrl === '/' ? '' : $parentUrl, $parent);
            if ($order !== null && $order !== $this->childOrderOfDir($dir)) {
                // A total order (ties: title, then slug), so sorting before
                // the listing filters gives the same list as after them.
                $all = PageOrder::sort($all, $order, $this->collationLocale(), $this->mtimeOf);
            }
            $this->childCache[$key] = ['all' => $all];
        }

        $hides = $this->hidesUntranslated();
        $fkey  = $filter . ($hides ? 'h' : '');
        $now   = time();
        $memo  = $this->childCache[$key][$fkey] ?? null;
        if ($memo === null || $now >= $memo[1]) {
            $kept  = [];
            $until = PHP_INT_MAX;
            foreach ($this->childCache[$key]['all'] as $page) {
                $page->parent = $parent; // this call's chain for the state checks
                if ($hides && !$page->translated) {
                    continue;
                }
                if ($filter !== 'r') {
                    $until = self::nextTransition($page, $now, $until);
                    if (!$page->isLive($now) || ($filter === 'c0' && !$page->isListed())) {
                        continue;
                    }
                }
                $kept[] = $page;
            }
            for ($a = $parent; $a !== null && $filter !== 'r'; $a = $a->parent) {
                $until = self::nextTransition($a, $now, $until);
            }
            $memo = $this->childCache[$key][$fkey] = [$kept, $until];
        }
        return [$memo[0], $parent];
    }

    /** The earlier of $until and $page's next PublishAt / ExpireAt after $now. */
    private static function nextTransition(Page $page, int $now, int $until): int
    {
        foreach ([$page->publishTime(), $page->expireTime()] as $t) {
            if ($t !== null && $t > $now && $t < $until) {
                $until = $t;
            }
        }
        return $until;
    }

    /**
     * Modification time the index knows for $page's content file (no stat).
     */
    public function indexedMtime(Page $page): ?int
    {
        return $page->filePath !== '' ? $this->index->mtimeOf($page->filePath) : null;
    }

    /**
     * $pages in the PageOrder $mode (date-desc, title-asc, custom…) with this
     * repository's collation locale and the index's mtime fallback — the
     * same order child_pages() uses (ContentQuery `sort: 'date-desc'`).
     *
     * @param list<Page> $pages
     * @return list<Page>
     */
    public function orderPages(array $pages, string $mode): array
    {
        $this->mtimeOf ??= fn (Page $p): ?int => $this->index->mtimeOf($p->filePath);
        return PageOrder::sort($pages, $mode, $this->collationLocale(), $this->mtimeOf);
    }

    /** The order mode of $parentUrl's children ('/' = the top level). */
    public function childOrderOf(string $parentUrl): string
    {
        return $this->childOrderOfDir(rtrim($this->childrenDirForUrl($this->normalizePath($parentUrl)), '/'));
    }

    /**
     * Live direct children of $parentUrl that belong in navigation
     * (Listing: listed).
     *
     * @return list<Page>
     */
    public function navChildren(string $parentUrl = '/', ?string $order = null): array
    {
        return array_values(array_filter($this->children($parentUrl, false, $order), fn (Page $p): bool => $p->inNav()));
    }

    /**
     * Save a page. Pass $targetFilePath when creating a new file.
     * For updates, $page->filePath is used.
     *
     * @throws \RuntimeException when it cannot be written (full disk, permissions); the stored file is unchanged
     */
    public function save(Page $page, ?string $targetFilePath = null): void
    {
        // A page read in another language saves its translation file only.
        if ($page->lang !== '' && $this->languages !== null && !$this->languages->isDefault($page->lang)) {
            $this->saveTranslation($page);
            return;
        }

        $page->updated = date('Y-m-d H:i:s');
        $filePath = $targetFilePath ?? $page->filePath;

        if (!$filePath) {
            throw new \RuntimeException('No filePath for save.');
        }

        $raw    = $this->serialize($page);
        $before = $this->history?->snapshot($filePath);
        AtomicFile::write($filePath, $raw);

        unset($this->bodies[$filePath]);
        $this->slugMaps = [];
        $this->index->pagesChanged(dirname($filePath));
        $this->history?->saved($filePath, '', $before, $raw, fn (string $a, string $b): bool => $this->sameText($page, '', $a, $b));
    }

    /**
     * Write the page's text in its language ($page->lang) to the translation
     * file next to its content file: title, metatitle, visibility (status +
     * dates), body and the translatable page fields. Structure (SHARED_KEYS)
     * and `translate: false` fields stay in the default file.
     */
    public function saveTranslation(Page $page): void
    {
        if ($page->filePath === '' || $page->lang === '' || $this->languages === null
            || $this->languages->isDefault($page->lang)) {
            throw new \RuntimeException('Not a translation.');
        }
        $page->updated = date('Y-m-d H:i:s');
        $file = Languages::translationFile($page->filePath, $page->lang);

        $shared = array_flip([...self::SHARED_KEYS, ...$this->sharedFieldsOf($page->template)]);
        $fields = [
            'Title'       => $page->title,
            'Slug'        => $page->translatedSlug,
            'Metatitle'   => $page->metatitle,
            'Status'      => $page->status,
            'Published'   => $page->isPublished() ? 'true' : 'false',
            'PublishAt'   => $page->publishAt,
            'ExpireAt'    => $page->expireAt,
            'PublishedAt' => $page->publishedAt,
            'Author'      => $page->author,
            'Updated'     => $page->updated,
            'ReviewNote'  => $page->reviewNote,
        ];
        foreach ($page->extra as $k => $v) {
            if (!isset($shared[strtolower((string) $k)])) {
                $fields[ucfirst((string) $k)] = $v;
            }
        }

        // Shared block fields stay in the default file (see BlockMerge).
        $body = $page->body;
        if ($this->blockFields !== null) {
            $body = BlockMerge::stripBody($this->readBody($page->filePath), $body, $this->blockFields);
        }

        $raw    = FrontMatter::serialize($fields, $body);
        $before = $this->history?->snapshot($file);
        AtomicFile::write($file, $raw);
        unset($this->bodies[$file]);
        $this->slugMaps = [];
        $this->index->pagesChanged(dirname($page->filePath));
        $this->history?->saved($page->filePath, $page->lang, $before, $raw,
            fn (string $a, string $b): bool => $this->sameText($page, $page->lang, $a, $b));

        $page->translationFile = $file;
        $page->publicPath      = $this->publicPathFor($page->parent, $page->translatedSlug ?? $page->slug);
        $page->translated      = true;
        if (!in_array($page->lang, $page->translations, true)) {
            $page->translations[] = $page->lang;
        }
    }

    // ─────────────────── Pending revisions (0.57, Support\Revision) ───────────────────

    /** The language $page was read in when it is a translation, else ''. */
    private function translationLang(Page $page): string
    {
        return $page->lang !== '' && $this->languages !== null && !$this->languages->isDefault($page->lang) ? $page->lang : '';
    }

    /** Where the revision of $page in its language is kept (`page.pending[.en].txt`). */
    public function revisionFile(Page $page): string
    {
        return Revision::fileFor($page->filePath, $this->translationLang($page));
    }

    /** The stored revision of $page in its language (see Revision::read()); null when none. */
    public function revision(Page $page): ?array
    {
        return $page->filePath === '' ? null : Revision::read($this->revisionFile($page));
    }

    /**
     * Store the text of $page (as the form left it) as its revision: title,
     * metatitle, page fields (no structure keys; a translation also without
     * `translate: false` fields) and body. Nothing live changes.
     */
    public function saveRevision(Page $page, string $state, ?int $by, string $base, ?string $note = null): void
    {
        if ($page->filePath === '' || !is_file($page->filePath)) {
            throw new \RuntimeException('No live page to revise.');
        }
        $shared = $this->revisionSharedKeys($page);
        $fields = ['Title' => $page->title, 'Metatitle' => $page->metatitle];
        foreach ($page->extra as $k => $v) {
            if (!isset($shared[strtolower((string) $k)])) {
                $fields[ucfirst((string) $k)] = $v;
            }
        }
        Revision::write($this->revisionFile($page), $state, $by, $base, $note, $fields, $page->body);
    }

    /**
     * The live $page with its revision laid over it (title, metatitle,
     * fields, body); structure, visibility and shared keys stay live.
     * Null when there is no revision. Saving the result publishes it.
     */
    public function withRevision(Page $page, ?array $revision = null): ?Page
    {
        $revision ??= $this->revision($page);
        if ($revision === null) {
            return null;
        }
        $meta   = $revision['meta'];
        $shared = $this->revisionSharedKeys($page);
        $copy   = clone $page;
        $title  = trim((string) (is_scalar($meta['title'] ?? null) ? $meta['title'] : ''));
        $copy->title     = $title !== '' ? $title : $page->title;
        $copy->metatitle = isset($meta['metatitle']) && is_scalar($meta['metatitle']) && trim((string) $meta['metatitle']) !== ''
            ? trim((string) $meta['metatitle']) : null;
        $extra = [];
        foreach ($meta as $key => $value) {
            $key = (string) $key;
            if (!isset($shared[$key]) && $key !== 'slug' && !in_array($key, self::RESERVED_KEYS, true)
                && !in_array($key, Revision::KEYS, true)) {
                $extra[$key] = $value;
            }
        }
        foreach ($page->extra as $key => $value) {
            if (isset($shared[strtolower((string) $key)])) {
                $extra[$key] = $value;
            }
        }
        $copy->extra = $extra;
        $copy->body  = $revision['body'];
        return $copy;
    }

    /**
     * $page (live, in its language) with the text of a stored version laid
     * over it: title, metatitle, fields, body. Status, dates, slug,
     * structure and shared fields stay as they are now. A version of a
     * translation is shown over today's default text, like the file itself
     * was; one of a deleted translation comes back as a draft.
     *
     * @param array{meta: array<string, mixed>, body: string} $version ContentHistory::version()
     */
    public function withVersion(Page $page, array $version): Page
    {
        ['meta' => $meta, 'body' => $body] = $version;
        if ($this->translationLang($page) !== '') {
            [$default, $defaultBody] = FrontMatter::parse((string) @file_get_contents($page->filePath));
            $meta += $default;
            $body  = trim($body) === '' ? $defaultBody
                : ($this->blockFields !== null ? BlockMerge::mergeBody($defaultBody, $body, $this->blockFields) : $body);
        }
        $copy = $this->withRevision($page, ['meta' => $meta, 'body' => $body]);
        if (!$page->translated) {
            $copy->status = Visibility::DRAFT;
            $copy->publishAt = $copy->expireAt = $copy->publishedAt = $copy->translatedSlug = $copy->reviewNote = null;
        }
        return $copy;
    }

    /** Remove the revision of $page in its language. True when a file was deleted. */
    public function deleteRevision(Page $page): bool
    {
        return $page->filePath !== '' && Revision::delete($this->revisionFile($page));
    }

    /** @return array<string, true> keys a revision never carries: structure, and a translation's shared fields */
    private function revisionSharedKeys(Page $page): array
    {
        $keys = self::SHARED_KEYS;
        if ($this->translationLang($page) !== '') {
            $keys = [...$keys, ...$this->sharedFieldsOf($page->template)];
        }
        return array_fill_keys($keys, true);
    }

    /** Remove one translation of a page. True when a file was deleted. */
    public function deleteTranslation(Page $page, string $lang): bool
    {
        if ($page->filePath === '' || $this->languages === null || !$this->languages->has($lang)
            || $this->languages->isDefault($lang)) {
            return false;
        }
        $file = Languages::translationFile($page->filePath, $lang);
        unset($this->bodies[$file]);
        $this->slugMaps = [];
        $before  = $this->history?->snapshot($file);
        $deleted = is_file($file) && @unlink($file);
        if ($deleted) {
            $this->history?->saved($page->filePath, $lang, $before, null, static fn (): bool => false);
            // A pending revision (0.57) of the deleted text goes with it.
            Revision::delete(Revision::fileFor($page->filePath, $lang));
        }
        $this->index->pagesChanged(dirname($page->filePath));
        return $deleted;
    }

    /**
     * May rename() give $page the slug $slug: its own, or no folder of that
     * name next to it (the check rename() makes itself)?
     */
    public function slugAvailable(Page $page, string $slug): bool
    {
        $slug = Slug::sanitize($slug);
        return $slug === '' || $slug === $page->slug || $page->filePath === ''
            || !is_dir(dirname($page->filePath, 2) . '/' . $slug);
    }

    /**
     * Rename a page's slug — renames its directory; children travel with it.
     * Mutates $page (slug, urlPath, filePath, childrenDir). No-op when the
     * sanitized new slug equals the current one. Throws on root page or
     * sibling collision.
     */
    public function rename(Page $page, string $newSlug): void
    {
        if ($page->slug === '' || $page->urlPath === '/') {
            throw new \RuntimeException('Cannot rename the root page.');
        }

        $newSlug = Slug::sanitize($newSlug);
        if ($newSlug === '' || $newSlug === $page->slug) {
            return;
        }

        $oldDir    = dirname($page->filePath);
        $parentDir = dirname($oldDir);
        $newDir    = $parentDir . '/' . $newSlug;

        if (!$this->slugAvailable($page, $newSlug)) {
            throw new \RuntimeException("A page with slug '{$newSlug}' already exists here.");
        }

        if (!@rename($oldDir, $newDir)) {
            throw new \RuntimeException("Failed to rename page directory.");
        }

        $page->slug        = $newSlug;
        $page->filePath    = $newDir . '/' . basename($page->filePath);
        $page->translationFile = $page->translationFile !== null ? $newDir . '/' . basename($page->translationFile) : null;
        $page->childrenDir = $newDir . '/';
        $page->urlPath     = rtrim(dirname($page->urlPath), '/') . '/' . $newSlug;
        $page->publicPath  = $this->translating() ? $page->publicPath : $page->urlPath;

        $this->forgetDir($oldDir);
        $this->index->pagesChanged($oldDir);
        $this->index->pagesChanged($newDir);
        $this->history?->moved($oldDir, $newDir);
    }

    /**
     * Move a page under a new parent (by parent URL path). Children travel with it.
     * No-op when the new parent is the page's current parent. Throws on root page,
     * cycle (moving under self/descendant), or slug collision in the target.
     */
    public function move(Page $page, string $newParentUrl): void
    {
        if ($page->slug === '' || $page->urlPath === '/') {
            throw new \RuntimeException('Cannot move the root page.');
        }

        $newParentUrl = $this->normalizePath($newParentUrl);
        $currentParentUrl = rtrim(dirname($page->urlPath), '/');
        if ($currentParentUrl === '') {
            $currentParentUrl = '/';
        }
        if ($newParentUrl === $currentParentUrl) {
            return;
        }

        // Prevent moving a page under itself or any of its descendants.
        if ($newParentUrl === $page->urlPath
            || str_starts_with($newParentUrl . '/', $page->urlPath . '/')) {
            throw new \RuntimeException('Cannot move a page under itself or its descendants.');
        }

        $this->assertChildTemplateAllowed($newParentUrl, $page->template);

        $targetDir = $this->childrenDirForUrl($newParentUrl);
        @mkdir($targetDir, 0775, true);

        $oldDir = dirname($page->filePath);
        $newDir = rtrim($targetDir, '/') . '/' . $page->slug;

        if (is_dir($newDir)) {
            throw new \RuntimeException("A page with slug '{$page->slug}' already exists under '{$newParentUrl}'.");
        }

        if (!@rename($oldDir, $newDir)) {
            throw new \RuntimeException('Failed to move page directory.');
        }

        $page->filePath    = $newDir . '/' . basename($page->filePath);
        $page->translationFile = $page->translationFile !== null ? $newDir . '/' . basename($page->translationFile) : null;
        $page->childrenDir = $newDir . '/';
        $page->urlPath     = ($newParentUrl === '/' ? '' : $newParentUrl) . '/' . $page->slug;
        $page->publicPath  = $this->translating() ? $page->publicPath : $page->urlPath;

        $this->forgetDir($oldDir);
        $this->index->pagesChanged($oldDir);
        $this->index->pagesChanged($newDir);
        $this->history?->moved($oldDir, $newDir);
    }

    /**
     * Delete a page by URL path with its whole subtree: the folder goes with
     * its translations, files and every sub-page below it (a sub-page
     * without its parent would stay on disk, unreachable). The homepage
     * folder is the pages root: only its own files go. True on success.
     */
    public function delete(string $urlPath): bool
    {
        $page = $this->find($urlPath);
        if ($page === null || !$page->filePath) {
            return false;
        }

        $dir = dirname($page->filePath);
        $this->forgetDir($dir);
        if ($dir === rtrim($this->pagesDir, '/')) {
            $deleted = @unlink($page->filePath);
            $this->index->pagesChanged($dir);
            if ($deleted) {
                $this->history?->deleted($dir, false);
            }
            return $deleted;
        }

        $deleted = Fs::removeTree($dir);
        $this->index->pagesChanged($dir);
        if ($deleted) {
            $this->history?->deleted($dir);
        }

        return $deleted;
    }

    /**
     * Folder paths (URL form) of every sub-page below $urlPath, depth-first,
     * from the index (no content file read) — what delete() also removes.
     *
     * @return list<string>
     */
    public function subtreePaths(string|Page $page): array
    {
        $page = $page instanceof Page ? $page : $this->find($page);
        if ($page === null || !$page->filePath) {
            return [];
        }
        $out  = [];
        $walk = function (string $dir, string $url) use (&$walk, &$out): void {
            foreach ($this->index->pageChildDirs($dir) as $child) {
                $path  = ($url === '/' ? '' : $url) . '/' . basename($child);
                $out[] = $path;
                $walk($child, $path);
            }
        };
        $walk(dirname($page->filePath), $page->urlPath);
        return $out;
    }

    /**
     * Folders under the pages root that are no page (no `*.txt`) but hold
     * pages further down — unreachable on the site and in the admin (left by
     * deletes before 0.56, or by hand). Topmost such folders only, with the
     * number of content folders below each.
     *
     * @return list<array{path: string, dir: string, pages: int}>
     */
    public function orphans(): array
    {
        $root = rtrim($this->pagesDir, '/');
        $out  = [];
        $scan = function (string $dir) use (&$scan, &$out, $root): void {
            foreach (glob($dir . '/*', GLOB_ONLYDIR) ?: [] as $sub) {
                if (is_link($sub)) {
                    continue;
                }
                if (glob($sub . '/*.txt') ?: []) {
                    $scan($sub);
                    continue;
                }
                $pages = self::countContentDirs($sub);
                if ($pages > 0) {
                    $out[] = ['path' => substr($sub, strlen($root)), 'dir' => $sub, 'pages' => $pages];
                }
            }
        };
        $scan($root);
        return $out;
    }

    /** Remove an orphaned folder found by orphans() (path as it gives it). */
    public function deleteOrphan(string $path): bool
    {
        $root = rtrim($this->pagesDir, '/');
        $dir  = $root . '/' . trim($path, '/');
        $real = realpath($dir);
        if ($path === '' || trim($path, '/') === '' || $real === false || !str_starts_with($real, (realpath($root) ?: $root) . '/')
            || (glob($dir . '/*.txt') ?: [])) {
            return false;
        }
        $this->forgetDir($dir);
        $ok = Fs::removeTree($dir);
        $this->index->pagesChanged($dir);
        $this->history?->deleted($dir);
        return $ok;
    }

    private static function countContentDirs(string $dir): int
    {
        $n = 0;
        foreach (glob($dir . '/*', GLOB_ONLYDIR) ?: [] as $sub) {
            if (!is_link($sub)) {
                $n += (glob($sub . '/*.txt') ? 1 : 0) + self::countContentDirs($sub);
            }
        }
        return $n;
    }

    /** File modification time for a URL path (used for cache invalidation). */
    public function mtime(string $urlPath): int
    {
        $page = $this->find($urlPath);
        if (!$page || !$page->filePath || !is_file($page->filePath)) {
            return 0;
        }
        $mtime = (int) filemtime($page->filePath);
        if ($page->translationFile !== null && is_file($page->translationFile)) {
            $mtime = max($mtime, (int) filemtime($page->translationFile));
        }
        return $mtime;
    }

    /**
     * Return the directory where sub-pages of the given URL path should be placed.
     * E.g. for "/" returns content/pages/, for "/about" returns content/pages/about/.
     */
    public function childrenDirForUrl(string $urlPath): string
    {
        $urlPath = $this->normalizePath($urlPath);

        if ($urlPath === '/') {
            return rtrim($this->pagesDir, '/') . '/';
        }

        $parent = $this->find($urlPath);
        if ($parent === null) {
            return rtrim($this->pagesDir, '/') . '/';
        }

        return $parent->childrenDir;
    }

    /**
     * Returns the effective set of templates a child page may use under $parent.
     * Priority: explicit AllowedChildTemplates field → implicit rule (a "stream"
     * page restricts children to the same "stream" template) → unrestricted ([]).
     *
     * @return list<string>
     */
    public function effectiveAllowedChildTemplates(Page $parent): array
    {
        if (!empty($parent->allowedChildTemplates)) {
            return $parent->allowedChildTemplates;
        }
        if ($parent->template === 'stream') {
            return ['stream'];
        }
        return [];
    }

    /**
     * Templates that are dedicated child templates and should NOT appear in
     * the global template select.
     *
     * A template is "child-only" when:
     *   1. It is listed in at least one page's AllowedChildTemplates field.
     *   2. Every existing page that uses it as its own template is a
     *      sanctioned child — i.e. its parent explicitly allows that template
     *      via AllowedChildTemplates (or the implicit stream rule).
     *
     * This means a template already used under the correct parent (e.g. all
     * "gallery" pages under a "fotogalerie" parent) is still treated as
     * child-only, while a template used anywhere outside such a restriction
     * is kept in the global list.
     *
     * @return list<string>
     */
    public function childOnlyTemplates(): array
    {
        $pages = $this->all();

        // Build a URL → Page map and collect every template listed as a child template.
        $byUrl         = [];
        $listedAsChild = [];
        foreach ($pages as $page) {
            $byUrl[$page->urlPath] = $page;
            foreach ($page->allowedChildTemplates as $tpl) {
                $listedAsChild[$tpl] = true;
            }
        }

        if (empty($listedAsChild)) {
            return [];
        }

        // For each candidate template, check whether any page using it is
        // outside a sanctioned parent relationship.
        $usedOutsideRestriction = [];
        foreach ($pages as $page) {
            $tpl = $page->template;
            if (!isset($listedAsChild[$tpl])) {
                continue;
            }

            if ($page->urlPath === '/') {
                $usedOutsideRestriction[$tpl] = true;
                continue;
            }

            $parentUrl = rtrim(dirname($page->urlPath), '/') ?: '/';
            $parent    = $byUrl[$parentUrl] ?? null;

            if ($parent === null) {
                $usedOutsideRestriction[$tpl] = true;
                continue;
            }

            $allowed = $this->effectiveAllowedChildTemplates($parent);
            if (empty($allowed) || !in_array($tpl, $allowed, true)) {
                $usedOutsideRestriction[$tpl] = true;
            }
        }

        return array_values(array_filter(
            array_keys($listedAsChild),
            fn ($tpl) => !isset($usedOutsideRestriction[$tpl]),
        ));
    }

    /**
     * Whether a page under $parent (null = the root page) may use $template,
     * as far as child-only templates go: a child-only template is allowed only
     * where the parent's effective AllowedChildTemplates lists it, mirroring
     * the admin template select. Every other template passes here; a parent's
     * own restriction is enforced by assertChildTemplateAllowed().
     */
    public function templateAllowedUnder(?Page $parent, string $template): bool
    {
        if (!in_array($template, $this->childOnlyTemplates(), true)) {
            return true;
        }
        return $parent !== null
            && in_array($template, $this->effectiveAllowedChildTemplates($parent), true);
    }

    /**
     * Throws \RuntimeException if $childTemplate is not allowed under the
     * parent at $parentUrl. Empty/absent parent list = unrestricted.
     */
    public function assertChildTemplateAllowed(string $parentUrl, string $childTemplate): void
    {
        $parent = $this->find($parentUrl);
        if ($parent === null) {
            return;
        }

        $allowed = $this->effectiveAllowedChildTemplates($parent);
        if (empty($allowed)) {
            return;
        }

        if (!in_array($childTemplate, $allowed, true)) {
            throw new \RuntimeException(sprintf(
                "Template '%s' is not allowed under '%s'. Allowed: %s.",
                $childTemplate,
                $this->normalizePath($parentUrl),
                implode(', ', $allowed),
            ));
        }
    }

    // ─────────────────── Traversal ───────────────────

    /** Root page: the content file directly in $dir. */
    private function findRoot(string $dir, string $urlPath): ?Page
    {
        $file = $this->index->pageFile($dir);
        return $file !== null ? $this->buildPage($file, $urlPath) : null;
    }

    /**
     * Walks the path one segment at a time. Every ancestor is built too (from
     * the index), so the result carries its parent chain for visibility
     * inheritance.
     */
    private function findBySegments(string $dir, array $segments, string $currentUrl, ?Page $parent = null): ?Page
    {
        if (empty($segments)) {
            return null;
        }

        $segment = array_shift($segments);
        $file    = $this->findFileBySlug($dir, $segment);

        if ($file === null) {
            return null;
        }

        $urlPath = $currentUrl . '/' . $segment;
        $page    = $this->buildPage($file, $urlPath, $parent);

        if (empty($segments)) {
            return $page;
        }

        // Children live in the same directory as the content file (the slug directory)
        return $this->findBySegments(dirname($file), $segments, $urlPath, $page);
    }

    /**
     * The content file of the page $slug inside $dir (its own folder, the
     * file named after the template); null when there is no such page.
     */
    private function findFileBySlug(string $dir, string $slug): ?string
    {
        return $this->index->pageFile(rtrim($dir, '/') . '/' . $slug);
    }

    // ─────────────────── Recursive scan ───────────────────

    /**
     * @return Page[]
     */
    private function scanDir(string $dir, string $urlBase, bool $includeDirectTxt = false, ?Page $parent = null): array
    {
        $dir   = rtrim($dir, '/');
        $pages = [];

        if ($includeDirectTxt) {
            // Root page: a .txt file living directly in pagesDir
            $file = $this->index->pageFile($dir);
            if ($file !== null) {
                $pages[] = $this->buildPage($file, '/');
            }
        }

        foreach ($this->siblings($dir, $urlBase, $parent) as $page) {
            $pages[] = $page;
            array_push($pages, ...$this->scanDir(dirname($page->filePath), $page->urlPath, false, $page));
        }

        return $pages;
    }

    /**
     * The pages directly in $dir, in their parent's ChildOrder (PageOrder).
     *
     * @return list<Page>
     */
    private function siblings(string $dir, string $urlBase, ?Page $parent): array
    {
        $siblings = [];
        $this->mtimeOf ??= fn (Page $p): ?int => $this->index->mtimeOf($p->filePath);
        foreach ($this->index->pageChildDirs($dir) as $subDir) {
            $file = $this->index->pageFile($subDir);
            if ($file === null) {
                continue;
            }
            $siblings[] = $this->buildPage($file, rtrim($urlBase, '/') . '/' . basename($subDir), $parent);
        }

        return PageOrder::sort($siblings, $this->childOrderOfDir($dir), $this->collationLocale(), $this->mtimeOf);
    }

    /**
     * Order mode of the pages directly in $dir — from the front matter of the
     * page whose folder $dir is (the homepage for the top level), read from
     * the index (ChildOrder / AllowedChildTemplates are shared keys).
     */
    private function childOrderOfDir(string $dir): string
    {
        $file = $this->index->pageFile($dir);
        $meta = $file !== null ? $this->index->pageMeta($file) : [];
        return PageOrder::effective(
            $meta['childorder'] ?? null,
            $this->parseTemplateList((string) ($meta['allowedchildtemplates'] ?? '')) !== [],
        );
    }

    /** Locale titles are compared in: the language's `locale` (multilingual), else the configured one. */
    private function collationLocale(): string
    {
        $lang = $this->language();
        return $lang !== '' ? $this->languages->locale($lang) : $this->collation;
    }

    /** Collation locale for single-language sites (Bootstrap: `locale`, else `admin_locale`). */
    public function setCollation(string $locale): void
    {
        $this->collation = $locale;
    }

    // ─────────────────── Page builder ───────────────────

    /** @var array<string, int>|null RESERVED_KEYS as keys */
    private static ?array $reservedFlipped = null;

    private function buildPage(string $filePath, string $urlPath, ?Page $parent = null): Page
    {
        $meta = $this->index->pageMeta($filePath);
        $this->readPaths[$filePath] = true;

        $lang         = $this->language();
        $translated   = true;
        $translation  = null;
        $translations = $lang !== '' ? $this->translationsOf($filePath) : [];
        $translatedSlug = null;
        if ($this->translating()) {
            $translation = Languages::translationFile($filePath, $lang);
            $translated  = in_array($lang, $translations, true);
            if ($translated) {
                $this->readPaths[$translation] = true;
                [$meta, $translatedSlug] = $this->mergeTranslation($meta, $translation, (string) ($meta['template'] ?? basename($filePath, '.txt')));
            }
        }

        $fileDir  = dirname($filePath);
        $isRoot   = (rtrim($fileDir, '/') === rtrim($this->pagesDir, '/'));
        $slug     = $isRoot ? '' : basename($fileDir);
        $template = $meta['template'] ?? basename($filePath, '.txt');

        $page = new Page(
            slug:      $slug,
            title:     (string) ($meta['title'] ?? $slug),
            body:      '',
            metatitle: isset($meta['metatitle']) && $meta['metatitle'] !== '' ? $meta['metatitle'] : null,
            author:    $meta['author'] ?? null,
            updated:   $meta['updated'] ?? null,
            template:  $template,
            publishedAt: isset($meta['publishedat']) && $meta['publishedat'] !== '' ? $meta['publishedat'] : null,
            sort:      isset($meta['sort']) && $meta['sort'] !== '' ? (int) $meta['sort'] : null,
            allowedChildTemplates: $this->parseTemplateList((string) ($meta['allowedchildtemplates'] ?? '')),
            extra:     array_diff_key($meta, self::$reservedFlipped ??= array_flip(self::RESERVED_KEYS)),
            group:     isset($meta['group']) && is_string($meta['group']) && trim($meta['group']) !== '' ? trim($meta['group']) : null,
            status:    Visibility::statusFromMeta($meta),
            publishAt: Visibility::datetimeFromMeta($meta, 'publishat'),
            expireAt:  Visibility::datetimeFromMeta($meta, 'expireat'),
            listing:   Visibility::listingFromMeta($meta),
            cascade:   filter_var($meta['cascade'] ?? 'true', FILTER_VALIDATE_BOOLEAN),
        );
        $mergeFrom = $translated ? $translation : null;
        $page->createdBy  = self::userIdOf($meta['createdby'] ?? null);
        $page->reviewNote = isset($meta['reviewnote']) && is_scalar($meta['reviewnote']) && trim((string) $meta['reviewnote']) !== ''
            ? trim((string) $meta['reviewnote']) : null;
        $page->childOrder = isset($meta['childorder']) && is_string($meta['childorder']) && trim($meta['childorder']) !== ''
            ? trim($meta['childorder']) : null;
        $page->newLabel = $meta['newlabel'] ?? null;
        $page->deferBody(fn (): string => $this->bodyOf($filePath, $mergeFrom));
        $page->parent = $parent;

        $page->urlPath    = $urlPath ?: '/';
        $page->filePath   = $filePath;
        $page->lang         = $lang;
        $page->translated   = $translated;
        $page->translationFile = $translated ? $translation : null;
        $page->translations = $translations;
        $page->translatedSlug = $isRoot ? null : $translatedSlug;
        $page->publicPath   = $isRoot ? '/' : $this->publicPathFor($parent, $page->translatedSlug ?? $slug);
        $page->childrenDir = rtrim($fileDir, '/') . '/';

        return $page;
    }

    /**
     * Translation over the default front matter: its keys win except
     * SHARED_KEYS and `translate: false` fields. `Slug:` is not merged; it is
     * returned as the second element.
     *
     * @return array{array<string, mixed>, ?string}
     */
    private function mergeTranslation(array $meta, string $translationFile, string $template): array
    {
        $tMeta  = $this->index->pageMeta($translationFile);
        $shared = array_flip([...self::SHARED_KEYS, ...$this->sharedFieldsOf($template)]);
        $slug   = self::translatedSlugIn($tMeta);
        unset($tMeta['slug']);

        // Status and its legacy mirror travel together; a review note belongs
        // to the language it was written for.
        if (array_key_exists('status', $tMeta) || array_key_exists('published', $tMeta)) {
            unset($meta['status'], $meta['published']);
        }
        unset($meta['reviewnote']);
        foreach ($tMeta as $key => $value) {
            if (!isset($shared[$key])) {
                $meta[$key] = $value;
            }
        }
        return [$meta, $slug];
    }

    /**
     * Body of the page in $filePath; with $translationFile its body over the
     * default one (an empty translated body keeps the default, shared block
     * fields come from the default — see BlockMerge).
     */
    private function bodyOf(string $filePath, ?string $translationFile): string
    {
        $body = $this->readBody($filePath);
        if ($translationFile === null) {
            return $body;
        }
        $tBody = $this->readBody($translationFile);
        if (trim($tBody) === '') {
            return $body;
        }
        return $this->blockFields !== null ? BlockMerge::mergeBody($body, $tBody, $this->blockFields) : $tBody;
    }

    /** A translation's `Slug:`, sanitized; null when absent or empty. */
    private static function translatedSlugIn(array $meta): ?string
    {
        $slug = is_scalar($meta['slug'] ?? null) ? Slug::sanitize((string) $meta['slug']) : '';
        return $slug !== '' ? $slug : null;
    }

    /** Public path of a page with the (translated) slug $slug under $parent. */
    private function publicPathFor(?Page $parent, string $slug): string
    {
        return ($parent !== null ? rtrim($parent->publicPath, '/') : '') . '/' . $slug;
    }

    /**
     * Translated slug ⇒ folder name for the pages directly in $dir, in this
     * language. A slug two siblings claim goes to the first in folder order
     * (the admin refuses such a slug); a folder name never maps here.
     *
     * @return array<string, string>
     */
    private function slugMap(string $dir): array
    {
        $dir = rtrim($dir, '/');
        $key = $this->language() . "\0" . $dir;
        if (!isset($this->slugMaps[$key])) {
            $map  = [];
            $lang = $this->language();
            foreach ($this->index->pageChildDirs($dir) as $subDir) {
                $file = $this->index->pageFile($subDir);
                if ($file === null || !in_array($lang, $this->translationsOf($file), true)) {
                    continue;
                }
                $slug = self::translatedSlugIn($this->index->pageMeta(Languages::translationFile($file, $lang)));
                if ($slug !== null && $slug !== basename($subDir)) {
                    $map[$slug] ??= basename($subDir);
                }
            }
            $this->slugMaps[$key] = $map;
        }
        return $this->slugMaps[$key];
    }

    /** Drop bodies read from everything under $dir (renamed, moved, deleted). */
    private function forgetDir(string $dir): void
    {
        $this->slugMaps = [];
        foreach (array_keys($this->bodies) as $key) {
            if (str_starts_with((string) $key, $dir . '/')) {
                unset($this->bodies[$key]);
            }
        }
    }

    /** @return list<string> the default language + every language with a translation file */
    private function translationsOf(string $filePath): array
    {
        return [$this->languages->default(), ...$this->index->pageTranslations($filePath)];
    }

    /** @return list<string> lower-cased `translate: false` field names of $template */
    private function sharedFieldsOf(string $template): array
    {
        return $this->sharedFields !== null ? ($this->sharedFields)($template) : [];
    }

    // ─────────────────── Files ───────────────────

    /**
     * Newest modification time of the content this request has read so far:
     * every page file built, the folder holding its page folder (a sibling
     * added or removed changes that folder) and every folder listed by
     * children(). Feeds `Last-Modified` (PageCache) — what a rendered page
     * shows is what it read. Times come from the index (no stat when fresh).
     */
    public function newestRead(): int
    {
        $newest = 0;
        foreach (array_keys($this->readPaths) as $path) {
            $path = (string) $path;
            $newest = max($newest, $this->mtimeOfPath($path));
            if (str_ends_with($path, '.txt')) {
                $newest = max($newest, $this->mtimeOfPath(dirname($path, 2)));
            }
        }
        return $newest;
    }

    private function mtimeOfPath(string $path): int
    {
        return $this->index->mtimeOf($path) ?? (int) @filemtime($path);
    }

    /** Body of a content / translation file (memoized for the request). */
    private function readBody(string $filePath): string
    {
        if (!isset($this->bodies[$filePath])) {
            $raw = @file_get_contents($filePath);
            $this->bodies[$filePath] = $raw !== false ? FrontMatter::parse($raw)[1] : '';
        }
        return $this->bodies[$filePath];
    }

    // ─────────────────── Serialization ───────────────────

    private function serialize(Page $page): string
    {
        $fields = [
            'Title'     => $page->title,
            // Slug is not stored – it is always the directory name
            'Metatitle' => $page->metatitle,
            // Template is not stored for 'page' – it is derivable from the filename
            'Template'  => ($page->template !== 'page') ? $page->template : null,
            'Status'      => $page->status,
            // Mirror of Status for pre-0.9 readers: a downgrade never exposes drafts.
            'Published'   => $page->isPublished() ? 'true' : 'false',
            'PublishAt'   => $page->publishAt,
            'ExpireAt'    => $page->expireAt,
            'PublishedAt' => $page->publishedAt,
            'Listing'     => $page->listing !== Visibility::LISTED ? $page->listing : null,
            'Cascade'     => $page->cascade ? null : 'false',
            'Author'      => $page->author,
            'Updated'     => $page->updated,
            'Sort'        => $page->sort !== null ? (string) $page->sort : null,
            'AllowedChildTemplates' => $page->allowedChildTemplates ? implode(', ', $page->allowedChildTemplates) : null,
            'ChildOrder'  => PageOrder::normalize($page->childOrder),
            'NewLabel'    => $page->newLabel,
            'Group'       => $page->group,
            'CreatedBy'   => $page->createdBy !== null ? (string) $page->createdBy : null,
            'ReviewNote'  => $page->reviewNote,
        ];

        foreach ($page->extra as $k => $v) {
            $fields[ucfirst($k)] = $v;
        }

        return FrontMatter::serialize($fields, $page->body);
    }

    // ─────────────────── Helpers ───────────────────

    /** A stored `CreatedBy:` value ⇒ positive user id, else null. */
    public static function userIdOf(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }
        if (!is_string($value) || !ctype_digit(trim($value))) {
            return null;
        }
        $id = (int) trim($value);
        return $id > 0 ? $id : null;
    }

    /** @return list<string> */
    private function parseTemplateList(string $raw): array
    {
        return array_values(array_filter(array_map('trim', explode(',', $raw)), 'strlen'));
    }

    private function normalizePath(string $path): string
    {
        return '/' . ltrim(trim($path), '/');
    }
}
