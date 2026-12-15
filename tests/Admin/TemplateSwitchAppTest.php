<?php

declare(strict_types=1);

namespace Station0\Tests\Admin;

use PHPUnit\Framework\TestCase;
use Slim\App;
use Station0\Tests\Plugin\BootsApp;
use Station0\Tests\Plugin\TestSite;

/**
 * Switching the template in the page form (`retemplate`): the form comes
 * back with the new template's fields and the editor's input, nothing is
 * saved, required fields don't block it.
 */
final class TemplateSwitchAppTest extends TestCase
{
    use BootsApp;

    private function app(): App
    {
        return $this->boot([], prepare: function (TestSite $site) {
            $site->write('site/templates/product.twig', '<h1>{{ page.title }}</h1>{{ content|raw }}');
            $site->write('site/templates/product.markdown.twig', '# {{ page.title }}');
            $site->write('site/templates/product.blocks.yaml', <<<'YAML'
                fields:
                  price: { type: number, label: Price, required: true }
                allowedBlocks: [text, quote]
                defaultBlocks: [quote]
                YAML);
            $site->write('site/templates/blocks/quote/schema.yaml', <<<'YAML'
                label: Quote
                fields:
                  text: { type: textarea, label: Quote, default: Seeded quote }
                YAML);
            $site->write('site/templates/blocks/quote/template.twig', '<q>{{ block.text }}</q>');
        });
    }

    private function file(string $path): string
    {
        return $this->site->dir . '/site/content/pages/' . $path;
    }

    public function testEditFormHasTheSwitchDialog(): void
    {
        $html = (string) $this->get($this->app(), '/admin/pages/about/edit')->getBody();

        self::assertStringContainsString('id="template-switch-dialog"', $html);
        self::assertStringContainsString('<option value="product"', $html);
        // `<template>.markdown.twig` (SEO plugin) is not a page template.
        self::assertStringNotContainsString('product.markdown', $html);
        self::assertStringNotContainsString('id="template-switched"', $html);
    }

    public function testSwitchRendersTheNewTemplatesFieldsWithoutSaving(): void
    {
        $app    = $this->app();
        $before = file_get_contents($this->file('about/page.txt'));

        $res = $this->post($app, '/admin/pages/about/update', [
            'title' => 'About us (unsaved)', 'slug' => 'about', 'template' => 'product',
            'visibility_status' => 'published', 'fields' => '{}',
            'body' => "- type: text\n  body: Typed text\n", 'retemplate' => '1',
            'base_version' => 'abcdef0123456789',
        ], '/admin/pages/about/edit');

        // Required `price` is empty and the page is published: no 422.
        self::assertSame(200, $res->getStatusCode());
        $html = (string) $res->getBody();
        self::assertStringContainsString('id="template-switched"', $html);
        self::assertStringContainsString('data-field="price"', $html);
        self::assertMatchesRegularExpression('/<option value="product"\s+selected/', $html);
        self::assertStringContainsString('value="About us (unsaved)"', $html);
        self::assertStringContainsString('Typed text', $html);
        self::assertStringContainsString('data-type="quote"', $html, 'palette of the new template');
        self::assertStringContainsString('name="base_version" value="abcdef0123456789"', $html);
        // Save starts enabled: the switch is not stored yet.
        self::assertDoesNotMatchRegularExpression('/id="save-btn"[^>]*disabled/', $html);

        self::assertSame($before, file_get_contents($this->file('about/page.txt')));
        self::assertFileDoesNotExist($this->file('about/product.txt'));
    }

    public function testNewPageSwitchReseedsAnUntouchedBuilder(): void
    {
        $res = $this->post($this->app(), '/admin/pages/create', [
            'title' => '', 'slug' => '', 'parent' => '/blog', 'template' => 'product',
            'fields' => '{}', 'body' => "- type: text\n  body: ''\n",
            'retemplate' => '1', 'reseed' => '1',
        ], '/admin/pages/new');

        self::assertSame(200, $res->getStatusCode());
        $html = (string) $res->getBody();
        self::assertStringContainsString('id="template-switched"', $html);
        self::assertStringContainsString('data-field="price"', $html);
        self::assertStringContainsString('data-type="quote" data-block-id="0"', $html);
        self::assertStringContainsString('Seeded quote', $html);
        self::assertMatchesRegularExpression('/<option value="\/blog"\s+selected/', $html);
        self::assertSame(['page.txt', 'post'], array_values(array_diff(scandir($this->file('blog')), ['.', '..'])));
    }

    public function testNewPageSwitchKeepsEditedBlocks(): void
    {
        $res = $this->post($this->app(), '/admin/pages/create', [
            'title' => 'Draft', 'slug' => '', 'parent' => '/', 'template' => 'product',
            'fields' => '{}', 'body' => "- type: text\n  body: My own text\n", 'retemplate' => '1',
        ], '/admin/pages/new');

        self::assertSame(200, $res->getStatusCode());
        $html = (string) $res->getBody();
        self::assertStringContainsString('My own text', $html);
        self::assertStringContainsString('data-type="text" data-block-id="0"', $html);
        self::assertStringNotContainsString('data-type="quote" data-block-id="0"', $html);
        self::assertDirectoryDoesNotExist($this->file('draft'));
    }
}
