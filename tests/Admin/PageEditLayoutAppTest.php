<?php

declare(strict_types=1);

namespace Station0\Tests\Admin;

use PHPUnit\Framework\TestCase;
use Station0\Tests\Plugin\BootsApp;
use Station0\Tests\Plugin\TestSite;

/** The page edit form (pages/edit.twig): header, tabs, meta aside, add-block picker. */
final class PageEditLayoutAppTest extends TestCase
{
    use BootsApp;

    private function html(string $path, array $plugins = [], ?\Closure $prepare = null): string
    {
        $res = $this->get($this->boot($plugins, prepare: $prepare), $path);
        self::assertSame(200, $res->getStatusCode());
        return (string) $res->getBody();
    }

    /** The markup between an element's opening tag (matched by $open) and $close. */
    private static function part(string $html, string $open, string $close): string
    {
        $start = strpos($html, $open);
        self::assertNotFalse($start, "found $open");
        $end = strpos($html, $close, $start);
        self::assertNotFalse($end, "found $close after $open");
        return substr($html, $start, $end - $start);
    }

    public function testEditFormHasHeaderTabsAndMetaAside(): void
    {
        $html = $this->html('/admin/pages/about/edit');

        $head = self::part($html, '<header class="edit-head">', '</header>');
        self::assertStringContainsString('id="save-btn"', $head, 'save sits in the sticky header');
        self::assertStringContainsString('href="/about" target="_blank"', $head, 'preview opens the public page');
        self::assertStringNotContainsString('class="toolbar sticky"', $html, 'no bottom toolbar any more');

        self::assertStringContainsString('<input type="text" name="title" id="page-title" value="About"', $html);
        self::assertStringContainsString('data-tab="content"', $html);
        self::assertStringContainsString('data-tab="seo"', $html);

        $seo = self::part($html, 'id="tabpanel-seo"', '</section>');
        self::assertStringContainsString('name="metatitle"', $seo, 'meta title lives on the SEO tab');

        $aside = self::part($html, '<aside class="edit-aside"', '</aside>');
        self::assertStringContainsString('id="visibility"', $aside);
        self::assertStringContainsString('name="slug"', $aside);
        self::assertStringContainsString('name="template"', $aside);
        self::assertStringContainsString('form="delete-page-form"', $aside);
        self::assertStringContainsString('id="delete-page-form" hidden data-unsaved-discard' . "\n" . '      action="/admin/pages/about/delete"', $html, 'delete form sits outside the edit form');
    }

    public function testRootPageAndNewPageOfferNoDelete(): void
    {
        self::assertStringNotContainsString('delete-page-form', $this->html('/admin/pages/~/edit'));

        $new = $this->html('/admin/pages/new');
        self::assertStringNotContainsString('delete-page-form', $new);
        self::assertStringContainsString('<span aria-current="page" id="new-heading">New page</span>', $new);
        self::assertStringContainsString('name="parent"', self::part($new, '<aside class="edit-aside"', '</aside>'));
    }

    public function testPluginSectionsAndPanelsSitOnTheSeoTab(): void
    {
        $html = $this->html('/admin/pages/about/edit', ['seo' => [], 'redirects' => []]);

        $seo = self::part($html, 'id="tabpanel-seo"', '</section>');
        self::assertStringContainsString('id="plugin-fields-seo-seo"', $seo);
        self::assertMatchesRegularExpression('#<div class="edit-panels" data-tab-panel="seo" hidden>\s*<section class="content-panels"#', $html);
        self::assertSame(1, substr_count($html, '<section class="content-panels"'), 'panels rendered once');
    }

    public function testAddBlockPickerShowsSchemaIcons(): void
    {
        $html = $this->html('/admin/pages/about/edit', prepare: function (TestSite $site) {
            $site->write('site/templates/blocks/quote/schema.yaml', "label: Quote\nicon: \"❝\"\nfields:\n  text: { type: textarea, label: Text }\n");
            $site->write('site/templates/blocks/quote/template.twig', '<blockquote>{{ block.text }}</blockquote>');
            $site->write('site/templates/blocks/plain/schema.yaml', "label: Plain\nfields:\n  text: { type: text, label: Text }\n");
            $site->write('site/templates/blocks/plain/template.twig', '{{ block.text }}');
        });

        $menu = self::part($html, '<div class="block-add-menu" id="block-add-menu" hidden>', '</div>');
        self::assertMatchesRegularExpression('#data-type="quote">\s*<span class="block-type-icon" aria-hidden="true"><span class="block-type-icon-text">❝</span>#u', $menu);
        self::assertMatchesRegularExpression('#data-type="plain">\s*<span class="block-type-icon" aria-hidden="true"><svg class="icon"#', $menu, 'no icon: a generic one');
        self::assertStringContainsString('aria-controls="block-add-menu"', $html);
    }

    // ── Manifest layout: tabs, section: meta, width, info ────────────────

    private const MANIFEST = <<<YAML
        tabs:
          content: { label: Story, blocks: true }
          specs: { label: Specs, fields: [weight] }
        fields:
          howto: { type: info, label: How to, text: "Prices go **right**." }
          subtitle: { type: text, label: Subtitle, width: 2/3 }
          badge: { type: text, label: Badge, width: 1/3 }
          weight: { type: number, label: Weight, width: 1/2 }
          price: { type: number, label: Price, section: meta }
          odd: { type: text, label: Odd, width: 5/7 }
        YAML;

    private function manifestHtml(): string
    {
        return $this->html('/admin/pages/about/edit', prepare: function (TestSite $site) {
            $site->write('site/templates/page.blocks.yaml', self::MANIFEST);
        });
    }

    public function testManifestTabsHoldTheirFieldsAndTheBuilder(): void
    {
        $html = $this->manifestHtml();

        self::assertMatchesRegularExpression('#id="tab-content" data-tab="content"[^>]*\s+aria-selected="true">Story</button>#', $html);
        self::assertMatchesRegularExpression('#id="tab-specs" data-tab="specs"[^>]*\s+aria-selected="false" tabindex="-1">Specs</button>#', $html);

        $story = self::part($html, 'id="tabpanel-content"', '</section>');
        self::assertStringContainsString('data-field="subtitle"', $story);
        self::assertStringContainsString('id="block-list"', $story, 'the builder sits on the tab with blocks: true');
        self::assertStringNotContainsString('data-field="weight"', $story);

        $specs = self::part($html, 'id="tabpanel-specs"', '</section>');
        self::assertStringContainsString('data-field="weight"', $specs);
        self::assertStringNotContainsString('id="block-list"', $specs);

        $aside = self::part($html, '<aside class="edit-aside"', '</aside>');
        self::assertStringContainsString('id="page-fields-meta"', $aside);
        self::assertStringContainsString('data-field="price"', $aside);
    }

    public function testFieldWidthsAndInfoFields(): void
    {
        $html = $this->manifestHtml();

        self::assertMatchesRegularExpression('#<div class="fcell w-2-3">\s*<div class="field">\s*<label>Subtitle</label>#', $html);
        self::assertMatchesRegularExpression('#<div class="fcell w-1-3">\s*<div class="field">\s*<label>Badge</label>#', $html);
        self::assertMatchesRegularExpression('#<div class="fcell">\s*<div class="field">\s*<label>Odd</label>#', $html, 'an unknown width is full width');
        self::assertMatchesRegularExpression('#<div class="field-info">\s*<strong class="field-info-title">How to</strong>\s*<p>Prices go <strong>right</strong>.</p>#', $html);
        self::assertStringNotContainsString('data-field="howto"', $html, 'an info field has no input');
    }

    public function testCollectionItemFormUsesTheEditorLayout(): void
    {
        $html = $this->html('/admin/collections/products/chair/edit');

        $head = self::part($html, '<header class="edit-head">', '</header>');
        self::assertStringContainsString('<a href="/admin/collections/products">', $head, 'breadcrumb leads to the items');
        self::assertStringContainsString('id="save-btn"', $head);

        $main = self::part($html, '<div class="edit-main">', '<aside class="edit-aside"');
        self::assertStringContainsString('id="f-title"', $main);
        self::assertStringContainsString('id="f-body"', $main);

        $aside = self::part($html, '<aside class="edit-aside"', '</aside>');
        self::assertStringContainsString('id="visibility"', $aside);
        self::assertStringContainsString('id="f-slug"', $aside);
        self::assertStringContainsString('form="delete-item-form"', $aside);
        self::assertStringContainsString('id="delete-item-form" hidden data-unsaved-discard' . "\n" . '      action="/admin/collections/products/chair/delete"', $html, 'delete form sits outside the edit form');

        self::assertStringNotContainsString('delete-item-form', $this->html('/admin/collections/products/new'), 'nothing to delete yet');
    }

    public function testStructureTreeHasColumnHeadings(): void
    {
        $html = $this->html('/admin/pages');
        $head = self::part($html, '<div class="tree-head" aria-hidden="true">', '</div>');
        self::assertStringContainsString('Template', $head);
        self::assertStringContainsString('<svg class="icon"', self::part($html, '<a class="btn primary" href="/admin/pages/new">', '</a>'), 'plus icon on the primary button');
    }

    public function testCollectionFormGridAndInfoFieldNotStored(): void
    {
        $app = $this->boot([], prepare: function (TestSite $site) {
            $site->write('site/content/collections/products/_collection.yaml', <<<YAML
                label: Products
                fields:
                  howto: { type: info, text: "Use *net* prices." }
                  sku: { type: text, label: SKU, width: 1/2 }
                YAML);
        });
        $form = '/admin/collections/products/chair/edit';
        $html = (string) $this->get($app, $form)->getBody();
        self::assertStringContainsString('<div class="block-fields collection-fields">', $html);
        self::assertMatchesRegularExpression('#<div class="fcell w-1-2">\s*<div class="field">\s*<label for="f-sku">SKU</label>#', $html);
        self::assertMatchesRegularExpression('#<div class="field-info">\s*<p>Use <em>net</em> prices.</p>#', $html);

        $res = $this->post($app, '/admin/collections/products/chair/update',
            ['title' => 'Chair', 'slug' => 'chair', 'sku' => 'C-1', 'howto' => 'posted anyway'], $form);
        self::assertSame(302, $res->getStatusCode());
        $stored = (string) file_get_contents($this->site->dir . '/site/content/collections/products/chair/item.txt');
        self::assertStringContainsString('Sku: C-1', $stored);
        self::assertStringNotContainsStringIgnoringCase('howto', $stored);
    }
}
