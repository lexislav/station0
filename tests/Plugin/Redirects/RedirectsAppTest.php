<?php

declare(strict_types=1);

namespace Station0\Tests\Plugin\Redirects;

use Delight\Auth\Role;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\App;
use Station0\Plugin\Plugins;
use Station0\Plugin\Redirects\AdminController;
use Station0\Plugin\Redirects\ForceMiddleware;
use Station0\Plugin\Redirects\Log;
use Station0\Plugin\Redirects\Plugin;
use Station0\Plugin\Redirects\Redirector;
use Station0\Plugin\Redirects\Rules;
use Station0\Plugin\Redirects\Store;
use Station0\Support\AfterResponse;
use Station0\Tests\Plugin\BootsApp;
use Station0\Tests\Plugin\TestSite;

/** The bundled `redirects` plugin in the full app (see BootsApp). */
final class RedirectsAppTest extends TestCase
{
    use BootsApp {
        get as private respond;
    }
    use \Station0\Tests\Support\DamagesSqlite;

    private const BROWSER = ['User-Agent' => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Safari/605.1.15',
        'Accept-Language' => 'cs-CZ,cs;q=0.9'];

    /** A person's request (unless $headers say otherwise) with what runs after its response (the 404 log, hit counts). */
    private function get(App $app, string $path, array $headers = []): ResponseInterface
    {
        $response = $this->respond($app, $path, $headers + self::BROWSER);
        $app->getContainer()->get(AfterResponse::class)->run();
        return $response;
    }

    private const RULES = <<<'YAML'
        - from: /old-page
          to: /new-page
        - from: /blog/{year}/{slug}
          to: /articles/{slug}
        - from: ^/p/(\d+)$
          type: regex
          to: /products/$1
          status: 302
        - from: /discontinued
          status: 410
        - from: /about
          to: /shadowed-by-the-page
        YAML;

    private function app(?string $rules = self::RULES, array $options = [], ?int $role = Role::ADMIN): App
    {
        return $this->boot(['redirects' => $options], $role, null, function (TestSite $site) use ($rules) {
            $site->write('site/content/pages/about/photo.jpg', 'jpg');
            if ($rules !== null) {
                $site->write('site/content/_redirects.yaml', $rules);
            }
        });
    }

    /** Layers in the app's middleware stack (Slim keeps them as a chain of handlers). */
    private static function middlewareCount(App $app): int
    {
        $dispatcher = (new \ReflectionProperty(App::class, 'middlewareDispatcher'))->getValue($app);
        $layer = (new \ReflectionProperty($dispatcher, 'tip'))->getValue($dispatcher);
        $count = 0;
        while (is_object($layer) && (new \ReflectionObject($layer))->hasProperty('next')) {
            $count++;
            $layer = (new \ReflectionProperty($layer, 'next'))->getValue($layer);
        }
        return $count;
    }

    public function testDisabledPluginLeavesNoTrace(): void
    {
        $off = $this->boot([], Role::ADMIN, null, fn (TestSite $s) => $s->write('site/content/_redirects.yaml', self::RULES));
        $container = $off->getContainer();
        foreach ([Store::class, Log::class, Redirector::class, ForceMiddleware::class] as $id) {
            self::assertNotContains($id, $container->getKnownEntryNames());
        }
        self::assertSame(404, $this->get($off, '/old-page')->getStatusCode());
        self::assertFileDoesNotExist($this->site->dir . '/writable/cache/redirects.php');
        $baseline = self::middlewareCount($off);

        // Enabled without force rules: the middleware stack is the same.
        $on = $this->app();
        self::assertSame($baseline, self::middlewareCount($on));
        // With a force rule: exactly one more layer.
        $forced = $this->app(self::RULES . "\n- from: /quiet\n  to: /about\n  force: true\n");
        self::assertSame($baseline + 1, self::middlewareCount($forced));
    }

    public function testRulesAnswerTheMissingPaths(): void
    {
        $app = $this->app();

        $res = $this->get($app, '/old-page/?utm=x');
        self::assertSame(301, $res->getStatusCode());
        self::assertSame('/new-page?utm=x', $res->getHeaderLine('Location'));
        self::assertSame('public, max-age=3600', $res->getHeaderLine('Cache-Control'));

        self::assertSame('/articles/hello', $this->get($app, '/blog/2019/hello')->getHeaderLine('Location'));

        $temp = $this->get($app, '/p/42');
        self::assertSame(302, $temp->getStatusCode());
        self::assertSame('no-store', $temp->getHeaderLine('Cache-Control'));

        $gone = $this->get($app, '/discontinued');
        self::assertSame(410, $gone->getStatusCode());
        self::assertSame('not found /discontinued 410', (string) $gone->getBody());

        // A live page wins over a fallback rule from its path.
        self::assertSame(200, $this->get($app, '/about')->getStatusCode());
        self::assertSame(404, $this->get($app, '/nothing-here')->getStatusCode());
    }

    public function testForceRuleBeatsAnExistingPage(): void
    {
        $app = $this->app("- from: /quiet\n  to: /about\n  force: true\n");
        $res = $this->get($app, '/quiet');
        self::assertSame(301, $res->getStatusCode());
        self::assertSame('/about', $res->getHeaderLine('Location'));
        self::assertSame(200, $this->get($app, '/about')->getStatusCode());
    }

    public function testNoRuleRedirectsTheAdminOrThumbs(): void
    {
        // A domain move: every path, force. The admin must stay reachable to undo it (0.60.4).
        $app = $this->app("- from: /{path*}\n  to: https://new.example/{path}\n  force: true\n");
        $res = $this->get($app, '/about');
        self::assertSame(301, $res->getStatusCode());
        self::assertSame('https://new.example/about', $res->getHeaderLine('Location'));
        foreach (['/admin', '/admin/login', '/admin/redirects', '/thumb/1x1/abc/x.jpg'] as $path) {
            self::assertStringNotContainsString('new.example', $this->get($app, $path)->getHeaderLine('Location'), $path);
        }
        self::assertSame(200, $this->get($app, '/admin/redirects')->getStatusCode());
    }

    public function testRenameAndMoveInTheAdminAddSubtreeRules(): void
    {
        $app = $this->app(null);

        $res = $this->post($app, '/admin/pages/about/update', ['title' => 'About', 'slug' => 'about-us', 'template' => 'page'], '/admin/pages/about/edit');
        self::assertSame(302, $res->getStatusCode());
        self::assertSame('/about-us', $this->get($app, '/about')->getHeaderLine('Location'));
        self::assertSame('/about-us/team', $this->get($app, '/about/team')->getHeaderLine('Location'));
        self::assertSame('/media/about-us/photo.jpg', $this->get($app, '/media/about/photo.jpg')->getHeaderLine('Location'));

        $res = $this->post($app, '/admin/pages/reorder', ['parent' => '/blog', 'order' => ['post', 'about-us'], 'moved' => ['from' => '/about-us']], '/admin/pages');
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());

        $rules = $app->getContainer()->get(Store::class)->load()['rules'];
        self::assertSame(['/about/{path*}', '/about-us/{path*}'], array_column($rules, 'from'));
        self::assertSame(['/blog/about-us/{path}', '/blog/about-us/{path}'], array_column($rules, 'to'));
        self::assertSame('Moved in admin by ed@example.com', $rules[1]['note']);
        self::assertSame('/blog/about-us', $this->get($app, '/about')->getHeaderLine('Location'));
        self::assertSame(200, $this->get($app, '/blog/about-us')->getStatusCode());
    }

    public function testAMoveTheEditorDeclinedAddsNoRule(): void
    {
        $app = $this->app(null);

        $res = $this->post($app, '/admin/pages/reorder', ['parent' => '/blog', 'order' => ['post', 'about'], 'moved' => ['from' => '/about'], 'redirect' => '0'], '/admin/pages');
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        self::assertSame([], $app->getContainer()->get(Store::class)->load()['rules']);
        self::assertSame(404, $this->get($app, '/about')->getStatusCode());
        self::assertSame(200, $this->get($app, '/blog/about')->getStatusCode());

        $res = $this->post($app, '/admin/pages/reorder', ['parent' => '/', 'order' => [], 'moved' => ['from' => '/blog/about'], 'redirect' => '1'], '/admin/pages');
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        self::assertSame('/about', $this->get($app, '/blog/about')->getHeaderLine('Location'));
    }

    public function testTheStructureTreeAsksBeforeAMove(): void
    {
        $html = (string) $this->get($this->app(null), '/admin/pages')->getBody();
        self::assertStringContainsString('id="move-redirect-dialog"', $html);
        self::assertStringContainsString('Move without redirect', $html);

        foreach ([['askOnMove' => false], ['auto' => false]] as $options) {
            $html = (string) $this->get($this->app(null, $options), '/admin/pages')->getBody();
            self::assertStringNotContainsString('id="move-redirect-dialog"', $html);
        }
    }

    public function testAutoRulesCanBeTurnedOff(): void
    {
        $app = $this->app(null, ['auto' => false]);
        $this->post($app, '/admin/pages/about/update', ['title' => 'About', 'slug' => 'about-us', 'template' => 'page'], '/admin/pages/about/edit');
        self::assertSame(404, $this->get($app, '/about')->getStatusCode());
    }

    public function testNotFoundLogRecordsAndIgnoresNoise(): void
    {
        $app = $this->app();
        $this->get($app, '/missing?token=1', ['Referer' => 'https://ext.example/a?b=c']);
        $this->get($app, '/missing');
        $this->get($app, '/wp-login.php');
        $this->get($app, '/old-page');   // redirected, not a miss

        $entries = $app->getContainer()->get(Log::class)->entries();
        self::assertSame([['/missing', 2, 'https://ext.example/']], array_map(fn ($e) => [$e['path'], $e['hits'], $e['referrer']], $entries));

        $html = (string) $this->get($this->reboot(), '/admin/redirects/404')->getBody();
        self::assertStringContainsString('<code>/missing</code>', $html);
        self::assertStringContainsString('/admin/redirects?from=%2Fmissing', $html);

        $off = $this->app(null, ['log404' => false]);
        $this->get($off, '/missing');
        self::assertSame([], $off->getContainer()->get(Log::class)->entries());
    }

    public function testDashboardWidgetShowsTheMissTrend(): void
    {
        $empty = (string) $this->get($this->app(), '/admin/dashboard/box/redirects/404-trend')->getBody();
        self::assertStringContainsString('No misses in the last 14 days.', $empty);

        $app = $this->app();
        $this->get($app, '/missing');
        $this->get($app, '/missing');
        $this->get($app, '/gone');
        $html = (string) $this->get($this->reboot(), '/admin')->getBody();
        self::assertStringContainsString('id="widget-redirects-404-trend"', $html);
        $html = (string) $this->get($this->reboot(), '/admin/dashboard/box/redirects/404-trend')->getBody();
        self::assertStringContainsString('<span class="r404-widget-big">3</span> misses by people in 14 days', $html);
        self::assertStringContainsString('still open: 3', $html);
        self::assertStringContainsString('href="/admin/redirects/404"', $html);

        // Editors see it; with log404 off there is no widget.
        self::assertStringContainsString('widget-redirects-404-trend', (string) $this->get($this->app(null, [], Role::EDITOR), '/admin')->getBody());
        self::assertStringNotContainsString('widget-redirects', (string) $this->get($this->app(null, ['log404' => false]), '/admin')->getBody());
    }

    private const GOOGLE  = ['User-Agent' => 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)', 'Accept-Language' => ''];
    private const SCANNER = ['User-Agent' => 'python-requests/2.32.3', 'Accept-Language' => ''];

    /** The log opens on the misses of people and says what it leaves out. */
    public function testTheLogTellsBotsFromPeople(): void
    {
        $app = $this->app(null);
        foreach ([['/old-offer', self::BROWSER], ['/old-offer', self::GOOGLE], ['/old-offer', self::GOOGLE], ['/old-offer', self::SCANNER],
            ['/index-of/a', self::SCANNER], ['/index-of/b', self::SCANNER], ['/index-of/c', self::SCANNER], ['/archive', self::GOOGLE]] as [$path, $headers]) {
            $this->get($app, $path, $headers);
        }
        $page = fn (string $query = ''): string => (string) $this->get($this->reboot(), '/admin/redirects/404' . $query)->getBody();
        $rows = function (string $html): array {
            preg_match_all('~<td class="r404-path"><code>([^<]+)</code>.*?</td>\s*<td>(\d+)~s', $html, $m);
            ksort($m[1]);
            return array_combine($m[1], array_map('intval', $m[2]));
        };

        $people = $page();
        self::assertSame(['/old-offer' => 1], $rows($people));
        self::assertMatchesRegularExpression('~aria-current="true" class="active">People <span class="r404-kind-n">1</span>~', $people);
        foreach (['Search engines' => 2, 'Bots' => 4, 'All' => 5] as $label => $n) {
            self::assertMatchesRegularExpression("~{$label} <span class=\"r404-kind-n\">{$n}</span>~", $people);
        }
        self::assertMatchesRegularExpression('~id="log-others">Not shown: 4 paths only bots or search engines asked for\. <a href="[^"]*kind=all">Show all~', $people);
        self::assertStringNotContainsString('<code>/index-of/…</code>', $people, 'folders follow the filter');
        self::assertStringContainsString('people, still open: 1', $people);
        self::assertStringContainsString('</i>search engines: 3</span>', $people);
        self::assertStringContainsString('</i>bots: 4</span>', $people);
        self::assertStringContainsString('class="ch-bar r404-bots"', $people);

        self::assertSame(['/old-offer' => 2, '/archive' => 1], $rows($page('?kind=engines')));
        $bots = $page('?kind=bots&sort=path&dir=asc');
        self::assertSame(['/index-of/a' => 1, '/index-of/b' => 1, '/index-of/c' => 1, '/old-offer' => 1], $rows($bots));
        self::assertStringContainsString('<code>/index-of/…</code>', $bots);
        self::assertStringNotContainsString('id="log-others"', $bots);
        self::assertStringContainsString('people 1 · search engines 2 · bots 1', $page('?kind=all'));
        self::assertSame(['/old-offer' => 1], $rows($page('?kind=nonsense')));

        // The filter stays: other links, the form, the rule form's way back, bulk actions, the CSV.
        self::assertStringContainsString('q=%2Findex-of%2F&amp;kind=bots', $bots);
        self::assertStringContainsString('<input type="hidden" name="kind" value="bots">', $bots);
        self::assertStringContainsString('name="back" value="sort=path&amp;dir=asc&amp;kind=bots"', $bots);
        $res = $this->post($this->reboot(), '/admin/redirects/rules', ['from' => '/archive', 'to' => '/about', 'status' => '301', 'back' => 'kind=engines'], '/admin/redirects');
        self::assertSame('/admin/redirects/404?kind=engines', $res->getHeaderLine('Location'));
        $res = $this->post($this->reboot(), '/admin/redirects/404/ignore', ['paths' => ['/index-of/a'], 'back' => 'kind=bots'], '/admin/redirects');
        self::assertSame('/admin/redirects/404?kind=bots', $res->getHeaderLine('Location'));
        self::assertSame(['/index-of/a' => 1], $rows($page('?ignored=1')), 'the ignored view shows every kind');

        $export = $this->get($this->reboot(), '/admin/redirects/404/export?kind=bots&sort=path&dir=asc');
        self::assertStringContainsString('404-bots-' . date('Y-m-d') . '.csv', $export->getHeaderLine('Content-Disposition'));
        $lines = array_map(fn (string $l) => str_getcsv($l, escape: ''), array_filter(explode("\n", trim((string) $export->getBody()))));
        self::assertSame([['path', 'hits', 'people', 'engines', 'bots'], ['/index-of/b', '1', '0', '0', '1'], ['/index-of/c', '1', '0', '0', '1'], ['/old-offer', '1', '1', '2', '1']],
            array_map(fn (array $l) => [$l[0], $l[1], $l[7], $l[8], $l[9]], $lines));
        self::assertStringNotContainsString('/index-of', (string) $this->get($this->reboot(), '/admin/redirects/404/export')->getBody());
    }

    /** Misses 0.64 stored with the address as its own referrer: the widget, seen first, already counts them as bots. */
    public function testOldSelfReferredMissesAreBotsInTheWidgetAndTheLog(): void
    {
        $app = $this->app(null);
        foreach (['/guess', '/guess', '/lost'] as $path) {
            $this->get($app, $path);
        }
        $pdo = new \PDO('sqlite:' . $this->site->dir . '/writable/redirects.sqlite');
        $pdo->exec("INSERT INTO station0_404_refs VALUES ('/guess', 'http://localhost/guess', 1, 2, '" . date('c') . "')");
        $widget = (string) $this->get($this->reboot(), '/admin/dashboard/box/redirects/404-trend')->getBody();
        self::assertMatchesRegularExpression('~>1</span> misses by people in 14 days~', $widget);
        self::assertStringContainsString('Not counted: bots 2', $widget);
        $html = (string) $this->get($this->reboot(), '/admin/redirects/404')->getBody();
        self::assertStringContainsString('people, still open: 1', $html);
        self::assertStringNotContainsString('<code>/guess</code>', $html);

        // A file that can't be written keeps the widget.
        $pdo->exec("INSERT INTO station0_404_refs VALUES ('/lost', 'http://localhost/lost', 1, 1, '" . date('c') . "');
            CREATE TRIGGER t BEFORE DELETE ON station0_404_refs BEGIN SELECT RAISE(ABORT, 'no'); END");
        self::assertMatchesRegularExpression('~>1</span> misses by people in 14 days~', (string) $this->get($this->reboot(), '/admin/dashboard/box/redirects/404-trend')->getBody());
    }

    /** Only bots came: the empty log and the widget say so. */
    public function testAnEmptyPeopleViewPointsToTheRest(): void
    {
        $app = $this->app(null);
        $this->get($app, '/backup', self::SCANNER);
        $this->get($app, '/old', self::BROWSER + []);
        $app->getContainer()->get(Log::class)->forget('/old');
        $html = (string) $this->get($this->reboot(), '/admin/redirects/404')->getBody();
        self::assertStringContainsString('No person was looking for a missing page.', $html);
        self::assertStringContainsString('Not shown: 1 paths', $html);
        self::assertStringNotContainsString('No misses recorded.', $html);
        self::assertStringContainsString('No misses here with this filter.', (string) $this->get($this->reboot(), '/admin/redirects/404?q=back')->getBody());

        $app = $this->app(null);
        $this->get($app, '/backup', self::SCANNER);
        $this->get($app, '/offer', self::GOOGLE);
        $widget = (string) $this->get($this->reboot(), '/admin/dashboard/box/redirects/404-trend')->getBody();
        self::assertStringContainsString('No misses by people in the last 14 days.', $widget);
        self::assertStringContainsString('Not counted: bots 1 · search engines 1', $widget);
    }

    public function testNotFoundLogFiltersSuggestsAndResolves(): void
    {
        $app = $this->app();
        foreach (['/old/post', '/old/post', '/abuot', '/blog/gone/very/deep', '/nothing-like-it', '/noise-1', '/noise-2'] as $path) {
            $this->get($app, $path);
        }
        $log = $app->getContainer()->get(Log::class);
        self::assertCount(6, $log->entries());

        $html = (string) $this->get($this->reboot(), '/admin/redirects/404')->getBody();
        self::assertStringContainsString('<code>/blog/post</code>', $html);
        self::assertStringContainsString('page with the same name', $html);
        self::assertStringContainsString('<code>/about</code>', $html);
        self::assertStringContainsString('nearest live parent', $html);
        self::assertStringContainsString('sort=path&amp;dir=asc', $html);
        self::assertStringContainsString('6 paths', $html);

        $filtered = (string) $this->get($this->reboot(), '/admin/redirects/404?q=noise&sort=path&dir=desc')->getBody();
        self::assertStringContainsString('2 paths', $filtered);
        self::assertLessThan(strpos($filtered, '<code>/noise-1</code>'), strpos($filtered, '<code>/noise-2</code>'));

        // One-click redirect to the suggestion returns to the filtered log.
        $res = $this->post($this->reboot(), '/admin/redirects/rules', ['from' => '/old/post', 'to' => '/blog/post', 'status' => '301', 'back' => 'q=old'], '/admin/redirects');
        self::assertSame(303, $res->getStatusCode());
        self::assertSame('/admin/redirects/404?q=old', $res->getHeaderLine('Location'));

        // Bulk ignore, preserving the filter.
        $res = $this->post($this->reboot(), '/admin/redirects/404/ignore', ['paths' => ['/noise-1', '/noise-2'], 'back' => 'q=noise&evil=1'], '/admin/redirects');
        self::assertSame('/admin/redirects/404?q=noise', $res->getHeaderLine('Location'));

        // A page created at a logged path answers it: dropped as well.
        $this->site->write('site/content/pages/nothing-like-it/page.txt', "Title: Now it exists\nStatus: published\n---\n");
        $html = (string) $this->get($this->reboot(), '/admin/redirects/404')->getBody();
        self::assertStringContainsString('now answered by a redirect or a page: 2', $html);
        self::assertStringNotContainsString('<code>/old/post</code>', $html);
        self::assertStringNotContainsString('<code>/noise-1</code>', $html);
        self::assertSame(['/abuot', '/blog/gone/very/deep'], array_column($this->reboot()->getContainer()->get(Log::class)->search(['sort' => 'path', 'dir' => 'asc'])['entries'], 'path'));
        self::assertSame(2, $log->search(['ignored' => true])['total']);
    }

    /** The file waits for its repair: the log can still be read, and what would write says so. */
    public function testTheLogWhileItsFileIsNotWrittenTo(): void
    {
        $app = $this->app();
        foreach (['/gone-1', '/nothing-like-it'] as $path) {
            $this->get($app, $path);
        }
        $this->site->write('site/content/pages/nothing-like-it/page.txt', "Title: Now it exists\nStatus: published\n---\n");
        self::putOff($this->site->dir . '/writable/' . Log::FILE, ['next' => time() + 3600, 'halted' => true, 'failed' => true]);

        $res = $this->get($this->reboot(), '/admin/redirects/404');
        self::assertSame(200, $res->getStatusCode());
        self::assertStringContainsString('/gone-1', (string) $res->getBody());
        self::assertStringNotContainsString('id="log-on-hold"', (string) $res->getBody());
        self::assertSame(200, $this->get($this->reboot(), '/admin/redirects/404/export')->getStatusCode());

        $res = $this->post($this->reboot(), '/admin/redirects/404/ignore', ['path' => '/gone-1', 'back' => 'q=gone'], '/admin/redirects');
        self::assertSame('/admin/redirects/404?q=gone&onhold=1', $res->getHeaderLine('Location'));
        $res = $this->post($this->reboot(), '/admin/redirects/404/clear', [], '/admin/redirects');
        self::assertSame('/admin/redirects/404?onhold=1', $res->getHeaderLine('Location'));
        $html = (string) $this->get($this->reboot(), '/admin/redirects/404?onhold=1')->getBody();
        self::assertStringContainsString('id="log-on-hold"', $html);
        self::assertStringContainsString('/gone-1', $html);
    }

    public function testNotFoundInsightsExportAndBulkRedirect(): void
    {
        $app = $this->app(null);
        $this->get($app, 'http://site.test/broken-link', ['Referer' => 'http://site.test/about']);
        $this->get($app, 'http://site.test/broken-link', ['Referer' => 'https://ext.example/post']);
        foreach (['/legacy/a', '/legacy/b', '/legacy/c'] as $path) {
            $this->get($app, $path);
        }
        $this->get($app, '/odd', ['Referer' => '=HYPERLINK("x")']);

        $html = (string) $this->get($this->reboot(), '/admin/redirects/404')->getBody();
        self::assertStringContainsString('class="s0-chart r404-chart"', $html);
        self::assertStringContainsString('class="r404-spark"', $html);
        self::assertStringContainsString('Linked from your site: 1', $html);
        self::assertStringContainsString('href="/admin/pages/about/edit"', $html, 'an internal referrer links to its page');
        self::assertStringContainsString('<code>/legacy/…</code>', $html);
        self::assertStringContainsString('from=%2Flegacy%2F%7Bpath%2A%7D', $html, 'admins get the pattern rule link');
        self::assertStringContainsString('>new</span>', $html);

        $site = (string) $this->get($this->reboot(), '/admin/redirects/404?ref=@site')->getBody();
        self::assertStringContainsString('1 paths', $site);

        $csv = $this->get($this->reboot(), '/admin/redirects/404/export?q=legacy');
        self::assertSame('text/csv; charset=utf-8', $csv->getHeaderLine('Content-Type'));
        $lines = array_map('str_getcsv', array_filter(explode("\n", (string) $csv->getBody())));
        self::assertSame(['path', 'hits', 'hits_7d', 'first_seen', 'last_seen', 'linked_from_site', 'referrers', 'people', 'engines', 'bots'], $lines[0]);
        self::assertCount(4, $lines);
        $all = (string) $this->get($this->reboot(), '/admin/redirects/404/export')->getBody();
        // A referrer that is no URL is not kept at all (other sites: origin only).
        self::assertStringNotContainsString('HYPERLINK', $all);
        self::assertStringContainsString('/broken-link,2,2,', $all);

        // Bulk redirect: exact rules, the filter kept, counts reported.
        $res = $this->post($this->reboot(), '/admin/redirects/404/redirect',
            ['paths' => ['/legacy/a', '/legacy/b'], 'to' => '/about', 'back' => 'q=legacy'], '/admin/redirects/404');
        self::assertSame('/admin/redirects/404?q=legacy&created=2&failed=0', $res->getHeaderLine('Location'));
        self::assertSame(301, $this->get($this->reboot(), '/legacy/a')->getStatusCode());
        $html = (string) $this->get($this->reboot(), '/admin/redirects/404?q=legacy&created=2&failed=0')->getBody();
        self::assertStringContainsString('Redirects created: 2, skipped: 0', $html);
        self::assertStringNotContainsString('<code>/legacy/a</code>', $html);

        $res = $this->post($this->reboot(), '/admin/redirects/404/redirect', ['paths' => ['/legacy/c'], 'to' => ''], '/admin/redirects/404');
        self::assertStringContainsString('created=0&failed=1', $res->getHeaderLine('Location'));
    }

    /** The path is logged without its trailing slash, the referrer has it. */
    public function testAScannersOwnAddressIsNoLinkFromTheSite(): void
    {
        $app = $this->app(null);
        $this->get($app, 'http://site.test/shop/', ['Referer' => 'http://www.site.test/shop/']);
        $this->get($app, 'http://site.test/swagger.json', ['Referer' => 'http://site.test/']);
        $log = $app->getContainer()->get(Log::class);
        self::assertSame(['/swagger.json'], array_column($log->search(['ref' => '@site'])['entries'], 'path'));

        // Stored by an older version: gone once the log is opened.
        (new \PDO('sqlite:' . $this->site->dir . '/writable/redirects.sqlite'))->exec(
            "INSERT INTO station0_404_refs VALUES ('/shop', 'http://www.site.test/shop/', 1, 3, '2026-12-26T00:00:00+00:00')");
        self::assertSame(2, $log->internalCount());
        self::assertStringContainsString('Linked from your site: 1', (string) $this->get($this->reboot(), '/admin/redirects/404')->getBody());
    }

    public function testIgnoredViewListsTheIgnoreGlobs(): void
    {
        $app = $this->app(null);
        foreach (['/wp-content', '/wp-content/x', '/WP-Admin', '/some-thing', '/foo-bar/baz', '/blog/wp-x'] as $path) {
            $this->get($app, $path);
        }
        $logged = array_column($app->getContainer()->get(Log::class)->entries(), 'path');
        sort($logged);
        self::assertSame(['/blog/wp-x', '/foo-bar/baz', '/some-thing'], $logged);

        $log = (string) $this->get($this->reboot(), '/admin/redirects/404')->getBody();
        self::assertStringNotContainsString('id="ignore-globs"', $log);

        $html = (string) $this->get($this->reboot(), '/admin/redirects/404?ignored=1')->getBody();
        self::assertStringContainsString('id="ignore-globs"', $html);
        self::assertStringContainsString('the default list', $html);
        foreach (Plugin::IGNORE404 as $glob) {
            self::assertStringContainsString('<code>' . $glob . '</code>', $html);
        }
        self::assertStringContainsString('Ignored by hand', $html);

        $this->app(null, ['ignore404' => ['/private/*']]);
        $custom = (string) $this->get($this->reboot(), '/admin/redirects/404?ignored=1')->getBody();
        self::assertStringContainsString('the list set in site/config.php', $custom);
        self::assertStringContainsString('<code>/private/*</code>', $custom);
        self::assertStringNotContainsString('<code>/wp-*</code>', $custom);

        $this->app(null, ['ignore404' => []]);
        $none = (string) $this->get($this->reboot(), '/admin/redirects/404?ignored=1')->getBody();
        self::assertStringContainsString('No patterns: every miss is recorded', $none);
    }

    public function testNotFoundLogWithoutHistoryShowsAnEmptyState(): void
    {
        $app = $this->app(null);
        $this->get($app, '/missing');
        // A row from before the history existed: no daily counts.
        (new \PDO('sqlite:' . $this->site->dir . '/writable/redirects.sqlite'))->exec('DELETE FROM station0_404_daily');
        $html = (string) $this->get($this->reboot(), '/admin/redirects/404')->getBody();
        self::assertStringContainsString('No daily history yet', $html);
        self::assertStringNotContainsString('class="s0-chart r404-chart"', $html);
        self::assertStringNotContainsString('class="r404-spark"', $html);
        self::assertStringContainsString('class="r404-scroll"', $html);
    }

    public function testEditorsSeeClustersWithoutThePatternRuleLink(): void
    {
        $app = $this->app(null, [], Role::EDITOR);
        foreach (['/legacy/a', '/legacy/b', '/legacy/c'] as $path) {
            $this->get($app, $path);
        }
        $html = (string) $this->get($this->reboot(Role::EDITOR), '/admin/redirects/404')->getBody();
        self::assertStringContainsString('<code>/legacy/…</code>', $html);
        self::assertStringContainsString('ask an admin', $html);
        self::assertStringNotContainsString('%7Bpath%2A%7D', $html);
        // Editors may not bulk-create pattern rules.
        $res = $this->post($this->reboot(Role::EDITOR), '/admin/redirects/404/redirect', ['paths' => ['/x/{y}'], 'to' => '/about'], '/admin/redirects/404');
        self::assertStringContainsString('created=0&failed=1', $res->getHeaderLine('Location'));
    }

    public function testAdminListFormAndTest(): void
    {
        $app  = $this->app();
        $html = (string) $this->get($app, '/admin/redirects?test=/blog/2020/x%3Fa%3D1')->getBody();
        self::assertStringContainsString('<code>/old-page</code>', $html);
        self::assertStringContainsString('Shadowed: a live page exists', $html);
        self::assertStringContainsString('<strong>301</strong> → <code>/articles/x?a=1</code>', $html);
        self::assertStringContainsString('data-nav="plugin-redirects"', $html);

        $res = $this->post($app, '/admin/redirects/rules', ['from' => '/x', 'to' => '/x'], '/admin/redirects');
        self::assertSame(422, $res->getStatusCode());
        self::assertStringContainsString('redirect loop', (string) $res->getBody());

        $res = $this->post($app, '/admin/redirects/rules', ['from' => '/legacy/{a*}', 'to' => '/about'], '/admin/redirects');
        self::assertSame(303, $res->getStatusCode());
        self::assertSame('/about', $this->get($app, '/legacy/q/r')->getHeaderLine('Location'));
    }

    public function testRuleListAddButtonSearchAndPaging(): void
    {
        $yaml = '';
        for ($i = 1; $i <= 120; $i++) {
            $yaml .= sprintf("- from: /old-%03d\n  to: /about\n%s", $i, $i % 10 === 0 ? "  note: Tenth rule\n" : '');
        }
        $yaml .= "- from: /gone-for-good\n  status: 410\n";
        $app  = $this->app($yaml);

        // The form is closed; an "Add" button above the list opens it at the top.
        $html = (string) $this->get($app, '/admin/redirects')->getBody();
        self::assertStringNotContainsString('id="rule-form"', $html);
        self::assertMatchesRegularExpression('~href="/admin/redirects\?new=1#rule-form">\+ Add a rule</a>.*<table~s', $html);
        self::assertStringContainsString('121 rules', $html);
        self::assertSame(AdminController::RULES_PER_PAGE, substr_count($html, '<tr id="rule-'));
        self::assertStringContainsString('Page 1 of 3', $html);
        self::assertStringNotContainsString('/old-051', $html);

        $form = (string) $this->get($app, '/admin/redirects?new=1')->getBody();
        self::assertLessThan(strpos($form, '<table'), strpos($form, 'id="rule-form"'));

        // Page 3 holds the rest; out-of-range pages clamp.
        $last = (string) $this->get($app, '/admin/redirects?p=9')->getBody();
        self::assertStringContainsString('Page 3 of 3', $last);
        self::assertStringContainsString('<code>/gone-for-good</code>', $last);

        // Search in from / to / note, kind filter.
        $found = (string) $this->get($app, '/admin/redirects?q=tenth')->getBody();
        self::assertStringContainsString('12 of 121 rules', $found);
        self::assertStringNotContainsString('<nav class="redirects-pager"', $found);
        $gone = (string) $this->get($app, '/admin/redirects?kind=gone')->getBody();
        self::assertSame(1, substr_count($gone, '<tr id="rule-'));
        self::assertStringContainsString('No rule matches', (string) $this->get($app, '/admin/redirects?q=nope')->getBody());

        // Sorted by source, descending file order is the default.
        $sorted = (string) $this->get($app, '/admin/redirects?sort=from')->getBody();
        self::assertLessThan(strpos($sorted, '/old-001'), strpos($sorted, '/gone-for-good'));

        // Saving from a filtered page returns to the page that shows the rule.
        $res = $this->post($app, '/admin/redirects/rules', ['from' => '/added-late', 'to' => '/about', 'list' => 'q=tenth&evil=1'], '/admin/redirects');
        self::assertSame(303, $res->getStatusCode());
        $location = $res->getHeaderLine('Location');
        self::assertStringContainsString('q=tenth', $location);
        self::assertStringNotContainsString('evil', $location);
        $back = (string) $this->get($app, str_replace('#', '%23', explode('#', $location)[0]))->getBody();
        self::assertStringContainsString('Page 3 of 3', $back);
        self::assertMatchesRegularExpression('~<tr id="rule-[0-9a-f]+" class="is-current">\s*<td>\s*<code>/added-late</code>~', $back);
    }

    public function testEveryRuleCountsHitsUnlessTurnedOff(): void
    {
        $app = $this->app(self::RULES . "\n- from: /quiet\n  to: /about\n  count: false\n");
        $this->get($app, '/old-page');
        $this->get($app, '/old-page');
        $this->get($app, '/p/7');
        $this->get($app, '/quiet');
        $app  = $this->reboot();
        $html = (string) $this->get($app, '/admin/redirects?sort=hits')->getBody();
        self::assertMatchesRegularExpression('~<code>/old-page</code>.*?<td class="redirects-hits">2</td>~s', $html);
        self::assertLessThan(strpos($html, '<code>^/p/'), strpos($html, '<code>/old-page</code>'));
        self::assertStringContainsString('Last hit', $html);
        // `count: false` opts one rule out.
        self::assertMatchesRegularExpression('~<code>/quiet</code>.*?not counted~s', $html);
        self::assertArrayNotHasKey(Rules::id('exact', '/quiet'), $app->getContainer()->get(Log::class)->hits());

        // The form's checkbox starts checked; only a change from the default is stored.
        self::assertMatchesRegularExpression('~name="count" value="1" checked~', (string) $this->get($app, '/admin/redirects?new=1')->getBody());
        $this->post($app, '/admin/redirects/rules', ['from' => '/a1', 'to' => '/about', 'count' => '1'], '/admin/redirects');
        $this->post($app, '/admin/redirects/rules', ['from' => '/a2', 'to' => '/about', 'count' => '0'], '/admin/redirects');
        $yaml = file_get_contents($this->site->dir . '/site/content/_redirects.yaml');
        self::assertMatchesRegularExpression('~from: /a1\n  to: /about\n(?!  count)~', $yaml);
        self::assertMatchesRegularExpression('~from: /a2\n  to: /about\n  count: false~', $yaml);
        self::assertDoesNotMatchRegularExpression('~name="count" value="1" checked~',
            (string) $this->get($app, '/admin/redirects?edit=' . Rules::id('exact', '/a2'))->getBody());

        // countAll off: only `count: true` rules; the checkbox starts unchecked.
        $off = $this->app(self::RULES . "\n- from: /counted\n  to: /about\n  count: true\n", ['countAll' => false]);
        $this->get($off, '/old-page');
        $this->get($off, '/counted');
        $off  = $this->reboot();
        $html = (string) $this->get($off, '/admin/redirects')->getBody();
        self::assertMatchesRegularExpression('~<code>/counted</code>.*?<td class="redirects-hits">1</td>~s', $html);
        self::assertMatchesRegularExpression('~<code>/old-page</code>.*?not counted~s', $html);
        self::assertMatchesRegularExpression('~name="count" value="1"\s*>~', (string) $this->get($off, '/admin/redirects?new=1')->getBody());

        // An admin setting (Settings → Plugins); set in the config it is read-only there.
        $settings = (string) $this->get($this->reboot(), '/admin/redirects/settings')->getBody();
        self::assertStringContainsString('Count hits of rules by default', $settings);
        self::assertMatchesRegularExpression('~name="settings\[countAll\]"[^>]*disabled~', $settings);
    }

    public function testEditorsManageExactRulesOnly(): void
    {
        $app  = $this->app(null, [], Role::EDITOR);
        $json = ['Accept' => 'application/json'];

        $ok = $this->post($app, '/admin/redirects/rules', ['from' => '/old-about', 'to' => '/about'], '/admin/pages/about/edit', $json);
        self::assertSame(200, $ok->getStatusCode(), (string) $ok->getBody());
        $rule = json_decode((string) $ok->getBody(), true)['rule'];

        $no = $this->post($app, '/admin/redirects/rules', ['from' => '/x/{y}', 'to' => '/about'], '/admin/pages/about/edit', $json);
        self::assertSame(422, $no->getStatusCode());
        self::assertStringContainsString('Only an admin', (string) $no->getBody());

        // Panel + badge show the rule; the panel removes it through the JSON endpoint.
        $edit = (string) $this->get($app, '/admin/pages/about/edit')->getBody();
        self::assertStringContainsString('id="panel-redirects-redirects"', $edit);
        self::assertStringContainsString('<code>/old-about</code>', $edit);
        self::assertStringContainsString('↪ 1', (string) $this->get($app, '/admin/pages')->getBody());

        $del = $this->post($app, '/admin/redirects/rules/' . $rule['id'] . '/delete', [], '/admin/pages', $json);
        self::assertSame('{"ok":true}', (string) $del->getBody());
        self::assertStringNotContainsString('↪ 1', (string) $this->get($app, '/admin/pages')->getBody());
    }

    public function testPanelShowsSubtreeRulesAndBlockingForceRules(): void
    {
        $app = $this->app("- from: /team/{path*}\n  to: /blog/{path}\n  auto: '2026-10-26'\n- from: /blog/post\n  to: /about\n  force: true\n");
        $edit = (string) $this->get($app, '/admin/pages/blog/post/edit')->getBody();
        self::assertStringContainsString('<code>/team/post</code>', $edit);
        self::assertStringContainsString('A force rule redirects this page away', $edit);
        self::assertStringContainsString('↪ ✕', (string) $this->get($app, '/admin/pages')->getBody());

        $new = (string) $this->get($app, '/admin/pages/new')->getBody();
        self::assertStringContainsString('Available after the first save.', $new);
    }

    public function testConsoleCommands(): void
    {
        $app     = $this->app();
        $plugins = $app->getContainer()->get(Plugins::class);
        $run = function (string $name, array $args) use ($plugins): array {
            ob_start();
            $code = ($plugins->command($name)['handler'])($args);
            return [$code, ob_get_clean()];
        };

        self::assertSame([0, "302 /products/7?x=1   ← ^/p/(\\d+)$\n"], $run('redirects:test', ['/p/7?x=1']));
        self::assertSame(0, $run('redirects:add', ['/from-cli', '/about', '--status=308'])[0]);
        self::assertSame(308, $this->get($app, '/from-cli')->getStatusCode());
        [$code, $out] = $run('redirects:list', []);
        self::assertSame(0, $code);
        self::assertStringContainsString('308  /from-cli → /about', $out);

        $this->get($app, '/person');
        $this->get($app, '/scan', self::SCANNER);
        self::assertMatchesRegularExpression('~^ {5}1  [\d T:-]+  /scan\n$~', $run('redirects:404', ['--kind=bots'])[1]);
        self::assertSame(2, substr_count($run('redirects:404', ['--kind=all'])[1], "\n"));
    }

    // ── Store::forConfig() (site tasks) ──────────────────────────────────

    private function taskStore(): \Station0\Plugin\Redirects\Store
    {
        return \Station0\Plugin\Redirects\Store::forConfig($this->site->config());
    }

    /** The site with an action (that declares a function), the SEO plugin and a member sign-in. */
    private function siteWithSystemPaths(string $rules = ''): \Slim\App
    {
        $fn = 's0_test_' . bin2hex(random_bytes(6));
        return $this->boot(['redirects' => [], 'seo' => []], prepare: function ($site) use ($fn, $rules) {
            $site->configure(['access' => ['loginPath' => '/login']]);
            $site->write('site/actions/contact.php', "<?php\nfunction {$fn}() {}\n"
                . "return ['path' => '/contact/send', 'handler' => fn (\$ctx) => \$ctx->redirect('/')];\n");
            if ($rules !== '') {
                $site->write('site/content/_redirects.yaml', $rules);
            }
        });
    }

    public function testATaskCannotAddARuleTheAdminWouldRefuse(): void
    {
        $this->siteWithSystemPaths();
        foreach (['/contact/send', '/robots.txt', '/sitemap.xml', '/admin/pages', '/thumb/x', '/login'] as $from) {
            try {
                $this->taskStore()->save(['from' => $from, 'to' => '/about']);
                self::fail('accepted ' . $from);
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString('cannot be under', $e->getMessage());
            }
        }
        $result = $this->taskStore()->import([['/contact/send', '/about'], ['/old', '/about']]);
        self::assertSame(1, $result['added']);
        self::assertStringContainsString('/contact/send', $result['errors'][0]);
        self::assertSame(['/old'], array_column($this->taskStore()->load()['rules'], 'from'));
    }

    public function testRulesStoredBeforeTheCheckStillLoadInATask(): void
    {
        $this->siteWithSystemPaths("- from: /contact/send\n  to: /about\n- from: /robots.txt\n  to: /about\n");
        $store = $this->taskStore();
        self::assertSame(['/contact/send', '/robots.txt'], array_column($store->load()['rules'], 'from'));
        self::assertSame([], $store->load()['invalid']);

        $store->save(['from' => '/new', 'to' => '/about']);   // adding another one keeps them
        self::assertSame(['/contact/send', '/robots.txt', '/new'], array_column($this->taskStore()->load()['rules'], 'from'));

        // Its target may change; a new source under a reserved path may not.
        $rule = $store->load()['rules'][0];
        $store->save(['from' => '/contact/send', 'to' => '/quiet'], $rule['id']);
        self::assertSame('/quiet', $this->taskStore()->load()['rules'][0]['to']);
        $this->expectException(\InvalidArgumentException::class);
        $store->save(['from' => '/sitemap.xml', 'to' => '/quiet'], $rule['id']);
    }

    /** What 0.60.4 added stays: a rule written by a task never takes a system path. */
    public function testReservedPathsAreNotRedirectedByAStoredRule(): void
    {
        $this->siteWithSystemPaths("- from: /{path*}\n  to: /about\n  force: true\n- from: /robots.txt\n  to: /about\n  force: true\n");
        $this->taskStore()->compile();   // compiled with the rules in, as a task does
        foreach (['/admin/login', '/login', '/robots.txt'] as $path) {
            $res = $this->get($this->reboot(null), $path);
            self::assertNotContains($res->getStatusCode(), [301, 308], $path);
        }
        self::assertSame(301, $this->get($this->reboot(null), '/anything')->getStatusCode());
    }

    /** Days under the 404 trend: Mar 5 in an English admin, 5. 3. in a Czech one. */
    public function testTrendDaysFollowTheAdminLanguage(): void
    {
        $app = $this->boot(['redirects' => []], null);
        $this->get($app, '/missing');
        $first = strtotime('-29 days');
        $html = (string) $this->get($this->reboot(), '/admin/redirects/404')->getBody();
        self::assertStringContainsString('>' . date('M j', $first) . '</span>', $html);
        self::assertStringNotContainsString('>' . date('j. n.', $first) . '</span>', $html);

        $this->site->configure(['admin_locale' => 'cs']);
        $html = (string) $this->get($this->reboot(), '/admin/redirects/404')->getBody();
        self::assertStringContainsString('>' . date('j. n.', $first) . '</span>', $html);
    }

    /** Counting runs after the response and never touches the main database. */
    public function testCountingIsDeferredAndOnlyInItsOwnFile(): void
    {
        $app = $this->app(role: null);
        $this->container->set(AfterResponse::class, $after = new AfterResponse(null, manual: true));
        $file = $this->site->dir . '/writable/redirects.sqlite';

        self::assertSame(301, $this->respond($app, '/old-page')->getStatusCode());
        self::assertSame(404, $this->respond($app, '/missing')->getStatusCode());
        self::assertSame(2, $after->pending());
        self::assertFileDoesNotExist($file);

        // Another request holds the accounts database: the counts don't need it.
        $main = new \PDO('sqlite:' . $this->site->config()['paths']['db']);
        $main->exec('BEGIN IMMEDIATE');
        $start = microtime(true);
        $after->run();
        self::assertLessThan(2.0, microtime(true) - $start);
        $main->exec('ROLLBACK');
        $log = $this->container->get(Log::class);
        self::assertSame([1], array_column($log->hits(), 'hits'));
        self::assertSame(['/missing'], array_column($log->entries(), 'path'));
        self::assertSame([], $main->query("SELECT name FROM sqlite_master WHERE name LIKE 'station0_404%' OR name = 'station0_redirect_hits'")->fetchAll());
    }

    /** Busy, damaged or impossible to open: the visitor's answer is the same. */
    public function testATroubledFileNeverShowsInTheResponse(): void
    {
        $this->app();
        $this->site->configure(['sqlite' => ['journal' => 'delete', 'busyMs' => 30]]);
        $file = $this->site->dir . '/writable/redirects.sqlite';
        $this->get($this->reboot(null), '/missing');

        $check = function (string $case): void {
            $app = $this->reboot(null);
            $res = $this->get($app, '/old-page');
            self::assertSame([301, '/new-page'], [$res->getStatusCode(), $res->getHeaderLine('Location')], $case);
            self::assertSame(404, $this->get($app, '/missing')->getStatusCode(), $case);
        };
        $lock = new \PDO('sqlite:' . $file);
        $lock->exec('BEGIN EXCLUSIVE');
        $check('busy');
        self::assertTrue($this->log->hasWarningThatContains('hit counter failed'));
        self::assertTrue($this->log->hasWarningThatContains('404 log failed'));
        self::assertTrue($this->log->hasWarningThatContains('database is locked'), 'console sqlite:check counts it');
        $lock->exec('ROLLBACK');
        $lock = null;

        file_put_contents($file, str_repeat('garbage ', 1000));
        $check('damaged');
        self::assertTrue($this->log->hasWarningThatContains('is damaged beyond a rebuild of its indexes'));
        self::assertSame([1], array_column($this->container->get(Log::class)->hits(), 'hits'));

        unlink($file);
        mkdir($file);
        $check('cannot open');
        self::assertTrue($this->log->hasWarningThatContains('unable to open database file'));
        self::assertSame(200, $this->get($this->reboot(), '/admin/redirects')->getStatusCode());
    }

    public function testWithoutThePluginThereIsNoFile(): void
    {
        $app = $this->boot([], null);
        self::assertSame(404, $this->get($app, '/missing')->getStatusCode());
        self::assertFileDoesNotExist($this->site->dir . '/writable/redirects.sqlite');
    }

    public function testSqliteCheckSeesTheFile(): void
    {
        $this->get($this->app(), '/missing');
        $check = new \Station0\Support\SqliteCheck($this->site->dir . '/writable/cache', php: null);
        self::assertArrayHasKey('redirects.sqlite', $check->stores());
    }
}
