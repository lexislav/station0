<?php

declare(strict_types=1);

namespace Station0\Service;

use Station0\Support\FieldSchema;

/**
 * The admin's collection item list, one page at a time: search, filters
 * (state, select fields), column sort and slice — the counterpart of
 * StreamRecords for collections (shared parts: ListFilters, ListColumns).
 * Works on the items it is given (the caller leaves out those the user may
 * not see, so counts and options never tell of them) and reads no body.
 *
 * Request parameters (all optional): `q` (title / slug, case- and
 * accent-insensitive), `state`, `f[<field>]`, `sort` + `dir` (asc | desc),
 * `per` (25 | 50 | 100), `page` (1-based).
 *
 * Quiet when short: up to QUIET_MAX items `controls` is false (no search, no
 * filters) unless the request filters. A select is offered only when it can
 * narrow the list, with the values the items have.
 */
final class ItemList
{
    /** Up to this many items fit one screen: no search or filters. */
    public const QUIET_MAX = 10;

    private const KEYS = ['q', 'state', 'sort', 'dir'];

    private readonly ListFilters $filters;

    public function __construct(
        private readonly FieldOptions $options = new FieldOptions(),
        /** @var (\Closure(object): ?int)|null mtime of an item for the `updated` column */
        private readonly ?\Closure $mtime = null,
    ) {
        $this->filters = new ListFilters($options);
    }

    /**
     * @param  list<CollectionItem>  $items  every item the user may see, in stored order
     * @param  array<string, mixed>  $schema `_collection.yaml`
     * @param  array<string, mixed>  $params request query parameters
     * @return array{
     *     result: QueryResult<CollectionItem>, rows: list<array{entity: object, cells: array<string, mixed>}>, total: int,
     *     columns: list<array<string, mixed>>, sort: ?array{key: string, dir: string}, defaultSort: ?array{key: string, dir: string},
     *     stateCounts: array<string, int>, filters: list<array<string, mixed>>,
     *     params: array{q: string, state: string, f: array<string, string>, sort: string, dir: string, per: int, page: int},
     *     filtered: bool, controls: bool
     * }
     */
    public function query(array $items, array $schema, array $params): array
    {
        $fields = FieldSchema::normalize($schema['fields'] ?? []);
        $total  = count($items);
        $q      = ListFilters::text($params);
        $state  = ListFilters::state($params);

        $states = array_map(static fn (CollectionItem $i): string => $i->state(), $items);
        $stateCounts = array_replace(array_fill_keys(ListFilters::STATES, 0), array_count_values($states));

        $f       = [];
        $filters = [];
        foreach ($fields as $field) {
            $name  = strtolower((string) ($field['name'] ?? ''));
            $value = ListFilters::fieldValue($params, $name);
            if ($total <= self::QUIET_MAX && $value === '' && $q === '' && $state === '' && !is_array($params['f'] ?? null)) {
                continue; // no controls: leave the options unresolved
            }
            $filter = $this->filters->ofField($field);
            if ($filter === null || isset($filters[$name])) {
                continue;
            }
            $filter['value'] = $value;
            if ($value !== '') {
                $f[$name] = $value;
            }
            $filter = $this->withUsedOptions($filter, $items);
            if ($filter !== null) {
                $filters[$name] = $filter;
            }
        }

        $needle  = $q !== '' ? $this->filters->fold($q) : '';
        $matches = [];
        foreach ($items as $i => $item) {
            if (($state !== '' && $states[$i] !== $state) || !$this->filters->matchesText($item, $needle)) {
                continue;
            }
            foreach ($f as $name => $value) {
                if (!in_array($value, ListFilters::values($item, $filters[$name]), true)) {
                    continue 2;
                }
            }
            $matches[] = $item;
        }

        // Columns + order (`list:` in _collection.yaml); the order is a view only.
        $list  = new ListColumns($this->options, $this->mtime);
        $spec  = $list->columns($schema['list'] ?? null, $fields, 'item');
        $asked = is_string($params['sort'] ?? null)
            ? $list->sortOf($params['sort'], $spec['columns'], is_string($params['dir'] ?? null) ? $params['dir'] : 'asc')
            : null;
        $sort  = $asked ?? $spec['sort'];
        if ($sort !== null) {
            $matches = $list->order($matches, $spec['columns'], $sort);
        }

        $result   = ListFilters::slice($matches, $params);
        $filtered = $q !== '' || $state !== '' || $f !== [];

        return [
            'result'      => $result,
            'rows'        => $list->rows($result->items, $spec['columns']),
            'total'       => $total,
            'columns'     => $spec['columns'],
            'sort'        => $sort,
            'defaultSort' => $spec['sort'],
            // One state only: nothing to choose from.
            'stateCounts' => $state !== '' || count(array_filter($stateCounts)) > 1 ? $stateCounts : [],
            'filters'     => array_values($filters),
            'params'      => [
                'q' => $q, 'state' => $state, 'f' => $f,
                'sort' => $asked['key'] ?? '', 'dir' => $asked['dir'] ?? '',
                'per' => (int) $result->limit, 'page' => $result->page,
            ],
            'filtered'    => $filtered,
            'controls'    => $filtered || $total > self::QUIET_MAX,
        ];
    }

    /** Query string of the list for $params ({@see ListFilters::queryString()}). */
    public static function queryString(array $params, array $override = []): string
    {
        return ListFilters::queryString($params, $override, self::KEYS);
    }

    /**
     * A list address carried through the item form (`list=`), as a query
     * string of known parameters only: '' for anything else.
     */
    public static function cleanQuery(mixed $query): string
    {
        if (!is_string($query) || $query === '' || strlen($query) > 2000) {
            return '';
        }
        parse_str(ltrim($query, '?'), $raw);
        $scalar = static fn (mixed $v): string => is_string($v) ? $v : '';
        $params = ['per' => (int) $scalar($raw['per'] ?? ''), 'page' => (int) $scalar($raw['page'] ?? '')];
        foreach (self::KEYS as $key) {
            $params[$key] = $scalar($raw[$key] ?? '');
        }
        $params['f'] = array_map($scalar, is_array($raw['f'] ?? null) ? $raw['f'] : []);
        if (!in_array($params['per'], ListFilters::PER_PAGE, true)) {
            unset($params['per']);
        }
        return self::queryString($params);
    }

    /**
     * The filter with only the options some item has (`count`), in the
     * schema's order; values that are no longer an option follow, marked
     * `missing`. Null when it could not narrow the list — unless it is set.
     *
     * @param  array<string, mixed> $filter
     * @param  list<CollectionItem> $items
     * @return ?array<string, mixed>
     */
    private function withUsedOptions(array $filter, array $items): ?array
    {
        $counts = [];
        foreach ($items as $item) {
            foreach (array_unique(ListFilters::values($item, $filter)) as $value) {
                if ($value !== '') {
                    $counts['k' . $value] = ($counts['k' . $value] ?? 0) + 1;
                }
            }
        }
        if ($filter['value'] !== '') {
            $counts += ['k' . $filter['value'] => 0];
        } elseif ($counts === [] || min($counts) === count($items)) {
            return null;
        }
        $options = [];
        foreach ($filter['options'] as $option) {
            $key = 'k' . $option['value'];
            if (isset($counts[$key])) {
                $options[] = $option + ['count' => $counts[$key]];
                unset($counts[$key]);
            }
        }
        foreach ($counts as $key => $n) {
            $value     = substr($key, 1);
            $options[] = ['value' => $value, 'label' => $value, 'group' => '', 'count' => $n, 'missing' => true];
        }
        return ['options' => $options] + $filter;
    }
}
