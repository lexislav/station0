<?php

declare(strict_types=1);

namespace Station0\Support;

use PDO;
use PDOException;
use Throwable;

/**
 * Shared SQLite handling for the side stores (relations, search, search log,
 * analytics): one way to open a file, one transaction wrapper, one rule for
 * telling real corruption from a passing error.
 *
 * Config `sqlite` in site/config.php:
 *   'sqlite' => [
 *       'journal' => 'wal',   // wal (default) | delete | truncate | persist
 *       'busyMs'  => 250,     // wait for a lock; default = each store's own
 *   ]
 * WAL needs shared memory between every process that opens the file, which
 * network / shared storage (NFS, a web root shared between nodes) does not
 * give: set `journal: delete` there.
 */
final class Sqlite
{
    public const JOURNALS = ['wal', 'delete', 'truncate', 'persist'];

    /** SQLite result codes (primary). */
    public const CORRUPT = 11;
    public const NOTADB  = 26;

    /**
     * Normalized `sqlite` config: journal (a JOURNALS value) and busyMs
     * (null = not configured).
     *
     * @return array{journal: string, busyMs: ?int}
     */
    public static function options(array $config): array
    {
        $s = is_array($config['sqlite'] ?? null) ? $config['sqlite'] : [];
        $journal = strtolower(trim((string) ($s['journal'] ?? 'wal')));
        $busy = $s['busyMs'] ?? null;
        return [
            'journal' => in_array($journal, self::JOURNALS, true) ? $journal : 'wal',
            'busyMs'  => is_numeric($busy) ? max(0, (int) $busy) : null,
        ];
    }

    /**
     * Open (and create) a store file: exceptions on, lock wait, journal
     * mode, synchronous NORMAL. $file null = in memory (no journal pragmas).
     *
     * @param array{journal?: string, busyMs?: ?int} $options from options()
     */
    public static function open(?string $file, array $options = [], int $defaultBusyMs = 5000): PDO
    {
        if ($file !== null && !is_dir(dirname($file))) {
            @mkdir(dirname($file), 0775, true);
        }
        $busy = $options['busyMs'] ?? null;
        $busy = $busy === null ? $defaultBusyMs : $busy;
        $pdo = new PDO('sqlite:' . ($file ?? ':memory:'), null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_TIMEOUT => max(1, (int) ceil($busy / 1000)),
        ]);
        $pdo->exec('PRAGMA busy_timeout = ' . $busy);
        if ($file !== null) {
            $journal = $options['journal'] ?? 'wal';
            $pdo->exec('PRAGMA journal_mode = ' . strtoupper(in_array($journal, self::JOURNALS, true) ? $journal : 'wal'));
            $pdo->exec('PRAGMA synchronous = NORMAL');
        }
        return $pdo;
    }

    /**
     * Run $work inside `BEGIN IMMEDIATE` … `COMMIT`. On failure the
     * transaction is rolled back only when SQLite still has one open (after
     * an I/O error or a busy COMMIT it often has rolled back already), and
     * the original exception is rethrown — never "cannot rollback".
     *
     * @template T
     * @param callable(PDO): T $work
     * @return T
     */
    public static function transaction(PDO $pdo, callable $work, string $begin = 'BEGIN IMMEDIATE'): mixed
    {
        $pdo->exec($begin);
        try {
            $result = $work($pdo);
            $pdo->exec('COMMIT');
            return $result;
        } catch (Throwable $e) {
            self::rollBack($pdo);
            throw $e;
        }
    }

    /** ROLLBACK if a transaction is open; its own failure is swallowed. */
    public static function rollBack(PDO $pdo): void
    {
        try {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        } catch (Throwable) {
            // The original error is what matters.
        }
    }

    /**
     * The SQLite result code of an exception (primary code, extended codes
     * masked), or null when it carries none.
     */
    public static function code(Throwable $e): ?int
    {
        if ($e instanceof PDOException && is_array($e->errorInfo ?? null) && is_int($e->errorInfo[1] ?? null)) {
            return $e->errorInfo[1] & 0xff;
        }
        // The PDO constructor: "SQLSTATE[HY000] [14] unable to open database file".
        if (preg_match('/SQLSTATE\[\w+\]:? (?:\[(\d+)\]|General error: (\d+))/', $e->getMessage(), $m)) {
            return ((int) ($m[1] !== '' ? $m[1] : $m[2])) & 0xff;
        }
        return null;
    }

    /**
     * The file itself is damaged or not SQLite (NOTADB, CORRUPT) — the only
     * case in which a disposable store may be replaced. Busy, locked, I/O
     * and cannot-open errors pass; the file stays.
     */
    public static function isCorrupt(Throwable $e): bool
    {
        return in_array(self::code($e), [self::CORRUPT, self::NOTADB], true);
    }

    /**
     * Replace a damaged disposable store with an empty one: under an
     * exclusive, non-blocking lock on `<file>.lock` (taken ⇒ someone else
     * is at it, false), an empty file is renamed over it — handles that are
     * still open keep the old inode — and its `-wal` / `-shm` are removed,
     * so the new file never replays the old one's log.
     *
     * $probe (opens the store the way its owner does) runs first under the
     * lock: when it now succeeds, another process already replaced the file
     * and it is left alone (true); a failure that is not corruption ⇒ false.
     *
     * @param (callable(): mixed)|null $probe
     */
    public static function replace(string $file, ?callable $probe = null): bool
    {
        $lock = @fopen($file . '.lock', 'c');
        if ($lock === false) {
            return false;
        }
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                return false;
            }
            if ($probe !== null) {
                try {
                    $probe();
                    return true;
                } catch (Throwable $e) {
                    if (!self::isCorrupt($e)) {
                        return false;
                    }
                }
            }
            $tmp = $file . '.tmp-' . bin2hex(random_bytes(4));
            if (@file_put_contents($tmp, '') === false || !@rename($tmp, $file)) {
                @unlink($tmp);
                return false;
            }
            foreach (['-wal', '-shm', '-journal'] as $suffix) {
                @unlink($file . $suffix);
            }
            return true;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}
