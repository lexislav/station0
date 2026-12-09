<?php

declare(strict_types=1);

namespace Station0\Tests\Admin;

use PHPUnit\Framework\TestCase;
use Slim\App;
use Station0\Tests\Plugin\BootsApp;
use Station0\Tests\Plugin\TestSite;

/** Stream order from the stream definition (read-only in the admin), drag only in custom mode, child_pages(order: …). */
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

    private function setBlogOrder(string $mode): void
    {
        $this->site->write('site/content/pages/blog/page.txt',
            "Title: Blog\nStatus: published\nAllowedChildTemplates: page\nChildOrder: {$mode}\n---\nBlog\n");
    }

    /** The order mode's list in the stream panel, up to its </ul>. */
    private function recordList(App $app): string
    {
        $html = (string) $this->get($app, '/admin/pages?view=streams&stream=%2Fblog')->getBody();
        $list = substr($html, (int) strpos($html, 'class="stream-records-list'));
        return substr($list, 0, (int) strpos($list, '</ul>'));
    }

    public function testStreamPanelShowsTheModeReadOnlyAndNoHandlesOutsideCustom(): void
    {
        $app  = $this->app();
        $html = (string) $this->get($app, '/admin/pages?view=streams&stream=%2Fblog')->getBody();
        // The mode comes from the stream definition: shown, not switchable.
        self::assertMatchesRegularExpression('/<div class="stream-order"[^>]*>.*?Newest first/s', $html);
        self::assertStringNotContainsString('/pages/child-order', $html);
        self::assertStringNotContainsString('name="mode"', $html);
        self::assertStringContainsString('data-order="date-desc"', $html);
        self::assertStringNotContainsString('drag-handle', $this->recordList($app));
        self::assertSame(['newer', 'post'], $this->records($app));
    }

    public function testDateStreamOffersALocalDirectionToggle(): void
    {
        $app = $this->boot([], prepare: function (TestSite $site): void {
            $site->write('site/content/pages/blog/page.txt', "Title: Blog\nStatus: published\nAllowedChildTemplates: page\n---\nBlog\n");
            $site->write('site/content/pages/blog/post/page.txt', "Title: Post\nStatus: published\nPublishedAt: 2026-01-01\n---\nPost\n");
            foreach (['newer' => "Ahoy\nPublishedAt: 2026-05-01", 'undated' => 'Zed'] as $slug => $meta) {
                @mkdir($site->dir . "/site/content/pages/blog/{$slug}", 0775, true);
                $site->write("site/content/pages/blog/{$slug}/page.txt", "Title: {$meta}\nStatus: published\n---\nx\n");
            }
            // No Updated: and an old mtime ⇒ no date at all for `undated`.
            touch($site->dir . '/site/content/pages/blog/undated/page.txt', 0);
        });
        $html = (string) $this->get($app, '/admin/pages?view=streams&stream=%2Fblog')->getBody();

        self::assertStringContainsString('class="filter-pills stream-direction"', $html);
        self::assertMatchesRegularExpression('/<button type="button" class="active" aria-pressed="true" data-dir="defined">Newest first</', $html);
        self::assertMatchesRegularExpression('/data-dir="reversed">Oldest first</', $html);
        self::assertStringNotContainsString('/pages/child-order', $html, 'nothing is stored');

        // Defined order: newer, post, undated(mtime 0 = oldest). Reversed (date-asc): the
        // mtime fallback makes `undated` the oldest dated page ⇒ first.
        preg_match_all('/<li data-slug="([^"]+)"[^>]*data-rank="(\d+)" data-rank-reversed="(\d+)"/', $html, $m, PREG_SET_ORDER);
        $ranks = [];
        foreach ($m as [, $slug, $rank, $rev]) {
            $ranks[$slug] = [(int) $rank, (int) $rev];
        }
        self::assertSame(['newer' => [0, 2], 'post' => [1, 1], 'undated' => [2, 0]], $ranks);
    }

    public function testCustomStreamHasNoDirectionToggle(): void
    {
        $this->app();
        $this->setBlogOrder('custom');
        $html = (string) $this->get($this->reboot(), '/admin/pages?view=streams&stream=%2Fblog')->getBody();
        self::assertStringNotContainsString('class="filter-pills stream-direction"', $html);
        self::assertStringNotContainsString('data-rank=', $html);
    }

    public function testStreamDefinitionSetsTheMode(): void
    {
        $app = $this->app();
        $this->setBlogOrder('title-desc');
        $app = $this->reboot();
        self::assertSame(['post', 'newer'], $this->records($app));
        self::assertStringNotContainsString('drag-handle', $this->recordList($app));

        $this->setBlogOrder('custom');
        $app = $this->reboot();
        self::assertStringContainsString('drag-handle', $this->recordList($app));
        // No Sort: yet ⇒ title order (Ahoy, Post).
        self::assertSame(['newer', 'post'], $this->records($app));
    }

    public function testTheSwitchEndpointIsGone(): void
    {
        $res = $this->post($this->app(), '/admin/pages/child-order', ['parent' => '/blog', 'mode' => 'custom'], '/admin/pages');
        self::assertNotSame(303, $res->getStatusCode());
        self::assertStringNotContainsString('ChildOrder', $this->blogFile());
    }

    public function testReorderIsRefusedOutsideCustom(): void
    {
        $app = $this->app();
        $res = $this->post($app, '/admin/pages/reorder', ['parent' => '/blog', 'order' => ['post', 'newer']], '/admin/pages');
        self::assertSame(409, $res->getStatusCode());
        self::assertStringNotContainsString('Sort:', (string) file_get_contents($this->site->dir . '/site/content/pages/blog/post/page.txt'));

        $this->setBlogOrder('custom');
        $app = $this->reboot();
        $res = $this->post($app, '/admin/pages/reorder', ['parent' => '/blog', 'order' => ['post', 'newer']], '/admin/pages');
        self::assertSame(200, $res->getStatusCode());
        self::assertSame(['post', 'newer'], $this->records($app));
        self::assertStringContainsString('Sort: 10', (string) file_get_contents($this->site->dir . '/site/content/pages/blog/post/page.txt'));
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
