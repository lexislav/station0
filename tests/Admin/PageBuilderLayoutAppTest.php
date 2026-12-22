<?php

declare(strict_types=1);

namespace Station0\Tests\Admin;

use PHPUnit\Framework\TestCase;
use Station0\Tests\Plugin\BootsApp;
use Station0\Tests\Plugin\TestSite;

/**
 * The Content tab of the page form: "Page details" (template fields) vs
 * "Content blocks" (the builder), the empty builder, and the drag handles
 * of blocks and list rows (pages/edit.twig, _block_item.twig, _fields.twig).
 */
final class PageBuilderLayoutAppTest extends TestCase
{
    use BootsApp;

    private function html(string $path, ?\Closure $prepare = null): string
    {
        $res = $this->get($this->boot([], prepare: $prepare), $path);
        self::assertSame(200, $res->getStatusCode());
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

    private const MANIFEST = <<<YAML
        fields:
          subtitle: { type: text, label: Subtitle }
          features:
            type: list
            label: Features
            item:
              title: { type: text, label: Title }
        YAML;

    private static function withFields(string $manifest = self::MANIFEST, ?string $page = null): \Closure
    {
        return function (TestSite $site) use ($manifest, $page) {
            $site->write('site/templates/page.blocks.yaml', $manifest);
            if ($page !== null) {
                $site->write('site/content/pages/about/page.txt', $page);
            }
        };
    }

    public function testFieldsAndBuilderAreLabelledSections(): void
    {
        $html = $this->html('/admin/pages/about/edit', self::withFields());
        $tab  = self::part($html, 'id="tabpanel-content"', '</section>');

        $details = self::part($tab, '<fieldset class="page-fields template-fields"', '</fieldset>');
        self::assertStringContainsString('<legend>Page details</legend>', $details);
        self::assertStringContainsString('Fixed fields of the “<span class="page-fields-template">page</span>” template.', $details);

        $builder = self::part($tab, '<div class="page-builder" id="page-builder" role="group" aria-labelledby="page-builder-title">', '<div id="block-list">');
        self::assertMatchesRegularExpression('#<h2 class="builder-title" id="page-builder-title">Content blocks <span class="builder-count">1</span></h2>#', $builder);
        self::assertStringContainsString('Sections of the page, in the order shown.', $builder);
        self::assertStringContainsString('class="btn btn-sm block-add-toggle builder-add-top" aria-expanded="false" aria-controls="block-add-menu"', $builder, 'an add button in the builder header');

        self::assertLessThan(strpos($tab, 'id="page-builder"'), strpos($tab, '<legend>Page details</legend>'), 'details first, then blocks');
        self::assertStringContainsString('class="block-add-toggle builder-add-end"', $tab, 'and one at the end of the list');
    }

    public function testBuilderOnlyTemplateHasNoDetailsHeading(): void
    {
        $html = $this->html('/admin/pages/about/edit');

        self::assertStringNotContainsString('<legend>Page details</legend>', self::part($html, 'id="tabpanel-content"', '</section>'));
        self::assertStringContainsString('id="page-builder-title">Content blocks', $html);
    }

    public function testFieldsOnlyTemplateStaysPlain(): void
    {
        $html = $this->html('/admin/pages/about/edit', self::withFields(self::MANIFEST . "\nblocks: false\n"));
        $tab  = self::part($html, 'id="tabpanel-content"', '</section>');

        self::assertStringContainsString('<fieldset class="page-fields template-fields is-plain"', $tab);
        self::assertStringNotContainsString('<legend>Page details</legend>', $tab);
        self::assertStringNotContainsString('page-builder', $tab);
        self::assertStringNotContainsString('class="block-handle"', $html);
    }

    public function testEmptyBuilderShowsEmptyState(): void
    {
        $html = $this->html('/admin/pages/about/edit', self::withFields(page: "Title: About\nStatus: published\n---\n"));

        self::assertStringContainsString('<div class="page-builder is-empty" id="page-builder"', $html);
        self::assertStringContainsString('<span class="builder-count"></span>', $html);
        self::assertStringContainsString('<p class="block-empty">No blocks yet. Add the first one.</p>', $html);
    }

    public function testBlocksAndListRowsHaveDragHandles(): void
    {
        $page = "Title: About\nStatus: published\nFeatures:\n  - title: One\n  - title: Two\n---\n- type: text\n  body: First\n- type: text\n  body: Second\n";
        $html = $this->html('/admin/pages/about/edit', self::withFields(page: $page));

        $list = self::part($html, 'id="block-list"', 'class="block-add"');
        self::assertSame(2, substr_count($list, '<button type="button" class="block-handle" title="Drag to reorder, or use the arrow keys" aria-label="Drag to reorder, or use the arrow keys: text">'));
        self::assertStringContainsString('class="block-btn block-up"     title="Move up" aria-label="Move up"', $list, 'the ↑ ↓ buttons stay');
        self::assertStringContainsString('id="block-live" aria-live="polite"', $html, 'moves are announced');

        $features = self::part($html, 'data-field="features"', 'list-item-add');
        self::assertSame(2, substr_count($features, '<button type="button" class="list-item-handle"'), 'one handle per list row');

        self::assertMatchesRegularExpression('#<script src="/admin/assets/vendor/sortable\.min\.js\?v=[0-9a-f]{10}"></script>#', $html, 'same vendored SortableJS as the tree');
        self::assertStringContainsString("handle: '.block-handle'", $html);
        self::assertStringContainsString("handle: '.list-item-handle'", $html);
    }

    public function testTextBlocksCanInsertABlockAtTheCursor(): void
    {
        $page = "Title: About\nStatus: published\n---\n- type: text\n  body: First\n";
        $html = $this->html('/admin/pages/about/edit', self::withFields(page: $page));

        self::assertMatchesRegularExpression('#<script src="/admin/assets/block-split\.js\?v=[0-9a-f]{10}"></script>#', $html);
        $menu = self::part($html, 'id="block-add-menu"', '</div>');
        self::assertStringContainsString('<p class="block-add-menu-hint">Insert at the dashed line:</p>', $menu, 'the shared menu explains the split');
        self::assertStringContainsString('"insertBlock":"Insert block"', $html);
        self::assertStringContainsString("insert: insertOpts && actions ?", $html, 'text blocks get the button');
        self::assertStringContainsString("document.getElementById('block-tpl-text')", $html, 'only with a text block type to split into');
    }

    public function testCzechLabels(): void
    {
        $html = $this->html('/admin/pages/about/edit', function (TestSite $site) {
            $site->configure(['admin_locale' => 'cs']);
            (self::withFields())($site);
        });

        self::assertStringContainsString('<legend>Údaje stránky</legend>', $html);
        self::assertStringContainsString('Pevná pole šablony „<span class="page-fields-template">page</span>“.', $html);
        self::assertStringContainsString('id="page-builder-title">Obsahové bloky', $html);
        self::assertStringContainsString('aria-label="Přetažením změníte pořadí, nebo použijte šipky: text"', $html);
    }

    /** A stored empty caption stays empty; only an upload suggests one from the file name. */
    public function testStoredEmptyCaptionsAreNotFilledIn(): void
    {
        $html = $this->html('/admin/pages/about/edit');

        self::assertSame(3, substr_count($html, 'filenameToCaption('), 'the function and the two upload handlers');
        self::assertSame(2, substr_count($html, 'captionInput.value = filenameToCaption(result.filename);'));
    }
}
