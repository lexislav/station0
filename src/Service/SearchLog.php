<?php

declare(strict_types=1);

namespace Station0\Service;

use Closure;
use PDO;
use Psr\Log\LoggerInterface;
use Station0\Support\Sqlite;
use Station0\Support\SqliteOnHold;
use Station0\Support\SqliteRepair;
use Throwable;

/**
 * What visitors search for on the site (`search()` in Twig, opt-in with
 * `'search' => ['log' => true]`): one counter row per normalized query,
 * language and day in `station0_search_log`, with the result count of the
 * latest search. No IP, no visitor, no time of day — just the words.
 *
 * Bounded like the redirects 404 log: rows older than `keepDays` and rows
 * above `cap` are pruned on roughly every 50th write.
 *
 * Stored in its own file (`writable/search-log.sqlite`, WAL) so a burst of
 * searches never holds the main database's write lock (sign-ins, rate
 * limits). Counting is best effort: the database is busy for more than
 * `BUSY_MS`, or any other error ⇒ the search is not counted, logged once
 * per instance, and the page renders as usual. Rows of the table in the
 * main database (≤ 0.23) are moved over when the file is created.
 *
 * A damaged file is repaired (Support\SqliteRepair); when a rebuild of its
 * indexes does not help, the readable rows move to a new file and the
 * damaged one is kept. A search on the site only notes the damage: the
 * repair, and the count of that search, run after the response ($defer).
 */
final class SearchLog
{
    public const MAX_QUERY = 100;
    public const PERIODS   = [7, 30, 90, 365];
    public const FILE      = 'search-log.sqlite';
    /** How long a write waits for a lock before the search goes uncounted. */
    public const BUSY_MS   = 250;

    private const SCHEMA = <<<'SQL'
        CREATE TABLE IF NOT EXISTS station0_search_log (
            query   TEXT    NOT NULL,
            lang    TEXT    NOT NULL DEFAULT '',
            day     TEXT    NOT NULL,
            hits    INTEGER NOT NULL DEFAULT 1,
            results INTEGER NOT NULL DEFAULT 0,
            PRIMARY KEY (query, lang, day)
        );
        CREATE INDEX IF NOT EXISTS station0_search_log_day ON station0_search_log (day);
        SQL;

    /** Queries already counted by this instance (one request): query|lang. */
    private array $seen = [];

    private ?PDO $pdo = null;
    /** Sqlite::identity() of the file before it was opened. */
    private ?int $identity = null;
    private ?SqliteRepair $repair = null;
    private bool $warned = false;

    /**
     * @param PDO|string $db the database, or the file to open on first use
     * @param Closure(): PDO|null $legacy the main database, read once when
     *        the file is created (rows of an older version's table move over)
     */
    public function __construct(
        private readonly PDO|string $db,
        private readonly int $keepDays = 365,
        private readonly int $cap = 20000,
        private readonly ?Closure $legacy = null,
        private readonly ?LoggerInterface $logger = null,
        /** Sqlite::options() of the site config (journal mode, lock wait). */
        private readonly array $sqlite = [],
        /** @var ?Closure(callable): void runs a job after the response; null = at once */
        private readonly ?Closure $defer = null,
    ) {
        if ($db instanceof PDO) {
            $db->exec(self::SCHEMA);
            $this->pdo = $db;
        }
    }

    /** The database; a file is opened (and created) on first use. */
    public function pdo(): PDO
    {
        if ($this->pdo !== null) {
            return $this->pdo;
        }
        $file  = (string) $this->db;
        $fresh = !is_file($file) || filesize($file) === 0;
        $this->identity = Sqlite::identity($file);
        $pdo = Sqlite::open($file, $this->sqlite, self::BUSY_MS);
        $pdo->exec(self::SCHEMA);
        $this->pdo = $pdo;
        if ($fresh && $this->legacy !== null) {
            $this->import();
        }
        return $pdo;
    }

    /** Move the rows of the table in the main database (≤ 0.23) here, then drop it there. */
    private function import(): void
    {
        try {
            $old = ($this->legacy)();
            $has = $old->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'station0_search_log'")->fetchColumn();
            if ($has === false) {
                return;
            }
            $rows = $old->query('SELECT query, lang, day, hits, results FROM station0_search_log')->fetchAll(PDO::FETCH_NUM);
            $this->pdo->beginTransaction();
            $ins = $this->pdo->prepare('INSERT OR IGNORE INTO station0_search_log (query, lang, day, hits, results) VALUES (?, ?, ?, ?, ?)');
            foreach ($rows as $row) {
                $ins->execute($row);
            }
            $this->pdo->commit();
            $old->exec('DROP TABLE station0_search_log');
        } catch (Throwable $e) {
            Sqlite::rollBack($this->pdo);
            $this->warn('import', $e);
        }
    }

    /** Lower-case, control characters and repeated whitespace removed, max 100 characters. */
    public static function normalize(string $query): string
    {
        $q = (string) preg_replace('/[\p{C}\s]+/u', ' ', $query);
        $q = mb_strtolower(trim($q));
        return trim(mb_substr($q, 0, self::MAX_QUERY));
    }

    /**
     * Count one search. The same query + language is counted once per
     * instance (a template calling search() twice, or for several kinds).
     * Never throws: false when the search was not counted.
     */
    public function record(string $query, string $lang, int $results): bool
    {
        $query = self::normalize($query);
        if ($query === '' || isset($this->seen[$query . '|' . $lang])) {
            return false;
        }
        $this->seen[$query . '|' . $lang] = true;
        try {
            $this->write($query, $lang, $results);
        } catch (Throwable $e) {
            $due = $e instanceof SqliteOnHold && SqliteRepair::onHold((string) $this->db) === SqliteRepair::HOLD_DUE;
            if ($e instanceof SqliteOnHold && !$due) {
                return false;   // being repaired: has a log line of its own
            }
            if (!$due && (!is_string($this->db) || !Sqlite::isCorrupt($e))) {
                $this->warn('write', $e);
                return false;
            }
            $this->pdo = null;
            $this->later(fn () => $this->guard(fn () => $this->write($query, $lang, $results)));
            return false;
        }
        if (random_int(1, 50) === 1) {
            try {
                $this->prune();
            } catch (Throwable $e) {
                $this->warn('prune', $e);
            }
            if (is_string($this->db) && $this->repairer()->due()) {
                $this->later(fn () => $this->checkDaily());
            }
        }
        return true;
    }

    /** After the response (or at once without $defer); a failure is a warning. */
    private function later(Closure $job): void
    {
        $job = function () use ($job): void {
            try {
                $job();
            } catch (SqliteOnHold) {
                // Being repaired by another request.
            } catch (Throwable $e) {
                $this->warn('write', $e);
            }
        };
        $this->defer !== null ? ($this->defer)($job) : $job();
    }

    /** Look for damage that no error has shown yet (at most once a day), and repair it. */
    public function checkDaily(): ?string
    {
        return is_string($this->db) && $this->repairer()->check() ? $this->repairer()->run(...$this->release()) : null;
    }

    /**
     * Run $work; a damaged file it meets is repaired and $work runs once more.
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
        return $this->repair ??= new SqliteRepair((string) $this->db, $this->sqlite, $this->logger, 'Search log',
            rebuild: static function (?PDO $old, PDO $new): string {
                $new->exec(self::SCHEMA);
                return SqliteRepair::salvage($old, $new, ['station0_search_log']);
            });
    }

    /** Close the connection. */
    private function release(): array
    {
        $handle = SqliteRepair::handle($this->pdo, $this->identity);
        $this->pdo = null;
        return $handle;
    }

    private function write(string $query, string $lang, int $results): void
    {
        if (is_string($this->db)) {
            SqliteRepair::assertWritable($this->db);
        }
        $this->pdo()->prepare('INSERT INTO station0_search_log (query, lang, day, hits, results) VALUES (:q, :l, :d, 1, :r)
            ON CONFLICT (query, lang, day) DO UPDATE SET hits = hits + 1, results = excluded.results')
            ->execute([':q' => $query, ':l' => $lang, ':d' => date('Y-m-d'), ':r' => max(0, $results)]);
    }

    /** One warning per instance (a busy database would repeat it for every query). */
    private function warn(string $what, Throwable $e): void
    {
        if (!$this->warned) {
            $this->warned = true;
            $this->logger?->warning('Search log ' . $what . ' skipped: ' . $e->getMessage());
        }
    }

    /** Drop rows older than keepDays, then the oldest rows above the cap. */
    public function prune(): int
    {
        $stmt = $this->pdo()->prepare('DELETE FROM station0_search_log WHERE day < ?');
        $stmt->execute([date('Y-m-d', strtotime('-' . max(1, $this->keepDays) . ' days'))]);
        $n = $stmt->rowCount();
        return $n + (int) $this->pdo()->exec('DELETE FROM station0_search_log WHERE rowid NOT IN (
            SELECT rowid FROM station0_search_log ORDER BY day DESC, hits DESC LIMIT ' . max(1, $this->cap) . ')');
    }

    /**
     * Queries of the last `$days` days (today included), most searched
     * first. `results` = what the latest search of the query found;
     * `$none` = only queries whose latest search found nothing.
     *
     * @return array{entries: list<array{query: string, lang: string, hits: int, days: int, results: int, last: string}>,
     *               total: int, searches: int, queries: int, empty: int}
     */
    public function report(int $days = 30, bool $none = false, int $limit = 100, int $offset = 0): array
    {
        return $this->guard(fn (): array => $this->read($days, $none, $limit, $offset));
    }

    private function read(int $days, bool $none, int $limit, int $offset): array
    {
        $since = date('Y-m-d', strtotime('-' . max(0, $days - 1) . ' days'));
        $base  = 'SELECT query, lang, SUM(hits) AS hits, COUNT(*) AS days, MAX(day) AS last,
                (SELECT results FROM station0_search_log l2 WHERE l2.query = l.query AND l2.lang = l.lang
                 ORDER BY day DESC LIMIT 1) AS results
            FROM station0_search_log l WHERE day >= :s GROUP BY query, lang';

        $stats = $this->pdo()->prepare('SELECT COUNT(*) AS queries, COALESCE(SUM(hits), 0) AS searches,
                COALESCE(SUM(results = 0), 0) AS empty FROM (' . $base . ')');
        $stats->execute([':s' => $since]);
        $s = $stats->fetch(PDO::FETCH_ASSOC) ?: ['queries' => 0, 'searches' => 0, 'empty' => 0];

        $where = $none ? ' WHERE results = 0' : '';
        $stmt  = $this->pdo()->prepare('SELECT * FROM (' . $base . ')' . $where
            . ' ORDER BY hits DESC, last DESC, query LIMIT ' . max(1, $limit) . ' OFFSET ' . max(0, $offset));
        $stmt->execute([':s' => $since]);
        $entries = array_map(static fn (array $r): array => [
            'query'   => (string) $r['query'],
            'lang'    => (string) $r['lang'],
            'hits'    => (int) $r['hits'],
            'days'    => (int) $r['days'],
            'results' => (int) $r['results'],
            'last'    => (string) $r['last'],
        ], $stmt->fetchAll(PDO::FETCH_ASSOC));

        return [
            'entries'  => $entries,
            'total'    => $none ? (int) $s['empty'] : (int) $s['queries'],
            'searches' => (int) $s['searches'],
            'queries'  => (int) $s['queries'],
            'empty'    => (int) $s['empty'],
        ];
    }

    /** @throws SqliteOnHold the file is being repaired, nothing was deleted */
    public function clear(): void
    {
        $this->guard(function (): void {
            if (is_string($this->db)) {
                SqliteRepair::assertWritable($this->db);
            }
            $this->pdo()->exec('DELETE FROM station0_search_log');
        });
        $this->seen = [];
    }
}
