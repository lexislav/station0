<?php

declare(strict_types=1);

namespace Station0\Service;

use Station0\Support\FieldSchema;
use Station0\Support\PageOrder;
use Station0\Support\Visibility;

/**
 * The admin's stream records view, one page at a time: every child of a
 * stream in any state, filtered (state, template, select page fields of
 * the child templates, title text), ordered by the stream's ChildOrder (or
 * the other direction of a date / title order) and sliced. Everything comes
 * from the content index — front matter only, no content file is read.
 *
 * Request parameters (all optional, kept in the URL): `state`
 * (draft | scheduled | live | expired | archived — the record's own state),
 * `template`, `q` (title / slug, case- and accent-insensitive), `f[<field>]`
 * (a select field's stored value; in a list of selects any row), `dir`
 * (`reversed`), `per` (25 | 50 | 100), `page` (1-based), `sort` (a column
 * key of the child template's `list:`, `-key` = descending; not in custom
 * streams, whose order is `Sort:` and dragging).
 *
 * Columns: `list:` in the manifest of the stream's child template (the
 * first allowed / seen template that has one) — Service\ListColumns with
 * the fields of every child template; cells only for the page shown. A
 * column sort orders every match before the slice. `list.sort` is not used
 * here: the stream's ChildOrder stays the default order.
 */
final class StreamRecords
{
    public const PER_PAGE = [25, 50, 100];
    public const STATES   = [Visibility::DRAFT, Visibility::PENDING, Visibility::SCHEDULED, Visibility::LIVE, Visibility::EXPIRED, Visibility::ARCHIVED];

    private ?\Transliterator $fold = null;
    private bool $foldTried = false;

    public function __construct(
        private readonly ContentRepository $pages,
        private readonly TemplateBlocks $templates,
        private readonly FieldOptions $options = new FieldOptions(),
        /** @var (\Closure(string, Page): bool)|null records the user may open (path + page: NavGroups::canAccessPage, ContentRights); others are left out */
        private readonly ?\Closure $canOpen = null,
        /** @var (\Closure(Page): ?int)|null mtime of a record for the `updated` column (index mtime) */
        private readonly ?\Closure $mtime = null,
    ) {
    }

    /**
     * One page of $stream's records for the query parameters $params.
     *
     * @param array<string, mixed> $params request query parameters
     * @return array{
     *     result: QueryResult<Page>, total: int, drafts: int, mode: string, reversedMode: ?string,
     *     dir: string, stateCounts: array<string, int>, templates: array<string, int>,
     *     filters: list<array{name: string, label: string, value: string, options: list<array{value: string, label: string, group: string}>}>,
     *     params: array{state: string, template: string, q: string, f: array<string, string>, dir: string, per: int, page: int, sort: string},
     *     filtered: bool, offset: int,
     *     columns: ?list<array<string, mixed>>, cells: array<string, array<string, array<string, mixed>>>,
     *     sort: ?array{key: string, dir: string}
     * }
     */
    public function query(Page $stream, array $params): array
    {
        $mode     = $stream->childOrderMode();
        $reversed = PageOrder::reversed($mode);
        $dir      = $reversed !== null && ($params['dir'] ?? '') === 'reversed' ? 'reversed' : 'defined';
        $all      = $this->pages->records($stream->urlPath, $dir === 'reversed' ? $reversed : null);
        if ($this->canOpen !== null) {
            $all = array_values(array_filter($all, fn (Page $p): bool => ($this->canOpen)($p->urlPath, $p)));
        }

        $stateCounts = array_fill_keys(self::STATES, 0);
        $templates   = [];
        $drafts      = 0;
        $states      = [];
        foreach ($all as $i => $page) {
            $own = $page->ownState();
            $states[$i] = $own;
            $stateCounts[$own] = ($stateCounts[$own] ?? 0) + 1;
            $templates[$page->template] = ($templates[$page->template] ?? 0) + 1;
            if (!$page->isLive()) {
                $drafts++;
            }
        }

        $filters = $this->filterFields($stream, array_keys($templates));
        $state   = in_array($params['state'] ?? null, self::STATES, true) ? (string) $params['state'] : '';
        $tpl     = is_string($params['template'] ?? null) && isset($templates[$params['template']]) ? $params['template'] : '';
        $q       = is_string($params['q'] ?? null) ? trim(mb_substr($params['q'], 0, 200)) : '';
        $f       = [];
        $posted  = is_array($params['f'] ?? null) ? $params['f'] : [];
        foreach ($filters as $n => $filter) {
            $value = $posted[$filter['name']] ?? '';
            $value = is_string($value) ? trim($value) : '';
            $filters[$n]['value'] = $value;
            if ($value !== '') {
                $f[$filter['name']] = $value;
            }
        }

        $needle  = $q !== '' ? $this->fold($q) : '';
        $matches = [];
        foreach ($all as $i => $page) {
            if (($state !== '' && $states[$i] !== $state)
                || ($tpl !== '' && $page->template !== $tpl)
                || ($needle !== '' && !str_contains($this->fold($page->title . ' ' . $page->slug), $needle))) {
                continue;
            }
            foreach ($f as $name => $value) {
                if (!$this->hasValue($page, $filters, $name, $value)) {
                    continue 2;
                }
            }
            $matches[] = $page;
        }

        // Columns of the child template's `list:`; a column sort (not in custom streams).
        $list    = new ListColumns($this->options, $this->mtime, $this->templates->label(...));
        $columns = $this->columns($stream, array_keys($templates), $list, $mode === PageOrder::CUSTOM);
        $sort    = null;
        if ($columns !== null && is_string($params['sort'] ?? null) && $params['sort'] !== '') {
            $sort = $list->sortOf($params['sort'], $columns);
        }
        if ($sort !== null) {
            $only    = array_values(array_filter($columns, fn (array $c): bool => $c['key'] === $sort['key']));
            $matches = array_map(
                fn (array $row): Page => $row['entity'],
                $list->sort($list->rows($matches, $only), $sort['key'], $sort['dir']),
            );
        }

        $per   = in_array((int) ($params['per'] ?? 0), self::PER_PAGE, true) ? (int) $params['per'] : self::PER_PAGE[0];
        $pages = max(1, (int) ceil(count($matches) / $per));
        $page  = is_numeric($params['page'] ?? null) ? min($pages, max(1, (int) $params['page'])) : 1;
        $offset = ($page - 1) * $per;

        $slice = array_slice($matches, $offset, $per);
        $cells = [];
        if ($columns !== null) {
            foreach ($list->rows($slice, $columns) as $row) {
                $cells[$row['entity']->urlPath] = $row['cells'];
            }
        }

        return [
            'result'       => new QueryResult($slice, count($matches), $per, $offset),
            'total'        => count($all),
            'drafts'       => $drafts,
            'mode'         => $mode,
            'reversedMode' => $reversed,
            'dir'          => $dir,
            'stateCounts'  => $stateCounts,
            'templates'    => count($templates) > 1 ? $templates : [],
            'filters'      => $filters,
            'params'       => [
                'state' => $state, 'template' => $tpl, 'q' => $q, 'f' => $f,
                'dir' => $dir === 'reversed' ? 'reversed' : '', 'per' => $per, 'page' => $page,
                'sort' => $sort === null ? '' : ($sort['dir'] === 'desc' ? '-' : '') . $sort['key'],
            ],
            'filtered'     => $state !== '' || $tpl !== '' || $q !== '' || $f !== [],
            'offset'       => $offset,
            'columns'      => $columns,
            'cells'        => $cells,
            'sort'         => $sort,
        ];
    }

    /**
     * Query string for $params with $override applied — empty values and
     * defaults left out, so URLs stay short.
     *
     * @param array<string, mixed> $params   `params` of query()
     * @param array<string, mixed> $override
     */
    public static function queryString(array $params, array $override = []): string
    {
        $p   = array_replace($params, $override);
        $out = [];
        foreach (['state', 'template', 'q', 'dir', 'sort'] as $key) {
            if (($p[$key] ?? '') !== '') {
                $out[$key] = (string) $p[$key];
            }
        }
        foreach ((array) ($p['f'] ?? []) as $name => $value) {
            if ($value !== '' && $value !== null) {
                $out['f'][$name] = (string) $value;
            }
        }
        if ((int) ($p['per'] ?? self::PER_PAGE[0]) !== self::PER_PAGE[0]) {
            $out['per'] = (int) $p['per'];
        }
        if ((int) ($p['page'] ?? 1) > 1) {
            $out['page'] = (int) $p['page'];
        }
        return http_build_query($out, '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * Pager entries for $current of $count pages: numbers around the current
     * one plus first / last, null for a gap.
     *
     * @return list<?int>
     */
    public static function pagerNumbers(int $current, int $count): array
    {
        $keep = [];
        foreach ([1, $count, $current - 2, $current - 1, $current, $current + 1, $current + 2] as $n) {
            if ($n >= 1 && $n <= $count) {
                $keep[$n] = true;
            }
        }
        ksort($keep);
        $out  = [];
        $prev = 0;
        foreach (array_keys($keep) as $n) {
            if ($n - $prev > 1) {
                $out[] = $n - $prev === 2 ? $n - 1 : null;
            }
            $out[] = $n;
            $prev  = $n;
        }
        return $out;
    }

    /**
     * Columns of the stream's records: the `list:` of the first child
     * template (allowed, then seen) that declares one, against the fields of
     * all child templates (first declaration of a name wins). Null = none.
     * $custom: no column sorts (the order is `Sort:` and dragging).
     *
     * @param  list<string> $seen templates of the existing records
     * @return ?list<array<string, mixed>>
     */
    private function columns(Page $stream, array $seen, ListColumns $list, bool $custom): ?array
    {
        $templates = array_values(array_unique([...$this->pages->effectiveAllowedChildTemplates($stream), ...$seen]));
        $config    = null;
        foreach ($templates as $template) {
            $config = $this->templates->listColumns($template);
            if ($config !== null) {
                break;
            }
        }
        if ($config === null) {
            return null;
        }
        $fields = [];
        foreach ($templates as $template) {
            foreach ($this->templates->fields($template) as $field) {
                $name = strtolower((string) ($field['name'] ?? ''));
                $fields[$name] ??= $field;
            }
        }
        $spec = $list->columns($config, array_values($fields), 'page');
        if (!$spec['configured']) {
            return null;
        }
        return $custom
            ? array_map(fn (array $c): array => ['sortable' => false] + $c, $spec['columns'])
            : $spec['columns'];
    }

    /**
     * Select fields of the stream's child templates (a select, or a list
     * whose item has a select): name = the page field (front-matter key).
     *
     * @param list<string> $seen templates of the existing records
     * @return list<array{name: string, label: string, value: string, sub: ?string, options: list<array{value: string, label: string, group: string}>}>
     */
    private function filterFields(Page $stream, array $seen): array
    {
        $out = [];
        foreach (array_unique([...$this->pages->effectiveAllowedChildTemplates($stream), ...$seen]) as $template) {
            foreach ($this->templates->fields($template) as $field) {
                $name = strtolower((string) ($field['name'] ?? ''));
                if ($name === '' || isset($out[$name])) {
                    continue;
                }
                $select = null;
                $sub    = null;
                if (($field['type'] ?? '') === 'select') {
                    $select = $field;
                } elseif (($field['type'] ?? '') === 'list' && is_array($field['item_fields'] ?? null)) {
                    foreach ($field['item_fields'] as $item) {
                        if (is_array($item) && ($item['type'] ?? '') === 'select') {
                            $select = $item;
                            $sub    = strtolower((string) ($item['name'] ?? ''));
                            break;
                        }
                    }
                }
                if ($select === null || ($sub !== null && $sub === '')) {
                    continue;
                }
                $options = $this->options->resolve($select);
                if ($options === []) {
                    continue;
                }
                $out[$name] = [
                    'name'    => $name,
                    'label'   => (string) ($field['label'] ?? $name),
                    'value'   => '',
                    'sub'     => $sub,
                    'options' => $options,
                ];
            }
        }
        return array_values($out);
    }

    /** @param list<array{name: string, sub: ?string}> $filters */
    private function hasValue(Page $page, array $filters, string $name, string $value): bool
    {
        $sub = null;
        foreach ($filters as $filter) {
            if ($filter['name'] === $name) {
                $sub = $filter['sub'];
                break;
            }
        }
        $stored = $page->extra[$name] ?? null;
        if ($sub === null) {
            // A select, or a multiple select (a list of values, any of them).
            return in_array($value, FieldSchema::multiValues($stored), true);
        }
        foreach (is_array($stored) ? $stored : [] as $row) {
            if (!is_array($row)) {
                continue;
            }
            foreach ($row as $key => $v) {
                if (strtolower((string) $key) === $sub && is_scalar($v) && trim((string) $v) === $value) {
                    return true;
                }
            }
        }
        return false;
    }

    /** Lower-case, accents removed (intl when available). */
    private function fold(string $text): string
    {
        if (!$this->foldTried) {
            $this->foldTried = true;
            $this->fold = class_exists(\Transliterator::class)
                ? (\Transliterator::create('NFD; [:Nonspacing Mark:] Remove; NFC; Lower()') ?: null)
                : null;
        }
        $out = $this->fold?->transliterate($text);
        return is_string($out) ? $out : mb_strtolower($text);
    }
}
