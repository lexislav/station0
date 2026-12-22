<?php

declare(strict_types=1);

namespace Station0\Tests\Service;

use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use Station0\Service\AccessPolicy;
use Station0\Service\CollectionRepository;
use Station0\Service\ContentIndex;
use Station0\Service\ContentQuery;
use Station0\Service\ContentRepository;
use Station0\Service\Languages;
use Station0\Service\QueryResult;
use Station0\Service\RelationIndex;

/**
 * Content query (pages(), collection(name, {...}), referrers()) and the
 * reverse-relation store: filters, sorting, paging, visibility, members-only,
 * translations, no content file parsed for a query, relations from page
 * fields, item fields, block fields and list sub-fields kept in step with
 * the content. Each "request" is a new ContentIndex + repositories on the
 * same cache dir.
 */
final class ContentQueryTest extends TestCase
{
    private string $root;
    private string $pages;
    private string $collections;
    private string $cache;
    private array $languages = [];
    private array $access = ['mode' => 'public'];
    /** Wire AccessPolicy to the index (fast path + memo), as Bootstrap does. */
    private bool $indexedAccess = false;
    /** findPage() calls of the last query()'s AccessPolicy. */
    private int $lookups = 0;

    protected function setUp(): void
    {
        $this->root        = sys_get_temp_dir() . '/s0-query-' . bin2hex(random_bytes(6));
        $this->pages       = $this->root . '/pages';
        $this->collections = $this->root . '/collections';
        $this->cache       = $this->root . '/cache';
        foreach ([$this->pages, $this->collections, $this->cache] as $d) {
            mkdir($d, 0775, true);
        }

        $this->page('/', 'Home', 'Welcome');
        $this->page('/blog', 'Blog', 'Posts', "AllowedChildTemplates: article\nChildOrder: custom\n");
        $this->page('/blog/alpha', 'Alpha', 'A', "Template: article\nPublishedAt: 2026-01-10\nCategory: news\nPrice: 9,5\nTags:\n  - php\n  - cms\nAuthor_ref: eva\n", 'article');
        $this->page('/blog/beta', 'Beta', 'B', "Template: article\nPublishedAt: 2026-03-02\nCategory: guides\nPrice: 120\nTags:\n  - twig\nAuthor_ref: adam\n", 'article');
        $this->page('/blog/gamma', 'Gamma', 'C', "Template: article\nPublishedAt: 2026-02-15\nCategory: News\nPrice: 30\nAuthor_ref: eva\n", 'article');
        $this->page('/blog/draft', 'Draft post', 'D', "Template: article\nStatus: draft\nCategory: news\nAuthor_ref: eva\n", 'article');
        $this->page('/blog/later', 'Later post', 'L', "Template: article\nPublishAt: 2999-01-01 00:00\nCategory: news\n", 'article');
        $this->page('/blog/hidden', 'Unlisted post', 'U', "Template: article\nListing: unlisted\nPublishedAt: 2026-04-01\nCategory: news\n", 'article');
        $this->page('/blog/alpha/notes', 'Alpha notes', 'N', "PublishedAt: 2026-05-01\n");
        $this->page('/club', 'Club', 'Members', "Access: members\n");
        $this->page('/club/secret', 'Secret', 'S', "Template: article\nCategory: news\nPublishedAt: 2026-06-01\n", 'article');
        $this->page('/links', 'Links', "- type: related\n  items:\n    - page: /blog/beta\n    - page: /blog/gamma\n- type: text\n  body: plain\n");

        $this->item('people', 'eva', 'Eva', "Role: editor\nSort: 2\nHome: /blog\n");
        $this->item('people', 'adam', 'Adam', "Role: writer\nSort: 1\n");
        $this->item('people', 'zoe', 'Zoe', "Role: editor\nStatus: draft\n");
        file_put_contents($this->collections . '/people/_collection.yaml', "label: People\nfields:\n  role: { type: text }\n  home: { type: select, options_from: pages }\n");
        $this->age($this->root);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    // ─── Filtering ───

    public function testTemplateParentAndDefaultOrder(): void
    {
        $this->assertSame(['/blog/alpha', '/blog/beta', '/blog/gamma'], $this->paths($this->query()->pages(['parent' => '/blog', 'template' => 'article'])));
        // Deep: descendants, unlisted / draft / scheduled / gated left out.
        $this->assertSame(['/blog/alpha', '/blog/alpha/notes', '/blog/beta', '/blog/gamma'], $this->paths($this->query()->pages(['parent' => '/blog', 'deep' => true])));
        $this->assertContains('/blog/hidden', $this->paths($this->query()->pages(['parent' => '/blog', 'includeUnlisted' => true])));
    }

    public function testWhereEqualityIsCaseInsensitiveAndListsMatchAnyElement(): void
    {
        $q = $this->query();
        $this->assertSame(['/blog/alpha', '/blog/gamma'], $this->paths($q->pages(['template' => 'article', 'where' => ['category' => 'news']])));
        $this->assertSame(['/blog/alpha'], $this->paths($q->pages(['where' => ['tags' => 'PHP']])));
        $this->assertSame(['/blog/alpha', '/blog/beta'], $this->paths($q->pages(['where' => ['tags' => ['cms', 'twig']]])));
        $this->assertSame(['/blog/beta'], $this->paths($q->pages(['template' => 'article', 'where' => ['category' => ['!=' => 'news']]])));
    }

    public function testComparisonOperatorsAreNumericAware(): void
    {
        $q = $this->query();
        $this->assertSame(['/blog/beta', '/blog/gamma'], $this->paths($q->pages(['where' => ['price' => ['>' => 10]]])));
        $this->assertSame(['/blog/alpha', '/blog/gamma'], $this->paths($q->pages(['where' => ['price' => ['>=' => '9.5', '<=' => 30]]])));
        $this->assertSame(['/blog/beta', '/blog/gamma'], $this->paths($q->pages(['where' => ['publishedat' => ['>=' => '2026-02-01'], 'template' => 'article']])));
        $this->assertSame(['/blog/alpha'], $this->paths($q->pages(['where' => ['tags' => ['contains' => 'cm']]])));
        $this->assertSame(['/blog/gamma'], $this->paths($q->pages(['template' => 'article', 'where' => ['tags' => ['exists' => false]]])));
        $this->assertSame(['/blog/beta'], $this->paths($q->pages(['where' => ['category' => ['in' => ['guides', 'x']], 'title' => ['nin' => 'gamma']]])));
        $this->assertSame(['/blog/alpha'], $this->paths($q->pages(['where' => ['category' => ['in' => ['news']], 'title' => ['nin' => ['gamma']]]])));
    }

    public function testSortAndPaging(): void
    {
        $q = $this->query();
        $res = $q->pages(['template' => 'article', 'sort' => '-publishedat']);
        $this->assertSame(['/blog/beta', '/blog/gamma', '/blog/alpha'], $this->paths($res));
        // Numeric sort: 9,5 < 30 < 120 (not lexical).
        $this->assertSame(['/blog/alpha', '/blog/gamma', '/blog/beta'], $this->paths($q->pages(['template' => 'article', 'sort' => 'price'])));
        // Several keys: guides before news, then newest first.
        $this->assertSame(['/blog/beta', '/blog/gamma', '/blog/alpha'], $this->paths($q->pages(['template' => 'article', 'sort' => ['category', '-publishedat']])));

        $page2 = $q->pages(['template' => 'article', 'sort' => '-publishedat', 'limit' => 2, 'page' => 2]);
        $this->assertInstanceOf(QueryResult::class, $page2);
        $this->assertSame(['/blog/alpha'], $this->paths($page2));
        $this->assertSame(3, $page2->total);
        $this->assertSame(2, $page2->page);
        $this->assertSame(2, $page2->pageCount);
        $this->assertSame(2, $page2->offset);
        $this->assertFalse($page2->hasNext());
        $this->assertTrue($page2->hasPrevious());
        $this->assertCount(1, $page2);

        $off = $q->pages(['template' => 'article', 'sort' => '-publishedat', 'limit' => 1, 'offset' => 1]);
        $this->assertSame(['/blog/gamma'], $this->paths($off));
        $this->assertTrue($off->hasNext());
        $this->assertSame(0, $q->pages(['where' => ['category' => 'nothing']])->pageCount);
    }

    public function testChildOrderModesAndTheStreamDefault(): void
    {
        $q = $this->query();
        $this->assertSame(['/blog/beta', '/blog/gamma', '/blog/alpha'], $this->paths($q->pages(['parent' => '/blog', 'template' => 'article', 'sort' => 'date-desc'])));
        $this->assertSame(['/blog/alpha', '/blog/gamma', '/blog/beta'], $this->paths($q->pages(['template' => 'article', 'sort' => 'date-asc'])));
        $this->assertSame(['/blog/gamma', '/blog/beta', '/blog/alpha'], $this->paths($q->pages(['parent' => '/blog', 'template' => 'article', 'sort' => 'title-desc', 'limit' => 3])));
        // Without ChildOrder a stream lists newest first — and so does pages({parent}).
        $this->page('/blog', 'Blog', 'Posts', "AllowedChildTemplates: article\n");
        $this->assertSame(['/blog/beta', '/blog/gamma', '/blog/alpha'], $this->paths($this->query()->pages(['parent' => '/blog', 'template' => 'article'])));
    }

    public function testMembersOnlyPagesNeedASignedInVisitor(): void
    {
        $this->access = ['mode' => 'public'];
        $q = $this->query();
        $this->assertNotContains('/club/secret', $this->paths($q->pages(['template' => 'article'])));
        $this->assertContains('/club/secret', $this->paths($q->pages(['template' => 'article'], true)));
        $this->assertContains('/club/secret', $this->paths($q->pages(['template' => 'article', 'includeGated' => true])));
    }

    public function testCollectionItems(): void
    {
        $q = $this->query();
        $this->assertSame(['adam', 'eva'], $this->slugs($q->items('people')));
        $this->assertSame(['eva'], $this->slugs($q->items('people', ['where' => ['role' => 'editor']])));
        $res = $q->items('people', ['sort' => '-title', 'limit' => 1]);
        $this->assertSame(['eva'], $this->slugs($res));
        $this->assertSame(2, $res->total);
    }

    public function testQueryParsesNoContentFile(): void
    {
        // First request builds + stores the index (both sections).
        $warm = $this->query();
        $warm->pages(['template' => 'article']);
        $warm->items('people');
        [$pages, $items, $index] = $this->repos();
        $q = new ContentQuery($pages, $items, new AccessPolicy(['mode' => 'public'], fn (string $p) => $pages->in('')->find($p)));
        $res = $q->pages(['template' => 'article', 'where' => ['category' => 'news'], 'sort' => '-publishedat', 'limit' => 1]);
        $q->items('people', ['where' => ['role' => 'editor']]);
        $this->assertSame(['/blog/gamma'], $this->paths($res));
        $this->assertSame(0, $index->parsedCount());
    }

    public function testTranslations(): void
    {
        $this->languages = ['cs' => ['label' => 'Česky'], 'en' => ['label' => 'English']];
        file_put_contents($this->pages . '/blog/alpha/article.en.txt', "Title: Alpha EN\nCategory: updates\n---\nA en\n");
        file_put_contents($this->pages . '/blog/beta/article.en.txt', "Title: Beta EN\n---\nB en\n");
        $en = $this->query('en');
        // '404' fallback: untranslated pages are left out; translated keys win.
        $this->assertSame(['/blog/alpha', '/blog/beta'], $this->paths($en->pages(['template' => 'article'])));
        $this->assertSame(['/blog/alpha'], $this->paths($en->pages(['where' => ['category' => 'updates']])));
        $this->assertSame(['Beta EN'], array_map(fn ($p) => $p->title, $en->pages(['where' => ['category' => 'guides']])->items));
        $this->assertSame(['/blog/alpha', '/blog/gamma'], $this->paths($this->query('cs')->pages(['where' => ['category' => 'news'], 'template' => 'article'])));
    }

    // ─── Relations ───

    public function testReferrersFromPageFieldsItemFieldsAndBlocks(): void
    {
        $q = $this->query();
        // Page field `author_ref` (options_from: collection:people) → item people/eva; the draft is left out.
        $this->assertSame(['/blog/alpha', '/blog/gamma'], $this->paths($q->referrers('people/eva')));
        // A list sub-field of a block (options_from: pages) and an item field point at pages.
        $this->assertSame(['/links'], $this->paths($q->referrers('/blog/beta')));
        $blogRefs = $q->referrers('/blog');
        $this->assertSame(['eva'], array_map(fn ($i) => $i->slug, $blogRefs->items));
        // Options: kind, via, references in pages() / collection().
        $this->assertSame([], $q->referrers('/blog', ['kind' => 'page'])->items);
        $this->assertSame(['/links'], $this->paths($q->referrers('/blog/gamma', ['via' => 'items'])));
        $this->assertSame([], $q->referrers('/blog/gamma', ['via' => 'author_ref'])->items);
        $this->assertSame(['/blog/alpha'], $this->paths($q->pages(['references' => 'people/eva', 'where' => ['tags' => 'php']])));
        $this->assertSame(['eva'], $this->slugs($q->items('people', ['references' => '/blog'])));

        // Admin view: any state, with the fields.
        $used = $q->usedBy('item', 'people/eva');
        $this->assertSame(['/blog/alpha', '/blog/draft', '/blog/gamma'], array_column($used, 'path'));
        $this->assertSame(['author_ref'], $used[0]['fields']);
        $this->assertSame(['related.items'], $q->usedBy('page', '/blog/beta')[0]['fields']);
    }

    public function testRelationsFollowContentChanges(): void
    {
        $this->assertSame(['/blog/alpha', '/blog/gamma'], $this->paths($this->query()->referrers('people/eva')));
        $this->page('/blog/gamma', 'Gamma', 'C', "Template: article\nPublishedAt: 2026-02-15\nAuthor_ref: adam\n", 'article');
        $this->page('/blog/delta', 'Delta', "- type: related\n  items:\n    - page: /blog/beta\n", "Template: article\nAuthor_ref: eva\n", 'article');
        exec('rm -rf ' . escapeshellarg($this->pages . '/links'));
        $q = $this->query();
        $this->assertSame(['/blog/alpha', '/blog/delta'], $this->paths($q->referrers('people/eva')));
        $this->assertSame(['/blog/delta'], $this->paths($q->referrers('/blog/beta')));
    }

    public function testRelationsPerLanguage(): void
    {
        $this->languages = ['cs' => ['label' => 'Česky'], 'en' => ['label' => 'English'], '_fallback' => 'content'];
        // The English alpha names another author; gamma has no translation (default text).
        file_put_contents($this->pages . '/blog/alpha/article.en.txt', "Title: Alpha EN\nAuthor_ref: adam\n---\n");
        $this->assertSame(['/blog/gamma'], $this->paths($this->query('en')->referrers('people/eva')));
        $this->assertSame(['/blog/alpha', '/blog/beta'], $this->paths($this->query('en')->referrers('people/adam')));
        $this->assertSame(['/blog/alpha', '/blog/gamma'], $this->paths($this->query('cs')->referrers('people/eva')));
    }

    public function testMembersOnlyReferrersAreHidden(): void
    {
        $this->access = ['mode' => 'public'];
        $this->page('/club/secret', 'Secret', 'S', "Template: article\nAuthor_ref: eva\n", 'article');
        $this->assertNotContains('/club/secret', $this->paths($this->query()->referrers('people/eva')));
        $this->assertContains('/club/secret', $this->paths($this->query()->referrers('people/eva', [], true)));
    }

    public function testTargetFromValue(): void
    {
        $this->assertSame(['item', 'people/eva'], RelationIndex::target('collection:people', 'eva'));
        $this->assertSame(['item', 'people/eva'], RelationIndex::target('collections:people,teams', 'people/eva'));
        $this->assertSame(['page', '/blog/alpha'], RelationIndex::target('pages:/blog', 'blog/alpha/'));
        $this->assertNull(RelationIndex::target('collection:people', ''));
        $this->assertNull(RelationIndex::target('collections', 'nope'));
    }

    // ─── Speed: access fast path, children() memo, counts and facets (0.30) ───

    public function testPublicSiteWithoutMembersPagesNeedsNoAccessLookups(): void
    {
        $this->indexedAccess = true;
        $this->page('/club', 'Club', 'Members', ''); // no `Access: members` anywhere
        $q = $this->query();
        $this->assertContains('/club/secret', $this->paths($q->pages(['template' => 'article'])));
        $this->assertSame(0, $this->lookups);
    }

    public function testIndexedAccessGivesTheSameAnswersWithFewerLookups(): void
    {
        $this->page('/blog/members-only', 'Gated', 'G', "Template: article\nAccess: members\nCategory: news\n", 'article');
        $this->page('/blog/members-only/sub', 'Gated sub', 'G', "Template: article\nCategory: news\n", 'article');
        $this->page('/club/open', 'Open', 'O', "Template: article\nAccess: public\nCategory: news\n", 'article');
        foreach ([['mode' => 'public'], ['mode' => 'members', 'public' => ['/', '/blog/*']], ['mode' => 'members']] as $access) {
            $this->access = $access;
            $answers = [];
            foreach ([false, true] as $indexed) {
                $this->indexedAccess = $indexed;
                $q = $this->query();
                $answers[] = [
                    $this->paths($q->pages(['deep' => true, 'includeUnlisted' => true])),
                    $this->paths($q->pages(['parent' => '/blog'])),
                    $this->paths($q->pages(['template' => 'article', 'includeGated' => true])),
                    $this->paths($q->pages(['template' => 'article'], true)),
                ];
            }
            $this->assertSame($answers[0], $answers[1], json_encode($access));
        }
        // Members mode: each folder resolved once per request (siblings share their parent's answer).
        $this->indexedAccess = true;
        $q = $this->query();
        $q->pages(['parent' => '/blog']);
        $q->pages(['parent' => '/blog']);
        $this->assertLessThanOrEqual(1, $this->lookups, 'the children are in hand, only /blog is looked up');
        $this->assertSame([], $this->paths($q->pages(['parent' => '/blog/members-only'])));
        $this->assertSame(['/club/open'], $this->paths($q->pages(['parent' => '/club'])));
    }

    public function testAccessMemoFollowsPageWrites(): void
    {
        $this->indexedAccess = true;
        [$pages, $items, $index] = $this->repos();
        $access = new AccessPolicy(['mode' => 'public'], fn (string $p) => $pages->in('')->find($p), $index);
        $q = new ContentQuery($pages, $items, $access);
        $blog = $pages->find('/blog');
        $blog->extra['access'] = 'public';
        $pages->save($blog);
        $club = $pages->find('/club');
        $this->assertTrue($access->pageRequiresMember('/club/secret'));
        $club->extra['access'] = 'public';
        $pages->save($club);
        $this->assertFalse($access->pageRequiresMember('/club/secret'), 'no page is gated any more');
        $this->assertContains('/club/secret', $this->paths($q->pages(['template' => 'article'])));
        $blog->extra['access'] = 'members';
        $pages->save($blog);
        $this->assertTrue($access->pageRequiresMember('/blog/alpha/notes'), 'inherited after the save');
        $this->assertSame([], $this->paths($q->pages(['parent' => '/blog'])));
    }

    public function testChildrenAreMemoizedButFollowWritesAndHandOutCopies(): void
    {
        [$pages] = $this->repos();
        $first = $pages->children('/blog');
        $this->assertSame(['/blog/alpha', '/blog/beta', '/blog/gamma'], $this->paths($first));
        $first[0]->title = 'Changed by a caller';
        $first[0]->parent->title = 'Parent changed by a caller';
        $again = $pages->children('/blog');
        $this->assertSame('Alpha', $again[0]->title);
        $this->assertSame('Blog', $again[0]->parent->title);
        $this->assertNotSame($first[0], $again[0]);

        $pages->save(new \Station0\Service\Page(slug: 'delta', title: 'Delta', body: 'x', sort: 4), $this->pages . '/blog/delta/page.txt');
        // Custom order: `Sort: 4` before the unsorted pages.
        $this->assertSame(['/blog/delta', '/blog/alpha', '/blog/beta', '/blog/gamma'], $this->paths($pages->children('/blog')));
        $pages->move($pages->find('/blog/beta'), '/links');
        $this->assertSame(['/blog/delta', '/blog/alpha', '/blog/gamma'], $this->paths($pages->children('/blog')));
        $this->assertSame(['/links/beta'], $this->paths($pages->children('/links')));
        $gamma = $pages->find('/blog/gamma');
        $gamma->status = 'draft';
        $pages->save($gamma);
        $this->assertSame(['/blog/delta', '/blog/alpha'], $this->paths($pages->children('/blog')));
        // An order override is memoized apart.
        $this->assertSame(['/blog/alpha', '/blog/delta'], $this->paths($pages->children('/blog', false, 'title-asc')));
        $this->assertSame(['/blog/delta', '/blog/alpha'], $this->paths($pages->children('/blog')));
    }

    public function testCountOnly(): void
    {
        $res = $this->query()->pages(['parent' => '/blog', 'template' => 'article', 'where' => ['category' => 'news'], 'count' => true]);
        $this->assertSame(2, $res->total);
        $this->assertCount(0, $res);
        $this->assertSame(2, $this->query()->items('people', ['count' => true])->total);
    }

    public function testFacetsCountEachFieldUnderTheOtherFilters(): void
    {
        $q   = $this->query();
        $res = $q->pages([
            'template' => 'article',
            'where'    => ['category' => 'news', 'tags' => 'php'],
            'facets'   => ['category', 'Tags', 'author_ref'],
        ]);
        $this->assertSame(['/blog/alpha'], $this->paths($res));
        // category: under tags = php only (alpha: news).
        $this->assertSame(['news' => 1], $res->facets['category']);
        // tags: under category = news (alpha php + cms, gamma none) — each list value counts.
        $this->assertSame(['cms' => 1, 'php' => 1], $res->facets['tags']);
        // A facet without a condition counts the matches.
        $this->assertSame(['eva' => 1], $res->facets['author_ref']);
        $this->assertSame(1, $res->facet('TAGS', ' PHP '));
        $this->assertSame(0, $res->facet('tags', 'twig'));

        // No filter: every value; "News" and "news" are one value; most frequent first.
        $all = $q->pages(['template' => 'article', 'facets' => 'category', 'count' => true]);
        $this->assertSame(['news' => 2, 'guides' => 1], $all->facets['category']);
        $this->assertSame(3, $all->total);
        $this->assertSame(['facets', 'items', 'total', 'limit', 'offset', 'page', 'pageCount'], array_keys($all->jsonSerialize()));

        $people = $q->items('people', ['where' => ['role' => 'editor'], 'facets' => ['role']]);
        $this->assertSame(['editor' => 1, 'writer' => 1], $people->facets['role']);
        $this->assertSame(['eva'], $this->slugs($people));
    }

    public function testFailingSchemaLookupKeepsRelationsInsideLayoutColumns(): void
    {
        $this->page('/layout', 'Layout', <<<'YAML'
            - type: columns
              layout: 1-1
              columns:
                - blocks:
                    - type: related
                      items:
                        - page: /blog/beta
                - blocks:
                    - type: broken
                      page: /blog/beta
            YAML);
        $log    = new TestHandler();
        $schema = fn (string $kind, string $name): array => match (true) {
            $kind === 'columns', $name === 'broken' => throw new \RuntimeException('bad schema'),
            default => ($this->schema())($kind, $name),
        };
        [$pages, $items, $index] = $this->repos();
        $relations = new RelationIndex($index, $pages, $items, null, $schema, null, null, new Logger('test', [$log]));

        $found = array_column($relations->referrers('page', '/blog/beta'), 'fields', 'path');
        $this->assertSame(['related.items'], $found['/layout'] ?? null);
        // Logged once per schema, not once per document.
        $messages = array_map(fn ($r) => $r->message, $log->getRecords());
        $this->assertSame(array_unique($messages), $messages);
        $this->assertContains("Relations: schema of block 'broken' not readable: bad schema", $messages);
        $this->assertContains("Relations: schema of columns 'page' not readable: bad schema", $messages);
    }

    public function testBlocksNotAllowedInColumnsAreStillLeftOut(): void
    {
        $this->page('/layout', 'Layout', "- type: columns\n  columns:\n    - blocks:\n        - type: related\n          items:\n            - page: /blog/beta\n");
        [$pages, $items, $index] = $this->repos();
        // schema() answers [] for `columns`: no Layout on this template.
        $relations = new RelationIndex($index, $pages, $items, null, $this->schema());
        $this->assertNotContains('/layout', array_column($relations->referrers('page', '/blog/beta'), 'path'));
    }

    // ─── Helpers ───

    private function query(?string $lang = null): ContentQuery
    {
        [$pages, $items, $index] = $this->repos($lang);
        $this->lookups = 0;
        $find      = function (string $p) use ($pages) {
            $this->lookups++;
            return $pages->in('')->find($p);
        };
        $access    = $this->access === [] ? null : new AccessPolicy($this->access, $find, $this->indexedAccess ? $index : null);
        $relations = new RelationIndex($index, $pages, $items, $this->cache . '/' . RelationIndex::FILE, $this->schema(), null, $this->langs($lang));
        return new ContentQuery($pages, $items, $access, $relations);
    }

    private function schema(): \Closure
    {
        return fn (string $kind, string $name): array => match ("{$kind}:{$name}") {
            'template:article' => [
                ['name' => 'author_ref', 'type' => 'select', 'options_from' => 'collection:people'],
                ['name' => 'category', 'type' => 'text'],
            ],
            'block:related' => [
                ['name' => 'items', 'type' => 'list', 'item_fields' => [
                    ['name' => 'page', 'type' => 'select', 'options_from' => 'pages:/blog'],
                ]],
            ],
            default => [],
        };
    }

    /** @return array{ContentRepository, CollectionRepository, ContentIndex} */
    private function repos(?string $lang = null): array
    {
        $langs = $this->langs($lang);
        $index = new ContentIndex($this->pages, $this->collections, $langs, null, null, $this->cache);
        return [
            new ContentRepository($this->pages, null, null, $langs, null, null, $index),
            new CollectionRepository($this->collections, $langs, null, $index),
            $index,
        ];
    }

    private function langs(?string $current = null): Languages
    {
        $config = $this->languages;
        $fallback = $config['_fallback'] ?? '404';
        unset($config['_fallback']);
        $langs = new Languages($config, $fallback);
        if ($current !== null && $langs->enabled()) {
            $langs->setCurrent($current);
        }
        return $langs;
    }

    /** @return list<string> */
    private function paths(iterable $res): array
    {
        $out = [];
        foreach ($res as $p) {
            $out[] = $p->urlPath;
        }
        return $out;
    }

    /** @return list<string> */
    private function slugs(iterable $res): array
    {
        $out = [];
        foreach ($res as $i) {
            $out[] = $i->slug;
        }
        return $out;
    }

    private function page(string $path, string $title, string $body, string $front = '', string $file = 'page'): void
    {
        $dir = rtrim($this->pages . $path, '/');
        @mkdir($dir, 0775, true);
        foreach (glob($dir . '/*.txt') ?: [] as $old) {
            if (substr_count(basename($old), '.') === 1) {
                unlink($old);
            }
        }
        file_put_contents("{$dir}/{$file}.txt", "Title: {$title}\n{$front}---\n{$body}\n");
    }

    private function item(string $collection, string $slug, string $title, string $front): void
    {
        @mkdir("{$this->collections}/{$collection}/{$slug}", 0775, true);
        file_put_contents("{$this->collections}/{$collection}/{$slug}/item.txt", "Title: {$title}\n{$front}---\n");
    }

    private function age(string $path, int $seconds = 10): void
    {
        $t  = time() - $seconds;
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST,
        );
        foreach ($it as $f) {
            touch((string) $f, $t);
        }
        touch($path, $t);
    }

    /** Relations come from what the page renders as blocks (BodyBlocks::parse()). */
    public function testRelationsReadABodyLikeThePageRendersIt(): void
    {
        $related = "- type: related\n  items:\n    - page: /blog/alpha\n";
        $this->page('/flow', 'Flow list', '[{type: related, items: [{page: /blog/alpha}]}]');
        $this->page('/mixed', 'Mixed list', "- type: text\n  body: A\n- body: B\n- words\n" . $related);
        $this->page('/text', 'Markdown', "- Price: 10\n" . $related);
        $this->assertSame(['/flow', '/mixed'], $this->paths($this->query()->referrers('/blog/alpha')));
    }
}
