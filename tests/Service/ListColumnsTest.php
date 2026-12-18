<?php

declare(strict_types=1);

namespace Station0\Tests\Service;

use PHPUnit\Framework\TestCase;
use Station0\Service\CollectionItem;
use Station0\Service\ListColumns;
use Station0\Service\Page;
use Station0\Support\FieldSchema;

final class ListColumnsTest extends TestCase
{
    private const FIELDS = [
        'position' => ['type' => 'select', 'label' => 'Position', 'options' => ['top' => 'Top bar', 'side' => 'Sidebar']],
        'tags'     => ['type' => 'select', 'label' => 'Tags', 'multiple' => true, 'options' => ['a' => 'Alpha', 'b' => 'Beta']],
        'price'    => ['type' => 'number', 'label' => 'Price'],
        'promo'    => ['type' => 'boolean', 'label' => 'Promo'],
        'note'     => ['type' => 'markdown', 'label' => 'Note'],
        'rows'     => ['type' => 'list', 'label' => 'Rows', 'item' => ['x' => ['type' => 'text']]],
        'howto'    => ['type' => 'info', 'label' => 'How to', 'text' => 'hint'],
    ];

    private function fields(array $extra = []): array
    {
        return FieldSchema::normalize(self::FIELDS + $extra);
    }

    /** @return list<string> */
    private function keys(array $spec): array
    {
        return array_column($spec['columns'], 'key');
    }

    private function item(string $slug, string $title, array $extra = [], ?string $publishAt = null, ?string $expireAt = null, string $status = 'published', ?int $sort = null): CollectionItem
    {
        return new CollectionItem('banners', $slug, $title, '', true, $sort, $extra, $status, $publishAt, $expireAt);
    }

    public function testDefaultsAreTheHistoricColumnsUnsortable(): void
    {
        $spec = (new ListColumns())->columns(null, $this->fields());
        self::assertSame(['title', 'status', 'sort'], $this->keys($spec));
        self::assertFalse($spec['configured']);
        self::assertNull($spec['sort']);
        self::assertSame([false, false, false], array_column($spec['columns'], 'sortable'));
    }

    public function testNormalizesKeysDropsUnknownAndDisplayFieldsAndPutsTitleFirst(): void
    {
        $spec = (new ListColumns())->columns(
            ['columns' => ['Position', 'nope', 'howto', 'publishAt', 'title', 'position', 'template'], 'sort' => '-PublishAt'],
            $this->fields(),
        );
        self::assertSame(['title', 'position', 'publishat'], $this->keys($spec), 'template is a page built-in');
        self::assertSame(['key' => 'publishat', 'dir' => 'desc'], $spec['sort']);
        self::assertSame('Position', $spec['columns'][1]['label']);
        self::assertSame('right', $spec['columns'][2]['align'], 'dates align right');

        $page = (new ListColumns())->columns(['columns' => ['template', 'publishedAt']], [], 'page');
        self::assertSame(['title', 'template', 'publishedat'], $this->keys($page));
    }

    public function testDictFormAndFieldClashWithABuiltin(): void
    {
        $fields = $this->fields(['status' => ['type' => 'select', 'label' => 'Stock', 'options' => ['in' => 'In stock']]]);
        $spec   = (new ListColumns())->columns(
            ['columns' => [['field' => 'position', 'label' => 'Placement', 'sortable' => false, 'align' => 'right'], 'status']],
            $fields,
        );
        [, $position, $status] = $spec['columns'];
        self::assertSame(['Placement', false, 'right'], [$position['label'], $position['sortable'], $position['align']]);
        self::assertSame(['field', 'select'], [$status['kind'], $status['type']], 'a schema field named status wins');
        self::assertNull((new ListColumns())->sortOf('position', $spec['columns']), 'not sortable');
    }

    public function testCellValues(): void
    {
        $list = new ListColumns();
        $spec = $list->columns(['columns' => ['position', 'tags', 'price', 'promo', 'note', 'rows', 'expireAt', 'status']], $this->fields());
        $rows = $list->rows([$this->item('a', 'A', [
            'position' => 'top', 'tags' => ['b', 'gone'], 'price' => '12,5', 'promo' => 'true',
            'note' => "**Bold** and [a link](https://x.test)\n\nnext", 'rows' => [['x' => 1], ['x' => 2]],
        ], null, '2026-12-31 23:59', 'draft')], $spec['columns']);
        $c = $rows[0]['cells'];

        self::assertSame(['Top bar'], $c['position']['value']);
        self::assertSame(['Beta', 'gone'], $c['tags']['value']);
        self::assertSame(['gone'], $c['tags']['missing']);
        self::assertSame(12.5, $c['price']['sort']);
        self::assertTrue($c['promo']['value']);
        self::assertSame('Bold and a link next', $c['note']['value']);
        self::assertSame(2, $c['rows']['value']);
        self::assertSame(strtotime('2026-12-31 23:59'), $c['expireat']['value']);
        self::assertSame('draft', $c['status']['value']);
    }

    public function testSortingIsNumericStableAndPutsMissingLastBothWays(): void
    {
        $list  = new ListColumns();
        $spec  = $list->columns(['columns' => ['price', 'position', 'publishAt', 'status']], $this->fields());
        $items = [
            $this->item('c', 'Cherry', ['price' => '9', 'position' => 'top'], '2026-03-01 10:00'),
            $this->item('a', 'Apple', ['price' => '10', 'position' => 'side'], null, null, 'archived'),
            $this->item('b', 'Banana', [], '2026-01-01 10:00', null, 'draft'),
            $this->item('d', 'Date', ['price' => '9', 'position' => 'top']),
        ];
        $rows  = $list->rows($items, $spec['columns']);
        $slugs = fn (array $r): array => array_map(fn ($row) => $row['entity']->slug, $r);

        self::assertSame(['c', 'd', 'a', 'b'], $slugs($list->sort($rows, 'price')), '9 < 10 numerically; tie by title; missing last');
        self::assertSame(['a', 'c', 'd', 'b'], $slugs($list->sort($rows, 'price', 'desc')), 'missing still last');
        self::assertSame(['a', 'c', 'd', 'b'], $slugs($list->sort($rows, 'position')), 'by label: Sidebar < Top bar');
        self::assertSame(['c', 'b', 'a', 'd'], $slugs($list->sort($rows, 'publishat', 'desc')));
        self::assertSame(['b', 'c', 'd', 'a'], $slugs($list->sort($rows, 'status')), 'draft · live · archived');
        self::assertSame(['a', 'b', 'c', 'd'], $slugs($list->sort($rows, 'title')));
    }

    public function testWorksForPages(): void
    {
        $list = new ListColumns(mtime: fn (object $p): ?int => 1_700_000_000);
        $spec = $list->columns(['columns' => ['template', 'publishedAt', 'updated', 'price'], 'sort' => 'publishedAt'], $this->fields(), 'page');
        $one  = new Page('one', 'One', '', template: 'article', publishedAt: '2026-05-01', extra: ['price' => '3']);
        $two  = new Page('two', 'Two', '', template: 'article', publishedAt: '2026-02-01');
        $rows = $list->sort($list->rows([$one, $two], $spec['columns']), 'publishedat');

        self::assertSame(['two', 'one'], array_map(fn ($r) => $r['entity']->slug, $rows));
        self::assertSame('article', $rows[0]['cells']['template']['value']);
        self::assertSame(1_700_000_000, $rows[0]['cells']['updated']['value']);
        self::assertSame('3', $rows[1]['cells']['price']['value']);
    }
}
