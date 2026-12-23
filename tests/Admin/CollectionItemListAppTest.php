<?php

declare(strict_types=1);

namespace Station0\Tests\Admin;

use Delight\Auth\Role;
use Delight\Auth\UserManager;
use PHPUnit\Framework\TestCase;
use Slim\App;
use Station0\Service\ItemList;
use Station0\Tests\Plugin\BootsApp;
use Station0\Tests\Plugin\TestSite;

/**
 * The collection item list as a filtered, paged view (Service\ItemList):
 * search, state and select filters, paging, sorting on top, everything in
 * the URL, and the way back to it from an item's form.
 */
final class CollectionItemListAppTest extends TestCase
{
    use BootsApp;

    /**
     * `books`: $count items book-01… (Sort = number), every 10th a draft,
     * every 3rd genre `poetry` (others `novel`), all `lang: cs`, book-04 also
     * tagged `new` + `sale`, book-05 `sale`, book-06 with a genre that is no
     * longer an option; plus "Čajovna" (slug tea-house). $list = YAML after the fields.
     */
    private function app(int $count = 60, string $list = '', ?int $role = Role::ADMIN, ?\Closure $prepare = null): App
    {
        return $this->boot([], $role, null, function (TestSite $site) use ($count, $list, $prepare): void {
            $site->write('site/content/collections/books/_collection.yaml', <<<YAML
                label: Books
                fields:
                  genre: { type: select, label: Genre, options: { novel: Novels, poetry: Poems, comics: Comics } }
                  tags: { type: select, multiple: true, label: Tags, options: { new: New one, sale: On sale } }
                  lang: { type: select, label: Language, options: { cs: Czech, en: English } }
                  note: { type: text, label: Note }
                {$list}
                YAML);
            for ($i = 1; $i <= $count; $i++) {
                $site->write(sprintf('site/content/collections/books/book-%02d/item.txt', $i), sprintf(
                    "Title: Book %02d\nStatus: %s\nSort: %d\nGenre: %s\nLang: cs\n%s---\nBody\n",
                    $i,
                    $i % 10 === 0 ? 'draft' : 'published',
                    $i,
                    $i === 6 ? 'gone' : ($i % 3 === 0 ? 'poetry' : 'novel'),
                    match ($i) { 4 => "Tags:\n  - new\n  - sale\n", 5 => "Tags:\n  - sale\n", default => '' },
                ));
            }
            $site->write('site/content/collections/books/tea-house/item.txt', "Title: Čajovna\nStatus: published\nSort: 999\nGenre: novel\nLang: cs\n---\n");
            $prepare?->__invoke($site);
        });
    }

    private function html(App $app, string $query = ''): string
    {
        $res = $this->get($app, '/admin/collections/books' . $query);
        self::assertSame(200, $res->getStatusCode());
        return (string) $res->getBody();
    }

    /** @return list<string> slugs of the shown rows */
    private static function slugs(string $html): array
    {
        preg_match_all('~<code class="cell-code">([a-z0-9-]+)</code>~', $html, $m);
        return $m[1];
    }

    public function testPaging(): void
    {
        $app  = $this->app();
        $html = $this->html($app);
        self::assertCount(25, self::slugs($html));
        self::assertSame('book-01', self::slugs($html)[0]);
        self::assertStringContainsString('<span class="page-info">1–25 / 61</span>', $html);
        self::assertStringContainsString('<span class="filter-count">61 items</span>', $html);
        self::assertStringContainsString('href="?page=2" rel="next"', $html);

        $last = $this->html($app, '?page=3');
        self::assertCount(11, self::slugs($last));
        self::assertStringContainsString('href="?page=2" rel="prev"', $last);
        self::assertSame(self::slugs($last), self::slugs($this->html($app, '?page=99')), 'clamped to the last page');

        $all = $this->html($app, '?per=100');
        self::assertCount(61, self::slugs($all));
        self::assertStringNotContainsString('rel="next"', $all);
        self::assertStringContainsString('<a href="?per=50">50</a>', $all, 'a way back from a single long page');
        self::assertStringContainsString('<input type="hidden" name="per" value="100">', $all, 'the filter form keeps the page size');
    }

    public function testSearchIgnoresCaseAndDiacriticsAndFindsSlugs(): void
    {
        $app = $this->app();
        self::assertSame(['tea-house'], self::slugs($this->html($app, '?q=CAJ')));
        self::assertSame(['tea-house'], self::slugs($this->html($app, '?q=%C4%8Dajovna')));
        self::assertSame(['tea-house'], self::slugs($this->html($app, '?q=tea-h')), 'slug');

        $html = $this->html($app, '?q=book+1');
        self::assertCount(10, self::slugs($html));
        self::assertStringContainsString('10 of 61 items', $html);
        self::assertStringContainsString('<input type="search" name="q" value="book 1"', $html);
        self::assertStringContainsString('<a class="filter-clear" href="/admin/collections/books">', $html);
        self::assertStringContainsString('value="&quot;&gt;&lt;b&gt;"', $this->html($app, '?q=%22%3E%3Cb%3E'), 'escaped');
    }

    public function testStateFilter(): void
    {
        $app  = $this->app();
        $html = $this->html($app, '?state=draft');
        self::assertSame(['book-10', 'book-20', 'book-30', 'book-40', 'book-50', 'book-60'], self::slugs($html));
        self::assertMatchesRegularExpression('#<option value="draft" selected>[^<]+\(6\)</option>#', $html);
        self::assertMatchesRegularExpression('#<option value="expired" disabled>[^<]+\(0\)</option>#', $html);
    }

    public function testSelectFilters(): void
    {
        $app  = $this->app();
        $html = $this->html($app);
        self::assertStringContainsString('<option value="poetry">Poems (19)</option>', $html, 'label and count');
        self::assertStringNotContainsString('value="comics"', $html, 'an option no item has');
        self::assertStringContainsString('<option value="gone">gone (not found) (1)</option>', $html);
        self::assertStringNotContainsString('name="f[lang]"', $html, 'every item has the same value: nothing to filter');
        self::assertStringNotContainsString('name="f[note]"', $html, 'selects only');

        self::assertCount(19, self::slugs($this->html($app, '?f%5Bgenre%5D=poetry')));
        self::assertSame(['book-06'], self::slugs($this->html($app, '?f%5Bgenre%5D=gone')));
        self::assertSame(['book-04', 'book-05'], self::slugs($this->html($app, '?f%5Btags%5D=sale')), 'any value of a multiple select');
        self::assertSame(['book-04'], self::slugs($this->html($app, '?f%5Btags%5D=new')));
        self::assertSame(['book-30', 'book-60'], self::slugs($this->html($app, '?f%5Bgenre%5D=poetry&state=draft&q=book')), 'combined');
    }

    public function testSortingOnTopOfFilters(): void
    {
        $app  = $this->app(60, "list:\n  columns: [title, genre, status]\n  sort: -title");
        $html = $this->html($app, '?f%5Bgenre%5D=poetry&page=1');
        self::assertSame(['book-60', 'book-57'], array_slice(self::slugs($html), 0, 2), 'list.sort stays the default');
        self::assertStringContainsString('href="?sort=genre&amp;dir=asc&amp;f%5Bgenre%5D=poetry"', $html);

        $html = $this->html($app, '?sort=title&dir=asc&page=2');
        self::assertSame('book-26', self::slugs($html)[0], 'the whole list is sorted before the slice');
        self::assertStringContainsString('href="?sort=title&amp;dir=desc"', $html, 'another order starts at page 1');
        self::assertStringContainsString('href="?sort=title&amp;dir=asc&amp;page=3" rel="next"', $html);
        self::assertStringContainsString('<input type="hidden" name="sort" value="title">', $html, 'the filter form keeps the order');
        self::assertStringNotContainsString('name="page"', $html, 'and starts at page 1');

        $html = $this->html($app, '?sort=title&dir=asc&q=book');
        self::assertStringContainsString('<a class="filter-clear" href="?sort=title&amp;dir=asc">', $html);
        self::assertMatchesRegularExpression('#list-sort-reset"><a href="\?q=book"#', $html, 'default order keeps the search');
        self::assertStringContainsString("Sort: 1\n", (string) file_get_contents($this->site->dir . '/site/content/collections/books/book-01/item.txt'));
    }

    public function testNoMatchIsNotAnEmptyCollection(): void
    {
        $html = $this->html($this->app(), '?q=nothing-like-this');
        self::assertSame([], self::slugs($html));
        self::assertStringContainsString('No item matches these filters.', $html);
        self::assertStringContainsString('0 of 61 items', $html);
        self::assertStringNotContainsString('No items yet.', $html);
        self::assertStringNotContainsString('class="list-pager"', $html);

        $app = $this->boot([], Role::ADMIN, null, fn (TestSite $site) => $site->write('site/content/collections/books/_collection.yaml', "label: Books\n"));
        $html = $this->html($app);
        self::assertStringContainsString('No items yet.', $html);
        self::assertStringNotContainsString('class="list-filters"', $html);
    }

    public function testShortCollectionsStayQuiet(): void
    {
        $html = $this->html($this->app(ItemList::QUIET_MAX - 1));
        self::assertCount(ItemList::QUIET_MAX, self::slugs($html));
        self::assertStringNotContainsString('class="list-filters"', $html);
        self::assertStringNotContainsString('class="list-pager"', $html);

        // A filter in the URL still works, and can be cleared.
        $html = $this->html($this->reboot(), '?q=caj');
        self::assertSame(['tea-house'], self::slugs($html));
        self::assertStringContainsString('class="filter-clear"', $html);

        $html = $this->html($this->app(ItemList::QUIET_MAX));
        self::assertStringContainsString('class="list-filters"', $html);
        self::assertStringNotContainsString('class="list-pager"', $html, 'one page');
    }

    public function testInvalidParametersAreIgnored(): void
    {
        $app = $this->app();
        foreach (['?q=&state=&f%5Bgenre%5D=&f%5Btags%5D=' /* the form without JavaScript */, '?state=nonsense', '?f%5Bnope%5D=x', '?f=x', '?q%5B%5D=x', '?state%5B%5D=draft', '?f%5Bgenre%5D%5B%5D=novel',
            '?per=7&page=-3', '?per%5B%5D=50&page%5B%5D=2', '?page=abc', '?sort%5B%5D=title&dir%5B%5D=x', '?sort=body'] as $query) {
            $html = $this->html($app, $query);
            self::assertStringContainsString('<span class="page-info">1–25 / 61</span>', $html, $query);
            self::assertStringNotContainsString('class="filter-clear"', $html, $query);
        }
        // A value nobody has (any more): nothing found, the filter is shown and can be cleared.
        $html = $this->html($app, '?f%5Bgenre%5D=western');
        self::assertStringContainsString('No item matches', $html);
        self::assertStringContainsString('<option value="western" selected>western (not found) (0)</option>', $html);
    }

    public function testCollectionWithoutASchema(): void
    {
        $app = $this->boot([], Role::ADMIN, null, function (TestSite $site): void {
            for ($i = 1; $i <= 30; $i++) {
                $site->write(sprintf('site/content/collections/books/b-%02d/item.txt', $i), "Title: B {$i}\nStatus: published\n---\n");
            }
        });
        $html = $this->html($app);
        self::assertCount(25, self::slugs($html));
        self::assertStringContainsString('name="q"', $html);
        self::assertStringNotContainsString('name="state"', $html, 'one state only');
        self::assertSame(['b-07'], self::slugs($this->html($app, '?q=b-07')));
    }

    public function testAContributorNeverLearnsOfHiddenItems(): void
    {
        $this->app(15, prepare: function (TestSite $site): void {
            $site->write('site/content/collections/books/secret/item.txt', "Title: Secret plan\nStatus: draft\nCreatedBy: 4\nGenre: comics\n---\n");
            $site->write('site/content/collections/books/own/item.txt', "Title: Own plan\nStatus: draft\nCreatedBy: 1\nGenre: novel\n---\n");
        });
        self::assertStringContainsString('value="comics"', $this->html($this->reboot()), 'an admin sees it');

        $app = $this->reboot(Role::CONTRIBUTOR);
        $_SESSION[UserManager::SESSION_FIELD_USER_ID] = 1;
        $html = $this->html($app);
        // 16 books − the draft book-10 + the own draft.
        self::assertStringContainsString('<span class="filter-count">16 items</span>', $html);
        self::assertMatchesRegularExpression('#<option value="draft">[^<]+\(1\)</option>#', $html);
        self::assertStringNotContainsString('comics', $html);
        self::assertSame(['own'], self::slugs($this->html($app, '?q=plan')));
        self::assertSame([], self::slugs($this->html($app, '?f%5Bgenre%5D=comics')));
    }

    public function testGroupRolesStillGuardTheList(): void
    {
        $app = $this->app(12, 'roles: [admin]', Role::EDITOR);
        self::assertSame(403, $this->get($app, '/admin/collections/books?q=book')->getStatusCode());
    }

    // ── There and back ─────────────────────────────────────────────────────

    public function testSavingLeadsBackToTheSamePage(): void
    {
        $app  = $this->app();
        $keep = 'q=book&page=2';
        $html = $this->html($app, '?' . $keep);
        $link = '/admin/collections/books/book-26/edit?list=' . rawurlencode($keep);
        self::assertStringContainsString('href="' . $link . '"', $html);
        self::assertStringContainsString('<input type="hidden" name="list_query" value="q=book&amp;page=2">', $html, 'row delete');
        self::assertStringNotContainsString('?list=', $this->html($app), 'nothing to carry on the plain list');

        $form = (string) $this->get($app, $link)->getBody();
        self::assertStringContainsString('<a class="btn" href="/admin/collections/books?q=book&amp;page=2">Cancel</a>', $form);
        self::assertSame(2, substr_count($form, 'name="list_query" value="q=book&amp;page=2"'), 'save + delete forms');

        $back = '/admin/collections/books?' . $keep;
        $data = ['title' => 'Book 26b', 'slug' => 'book-26', 'visibility_status' => 'published', 'list_query' => $keep];
        $res  = $this->post($app, '/admin/collections/books/book-26/update', $data, $link);
        self::assertSame($back, $res->getHeaderLine('Location'));

        $res = $this->post($app, '/admin/collections/books/create', ['title' => 'New', 'list_query' => $keep], $link);
        self::assertSame($back, $res->getHeaderLine('Location'));

        $res = $this->post($app, '/admin/collections/books/book-27/delete', ['list_query' => $keep], $link);
        self::assertSame($back, $res->getHeaderLine('Location'));
        self::assertStringNotContainsString('list_query', (string) file_get_contents($this->site->dir . '/site/content/collections/books/book-26/item.txt'));

        // Refused saves keep it.
        $res  = $this->post($app, '/admin/collections/books/book-28/update', ['base_version' => 'stale'] + $data, $link);
        self::assertSame(409, $res->getStatusCode());
        $html = (string) $res->getBody();
        self::assertStringContainsString('name="list_query" value="q=book&amp;page=2"', $html);
        self::assertStringContainsString('href="/admin/collections/books/book-28/edit?list=' . rawurlencode($keep) . '"', $html, 'Reload');
        $res = $this->post($app, '/admin/collections/books/book-28/delete', ['base_version' => 'stale', 'list_query' => $keep], $link);
        self::assertSame('/admin/collections/books/book-28/edit?conflict=delete&list=' . rawurlencode($keep), $res->getHeaderLine('Location'));
    }

    public function testTheListIsKeptAcrossLanguageTabs(): void
    {
        $app = $this->app(prepare: fn (TestSite $site) => $site->configure(['languages' => ['cs' => ['label' => 'Čeština'], 'en' => ['label' => 'English']]]));
        $keep = '&amp;list=q%3Dbook';
        self::assertStringContainsString('href="/admin/collections/books/book-01/edit?lang=en' . $keep . '"', $this->html($app, '?q=book'), 'badge');
        $url  = '/admin/collections/books/book-01/edit?list=q%3Dbook';
        self::assertStringContainsString('book-01/edit?lang=en' . $keep . '"', (string) $this->get($app, $url)->getBody(), 'tab');

        $res = $this->post($app, '/admin/collections/books/book-01/update?lang=en', ['title' => 'One', 'list_query' => 'q=book'], $url);
        self::assertSame('/admin/collections/books/book-01/edit?lang=en&list=q%3Dbook', $res->getHeaderLine('Location'));
    }

    public function testTheCarriedQueryIsRebuiltFromKnownParameters(): void
    {
        self::assertSame('q=a%20b&state=draft&sort=title&dir=desc&f%5Bgenre%5D=novel&per=50&page=3',
            ItemList::cleanQuery('page=3&per=50&f[genre]=novel&dir=desc&sort=title&state=draft&q=a+b&evil=1'));
        self::assertSame('', ItemList::cleanQuery('per=7&page=1&f=x&q[]=1&f[a][]=1'));
        self::assertSame('', ItemList::cleanQuery(['q' => 'x']));
        self::assertSame('', ItemList::cleanQuery("//evil.example\r\nX: 1"));
        self::assertSame('', ItemList::cleanQuery('q=' . str_repeat('a', 3000)));
    }
}
