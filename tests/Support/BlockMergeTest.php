<?php

declare(strict_types=1);

namespace Station0\Tests\Support;

use PHPUnit\Framework\TestCase;
use Station0\Support\BlockMerge;
use Station0\Support\FieldSchema;
use Symfony\Component\Yaml\Yaml;

final class BlockMergeTest extends TestCase
{
    private static function fields(): \Closure
    {
        $schemas = [
            'gallery' => FieldSchema::normalize([
                'title'   => ['type' => 'text'],
                'columns' => ['type' => 'number', 'translate' => false],
                'images'  => ['type' => 'list', 'item' => [
                    'src' => ['type' => 'image', 'translate' => false],
                    'alt' => ['type' => 'text'],
                ]],
            ]),
            'hero' => FieldSchema::normalize([
                'heading' => ['type' => 'text'],
                'photo'   => ['type' => 'image', 'translate' => false],
            ]),
            'quote' => FieldSchema::normalize(['text' => ['type' => 'textarea']]),
        ];
        return static fn (string $type): array => $schemas[$type] ?? [];
    }

    private const DEFAULT = <<<YAML
        - type: gallery
          title: Galerie
          columns: 3
          images:
            - { src: a.jpg, alt: Áčko }
            - { src: b.jpg, alt: Béčko }
            - { src: c.jpg, alt: Céčko }
        - type: hero
          heading: Ahoj
          photo: hero.jpg
        - type: quote
          text: Citát
        YAML;

    public function testSharedFieldsComeFromTheDefaultBlock(): void
    {
        $translated = <<<YAML
            - type: gallery
              title: Gallery
              columns: 9
              images:
                - { src: old.jpg, alt: A }
                - { alt: B }
            - type: hero
              heading: Hello
            - type: quote
              text: Quote
            YAML;
        $merged = Yaml::parse(BlockMerge::mergeBody(self::DEFAULT, $translated, self::fields()));

        self::assertSame('Gallery', $merged[0]['title']);
        self::assertSame(3, $merged[0]['columns']);
        self::assertSame([
            ['src' => 'a.jpg', 'alt' => 'A'],
            ['src' => 'b.jpg', 'alt' => 'B'],
            ['src' => 'c.jpg', 'alt' => 'Céčko'],   // added in the default later: default caption
        ], $merged[0]['images']);
        self::assertSame(['type' => 'hero', 'heading' => 'Hello', 'photo' => 'hero.jpg'], $merged[1]);
        self::assertSame('Quote', $merged[2]['text']);
    }

    public function testTypeMismatchKeepsTheTranslatedBlock(): void
    {
        $translated = "- type: hero\n  heading: Different order\n  photo: own.jpg\n";
        $merged = Yaml::parse(BlockMerge::mergeBody(self::DEFAULT, $translated, self::fields()));
        self::assertSame([['type' => 'hero', 'heading' => 'Different order', 'photo' => 'own.jpg']], $merged);
    }

    public function testNothingToMergeReturnsTheBodyUnchanged(): void
    {
        $quoteOnly = "# keep my formatting\n- type: quote\n  text: Hi\n";
        self::assertSame($quoteOnly, BlockMerge::mergeBody("- type: quote\n  text: Ahoj\n", $quoteOnly, self::fields()));
        self::assertSame('Plain *markdown*', BlockMerge::mergeBody(self::DEFAULT, 'Plain *markdown*', self::fields()));
        self::assertSame("- type: hero\n  heading: X\n", BlockMerge::mergeBody('Markdown default', "- type: hero\n  heading: X\n", self::fields()));
    }

    public function testStripRemovesSharedValuesOfMatchedBlocks(): void
    {
        $posted = <<<YAML
            - type: gallery
              title: Gallery
              columns: 3
              images:
                - { src: a.jpg, alt: A }
                - { src: b.jpg, alt: B }
            - type: hero
              heading: Hello
              photo: hero.jpg
            YAML;
        $stripped = Yaml::parse(BlockMerge::stripBody(self::DEFAULT, $posted, self::fields()));
        self::assertSame(['type' => 'gallery', 'title' => 'Gallery', 'images' => [['alt' => 'A'], ['alt' => 'B']]], $stripped[0]);
        self::assertSame(['type' => 'hero', 'heading' => 'Hello'], $stripped[1]);

        // Round trip: stored translation + default = what the editor saw.
        $merged = Yaml::parse(BlockMerge::mergeBody(self::DEFAULT, BlockMerge::stripBody(self::DEFAULT, $posted, self::fields()), self::fields()));
        self::assertSame('hero.jpg', $merged[1]['photo']);
        self::assertSame('c.jpg', $merged[0]['images'][2]['src']);
    }

    public function testMatchedListsLockableBlocks(): void
    {
        $translated = "- type: gallery\n  title: G\n- type: quote\n  text: Q\n- type: quote\n  text: Q2\n";
        self::assertSame([0 => true], BlockMerge::matched(self::DEFAULT, $translated, self::fields()),
            'quote has no shared fields; index 2 differs in type');
    }

    public function testDumpIsCompactAndRoundTrips(): void
    {
        $blocks = [['type' => 'gallery', 'images' => [['alt' => 'A'], []], 'body' => "a\nb"], ['type' => 'quote', 'text' => 'Q']];
        $yaml   = BlockMerge::dump($blocks);
        self::assertStringStartsWith("- type: gallery\n  images:\n    - alt: A\n", $yaml);
        self::assertSame($blocks, Yaml::parse($yaml));
    }
}
