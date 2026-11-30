<?php

declare(strict_types=1);

namespace Station0\Tests\Multilingual;

use Delight\Auth\Role;
use PHPUnit\Framework\TestCase;
use Slim\App;
use Station0\Tests\Plugin\BootsApp;
use Station0\Tests\Plugin\TestSite;

/** Multilingual collections in the full app: Twig helpers, render cache, media guard, admin. */
final class MultilingualCollectionsAppTest extends TestCase
{
    use BootsApp;

    private const TEMPLATE = '<h1>{{ page.title }}</h1>'
        . '|list:{% for i in collection("products") %}[{{ i.title }}/{{ i.extra.price }}]{% endfor %}'
        . '|one:{{ collection_item("products", "stool").title ?? "none" }}/{{ collection_item("products/chair").title ?? "none" }}'
        . '|render:{% for i in collection("products") %}{{ render_collection_item(i) }}{% endfor %}';

    private function app(?int $role = null, array $config = [], ?\Closure $prepare = null): App
    {
        return $this->boot([], $role, self::TEMPLATE, function (TestSite $site) use ($config, $prepare): void {
            $site->configure($config + ['languages' => ['cs' => ['label' => 'Čeština'], 'en' => ['label' => 'English']]]);
            $site->write('site/content/pages/about/page.en.txt', "Title: About us\n---\n");
            $site->write('site/content/collections/products/_collection.yaml', <<<YAML
                label: Products
                fields:
                  price: { type: number, label: Price, translate: false }
                  subtitle: { type: text, label: Subtitle }
                YAML);
            $site->write('site/content/collections/products/chair/item.txt', "Title: Židle\nStatus: published\nPrice: 100\nSort: 1\n---\nSedátko\n");
            $site->write('site/content/collections/products/chair/item.en.txt', "Title: Chair\nPrice: 999\n---\nA seat\n");
            $site->write('site/content/collections/products/stool/item.txt', "Title: Stolička\nStatus: published\nPrice: 50\nSort: 2\n---\nMalá\n");
            $prepare?->__invoke($site);
        });
    }

    public function testDefaultLanguage(): void
    {
        $html = (string) $this->get($this->app(), '/about')->getBody();
        self::assertStringContainsString('|list:[Židle/100][Stolička/50]', $html);
        self::assertStringContainsString('|one:Stolička/Židle', $html);
        self::assertStringContainsString("<p>Sedátko</p>\n<p>Malá</p>", $html);
    }

    public function testPrefixedLanguageReadsTranslationsAndHidesUntranslated(): void
    {
        $html = (string) $this->get($this->app(), '/en/about')->getBody();
        self::assertStringContainsString('|list:[Chair/100]', $html, 'price is shared; stool is not translated');
        self::assertStringContainsString('|one:none/Chair', $html);
        self::assertStringContainsString('|render:<p>A seat</p>', $html);
        self::assertStringNotContainsString('Sedátko', $html);
    }

    public function testContentFallbackMode(): void
    {
        $html = (string) $this->get($this->app(null, ['languageFallback' => 'content']), '/en/about')->getBody();
        self::assertStringContainsString('|list:[Chair/100][Stolička/50]', $html);
        self::assertStringContainsString("<p>A seat</p>\n<p>Malá</p>", $html);
    }

    public function testRenderCacheIsPerLanguageAndSeesTranslationEdits(): void
    {
        $this->get($this->app(), '/en/about');
        self::assertStringContainsString('<p>Sedátko</p>', (string) $this->get($this->reboot(null), '/about')->getBody());

        $file = $this->site->dir . '/site/content/collections/products/chair/item.en.txt';
        file_put_contents($file, "Title: Chair\n---\nChanged\n");
        touch($file, time() + 5);
        self::assertStringContainsString('|render:<p>Changed</p>', (string) $this->get($this->reboot(null), '/en/about')->getBody());
    }

    public function testTranslationSourceIsNotServedAsMedia(): void
    {
        $app = $this->app();
        self::assertSame(404, $this->get($app, '/media/_collections/products/chair/item.en.txt')->getStatusCode());
        self::assertSame(404, $this->get($this->reboot(null), '/media/_collections/products/chair/ITEM.TXT')->getStatusCode());
    }

    public function testAdminEditsTranslation(): void
    {
        $app  = $this->app(Role::ADMIN);
        $html = (string) $this->get($app, '/admin/collections/products/stool/edit?lang=en')->getBody();
        self::assertStringContainsString('class="lang-tabs"', $html);
        self::assertStringContainsString('lang-untranslated', $html);
        self::assertStringContainsString('/admin/collections/products/stool/update?lang=en', $html);
        self::assertStringNotContainsString('name="slug"', $html, 'slug and sort: default language only');
        self::assertStringNotContainsString('name="sort"', $html);
        self::assertStringContainsString('<input type="hidden" name="price" value="50" data-shared>', $html);
        self::assertStringContainsString('name="subtitle"', $html);

        $res = $this->post($app, '/admin/collections/products/stool/update?lang=en', [
            'title' => 'Stool', 'body' => 'Small', 'price' => '1', 'subtitle' => 'Tiny', 'visibility_status' => 'published',
        ], '/admin/collections/products/stool/edit?lang=en');
        self::assertSame(302, $res->getStatusCode());
        self::assertSame('/admin/collections/products/stool/edit?lang=en', $res->getHeaderLine('Location'));
        $dir = $this->site->dir . '/site/content/collections/products/stool';
        $en  = (string) file_get_contents($dir . '/item.en.txt');
        self::assertStringContainsString('Title: Stool', $en);
        self::assertStringContainsString('Subtitle: Tiny', $en);
        self::assertStringNotContainsString('Price', $en, 'shared field never posted into the translation');
        self::assertStringContainsString('Price: 50', (string) file_get_contents($dir . '/item.txt'));
        self::assertStringContainsString('Title: Stolička', (string) file_get_contents($dir . '/item.txt'));

        self::assertStringContainsString('|list:[Chair/100][Stool/50]', (string) $this->get($this->reboot(null), '/en/about')->getBody());

        // The item list shows the translation status.
        $list = (string) $this->get($this->reboot(Role::ADMIN), '/admin/collections/products')->getBody();
        self::assertMatchesRegularExpression('#class="badge-lang" data-lang="en" href="/admin/collections/products/stool/edit\?lang=en"#', $list);
        self::assertStringContainsString('Stolička', $list, 'list in the default language');

        // Delete just the translation.
        $app = $this->reboot(Role::ADMIN);
        $res = $this->post($app, '/admin/collections/products/stool/delete?lang=en', [], '/admin/collections/products/stool/edit?lang=en');
        self::assertSame(302, $res->getStatusCode());
        self::assertSame('/admin/collections/products/stool/edit', $res->getHeaderLine('Location'));
        self::assertFileDoesNotExist($dir . '/item.en.txt');
        self::assertFileExists($dir . '/item.txt');
    }

    public function testDefaultLanguageEditFormIsUnchangedButTabbed(): void
    {
        $app  = $this->app(Role::ADMIN);
        $html = (string) $this->get($app, '/admin/collections/products/chair/edit')->getBody();
        self::assertStringContainsString('class="lang-tabs"', $html);
        self::assertStringContainsString('name="slug"', $html);
        self::assertStringContainsString('/admin/collections/products/chair/update"', $html);

        $res = $this->post($app, '/admin/collections/products/chair/update', [
            'title' => 'Křeslo', 'slug' => 'chair', 'price' => '120', 'subtitle' => '', 'visibility_status' => 'published',
        ], '/admin/collections/products/chair/edit');
        self::assertSame(302, $res->getStatusCode());
        $dir = $this->site->dir . '/site/content/collections/products/chair';
        self::assertStringContainsString('Title: Křeslo', (string) file_get_contents($dir . '/item.txt'));
        self::assertStringContainsString('Price: 120', (string) file_get_contents($dir . '/item.txt'));
        self::assertSame("Title: Chair\nPrice: 999\n---\nA seat\n", file_get_contents($dir . '/item.en.txt'), 'translation untouched');
        self::assertStringContainsString('|list:[Chair/120]', (string) $this->get($this->reboot(null), '/en/about')->getBody());
    }

    public function testNotMultilingualSiteIgnoresTranslationFiles(): void
    {
        $app = $this->boot([], null, self::TEMPLATE, function (TestSite $site): void {
            $site->write('site/content/collections/products/chair/item.en.txt', "Title: Chair EN\n---\n");
        });
        $html = (string) $this->get($app, '/about')->getBody();
        self::assertStringContainsString('|list:[Chair/]', $html);
        self::assertStringNotContainsString('Chair EN', $html);
    }
}
