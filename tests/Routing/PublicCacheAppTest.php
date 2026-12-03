<?php

declare(strict_types=1);

namespace Station0\Tests\Routing;

use Delight\Auth\Role;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\App;
use Slim\Psr7\Factory\ServerRequestFactory;
use Station0\Service\FileCache;
use Station0\Support\Session;
use Station0\Tests\Plugin\BootsApp;
use Station0\Tests\Plugin\TestSite;

/** Lazy session + HTTP cache headers of public pages (Session, SessionGuard, PageCache). */
final class PublicCacheAppTest extends TestCase
{
    use BootsApp;

    private const TEMPLATE = '{% if page.template == "form" %}<form method="post" action="/send">'
        . '<input name="{{ csrf.nameKey }}" value="{{ csrf.name }}"><input name="{{ csrf.valueKey }}" value="{{ csrf.value }}"></form>'
        . '{% endif %}<h1>{{ page.title }}</h1>{% for p in child_pages(page.urlPath) %}[{{ p.title }}]{% endfor %}';

    private function site(?int $role = null, array $config = [], array $plugins = []): App
    {
        return $this->boot($plugins, $role, self::TEMPLATE, function (TestSite $site) use ($config): void {
            if ($config !== []) {
                $site->configure($config);
            }
            $site->write('site/templates/form.twig', self::TEMPLATE);
            $site->write('site/content/pages/contact/form.txt', "Title: Contact\nStatus: published\n---\n");
            $site->write('site/actions/send.php', '<?php return ["path" => "/send", '
                . '"handler" => function ($ctx) { $ctx->state("send")->flash("ok", true); return $ctx->redirect("/contact"); }];');
            $site->write('site/actions/ping.php', '<?php return ["path" => "/ping", "methods" => ["GET"], '
                . '"handler" => fn ($ctx) => $ctx->json(["ok" => true])];');
        });
    }

    private function session(App $app): Session
    {
        return $app->getContainer()->get(Session::class);
    }

    private function request(App $app, string $method, string $path, array $headers = [], array $cookies = [], ?array $body = null): ResponseInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest($method, $path)->withCookieParams($cookies);
        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }
        if ($body !== null) {
            $request = $request->withParsedBody($body);
        }
        return $app->handle($request);
    }

    // ── Anonymous pages ──────────────────────────────────────────────────

    public function testAnonymousPageWithoutFormIsCacheableAndStartsNoSession(): void
    {
        $app = $this->site();
        $res = $this->get($app, '/blog');

        self::assertSame(200, $res->getStatusCode());
        self::assertSame('public, max-age=0, must-revalidate', $res->getHeaderLine('Cache-Control'));
        self::assertStringContainsString('Cookie', $res->getHeaderLine('Vary'));
        self::assertNotSame('', $res->getHeaderLine('Last-Modified'));
        self::assertFalse($res->hasHeader('Set-Cookie'));
        self::assertFalse($this->session($app)->started(), 'no session for an anonymous page view');
    }

    public function testIfModifiedSinceGetsA304(): void
    {
        $app = $this->site();
        $modified = $this->get($app, '/blog')->getHeaderLine('Last-Modified');

        $fresh = $this->request($this->reboot(null), 'GET', '/blog', ['If-Modified-Since' => $modified]);
        self::assertSame(304, $fresh->getStatusCode());
        self::assertSame('', (string) $fresh->getBody());
        self::assertSame($modified, $fresh->getHeaderLine('Last-Modified'));

        $old = $this->request($this->reboot(null), 'GET', '/blog', ['If-Modified-Since' => 'Mon, 01 Jan 2001 00:00:00 GMT']);
        self::assertSame(200, $old->getStatusCode());
        self::assertStringContainsString('<h1>Blog</h1>', (string) $old->getBody());
    }

    public function testLastModifiedFollowsWhatThePageShows(): void
    {
        $app  = $this->site();
        $this->get($app, '/blog'); // warm-up (a first render may flush the cache)
        $file     = $this->site->dir . '/site/content/pages/blog/post/page.txt';
        $cacheDir = $this->site->config()['paths']['cache'];
        $this->age($this->site->dir . '/site');
        $this->age($cacheDir);
        $app = $this->reboot(null);

        $before = strtotime($this->get($app, '/blog')->getHeaderLine('Last-Modified'));
        self::assertLessThan(time() - 3000, $before);

        // A child shown in the listing changed — the parent page is newer too.
        touch($file, time() - 60);
        clearstatcache();
        $child = strtotime($this->get($this->reboot(null), '/blog')->getHeaderLine('Last-Modified'));
        self::assertGreaterThanOrEqual(time() - 61, $child);

        // Any save through the admin flushes the content cache.
        (new FileCache($cacheDir))->flush();
        clearstatcache();
        $flushed = strtotime($this->get($this->reboot(null), '/about')->getHeaderLine('Last-Modified'));
        self::assertGreaterThanOrEqual(time() - 2, $flushed);
    }

    /** Every file and folder under $dir an hour old. */
    private function age(string $dir): void
    {
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            touch($item->getPathname(), time() - 3600);
        }
        touch($dir, time() - 3600);
        clearstatcache();
    }

    public function testHttpCacheCanBeTurnedOff(): void
    {
        $res = $this->get($this->site(null, ['httpCache' => false]), '/blog');
        self::assertSame('no-cache', $res->getHeaderLine('Cache-Control'));
        self::assertFalse($res->hasHeader('Last-Modified'));
    }

    // ── Forms, sessions, signed-in visitors ──────────────────────────────

    public function testPageWithAFormStartsTheSessionAndStaysPrivate(): void
    {
        $app  = $this->site();
        $page = $this->get($app, '/contact');

        self::assertSame('private, no-store', $page->getHeaderLine('Cache-Control'));
        self::assertFalse($page->hasHeader('Last-Modified'));
        self::assertTrue($this->session($app)->started(), 'the rendered token needs the session');

        preg_match('/name="csrf_name" value="([^"]+)"/', (string) $page->getBody(), $name);
        preg_match('/name="csrf_value" value="([^"]+)"/', (string) $page->getBody(), $value);
        self::assertNotEmpty($name[1] ?? null);

        // Same session (same Guard storage in CLI): the form posts back fine.
        $post = $this->request($app, 'POST', '/send', [], [], ['csrf_name' => $name[1], 'csrf_value' => $value[1]]);
        self::assertSame(303, $post->getStatusCode(), 'CSRF passes after the session started on render');

        $bad = $this->request($app, 'POST', '/send', [], [], ['csrf_name' => 'x', 'csrf_value' => 'y']);
        self::assertSame(400, $bad->getStatusCode());
    }

    public function testRequestWithASessionCookieUsesTheSession(): void
    {
        $app = $this->site();
        $res = $this->request($app, 'GET', '/blog', [], ['s0test' => 'abc']);
        self::assertTrue($this->session($app)->started());
        self::assertSame('private, no-store', $res->getHeaderLine('Cache-Control'));
    }

    public function testSignedInEditorGetsPrivatePages(): void
    {
        $res = $this->get($this->site(Role::EDITOR), '/blog');
        self::assertSame('private, no-store', $res->getHeaderLine('Cache-Control'));
        self::assertFalse($res->hasHeader('Last-Modified'));
    }

    public function testAStalePassCookieMakesTheResponsePrivate(): void
    {
        $res = $this->request($this->site(), 'GET', '/blog', [], ['station0_pass' => 'nope']);
        self::assertStringContainsString('station0_pass=', $res->getHeaderLine('Set-Cookie'));
        self::assertSame('private, no-store', $res->getHeaderLine('Cache-Control'));
        self::assertFalse($res->hasHeader('Last-Modified'));
    }

    // ── Admin, actions, sign-in, plugin routes ───────────────────────────

    public function testAdminAndActionsStartTheSession(): void
    {
        $app = $this->site();
        $login = $this->get($app, '/admin/login');
        self::assertTrue($this->session($app)->started());
        self::assertStringContainsString('no-store', $login->getHeaderLine('Cache-Control'));
        self::assertMatchesRegularExpression('/name="csrf_value" value="[^"]+"/', (string) $login->getBody());

        $app  = $this->reboot(null);
        $ping = $this->get($app, '/ping');
        self::assertTrue($this->session($app)->started());
        self::assertSame('no-store', $ping->getHeaderLine('Cache-Control'));
    }

    public function testMemberSignInStartsTheSession(): void
    {
        $app = $this->site(null, ['access' => ['mode' => 'public', 'loginPath' => '/login']]);
        $res = $this->get($app, '/login');
        self::assertTrue($this->session($app)->started());
        self::assertStringContainsString('no-store', $res->getHeaderLine('Cache-Control'));
    }

    public function testSeoRoutesKeepTheirOwnHeaders(): void
    {
        $app = $this->site(null, [], ['seo' => []]);
        self::assertSame('public, max-age=3600', $this->get($app, '/robots.txt')->getHeaderLine('Cache-Control'));
        self::assertSame('public, max-age=3600', $this->get($this->reboot(null), '/sitemap.xml')->getHeaderLine('Cache-Control'));
        self::assertSame('public, max-age=3600', $this->get($this->reboot(null), '/llms.txt')->getHeaderLine('Cache-Control'));
        $app  = $this->reboot(null);
        $page = $this->get($app, '/blog');
        self::assertSame('public, max-age=0, must-revalidate', $page->getHeaderLine('Cache-Control'));
        self::assertFalse($this->session($app)->started(), 'the SEO head needs no session');
    }

    // ── Multilingual ─────────────────────────────────────────────────────

    public function testTranslatedPagesAreCacheableToo(): void
    {
        $app = $this->site(null, ['languages' => ['cs' => [], 'en' => []]]);
        $this->site->write('site/content/pages/blog/page.en.txt', "Title: Blog EN\n---\n");
        $this->site->write('site/content/pages/contact/form.en.txt', "Title: Contact EN\n---\n");

        $en = $this->get($app, '/en/blog');
        self::assertStringContainsString('<h1>Blog EN</h1>', (string) $en->getBody());
        self::assertSame('public, max-age=0, must-revalidate', $en->getHeaderLine('Cache-Control'));
        self::assertNotSame('', $en->getHeaderLine('Last-Modified'));

        $app  = $this->reboot(null);
        $form = $this->get($app, '/en/contact');
        self::assertSame('private, no-store', $form->getHeaderLine('Cache-Control'));
        self::assertTrue($this->session($app)->started());
    }
}
