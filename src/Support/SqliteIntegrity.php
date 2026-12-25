<?php

declare(strict_types=1);

namespace Station0\Support;

use PDO;
use Throwable;

/**
 * `PRAGMA integrity_check` of a database file and what its messages mean.
 * Never writes. (`quick_check` would not do: at most it counts index
 * entries, it does not compare them with their tables, the damage two unlocked
 * writers leave most often.)
 */
final class SqliteIntegrity
{
    /** Nothing wrong. */
    public const OK = 'ok';
    /** Only index entries differ from their tables: every row is there, REINDEX rebuilds the rest. */
    public const INDEXES = 'indexes';
    /** Pages of a table, the page structure, duplicate keys, or not a database at all. */
    public const DAMAGED = 'damaged';
    /** Not judged: busy, an I/O error, no permission. Says nothing about the file. */
    public const UNCHECKED = 'unchecked';

    /** Messages asked for (SQLite's own default is 100). */
    private const LIMIT = 100;

    /** Messages about single index entries. */
    private const ENTRY = '/^(wrong # of entries in index |row \d+ missing from index |row \d+ values differ from index |rowid not at end-of-record for row \d+ of index )/i';
    /** Two rows with the same key: the pages are sound, but REINDEX refuses. */
    private const DUPLICATE = '/^non-unique entry in index /i';
    /** Pages in no tree: wasted space, no harm to any row. */
    private const UNUSED = '/^Page \d+(:| is) never used$/i';
    /** Codes that mean "could not read", not "read something wrong" (BUSY, LOCKED, NOMEM, INTERRUPT, IOERR, FULL, CANTOPEN). */
    private const PASSING = [5, 6, 7, 9, 10, 13, 14];

    /**
     * Check a file on a connection of its own. $readOnly opens it so that
     * SQLite itself cannot write (a leftover journal then makes the file
     * UNCHECKED instead of being played back) — always for `db.sqlite`.
     *
     * @return array{state: string, messages: list<string>}
     */
    public static function file(string $file, bool $readOnly = true, int $busyMs = 2000): array
    {
        try {
            return self::on(self::open($file, $readOnly, $busyMs));
        } catch (Throwable $e) {
            return self::failed($e);
        }
    }

    /** A connection that only reads. */
    public static function open(string $file, bool $readOnly = true, int $busyMs = 2000): PDO
    {
        $pdo = new PDO('sqlite:' . $file, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_TIMEOUT => max(1, (int) ceil($busyMs / 1000)),
            \Pdo\Sqlite::ATTR_EXTENDED_RESULT_CODES => true,
            // Never create a missing file, whatever the mode.
            \Pdo\Sqlite::ATTR_OPEN_FLAGS => $readOnly ? \Pdo\Sqlite::OPEN_READONLY : \Pdo\Sqlite::OPEN_READWRITE,
        ]);
        $pdo->exec('PRAGMA busy_timeout = ' . $busyMs);
        $pdo->exec('PRAGMA query_only = 1');
        return $pdo;
    }

    /**
     * Check through an open connection; $table: only this table and its
     * indexes (SQLite < 3.33 checks everything).
     *
     * @return array{state: string, messages: list<string>}
     */
    public static function on(PDO $pdo, ?string $table = null, int $limit = self::LIMIT): array
    {
        try {
            $what = $table === null ? (string) $limit : "'" . str_replace("'", "''", $table) . "'";
            $rows = $pdo->query("PRAGMA integrity_check({$what})")->fetchAll(PDO::FETCH_COLUMN);
        } catch (Throwable $e) {
            return self::failed($e);
        }
        return self::judge(array_map('strval', $rows));
    }

    /**
     * @param list<string> $rows what integrity_check returned
     * @return array{state: string, messages: list<string>}
     */
    public static function judge(array $rows): array
    {
        $messages = [];
        foreach ($rows as $row) {
            foreach (explode("\n", $row) as $line) {
                $line = trim($line);
                if ($line !== '' && strcasecmp($line, 'ok') !== 0 && !str_starts_with($line, '***')) {
                    $messages[] = $line;
                }
            }
        }
        $state = $rows === [] ? self::UNCHECKED : self::OK;
        foreach ($messages as $line) {
            // "unable to get the page. error code=10": the storage failed, not the file.
            if (preg_match('/error code[= ]+(\d+)/', $line, $m) && self::passing((int) $m[1] & 0xff)) {
                return ['state' => self::UNCHECKED, 'messages' => $messages];
            }
            if (preg_match(self::UNUSED, $line)) {
                continue;
            }
            if (!preg_match(self::ENTRY, $line)) {
                $state = self::DAMAGED;
            } elseif ($state === self::OK) {
                $state = self::INDEXES;
            }
        }
        return ['state' => $state, 'messages' => $messages];
    }

    /** Whether a primary result code is about access to the file (lock, I/O, memory, disk), not its content. */
    public static function passing(?int $code): bool
    {
        return in_array($code, self::PASSING, true);
    }

    /** Whether the messages are only about entries and keys: every page can still be read and written. */
    public static function pagesSound(array $messages): bool
    {
        foreach ($messages as $line) {
            if (!preg_match(self::ENTRY, $line) && !preg_match(self::DUPLICATE, $line) && !preg_match(self::UNUSED, $line)) {
                return false;
            }
        }
        return true;
    }

    /** @return array{state: string, messages: list<string>} */
    private static function failed(Throwable $e): array
    {
        return ['state' => Sqlite::isCorrupt($e) ? self::DAMAGED : self::UNCHECKED, 'messages' => [$e->getMessage()]];
    }
}
