<?php

declare(strict_types=1);

namespace Station0\Tests\Multilingual;

use PHPUnit\Framework\TestCase;
use Station0\Tests\Plugin\TestSite;

/** `console collections:retitle` recomputes every translation's title. */
final class CollectionRetitleConsoleTest extends TestCase
{
    private TestSite $site;

    protected function setUp(): void
    {
        $this->site = new TestSite();
        $this->site->configure(['languages' => ['cs' => [], 'en' => []]]);
        $this->site->write('site/content/collections/people/_collection.yaml', "title: \"{role} {name}\"\nfields:\n  role: { type: text }\n  name: { type: text, translate: false }\n");
        $this->site->write('site/content/collections/people/eva/item.txt', "Title: eva\nStatus: published\nRole: Ředitelka\nName: Eva\n---\n");
        $this->site->write('site/content/collections/people/eva/item.en.txt', "Title: eva\nRole: Director\n---\n");
        $this->site->write('site/content/collections/people/jan/item.txt', "Title: jan\nStatus: published\nRole: Kuchař\nName: Jan\n---\n");
    }

    protected function tearDown(): void
    {
        $this->site->remove();
    }

    public function testRetitleEveryLanguage(): void
    {
        $root = dirname(__DIR__, 2);
        exec('cd ' . escapeshellarg($root) . ' && SITE_PATH=' . escapeshellarg($this->site->dir . '/site') . ' '
            . escapeshellarg(PHP_BINARY) . ' bin/console collections:retitle 2>&1', $out, $code);
        self::assertSame(0, $code, implode("\n", $out));
        $dir = $this->site->dir . '/site/content/collections/people';
        self::assertStringContainsString('Title: Ředitelka Eva', (string) file_get_contents($dir . '/eva/item.txt'));
        self::assertStringContainsString('Title: Director Eva', (string) file_get_contents($dir . '/eva/item.en.txt'));
        self::assertStringNotContainsString('Name:', (string) file_get_contents($dir . '/eva/item.en.txt'));
        self::assertStringContainsString('Title: Kuchař Jan', (string) file_get_contents($dir . '/jan/item.txt'));
        self::assertFileDoesNotExist($dir . '/jan/item.en.txt', 'untranslated items get no translation');
        self::assertStringContainsString('people/eva [en]: "eva" → "Director Eva"', implode("\n", $out));
    }
}
