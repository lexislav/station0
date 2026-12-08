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
     */
    public function __construct(
        public readonly array $items,
        public readonly int $total,
        public readonly ?int $limit = null,
        public readonly int $offset = 0,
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

    /** @return \ArrayIterator<int, T> */
    public function getIterator(): \ArrayIterator
    {
        return new \ArrayIterator($this->items);
    }

    public function count(): int
    {
        return count($this->items);
    }

    /** @return array{items: list<T>, total: int, limit: ?int, offset: int, page: int, pageCount: int} */
    public function jsonSerialize(): array
    {
        return [
            'items'     => $this->items,
            'total'     => $this->total,
            'limit'     => $this->limit,
            'offset'    => $this->offset,
            'page'      => $this->page,
            'pageCount' => $this->pageCount,
        ];
    }
}
