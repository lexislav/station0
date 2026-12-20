<?php

declare(strict_types=1);

namespace Station0\Tests\Support;

use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;
use Station0\Plugin\Analytics\Store;
use Station0\Service\SearchLog;
use Station0\Support\Sqlite;

/**
 * Support\Sqlite: config, journal mode, transactions that never mask the
 * real error, corruption vs passing errors, replacing a damaged file.
 */
final class SqliteTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/s0-sqlite-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0775, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    public function testOptions(): void
    {
        self::assertSame(['journal' => 'wal', 'busyMs' => null], Sqlite::options([]));
        self::assertSame(['journal' => 'delete', 'busyMs' => 1500], Sqlite::options(['sqlite' => ['journal' => ' DELETE ', 'busyMs' => '1500']]));
        self::assertSame(['journal' => 'wal', 'busyMs' => 0], Sqlite::options(['sqlite' => ['journal' => 'off', 'busyMs' => -3]]), 'unknown mode ⇒ wal');
    }

    public function testOpenHonoursJournalMode(): void
    {
        foreach (['wal', 'delete', 'truncate', 'persist'] as $mode) {
            $pdo = Sqlite::open($this->dir . "/sub/$mode.sqlite", ['journal' => $mode]);
            self::assertSame($mode, $pdo->query('PRAGMA journal_mode')->fetchColumn());
        }
        $pdo = Sqlite::open($this->dir . '/busy.sqlite', ['busyMs' => 1234]);
        self::assertSame(1234, (int) $pdo->query('PRAGMA busy_timeout')->fetchColumn());
        self::assertSame(77, (int) Sqlite::open($this->dir . '/d.sqlite', [], 77)->query('PRAGMA busy_timeout')->fetchColumn());
    }

    public function testOpenNotesARealJournalSwitch(): void
    {
        $file = $this->dir . '/s/a.sqlite';
        Sqlite::open($file, ['journal' => 'wal'])->exec('CREATE TABLE t (a INTEGER)');
        self::assertNull(Sqlite::switchedAt($this->dir . '/s'), 'a new file is no switch');
        Sqlite::open($file, ['journal' => 'wal']);
        self::assertNull(Sqlite::switchedAt($this->dir . '/s'), 'same mode');

        Sqlite::open($file, ['journal' => 'delete']);
        $s = Sqlite::switchedAt($this->dir . '/s');
        self::assertSame(['delete', 'wal'], [$s['journal'] ?? null, $s['from'] ?? null]);
        self::assertEqualsWithDelta(time(), $s['at'], 5);

        // A second store switching later keeps the first switch's time.
        file_put_contents($this->dir . '/s/' . Sqlite::SWITCH_MARKER, json_encode(['journal' => 'delete', 'from' => 'wal', 'at' => 1000]));
        $b = $this->dir . '/s/b.sqlite';
        Sqlite::open($b, ['journal' => 'wal'])->exec('CREATE TABLE t (a INTEGER)');
        Sqlite::open($b, ['journal' => 'delete']);
        self::assertSame(1000, Sqlite::switchedAt($this->dir . '/s')['at']);

        // Back to WAL: a new switch.
        Sqlite::open($file, ['journal' => 'wal']);
        self::assertSame('wal', Sqlite::switchedAt($this->dir . '/s')['journal']);
        self::assertNull(Sqlite::switchedAt($this->dir . '/none'));
    }

    public function testStoresHonourJournalMode(): void
    {
        $log = new SearchLog($this->dir . '/log.sqlite', sqlite: ['journal' => 'truncate']);
        self::assertSame('truncate', $log->pdo()->query('PRAGMA journal_mode')->fetchColumn());
        $store = new Store($this->dir . '/a.sqlite', sqlite: ['journal' => 'delete']);
        self::assertSame('delete', $store->pdo()->query('PRAGMA journal_mode')->fetchColumn());
        self::assertSame('wal', (new Store($this->dir . '/b.sqlite'))->pdo()->query('PRAGMA journal_mode')->fetchColumn());
    }

    public function testTransactionRethrowsTheOriginalError(): void
    {
        $pdo = Sqlite::open($this->dir . '/t.sqlite');
        $pdo->exec('CREATE TABLE t (a INTEGER PRIMARY KEY)');
        try {
            Sqlite::transaction($pdo, function (PDO $pdo): void {
                $pdo->exec('INSERT INTO t VALUES (1)');
                $pdo->exec('INSERT INTO nope VALUES (1)');
            });
            self::fail('no exception');
        } catch (PDOException $e) {
            self::assertStringContainsString('no such table: nope', $e->getMessage());
        }
        self::assertFalse($pdo->inTransaction());
        self::assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM t')->fetchColumn(), 'rolled back');

        // SQLite already rolled back (I/O error, busy COMMIT): still the original error.
        try {
            Sqlite::transaction($pdo, function (PDO $pdo): void {
                $pdo->exec('ROLLBACK');
                throw new PDOException('SQLSTATE[HY000]: General error: 10 disk I/O error');
            });
            self::fail('no exception');
        } catch (PDOException $e) {
            self::assertStringContainsString('disk I/O error', $e->getMessage());
        }

        self::assertSame(42, Sqlite::transaction($pdo, fn (PDO $pdo): int => 42));
    }

    public function testCodesAndCorruption(): void
    {
        file_put_contents($this->dir . '/bad.sqlite', str_repeat('not sqlite', 500));
        try {
            Sqlite::open($this->dir . '/bad.sqlite');
            self::fail('opened garbage');
        } catch (PDOException $e) {
            self::assertSame(Sqlite::NOTADB, Sqlite::code($e));
            self::assertTrue(Sqlite::isCorrupt($e));
        }
        mkdir($this->dir . '/dir.sqlite');
        try {
            Sqlite::open($this->dir . '/dir.sqlite');
            self::fail('opened a directory');
        } catch (PDOException $e) {
            self::assertSame(14, Sqlite::code($e), 'CANTOPEN');
            self::assertFalse(Sqlite::isCorrupt($e));
        }
        self::assertSame(5, Sqlite::code(new PDOException('SQLSTATE[HY000]: General error: 5 database is locked')));
        self::assertFalse(Sqlite::isCorrupt(new PDOException('SQLSTATE[HY000]: General error: 10 disk I/O error')));
        self::assertTrue(Sqlite::isCorrupt(new PDOException('SQLSTATE[HY000]: General error: 11 database disk image is malformed')));
        self::assertNull(Sqlite::code(new \RuntimeException('nothing')));
    }

    public function testReplace(): void
    {
        $file = $this->dir . '/r.sqlite';
        file_put_contents($file, str_repeat('garbage', 100));
        file_put_contents($file . '-wal', 'old log');
        file_put_contents($file . '-shm', 'old shm');
        $inode = fileinode($file);

        self::assertSame($inode, Sqlite::identity($file));
        self::assertNull(Sqlite::identity($this->dir . '/missing.sqlite'));

        self::assertSame(Sqlite::REPLACED, Sqlite::replace($file, $inode));
        self::assertSame(0, filesize($file));
        self::assertNotSame($inode, fileinode($file), 'renamed over: open handles keep the old inode');
        self::assertFileDoesNotExist($file . '-wal');
        self::assertFileDoesNotExist($file . '-shm');

        // Already replaced by someone else since it was seen: left alone,
        // even when the new file is filled already.
        Sqlite::open($file)->exec('CREATE TABLE kept (a)');
        self::assertSame(Sqlite::ALREADY, Sqlite::replace($file, $inode));
        self::assertGreaterThan(0, filesize($file));

        // Still the file that was seen: replaced even though it opens fine
        // (damage past the header does not show on open — 0.60.1).
        $seen = Sqlite::identity($file);
        Sqlite::open($file)->query('SELECT 1 FROM kept');
        self::assertSame(Sqlite::REPLACED, Sqlite::replace($file, $seen));
        self::assertSame(0, filesize($file));

        // Someone else holds the lock: not replaced now.
        $inode = fileinode($file);
        $lock = fopen($file . '.lock', 'c');
        flock($lock, LOCK_EX);
        try {
            $out = [];
            exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg(
                'require ' . var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true) . ';'
                . 'echo var_export(\Station0\Support\Sqlite::replace(' . var_export($file, true) . '), true);'
            ), $out);
            self::assertSame(['0'], $out);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
        self::assertSame($inode, fileinode($file));
    }
}
