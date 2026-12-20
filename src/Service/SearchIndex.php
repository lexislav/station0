<?php

declare(strict_types=1);

namespace Station0\Service;

use League\CommonMark\GithubFlavoredMarkdownConverter;
use PDO;
use Psr\Log\LoggerInterface;
use Station0\Support\BodyBlocks;
use Station0\Support\FieldSchema;
use Station0\Support\Sqlite;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Full-text index of pages and collection items (SQLite FTS5) in
 * `writable/cache/search.sqlite` — derived and disposable like the content
 * index it mirrors.
 *
 * One document per content file: the default file and each translation file
 * (merged over the default, as the repositories read it). Columns: title,
 * path (URL path / collection + slug), fields (text values of page fields,
 * item fields, plugin fields) and body (Markdown as plain text; block lists:
 * the text of their fields). A field with `search: false` in its schema
 * (template manifest, block schema, `_collection.yaml`) is left out.
 * Tokenizer `unicode61 remove_diacritics 2`: "cesky" finds "česky"; no
 * stemming — every query word is a prefix (`"stran"*` finds "stránky").
 *
 * Freshness: sync() runs before the first query of an instance. It compares
 * the stored signature of each document with ContentIndex::documents() (the
 * index the repositories already keep fresh: admin saves, tasks, hand edits
 * in `mtime` mode, `cache:clear` in `version` mode), indexes what changed and
 * drops what is gone. A change of the schemas (template manifests, block
 * schemas), the languages or FORMAT rebuilds everything.
 *
 * The index holds no visibility or access decisions — ContentSearch applies
 * them per result, so scheduled pages appear on time.
 */
final class SearchIndex
{
    public const FORMAT = 2;  // 2 (0.60): blocks in Layout columns
    public const FILE   = 'search.sqlite';

    /** Highest bm25 weight first: title, path, fields, body. */
    private const WEIGHTS = '10.0, 4.0, 2.0, 1.0';

    /** Body text kept per document (bytes). */
    private const MAX_BODY = 200_000;

    /** Query words used (the rest are ignored). */
    private const MAX_TERMS = 8;

    /** Unknown front-matter keys that never hold searchable text. */
    private const SKIP_KEYS = ['seo_jsonld', 'seo_canonical', 'seo_image', 'seo_subtree', 'seo_noindex', 'seo_sitemap'];

    private static ?bool $ftsAvailable = null;

    private ?PDO $db = null;
    private bool $opened = false;
    /** Sqlite::identity() of the file this instance opened. */
    private ?int $seen = null;
    private bool $synced = false;
    private bool $warned = false;
    private ?GithubFlavoredMarkdownConverter $markdown = null;

    public function __construct(
        private readonly ContentIndex $index,
        private readonly ContentRepository $pages,
        private readonly CollectionRepository $collections,
        /** The SQLite file; null = in memory (tests). */
        private readonly ?string $file = null,
        /**
         * Normalized schema fields: fn ('template' | 'block', name) ⇒ list of
         * fields — for `search: false` and field types. Null = no schemas.
         *
         * @var (\Closure(string, string): list<array<string, mixed>>)|null
         */
        private readonly ?\Closure $schema = null,
        /** Site templates dir: manifests and block schemas are part of the fingerprint. */
        private readonly ?string $templatesDir = null,
        private readonly ?Languages $languages = null,
        private readonly ?LoggerInterface $logger = null,
        /** Sqlite::options() of the site config (journal mode, lock wait). */
        private readonly array $sqlite = [],
    ) {
    }

    /** FTS5 with the unicode61 tokenizer is compiled into PHP's SQLite. */
    public static function ftsAvailable(): bool
    {
        if (self::$ftsAvailable === null) {
            try {
                $db = new PDO('sqlite::memory:');
                $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
                $db->exec("CREATE VIRTUAL TABLE t USING fts5(a, tokenize = 'unicode61 remove_diacritics 2')");
                self::$ftsAvailable = true;
            } catch (\Throwable) {
                self::$ftsAvailable = false;
            }
        }
        return self::$ftsAvailable;
    }

    public function available(): bool
    {
        return $this->db() !== null;
    }

    /**
     * FTS5 query for what a visitor typed: each word (letters / digits) a
     * quoted prefix term, all required. Null when nothing is left. User input
     * never reaches FTS5 syntax (operators, columns, NEAR…).
     */
    public static function matchExpression(string $query): ?string
    {
        if (!preg_match_all('/[\p{L}\p{N}]+/u', $query, $m)) {
            return null;
        }
        $terms = array_slice(array_values(array_unique(array_map('mb_strtolower', $m[0]))), 0, self::MAX_TERMS);
        return implode(' ', array_map(fn (string $t): string => '"' . $t . '"*', $terms));
    }

    /** FTS highlight / snippet output as HTML: escaped, only `<mark>` added. */
    public static function markedHtml(string $text): string
    {
        $html = htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        // An unbalanced marker (snippet cut) must not leave a <mark> open.
        $html = strtr($html, ["\x01" => '<mark>', "\x02" => '</mark>']);
        $open = substr_count($html, '<mark>') - substr_count($html, '</mark>');
        return $open > 0 ? $html . str_repeat('</mark>', $open) : $html;
    }

    /**
     * Ranked matches (best first), before visibility / access rules.
     *
     * @param list<string>|null $langs document languages ('' = the content file); null = all
     * @param list<string>|null $kinds 'page' / 'item'; null = both
     * @return list<array{key: string, kind: string, lang: string, path: string, collection: string, slug: string,
     *                    title: string, titleHtml: string, snippetHtml: string, score: float}>
     */
    public function search(string $query, ?array $langs = null, ?array $kinds = null, int $limit = 200): array
    {
        $match = self::matchExpression($query);
        if ($match === null || $limit < 1) {
            return [];
        }
        $db = $this->db();
        if ($db === null) {
            return [];
        }
        if (!$this->synced) {
            $this->sync();
        }
        $where  = ['fts MATCH ?'];
        $params = [$match];
        foreach (['d.lang' => $langs, 'd.kind' => $kinds] as $col => $values) {
            if ($values === null) {
                continue;
            }
            if ($values === []) {
                return [];
            }
            $where[] = $col . ' IN (' . implode(',', array_fill(0, count($values), '?')) . ')';
            array_push($params, ...array_values($values));
        }
        $params[] = $limit;
        $sql = 'SELECT d.key, d.kind, d.lang, d.path, d.collection, d.slug, d.title,'
            . " highlight(fts, 0, char(1), char(2)) AS title_hl,"
            . " snippet(fts, 3, char(1), char(2), '…', 16) AS body_snip,"
            . " snippet(fts, 2, char(1), char(2), '…', 16) AS fields_snip,"
            . ' bm25(fts, ' . self::WEIGHTS . ') AS score'
            . ' FROM fts JOIN docs d ON d.id = fts.rowid WHERE ' . implode(' AND ', $where)
            . ' ORDER BY score LIMIT ?';
        try {
            $stmt = $db->prepare($sql);
            $stmt->execute($params);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (\PDOException $e) {
            $this->damaged($e);
            return [];
        }
        $out = [];
        foreach ($rows as $r) {
            $snippet = (string) $r['body_snip'];
            if (!str_contains($snippet, "\x01") && str_contains((string) $r['fields_snip'], "\x01")) {
                $snippet = (string) $r['fields_snip'];
            }
            $out[] = [
                'key'         => (string) $r['key'],
                'kind'        => (string) $r['kind'],
                'lang'        => (string) $r['lang'],
                'path'        => (string) $r['path'],
                'collection'  => (string) $r['collection'],
                'slug'        => (string) $r['slug'],
                'title'       => (string) $r['title'],
                'titleHtml'   => self::markedHtml((string) $r['title_hl']),
                'snippetHtml' => self::markedHtml($snippet),
                'score'       => (float) $r['score'],
            ];
        }
        return $out;
    }

    /**
     * Bring the index in line with the content: index new and changed
     * documents, drop removed ones. Once per instance unless $force.
     *
     * @return array{indexed: int, removed: int, documents: int}
     */
    public function sync(bool $force = false): array
    {
        $result = ['indexed' => 0, 'removed' => 0, 'documents' => 0];
        if ($this->synced && !$force) {
            return $result;
        }
        $db = $this->db();
        if ($db === null) {
            return $result;
        }
        $this->synced = true;

        $docs = $this->index->documents();
        $result['documents'] = count($docs);
        $fingerprint = $this->fingerprint();

        try {
            $stored = [];
            $fresh  = $this->meta('fingerprint') === $fingerprint;
            if ($fresh) {
                foreach ($db->query('SELECT key, id, sig, at FROM docs')->fetchAll(PDO::FETCH_NUM) as [$key, $id, $sig, $at]) {
                    $stored[(string) $key] = [(int) $id, (string) $sig, (int) $at];
                }
            }
            $todo = [];
            foreach ($docs as $key => $doc) {
                $s = $stored[$key] ?? null;
                // Same signature but modified in (or after) the second it was
                // indexed: an edit in that second may be missing — index again.
                if ($s === null || $s[1] !== $doc['sig'] || $doc['mtime'] >= $s[2]) {
                    $todo[$key] = $doc;
                }
            }
            $gone = array_diff_key($stored, $docs);
            if ($fresh && $todo === [] && $gone === []) {
                return $result;
            }

            Sqlite::transaction($db, function (PDO $db) use ($fresh, $gone, $todo, $fingerprint, &$stored, &$result): void {
                if (!$fresh) {
                    $db->exec('DELETE FROM docs');
                    $db->exec('DELETE FROM fts');
                }
                $delDoc = $db->prepare('DELETE FROM docs WHERE id = ?');
                $delFts = $db->prepare('DELETE FROM fts WHERE rowid = ?');
                foreach ($gone as [$id]) {
                    $delFts->execute([$id]);
                    $delDoc->execute([$id]);
                    $result['removed']++;
                }
                $insDoc = $db->prepare('INSERT INTO docs (key, kind, lang, path, collection, slug, title, sig, at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
                $updDoc = $db->prepare('UPDATE docs SET title = ?, sig = ?, at = ? WHERE id = ?');
                $insFts = $db->prepare('INSERT INTO fts (rowid, title, path, fields, body) VALUES (?, ?, ?, ?, ?)');
                $now    = time();
                foreach ($todo as $key => $doc) {
                    $id   = $stored[$key][0] ?? null;
                    $text = $this->extract($doc);
                    if ($id !== null) {
                        $delFts->execute([$id]);
                        if ($text === null) {
                            $delDoc->execute([$id]);
                            $result['removed']++;
                            continue;
                        }
                        $updDoc->execute([$text['title'], $doc['sig'], $now, $id]);
                    } elseif ($text === null) {
                        continue;
                    } else {
                        $insDoc->execute([$key, $doc['kind'], $doc['lang'], $doc['path'], $doc['collection'], $doc['slug'], $text['title'], $doc['sig'], $now]);
                        $id = (int) $db->lastInsertId();
                    }
                    $insFts->execute([$id, $text['title'], $text['path'], $text['fields'], $text['body']]);
                    $result['indexed']++;
                }
                $db->prepare('INSERT OR REPLACE INTO meta (k, v) VALUES (?, ?)')->execute(['fingerprint', $fingerprint]);
            });
        } catch (\PDOException $e) {
            // Another process holds the write lock (or the storage failed for
            // a moment): answer from what is stored.
            $this->logger?->notice('Search index not updated: ' . $e->getMessage());
            if (Sqlite::isCorrupt($e)) {
                $this->damaged($e);
            }
        }
        return $result;
    }

    /**
     * Drop everything and index all documents again (console search:rebuild).
     *
     * @return array{indexed: int, removed: int, documents: int}
     */
    public function rebuild(): array
    {
        $db = $this->db();
        if ($db === null) {
            return ['indexed' => 0, 'removed' => 0, 'documents' => 0];
        }
        $db->exec("DELETE FROM meta WHERE k = 'fingerprint'");
        return $this->sync(true);
    }

    /** Number of indexed documents. */
    public function count(): int
    {
        $db = $this->db();
        try {
            return $db === null ? 0 : (int) $db->query('SELECT COUNT(*) FROM docs')->fetchColumn();
        } catch (\PDOException $e) {
            $this->damaged($e);
            return 0;
        }
    }

    // ─────────────────── Storage ───────────────────

    private function db(): ?PDO
    {
        if ($this->opened) {
            return $this->db;
        }
        $this->opened = true;
        if (!self::ftsAvailable()) {
            $this->warn('Search unavailable: the PHP SQLite build has no FTS5');
            return null;
        }
        $this->seen = Sqlite::identity($this->file);
        try {
            $this->db = $this->open();
        } catch (\Throwable $e) {
            // Busy, locked, I/O: answer without the index this time; the file
            // stays (other requests may have it open). Only a damaged file is
            // replaced — it is disposable.
            if ($this->file === null || !Sqlite::isCorrupt($e)) {
                $this->warn('Search index unavailable: ' . $e->getMessage());
                return null;
            }
            $this->logger?->warning('Search index damaged, replacing: ' . $e->getMessage());
            if (!Sqlite::replace($this->file, $this->seen)) {
                $this->warn('Search index not replaced (being rebuilt by another request, or not writable)');
                return null;
            }
            try {
                $this->seen = Sqlite::identity($this->file);
                $this->db   = $this->open();
            } catch (\Throwable $e) {
                $this->warn('Search index not writable: ' . $e->getMessage());
                $this->db = null;
            }
        }
        return $this->db;
    }

    /**
     * A statement failed: log once per instance and stop using the store for
     * this request. A damaged file is replaced for the next one.
     */
    private function damaged(\Throwable $e): void
    {
        $this->warn('Search index failed: ' . $e->getMessage());
        if ($this->file === null || !Sqlite::isCorrupt($e)) {
            return;
        }
        $this->db = null;
        $result   = Sqlite::replace($this->file, $this->seen);
        if ($result === Sqlite::REPLACED) {
            $this->logger?->warning('Search index damaged, replaced: ' . $e->getMessage());
        } elseif ($result === 0) {
            $this->logger?->warning('Search index damaged, not replaced (lock taken or not writable): ' . $e->getMessage());
        }
    }

    private function open(): PDO
    {
        $db = Sqlite::open($this->file, $this->sqlite, 5000);
        $db->exec('CREATE TABLE IF NOT EXISTS meta (k TEXT PRIMARY KEY, v TEXT NOT NULL)');
        $db->exec('CREATE TABLE IF NOT EXISTS docs (id INTEGER PRIMARY KEY, key TEXT NOT NULL UNIQUE, kind TEXT NOT NULL,'
            . ' lang TEXT NOT NULL, path TEXT NOT NULL, collection TEXT NOT NULL, slug TEXT NOT NULL,'
            . ' title TEXT NOT NULL, sig TEXT NOT NULL, at INTEGER NOT NULL)');
        $db->exec("CREATE VIRTUAL TABLE IF NOT EXISTS fts USING fts5(title, path, fields, body,"
            . " tokenize = 'unicode61 remove_diacritics 2')");
        // Integrity: a foreign / old file is wiped by the fingerprint check.
        $db->query('SELECT COUNT(*) FROM docs')->fetchColumn();
        return $db;
    }

    private function meta(string $key): ?string
    {
        $stmt = $this->db->prepare('SELECT v FROM meta WHERE k = ?');
        $stmt->execute([$key]);
        $v = $stmt->fetchColumn();
        return $v === false ? null : (string) $v;
    }

    /** What the stored documents depend on besides the content files. */
    private function fingerprint(): string
    {
        $parts = [
            self::FORMAT,
            $this->index->pagesDir(),
            $this->index->collectionsDir(),
            $this->languages?->enabled() ? $this->languages->codes() : [],
        ];
        if ($this->templatesDir !== null) {
            $files = [...(glob($this->templatesDir . '/*.blocks.yaml') ?: []), ...(glob($this->templatesDir . '/blocks/*/schema.yaml') ?: [])];
            sort($files);
            foreach ($files as $f) {
                // Content, not mtime: a deploy that uploads unchanged files keeps the index (0.60.1).
                $parts[] = [substr($f, strlen($this->templatesDir)), (string) @hash_file('xxh128', $f)];
            }
        }
        return sha1((string) json_encode($parts));
    }

    private function warn(string $message): void
    {
        if (!$this->warned) {
            $this->warned = true;
            $this->logger?->warning($message);
        }
    }

    // ─────────────────── Text extraction ───────────────────

    /**
     * @param array{kind: string, path: string, collection: string, slug: string, lang: string} $doc
     * @return array{title: string, path: string, fields: string, body: string}|null null = not readable (gone)
     */
    private function extract(array $doc): ?array
    {
        try {
            if ($doc['kind'] === 'page') {
                $page = $this->pages->in($doc['lang'], true)->find($doc['path']);
                if ($page === null) {
                    return null;
                }
                $fields = $this->schemaFields('template', $page->template);
                $text   = [$page->metatitle ?? '', $this->fieldText($page->extra, $fields, true)];
                // Own slug only: ancestors would make every sub-page match its section's name.
                $path   = [$page->urlPath === '/' ? '' : basename($page->urlPath), $page->translatedSlug ?? ''];
                return $this->row($page->title, $path, $text, $page->body, $this->columnsAllowed($page->template));
            }
            $item = $this->collections->in($doc['lang'], true)->find($doc['collection'], $doc['slug']);
            if ($item === null) {
                return null;
            }
            $schema = $this->collections->schema($doc['collection']);
            $fields = FieldSchema::normalize((array) ($schema['fields'] ?? []));
            $label  = is_string($schema['label'] ?? null) ? $schema['label'] : '';
            return $this->row($item->title, [$doc['collection'], $label, $doc['slug']], [$this->fieldText($item->extra, $fields, true)], $item->body, []);
        } catch (\Throwable $e) {
            $this->logger?->warning('Search: cannot index ' . $doc['kind'] . ' ' . ($doc['path'] ?: $doc['collection'] . '/' . $doc['slug'])
                . ($doc['lang'] !== '' ? ' (' . $doc['lang'] . ')' : '') . ': ' . $e->getMessage());
            return null;
        }
    }

    /**
     * @param list<string> $path
     * @param list<string> $fields
     * @return array{title: string, path: string, fields: string, body: string}
     */
    private function row(string $title, array $path, array $fields, string $body, ?array $columns): array
    {
        $pathText = preg_replace('~[/_\-.]+~', ' ', implode(' ', $path)) ?? '';
        $bodyText = $this->bodyText($body, $columns);
        if (strlen($bodyText) > self::MAX_BODY) {
            $bodyText = mb_strcut($bodyText, 0, self::MAX_BODY, 'UTF-8');
        }
        return [
            'title'  => self::clean($title),
            'path'   => self::clean($pathText),
            'fields' => self::clean(implode(' ', $fields)),
            'body'   => $bodyText,
        ];
    }

    /**
     * Types a Layout column of $template shows (TemplateBlocks::columns()),
     * null = unknown (no schemas: every nested block but a layout).
     *
     * @return list<string>|null
     */
    private function columnsAllowed(string $template): ?array
    {
        $list = $this->schemaFields('columns', $template);
        return $list === null ? null : array_values(array_filter($list, 'is_string'));
    }

    /**
     * Plain text of a body: Markdown, or a YAML list of blocks — the blocks
     * of Layout columns included (0.60), except those the site does not show
     * there ($columns = types a column renders; [] = no Layout, collections).
     *
     * @param list<string>|null $columns
     */
    private function bodyText(string $body, ?array $columns = null): string
    {
        $body = trim($body);
        if ($body === '') {
            return '';
        }
        $blocks = null;
        try {
            $data = Yaml::parse($body);
            if (is_array($data) && array_is_list($data) && isset($data[0]['type'])) {
                $blocks = $data;
            }
        } catch (ParseException) {
        }
        if ($blocks === null) {
            return $this->markdownText($body);
        }
        $out = [];
        $blocks = $columns === []
            ? array_filter($blocks, fn ($b): bool => !BodyBlocks::isContainer($b))
            : BodyBlocks::flatten($blocks, $columns ?? self::anyButColumns($blocks));
        foreach ($blocks as $block) {
            if (!is_array($block)) {
                continue;
            }
            $type = is_string($block['type'] ?? null) ? $block['type'] : 'text';
            if ($type === 'text') {
                $out[] = $this->markdownText((string) ($block['body'] ?? ''));
                continue;
            }
            unset($block['type']);
            $out[] = $this->fieldText($block, $this->schemaFields('block', $type), true);
        }
        return self::clean(implode("\n", $out));
    }

    /**
     * Searchable text of stored field values. Declared fields count by type
     * (text / textarea / markdown / list; `search: false` skips one); undeclared keys
     * (plugin fields, free-form front matter) by what the value looks like.
     *
     * @param array<string, mixed> $values
     * @param list<array<string, mixed>>|null $fields null = no schema known
     */
    private function fieldText(array $values, ?array $fields, bool $markdown): string
    {
        $byName = [];
        foreach ($fields ?? [] as $f) {
            if (isset($f['name'])) {
                $byName[strtolower((string) $f['name'])] = $f;
            }
        }
        $out = [];
        foreach ($values as $key => $value) {
            $key   = strtolower((string) $key);
            $field = $byName[$key] ?? null;
            if ($field === null) {
                if (!in_array($key, self::SKIP_KEYS, true)) {
                    $out[] = $this->looseText($value);
                }
                continue;
            }
            if (($field['search'] ?? true) === false) {
                continue;
            }
            switch ($field['type'] ?? 'text') {
                case 'text':
                    $out[] = is_scalar($value) ? (string) $value : '';
                    break;
                case 'textarea':
                    $out[] = is_scalar($value) ? ($markdown ? $this->markdownText((string) $value) : (string) $value) : '';
                    break;
                case 'markdown':
                    $out[] = is_scalar($value) ? $this->markdownText((string) $value) : '';
                    break;
                case 'list':
                    foreach (is_array($value) ? $value : [] as $row) {
                        $out[] = is_array($row)
                            ? $this->fieldText($row, (array) ($field['item_fields'] ?? []), $markdown)
                            : $this->looseText($row);
                    }
                    break;
                default:
                    // select (stored slug / path), image, file, number, boolean, color: no text.
                    break;
            }
        }
        return implode(' ', array_filter($out, fn (string $s): bool => $s !== ''));
    }

    /** Text in a value of unknown type: strings that read as words, not as files, URLs, numbers or flags. */
    private function looseText(mixed $value): string
    {
        if (is_array($value)) {
            return implode(' ', array_filter(array_map(fn ($v): string => $this->looseText($v), $value), fn (string $s): bool => $s !== ''));
        }
        if (!is_string($value)) {
            return '';
        }
        $v = trim($value);
        if ($v === '' || preg_match('/^(true|false|null|yes|no|-?\d+([.,]\d+)?|#[0-9a-f]{3,8}|\d{4}-\d\d-\d\d.*)$/i', $v)
            || ($v[0] === '{' || $v[0] === '[')
            || (!preg_match('/\s/', $v) && (str_contains($v, '/') || preg_match('/\.[a-z0-9]{2,5}$/i', $v)))) {
            return '';
        }
        return $v;
    }

    private function markdownText(string $markdown): string
    {
        if (trim($markdown) === '') {
            return '';
        }
        $this->markdown ??= new GithubFlavoredMarkdownConverter(['html_input' => 'strip', 'allow_unsafe_links' => false]);
        try {
            $html = (string) $this->markdown->convert($markdown);
        } catch (\Throwable) {
            return self::clean($markdown);
        }
        $html = preg_replace('~<(script|style)\b.*?</\1>~is', ' ', $html) ?? $html;
        // Image alt text is content too.
        $html = preg_replace('~<img\b[^>]*\balt="([^"]*)"[^>]*>~i', ' $1 ', $html) ?? $html;
        // Block boundaries become spaces; inline tags (<strong>x</strong>,) do not.
        $html = preg_replace('~<(/?(?:p|div|li|h[1-6]|br|hr|tr|td|th|blockquote|pre|ul|ol|table|dt|dd|figure|figcaption)\b)~i', ' <$1', $html) ?? $html;
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return self::clean($text);
    }

    /** Collapsed whitespace, no control bytes (the highlight markers are \x01 / \x02). */
    private static function clean(string $text): string
    {
        $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/', ' ', $text) ?? '';
        return trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
    }

    /**
     * Every block type nested in a body's layouts but `columns` (no
     * allow-list known).
     *
     * @param list<mixed> $blocks
     * @return list<string>
     */
    private static function anyButColumns(array $blocks): array
    {
        $types = [];
        BodyBlocks::each(array_values(array_filter($blocks, 'is_array')), function (array $b) use (&$types): void {
            $types[] = (string) $b['type'];
        });
        return array_values(array_diff(array_unique($types), [BodyBlocks::COLUMNS]));
    }

    /** @return list<array<string, mixed>>|null */
    private function schemaFields(string $kind, string $name): ?array
    {
        if ($this->schema === null || $name === '') {
            return null;
        }
        try {
            return ($this->schema)($kind, $name);
        } catch (\Throwable) {
            return null;
        }
    }
}
