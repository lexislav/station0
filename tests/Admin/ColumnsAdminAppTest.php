<?php

declare(strict_types=1);

namespace Station0\Tests\Admin;

use PHPUnit\Framework\TestCase;
use Station0\Tests\Plugin\BootsApp;
use Station0\Tests\Plugin\TestSite;

/**
 * The Layout block (`type: columns`, 0.60) in the page form: offered only
 * where the template's `allowedBlocks` lists it, its columns' palette
 * (`columns.allowedBlocks`), layouts, nested blocks edited in place, the
 * locked placeholder of a type the columns do not take, and the save.
 */
final class ColumnsAdminAppTest extends TestCase
{
    use BootsApp;

    private const BODY = <<<YAML
        Title: About
        Status: published
        ---
        - type: columns
          layout: 1-2
          stack: reverse
          columns:
            - blocks:
                - type: quote
                  text: Left
            - blocks:
                - type: text
                  body: Right text
                - type: gallery
                  title: Not in columns
        - type: text
          body: After
        YAML;

    private static function site(string $manifest): \Closure
    {
        return function (TestSite $site) use ($manifest) {
            $site->write('site/templates/blocks/text/schema.yaml', "label: Text\nfields:\n  body: { type: textarea, label: Text }\n");
            $site->write('site/templates/blocks/text/template.twig', '{{ block.body|markdown }}');
            $site->write('site/templates/blocks/quote/schema.yaml', "label: Quote\nfields:\n  text: { type: text, label: Quote text }\n  wide: { type: text, label: Wide only, columns: false }\n");
            $site->write('site/templates/blocks/quote/template.twig', '<q>{{ block.text }}</q>');
            $site->write('site/templates/blocks/gallery/schema.yaml', "label: Gallery\nfields:\n  title: { type: text, label: Title }\n");
            $site->write('site/templates/blocks/gallery/template.twig', '<div class="g">{{ block.title }}</div>');
            $site->write('site/templates/page.blocks.yaml', $manifest);
            $site->write('site/content/pages/about/page.txt', self::BODY);
        };
    }

    private const MANIFEST = <<<YAML
        allowedBlocks: [text, columns, quote, gallery]
        columns:
          allowedBlocks: [text, quote]
          layouts: [1-1, 1-2]
        YAML;

    private function editForm(string $manifest = self::MANIFEST): string
    {
        $res = $this->get($this->boot([], prepare: self::site($manifest)), '/admin/pages/about/edit');
        self::assertSame(200, $res->getStatusCode());
        return (string) $res->getBody();
    }

    public function testLayoutIsOfferedWithItsColumnPalette(): void
    {
        $html = $this->editForm();
        $start = (int) strpos($html, 'id="block-add-menu"');
        self::assertStringContainsString('data-type="columns"', substr($html, $start, (int) strpos($html, 'id="col-add-menu"') - $start));

        $start = (int) strpos($html, 'id="col-add-menu"');
        $col = substr($html, $start, (int) strpos($html, 'id="block-live"', $start) - $start);
        self::assertStringContainsString('data-type="text"', $col);
        self::assertStringContainsString('data-type="quote"', $col);
        self::assertStringNotContainsString('data-type="gallery"', $col);
        self::assertStringNotContainsString('data-type="columns"', $col);
        self::assertStringContainsString('<template id="block-tpl-columns">', $html);
    }

    public function testNotOfferedWithoutTheAllowList(): void
    {
        $html = $this->editForm("allowedBlocks: [text, quote]\n");
        $start = (int) strpos($html, 'id="block-add-menu"');
        self::assertStringNotContainsString('data-type="columns"', substr($html, $start, (int) strpos($html, '</div>', $start) - $start));
        // A stored layout still opens (its data is never lost).
        self::assertStringContainsString('class="block-item is-layout" data-type="columns"', $html);
    }

    public function testStoredLayoutIsEditedInPlace(): void
    {
        $html = $this->editForm();
        self::assertStringContainsString('class="col-grid col-grid--1-2" data-layout="1-2"', $html);
        self::assertMatchesRegularExpression('#data-layout="1-1" aria-checked="false"#', $html);
        self::assertMatchesRegularExpression('#data-layout="1-2" aria-checked="true"#', $html);
        self::assertStringNotContainsString('data-layout="1-1-1"', $html, 'only the template\'s layouts');
        self::assertMatchesRegularExpression('#data-stack="reverse" aria-checked="true"#', $html);

        self::assertStringContainsString('class="block-item is-nested" data-type="quote"', $html);
        self::assertStringContainsString('value="Left"', $html);
        self::assertStringContainsString('class="block-item is-nested" data-type="text"', $html);
        self::assertMatchesRegularExpression('#class="fcell[^"]*" data-no-columns#', $html, 'columns: false fields are marked');

        // The gallery is not allowed in columns: a locked placeholder with its raw data.
        self::assertStringContainsString('class="block-item is-nested is-unsupported" data-type="gallery"', $html);
        self::assertStringContainsString('<script type="application/json" class="block-raw">{"type":"gallery","title":"Not in columns"}</script>', $html);
        self::assertStringContainsString('Remove the layout?', $html);
    }

    public function testSaveKeepsColumns(): void
    {
        $app  = $this->boot([], prepare: self::site(self::MANIFEST));
        $body = "- type: columns\n  layout: 1-1\n  columns:\n    - blocks:\n        - type: quote\n          text: One\n    - blocks:\n        - type: gallery\n          title: Kept\n- type: text\n  body: Two\n";
        $res  = $this->post($app, '/admin/pages/about/update',
            ['title' => 'About', 'slug' => 'about', 'template' => 'page', 'visibility_status' => 'published', 'body' => $body], '/admin/pages/about/edit');
        self::assertSame(302, $res->getStatusCode());

        $page = $this->get($this->reboot(), '/about');
        $html = (string) $page->getBody();
        self::assertStringContainsString('<div class="columns columns--1-1">', $html);
        self::assertStringContainsString('<q>One</q>', $html);
        self::assertStringContainsString('<!-- block:gallery not supported in columns -->', $html);
        self::assertStringNotContainsString('class="g"', $html);
    }

    public function testSearchFindsTextInColumnsButNotUnsupportedBlocks(): void
    {
        if (!\Station0\Service\SearchIndex::ftsAvailable()) {
            $this->markTestSkipped('SQLite without FTS5');
        }
        $app  = $this->boot([], null, '{% for r in search(query.q ?? "").results %}[{{ r.url }}]{% endfor %}', self::site(self::MANIFEST));
        self::assertStringContainsString('[/about]', (string) $this->get($app, '/?q=right')->getBody(), 'nested text block');
        self::assertStringNotContainsString('[/about]', (string) $this->get($this->reboot(), '/?q=columns')->getBody(), 'gallery is not shown, not indexed');
    }
}
