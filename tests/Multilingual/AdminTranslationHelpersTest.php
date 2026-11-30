<?php

declare(strict_types=1);

namespace Station0\Tests\Multilingual;

use Delight\Auth\Role;
use PHPUnit\Framework\TestCase;
use Slim\App;
use Station0\Tests\Plugin\BootsApp;
use Station0\Tests\Plugin\TestSite;

/** Admin helpers for translators: tree filter, "start from the default text". */
final class AdminTranslationHelpersTest extends TestCase
{
    use BootsApp;

    private function app(): App
    {
        return $this->boot([], Role::ADMIN, null, function (TestSite $site): void {
            $site->configure(['languages' => ['cs' => [], 'en' => ['label' => 'English']]]);
            $site->write('site/content/pages/about/page.txt', "Title: O nás\nStatus: published\n---\nČeský text\n");
            $site->write('site/content/pages/about/page.en.txt', "Title: About\n---\nOld English\n");
            $site->write('site/content/collections/products/chair/item.en.txt', "Title: Chair EN\n---\nOld\n");
            $site->write('site/content/collections/products/chair/item.txt', "Title: Židle\nStatus: published\n---\nSedátko\n");
        });
    }

    public function testTreeHasAnUntranslatedFilter(): void
    {
        $html = (string) $this->get($this->app(), '/admin/pages')->getBody();
        self::assertStringContainsString('<select id="lang-filter"', $html);
        self::assertStringContainsString('<option value="en">Not translated: English</option>', $html);
        self::assertMatchesRegularExpression('#class="badge-lang missing" data-lang="en" href="/admin/pages/quiet/edit\?lang=en"#', $html);
        self::assertMatchesRegularExpression('#class="badge-lang" data-lang="en" href="/admin/pages/about/edit\?lang=en"#', $html);
    }

    public function testPageTranslationStartsFromDefaultTextWithoutSaving(): void
    {
        $app  = $this->app();
        $html = (string) $this->get($app, '/admin/pages/about/edit?lang=en')->getBody();
        self::assertStringContainsString('href="/admin/pages/about/edit?lang=en&amp;from=default"', $html);
        self::assertStringContainsString('value="About"', $html);

        $html = (string) $this->get($this->reboot(), '/admin/pages/about/edit?lang=en&from=default')->getBody();
        self::assertStringContainsString('value="O nás"', $html);
        self::assertStringContainsString('Český text', $html);
        self::assertStringContainsString('Saving replaces this translation', $html);
        self::assertStringContainsString('/admin/pages/about/update?lang=en', $html);
        self::assertStringContainsString('Title: About', (string) file_get_contents($this->site->dir . '/site/content/pages/about/page.en.txt'));
    }

    public function testCollectionTranslationStartsFromDefaultText(): void
    {
        $html = (string) $this->get($this->app(), '/admin/collections/products/chair/edit?lang=en&from=default')->getBody();
        self::assertStringContainsString('value="Židle"', $html);
        self::assertStringContainsString('Sedátko', $html);
        self::assertStringContainsString('Saving replaces this translation', $html);
    }
}
