<?php

declare(strict_types=1);

namespace Station0\Tests\Service;

use PDO;
use PHPUnit\Framework\TestCase;
use Station0\Service\SearchLog;

final class SearchLogTest extends TestCase
{
    use \Station0\Tests\Support\DamagesSqlite;

    private PDO $pdo;
    private array $dirs = [];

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

    public function testFileDatabaseIsCreatedOnFirstUseInWalMode(): void
    {
        $dir  = $this->tempDir();
        $file = $dir . '/sub/' . SearchLog::FILE;
        $log  = new SearchLog($file);
        self::assertFileDoesNotExist($file, 'nothing opened before the first search');
        self::assertTrue($log->record('kůň', '', 1));
        self::assertFileExists($file);
        self::assertSame('wal', $log->pdo()->query('PRAGMA journal_mode')->fetchColumn());
        self::assertSame(['kůň'], array_column((new SearchLog($file))->report(1)['entries'], 'query'));
    }

    public function testBusyDatabaseSkipsTheSearchQuickly(): void
    {
        $file = $this->tempDir() . '/' . SearchLog::FILE;
        (new SearchLog($file))->record('first', '', 1);

        $lock = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $lock->exec('BEGIN IMMEDIATE');                      // another request holds the write lock

        $logger = new \Monolog\Logger('test', [$handler = new \Monolog\Handler\TestHandler()]);
        $log    = new SearchLog($file, logger: $logger);
        $start  = microtime(true);
        self::assertFalse($log->record('second', '', 1), 'not counted, no exception');
        self::assertFalse($log->record('third', '', 1));
        self::assertLessThan(2.0, microtime(true) - $start, 'waits about BUSY_MS, not PDO\'s default 60 s');
        self::assertCount(1, $handler->getRecords(), 'one warning per instance');
        self::assertStringContainsString('Search log write skipped', $handler->getRecords()[0]['message']);

        $lock->exec('ROLLBACK');
        self::assertTrue($log->record('fourth', '', 1), 'counts again once the lock is gone');
        self::assertSame(['first', 'fourth'], $this->pdoOf($file)->query('SELECT query FROM station0_search_log ORDER BY query')->fetchAll(PDO::FETCH_COLUMN));
    }

    public function testRowsOfTheMainDatabaseMoveToTheNewFile(): void
    {
        new SearchLog($this->pdo);                           // ≤ 0.23: table in the main database
        $this->row('kontakt', '', -1, 5, 2);
        $this->row('ceník', 'en', 0, 1, 0);

        $file = $this->tempDir() . '/' . SearchLog::FILE;
        $log  = new SearchLog($file, legacy: fn () => $this->pdo);
        self::assertSame(['kontakt', 'ceník'], array_column($log->report(30)['entries'], 'query'));
        self::assertSame(6, $log->report(30)['searches']);
        self::assertFalse($this->pdo->query("SELECT 1 FROM sqlite_master WHERE name = 'station0_search_log'")->fetchColumn(), 'dropped from the main database');

        $called = false;
        (new SearchLog($file, legacy: function () use (&$called) { $called = true; return $this->pdo; }))->report(30);
        self::assertFalse($called, 'an existing file never reads the main database');
    }

    private function tempDir(): string
    {
        $dir = sys_get_temp_dir() . '/s0-searchlog-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $this->dirs[] = $dir;
        return $dir;
    }

    private function pdoOf(string $file): PDO
    {
        return new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    }

    protected function tearDown(): void
    {
        foreach ($this->dirs as $dir) {
            exec('rm -rf ' . escapeshellarg($dir));
        }
    }

    private function row(string $query, string $lang, int $dayOffset, int $hits, int $results): void
    {
        $this->pdo->prepare('INSERT INTO station0_search_log (query, lang, day, hits, results) VALUES (?, ?, ?, ?, ?)')
            ->execute([$query, $lang, date('Y-m-d', strtotime($dayOffset . ' days')), $hits, $results]);
    }

    /** A visitor's search notes the damage; repair and count follow after the response. */
    public function testDamagedIndexesAreRepairedAfterTheResponse(): void
    {
        [$dir, $file] = $this->filled(40);
        self::damageIndexes($file, "DELETE FROM station0_search_log WHERE query = 'word 7'", 'station0_search_log');
        $jobs = [];
        $handler = new \Monolog\Handler\TestHandler();
        $log = new SearchLog($file, logger: new \Monolog\Logger('t', [$handler]), sqlite: ['journal' => 'delete'],
            defer: function (callable $job) use (&$jobs): void { $jobs[] = $job; });

        self::assertFalse($log->record('word 7', '', 1));
        self::assertNotSame(['ok'], self::integrity($file), 'nothing repaired while the visitor waits');
        self::assertSame([], $handler->getRecords());
        while ($jobs !== []) {
            array_shift($jobs)();
        }
        self::assertSame(['ok'], self::integrity($file));
        self::assertSame(40, $log->report(30, false, 100)['total'], 'every row, and the search counted');
        self::assertTrue($handler->hasWarningThatContains('had damaged indexes: rebuilt'));
        self::assertCount(1, self::kept($file, 'before-repair'));
    }

    /** A put-off repair that is due: done after the response of the next search, which is counted. */
    public function testADueRepairFollowsASearch(): void
    {
        [$dir, $file] = $this->filled(40);
        self::damageIndexes($file, "DELETE FROM station0_search_log WHERE query = 'word 7'", 'station0_search_log');
        self::putOff($file, ['next' => time() - 1]);
        $jobs = [];
        $log = new SearchLog($file, sqlite: ['journal' => 'delete'], defer: function (callable $job) use (&$jobs): void { $jobs[] = $job; });
        self::assertFalse($log->record('another', '', 1));
        self::assertNotSame(['ok'], self::integrity($file), 'nothing repaired while the visitor waits');
        while ($jobs !== []) {
            array_shift($jobs)();
        }
        self::assertSame(['ok'], self::integrity($file));
        self::assertSame(40, $log->report(30, false, 100)['total']);

        self::putOff($file, ['next' => time() + 60, 'paused' => time()]);
        self::assertFalse($log->record('while paused', '', 1));
        self::assertSame([], $jobs);
        try {
            $log->clear();
            self::fail('cleared while paused');
        } catch (\Station0\Support\SqliteOnHold) {
            self::assertSame(40, $log->report(30, false, 100)['total']);
        }
    }

    public function testDamagedPagesKeepTheFileAndTheReadableRows(): void
    {
        [$dir, $file] = $this->filled(400);
        self::damageTable($file, 'station0_search_log');
        $before = hash_file('sha256', $file);
        $handler = new \Monolog\Handler\TestHandler();
        $log = new SearchLog($file, logger: new \Monolog\Logger('t', [$handler]), sqlite: ['journal' => 'delete']);
        $total = $log->report(30, false, 1000)['total'];
        self::assertTrue($total > 200 && $total < 400, (string) $total);
        self::assertSame($before, hash_file('sha256', $dir . '/' . self::kept($file, 'damaged')[0]));
        self::assertTrue($handler->hasWarningThatContains('a new file took its place'));
    }

    /** @return array{string, string} */
    private function filled(int $queries): array
    {
        $dir = sys_get_temp_dir() . '/s0-searchlog-' . bin2hex(random_bytes(5));
        mkdir($dir);
        $this->dirs[] = $dir;
        $file = $dir . '/search-log.sqlite';
        $log = new SearchLog($file, sqlite: ['journal' => 'delete']);
        for ($i = 0; $i < $queries; $i++) {
            $log->record('word ' . $i, '', 1);
        }
        unset($log);
        return [$dir, $file];
    }
}
