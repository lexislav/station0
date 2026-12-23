<?php

declare(strict_types=1);

namespace Station0\Service;

use Station0\Support\FieldSchema;
use Station0\Support\Visibility;

/**
 * What the admin's filtered listings share — a stream's records
 * (StreamRecords) and a collection's items (ItemList): text match, select
 * field filters, page sizes, the query string and the pager.
 *
 * A filter: `name` (front-matter key), `label`, `value` (chosen, '' = any),
 * `sub` (the select of a list field's rows, else null), `options`.
 */
final class ListFilters
{
    public const PER_PAGE = [25, 50, 100];
    public const STATES   = [Visibility::DRAFT, Visibility::PENDING, Visibility::SCHEDULED, Visibility::LIVE, Visibility::EXPIRED, Visibility::ARCHIVED];

    private ?\Transliterator $fold = null;
    private bool $foldTried = false;

    public function __construct(private readonly FieldOptions $options = new FieldOptions())
    {
    }

    /**
     * Filter of a schema field: a select (single / multiple), or a list whose
     * item has one. Null for anything else.
     *
     * @param  array<string, mixed> $field normalized schema field
     * @return ?array{name: string, label: string, value: string, sub: ?string, options: list<array{value: string, label: string, group: string}>}
     */
    public function ofField(array $field): ?array
    {
        $name   = strtolower((string) ($field['name'] ?? ''));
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
        if ($name === '' || $select === null || $sub === '') {
            return null;
        }
        return [
            'name'    => $name,
            'label'   => (string) ($field['label'] ?? $name),
            'value'   => '',
            'sub'     => $sub,
            'options' => $this->options->resolve($select),
        ];
    }

    /**
     * The entity's stored values a filter compares with.
     *
     * @param  array{name: string, sub: ?string} $filter
     * @return list<string>
     */
    public static function values(Page|CollectionItem $entity, array $filter): array
    {
        $stored = $entity->extra[$filter['name']] ?? null;
        if ($filter['sub'] === null) {
            // A select, or a multiple select (a list of values, any of them).
            return FieldSchema::multiValues($stored);
        }
        $out = [];
        foreach (is_array($stored) ? $stored : [] as $row) {
            foreach (is_array($row) ? $row : [] as $key => $v) {
                if (strtolower((string) $key) === $filter['sub'] && is_scalar($v)) {
                    $out[] = trim((string) $v);
                }
            }
        }
        return $out;
    }

    /** `q` of the request: trimmed, at most 200 characters. */
    public static function text(array $params): string
    {
        return is_string($params['q'] ?? null) ? trim(mb_substr($params['q'], 0, 200)) : '';
    }

    /** `state` of the request, '' when it is not one of STATES. */
    public static function state(array $params): string
    {
        return in_array($params['state'] ?? null, self::STATES, true) ? (string) $params['state'] : '';
    }

    /** `f[<name>]` of the request, '' when absent. */
    public static function fieldValue(array $params, string $name): string
    {
        $value = is_array($params['f'] ?? null) ? ($params['f'][$name] ?? '') : '';
        return is_string($value) ? trim($value) : '';
    }

    /** Title or slug contains the folded $needle ({@see fold()}). */
    public function matchesText(Page|CollectionItem $entity, string $needle): bool
    {
        return $needle === '' || str_contains($this->fold($entity->title . ' ' . $entity->slug), $needle);
    }

    /**
     * One page of $matches for `per` / `page` of the request (unknown size ⇒
     * the first one, a page past the end ⇒ the last).
     *
     * @template T of Page|CollectionItem
     * @param  list<T> $matches
     * @return QueryResult<T>
     */
    public static function slice(array $matches, array $params): QueryResult
    {
        $per    = is_scalar($params['per'] ?? null) && in_array((int) $params['per'], self::PER_PAGE, true) ? (int) $params['per'] : self::PER_PAGE[0];
        $pages  = max(1, (int) ceil(count($matches) / $per));
        $page   = is_numeric($params['page'] ?? null) ? min($pages, max(1, (int) $params['page'])) : 1;
        $offset = ($page - 1) * $per;
        return new QueryResult(array_slice($matches, $offset, $per), count($matches), $per, $offset);
    }

    /**
     * Query string for $params with $override applied — empty values and
     * defaults left out, so URLs stay short. $keys = the plain parameters,
     * in this order (then `f`, `per`, `page`).
     *
     * @param array<string, mixed> $params
     * @param array<string, mixed> $override
     * @param list<string>         $keys
     */
    public static function queryString(array $params, array $override, array $keys): string
    {
        $p   = array_replace($params, $override);
        $out = [];
        foreach ($keys as $key) {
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
     * View data of `@admin/_list_pager.twig`.
     *
     * @param \Closure(array<string, mixed>): string $url URL with these parameters replaced
     * @return array{pager: list<?array{n: int, url: string, current: bool}>, prevUrl: ?string, nextUrl: ?string}
     */
    public static function pager(QueryResult $result, \Closure $url): array
    {
        return [
            'pager'   => array_map(
                fn (?int $n): ?array => $n === null ? null : ['n' => $n, 'url' => $url(['page' => $n]), 'current' => $n === $result->page],
                self::pagerNumbers($result->page, $result->pageCount),
            ),
            'prevUrl' => $result->hasPrevious() ? $url(['page' => $result->page - 1]) : null,
            'nextUrl' => $result->hasNext() ? $url(['page' => $result->page + 1]) : null,
        ];
    }

    /** Lower-case, accents removed (intl when available). */
    public function fold(string $text): string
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
