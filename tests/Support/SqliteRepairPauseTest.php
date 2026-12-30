<?php

declare(strict_types=1);

namespace Station0\Tests\Support;

use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;
use Station0\Support\Fs;
use Station0\Support\Sqlite;
use Station0\Support\SqliteOnHold;
use Station0\Support\SqliteRepair;

/**
 * Support\SqliteRepair where other processes go on writing after the claim:
 * the pause, the second half of the repair, further attempts, giving up.
 * The writers here ignore the claim the way a process that can't see it yet
 * would; how long that lasts on real network storage no test here can tell.
 */
final class SqliteRepairPauseTest extends TestCase
{
    use DamagesSqlite;

    private string $dir;
    private string $file;
    private TestHandler $handler;
    /** @var ?resource */
    private $writer = null;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/s0-pause-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0775, true);
        $this->file = $this->dir . '/t.sqlite';
        $this->handler = new TestHandler();
        Sqlite::open($this->file, ['journal' => 'delete'])->exec('CREATE TABLE t (id INTEGER PRIMARY KEY, k TEXT NOT NULL); CREATE INDEX t_k ON t (k);
            CREATE TABLE u (k TEXT PRIMARY KEY, n INTEGER NOT NULL); CREATE TABLE w (n INTEGER NOT NULL);
            WITH RECURSIVE c (i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM c WHERE i < 3000) INSERT INTO t SELECT i, \'key \' || i FROM c;
            INSERT INTO u SELECT k, id FROM t');
        self::shareIndexPage($this->file, 't_k', 'sqlite_autoindex_u_1');
    }

    protected function tearDown(): void
    {
        $this->stopWriter();
        Fs::removeTree($this->dir);
    }

    private function repair(bool $network = true, int $pause = 1): SqliteRepair
    {
        return new SqliteRepair($this->file, ['journal' => 'delete', 'busyMs' => null], new Logger('t', [$this->handler]), 'Test',
            graceMs: 0, network: $network, pause: $pause);
    }

    /** What a store does: a write that asks first, through guard(). */
    private function write(?SqliteRepair $repair = null): bool
    {
        try {
            ($repair ?? $this->repair())->guard(function (): void {
                SqliteRepair::assertWritable($this->file);
                self::plain($this->file)->exec('INSERT INTO w VALUES (1)');
            }, static fn (): array => [null, null]);
            return true;
        } catch (SqliteOnHold) {
            return false;
        }
    }

    private function notePath(): string
    {
        return $this->dir . '/' . SqliteRepair::HOME . '/t.sqlite/hold/postponed.json';
    }

    private function note(array $change = []): array
    {
        $note = (array) json_decode((string) @file_get_contents($this->notePath()), true);
        if ($change !== []) {
            file_put_contents($this->notePath(), json_encode($note = $change + $note));
        }
        return $note;
    }

    /** @return list<int> */
    private function attempts(?array $set = null): array
    {
        $path  = dirname($this->notePath(), 2) . '/repairs.json';
        $notes = json_decode((string) file_get_contents($path), true);
        if ($set !== null) {
            file_put_contents($path, json_encode(['attempts' => $set] + $notes));
        }
        return $notes['attempts'];
    }

    private function countIn(string $table): int
    {
        return (int) self::plain($this->file)->query("SELECT COUNT(*) FROM {$table} NOT INDEXED")->fetchColumn();
    }

    /** A process that writes a row every few ms and knows nothing of claims. */
    private function startWriter(): void
    {
        $code = 'for ($n = 0; !is_file($argv[2]); usleep(20000)) { try { $p = new PDO("sqlite:" . $argv[1], null, null, [PDO::ATTR_ERRMODE => 2]);'
            . ' $p->exec("PRAGMA busy_timeout = 5000"); $p->exec("INSERT INTO w VALUES (2)"); $n++; } catch (Throwable) {} $p = null; }'
            . ' file_put_contents($argv[2] . ".count", $n);';
        $this->writer = proc_open([PHP_BINARY, '-r', $code, '--', $this->file, $this->dir . '/stop'], [], $pipes);
        for ($i = 0; $i < 200 && $this->countIn('w') === 0; $i++) {
            usleep(20000);
        }
    }

    /** @return int rows it wrote */
    private function stopWriter(): int
    {
        if ($this->writer === null) {
            return 0;
        }
        touch($this->dir . '/stop');
        proc_close($this->writer);
        $this->writer = null;
        return (int) file_get_contents($this->dir . '/stop.count');
    }

    /** A disk nobody knows to be slow, and a writer that sees the claim late. */
    public function testAWriterThatIgnoresTheClaimForAWhileLosesNothing(): void
    {
        $this->startWriter();
        self::assertSame(SqliteRepair::BUSY, $this->repair(network: false)->run(why: 'the first error'));
        self::assertSame([], self::kept($this->file, 'damaged'));
        self::assertSame(SqliteRepair::HOLD_REPAIR, SqliteRepair::onHold($this->file), 'writing is paused, no process waits for it');
        self::assertDirectoryDoesNotExist(dirname($this->notePath()) . '/1');
        self::assertTrue($this->handler->hasWarningThatContains('the repair follows with the first write'));

        usleep(1_100_000);
        self::assertSame(SqliteRepair::HOLD_DUE, SqliteRepair::onHold($this->file));
        // Two seconds of rest, not one: file times are whole seconds.
        self::assertFalse($this->write($this->repair(pause: 2)), 'the writer has still not stopped');
        self::assertSame([], self::kept($this->file, 'damaged'));

        $rows = $this->stopWriter();
        self::assertGreaterThan(0, $rows);
        self::age($this->file);
        self::assertTrue($this->write(), 'the write that finds the pause over repairs, then writes');

        self::assertCount(1, self::kept($this->file, 'damaged'));
        self::assertSame(['ok'], self::integrity($this->file));
        self::assertSame([3000, 3000, $rows + 1], [$this->countIn('t'), $this->countIn('u'), $this->countIn('w')]);
        self::assertCount(1, $this->attempts(), 'one attempt in two halves');
        self::assertNull(SqliteRepair::onHold($this->file));
        self::assertDirectoryDoesNotExist(dirname($this->notePath()));
        self::assertTrue($this->handler->hasWarningThatContains('(after: the first error)'));
        self::assertSame(SqliteRepair::MOVED, SqliteRepair::status($this->file)['result']);
    }

    public function testAWriterThatNeverStops(): void
    {
        $gaps = [];
        for ($attempt = 1; $attempt <= SqliteRepair::ATTEMPTS; $attempt++) {
            // The first one is started by an error, the others by nothing but a write whose time has come.
            $attempt === 1 ? self::assertSame(SqliteRepair::BUSY, $this->repair()->run()) : self::assertFalse($this->write());
            self::assertSame(SqliteRepair::HOLD_REPAIR, SqliteRepair::onHold($this->file));
            self::assertCount($attempt, $this->attempts());

            $this->note(['next' => time(), 'paused' => time() - 90]);
            touch($this->file);
            $before = hash_file('sha256', $this->file);
            self::assertFalse($this->write());
            self::assertSame(SqliteRepair::HOLD_DUE, SqliteRepair::onHold($this->file), 'the pause goes on, five minutes at most');

            $this->note(['paused' => time() - 301]);
            touch($this->file);
            self::assertSame($attempt < SqliteRepair::ATTEMPTS, $this->write());
            if ($attempt < SqliteRepair::ATTEMPTS) {
                self::assertNull(SqliteRepair::onHold($this->file), 'writes go on until the next attempt');
                $gaps[] = $this->note()['next'] - time();
                self::assertSame(SqliteRepair::BUSY, $this->repair()->run(), 'an error does not bring it forward');
                self::assertCount($attempt, $this->attempts());
                self::assertFalse(SqliteRepair::status($this->file)['failed']);
                self::assertFalse($this->handler->hasRecords(Level::Error));
                $this->note(['next' => time()]);
            } else {
                self::assertSame($before, hash_file('sha256', $this->file));
            }
        }
        self::assertEqualsWithDelta(SqliteRepair::RETRY, $gaps, 2);
        self::assertSame([], [...self::kept($this->file, 'damaged'), ...self::kept($this->file, 'before-repair'), ...glob($this->dir . '/.s0-*')]);

        // Given up: said once as an error, nothing written, less than a day.
        self::assertTrue($this->handler->hasErrorThatContains('nothing is written to it until'));
        $status = SqliteRepair::status($this->file);
        self::assertSame([SqliteRepair::HOLD_HALTED, true], [$status['hold'], $status['failed']]);
        self::assertEqualsWithDelta(time() + SqliteRepair::WINDOW, $status['retry'], 5);
        $lines = count($this->handler->getRecords());
        self::assertFalse($this->write());
        self::assertSame(SqliteRepair::BUSY, $this->repair()->run());
        self::assertCount($lines, $this->handler->getRecords());
        self::assertCount(SqliteRepair::ATTEMPTS, $this->attempts());

        // A day later it starts over, on a file at rest.
        $this->attempts(array_map(static fn (int $t): int => $t - SqliteRepair::WINDOW - 2, $this->attempts()));
        $this->note(['next' => time()]);
        self::assertFalse($this->write());
        self::assertSame(SqliteRepair::HOLD_REPAIR, SqliteRepair::onHold($this->file));
        self::assertTrue(SqliteRepair::status($this->file)['failed'], 'still not repaired');
        $this->note(['next' => time()]);
        self::age($this->file);
        self::assertTrue($this->write());
        self::assertSame(['ok'], self::integrity($this->file));
        self::assertFalse(SqliteRepair::status($this->file)['failed']);
    }

    /** Whoever was to end the pause: after 15 minutes the next write goes through, repaired or not. */
    public function testAPauseEndsByItself(): void
    {
        $this->repair()->run();
        $this->note(['next' => time() + 5000, 'paused' => time() - SqliteRepair::STALE - 1]);
        touch($this->file);
        self::assertTrue($this->write());
        self::assertNull(SqliteRepair::onHold($this->file));

        // Not even a claim can be made: no reason to stop for good.
        $this->note(['next' => time() - 1]);
        $hold = dirname($this->notePath());
        chmod($hold, 0555);
        try {
            if (@mkdir($hold . '/x')) {
                self::markTestSkipped('permissions do not apply to this user');
            }
            self::assertTrue($this->write());
        } finally {
            chmod($hold, 0775);
        }
    }

    public function testOnlyDamageComesBack(): void
    {
        $lock = self::plain($this->file);
        $lock->exec('BEGIN EXCLUSIVE');
        self::assertSame(SqliteRepair::BUSY, $this->repair()->run());
        $lock->exec('ROLLBACK');
        self::assertFileDoesNotExist($this->notePath(), 'a file that could not be checked is not damaged');
        self::assertNull(SqliteRepair::onHold($this->file));

        // Known to be damaged, and only this look at it failed: that stays known.
        $this->repair()->run();
        $this->note(['next' => time()]);
        self::age($this->file);
        $lock->exec('BEGIN EXCLUSIVE');
        self::assertSame(SqliteRepair::BUSY, $this->repair()->run());
        $lock->exec('ROLLBACK');
        self::assertSame(['paused' => null, 'halted' => false], array_intersect_key($this->note(), ['paused' => 1, 'halted' => 1]));
        self::assertGreaterThan(time() + 200, $this->note()['next']);
    }

    /** The process doing the repair is killed: the next attempt still comes, and after the last one it is said. */
    public function testARepairThatDiesIsTriedAgain(): void
    {
        $this->repair()->run();
        $this->note(['paused' => null, 'next' => time() - 1]);   // as the dead run left it, STALE later
        self::assertFalse($this->write());
        self::assertCount(2, $this->attempts());

        $this->attempts([time() - 30, time() - 20, time() - 10]);
        $this->note(['paused' => null, 'next' => time() - 1]);
        self::assertFalse($this->write());
        self::assertSame(SqliteRepair::HOLD_HALTED, SqliteRepair::onHold($this->file));
        self::assertTrue($this->handler->hasErrorThatContains('the last repair did not finish'));
    }

    public function testManyProcessesOneRepair(): void
    {
        $this->repair()->run();
        $this->note(['next' => time()]);
        self::age($this->file);
        $code = 'require $argv[1]; while (microtime(true) < (float) $argv[3]) { usleep(200); }'
            . ' $r = new Station0\Support\SqliteRepair($argv[2], ["journal" => "delete", "busyMs" => null], graceMs: 0, network: true, pause: 1);'
            . ' try { echo $r->guard(function () use ($argv) { Station0\Support\SqliteRepair::assertWritable($argv[2]); return "wrote"; }, fn () => [null, null]); }'
            . ' catch (Station0\Support\SqliteOnHold) { echo "held"; }';
        $start = (string) (microtime(true) + 0.5);
        $procs = $pipes = $out = [];
        for ($i = 0; $i < 6; $i++) {
            $procs[$i] = proc_open([PHP_BINARY, '-r', $code, '--', dirname(__DIR__, 2) . '/vendor/autoload.php', $this->file, $start],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$i]);
        }
        foreach ($procs as $i => $proc) {
            $out[] = stream_get_contents($pipes[$i][1]);
            proc_close($proc);
        }
        self::assertContains('wrote', $out);
        self::assertSame([], array_diff($out, ['wrote', 'held']), implode(',', $out));
        self::assertCount(1, self::kept($this->file, 'damaged'));
        self::assertSame(['ok'], self::integrity($this->file));
        self::assertCount(1, $this->attempts());
    }

    /** Damage that turns out to be none, or was repaired by hand meanwhile: no pause, no leftovers. */
    public function testAFileRepairedByHandNeedsNoMore(): void
    {
        $this->repair()->run();
        $new = $this->dir . '/new.sqlite';
        copy($this->file, $new);
        self::assertSame(SqliteRepair::MOVED, SqliteRepair::copyOf($new));
        self::assertSame([], glob($this->dir . '/' . SqliteRepair::HOME . '/new*'), 'no notes about a copy');

        rename($this->file, $this->file . '.old');
        rename($new, $this->file);
        self::assertNull(SqliteRepair::onHold($this->file), 'the note was about the other file');
        self::assertTrue($this->write());
        self::assertFalse($this->repair()->check());
        self::assertDirectoryDoesNotExist(dirname($this->notePath()));
    }

    /** Given up, then overwritten in place (FTP keeps the inode): written to again at once. */
    public function testAGivenUpFileOverwrittenInPlace(): void
    {
        $good = $this->dir . '/good.sqlite';
        copy($this->file, $good);
        self::assertSame(SqliteRepair::MOVED, SqliteRepair::copyOf($good));
        $this->repair()->run();
        $this->attempts([time() - 30, time() - 20, time() - 10]);
        $this->note(['paused' => null, 'next' => time() - 1]);
        self::assertFalse($this->write());
        self::assertSame(SqliteRepair::HOLD_HALTED, SqliteRepair::onHold($this->file));

        // Changed, but no better: still given up, without another attempt or line.
        $lines = count($this->handler->getRecords());
        touch($this->file, time() - 5);
        self::assertFalse($this->write());
        self::assertSame(SqliteRepair::HOLD_HALTED, SqliteRepair::onHold($this->file));
        self::assertCount($lines, $this->handler->getRecords());

        file_put_contents($this->file, file_get_contents($good));
        self::assertTrue($this->write());
        self::assertNull(SqliteRepair::onHold($this->file));
        self::assertSame(['ok'], self::integrity($this->file));
    }

    /** Before writing stops for a day, what must not outlive the day goes. */
    public function testGivingUpScrubsTheFile(): void
    {
        $scrub = static function (PDO $db): void { $db->exec('DELETE FROM w'); };
        self::plain($this->file)->exec('INSERT INTO w VALUES (7)');
        $repair = new SqliteRepair($this->file, ['journal' => 'delete', 'busyMs' => null], scrub: $scrub, graceMs: 0, network: true, pause: 1);
        $repair->run();
        $this->attempts([time() - 30, time() - 20, time() - 10]);
        $this->note(['paused' => null, 'next' => time() - 1]);
        $repair->run();
        self::assertSame(SqliteRepair::HOLD_HALTED, SqliteRepair::onHold($this->file), 'its own change does not lift it');
        self::assertSame(0, $this->countIn('w'));
    }

    /** `console sqlite:repair`: notes and older copies that were downloaded too are not its business. */
    public function testACopyWithTheSitesNotesAndOlderCopies(): void
    {
        $home = $this->dir . '/' . SqliteRepair::HOME . '/t.sqlite';
        @mkdir($home . '/hold/1', 0775, true);
        file_put_contents($home . '/repairs.json', $notes = (string) json_encode(['attempts' => [time() - 30, time() - 20, time() - 10]]));
        $old = [];
        foreach (['before-repair-20200101-000000', 'damaged-20200101-000000', 'damaged-20200102-000000', 'damaged-20200103-000000'] as $name) {
            touch($old[] = $this->file . '.' . $name);
        }
        self::assertSame(SqliteRepair::MOVED, SqliteRepair::copyOf($this->file));
        self::assertSame(['ok'], self::integrity($this->file));
        self::assertSame($notes, file_get_contents($home . '/repairs.json'));
        self::assertDirectoryExists($home . '/hold/1');
        self::assertSame(['t.sqlite'], array_values(array_diff(scandir(dirname($home)), ['.', '..'])));
        foreach ($old as $file) {
            self::assertFileExists($file);
        }
    }

    public function testAnErrorOfTheWorkItselfIsPassedOn(): void
    {
        $this->repair()->run();
        $this->note(['next' => time()]);
        self::age($this->file);
        $this->expectException(PDOException::class);
        $this->repair()->guard(function (): void {
            SqliteRepair::assertWritable($this->file);
            self::plain($this->file)->exec('INSERT INTO nowhere VALUES (1)');
        }, static fn (): array => [null, null]);
    }
}
