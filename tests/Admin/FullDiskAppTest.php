<?php

declare(strict_types=1);

namespace Station0\Tests\Admin;

use PHPUnit\Framework\TestCase;
use Slim\App;
use Station0\Support\Events;
use Station0\Tests\FullDisk;
use Station0\Tests\Plugin\BootsApp;
use Station0\Tests\Plugin\TestSite;

/**
 * Admin saves on a full disk: an error instead of a silent success, and
 * nothing half done — no new address, folder, event or redirect without the
 * content. Public pages do not mind an unwritable cache.
 */
final class FullDiskAppTest extends TestCase
{
    use BootsApp { tearDown as private removeSite; }

    /** @var list<string> */
    private array $events = [];

    protected function tearDown(): void
    {
        FullDisk::off();
        $this->removeSite();
    }

    private function app(?\Closure $prepare = null): App
    {
        $app = $this->boot(['redirects' => []], prepare: $prepare);
        $this->container->get(Events::class)->on('*', function (array $payload, string $event): void {
            $this->events[] = $event;
        });
        return $app;
    }

    private function content(string $path): string
    {
        return $this->site->dir . '/site/content/' . $path;
    }

    /** POST while the content folder has no space left; $skip files still fit. */
    private function postFull(App $app, string $path, array $data, int $skip = 0): \Psr\Http\Message\ResponseInterface
    {
        FullDisk::on($this->content(''), 10, null, $skip);
        try {
            return @$this->post($app, $path, $data);
        } finally {
            FullDisk::off();
        }
    }

    /** @return array<string, string> */
    private function snapshot(): array
    {
        $out = [];
        $all = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->content(''), \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST);
        foreach ($all as $f) {
            $out[substr($f->getPathname(), strlen($this->content('')))] = $f->isDir() ? 'dir'
                : (string) preg_replace('/^Updated:.*\n/m', '', (string) file_get_contents($f->getPathname()));
        }
        ksort($out);
        return $out;
    }

    private function assertNothingHappened(array $before): void
    {
        self::assertSame($before, $this->snapshot());
        self::assertSame([], $this->events);
        self::assertFileDoesNotExist($this->site->dir . '/writable/page-moves.json');
    }

    public function testARenamedPageThatCannotBeSavedKeepsItsAddress(): void
    {
        $app    = $this->app();
        $before = $this->snapshot();
        $res    = $this->postFull($app, '/admin/pages/blog/update', ['title' => 'News', 'slug' => 'news', 'template' => 'page', 'visibility_status' => 'published', 'body' => 'Changed']);
        self::assertSame(500, $res->getStatusCode());
        $this->assertNothingHappened($before);
        self::assertSame(200, $this->get($this->reboot(null), '/blog/post')->getStatusCode());
    }

    public function testARenamedItemThatCannotBeSavedKeepsItsSlug(): void
    {
        $app    = $this->app();
        $before = $this->snapshot();
        $res    = $this->postFull($app, '/admin/collections/products/chair/update', ['title' => 'Stool', 'slug' => 'stool', 'visibility_status' => 'published']);
        self::assertSame(500, $res->getStatusCode());
        $this->assertNothingHappened($before);
    }

    public function testANewEntryThatCannotBeSavedLeavesItsSlugFree(): void
    {
        $app    = $this->app();
        $before = $this->snapshot();
        $page   = ['title' => 'Fresh', 'slug' => 'fresh', 'parent' => '/', 'template' => 'page', 'visibility_status' => 'draft', 'body' => 'x'];
        self::assertSame(500, $this->postFull($app, '/admin/pages/create', $page)->getStatusCode());
        self::assertSame(500, $this->postFull($app, '/admin/collections/products/create', ['title' => 'Fresh', 'slug' => 'fresh'])->getStatusCode());
        $this->assertNothingHappened($before);

        $res = $this->post($app, '/admin/pages/create', $page);
        self::assertSame('/admin/pages/fresh/edit', $res->getHeaderLine('Location'), 'not fresh-2');
    }

    public function testAMoveThatCannotBeSortedIsTakenBack(): void
    {
        $app    = $this->app();
        $before = $this->snapshot();
        // Two positions still fit, the third does not.
        $res = $this->postFull($app, '/admin/pages/reorder', [
            'parent' => '/', 'order' => ['quiet', 'about', 'post', 'blog'], 'moved' => ['from' => '/blog/post'],
        ], 2);
        self::assertSame(422, $res->getStatusCode());
        self::assertFalse(json_decode((string) $res->getBody(), true)['ok']);

        $after = $this->snapshot();
        self::assertSame(array_keys($before), array_keys($after), 'the page is back under its parent, no temp file');
        self::assertSame($before['pages/blog/post/page.txt'], $after['pages/blog/post/page.txt']);
        self::assertSame([], $this->events);
        self::assertFileDoesNotExist($this->content('_redirects.yaml'));
        self::assertFileDoesNotExist($this->site->dir . '/writable/page-moves.json');
    }

    public function testAMoveIsStillRecordedAndAnnounced(): void
    {
        $app = $this->app();
        $res = $this->post($app, '/admin/pages/reorder', ['parent' => '/', 'order' => ['post', 'about'], 'moved' => ['from' => '/blog/post']]);
        self::assertSame(200, $res->getStatusCode());
        self::assertSame(['page.moved'], $this->events);
        self::assertStringContainsString('/blog/post', (string) file_get_contents($this->site->dir . '/writable/page-moves.json'));
        self::assertStringContainsString('/blog/post', (string) file_get_contents($this->content('_redirects.yaml')));
    }

    /** Nothing under writable/ can be written: visitors get their pages all the same. */
    public function testPublicPagesNeedNoWritableCache(): void
    {
        $this->app(fn (TestSite $s) => $s->write('site/content/_redirects.yaml', "- from: /old\n  to: /about\n"));
        foreach (['/about' => 200, '/old' => 301, '/nothing' => 404] as $path => $status) {
            $app = $this->reboot(null);
            FullDisk::on($this->site->dir . '/writable', 0);
            $res = @$this->get($app, $path);
            FullDisk::off();
            self::assertSame($status, $res->getStatusCode(), $path);
        }
        self::assertSame([], glob($this->site->dir . '/writable/{,cache/}{,.}*{tmp*,.cache}', GLOB_BRACE));
    }
}
