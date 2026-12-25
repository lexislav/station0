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
        $existed = $file !== null && @filesize($file) > 0;
        $busy = $options['busyMs'] ?? null;
        $busy = $busy === null ? $defaultBusyMs : $busy;
        $pdo = new PDO('sqlite:' . ($file ?? ':memory:'), null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_TIMEOUT => max(1, (int) ceil($busy / 1000)),
            // "10 disk I/O error" says little; 5898 = a journal that was gone (see code()).
            \Pdo\Sqlite::ATTR_EXTENDED_RESULT_CODES => true,
        ]);
        $pdo->exec('PRAGMA busy_timeout = ' . $busy);
        if ($file !== null) {
            $journal = $options['journal'] ?? 'wal';
            $journal = in_array($journal, self::JOURNALS, true) ? $journal : 'wal';
            // A new / empty file starts in `delete`: setting the mode there is no switch.
            $before = $existed ? strtolower((string) $pdo->query('PRAGMA journal_mode')->fetchColumn()) : $journal;
            $after  = strtolower((string) $pdo->query('PRAGMA journal_mode = ' . strtoupper($journal))->fetchColumn());
            if ($before !== $after && $after === $journal) {
                self::markSwitch(dirname($file), $journal, $before);
            }
            $pdo->exec('PRAGMA synchronous = NORMAL');
        }
        return $pdo;
    }

    /** The marker of the last journal-mode switch, in each store's directory. */
    public const SWITCH_MARKER = '.sqlite-journal';

    /**
     * Note that a store in $dir really changed its journal mode (for
     * `console sqlite:check`: errors logged before it belong to the old
     * mode). The first store to switch sets the time; the others leave it.
     */
    private static function markSwitch(string $dir, string $journal, string $from): void
    {
        $marker = $dir . '/' . self::SWITCH_MARKER;
        $old = self::switchedAt($dir);
        if ($old !== null && $old['journal'] === $journal) {
            return;
        }
        AtomicFile::tryWrite($marker, (string) json_encode(['journal' => $journal, 'from' => $from, 'at' => time()]));
    }

    /**
     * The last journal-mode switch noted in $dir, or null.
     *
     * @return array{journal: string, from: string, at: int}|null
     */
    public static function switchedAt(string $dir): ?array
    {
        $data = json_decode((string) @file_get_contents($dir . '/' . self::SWITCH_MARKER), true);
        if (!is_array($data) || !is_string($data['journal'] ?? null) || !is_int($data['at'] ?? null)) {
            return null;
        }
        return ['journal' => $data['journal'], 'from' => (string) ($data['from'] ?? ''), 'at' => $data['at']];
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
        $code = self::extendedCode($e);
        return $code === null ? null : $code & 0xff;
    }

    /**
     * The code as SQLite gave it. Stores opened by open() report extended
     * codes: 5898 = IOERR_DELETE_NOENT (a journal another process deleted:
     * the file locks don't work), 779 = CORRUPT_INDEX, 517 = BUSY_SNAPSHOT …
     * Errors of opening the file itself carry the primary code.
     */
    public static function extendedCode(Throwable $e): ?int
    {
        if ($e instanceof PDOException && is_array($e->errorInfo ?? null) && is_int($e->errorInfo[1] ?? null)) {
            return $e->errorInfo[1];
        }
        // The PDO constructor: "SQLSTATE[HY000] [14] unable to open database file".
        if (preg_match('/SQLSTATE\[\w+\]:? (?:\[(\d+)\]|General error: (\d+))/', $e->getMessage(), $m)) {
            return (int) ($m[1] !== '' ? $m[1] : $m[2]);
        }
        return null;
    }

    /**
     * The file itself is damaged or not SQLite (NOTADB, CORRUPT) — the only
     * case in which a disposable store may be replaced (replace()) and one
     * with data of its own is repaired (SqliteRepair). Busy, locked, I/O
     * and cannot-open errors pass; the file stays.
     */
    public static function isCorrupt(Throwable $e): bool
    {
        return in_array(self::code($e), [self::CORRUPT, self::NOTADB], true);
    }

    /** replace(): this call put an empty file in place. */
    public const REPLACED = 1;
    /** replace(): the file had already been replaced since it was seen. */
    public const ALREADY = 2;

    /**
     * The identity of a store's file (its inode), taken before it is opened
     * and passed to replace() when it turns out damaged: null = no file.
     */
    public static function identity(?string $file): ?int
    {
        if ($file === null) {
            return null;
        }
        clearstatcache(true, $file);
        $inode = @fileinode($file);
        return $inode === false ? null : $inode;
    }

    /**
     * Replace a damaged disposable store with an empty one: under an
     * exclusive, non-blocking lock on `<file>.lock` (taken ⇒ someone else
     * is at it, 0), an empty file is renamed over it — handles that are
     * still open keep the old inode — and its `-wal` / `-shm` / `-journal`
     * are removed, so the new file never replays the old one's log.
     *
     * $seen = identity() of the file the caller found damaged. Under the
     * lock the file is replaced only while it is still that file; another
     * inode (or no file) ⇒ someone already replaced it, ALREADY. null =
     * replace whatever is there. Opening the store is no test: a file with
     * a sound header and damaged pages further in opens fine (0.60.1).
     *
     * @return int REPLACED | ALREADY | 0 (lock taken, not writable)
     */
    public static function replace(string $file, ?int $seen = null): int
    {
        try {
            return AtomicFile::locked($file . '.lock', static function () use ($file, $seen): int {
                if ($seen !== null && self::identity($file) !== $seen) {
                    return self::ALREADY;
                }
                AtomicFile::write($file, '');
                foreach (['-wal', '-shm', '-journal'] as $suffix) {
                    @unlink($file . $suffix);
                }
                return self::REPLACED;
            }, wait: false) ?? 0;
        } catch (\RuntimeException) {
            return 0;
        }
    }
}
