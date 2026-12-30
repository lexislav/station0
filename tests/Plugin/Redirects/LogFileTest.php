<?php

declare(strict_types=1);

namespace Station0\Tests\Plugin\Redirects;

use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PDO;
use PHPUnit\Framework\TestCase;
use Station0\Plugin\Redirects\Log;
use Station0\Support\Fs;
use Station0\Support\Sqlite;
use Station0\Support\SqliteRepair;
use Station0\Tests\Support\DamagesSqlite;

/**
 * The log's own file (writable/redirects.sqlite): moving the rows of the
 * main database (≤ 0.60.18) over, lock waits, damage, storage that refuses.
 */
final class LogFileTest extends TestCase
{
    use DamagesSqlite;

    private string $dir;
    private string $main;
    private string $file;
    private TestHandler $handler;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/s0-redirlog-' . bin2hex(random_bytes(5));
        mkdir($this->dir);
        $this->main    = $this->dir . '/db.sqlite';
        $this->file    = $this->dir . '/' . Log::FILE;
        $this->handler = new TestHandler();
    }

    protected function tearDown(): void
    {
        @chmod($this->dir, 0775);
        Fs::removeTree($this->dir);
    }

    private function log(array $sqlite = []): Log
    {
        return new Log($this->file, ['/wp-*'], legacy: $this->main, sqlite: $sqlite, logger: new Logger('t', [$this->handler]));
    }

    private static function open(string $file): PDO
    {
        return new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    }

    /** The main database as 0.60.18 left it: accounts, migration records, $paths logged misses. */
    private function mainDatabase(int $paths = 3): PDO
    {
        $pdo = self::open($this->main);
        $pdo->exec("CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT); INSERT INTO users VALUES (1, 'a@example.com');
            CREATE TABLE station0_migrations (id TEXT PRIMARY KEY, applied_at TEXT NOT NULL);
            INSERT INTO station0_migrations VALUES ('redirects.001-404-log', 'x'), ('redirects.002-404-history', 'x'), ('other.001', 'x');
            CREATE TABLE station0_404 (path TEXT PRIMARY KEY, hits INTEGER NOT NULL DEFAULT 1, first_seen TEXT NOT NULL,
                last_seen TEXT NOT NULL, referrer TEXT, ignored INTEGER NOT NULL DEFAULT 0);
            CREATE INDEX station0_404_last_seen ON station0_404 (last_seen);
            CREATE TABLE station0_redirect_hits (rule TEXT PRIMARY KEY, hits INTEGER NOT NULL DEFAULT 0, last_hit TEXT);
            CREATE TABLE station0_404_daily (day TEXT NOT NULL, path TEXT NOT NULL, hits INTEGER NOT NULL DEFAULT 1, PRIMARY KEY (day, path));
            CREATE TABLE station0_404_refs (path TEXT NOT NULL, referrer TEXT NOT NULL, internal INTEGER NOT NULL DEFAULT 0,
                hits INTEGER NOT NULL DEFAULT 1, last_seen TEXT NOT NULL, PRIMARY KEY (path, referrer));
            BEGIN");
        $now = date('c');
        $day = date('Y-m-d');
        for ($i = 1; $i <= $paths; $i++) {
            $pdo->exec("INSERT INTO station0_404 VALUES ('/p{$i}', 5, '{$now}', '{$now}', 'https://a.example/', " . ($i === 1 ? 1 : 0) . ");
                INSERT INTO station0_404_daily VALUES ('{$day}', '/p{$i}', 5);
                INSERT INTO station0_404_refs VALUES ('/p{$i}', 'https://a.example/', 1, 4, '{$now}');
                INSERT INTO station0_redirect_hits VALUES ('rule{$i}', 7, '{$now}')");
        }
        $pdo->exec('COMMIT');
        return $pdo;
    }

    /** @return list<string> */
    private static function tables(PDO $pdo): array
    {
        return $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
    }

    private static function sum(PDO $pdo, string $table): array
    {
        return array_map('intval', $pdo->query("SELECT COUNT(*), COALESCE(SUM(hits), 0) FROM {$table}")->fetch(PDO::FETCH_NUM));
    }

    public function testNothingIsOpenedBeforeTheFirstUseAndIgnoredPathsNeverOpenIt(): void
    {
        $log = $this->log();
        self::assertFalse($log->record404('/wp-login'));
        self::assertFileDoesNotExist($this->file);
        self::assertTrue($log->record404('/missing'));
        self::assertFileExists($this->file);
        self::assertFileDoesNotExist($this->main, 'a missing main database is not created');
        self::assertSame('wal', self::open($this->file)->query('PRAGMA journal_mode')->fetchColumn());
    }

    public function testRowsOfTheMainDatabaseMoveOverAndTheOldTablesGo(): void
    {
        $this->mainDatabase(4500);   // more than two chunks
        $log = $this->log();
        $log->record404('/p2');
        $log->hit('rule3');

        $pdo = self::open($this->file);
        self::assertSame([4500, 22501], self::sum($pdo, 'station0_404'));
        self::assertSame([4500, 22501], self::sum($pdo, 'station0_404_daily'));
        self::assertSame([4500, 18000], self::sum($pdo, 'station0_404_refs'));
        self::assertSame([4500, 31501], self::sum($pdo, 'station0_redirect_hits'));
        self::assertSame(['/p1'], array_column($log->entries(10, true), 'path'), 'the ignored flag is kept');
        self::assertTrue($log->referrers(['/p9'])['/p9'][0]['internal']);

        $main = self::open($this->main);
        self::assertSame(['station0_migrations', 'users'], self::tables($main));
        self::assertSame(['other.001'], $main->query('SELECT id FROM station0_migrations')->fetchAll(PDO::FETCH_COLUMN),
            'an older version would create its tables again');
        self::assertSame('ok', $main->query('PRAGMA integrity_check')->fetchColumn());
        self::assertSame([], $this->handler->getRecords());
    }

    public function testABusyMainDatabaseOnlyPostponesTheMove(): void
    {
        $main = $this->mainDatabase();
        $main->exec('BEGIN EXCLUSIVE');
        try {
            $this->log(['busyMs' => 30])->hit('rule1');
            self::fail('counted beside a missing import');
        } catch (\PDOException $e) {
            self::assertSame(5, Sqlite::code($e));
        } finally {
            $main->exec('ROLLBACK');
        }
        self::assertSame([3, 21], self::sum($main, 'station0_redirect_hits'));
        $main = null;

        $this->log()->hit('rule1');
        self::assertSame([3, 22], self::sum(self::open($this->file), 'station0_redirect_hits'));
        self::assertSame(['station0_migrations', 'users'], self::tables(self::open($this->main)));
    }

    public function testTablesThatCouldNotBeDroppedGoLaterAndAreNotImportedTwice(): void
    {
        $main = $this->mainDatabase();
        $main->exec('BEGIN IMMEDIATE');   // readable, not writable
        $this->log(['busyMs' => 30])->hit('rule1');
        self::assertTrue($this->handler->hasWarningThatContains('not dropped'));
        $main->exec('ROLLBACK');
        self::assertContains('station0_404', self::tables($main));
        $main = null;

        $this->log()->hit('rule1');
        self::assertSame([3, 23], self::sum(self::open($this->file), 'station0_redirect_hits'));
        self::assertSame(['station0_migrations', 'users'], self::tables(self::open($this->main)));
    }

    public function testADamagedMainDatabaseDoesNotStopTheLog(): void
    {
        file_put_contents($this->main, str_repeat('not a database ', 500));
        $this->log()->hit('r');
        self::assertSame([1, 1], self::sum(self::open($this->file), 'station0_redirect_hits'));
        self::assertTrue($this->handler->hasWarningThatContains('old log not moved'));
        self::assertStringStartsWith('not a database', (string) file_get_contents($this->main), 'never replaced');

        $n = count($this->handler->getRecords());
        $this->log()->hit('r');
        self::assertCount($n, $this->handler->getRecords(), 'tried once');
    }

    /**
     * Eight processes make the first requests after the update at the same
     * moment. A count may be given up (switching a new file to WAL does not
     * wait for a lock), the moved rows and every reported count are there.
     */
    public function testParallelFirstRequestsLoseAndDoubleNothing(): void
    {
        $this->mainDatabase(1500);
        $code = 'require $argv[1]; [, , $file, $main, $start] = $argv;'
            . ' $log = new Station0\Plugin\Redirects\Log($file, legacy: $main, sqlite: ["busyMs" => 10000, "journal" => $argv[5]]);'
            . ' while (microtime(true) < (float) $start) { usleep(500); }'
            . ' $h = $m = 0; for ($i = 0; $i < 5; $i++) { try { $log->hit("rule1"); $h++; } catch (PDOException) {} try { $log->record404("/p2"); $m++; } catch (PDOException) {} }'
            . ' echo json_encode([$h, $m]);';
        foreach (['wal', 'delete'] as $journal) {
            $file  = $this->dir . '/' . $journal . '.sqlite';
            if ($journal === 'delete') {
                @unlink($this->main);
                $this->mainDatabase(1500);
            }
            $start = (string) (microtime(true) + 0.5);
            $procs = $pipes = [];
            for ($i = 0; $i < 8; $i++) {
                $procs[$i] = proc_open([PHP_BINARY, '-r', $code, '--', dirname(__DIR__, 3) . '/vendor/autoload.php', $file, $this->main, $start, $journal],
                    [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$i]);
            }
            $hits = $misses = 0;
            foreach ($procs as $i => $proc) {
                $out = json_decode((string) stream_get_contents($pipes[$i][1]), true);
                self::assertIsArray($out, $journal . ': ' . stream_get_contents($pipes[$i][2]));
                proc_close($proc);
                $hits   += $out[0];
                $misses += $out[1];
            }
            self::assertGreaterThan(0, $hits, $journal);
            $pdo = self::open($file);
            self::assertSame([1500, 7500 + $misses], self::sum($pdo, 'station0_404'), $journal);
            self::assertSame([1500, 7500 + $misses], self::sum($pdo, 'station0_404_daily'), $journal);
            self::assertSame([1500, 10500 + $hits], self::sum($pdo, 'station0_redirect_hits'), $journal);
            self::assertSame(['station0_migrations', 'users'], self::tables(self::open($this->main)), $journal);
        }
    }

    public function testABusyFileIsGivenUpQuickly(): void
    {
        $this->log()->hit('r');
        $lock = self::open($this->file);
        $lock->exec('BEGIN IMMEDIATE');
        $start = microtime(true);
        try {
            $this->log()->hit('r');
            self::fail('counted under a foreign lock');
        } catch (\PDOException $e) {
            self::assertSame(5, Sqlite::code($e));
        }
        self::assertLessThan(2.0, microtime(true) - $start, 'about BUSY_MS, not PDO\'s 60 s');
        $lock->exec('ROLLBACK');
        self::assertSame(1, $this->log()->hits()['r']['hits']);
    }

    /** A sign-in (write to the main database) goes on while the log is locked, and the other way round. */
    public function testTheLogAndTheMainDatabaseDoNotShareALock(): void
    {
        $main = $this->mainDatabase();
        $log  = $this->log();
        $log->hit('r');
        $main->exec('BEGIN EXCLUSIVE');
        $log->hit('r');
        $log->record404('/x');
        self::assertSame(2, $log->hits()['r']['hits']);
        $main->exec('ROLLBACK');
    }

    public function testADamagedFileIsReplacedAndTheHitCounted(): void
    {
        $this->mainDatabase();
        $this->log()->hit('rule1');
        foreach (['-wal', '-shm'] as $suffix) {
            @unlink($this->file . $suffix);
        }
        file_put_contents($this->file, str_repeat('garbage ', 1000));

        $log = $this->log();
        $log->hit('new');
        self::assertSame(['new'], array_keys($log->hits()));
        self::assertTrue($this->handler->hasWarningThatContains('is damaged beyond a rebuild of its indexes'));
        $kept = self::kept($this->file, 'damaged');
        self::assertCount(1, $kept);
        self::assertStringStartsWith('garbage', (string) file_get_contents($this->dir . '/' . $kept[0]));
        self::assertSame(1, (int) self::open($this->main)->query('SELECT COUNT(*) FROM users')->fetchColumn());
    }

    /** Damage past the header: the file opens, a statement fails. */
    public function testDamagedPagesAreFoundWhileReading(): void
    {
        $log = $this->log(['journal' => 'delete']);
        for ($i = 0; $i < 300; $i++) {
            $log->record404('/some/long/path/' . $i);
        }
        unset($log);
        $fh = fopen($this->file, 'r+');
        fseek($fh, 4096);
        fwrite($fh, str_repeat("\xff", (int) filesize($this->file) - 4096));
        fclose($fh);

        self::assertSame([], $this->log(['journal' => 'delete'])->entries());
        self::assertTrue($this->handler->hasWarningThatContains('a new file took its place'));
        self::assertCount(1, self::kept($this->file, 'damaged'));
    }

    private function fill(int $paths): void
    {
        $log = $this->log(['journal' => 'delete']);
        $log->hit('rule');
        for ($i = 0; $i < $paths; $i++) {
            $log->record404('/some/long/path/' . $i);
        }
        $log->patient()->ignore('/some/long/path/3');
    }

    public function testDamagedIndexesAreRepairedAndTheMissCounted(): void
    {
        $this->fill(300);
        self::damageIndexes($this->file, "DELETE FROM station0_404 WHERE path = '/some/long/path/7'", 'station0_404');

        $log = $this->log(['journal' => 'delete']);
        $log->record404('/some/long/path/7');
        $log->record404('/new');

        self::assertSame(['ok'], self::integrity($this->file));
        $pdo = self::open($this->file);
        self::assertSame(301, (int) $pdo->query('SELECT COUNT(*) FROM station0_404')->fetchColumn());
        self::assertSame(1, (int) $pdo->query("SELECT ignored FROM station0_404 WHERE path = '/some/long/path/3'")->fetchColumn());
        self::assertSame(1, $log->hits()['rule']['hits']);
        self::assertTrue($this->handler->hasWarningThatContains('had damaged indexes: rebuilt'));
        self::assertCount(1, self::kept($this->file, 'before-repair'));
    }

    /** No error, only its time has come: the next counted miss repairs first. */
    public function testADueRepairFollowsAMiss(): void
    {
        $this->fill(300);
        self::damageIndexes($this->file, "DELETE FROM station0_404 WHERE path = '/some/long/path/7'", 'station0_404');
        self::putOff($this->file, ['next' => time() - 1]);
        $this->log(['journal' => 'delete'])->record404('/new');
        self::assertSame(['ok'], self::integrity($this->file));
        self::assertSame(300, (int) self::open($this->file)->query('SELECT COUNT(*) FROM station0_404')->fetchColumn());
    }

    /** Beyond that: what can be read moves on, "ignored" included, and the damaged file stays. */
    public function testReadableRowsSurviveDamagedPages(): void
    {
        $this->fill(300);
        self::damageTable($this->file, 'station0_404_daily');
        Fs::removeTree($this->dir . '/' . SqliteRepair::HOME);   // today's check ran while the log was filled
        $before = hash_file('sha256', $this->file);

        $log = $this->log(['journal' => 'delete']);
        self::assertSame(SqliteRepair::REPLACED, $log->checkDaily());

        $pdo = self::open($this->file);
        self::assertSame(300, (int) $pdo->query('SELECT COUNT(*) FROM station0_404')->fetchColumn());
        self::assertSame(1, (int) $pdo->query("SELECT ignored FROM station0_404 WHERE path = '/some/long/path/3'")->fetchColumn());
        $daily = (int) $pdo->query('SELECT COUNT(*) FROM station0_404_daily')->fetchColumn();
        self::assertTrue($daily > 100 && $daily < 300, (string) $daily);
        self::assertSame(1, $log->hits()['rule']['hits']);
        self::assertSame($before, hash_file('sha256', $this->dir . '/' . self::kept($this->file, 'damaged')[0]));
    }

    /** The log's file as 0.64 wrote it ($version 1: the main database could not be cleared yet). */
    private function oldFile(int $paths = 3, int $version = 2): PDO
    {
        $pdo = self::open($this->file);
        $pdo->exec("CREATE TABLE station0_404 (path TEXT PRIMARY KEY, hits INTEGER NOT NULL DEFAULT 1, first_seen TEXT NOT NULL,
                last_seen TEXT NOT NULL, referrer TEXT, ignored INTEGER NOT NULL DEFAULT 0);
            CREATE INDEX station0_404_last_seen ON station0_404 (last_seen);
            CREATE TABLE station0_redirect_hits (rule TEXT PRIMARY KEY, hits INTEGER NOT NULL DEFAULT 0, last_hit TEXT);
            CREATE TABLE station0_404_daily (day TEXT NOT NULL, path TEXT NOT NULL, hits INTEGER NOT NULL DEFAULT 1, PRIMARY KEY (day, path));
            CREATE INDEX station0_404_daily_path ON station0_404_daily (path, day);
            CREATE TABLE station0_404_refs (path TEXT NOT NULL, referrer TEXT NOT NULL, internal INTEGER NOT NULL DEFAULT 0,
                hits INTEGER NOT NULL DEFAULT 1, last_seen TEXT NOT NULL, PRIMARY KEY (path, referrer));
            PRAGMA user_version = {$version}; BEGIN");
        $now = date('c');
        $day = date('Y-m-d');
        for ($i = 1; $i <= $paths; $i++) {
            $pdo->exec("INSERT INTO station0_404 VALUES ('/some/long/path/{$i}', 5, '{$now}', '{$now}', 'https://a.example/', " . ($i === 1 ? 1 : 0) . ");
                INSERT INTO station0_404_daily VALUES ('{$day}', '/some/long/path/{$i}', 5);
                INSERT INTO station0_404_refs VALUES ('/some/long/path/{$i}', 'https://a.example/', 0, 5, '{$now}')");
        }
        $pdo->exec("INSERT INTO station0_redirect_hits VALUES ('rule', 7, '{$now}'); COMMIT");
        return $pdo;
    }

    /** @return array{int, list<string>} user_version, columns of the log and its history */
    private static function shape(string $file): array
    {
        $pdo = self::open($file);
        return [(int) $pdo->query('PRAGMA user_version')->fetchColumn(), [
            ...$pdo->query('PRAGMA table_info(station0_404)')->fetchAll(PDO::FETCH_COLUMN, 1),
            ...$pdo->query('PRAGMA table_info(station0_404_daily)')->fetchAll(PDO::FETCH_COLUMN, 1),
        ]];
    }

    private const OLD_COLUMNS = ['path', 'hits', 'first_seen', 'last_seen', 'referrer', 'ignored', 'day', 'path', 'hits'];
    private const NEW_COLUMNS = ['path', 'hits', 'first_seen', 'last_seen', 'referrer', 'ignored', 'bots', 'engines', 'day', 'path', 'hits', 'bots', 'engines'];

    public function testAFileOf064GetsTheNewColumnsAndItsMissesCountAsPeople(): void
    {
        $this->oldFile(300);
        $this->log()->record404('/some/long/path/2', kind: 'bots');
        self::assertSame([3, self::NEW_COLUMNS], self::shape($this->file));

        $log = $this->log();
        self::assertSame(['people' => 299, 'engines' => 0, 'bots' => 1, 'all' => 299, 'others' => 0], $log->kindCounts());
        self::assertSame(['hits' => 5, 'people' => 5, 'bots' => 1],
            array_intersect_key($log->search(['kind' => 'people', 'q' => '/path/2', 'sort' => 'path', 'dir' => 'asc'])['entries'][0], ['hits' => 1, 'people' => 1, 'bots' => 1]));
        self::assertSame(1500, $log->trend(7)[6]['open'] + $log->trend(7)[6]['closed']);
        self::assertSame(7, $log->hits()['rule']['hits']);
        self::assertSame(['ok'], self::integrity($this->file));

        // An older version of the code goes on with the file: its misses count as people.
        self::open($this->file)->exec("INSERT INTO station0_404 (path, hits, first_seen, last_seen, referrer) VALUES ('/x', 1, 'a', 'b', NULL)");
        self::assertSame(300, $this->log()->kindCounts()['people']);
        self::assertSame([], $this->handler->getRecords());
    }

    /** The step fails half way (its second table is missing) or finds the file locked: nothing changed, done next time. */
    public function testAFailedStepLeavesTheOldFileAndIsRetried(): void
    {
        $old = $this->oldFile();
        $old->exec('ALTER TABLE station0_404_daily RENAME TO away');
        try {
            $this->log()->record404('/x');
            self::fail('counted in half a schema');
        } catch (\PDOException $e) {
            self::assertStringContainsString('station0_404_daily', $e->getMessage());
        }
        self::assertSame([2, array_slice(self::OLD_COLUMNS, 0, 6)], self::shape($this->file), 'the first table was rolled back');
        $old->exec('ALTER TABLE away RENAME TO station0_404_daily');

        $old->exec('BEGIN IMMEDIATE');
        try {
            $this->log(['busyMs' => 30])->record404('/x');
            self::fail('no lock met');
        } catch (\PDOException $e) {
            self::assertSame(5, Sqlite::code($e));
        }
        $old->exec('ROLLBACK');
        self::assertSame([2, self::OLD_COLUMNS], self::shape($this->file));

        $this->log()->record404('/x');
        self::assertSame([3, self::NEW_COLUMNS], self::shape($this->file));
        self::assertSame(4, $this->log()->kindCounts()['all'] + 1, 'one of the four is ignored');
    }

    /** The columns don't wait for the main database to let its old tables go. */
    public function testTheStepWorksWhileTheOldTablesCannotBeDropped(): void
    {
        $this->oldFile(version: 1);
        $main = $this->mainDatabase();
        $main->exec('BEGIN IMMEDIATE');
        $this->log(['busyMs' => 30])->record404('/x', kind: 'bots');
        self::assertSame([1, self::NEW_COLUMNS], self::shape($this->file));
        $main->exec('ROLLBACK');
        $main = null;
        $this->log()->record404('/x', kind: 'bots');
        self::assertSame([3, self::NEW_COLUMNS], self::shape($this->file));
        self::assertSame(2, $this->log()->entries(1, kind: 'bots')[0]['hits']);
        self::assertSame(3, $this->log()->kindCounts()['all'], 'the main database was not imported a second time');
        self::assertSame(['station0_migrations', 'users'], self::tables(self::open($this->main)));
    }

    /** @return array{int, int, int, int} people and bots in the log, in the history */
    private static function kinds(string $file): array
    {
        $pdo = self::open($file);
        return array_map('intval', [
            ...$pdo->query('SELECT SUM(hits - bots - engines), SUM(bots) FROM station0_404')->fetch(PDO::FETCH_NUM),
            ...$pdo->query('SELECT SUM(hits - bots - engines), SUM(bots) FROM station0_404_daily')->fetch(PDO::FETCH_NUM),
        ]);
    }

    /** Rows moved over from the main database are sorted too, the ignored one included. */
    public function testSelfReferredMissesFromTheMainDatabaseBecomeBots(): void
    {
        $main = $this->mainDatabase(4);   // 5 hits each, /p1 ignored
        $main->exec("UPDATE station0_404_refs SET referrer = 'https://site.test' || path, hits = 5 WHERE path IN ('/p1', '/p2');
            UPDATE station0_404_refs SET referrer = 'https://site.test' || path, hits = 2 WHERE path = '/p3'");
        $main = null;
        self::assertSame(3, $this->log()->sortSelfReferrers());
        self::assertSame([8, 12, 10, 10], self::kinds($this->file));
        self::assertSame(0, $this->log()->sortSelfReferrers());
        self::assertSame([8, 12, 10, 10], self::kinds($this->file));
        self::assertSame(['/p3' => 3, '/p4' => 5], array_column($this->log()->search(['kind' => 'people', 'sort' => 'path', 'dir' => 'asc'])['entries'], 'hits', 'path'));
        self::assertSame([['/p1', 5]], array_map(fn (array $e) => [$e['path'], $e['bots']], $this->log()->search(['ignored' => true])['entries']));
    }

    /** Opened by several people at once, on a file nobody has updated yet: each miss is moved once. */
    public function testParallelViewsMoveTheMissesOnce(): void
    {
        $old = $this->oldFile(400);
        $old->exec("UPDATE station0_404_refs SET referrer = 'https://site.test' || path, internal = 1, hits = 2");
        $old = null;
        $code = 'require $argv[1]; $log = (new Station0\Plugin\Redirects\Log($argv[2], sqlite: ["busyMs" => 10000, "journal" => "delete"]));'
            . ' while (microtime(true) < (float) $argv[3]) { usleep(500); } echo $log->sortSelfReferrers();';
        $start = (string) (microtime(true) + 0.5);
        $procs = $pipes = [];
        for ($i = 0; $i < 6; $i++) {
            $procs[$i] = proc_open([PHP_BINARY, '-r', $code, '--', dirname(__DIR__, 3) . '/vendor/autoload.php', $this->file, $start], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$i]);
        }
        $moved = 0;
        foreach ($procs as $i => $proc) {
            $moved += (int) stream_get_contents($pipes[$i][1]);
            self::assertSame('', stream_get_contents($pipes[$i][2]));
            self::assertSame(0, proc_close($proc));
        }
        self::assertSame(400, $moved);
        self::assertSame([1200, 800, 2000, 0], self::kinds($this->file));
    }

    /** A step that fails moves nothing and keeps the proof for the next time. */
    public function testAFailedMoveChangesNothing(): void
    {
        $old = $this->oldFile();
        $old->exec("UPDATE station0_404_refs SET referrer = 'https://site.test' || path, internal = 1");
        $this->log()->kindCounts();   // the columns are there
        $old->exec("CREATE TRIGGER t BEFORE UPDATE ON station0_404_daily BEGIN SELECT RAISE(ABORT, 'no'); END");
        try {
            $this->log()->sortSelfReferrers();
            self::fail('moved half of it');
        } catch (\PDOException $e) {
            self::assertStringContainsString('no', $e->getMessage());
        }
        self::assertSame([15, 0, 15, 0], self::kinds($this->file));
        $old->exec('DROP TRIGGER t');
        self::assertSame(3, $this->log()->sortSelfReferrers());
        self::assertSame([0, 15, 0, 15], self::kinds($this->file));
    }

    public function testParallelFirstRequestsAfterTheUpdate(): void
    {
        $this->oldFile(1500);
        $code = 'require $argv[1]; $log = new Station0\Plugin\Redirects\Log($argv[2], sqlite: ["busyMs" => 10000, "journal" => "delete"]);'
            . ' while (microtime(true) < (float) $argv[3]) { usleep(500); }'
            . ' for ($i = 0; $i < 5; $i++) { $log->record404("/new", kind: "bots"); }';
        $start = (string) (microtime(true) + 0.5);
        $procs = $pipes = [];
        for ($i = 0; $i < 6; $i++) {
            $procs[$i] = proc_open([PHP_BINARY, '-r', $code, '--', dirname(__DIR__, 3) . '/vendor/autoload.php', $this->file, $start], [2 => ['pipe', 'w']], $pipes[$i]);
        }
        foreach ($procs as $i => $proc) {
            self::assertSame('', stream_get_contents($pipes[$i][2]));
            self::assertSame(0, proc_close($proc));
        }
        self::assertSame([3, self::NEW_COLUMNS], self::shape($this->file));
        self::assertSame([1501, 7530], self::sum(self::open($this->file), 'station0_404'));
        self::assertSame(30, $this->log()->entries(1, kind: 'bots')[0]['hits']);
    }

    /** Damaged before the step: the new file has columns the old one never had, and every readable row. */
    public function testReadableRowsOfADamagedFileOf064Survive(): void
    {
        foreach (['station0_404_daily' => 'station0_404', 'station0_404' => 'station0_404_daily'] as $damaged => $sound) {
            $this->oldFile(300);
            self::damageTable($this->file, $damaged);
            $log = $this->log(['journal' => 'delete']);
            self::assertSame(SqliteRepair::REPLACED, $log->checkDaily(), $damaged);

            $pdo = self::open($this->file);
            self::assertSame([300, 1500], self::sum($pdo, $sound), $damaged);
            [$rows, $hits] = self::sum($pdo, $damaged);
            self::assertTrue($rows > 100 && $rows < 300, "{$damaged}: {$rows}");
            self::assertSame(5 * $rows, $hits);
            self::assertSame([300, 1500], self::sum($pdo, 'station0_404_refs'));

            $log->record404('/new', kind: 'bots');
            self::assertSame([3, self::NEW_COLUMNS], self::shape($this->file));
            self::assertSame(1, $log->kindCounts()['bots']);
            self::assertSame(7, $log->hits()['rule']['hits']);
            self::assertSame(['ok'], self::integrity($this->file));
            self::assertTrue($this->handler->hasWarningThatContains($damaged . ' only in part'));

            unset($pdo, $log);
            $this->handler->clear();
            Fs::removeTree($this->dir);
            mkdir($this->dir);
        }
    }

    /** Only its indexes damaged: all rows move with the old columns, then the step adds the new ones. */
    public function testAFileOf064WithDamagedIndexPagesIsMovedAndUpdated(): void
    {
        $this->oldFile(300);
        self::shareIndexPage($this->file, 'station0_404_daily_path', 'station0_404_daily');
        $log = $this->log(['journal' => 'delete']);
        self::assertSame(SqliteRepair::MOVED, $log->checkDaily());
        self::assertSame([2, self::OLD_COLUMNS], self::shape($this->file));
        $log->record404('/new', kind: 'engines');
        self::assertSame([3, self::NEW_COLUMNS], self::shape($this->file));
        self::assertSame([301, 1501], self::sum(self::open($this->file), 'station0_404'));
    }

    /** Damaged index pages: all rows move, and the log says "all", not "readable". */
    public function testDamagedIndexPagesLoseNothing(): void
    {
        $this->fill(300);
        Fs::removeTree($this->dir . '/' . SqliteRepair::HOME);
        self::shareIndexPage($this->file, 'station0_404_daily_path', 'station0_404_daily');
        self::assertSame(SqliteRepair::MOVED, $this->log(['journal' => 'delete'])->checkDaily());
        $pdo = self::open($this->file);
        self::assertSame([300, 300], [(int) $pdo->query('SELECT COUNT(*) FROM station0_404')->fetchColumn(),
            (int) $pdo->query('SELECT COUNT(*) FROM station0_404_daily')->fetchColumn()]);
        self::assertSame(1, $this->log(['journal' => 'delete'])->hits()['rule']['hits']);
        self::assertTrue($this->handler->hasWarningThatContains('with all 601 rows in 4 tables'));
    }

    /** Damaged before the rows of the main database were moved: they are the only copy, and still move. */
    public function testRowsOfTheMainDatabaseSurviveADamagedNewFile(): void
    {
        $this->mainDatabase();
        file_put_contents($this->file, str_repeat('garbage ', 1000));
        self::assertCount(2, $this->log()->entries(), 'one of the three is ignored');
        self::assertSame(3, (int) self::open($this->file)->query('SELECT COUNT(*) FROM station0_404')->fetchColumn());
        self::assertCount(1, self::kept($this->file, 'damaged'));
    }

    public function testALockIsNoReasonForARepair(): void
    {
        $this->fill(3);
        Fs::removeTree($this->dir . '/' . SqliteRepair::HOME);
        self::damageIndexes($this->file, "DELETE FROM station0_404 WHERE path = '/some/long/path/1'");
        $before = hash_file('sha256', $this->file);
        $lock = self::open($this->file);
        $lock->exec('BEGIN EXCLUSIVE');
        try {
            $this->log(['journal' => 'delete', 'busyMs' => 50])->hit('r');
            self::fail('no lock met');
        } catch (\PDOException $e) {
            self::assertStringContainsString('database is locked', $e->getMessage());
        }
        $lock->exec('ROLLBACK');
        self::assertSame($before, hash_file('sha256', $this->file));
        self::assertDirectoryDoesNotExist($this->dir . '/' . SqliteRepair::HOME);
        self::assertSame([], $this->handler->getRecords());
    }

    public function testPatientWaitsForTheLock(): void
    {
        $log = $this->log();
        $log->hit('r');
        $holder = proc_open([PHP_BINARY, '-r', '$p = new PDO("sqlite:" . $argv[1]); $p->exec("BEGIN IMMEDIATE"); echo "x"; usleep(600000); $p->exec("COMMIT");',
            '--', $this->file], [1 => ['pipe', 'w']], $pipes);
        fread($pipes[1], 1);
        $log->patient()->ignore('/x');   // longer than BUSY_MS
        self::assertSame(1, $log->hits()['r']['hits']);
        proc_close($holder);
    }
}
