<?php

declare(strict_types=1);

namespace Station0\Tests\Support;

use PHPUnit\Framework\TestCase;
use Station0\Service\PageRenderer;
use Station0\Support\BlockMerge;
use Station0\Support\BodyBlocks;
use Station0\Support\FieldSchema;
use Station0\Support\Layout;
use Station0\Support\RequiredFields;
use Symfony\Component\Yaml\Yaml;

/** The Layout block (0.60): walker, layouts, translations, required fields. */
final class BodyBlocksTest extends TestCase
{
    /** @return list<array<string, mixed>> */
    private static function body(): array
    {
        return [
            ['type' => 'text', 'body' => 'A'],
            ['type' => 'columns', 'layout' => '1-2', 'columns' => [
                ['blocks' => [['type' => 'image', 'src' => 'a.jpg']]],
                ['blocks' => [['type' => 'text', 'body' => 'B'], ['type' => 'price'], 'junk']],
                ['blocks' => [['type' => 'quote', 'text' => 'Extra']]],
            ]],
        ];
    }

    public function testEachVisitsNestedBlocksWithPaths(): void
    {
        $seen = [];
        BodyBlocks::each(self::body(), function (array $b, array $path, ?array $col) use (&$seen): void {
            $seen[] = $b['type'] . ':' . implode('/', $path) . ($col !== null ? '@' . $col['index'] : '');
        });
        self::assertSame([
            'text:0', 'columns:1',
            'image:1/columns/0/blocks/0@0',
            'text:1/columns/1/blocks/0@1', 'price:1/columns/1/blocks/1@1',
            'quote:1/columns/2/blocks/0@2',
        ], $seen);
    }

    public function testColumnsFoldExtraColumnsIntoTheLast(): void
    {
        $cols = BodyBlocks::columns(self::body()[1]);
        self::assertCount(2, $cols);
        self::assertSame(['text', 'price', 'quote'], array_column($cols[1], 'type'));
        self::assertSame([[], []], BodyBlocks::columns(['type' => 'columns']));
        self::assertSame([], BodyBlocks::nested(['type' => 'text']));
    }

    public function testFlattenLeavesOutUnsupported(): void
    {
        $types = array_column(BodyBlocks::flatten(self::body(), ['text', 'image', 'quote']), 'type');
        self::assertSame(['text', 'image', 'text', 'quote'], $types);
        self::assertSame(['text', 'image', 'text', 'price', 'quote'], array_column(BodyBlocks::flatten(self::body()), 'type'));
        self::assertFalse(BodyBlocks::supported(['type' => 'columns'], ['columns']));
    }

    public function testLayouts(): void
    {
        self::assertSame('1-2', Layout::normalize('1-2'));
        self::assertSame('1-1-1', Layout::normalize('x', 3));
        self::assertSame('1-1', Layout::normalize(null, 0));
        self::assertSame([4, 8], Layout::describe('1-2')['spans']);
        self::assertSame([3, 3, 3, 3], Layout::describe('1-1-1-1')['spans']);
        self::assertSame(['1-1', '2-1'], Layout::filter(['2-1', 'nope', '1-1']));
        self::assertSame(array_keys(Layout::LAYOUTS), Layout::filter(null));
    }

    private static function fields(): \Closure
    {
        $schemas = [
            'image' => FieldSchema::normalize(['src' => ['type' => 'image', 'translate' => false, 'required' => true], 'alt' => ['type' => 'text', 'required' => true]]),
            'quote' => FieldSchema::normalize(['text' => ['type' => 'text']]),
        ];
        return static fn (string $type): array => $schemas[$type] ?? [];
    }

    public function testTranslationsShareNestedFieldsAndLayout(): void
    {
        $default = BlockMerge::dump([
            ['type' => 'columns', 'layout' => '2-1', 'stack' => 'reverse', 'columns' => [
                ['blocks' => [['type' => 'quote', 'text' => 'Ahoj']]],
                ['blocks' => [['type' => 'image', 'src' => 'a.jpg', 'alt' => 'Áčko']]],
            ]],
        ]);
        $translated = BlockMerge::dump([
            ['type' => 'columns', 'layout' => '1-1', 'columns' => [
                ['blocks' => [['type' => 'quote', 'text' => 'Hello']]],
                ['blocks' => [['type' => 'image', 'src' => 'old.jpg', 'alt' => 'A']]],
            ]],
        ]);
        $merged = Yaml::parse(BlockMerge::mergeBody($default, $translated, self::fields()));
        self::assertSame('2-1', $merged[0]['layout']);
        self::assertSame('reverse', $merged[0]['stack']);
        self::assertSame(['type' => 'image', 'src' => 'a.jpg', 'alt' => 'A'], $merged[0]['columns'][1]['blocks'][0]);
        self::assertSame('Hello', $merged[0]['columns'][0]['blocks'][0]['text']);

        $stripped = Yaml::parse(BlockMerge::stripBody($default, $translated, self::fields()));
        self::assertSame(['type' => 'image', 'alt' => 'A'], $stripped[0]['columns'][1]['blocks'][0]);

        self::assertSame(['0.1.0' => true], BlockMerge::matched($default, $translated, self::fields()));
        self::assertTrue(BlockMerge::locksStructure($default, self::fields()));
        self::assertFalse(BlockMerge::locksStructure(BlockMerge::dump([['type' => 'columns', 'columns' => [['blocks' => [['type' => 'quote']]]]]]), self::fields()));
    }

    public function testAlignFollowsTheDefaultColumns(): void
    {
        $default = BlockMerge::dump([
            ['type' => 'quote', 'text' => 'Q'],
            ['type' => 'columns', 'layout' => '1-1', 'columns' => [
                ['blocks' => [['type' => 'image', 'src' => 'a.jpg', 'alt' => 'cs']]],
                ['blocks' => [['type' => 'quote', 'text' => 'cs']]],
            ]],
        ]);
        $translated = BlockMerge::dump([
            ['type' => 'columns', 'layout' => '1-2', 'columns' => [
                ['blocks' => [['type' => 'quote', 'text' => 'en'], ['type' => 'image', 'alt' => 'en']]],
            ]],
        ]);
        $aligned = Yaml::parse(BlockMerge::align($default, $translated, self::fields()));
        self::assertSame('quote', $aligned[0]['type']);
        self::assertSame('1-1', $aligned[1]['layout']);
        self::assertSame([['type' => 'image', 'alt' => 'en']], $aligned[1]['columns'][0]['blocks']);
        self::assertSame([['type' => 'quote', 'text' => 'cs']], $aligned[1]['columns'][1]['blocks']);
    }

    public function testRequiredFieldsInColumns(): void
    {
        $schemaOf = fn (string $t): ?array => ($f = self::fields()($t)) === [] ? null : ['label' => ucfirst($t), 'fields' => $f];
        $blocks = [
            ['type' => 'image', 'src' => 'x.jpg', 'alt' => 'ok'],
            ['type' => 'columns', 'columns' => [
                ['blocks' => [['type' => 'image', 'src' => 'y.jpg']]],
                ['blocks' => [['type' => 'gallery-not-allowed'], ['type' => 'image']]],
            ]],
        ];
        $missing = RequiredFields::missingInBlocks($blocks, $schemaOf, false, ['image', 'text'], 'Rozvržení');
        self::assertSame([
            ['field' => 'alt', 'label' => 'alt', 'block' => 2, 'blockLabel' => 'Image', 'layoutLabel' => 'Rozvržení', 'column' => 1],
            ['field' => 'src', 'label' => 'src', 'block' => 2, 'blockLabel' => 'Image', 'layoutLabel' => 'Rozvržení', 'column' => 2],
            ['field' => 'alt', 'label' => 'alt', 'block' => 2, 'blockLabel' => 'Image', 'layoutLabel' => 'Rozvržení', 'column' => 2],
        ], $missing);
        // Not allowed in columns ⇒ not checked.
        self::assertSame([], RequiredFields::missingInBlocks($blocks, $schemaOf, false, ['text']));
    }

    /** One rule for "is this body a block list?": a YAML list whose first element has a `type`. */
    #[\PHPUnit\Framework\Attributes\DataProvider('bodies')]
    public function testParse(string $body, ?array $expected): void
    {
        self::assertSame($expected, BodyBlocks::parse($body));
        // What visitors see follows the same rule.
        $markdown = trim($body) === '' ? [] : [['type' => 'text', 'body' => trim($body)]];
        self::assertSame($expected ?? $markdown, PageRenderer::blocksOf($body));
    }

    /** @return iterable<string, array{string, ?list<mixed>}> */
    public static function bodies(): iterable
    {
        yield 'empty' => ['', null];
        yield 'white space' => [" \n\n", null];
        yield 'Markdown' => ["# Title\n\nSome *text*: with a colon.", null];
        yield 'Markdown list' => ["- one\n- two", null];
        yield 'Markdown that is a YAML list of maps' => ["- Price: 10\n- Weight: 2 kg", null];
        yield 'typed element only later' => ["- Price: 10\n- type: text\n  body: A", null];
        yield 'first type empty' => ["- type:\n  body: A", null];
        yield 'YAML map' => ["type: text\nbody: A", null];
        yield 'empty list' => [" [ ]\n", []];
        yield 'empty map' => ['{}', null];
        yield 'broken YAML' => ["- type: text\n  body: 'open\n- type: text", null];
        yield 'blocks' => ["\n- type: text\n  body: A\n- type: price\n", [['type' => 'text', 'body' => 'A'], ['type' => 'price']]];
        yield 'flow list' => ['[{type: text, body: A}]', [['type' => 'text', 'body' => 'A']]];
        yield 'mixed list, as stored' => [
            "- type: text\n  body: A\n- body: B\n- just words\n-\n",
            [['type' => 'text', 'body' => 'A'], ['body' => 'B'], 'just words', null],
        ];
    }

    public function testTypeOf(): void
    {
        self::assertSame('quote', BodyBlocks::typeOf(['type' => 'quote']));
        self::assertSame('2024', BodyBlocks::typeOf(['type' => 2024]));
        self::assertSame('text', BodyBlocks::typeOf(['body' => 'x']), 'rendered as text');
        self::assertNull(BodyBlocks::typeOf(['type' => ['a']]));
        self::assertNull(BodyBlocks::typeOf('words'));
        self::assertNull(BodyBlocks::typeOf(null));
    }
}
