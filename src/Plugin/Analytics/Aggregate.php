<?php

declare(strict_types=1);

namespace Station0\Plugin\Analytics;

use PDO;

/**
 * Aggregates over raw `hits` rows matching a WHERE (day range + filters).
 * Used for a day's rollup and for reports over raw data (today, filters).
 *
 * - visitors = sum of daily unique visitor hashes (hashes are per day);
 * - visits   = distinct (visitor, vstart);
 * - bounces  = visits with one page view in total (the whole visit, even
 *   when a filter shows only part of it);
 * - exit     = the last hit of its visit.
 *
 * $where is a list of SQL conditions on `hits` columns with `?` params —
 * built by Report from a fixed column list, never from input.
 */
final class Aggregate
{
    public function __construct(private readonly PDO $pdo) {}

    /**
     * @param list<string> $where
     * @return array{pageviews: int, visitors: int, visits: int, bounces: int, engaged: int, engaged_n: int}
     */
    public function totals(array $where, array $params, string $from, string $to): array
    {
        $sql = $this->with($where) . '
            SELECT
              (SELECT COUNT(*) FROM f) AS pageviews,
              (SELECT COUNT(*) FROM (SELECT DISTINCT day, visitor FROM f)) AS visitors,
              (SELECT COUNT(*) FROM (SELECT DISTINCT visitor, vstart FROM f)) AS visits,
              (SELECT COUNT(*) FROM (SELECT DISTINCT f.visitor, f.vstart FROM f
                 JOIN visits vis ON vis.visitor = f.visitor AND vis.vstart = f.vstart WHERE vis.n = 1)) AS bounces,
              (SELECT COALESCE(SUM(engaged), 0) FROM f WHERE engaged > 0) AS engaged,
              (SELECT COUNT(*) FROM f WHERE engaged > 0) AS engaged_n';
        $st = $this->pdo->prepare($sql);
        $st->execute($params);
        return array_map('intval', $st->fetch(PDO::FETCH_ASSOC) ?: []) + [
            'pageviews' => 0, 'visitors' => 0, 'visits' => 0, 'bounces' => 0, 'engaged' => 0, 'engaged_n' => 0,
        ];
    }

    /**
     * Rows of one dimension, most visitors first.
     *
     * @param list<string> $where
     * @return list<array{value: string, visitors: int, visits: int, pageviews: int, bounces: int}>
     */
    public function dimension(string $dim, array $where, array $params, string $from, string $to, int $limit = 100): array
    {
        $column = Store::DIMS[$dim] ?? null;
        if ($column === null) {
            return [];
        }
        $cond = match ($dim) {
            'entry' => 'f.entry = 1',
            'exit'  => 'f.id = vis.last',
            'page', 'channel' => '1',
            default => "f.{$column} <> ''",
        };
        $sql = $this->with($where) . "
            SELECT f.{$column} AS value,
              COUNT(DISTINCT f.day || f.visitor) AS visitors,
              COUNT(DISTINCT f.visitor || ':' || f.vstart) AS visits,
              COUNT(*) AS pageviews,
              COUNT(DISTINCT CASE WHEN vis.n = 1 THEN f.visitor || ':' || f.vstart END) AS bounces
            FROM f JOIN visits vis ON vis.visitor = f.visitor AND vis.vstart = f.vstart
            WHERE {$cond}
            GROUP BY f.{$column}
            ORDER BY visitors DESC, pageviews DESC, value
            LIMIT " . max(1, $limit);
        $st = $this->pdo->prepare($sql);
        $st->execute($params);
        return array_map(fn (array $r) => [
            'value' => (string) $r['value'], 'visitors' => (int) $r['visitors'], 'visits' => (int) $r['visits'],
            'pageviews' => (int) $r['pageviews'], 'bounces' => (int) $r['bounces'],
        ], $st->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Page views, visitors, visits and bounces per bucket: `day` (Y-m-d)
     * or `hour` (0–23, site timezone).
     *
     * @param list<string> $where
     * @return array<string, array{pageviews: int, visitors: int, visits: int, bounces: int}>
     */
    public function series(array $where, array $params, string $bucket = 'day'): array
    {
        $key = $bucket === 'hour'
            ? 'CAST(((h.ts + ' . (int) date('Z') . ') % 86400) / 3600 AS INTEGER)'
            : 'h.day';
        // A visit is counted in each bucket it has a hit in; a bounce (one
        // hit) lies in exactly one.
        $st = $this->pdo->prepare('SELECT ' . $key . ' AS k, COUNT(*) AS pv, COUNT(DISTINCT h.day || h.visitor) AS v,
              COUNT(DISTINCT h.visitor || \'|\' || h.vstart) AS vs,
              COUNT(DISTINCT CASE WHEN vis.n = 1 THEN h.visitor || \'|\' || h.vstart END) AS b
            FROM (SELECT ts, day, visitor, vstart FROM hits WHERE ' . $this->cond($where) . ') h
            LEFT JOIN visits vis ON vis.visitor = h.visitor AND vis.vstart = h.vstart GROUP BY k');
        $st->execute($params);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(string) $r['k']] = ['pageviews' => (int) $r['pv'], 'visitors' => (int) $r['v'],
                'visits' => (int) $r['vs'], 'bounces' => (int) $r['b']];
        }
        return $out;
    }

    /** Distinct visitors with a hit since $since (unix time). */
    public function realtime(int $since): int
    {
        $st = $this->pdo->prepare('SELECT COUNT(DISTINCT visitor) FROM hits WHERE ts >= ?');
        $st->execute([$since]);
        return (int) $st->fetchColumn();
    }

    private function with(array $where): string
    {
        return 'WITH f AS MATERIALIZED (SELECT * FROM hits WHERE ' . $this->cond($where) . ')';
    }

    private function cond(array $where): string
    {
        return $where === [] ? '1' : '(' . implode(') AND (', $where) . ')';
    }
}
