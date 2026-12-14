<?php

declare(strict_types=1);

namespace Station0\Service;

use Station0\Support\PageOrder;
use Station0\Support\SortKey;

/**
 * Filter, sort and page pages and collection items — the Twig `pages()`,
 * `collection(name, {...})` and `referrers()` functions, and the PHP API for
 * plugins (a JSON API, feeds).
 *
 * Everything is evaluated over the front matter the content index holds:
 * no content file is read for a query (bodies load only when used). The
 * rules of the listings apply to every candidate, in the repository's
 * language: live only (Visibility, inherited hiding), untranslated pages /
 * items left out in "404" fallback mode, members-only pages left out for
 * anonymous visitors unless `includeGated`.
 *
 * Options (all optional):
 * - `parent`        page or path: its descendants; with `deep: false` (the
 *                   default when `parent` is set) only its direct children.
 *                   Without `parent` every page (`deep` is then true).
 * - `template`      name or list (pages)
 * - `where`         {field: condition} — every condition must hold (below)
 * - `sort`          `field`, `-field` (descending), a list of them, or a
 *                   ChildOrder mode (`date-desc`, `date-asc`, `title-asc`,
 *                   `title-desc`, `custom`; pages) sorted by PageOrder.
 *                   Default: the parent's ChildOrder (tree order when deep)
 * - `limit`, `offset`, or `page` (1-based, with `limit`)
 * - `includeUnlisted` (pages, default false), `includeGated` (pages, default false)
 * - `references`    page / item / `/path` / `collection/slug`: only entities
 *                   that point at it through a select (RelationIndex)
 * - `via`           field name(s) the reference must sit in (with `references`)
 * - `count`         true: only `total` (and `facets`) — no items, no sorting
 * - `facets`        field name(s): `result.facets.<field>` = {value: count}
 *                   over the matches, each facet counted under every `where`
 *                   condition except those on its own field (so a filter
 *                   menu shows what each choice would give). List fields
 *                   count each value; values are keyed like `where` compares
 *                   them (trimmed, lower-cased); most frequent first.
 *
 * Conditions: a value (equal; a list field matches when any element is
 * equal), a list (any of), or {op: value} with `=` `!=` `<` `<=` `>` `>=`
 * `in` `not in` `contains` `exists` (also `eq` `ne` `lt` `lte` `gt` `gte`
 * `nin`). Strings compare case-insensitively; numbers numerically (decimal
 * comma allowed); dates as ISO strings. A page / item as a value stands for
 * its path / slug. Fields: front-matter keys, lower-cased (`publishedat`,
 * `category`), plus `title`, `slug`, `path`, `parent`, `template`,
 * `status`, `collection`.
 */
final class ContentQuery
{
    private const OPS = [
        '=' => 'eq', '==' => 'eq', 'eq' => 'eq',
        '!=' => 'ne', '<>' => 'ne', 'ne' => 'ne',
        '<' => 'lt', 'lt' => 'lt', '<=' => 'lte', 'lte' => 'lte',
        '>' => 'gt', 'gt' => 'gt', '>=' => 'gte', 'gte' => 'gte',
        'in' => 'in', 'not in' => 'nin', 'nin' => 'nin', 'not_in' => 'nin',
        'contains' => 'contains', 'exists' => 'exists',
    ];

    /** @var \WeakMap<object, array<string, array<string, true>>> equality keys of memoized pages per field */
    private \WeakMap $keyMemo;

    public function __construct(
        private readonly ContentRepository $pages,
        private readonly CollectionRepository $collections,
        private readonly ?AccessPolicy $access = null,
        private readonly ?RelationIndex $relations = null,
    ) {
        $this->keyMemo = new \WeakMap();
    }

    /**
     * Live pages matching $options, in the repository's (current) language.
     *
     * @param array<string, mixed> $options
     * @return QueryResult<Page>
     */
    public function pages(array $options = [], bool $authenticated = false): QueryResult
    {
        $parent = $options['parent'] ?? null;
        $parent = $parent instanceof Page ? $parent->urlPath : (is_scalar($parent) && trim((string) $parent) !== '' ? '/' . trim((string) $parent, '/') : null);
        $deep   = (bool) ($options['deep'] ?? $parent === null);
        $unlisted = (bool) ($options['includeUnlisted'] ?? false);

        // `sort` may be a ChildOrder mode (date-desc, title-asc, custom…): PageOrder.
        $mode = is_string($options['sort'] ?? null) ? PageOrder::normalize($options['sort']) : null;
        if ($mode !== null) {
            unset($options['sort']);
        }

        $shared = $parent !== null && !$deep;
        if ($shared) {
            // The memoized instances (read-only): only the returned slice is copied.
            $pages = $this->pages->sharedChildren($parent, $unlisted, $mode);
            $mode  = null;
        } else {
            $prefix = $parent === null || $parent === '/' ? null : $parent . '/';
            $pages  = [];
            foreach ($this->pages->all(false) as $page) {
                if ($parent !== null && ($page->urlPath === $parent || ($prefix !== null && !str_starts_with($page->urlPath, $prefix)))) {
                    continue;
                }
                if (!$unlisted && !$page->isListed()) {
                    continue;
                }
                $pages[] = $page;
            }
        }

        $templates = self::stringList($options['template'] ?? null);
        if ($templates !== []) {
            $pages = array_values(array_filter($pages, fn (Page $p): bool => in_array($p->template, $templates, true)));
        }
        if ($this->access !== null && !($options['includeGated'] ?? false)) {
            $pages = $this->access->visiblePages($pages, $authenticated);
        }
        if (isset($options['references'])) {
            $from  = $this->referrerSet($options['references'], $options['via'] ?? null);
            $pages = array_values(array_filter($pages, fn (Page $p): bool => isset($from['p' . $p->urlPath])));
        }
        if ($mode !== null && empty($options['count'])) {
            $pages = $this->pages->orderPages($pages, $mode);
        }
        $result = $this->finish($pages, $options, $shared);
        if (!$shared || $result->items === []) {
            return $result;
        }
        return new QueryResult(
            array_map(fn (Page $p): Page => clone $p, $result->items),
            $result->total,
            $result->limit,
            $result->offset,
            $result->facets,
        );
    }

    /**
     * Live items of $name matching $options (`where`, `sort`, `limit`,
     * `offset`, `page`, `references`, `via`), in the repository's language.
     * Default order: `Sort`, then title (as collection()).
     *
     * @param array<string, mixed> $options
     * @return QueryResult<CollectionItem>
     */
    public function items(string $name, array $options = []): QueryResult
    {
        $items = $this->collections->items($name);
        if (isset($options['references'])) {
            $from  = $this->referrerSet($options['references'], $options['via'] ?? null);
            $items = array_values(array_filter($items, fn (CollectionItem $i): bool => isset($from['i' . $i->collection . '/' . $i->slug])));
        }
        return $this->finish($items, $options);
    }

    /**
     * Live pages and items that point at $target (page, item, `/path` or
     * `collection/slug`) through a select field — "what links here".
     * Options: `kind` ('page' | 'item'), `collection` (names), `template`,
     * `via`, `where`, `sort`, `limit`, `offset`, `page`, `includeGated`.
     * Default order: pages by title, then items by collection, sort, title;
     * `sort` may also be a ChildOrder mode (pages only).
     *
     * @param array<string, mixed> $options
     * @return QueryResult<Page|CollectionItem>
     */
    public function referrers(mixed $target, array $options = [], bool $authenticated = false): QueryResult
    {
        $rows  = $this->referrerRows($target, $options['via'] ?? null);
        $kinds = self::stringList($options['kind'] ?? null);
        $only  = self::stringList($options['collection'] ?? null);
        $templates = self::stringList($options['template'] ?? null);

        $pages = [];
        $items = [];
        foreach ($rows as $row) {
            if ($kinds !== [] && !in_array($row['kind'], $kinds, true)) {
                continue;
            }
            if ($row['kind'] === 'page') {
                $page = $this->pages->find($row['path']);
                if ($page === null || !$page->isLive() || ($templates !== [] && !in_array($page->template, $templates, true))) {
                    continue;
                }
                $pages[] = $page;
            } elseif ($only === [] || in_array($row['collection'], $only, true)) {
                $item = $this->collections->find($row['collection'], $row['slug']);
                if ($item !== null && $item->isLive()) {
                    $items[] = $item;
                }
            }
        }
        if ($this->access !== null && !($options['includeGated'] ?? false)) {
            $pages = $this->access->visiblePages($pages, $authenticated);
        }
        $mode = is_string($options['sort'] ?? null) ? PageOrder::normalize($options['sort']) : null;
        if ($mode !== null) {
            unset($options['sort']);
            $items = [];   // a page order: pages only
        }
        $pages = $this->pages->orderPages($pages, $mode ?? PageOrder::TITLE_ASC);
        usort($items, fn (CollectionItem $a, CollectionItem $b): int
            => [$a->collection, $a->sort ?? PHP_INT_MAX, mb_strtolower($a->title)] <=> [$b->collection, $b->sort ?? PHP_INT_MAX, mb_strtolower($b->title)]);

        return $this->finish([...$pages, ...$items], $options);
    }

    /**
     * Referrers in any state, for the admin "Used by" card: the rows of
     * RelationIndex::referrers() in $lang with their entity (null when it
     * cannot be read any more).
     *
     * @return list<array{kind: string, path: string, collection: string, slug: string, fields: list<string>, page: ?Page, item: ?CollectionItem}>
     */
    public function usedBy(string $kind, string $target, string $lang = ''): array
    {
        if ($this->relations === null) {
            return [];
        }
        $out = [];
        foreach ($this->relations->referrers($kind, $target, $lang) as $row) {
            $row['page'] = $row['kind'] === 'page' ? $this->pages->in($lang, true)->find($row['path']) : null;
            $row['item'] = $row['kind'] === 'item' ? $this->collections->in($lang, true)->find($row['collection'], $row['slug']) : null;
            if ($row['page'] !== null || $row['item'] !== null) {
                $out[] = $row;
            }
        }
        return $out;
    }

    // ─────────────────── Pipeline ───────────────────

    /**
     * where → sort → slice.
     *
     * @template T of Page|CollectionItem
     * @param list<T> $entities
     * @param array<string, mixed> $options
     * @return QueryResult<T>
     */
    private function finish(array $entities, array $options, bool $memo = false): QueryResult
    {
        $where  = is_array($options['where'] ?? null) ? $options['where'] : [];
        $facets = array_values(array_unique(array_map('strtolower', self::stringList($options['facets'] ?? null))));
        $counts = array_fill_keys($facets, []);
        if ($facets !== []) {
            $entities = $this->facetPass($entities, $where, $counts, $memo);
        } elseif ($where !== []) {
            $compiled = self::compile($where);
            $entities = array_values(array_filter($entities, function (object $e) use ($compiled, $memo): bool {
                foreach ($compiled as $field => $tests) {
                    if (!$this->passes($e, (string) $field, $tests, $memo)) {
                        return false;
                    }
                }
                return true;
            }));
        }
        foreach ($counts as &$values) {
            uksort($values, fn ($a, $b): int => [$values[$b], (string) $a] <=> [$values[$a], (string) $b]);
        }
        unset($values);

        if (!empty($options['count'])) {
            return new QueryResult([], count($entities), null, 0, $counts);
        }
        $sort = self::stringList($options['sort'] ?? null);
        if ($sort !== []) {
            $entities = self::sorted($entities, $sort);
        }

        $total  = count($entities);
        $limit  = isset($options['limit']) && is_numeric($options['limit']) && (int) $options['limit'] > 0 ? (int) $options['limit'] : null;
        $offset = isset($options['offset']) && is_numeric($options['offset']) ? max(0, (int) $options['offset']) : 0;
        if ($limit !== null && isset($options['page']) && is_numeric($options['page'])) {
            $offset = (max(1, (int) $options['page']) - 1) * $limit;
        }
        return new QueryResult(array_slice($entities, $offset, $limit), $total, $limit, $offset, $counts);
    }

    /**
     * `where` and the facet counts in one pass: an entity failing no
     * condition is a match and counts for every facet; one failing only the
     * conditions on a facet's own field counts for that facet alone.
     *
     * @template T of Page|CollectionItem
     * @param list<T>                            $entities
     * @param array<mixed>                       $where
     * @param array<string, array<string, int>>  $counts facet ⇒ value key ⇒ count (filled)
     * @return list<T> the matches
     */
    private function facetPass(array $entities, array $where, array &$counts, bool $memo = false): array
    {
        $compiled = self::compile($where);
        $matches  = [];
        foreach ($entities as $entity) {
            $failed = null;
            foreach ($compiled as $field => $tests) {
                if (!$this->passes($entity, (string) $field, $tests, $memo)) {
                    if ($failed !== null || !isset($counts[$field])) {
                        continue 2; // fails two fields, or a non-facet one: counts nowhere
                    }
                    $failed = (string) $field;
                }
            }
            if ($failed === null) {
                $matches[] = $entity;
            }
            foreach ($failed === null ? array_keys($counts) : [$failed] as $facet) {
                foreach (self::facetKeys(self::values(self::field($entity, (string) $facet))) as $key) {
                    $counts[$facet][$key] = ($counts[$facet][$key] ?? 0) + 1;
                }
            }
        }
        return $matches;
    }

    /**
     * Distinct facet keys of a field's values: trimmed and lower-cased
     * (`where` compares strings case-insensitively), booleans as 'true' /
     * 'false'.
     *
     * @param list<string|int|float|bool> $values
     * @return list<string>
     */
    private static function facetKeys(array $values): array
    {
        $keys = [];
        foreach ($values as $v) {
            $keys[QueryResult::facetKey($v)] = true;
        }
        unset($keys['']);
        return array_map('strval', array_keys($keys));
    }

    /**
     * `where` as tests per lower-cased field ('Rubrika' and 'rubrika' are
     * one field), each taking the field's values: equality and `in` / `not
     * in` against a set of value keys built once per query, the other
     * operators through test().
     *
     * @param array<mixed> $where
     * @return array<string, list<array>> conditions per field, see condition()
     */
    private static function compile(array $where): array
    {
        $compiled = [];
        foreach ($where as $field => $condition) {
            $field = strtolower(trim((string) $field));
            if (is_array($condition) && !array_is_list($condition)) {
                foreach ($condition as $op => $expected) {
                    $op = self::OPS[strtolower(trim((string) $op))] ?? null;
                    $compiled[$field][] = $op === null ? ['fn', static fn (): bool => false] : self::condition($op, $expected);
                }
            } else {
                $compiled[$field][] = self::condition(is_array($condition) ? 'in' : 'eq', $condition);
            }
        }
        return $compiled;
    }

    /**
     * One condition: ['set', keys, positive] (equality / `in`: any value
     * key in keys ⇒ positive) or ['fn', test of the values].
     *
     * @return array{0: 'set', 1: array<string, true>, 2: bool}|array{0: 'fn', 1: \Closure(list<string|int|float|bool>): bool}
     */
    private static function condition(string $op, mixed $expected): array
    {
        $expected = self::scalarOf($expected);
        if (($op === 'eq' || $op === 'ne') && ($expected === null || $expected === '')) {
            return ['fn', $op === 'eq' ? static fn (array $values): bool => $values === [] : static fn (array $values): bool => $values !== []];
        }
        if (in_array($op, ['eq', 'ne', 'in', 'nin'], true)) {
            $set = [];
            foreach (in_array($op, ['in', 'nin'], true) && is_array($expected) ? $expected : [$expected] as $e) {
                $key = self::equalityKey(self::scalarOf($e));
                if ($key !== null) {
                    $set[$key] = true;
                }
            }
            return ['set', $set, $op === 'eq' || $op === 'in'];
        }
        return ['fn', static fn (array $values): bool => self::test($values, $op, $expected)];
    }

    /**
     * A value as any() compares it: SortKey (numbers numerically, strings
     * case-insensitively), numbers as their shortest text — two values are
     * equal exactly when their keys are.
     */
    private static function equalityKey(mixed $value): ?string
    {
        $key = SortKey::of(is_scalar($value) ? $value : null);
        if ($key === null) {
            return null;
        }
        return is_float($key) ? "\0" . ($key == (int) $key && abs($key) < PHP_INT_MAX ? (string) (int) $key : (string) $key) : $key;
    }

    /**
     * @param list<array{0: string, 1: mixed, 2?: bool}> $tests from condition()
     * @param bool $memo $entity is a memoized (read-only) instance: keep its keys
     */
    private function passes(object $entity, string $field, array $tests, bool $memo = false): bool
    {
        $values = null;
        $keys   = null;
        foreach ($tests as $test) {
            if ($test[0] === 'set') {
                if ($keys === null) {
                    if ($memo) {
                        $byField = $this->keyMemo[$entity] ?? [];
                        $keys    = $byField[$field] ??= self::keysOf(self::values(self::field($entity, $field)));
                        $this->keyMemo[$entity] = $byField;
                    } else {
                        $keys = self::keysOf($values ??= self::values(self::field($entity, $field)));
                    }
                }
                $hit = false;
                foreach ($keys as $key => $_) {
                    if (isset($test[1][$key])) {
                        $hit = true;
                        break;
                    }
                }
                if ($hit !== $test[2]) {
                    return false;
                }
            } elseif (!$test[1]($values ??= self::values(self::field($entity, $field)))) {
                return false;
            }
        }
        return true;
    }

    /**
     * @param list<string|int|float|bool> $values
     * @return array<string, true> equality keys
     */
    private static function keysOf(array $values): array
    {
        $keys = [];
        foreach ($values as $v) {
            $key = self::equalityKey($v);
            if ($key !== null) {
                $keys[$key] = true;
            }
        }
        return $keys;
    }

    /** @param list<string|int|float|bool> $values */
    private static function test(array $values, string $op, mixed $expected): bool
    {
        $expected = self::scalarOf($expected);
        switch ($op) {
            case 'exists':
                return ($values !== []) === filter_var($expected, FILTER_VALIDATE_BOOLEAN);
            case 'eq':
                return $expected === null || $expected === '' ? $values === [] : self::any($values, $expected);
            case 'ne':
                return !($expected === null || $expected === '' ? $values === [] : self::any($values, $expected));
            case 'in':
            case 'nin':
                $found = false;
                foreach (is_array($expected) ? $expected : [$expected] as $e) {
                    if (self::any($values, self::scalarOf($e))) {
                        $found = true;
                        break;
                    }
                }
                return $op === 'in' ? $found : !$found;
            case 'contains':
                if (self::any($values, $expected)) {
                    return true;
                }
                $needle = mb_strtolower(trim((string) (is_scalar($expected) ? $expected : '')));
                foreach ($values as $v) {
                    if ($needle !== '' && is_string($v) && str_contains(mb_strtolower($v), $needle)) {
                        return true;
                    }
                }
                return false;
            default:
                $b = SortKey::of(is_scalar($expected) ? $expected : null);
                if ($b === null) {
                    return false;
                }
                foreach ($values as $v) {
                    $a = SortKey::of($v);
                    if ($a === null) {
                        continue;
                    }
                    $cmp = SortKey::compare($a, $b);
                    if (match ($op) { 'lt' => $cmp < 0, 'lte' => $cmp <= 0, 'gt' => $cmp > 0, default => $cmp >= 0 }) {
                        return true;
                    }
                }
                return false;
        }
    }

    /** @param list<string|int|float|bool> $values */
    private static function any(array $values, mixed $expected): bool
    {
        $b = SortKey::of(is_scalar($expected) ? $expected : null);
        if ($b === null) {
            return false;
        }
        foreach ($values as $v) {
            $a = SortKey::of($v);
            if ($a !== null && (is_float($a) && is_float($b) ? $a == $b : SortKey::compare($a, $b) === 0)) {
                return true;
            }
        }
        return false;
    }

    /**
     * A field of a page / item: its properties first, then front matter.
     */
    private static function field(object $entity, string $key): mixed
    {
        $key = strtolower(trim($key));
        if ($entity instanceof Page) {
            return match ($key) {
                'title'       => $entity->title,
                'slug'        => $entity->slug,
                'path', 'urlpath' => $entity->urlPath,
                'parent'      => $entity->urlPath === '/' ? null : (rtrim(dirname($entity->urlPath), '/') ?: '/'),
                'template'    => $entity->template,
                'sort'        => $entity->sort,
                'status'      => $entity->status,
                'listing'     => $entity->listing,
                'metatitle'   => $entity->metatitle,
                'author'      => $entity->author,
                'updated'     => $entity->updated,
                'publishedat' => $entity->publishedAt,
                'publishat'   => $entity->publishAt,
                'expireat'    => $entity->expireAt,
                'group'       => $entity->group,
                default       => $entity->extra[$key] ?? null,
            };
        }
        if ($entity instanceof CollectionItem) {
            return match ($key) {
                'title'      => $entity->title,
                'slug'       => $entity->slug,
                'collection' => $entity->collection,
                'sort'       => $entity->sort,
                default      => $entity->extra[$key] ?? match ($key) {
                    'status'    => $entity->status,
                    'publishat' => $entity->publishAt,
                    'expireat'  => $entity->expireAt,
                    default     => null,
                },
            };
        }
        return null;
    }

    /**
     * Comparable values of a field: a scalar ⇒ [it], a list ⇒ its scalar
     * elements, empty / missing ⇒ [].
     *
     * @return list<string|int|float|bool>
     */
    private static function values(mixed $value): array
    {
        if ($value === null || $value === '') {
            return [];
        }
        if (is_scalar($value)) {
            return [$value];
        }
        if (is_array($value)) {
            return array_values(array_filter($value, fn ($v): bool => is_scalar($v) && $v !== ''));
        }
        return [];
    }

    /** A page / item as a condition value stands for its path / slug. */
    private static function scalarOf(mixed $value): mixed
    {
        return match (true) {
            $value instanceof Page           => $value->urlPath,
            $value instanceof CollectionItem => $value->slug,
            default                          => $value,
        };
    }

    /**
     * Stable multi-key sort; entities without a value go last.
     *
     * @template T of Page|CollectionItem
     * @param list<T>      $entities
     * @param list<string> $keys
     * @return list<T>
     */
    private static function sorted(array $entities, array $keys): array
    {
        $specs = [];
        foreach ($keys as $key) {
            $specs[] = [str_starts_with($key, '-'), strtolower(ltrim($key, '-+ '))];
        }
        $rows = [];
        foreach ($entities as $i => $e) {
            $vals = [];
            foreach ($specs as [, $field]) {
                $vals[] = SortKey::of(self::values(self::field($e, $field))[0] ?? null);
            }
            $rows[] = [$vals, $i, $e];
        }
        usort($rows, function (array $a, array $b) use ($specs): int {
            foreach ($specs as $n => [$desc]) {
                $x = $a[0][$n];
                $y = $b[0][$n];
                if ($x === null || $y === null) {
                    if ($x !== $y) {
                        return $x === null ? 1 : -1;
                    }
                    continue;
                }
                $cmp = SortKey::compare($x, $y);
                if ($cmp !== 0) {
                    return $desc ? -$cmp : $cmp;
                }
            }
            return $a[1] <=> $b[1];
        });
        return array_column($rows, 2);
    }

    // ─────────────────── Relations ───────────────────

    /**
     * @return list<array{kind: string, path: string, collection: string, slug: string, fields: list<string>}>
     */
    private function referrerRows(mixed $target, mixed $via): array
    {
        if ($this->relations === null) {
            return [];
        }
        [$kind, $value] = match (true) {
            $target instanceof Page           => ['page', $target->urlPath],
            $target instanceof CollectionItem => ['item', $target->collection . '/' . $target->slug],
            is_string($target) && str_starts_with(trim($target), '/') => ['page', $target],
            is_string($target)                => ['item', $target],
            default                           => ['', ''],
        };
        if ($kind === '') {
            return [];
        }
        $rows = $this->relations->referrers($kind, $value, $this->pages->language());
        $via  = array_map('strtolower', self::stringList($via));
        if ($via === []) {
            return $rows;
        }
        return array_values(array_filter($rows, function (array $row) use ($via): bool {
            foreach ($row['fields'] as $field) {
                // `related` matches the page field and `<block>.related` in any block.
                if (in_array($field, $via, true) || in_array(substr((string) strrchr('.' . $field, '.'), 1), $via, true)) {
                    return true;
                }
            }
            return false;
        }));
    }

    /** @return array<string, true> entity keys ('p/path', 'icoll/slug') */
    private function referrerSet(mixed $target, mixed $via): array
    {
        $set = [];
        foreach ($this->referrerRows($target, $via) as $row) {
            $set[$row['kind'] === 'page' ? 'p' . $row['path'] : 'i' . $row['collection'] . '/' . $row['slug']] = true;
        }
        return $set;
    }

    /** @return list<string> */
    private static function stringList(mixed $value): array
    {
        if ($value === null || $value === '' || $value === []) {
            return [];
        }
        $list = is_array($value) ? $value : [$value];
        return array_values(array_filter(array_map(fn ($v): string => is_scalar($v) ? trim((string) $v) : '', $list), 'strlen'));
    }
}
