<?php

declare(strict_types=1);

namespace Station0\Service;

use PDO;
use Psr\Log\LoggerInterface;
use Station0\Support\BodyBlocks;
use Station0\Support\FieldSchema;
use Station0\Support\Sqlite;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Reverse relations — which pages and collection items point at a page or
 * an item through a `select` field with `options_from` — in
 * `writable/cache/relations.sqlite`. Derived and disposable like the content
 * index it mirrors; plain SQLite (no FTS5 needed).
 *
 * Sources, each read by its schema:
 * - page fields (`<template>.blocks.yaml` `fields`),
 * - collection item fields (`_collection.yaml` `fields`),
 * - block fields in page and item bodies (`blocks/<type>/schema.yaml`),
 * including `list` sub-fields ("related articles" = a list with a select).
 * A value of `options_from: collection:<name>` targets the item
 * `<name>/<slug>`, `collections[:a,b]` the item named by the value
 * (`<name>/<slug>`), `pages[:/parent]` the page at that folder path.
 *
 * One document per content file, as in the search index: the default file
 * and each translation (merged over the default the way the repositories
 * read it, so shared fields appear in both). referrers() answers for one
 * language: an entity counts through its translation when it has one in
 * that language, else through its default file.
 *
 * Freshness: sync() before the first lookup of an instance compares stored
 * signatures with ContentIndex::documents() and re-reads only what changed
 * (bodies included — the content index holds front matter only). A change
 * of the schemas (template manifests, block schemas), the languages or
 * FORMAT re-reads everything; collection schemas are part of each item's
 * signature.
 *
 * Stores no visibility or access decisions; ContentQuery applies them.
 */
final class RelationIndex
{
    public const FORMAT = 2;  // 2 (0.60): blocks in Layout columns
    public const FILE   = 'relations.sqlite';

    private ?PDO $db = null;
    private bool $opened = false;
    /** Sqlite::identity() of the file this instance opened. */
    private ?int $seen = null;
    private bool $synced = false;
    private bool $warned = false;
    /** @var array<string, true> schema lookups that threw, logged once each */
    private array $schemaErrors = [];

    public function __construct(
        private readonly ContentIndex $index,
        private readonly ContentRepository $pages,
        private readonly CollectionRepository $collections,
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
        private readonly ?string $templatesDir = null,
        private readonly ?Languages $languages = null,
        private readonly ?LoggerInterface $logger = null,
        /** Sqlite::options() of the site config (journal mode, lock wait). */
        private readonly array $sqlite = [],
    ) {
    }

    public function available(): bool
    {
        return $this->db() !== null;
    }

    /**
     * Who points at $target in $lang ('' = the default language).
     * $kind 'page' + folder path (`/blog/post`), or 'item' + `<collection>/<slug>`.
     * Entities come in a stable order: pages by path, then items by
     * collection and slug; `fields` lists the fields that hold the reference
     * (`author`, `related`, `<block type>.<field>`).
     *
     * @return list<array{kind: string, path: string, collection: string, slug: string, fields: list<string>}>
     */
    public function referrers(string $kind, string $target, string $lang = ''): array
    {
        $target = self::normalizeTarget($kind, $target);
        $db     = $this->db();
        if ($target === null || $db === null) {
            return [];
        }
        $this->sync();
        if ($this->db === null) {
            return [];
        }
        if ($this->languages === null || !$this->languages->enabled() || $this->languages->isDefault($lang)) {
            $lang = '';
        }

        try {
            return $this->lookup($db, $kind, $target, $lang);
        } catch (\PDOException $e) {
            // Never a 500 for a relation lookup: no referrers this time.
            $this->damaged($e);
            return [];
        }
    }

    /** @return list<array{kind: string, path: string, collection: string, slug: string, fields: list<string>}> */
    private function lookup(PDO $db, string $kind, string $target, string $lang): array
    {
        $stmt = $db->prepare('SELECT d.kind, d.path, d.collection, d.slug, d.lang, r.field FROM refs r JOIN docs d ON d.id = r.doc'
            . ' WHERE r.kind = ? AND r.target = ? AND d.lang IN (\'\', ?) ORDER BY d.kind, d.path, d.collection, d.slug, r.field');
        $stmt->execute([$kind, $target, $lang]);

        // entity ⇒ [row, fields by language]
        $hits = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $entity = $row['kind'] === 'page' ? 'p' . $row['path'] : 'i' . $row['collection'] . '/' . $row['slug'];
            $hits[$entity] ??= ['row' => $row, 'langs' => []];
            $hits[$entity]['langs'][(string) $row['lang']][] = (string) $row['field'];
        }

        $hasDoc = $db->prepare('SELECT 1 FROM docs WHERE key = ?');
        $out    = [];
        foreach ($hits as $hit) {
            $row = $hit['row'];
            if ($lang !== '' && isset($hit['langs'][$lang])) {
                $fields = $hit['langs'][$lang];
            } else {
                // Only the default file refers to it: does a translation (which wins) exist?
                if ($lang !== '') {
                    $hasDoc->execute([self::docKey($row['kind'], $row['path'], $row['collection'], $row['slug'], $lang)]);
                    if ($hasDoc->fetchColumn() !== false) {
                        continue;
                    }
                }
                $fields = $hit['langs'][''] ?? [];
            }
            if ($fields === []) {
                continue;
            }
            $out[] = [
                'kind'       => (string) $row['kind'],
                'path'       => (string) $row['path'],
                'collection' => (string) $row['collection'],
                'slug'       => (string) $row['slug'],
                'fields'     => array_values(array_unique($fields)),
            ];
        }
        return $out;
    }

    /**
     * Bring the store in line with the content. Once per instance unless $force.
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
                // Modified in (or after) the second it was read: read again.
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
                    $db->exec('DELETE FROM refs');
                    $db->exec('DELETE FROM docs');
                    $stored = [];
                }
                $delRefs = $db->prepare('DELETE FROM refs WHERE doc = ?');
                $delDoc  = $db->prepare('DELETE FROM docs WHERE id = ?');
                foreach ($gone as [$id]) {
                    $delRefs->execute([$id]);
                    $delDoc->execute([$id]);
                    $result['removed']++;
                }
                $insDoc = $db->prepare('INSERT INTO docs (key, kind, lang, path, collection, slug, sig, at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
                $updDoc = $db->prepare('UPDATE docs SET sig = ?, at = ? WHERE id = ?');
                $insRef = $db->prepare('INSERT OR IGNORE INTO refs (doc, kind, target, field) VALUES (?, ?, ?, ?)');
                $now    = time();
                foreach ($todo as $key => $doc) {
                    $id   = $stored[$key][0] ?? null;
                    $refs = $this->extract($doc);
                    if ($id !== null) {
                        $delRefs->execute([$id]);
                        if ($refs === null) {
                            $delDoc->execute([$id]);
                            $result['removed']++;
                            continue;
                        }
                        $updDoc->execute([$doc['sig'], $now, $id]);
                    } elseif ($refs === null) {
                        continue;
                    } else {
                        $insDoc->execute([$key, $doc['kind'], $doc['lang'], $doc['path'], $doc['collection'], $doc['slug'], $doc['sig'], $now]);
                        $id = (int) $db->lastInsertId();
                    }
                    foreach ($refs as [$kind, $target, $field]) {
                        $insRef->execute([$id, $kind, $target, $field]);
                    }
                    $result['indexed']++;
                }
                $db->prepare('INSERT OR REPLACE INTO meta (k, v) VALUES (?, ?)')->execute(['fingerprint', $fingerprint]);
            });
        } catch (\PDOException $e) {
            // Another process holds the write lock (or the storage failed for
            // a moment): answer from what is stored.
            $this->logger?->notice('Relation index not updated: ' . $e->getMessage());
            if (Sqlite::isCorrupt($e)) {
                $this->damaged($e);
            }
        }
        return $result;
    }

    /**
     * Read every document again (console relations:rebuild).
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

    /** Number of stored references. */
    public function count(): int
    {
        $db = $this->db();
        try {
            return $db === null ? 0 : (int) $db->query('SELECT COUNT(*) FROM refs')->fetchColumn();
        } catch (\PDOException $e) {
            $this->damaged($e);
            return 0;
        }
    }

    /**
     * The stored form of a relation target: a page's folder path
     * (`/blog/post`, `/` for the homepage) or an item's `<collection>/<slug>`;
     * null when $value cannot name one.
     */
    public static function normalizeTarget(string $kind, string $value): ?string
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        if ($kind === 'page') {
            return '/' . trim($value, '/');
        }
        if ($kind === 'item') {
            $parts = explode('/', trim($value, '/'));
            return count($parts) === 2 && $parts[0] !== '' && $parts[1] !== '' ? $parts[0] . '/' . $parts[1] : null;
        }
        return null;
    }

    // ─────────────────── Extraction ───────────────────

    /**
     * References held by one document: [kind, target, field].
     *
     * @param array{kind: string, path: string, collection: string, slug: string, lang: string} $doc
     * @return list<array{string, string, string}>|null null = not readable (gone)
     */
    private function extract(array $doc): ?array
    {
        try {
            $refs = [];
            if ($doc['kind'] === 'page') {
                $page = $this->pages->in($doc['lang'], true)->find($doc['path']);
                if ($page === null) {
                    return null;
                }
                $this->fieldRefs($page->extra, $this->schemaFields('template', $page->template) ?? [], '', $refs);
                $this->bodyRefs($page->body, $refs, $this->columnsAllowed($page->template));
            } else {
                $item = $this->collections->in($doc['lang'], true)->find($doc['collection'], $doc['slug']);
                if ($item === null) {
                    return null;
                }
                $fields = FieldSchema::normalize((array) ($this->collections->schema($doc['collection'])['fields'] ?? []));
                $this->fieldRefs($item->extra, $fields, '', $refs);
                $this->bodyRefs($item->body, $refs, []);
            }
            return array_values($refs);
        } catch (\Throwable $e) {
            $this->logger?->warning('Relations: cannot read ' . $doc['kind'] . ' ' . ($doc['path'] ?: $doc['collection'] . '/' . $doc['slug'])
                . ($doc['lang'] !== '' ? ' (' . $doc['lang'] . ')' : '') . ': ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Types a Layout column of $template shows (TemplateBlocks::columns()),
     * null = unknown (no schemas, or the lookup failed: every nested block
     * but a layout).
     *
     * @return list<string>|null
     */
    private function columnsAllowed(string $template): ?array
    {
        $list = $this->schemaFields('columns', $template);
        return $list === null ? null : array_values(array_filter($list, 'is_string'));
    }

    /**
     * References in the blocks of a block-list body (a Markdown body has
     * none), blocks of Layout columns included (0.60) except those the site
     * does not show ($columns: types a column renders, [] = no Layout).
     * Field keys stay `<type>.<field>` (no column), so `via` matches anywhere.
     *
     * @param list<string>|null $columns
     */
    private function bodyRefs(string $body, array &$refs, ?array $columns = null): void
    {
        $body = trim($body);
        if ($body === '' || !str_starts_with($body, '-')) {
            return;
        }
        try {
            $blocks = Yaml::parse($body);
        } catch (ParseException) {
            return;
        }
        if (!is_array($blocks) || !array_is_list($blocks)) {
            return;
        }
        $blocks = array_values(array_filter($blocks, 'is_array'));
        if ($columns === []) {
            $blocks = array_filter($blocks, fn (array $b): bool => !BodyBlocks::isContainer($b));
        } else {
            if ($columns === null) {
                $columns = [];
                BodyBlocks::each($blocks, function (array $b, array $path) use (&$columns): void {
                    if (count($path) > 1) {
                        $columns[] = (string) $b['type'];
                    }
                });
                $columns = array_values(array_diff($columns, [BodyBlocks::COLUMNS]));
            }
            $blocks = BodyBlocks::flatten($blocks, $columns);
        }
        foreach ($blocks as $block) {
            if (!is_array($block) || !is_string($block['type'] ?? null) || $block['type'] === 'text') {
                continue;
            }
            $this->fieldRefs($block, $this->schemaFields('block', $block['type']) ?? [], $block['type'] . '.', $refs);
        }
    }

    /**
     * References in stored values by their schema: `select` fields with
     * `options_from`, also inside `list` rows (named after the list field).
     *
     * @param array<string, mixed>       $values
     * @param list<array<string, mixed>> $fields
     * @param array<string, array{string, string, string}> $refs
     */
    private function fieldRefs(array $values, array $fields, string $prefix, array &$refs, ?string $as = null): void
    {
        $lower = array_change_key_case($values, CASE_LOWER);
        foreach ($fields as $field) {
            $name  = strtolower((string) ($field['name'] ?? ''));
            $value = $lower[$name] ?? null;
            if ($name === '' || $value === null) {
                continue;
            }
            $label = $as ?? $prefix . $name;
            $type  = $field['type'] ?? 'text';
            if ($type === 'list') {
                foreach (is_array($value) ? $value : [] as $row) {
                    if (is_array($row)) {
                        $this->fieldRefs($row, (array) ($field['item_fields'] ?? []), $prefix, $refs, $label);
                    }
                }
                continue;
            }
            if ($type !== 'select' || !is_string($field['options_from'] ?? null)) {
                continue;
            }
            foreach (FieldSchema::isMultiple($field) ? FieldSchema::multiValues($value) : (is_array($value) ? $value : [$value]) as $v) {
                if (!is_scalar($v)) {
                    continue;
                }
                $ref = self::target((string) $field['options_from'], (string) $v);
                if ($ref !== null) {
                    $refs[$ref[0] . "\0" . $ref[1] . "\0" . $label] = [$ref[0], $ref[1], $label];
                }
            }
        }
    }

    /**
     * What a select value of the data source $source points at.
     *
     * @return array{string, string}|null [kind, target]
     */
    public static function target(string $source, string $value): ?array
    {
        [$kind, $arg] = array_pad(explode(':', $source, 2), 2, '');
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        $target = match (strtolower(trim($kind))) {
            'collection'  => trim($arg) !== '' && !str_contains($value, '/') ? ['item', trim($arg) . '/' . $value] : null,
            'collections' => ['item', $value],
            'pages'       => ['page', $value],
            default       => null,
        };
        if ($target === null) {
            return null;
        }
        $normalized = self::normalizeTarget($target[0], $target[1]);
        return $normalized !== null ? [$target[0], $normalized] : null;
    }

    /**
     * Null = unknown (no schemas, no name, or the lookup threw — logged once
     * per schema), which is not the same as an empty list for `columns`.
     *
     * @return list<mixed>|null
     */
    private function schemaFields(string $kind, string $name): ?array
    {
        if ($this->schema === null || $name === '') {
            return null;
        }
        try {
            return ($this->schema)($kind, $name);
        } catch (\Throwable $e) {
            if (!isset($this->schemaErrors[$kind . ':' . $name])) {
                $this->schemaErrors[$kind . ':' . $name] = true;
                $this->logger?->warning("Relations: schema of {$kind} '{$name}' not readable: " . $e->getMessage());
            }
            return null;
        }
    }

    private static function docKey(string $kind, string $path, string $collection, string $slug, string $lang): string
    {
        return $kind === 'page' ? 'page:' . $path . ':' . $lang : 'item:' . $collection . '/' . $slug . ':' . $lang;
    }

    // ─────────────────── Storage ───────────────────

    private function db(): ?PDO
    {
        if ($this->opened) {
            return $this->db;
        }
        $this->opened = true;
        $this->seen = Sqlite::identity($this->file);
        try {
            $this->db = $this->open();
        } catch (\Throwable $e) {
            // Busy, locked, I/O: answer without the index this time; the file
            // stays (other requests may have it open). Only a damaged file is
            // replaced — it is disposable.
            if ($this->file === null || !Sqlite::isCorrupt($e)) {
                $this->warn('Relation index unavailable: ' . $e->getMessage());
                return null;
            }
            $this->logger?->warning('Relation index damaged, replacing: ' . $e->getMessage());
            if (!Sqlite::replace($this->file, $this->seen)) {
                $this->warn('Relation index not replaced (being rebuilt by another request, or not writable)');
                return null;
            }
            try {
                $this->seen = Sqlite::identity($this->file);
                $this->db   = $this->open();
            } catch (\Throwable $e) {
                $this->warn('Relation index not writable: ' . $e->getMessage());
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
        $this->warn('Relation index failed: ' . $e->getMessage());
        if ($this->file === null || !Sqlite::isCorrupt($e)) {
            return;
        }
        $this->db = null;
        $result   = Sqlite::replace($this->file, $this->seen);
        if ($result === Sqlite::REPLACED) {
            $this->logger?->warning('Relation index damaged, replaced: ' . $e->getMessage());
        } elseif ($result === 0) {
            $this->logger?->warning('Relation index damaged, not replaced (lock taken or not writable): ' . $e->getMessage());
        }
    }

    private function open(): PDO
    {
        $db = Sqlite::open($this->file, $this->sqlite, 5000);
        $db->exec('CREATE TABLE IF NOT EXISTS meta (k TEXT PRIMARY KEY, v TEXT NOT NULL)');
        $db->exec('CREATE TABLE IF NOT EXISTS docs (id INTEGER PRIMARY KEY, key TEXT NOT NULL UNIQUE, kind TEXT NOT NULL,'
            . ' lang TEXT NOT NULL, path TEXT NOT NULL, collection TEXT NOT NULL, slug TEXT NOT NULL,'
            . ' sig TEXT NOT NULL, at INTEGER NOT NULL)');
        $db->exec('CREATE TABLE IF NOT EXISTS refs (doc INTEGER NOT NULL, kind TEXT NOT NULL, target TEXT NOT NULL,'
            . ' field TEXT NOT NULL, PRIMARY KEY (doc, kind, target, field)) WITHOUT ROWID');
        $db->exec('CREATE INDEX IF NOT EXISTS refs_target ON refs (kind, target)');
        // Integrity: a foreign / old file is wiped by the fingerprint check.
        $db->query('SELECT COUNT(*) FROM refs')->fetchColumn();
        return $db;
    }

    private function meta(string $key): ?string
    {
        $stmt = $this->db->prepare('SELECT v FROM meta WHERE k = ?');
        $stmt->execute([$key]);
        $v = $stmt->fetchColumn();
        return $v === false ? null : (string) $v;
    }

    /** What the stored references depend on besides the content files. */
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
}
