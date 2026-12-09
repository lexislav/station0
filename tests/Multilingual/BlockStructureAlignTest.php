<?php

declare(strict_types=1);

namespace Station0\Tests\Multilingual;

use PHPUnit\Framework\TestCase;
use Station0\Support\BlockMerge;
use Symfony\Component\Yaml\Yaml;

/** BlockMerge::align() / locksStructure(): a translation's block structure follows the default body. */
final class BlockStructureAlignTest extends TestCase
{
    private const DEFAULT = <<<YAML
        - type: text
          body: Úvod
        - type: gallery
          title: Galerie
          images:
            - { src: a.jpg, alt: Áčko }
        - type: text
          body: Závěr
        YAML;

    private \Closure $fieldsOf;

    protected function setUp(): void
    {
        $this->fieldsOf = static fn (string $type): array => $type === 'gallery' ? [
            ['name' => 'title', 'type' => 'text'],
            ['name' => 'images', 'type' => 'list', 'item_fields' => [
                ['name' => 'src', 'type' => 'image', 'translate' => false],
                ['name' => 'alt', 'type' => 'text'],
            ]],
        ] : [['name' => 'body', 'type' => 'textarea']];
    }

    /** @return list<array<string, mixed>> */
    private function align(string $translated, string $default = self::DEFAULT): array
    {
        return Yaml::parse(BlockMerge::align($default, $translated, $this->fieldsOf));
    }

    public function testLocksOnlyWithSharedFieldsInTheDefault(): void
    {
        self::assertTrue(BlockMerge::locksStructure(self::DEFAULT, $this->fieldsOf));
        self::assertFalse(BlockMerge::locksStructure("- type: text\n  body: A\n", $this->fieldsOf));
        self::assertFalse(BlockMerge::locksStructure('Plain *markdown*', $this->fieldsOf));
    }

    public function testAlignedTranslationIsReturnedAsItIs(): void
    {
        $t = "- type: text\n  body: Intro\n- type: gallery\n  title: Gallery\n- type: text\n  body: End\n";
        self::assertSame($t, BlockMerge::align(self::DEFAULT, $t, $this->fieldsOf));
    }

    public function testReorderedBlocksGoBackToTheDefaultOrder(): void
    {
        $out = $this->align("- type: gallery\n  title: Gallery\n- type: text\n  body: Intro\n- type: text\n  body: End\n");
        self::assertSame(['text', 'gallery', 'text'], array_column($out, 'type'));
        self::assertSame(['Intro', 'End'], [$out[0]['body'], $out[2]['body']]);
        self::assertSame('Gallery', $out[1]['title'], 'the moved block keeps its translation');
    }

    public function testMissingBlocksComeFromTheDefaultAndExtraOnesAreDropped(): void
    {
        $out = $this->align("- type: text\n  body: Intro\n- type: quote\n  text: Extra\n");
        self::assertSame(['text', 'gallery', 'text'], array_column($out, 'type'));
        self::assertSame('Intro', $out[0]['body']);
        self::assertSame('Galerie', $out[1]['title'], 'missing block = default copy');
        self::assertSame('Závěr', $out[2]['body']);
    }

    public function testMarkdownTranslationCountsAsOneTextBlock(): void
    {
        $out = $this->align('Just *markdown*');
        self::assertSame(['text', 'gallery', 'text'], array_column($out, 'type'));
        self::assertSame('Just *markdown*', $out[0]['body']);
    }

    public function testNothingToAlignWithoutSharedFieldsOrText(): void
    {
        $t = "- type: quote\n  text: X\n";
        self::assertSame($t, BlockMerge::align("- type: text\n  body: A\n", $t, $this->fieldsOf));
        self::assertSame('', BlockMerge::align(self::DEFAULT, '', $this->fieldsOf), 'empty = follows the default on read');
    }
}
