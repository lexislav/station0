<?php

declare(strict_types=1);

namespace Station0\Service;

use PDO;
use Station0\Support\BodyBlocks;
use Station0\Support\FieldSchema;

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
 * Storage, sync with the content and behaviour on failures: DocumentIndex.
 * Collection schemas are part of each item's signature.
 *
 * Stores no visibility or access decisions; ContentQuery applies them.
 */
final class RelationIndex extends DocumentIndex
{
    public const FORMAT = 3;  // 3: bodies read by BodyBlocks::parse(), like the page renders
    public const FILE   = 'relations.sqlite';

    protected const NAME      = 'Relation index';
    protected const SUBJECT   = 'Relations';
    protected const TABLE     = 'refs';
    protected const TABLE_DOC = 'doc';
    protected const COUNTED   = 'refs';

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
        if ($this->db() === null) {
            return [];   // found damaged by the sync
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

    /** @return list<array{string, string, string}> references: [kind, target, field] */
    protected function extractPage(Page $page): array
    {
        $refs = [];
        $this->fieldRefs($page->extra, $this->schemaFields('template', $page->template) ?? [], '', $refs);
        $this->bodyRefs($page->body, $refs, $this->columnsAllowed($page->template));
        return array_values($refs);
    }

    /** @return list<array{string, string, string}> references: [kind, target, field] */
    protected function extractItem(CollectionItem $item, array $fields): array
    {
        $refs = [];
        $this->fieldRefs($item->extra, $fields, '', $refs);
        $this->bodyRefs($item->body, $refs, []);
        return array_values($refs);
    }

    /**
     * References in the shownBlocks() of a block-list body (a Markdown body
     * has none). Field keys stay `<type>.<field>` also in a Layout column (no
     * column in them), so `via` matches anywhere.
     *
     * @param array<string, array{string, string, string}> $refs
     * @param list<string>|null $columns
     */
    private function bodyRefs(string $body, array &$refs, ?array $columns): void
    {
        foreach (self::shownBlocks(BodyBlocks::parse($body) ?? [], $columns) as $block) {
            if (!is_string($block['type'] ?? null) || $block['type'] === 'text') {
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

    private static function docKey(string $kind, string $path, string $collection, string $slug, string $lang): string
    {
        return $kind === 'page' ? 'page:' . $path . ':' . $lang : 'item:' . $collection . '/' . $slug . ':' . $lang;
    }

    // ─────────────────── Storage ───────────────────

    protected function createTable(PDO $db): void
    {
        $db->exec('CREATE TABLE IF NOT EXISTS refs (doc INTEGER NOT NULL, kind TEXT NOT NULL, target TEXT NOT NULL,'
            . ' field TEXT NOT NULL, PRIMARY KEY (doc, kind, target, field)) WITHOUT ROWID');
        $db->exec('CREATE INDEX IF NOT EXISTS refs_target ON refs (kind, target)');
    }

    protected function writer(PDO $db): \Closure
    {
        $insert = $db->prepare('INSERT OR IGNORE INTO refs (doc, kind, target, field) VALUES (?, ?, ?, ?)');
        return function (int $id, array $refs) use ($insert): void {
            foreach ($refs as [$kind, $target, $field]) {
                $insert->execute([$id, $kind, $target, $field]);
            }
        };
    }
}
