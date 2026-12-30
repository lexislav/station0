<?php

declare(strict_types=1);

namespace Station0\Plugin\Redirects;

use Closure;
use PDO;
use Psr\Log\LoggerInterface;
use Station0\Support\Sqlite;
use Station0\Support\SqliteRepair;
use Throwable;

/**
 * The 404 log (`station0_404`), its daily counts (`station0_404_daily`,
 * kept `$days` days — also for paths removed from the log since, so the
 * trend shows fixed misses), the top referrers per path
 * (`station0_404_refs`, at most REFS_PER_PATH, flagged internal when they
 * come from this site) and opt-in rule hit counters
 * (`station0_redirect_hits`). Paths are stored without the query string
 * and truncated, a referrer from this site without its query, one from
 * another site as its origin only, so no form data, tokens or personal
 * paths end up in the log. No IP addresses or user agents.
 *
 * Each miss is of one kind (MissKind). `hits` counts all of them, `bots` and
 * `engines` their share of it, people are the rest: rows from before the
 * split (≤ 0.64) therefore count as people.
 *
 * Its own file, `writable/redirects.sqlite`: bots write here all the time,
 * so it must never hold the write lock of (or damage) the database with the
 * accounts. Opened on first use. A write waits at most BUSY_MS for the lock
 * and throws when it can't have it (Redirector drops the count); the admin
 * and the console wait longer (patient()). A damaged file is repaired
 * (guard(), Support\SqliteRepair); when a rebuild of its indexes does not
 * help, the readable rows move to a new file and the damaged one is kept.
 *
 * Up to 0.60.18 the tables were in the main database. The first open moves
 * the rows here (settle()).
 */
final class Log
{
    public const MAX_PATH = 512;
    public const REFS_PER_PATH = 10;
    /** Daily history row of the misses above a day's `cap` paths. */
    public const OVERFLOW = '*';

    public const FILE = 'redirects.sqlite';
    /** How long a visitor's 404 / redirect waits for the lock before it goes uncounted. */
    public const BUSY_MS = 250;
    /** The same for the admin and the console. */
    public const PATIENT_MS = 5000;

    /** `user_version`: the tables exist and the main database's rows are in. */
    private const IMPORTED = 1;
    /** `user_version`: … and the old tables are gone from the main database (0.60.19 – 0.64: no KIND_COLUMNS yet). */
    private const SETTLED = 2;
    /** `user_version`: … and the tables have KIND_COLUMNS. Older versions of the code work with such a file too. */
    private const CURRENT = 3;

    /** The misses of a kind among `hits` (0.65). */
    private const KIND_COLUMNS = [MissKind::BOTS, MissKind::ENGINES];
    private const KIND_TABLES  = ['station0_404', 'station0_404_daily'];

    /** Tables and the columns they had in the main database up to 0.60.18 (for the import; SCHEMA has more). */
    private const TABLES = [
        'station0_404'           => ['path', 'hits', 'first_seen', 'last_seen', 'referrer', 'ignored'],
        'station0_404_daily'     => ['day', 'path', 'hits'],
        'station0_404_refs'      => ['path', 'referrer', 'internal', 'hits', 'last_seen'],
        'station0_redirect_hits' => ['rule', 'hits', 'last_hit'],
    ];
    /** Rows read from the main database at a time (its read lock is let go in between). */
    private const IMPORT_CHUNK = 2000;

    private const SCHEMA = <<<'SQL'
        CREATE TABLE IF NOT EXISTS station0_404 (
            path TEXT PRIMARY KEY, hits INTEGER NOT NULL DEFAULT 1,
            first_seen TEXT NOT NULL, last_seen TEXT NOT NULL,
            referrer TEXT, ignored INTEGER NOT NULL DEFAULT 0,
            bots INTEGER NOT NULL DEFAULT 0, engines INTEGER NOT NULL DEFAULT 0);
        CREATE INDEX IF NOT EXISTS station0_404_last_seen ON station0_404 (last_seen);
        CREATE TABLE IF NOT EXISTS station0_redirect_hits (
            rule TEXT PRIMARY KEY, hits INTEGER NOT NULL DEFAULT 0, last_hit TEXT);
        CREATE TABLE IF NOT EXISTS station0_404_daily (
            day TEXT NOT NULL, path TEXT NOT NULL, hits INTEGER NOT NULL DEFAULT 1,
            bots INTEGER NOT NULL DEFAULT 0, engines INTEGER NOT NULL DEFAULT 0,
            PRIMARY KEY (day, path));
        CREATE INDEX IF NOT EXISTS station0_404_daily_path ON station0_404_daily (path, day);
        CREATE TABLE IF NOT EXISTS station0_404_refs (
            path TEXT NOT NULL, referrer TEXT NOT NULL, internal INTEGER NOT NULL DEFAULT 0,
            hits INTEGER NOT NULL DEFAULT 1, last_seen TEXT NOT NULL,
            PRIMARY KEY (path, referrer));
        SQL;

    private ?PDO $pdo = null;
    /** Sqlite::identity() of the file before it was opened (for the repair). */
    private ?int $seen = null;
    private bool $patient = false;
    private ?SqliteRepair $repair = null;

    /**
     * @param PDO|string    $db      the file, opened on first use, or a database (tables are created in it)
     * @param list<string>  $ignore  glob patterns never logged (`/wp-*`, `*.php`)
     * @param ?string       $legacy  the main database file, whose rows of an older version move over
     * @param array         $sqlite  Sqlite::options() of the site config (journal mode, lock wait)
     */
    public function __construct(
        private readonly PDO|string $db,
        private readonly array $ignore = [],
        private readonly int $cap = 5000,
        private readonly int $days = 90,
        private readonly ?string $legacy = null,
        private readonly array $sqlite = [],
        private readonly ?LoggerInterface $logger = null,
    ) {
        if ($db instanceof PDO) {
            $db->exec(self::SCHEMA);
            $this->pdo = $db;
        }
    }

    // ── The file ─────────────────────────────────────────────────────────

    /** Wait up to PATIENT_MS for a lock from now on: someone wants to see the log. */
    public function patient(): static
    {
        $this->patient = true;
        if (is_string($this->db)) {
            $this->pdo?->exec('PRAGMA busy_timeout = ' . $this->busyMs());
        }
        return $this;
    }

    private function busyMs(): int
    {
        $busy = $this->sqlite['busyMs'] ?? self::BUSY_MS;
        return $this->patient ? max($busy, self::PATIENT_MS) : $busy;
    }

    /** The database; a file is opened (created, filled from the main database) on first use. */
    private function pdo(): PDO
    {
        if ($this->pdo !== null) {
            return $this->pdo;
        }
        $file = (string) $this->db;
        $this->seen = Sqlite::identity($file);
        $pdo = Sqlite::open($file, ['busyMs' => $this->busyMs()] + $this->sqlite);
        if (self::version($pdo) < self::CURRENT) {
            $this->settle($pdo);
        }
        return $this->pdo = $pdo;
    }

    private static function version(PDO $pdo): int
    {
        return (int) $pdo->query('PRAGMA user_version')->fetchColumn();
    }

    /**
     * Set up a new file, or bring an older one up to date. Tables, rows of
     * the main database, new columns and the version are one transaction:
     * parallel first requests wait or go uncounted, never write beside a
     * half-done import, and a failure (the main database is busy) leaves the
     * version as it was — the next open starts again. Only then are the old
     * tables dropped, and that is retried on the next open until it works.
     */
    private function settle(PDO $pdo): void
    {
        $done = Sqlite::transaction($pdo, function (PDO $pdo): bool {
            $version = self::version($pdo);   // another request may have done it meanwhile
            if ($version < self::IMPORTED) {
                $pdo->exec(self::SCHEMA);
                $this->import($pdo);
                $pdo->exec('PRAGMA user_version = ' . self::IMPORTED);
            }
            if ($version < self::CURRENT) {
                self::addKindColumns($pdo);
            }
            if ($version === self::SETTLED) {
                $pdo->exec('PRAGMA user_version = ' . self::CURRENT);
            }
            return $version >= self::SETTLED;
        });
        if ($done) {
            return;
        }
        try {
            $this->dropLegacy();
        } catch (Throwable $e) {
            $this->logger?->warning('Redirects: old log tables not dropped from the main database: ' . $e->getMessage());
            if (!Sqlite::isCorrupt($e)) {
                return;
            }
        }
        try {
            $pdo->exec('PRAGMA user_version = ' . self::CURRENT);
        } catch (Throwable) {
            // Busy: the next open looks once more and finds nothing to drop.
        }
    }

    /** The columns a file of 0.60.19 – 0.64 lacks; only its schema is written, no row. */
    private static function addKindColumns(PDO $pdo): void
    {
        foreach (self::KIND_TABLES as $table) {
            $has = $pdo->query("PRAGMA table_info({$table})")->fetchAll(PDO::FETCH_COLUMN, 1);
            foreach (array_diff(self::KIND_COLUMNS, $has) as $column) {
                $pdo->exec("ALTER TABLE {$table} ADD COLUMN {$column} INTEGER NOT NULL DEFAULT 0");
            }
        }
    }

    /**
     * The main database on a connection of its own: the app's waits up to
     * 60 s for a lock. Null = nothing there to move.
     */
    private function legacy(): ?PDO
    {
        if ($this->legacy === null || !is_file($this->legacy) || filesize($this->legacy) === 0) {
            return null;
        }
        $old = new PDO('sqlite:' . $this->legacy, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $old->exec('PRAGMA busy_timeout = ' . $this->busyMs());
        return $old;
    }

    /** @return list<string> which of TABLES the main database (still) has */
    private static function legacyTables(PDO $old): array
    {
        $names = $old->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN);
        return array_values(array_intersect(array_keys(self::TABLES), $names));
    }

    /** Copy the rows of the main database. Damaged pages there cost the rest of their table, not the import. */
    private function import(PDO $pdo): void
    {
        $old = $this->legacy();
        try {
            $tables = $old !== null ? self::legacyTables($old) : [];
        } catch (Throwable $e) {
            if (!Sqlite::isCorrupt($e)) {
                throw $e;
            }
            $this->logger?->warning('Redirects: the main database is damaged, old log not moved: ' . $e->getMessage());
            return;
        }
        foreach ($tables as $table) {
            $columns = implode(', ', self::TABLES[$table]);
            $insert  = $pdo->prepare("INSERT OR IGNORE INTO {$table} ({$columns}) VALUES ("
                . implode(', ', array_fill(0, count(self::TABLES[$table]), '?')) . ')');
            $last = 0;
            try {
                do {
                    $rows = $old->query("SELECT rowid, {$columns} FROM {$table} WHERE rowid > {$last} ORDER BY rowid LIMIT "
                        . self::IMPORT_CHUNK)->fetchAll(PDO::FETCH_NUM);
                    foreach ($rows as $row) {
                        $last = (int) array_shift($row);
                        $insert->execute($row);
                    }
                } while (count($rows) === self::IMPORT_CHUNK);
            } catch (Throwable $e) {
                if (!Sqlite::isCorrupt($e)) {
                    throw $e;
                }
                $this->logger?->warning("Redirects: {$table} in the main database is damaged, moved only in part: " . $e->getMessage());
            }
        }
    }

    /**
     * Drop the old tables and their migration records — with the records
     * gone, a site put back to an older version gets its tables again.
     */
    private function dropLegacy(): void
    {
        $old    = $this->legacy();
        $tables = $old !== null ? self::legacyTables($old) : [];
        if ($tables === []) {
            return;
        }
        Sqlite::transaction($old, static function (PDO $old) use ($tables): void {
            foreach ($tables as $table) {
                $old->exec('DROP TABLE IF EXISTS ' . $table);
            }
            if ($old->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'station0_migrations'")->fetchColumn() !== false) {
                $old->exec("DELETE FROM station0_migrations WHERE id IN ('redirects.001-404-log', 'redirects.002-404-history')");
            }
        });
    }

    /**
     * Run $work (it calls pdo() itself, so no reference to a closed
     * connection stays around). A damaged file is repaired and $work runs
     * once more; every other error is the caller's. Visitors never wait for
     * it: their counts are written after the response.
     *
     * @template T
     * @param Closure(): T $work
     * @return T
     */
    private function guard(Closure $work): mixed
    {
        return is_string($this->db) ? $this->repairer()->guard($work, $this->release(...)) : $work();
    }

    private function repairer(): SqliteRepair
    {
        return $this->repair ??= new SqliteRepair((string) $this->db, $this->sqlite, $this->logger, 'Redirects',
            rebuild: static function (?PDO $old, PDO $new): string {
                $new->exec(self::SCHEMA);
                $saved = SqliteRepair::salvage($old, $new, array_keys(self::TABLES));
                // How far the move from the main database got; unknown = 0: whatever is still there is moved.
                $version = $old === null ? 0 : (int) $old->query('PRAGMA user_version')->fetchColumn();
                $new->exec('PRAGMA user_version = ' . (in_array($version, [self::IMPORTED, self::SETTLED, self::CURRENT], true) ? $version : 0));
                return $saved;
            });
    }

    /** Close the connection. */
    private function release(): array
    {
        $handle = SqliteRepair::handle($this->pdo, $this->seen);
        $this->pdo = null;
        return $handle;
    }

    /** Now and then, after a counted write: is the daily look for unnoticed damage due? */
    private function maybeCheck(): void
    {
        if (is_string($this->db) && random_int(1, 50) === 1) {
            $this->checkDaily();
        }
    }

    /** Look for damage that no error has shown yet (at most once a day), and repair it. */
    public function checkDaily(): ?string
    {
        return is_string($this->db) && $this->repairer()->check() ? $this->repairer()->run(...$this->release()) : null;
    }

    /** guard() with $work in one write transaction: one lock, one commit. */
    private function write(Closure $work): mixed
    {
        return $this->guard(function () use ($work): mixed {
            if (is_string($this->db)) {
                SqliteRepair::assertWritable($this->db);   // inside: guard() does a repair that is due
            }
            return $this->pdo()->inTransaction()
                ? $work()
                : Sqlite::transaction($this->pdo(), static fn (): mixed => $work());
        });
    }

    /** All rows of a SELECT (integers bound as such). */
    private function rows(string $sql, array $params = [], int $mode = PDO::FETCH_ASSOC): array
    {
        return $this->guard(function () use ($sql, $params, $mode): array {
            $stmt = $this->pdo()->prepare($sql);
            foreach ($params as $key => $value) {
                $stmt->bindValue(is_int($key) ? $key + 1 : $key, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
            }
            $stmt->execute();
            return $stmt->fetchAll($mode);
        });
    }

    /** @return list<string> the `ignore404` globs (never logged) */
    public function patterns(): array
    {
        return $this->ignore;
    }

    public function ignores(string $path): bool
    {
        foreach ($this->ignore as $glob) {
            if (fnmatch($glob, $path, FNM_CASEFOLD)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Count a miss; returns false when the path is ignored.
     *
     * @param ?string $host  the request's host: a referrer from it is internal (a broken link on the
     *                       site), unless it is the missing address itself (isSelfReferrer())
     * @param string  $kind  who asked: MissKind::PEOPLE | ENGINES | BOTS
     */
    public function record404(string $path, ?string $referrer = null, ?string $host = null, string $kind = MissKind::PEOPLE): bool
    {
        if ($referrer !== null && self::isSelfReferrer($path, $referrer, $host)) {
            $referrer = null;   // compared before anything is cut to MAX_PATH
        }
        $path = mb_strcut(Rules::normalizePath($path), 0, self::MAX_PATH);
        if ($this->ignores($path)) {
            return false;
        }
        $referrer = $referrer !== null && $referrer !== '' ? mb_strcut((string) preg_replace('/[?#].*$/s', '', $referrer), 0, self::MAX_PATH) : null;
        $internal = $referrer !== null && self::isInternal($referrer, $host);
        if ($referrer !== null && !$internal) {
            // Another site's address is kept as its origin only: its path may
            // name a person or carry a token, and fixing a link needs our pages.
            $referrer = self::origin($referrer) ?: null;
        }
        $now = date('c');
        $this->write(function () use ($path, $referrer, $internal, $now, $kind): void {
            $this->pdo()->prepare('INSERT INTO station0_404 (path, hits, first_seen, last_seen, referrer, bots, engines) VALUES (:p, 1, :n, :n, :r, :b, :e)
                ON CONFLICT(path) DO UPDATE SET hits = hits + 1, last_seen = :n, referrer = COALESCE(:r, referrer),
                    bots = bots + :b, engines = engines + :e')
                ->execute([':p' => $path, ':n' => $now, ':r' => $referrer,
                    ':b' => (int) ($kind === MissKind::BOTS), ':e' => (int) ($kind === MissKind::ENGINES)]);
            $this->recordDaily(date('Y-m-d'), $path, $kind);
            if ($referrer !== null) {
                $this->recordReferrer($path, $referrer, $internal, $now);
            }
        });
        // Keep the table bounded; pruning on every 50th write on average is plenty.
        if (random_int(1, 50) === 1) {
            $this->prune();
        }
        $this->maybeCheck();
        return true;
    }

    /**
     * Count the miss in the day's history. A day keeps at most `cap` paths
     * (like the log); misses of further paths go to one overflow row
     * (OVERFLOW), so a scanner asking for random URLs cannot grow the table
     * without bound. A bot's new path is taken only into the first half, so
     * that a scan leaves room for the misses of people.
     */
    private function recordDaily(string $day, string $path, string $kind): void
    {
        $known = $this->pdo()->prepare('SELECT 1 FROM station0_404_daily WHERE day = ? AND path = ?');
        $known->execute([$day, $path]);
        if ($known->fetchColumn() === false) {
            $count = $this->pdo()->prepare('SELECT COUNT(*) FROM station0_404_daily WHERE day = ?');
            $count->execute([$day]);
            if ((int) $count->fetchColumn() >= max(1, $kind === MissKind::BOTS ? intdiv($this->cap, 2) : $this->cap)) {
                $path = self::OVERFLOW;
            }
        }
        $this->pdo()->prepare('INSERT INTO station0_404_daily (day, path, hits, bots, engines) VALUES (?, ?, 1, ?, ?)
            ON CONFLICT(day, path) DO UPDATE SET hits = hits + 1, bots = bots + excluded.bots, engines = engines + excluded.engines')
            ->execute([$day, $path, (int) ($kind === MissKind::BOTS), (int) ($kind === MissKind::ENGINES)]);
    }

    /** `https://example.com/` of a URL (`''` path), or the value cut to its host part. */
    private static function origin(string $url): string
    {
        $parts = parse_url($url);
        if (!is_array($parts) || !isset($parts['host'])) {
            return '';
        }
        return ($parts['scheme'] ?? 'https') . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '') . '/';
    }

    private function recordReferrer(string $path, string $referrer, bool $internal, string $now): void
    {
        $update = $this->pdo()->prepare('UPDATE station0_404_refs SET hits = hits + 1, last_seen = ? WHERE path = ? AND referrer = ?');
        $update->execute([$now, $path, $referrer]);
        if ($update->rowCount() === 0) {
            // A new referrer only while the path has room — the first ones win.
            $this->pdo()->prepare('INSERT OR IGNORE INTO station0_404_refs (path, referrer, internal, hits, last_seen)
                SELECT ?, ?, ?, 1, ? WHERE (SELECT COUNT(*) FROM station0_404_refs WHERE path = ?) < ' . self::REFS_PER_PATH)
                ->execute([$path, $referrer, $internal ? 1 : 0, $now, $path]);
        }
    }

    /** A referrer from the site itself (same host, `www.` ignored). */
    public static function isInternal(string $referrer, ?string $host): bool
    {
        $from = parse_url($referrer, PHP_URL_HOST);
        if (!is_string($from) || $host === null || $host === '') {
            return false;
        }
        $norm = fn (string $h) => preg_replace('/^www\./', '', strtolower($h));
        return $norm($from) === $norm($host);
    }

    /**
     * The missing address given as its own referrer, as scanners do: no page
     * links there. Scheme, `www.`, letter case, percent-encoding, slashes at
     * the end, query and fragment make no difference.
     *
     * @param string $path as logged (language prefix included)
     */
    public static function isSelfReferrer(string $path, string $referrer, ?string $host): bool
    {
        return self::isInternal($referrer, $host) && self::sameAddress($path, $referrer);
    }

    /** Whether $url (its host left out) is the address $path. */
    private static function sameAddress(string $path, string $url): bool
    {
        $norm = static fn (string $p): string => Rules::normalizePath(mb_strtolower(rawurldecode($p)));
        return $norm((string) parse_url($url, PHP_URL_PATH)) === $norm($path);
    }

    /**
     * Self-referrers stored before record404() left them out (≤ 0.64.1): the
     * only proof that those misses came from a scanner. Each is removed and
     * its hits become the path's bot hits, in one transaction and only for a
     * row this transaction deletes, so nothing is counted twice. Called where
     * the log is shown, so no visitor's request pays for it; it also covers
     * rows that a repair or the move from the main database brings back.
     *
     * @return int referrers removed
     */
    public function sortSelfReferrers(): int
    {
        $refs = $own = [];
        foreach ($this->rows('SELECT path, referrer FROM station0_404_refs WHERE internal = 1') as $r) {
            $own[(string) parse_url($r['referrer'], PHP_URL_HOST)] = true;   // the names this site was asked by
            if (self::sameAddress($r['path'], $r['referrer'])) {
                $refs[] = [$r['path'], $r['referrer']];
            }
        }
        $last = array_filter(
            $own === [] ? [] : $this->rows('SELECT path, referrer FROM station0_404 WHERE referrer IS NOT NULL'),
            static fn (array $r): bool => isset($own[(string) parse_url($r['referrer'], PHP_URL_HOST)]) && self::sameAddress($r['path'], $r['referrer']),
        );
        if ($refs !== [] || $last !== []) {
            return $this->write(function () use ($refs, $last): int {
                $read   = $this->pdo()->prepare('SELECT hits FROM station0_404_refs WHERE path = ? AND referrer = ?');
                $delete = $this->pdo()->prepare('DELETE FROM station0_404_refs WHERE path = ? AND referrer = ?');
                $scans  = [];
                $n      = 0;
                foreach ($refs as $ref) {
                    $read->execute($ref);
                    $hits = $read->fetchColumn();
                    $read->closeCursor();
                    if ($hits !== false) {   // else another request was faster
                        $delete->execute($ref);
                        $scans[$ref[0]] = ($scans[$ref[0]] ?? 0) + (int) $hits;
                        $n++;
                    }
                }
                foreach ($scans as $path => $hits) {
                    $this->peopleToBots((string) $path, $hits);
                }
                // The last referrer: the most recent real one, if there is any.
                $update = $this->pdo()->prepare('UPDATE station0_404 SET referrer = (SELECT r.referrer FROM station0_404_refs r
                    WHERE r.path = station0_404.path ORDER BY r.last_seen DESC LIMIT 1) WHERE path = ? AND referrer = ?');
                foreach ($last as $r) {
                    $update->execute([$r['path'], $r['referrer']]);
                }
                return $n;
            });
        }
        return 0;
    }

    /**
     * Count $hits of a path's misses by people as bots'. The daily history
     * doesn't say which misses had which referrer, so its days follow only
     * when no miss by people is left — from the day the path was first seen
     * (older days are from before it last left the log), and only while they
     * don't hold more than was moved.
     */
    private function peopleToBots(string $path, int $hits): void
    {
        $stmt = $this->pdo()->prepare('SELECT hits - bots - engines AS people, substr(first_seen, 1, 10) AS since FROM station0_404 WHERE path = ?');
        $stmt->execute([$path]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        $moved = $row === false ? 0 : min($hits, (int) $row['people']);
        if ($moved <= 0) {
            return;
        }
        $this->pdo()->prepare('UPDATE station0_404 SET bots = bots + ? WHERE path = ?')->execute([$moved, $path]);
        if ($moved === (int) $row['people']) {
            $this->pdo()->prepare('UPDATE station0_404_daily SET bots = hits - engines WHERE path = :p AND day >= :d
                AND (SELECT SUM(hits - bots - engines) FROM station0_404_daily WHERE path = :p AND day >= :d) <= CAST(:n AS INTEGER)')
                ->execute([':p' => $path, ':d' => $row['since'], ':n' => $moved]);
        }
    }

    /** Above the cap, drop the paths only bots asked for, then the oldest rows; also history older than the kept days and referrers of gone paths. */
    public function prune(): int
    {
        return $this->write(function (): int {
            $n = (int) $this->pdo()->exec('DELETE FROM station0_404 WHERE path NOT IN (
                SELECT path FROM station0_404 ORDER BY (hits > bots) DESC, last_seen DESC LIMIT ' . max(1, $this->cap) . ')');
            $this->pdo()->prepare('DELETE FROM station0_404_daily WHERE day < ?')->execute([self::day(-max(1, $this->days) + 1)]);
            $this->dropOrphanRefs();
            return $n;
        });
    }

    private function dropOrphanRefs(): void
    {
        $this->pdo()->exec('DELETE FROM station0_404_refs WHERE path NOT IN (SELECT path FROM station0_404)');
    }

    /** `Y-m-d` of today + $offset days. */
    private static function day(int $offset = 0): string
    {
        return date('Y-m-d', strtotime(($offset >= 0 ? '+' : '') . $offset . ' days'));
    }

    public function keptDays(): int
    {
        return $this->days;
    }

    public const SORTS = ['hits' => 'hits', 'path' => 'path', 'first' => 'first_seen', 'last' => 'last_seen', 'recent' => 'recent'];

    /** SQL: the hits of a kind in a row of KIND_TABLES ($row = the table's name or alias). */
    private static function hitsOf(string $kind, string $row): string
    {
        return match ($kind) {
            MissKind::PEOPLE  => "({$row}.hits - {$row}.bots - {$row}.engines)",
            MissKind::ENGINES => "{$row}.engines",
            MissKind::BOTS    => "{$row}.bots",
            default           => "{$row}.hits",
        };
    }

    /** @return list<array{path: string, hits: int, first_seen: string, last_seen: string, referrer: ?string}> */
    public function entries(int $limit = 200, bool $ignored = false, string $kind = MissKind::ALL): array
    {
        return $this->search(['ignored' => $ignored, 'kind' => $kind], $limit)['entries'];
    }

    /**
     * Filtered, sorted page of the log (admin 404 view).
     *
     * Filters: `q` (path contains), `ref` (referrer contains; `-` = none,
     * `@site` = linked from the site itself),
     * `min` (hits at least), `days` (seen within the last n days),
     * `ignored`, `kind` (MissKind::FILTERS, default all: the paths that kind
     * asked for; `hits`, `min` and the sorting then mean its hits only).
     * `sort` = a key of SORTS, `dir` = asc|desc.
     *
     * An entry's `hits` are the kind's; `people`, `engines` and `bots` are
     * always there, `first_seen` / `last_seen` / `referrer` are of any kind.
     *
     * @return array{entries: list<array>, total: int}
     */
    public function search(array $filter = [], int $limit = 100, int $offset = 0): array
    {
        [$where, $params] = self::conditions($filter);
        $kind    = (string) ($filter['kind'] ?? MissKind::ALL);
        $hits    = self::hitsOf($kind, 'station0_404');
        $where  .= " AND {$hits} >= :m";
        $params += [':m' => max(1, (int) ($filter['min'] ?? 0))];

        $sort = self::SORTS[$filter['sort'] ?? ''] ?? 'hits';
        if ($sort === 'hits') {
            $sort = $hits;
        } elseif ($sort === 'recent') {
            // Hits in the last 7 days, from the daily counts.
            $sort = '(SELECT COALESCE(SUM(' . self::hitsOf($kind, 'd') . '), 0) FROM station0_404_daily d WHERE d.path = station0_404.path AND d.day >= :since)';
            $params[':since'] = self::day(-6);
        }
        $dir  = strtolower((string) ($filter['dir'] ?? '')) === 'asc' ? 'ASC' : 'DESC';
        $then = $sort === 'last_seen' ? 'path ASC' : 'last_seen DESC';

        $total = $this->rows("SELECT COUNT(*) FROM station0_404 WHERE {$where}", array_diff_key($params, [':since' => true]), PDO::FETCH_COLUMN);
        $rows  = $this->rows("SELECT path, {$hits} AS n, first_seen, last_seen, referrer, hits - bots - engines AS people, engines, bots
            FROM station0_404 WHERE {$where} ORDER BY {$sort} {$dir}, {$then} LIMIT :l OFFSET :o",
            $params + [':l' => max(1, $limit), ':o' => max(0, $offset)]);

        return [
            'entries' => array_map(static fn (array $r): array => ['hits' => (int) $r['n'], 'people' => (int) $r['people'],
                'engines' => (int) $r['engines'], 'bots' => (int) $r['bots']] + array_diff_key($r, ['n' => true]), $rows),
            'total'   => (int) $total[0],
        ];
    }

    /**
     * How many paths each kind has under the other filters of search(), and
     * `others`: the paths no person asked for.
     *
     * @return array{people: int, engines: int, bots: int, all: int, others: int}
     */
    public function kindCounts(array $filter = []): array
    {
        [$where, $params] = self::conditions($filter);
        $min  = max(1, (int) ($filter['min'] ?? 0));
        $sums = [];
        foreach (MissKind::FILTERS as $kind) {
            $sums[] = 'SUM(' . self::hitsOf($kind, 'station0_404') . " >= {$min}) AS \"{$kind}\"";
        }
        $sums[] = 'SUM(' . self::hitsOf(MissKind::PEOPLE, 'station0_404') . " <= 0 AND hits >= {$min}) AS others";
        return array_map('intval', $this->rows('SELECT ' . implode(', ', $sums) . " FROM station0_404 WHERE {$where}", $params)[0]);
    }

    /**
     * The WHERE of a filter, without `kind` and `min`.
     *
     * @return array{string, array<string, mixed>}
     */
    private static function conditions(array $filter): array
    {
        $where  = ['ignored = :i'];
        $params = [':i' => !empty($filter['ignored']) ? 1 : 0];
        if (($q = trim((string) ($filter['q'] ?? ''))) !== '') {
            $where[] = "path LIKE :q ESCAPE '\\'";
            $params[':q'] = '%' . self::like($q) . '%';
        }
        $ref = trim((string) ($filter['ref'] ?? ''));
        if ($ref === '-') {
            $where[] = 'referrer IS NULL';
        } elseif ($ref === '@site') {
            $where[] = 'path IN (SELECT path FROM station0_404_refs WHERE internal = 1)';
        } elseif ($ref !== '') {
            $where[] = "referrer LIKE :r ESCAPE '\\'";
            $params[':r'] = '%' . self::like($ref) . '%';
        }
        if (($days = (int) ($filter['days'] ?? 0)) > 0) {
            $where[] = 'last_seen >= :d';
            $params[':d'] = date('c', time() - $days * 86400);
        }
        return [implode(' AND ', $where), $params];
    }

    /**
     * Drop the paths that something now answers (a rule, a new page), ignored
     * ones included — they are no longer misses.
     *
     * @param callable(string): bool $resolved
     * @return int rows removed
     */
    public function forgetResolved(callable $resolved): int
    {
        $gone = array_values(array_filter(
            $this->rows('SELECT path FROM station0_404', [], PDO::FETCH_COLUMN),
            fn ($path) => $resolved((string) $path),
        ));
        if ($gone !== []) {
            $this->write(function () use ($gone): void {
                $stmt = $this->pdo()->prepare('DELETE FROM station0_404 WHERE path = ?');
                foreach ($gone as $path) {
                    $stmt->execute([$path]);
                }
                $this->dropOrphanRefs();
            });
        }
        return count($gone);
    }

    private static function like(string $value): string
    {
        return strtr($value, ['\\' => '\\\\', '%' => '\\%', '_' => '\\_']);
    }

    /**
     * Hide paths from the log (they keep counting).
     *
     * @param string|list<string> $paths
     */
    public function ignore(string|array $paths, bool $ignored = true): void
    {
        $this->write(function () use ($paths, $ignored): void {
            $stmt = $this->pdo()->prepare('UPDATE station0_404 SET ignored = ? WHERE path = ?');
            foreach ((array) $paths as $path) {
                $stmt->execute([$ignored ? 1 : 0, (string) $path]);
            }
        });
    }

    /** Drop a path from the log, its daily history stays. For site tasks (seeding a log); no caller in the core. */
    public function forget(string $path): void
    {
        $this->write(function () use ($path): void {
            $this->pdo()->prepare('DELETE FROM station0_404 WHERE path = ?')->execute([$path]);
            $this->dropOrphanRefs();
        });
    }

    /** Empty the log (ignored paths stay) and its history. */
    public function clear(): int
    {
        return $this->write(function (): int {
            $n = (int) $this->pdo()->exec('DELETE FROM station0_404 WHERE ignored = 0');
            $this->pdo()->exec('DELETE FROM station0_404_daily WHERE path NOT IN (SELECT path FROM station0_404)');
            $this->dropOrphanRefs();
            return $n;
        });
    }

    // ── Insights ─────────────────────────────────────────────────────────

    /**
     * Misses per day over the last $days days (oldest first, gaps filled):
     * `open` = paths still in the log and not ignored, `closed` = paths
     * since answered by a rule / page, ignored or cleared; `new` = paths
     * first seen that day. All three are about people; `engines` and `bots`
     * are the misses of the others, open or not.
     *
     * @return list<array{day: string, open: int, closed: int, new: int, engines: int, bots: int}>
     */
    public function trend(int $days = 30): array
    {
        $days  = max(1, min($days, $this->days));
        $since = self::day(-$days + 1);
        $out   = [];
        for ($i = $days - 1; $i >= 0; $i--) {
            $out[$d = self::day(-$i)] = ['day' => $d, 'open' => 0, 'closed' => 0, 'new' => 0, 'engines' => 0, 'bots' => 0];
        }
        $people = self::hitsOf(MissKind::PEOPLE, 'd');
        $rows = $this->rows('SELECT d.day, SUM(CASE WHEN l.ignored = 0 OR d.path = \'' . self::OVERFLOW . "' THEN {$people} ELSE 0 END) AS open,
                SUM(CASE WHEN l.ignored = 0 OR d.path = '" . self::OVERFLOW . "' THEN 0 ELSE {$people} END) AS closed,
                SUM(d.engines) AS engines, SUM(d.bots) AS bots
            FROM station0_404_daily d LEFT JOIN station0_404 l ON l.path = d.path
            WHERE d.day >= ? GROUP BY d.day", [$since]);
        // A gone path has l.ignored NULL ⇒ the ELSE branch: closed.
        foreach ($rows as $r) {
            if (isset($out[$r['day']])) {
                foreach (['open', 'closed', 'engines', 'bots'] as $part) {
                    $out[$r['day']][$part] = (int) $r[$part];
                }
            }
        }
        $rows = $this->rows('SELECT substr(first_seen, 1, 10) AS day, COUNT(*) AS n FROM station0_404
            WHERE ignored = 0 AND hits > bots + engines AND first_seen >= ? GROUP BY day', [$since]);
        foreach ($rows as $r) {
            if (isset($out[$r['day']])) {
                $out[$r['day']]['new'] = (int) $r['n'];
            }
        }
        return array_values($out);
    }

    /**
     * Daily hits of each path over the last $days days (oldest first).
     *
     * @param list<string> $paths
     * @return array<string, list<int>> path ⇒ counts
     */
    public function series(array $paths, int $days = 30, string $kind = MissKind::ALL): array
    {
        if ($paths === []) {
            return [];
        }
        $days  = max(1, $days);
        $index = [];
        for ($i = $days - 1; $i >= 0; $i--) {
            $index[self::day(-$i)] = $days - 1 - $i;
        }
        $out = array_fill_keys($paths, array_fill(0, $days, 0));
        $marks = implode(',', array_fill(0, count($paths), '?'));
        $rows = $this->rows('SELECT path, day, ' . self::hitsOf($kind, 'station0_404_daily') . " AS hits FROM station0_404_daily WHERE day >= ? AND path IN ({$marks})",
            [array_key_first($index), ...array_values($paths)]);
        foreach ($rows as $r) {
            if (isset($index[$r['day']], $out[$r['path']])) {
                $out[$r['path']][$index[$r['day']]] = (int) $r['hits'];
            }
        }
        return $out;
    }

    /**
     * Referrers of each path, most hits first.
     *
     * @param list<string> $paths
     * @return array<string, list<array{referrer: string, internal: bool, hits: int, last_seen: string}>>
     */
    public function referrers(array $paths): array
    {
        if ($paths === []) {
            return [];
        }
        $marks = implode(',', array_fill(0, count($paths), '?'));
        $rows = $this->rows("SELECT path, referrer, internal, hits, last_seen FROM station0_404_refs
            WHERE path IN ({$marks}) ORDER BY internal DESC, hits DESC, last_seen DESC", array_values($paths));
        $out = [];
        foreach ($rows as $r) {
            $out[$r['path']][] = ['referrer' => $r['referrer'], 'internal' => (bool) $r['internal'],
                'hits' => (int) $r['hits'], 'last_seen' => $r['last_seen']];
        }
        return $out;
    }

    /**
     * Paths in the log (not ignored) linked from the site itself, of those
     * the kind asked for. Referrers are stored without a kind.
     */
    public function internalCount(string $kind = MissKind::ALL): int
    {
        return (int) $this->rows('SELECT COUNT(DISTINCT r.path) FROM station0_404_refs r
            JOIN station0_404 l ON l.path = r.path WHERE r.internal = 1 AND l.ignored = 0 AND ' . self::hitsOf($kind, 'l') . ' > 0', [], PDO::FETCH_COLUMN)[0];
    }

    /**
     * Folders many misses share (`/old-shop` for 40 paths under it): one
     * `{path*}` rule could answer them all. A folder is left out when a
     * sub-folder covers the same paths (the narrower rule is safer).
     *
     * @return list<array{prefix: string, paths: int, hits: int, examples: list<string>}>
     */
    public function clusters(int $minPaths = 3, int $limit = 5, string $kind = MissKind::ALL): array
    {
        $groups = [];
        $hits = self::hitsOf($kind, 'station0_404');
        $rows = $this->rows("SELECT path, {$hits} AS hits FROM station0_404 WHERE ignored = 0 AND {$hits} > 0 ORDER BY {$hits} DESC");
        foreach ($rows as $r) {
            $segments = explode('/', trim((string) $r['path'], '/'));
            $prefix = '';
            // Every ancestor folder, not the path itself.
            for ($i = 0; $i < count($segments) - 1; $i++) {
                $prefix .= '/' . $segments[$i];
                $g = &$groups[$prefix];
                $g ??= ['prefix' => $prefix, 'paths' => 0, 'hits' => 0, 'examples' => []];
                $g['paths']++;
                $g['hits'] += (int) $r['hits'];
                if (count($g['examples']) < 3) {
                    $g['examples'][] = (string) $r['path'];
                }
                unset($g);
            }
        }
        $groups = array_filter($groups, fn (array $g) => $g['paths'] >= $minPaths);
        foreach ($groups as $prefix => $g) {
            $parent = substr($prefix, 0, (int) strrpos($prefix, '/'));
            if ($parent !== '' && isset($groups[$parent]) && $groups[$parent]['paths'] === $g['paths']) {
                $groups[$parent]['drop'] = true;
            }
        }
        $groups = array_values(array_filter($groups, fn (array $g) => empty($g['drop'])));
        usort($groups, fn (array $a, array $b) => [$b['hits'], $b['paths']] <=> [$a['hits'], $a['paths']]);
        return array_slice($groups, 0, $limit);
    }

    public function hit(string $ruleId): void
    {
        $this->write(function () use ($ruleId): void {
            $this->pdo()->prepare('INSERT INTO station0_redirect_hits (rule, hits, last_hit) VALUES (?, 1, ?)
                ON CONFLICT(rule) DO UPDATE SET hits = hits + 1, last_hit = excluded.last_hit')
                ->execute([$ruleId, date('c')]);
        });
        $this->maybeCheck();
    }

    /** @return array<string, array{hits: int, last_hit: ?string}> rule id ⇒ counter */
    public function hits(): array
    {
        $out = [];
        try {
            $rows = $this->rows('SELECT rule, hits, last_hit FROM station0_redirect_hits');
        } catch (Throwable $e) {
            if (!Sqlite::isCorrupt($e)) {
                throw $e;
            }
            $rows = [];   // damaged and not repaired yet: the list of rules must open all the same
        }
        foreach ($rows as $r) {
            $out[$r['rule']] = ['hits' => (int) $r['hits'], 'last_hit' => $r['last_hit']];
        }
        return $out;
    }
}
