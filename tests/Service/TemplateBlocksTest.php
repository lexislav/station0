<?php

declare(strict_types=1);

namespace Station0\Tests\Service;

use PHPUnit\Framework\TestCase;
use Station0\Service\TemplateBlocks;
use Station0\Tests\Support\BlockFixtures;

final class TemplateBlocksTest extends TestCase
{
    private BlockFixtures $fx;

    protected function setUp(): void
    {
        $this->fx = new BlockFixtures();
        // Three known block types. available() returns them sorted: gallery, quote, text.
        $this->fx->addBlock('text', "fields:\n  body:\n    type: textarea\n    label: Text\n");
        $this->fx->addBlock('gallery', "label: Gallery\nfields:\n  columns:\n    type: number\n    default: 3\n");
        $this->fx->addBlock('quote', "label: Quote\nfields:\n  cite:\n    type: text\n");
    }

    protected function tearDown(): void
    {
        $this->fx->cleanup();
    }

    private function make(): TemplateBlocks
    {
        return new TemplateBlocks($this->fx->templatesPath, $this->fx->registry());
    }

    // ─── Layout block `columns` (0.60) ───

    public function testColumnsOnlyWhereTheAllowListNamesThem(): void
    {
        $this->fx->addTemplate('page');
        $this->fx->addTemplate('wide', "allowedBlocks: [text, columns, gallery]\n");
        $this->fx->addTemplate('alone', "allowedBlocks: [columns]\n");
        $this->fx->addTemplate('narrow', "allowedBlocks: [text, columns, gallery, quote]\ncolumns:\n  allowedBlocks: [quote, columns, nope, text]\n  layouts: [1-2, 9-9, 1-1]\n");
        $tb = $this->make();

        self::assertSame([], $tb->allowedBlocks('page'));
        self::assertFalse($tb->columns('page')['enabled'], 'no allow-list ⇒ no Layout block');
        self::assertSame(['gallery', 'quote', 'text'], $tb->columns('page')['allowed']);

        self::assertSame(['text', 'columns', 'gallery'], $tb->allowedBlocks('wide'));
        self::assertTrue($tb->columns('wide')['enabled']);
        self::assertSame(['text', 'gallery'], $tb->columns('wide')['allowed'], 'columns take the palette, minus layouts');
        self::assertSame(['1-1', '1-2', '2-1', '1-1-1', '1-1-1-1'], $tb->columns('wide')['layouts']);

        self::assertSame([], $tb->allowedBlocks('alone'), 'a layout alone ⇒ unrestricted palette');
        self::assertFalse($tb->columns('alone')['enabled']);

        self::assertSame(['quote', 'text'], $tb->columns('narrow')['allowed'], 'own list, known types, never a layout');
        self::assertSame(['1-1', '1-2'], $tb->columns('narrow')['layouts'], 'known ids in their own order');
    }

    // ─── Text block images (0.43.1) ───

    public function testTextBlockImagesAreOffUnlessTurnedOn(): void
    {
        $this->fx->addTemplate('page');
        $this->fx->addTemplate('story', "textBlock:\n  images: true\n");
        $this->fx->addTemplate('plain', "textBlock: { images: no }\n");
        $this->fx->addTemplate('odd', "textBlock: true\n");

        $off = $this->make();
        self::assertFalse($off->textImages('page'), 'default: no image button');
        self::assertTrue($off->textImages('story'));
        self::assertFalse($off->textImages('plain'));
        self::assertFalse($off->textImages('odd'), 'not a map ⇒ the site default');

        $on = new TemplateBlocks($this->fx->templatesPath, $this->fx->registry(), true);
        self::assertTrue($on->textImages('page'), 'site config default');
        self::assertTrue($on->textImages('odd'));
        self::assertFalse($on->textImages('plain'), 'the manifest wins over the site default');
    }

    // ─── Text block format / tools (0.48) ───

    public function testTextBlockFormatAndToolsFromManifestOrConfig(): void
    {
        $this->fx->addTemplate('page');
        $this->fx->addTemplate('mag', "textBlock: { format: basic, tools: [link, Bold, nope] }\n");
        $this->fx->addTemplate('junk', "textBlock: { tools: [nope] }\n");

        $plain = $this->make();
        self::assertSame(['format' => 'full', 'tools' => null, 'images' => false, 'typography' => true], $plain->textBlock('page'));
        self::assertSame(['format' => 'basic', 'tools' => ['bold', 'link'], 'images' => false, 'typography' => true], $plain->textBlock('mag'));

        $site = new TemplateBlocks($this->fx->templatesPath, $this->fx->registry(), true, 'inline', ['bold']);
        self::assertSame(['format' => 'inline', 'tools' => ['bold'], 'images' => true, 'typography' => true], $site->textBlock('page'), 'site config');
        self::assertSame(['format' => 'basic', 'tools' => ['bold', 'link'], 'images' => true, 'typography' => true], $site->textBlock('mag'), 'the manifest wins, key by key');
        self::assertSame(['bold'], $site->textBlock('junk')['tools'], 'nothing valid ⇒ the site default');
    }

    // ─── Text block typography (0.55) ───

    public function testTextBlockTypographyFromManifestOrConfig(): void
    {
        $this->fx->addTemplate('page');
        $this->fx->addTemplate('figures', "textBlock: { typography: false }\n");
        $this->fx->addTemplate('prose', "textBlock: { typography: on }\n");

        $plain = $this->make();
        self::assertTrue($plain->textBlock('page')['typography'], 'default: on');
        self::assertFalse($plain->textBlock('figures')['typography']);

        $site = new TemplateBlocks($this->fx->templatesPath, $this->fx->registry(), false, 'full', null, false);
        self::assertFalse($site->textBlock('page')['typography'], 'site config');
        self::assertTrue($site->textBlock('prose')['typography'], 'the manifest wins');
    }

    // ─── Allow-list ───

    public function testAllowListRestrictsToDeclaredTypesInOrder(): void
    {
        $this->fx->addTemplate('gallery-page', "allowedBlocks:\n  - gallery\n  - text\n");

        // Declared order is preserved (gallery before text), not the globbed order.
        self::assertSame(['gallery', 'text'], $this->make()->allowedBlocks('gallery-page'));
    }

    public function testNoManifestMeansUnrestricted(): void
    {
        $this->fx->addTemplate('page'); // no manifest

        self::assertSame([], $this->make()->allowedBlocks('page'));
    }

    public function testUnknownBlockNamesAreDroppedFromAllowList(): void
    {
        $this->fx->addTemplate('mixed', "allowedBlocks:\n  - text\n  - nope\n  - gallery\n");

        self::assertSame(['text', 'gallery'], $this->make()->allowedBlocks('mixed'));
    }

    public function testAllowListThatFiltersEmptyFallsBackToUnrestricted(): void
    {
        $this->fx->addTemplate('broken', "allowedBlocks:\n  - nope\n  - alsonope\n");

        // Nothing survived ⇒ [] so the caller shows the full palette, never empty.
        self::assertSame([], $this->make()->allowedBlocks('broken'));
    }

    public function testDuplicatesInAllowListAreCollapsed(): void
    {
        $this->fx->addTemplate('dupes', "allowedBlocks:\n  - text\n  - text\n  - gallery\n");

        self::assertSame(['text', 'gallery'], $this->make()->allowedBlocks('dupes'));
    }

    // ─── Pre-seeding ───

    public function testDefaultBlocksReturnedInOrder(): void
    {
        $this->fx->addTemplate(
            'gallery-page',
            "allowedBlocks:\n  - text\n  - gallery\ndefaultBlocks:\n  - gallery\n  - text\n",
        );

        self::assertSame(['gallery', 'text'], $this->make()->defaultBlocks('gallery-page'));
    }

    public function testNoDefaultBlocksDeclaredMeansEmpty(): void
    {
        $this->fx->addTemplate('page', "allowedBlocks:\n  - text\n");

        self::assertSame([], $this->make()->defaultBlocks('page'));
    }

    public function testDefaultBlockNotInAllowListIsDropped(): void
    {
        $this->fx->addTemplate(
            'restricted',
            "allowedBlocks:\n  - text\ndefaultBlocks:\n  - text\n  - gallery\n",
        );

        // gallery is not allowed here ⇒ dropped; text survives.
        self::assertSame(['text'], $this->make()->defaultBlocks('restricted'));
    }

    public function testUnknownDefaultBlockIsDropped(): void
    {
        $this->fx->addTemplate('page', "defaultBlocks:\n  - gallery\n  - phantom\n");

        // No allow-list ⇒ any known block may be seeded; unknown ones are ignored.
        self::assertSame(['gallery'], $this->make()->defaultBlocks('page'));
    }

    public function testManifestsAreResolvedPerTemplateIndependently(): void
    {
        $this->fx->addTemplate('a', "allowedBlocks:\n  - text\n");
        $this->fx->addTemplate('b', "allowedBlocks:\n  - gallery\n");

        $tb = $this->make();
        self::assertSame(['text'], $tb->allowedBlocks('a'));
        self::assertSame(['gallery'], $tb->allowedBlocks('b'));
    }

    // ─── Page fields / builder switch ───

    public function testFieldsAreNormalizedFromManifest(): void
    {
        $this->fx->addTemplate('product', <<<YAML
            fields:
              subtitle:
                type: text
                label: Subtitle
              features:
                type: list
                item:
                  title:
                    type: text
            YAML);

        $fields = $this->make()->fields('product');

        self::assertSame(['subtitle', 'features'], array_column($fields, 'name'));
        self::assertSame('features', $fields[1]['name']);
        self::assertSame('title', $fields[1]['item_fields'][0]['name']);
        self::assertArrayNotHasKey('item', $fields[1]);
    }

    public function testReservedInvalidAndDuplicateFieldNamesAreDropped(): void
    {
        $this->fx->addTemplate('product', <<<YAML
            fields:
              Title: { type: text }
              published: { type: boolean }
              body: { type: textarea }
              "9lives": { type: text }
              "has space": { type: text }
              price: { type: number }
              Price: { type: text }
            YAML);

        self::assertSame(['price'], array_column($this->make()->fields('product'), 'name'));
    }

    public function testNoManifestMeansNoFieldsAndBuilderOn(): void
    {
        $this->fx->addTemplate('page');

        self::assertSame([], $this->make()->fields('page'));
        self::assertTrue($this->make()->builderEnabled('page'));
    }

    public function testBlocksFalseTurnsBuilderOff(): void
    {
        $this->fx->addTemplate('fields-only', "blocks: false\nfields:\n  price:\n    type: number\n");
        $this->fx->addTemplate('mixed', "blocks: true\nfields:\n  price:\n    type: number\n");

        self::assertFalse($this->make()->builderEnabled('fields-only'));
        self::assertTrue($this->make()->builderEnabled('mixed'));
    }

    // ─── Layout (tabs / meta / seo) ───

    public function testNoTabsMeansOneContentTabWithEveryField(): void
    {
        $this->fx->addTemplate('plain', "fields:\n  a: { type: text }\n  b: { type: text, section: meta }\n");

        self::assertSame([
            'tabs' => [['id' => 'content', 'label' => null, 'fields' => ['a'], 'blocks' => true]],
            'meta' => ['b'],
            'seo'  => [],
        ], $this->make()->layout('plain'));
    }

    public function testFieldsGoToTheirTabsAndTheBuilderToTheTabThatAsks(): void
    {
        $this->fx->addTemplate('shop', <<<YAML
            tabs:
              details: { label: Details, fields: [sku] }
              content: { label: Text, blocks: true }
              empty: { label: Nothing }
              seo: { fields: [teaser] }
              Bad id: { label: x }
            fields:
              intro: { type: info, text: Hi }
              sku: { type: text }
              color: { type: color, tab: content }
              price: { type: number, section: meta, tab: details }
              teaser: { type: text }
              stray: { type: text, tab: nowhere }
            YAML);

        $layout = $this->make()->layout('shop');
        self::assertSame([
            ['id' => 'details', 'label' => 'Details', 'fields' => ['intro', 'sku', 'stray'], 'blocks' => false],
            ['id' => 'content', 'label' => 'Text', 'fields' => ['color'], 'blocks' => true],
        ], $layout['tabs'], 'unassigned fields go to the first tab; a tab with nothing is dropped');
        self::assertSame(['price'], $layout['meta'], 'section: meta wins over tab:');
        self::assertSame(['teaser'], $layout['seo']);
    }

    public function testFieldsOnlyTemplateHasNoBuilderTab(): void
    {
        $this->fx->addTemplate('form', "blocks: false\ntabs:\n  a: { label: A, blocks: true }\n  b: { label: B }\nfields:\n  x: { type: text, tab: b }\n");

        self::assertSame(
            [['id' => 'b', 'label' => 'B', 'fields' => ['x'], 'blocks' => false]],
            $this->make()->layout('form')['tabs'],
        );
    }
}
