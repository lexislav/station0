<?php

declare(strict_types=1);

namespace Station0\Tests\Plugin\Redirects;

use PDO;
use PHPUnit\Framework\TestCase;
use Station0\Plugin\Redirects\Log;

final class LogTest extends TestCase
{
    private PDO $pdo;

    private function log(int $cap = 5000, int $days = 90): Log
    {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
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

    /** A scanner gives the address it tries as its own referrer: that is no link on the site. */
    public function testTheMissingAddressItselfIsNoReferrer(): void
    {
        $long = '/' . str_repeat('x', 2000);
        $self = [
            ['/shop', 'http://www.site.test/shop/'], ['/shop', 'https://site.test/shop'], ['/shop', 'https://SITE.test//Shop/?a=1#b'],
            ['/Shop', 'https://site.test/shop'], ['/shop', 'https://site.test/%73hop'],
            ['/žluť', 'https://site.test/%C5%BElu%C5%A5'], ['/%C5%BElu%C5%A5', 'https://site.test/Žluť/'],
            ['/en/shop', 'https://site.test/en/shop/'], [$long, 'https://site.test' . $long],
        ];
        foreach ($self as [$path, $referrer]) {
            $log = $this->log();
            $log->record404($path, $referrer, 'www.site.test');
            self::assertSame(0, $log->internalCount(), $referrer);
            self::assertSame([], $log->search(['ref' => '@site'])['entries'], $referrer);
            $entry = $log->entries()[0];
            self::assertNull($entry['referrer'], $referrer);
            self::assertSame([], $log->referrers([$entry['path']]), $referrer);
        }

        $real = [['/shop', 'https://site.test/shop/chairs'], ['/shop', 'https://site.test/en/shop'], ['/en/shop', 'https://site.test/shop'],
            ['/swagger.json', 'https://site.test/'], ['/swagger.json', 'https://site.test'], ['/shop', 'https://site.test/shop2']];
        foreach ($real as [$path, $referrer]) {
            $log = $this->log();
            $log->record404($path, $referrer, 'site.test');
            self::assertSame(1, $log->internalCount(), $referrer);
        }

        $log = $this->log();
        $log->record404('/shop', 'https://other.example/shop', 'site.test');
        self::assertSame('https://other.example/', $log->entries()[0]['referrer'], 'another site may link its own /shop here');
    }

    public function testStoredSelfReferrersAreRemovedOnce(): void
    {
        $log = $this->log();
        foreach (['/a', '/b', '/c', '/d'] as $path) {
            $log->record404($path);
        }
        $now = date('c');
        $this->pdo->exec("UPDATE station0_404 SET referrer = 'http://www.site.test' || path || '/' WHERE path IN ('/a', '/b');
            UPDATE station0_404 SET referrer = 'https://old.example/c' WHERE path = '/c';
            UPDATE station0_404 SET referrer = 'https://site.test/' WHERE path = '/d';
            INSERT INTO station0_404_refs VALUES ('/a', 'http://www.site.test/a/', 1, 4, '{$now}'),
                ('/b', 'http://www.site.test/b/', 1, 1, '{$now}'), ('/b', 'https://site.test/about', 1, 2, '2026-01-01T00:00:00+00:00'),
                ('/d', 'https://site.test/', 1, 1, '{$now}')");
        self::assertSame(2, $log->sortSelfReferrers());
        self::assertSame(0, $log->sortSelfReferrers());
        self::assertSame(['/b', '/d'], array_column($log->search(['ref' => '@site', 'sort' => 'path', 'dir' => 'asc'])['entries'], 'path'));
        self::assertSame(['/a' => null, '/b' => 'https://site.test/about', '/c' => 'https://old.example/c', '/d' => 'https://site.test/'],
            array_column($log->search(['sort' => 'path', 'dir' => 'asc'])['entries'], 'referrer', 'path'));
        self::assertSame(1, $log->entries()[0]['hits'], 'the misses themselves stay');
    }

    /** A path as 0.64.1 stored it: total hits, referrers with their hits, history. */
    private function old(string $path, int $hits, array $refs = [], array $days = [], int $ignored = 0): void
    {
        $since = date('Y-m-d', strtotime('-5 days')) . 'T10:00:00+00:00';
        $this->pdo->prepare('INSERT INTO station0_404 (path, hits, first_seen, last_seen, referrer, ignored) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$path, $hits, $since, date('c'), array_key_first($refs), $ignored]);
        foreach ($refs as $ref => $n) {
            $this->pdo->prepare('INSERT INTO station0_404_refs VALUES (?, ?, 1, ?, ?)')->execute([$path, $ref, $n, date('c')]);
        }
        foreach ($days as $ago => $n) {
            $this->pdo->prepare('INSERT INTO station0_404_daily (day, path, hits) VALUES (?, ?, ?)')->execute([date('Y-m-d', strtotime("-{$ago} days")), $path, $n]);
        }
    }

    /** @return array<string, list<int>> path ⇒ people, bots, people in the history, bots in the history */
    private function split(): array
    {
        $out = [];
        foreach ($this->pdo->query('SELECT path, hits - bots - engines, bots,
            (SELECT SUM(hits - bots - engines) FROM station0_404_daily d WHERE d.path = l.path),
            (SELECT SUM(bots) FROM station0_404_daily d WHERE d.path = l.path) FROM station0_404 l ORDER BY path')->fetchAll(PDO::FETCH_NUM) as $r) {
            $out[array_shift($r)] = array_map('intval', $r);
        }
        return $out;
    }

    /** The misses behind an old self-referrer were a scanner's: they become bots, once, and never more than there are. */
    public function testMissesWithAStoredSelfReferrerBecomeBots(): void
    {
        $log  = $this->log();
        $self = fn (string $path): string => 'https://site.test' . $path;
        $this->old('/1-scan', 4, [$self('/1-scan') => 4], [2 => 3, 0 => 1]);
        $this->old('/2-two-spellings', 5, [$self('/2-two-spellings') => 2, 'http://www.site.test/2-Two-Spellings/' => 3], [0 => 5]);
        $this->old('/3-mixed', 10, [$self('/3-mixed') => 6, $self('/about') => 2], [1 => 10]);
        $this->old('/4-ignored', 2, [$self('/4-ignored') => 2], [0 => 2], 1);
        $this->old('/5-too-many', 3, [$self('/5-too-many') => 9], [0 => 3]);
        $this->old('/6-came-back', 2, [$self('/6-came-back') => 2], [20 => 7, 0 => 2]);     // 20 days ago: an earlier life
        $this->old('/7-same-day', 2, [$self('/7-same-day') => 2], [5 => 6]);                // more that day than the row knows
        $this->old('/8-last-only', 3, [], [0 => 3]);
        $this->old('/9-person', 3, [$self('/') => 3], [0 => 3]);
        $this->pdo->exec("UPDATE station0_404 SET referrer = 'https://site.test/8-last-only' WHERE path = '/8-last-only'");
        // Counted by this version since: a bot and a search engine.
        $log->record404('/1-scan', $self('/1-scan'), 'site.test', 'bots');
        $log->record404('/1-scan', null, 'site.test', 'engines');

        self::assertSame(8, $log->sortSelfReferrers());
        $expected = [
            '/1-scan'          => [0, 5, 0, 5],
            '/2-two-spellings' => [0, 5, 0, 5],
            '/3-mixed'         => [4, 6, 10, 0],
            '/4-ignored'       => [0, 2, 0, 2],
            '/5-too-many'      => [0, 3, 0, 3],
            '/6-came-back'     => [0, 2, 7, 2],
            '/7-same-day'      => [0, 2, 6, 0],
            '/8-last-only'     => [3, 0, 3, 0],
            '/9-person'        => [3, 0, 3, 0],
        ];
        self::assertSame($expected, $this->split());
        self::assertSame(0, $log->sortSelfReferrers());
        self::assertSame($expected, $this->split());
        self::assertSame(['/3-mixed', '/8-last-only', '/9-person'], array_column($log->search(['kind' => 'people', 'sort' => 'path', 'dir' => 'asc'])['entries'], 'path'));
        self::assertNull($log->search(['q' => '/8-last-only'])['entries'][0]['referrer']);
        self::assertSame(1, (int) $this->pdo->query("SELECT engines FROM station0_404 WHERE path = '/1-scan'")->fetchColumn());

        $log->record404('/1-scan', null, 'site.test');   // a person, later
        self::assertSame(0, $log->sortSelfReferrers());
        self::assertSame([1, 5, 1, 5], $this->split()['/1-scan']);
    }

    private static function misses(Log $log, string $path, int $people = 0, int $engines = 0, int $bots = 0, ?string $referrer = null): void
    {
        foreach (['people' => $people, 'engines' => $engines, 'bots' => $bots] as $kind => $n) {
            for ($i = 0; $i < $n; $i++) {
                $log->record404($path, $referrer, 'site.test', $kind);
            }
        }
    }

    /** One path asked for by all three shows under each, with that kind's hits. */
    public function testKindsAreCountedFilteredAndSortedApart(): void
    {
        $log = $this->log();
        self::misses($log, '/all', people: 2, engines: 3, bots: 9);
        self::misses($log, '/person', people: 4);
        self::misses($log, '/engine', engines: 5);
        self::misses($log, '/scan', bots: 7, referrer: 'https://site.test/');
        self::misses($log, '/ignored', people: 1, bots: 1);
        $log->ignore('/ignored');

        $hits = fn (array $filter): array => array_column($log->search($filter)['entries'], 'hits', 'path');
        self::assertSame(['/person' => 4, '/all' => 2], $hits(['kind' => 'people']));
        self::assertSame(['/engine' => 5, '/all' => 3], $hits(['kind' => 'engines']));
        self::assertSame(['/all' => 9, '/scan' => 7], $hits(['kind' => 'bots']));
        self::assertSame(['/all' => 14, '/scan' => 7, '/engine' => 5, '/person' => 4], $hits(['kind' => 'all']));
        self::assertSame($hits(['kind' => 'all']), $hits([]));
        self::assertSame(['/ignored' => 2], $hits(['ignored' => true]));
        self::assertSame(['people' => 2, 'engines' => 3, 'bots' => 9],
            array_intersect_key($log->search(['q' => '/all', 'kind' => 'engines'])['entries'][0], ['people' => 1, 'engines' => 1, 'bots' => 1]));

        self::assertSame(['/person' => 4], $hits(['kind' => 'people', 'min' => 3]));
        self::assertSame(1, $log->search(['kind' => 'people', 'min' => 3])['total']);
        self::assertSame(['/person' => 4, '/all' => 2], $hits(['kind' => 'people', 'sort' => 'recent']));
        self::assertSame(['/scan' => 7, '/all' => 9], $hits(['kind' => 'bots', 'sort' => 'recent', 'dir' => 'asc']));
        self::assertSame(['/all'], array_column($log->entries(1, kind: 'bots'), 'path'));

        self::assertSame(['people' => 2, 'engines' => 2, 'bots' => 2, 'all' => 4, 'others' => 2], $log->kindCounts());
        self::assertSame(['people' => 1, 'engines' => 1, 'bots' => 1, 'all' => 1, 'others' => 0], $log->kindCounts(['q' => '/all', 'kind' => 'bots']));
        self::assertSame(['people' => 1, 'engines' => 2, 'bots' => 2, 'all' => 4, 'others' => 2], $log->kindCounts(['min' => 3]));
        self::assertSame(['people' => 0, 'engines' => 0, 'bots' => 0, 'all' => 0, 'others' => 0], $log->kindCounts(['q' => 'none']));

        self::assertSame([2, 3, 9, 14], array_map(fn (string $k) => $log->series(['/all'], 7, $k)['/all'][6], ['people', 'engines', 'bots', 'all']));
        self::assertSame([0, 1, 1], array_map($log->internalCount(...), ['people', 'bots', 'all']));
        self::assertSame(['/scan' => 7], $hits(['kind' => 'bots', 'ref' => '@site']));
        self::assertSame([], $hits(['kind' => 'people', 'ref' => '@site']));
    }

    public function testClustersFollowTheKind(): void
    {
        $log = $this->log();
        foreach (['a', 'b', 'c'] as $i => $name) {
            self::misses($log, '/scan/' . $name, bots: 2);
            self::misses($log, '/shop/' . $name, people: 1, bots: $i);
        }
        self::assertSame([['/shop', 3, 3]], array_map(fn ($c) => [$c['prefix'], $c['paths'], $c['hits']], $log->clusters(kind: 'people')));
        self::assertSame([['/scan', 3, 6]], array_map(fn ($c) => [$c['prefix'], $c['paths'], $c['hits']], $log->clusters(kind: 'bots')));
        self::assertEqualsCanonicalizing(['/scan', '/shop'], array_column($log->clusters(), 'prefix'));
    }

    public function testTheTrendIsAboutPeopleWithTheOthersBeside(): void
    {
        $log = $this->log();
        self::misses($log, '/a', people: 2, engines: 1, bots: 5);
        self::misses($log, '/fixed', people: 3, bots: 1);
        self::misses($log, '/scan', bots: 10);
        $log->forgetResolved(fn (string $p) => $p === '/fixed');
        self::assertSame(['day' => date('Y-m-d'), 'open' => 2, 'closed' => 3, 'new' => 1, 'engines' => 1, 'bots' => 16], $log->trend(7)[6]);
    }

    public function testAFullLogDropsThePathsOnlyBotsAskedForFirst(): void
    {
        $log = $this->log(cap: 4);
        self::misses($log, '/person', people: 1);
        self::misses($log, '/both', people: 1, bots: 3);
        self::misses($log, '/engine', engines: 1);
        $this->pdo->exec("UPDATE station0_404 SET last_seen = '2026-01-01T00:00:00+00:00'");
        self::misses($log, '/scan-old', bots: 5);
        $this->pdo->exec("UPDATE station0_404 SET last_seen = '2026-01-02T00:00:00+00:00' WHERE path = '/scan-old'");
        self::misses($log, '/scan-new', bots: 1);
        $log->prune();
        self::assertEqualsCanonicalizing(['/person', '/both', '/engine', '/scan-new'], array_column($log->entries(), 'path'));
    }

    /** A scan can't use up the day's rows: the second half is for people and search engines. */
    public function testBotsLeaveRoomInTheDailyHistory(): void
    {
        $log = $this->log(cap: 5);   // the overflow row is one of them
        foreach (['/1', '/2', '/3', '/4', '/1'] as $path) {
            self::misses($log, $path, bots: 1);
        }
        self::misses($log, '/person', people: 1);
        self::misses($log, '/engine', engines: 1);
        self::misses($log, '/late', people: 1);
        self::misses($log, '/person', bots: 1);
        $rows = array_map(array_values(...), $this->pdo->query('SELECT path, hits, bots, engines FROM station0_404_daily ORDER BY path')->fetchAll(PDO::FETCH_ASSOC));
        self::assertSame([['*', 3, 2, 0], ['/1', 2, 2, 0], ['/2', 1, 1, 0], ['/engine', 1, 0, 1], ['/person', 2, 1, 0]], $rows);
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
