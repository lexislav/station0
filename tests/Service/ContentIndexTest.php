<?php

declare(strict_types=1);

namespace Station0\Tests\Service;

use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use Station0\Service\CollectionItem;
use Station0\Service\CollectionRepository;
use Station0\Service\ContentIndex;
use Station0\Service\ContentRepository;
use Station0\Service\Languages;
use Station0\Service\Page;

/**
 * The compiled content index: listings without parsing files, freshness in
 * both check modes, writes through the repositories, a broken index file.
 * Each "request" is a new ContentIndex + repositories on the same cache dir.
 */
final class ContentIndexTest extends TestCase
{
    private string $root;
    private string $pages;
    private string $collections;
    private string $cache;

    protected function setUp(): void
    {
        $this->root        = sys_get_temp_dir() . '/s0-index-' . bin2hex(random_bytes(6));
        $this->pages       = $this->root . '/pages';
        $this->collections = $this->root . '/collections';
        $this->cache       = $this->root . '/cache';
        mkdir($this->pages, 0775, true);
        mkdir($this->collections . '/products', 0775, true);
        mkdir($this->cache, 0775, true);

        $this->page('/', 'Home');
        $this->page('/blog', 'Blog', "Sort: 1\n");
        $this->page('/blog/first', 'First', "Sort: 1\n");
        $this->page('/blog/second', 'Second', "Sort: 2\n");
        $this->page('/blog/draft', 'Draft', "Status: draft\n");
        $this->page('/about', 'About', "Sort: 2\n");
        file_put_contents($this->collections . '/products/_collection.yaml', "label: Products\n");
        $this->item('products', 'alpha', 'Alpha');
        $this->item('products', 'beta', 'Beta');
        // Everything above is "older" than the index built in the tests.
        $this->age($this->root);
    }

    protected function tearDown(): void
    {
        exec('chmod -R u+rwx ' . escapeshellarg($this->root) . ' 2>/dev/null; rm -rf ' . escapeshellarg($this->root));
    }

    private function page(string $path, string $title, string $front = '', string $template = 'page'): void
    {
        $dir = rtrim($this->pages . $path, '/');
        @mkdir($dir, 0775, true);
        file_put_contents("{$dir}/{$template}.txt", "Title: {$title}\n{$front}---\nBody of {$title}\n");
    }

    private function item(string $collection, string $slug, string $title, string $front = ''): void
    {
        @mkdir("{$this->collections}/{$collection}/{$slug}", 0775, true);
        file_put_contents("{$this->collections}/{$collection}/{$slug}/item.txt", "Title: {$title}\n{$front}---\nItem {$title}\n");
    }

    /** Backdate every file and folder so the racy-timestamp rule does not force re-reads. */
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
        clearstatcache();
    }

    private function index(string $check = ContentIndex::CHECK_MTIME, ?Languages $languages = null, ?Logger $logger = null, ?string $cache = null): ContentIndex
    {
        clearstatcache();
        return new ContentIndex($this->pages, $this->collections, $languages, null, $logger, $cache ?? $this->cache, $check);
    }

    /** @return array{ContentRepository, CollectionRepository, ContentIndex} */
    private function request(string $check = ContentIndex::CHECK_MTIME, ?Languages $languages = null): array
    {
        $index = $this->index($check, $languages);
        return [
            new ContentRepository($this->pages, null, null, $languages, null, null, $index),
            new CollectionRepository($this->collections, $languages, null, $index),
            $index,
        ];
    }

    /** @param list<Page|CollectionItem> $list */
    private static function titles(array $list): array
    {
        return array_map(fn ($p) => $p->title, $list);
    }

    // ─────────────────── Reading from the stored index ───────────────────

    public function testFreshIndexAnswersListingsWithoutParsing(): void
    {
        [$pages, $collections, $index] = $this->request();
        self::assertSame(['First', 'Second'], self::titles($pages->children('/blog')));
        self::assertSame(['Alpha', 'Beta'], self::titles($collections->items('products')));
        self::assertGreaterThan(0, $index->parsedCount());
        self::assertFileExists($this->cache . '/' . ContentIndex::INDEX_FILE);

        foreach ([ContentIndex::CHECK_MTIME, ContentIndex::CHECK_VERSION] as $mode) {
            [$pages, $collections, $index] = $this->request($mode);
            self::assertSame(['Blog', 'About'], self::titles($pages->navChildren('/')), $mode);
            self::assertSame(['First', 'Second'], self::titles($pages->children('/blog')), $mode);
            self::assertSame('About', $pages->find('/about')?->title, $mode);
            self::assertCount(6, $pages->all(), $mode);
            self::assertSame(['Alpha', 'Beta'], self::titles($collections->items('products')), $mode);
            self::assertSame('Products', $collections->schema('products')['label'] ?? null, $mode);
            self::assertSame(0, $index->parsedCount(), $mode);
        }
    }

    public function testVersionModeNeverOpensContentFilesForListings(): void
    {
        $this->request(ContentIndex::CHECK_VERSION)[0]->all();
        // Unreadable files: only the index can answer.
        foreach (glob($this->pages . '/blog/*/page.txt') as $file) {
            chmod($file, 0);
        }
        [$pages] = $this->request(ContentIndex::CHECK_VERSION);
        $children = $pages->children('/blog');
        self::assertSame(['First', 'Second'], self::titles($children));
        // A body is read on use — here it cannot be.
        self::assertSame('', @$children[0]->body);
    }

    public function testBodyIsReadOnUseAndMergedForTranslations(): void
    {
        $languages = new Languages(['cs' => ['label' => 'Česky'], 'en' => ['label' => 'English']]);
        file_put_contents($this->pages . '/about/page.en.txt', "Title: About us\nSlug: about-us\n---\nEnglish body\n");
        [$pages] = $this->request(ContentIndex::CHECK_MTIME, $languages);
        $en = $pages->in('en')->find('/about');
        self::assertSame('About us', $en?->title);
        self::assertSame('/about-us', $en->publicPath);
        self::assertSame("English body\n", $en->body);
        self::assertSame(['cs', 'en'], $en->translations);
        self::assertSame('/about', $pages->in('en')->resolvePublicPath('/about-us'));
        self::assertSame("Body of About\n", $pages->in('cs')->find('/about')?->body);
    }

    // ─────────────────── Freshness ───────────────────

    public function testMtimeModePicksUpHandEdits(): void
    {
        $this->request()[0]->all();

        // Same size, same second as the index — still seen (racy timestamps).
        $this->page('/blog/first', 'Fir5t', "Sort: 1\n");
        $this->page('/blog/third', 'Third', "Sort: 3\n");
        unlink($this->pages . '/blog/second/page.txt');
        $this->item('products', 'gamma', 'Gamma');
        file_put_contents($this->collections . '/products/_collection.yaml', "label: Goods\n");

        [$pages, $collections, $index] = $this->request();
        self::assertSame(['Fir5t', 'Third'], self::titles($pages->children('/blog')));
        self::assertSame(['Alpha', 'Beta', 'Gamma'], self::titles($collections->items('products')));
        self::assertSame('Goods', $collections->schema('products')['label']);
        self::assertGreaterThan(0, $index->parsedCount());
    }

    public function testMtimeModeSeesAFolderThatGetsAContentFileLater(): void
    {
        mkdir($this->pages . '/later');
        $this->age($this->pages . '/later', 20);
        $this->request()[0]->all();

        file_put_contents($this->pages . '/later/page.txt', "Title: Later\n---\n");
        self::assertSame('Later', $this->request()[0]->find('/later')?->title);
    }

    public function testVersionModeTrustsTheIndexUntilTheVersionChanges(): void
    {
        $this->request(ContentIndex::CHECK_VERSION)[0]->all();
        $this->page('/blog/first', 'Edited by hand', "Sort: 1\n");

        self::assertSame('First', $this->request(ContentIndex::CHECK_VERSION)[0]->find('/blog/first')?->title);

        ContentIndex::bumpVersion($this->cache);   // console cache:clear
        self::assertSame('Edited by hand', $this->request(ContentIndex::CHECK_VERSION)[0]->find('/blog/first')?->title);
    }

    public function testWritesThroughTheRepositoryReachTheNextRequestInVersionMode(): void
    {
        [$pages, $collections] = $this->request(ContentIndex::CHECK_VERSION);
        $page = $pages->find('/blog/first');
        $page->title = 'Renamed title';
        $pages->save($page);
        $item = $collections->find('products', 'alpha');
        $item->title = 'Alpha 2';
        $collections->save($item);

        [$pages, $collections] = $this->request(ContentIndex::CHECK_VERSION);
        self::assertSame('Renamed title', $pages->find('/blog/first')?->title);
        self::assertSame('Alpha 2', $collections->find('products', 'alpha')?->title);
    }

    public function testWriteBeforeTheIndexIsLoadedIsNotHiddenByTheStoredCopy(): void
    {
        $this->request(ContentIndex::CHECK_VERSION)[0]->all();
        [$pages, , $index] = $this->request(ContentIndex::CHECK_VERSION);
        // A task saving a page it built itself, before any read.
        $page = new Page(slug: 'new', title: 'Brand new', body: 'x');
        $pages->save($page, $this->pages . '/blog/new/page.txt');
        self::assertContains('Brand new', self::titles($pages->children('/blog')));
        self::assertGreaterThan(0, $index->parsedCount());
    }

    // ─────────────────── Writes in the same request ───────────────────

    public function testSameRequestSeesSavesRenamesMovesAndDeletes(): void
    {
        [$pages] = $this->request();
        self::assertSame(['First', 'Second'], self::titles($pages->children('/blog')));

        $pages->save(new Page(slug: 'third', title: 'Third', body: 'x', sort: 3), $this->pages . '/blog/third/page.txt');
        self::assertSame(['First', 'Second', 'Third'], self::titles($pages->children('/blog')));

        $second = $pages->find('/blog/second');
        $pages->rename($second, 'zweite');
        self::assertNull($pages->find('/blog/second'));
        self::assertSame('Second', $pages->find('/blog/zweite')?->title);

        $pages->move($pages->find('/blog/third'), '/about');
        self::assertSame(['First', 'Second'], self::titles($pages->children('/blog')));
        self::assertSame(['Third'], self::titles($pages->children('/about')));

        self::assertTrue($pages->delete('/blog/first'));
        self::assertSame(['Second'], self::titles($pages->children('/blog')));

        $about = $pages->find('/about');
        $about->title = 'About (edited)';
        $pages->save($about);
        self::assertSame('About (edited)', $pages->find('/about')?->title);
        self::assertSame("Body of About\n", $pages->find('/about')?->body);

        // The next request agrees (mtime mode re-checks the touched folders).
        self::assertSame(['Second'], self::titles($this->request()[0]->children('/blog')));
        self::assertSame(['Third'], self::titles($this->request()[0]->children('/about')));
    }

    public function testSameRequestSeesCollectionWrites(): void
    {
        [, $collections] = $this->request();
        self::assertCount(2, $collections->items('products'));

        $collections->save(new CollectionItem(collection: 'products', slug: 'gamma', title: 'Gamma', body: ''));
        self::assertSame(['Alpha', 'Beta', 'Gamma'], self::titles($collections->items('products')));

        $collections->rename($collections->find('products', 'beta'), 'bravo');
        self::assertNull($collections->find('products', 'beta'));
        self::assertSame('Beta', $collections->find('products', 'bravo')?->title);

        self::assertTrue($collections->delete('products', 'alpha'));
        self::assertSame(['Beta', 'Gamma'], self::titles($collections->items('products')));

        $collections->createCollection('news', 'News');
        self::assertContains('news', $collections->names());
        self::assertSame('News', $collections->schema('news')['label'] ?? null);
        $collections->saveSchema('news', ['label' => 'Latest']);
        self::assertSame('Latest', $collections->schema('news')['label']);
    }

    public function testTranslationWritesInTheSameRequest(): void
    {
        $languages = new Languages(['cs' => ['label' => 'Česky'], 'en' => ['label' => 'English']]);
        [$pages] = $this->request(ContentIndex::CHECK_VERSION, $languages);
        $en = $pages->in('en', true)->find('/about');
        self::assertFalse($en->translated);
        $en->title = 'About us';
        $en->translatedSlug = 'about-us';
        $pages->in('en', true)->save($en);

        self::assertSame('About us', $pages->in('en')->find('/about')?->title);
        self::assertSame('/about', $pages->in('en')->resolvePublicPath('/about-us'));
        self::assertTrue($pages->in('en')->deleteTranslation($en, 'en'));
        self::assertFalse($pages->in('en', true)->find('/about')->translated);
    }

    // ─────────────────── Broken / missing index ───────────────────

    public function testBrokenIndexFileIsRebuiltAndLogged(): void
    {
        file_put_contents($this->cache . '/' . ContentIndex::INDEX_FILE, "<?php return [ broken");
        $handler = new TestHandler();
        $index   = $this->index(ContentIndex::CHECK_VERSION, null, new Logger('t', [$handler]));
        $pages   = new ContentRepository($this->pages, null, null, null, null, null, $index);

        self::assertSame(['First', 'Second'], self::titles($pages->children('/blog')));
        self::assertTrue($handler->hasWarningThatContains('Content index unreadable'));
        $data = include $this->cache . '/' . ContentIndex::INDEX_FILE;
        self::assertSame(ContentIndex::FORMAT, $data['format']);
    }

    public function testForeignOrOldIndexIsIgnored(): void
    {
        file_put_contents($this->cache . '/' . ContentIndex::INDEX_FILE, "<?php return ['format' => 0, 'pages' => []];");
        [$pages] = $this->request(ContentIndex::CHECK_VERSION);
        self::assertSame(['First', 'Second'], self::titles($pages->children('/blog')));
    }

    public function testUnwritableCacheStillServesContent(): void
    {
        $handler = new TestHandler();
        $index   = $this->index(ContentIndex::CHECK_MTIME, null, new Logger('t', [$handler]), $this->root . '/missing/file-not-dir');
        file_put_contents($this->root . '/missing', 'a file where the cache dir should be');
        $pages = new ContentRepository($this->pages, null, null, null, null, null, $index);
        self::assertSame(['First', 'Second'], self::titles($pages->children('/blog')));
        self::assertTrue($handler->hasWarningThatContains('not writable'));
    }

    public function testRebuildReparsesEverything(): void
    {
        $this->request()[0]->all();
        $index = $this->index();
        $res   = $index->rebuild();
        self::assertSame(['pages' => 6, 'items' => 2, 'written' => true], $res);
        self::assertSame(9, $index->parsedCount()); // 6 pages + 2 items + 1 schema
    }

    // ─────────────────── Change hook (search) ───────────────────

    public function testChangeListenerGetsChangedFiles(): void
    {
        $this->request()[0]->all();
        $this->request()[1]->items('products');
        $this->page('/blog/first', 'First again', "Sort: 1\n");
        unlink($this->collections . '/products/beta/item.txt');

        $index   = $this->index();
        $changes = [];
        $index->onChange(function (array $c) use (&$changes) {
            array_push($changes, ...$c);
        });
        $index->pageFile($this->pages);
        $index->itemSlugs('products');

        $summary = array_map(fn ($c) => $c['kind'] . ':' . $c['op'] . ':' . basename(dirname($c['path'])), $changes);
        sort($summary);
        self::assertSame(['item:removed:beta', 'page:changed:first'], $summary);
    }

    // ─────────────────── Last-Modified ───────────────────

    public function testNewestReadCoversListedFolders(): void
    {
        [$pages] = $this->request();
        $pages->children('/blog');
        $before = $pages->newestRead();
        self::assertSame(filemtime($this->pages . '/blog'), max($before, filemtime($this->pages . '/blog')));

        // Removing a child changes the listed folder — newestRead must move.
        exec('rm -rf ' . escapeshellarg($this->pages . '/blog/second'));
        [$pages] = $this->request();
        $pages->children('/blog');
        self::assertGreaterThan($before, $pages->newestRead());
    }
}
