<?php

declare(strict_types=1);

namespace Station0\Tests\Support;

use PDO;

/**
 * Damages SQLite files in the ways two unlocked writers do, by exact edits:
 * the same bytes every time, nothing depends on timing.
 */
trait DamagesSqlite
{
    private static function plain(string $file): PDO
    {
        return new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    }

    /**
     * Indexes that no longer match their tables: $sql runs while SQLite does
     * not know the file's indexes ($table's own key included when given), so
     * deleted rows leave their entries behind and new rows get none.
     */
    private static function damageIndexes(string $file, string $sql, ?string $table = null): void
    {
        $pdo = self::plain($file);
        $pdo->query('PRAGMA journal_mode = DELETE')->fetchAll();
        $where  = "type = 'index' AND (sql IS NOT NULL" . ($table !== null ? " OR tbl_name = '{$table}'" : '') . ')';
        $hidden = $pdo->query("SELECT rowid, type, name, tbl_name, rootpage, sql FROM sqlite_master WHERE {$where}")->fetchAll(PDO::FETCH_NUM);
        $create = $table === null ? null : $pdo->query("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = '{$table}'")->fetchColumn();
        $pdo->exec('PRAGMA writable_schema = 1');
        $pdo->exec("DELETE FROM sqlite_master WHERE {$where}");
        if ($create !== null) {
            $keyless = preg_replace('/,\s*PRIMARY KEY\s*\([^)]*\)/', '', str_replace('TEXT PRIMARY KEY', 'TEXT', $create));
            $pdo->prepare("UPDATE sqlite_master SET sql = ? WHERE type = 'table' AND name = ?")->execute([$keyless, $table]);
        }
        unset($pdo);

        self::plain($file)->exec($sql);

        $pdo = self::plain($file);
        $pdo->exec('PRAGMA writable_schema = 1');
        if ($create !== null) {
            $pdo->prepare("UPDATE sqlite_master SET sql = ? WHERE type = 'table' AND name = ?")->execute([$create, $table]);
        }
        $insert = $pdo->prepare('INSERT INTO sqlite_master (rowid, type, name, tbl_name, rootpage, sql) VALUES (?, ?, ?, ?, ?, ?)');
        foreach ($hidden as $row) {
            $insert->execute($row);
        }
        unset($insert, $pdo);
        self::age($file);
    }

    /** Overwrite one leaf page of a table: the rows on it are gone, the rest can be read. */
    private static function damageTable(string $file, string $table): void
    {
        $pdo = self::plain($file);
        $pdo->query('PRAGMA journal_mode = DELETE')->fetchAll();
        $root = (int) $pdo->query("SELECT rootpage FROM sqlite_master WHERE name = '{$table}'")->fetchColumn();
        $size = (int) $pdo->query('PRAGMA page_size')->fetchColumn();
        unset($pdo);
        $fh = fopen($file, 'r+');
        fseek($fh, ($root - 1) * $size);
        $page = (string) fread($fh, $size);
        self::assertSame(5, ord($page[0]), "{$table} needs more rows: its root must be an interior page");
        $cells = unpack('n', $page, 3)[1];
        $cell  = unpack('n', $page, 12 + 2 * intdiv($cells, 2))[1];
        $child = unpack('N', $page, $cell)[1];
        fseek($fh, ($child - 1) * $size);
        fwrite($fh, str_repeat("\xff", $size));
        fclose($fh);
        self::age($file);
    }

    /** Last written a while ago: a repair waits for the second of the last write to end. */
    private static function age(string $file): void
    {
        touch($file, time() - 60);
    }

    /**
     * Two writers gave one page to two trees: the root of $index points to a
     * page of $owner (a table or another index) instead of its own.
     * REINDEX in place cannot free such a page.
     */
    private static function shareIndexPage(string $file, string $index, string $owner): void
    {
        $pdo = self::plain($file);
        $pdo->query('PRAGMA journal_mode = DELETE')->fetchAll();
        $roots = $pdo->query('SELECT name, rootpage FROM sqlite_master')->fetchAll(PDO::FETCH_KEY_PAIR);
        $size  = (int) $pdo->query('PRAGMA page_size')->fetchColumn();
        unset($pdo);
        $fh = fopen($file, 'r+');
        $at = [];
        foreach ([$index => 2, $owner => null] as $name => $type) {
            fseek($fh, ($roots[$name] - 1) * $size);
            $page = (string) fread($fh, $size);
            self::assertContains(ord($page[0]), $type === null ? [2, 5] : [$type], "{$name} needs more rows: its root must be an interior page");
            $at[$name] = ($roots[$name] - 1) * $size + unpack('n', $page, 12)[1];
        }
        fseek($fh, $at[$owner]);
        $child = (string) fread($fh, 4);
        fseek($fh, $at[$index]);
        fwrite($fh, $child);
        fclose($fh);
        self::age($file);
    }

    /** The note of a repair that was put off (SqliteRepair::postponed()). */
    private static function putOff(string $file, array $note): void
    {
        $hold = dirname($file) . '/' . \Station0\Support\SqliteRepair::HOME . '/' . basename($file) . '/hold';
        @mkdir($hold, 0775, true);
        file_put_contents($hold . '/postponed.json', json_encode($note + ['file' => \Station0\Support\Sqlite::identity($file)]));
    }

    /** @return list<string> */
    private static function integrity(string $file): array
    {
        return self::plain($file)->query('PRAGMA integrity_check')->fetchAll(PDO::FETCH_COLUMN);
    }

    /** @return list<string> names of the kept copies of a kind */
    private static function kept(string $file, string $kind): array
    {
        return array_values(array_filter(array_map('basename', glob($file . '.' . $kind . '-*') ?: []),
            static fn (string $n): bool => !preg_match('/-(wal|shm|journal)$/', $n)));
    }
}
