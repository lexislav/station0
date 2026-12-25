<?php

declare(strict_types=1);

namespace Station0\Tests\Support;

use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Station0\Support\Fs;
use Station0\Support\Sqlite;
use Station0\Support\SqliteIntegrity;
use Station0\Support\SqliteOnHold;
use Station0\Support\SqliteRepair;

/** Support\SqliteRepair and SqliteIntegrity: what is repaired, what is kept, limits, two processes. */
final class SqliteRepairTest extends TestCase
{
    use DamagesSqlite;

    private string $dir;
    private string $file;
    private TestHandler $handler;
    private int $now;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/s0-repair-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0775, true);
        $this->file = $this->dir . '/t.sqlite';
        $this->handler = new TestHandler();
        $this->now = time();
        $pdo = Sqlite::open($this->file, ['journal' => 'delete']);
        $pdo->exec('CREATE TABLE t (id INTEGER PRIMARY KEY, k TEXT NOT NULL, n INTEGER NOT NULL); CREATE INDEX t_k ON t (k);
            CREATE TABLE u (k TEXT PRIMARY KEY, n INTEGER NOT NULL);
            WITH RECURSIVE c (i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM c WHERE i < 3000) INSERT INTO t SELECT i, \'key \' || i, i FROM c;
            INSERT INTO u SELECT k, n FROM t');
    }

    protected function tearDown(): void
    {
        Fs::removeTree($this->dir);
    }

    private function repair(?\Closure $rebuild = null, ?\Closure $scrub = null, string $journal = 'delete'): SqliteRepair
    {
        return new SqliteRepair($this->file, ['journal' => $journal, 'busyMs' => null], new Logger('t', [$this->handler]), 'Test',
            $rebuild, $scrub, graceMs: 0, clock: fn (): int => $this->now);
    }

    private static function salvageAll(): \Closure
    {
        return static function (?PDO $old, PDO $new): string {
            $new->exec('CREATE TABLE t (id INTEGER PRIMARY KEY, k TEXT NOT NULL, n INTEGER NOT NULL); CREATE TABLE u (k TEXT PRIMARY KEY, n INTEGER NOT NULL)');
            return SqliteRepair::salvage($old, $new, ['t', 'u']);
        };
    }

    private function breakIndexes(): void
    {
        self::damageIndexes($this->file, "DELETE FROM t WHERE id <= 5; INSERT INTO t VALUES (9001, 'late', 1); DELETE FROM u WHERE n = 7", 'u');
    }

    /** @return array<string, int> */
    private function rows(): array
    {
        $pdo = self::plain($this->file);
        return ['t' => (int) $pdo->query('SELECT COUNT(*) FROM t NOT INDEXED')->fetchColumn(),
            'u' => (int) $pdo->query('SELECT COUNT(*) FROM u NOT INDEXED')->fetchColumn()];
    }

    #[DataProvider('journals')]
    public function testDamagedIndexesAreRebuiltAndEveryRowKept(string $journal): void
    {
        $this->breakIndexes();
        self::assertSame(SqliteIntegrity::INDEXES, SqliteIntegrity::file($this->file)['state']);
        $damaged = hash_file('sha256', $this->file);
        if ($journal === 'wal') {
            Sqlite::open($this->file, ['journal' => 'wal'])->query('SELECT 1')->fetchAll();
            $damaged = hash_file('sha256', $this->file);
        }

        self::assertSame(SqliteRepair::REPAIRED, $this->repair(journal: $journal)->run(why: 'General error: 11 malformed'));

        self::assertSame(['ok'], self::integrity($this->file));
        self::assertSame(['t' => 2996, 'u' => 2999], $this->rows());
        self::assertSame(1, (int) self::plain($this->file)->query("SELECT n FROM t WHERE k = 'late'")->fetchColumn(), 'found by the index again');
        $copies = self::kept($this->file, 'before-repair');
        self::assertCount(1, $copies);
        self::assertSame($damaged, hash_file('sha256', $this->dir . '/' . $copies[0]), 'the file as it was');
        self::assertCount(1, $this->handler->getRecords(), 'one line');
        self::assertTrue($this->handler->hasWarningThatContains('had damaged indexes: rebuilt, 5995 rows in 2 tables all kept'));
        self::assertNull(SqliteRepair::onHold($this->file));
    }

    public static function journals(): array
    {
        return ['delete' => ['delete'], 'wal' => ['wal']];
    }

    public function testDamagedPagesStopTheWritesAndKeepTheFile(): void
    {
        self::damageTable($this->file, 't');
        $before = hash_file('sha256', $this->file);

        self::assertSame(SqliteRepair::KEPT, $this->repair()->run());

        self::assertSame($before, hash_file('sha256', $this->file), 'not one byte changed');
        self::assertSame([], self::kept($this->file, 'before-repair'), 'no second copy of the same file');
        self::assertSame(SqliteRepair::HOLD_STOPPED, SqliteRepair::onHold($this->file));
        self::assertTrue($this->handler->hasErrorThatContains('nothing is written to it any more'));
        try {
            SqliteRepair::assertWritable($this->file);
            self::fail('writable');
        } catch (SqliteOnHold) {
        }
        self::assertSame(SqliteRepair::LIMIT, $this->repair()->run(), 'not tried again today');

        // Written to all the same (a WAL that came late): stopped again with the next error.
        touch($this->file, time() - 30);
        self::assertNull(SqliteRepair::onHold($this->file));
        self::assertNull(SqliteRepair::status($this->file)['result'], 'perhaps repaired by hand: no notice until the damage shows again');
        self::assertSame(SqliteRepair::LIMIT, $this->repair()->run());
        self::assertSame(SqliteRepair::KEPT, SqliteRepair::status($this->file)['result']);
        self::assertSame(SqliteRepair::HOLD_STOPPED, SqliteRepair::onHold($this->file));

        // Renamed by the admin: a new file starts without a trace of the old one.
        rename($this->file, $this->file . '.old');
        self::assertNull(SqliteRepair::onHold($this->file));
        Sqlite::open($this->file)->exec('CREATE TABLE t (a)');
        self::assertNull(SqliteRepair::onHold($this->file));
        self::assertNull(SqliteRepair::status($this->file)['result']);
    }

    /** A page of an index used twice: REINDEX can't free it, a new file with every row can. */
    #[DataProvider('sharedPages')]
    public function testDamageOnlyInIndexPagesMovesEveryRowToANewFile(string $index, string $owner, string $journal): void
    {
        $pdo = self::plain($this->file);
        $pdo->exec('CREATE TABLE s (id INTEGER PRIMARY KEY AUTOINCREMENT, v TEXT); INSERT INTO s VALUES (41, NULL); PRAGMA user_version = 7; PRAGMA application_id = 99');
        $pdo->exec('DELETE FROM t WHERE id IN (5, 900)');
        unset($pdo);
        self::shareIndexPage($this->file, $index, $owner);
        self::assertSame(SqliteIntegrity::DAMAGED, SqliteIntegrity::file($this->file)['state']);
        $all = fn (string $file): array => array_map(static fn (string $table): string => md5(serialize(self::plain($file)
            ->query("SELECT rowid, * FROM {$table} NOT INDEXED ORDER BY " . ($table === 'u' ? 'k' : 'id'))->fetchAll(PDO::FETCH_NUM))), ['t', 's']);
        $before = $all($this->file);
        $bytes  = hash_file('sha256', $this->file);
        $schema = 'SELECT type, name, sql FROM sqlite_master ORDER BY type, name';
        $was    = self::plain($this->file)->query($schema)->fetchAll(PDO::FETCH_NUM);
        if ($journal === 'wal') {
            Sqlite::open($this->file, ['journal' => 'wal'])->query('SELECT 1')->fetchAll();
            self::age($this->file);
            $bytes = hash_file('sha256', $this->file);
        }

        // No $rebuild: what analytics does.
        self::assertSame(SqliteRepair::MOVED, $this->repair(journal: $journal)->run());

        self::assertSame(['ok'], self::integrity($this->file));
        self::assertSame($before, $all($this->file));
        self::assertSame(['t' => 2998, 'u' => 3000], $this->rows());
        $new = self::plain($this->file);
        self::assertSame($was, $new->query($schema)->fetchAll(PDO::FETCH_NUM));
        self::assertSame([7, 99], [(int) $new->query('PRAGMA user_version')->fetchColumn(), (int) $new->query('PRAGMA application_id')->fetchColumn()]);
        $new->exec('INSERT INTO s (v) VALUES (NULL)');
        self::assertSame('42', $new->lastInsertId(), 'sqlite_sequence came along');
        self::assertSame($bytes, hash_file('sha256', $this->dir . '/' . self::kept($this->file, 'damaged')[0]));
        self::assertSame([], self::kept($this->file, 'before-repair'));
        self::assertSame([], glob($this->dir . '/.s0-*'));
        self::assertTrue($this->handler->hasWarningThatContains('with all 5999 rows in 3 tables'));
        self::assertNull(SqliteRepair::onHold($this->file));
        self::assertTrue(SqliteRepair::usable(SqliteRepair::MOVED));
    }

    public static function sharedPages(): array
    {
        return [
            'with another index' => ['t_k', 'sqlite_autoindex_u_1', 'delete'],
            'key of a table'     => ['sqlite_autoindex_u_1', 't_k', 'delete'],
            'with a table'       => ['t_k', 't', 'delete'],
            'WAL'                => ['t_k', 'u', 'wal'],
        ];
    }

    /** Index pages are damaged, but something makes "every row" unprovable: the file stays. */
    #[DataProvider('unprovable')]
    public function testAnythingNotProvablyCompleteIsKept(string $sql, ?string $table): void
    {
        if ($table !== null) {
            self::damageIndexes($this->file, $sql, 'u');
        } else {
            self::plain($this->file)->exec($sql);
        }
        self::shareIndexPage($this->file, 't_k', 'sqlite_autoindex_u_1');
        $before = hash_file('sha256', $this->file);
        self::assertSame(SqliteRepair::KEPT, $this->repair()->run());
        self::assertSame($before, hash_file('sha256', $this->file));
        self::assertSame([], self::kept($this->file, 'damaged'));
        self::assertSame([], glob($this->dir . '/.s0-*'));
        self::assertSame(SqliteRepair::HOLD_STOPPED, SqliteRepair::onHold($this->file));
    }

    public static function unprovable(): array
    {
        return [
            'two rows with one key'                => ["INSERT INTO u VALUES ('key 1', 99)", 'u'],
            'a row on overflow pages'              => ["INSERT INTO t VALUES (5000, hex(zeroblob(4000)), 1)", null],
            'a value of another type'              => ["INSERT INTO t VALUES (5000, 'x', 'text')", null],
            'a table without rowid'                => ['CREATE TABLE w (k TEXT PRIMARY KEY) WITHOUT ROWID', null],
        ];
    }

    /** One page in two tables: one of them has lost rows, a "complete" copy would be a lie. */
    public function testAPageSharedByTablesIsNeverMoved(): void
    {
        self::shareIndexPage($this->file, 't_k', 'sqlite_autoindex_u_1');
        $pdo   = self::plain($this->file);
        $roots = $pdo->query('SELECT name, rootpage FROM sqlite_master')->fetchAll(PDO::FETCH_KEY_PAIR);
        $size  = (int) $pdo->query('PRAGMA page_size')->fetchColumn();
        unset($pdo);
        $fh = fopen($this->file, 'r+');
        $cell = static function (string $name) use ($fh, $roots, $size): int {
            fseek($fh, ($roots[$name] - 1) * $size + 12);
            return ($roots[$name] - 1) * $size + unpack('n', (string) fread($fh, 2))[1];
        };
        fseek($fh, $cell('u'));
        $child = (string) fread($fh, 4);
        fseek($fh, $cell('t'));
        fwrite($fh, $child);
        fclose($fh);
        self::age($this->file);
        self::assertSame(SqliteRepair::KEPT, $this->repair()->run());
        self::assertSame([], self::kept($this->file, 'damaged'));
    }

    /** Two rows with one key: REINDEX would have to delete one. */
    public function testDuplicateKeysAreNotResolvedByDeleting(): void
    {
        self::damageIndexes($this->file, "INSERT INTO u VALUES ('key 1', 99)", 'u');
        $before = hash_file('sha256', $this->file);
        self::assertSame(SqliteRepair::KEPT, $this->repair()->run());
        self::assertSame($before, hash_file('sha256', $this->file));
        self::assertNull(SqliteRepair::onHold($this->file), 'the pages are sound: writing goes on');
        self::assertSame(SqliteRepair::KEPT, SqliteRepair::status($this->file)['result']);
        self::assertTrue($this->handler->hasErrorThatContains('still written to'));

        // Repaired by hand: the next check takes the notice away.
        self::damageIndexes($this->file, 'DELETE FROM u WHERE n = 99', 'u');
        self::plain($this->file)->exec('REINDEX');
        self::assertFalse($this->repair()->check(unbounded: true));
        self::assertNull(SqliteRepair::status($this->file)['result']);
    }

    public function testReadableRowsMoveToANewFileAndTheDamagedOneIsKept(): void
    {
        self::damageTable($this->file, 't');
        $before = hash_file('sha256', $this->file);

        self::assertSame(SqliteRepair::REPLACED, $this->repair(self::salvageAll())->run());

        self::assertSame(['ok'], self::integrity($this->file));
        $rows = $this->rows();
        self::assertSame(3000, $rows['u'], 'the sound table is complete');
        self::assertGreaterThan(2700, $rows['t'], 'rows on both sides of the damaged page');
        self::assertLessThan(3000, $rows['t']);
        $copies = self::kept($this->file, 'damaged');
        self::assertCount(1, $copies);
        self::assertSame($before, hash_file('sha256', $this->dir . '/' . $copies[0]));
        self::assertTrue($this->handler->hasWarningThatContains('kept as ' . $copies[0]));
        self::assertTrue($this->handler->hasWarningThatContains('(t only in part)'));
        self::assertSame([], glob($this->dir . '/.s0-*'), 'no temp file left');
    }

    public function testAFileThatIsNoDatabaseIsKeptToo(): void
    {
        file_put_contents($this->file, str_repeat('garbage ', 1000));
        self::age($this->file);
        self::assertSame(SqliteRepair::REPLACED, $this->repair(self::salvageAll())->run());
        self::assertSame(['t' => 0, 'u' => 0], $this->rows());
        self::assertStringStartsWith('garbage', (string) file_get_contents($this->dir . '/' . self::kept($this->file, 'damaged')[0]));

        file_put_contents($this->file, str_repeat('garbage ', 1000));
        $this->now += 100;
        self::assertSame(SqliteRepair::KEPT, $this->repair()->run());
        self::assertStringStartsWith('garbage', (string) file_get_contents($this->file));
    }

    public function testCopiesAreLimited(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->now += SqliteRepair::WINDOW;
            self::damageIndexes($this->file, 'DELETE FROM t WHERE id = (SELECT MIN(id) FROM t)');
            self::assertSame(SqliteRepair::REPAIRED, $this->repair()->run());
        }
        $copies = self::kept($this->file, 'before-repair');
        self::assertCount(SqliteRepair::KEEP_REPAIRED, $copies);
        self::assertStringEndsWith(date('Ymd-His', $this->now), end($copies), 'the newest stay');

        for ($i = 0; $i < 5; $i++) {
            $this->now += SqliteRepair::WINDOW;
            file_put_contents($this->file, 'garbage ' . str_repeat((string) $i, 5000));
            self::age($this->file);
            self::assertSame(SqliteRepair::REPLACED, $this->repair(self::salvageAll())->run());
        }
        self::assertCount(SqliteRepair::KEEP_DAMAGED, self::kept($this->file, 'damaged'));

        // Copies of repaired files also go by age.
        $this->now += 31 * 86400;
        self::assertFalse($this->repair()->check());
        self::assertSame([], self::kept($this->file, 'before-repair'));
        self::assertCount(SqliteRepair::KEEP_DAMAGED, self::kept($this->file, 'damaged'), 'these hold rows found nowhere else');
        self::plain($this->file)->exec('SELECT 1');
        $this->now += 86400;
        self::assertFalse($this->repair(scrub: static fn () => null)->check());
        self::assertSame([], self::kept($this->file, 'damaged'), 'visitor data has a retention period');
    }

    public function testAttemptsAreLimited(): void
    {
        for ($i = 1; $i <= SqliteRepair::ATTEMPTS; $i++) {
            $this->now += 60;
            self::damageIndexes($this->file, "DELETE FROM t WHERE id = {$i}");
            self::assertSame(SqliteRepair::REPAIRED, $this->repair()->run());
        }
        self::assertTrue($this->handler->hasWarningThatContains('No further automatic repair within 24 hours'));
        $this->now += 60;
        self::damageIndexes($this->file, 'DELETE FROM t WHERE id = 10');
        $before = hash_file('sha256', $this->file);
        self::assertSame(SqliteRepair::LIMIT, $this->repair()->run());
        self::assertSame($before, hash_file('sha256', $this->file));

        $this->now += SqliteRepair::WINDOW;
        self::assertSame(SqliteRepair::REPAIRED, $this->repair()->run());
    }

    public function testBusyAndIoErrorsAreNoDamage(): void
    {
        $release = static fn (): array => [null, null];
        foreach (['5 database is locked', '10 disk I/O error', '5898 disk I/O error', '14 unable to open database file'] as $message) {
            try {
                $this->repair()->guard(static fn () => throw new PDOException('SQLSTATE[HY000]: General error: ' . $message), $release);
                self::fail('swallowed');
            } catch (PDOException $e) {
                self::assertStringEndsWith($message, $e->getMessage());
            }
        }
        self::assertDirectoryDoesNotExist($this->dir . '/' . SqliteRepair::HOME, 'nothing was even tried');

        // integrity_check reports a failed read as a message.
        self::assertSame(SqliteIntegrity::UNCHECKED, SqliteIntegrity::judge(['Tree 4 page 9: unable to get the page. error code=522'])['state']);
        self::assertSame(SqliteIntegrity::DAMAGED, SqliteIntegrity::judge(["*** in database main ***\nTree 4 page 9: btreeInitPage() returns error code 11"])['state']);
        self::assertSame(SqliteIntegrity::OK, SqliteIntegrity::judge(['Page 7: never used'])['state'], 'wasted space only');

        // Locked while damaged: left for later, no copy, nothing concluded.
        $this->breakIndexes();
        $lock = self::plain($this->file);
        $lock->exec('BEGIN EXCLUSIVE');
        self::assertSame(SqliteRepair::BUSY, $this->repair()->run());
        $lock->exec('ROLLBACK');
        self::assertSame([], self::kept($this->file, 'before-repair'));
        self::assertNull(SqliteRepair::onHold($this->file));
    }

    public function testAnOpenConnectionOfTheCallerPostponesTheRepair(): void
    {
        $this->breakIndexes();
        $pdo = self::plain($this->file);
        [$seen, $handle] = SqliteRepair::handle($pdo, Sqlite::identity($this->file));
        self::assertSame(SqliteRepair::BUSY, $this->repair()->run($seen, $handle));
        $pdo = null;
        self::assertSame(SqliteRepair::REPAIRED, $this->repair()->run($seen, $handle));
    }

    public function testGuardRunsTheWorkAgainOnce(): void
    {
        $this->breakIndexes();
        $pdo  = null;
        $runs = 0;
        $work = function () use (&$pdo, &$runs): int {
            $runs++;
            $pdo ??= Sqlite::open($this->file, ['journal' => 'delete']);
            return (int) Sqlite::transaction($pdo, static fn (PDO $pdo) => $pdo->exec("DELETE FROM t WHERE k IN ('key 1', 'late')"));
        };
        $deleted = $this->repair()->guard($work, function () use (&$pdo): array {
            $handle = SqliteRepair::handle($pdo, null);
            $pdo = null;
            return $handle;
        });
        self::assertSame([2, 1], [$runs, $deleted]);
        self::assertTrue($this->handler->hasWarningThatContains('database disk image is malformed'), 'sqlite:check counts it');
    }

    /** Six processes meet the same damage; one repairs, the rest stay out of the way. */
    public function testOneOfManyProcessesRepairs(): void
    {
        $this->breakIndexes();
        $code = 'require $argv[1]; $r = new Station0\Support\SqliteRepair($argv[2], ["journal" => "delete", "busyMs" => null], graceMs: 300);'
            . ' while (microtime(true) < (float) $argv[3]) { usleep(200); } echo $r->run();';
        $start = (string) (microtime(true) + 0.5);
        $procs = $pipes = [];
        for ($i = 0; $i < 6; $i++) {
            $procs[$i] = proc_open([PHP_BINARY, '-r', $code, '--', dirname(__DIR__, 2) . '/vendor/autoload.php', $this->file, $start],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$i]);
        }
        $results = [];
        foreach ($procs as $i => $proc) {
            $results[] = stream_get_contents($pipes[$i][1]);
            proc_close($proc);
        }
        $count = array_count_values($results);
        self::assertSame(1, $count[SqliteRepair::REPAIRED] ?? 0, implode(',', $results));
        self::assertSame(6, 1 + ($count[SqliteRepair::BUSY] ?? 0) + ($count[SqliteRepair::SOUND] ?? 0), implode(',', $results));
        self::assertCount(1, self::kept($this->file, 'before-repair'));
        self::assertSame(['ok'], self::integrity($this->file));
        self::assertSame(['t' => 2996, 'u' => 2999], $this->rows());
    }

    public function testAClaimHoldsWritesAndADeadOneIsOvertaken(): void
    {
        $this->breakIndexes();
        $claim = $this->dir . '/' . SqliteRepair::HOME . '/t.sqlite/hold/1';
        mkdir($claim, 0775, true);
        self::assertSame(SqliteRepair::HOLD_REPAIR, SqliteRepair::onHold($this->file));
        self::assertSame(SqliteRepair::BUSY, $this->repair()->run());

        touch($claim, time() - SqliteRepair::STALE - 5);
        self::assertNull(SqliteRepair::onHold($this->file), 'writes go on after a repairer died');
        self::assertSame(SqliteRepair::REPAIRED, $this->repair()->run());
        self::assertDirectoryDoesNotExist(dirname($claim));
    }

    public function testTheDailyCheckFindsDamageNoErrorHasShown(): void
    {
        self::assertFalse($this->repair()->check());
        self::assertSame('ok', SqliteRepair::status($this->file)['checkState']);
        $this->breakIndexes();
        self::assertFalse($this->repair()->check(), 'once a day');
        $this->now += 86400;
        self::assertTrue($this->repair()->check());
        self::assertSame(SqliteRepair::REPAIRED, $this->repair()->run());
        self::assertTrue($this->handler->hasWarningThatContains('(daily check)'));

        // Above the size limit only the console looks.
        $this->now += 86400;
        self::damageIndexes($this->file, 'DELETE FROM t WHERE id = 10');
        $fh = fopen($this->file, 'r+');
        ftruncate($fh, SqliteRepair::DAILY_MAX_BYTES + 4096);   // sparse
        fclose($fh);
        self::assertFalse($this->repair()->check());
        self::assertSame('large', SqliteRepair::status($this->file)['checkState']);
        self::assertTrue($this->repair()->check(unbounded: true));
    }

    public function testTheKeptCopyIsScrubbed(): void
    {
        $this->breakIndexes();
        self::assertSame(SqliteRepair::REPAIRED, $this->repair(scrub: static fn (PDO $db) => $db->exec('DELETE FROM u'))->run());
        $copy = self::plain($this->dir . '/' . self::kept($this->file, 'before-repair')[0]);
        self::assertSame(0, (int) $copy->query('SELECT COUNT(*) FROM u NOT INDEXED')->fetchColumn());
        self::assertSame(2999, $this->rows()['u'], 'the store itself keeps them');
    }

    public function testExtendedCodesAreReported(): void
    {
        $this->breakIndexes();
        try {
            Sqlite::open($this->file, ['journal' => 'delete'])->exec("DELETE FROM t WHERE k = 'late' OR id = 9001");
            self::fail('no damage met');
        } catch (PDOException $e) {
            self::assertSame(779, Sqlite::extendedCode($e), 'CORRUPT_INDEX');
            self::assertSame(Sqlite::CORRUPT, Sqlite::code($e));
            self::assertTrue(Sqlite::isCorrupt($e));
            self::assertStringContainsString('779 database disk image is malformed', $e->getMessage());
        }
        $io = new PDOException('SQLSTATE[HY000]: General error: 5898 disk I/O error');
        self::assertSame([5898, 10], [Sqlite::extendedCode($io), Sqlite::code($io)]);
        self::assertFalse(Sqlite::isCorrupt($io));
    }

    /**
     * The real thing: four writers without file locks. How bad the damage
     * gets differs from run to run; whatever it is, the repair either makes
     * the file sound with every row, or leaves it alone.
     */
    public function testWhateverUnlockedWritersLeaveNoRowIsLost(): void
    {
        $uri = 'file:' . $this->file . '?vfs=unix-none';
        try {
            self::plain($uri)->query('SELECT 1 FROM t')->fetch();
        } catch (PDOException) {
            self::markTestSkipped('no unix-none VFS here');
        }
        $code = 'for ($i = 0; $i < 60; $i++) { try { $p = new PDO("sqlite:" . $argv[1], null, null, [PDO::ATTR_ERRMODE => 2]); $p->exec("BEGIN IMMEDIATE");'
            . ' $p->exec("INSERT INTO t (k, n) VALUES (\'" . bin2hex(random_bytes(9)) . "\', 1)"); $p->exec("COMMIT"); } catch (Throwable) {} $p = null; usleep(random_int(0, 4000)); }';
        $procs = [];
        for ($i = 0; $i < 4; $i++) {
            $procs[] = proc_open([PHP_BINARY, '-r', $code, '--', $uri], [], $pipes);
        }
        array_map(proc_close(...), $procs);
        foreach (['-journal', '-wal', '-shm'] as $suffix) {
            @unlink($this->file . $suffix);
        }
        $before = hash_file('sha256', $this->file);
        $rows   = function (): ?array {
            try {
                $pdo = self::plain($this->file);
                return array_map(static fn (string $table): array => $pdo->query("SELECT rowid, * FROM {$table} NOT INDEXED ORDER BY rowid")
                    ->fetchAll(PDO::FETCH_NUM), ['t', 'u']);
            } catch (PDOException) {
                return null;
            }
        };
        $was    = $rows();

        $result = $this->repair()->run();
        if (in_array($result, [SqliteRepair::REPAIRED, SqliteRepair::MOVED], true)) {
            // Not "ok" to the letter: a page may stay unused, which harms nothing.
            $check = SqliteIntegrity::file($this->file);
            self::assertSame(SqliteIntegrity::OK, $check['state'], implode("\n", $check['messages']));
            self::assertNotNull($was);
            self::assertTrue($was === $rows(), 'every row as it was');
            $kept = self::kept($this->file, $result === SqliteRepair::MOVED ? 'damaged' : 'before-repair');
            self::assertCount(1, $kept);
            self::assertSame($before, hash_file('sha256', $this->dir . '/' . $kept[0]));
        } else {
            self::assertContains($result, [SqliteRepair::SOUND, SqliteRepair::KEPT]);
            self::assertSame($before, hash_file('sha256', $this->file));
        }
    }
}
