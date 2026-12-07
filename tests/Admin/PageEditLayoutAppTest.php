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
        self::assertStringContainsString('id="delete-page-form" hidden' . "\n" . '      action="/admin/pages/about/delete"', $html, 'delete form sits outside the edit form');
    }

    public function testRootPageAndNewPageOfferNoDelete(): void
    {
        self::assertStringNotContainsString('delete-page-form', $this->html('/admin/pages/~/edit'));

        $new = $this->html('/admin/pages/new');
        self::assertStringNotContainsString('delete-page-form', $new);
        self::assertStringContainsString('<span aria-current="page">New page</span>', $new);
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
}
