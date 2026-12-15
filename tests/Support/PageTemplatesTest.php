<?php

declare(strict_types=1);

namespace Station0\Tests\Support;

use PHPUnit\Framework\TestCase;
use Station0\Support\PageTemplates;

final class PageTemplatesTest extends TestCase
{
    public function testListsPlainNamesOnly(): void
    {
        $dir = sys_get_temp_dir() . '/s0-tpl-' . bin2hex(random_bytes(4));
        mkdir($dir . '/blocks', 0775, true);
        foreach (['page', 'product', 'blog-categories', 'my_page', 'layout', 'product.markdown', 'topic.markdown'] as $name) {
            touch($dir . '/' . $name . '.twig');
        }
        touch($dir . '/product.blocks.yaml');

        try {
            self::assertSame(['blog-categories', 'my_page', 'page', 'product'], PageTemplates::in($dir));
        } finally {
            array_map('unlink', glob($dir . '/*.*') ?: []);
            rmdir($dir . '/blocks');
            rmdir($dir);
        }
    }

    public function testName(): void
    {
        self::assertTrue(PageTemplates::isName('article'));
        self::assertFalse(PageTemplates::isName('layout'));
        self::assertFalse(PageTemplates::isName('product.markdown'));
        self::assertFalse(PageTemplates::isName('../page'));
        self::assertFalse(PageTemplates::isName(''));
        self::assertSame([], PageTemplates::in(''));
    }
}
