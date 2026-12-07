<?php

declare(strict_types=1);

namespace Station0\Tests\Admin;

use PHPUnit\Framework\TestCase;
use Station0\Service\TemplateBlocks;
use Station0\Tests\Plugin\BootsApp;
use Station0\Tests\Plugin\Fixtures\SettingsPlugin;
use Station0\Tests\Plugin\TestSite;

/**
 * Admin redesign leftovers: page files list, block icons in block headers,
 * `width:` on list sub-fields / plugin settings / task params, collection
 * `tabs:` + `section: meta`.
 */
final class EditorExtrasAppTest extends TestCase
{
    use BootsApp;

    private function html(string $path, array $plugins = [], ?\Closure $prepare = null): string
    {
        $res = $this->get($this->boot($plugins, prepare: $prepare), $path);
        self::assertSame(200, $res->getStatusCode(), $path);
        return (string) $res->getBody();
    }

    private static function part(string $html, string $open, string $close): string
    {
        $start = strpos($html, $open);
        self::assertNotFalse($start, "found $open");
        $end = strpos($html, $close, $start);
        self::assertNotFalse($end, "found $close after $open");
        return substr($html, $start, $end - $start);
    }

    public function testPageFilesListInTheMetaColumn(): void
    {
        $html = $this->html('/admin/pages/about/edit', prepare: function (TestSite $site) {
            $site->write('site/content/pages/about/team.jpg', 'not really a jpeg');
            $site->write('site/content/pages/about/brochure.pdf', '%PDF-1.4');
            $site->write('site/content/pages/about/page.en.txt', "Title: About\n");
            $site->write('site/content/pages/about/.DS_Store', 'x');
            $site->write('site/content/pages/about/notes.exe', 'x');
            @mkdir($site->dir . '/site/content/pages/about/child', 0775, true);
        });

        $aside = self::part($html, '<aside class="edit-aside"', '</aside>');
        $files = self::part($aside, 'id="page-files"', '</fieldset>');
        self::assertStringContainsString('data-name="brochure.pdf"', $files);
        self::assertStringContainsString('data-name="team.jpg"', $files);
        self::assertLessThan(strpos($files, 'team.jpg'), strpos($files, 'brochure.pdf'), 'sorted by name');
        self::assertStringContainsString('href="/media/about/brochure.pdf"', $files);
        self::assertStringContainsString('<span class="page-file-ext">PDF</span>', $files);
        foreach (['page.txt', 'page.en.txt', '.DS_Store', 'notes.exe', 'child'] as $hidden) {
            self::assertStringNotContainsString('data-name="' . $hidden . '"', $files);
        }
        self::assertStringContainsString('<template id="page-file-row-tpl">', $html);

        self::assertStringNotContainsString('id="page-files"', $this->html('/admin/pages/new'), 'a new page has no folder yet');
    }

    public function testBlockHeadersShowTheTypeIcon(): void
    {
        $html = $this->html('/admin/pages/about/edit', prepare: function (TestSite $site) {
            $site->write('site/templates/blocks/quote/schema.yaml', "label: Quote\nicon: \"❝\"\nfields:\n  text: { type: textarea, label: Text }\n");
            $site->write('site/templates/blocks/quote/template.twig', '{{ block.text }}');
            $site->write('site/content/pages/about/page.txt', "Title: About\nStatus: published\n---\n- type: quote\n  text: Hi\n");
        });
        self::assertMatchesRegularExpression('#<span class="block-label"><span class="block-label-icon" aria-hidden="true"><span class="block-type-icon-text">❝</span></span>Quote</span>#u', $html);
    }

    public function testListSubFieldWidths(): void
    {
        $html = $this->html('/admin/pages/about/edit', prepare: function (TestSite $site) {
            $site->write('site/templates/page.blocks.yaml', <<<YAML
                fields:
                  specs:
                    type: list
                    label: Specs
                    item:
                      label: { type: text, label: Label, width: 1/3 }
                      value: { type: text, label: Value }
                YAML);
            $site->write('site/content/pages/about/page.txt', "Title: About\nStatus: published\nSpecs:\n  - label: Wood\n    value: Oak\n---\n");
        });
        self::assertMatchesRegularExpression('#<div class="field w-1-3"\s*>\s*<label>Label</label>#', $html);
        self::assertMatchesRegularExpression('#<div class="field"\s*>\s*<label>Value</label>#', $html);
        self::assertStringContainsString('function widthClass(sf)', $html, 'new rows get the same classes');
    }

    public function testPluginSettingsAndTaskParamsUseTheGrid(): void
    {
        $settings = $this->html('/admin/tuned/settings', [SettingsPlugin::class => []]);
        self::assertStringContainsString('<div class="form-grid">', $settings);
        self::assertMatchesRegularExpression('#<div class="fcell w-1-2">\s*(\{.*\}\s*)?<div class="field">\s*<label for="setting-limit">#', $settings);

        $task = $this->html('/admin/tasks/demo', prepare: function (TestSite $site) {
            $site->write('site/tasks/demo.php', <<<'PHP'
                <?php return [
                    'label'  => 'Demo',
                    'params' => [
                        'from' => ['type' => 'text', 'label' => 'From', 'width' => '1/2'],
                        'to'   => ['type' => 'text', 'label' => 'To', 'width' => '1/2'],
                    ],
                    'run' => fn () => 0,
                ];
                PHP);
        });
        self::assertMatchesRegularExpression('#<div class="fcell w-1-2">\s*<div class="field">\s*<label for="task-from">#', $task);
        self::assertStringContainsString('<a href="/admin/tasks">', self::part($task, '<nav class="breadcrumb"', '</nav>'));
    }

    public function testCollectionTabsAndMetaSection(): void
    {
        $html = $this->html('/admin/collections/products/chair/edit', prepare: function (TestSite $site) {
            $site->write('site/content/collections/products/_collection.yaml', <<<YAML
                label: Products
                tabs:
                  main: { label: Main, body: true }
                  specs: { label: Specs, fields: [weight] }
                fields:
                  sku: { type: text, label: SKU }
                  weight: { type: number, label: Weight }
                  price: { type: number, label: Price, section: meta }
                YAML);
        });

        self::assertMatchesRegularExpression('#id="tab-main" data-tab="main"[^>]*\s+aria-selected="true">Main</button>#', $html);
        $main = self::part($html, 'id="tabpanel-main"', '</section>');
        self::assertStringContainsString('id="f-sku"', $main);
        self::assertStringContainsString('id="f-body"', $main, 'the body sits on the tab with body: true');
        $specs = self::part($html, 'id="tabpanel-specs"', '</section>');
        self::assertStringContainsString('id="f-weight"', $specs);
        self::assertStringContainsString(' hidden>', substr($specs, 0, 200));
        $aside = self::part($html, '<aside class="edit-aside"', '</aside>');
        self::assertStringContainsString('id="f-price"', $aside);
        self::assertStringContainsString("const tabs = Array.from(document.querySelectorAll('.edit-tab'));", $html);

        // Without `tabs:` no tab bar
        $plain = $this->html('/admin/collections/products/chair/edit');
        self::assertStringNotContainsString('class="edit-tabs"', $plain);
        self::assertStringContainsString('id="f-body"', $plain);
    }

    public function testArrangeWithoutSeoTabTreatsSeoAsAnOrdinaryTab(): void
    {
        $fields = [['name' => 'a'], ['name' => 'b', 'tab' => 'seo']];
        $page = TemplateBlocks::arrange(['seo' => ['label' => 'S']], $fields, true);
        self::assertSame(['b'], $page['seo']);

        $item = TemplateBlocks::arrange(['main' => ['body' => true], 'seo' => ['label' => 'S']], $fields, true, false);
        self::assertSame([], $item['seo']);
        self::assertSame(['main', 'seo'], array_column($item['tabs'], 'id'));
        self::assertSame(['b'], $item['tabs'][1]['fields']);
        self::assertTrue($item['tabs'][0]['blocks']);
    }
}
