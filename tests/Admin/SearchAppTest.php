<?php

declare(strict_types=1);

namespace Station0\Tests\Admin;

use Delight\Auth\Role;
use PHPUnit\Framework\TestCase;
use Station0\Service\SearchIndex;
use Station0\Tests\Plugin\BootsApp;
use Station0\Tests\Plugin\TestSite;

/**
 * Search through the full app: the admin ⌘K endpoint (JSON, drafts, group
 * roles), the quick-search dialog in the layout, the public `search()` Twig
 * function with the page's `query` variable, and console search:rebuild.
 */
final class SearchAppTest extends TestCase
{
    use BootsApp;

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

    private static function sorted(array $a): array
    {
        sort($a);
        return $a;
    }
}
