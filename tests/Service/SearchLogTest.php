<?php

declare(strict_types=1);

namespace Station0\Tests\Service;

use PDO;
use PHPUnit\Framework\TestCase;
use Station0\Service\SearchLog;

final class SearchLogTest extends TestCase
{
    private PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    }

    public function testNormalize(): void
    {
        self::assertSame('žlutý kůň', SearchLog::normalize("  ŽLUTÝ \t\n Kůň\x00 "));
        self::assertSame('', SearchLog::normalize("   \x07 "));
        self::assertSame(100, mb_strlen(SearchLog::normalize(str_repeat('á', 300))));
    }

    public function testCountsPerQueryLanguageAndDay(): void
    {
        $log = new SearchLog($this->pdo);
        self::assertTrue($log->record('Kůň', '', 3));
        self::assertFalse($log->record('  kůň ', '', 3), 'same query + language counted once per instance');
        self::assertTrue($log->record('kůň', 'en', 0));
        self::assertFalse($log->record('', '', 0));

        (new SearchLog($this->pdo))->record('KŮŇ', '', 2);   // next request

        $rows = $this->pdo->query('SELECT query, lang, hits, results FROM station0_search_log ORDER BY lang')->fetchAll(PDO::FETCH_ASSOC);
        self::assertSame([
            ['query' => 'kůň', 'lang' => '', 'hits' => 2, 'results' => 2],
            ['query' => 'kůň', 'lang' => 'en', 'hits' => 1, 'results' => 0],
        ], $rows);
        self::assertSame(['query', 'lang', 'day', 'hits', 'results'], array_column(
            $this->pdo->query('PRAGMA table_info(station0_search_log)')->fetchAll(PDO::FETCH_ASSOC), 'name'), 'no visitor data');
    }

    public function testReportPeriodsAndQueriesWithoutResults(): void
    {
        $log = new SearchLog($this->pdo);
        $this->row('kontakt', '', -1, 5, 2);
        $this->row('kontakt', '', -10, 3, 0);      // the latest search found something
        $this->row('ceník', '', 0, 4, 0);
        $this->row('ceník', '', -2, 1, 0);
        $this->row('staré', '', -40, 9, 0);

        $r = $log->report(30);
        self::assertSame(['kontakt', 'ceník'], array_column($r['entries'], 'query'));
        self::assertSame([8, 5], array_column($r['entries'], 'hits'));
        self::assertSame([2, 0], array_column($r['entries'], 'results'));
        self::assertSame([2, 2], array_column($r['entries'], 'days'));
        self::assertSame(date('Y-m-d'), $r['entries'][1]['last']);
        self::assertSame(['total' => 2, 'searches' => 13, 'queries' => 2, 'empty' => 1],
            array_diff_key($r, ['entries' => 1]));

        $none = $log->report(30, true);
        self::assertSame(['ceník'], array_column($none['entries'], 'query'));
        self::assertSame(1, $none['total']);

        self::assertSame(['ceník', 'kontakt'], array_column($log->report(7)['entries'], 'query'), 'equal hits: last searched first');
        self::assertSame(['staré', 'kontakt', 'ceník'], array_column($log->report(365)['entries'], 'query'));
        self::assertSame(['ceník'], array_column($log->report(30, false, 1, 1)['entries'], 'query'), 'paging');
    }

    public function testPruneDropsOldRowsAndRowsAboveTheCap(): void
    {
        $log = new SearchLog($this->pdo, keepDays: 30, cap: 2);
        $this->row('old', '', -31, 1, 0);
        $this->row('a', '', 0, 5, 1);
        $this->row('b', '', -1, 1, 1);
        $this->row('c', '', -2, 1, 1);

        self::assertSame(2, $log->prune());
        self::assertSame(['a', 'b'], $this->pdo->query('SELECT query FROM station0_search_log ORDER BY query')->fetchAll(PDO::FETCH_COLUMN));
    }

    public function testClear(): void
    {
        $log = new SearchLog($this->pdo);
        $log->record('x', '', 1);
        $log->clear();
        self::assertSame([], $log->report(365)['entries']);
        self::assertTrue($log->record('x', '', 1), 'counted again after a clear');
    }

    private function row(string $query, string $lang, int $dayOffset, int $hits, int $results): void
    {
        $this->pdo->prepare('INSERT INTO station0_search_log (query, lang, day, hits, results) VALUES (?, ?, ?, ?, ?)')
            ->execute([$query, $lang, date('Y-m-d', strtotime($dayOffset . ' days')), $hits, $results]);
    }
}
