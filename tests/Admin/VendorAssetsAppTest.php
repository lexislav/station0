<?php

declare(strict_types=1);

namespace Station0\Tests\Admin;

use Delight\Auth\Role;
use PHPUnit\Framework\TestCase;
use Station0\Bootstrap;
use Station0\Tests\Plugin\BootsApp;
use Station0\Tests\Plugin\TestSite;

/**
 * The admin's third-party libraries come from admin/assets/vendor/ — no CDN,
 * no `latest` — and admin pages may only load scripts from their own origin.
 */
final class VendorAssetsAppTest extends TestCase
{
    use BootsApp;

    private const LIBS = ['toastui-editor-all.min.js', 'toastui-editor.min.css', 'toastui-editor-dark.min.css', 'js-yaml.min.js', 'sortable.min.js'];

    private static function prepare(TestSite $site): void
    {
        $site->write('site/content/pages/about/page.txt', "Title: About\nStatus: published\n---\nHello.\n");
        $site->write('site/content/collections/news/chair/item.txt', "Title: Chair\nStatus: published\n---\nBody.\n");
    }

    public function testAdminPagesLoadNothingFromOtherHosts(): void
    {
        $app = $this->boot([], Role::ADMIN, null, self::prepare(...));
        foreach (['/admin/pages', '/admin/pages/about/edit', '/admin/pages/new', '/admin/collections/news/chair/edit', '/admin'] as $path) {
            $res  = $this->get($app, $path);
            $html = (string) $res->getBody();
            self::assertSame(200, $res->getStatusCode(), $path);
            self::assertDoesNotMatchRegularExpression('#<(?:script|link)[^>]+(?:src|href)="(?:https?:)?//#i', $html, $path);
            self::assertStringNotContainsString('latest', preg_replace('#<(?!script|link)[^>]*>#', '', $html) ?? '', $path);
            self::assertMatchesRegularExpression("#script-src 'self' 'nonce-[^']+';#", $res->getHeaderLine('Content-Security-Policy'), $path);
        }

        $edit = (string) $this->get($app, '/admin/pages/about/edit')->getBody();
        foreach (self::LIBS as $file) {
            self::assertMatchesRegularExpression('#/admin/assets/vendor/' . preg_quote($file, '#') . '\?v=[0-9a-f]{10}"#', $edit, $file);
        }
        self::assertMatchesRegularExpression('#<script src="/admin/assets/vendor/sortable\.min\.js\?v=#', (string) $this->get($app, '/admin/pages')->getBody());
    }

    public function testVendorFilesAreServedAndCachedByVersion(): void
    {
        $app = $this->boot([], null);
        $v   = Bootstrap::assetVersion(dirname(__DIR__, 2));
        foreach (self::LIBS as $file) {
            $res = $this->get($app, "/admin/assets/vendor/{$file}?v={$v}");
            self::assertSame(200, $res->getStatusCode(), $file);
            self::assertSame(str_ends_with($file, '.css') ? 'text/css; charset=utf-8' : 'application/javascript; charset=utf-8', $res->getHeaderLine('Content-Type'));
            self::assertSame('public, max-age=31536000, immutable', $res->getHeaderLine('Cache-Control'), $file);
            self::assertSame(file_get_contents(dirname(__DIR__, 2) . '/admin/assets/vendor/' . $file), (string) $res->getBody());
        }
        self::assertSame('public, max-age=86400', $this->get($app, '/admin/assets/vendor/sortable.min.js?v=old')->getHeaderLine('Cache-Control'), 'a stale cache-buster is not immutable');
        self::assertSame('public, max-age=86400', $this->get($app, '/admin/assets/admin.css')->getHeaderLine('Cache-Control'));
    }

    public function testOnlyCssAndJsAreServed(): void
    {
        $app = $this->boot([], null);
        foreach (['/admin/assets/vendor/README.md', '/admin/assets/vendor/LICENSE-sortablejs.txt', '/admin/assets/vendor/', '/admin/assets/vendor/..', '/admin/assets/../src/Bootstrap.php', '/admin/assets/vendor/nope.js'] as $path) {
            self::assertContains($this->get($app, $path)->getStatusCode(), [404, 405], $path);
        }
    }

    public function testEveryVendoredFileHasItsLicenceAndAReadme(): void
    {
        $dir = dirname(__DIR__, 2) . '/admin/assets/vendor';
        foreach (['toastui-editor', 'sortablejs', 'js-yaml'] as $lib) {
            self::assertFileExists("{$dir}/LICENSE-{$lib}.txt");
        }
        $readme = (string) file_get_contents("{$dir}/README.md");
        foreach (self::LIBS as $file) {
            self::assertMatchesRegularExpression('#[0-9a-f]{64}  ' . preg_quote($file, '#') . '#', $readme, "{$file} has its sha256");
            self::assertSame(hash_file('sha256', "{$dir}/{$file}"), preg_match('#([0-9a-f]{64})  ' . preg_quote($file, '#') . '#', $readme, $m) ? $m[1] : null, "{$file} unchanged since the last refresh");
        }
    }
}
