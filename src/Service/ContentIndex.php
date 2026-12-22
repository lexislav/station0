<?php

declare(strict_types=1);

namespace Station0\Service;

use Psr\Log\LoggerInterface;
use Station0\Support\AtomicFile;
use Station0\Support\FrontMatter;
use Station0\Support\Revision;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Compiled index of the content tree: what ContentRepository and
 * CollectionRepository would otherwise learn from the filesystem on every
 * request — which folders are pages, their content file, sub-pages,
 * translation files, the front matter of each file (without the body) and
 * collection schemas / items.
 *
 * Files stay the single source of truth; the index is derived and
 * disposable. It holds raw front matter only: translation merging,
 * visibility (time), access (visitor) and template rules are applied by the
 * repositories at runtime, so the index never depends on them. Bodies are
 * read from the file when a template asks for one (Page::$body is lazy).
 *
 * Persistence (`$cacheDir` set): `content-index.php`, a `var_export` array
 * served from opcache, written (AtomicFile) under a non-blocking lock.
 * `content.version` holds a random token that every write through the
 * repositories (and `console cache:clear`) replaces.
 *
 * Freshness (`$check`):
 *  - `mtime` (default) — on first use per request, every indexed folder and
 *    file is stat()ed; a changed folder is listed again, a changed file
 *    parsed again, everything else reused. Hand edits show up without a
 *    command.
 *  - `version` — the index is trusted while its token equals
 *    `content.version`; otherwise refreshed as in `mtime` mode. Hand edits
 *    need `console cache:clear` (or `index:rebuild`).
 * A file is reused only when its stat signature (mtime, ctime, size, inode)
 * is unchanged and its mtime is older than the second it was parsed in
 * ("racy" timestamps are parsed again; a write that keeps an old mtime still
 * changes ctime or the inode). A broken, foreign or missing index
 * file is rebuilt; an unwritable cache dir only costs speed (logged once).
 *
 * Writes through the repositories call pagesChanged() / collectionChanged():
 * the in-memory index is corrected before the next read in the same request
 * (only the touched folders are listed again), and the token is replaced.
 *
 * onChange() listeners get the list of changed files after each refresh —
 * the hook a search index (FTS) can update itself from.
 */
final class ContentIndex
{
    public const FORMAT = 2;  // 2: `ye` = _collection.yaml not readable

    public const CHECK_MTIME   = 'mtime';
    public const CHECK_VERSION = 'version';

    public const INDEX_FILE   = 'content-index.php';
    public const VERSION_FILE = 'content.version';

    private const NO_SIG = [0, 0, 0, 0];

    private ?string $pagesRoot;
    private ?string $collectionsRoot;

    /** @var array<string, array<string, mixed>>|null folder (relative, '' = root) ⇒ entry */
    private ?array $pages = null;

    /** @var array{d: int, dat: int, n: array<string, array<string, mixed>>}|null */
    private ?array $collections = null;

    private bool $storedLoaded = false;

    /** @var array<string, mixed>|null the index file as loaded */
    private ?array $stored = null;

    /** content.version as read when the index was loaded */
    private string $token = '';

    /** @var array<string, true> page folders written since the last read */
    private array $pendingPages = [];

    /** @var array<string, array<string, true>> collection ⇒ written slugs ('' = the collection itself) */
    private array $pendingCollections = [];

    private bool $pendingNames = false;

    /** Written before the section was loaded: never trust the stored copy (version mode). */
    private bool $distrustPages = false;
    private bool $distrustCollections = false;

    /** @var list<\Closure(list<array<string, string>>): void> */
    private array $listeners = [];

    /** @var array<string, true> */
    private array $warnedDirs = [];

    private bool $warnedWrite = false;

    private ?string $fingerprint = null;

    /** Files parsed (front matter / schema) by this instance — diagnostics and tests. */
    private int $parsed = 0;

    /** Bumped on every page write / rebuild through this instance (see pagesGeneration()). */
    private int $pagesGeneration = 0;

    /** hasPageMeta() answers: "<key>\0<value>" ⇒ bool, for $metaGeneration. */
    private array $metaFlags = [];
    private int $metaGeneration = -1;

    public function __construct(
        ?string $pagesDir,
        ?string $collectionsDir,
        private readonly ?Languages $languages = null,
        private readonly ?string $templatesDir = null,
        private readonly ?LoggerInterface $logger = null,
        /** Where content-index.php / content.version live; null = in memory only. */
        private readonly ?string $cacheDir = null,
        private readonly string $check = self::CHECK_MTIME,
    ) {
        $this->pagesRoot       = $pagesDir !== null ? rtrim($pagesDir, '/') : null;
        $this->collectionsRoot = $collectionsDir !== null ? rtrim($collectionsDir, '/') : null;
    }

    /** `index.check` from site config, unknown values ⇒ mtime. */
    public static function checkMode(mixed $value): string
    {
        return $value === self::CHECK_VERSION ? self::CHECK_VERSION : self::CHECK_MTIME;
    }

    /** Marks all content as changed (console cache:clear, deploy scripts). */
    public static function bumpVersion(string $cacheDir): void
    {
        AtomicFile::tryWrite(rtrim($cacheDir, '/') . '/' . self::VERSION_FILE, bin2hex(random_bytes(8)));
    }

    /** Called with the changed files after each refresh (kind, op, path, lang, collection, slug). */
    public function onChange(\Closure $listener): void
    {
        $this->listeners[] = $listener;
    }

    public function pagesDir(): ?string
    {
        return $this->pagesRoot;
    }

    public function collectionsDir(): ?string
    {
        return $this->collectionsRoot;
    }

    // ─────────────────── Pages ───────────────────

    /** Content file of the page folder $dir; null when $dir is no page (or unknown). */
    public function pageFile(string $dir): ?string
    {
        $rel = $this->relPage($dir);
        if ($rel === null) {
            return null;
        }
        $entry = $this->pages()[$rel] ?? null;
        return $entry !== null && $entry['f'] !== null ? $this->absPage($rel) . '/' . $entry['f'] : null;
    }

    /**
     * Folders of the sub-pages of $dir (those with a content file), by name.
     *
     * @return list<string>
     */
    public function pageChildDirs(string $dir): array
    {
        $rel = $this->relPage($dir);
        if ($rel === null) {
            return [];
        }
        $entry = $this->pages()[$rel] ?? null;
        if ($entry === null) {
            return [];
        }
        $base = $this->absPage($rel);
        return array_map(fn (string $name): string => $base . '/' . $name, $entry['c']);
    }

    /**
     * Front matter of a page content file or one of its translation files
     * (lower-cased keys, as FrontMatter::parse() returns it); [] when unknown.
     *
     * @return array<string, mixed>
     */
    public function pageMeta(string $file): array
    {
        [$entry, $code] = $this->pageFileEntry($file);
        if ($entry === null) {
            return [];
        }
        return $code === '' ? $entry['m'] : ($entry['t'][$code]['m'] ?? []);
    }

    /**
     * Non-default language codes with a translation file of the content file $file.
     *
     * @return list<string>
     */
    public function pageTranslations(string $file): array
    {
        [$entry, $code] = $this->pageFileEntry($file);
        return $entry !== null && $code === '' ? array_keys($entry['t']) : [];
    }

    /**
     * Modification time the index knows for a page file / folder (or a
     * collection item file / folder); null when not indexed.
     */
    public function mtimeOf(string $path): ?int
    {
        $path = rtrim($path, '/');
        $rel  = $this->relPage($path);
        if ($rel !== null) {
            if (isset($this->pages()[$rel])) {
                return $this->pages[$rel]['d'];
            }
            [$entry, $code] = $this->pageFileEntry($path);
            if ($entry !== null) {
                return $code === '' ? $entry['s'][0] : ($entry['t'][$code]['s'][0] ?? null);
            }
            return null;
        }
        if ($this->collectionsRoot !== null && str_starts_with($path, $this->collectionsRoot . '/')) {
            $parts = explode('/', substr($path, strlen($this->collectionsRoot) + 1));
            $coll  = $this->collectionsData()['n'][$parts[0]] ?? null;
            if ($coll === null) {
                return null;
            }
            if (count($parts) === 1) {
                return $coll['d'];
            }
            $item = $coll['i'][$parts[1]] ?? null;
            if ($item === null) {
                return null;
            }
            if (count($parts) === 2) {
                return $item['d'];
            }
            if (count($parts) === 3) {
                if ($parts[2] === 'item.txt') {
                    return $item['s'][0];
                }
                foreach ($item['t'] as $code => $t) {
                    if ($parts[2] === 'item.' . $code . '.txt') {
                        return $t['s'][0];
                    }
                }
            }
        }
        return null;
    }

    /** Content files and schemas this instance has parsed (0 = everything came from the stored index). */
    public function parsedCount(): int
    {
        return $this->parsed;
    }

    /**
     * Changes with every page write (pagesChanged()) and rebuild() through
     * this instance — the key of per-request memos built from page data
     * (ContentRepository siblings, AccessPolicy settings).
     */
    public function pagesGeneration(): int
    {
        return $this->pagesGeneration;
    }

    /**
     * True when some page's default content file has front-matter $key equal
     * to $value (trimmed, case-insensitive) — e.g. `Access: members`.
     * Translation files are not looked at (for shared keys). Computed once
     * per pagesGeneration().
     */
    public function hasPageMeta(string $key, string $value): bool
    {
        if ($this->metaGeneration !== $this->pagesGeneration) {
            $this->metaFlags      = [];
            $this->metaGeneration = $this->pagesGeneration;
        }
        $key   = strtolower($key);
        $value = strtolower(trim($value));
        $flag  = $key . "\0" . $value;
        if (!isset($this->metaFlags[$flag])) {
            $found = false;
            foreach ($this->pages() as $entry) {
                $v = $entry['f'] !== null ? ($entry['m'][$key] ?? null) : null;
                if (is_scalar($v) && strtolower(trim((string) $v)) === $value) {
                    $found = true;
                    break;
                }
            }
            $this->metaFlags[$flag] = $found;
        }
        return $this->metaFlags[$flag];
    }

    /** Number of indexed pages (folders with a content file). */
    public function pageCount(): int
    {
        return count(array_filter($this->pages(), fn (array $e): bool => $e['f'] !== null));
    }

    /**
     * The page folder $dir (or a file in it) was written through the
     * repository: list it and its parent again before the next read.
     */
    public function pagesChanged(string $dir): void
    {
        $rel = $this->relPage($dir);
        if ($rel === null) {
            return;
        }
        $this->pagesGeneration++;
        if ($this->pages !== null) {
            $this->pendingPages[$rel] = true;
        } else {
            $this->distrustPages = true;
        }
        $this->bump();
    }

    // ─────────────────── Collections ───────────────────

    /** @return list<string> collection names (folders), by name */
    public function collectionNames(): array
    {
        return array_keys($this->collectionsData()['n']);
    }

    /** Parsed `_collection.yaml` ([] without one); null when there is no such collection. */
    public function collectionSchema(string $name): ?array
    {
        $coll = $this->collectionsData()['n'][$name] ?? null;
        return $coll === null ? null : ($coll['y'] ?? []);
    }

    /**
     * The collection has a `_collection.yaml` that cannot be read (broken
     * YAML): collectionSchema() is [] then, which says nothing about what
     * the file restricts.
     */
    public function collectionSchemaUnreadable(string $name): bool
    {
        return ($this->collectionsData()['n'][$name]['ye'] ?? false) === true;
    }

    /** @return list<string> slugs of the items (folders with an item.txt), by slug */
    public function itemSlugs(string $name): array
    {
        return array_keys($this->collectionsData()['n'][$name]['i'] ?? []);
    }

    public function hasItem(string $name, string $slug): bool
    {
        return isset($this->collectionsData()['n'][$name]['i'][$slug]);
    }

    /**
     * Front matter of item.txt ($code '') or of its translation in $code.
     *
     * @return array<string, mixed>
     */
    public function itemMeta(string $name, string $slug, string $code = ''): array
    {
        $item = $this->collectionsData()['n'][$name]['i'][$slug] ?? null;
        if ($item === null) {
            return [];
        }
        return $code === '' ? $item['m'] : ($item['t'][$code]['m'] ?? []);
    }

    /** @return list<string> non-default language codes with a translation file of the item */
    public function itemTranslations(string $name, string $slug): array
    {
        return array_keys($this->collectionsData()['n'][$name]['i'][$slug]['t'] ?? []);
    }

    /** Number of indexed items over all collections. */
    public function itemCount(): int
    {
        $n = 0;
        foreach ($this->collectionsData()['n'] as $coll) {
            $n += count($coll['i']);
        }
        return $n;
    }

    /**
     * Every page and item content file the index knows, one entry per
     * language file — what a derived index (search) mirrors. `sig` changes
     * whenever the file, the default file a translation is merged over, or
     * (items) the collection schema changes. `lang` '' = the content file.
     *
     * @return array<string, array{kind: string, path: string, collection: string, slug: string, lang: string, sig: string, mtime: int}>
     *         keyed `page:<path>:<lang>` / `item:<collection>/<slug>:<lang>`
     */
    public function documents(): array
    {
        $out = [];
        foreach ($this->pages() as $rel => $e) {
            if ($e['f'] === null) {
                continue;
            }
            $path = '/' . $rel;
            $base = implode('.', $e['s']);
            $out['page:' . $path . ':'] = ['kind' => 'page', 'path' => $path, 'collection' => '', 'slug' => '', 'lang' => '', 'sig' => $base, 'mtime' => $e['s'][0]];
            foreach ($e['t'] as $code => $t) {
                $out['page:' . $path . ':' . $code] = ['kind' => 'page', 'path' => $path, 'collection' => '', 'slug' => '',
                    'lang' => (string) $code, 'sig' => $base . '|' . implode('.', $t['s']), 'mtime' => max($e['s'][0], $t['s'][0])];
            }
        }
        foreach ($this->collectionsData()['n'] as $name => $coll) {
            $ys = implode('.', (array) $coll['ys']);
            foreach ($coll['i'] as $slug => $item) {
                $key  = 'item:' . $name . '/' . $slug . ':';
                $base = $ys . '/' . implode('.', $item['s']);
                $out[$key] = ['kind' => 'item', 'path' => '', 'collection' => (string) $name, 'slug' => (string) $slug, 'lang' => '', 'sig' => $base, 'mtime' => $item['s'][0]];
                foreach ($item['t'] as $code => $t) {
                    $out[$key . $code] = ['kind' => 'item', 'path' => '', 'collection' => (string) $name, 'slug' => (string) $slug,
                        'lang' => (string) $code, 'sig' => $base . '|' . implode('.', $t['s']), 'mtime' => max($item['s'][0], $t['s'][0])];
                }
            }
        }
        return $out;
    }

    /**
     * An item ($slug), the schema or the collection folder itself ($slug
     * null) was written through the repository.
     */
    public function collectionChanged(string $name, ?string $slug = null): void
    {
        if ($name === '') {
            return;
        }
        if ($this->collections !== null) {
            $this->pendingCollections[$name][$slug ?? ''] = true;
            if ($slug === null) {
                $this->pendingNames = true;
            }
        } else {
            $this->distrustCollections = true;
        }
        $this->bump();
    }

    /** New content.version token: other processes (version mode) refresh before trusting the index. */
    private function bump(): void
    {
        if ($this->cacheDir !== null) {
            self::bumpVersion($this->cacheDir);
        }
    }

    // ─────────────────── Rebuild / persistence ───────────────────

    /**
     * Rebuild from scratch (every file parsed again) and write the index.
     *
     * @return array{pages: int, items: int, written: bool}
     */
    public function rebuild(): array
    {
        $this->storedLoaded = true;
        $this->stored       = null;
        $this->pagesGeneration++;
        $this->token        = $this->readToken();
        $oldPages       = $this->pages;
        $oldCollections = $this->collections;
        $this->pendingPages = $this->pendingCollections = [];
        $this->pendingNames = false;
        $this->pages        = $this->pagesRoot !== null ? $this->scanPages(null) : [];
        $this->collections  = $this->collectionsRoot !== null ? $this->scanCollections(null) : self::emptyCollections();
        $this->notify($oldPages, $this->pages, $oldCollections, $this->collections);
        $written = $this->persist(true, true);
        return ['pages' => $this->pageCount(), 'items' => $this->itemCount(), 'written' => $written];
    }

    /** Path of the compiled index file, null for an in-memory index. */
    public function file(): ?string
    {
        return $this->cacheDir !== null ? rtrim($this->cacheDir, '/') . '/' . self::INDEX_FILE : null;
    }

    /** @return array<string, array<string, mixed>> */
    private function pages(): array
    {
        if ($this->pages === null) {
            $this->loadStored();
            $old = is_array($this->stored['pages'] ?? null) ? $this->stored['pages'] : null;
            if ($old !== null && !$this->distrustPages && $this->trusted('pt')) {
                $this->pages = $old;
            } else {
                $this->pages = $this->pagesRoot !== null ? $this->scanPages($old) : [];
                $this->notify($old ?? [], $this->pages, null, null);
                if ($this->pages !== $old || ($this->stored['pt'] ?? null) !== $this->token) {
                    $this->persist(true, false);
                }
            }
        }
        if ($this->pendingPages !== []) {
            $this->applyPendingPages();
        }
        return $this->pages;
    }

    /** @return array{d: int, dat: int, n: array<string, array<string, mixed>>} */
    private function collectionsData(): array
    {
        if ($this->collections === null) {
            $this->loadStored();
            $old = is_array($this->stored['collections'] ?? null) ? $this->stored['collections'] : null;
            if ($old !== null && !$this->distrustCollections && $this->trusted('ct')) {
                $this->collections = $old;
            } else {
                $this->collections = $this->collectionsRoot !== null ? $this->scanCollections($old) : self::emptyCollections();
                $this->notify(null, null, $old ?? self::emptyCollections(), $this->collections);
                if ($this->collections !== $old || ($this->stored['ct'] ?? null) !== $this->token) {
                    $this->persist(false, true);
                }
            }
        }
        if ($this->pendingCollections !== [] || $this->pendingNames) {
            $this->applyPendingCollections();
        }
        return $this->collections;
    }

    /** The stored section may be used without a stat walk (version mode, token unchanged). */
    private function trusted(string $tokenKey): bool
    {
        return $this->check === self::CHECK_VERSION && ($this->stored[$tokenKey] ?? null) === $this->token;
    }

    private function loadStored(): void
    {
        if ($this->storedLoaded) {
            return;
        }
        $this->storedLoaded = true;
        $file = $this->file();
        if ($file === null) {
            return;
        }
        $this->token = $this->readToken();
        if (!is_file($file)) {
            return;
        }
        try {
            $data = (static fn (string $f): mixed => include $f)($file);
        } catch (\Throwable $e) {
            $this->logger?->warning('Content index unreadable, rebuilding', ['file' => $file, 'error' => $e->getMessage()]);
            return;
        }
        if (!is_array($data) || ($data['format'] ?? null) !== self::FORMAT || ($data['fp'] ?? null) !== $this->fingerprint()) {
            if (!is_array($data) || !isset($data['format'])) {
                $this->logger?->warning('Content index malformed, rebuilding', ['file' => $file]);
            }
            return;
        }
        $this->stored = $data;
    }

    private function readToken(): string
    {
        if ($this->cacheDir === null) {
            return '';
        }
        $raw = @file_get_contents(rtrim($this->cacheDir, '/') . '/' . self::VERSION_FILE);
        return $raw === false ? '' : trim($raw);
    }

    /**
     * Writes the index (the sections refreshed now, the stored rest).
     * Skipped while another process holds the lock — it writes a fresh one.
     */
    private function persist(bool $pages, bool $collections): bool
    {
        $file = $this->file();
        if ($file === null) {
            return false;
        }
        $data = [
            'format'      => self::FORMAT,
            'fp'          => $this->fingerprint(),
            'built'       => time(),
            'pt'          => $pages ? $this->token : ($this->stored['pt'] ?? null),
            'ct'          => $collections ? $this->token : ($this->stored['ct'] ?? null),
            'pages'       => $pages ? $this->pages : ($this->stored['pages'] ?? null),
            'collections' => $collections ? $this->collections : ($this->stored['collections'] ?? null),
        ];
        try {
            return AtomicFile::locked($file . '.lock', function () use ($file, $data): bool {
                $php = "<?php\n// Station0 content index — generated, do not edit (php vendor/bin/console index:rebuild)\nreturn "
                    . self::export($data) . ";\n";
                AtomicFile::write($file, $php, opcache: true);
                $this->stored = $data;
                return true;
            }, wait: false) ?? false;
        } catch (\RuntimeException) {
            return $this->writeFailed($file);
        }
    }

    /** var_export() without the indentation (a third of the size); lists without keys. */
    private static function export(mixed $value): string
    {
        if (!is_array($value)) {
            return var_export($value, true);
        }
        $parts = [];
        if (array_is_list($value)) {
            foreach ($value as $v) {
                $parts[] = self::export($v);
            }
        } else {
            foreach ($value as $k => $v) {
                $parts[] = var_export($k, true) . '=>' . self::export($v);
            }
        }
        return '[' . implode(',', $parts) . ']';
    }

    private function writeFailed(string $file): bool
    {
        if (!$this->warnedWrite) {
            $this->warnedWrite = true;
            $this->logger?->warning('Content index not writable; content is scanned on every request', ['file' => $file]);
        }
        return false;
    }

    /** Index of other paths / languages is never reused. */
    private function fingerprint(): string
    {
        return $this->fingerprint ??= sha1(json_encode([
            self::FORMAT,
            $this->pagesRoot,
            $this->collectionsRoot,
            $this->templatesDir,
            $this->languages?->enabled() ? $this->languages->codes() : [],
            $this->languages?->enabled() ? $this->languages->default() : '',
        ]));
    }

    // ─────────────────── Page scan ───────────────────

    /** @return array<string, array<string, mixed>> */
    private function scanPages(?array $old): array
    {
        $map = [];
        $this->scanPage('', $old ?? [], $map);
        if (!isset($map[''])) {
            // No pages dir (yet): an empty root.
            $map[''] = self::pageEntry(0, 0, null);
        }
        return $map;
    }

    /**
     * Index the folder $rel and (when it is a page or the root) its sub-pages
     * into $map. Entries of $old are reused while their stat says unchanged.
     * Returns the folder's entry (`f` null = no content file), null when gone.
     *
     * @param array<string, array<string, mixed>> $old
     * @param array<string, array<string, mixed>> $map
     * @param array<string, true> $force folders whose own listing and files are read again
     */
    private function scanPage(string $rel, array $old, array &$map, array $force = []): ?array
    {
        $abs = $this->absPage($rel);
        $st  = @stat($abs);
        if ($st === false || !is_dir($abs)) {
            return null;
        }
        $mt = (int) $st['mtime'];
        $o  = isset($force[$rel]) ? null : ($old[$rel] ?? null);

        if ($o !== null && $o['d'] === $mt && $mt < $o['dat']) {
            $dat    = $o['dat'];
            $file   = $o['f'];
            $codes  = array_keys($o['t']);
            $subs   = null;
        } else {
            $dat  = time();
            $file = $this->pickContentFile($abs);
            if ($file === null && $rel !== '') {
                return self::pageEntry($mt, $dat, null);
            }
            $codes = $file !== null ? $this->translationCodes($file) : [];
            $subs  = $this->subdirs($abs);
            $o     = null;
        }

        $entry = self::pageEntry($mt, $dat, $file !== null ? basename($file) : null);
        if ($entry['f'] !== null) {
            $prev = ($old[$rel] ?? null);
            $same = !isset($force[$rel]) && $prev !== null && $prev['f'] === $entry['f'];
            [$entry['s'], $entry['at'], $entry['m']] = $this->readMeta($abs . '/' . $entry['f'], $same ? $prev : null)
                ?? [self::NO_SIG, 0, []];
            foreach ($codes as $code) {
                $tm = $this->readMeta(Languages::translationFile($abs . '/' . $entry['f'], $code), $same ? ($prev['t'][$code] ?? null) : null);
                if ($tm !== null) {
                    $entry['t'][$code] = ['s' => $tm[0], 'at' => $tm[1], 'm' => $tm[2]];
                }
            }
        }

        if ($subs === null) {
            // Listing unchanged: the same children; empty folders may have got a page.
            $subs = [...$o['c'], ...array_keys($o['e'])];
            sort($subs, SORT_STRING);
        }
        foreach ($subs as $name) {
            $crel = $rel === '' ? $name : $rel . '/' . $name;
            if ($o !== null && isset($o['e'][$name])) {
                [$emt, $edat] = $o['e'][$name];
                $cst = @stat($this->absPage($crel));
                if ($cst === false) {
                    continue;
                }
                if ((int) $cst['mtime'] === $emt && $emt < $edat) {
                    $entry['e'][$name] = $o['e'][$name];
                    continue;
                }
            }
            $child = $this->scanPage($crel, $old, $map, $force);
            if ($child === null) {
                continue;
            }
            if ($child['f'] === null) {
                $entry['e'][$name] = [$child['d'], $child['dat']];
            } else {
                $entry['c'][] = $name;
            }
        }

        $map[$rel] = $entry;
        return $entry;
    }

    /** Folders written in this request: list them (and their parents) again, trust the rest. */
    private function applyPendingPages(): void
    {
        $old     = $this->pages;
        $pending = $this->pendingPages;
        $this->pendingPages = [];

        $targets = [];
        foreach (array_keys($pending) as $rel) {
            $rel = (string) $rel;
            $targets[$rel] = true;
            if ($rel !== '') {
                $targets[self::parentRel($rel)] = true;
            }
        }
        $targets = array_keys($targets);
        usort($targets, fn ($a, $b) => substr_count((string) $a, '/') <=> substr_count((string) $b, '/') ?: strcmp((string) $a, (string) $b));

        $done = [];
        foreach ($targets as $rel) {
            $rel = (string) $rel;
            if (isset($done[$rel])) {
                continue;
            }
            $this->relistPage($rel, $pending, $done);
        }
        $this->notify($old, $this->pages, null, null);
    }

    /**
     * Re-read the folder $rel itself (listing, content + translation files);
     * new or written sub-pages are scanned, other known sub-pages trusted.
     *
     * @param array<string, true> $pending
     * @param array<string, true> $done
     */
    private function relistPage(string $rel, array $pending, array &$done): void
    {
        $done[$rel] = true;
        $abs  = $this->absPage($rel);
        $prev = $this->pages[$rel] ?? null;
        $st   = @stat($abs);
        $file = $st !== false && is_dir($abs) ? $this->pickContentFile($abs) : null;
        if ($st === false || ($file === null && $rel !== '')) {
            $this->dropPages($rel);
            if ($rel === '') {
                $this->pages[''] = self::pageEntry(0, 0, null);
            }
            return;
        }

        $entry = self::pageEntry((int) $st['mtime'], time(), $file !== null ? basename($file) : null);
        if ($file !== null) {
            [$entry['s'], $entry['at'], $entry['m']] = $this->readMeta($file, null) ?? [self::NO_SIG, 0, []];
            foreach ($this->translationCodes($file) as $code) {
                $tm = $this->readMeta(Languages::translationFile($file, $code), null);
                if ($tm !== null) {
                    $entry['t'][$code] = ['s' => $tm[0], 'at' => $tm[1], 'm' => $tm[2]];
                }
            }
        }

        foreach ($this->subdirs($abs) as $name) {
            $crel = $rel === '' ? $name : $rel . '/' . $name;
            if (isset($this->pages[$crel]) && !isset($pending[$crel])) {
                $entry['c'][] = $name;
                continue;
            }
            $map   = [];
            $child = $this->scanPage($crel, $this->pages, $map, isset($pending[$crel]) ? [$crel => true] : []);
            $this->dropPages($crel);
            foreach ($map as $k => $v) {
                $this->pages[$k] = $v;
                $done[$k] = true;
            }
            if ($child === null) {
                continue;
            }
            if ($child['f'] === null) {
                $entry['e'][$name] = [$child['d'], $child['dat']];
            } else {
                $entry['c'][] = $name;
            }
        }

        // Sub-pages gone from the listing (renamed, moved, deleted).
        foreach ($prev['c'] ?? [] as $name) {
            if (!in_array($name, $entry['c'], true)) {
                $this->dropPages($rel === '' ? $name : $rel . '/' . $name);
            }
        }
        $this->pages[$rel] = $entry;
    }

    /** Remove $rel and everything below it from the in-memory page map. */
    private function dropPages(string $rel): void
    {
        if ($rel === '') {
            $this->pages = [];
            return;
        }
        $prefix = $rel . '/';
        foreach (array_keys($this->pages) as $key) {
            $key = (string) $key;
            if ($key === $rel || str_starts_with($key, $prefix)) {
                unset($this->pages[$key]);
            }
        }
    }

    /** @return array<string, mixed> */
    private static function pageEntry(int $mtime, int $listedAt, ?string $file): array
    {
        return ['d' => $mtime, 'dat' => $listedAt, 'f' => $file, 's' => self::NO_SIG, 'at' => 0, 'm' => [], 't' => [], 'c' => [], 'e' => []];
    }

    /**
     * The content file of the page folder $dir, or null when it has none.
     *
     * Normally the only `*.txt` there. When there are several, the first one
     * named after an existing template (`<name>.twig`) wins, then `page.txt`,
     * then the first alphabetically — never just whichever sorts first, so a
     * stray `a.txt` cannot replace the page. The clash is logged once per dir.
     * Translation files (`page.en.txt`) and pending revisions are never
     * content files.
     */
    private function pickContentFile(string $dir): ?string
    {
        // Pending revisions (`page.pending.txt`, Support\Revision) are never content.
        $files = array_values(array_filter(
            glob($dir . '/*.txt') ?: [],
            static fn (string $f): bool => is_file($f) && !Revision::isRevisionFile($f),
        ));
        if ($this->languages !== null && $this->languages->enabled()) {
            $files = array_values(array_filter($files, fn (string $f) => !$this->languages->isTranslationFile($f)));
        }
        if (count($files) <= 1) {
            return $files[0] ?? null;
        }

        $pick = null;
        if ($this->templatesDir !== null) {
            foreach ($files as $file) {
                if (is_file(rtrim($this->templatesDir, '/') . '/' . basename($file, '.txt') . '.twig')) {
                    $pick = $file;
                    break;
                }
            }
        }
        $pick ??= in_array($dir . '/page.txt', $files, true) ? $dir . '/page.txt' : $files[0];

        if ($this->logger !== null && !isset($this->warnedDirs[$dir])) {
            $this->warnedDirs[$dir] = true;
            $this->logger->warning('Several .txt files in a page directory; using ' . basename($pick), [
                'dir'   => $dir,
                'files' => array_map('basename', $files),
            ]);
        }

        return $pick;
    }

    /** @return list<string> */
    private function subdirs(string $dir): array
    {
        $names = array_map('basename', glob($dir . '/*', GLOB_ONLYDIR) ?: []);
        sort($names, SORT_STRING);
        return $names;
    }

    /** @return list<string> non-default codes with a translation file of $file */
    private function translationCodes(string $file): array
    {
        if ($this->languages === null || !$this->languages->enabled()) {
            return [];
        }
        $codes = [];
        foreach ($this->languages->codes() as $code) {
            if (!$this->languages->isDefault($code) && is_file(Languages::translationFile($file, $code))) {
                $codes[] = $code;
            }
        }
        return $codes;
    }

    /**
     * [signature, parsed at, front matter] of $file; $prev reused while its
     * signature matches and it is not "racy". Null when the file is gone.
     *
     * @param array<string, mixed>|null $prev ['s', 'at', 'm']
     * @return array{0: list<int>, 1: int, 2: array<string, mixed>}|null
     */
    private function readMeta(string $file, ?array $prev): ?array
    {
        $st = @stat($file);
        if ($st === false) {
            return null;
        }
        $sig = [(int) $st['mtime'], (int) $st['ctime'], (int) $st['size'], (int) $st['ino']];
        if ($prev !== null && $prev['s'] === $sig && $sig[0] < $prev['at']) {
            return [$sig, $prev['at'], $prev['m']];
        }
        $this->parsed++;
        $raw = @file_get_contents($file);
        return [$sig, time(), $raw !== false ? FrontMatter::parse($raw)[0] : []];
    }

    /** @return array{0: array<string, mixed>|null, 1: string} [folder entry, language code of the file ('' = content file)] */
    private function pageFileEntry(string $file): array
    {
        $rel = $this->relPage(dirname($file));
        if ($rel === null) {
            return [null, ''];
        }
        $entry = $this->pages()[$rel] ?? null;
        if ($entry === null || $entry['f'] === null) {
            return [null, ''];
        }
        $name = basename($file);
        if ($name === $entry['f']) {
            return [$entry, ''];
        }
        $base = substr($entry['f'], 0, -4);
        foreach (array_keys($entry['t']) as $code) {
            if ($name === $base . '.' . $code . '.txt') {
                return [$entry, (string) $code];
            }
        }
        return [null, ''];
    }

    private function absPage(string $rel): string
    {
        return $rel === '' ? (string) $this->pagesRoot : $this->pagesRoot . '/' . $rel;
    }

    private function relPage(string $dir): ?string
    {
        if ($this->pagesRoot === null) {
            return null;
        }
        $dir = rtrim($dir, '/');
        if ($dir === $this->pagesRoot) {
            return '';
        }
        return str_starts_with($dir, $this->pagesRoot . '/') ? substr($dir, strlen($this->pagesRoot) + 1) : null;
    }

    private static function parentRel(string $rel): string
    {
        $pos = strrpos($rel, '/');
        return $pos === false ? '' : substr($rel, 0, $pos);
    }

    // ─────────────────── Collection scan ───────────────────

    /** @return array{d: int, dat: int, n: array<string, array<string, mixed>>} */
    private static function emptyCollections(): array
    {
        return ['d' => 0, 'dat' => 0, 'n' => []];
    }

    /**
     * @param array{d: int, dat: int, n: array<string, array<string, mixed>>}|null $old
     * @return array{d: int, dat: int, n: array<string, array<string, mixed>>}
     */
    private function scanCollections(?array $old): array
    {
        $root = (string) $this->collectionsRoot;
        $st   = @stat($root);
        if ($st === false || !is_dir($root)) {
            return self::emptyCollections();
        }
        $mt = (int) $st['mtime'];
        if ($old !== null && $old['d'] === $mt && $mt < $old['dat']) {
            $dat   = $old['dat'];
            $names = array_keys($old['n']);
        } else {
            $dat   = time();
            $names = $this->subdirs($root);
        }
        $out = ['d' => $mt, 'dat' => $dat, 'n' => []];
        foreach ($names as $name) {
            $coll = $this->scanCollection((string) $name, $old['n'][$name] ?? null, []);
            if ($coll !== null) {
                $out['n'][$name] = $coll;
            }
        }
        return $out;
    }

    /**
     * @param array<string, mixed>|null $o
     * @param array<string, true> $force slugs read again ('' = the listing)
     * @param bool $trustItems known items are kept without a stat (pending refresh)
     * @return array<string, mixed>|null
     */
    private function scanCollection(string $name, ?array $o, array $force, bool $trustItems = false): ?array
    {
        $abs = $this->collectionsRoot . '/' . $name;
        $st  = @stat($abs);
        if ($st === false || !is_dir($abs)) {
            return null;
        }
        $mt = (int) $st['mtime'];
        if ($o !== null && !isset($force['']) && $o['d'] === $mt && $mt < $o['dat']) {
            $dat   = $o['dat'];
            $slugs = [...array_keys($o['i']), ...array_keys($o['e'])];
            sort($slugs, SORT_STRING);
            $listed = false;
        } else {
            $dat    = time();
            $slugs  = $this->subdirs($abs);
            $listed = true;
        }

        $schema = $this->readSchema($abs . '/_collection.yaml', $o);
        $coll   = ['d' => $mt, 'dat' => $dat, 'ys' => $schema[0], 'yat' => $schema[1], 'y' => $schema[2], 'ye' => $schema[3], 'i' => [], 'e' => []];

        foreach ($slugs as $slug) {
            $slug = (string) $slug;
            $prevItem = $o['i'][$slug] ?? null;
            if ($trustItems && $prevItem !== null && !isset($force[$slug])) {
                $coll['i'][$slug] = $prevItem;
                continue;
            }
            if (!$listed && !isset($force[$slug]) && isset($o['e'][$slug])) {
                [$emt, $edat] = $o['e'][$slug];
                $cst = @stat($abs . '/' . $slug);
                if ($cst === false) {
                    continue;
                }
                if ((int) $cst['mtime'] === $emt && $emt < $edat) {
                    $coll['e'][$slug] = $o['e'][$slug];
                    continue;
                }
            }
            $item = $this->scanItem($abs . '/' . $slug, isset($force[$slug]) ? null : $prevItem);
            if ($item === null) {
                continue;
            }
            if ($item['f']) {
                $coll['i'][$slug] = $item;
            } else {
                $coll['e'][$slug] = [$item['d'], $item['dat']];
            }
        }
        return $coll;
    }

    /**
     * @param array<string, mixed>|null $o
     * @return array<string, mixed>|null ['f' => false] for a folder without item.txt
     */
    private function scanItem(string $dir, ?array $o): ?array
    {
        $st = @stat($dir);
        if ($st === false || !is_dir($dir)) {
            return null;
        }
        $mt = (int) $st['mtime'];
        if ($o !== null && $o['d'] === $mt && $mt < $o['dat']) {
            $dat   = $o['dat'];
            $codes = array_keys($o['t']);
        } else {
            $dat = time();
            if (!is_file($dir . '/item.txt')) {
                return ['d' => $mt, 'dat' => $dat, 'f' => false];
            }
            $codes = $this->translationCodes($dir . '/item.txt');
        }
        $meta = $this->readMeta($dir . '/item.txt', $o);
        if ($meta === null) {
            return ['d' => $mt, 'dat' => $dat, 'f' => false];
        }
        $item = ['d' => $mt, 'dat' => $dat, 'f' => true, 's' => $meta[0], 'at' => $meta[1], 'm' => $meta[2], 't' => []];
        foreach ($codes as $code) {
            $tm = $this->readMeta(Languages::translationFile($dir . '/item.txt', (string) $code), $o['t'][$code] ?? null);
            if ($tm !== null) {
                $item['t'][$code] = ['s' => $tm[0], 'at' => $tm[1], 'm' => $tm[2]];
            }
        }
        return $item;
    }

    /**
     * @param array<string, mixed>|null $o previous collection entry
     * @return array{0: list<int>|null, 1: int, 2: array<string, mixed>|null, 3: bool} signature, read at, schema, unreadable
     */
    private function readSchema(string $file, ?array $o): array
    {
        $st = @stat($file);
        if ($st === false || !is_file($file)) {
            return [null, 0, null, false];
        }
        $sig = [(int) $st['mtime'], (int) $st['ctime'], (int) $st['size'], (int) $st['ino']];
        if ($o !== null && $o['ys'] === $sig && $sig[0] < $o['yat']) {
            return [$sig, $o['yat'], $o['y'], $o['ye']];
        }
        $this->parsed++;
        try {
            $parsed = Yaml::parseFile($file) ?? [];
            $error  = is_array($parsed) ? null : 'not a map';
        } catch (ParseException $e) {
            $parsed = [];
            $error  = $e->getMessage();
        }
        if ($error !== null) {
            $this->logger?->error('Collection ' . basename(dirname($file)) . ': _collection.yaml not readable, only admins may open it: ' . $error);
        }
        return [$sig, time(), is_array($parsed) ? $parsed : [], $error !== null];
    }

    private function applyPendingCollections(): void
    {
        $old     = $this->collections;
        $pending = $this->pendingCollections;
        $this->pendingCollections = [];

        if ($this->pendingNames) {
            $this->pendingNames = false;
            $root = (string) $this->collectionsRoot;
            $st   = @stat($root);
            $names = $st !== false && is_dir($root) ? $this->subdirs($root) : [];
            $n = [];
            foreach ($names as $name) {
                $name = (string) $name;
                if (isset($this->collections['n'][$name]) && !isset($pending[$name])) {
                    $n[$name] = $this->collections['n'][$name];
                    continue;
                }
                $coll = $this->scanCollection($name, $this->collections['n'][$name] ?? null, ['' => true], true);
                if ($coll !== null) {
                    $n[$name] = $coll;
                }
                unset($pending[$name]);
            }
            $this->collections = ['d' => $st !== false ? (int) $st['mtime'] : 0, 'dat' => time(), 'n' => $n];
        }

        foreach ($pending as $name => $slugs) {
            $name = (string) $name;
            $coll = $this->scanCollection($name, $this->collections['n'][$name] ?? null, ['' => true] + $slugs, true);
            if ($coll === null) {
                unset($this->collections['n'][$name]);
            } else {
                $this->collections['n'][$name] = $coll;
            }
        }
        $this->notify(null, null, $old, $this->collections);
    }

    // ─────────────────── Change notification ───────────────────

    /**
     * @param array<string, array<string, mixed>>|null $oldPages
     * @param array<string, array<string, mixed>>|null $newPages
     * @param array<string, mixed>|null $oldColl
     * @param array<string, mixed>|null $newColl
     */
    private function notify(?array $oldPages, ?array $newPages, ?array $oldColl, ?array $newColl): void
    {
        if ($this->listeners === []) {
            return;
        }
        $changes = [];
        if ($newPages !== null) {
            $oldPages ??= [];
            foreach ($newPages as $rel => $e) {
                $o   = $oldPages[$rel] ?? null;
                $dir = $this->absPage((string) $rel);
                $this->diffFiles($changes, 'page', $dir, $o !== null && $o['f'] !== null ? $o : null, $e['f'] !== null ? $e : null, [], (string) $rel);
            }
            foreach ($oldPages as $rel => $o) {
                if (!isset($newPages[$rel]) && $o['f'] !== null) {
                    $this->diffFiles($changes, 'page', $this->absPage((string) $rel), $o, null, [], (string) $rel);
                }
            }
        }
        if ($newColl !== null) {
            $oldColl ??= self::emptyCollections();
            foreach ($newColl['n'] as $name => $coll) {
                $before = $oldColl['n'][$name]['i'] ?? [];
                if (($oldColl['n'][$name]['ys'] ?? null) !== $coll['ys']) {
                    $changes[] = ['kind' => 'schema', 'op' => isset($oldColl['n'][$name]) ? 'changed' : 'added',
                        'path' => $this->collectionsRoot . '/' . $name . '/_collection.yaml', 'lang' => '', 'collection' => (string) $name, 'slug' => ''];
                }
                foreach ($coll['i'] as $slug => $item) {
                    $item['f'] = 'item.txt';
                    $prev = isset($before[$slug]) ? ['f' => 'item.txt'] + $before[$slug] : null;
                    $this->diffFiles($changes, 'item', $this->collectionsRoot . '/' . $name . '/' . $slug, $prev, $item, ['collection' => (string) $name, 'slug' => (string) $slug]);
                }
                foreach ($before as $slug => $item) {
                    if (!isset($coll['i'][$slug])) {
                        $this->diffFiles($changes, 'item', $this->collectionsRoot . '/' . $name . '/' . $slug, ['f' => 'item.txt'] + $item, null, ['collection' => (string) $name, 'slug' => (string) $slug]);
                    }
                }
            }
            foreach ($oldColl['n'] as $name => $coll) {
                if (!isset($newColl['n'][$name])) {
                    foreach ($coll['i'] as $slug => $item) {
                        $this->diffFiles($changes, 'item', $this->collectionsRoot . '/' . $name . '/' . $slug, ['f' => 'item.txt'] + $item, null, ['collection' => (string) $name, 'slug' => (string) $slug]);
                    }
                }
            }
        }
        if ($changes === []) {
            return;
        }
        foreach ($this->listeners as $listener) {
            $listener($changes);
        }
    }

    /**
     * @param list<array<string, string>> $changes
     * @param array<string, mixed>|null $o
     * @param array<string, mixed>|null $e
     * @param array<string, string> $extra
     */
    private function diffFiles(array &$changes, string $kind, string $dir, ?array $o, ?array $e, array $extra, string $rel = ''): void
    {
        $base = $extra + ($kind === 'page' ? ['dir' => $rel] : []);
        $files = static function (?array $x) use ($dir): array {
            if ($x === null) {
                return [];
            }
            $out = ['' => [$dir . '/' . $x['f'], $x['s']]];
            foreach ($x['t'] ?? [] as $code => $t) {
                $out[(string) $code] = [Languages::translationFile($dir . '/' . $x['f'], (string) $code), $t['s']];
            }
            return $out;
        };
        $before = $files($o);
        $after  = $files($e);
        foreach ($after as $lang => [$path, $sig]) {
            $prev = $before[$lang] ?? null;
            if ($prev === null || $prev[0] !== $path) {
                $changes[] = ['kind' => $kind, 'op' => 'added', 'path' => $path, 'lang' => (string) $lang] + $base;
            } elseif ($prev[1] !== $sig) {
                $changes[] = ['kind' => $kind, 'op' => 'changed', 'path' => $path, 'lang' => (string) $lang] + $base;
            }
        }
        foreach ($before as $lang => [$path]) {
            if (!isset($after[$lang]) || $after[$lang][0] !== $path) {
                $changes[] = ['kind' => $kind, 'op' => 'removed', 'path' => $path, 'lang' => (string) $lang] + $base;
            }
        }
    }
}
