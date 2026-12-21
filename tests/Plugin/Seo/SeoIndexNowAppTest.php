<?php

declare(strict_types=1);

namespace Station0\Tests\Plugin\Seo;

use PHPUnit\Framework\TestCase;
use Slim\App;
use Station0\Plugin\Plugins;
use Station0\Plugin\Seo\HttpClient;
use Station0\Plugin\Seo\IndexNow;
use Station0\Plugin\Seo\Plugin;
use Station0\Service\VisibilityHorizon;
use Station0\Support\AfterResponse;
use Station0\Tests\Plugin\BootsApp;
use Station0\Tests\Plugin\TestSite;

/** IndexNow pings of the `seo` plugin, against a faked HTTP client. */
final class SeoIndexNowAppTest extends TestCase
{
    use BootsApp;

    private const KEY = 'a1b2c3d4e5f6a7b8c9d0';

    private FakeHttpClient $http;

    protected function setUp(): void
    {
        $this->http = new FakeHttpClient();
        putenv('INDEXNOW_KEY=' . self::KEY);
    }

    protected function tearDown(): void
    {
        putenv('INDEXNOW_KEY');
        putenv('STATION0_NOINDEX');
        $this->site?->remove();
        unset($_SESSION);
    }

    private function app(array $options = [], ?\Closure $prepare = null): App
    {
        $options += ['canonicalBase' => 'https://example.com', 'indexnow' => true];
        return $this->withFake($this->boot(['seo' => $options], prepare: $prepare));
    }

    private function withFake(App $app): App
    {
        $app->getContainer()->set(HttpClient::class, $this->http);
        return $app;
    }

    private function indexNow(App $app): IndexNow
    {
        return $app->getContainer()->get(IndexNow::class);
    }

    /** Flush the request's queue; the URLs of every POST, in order. */
    private function sent(App $app): array
    {
        $this->indexNow($app)->flush();
        return array_map(fn (array $p) => $p['body']['urlList'], $this->http->posts);
    }

    private function update(App $app, string $path, array $data): void
    {
        $key = $path === '/' ? '~' : ltrim($path, '/');
        $res = $this->post($app, "/admin/pages/{$key}/update", $data + ['template' => 'page'], "/admin/pages/{$key}/edit");
        self::assertSame(302, $res->getStatusCode());
    }

    // ── Batching ─────────────────────────────────────────────────────────

    public function testASaveSubmitsThePageAndItsParentInOneBatch(): void
    {
        $app = $this->app();
        $this->update($app, '/blog/post', ['title' => 'Post 2', 'slug' => 'post']);

        self::assertSame([], $this->http->posts, 'nothing is sent before the response');
        self::assertSame([['https://example.com/blog/post', 'https://example.com/blog']], $this->sent($app));

        $post = $this->http->posts[0];
        self::assertSame('https://api.indexnow.org/indexnow', $post['url']);
        self::assertSame('example.com', $post['body']['host']);
        self::assertSame(self::KEY, $post['body']['key']);
        self::assertSame('https://example.com/' . self::KEY . '.txt', $post['body']['keyLocation']);
        self::assertSame('application/json; charset=utf-8', $post['headers']['Content-Type']);
        self::assertStringContainsString('ok 200 2 URLs', $this->logText());
    }

    public function testThePingIsDeferredThroughTheCoreAfterResponse(): void
    {
        $app   = $this->app();
        $after = new AfterResponse(null, manual: true);
        $app->getContainer()->set(AfterResponse::class, $after);
        $this->update($app, '/blog/post', ['title' => 'Post 2', 'slug' => 'post']);

        self::assertSame([], $this->http->posts);
        self::assertSame(1, $after->pending(), 'one job, however many URLs were queued');

        $after->run();
        self::assertSame(['https://example.com/blog/post', 'https://example.com/blog'], $this->http->posts[0]['body']['urlList']);
        self::assertCount(1, $this->http->posts);
    }

    public function testQueueIsDeduplicatedAndSplitIntoBatches(): void
    {
        $app = $this->app(['indexnow' => ['batchSize' => 2, 'endpoint' => 'https://search.seznam.cz/indexnow']]);
        $indexNow = $this->indexNow($app);
        $indexNow->queue(['https://example.com/a', 'https://example.com/b', 'https://example.com/a', 'https://example.com/c',
            'https://elsewhere.com/x']);

        self::assertSame([['https://example.com/a', 'https://example.com/b'], ['https://example.com/c']], $this->sent($app));
        self::assertSame('https://search.seznam.cz/indexnow', $this->http->posts[0]['url']);
        self::assertSame([], $indexNow->queued(), 'the queue is empty after a flush');
    }

    // ── Rename, move, delete ─────────────────────────────────────────────

    public function testRenameSubmitsTheOldUrlsOfThePageAndItsSubpages(): void
    {
        $app = $this->app();
        $this->update($app, '/blog', ['title' => 'News', 'slug' => 'news']);

        $urls = $this->sent($app)[0];
        sort($urls);
        self::assertSame([
            'https://example.com/',
            'https://example.com/blog',
            'https://example.com/blog/post',
            'https://example.com/news',
            'https://example.com/news/post',
        ], $urls);
    }

    public function testMoveSubmitsOldAndNewUrlAndBothParents(): void
    {
        $app = $this->app();
        $res = $this->post($app, '/admin/pages/reorder', ['parent' => '/blog', 'order' => ['post', 'about'], 'moved' => ['from' => '/about']], '/admin/pages');
        self::assertSame(200, $res->getStatusCode());

        $urls = $this->sent($app)[0];
        sort($urls);
        self::assertSame(['https://example.com/', 'https://example.com/about', 'https://example.com/blog', 'https://example.com/blog/about'], $urls);
    }

    public function testDeletedPageIsSubmittedWithItsParent(): void
    {
        $app = $this->app();
        $res = $this->post($app, '/admin/pages/blog/post/delete', [], '/admin/pages');
        self::assertSame(302, $res->getStatusCode());

        self::assertSame([['https://example.com/blog/post', 'https://example.com/blog']], $this->sent($app));
    }

    public function testDeletedMembersOnlyPageIsNotSubmitted(): void
    {
        $app = $this->app([], fn (TestSite $s) => $s->write('site/content/pages/blog/post/page.txt',
            "Title: Post\nStatus: published\nAccess: members\n---\nPost\n"));
        $this->post($app, '/admin/pages/blog/post/delete', [], '/admin/pages');

        self::assertSame([['https://example.com/blog']], $this->sent($app));
    }

    public function testTranslationsAndATranslatedSlugChange(): void
    {
        $app = $this->app([], function (TestSite $site) {
            $site->configure(['languages' => ['cs' => [], 'en' => []]]);
            $site->write('site/content/pages/about/page.txt', "Title: O nás\nStatus: published\n---\nO nás\n");
            $site->write('site/content/pages/about/page.en.txt', "Title: About\nSlug: about-us\n---\nAbout\n");
        });
        // The home page has no English translation, so no /en.
        $res = $this->post($app, '/admin/pages/about/update?lang=en', ['title' => 'About', 'slug' => 'about-team'], '/admin/pages/about/edit?lang=en');
        self::assertSame(302, $res->getStatusCode());

        $urls = $this->sent($app)[0];
        sort($urls);
        self::assertSame([
            'https://example.com/',
            'https://example.com/about',
            'https://example.com/en/about-team',
            'https://example.com/en/about-us',
        ], $urls);
    }

    // ── Never ping ───────────────────────────────────────────────────────

    public function testNoPingsForPagesThatAreNotIndexable(): void
    {
        $app = $this->app([], function (TestSite $site) {
            $site->write('site/content/pages/about/page.txt', "Title: About\nStatus: published\nSeo_noindex: true\n---\nAbout\n");
            $site->write('site/content/pages/quiet/page.txt', "Title: Quiet\nStatus: published\nAccess: members\n---\nQuiet\n");
            $site->write('site/content/pages/blog/page.txt', "Title: Blog\nStatus: draft\n---\nBlog\n");
        });
        $this->update($app, '/about', ['title' => 'About', 'slug' => 'about', 'Seo_noindex' => '1']);
        $this->update($app, '/quiet', ['title' => 'Quiet', 'slug' => 'quiet']);
        $this->update($app, '/blog', ['title' => 'Blog', 'slug' => 'blog', 'visibility_status' => 'draft']);

        // Only the home page (parent of the top-level pages) qualifies.
        self::assertSame([['https://example.com/']], $this->sent($app));
    }

    public function testNoPingsFromLocalHostsOrWhileIndexingIsOff(): void
    {
        foreach (['http://localhost:8080', 'http://127.0.0.1', 'https://shop.test', 'https://web.local', 'http://[::1]'] as $base) {
            $app = $this->app(['canonicalBase' => $base]);
            self::assertStringContainsString('local host', (string) $this->indexNow($app)->blocked(), $base);
            $this->update($app, '/about', ['title' => 'About', 'slug' => 'about']);
            $this->indexNow($app)->flush();
        }
        $app = $this->app(['indexing' => false]);
        $this->update($app, '/about', ['title' => 'About', 'slug' => 'about']);
        $this->indexNow($app)->flush();

        putenv('STATION0_NOINDEX=1');
        $app = $this->app();
        self::assertSame('indexing is off', $this->indexNow($app)->blocked());
        $this->update($app, '/about', ['title' => 'About', 'slug' => 'about']);
        $this->indexNow($app)->flush();

        self::assertSame([], $this->http->posts);
    }

    public function testOffByDefault(): void
    {
        $app = $this->withFake($this->boot(['seo' => ['canonicalBase' => 'https://example.com']]));
        $this->update($app, '/about', ['title' => 'About', 'slug' => 'about']);
        self::assertNotContains('/' . self::KEY . '.txt', $app->getContainer()->get(Plugins::class)->reservedPaths());
        self::assertSame(404, $this->get($this->reboot(null), '/' . self::KEY . '.txt')->getStatusCode());
        self::assertSame([], $this->http->posts);
        self::assertFileDoesNotExist($this->site->dir . '/writable/indexnow.key');
    }

    // ── Key ──────────────────────────────────────────────────────────────

    public function testKeyFileAnswersOnlyForTheRealKey(): void
    {
        $app = $this->app();
        $res = $this->get($app, '/' . self::KEY . '.txt');
        self::assertSame(200, $res->getStatusCode());
        self::assertSame(self::KEY, (string) $res->getBody());
        self::assertStringStartsWith('text/plain', $res->getHeaderLine('Content-Type'));

        foreach (['/0000000000000000.txt', '/' . strtoupper(self::KEY) . '.txt', '/' . self::KEY . 'x.txt', '/notes.txt'] as $path) {
            self::assertSame(404, $this->get($this->reboot(null), $path)->getStatusCode(), $path);
        }
        self::assertContains('/' . self::KEY . '.txt', $app->getContainer()->get(Plugins::class)->reservedPaths());
    }

    public function testGeneratedKeyFile(): void
    {
        putenv('INDEXNOW_KEY');
        $app = $this->app();
        $file = $this->site->dir . '/writable/indexnow.key';
        $key  = $this->indexNow($app)->key();

        self::assertNotNull($key);
        self::assertFileExists($file);
        self::assertSame($key, trim((string) file_get_contents($file)));
        self::assertSame($key, (string) $this->get($this->reboot(null), '/' . $key . '.txt')->getBody());
    }

    public function testInvalidEnvKeyBlocks(): void
    {
        putenv('INDEXNOW_KEY=short');
        $app = $this->app();
        self::assertStringContainsString('no valid key', (string) $this->indexNow($app)->blocked());
    }

    // ── Failures ─────────────────────────────────────────────────────────

    public function testFailureIsLoggedAndNeverThrows(): void
    {
        $app = $this->app();
        $this->http->throw = new \RuntimeException('Connection timed out');
        $this->update($app, '/about', ['title' => 'About', 'slug' => 'about']);

        $result = $this->indexNow($app)->flush();
        self::assertSame(0, $result['sent']);
        self::assertSame(2, $result['failed']);
        self::assertStringContainsString('error Connection timed out', $this->logText());

        $this->http->throw  = null;
        $this->http->status = 403;
        $result = $this->indexNow($app)->submit(['https://example.com/about']);
        self::assertSame(1, $result['failed']);
        self::assertStringContainsString('HTTP 403 (key not valid', $this->logText());
    }

    public function testLogIsCapped(): void
    {
        $app = $this->app(['indexnow' => ['logLimit' => 2000]]);
        for ($i = 0; $i < 60; $i++) {
            $this->indexNow($app)->submit(["https://example.com/page-{$i}"]);
        }
        $log = $this->logText();
        self::assertLessThanOrEqual(2000, strlen($log));
        self::assertStringContainsString('page-59', $log);
        self::assertStringNotContainsString('page-1 ', $log);
        self::assertStringStartsWith('[', $log, 'cut at a line boundary');
    }

    // ── Scheduled publishing ─────────────────────────────────────────────

    public function testScheduledPublishingTriggersAPing(): void
    {
        $at  = date('c', time() - 60);
        $app = $this->app([], fn (TestSite $s) => $s->write('site/content/pages/about/page.txt',
            "Title: About\nStatus: published\nPublishAt: {$at}\n---\nAbout\n"));
        // The previous scan ran before PublishAt passed.
        file_put_contents($this->site->dir . '/writable/cache/.visibility-scanned', (string) (time() - 3600));

        $app->getContainer()->get(VisibilityHorizon::class)->check();
        self::assertSame([['https://example.com/about', 'https://example.com/']], $this->sent($app));

        // Reported once: the next scan starts from now.
        $this->http->posts = [];
        $app = $this->withFake($this->reboot(null));
        $app->getContainer()->get(\Station0\Service\FileCache::class)->flush();
        $app->getContainer()->get(VisibilityHorizon::class)->check();
        self::assertSame([], $this->sent($app));
    }

    public function testFirstHorizonScanReportsNothing(): void
    {
        $app = $this->app([], fn (TestSite $s) => $s->write('site/content/pages/about/page.txt',
            "Title: About\nStatus: published\nPublishAt: " . date('c', time() - 60) . "\n---\nAbout\n"));
        $app->getContainer()->get(VisibilityHorizon::class)->check();
        self::assertSame([], $this->sent($app));
        self::assertFileExists($this->site->dir . '/writable/cache/.visibility-scanned');
    }

    public function testExpiredPageIsSubmitted(): void
    {
        $at  = date('c', time() - 60);
        $app = $this->app([], fn (TestSite $s) => $s->write('site/content/pages/about/page.txt',
            "Title: About\nStatus: published\nExpireAt: {$at}\n---\nAbout\n"));
        file_put_contents($this->site->dir . '/writable/cache/.visibility-scanned', (string) (time() - 3600));

        $app->getContainer()->get(VisibilityHorizon::class)->check();
        self::assertSame([['https://example.com/about', 'https://example.com/']], $this->sent($app));
    }

    // ── Console ──────────────────────────────────────────────────────────

    public function testConsoleDryRun(): void
    {
        $this->site = new TestSite(['seo' => ['canonicalBase' => 'https://example.com', 'indexnow' => true]]);
        $console = function (string ...$args): array {
            $root = dirname(__DIR__, 3);
            $cmd  = 'INDEXNOW_KEY=' . self::KEY . ' SITE_PATH=' . escapeshellarg($this->site->dir . '/site') . ' '
                . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/bin/console') . ' '
                . implode(' ', array_map('escapeshellarg', $args)) . ' 2>&1';
            exec('cd ' . escapeshellarg($root) . ' && ' . $cmd, $out, $code);
            return [$code, implode("\n", $out)];
        };

        [$code, $out] = $console('seo:indexnow', '/blog/post', '/about/', '--dry-run');
        self::assertSame(0, $code, $out);
        self::assertStringContainsString("https://example.com/blog/post\nhttps://example.com/about\n2 URL(s) would be submitted", $out);

        [$code, $out] = $console('seo:indexnow', '--all', '--dry-run');
        self::assertSame(0, $code, $out);
        self::assertStringContainsString('5 URL(s)', $out);

        // A translation published before its default page is one of them.
        $this->site->configure(['languages' => ['cs' => [], 'en' => []]]);
        $this->site->write('site/content/pages/about/page.txt', "Title: O nás\nStatus: draft\n---\nO nás\n");
        $this->site->write('site/content/pages/about/page.en.txt', "Title: About\nStatus: published\n---\nAbout\n");
        [$code, $out] = $console('seo:indexnow', '--all', '--dry-run');
        self::assertSame(0, $code, $out);
        self::assertStringContainsString('https://example.com/en/about', $out);
        self::assertStringNotContainsString("https://example.com/about\n", $out);

        [$code, $out] = $console('seo:indexnow');
        self::assertSame(1, $code);
        self::assertStringContainsString('Usage', $out);
    }

    // ── Options ──────────────────────────────────────────────────────────

    public function testOptionValidation(): void
    {
        self::assertFalse(Plugin::indexnow(false));
        self::assertSame(10000, Plugin::indexnow(true)['batchSize']);
        self::assertSame(512 * 1024, Plugin::indexnow(['logLimit' => '512KB'])['logLimit']);
        $this->expectException(\InvalidArgumentException::class);
        Plugin::indexnow(['endpoint' => 'http://insecure.example/indexnow']);
    }

    public function testLocalHostDetection(): void
    {
        foreach (['localhost', '127.0.0.1', '::1', '[::1]', 'site.local', 'a.test', 'x.localhost', '192.168.1.10', '10.0.0.5'] as $host) {
            self::assertTrue(IndexNow::isLocalHost($host), $host);
        }
        foreach (['example.com', 'seznam.cz', '8.8.8.8', 'testing.cz'] as $host) {
            self::assertFalse(IndexNow::isLocalHost($host), $host);
        }
    }

    private function logText(): string
    {
        return (string) @file_get_contents($this->site->dir . '/writable/logs/indexnow.log');
    }
}

/** Records POSTs instead of sending them. */
final class FakeHttpClient implements HttpClient
{
    /** @var list<array{url: string, body: array, headers: array}> */
    public array $posts = [];
    public int $status = 200;
    public ?\Throwable $throw = null;

    public function post(string $url, string $body, array $headers = [], float $timeout = 5.0): int
    {
        if ($this->throw !== null) {
            throw $this->throw;
        }
        $this->posts[] = ['url' => $url, 'body' => json_decode($body, true), 'headers' => $headers];
        return $this->status;
    }
}
