<?php

declare(strict_types=1);

namespace Station0\Service;

use PDO;
use Psr\Log\LoggerInterface;
use Station0\Support\BodyBlocks;
use Station0\Support\FieldSchema;
use Station0\Support\Sqlite;

/**
 * Base of the derived SQLite stores that hold one document per content file
 * (SearchIndex, RelationIndex): opening, replacing a damaged file, the sync
 * against ContentIndex::documents() and the schema lookups. A subclass names
 * its content table and says what a page or an item puts into it.
 *
 * Tables: `meta` (the fingerprint), `docs` (one row per content file: key,
 * identity, signature `sig`, `at` = second it was read) and the subclass's
 * content table, whose rows belong to a `docs.id`.
 *
 * Freshness: sync() runs before the first query of an instance, compares the
 * stored signatures with ContentIndex::documents() (bodies included — the
 * content index holds front matter only) and reads again what changed. A
 * different fingerprint() (FORMAT, dirs, languages, schemas) reads
 * everything again.
 *
 * Trouble: a busy, locked or unopenable file means no store for this request
 * (one warning per instance), a write that fails means the stored answer
 * stays; only a file that is really damaged is replaced. Queries of a
 * subclass catch PDOException and call damaged() — never a 500.
 */
abstract class DocumentIndex
{
    /** Part of the fingerprint: raise it when the stored content changes. */
    public const FORMAT = 0;
    public const FILE   = '';

    /** Name in log messages about the store ('Search index') and about content ('Search'). */
    protected const NAME    = '';
    protected const SUBJECT = '';
    /** "<SUBJECT>: cannot <VERB> page /x: …" */
    protected const VERB = 'read';

    /** The content table and its column holding `docs.id`. */
    protected const TABLE     = '';
    protected const TABLE_DOC = '';
    /** Table counted by count() and read once when the file is opened. */
    protected const COUNTED = 'docs';
    /** Extra text columns of `docs`, filled from the extracted content (same keys). */
    protected const DOC_COLUMNS = [];

    /** Wait for readers before compact() gives up. */
    private const COMPACT_WAIT_MS = 250;

    private ?PDO $db = null;
    private bool $opened = false;
    /** Sqlite::identity() of the file this instance opened. */
    private ?int $seen = null;
    private bool $synced = false;
    private bool $warned = false;
    /** @var array<string, true> schema lookups that threw, logged once each */
    private array $schemaErrors = [];

    final public function __construct(
        private readonly ContentIndex $index,
        private readonly ContentRepository $pages,
        protected readonly CollectionRepository $collections,
        /** The SQLite file; null = in memory (tests). */
        private readonly ?string $file = null,
        /**
         * Normalized schema fields: fn ('template' | 'block', name) ⇒ list of
         * fields; ('columns', template) ⇒ block types a Layout column shows.
         * Null = no schemas (collection fields are still read).
         *
         * @var (\Closure(string, string): list<mixed>)|null
         */
        private readonly ?\Closure $schema = null,
        /** Site templates dir: manifests and block schemas are part of the fingerprint. */
        protected readonly ?string $templatesDir = null,
        protected readonly ?Languages $languages = null,
        private readonly ?LoggerInterface $logger = null,
        /** Sqlite::options() of the site config (journal mode, lock wait). */
        private readonly array $sqlite = [],
        /**
         * Page fields of the enabled plugins under their stored keys, as far
         * as the search needs them (Plugins::searchFields()).
         *
         * @var list<array<string, mixed>>
         */
        protected readonly array $pluginFields = [],
    ) {
    }

    // ─────────────────── What a subclass provides ───────────────────

    /** Create the content table (IF NOT EXISTS). */
    abstract protected function createTable(PDO $db): void;

    /**
     * Prepare the inserts of one sync: fn (docs.id, extracted content) writes
     * the document's rows (its old ones are gone by then).
     *
     * @return \Closure(int, array<mixed>): void
     */
    abstract protected function writer(PDO $db): \Closure;

    /** @return array<mixed> what writer() and DOC_COLUMNS take */
    abstract protected function extractPage(Page $page): array;

    /**
     * @param list<array<string, mixed>> $fields the collection's fields
     * @return array<mixed> what writer() and DOC_COLUMNS take
     */
    abstract protected function extractItem(CollectionItem $item, array $fields): array;

    /** Why the store can't work on this server (logged once), null = it can. */
    protected function unsupported(): ?string
    {
        return null;
    }

    // ─────────────────── Public API ───────────────────

    public function available(): bool
    {
        return $this->db() !== null;
    }

    /**
     * Bring the store in line with the content: read new and changed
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
            $fresh  = $db->query("SELECT v FROM meta WHERE k = 'fingerprint'")->fetchColumn() === $fingerprint;
            if ($fresh) {
                foreach ($db->query('SELECT key, id, sig, at FROM docs')->fetchAll(PDO::FETCH_NUM) as [$key, $id, $sig, $at]) {
                    $stored[(string) $key] = [(int) $id, (string) $sig, (int) $at];
                }
            }
            $todo = [];
            foreach ($docs as $key => $doc) {
                $s = $stored[$key] ?? null;
                // Same signature but modified in (or after) the second it was
                // read: an edit in that second may be missing — read again.
                if ($s === null || $s[1] !== $doc['sig'] || $doc['mtime'] >= $s[2]) {
                    $todo[$key] = $doc;
                }
            }
            $gone = array_diff_key($stored, $docs);
            if ($fresh && $todo === [] && $gone === []) {
                return $result;
            }

            $replaced = false;
            Sqlite::transaction($db, function (PDO $db) use ($fresh, $gone, $todo, $fingerprint, $stored, &$result, &$replaced): void {
                if (!$fresh) {
                    // Dropped, not emptied: FTS5 keeps a marker for every deleted
                    // row, so an emptied table grows with each rebuild.
                    $replaced = $db->query('SELECT 1 FROM docs LIMIT 1')->fetchColumn() !== false;
                    $db->exec('DROP TABLE ' . static::TABLE);
                    $db->exec('DROP TABLE docs');
                    $this->createTables($db);
                }
                $delRows = $db->prepare('DELETE FROM ' . static::TABLE . ' WHERE ' . static::TABLE_DOC . ' = ?');
                $delDoc  = $db->prepare('DELETE FROM docs WHERE id = ?');
                foreach ($gone as [$id]) {
                    $delRows->execute([$id]);
                    $delDoc->execute([$id]);
                    $result['removed']++;
                }
                $columns = ['key', 'kind', 'lang', 'path', 'collection', 'slug', ...static::DOC_COLUMNS, 'sig', 'at'];
                $insDoc  = $db->prepare('INSERT INTO docs (' . implode(', ', $columns) . ') VALUES (?' . str_repeat(', ?', count($columns) - 1) . ')');
                $updDoc  = $db->prepare('UPDATE docs SET ' . implode(' = ?, ', [...static::DOC_COLUMNS, 'sig', 'at']) . ' = ? WHERE id = ?');
                $write   = $this->writer($db);
                $now     = time();
                foreach ($todo as $key => $doc) {
                    $id      = $stored[$key][0] ?? null;
                    $content = $this->extract($doc);
                    if ($id !== null) {
                        $delRows->execute([$id]);
                    }
                    if ($content === null) {
                        if ($id !== null) {
                            $delDoc->execute([$id]);
                            $result['removed']++;
                        }
                        continue;
                    }
                    $extra = array_map(fn (string $column): string => $content[$column], static::DOC_COLUMNS);
                    if ($id !== null) {
                        $updDoc->execute([...$extra, $doc['sig'], $now, $id]);
                    } else {
                        $insDoc->execute([$key, $doc['kind'], $doc['lang'], $doc['path'], $doc['collection'], $doc['slug'], ...$extra, $doc['sig'], $now]);
                        $id = (int) $db->lastInsertId();
                    }
                    $write($id, $content);
                    $result['indexed']++;
                }
                $db->prepare('INSERT OR REPLACE INTO meta (k, v) VALUES (?, ?)')->execute(['fingerprint', $fingerprint]);
            });
            if ($replaced) {
                $this->compact($db);
            }
        } catch (\PDOException $e) {
            // Another process holds the write lock (or the storage failed for
            // a moment): answer from what is stored.
            $this->logger?->notice(static::NAME . ' not updated: ' . $e->getMessage());
            if (Sqlite::isCorrupt($e)) {
                $this->damaged($e);
            }
        }
        return $result;
    }

    /**
     * Read every document again (console search:rebuild, relations:rebuild).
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

    /**
     * Give back the pages of the content a full rebuild replaced, and put the
     * new ones in order: a scattered file is slow on network storage. In
     * place, no rename (not reliable there). Best effort: with a reader in the
     * way, or no room for the copy, the file stays larger and works as well.
     */
    private function compact(PDO $db): void
    {
        $wait = (int) $db->query('PRAGMA busy_timeout')->fetchColumn();
        try {
            $db->exec('PRAGMA busy_timeout = ' . min($wait, self::COMPACT_WAIT_MS));
            $db->exec('VACUUM');
        } catch (\PDOException $e) {
            if (Sqlite::isCorrupt($e)) {
                throw $e;
            }
            $this->logger?->info(static::NAME . ' not compacted: ' . $e->getMessage());
        } finally {
            $db->exec('PRAGMA busy_timeout = ' . $wait);
        }
    }

    /** Rows in the COUNTED table: indexed documents, stored references. */
    public function count(): int
    {
        $db = $this->db();
        try {
            return $db === null ? 0 : (int) $db->query('SELECT COUNT(*) FROM ' . static::COUNTED)->fetchColumn();
        } catch (\PDOException $e) {
            $this->damaged($e);
            return 0;
        }
    }

    // ─────────────────── Storage ───────────────────

    /** The open store; null = none in this request (also after damaged() dropped it). */
    protected function db(): ?PDO
    {
        if ($this->opened) {
            return $this->db;
        }
        $this->opened = true;
        $why = $this->unsupported();
        if ($why !== null) {
            $this->warn($why);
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
                $this->warn(static::NAME . ' unavailable: ' . $e->getMessage());
                return null;
            }
            $this->logger?->warning(static::NAME . ' damaged, replacing: ' . $e->getMessage());
            if (!Sqlite::replace($this->file, $this->seen)) {
                $this->warn(static::NAME . ' not replaced (being rebuilt by another request, or not writable)');
                return null;
            }
            try {
                $this->seen = Sqlite::identity($this->file);
                $this->db   = $this->open();
            } catch (\Throwable $e) {
                $this->warn(static::NAME . ' not writable: ' . $e->getMessage());
                $this->db = null;
            }
        }
        return $this->db;
    }

    /**
     * A statement failed: log once per instance. A damaged file is not used
     * any more in this request and replaced for the next one.
     */
    protected function damaged(\Throwable $e): void
    {
        $this->warn(static::NAME . ' failed: ' . $e->getMessage());
        if ($this->file === null || !Sqlite::isCorrupt($e)) {
            return;
        }
        $this->db = null;
        $result   = Sqlite::replace($this->file, $this->seen);
        if ($result === Sqlite::REPLACED) {
            $this->logger?->warning(static::NAME . ' damaged, replaced: ' . $e->getMessage());
        } elseif ($result === 0) {
            $this->logger?->warning(static::NAME . ' damaged, not replaced (lock taken or not writable): ' . $e->getMessage());
        }
    }

    private function open(): PDO
    {
        $db = Sqlite::open($this->file, $this->sqlite, 5000);
        $db->exec('CREATE TABLE IF NOT EXISTS meta (k TEXT PRIMARY KEY, v TEXT NOT NULL)');
        $this->createTables($db);
        // Integrity: a foreign / old file is wiped by the fingerprint check.
        $db->query('SELECT COUNT(*) FROM ' . static::COUNTED)->fetchColumn();
        return $db;
    }

    private function createTables(PDO $db): void
    {
        $extra = implode('', array_map(fn (string $column): string => ' ' . $column . ' TEXT NOT NULL,', static::DOC_COLUMNS));
        $db->exec('CREATE TABLE IF NOT EXISTS docs (id INTEGER PRIMARY KEY, key TEXT NOT NULL UNIQUE, kind TEXT NOT NULL,'
            . ' lang TEXT NOT NULL, path TEXT NOT NULL, collection TEXT NOT NULL, slug TEXT NOT NULL,'
            . $extra . ' sig TEXT NOT NULL, at INTEGER NOT NULL)');
        $this->createTable($db);
    }

    /** What the stored documents depend on besides the content files. */
    private function fingerprint(): string
    {
        $parts = [
            static::FORMAT,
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
        $more = $this->dependencies();
        if ($more !== []) {
            $parts[] = $more;
        }
        return sha1((string) json_encode($parts));
    }

    /** @return list<string> what else on the site changes the stored documents */
    protected function dependencies(): array
    {
        return [];
    }

    private function warn(string $message): void
    {
        if (!$this->warned) {
            $this->warned = true;
            $this->logger?->warning($message);
        }
    }

    // ─────────────────── Reading documents ───────────────────

    /**
     * @param array{kind: string, path: string, collection: string, slug: string, lang: string} $doc
     * @return array<mixed>|null null = not readable (gone)
     */
    private function extract(array $doc): ?array
    {
        try {
            if ($doc['kind'] === 'page') {
                $page = $this->pages->in($doc['lang'], true)->find($doc['path']);
                return $page === null ? null : $this->extractPage($page);
            }
            $item = $this->collections->in($doc['lang'], true)->find($doc['collection'], $doc['slug']);
            return $item === null ? null : $this->extractItem(
                $item,
                FieldSchema::normalize((array) ($this->collections->schema($doc['collection'])['fields'] ?? [])),
            );
        } catch (\Throwable $e) {
            $this->logger?->warning(static::SUBJECT . ': cannot ' . static::VERB . ' ' . $doc['kind'] . ' '
                . ($doc['path'] ?: $doc['collection'] . '/' . $doc['slug'])
                . ($doc['lang'] !== '' ? ' (' . $doc['lang'] . ')' : '') . ': ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Null = unknown (no schemas, no name, or the lookup threw — logged once
     * per schema), which is not the same as an empty list for `columns`.
     *
     * @return list<mixed>|null
     */
    protected function schemaFields(string $kind, string $name): ?array
    {
        if ($this->schema === null || $name === '') {
            return null;
        }
        try {
            return ($this->schema)($kind, $name);
        } catch (\Throwable $e) {
            if (!isset($this->schemaErrors[$kind . ':' . $name])) {
                $this->schemaErrors[$kind . ':' . $name] = true;
                $this->logger?->warning(static::SUBJECT . ": schema of {$kind} '{$name}' not readable: " . $e->getMessage());
            }
            return null;
        }
    }

    /** Asked for by schemaFields() and not readable: there is one, but nobody knows what it says. */
    protected function schemaBroken(string $kind, string $name): bool
    {
        return isset($this->schemaErrors[$kind . ':' . $name]);
    }

    /**
     * Types a Layout column of $template shows (TemplateBlocks::columns()),
     * null = unknown (no schemas, or the lookup failed).
     *
     * @return list<string>|null
     */
    protected function columnsAllowed(string $template): ?array
    {
        $list = $this->schemaFields('columns', $template);
        return $list === null ? null : array_values(array_filter($list, 'is_string'));
    }

    /**
     * The blocks of a body the site shows, in reading order: a Layout block
     * (0.60) is replaced by the blocks in its columns whose type is in
     * $columns. [] = no Layout here (collection items), null = unknown types:
     * every nested block but a layout.
     *
     * @param list<mixed>       $blocks
     * @param list<string>|null $columns
     * @return list<array<string, mixed>>
     */
    protected static function shownBlocks(array $blocks, ?array $columns): array
    {
        $shown = $columns === [] ? $blocks : BodyBlocks::flatten($blocks, $columns);
        return array_values(array_filter($shown, fn (mixed $b): bool => is_array($b) && !BodyBlocks::isContainer($b)));
    }
}
