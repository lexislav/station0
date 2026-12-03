<?php

declare(strict_types=1);

namespace Station0\Tests\Admin;

use PHPUnit\Framework\TestCase;
use Slim\App;
use Station0\Support\ContentVersion;
use Station0\Tests\Plugin\BootsApp;
use Station0\Tests\Plugin\TestSite;

/** Optimistic locking of the page and collection-item edit forms (ContentVersion). */
final class EditConflictAppTest extends TestCase
{
    use BootsApp;

    private function app(?\Closure $prepare = null): App
    {
        return $this->boot([], prepare: $prepare);
    }

    private function file(string $path): string
    {
        return $this->site->dir . '/site/content/' . $path;
    }

    /** The base_version the edit form at $formPage carries. */
    private function baseVersion(App $app, string $formPage): string
    {
        $html = (string) $this->get($app, $formPage)->getBody();
        self::assertSame(1, preg_match('/name="base_version" value="([^"]+)"/', $html, $m), 'the form carries base_version');
        return $m[1];
    }

    /** Someone else edits the file after the form was opened. */
    private function editBehind(string $path, string $search, string $replace): void
    {
        $file = $this->file($path);
        file_put_contents($file, str_replace($search, $replace, (string) file_get_contents($file)));
    }

    // ── Pages ────────────────────────────────────────────────────────────

    public function testMatchingVersionSaves(): void
    {
        $app  = $this->app();
        $base = $this->baseVersion($app, '/admin/pages/about/edit');
        self::assertSame(ContentVersion::of($this->file('pages/about/page.txt')), $base);

        $res = $this->post($app, '/admin/pages/about/update',
            ['title' => 'About us', 'slug' => 'about', 'template' => 'page', 'base_version' => $base], '/admin/pages/about/edit');
        self::assertSame(302, $res->getStatusCode());
        self::assertStringContainsString('Title: About us', (string) file_get_contents($this->file('pages/about/page.txt')));
    }

    public function testStaleVersionIsRefusedAndTheFileStaysUntouched(): void
    {
        $app  = $this->app();
        $base = $this->baseVersion($app, '/admin/pages/about/edit');
        $this->editBehind('pages/about/page.txt', "---\nAbout", "---\nAbout, edited elsewhere");
        $before = (string) file_get_contents($this->file('pages/about/page.txt'));

        $res = $this->post($app, '/admin/pages/about/update',
            ['title' => 'Mine', 'slug' => 'about', 'template' => 'page', 'base_version' => $base], '/admin/pages/about/edit');
        $html = (string) $res->getBody();

        self::assertSame(409, $res->getStatusCode());
        self::assertSame($before, (string) file_get_contents($this->file('pages/about/page.txt')));
        self::assertStringContainsString('edit-conflict', $html);
        self::assertStringContainsString('name="force_overwrite" value="1"', $html);
        self::assertStringContainsString('href="/admin/pages/about/edit"', $html);
        self::assertStringContainsString('value="Mine"', $html, "the editor's input is kept");
        self::assertStringContainsString('name="base_version" value="' . $base . '"', $html, 'a plain re-save conflicts again');
    }

    public function testForcedOverwriteSaves(): void
    {
        $app  = $this->app();
        $base = $this->baseVersion($app, '/admin/pages/about/edit');
        $this->editBehind('pages/about/page.txt', "---\nAbout", "---\nAbout, edited elsewhere");

        $res = $this->post($app, '/admin/pages/about/update',
            ['title' => 'Mine', 'slug' => 'about', 'template' => 'page', 'base_version' => $base, 'force_overwrite' => '1'],
            '/admin/pages/about/edit');
        self::assertSame(302, $res->getStatusCode());
        self::assertStringContainsString('Title: Mine', (string) file_get_contents($this->file('pages/about/page.txt')));
    }

    public function testFormsWithoutAVersionAreNotChecked(): void
    {
        $app = $this->app();
        $this->editBehind('pages/about/page.txt', "---\nAbout", "---\nAbout, edited elsewhere");
        $res = $this->post($app, '/admin/pages/about/update', ['title' => 'Mine', 'slug' => 'about', 'template' => 'page'], '/admin/pages/about/edit');
        self::assertSame(302, $res->getStatusCode());
    }

    public function testValidationErrorKeepsTheOpenedVersion(): void
    {
        $app  = $this->app();
        $base = $this->baseVersion($app, '/admin/pages/about/edit');
        $res  = $this->post($app, '/admin/pages/about/update', [
            'title' => 'Mine', 'slug' => 'about', 'template' => 'page', 'base_version' => $base,
            'visibility_status' => 'published', 'visibility_publish_at' => '2026-12-10T10:00', 'visibility_expire_at' => '2026-12-01T10:00',
        ], '/admin/pages/about/edit');
        self::assertSame(422, $res->getStatusCode());
        self::assertStringContainsString('name="base_version" value="' . $base . '"', (string) $res->getBody());
    }

    public function testTranslationTab(): void
    {
        $app = $this->app(function (TestSite $site) {
            $site->configure(['languages' => ['cs' => [], 'en' => []]]);
            $site->write('site/content/pages/about/page.en.txt', "Title: About\n---\nAbout EN\n");
        });
        $base = $this->baseVersion($app, '/admin/pages/about/edit?lang=en');
        self::assertSame(ContentVersion::of($this->file('pages/about/page.en.txt')), $base);

        // A change to the default file does not block the translation.
        $this->editBehind('pages/about/page.txt', "---\nAbout", "---\nAbout CS");
        $res = $this->post($app, '/admin/pages/about/update?lang=en', ['title' => 'About 2', 'base_version' => $base], '/admin/pages/about/edit?lang=en');
        self::assertSame(302, $res->getStatusCode());

        // A change to the translation does.
        $base = ContentVersion::of($this->file('pages/about/page.en.txt'));
        $this->editBehind('pages/about/page.en.txt', 'About 2', 'About 3');
        $res = $this->post($app, '/admin/pages/about/update?lang=en', ['title' => 'Mine', 'base_version' => $base], '/admin/pages/about/edit?lang=en');
        self::assertSame(409, $res->getStatusCode());
        self::assertStringContainsString('href="/admin/pages/about/edit?lang=en"', (string) $res->getBody());
    }

    public function testTranslationCreatedElsewhere(): void
    {
        $app = $this->app(fn (TestSite $site) => $site->configure(['languages' => ['cs' => [], 'en' => []]]));
        $base = $this->baseVersion($app, '/admin/pages/about/edit?lang=en');
        self::assertSame(ContentVersion::NONE, $base);

        file_put_contents($this->file('pages/about/page.en.txt'), "Title: Theirs\n---\nTheirs\n");
        $app = $this->reboot();   // the save is the next request
        $res = $this->post($app, '/admin/pages/about/update?lang=en', ['title' => 'Mine', 'base_version' => $base], '/admin/pages/about/edit?lang=en');
        self::assertSame(409, $res->getStatusCode());
        self::assertStringContainsString('Title: Theirs', (string) file_get_contents($this->file('pages/about/page.en.txt')));
    }

    // ── Collection items ─────────────────────────────────────────────────

    public function testCollectionItems(): void
    {
        $app  = $this->app();
        $form = '/admin/collections/products/chair/edit';
        $base = $this->baseVersion($app, $form);
        $this->editBehind('collections/products/chair/item.txt', 'Title: Chair', 'Title: Chair (theirs)');
        $before = (string) file_get_contents($this->file('collections/products/chair/item.txt'));

        $res = $this->post($app, '/admin/collections/products/chair/update', ['title' => 'Mine', 'slug' => 'chair', 'base_version' => $base], $form);
        $html = (string) $res->getBody();
        self::assertSame(409, $res->getStatusCode());
        self::assertSame($before, (string) file_get_contents($this->file('collections/products/chair/item.txt')));
        self::assertStringContainsString('name="force_overwrite" value="1"', $html);
        self::assertStringContainsString('href="/admin/collections/products/chair/edit"', $html);
        self::assertStringContainsString('value="Mine"', $html);

        $res = $this->post($app, '/admin/collections/products/chair/update',
            ['title' => 'Mine', 'slug' => 'chair', 'base_version' => $base, 'force_overwrite' => '1'], $form);
        self::assertSame(302, $res->getStatusCode());
        self::assertStringContainsString('Title: Mine', (string) file_get_contents($this->file('collections/products/chair/item.txt')));

        $base = $this->baseVersion($app, $form);
        $res  = $this->post($app, '/admin/collections/products/chair/update', ['title' => 'Mine 2', 'slug' => 'chair', 'base_version' => $base], $form);
        self::assertSame(302, $res->getStatusCode());
    }

    public function testVersionHelper(): void
    {
        self::assertSame(ContentVersion::NONE, ContentVersion::of(null));
        self::assertSame(ContentVersion::NONE, ContentVersion::of('/no/such/file'));
        self::assertFalse(ContentVersion::conflicts([], '/no/such/file'));
        self::assertFalse(ContentVersion::conflicts(['base_version' => 'none'], '/no/such/file'));
        self::assertTrue(ContentVersion::conflicts(['base_version' => 'abc'], '/no/such/file'));
        self::assertFalse(ContentVersion::conflicts(['base_version' => 'abc', 'force_overwrite' => '1'], '/no/such/file'));
    }
}
