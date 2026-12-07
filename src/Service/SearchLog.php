<?php

declare(strict_types=1);

namespace Station0\Service;

use PDO;

/**
 * What visitors search for on the site (`search()` in Twig, opt-in with
 * `'search' => ['log' => true]`): one counter row per normalized query,
 * language and day in `station0_search_log`, with the result count of the
 * latest search. No IP, no visitor, no time of day — just the words.
 *
 * Bounded like the redirects 404 log: rows older than `keepDays` and rows
 * above `cap` are pruned on roughly every 50th write.
 */
final class SearchLog
{
    public const MAX_QUERY = 100;
    public const PERIODS   = [7, 30, 90, 365];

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

    public function __construct(
        private readonly PDO $pdo,
        private readonly int $keepDays = 365,
        private readonly int $cap = 20000,
    ) {
        $this->pdo->exec(self::SCHEMA);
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
     */
    public function record(string $query, string $lang, int $results): bool
    {
        $query = self::normalize($query);
        if ($query === '' || isset($this->seen[$query . '|' . $lang])) {
            return false;
        }
        $this->seen[$query . '|' . $lang] = true;
        $this->pdo->prepare('INSERT INTO station0_search_log (query, lang, day, hits, results) VALUES (:q, :l, :d, 1, :r)
            ON CONFLICT (query, lang, day) DO UPDATE SET hits = hits + 1, results = excluded.results')
            ->execute([':q' => $query, ':l' => $lang, ':d' => date('Y-m-d'), ':r' => max(0, $results)]);
        if (random_int(1, 50) === 1) {
            $this->prune();
        }
        return true;
    }

    /** Drop rows older than keepDays, then the oldest rows above the cap. */
    public function prune(): int
    {
        $stmt = $this->pdo->prepare('DELETE FROM station0_search_log WHERE day < ?');
        $stmt->execute([date('Y-m-d', strtotime('-' . max(1, $this->keepDays) . ' days'))]);
        $n = $stmt->rowCount();
        return $n + (int) $this->pdo->exec('DELETE FROM station0_search_log WHERE rowid NOT IN (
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
        $since = date('Y-m-d', strtotime('-' . max(0, $days - 1) . ' days'));
        $base  = 'SELECT query, lang, SUM(hits) AS hits, COUNT(*) AS days, MAX(day) AS last,
                (SELECT results FROM station0_search_log l2 WHERE l2.query = l.query AND l2.lang = l.lang
                 ORDER BY day DESC LIMIT 1) AS results
            FROM station0_search_log l WHERE day >= :s GROUP BY query, lang';

        $stats = $this->pdo->prepare('SELECT COUNT(*) AS queries, COALESCE(SUM(hits), 0) AS searches,
                COALESCE(SUM(results = 0), 0) AS empty FROM (' . $base . ')');
        $stats->execute([':s' => $since]);
        $s = $stats->fetch(PDO::FETCH_ASSOC) ?: ['queries' => 0, 'searches' => 0, 'empty' => 0];

        $where = $none ? ' WHERE results = 0' : '';
        $stmt  = $this->pdo->prepare('SELECT * FROM (' . $base . ')' . $where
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

    public function clear(): void
    {
        $this->pdo->exec('DELETE FROM station0_search_log');
        $this->seen = [];
    }
}
