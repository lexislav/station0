<?php

declare(strict_types=1);

namespace Station0\Tests\Admin;

use PHPUnit\Framework\TestCase;
use Slim\App;
use Station0\Tests\Plugin\BootsApp;
use Station0\Tests\Plugin\TestSite;

/**
 * `list:` in the child template's manifest: own columns in the stream
 * records panel, column sorts before paging (not in custom streams), and
 * the sort kept through filters, pager and the group view.
 */
final class StreamListColumnsAppTest extends TestCase
{
    use BootsApp;

    /**
     * /news: 30 `article` records post-01…30 (PublishedAt 2026-01-01…30),
     * price 30…1 (descending), category film for every 3rd, else music;
     * post-05 has no price. `list:` = category, price, publishedAt, status.
     */
    private function app(string $childOrder = '', bool $list = true): App
    {
        return $this->boot([], prepare: function (TestSite $site) use ($childOrder, $list): void {
            $site->write('site/templates/article.twig', '{{ page.title }}');
            $site->write('site/templates/article.blocks.yaml', "fields:\n"
                . "  category:\n    type: select\n    label: Category\n    options: { film: Film, music: Music }\n"
                . "  price:\n    type: number\n    label: Price\n"
                . ($list ? "list:\n  columns: [title, category, price, publishedAt, author, status]\n  sort: price\n" : ''));
            $site->write('site/content/pages/news/page.txt', "Title: Blog\nStatus: published\nAllowedChildTemplates: article\n"
                . ($childOrder !== '' ? "ChildOrder: {$childOrder}\n" : '') . "---\nBlog\n");
            for ($i = 1; $i <= 30; $i++) {
                $slug = sprintf('post-%02d', $i);
                @mkdir($site->dir . "/site/content/pages/news/{$slug}", 0775, true);
                $site->write("site/content/pages/news/{$slug}/article.txt", sprintf(
                    "Title: Post %02d\nAuthor: Writer %02d\nStatus: %s\nPublishedAt: 2026-01-%02d\nCategory: %s\n%sSort: %d\n---\nBody\n",
                    $i, $i, $i === 2 ? 'draft' : 'published', $i, $i % 3 === 0 ? 'film' : 'music',
                    $i === 5 ? '' : 'Price: ' . (31 - $i) . "\n", $i * 10,
                ));
            }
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
        return (string) $this->get($app, '/admin/pages?view=streams&stream=%2Fnews' . $query)->getBody();
    }

    /** Header labels of the `list:` columns. */
    private static function headers(string $html): array
    {
        preg_match('~<div class="tree-head rec-head".*?</div>~s', $html, $m);
        preg_match_all('~<span class="rec-col[^"]*"[^>]*>(.*?)</span>~s', $m[0] ?? '', $c);
        return array_map(fn ($h) => trim(preg_replace('/\s+/', ' ', strip_tags($h))), $c[1]);
    }

    public function testColumnsReplaceTheFixedMetaAndKeepTheStreamOrder(): void
    {
        $html = $this->records($this->app());
        self::assertSame(['Category', 'Price', 'Date', 'Author', 'Status'], self::headers($html));
        self::assertStringContainsString('style="--rec-cols: 5; --rec-grid: minmax(0, 10rem) minmax(0, 5rem) minmax(0, 6.5rem) minmax(0, 10rem) minmax(0, 8.5rem)"', $html);
        self::assertStringContainsString('Writer 30', $html);
        self::assertSame(['post-30', 'post-29', 'post-28'], array_slice(self::slugs($html), 0, 3), 'date-desc: list.sort is not used');
        self::assertStringNotContainsString('<span class="tpl">', $html, 'template / updated cells give way to the columns');
        self::assertMatchesRegularExpression('~<span class="rec-col">Music</span>~', $html, 'select label');
        self::assertMatchesRegularExpression('~title="Jan\x{A0}30,\x{A0}2026\x{A0}00:00">Jan\x{A0}30,\x{A0}2026<\/time>~u', $html, 'date only, time in the tooltip');
        self::assertStringNotContainsString('list-sort-reset', $html);
    }

    public function testAColumnSortOrdersEveryRecordBeforeThePage(): void
    {
        $app  = $this->app();
        $html = $this->records($app, '&sort=price');
        $slugs = self::slugs($html);
        self::assertSame(['post-30', 'post-29', 'post-28'], array_slice($slugs, 0, 3), 'price 1, 2, 3');
        self::assertCount(25, $slugs);
        self::assertStringContainsString('aria-sort="ascending"', $html);
        self::assertStringContainsString('list-sort-reset', $html);
        self::assertStringContainsString('sort=-price', $html, 'the active header toggles');

        $last = self::slugs($this->records($this->reboot(), '&sort=price&page=2'));
        self::assertSame(['post-04', 'post-03', 'post-02', 'post-01', 'post-05'], $last, 'page 2 continues the sort, no price last');

        $desc = self::slugs($this->records($this->reboot(), '&sort=-price'));
        self::assertSame(['post-01', 'post-02'], array_slice($desc, 0, 2));
    }

    public function testTheSortSurvivesFiltersAndPagerLinks(): void
    {
        $html = $this->records($this->app(), '&sort=-publishedat&f%5Bcategory%5D=film');
        self::assertSame(['post-30', 'post-27', 'post-24'], array_slice(self::slugs($html), 0, 3));
        self::assertMatchesRegularExpression('~<input type="hidden" name="sort" value="-publishedat">~', $html, 'filter form keeps it');

        $paged = $this->records($this->reboot(), '&sort=title');
        self::assertMatchesRegularExpression('~href="[^"]*sort=title[^"]*page=2[^"]*"~', $paged, 'pager keeps it');
        self::assertMatchesRegularExpression('~data-dir="reversed"[^>]*|href="[^"]*dir=reversed[^"]*"~', $paged);
        self::assertDoesNotMatchRegularExpression('~href="[^"]*dir=reversed[^"]*sort=~', $paged, 'direction pills drop the column sort');
    }

    public function testCustomStreamsShowColumnsWithoutSorting(): void
    {
        $html = $this->records($this->app('custom'), '&sort=price');
        self::assertSame(['Category', 'Price', 'Date', 'Author', 'Status'], self::headers($html));
        self::assertStringNotContainsString('class="th-sort', $html);
        self::assertSame(['post-01', 'post-02', 'post-03'], array_slice(self::slugs($html), 0, 3), 'Sort: order, ?sort ignored');
        self::assertStringContainsString('class="drag-handle"', $html, 'dragging stays');
    }

    public function testWithoutListThePanelIsUnchanged(): void
    {
        $html = $this->records($this->app('', false), '&sort=price');
        self::assertStringNotContainsString('class="tree-head rec-head', $html);
        self::assertStringContainsString('<span class="tpl">article</span>', $html);
        self::assertSame(['post-30', 'post-29'], array_slice(self::slugs($html), 0, 2), '?sort ignored');
    }
}
