<?php

declare(strict_types=1);

namespace Station0\Tests\Admin;

use PHPUnit\Framework\TestCase;
use Station0\Tests\Plugin\BootsApp;
use Station0\Tests\Plugin\TestSite;

/**
 * Textarea fields grow with their text (`data-autogrow`) unless the schema
 * sets `rows: N` (fixed height); text blocks grow (ToastUI `height: 'auto'`).
 */
final class TextareaAutogrowAppTest extends TestCase
{
    use BootsApp;

    private function html(string $path, \Closure $prepare): string
    {
        $res = $this->get($this->boot([], prepare: $prepare), $path);
        self::assertSame(200, $res->getStatusCode(), $path);
        return (string) $res->getBody();
    }

    private static function textarea(string $html, string $marker): string
    {
        self::assertSame(1, preg_match('#<textarea[^>]*' . preg_quote($marker, '#') . '[^>]*>#', $html, $m), $marker);
        return $m[0];
    }

    public function testPageFieldsGrowUnlessRowsIsSet(): void
    {
        $html = $this->html('/admin/pages/about/edit', function (TestSite $site) {
            $site->write('site/templates/page.blocks.yaml', <<<YAML
                fields:
                  perex: { type: textarea, label: Perex, rows: 4 }
                  notes: { type: textarea, label: Notes }
                  odd:   { type: textarea, label: Odd, rows: lots }
                YAML);
            $site->write('site/templates/blocks/quote/schema.yaml', "label: Quote\nfields:\n  text: { type: textarea, label: Text, rows: 2 }\n  note: { type: textarea, label: Note }\n");
            $site->write('site/templates/blocks/quote/template.twig', '{{ block.text }}');
            $site->write('site/content/pages/about/page.txt', "Title: About\nStatus: published\n---\n- type: quote\n  text: Hi\n");
        });

        $perex = self::textarea($html, 'data-field="perex"');
        self::assertStringContainsString('rows="4"', $perex);
        self::assertStringNotContainsString('data-autogrow', $perex);

        $notes = self::textarea($html, 'data-field="notes"');
        self::assertStringContainsString('data-autogrow', $notes);
        self::assertStringContainsString('rows="3"', $notes);

        self::assertStringContainsString('data-autogrow', self::textarea($html, 'data-field="odd"'), 'invalid rows ⇒ autogrow');

        // Block fields use the same partial
        self::assertStringContainsString('rows="2"', self::textarea($html, 'data-field="text"'));
        self::assertStringContainsString('data-autogrow', self::textarea($html, 'data-field="note"'));

        // Text blocks grow; the fallback script is loaded
        self::assertStringContainsString("minHeight: '160px'", $html);
        self::assertStringNotContainsString("height: '280px'", $html);
        self::assertStringContainsString("height: 'auto'", (string) file_get_contents(dirname(__DIR__, 2) . '/admin/assets/markdown-field.js'), 'shared editor');
        self::assertStringContainsString('/assets/autogrow.js?v=', $html);
    }

    public function testCollectionFieldsAndBodyGrowUnlessRowsIsSet(): void
    {
        $html = $this->html('/admin/collections/products/chair/edit', function (TestSite $site) {
            $site->write('site/content/collections/products/_collection.yaml', <<<YAML
                label: Products
                fields:
                  teaser: { type: textarea, label: Teaser, rows: 5 }
                  story:  { type: textarea, label: Story }
                YAML);
        });

        $teaser = self::textarea($html, 'id="f-teaser"');
        self::assertStringContainsString('rows="5"', $teaser);
        self::assertStringNotContainsString('data-autogrow', $teaser);
        self::assertStringContainsString('data-autogrow', self::textarea($html, 'id="f-story"'));
        self::assertStringContainsString('data-autogrow', self::textarea($html, 'id="f-body"'));
        self::assertStringContainsString('/assets/autogrow.js?v=', $html);
    }

    public function testFallbackScriptIsServed(): void
    {
        $res = $this->get($this->boot([]), '/admin/assets/autogrow.js');
        self::assertSame(200, $res->getStatusCode());
        self::assertStringContainsString("field-sizing", (string) $res->getBody());
    }
}
