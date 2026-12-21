<?php

declare(strict_types=1);

namespace Station0\Tests\Plugin\Redirects;

use PDO;
use PHPUnit\Framework\TestCase;
use Station0\Plugin\Migrations;
use Station0\Plugin\Redirects\Log;

final class LogTest extends TestCase
{
    private PDO $pdo;

    private function log(int $cap = 5000, int $days = 90): Log
    {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        Migrations::apply($this->pdo, Log::migrations());
        return new Log($this->pdo, ['/wp-*', '*.php', '/.ds_store'], $cap, $days);
    }

    /** Backdate a path's daily count (and first / last seen). */
    private function backdate(string $path, int $daysAgo, int $hits = 1): void
    {
        $day = date('Y-m-d', strtotime("-{$daysAgo} days"));
        $this->pdo->prepare('INSERT INTO station0_404_daily (day, path, hits) VALUES (?, ?, ?)
            ON CONFLICT(day, path) DO UPDATE SET hits = excluded.hits')->execute([$day, $path, $hits]);
        $this->pdo->prepare('UPDATE station0_404 SET first_seen = MIN(first_seen, ?) WHERE path = ?')
            ->execute([$day . 'T12:00:00+00:00', $path]);
    }

    public function testDailyHistoryIsCappedPerDay(): void
    {
        $log = $this->log(cap: 3);
        foreach (['/a', '/b', '/c', '/d', '/e', '/a', '/e'] as $path) {
            $log->record404($path);
        }
        $rows = $this->pdo->query('SELECT path, hits FROM station0_404_daily ORDER BY path')->fetchAll(PDO::FETCH_KEY_PAIR);
        self::assertSame(['*' => 3, '/a' => 2, '/b' => 1, '/c' => 1], array_map('intval', $rows));
        $today = array_slice($log->trend(1), -1)[0];
        self::assertSame(7, $today['open'] + $today['closed']);
        self::assertGreaterThanOrEqual(3, $today['open'], 'the overflow counts as still open');
    }

    public function testRecordsCountsAndStripsQueries(): void
    {
        $log = $this->log();
        self::assertTrue($log->record404('/missing/', 'https://example.com/page?token=secret'));
        $log->record404('/missing');
        $log->record404('/other');

        $entries = $log->entries();
        self::assertSame('/missing', $entries[0]['path']);
        self::assertSame(2, $entries[0]['hits']);
        // Another site's referrer: its origin only (the path may be personal).
        self::assertSame('https://example.com/', $entries[0]['referrer']);
        self::assertCount(2, $entries);
    }

    public function testIgnoresGlobsAndIgnoredPaths(): void
    {
        $log = $this->log();
        self::assertFalse($log->record404('/wp-login'));
        self::assertFalse($log->record404('/x/setup.php'));
        $log->record404('/noise');
        $log->ignore('/noise');
        self::assertSame([], $log->entries());
        self::assertSame('/noise', $log->entries(10, true)[0]['path']);
        $log->ignore('/noise', false);
        self::assertCount(1, $log->entries());
    }

    public function testTruncatesAndCaps(): void
    {
        $log = $this->log(100);
        $log->record404('/' . str_repeat('a', 2000));
        self::assertSame(Log::MAX_PATH, strlen($log->entries()[0]['path']));

        for ($i = 0; $i < 150; $i++) {
            $log->record404('/p' . $i);
        }
        $log->prune();
        self::assertCount(100, $log->entries(500));
        self::assertSame(0, $log->clear() - 100);
        self::assertSame([], $log->entries());
    }

    public function testHitCounters(): void
    {
        $log = $this->log();
        $log->hit('abc');
        $log->hit('abc');
        self::assertSame(2, $log->hits()['abc']['hits']);
    }

    public function testSearchFiltersSortsAndPages(): void
    {
        $log = $this->log();
        foreach (['/a-one' => 3, '/b_two' => 1, '/c-three' => 2] as $path => $hits) {
            for ($i = 0; $i < $hits; $i++) {
                $log->record404($path, $path === '/c-three' ? 'https://news.example/x' : null);
            }
        }
        $paths = fn (array $r) => array_column($r['entries'], 'path');

        self::assertSame(['/a-one', '/c-three', '/b_two'], $paths($log->search()));
        self::assertSame(['/a-one', '/b_two', '/c-three'], $paths($log->search(['sort' => 'path', 'dir' => 'asc'])));
        self::assertSame(['/b_two', '/c-three', '/a-one'], $paths($log->search(['sort' => 'hits', 'dir' => 'asc'])));
        self::assertSame(['/a-one', '/c-three'], $paths($log->search(['q' => '-'])));
        self::assertSame(['/b_two'], $paths($log->search(['q' => '_'])), '_ is literal, not a LIKE wildcard');
        self::assertSame(['/c-three'], $paths($log->search(['ref' => 'news'])));
        self::assertSame(['/a-one', '/b_two'], $paths($log->search(['ref' => '-', 'sort' => 'path', 'dir' => 'asc'])));
        self::assertSame(['/a-one', '/c-three'], $paths($log->search(['min' => 2])));
        self::assertCount(3, $log->search(['days' => 1])['entries']);
        self::assertSame(['/b_two'], $paths($log->search(['sort' => 'nonsense; DROP', 'dir' => 'asc'], 1)), 'unknown sort falls back to hits');

        $page = $log->search(['sort' => 'path', 'dir' => 'asc'], 2, 2);
        self::assertSame(['/c-three'], $paths($page));
        self::assertSame(3, $page['total']);
    }

    public function testBulkIgnoreAndForgetResolved(): void
    {
        $log = $this->log();
        foreach (['/a', '/b', '/c', '/d'] as $path) {
            $log->record404($path);
        }
        $log->ignore(['/a', '/b']);
        self::assertSame(['/c', '/d'], array_column($log->search(['sort' => 'path', 'dir' => 'asc'])['entries'], 'path'));
        self::assertSame(2, $log->search(['ignored' => true])['total']);

        self::assertSame(2, $log->forgetResolved(fn (string $path) => in_array($path, ['/a', '/c'], true)));
        self::assertSame(['/d'], array_column($log->entries(), 'path'));
        self::assertSame(['/b'], array_column($log->entries(10, true), 'path'));
    }

    public function testGlobsIgnoreLetterCase(): void
    {
        $log = $this->log();
        self::assertFalse($log->record404('/.DS_Store'));
        self::assertFalse($log->record404('/WP-Login'));
    }

    public function testDailyHistoryAndSparklineSeries(): void
    {
        $log = $this->log();
        $log->record404('/a');
        $log->record404('/a');
        $this->backdate('/a', 3, 5);
        $this->backdate('/a', 40, 9);   // outside a 30-day series

        $series = $log->series(['/a', '/unknown'], 30);
        self::assertCount(30, $series['/a']);
        self::assertSame(2, $series['/a'][29], 'today is last');
        self::assertSame(5, $series['/a'][26]);
        self::assertSame(7, array_sum($series['/a']));
        self::assertSame(array_fill(0, 30, 0), $series['/unknown']);
        self::assertSame([], $log->series([]));
    }

    public function testTrendSplitsOpenAndClosedAndKeepsFixedMisses(): void
    {
        $log = $this->log();
        foreach (['/open', '/open', '/fixed', '/noise'] as $path) {
            $log->record404($path);
        }
        $this->backdate('/open', 2, 4);
        $log->ignore('/noise');
        $log->forgetResolved(fn (string $p) => $p === '/fixed');

        $trend = $log->trend(7);
        self::assertCount(7, $trend);
        self::assertSame(date('Y-m-d'), $trend[6]['day']);
        self::assertSame(['open' => 2, 'closed' => 2], ['open' => $trend[6]['open'], 'closed' => $trend[6]['closed']],
            'the fixed and the ignored path still count, as closed');
        self::assertSame(4, $trend[4]['open']);
        self::assertSame(1, $trend[4]['new'], '/open was first seen two days ago');
        self::assertSame(0, $trend[6]['new']);
        self::assertCount(90, $log->trend(400), 'capped at the kept days');
    }

    public function testPruneDropsHistoryOlderThanTheKeptDays(): void
    {
        $log = $this->log(5000, 7);
        $log->record404('/a');
        $this->backdate('/a', 6, 2);
        $this->backdate('/a', 7, 3);
        $log->prune();
        self::assertSame(['/a' => 2], [array_key_first($s = $log->series(['/a'], 7)) => $s['/a'][0]]);
        self::assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM station0_404_daily WHERE hits = 2')->fetchColumn());
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM station0_404_daily WHERE hits = 3')->fetchColumn());
    }

    public function testReferrersAreCappedAndFlaggedInternal(): void
    {
        $log = $this->log();
        $log->record404('/gone', 'https://www.site.test/about?x=1', 'site.test');
        $log->record404('/gone', 'https://www.site.test/about', 'site.test');
        $log->record404('/gone', 'https://news.example/item', 'site.test');
        for ($i = 0; $i < 15; $i++) {
            $log->record404('/gone', 'https://spam' . $i . '.example/x', 'site.test');
        }
        $log->record404('/other', 'https://news.example/item', 'site.test');

        $refs = $log->referrers(['/gone', '/other']);
        self::assertCount(Log::REFS_PER_PATH, $refs['/gone']);
        self::assertSame(['referrer' => 'https://www.site.test/about', 'internal' => true, 'hits' => 2],
            array_intersect_key($refs['/gone'][0], ['referrer' => 1, 'internal' => 1, 'hits' => 1]));
        self::assertFalse($refs['/other'][0]['internal']);
        self::assertSame(1, $log->internalCount());
        self::assertSame(['/gone'], array_column($log->search(['ref' => '@site'])['entries'], 'path'));

        self::assertTrue(Log::isInternal('http://Site.test/x', 'www.site.test'));
        self::assertFalse(Log::isInternal('/relative', 'site.test'));
        self::assertFalse(Log::isInternal('https://site.test.evil/x', 'site.test'));

        $log->forget('/gone');
        self::assertSame([], $log->referrers(['/gone']));
        $log->clear();
        self::assertSame([], $log->referrers(['/other']));
        self::assertSame(0, array_sum(array_column($log->trend(7), 'closed')), 'clear empties the history too');
    }

    public function testRecentSortUsesTheLastSevenDays(): void
    {
        $log = $this->log();
        foreach (['/old' => 1, '/hot' => 3] as $path => $n) {
            for ($i = 0; $i < $n; $i++) {
                $log->record404($path);
            }
        }
        $this->backdate('/old', 20, 50);
        $this->pdo->exec("UPDATE station0_404 SET hits = 51 WHERE path = '/old'");
        $paths = fn (array $f) => array_column($log->search($f)['entries'], 'path');
        self::assertSame(['/old', '/hot'], $paths([]));
        self::assertSame(['/hot', '/old'], $paths(['sort' => 'recent']));
        self::assertSame(['/old', '/hot'], $paths(['sort' => 'recent', 'dir' => 'asc']));
        self::assertSame(2, $log->search(['sort' => 'recent', 'q' => '/'])['total']);
    }

    public function testClustersFindSharedFolders(): void
    {
        $log = $this->log();
        foreach (['/shop/a/1', '/shop/a/2', '/shop/a/3', '/shop/a/3', '/docs/x', '/docs/y', '/lonely', '/two/a', '/two/b'] as $path) {
            $log->record404($path);
        }
        $log->record404('/docs/z');
        $clusters = $log->clusters(3);
        self::assertSame(['/shop/a', '/docs'], array_column($clusters, 'prefix'), '/shop covers the same paths as /shop/a: the narrower one stays');
        self::assertSame(3, $clusters[0]['paths']);
        self::assertSame(4, $clusters[0]['hits']);
        self::assertSame('/shop/a/3', $clusters[0]['examples'][0]);
        $log->ignore(['/docs/x', '/docs/y']);
        self::assertSame(['/shop/a'], array_column($log->clusters(3), 'prefix'));
    }
}
