<?php

declare(strict_types=1);

namespace Station0\Tests\Admin;

use PHPUnit\Framework\TestCase;
use Slim\App;
use Station0\Service\StreamRecords;
use Station0\Tests\Plugin\BootsApp;
use Station0\Tests\Plugin\TestSite;

/**
 * The stream records view rendered on the server: one page of records,
 * filters (state, template, select page fields, title) and the direction in
 * the URL, custom-order drag within a page and "move to position" across
 * pages; the Structure tree only glimpses a stream.
 */
final class StreamRecordsAppTest extends TestCase
{
    use BootsApp;

    /**
     * /mag: 30 `article` records issue-01…30 (dated, 01 oldest), every 5th a
     * draft (6), every 3rd category film (others music); issue-07 also has the
     * `books` row in its `tags` list; one `page` record "Čajovna".
     */
    private function app(string $childOrder = ''): App
    {
        return $this->boot([], prepare: function (TestSite $site) use ($childOrder): void {
            $site->write('site/templates/article.twig', '{{ page.title }}');
            $site->write('site/templates/article.blocks.yaml', "fields:\n"
                . "  category:\n    type: select\n    label: Category\n    options_from: collection:cats\n"
                . "  tags:\n    type: list\n    label: Tags\n    item:\n      tag:\n        type: select\n        label: Tag\n        options_from: collection:cats\n");
            foreach (['film', 'music', 'books'] as $c) {
                @mkdir($site->dir . "/site/content/collections/cats/{$c}", 0775, true);
                $site->write("site/content/collections/cats/{$c}/item.txt", 'Title: ' . ucfirst($c) . "\nStatus: published\n---\n");
            }
            $site->write('site/content/pages/mag/page.txt', "Title: Magazine\nStatus: published\nAllowedChildTemplates: article, page\n"
                . ($childOrder !== '' ? "ChildOrder: {$childOrder}\n" : '') . "---\nMag\n");
            for ($i = 1; $i <= 30; $i++) {
                $slug = sprintf('issue-%02d', $i);
                @mkdir($site->dir . "/site/content/pages/mag/{$slug}", 0775, true);
                $site->write("site/content/pages/mag/{$slug}/article.txt", sprintf(
                    "Title: Issue %02d\nStatus: %s\nPublishedAt: 2026-01-%02d\nCategory: %s\n%s---\nBody\n",
                    $i,
                    $i % 5 === 0 ? 'draft' : 'published',
                    min($i, 28),
                    $i % 3 === 0 ? 'film' : 'music',
                    $i === 7 ? "Tags:\n  - tag: books\n" : '',
                ));
            }
            @mkdir($site->dir . '/site/content/pages/mag/cajovna', 0775, true);
            $site->write('site/content/pages/mag/cajovna/page.txt', "Title: Čajovna\nStatus: published\n---\nTea\n");
            touch($site->dir . '/site/content/pages/mag/cajovna/page.txt', 0); // its date = mtime fallback: the oldest
        });
    }

    /** Slugs of the rendered records, in order. */
    private static function slugs(string $html): array
    {
        $list = substr($html, (int) strpos($html, 'class="stream-records-list'));
        $list = substr($list, 0, (int) strpos($list, '</ul>'));
        preg_match_all('/<li data-slug="([^"]+)"/', $list, $m);
        return $m[1];
    }

    private function records(App $app, string $query = ''): string
    {
        return (string) $this->get($app, '/admin/pages?view=streams&stream=%2Fmag' . $query)->getBody();
    }

    public function testOnePageOfRecordsWithAPager(): void
    {
        $app  = $this->app();
        $html = $this->records($app);
        $slugs = self::slugs($html);
        self::assertCount(25, $slugs);
        // date-desc: issue-28…30 share the date (28th) ⇒ title order, then 27, 26…
        self::assertSame(['issue-28', 'issue-29', 'issue-30', 'issue-27'], array_slice($slugs, 0, 4));
        self::assertStringContainsString('<span class="page-info">1–25 / 31</span>', $html);
        self::assertStringContainsString('href="/admin/pages?view=streams&amp;stream=%2Fmag&amp;page=2#records-mag" rel="next"', $html);
        self::assertStringContainsString('31 records', $html);

        $page2 = $this->records($app, '&page=2');
        self::assertCount(6, self::slugs($page2));
        self::assertContains('cajovna', self::slugs($page2), 'undated last');
        self::assertStringContainsString('<span class="page-info">26–31 / 31</span>', $page2);
        self::assertSame(self::slugs($page2), self::slugs($this->records($app, '&page=99')), 'clamped to the last page');

        self::assertCount(31, self::slugs($this->records($app, '&per=50')));
        self::assertCount(25, self::slugs($this->records($app, '&per=7')), 'unknown page size ⇒ 25');
    }

    public function testFilters(): void
    {
        $app = $this->app();

        $drafts = self::slugs($this->records($app, '&state=draft'));
        self::assertSame(['issue-30', 'issue-25', 'issue-20', 'issue-15', 'issue-10', 'issue-05'], $drafts);

        $html = $this->records($app);
        self::assertMatchesRegularExpression('#<option value="draft">draft \(6\)</option>#', $html);
        // Two templates among the records ⇒ a template filter; select fields of the child templates.
        self::assertStringContainsString('<select name="template"', $html);
        self::assertStringContainsString('<select name="f[category]"', $html);
        self::assertStringContainsString('<select name="f[tags]"', $html);
        self::assertStringContainsString('<option value="film">Film</option>', $html);

        self::assertSame(['cajovna'], self::slugs($this->records($app, '&template=page')));
        $film = self::slugs($this->records($app, '&f%5Bcategory%5D=film&per=50'));
        self::assertCount(10, $film);
        self::assertSame(['issue-30', 'issue-27'], array_slice($film, 0, 2));
        self::assertSame(['issue-15'], self::slugs($this->records($app, '&f%5Bcategory%5D=film&state=draft&q=15')));
        self::assertSame(['issue-07'], self::slugs($this->records($app, '&f%5Btags%5D=books')), 'any row of a list of selects');
        self::assertSame(['cajovna'], self::slugs($this->records($app, '&q=CAJ')), 'case- and accent-insensitive');

        $filtered = $this->records($app, '&state=draft&q=issue');
        self::assertStringContainsString('6 of 31 records', $filtered);
        self::assertStringContainsString('<input type="search" name="q" value="issue"', $filtered);
        self::assertStringContainsString('href="/admin/pages?view=streams&amp;stream=%2Fmag#records-mag">Clear filters</a>', $filtered);
        self::assertStringContainsString('No record matches these filters.', $this->records($app, '&q=nothing-like-this'));
        // Unknown values are ignored.
        self::assertCount(25, self::slugs($this->records($app, '&state=bogus&template=nope&f%5Bnope%5D=x')));
    }

    public function testPagerLinksKeepTheFilters(): void
    {
        $html = $this->records($this->app(), '&q=issue&dir=reversed');
        self::assertStringContainsString('href="/admin/pages?view=streams&amp;stream=%2Fmag&amp;q=issue&amp;dir=reversed&amp;page=2#records-mag" rel="next"', $html);
        // The filter form carries the direction and the stream.
        self::assertStringContainsString('<input type="hidden" name="dir" value="reversed">', $html);
        self::assertStringContainsString('<input type="hidden" name="stream" value="/mag">', $html);
        self::assertSame(['issue-01', 'issue-02'], array_slice(self::slugs($html), 0, 2), 'oldest first');
    }

    public function testStructureTreeOnlyGlimpsesAStream(): void
    {
        $html = (string) $this->get($this->app(), '/admin/pages')->getBody();
        self::assertStringNotContainsString('class="stream-records-list', $html, 'no records panel in the Structure view');
        self::assertSame(3, substr_count($html, 'class="stream-preview-row"'));
        self::assertStringContainsString('stream · 31', $html);
        self::assertStringContainsString('href="/admin/pages?view=streams&amp;stream=%2Fmag"', $html);
        self::assertStringContainsString('Manage stream Magazine · 31 records', $html);
        self::assertStringNotContainsString('issue-04', $html);
        // The stream badge opens the records too (the only link in the compact view).
        self::assertStringContainsString('<a class="badge-stream" href="/admin/pages?view=streams&amp;stream=%2Fmag"', $html);
    }

    public function testTreeViewSwitch(): void
    {
        $html = (string) $this->get($this->app(), '/admin/pages')->getBody();
        self::assertStringContainsString('data-tree-view="compact"', $html);
        self::assertStringContainsString('data-tree-view="detailed" aria-pressed="true" class="active"', $html);
        self::assertStringContainsString("localStorage.getItem('s0_pagesView')==='compact'", $html, 'applied before the body');
        self::assertStringContainsString('html.pages-compact .stream-preview', $html);
        // Empty child lists take no height (even rows); Sortable still finds them.
        self::assertStringContainsString('.page-children:not(:has(> li)) { border-left-color: transparent; min-height: 0; }', $html);
        self::assertStringContainsString('emptyInsertThreshold: 12', $html);
        // Switch in the middle, New page alone at the right end.
        self::assertMatchesRegularExpression('#<div class="toolbar-center">\s*<span class="filter-pills tree-view"#', $html);
        self::assertMatchesRegularExpression('#<div class="toolbar-actions">\s*<a class="btn primary" href="/admin/pages/new">#', $html);
        // Not on the Streams tab.
        $streams = (string) $this->get($this->app(), '/admin/pages?view=streams')->getBody();
        self::assertStringNotContainsString('data-tree-view=', $streams);
    }

    public function testGroupViewPagesTheStreamItWasAskedFor(): void
    {
        $app = $this->app();
        $this->site->write('site/content/pages/mag/page.txt', "Title: Magazine\nStatus: published\nGroup: Desk\nAllowedChildTemplates: article, page\n---\nMag\n");
        $app = $this->reboot();
        $html = (string) $this->get($app, '/admin/groups/desk')->getBody();
        self::assertCount(25, self::slugs($html));
        self::assertStringContainsString('href="/admin/groups/desk?stream=%2Fmag&amp;page=2#records-mag" rel="next"', $html);
        self::assertStringContainsString('action="/admin/groups/desk#records-mag"', $html);

        $html = (string) $this->get($app, '/admin/groups/desk?stream=%2Fmag&state=draft')->getBody();
        self::assertCount(6, self::slugs($html));
        self::assertStringContainsString('class="tree-card"', $html);
    }

    public function testCustomDragSwapsOnlyTheShownRecordsAndWritesOnlyChanges(): void
    {
        $app = $this->app('custom');
        // Custom without Sort: ⇒ title order: Čajovna, Issue 01… (collation).
        $all = self::slugs($this->records($app, '&per=50'));
        self::assertSame('issue-01', $all[0] === 'cajovna' ? $all[1] : $all[0]);
        self::assertStringContainsString('class="move-to-position"', $this->records($app));
        self::assertMatchesRegularExpression('/<li data-slug="[^"]+" data-url="[^"]+" data-position="1"( data-version="[0-9a-f]{16}")?>/', $this->records($app));

        // The drafts view shows issue-05, 10, 15, 20, 25, 30; the editor drags 25 to the top.
        $res = $this->post($app, '/admin/pages/reorder', ['parent' => '/mag', 'scope' => 'window',
            'order' => ['issue-25', 'issue-05', 'issue-10', 'issue-15', 'issue-20', 'issue-30']], '/admin/pages');
        self::assertSame(200, $res->getStatusCode());
        $after = self::slugs($this->records($this->reboot(), '&per=50'));
        $expected = $all;
        foreach (['issue-05' => 'issue-25', 'issue-10' => 'issue-05', 'issue-15' => 'issue-10', 'issue-20' => 'issue-15', 'issue-25' => 'issue-20'] as $slot => $slug) {
            $expected[array_search($slot, $all, true)] = $slug;
        }
        self::assertSame($expected, $after, 'the other records keep their places');
        self::assertStringContainsString('Sort: 10', $this->file(array_values($after)[0]));

        // A second drag that changes nothing writes nothing.
        $mtimes = [];
        foreach ($after as $slug) {
            $mtimes[$slug] = filemtime($this->path($slug));
            touch($this->path($slug), 1_000_000);
        }
        $this->post($this->reboot(), '/admin/pages/reorder', ['parent' => '/mag', 'scope' => 'window', 'order' => array_slice($after, 0, 3)], '/admin/pages');
        clearstatcache();
        foreach ($after as $slug) {
            self::assertSame(1_000_000, filemtime($this->path($slug)), $slug . ' untouched');
        }
    }

    public function testMoveToPositionAcrossPages(): void
    {
        $app = $this->app('custom');
        $all = self::slugs($this->records($app, '&per=50'));
        $last = $all[30];
        $res = $this->post($app, '/admin/pages/reorder', ['parent' => '/mag', 'place' => $last, 'position' => '2'], '/admin/pages');
        self::assertSame(200, $res->getStatusCode());
        $after = self::slugs($this->records($this->reboot(), '&per=50'));
        self::assertSame([$all[0], $last, $all[1]], array_slice($after, 0, 3));

        $res = $this->post($this->reboot(), '/admin/pages/reorder', ['parent' => '/mag', 'place' => 'nope', 'position' => '1'], '/admin/pages');
        self::assertSame(404, $res->getStatusCode());
    }

    public function testMovingIsRefusedOutsideCustom(): void
    {
        $app = $this->app();
        foreach ([['scope' => 'window', 'order' => ['issue-02', 'issue-01']], ['place' => 'issue-01', 'position' => '1']] as $data) {
            $res = $this->post($app, '/admin/pages/reorder', ['parent' => '/mag'] + $data, '/admin/pages');
            self::assertSame(409, $res->getStatusCode());
        }
        self::assertStringNotContainsString('Sort:', $this->file('issue-01'));
        self::assertStringNotContainsString('class="move-to-position"', $this->records($app));
        self::assertStringNotContainsString('data-position=', $this->records($app));
    }

    public function testPagerNumbers(): void
    {
        self::assertSame([1], StreamRecords::pagerNumbers(1, 1));
        self::assertSame([1, 2, 3, null, 10], StreamRecords::pagerNumbers(1, 10));
        self::assertSame([1, 2, 3, 4, 5, 6, 7, null, 10], StreamRecords::pagerNumbers(5, 10));
        self::assertSame([1, null, 8, 9, 10], StreamRecords::pagerNumbers(10, 10));
        self::assertSame('q=a%20b&f%5Bcat%5D=x&page=2', StreamRecords::queryString(['q' => 'a b', 'f' => ['cat' => 'x', 'y' => ''], 'per' => 25, 'page' => 2, 'state' => '']));
    }

    private function path(string $slug): string
    {
        $dir = $this->site->dir . '/site/content/pages/mag/' . $slug;
        return is_file($dir . '/article.txt') ? $dir . '/article.txt' : $dir . '/page.txt';
    }

    private function file(string $slug): string
    {
        return (string) file_get_contents($this->path($slug));
    }
}
