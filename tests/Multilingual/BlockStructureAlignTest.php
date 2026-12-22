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

    // ── An element without a `type` in the list (written by hand) ─────────

    private const MIXED_DEFAULT = <<<YAML
        - type: gallery
          title: Galerie
          images:
            - { src: a.jpg, alt: Áčko }
        - body: Bez typu
        - jen slova
        - type: text
          body: Závěr
        YAML;

    private const MIXED = <<<YAML
        - type: gallery
          title: Gallery
          images:
            - { src: old.jpg, alt: A }
        - body: No type
        - only words
        - type: text
          body: End
        YAML;

    public function testMixedListSharesFieldsAndKeepsEveryElement(): void
    {
        $rest = [['body' => 'No type'], 'only words', ['type' => 'text', 'body' => 'End']];

        $merged = Yaml::parse(BlockMerge::mergeBody(self::MIXED_DEFAULT, self::MIXED, $this->fieldsOf));
        self::assertSame([['src' => 'a.jpg', 'alt' => 'A']], $merged[0]['images'], 'shared image from the default');
        self::assertSame('Gallery', $merged[0]['title']);
        self::assertSame($rest, array_slice($merged, 1));

        $stripped = Yaml::parse(BlockMerge::stripBody(self::MIXED_DEFAULT, self::MIXED, $this->fieldsOf));
        self::assertSame([['alt' => 'A']], $stripped[0]['images']);
        self::assertSame($rest, array_slice($stripped, 1));

        self::assertSame([0 => true], BlockMerge::matched(self::MIXED_DEFAULT, self::MIXED, $this->fieldsOf));
        self::assertTrue(BlockMerge::locksStructure(self::MIXED_DEFAULT, $this->fieldsOf));
        self::assertSame(self::MIXED, BlockMerge::align(self::MIXED_DEFAULT, self::MIXED, $this->fieldsOf), 'already aligned');
    }

    public function testMixedTranslationLosesNothingWhenAligned(): void
    {
        $t = "- type: text\n  body: Intro\n- only words\n- note: Kept\n  body: Second\n- type: quote\n  text: Extra\n- type: text\n  body: Third\n";
        $out = $this->align($t);
        self::assertSame(['type' => 'text', 'body' => 'Intro'], $out[0]);
        self::assertSame('Galerie', $out[1]['title'], 'missing block = default copy');
        self::assertSame(['note' => 'Kept', 'body' => 'Second'], $out[2], 'no type = the text block it renders as');
        self::assertSame(['only words', ['type' => 'quote', 'text' => 'Extra'], ['type' => 'text', 'body' => 'Third']], array_slice($out, 3), 'the rest at the end');

        $again = BlockMerge::dump($out);
        self::assertSame($again, BlockMerge::align(self::DEFAULT, $again, $this->fieldsOf), 'a second save changes nothing');
    }

    public function testMixedDefaultDropsNothingFromATranslation(): void
    {
        $out = $this->align("- type: text\n  body: One\n- type: text\n  body: Two\n- type: quote\n  text: Extra\n- type: text\n  body: Three\n", self::MIXED_DEFAULT);
        self::assertSame('Galerie', $out[0]['title']);
        self::assertSame(['One', 'jen slova', 'Two'], [$out[1]['body'], $out[2], $out[3]['body']]);
        self::assertSame([['type' => 'quote', 'text' => 'Extra'], ['type' => 'text', 'body' => 'Three']], array_slice($out, 4));
    }

    public function testMixedListKeepsWhatIsLeftInLayoutColumns(): void
    {
        $default = self::DEFAULT . "\n- type: columns\n  layout: 1-1\n  columns:\n    - blocks: [{type: text, body: L}]\n    - blocks: []\n";
        $t = "- type: text\n  body: Intro\n- words\n- type: columns\n  columns:\n"
           . "    - blocks: [{type: quote, text: Q}, loose, {body: untyped}, {type: text, body: Left}]\n    - blocks: []\n    - blocks: [{type: text, body: Third}]\n";
        $yaml = BlockMerge::align($default, $t, $this->fieldsOf);
        $out  = Yaml::parse($yaml);
        self::assertSame([
            ['blocks' => [['type' => 'text', 'body' => 'Left'], ['type' => 'quote', 'text' => 'Q'], 'loose', ['body' => 'untyped']]],
            ['blocks' => []],
            ['blocks' => [['type' => 'text', 'body' => 'Third']]],
        ], $out[3]['columns']);
        self::assertSame('words', $out[4]);
        self::assertSame($yaml, BlockMerge::align($default, $yaml, $this->fieldsOf));
    }
}
