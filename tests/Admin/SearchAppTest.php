<?php

declare(strict_types=1);

namespace Station0\Tests\Admin;

use Delight\Auth\Role;
use PHPUnit\Framework\TestCase;
use Station0\Service\SearchIndex;
use Station0\Tests\Plugin\BootsApp;
use Station0\Tests\Plugin\TestSite;
use Station0\Tests\Support\RecordedStatement;

/**
 * Search through the full app: the admin ⌘K endpoint (JSON, drafts, group
 * roles), the quick-search dialog in the layout, the public `search()` Twig
 * function with the page's `query` variable, and console search:rebuild.
 */
final class SearchAppTest extends TestCase
{
    use BootsApp;
    use \Station0\Tests\Support\DamagesSqlite;

    /** What a visitor's browser sends. */
    private const BROWSER = [
        'User-Agent'      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
        'Accept-Language' => 'cs,en;q=0.8',
    ];

    protected function setUp(): void
    {
        if (!SearchIndex::ftsAvailable()) {
            $this->markTestSkipped('SQLite without FTS5');
        }
    }

    private static function prepare(TestSite $site): void
    {
        $site->write('site/content/pages/blog/post/page.txt', "Title: Žlutý kůň\nStatus: published\n---\nPříliš <b>žluťoučký</b> kůň úpěl.\n");
        $site->write('site/content/pages/quiet/page.txt', "Title: Tichý koncept\nStatus: draft\n---\nŽluťoučký návrh.\n");
        $site->write('site/content/pages/about/page.txt', "Title: Jen pro členy\nAccess: members\n---\nŽluťoučký klub.\n");
        $site->write('site/content/collections/products/_collection.yaml', "label: Products\ngroup: Shop\n");
        $site->write('site/content/collections/products/chair/item.txt', "Title: Chair\nStatus: published\n---\nŽluťoučký potah židle.\n");
        $site->write('site/content/_groups.yaml', "shop:\n  label: Shop\n  roles: [admin]\n");
    }

    /** @return array<string, mixed> */
    private function json(\Psr\Http\Message\ResponseInterface $res): array
    {
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        self::assertStringStartsWith('application/json', $res->getHeaderLine('Content-Type'));
        self::assertSame('private, no-store', $res->getHeaderLine('Cache-Control'));
        return json_decode((string) $res->getBody(), true, flags: JSON_THROW_ON_ERROR);
    }

    public function testAdminSearchFindsDraftsWithoutDiacritics(): void
    {
        $app  = $this->boot([], Role::ADMIN, null, self::prepare(...));
        $data = $this->json($this->get($app, '/admin/search?q=zlutoucky'));

        self::assertTrue($data['available']);
        $byTitle = array_column($data['results'], null, 'title');
        self::assertSame(['Chair', 'Jen pro členy', 'Tichý koncept', 'Žlutý kůň'], self::sorted(array_keys($byTitle)));
        self::assertSame('draft', $byTitle['Tichý koncept']['state']);
        self::assertSame('/admin/pages/quiet/edit', $byTitle['Tichý koncept']['url']);
        self::assertSame('/admin/collections/products/chair/edit', $byTitle['Chair']['url']);
        self::assertSame('Products', $byTitle['Chair']['context']);
        self::assertStringContainsString('<mark>žluťoučký</mark>', $byTitle['Žlutý kůň']['snippetHtml']);
        self::assertStringNotContainsString('<b>', $byTitle['Žlutý kůň']['snippetHtml']);

        self::assertSame([], $this->json($this->get($app, '/admin/search?q='))['results']);
    }

    public function testGroupRolesHideCollections(): void
    {
        $app    = $this->boot([], Role::EDITOR, null, self::prepare(...));
        $titles = array_column($this->json($this->get($app, '/admin/search?q=zlutoucky'))['results'], 'title');
        self::assertNotContains('Chair', $titles, 'the Shop group is admin-only');
        self::assertContains('Tichý koncept', $titles);
    }

    public function testSearchNeedsAnAdminSignIn(): void
    {
        $app = $this->boot([], null, null, self::prepare(...));
        $res = $this->get($app, '/admin/search?q=zlutoucky');
        self::assertSame(302, $res->getStatusCode());
        self::assertStringNotContainsString('Tichý', (string) $res->getBody());
    }

    public function testLayoutHasTheQuickSearch(): void
    {
        $html = (string) $this->get($this->boot([], Role::EDITOR), '/admin/pages')->getBody();
        self::assertStringContainsString('class="sidebar-search" data-qs-open', $html);
        self::assertStringContainsString('<dialog class="qs" id="quick-search"', $html);
        self::assertStringContainsString('data-url="/admin/search"', $html);
    }

    public function testPublicSearchFunction(): void
    {
        $template = '{% set res = search(query.q ?? "", {limit: 10}) %}total={{ res.total }}'
            . '{% for r in res.results %}[{{ r.url }}|{{ r.titleHtml }}|{{ r.snippet }}]{% endfor %}';
        $app  = $this->boot([], null, $template, self::prepare(...));
        $res  = $this->get($app, '/?q=zlutoucky');
        $html = (string) $res->getBody();

        self::assertSame(200, $res->getStatusCode());
        self::assertStringContainsString('total=1', $html, 'no draft, no members-only page, no non-searchable collection');
        // Markdown is indexed as text: its inline HTML is dropped, the rest escaped.
        self::assertStringContainsString('[/blog/post|Žlutý kůň|Příliš <mark>žluťoučký</mark> kůň úpěl.]', $html);
        self::assertStringContainsString('public', $res->getHeaderLine('Cache-Control'), 'a search page needs no session');
    }

    public function testMarksAreMadeForTheResultsShownOnly(): void
    {
        $template = '{% set res = search(query.q ?? "", {limit: 3, offset: query.o ?? 0}) %}total={{ res.total }}'
            . '{% for r in res.results %}[{{ r.url }}|{{ r.titleHtml }}|{{ r.snippet }}]{% endfor %}';
        $many = function (TestSite $site): void {
            foreach (range(10, 34) as $i) {
                $site->write("site/content/pages/dance-{$i}/page.txt", "Title: Tanec {$i}\nStatus: published\n---\nText {$i} a tanec.\n");
            }
        };
        $app = $this->boot([], null, $template, $many);
        $log = RecordedStatement::on($this->container->get(SearchIndex::class));
        $html = (string) $this->get($app, '/?q=tanec&o=3')->getBody();
        self::assertStringContainsString('total=25', $html);
        self::assertSame(3, preg_match_all('~\[(/dance-(\d+))\|<mark>Tanec</mark> \2\|Text \2 a <mark>tanec</mark>\.\]~', $html, $m));
        self::assertSame(array_map(fn (string $url): string => "page:{$url}:", $m[1]), RecordedStatement::marked($log));

        $app  = $this->reboot(Role::ADMIN);
        $log  = RecordedStatement::on($this->container->get(SearchIndex::class));
        $rows = $this->json($this->get($app, '/admin/search?q=tanec'))['results'];
        self::assertCount(20, $rows);
        foreach ($rows as $r) {
            self::assertSame(str_replace('Tanec', '<mark>Tanec</mark>', $r['title']), $r['titleHtml']);
            self::assertStringContainsString('<mark>tanec</mark>', $r['snippetHtml']);
        }
        self::assertSame(array_map(fn (array $r): string => "page:{$r['context']}:", $rows), RecordedStatement::marked($log));
    }

    public function testPublicSearchOfSignedInVisitorIncludesMembersPages(): void
    {
        $template = '{% for r in search(query.q ?? "").results %}[{{ r.url }}]{% endfor %}';
        $app = $this->boot([], Role::EDITOR, $template, self::prepare(...));
        $html = (string) $this->get($app, '/?q=klub')->getBody();
        self::assertStringContainsString('[/about]', $html);
    }

    public function testConsoleRebuild(): void
    {
        $this->site = new TestSite();
        self::prepare($this->site);
        $root = dirname(__DIR__, 2);
        $out  = [];
        exec('cd ' . escapeshellarg($root) . ' && SITE_PATH=' . escapeshellarg($this->site->dir . '/site') . ' '
            . escapeshellarg(PHP_BINARY) . ' bin/console search:rebuild 2>&1', $out, $code);
        self::assertSame(0, $code, implode("\n", $out));
        self::assertMatchesRegularExpression('/Index hledání: \d+ dokumentů/', implode("\n", $out));
        self::assertFileExists($this->site->dir . '/writable/cache/' . SearchIndex::FILE);
    }

    public function testSearchLogCountsPublicSearches(): void
    {
        $template = '{% set res = search(query.q ?? "", {offset: query.o ?? 0}) %}total={{ res.total }}';
        $app = $this->boot([], null, $template, function (TestSite $site): void {
            self::prepare($site);
            $site->configure(['search' => ['log' => true]]);
        });
        $this->get($app, '/?q=%20Zlutoucky%20', self::BROWSER);
        $this->get($app, '/?q=zlutoucky&o=10', self::BROWSER);          // a further results page: not counted
        $this->get($app, '/?q=nic%20takoveho', self::BROWSER);

        $app = $this->reboot(Role::ADMIN);
        $this->get($app, '/admin/search?q=admin-only');  // ⌘K is never logged
        $res  = $this->get($app, '/admin/search-log');
        $html = (string) $res->getBody();
        self::assertSame(200, $res->getStatusCode());
        self::assertSame('private, no-store', $res->getHeaderLine('Cache-Control'));
        self::assertStringContainsString('data-nav="search-log"', $html);
        self::assertStringContainsString('<span class="search-log-query">zlutoucky</span>', $html);
        self::assertStringContainsString('data-qs-open data-qs-query="nic takoveho"', $html);
        self::assertStringNotContainsString('admin-only', $html);
        self::assertSame(1, substr_count($html, '<span class="tag gone">'), 'one query without results');
        self::assertFileExists($this->site->dir . '/writable/' . \Station0\Service\SearchLog::FILE, 'own database file');

        $none = (string) $this->get($app, '/admin/search-log?show=none&days=7')->getBody();
        self::assertStringContainsString('<span class="search-log-query">nic takoveho</span>', $none);
        self::assertStringNotContainsString('<span class="search-log-query">zlutoucky</span>', $none);
        self::assertStringContainsString('show=none" aria-current="true"', $none, 'the "without results" pill is active');
        self::assertStringContainsString('?days=7&show=none" aria-current="true"', str_replace('&amp;', '&', $none));

        $editor = $this->reboot(Role::EDITOR);
        self::assertSame(200, $this->get($editor, '/admin/search-log')->getStatusCode());
        self::assertSame(403, $this->post($editor, '/admin/search-log/clear', [], '/admin/search-log')->getStatusCode());

        $admin = $this->reboot(Role::ADMIN);
        $file  = $this->site->dir . '/writable/' . \Station0\Service\SearchLog::FILE;
        self::putOff($file, ['next' => time() + 3600, 'halted' => true, 'failed' => true]);
        $res = $this->post($admin, '/admin/search-log/clear', [], '/admin/search-log');
        self::assertSame('/admin/search-log?onhold=1', $res->getHeaderLine('Location'));
        $html = (string) $this->get($admin, '/admin/search-log?onhold=1')->getBody();
        self::assertStringContainsString('id="log-on-hold"', $html);
        self::assertStringContainsString('search-log-query', $html);
        unlink(dirname($file) . '/.sqlite-health/' . basename($file) . '/hold/postponed.json');

        $res = $this->post($admin, '/admin/search-log/clear', [], '/admin/search-log');
        self::assertSame(303, $res->getStatusCode());
        self::assertSame('/admin/search-log?cleared=1', $res->getHeaderLine('Location'));
        self::assertStringNotContainsString('search-log-query', (string) $this->get($admin, '/admin/search-log')->getBody());
    }

    public function testSearchLogCountsVisitorsOnly(): void
    {
        $template = 'total={{ search(query.q ?? "").total }}';
        $app = $this->boot([], null, $template, function (TestSite $site): void {
            self::prepare($site);
            $site->configure(['search' => ['log' => true]]);
        });
        $chrome = self::BROWSER['User-Agent'];
        foreach ([
            ['User-Agent' => 'curl/8.7.1'] + self::BROWSER,
            ['User-Agent' => $chrome . ' Chrome-Lighthouse'] + self::BROWSER,
            ['User-Agent' => str_replace('Chrome/', 'HeadlessChrome/', $chrome)] + self::BROWSER,
            ['User-Agent' => $chrome],                     // no Accept-Language
            ['Sec-Purpose' => 'prefetch'] + self::BROWSER,
        ] as $headers) {
            $res = $this->get($app, '/?q=zlutoucky', $headers);
            self::assertStringContainsString('total=1', (string) $res->getBody(), 'a bot still gets the results');
        }
        $searches = fn (): int => $this->container->get(\Station0\Service\SearchLog::class)->report(1)['searches'];
        self::assertSame(0, $searches());

        $this->get($this->reboot(Role::EDITOR), '/?q=zlutoucky', self::BROWSER);
        self::assertSame(0, $searches(), 'a signed-in editor is not a visitor');

        $this->get($this->reboot(null), '/?q=zlutoucky', self::BROWSER);
        self::assertSame(1, $searches());
    }

    public function testSearchLogIsOffByDefault(): void
    {
        $app = $this->boot([], null, '{{ search(query.q ?? "").total }}', self::prepare(...));
        $this->get($app, '/?q=zlutoucky');
        $app = $this->reboot(Role::ADMIN);
        self::assertSame(404, $this->get($app, '/admin/search-log')->getStatusCode());
        self::assertStringNotContainsString('data-nav="search-log"', (string) $this->get($app, '/admin/pages')->getBody());
    }

    private static function sorted(array $a): array
    {
        sort($a);
        return $a;
    }
}
