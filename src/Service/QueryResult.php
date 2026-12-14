<?php

declare(strict_types=1);

namespace Station0\Service;

/**
 * One page of a content query (ContentQuery): the entities of the slice
 * plus what a pager needs. Iterable and countable, so a template loops over
 * it directly — `{% for p in pages({...}) %}`, `|length` = entities on this
 * page, `.total` = all matches.
 *
 * @template T of Page|CollectionItem
 * @implements \IteratorAggregate<int, T>
 */
final class QueryResult implements \IteratorAggregate, \Countable, \JsonSerializable
{
    /** 1-based number of this page (1 without a limit). */
    public readonly int $page;

    /** Number of pages for this limit (1 without a limit, 0 when nothing matched). */
    public readonly int $pageCount;

    /**
     * @param list<T> $items the slice
     * @param int     $total matches before the slice
     * @param ?int    $limit null = no limit
     * @param array<string, array<string, int>> $facets field ⇒ value key ⇒ count (`facets` option)
     */
    public function __construct(
        public readonly array $items,
        public readonly int $total,
        public readonly ?int $limit = null,
        public readonly int $offset = 0,
        public readonly array $facets = [],
    ) {
        $this->page      = $limit !== null && $limit > 0 ? intdiv($offset, $limit) + 1 : 1;
        $this->pageCount = $total === 0 ? 0 : ($limit !== null && $limit > 0 ? (int) ceil($total / $limit) : 1);
    }

    /** A next page exists. */
    public function hasNext(): bool
    {
        return $this->offset + count($this->items) < $this->total;
    }

    /** A previous page exists. */
    public function hasPrevious(): bool
    {
        return $this->offset > 0 && $this->total > 0;
    }

    /**
     * Count of $value in the facet $field (0 when none / not asked for);
     * $value is keyed as the facets are — `result.facet('rubrika', item)`.
     */
    public function facet(string $field, mixed $value): int
    {
        $value = match (true) {
            $value instanceof Page           => $value->urlPath,
            $value instanceof CollectionItem => $value->slug,
            default                          => $value,
        };
        return is_scalar($value) ? ($this->facets[strtolower(trim($field))][self::facetKey($value)] ?? 0) : 0;
    }

    /** The key a facet value is counted under: trimmed, lower-cased; booleans 'true' / 'false'. */
    public static function facetKey(string|int|float|bool $value): string
    {
        return is_bool($value) ? ($value ? 'true' : 'false') : mb_strtolower(trim((string) $value));
    }

    /** @return \ArrayIterator<int, T> */
    public function getIterator(): \ArrayIterator
    {
        return new \ArrayIterator($this->items);
    }

    public function count(): int
    {
        return count($this->items);
    }

    /** @return array{items: list<T>, total: int, limit: ?int, offset: int, page: int, pageCount: int, facets?: array<string, array<string, int>>} */
    public function jsonSerialize(): array
    {
        return ($this->facets !== [] ? ['facets' => $this->facets] : []) + [
            'items'     => $this->items,
            'total'     => $this->total,
            'limit'     => $this->limit,
            'offset'    => $this->offset,
            'page'      => $this->page,
            'pageCount' => $this->pageCount,
        ];
    }
}
