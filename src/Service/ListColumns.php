<?php

declare(strict_types=1);

namespace Station0\Service;

use League\CommonMark\CommonMarkConverter;
use Station0\Support\FieldSchema;
use Station0\Support\SortKey;
use Station0\Support\Visibility;

/**
 * Columns of an admin content listing (`list:` in `_collection.yaml`):
 * which columns, the value and sort key of each cell, and the order.
 *
 *   list:
 *     columns: [title, position, publishAt, expireAt, status]
 *     sort: -publishAt                 # "-" = descending; omitted = stored order
 *
 * A column is a built-in key (BUILTIN, plus PAGE_BUILTIN for pages) or a
 * schema field name; a field wins over a built-in of the same name (like
 * `CollectionRepository::claimedVisibilityKeys()`). Dict form:
 * `{field: position, label: Placement, sortable: false, align: right}`.
 * `title` is always the first column. Unknown keys and display-only fields
 * are dropped.
 *
 * Entity-agnostic: works on `CollectionItem` and `Page` (same property
 * names for the built-ins, schema fields in `extra`). Select labels are
 * resolved once per column, then looked up per row.
 */
final class ListColumns
{
    /** Built-in column keys (lower-case) ⇒ kind of value. */
    public const BUILTIN = [
        'title'     => 'title',
        'slug'      => 'slug',
        'status'    => 'status',
        'sort'      => 'number',
        'publishat' => 'date',
        'expireat'  => 'date',
        'updated'   => 'date',
    ];

    /** Built-ins only pages have. */
    public const PAGE_BUILTIN = [
        'template'    => 'text',
        'publishedat' => 'date',
        'author'      => 'text',
    ];

    /** Columns without a `list:` configuration (the historic table). */
    public const DEFAULT_COLUMNS = ['title', 'status', 'sort'];

    /** Order of the status column, earliest first. */
    public const STATE_ORDER = ['draft', 'pending', 'scheduled', 'live', 'hidden', 'expired', 'archived'];

    /** Characters a long-text cell keeps. */
    public const TEXT_MAX = 80;

    private const RIGHT = ['number', 'date', 'list'];

    private ?CommonMarkConverter $markdown = null;

    public function __construct(
        private readonly FieldOptions $options = new FieldOptions(),
        /**
         * Modification time of an entity for the `updated` column; default =
         * mtime of its content file.
         *
         * @var (\Closure(object): ?int)|null
         */
        private readonly ?\Closure $mtime = null,
        /** @var (\Closure(string): string)|null label of a page template (TemplateBlocks::label()) for the `template` column */
        private readonly ?\Closure $templateLabel = null,
    ) {}

    /**
     * Normalize a `list:` definition against the entity's fields.
     *
     * @param  mixed                          $list   the `list` value (null = defaults)
     * @param  list<array<string, mixed>>     $fields normalized (list-form) schema fields
     * @param  string                         $kind   'item' | 'page'
     * @return array{columns: list<array<string, mixed>>, sort: ?array{key: string, dir: string}, configured: bool}
     */
    public function columns(mixed $list, array $fields, string $kind = 'item'): array
    {
        $configured = is_array($list) && isset($list['columns']) && is_array($list['columns']) && $list['columns'] !== [];
        $raw        = $configured ? $list['columns'] : self::DEFAULT_COLUMNS;

        $byName = [];
        foreach ($fields as $field) {
            $name = strtolower((string) ($field['name'] ?? ''));
            if ($name !== '' && !FieldSchema::isDisplay($field)) {
                $byName[$name] = $field;
            }
        }
        $builtin = self::BUILTIN + ($kind === 'page' ? self::PAGE_BUILTIN : []);

        $columns = [];
        foreach ($raw as $entry) {
            $opts = [];
            if (is_array($entry)) {
                $opts  = $entry;
                $entry = $entry['field'] ?? $entry['key'] ?? null;
            }
            if (!is_string($entry) && !is_int($entry)) {
                continue;
            }
            $key = strtolower(trim((string) $entry));
            if ($key === '' || isset($columns[$key])) {
                continue;
            }
            if (isset($byName[$key]) && $key !== 'title') {
                $field = $byName[$key];
                $type  = (string) ($field['type'] ?? 'text');
                $column = [
                    'key'   => $key,
                    'kind'  => 'field',
                    'type'  => $type,
                    'field' => $field,
                    'label' => (string) ($field['label'] ?? $field['name'] ?? $key),
                ];
            } elseif (isset($builtin[$key])) {
                $column = ['key' => $key, 'kind' => 'builtin', 'type' => $builtin[$key], 'field' => null, 'label' => null];
            } else {
                continue;
            }
            if (isset($opts['label']) && is_scalar($opts['label']) && trim((string) $opts['label']) !== '') {
                $column['label'] = trim((string) $opts['label']);
            }
            $column['sortable'] = $configured && ($opts['sortable'] ?? true) !== false;
            $align              = $opts['align'] ?? null;
            $column['align']    = in_array($align, ['left', 'right'], true)
                ? $align
                : (in_array($column['type'], self::RIGHT, true) && $key !== 'sort' ? 'right' : 'left');
            $columns[$key] = $column;
        }

        $title = $columns['title'] ?? [
            'key' => 'title', 'kind' => 'builtin', 'type' => 'title', 'field' => null, 'label' => null,
            'sortable' => $configured, 'align' => 'left',
        ];
        unset($columns['title']);
        $columns = ['title' => $title] + $columns;

        foreach ($columns as $key => $column) {
            if ($column['type'] === 'select') {
                $columns[$key]['labels'] = $this->labelMap($column['field']);
            }
        }

        $sort = null;
        if ($configured && is_string($list['sort'] ?? null)) {
            $sort = $this->sortOf($list['sort'], $columns);
        }

        return ['columns' => array_values($columns), 'sort' => $sort, 'configured' => $configured];
    }

    /**
     * A `[key, dir]` pair for "-publishAt" / "title", or null when the key
     * is not a sortable column.
     *
     * @param  list<array<string, mixed>>|array<string, array<string, mixed>> $columns
     * @return ?array{key: string, dir: string}
     */
    public function sortOf(string $spec, array $columns, ?string $dir = null): ?array
    {
        $spec = trim($spec);
        $desc = str_starts_with($spec, '-');
        $key  = strtolower(ltrim($spec, '-+'));
        foreach ($columns as $column) {
            if ($column['key'] === $key && $column['sortable']) {
                $d = $dir ?? ($desc ? 'desc' : 'asc');
                return ['key' => $key, 'dir' => $d === 'desc' ? 'desc' : 'asc'];
            }
        }
        return null;
    }

    /**
     * One row per entity: `entity` and `cells` (key ⇒ {value, sort,
     * missing}). Value by column type: select ⇒ list of labels, boolean ⇒
     * bool, date ⇒ timestamp, list ⇒ row count, text kinds ⇒ string;
     * '' / null / [] = empty.
     *
     * @param  iterable<object>           $entities
     * @param  list<array<string, mixed>> $columns from columns()
     * @return list<array{entity: object, cells: array<string, array{value: mixed, sort: float|string|null, missing: list<string>}>}>
     */
    public function rows(iterable $entities, array $columns): array
    {
        $rows = [];
        foreach ($entities as $entity) {
            $cells = [];
            foreach ($columns as $column) {
                $cells[$column['key']] = $this->cell($entity, $column);
            }
            $rows[] = ['entity' => $entity, 'cells' => $cells];
        }
        return $rows;
    }

    /**
     * Rows ordered by a column; empty values last in both directions,
     * stable, ties by title then slug.
     *
     * @param  list<array{entity: object, cells: array<string, array<string, mixed>>}> $rows
     * @return list<array{entity: object, cells: array<string, array<string, mixed>>}>
     */
    public function sort(array $rows, string $key, string $dir = 'asc'): array
    {
        $sign  = $dir === 'desc' ? -1 : 1;
        $index = array_keys($rows);
        usort($index, function (int $a, int $b) use ($rows, $key, $sign): int {
            $ka = $rows[$a]['cells'][$key]['sort'] ?? null;
            $kb = $rows[$b]['cells'][$key]['sort'] ?? null;
            if ($ka === null || $kb === null) {
                if ($ka !== $kb) {
                    return $ka === null ? 1 : -1;
                }
            } elseif (($c = SortKey::compare($ka, $kb)) !== 0) {
                return $sign * $c;
            }
            if ($key !== 'title') {
                $ta = SortKey::of($rows[$a]['entity']->title ?? '') ?? '';
                $tb = SortKey::of($rows[$b]['entity']->title ?? '') ?? '';
                if (($c = SortKey::compare($ta, $tb)) !== 0) {
                    return $c;
                }
            }
            $c = strcmp((string) ($rows[$a]['entity']->slug ?? ''), (string) ($rows[$b]['entity']->slug ?? ''));
            return $c !== 0 ? $c : $a <=> $b;
        });
        return array_map(fn (int $i) => $rows[$i], $index);
    }

    /**
     * $entities ordered by $sort ({@see sort()}); only that column's cells are built.
     *
     * @template T of object
     * @param  list<T>                          $entities
     * @param  list<array<string, mixed>>       $columns
     * @param  array{key: string, dir: string}  $sort
     * @return list<T>
     */
    public function order(array $entities, array $columns, array $sort): array
    {
        $only = array_values(array_filter($columns, fn (array $c): bool => $c['key'] === $sort['key']));
        return array_column($this->sort($this->rows($entities, $only), $sort['key'], $sort['dir']), 'entity');
    }

    // ─── Cells ───

    /** @return array{value: mixed, sort: float|string|null, missing: list<string>} */
    private function cell(object $entity, array $column): array
    {
        $key = $column['key'];
        if ($column['kind'] === 'builtin') {
            return match ($key) {
                'title'       => $this->plain((string) $entity->title),
                'slug'        => $this->plain((string) $entity->slug),
                'status'      => $this->status($entity),
                'sort'        => ['value' => $entity->sort, 'sort' => $entity->sort === null ? null : (float) $entity->sort, 'missing' => []],
                'publishat'   => $this->date(Visibility::timestamp($entity->publishAt)),
                'expireat'    => $this->date(Visibility::timestamp($entity->expireAt)),
                'publishedat' => $this->date(Visibility::timestamp($entity->publishedAt ?? null)),
                'updated'     => $this->date($this->mtime !== null ? ($this->mtime)($entity) : $this->fileMtime($entity)),
                'template'    => $this->plain($this->templateLabel !== null ? ($this->templateLabel)((string) ($entity->template ?? '')) : (string) ($entity->template ?? '')),
                'author'      => $this->plain((string) ($entity->author ?? '')),
                default       => ['value' => null, 'sort' => null, 'missing' => []],
            };
        }

        $raw = $this->extra($entity, $key);
        return match ($column['type']) {
            'select'   => $this->select($raw, $column),
            'boolean'  => $this->boolean($raw),
            'number'   => $this->number($raw),
            'list'     => $this->listCount($raw),
            'markdown' => $this->longText($this->markdownText($raw)),
            'textarea' => $this->longText(is_scalar($raw) ? (string) $raw : ''),
            'image', 'file' => $this->plain(is_scalar($raw) ? trim((string) $raw) : ''),
            default    => $this->plain(is_scalar($raw) ? (string) $raw : ''),
        };
    }

    private function extra(object $entity, string $key): mixed
    {
        $extra = $entity->extra ?? [];
        if (array_key_exists($key, $extra)) {
            return $extra[$key];
        }
        foreach ($extra as $k => $v) {
            if (strtolower((string) $k) === $key) {
                return $v;
            }
        }
        return null;
    }

    private function plain(string $value): array
    {
        $value = trim($value);
        return ['value' => $value, 'sort' => $value === '' ? null : SortKey::of($value), 'missing' => []];
    }

    private function longText(string $text): array
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));
        $cut  = mb_strlen($text) > self::TEXT_MAX ? rtrim(mb_substr($text, 0, self::TEXT_MAX - 1)) . '…' : $text;
        return ['value' => $cut, 'full' => $text, 'sort' => $text === '' ? null : SortKey::of($text), 'missing' => []];
    }

    private function number(mixed $raw): array
    {
        if (!is_scalar($raw) || trim((string) $raw) === '') {
            return ['value' => '', 'sort' => null, 'missing' => []];
        }
        $key = SortKey::of($raw);
        return ['value' => trim((string) $raw), 'sort' => $key, 'missing' => []];
    }

    private function boolean(mixed $raw): array
    {
        if ($raw === null || $raw === '') {
            return ['value' => null, 'sort' => null, 'missing' => []];
        }
        $on = is_bool($raw) ? $raw : in_array(strtolower(trim((string) $raw)), ['1', 'true', 'yes', 'on'], true);
        return ['value' => $on, 'sort' => $on ? 1.0 : 0.0, 'missing' => []];
    }

    private function listCount(mixed $raw): array
    {
        $n = is_array($raw) ? count($raw) : 0;
        return ['value' => $n, 'sort' => $n > 0 ? (float) $n : null, 'missing' => []];
    }

    private function date(?int $ts): array
    {
        return ['value' => $ts, 'sort' => $ts === null ? null : (float) $ts, 'missing' => []];
    }

    private function status(object $entity): array
    {
        $state = method_exists($entity, 'state') ? (string) $entity->state() : '';
        $pos   = array_search($state, self::STATE_ORDER, true);
        return ['value' => $state, 'sort' => $pos === false ? null : (float) $pos, 'missing' => []];
    }

    private function select(mixed $raw, array $column): array
    {
        $values = FieldSchema::multiValues($raw);
        if (!FieldSchema::isMultiple($column['field']) && $values !== []) {
            $values = [$values[0]];
        }
        $labels  = [];
        $missing = [];
        foreach ($values as $v) {
            if (isset($column['labels']['k' . $v])) {
                $labels[] = $column['labels']['k' . $v];
            } else {
                $labels[]  = $v;
                $missing[] = $v;
            }
        }
        return [
            'value'   => $labels,
            'sort'    => $labels === [] ? null : SortKey::of(implode(', ', $labels)),
            'missing' => $missing,
        ];
    }

    /** @return array<string, string> 'k' . value ⇒ label ('k' keeps numeric values string keys) */
    private function labelMap(array $field): array
    {
        $map = [];
        foreach ($this->options->resolve($field) as $option) {
            $map['k' . $option['value']] = (string) $option['label'];
        }
        return $map;
    }

    private function markdownText(mixed $raw): string
    {
        if (!is_scalar($raw) || trim((string) $raw) === '') {
            return '';
        }
        $this->markdown ??= new CommonMarkConverter(['html_input' => 'strip', 'allow_unsafe_links' => false]);
        $html = (string) $this->markdown->convert((string) $raw);
        return html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    private function fileMtime(object $entity): ?int
    {
        $file = (string) ($entity->filePath ?? '');
        return $file !== '' && is_file($file) ? (int) filemtime($file) : null;
    }
}
