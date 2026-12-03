<?php

declare(strict_types=1);

namespace Station0\Tests\Routing;

use Delight\Auth\Role;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\App;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Uri;
use Station0\Tests\Plugin\BootsApp;
use Station0\Tests\Plugin\TestSite;

/** One URL per public page: trailing slash, case, `//`, language prefix → one 301 (PageController). */
final class CanonicalUrlAppTest extends TestCase
{
    use BootsApp;

    private function single(?int $role = null): App
    {
        return $this->boot([], $role, null, function (TestSite $site): void {
            $site->configure(['access' => ['mode' => 'public', 'loginPath' => '/login']]);
            $site->write('site/content/pages/about/a.png', base64_decode(
                'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII='
            ));
            $site->write('site/content/pages/quiet/page.txt', "Title: Quiet\nStatus: draft\n---\n");
            $site->write('site/actions/hello.php', '<?php return ["path" => "/hello", "methods" => ["GET", "POST"], '
                . '"handler" => fn ($ctx) => $ctx->json(["hi" => true])];');
        });
    }

    private function multi(): App
    {
        return $this->boot([], null, null, function (TestSite $site): void {
            $site->configure(['languages' => ['cs' => [], 'en' => []]]);
            $site->write('site/content/pages/page.en.txt', "Title: Home EN\n---\n");
            $site->write('site/content/pages/about/page.en.txt', "Title: About EN\n---\n");
            $site->write('site/content/pages/blog/page.en.txt', "Title: Blog EN\nSlug: news\n---\n");
            $site->write('site/content/pages/blog/post/page.en.txt', "Title: Post EN\n---\n");
        });
    }

    /** A raw request path, as the web server passes it (`//x` stays a path). */
    private function raw(App $app, string $path, string $query = '', string $method = 'GET'): ResponseInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest($method, 'http://localhost/');
        return $app->handle($request->withUri(new Uri('http', 'localhost', null, $path, $query)));
    }

    /** @return array{int, string} */
    private function hop(App $app, string $path, string $query = '', string $method = 'GET'): array
    {
        $res = $this->raw($app, $path, $query, $method);
        return [$res->getStatusCode(), $res->getHeaderLine('Location')];
    }

    // ── Single language ──────────────────────────────────────────────────

    public function testNonCanonicalFormsRedirectOnceKeepingTheQuery(): void
    {
        $app = $this->single();
        self::assertSame([301, '/about'], $this->hop($app, '/about/'));
        self::assertSame([301, '/about?x=1&y=2'], $this->hop($this->reboot(null), '/ABOUT', 'x=1&y=2'));
        self::assertSame([301, '/blog/post'], $this->hop($this->reboot(null), '/Blog/POST/'));
        self::assertSame([301, '/blog/post'], $this->hop($this->reboot(null), '//blog//post//'));
        self::assertSame([301, '/about'], $this->hop($this->reboot(null), '//about'));
        self::assertSame([301, '/'], $this->hop($this->reboot(null), '//'));
        self::assertSame([301, '/about'], $this->hop($this->reboot(null), '/about/', '', 'HEAD'));
    }

    public function testCanonicalUrlsAnswerDirectly(): void
    {
        $app = $this->single();
        self::assertSame([200, ''], $this->hop($app, '/'));
        self::assertSame([200, ''], $this->hop($this->reboot(null), '/', 'utm=1'));
        $res = $this->raw($this->reboot(null), '/blog/post');
        self::assertSame(200, $res->getStatusCode());
        self::assertStringContainsString('<h1>Post</h1>', (string) $res->getBody());
    }

    public function testMissingAndHiddenPagesAreNotRedirected(): void
    {
        $app = $this->single();
        self::assertSame(404, $this->raw($app, '/nope/')->getStatusCode());
        self::assertSame(404, $this->raw($this->reboot(null), '/Quiet/')->getStatusCode(), 'a draft never leaks its URL');
        // Suffixes are no aliases: 404, not a redirect.
        self::assertSame(404, $this->raw($this->reboot(null), '/about.html')->getStatusCode());
        self::assertSame(404, $this->raw($this->reboot(null), '/index.php')->getStatusCode());
        self::assertSame(404, $this->raw($this->reboot(null), '/about/index.php')->getStatusCode());
    }

    public function testPreviewOfAHiddenPageIsRedirectedForEditors(): void
    {
        $app = $this->single(Role::EDITOR);
        self::assertSame([301, '/quiet'], $this->hop($app, '/quiet/'));
    }

    public function testNonGetRequestsAreNeverRedirected(): void
    {
        $app = $this->single();
        self::assertNotSame(301, $this->raw($app, '/about/', '', 'POST')->getStatusCode());
        self::assertNotSame(301, $this->raw($this->reboot(null), '/hello/', '', 'POST')->getStatusCode());
    }

    public function testMediaAdminActionsAndLoginAreLeftAlone(): void
    {
        $app = $this->single(Role::ADMIN);
        self::assertSame(200, $this->raw($app, '/media/about/a.png')->getStatusCode());
        self::assertSame([404, ''], $this->hop($this->reboot(), '/MEDIA/about/a.png'), 'no page there, no redirect');
        self::assertSame(200, $this->raw($this->reboot(), '/admin/')->getStatusCode());
        self::assertSame(200, $this->raw($this->reboot(), '/admin/pages')->getStatusCode());
        self::assertSame([200, ''], $this->hop($this->reboot(null), '/hello'));
        self::assertSame([404, ''], $this->hop($this->reboot(null), '/hello/'), 'action paths are exact');
        self::assertSame(200, $this->raw($this->reboot(null), '/login')->getStatusCode());
        self::assertNotSame(301, $this->raw($this->reboot(null), '/login/')->getStatusCode());
    }

    public function testPluginPublicRoutesAreLeftAlone(): void
    {
        $app = $this->boot(['seo' => []], null);
        self::assertSame([200, ''], $this->hop($app, '/robots.txt'));
        self::assertSame([200, ''], $this->hop($this->reboot(null), '/sitemap.xml'));
        self::assertSame([200, ''], $this->hop($this->reboot(null), '/llms.txt'));
        self::assertSame([200, ''], $this->hop($this->reboot(null), '/about.md'));
        self::assertSame([404, ''], $this->hop($this->reboot(null), '/robots.txt/'), 'no page there, no redirect');
    }

    // ── Multilingual ─────────────────────────────────────────────────────

    public function testLanguagePrefixAndTranslatedSlugsInOneHop(): void
    {
        $app = $this->multi();
        self::assertSame([200, ''], $this->hop($app, '/en/news/post'));
        self::assertSame([301, '/en/news/post?a=1'], $this->hop($this->reboot(null), '/EN/Blog/Post/', 'a=1'));
        self::assertSame([301, '/en/news/post'], $this->hop($this->reboot(null), '/en/NEWS/post'));
        self::assertSame([301, '/en/about'], $this->hop($this->reboot(null), '/en/About/'));
        self::assertSame([301, '/en/about'], $this->hop($this->reboot(null), '//en//about'));
        self::assertSame([301, '/en'], $this->hop($this->reboot(null), '/en/'));
        self::assertSame([301, '/en'], $this->hop($this->reboot(null), '/EN'));
        self::assertSame([200, ''], $this->hop($this->reboot(null), '/en'));
    }

    public function testDefaultLanguageHasNoPrefix(): void
    {
        $app = $this->multi();
        self::assertSame([200, ''], $this->hop($app, '/'));
        self::assertSame([301, '/blog/post'], $this->hop($this->reboot(null), '/BLOG/post/'));
        self::assertSame([404, ''], $this->hop($this->reboot(null), '/news'), 'a translated slug is not a default-language URL');
        self::assertSame([404, ''], $this->hop($this->reboot(null), '/en/media/about/x.png'));
    }
}
