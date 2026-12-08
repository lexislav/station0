<?php

declare(strict_types=1);

namespace Station0\Tests\Admin;

use PHPUnit\Framework\TestCase;
use Slim\App;
use Station0\Tests\Plugin\BootsApp;
use Station0\Tests\Plugin\TestSite;

/** Stream order switch, drag only in custom mode, child_pages(order: …). */
final class ChildOrderAppTest extends TestCase
{
    use BootsApp;

    private function app(string $template = '<h1>{{ page.title }}</h1>{{ content|raw }}'): App
    {
        return $this->boot([], pageTemplate: $template, prepare: function (TestSite $site): void {
            $site->write('site/content/pages/blog/page.txt', "Title: Blog\nStatus: published\nAllowedChildTemplates: page\n---\nBlog\n");
            $site->write('site/content/pages/blog/post/page.txt', "Title: Post\nStatus: published\nPublishedAt: 2026-01-01\n---\nPost\n");
            @mkdir($site->dir . '/site/content/pages/blog/newer', 0775, true);
            $site->write('site/content/pages/blog/newer/page.txt', "Title: Ahoy\nStatus: published\nPublishedAt: 2026-05-01\n---\nNewer\n");
        });
    }

    private function blogFile(): string
    {
        return (string) file_get_contents($this->site->dir . '/site/content/pages/blog/page.txt');
    }

    /** Slugs of the records in the streams view, in order. */
    private function records(App $app): array
    {
        $html = (string) $this->get($app, '/admin/pages?view=streams&stream=%2Fblog')->getBody();
        $list = substr($html, (int) strpos($html, 'class="stream-records-list'));
        preg_match_all('/<li data-slug="([^"]+)"/', $list, $m);
        return $m[1];
    }

    public function testStreamPanelShowsTheSwitchAndNoHandlesOutsideCustom(): void
    {
        $app  = $this->app();
        $html = (string) $this->get($app, '/admin/pages?view=streams&stream=%2Fblog')->getBody();
        self::assertStringContainsString('class="filter-pills stream-order"', $html);
        self::assertMatchesRegularExpression('/value="date-desc"\s+class="active" aria-pressed="true"/', $html);
        self::assertStringContainsString('data-order="date-desc"', $html);
        $list = substr($html, (int) strpos($html, 'class="stream-records-list'));
        $list = substr($list, 0, (int) strpos($list, '</ul>'));
        self::assertStringNotContainsString('drag-handle', $list);
        self::assertSame(['newer', 'post'], $this->records($app));
    }

    public function testSwitchStoresTheModeAndSeedsSortForCustom(): void
    {
        $app = $this->app();
        $res = $this->post($app, '/admin/pages/child-order', ['parent' => '/blog', 'mode' => 'title-desc'], '/admin/pages');
        self::assertSame(303, $res->getStatusCode());
        self::assertSame('/admin/pages?view=streams&stream=%2Fblog', $res->getHeaderLine('Location'));
        self::assertStringContainsString('ChildOrder: title-desc', $this->blogFile());
        self::assertSame(['post', 'newer'], $this->records($app));

        $res = $this->post($app, '/admin/pages/child-order', ['parent' => '/blog', 'mode' => 'custom', 'return' => '/admin/groups/x'],
            '/admin/pages', ['Accept' => 'application/json']);
        self::assertSame(200, $res->getStatusCode());
        self::assertSame(['ok' => true, 'mode' => 'custom'], json_decode((string) $res->getBody(), true));
        self::assertSame(['post', 'newer'], $this->records($app), 'nothing jumps');
        self::assertStringContainsString('Sort: 10', (string) file_get_contents($this->site->dir . '/site/content/pages/blog/post/page.txt'));

        $html = (string) $this->get($app, '/admin/pages?view=streams&stream=%2Fblog')->getBody();
        $list = substr($html, (int) strpos($html, 'class="stream-records-list'));
        self::assertStringContainsString('drag-handle', substr($list, 0, (int) strpos($list, '</ul>')));
    }

    public function testBadInputIsRefused(): void
    {
        $app  = $this->app();
        $json = ['Accept' => 'application/json'];
        self::assertSame(422, $this->post($app, '/admin/pages/child-order', ['parent' => '/blog', 'mode' => 'random'], '/admin/pages', $json)->getStatusCode());
        self::assertSame(404, $this->post($app, '/admin/pages/child-order', ['parent' => '/nope', 'mode' => 'custom'], '/admin/pages', $json)->getStatusCode());
        // An external `return` is ignored.
        $res = $this->post($app, '/admin/pages/child-order', ['parent' => '/blog', 'mode' => 'date-asc', 'return' => '//evil.example/'], '/admin/pages');
        self::assertSame('/admin/pages?view=streams&stream=%2Fblog', $res->getHeaderLine('Location'));
    }

    public function testReorderIsRefusedOutsideCustom(): void
    {
        $app = $this->app();
        $res = $this->post($app, '/admin/pages/reorder', ['parent' => '/blog', 'order' => ['post', 'newer']], '/admin/pages');
        self::assertSame(409, $res->getStatusCode());
        self::assertStringNotContainsString('Sort:', (string) file_get_contents($this->site->dir . '/site/content/pages/blog/post/page.txt'));

        $this->post($app, '/admin/pages/child-order', ['parent' => '/blog', 'mode' => 'custom'], '/admin/pages');
        $res = $this->post($app, '/admin/pages/reorder', ['parent' => '/blog', 'order' => ['post', 'newer']], '/admin/pages');
        self::assertSame(200, $res->getStatusCode());
        self::assertSame(['post', 'newer'], $this->records($app));
    }

    public function testStreamParamIsAScriptSafeJsonString(): void
    {
        $html = (string) $this->get($this->app(), '/admin/pages?view=streams&stream=' . rawurlencode('/blog</script><b>'))->getBody();
        self::assertStringContainsString('const target = "\\/blog\\u003C\\/script\\u003E\\u003Cb\\u003E";', $html);
        $html = (string) $this->get($this->app(), '/admin/pages?view=streams&stream=%2Fblog')->getBody();
        self::assertStringContainsString('const target = "\\/blog";', $html);
    }

    public function testTreeListsCarryTheirOrder(): void
    {
        $html = (string) $this->get($this->app(), '/admin/pages')->getBody();
        self::assertStringContainsString('<ul class="page-tree" data-parent="/" data-order="custom">', $html);
    }

    public function testChildPagesFollowTheParentAndTakeAnOverride(): void
    {
        $tpl = '{% for p in child_pages("/blog") %}[{{ p.slug }}]{% endfor %}|'
            . '{% for p in child_pages("/blog", order: "title-desc") %}[{{ p.slug }}]{% endfor %}|'
            . '{% for p in child_pages("/blog", false, false, "date-asc") %}[{{ p.slug }}]{% endfor %}|'
            . '{% for p in nav_pages("/blog", order: "title-asc") %}[{{ p.slug }}]{% endfor %}';
        $body = (string) $this->get($this->app($tpl), '/about')->getBody();
        self::assertSame('[newer][post]|[post][newer]|[post][newer]|[newer][post]', $body);
    }
}
