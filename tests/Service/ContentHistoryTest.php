<?php

declare(strict_types=1);

namespace Station0\Tests\Service;

use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Station0\Service\CollectionRepository;
use Station0\Service\ContentHistory;
use Station0\Service\ContentRepository;
use Station0\Service\Languages;
use Station0\Service\Page;
use Station0\Support\ContentVersion;
use Station0\Support\Fs;
use Station0\Tests\FullDisk;

/** Recording, depth, rename / move / delete of the history, through the repositories. */
final class ContentHistoryTest extends TestCase
{
    private string $dir;
    private TestHandler $log;
    private ?int $user = 7;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/s0-history-' . bin2hex(random_bytes(5));
        $this->write('pages/page.txt', "Title: Home\n---\nHome\n");
        $this->write('pages/about/page.txt', "Title: About\nSort: 3\n---\nOne\n");
        $this->write('pages/about/team/page.txt', "Title: Team\n---\nTeam one\n");
        $this->write('pages/blog/page.txt', "Title: Blog\n---\n");
        $this->write('collections/people/ann/item.txt', "Title: Ann\n---\nOne\n");
        $this->log = new TestHandler();
    }

    protected function tearDown(): void
    {
        FullDisk::off();
        Fs::removeTree($this->dir);
    }

    private function write(string $path, string $data): void
    {
        @mkdir(dirname($this->dir . '/' . $path), 0775, true);
        file_put_contents($this->dir . '/' . $path, $data);
    }

    private function history(int $keep = 20): ContentHistory
    {
        return new ContentHistory($this->dir . '/history', $this->dir . '/pages', $this->dir . '/collections', $keep,
            fn (): ?int => $this->user, new Logger('t', [$this->log]));
    }

    private function pages(int $keep = 20, ?Languages $languages = null): ContentRepository
    {
        return new ContentRepository($this->dir . '/pages', languages: $languages,
            sharedFields: fn (): array => ['price'], history: $this->history($keep));
    }

    private function saveBody(ContentRepository $pages, string $path, string $body): Page
    {
        $page = $pages->find($path);
        $page->body = $body;
        $pages->save($page);
        return $page;
    }

    /** @return list<string> bodies of the versions, newest first */
    private function bodies(string $path = 'pages/about/page.txt', string $lang = '', int $keep = 20): array
    {
        $h = $this->history($keep);
        return array_map(
            fn (array $v): string => trim($h->version($this->dir . '/' . $path, $lang, $v['id'])['body']),
            $h->versions($this->dir . '/' . $path, $lang),
        );
    }

    /** @return iterable<string, array{mixed, int}> */
    public static function configs(): iterable
    {
        yield 'absent' => [null, ContentHistory::DEFAULT_KEEP];
        yield 'on' => [true, ContentHistory::DEFAULT_KEEP];
        yield 'off' => [false, 0];
        yield 'number' => [5, 5];
        yield 'zero' => [0, 0];
        yield 'env text' => ['8', 8];
        yield 'env off' => ['off', 0];
        yield 'env empty' => ['', ContentHistory::DEFAULT_KEEP];
        yield 'map' => [['keep' => 50], 50];
        yield 'map off' => [['keep' => false], 0];
        yield 'empty map' => [[], ContentHistory::DEFAULT_KEEP];
        yield 'negative' => [-3, 0];
        yield 'huge' => [100000, ContentHistory::MAX_KEEP];
        yield 'nonsense' => ['lots', ContentHistory::DEFAULT_KEEP];
    }

    #[DataProvider('configs')]
    public function testConfig(mixed $config, int $keep): void
    {
        self::assertSame($keep, ContentHistory::keepFrom($config));
    }

    public function testASaveStoresTheReplacedFileByteForByte(): void
    {
        $file = $this->dir . '/pages/about/page.txt';
        $raw  = (string) file_get_contents($file);
        touch($file, 1700000000);
        $pages = $this->pages();
        $this->saveBody($pages, '/about', 'Two');
        $this->saveBody($pages, '/about', 'Three');

        self::assertSame(['Two', 'One'], $this->bodies());
        $versions = $this->history()->versions($file);
        self::assertSame($raw, $this->history()->version($file, '', $versions[1]['id'])['raw']);
        self::assertSame(['at' => 1700000000, 'by' => null, 'action' => ''], array_slice($versions[1], 2), 'from before the history');
        self::assertSame([7, 'save'], [$versions[0]['by'], $versions[0]['action']]);
        self::assertSame([7, 'save'], [$this->history()->live($file, '', $file)['by'], $this->history()->live($file, '', $file)['action']]);
        self::assertNotNull($this->history()->versionByHash($file, '', substr(sha1($raw), 0, 16)));
        self::assertSame([], glob($this->dir . '/pages/about/.*.tmp') ?: []);
    }

    public function testDepth(): void
    {
        $pages = $this->pages(3);
        foreach (range(2, 8) as $n) {
            $this->saveBody($pages, '/about', "Body {$n}");
        }
        self::assertSame(['Body 7', 'Body 6', 'Body 5'], $this->bodies(keep: 3));
        self::assertCount(3, glob($this->dir . '/history/pages/about/.v/*.txt') ?: []);
        // A smaller depth shows at once, and cuts the files with the next change.
        self::assertSame(['Body 7'], $this->bodies(keep: 1));
        $this->saveBody($this->pages(1), '/about', 'Last');
        self::assertCount(1, glob($this->dir . '/history/pages/about/.v/*.txt') ?: []);
    }

    public function testASaveWithoutAChangeLeavesTheHistoryAlone(): void
    {
        $file  = $this->dir . '/pages/about/page.txt';
        $pages = $this->pages(2);
        $this->saveBody($pages, '/about', 'Two');
        $this->saveBody($pages, '/about', 'Three');
        $before = $this->bodies(keep: 2);
        $live   = $this->history()->live($file, '', $file);

        $this->user = 9;
        for ($i = 0; $i < 4; $i++) {
            $page = $pages->find('/about');
            $page->extra = array_reverse($page->extra) + ['empty' => ''];
            $page->sort = $i;               // reordering
            $page->status = $i % 2 ? 'draft' : 'published';
            $page->publishAt = '2030-01-0' . ($i + 1) . ' 10:00';
            $page->body = "Three\r\n";
            $pages->save($page);
        }
        self::assertSame($before, $this->bodies(keep: 2));
        self::assertSame($live, $this->history()->live($file, '', $file), 'the text still is the one of the last real change');
        self::assertStringContainsString('2030-01-04', (string) file_get_contents($file));
    }

    public function testChangesOutsideAreKeptWithTheNextSave(): void
    {
        $pages = $this->pages();
        $this->saveBody($pages, '/about', 'Two');
        $this->write('pages/about/page.txt', "Title: About\n---\nBy hand\n");
        $this->user = null;
        $pages = $this->pages();
        $this->saveBody($pages, '/about', 'Import');
        $this->saveBody($pages, '/about', 'Import 2');

        self::assertSame(['Import', 'By hand', 'One'], $this->bodies(), 'Two was replaced by hand: nobody saw it go');
        self::assertSame(['script', 'outside', ''], array_column($this->history()->versions($this->dir . '/pages/about/page.txt'), 'action'));
    }

    public function testRenameMoveAndDeleteTakeTheSubtreeAlong(): void
    {
        $pages = $this->pages();
        $this->saveBody($pages, '/about', 'Two');
        $this->saveBody($pages, '/about/team', 'Team two');
        $this->saveBody($pages, '/', 'Home two');

        $pages->rename($pages->find('/about'), 'company');
        self::assertSame(['One'], $this->bodies('pages/company/page.txt'));
        self::assertSame(['Team one'], $this->bodies('pages/company/team/page.txt'));
        self::assertSame([], $this->bodies());

        $pages->move($pages->find('/company'), '/blog');
        self::assertSame(['One'], $this->bodies('pages/blog/company/page.txt'));
        self::assertSame(['Team one'], $this->bodies('pages/blog/company/team/page.txt'));

        self::assertTrue($pages->delete('/blog/company'));
        self::assertDirectoryDoesNotExist($this->dir . '/history/pages/blog/company');
        self::assertSame(['Home'], $this->bodies('pages/page.txt'));

        // The homepage folder is the root: only its own versions go.
        $this->saveBody($pages, '/blog', 'Blog two');
        $pages->delete('/');
        self::assertSame([], $this->bodies('pages/page.txt'));
        self::assertCount(1, $this->bodies('pages/blog/page.txt'));
    }

    public function testANewEntryDoesNotInheritAnOldHistory(): void
    {
        $pages = $this->pages();
        $this->saveBody($pages, '/about', 'Two');
        Fs::removeTree($this->dir . '/pages/about');   // deleted by hand
        mkdir($this->dir . '/pages/about');
        $pages = $this->pages();
        $pages->save(new Page(slug: 'about', title: 'New', body: 'New'), $this->dir . '/pages/about/page.txt');
        self::assertSame([], $this->bodies());

        // Renamed onto an address with a leftover history.
        $this->saveBody($pages, '/about', 'New 2');
        Fs::removeTree($this->dir . '/pages/about');
        $pages = $this->pages();
        $pages->rename($pages->find('/blog'), 'about');
        self::assertSame([], $this->bodies());
    }

    public function testTranslations(): void
    {
        $languages = Languages::fromConfig(['languages' => ['cs' => [], 'en' => []]]);
        $this->write('pages/about/page.txt', "Title: O nás\nPrice: 10\nNote: Pozn\n---\nJedna\n");
        $this->write('pages/about/page.en.txt', "Title: About\nSlug: about-us\n---\nOne\n");
        $pages = $this->pages(languages: $languages);
        $en    = fn (): Page => $pages->in('en', true)->find('/about');

        $page = $en();
        $page->body = 'Two';
        $pages->save($page);
        self::assertSame(['One'], $this->bodies(lang: 'en'));
        self::assertSame([], $this->bodies());

        // The form writes inherited values out: the same text.
        $page = $en();
        self::assertSame('Pozn', $page->extra['note']);
        $page->translatedSlug = 'other';
        $pages->save($page);
        self::assertSame(['One'], $this->bodies(lang: 'en'));

        // Deleting the translation keeps its text; the default's history is its own.
        $pages->deleteTranslation($pages->in('')->find('/about'), 'en');
        self::assertSame(['Two', 'One'], $this->bodies(lang: 'en'));
        $file    = $this->dir . '/pages/about/page.txt';
        $version = $this->history()->version($file, 'en', $this->history()->versions($file, 'en')[0]['id']);
        $back    = $pages->withVersion($en(), $version);
        self::assertSame(['About', 'Two', 'draft', null], [$back->title, trim($back->body), $back->status, $back->translatedSlug]);
        self::assertSame('10', $back->extra['price']);
    }

    public function testCollectionItems(): void
    {
        $items = new CollectionRepository($this->dir . '/collections', history: $this->history());
        $item  = $items->find('people', 'ann');
        $item->body = 'Two';
        $items->save($item);
        $item->sort = 5;
        $items->save($item);
        self::assertSame(['One'], $this->bodies('collections/people/ann/item.txt'));

        $items->rename($item, 'anna');
        self::assertSame(['One'], $this->bodies('collections/people/anna/item.txt'));
        $items->delete('people', 'anna');
        self::assertDirectoryDoesNotExist($this->dir . '/history/collections/people/anna');
    }

    public function testOffRecordsNothingButKeepsWhatIsThereInStep(): void
    {
        $this->saveBody($this->pages(), '/about', 'Two');
        $off = $this->pages(0);
        $this->saveBody($off, '/about', 'Three');
        self::assertSame([], $this->bodies(keep: 0));
        self::assertSame(['One'], $this->bodies());
        $off->rename($off->find('/about'), 'company');
        self::assertSame(['One'], $this->bodies('pages/company/page.txt'));
        $off->delete('/company');
        self::assertDirectoryDoesNotExist($this->dir . '/history/pages/company');

        Fs::removeTree($this->dir . '/history');
        $this->saveBody($off, '/blog', 'Text');
        self::assertDirectoryDoesNotExist($this->dir . '/history');
    }

    public function testAFullDiskKeepsTheSaveAndTheOldVersions(): void
    {
        $pages = $this->pages(1);
        $this->saveBody($pages, '/about', 'Two');
        FullDisk::on($this->dir . '/history', 10);
        try {
            $this->saveBody($pages, '/about', 'Three');
            $this->saveBody($pages, '/about', 'Four');
        } finally {
            FullDisk::off();
        }
        self::assertStringContainsString('Four', (string) file_get_contents($this->dir . '/pages/about/page.txt'));
        self::assertSame(['One'], $this->bodies(), 'nothing pruned for a version that was not stored');
        self::assertCount(1, $this->log->getRecords(), 'one warning per request');
        self::assertStringNotContainsString($this->dir, $this->log->getRecords()[0]->message);
        self::assertSame([], glob($this->dir . '/history/pages/about/.v/.s0*') ?: []);

        // The content itself does not fit: no version of a save that failed.
        FullDisk::on($this->dir . '/pages', 10);
        try {
            $this->saveBody($pages, '/about', 'Five');
            self::fail('the save must fail');
        } catch (\RuntimeException) {
        } finally {
            FullDisk::off();
        }
        self::assertSame(['One'], $this->bodies());
    }

    public function testNothingIsDroppedByMistake(): void
    {
        $this->saveBody($this->pages(), '/about', 'Two');
        // A folder renamed to itself in another case: the same one on macOS / Windows.
        $h = $this->history();
        $h->moved($this->dir . '/pages/about', $this->dir . '/pages/About');
        $h->moved($this->dir . '/pages/About', $this->dir . '/pages/about');
        $h->moved($this->dir . '/pages/about', $this->dir . '/pages/about');
        self::assertSame(['One'], $this->bodies());

        // The replaced file is there but can't be read: it is not a new entry.
        $file = $this->dir . '/pages/about/page.txt';
        chmod($file, 0);
        $before = @$h->snapshot($file);
        chmod($file, 0644);
        if ($before['raw'] === null) {   // root reads anything
            $h->saved($file, '', $before, 'x', static fn (): bool => false);
            self::assertSame(['One'], $this->bodies());
            self::assertCount(1, $this->log->getRecords());
        }
    }

    public function testADamagedVersionIsNotRestorable(): void
    {
        $file = $this->dir . '/pages/about/page.txt';
        $this->saveBody($this->pages(), '/about', 'Two');
        $id = $this->history()->versions($file)[0]['id'];
        file_put_contents($this->dir . "/history/pages/about/.v/_.{$id}.txt", ' cut', FILE_APPEND);
        self::assertNull($this->history()->version($file, '', $id));
        self::assertNull($this->history()->version($file, '', '../../../x'));
        self::assertSame('none', ContentVersion::of(null));
    }
}
