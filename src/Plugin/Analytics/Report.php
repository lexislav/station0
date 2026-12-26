<?php

declare(strict_types=1);

namespace Station0\Plugin\Analytics;

use PDO;

/**
 * The numbers behind the Traffic page, the widget and the page panel.
 *
 * Without filters a period is read from the rollups (`daily`,
 * `daily_dim`) plus raw hits of days not rolled up yet (today). With a
 * filter (`page=/about`, `source=google.com` …) it is read from raw hits
 * only, which reach back `rawDays`; `coverage` then says from which day.
 *
 * `scoped('h')` / `confirmed()` = the same over views a browser confirmed
 * (`human = 1`: the beacon ran), from `daily_h` / `daily_dim_h`;
 * `scoped('b')` = without probable bots (`bot = 0`, Bots), from `daily_b`
 * / `daily_dim_b`. Days rolled up before a split existed count every view
 * (`unsplitBefore()` says so).
 */
final class Report
{
    /** Filter keys ⇒ `hits` column. */
    public const FILTERS = [
        'page' => 'path', 'source' => 'source', 'channel' => 'channel',
        'utm_source' => 'utm_source', 'utm_medium' => 'utm_medium', 'utm_campaign' => 'utm_campaign',
        'device' => 'device', 'browser' => 'browser', 'os' => 'os', 'country' => 'country', 'lang' => 'lang',
    ];

    /** Dimension ⇒ the filter a click on its row sets. */
    public const FILTER_OF = [
        'page' => 'page', 'entry' => 'page', 'exit' => 'page', 'source' => 'source', 'channel' => 'channel',
        'utm_source' => 'utm_source', 'utm_medium' => 'utm_medium', 'utm_campaign' => 'utm_campaign',
        'device' => 'device', 'browser' => 'browser', 'os' => 'os', 'country' => 'country', 'lang' => 'lang',
    ];

    public const PERIODS = ['today', '7d', '30d', '90d', '12m'];

    /** Report scopes: every view, confirmed views (`human = 1`), views without probable bots (`bot = 0`). */
    public const SCOPES = ['' => null, 'h' => 'human = 1', 'b' => 'bot = 0'];

    private string $scope = '';

    public function __construct(private readonly Store $store) {}

    /** This report over `$scope` ('' every view, 'h' confirmed, 'b' without probable bots). */
    public function scoped(string $scope): self
    {
        $scope = array_key_exists($scope, self::SCOPES) ? $scope : '';
        if ($scope === $this->scope) {
            return $this;
        }
        $copy = clone $this;
        $copy->scope = $scope;
        return $copy;
    }

    /** This report over confirmed views only. */
    public function confirmed(bool $on = true): self
    {
        return $this->scoped($on ? 'h' : '');
    }

    public function isConfirmed(): bool
    {
        return $this->scope === 'h';
    }

    public function scope(): string
    {
        return $this->scope;
    }

    /** The scope's raw-hit condition, or null for every view. */
    private function scopeCond(): ?string
    {
        if ($this->scope === 'b') {
            $this->store->markBotsToday();   // today's hits have no rollup to flag them yet
        }
        return self::SCOPES[$this->scope];
    }

    /** The daily totals table of this scope (SQL): its split rollup, unsplit (older) days as they are. */
    private function daily(): string
    {
        return $this->scope === ''
            ? 'daily'
            : "(SELECT * FROM daily_{$this->scope} UNION ALL SELECT * FROM daily WHERE day NOT IN (SELECT day FROM daily_{$this->scope}))";
    }

    private function dailyDim(): string
    {
        return $this->scope === ''
            ? 'daily_dim'
            : "(SELECT * FROM daily_dim_{$this->scope} UNION ALL SELECT * FROM daily_dim WHERE day NOT IN (SELECT day FROM daily_{$this->scope}))";
    }

    /**
     * Split scopes: the first day split, when the range has days rolled up
     * before the split (they count every view); else null.
     */
    public function unsplitBefore(string $from, string $to): ?string
    {
        if ($this->scope === '') {
            return null;
        }
        $pdo = $this->store->pdo();
        $st = $pdo->prepare("SELECT 1 FROM daily WHERE day BETWEEN ? AND ? AND day NOT IN (SELECT day FROM daily_{$this->scope}) LIMIT 1");
        $st->execute([$from, $to]);
        if ($st->fetchColumn() === false) {
            return null;
        }
        $first = $pdo->query("SELECT MIN(day) FROM daily_{$this->scope}")->fetchColumn();
        return is_string($first) && $first !== '' ? $first : $this->store->today();
    }

    /** Longest custom period, in days (3 years). */
    public const MAX_DAYS = 1096;

    /**
     * A period by name (`today`, `7d`, `30d`, `90d`, `12m`, `custom` with
     * $from / $to as Y-m-d), ending today; plus the previous period of the
     * same length. A custom period is cut to the days the store keeps
     * (`retentionMonths`) and to MAX_DAYS, counted back from its end.
     *
     * @return array{period: string, from: string, to: string, days: int, bucket: string, prevFrom: string, prevTo: string}
     */
    public function range(string $period, string $from = '', string $to = ''): array
    {
        $today = $this->store->today();
        if ($period === 'custom' && self::isDay($from) && self::isDay($to)) {
            if ($from > $to) {
                [$from, $to] = [$to, $from];
            }
            // Only days that can hold data, and not more of them than a
            // report (per-day loops, two queries a day in the export) can take.
            $oldest = $this->store->oldestKeptDay();
            $to   = max(min($to, $today), $oldest);
            $from = max(min($from, $to), $oldest, self::shift($to, 1 - self::MAX_DAYS));
        } else {
            $period = in_array($period, self::PERIODS, true) ? $period : '30d';
            $to = $today;
            $from = match ($period) {
                'today' => $today,
                '7d'    => self::shift($today, -6),
                '90d'   => self::shift($today, -89),
                // This month and the 11 before it: 12 monthly bars.
                '12m'   => date('Y-m-01', strtotime(substr($today, 0, 7) . '-01 -11 months')),
                default => self::shift($today, -29),
            };
        }
        $days = (int) round((strtotime($to) - strtotime($from)) / 86400) + 1;
        return [
            'period' => $period, 'from' => $from, 'to' => $to, 'days' => $days,
            'bucket' => $days === 1 ? 'hour' : ($days > 120 ? 'month' : 'day'),
            'prevFrom' => self::shift($from, -$days), 'prevTo' => self::shift($from, -1),
        ];
    }

    /**
     * The whole report for a range and filters.
     *
     * @param array<string, string> $filters filter key ⇒ value (unknown keys ignored)
     */
    public function run(array $range, array $filters = [], array $dims = [], int $limit = 10): array
    {
        $filters = self::cleanFilters($filters);
        $dims = $dims === [] ? array_keys(Store::DIMS) : $dims;
        $totals = $this->totals($range['from'], $range['to'], $filters);
        $prev   = $this->totals($range['prevFrom'], $range['prevTo'], $filters);
        $series = $this->series($range, $filters);
        $out = [
            'range'    => $range,
            'filters'  => $filters,
            'totals'   => $totals,
            'previous' => $prev,
            'delta'    => self::deltas($totals, $prev),
            'series'   => $series,
            'dims'     => [],
            'coverage' => null,
            'comparable' => true,
        ];
        foreach ($dims as $dim) {
            $out['dims'][$dim] = $this->dimension($dim, $range['from'], $range['to'], $filters, $limit);
        }
        // Confirmed views against a period summarised before the split (it
        // counts every view): no comparison rather than a misleading drop.
        if ($this->unsplitBefore($range['prevFrom'], $range['prevTo']) !== null
            && $this->unsplitBefore($range['from'], $range['to']) === null) {
            $out['comparable'] = false;
        }
        if ($filters !== []) {
            // Raw hits pruned (rollups exist from before them) don't cover the
            // whole period: say so, and drop a comparison they can't support
            // rather than show a misleading +1900 %.
            $first = $this->store->firstRawDay() ?: Report::shift($range['to'], 1);
            if ($this->rolledBefore($range['from'], $first)) {
                $out['coverage'] = $first;
            }
            if ($this->rolledBefore($range['prevFrom'], $first)) {
                $out['comparable'] = false;
            }
        }
        if (!$out['comparable']) {
            $out['delta'] = array_map(fn () => null, $out['delta']);
            foreach ($out['series'] as &$point) {
                $point['prevPageviews'] = $point['prevVisitors'] = $point['prevViewsPerVisit'] = $point['prevBounceRate'] = null;
            }
            unset($point);
        }
        return $out;
    }

    /**
     * @return array{pageviews: int, visitors: int, visits: int, bounces: int, engaged: int, engaged_n: int,
     *               viewsPerVisit: float, bounceRate: ?float, engagedAvg: ?int}
     */
    public function totals(string $from, string $to, array $filters = []): array
    {
        $agg = new Aggregate($this->store->pdo());
        if ($filters !== []) {
            [$where, $params] = $this->where($from, $to, $filters);
            return self::derive($agg->totals($where, $params, $from, $to));
        }
        $st = $this->store->pdo()->prepare('SELECT COALESCE(SUM(visitors),0) visitors, COALESCE(SUM(visits),0) visits,
            COALESCE(SUM(pageviews),0) pageviews, COALESCE(SUM(bounces),0) bounces,
            COALESCE(SUM(engaged),0) engaged, COALESCE(SUM(engaged_n),0) engaged_n FROM ' . $this->daily() . ' d WHERE day BETWEEN ? AND ?');
        $st->execute([$from, $to]);
        $sum = array_map('intval', $st->fetch(PDO::FETCH_ASSOC));
        [$where, $params] = $this->unrolled($from, $to);
        foreach ($agg->totals($where, $params, $from, $to) as $k => $v) {
            $sum[$k] += $v;
        }
        return self::derive($sum);
    }

    /** @return list<array{value: string, visitors: int, visits: int, pageviews: int, bounces: int}> */
    public function dimension(string $dim, string $from, string $to, array $filters = [], int $limit = 10): array
    {
        $agg = new Aggregate($this->store->pdo());
        if ($filters !== []) {
            [$where, $params] = $this->where($from, $to, $filters);
            return $agg->dimension($dim, $where, $params, $from, $to, $limit);
        }
        $st = $this->store->pdo()->prepare('SELECT value, SUM(visitors) visitors, SUM(visits) visits,
            SUM(pageviews) pageviews, SUM(bounces) bounces FROM ' . $this->dailyDim() . ' d
            WHERE dim = ? AND day BETWEEN ? AND ? GROUP BY value');
        $st->execute([$dim, $from, $to]);
        $rows = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $rows[(string) $r['value']] = array_map('intval', $r) + ['value' => (string) $r['value']];
            $rows[(string) $r['value']]['value'] = (string) $r['value'];
        }
        [$where, $params] = $this->unrolled($from, $to);
        foreach ($agg->dimension($dim, $where, $params, $from, $to, Store::ROLLUP_LIMIT) as $r) {
            if (!isset($rows[$r['value']])) {
                $rows[$r['value']] = $r;
                continue;
            }
            foreach (['visitors', 'visits', 'pageviews', 'bounces'] as $k) {
                $rows[$r['value']][$k] += $r[$k];
            }
        }
        $rows = array_values($rows);
        usort($rows, fn (array $a, array $b) => [$b['visitors'], $b['pageviews'], $a['value']] <=> [$a['visitors'], $a['pageviews'], $b['value']]);
        return array_slice($rows, 0, $limit);
    }

    /**
     * Points of the chart: per hour (one day), per day, or per month (long
     * periods), with the previous period's values aligned by position.
     * `viewsPerVisit` / `bounceRate` are null for a bucket without visits.
     *
     * @return list<array{key: string, pageviews: int, visitors: int, visits: int, bounces: int,
     *               viewsPerVisit: ?float, bounceRate: ?float, prevPageviews: ?int, prevVisitors: ?int,
     *               prevViewsPerVisit: ?float, prevBounceRate: ?float}>
     */
    public function series(array $range, array $filters = []): array
    {
        $cur  = $this->bucketed($range['from'], $range['to'], $range['bucket'], $filters);
        $prev = $this->bucketed($range['prevFrom'], $range['prevTo'], $range['bucket'], $filters);
        $prevList = array_values($prev);
        $out = [];
        $i = 0;
        foreach ($cur as $key => $v) {
            $p = $prevList[$i++] ?? self::EMPTY_BUCKET;
            [$perVisit, $bounce] = self::rates($v);
            [$prevPerVisit, $prevBounce] = self::rates($p);
            $out[] = ['key' => (string) $key] + $v + ['viewsPerVisit' => $perVisit, 'bounceRate' => $bounce,
                'prevPageviews' => $p['pageviews'], 'prevVisitors' => $p['visitors'],
                'prevViewsPerVisit' => $prevPerVisit, 'prevBounceRate' => $prevBounce];
        }
        return $out;
    }

    private const EMPTY_BUCKET = ['pageviews' => 0, 'visitors' => 0, 'visits' => 0, 'bounces' => 0];

    /** @return array{0: ?float, 1: ?float} views per visit, bounce rate (%) of a bucket; null without visits */
    private static function rates(array $b): array
    {
        return $b['visits'] > 0
            ? [round($b['pageviews'] / $b['visits'], 2), round(100 * $b['bounces'] / $b['visits'], 1)]
            : [null, null];
    }

    /** @return array<string, array{pageviews: int, visitors: int, visits: int, bounces: int}> every bucket of the range, zeros included */
    private function bucketed(string $from, string $to, string $bucket, array $filters): array
    {
        $agg = new Aggregate($this->store->pdo());
        $out = [];
        if ($bucket === 'hour') {
            for ($h = 0; $h < 24; $h++) {
                $out[(string) $h] = self::EMPTY_BUCKET;
            }
            [$where, $params] = $this->where($from, $to, $filters);
            foreach ($agg->series($where, $params, 'hour') as $h => $v) {
                $out[(string) $h] = $v;
            }
            return $out;
        }
        for ($d = $from; $d <= $to; $d = self::shift($d, 1)) {
            $out[$d] = self::EMPTY_BUCKET;
        }
        if ($filters === []) {
            $st = $this->store->pdo()->prepare('SELECT day, pageviews, visitors, visits, bounces FROM ' . $this->daily() . ' d WHERE day BETWEEN ? AND ?');
            $st->execute([$from, $to]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $out[(string) $r['day']] = ['pageviews' => (int) $r['pageviews'], 'visitors' => (int) $r['visitors'],
                    'visits' => (int) $r['visits'], 'bounces' => (int) $r['bounces']];
            }
            [$where, $params] = $this->unrolled($from, $to);
        } else {
            [$where, $params] = $this->where($from, $to, $filters);
        }
        foreach ($agg->series($where, $params, 'day') as $d => $v) {
            if (isset($out[$d])) {
                foreach (self::EMPTY_BUCKET as $k => $_) {
                    $out[$d][$k] += $v[$k];
                }
            }
        }
        if ($bucket !== 'month') {
            return $out;
        }
        $months = [];
        foreach ($out as $d => $v) {
            $m = substr($d, 0, 7);
            $months[$m] ??= self::EMPTY_BUCKET;
            foreach (self::EMPTY_BUCKET as $k => $_) {
                $months[$m][$k] += $v[$k];
            }
        }
        return $months;
    }

    /** Whether a day in [$from, $before) has a rollup — data from then exists, raw hits of it are gone. */
    private function rolledBefore(string $from, string $before): bool
    {
        $st = $this->store->pdo()->prepare('SELECT 1 FROM daily WHERE day >= ? AND day < ? LIMIT 1');
        $st->execute([$from, $before]);
        return $st->fetchColumn() !== false;
    }

    /** Visitors seen in the last $seconds (every view: a page just loaded may not be confirmed yet). */
    public function realtime(int $seconds = 300): int
    {
        return (new Aggregate($this->store->pdo()))->realtime($this->store->now() - $seconds);
    }

    /**
     * The "behind a proxy" warning: over the last 7 days, most counted hits
     * came with a forwarding header while their address was the connecting
     * one — every visitor then shares the proxy's address. Null when fine
     * or too few hits to tell.
     *
     * @return ?array{header: string, share: int, private: bool, hits: int}
     */
    public function proxyNotice(int $days = 7, int $minHits = 20): ?array
    {
        $c = $this->store->proxyCheck($days);
        if ($c['hits'] < $minHits || $c['forwarded'] === 0) {
            return null;
        }
        $share = $c['forwarded'] / $c['hits'];
        $private = $c['private'] / $c['hits'] >= 0.5;
        // A private connecting address + a forwarding header is a proxy for
        // sure; a public one could be visitors' own (corporate) proxies, so
        // only when nearly every hit has it.
        if (!($private || $share >= 0.8)) {
            return null;
        }
        return ['header' => $c['header'] !== '' ? $c['header'] : 'X-Forwarded-For',
            'share' => (int) round(100 * $share), 'private' => $private, 'hits' => $c['hits']];
    }

    /**
     * Page views of each page path over the last $days (badges): one query
     * on the rollups + today's raw hits.
     *
     * @return array<string, int>
     */
    public function pageViews(int $days = 30): array
    {
        $to = $this->store->today();
        $from = self::shift($to, -($days - 1));
        $out = [];
        $st = $this->store->pdo()->prepare('SELECT value, SUM(pageviews) n FROM ' . $this->dailyDim() . " d WHERE dim = 'page' AND day BETWEEN ? AND ? GROUP BY value");
        $st->execute([$from, $to]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(string) $r['value']] = (int) $r['n'];
        }
        $st = $this->store->pdo()->prepare('SELECT path, COUNT(*) n FROM hits WHERE day BETWEEN ? AND ?
            AND day NOT IN (SELECT day FROM daily)' . (($c = $this->scopeCond()) !== null ? ' AND ' . $c : '') . ' GROUP BY path');
        $st->execute([$from, $to]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(string) $r['path']] = ($out[(string) $r['path']] ?? 0) + (int) $r['n'];
        }
        return $out;
    }

    /**
     * Visitors and views of every page counted in the period.
     *
     * @param list<string> $under only pages below these paths; with $also empty too = every page
     * @param list<string> $also  and these paths with everything below them
     * @return array<string, array{visitors: int, pageviews: int}> path ⇒ …, unordered
     */
    public function pages(string $from, string $to, array $under = [], array $also = []): array
    {
        // `/blog/` … `/blog0`: "0" follows "/", so the index serves the range.
        $cond = static function (string $column) use ($under, $also): array {
            $sql = $params = [];
            foreach ([...$under, ...$also] as $i => $path) {
                $top   = rtrim($path, '/');
                $exact = $i >= count($under);
                $sql[] = "({$column} > ? AND {$column} < ?)" . ($exact ? " OR {$column} = ?" : '');
                array_push($params, $top . '/', $top . '0', ...($exact ? [$path] : []));
            }
            return [$sql === [] ? '1' : '(' . implode(' OR ', $sql) . ')', $params];
        };
        [$sql, $params] = $cond('value');
        $st = $this->store->pdo()->prepare('SELECT value, SUM(visitors) visitors, SUM(pageviews) pageviews FROM ' . $this->dailyDim() . "
            d WHERE dim = 'page' AND day BETWEEN ? AND ? AND {$sql} GROUP BY value");
        $st->execute([$from, $to, ...$params]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);

        [$where, $raw]  = $this->unrolled($from, $to);
        [$sql, $params] = $cond('path');
        array_push($rows, ...(new Aggregate($this->store->pdo()))->dimension('page', [...$where, $sql], [...$raw, ...$params], $from, $to, PHP_INT_MAX));
        $out = [];
        foreach ($rows as $r) {
            $path = (string) $r['value'];
            $out[$path] = ['visitors' => ($out[$path]['visitors'] ?? 0) + (int) $r['visitors'],
                'pageviews' => ($out[$path]['pageviews'] ?? 0) + (int) $r['pageviews']];
        }
        return $out;
    }

    /** Daily totals of every day in [from, to] (export). @return list<array<string, int|string>> */
    public function days(string $from, string $to): array
    {
        $out = [];
        for ($d = $from; $d <= $to; $d = self::shift($d, 1)) {
            $out[] = ['day' => $d] + $this->totals($d, $d);
        }
        return $out;
    }

    /** @return array{0: list<string>, 1: list<string>} raw hits of the range matching the filters */
    private function where(string $from, string $to, array $filters): array
    {
        $where = ['day BETWEEN ? AND ?'];
        $params = [$from, $to];
        if (($c = $this->scopeCond()) !== null) {
            $where[] = $c;
        }
        foreach ($filters as $key => $value) {
            $where[] = self::FILTERS[$key] . ' = ?';
            $params[] = $value;
        }
        return [$where, $params];
    }

    /** Raw hits of days in the range that have no rollup yet (today, a missed day). */
    private function unrolled(string $from, string $to): array
    {
        $where = ['day BETWEEN ? AND ?', 'day NOT IN (SELECT day FROM daily WHERE day BETWEEN ? AND ?)'];
        if (($c = $this->scopeCond()) !== null) {
            $where[] = $c;
        }
        return [$where, [$from, $to, $from, $to]];
    }

    /** @return array<string, string> only known keys with a non-empty string value */
    public static function cleanFilters(array $filters): array
    {
        $out = [];
        foreach (self::FILTERS as $key => $_) {
            if (isset($filters[$key]) && is_string($filters[$key]) && trim($filters[$key]) !== '') {
                $out[$key] = mb_substr(trim($filters[$key]), 0, 500);
            }
        }
        return $out;
    }

    private static function derive(array $t): array
    {
        $t['viewsPerVisit'] = $t['visits'] > 0 ? round($t['pageviews'] / $t['visits'], 2) : 0.0;
        $t['bounceRate']    = $t['visits'] > 0 ? round(100 * $t['bounces'] / $t['visits'], 1) : null;
        $t['engagedAvg']    = $t['engaged_n'] > 0 ? intdiv($t['engaged'], $t['engaged_n']) : null;
        return $t;
    }

    /**
     * Change per KPI: relative Δ % (null when the previous value is 0, no
     * base); the bounce rate, itself a percentage, in percentage points
     * (null when either period has no visits).
     */
    private static function deltas(array $cur, array $prev): array
    {
        $out = [];
        foreach (['visitors', 'visits', 'pageviews', 'viewsPerVisit', 'bounceRate', 'engagedAvg'] as $k) {
            if ($k === 'bounceRate') {
                $out[$k] = $cur[$k] !== null && $prev[$k] !== null ? round($cur[$k] - $prev[$k], 1) : null;
                continue;
            }
            $a = (float) ($cur[$k] ?? 0);
            $b = (float) ($prev[$k] ?? 0);
            $out[$k] = $b > 0 ? round(100 * ($a - $b) / $b, 1) : null;
        }
        return $out;
    }

    public static function isDay(string $s): bool
    {
        return (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $s) && strtotime($s) !== false;
    }

    public static function shift(string $day, int $days): string
    {
        return date('Y-m-d', strtotime($day . ' ' . ($days >= 0 ? '+' : '') . $days . ' days'));
    }
}
