<?php

declare(strict_types=1);

namespace Station0\Tests\Routing;

use PHPUnit\Framework\TestCase;
use Station0\Support\BlockSizes;
use Station0\Tests\Plugin\BootsApp;
use Station0\Tests\Plugin\TestSite;

/**
 * The Layout block (`type: columns`, 0.60) on the public site: core default
 * markup, a site template with the column data, `container` and
 * `block_sizes()` in nested blocks, `columns: false` fields, unsupported
 * nested blocks left out.
 */
final class ColumnsRenderAppTest extends TestCase
{
    use BootsApp;

    private const BODY = <<<'TXT'
        Title: About
        Status: published
        ---
        - type: text
          body: Intro
        - type: columns
          layout: 1-2
          stack: reverse
          columns:
            - blocks:
                - type: image
                  src: photo.jpg
                  size: wide
            - blocks:
                - type: text
                  body: Right **text**
                - type: price
                  amount: 10
                - type: columns
                  columns: []
            - blocks:
                - type: quote
                  text: Extra column
        TXT;

    private function site(?\Closure $more = null): \Slim\App
    {
        return $this->boot([], null, '<main>{{ content|raw }}</main>', function (TestSite $site) use ($more): void {
            $site->write('site/templates/page.blocks.yaml', "allowedBlocks: [text, image, quote, price, columns]\ncolumns:\n  allowedBlocks: [text, image, quote]\n");
            foreach (['text', 'quote', 'price'] as $type) {
                $site->write("site/templates/blocks/$type/schema.yaml", "label: $type\nfields:\n  text: { type: text }\n");
            }
            $site->write('site/templates/blocks/quote/template.twig', '<q data-col="{{ container.column ?? 0 }}">{{ block.text }}</q>');
            $site->write('site/templates/blocks/price/template.twig', '<b>{{ block.amount }}</b>');
            $site->write('site/templates/blocks/image/schema.yaml', <<<'YAML'
                label: Image
                fields:
                  src: { type: image }
                  size: { type: select, columns: false, options: [content, wide] }
                YAML);
            $site->write('site/templates/blocks/image/template.twig',
                '<img src="{{ block.src }}" data-size="{{ block.size ?? "none" }}" data-frac="{{ container.fraction ?? 1 }}"'
                . ' sizes="{{ block_sizes({content: "C", wide: "W"}, "content") }}">');
            $site->write('site/content/pages/about/page.txt', self::BODY);
            if ($more !== null) {
                $more($site);
            }
        });
    }

    public function testCoreMarkupAndNestedBlocks(): void
    {
        $html = (string) $this->get($this->site(), '/about')->getBody();

        self::assertStringContainsString('<div class="columns columns--1-2 columns--reverse">', $html);
        self::assertSame(2, substr_count($html, '<div class="columns__col">'));
        // Column 1: image with the column context, no `size` (columns: false), column sizes.
        self::assertStringContainsString('src="/media/about/photo.jpg" data-size="none"', $html);
        self::assertStringContainsString('data-frac="0.33333333333333"', $html);
        self::assertStringContainsString('sizes="(min-width: 1088px) 336px, (min-width: 720px) calc(33.33vw - 27px), calc(100vw - 48px)"', $html);
        // Column 2: text, the unsupported `price` + nested layout left out,
        // the extra stored column appended to the last one.
        self::assertStringContainsString('<p>Right <strong>text</strong></p>', $html);
        self::assertStringContainsString('<!-- block:price not supported in columns -->', $html);
        self::assertStringContainsString('<!-- block:columns not supported in columns -->', $html);
        self::assertStringNotContainsString('<b>10</b>', $html);
        self::assertStringContainsString('<q data-col="2">Extra column</q>', $html);
        // Top level text unchanged.
        self::assertStringContainsString('<p>Intro</p>', $html);
    }

    public function testSiteTemplateGetsColumnData(): void
    {
        $app = $this->site(function (TestSite $site): void {
            $site->write('site/templates/blocks/columns/template.twig',
                '<div class="row {{ layout.id }} n{{ layout.count }} {{ layout.parts|join(":") }}">'
                . '{% for col in columns %}<div class="col-md-{{ col.span12 }}" data-i="{{ col.index }}" data-empty="{{ col.empty ? 1 : 0 }}" data-n="{{ col.blocks }}">{{ col.html }}</div>{% endfor %}</div>');
        });
        $html = (string) $this->get($app, '/about')->getBody();
        self::assertStringContainsString('<div class="row 1-2 n2 1:2">', $html);
        self::assertStringContainsString('<div class="col-md-4" data-i="1" data-empty="0" data-n="1">', $html);
        self::assertStringContainsString('<div class="col-md-8" data-i="2" data-empty="0" data-n="4">', $html);
        self::assertStringNotContainsString('columns__col', $html);
    }

    public function testTopLevelSizesAndEmptyColumns(): void
    {
        $app = $this->site(function (TestSite $site): void {
            $site->write('site/content/pages/about/page.txt', <<<'TXT'
                Title: About
                Status: published
                ---
                - type: image
                  src: a.jpg
                  size: wide
                - type: columns
                  layout: bogus
                  columns:
                    - blocks: []
                    - blocks: []
                    - blocks: []
                TXT);
        });
        $html = (string) $this->get($app, '/about')->getBody();
        self::assertStringContainsString('data-size="wide" data-frac="1" sizes="W"', $html);
        // Unknown layout ⇒ equal columns by the stored count; stack only for two.
        self::assertStringContainsString('<div class="columns columns--1-1-1">', $html);
        self::assertSame(3, substr_count($html, '<div class="columns__col"></div>'));
    }

    public function testSizesFormula(): void
    {
        $s = new BlockSizes();
        self::assertSame(504, $s->columnWidth('1-1', 0));
        self::assertSame(672, $s->columnWidth('1-2', 1));
        self::assertSame(325, $s->columnWidth('1-1-1', 2));
        self::assertSame(236, $s->columnWidth('1-1-1-1', 0));
        self::assertSame('(min-width: 1088px) 504px, (min-width: 720px) calc(50vw - 40px), calc(100vw - 48px)', $s->column('1-1', 0));
        self::assertSame('X', $s->of(null, ['a' => 'X'], 'a'));
        self::assertSame('D', $s->of(null, ['d' => 'D'], 'zzz', 'd'));
        self::assertSame('plain', $s->of(null, 'plain', null));
        $custom = BlockSizes::fromConfig(['blocks' => ['contentWidth' => 1200, 'gap' => 0]]);
        self::assertSame(600, $custom->columnWidth('1-1', 0));
    }
}
