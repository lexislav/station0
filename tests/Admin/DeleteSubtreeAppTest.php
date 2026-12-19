<?php

declare(strict_types=1);

namespace Station0\Tests\Admin;

use Delight\Auth\Role;
use PHPUnit\Framework\TestCase;
use Slim\App;
use Station0\Service\ContentRepository;
use Station0\Support\Events;
use Station0\Tests\Plugin\BootsApp;
use Station0\Tests\Plugin\TestSite;

/** Deleting a page takes its whole subtree (0.56) — no sub-page is left unreachable on disk. */
final class DeleteSubtreeAppTest extends TestCase
{
    use BootsApp;

    private function app(?\Closure $prepare = null): App
    {
        return $this->boot([], Role::ADMIN, null, function (TestSite $site) use ($prepare): void {
            $site->write('site/content/pages/blog/post/more/page.txt', "Title: More\nStatus: published\n---\n");
            $site->write('site/content/pages/blog/post/more/photo.jpg', 'jpg');
            $site->write('site/content/pages/blog/draft/page.txt', "Title: Draft\nStatus: draft\n---\n");
            $prepare?->__invoke($site);
        });
    }

    private function pages(string $rel = ''): string
    {
        return $this->site->dir . '/site/content/pages' . $rel;
    }

    public function testTheSubtreeGoesWithThePage(): void
    {
        $app = $this->app();
        $events = [];
        $this->container->get(Events::class)->on('page.deleted', function (array $e) use (&$events): void {
            $events[] = $e;
        });
        $res = $this->post($app, '/admin/pages/blog/delete', [], '/admin/pages');
        self::assertSame(302, $res->getStatusCode());
        self::assertDirectoryDoesNotExist($this->pages('/blog'));
        self::assertDirectoryExists($this->pages('/about'));
        self::assertCount(1, $events);
        self::assertSame('/blog', $events[0]['path']);
        self::assertSame(['/blog/draft', '/blog/post', '/blog/post/more'], $events[0]['subpages']);

        $app = $this->reboot();
        self::assertSame(404, $this->get($this->reboot(null), '/blog/post/more')->getStatusCode());
        $tree = (string) $this->get($this->reboot(), '/admin/pages')->getBody();
        self::assertStringNotContainsString('/blog/post', $tree);
        self::assertSame([], $this->reboot()->getContainer()->get(ContentRepository::class)->orphans());
    }

    public function testTheConfirmSaysHowManySubPagesGo(): void
    {
        $app  = $this->app();
        $tree = (string) $this->get($app, '/admin/pages')->getBody();
        self::assertStringContainsString('Delete /blog and its files? This cannot be undone. The sub-pages below it go too: 3.', $tree);
        self::assertStringContainsString('data-confirm="Delete /about and its files? This cannot be undone."', $tree);
        $edit = (string) $this->get($this->reboot(), '/admin/pages/blog/post/edit')->getBody();
        self::assertStringContainsString('The sub-pages below it go too: 1.', $edit);
    }

    public function testTranslationsGoAndASymlinkIsNotFollowed(): void
    {
        $outside = sys_get_temp_dir() . '/s0-outside-' . bin2hex(random_bytes(4));
        mkdir($outside);
        file_put_contents($outside . '/keep.txt', 'keep');
        $app = $this->app(function (TestSite $site) use ($outside): void {
            $site->configure(['languages' => ['cs' => [], 'en' => []]]);
            $site->write('site/content/pages/blog/post/page.en.txt', "Title: Post EN\n---\n");
            symlink($outside, $site->dir . '/site/content/pages/blog/post/linked');
        });
        $this->post($app, '/admin/pages/blog/post/delete', [], '/admin/pages');
        self::assertDirectoryDoesNotExist($this->pages('/blog/post'));
        self::assertFileExists($outside . '/keep.txt', 'a symlink is removed, never entered');
        exec('rm -rf ' . escapeshellarg($outside));
    }

    public function testOrphansFromEarlierDeletesAreListedAndRemoved(): void
    {
        $this->app(function (TestSite $site): void {
            // A parent deleted before 0.56: its folder lost the content file.
            unlink($site->dir . '/site/content/pages/blog/post/page.txt');
            @mkdir($site->dir . '/site/content/pages/empty', 0775, true);   // no pages inside: not an orphan
        });
        $repo = $this->reboot()->getContainer()->get(ContentRepository::class);
        self::assertSame([['path' => '/blog/post', 'pages' => 1]],
            array_map(fn (array $o) => ['path' => $o['path'], 'pages' => $o['pages']], $repo->orphans()));
        self::assertFalse($repo->deleteOrphan('/blog'), 'a page folder is never removed as an orphan');
        self::assertFalse($repo->deleteOrphan('/../..'));
        self::assertTrue($repo->deleteOrphan('/blog/post'));
        self::assertDirectoryDoesNotExist($this->pages('/blog/post'));
        self::assertDirectoryExists($this->pages('/blog'));
        self::assertSame([], $repo->orphans());
    }

    public function testConsoleListsAndDeletesOrphans(): void
    {
        $this->app(fn (TestSite $s) => unlink($s->dir . '/site/content/pages/blog/post/page.txt'));
        $run = function (string $args): array {
            exec('cd ' . escapeshellarg($this->site->dir) . ' && SITE_PATH=' . escapeshellarg($this->site->dir . '/site')
                . ' php ' . escapeshellarg(dirname(__DIR__, 2) . '/bin/console') . ' pages:orphans ' . $args . ' 2>&1', $out, $code);
            return [implode("\n", $out), $code];
        };
        [$out, $code] = $run('');
        self::assertSame(1, $code);
        self::assertStringContainsString('/blog/post  (stránek: 1)', $out);
        self::assertDirectoryExists($this->pages('/blog/post/more'));
        [$out, $code] = $run('--delete');
        self::assertSame(0, $code, $out);
        self::assertDirectoryDoesNotExist($this->pages('/blog/post'));
        [$out, $code] = $run('');
        self::assertSame(0, $code);
        self::assertStringContainsString('Žádné osiřelé podstránky.', $out);
    }
}
