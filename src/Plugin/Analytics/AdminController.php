<?php

declare(strict_types=1);

namespace Station0\Plugin\Analytics;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\Twig;
use Station0\Service\ContentRepository;
use Station0\Support\Charts;
use Station0\Support\Csv;
use Station0\Support\LocalFormat;
use Station0\Support\Sqlite;

/**
 * Admin "Traffic" page ({adminPath}/analytics) and its CSV export.
 *
 * Query: `period` (today | 7d | 30d | 90d | 12m | custom + `from` / `to`)
 * and filters (Report::FILTERS keys). Clicking a table row adds its filter.
 * The report leaves out probable bots unless `views=all` (Plugin::scopeOf():
 * `collect: both` = confirmed views, the script ran; else Bots' heuristics);
 * what it left out is one line above the figures.
 */
final class AdminController
{
    /** Tables on the page, in order: dimension ⇒ title key. */
    public const TABLES = [
        'page' => 'analytics_t_pages', 'entry' => 'analytics_t_entry', 'exit' => 'analytics_t_exit',
        'channel' => 'analytics_t_channels', 'source' => 'analytics_t_sources',
        'utm_campaign' => 'analytics_t_campaigns', 'utm_source' => 'analytics_t_utm_source', 'utm_medium' => 'analytics_t_utm_medium',
        'device' => 'analytics_t_devices', 'browser' => 'analytics_t_browsers', 'os' => 'analytics_t_os',
        'country' => 'analytics_t_countries', 'lang' => 'analytics_t_languages',
    ];

    /**
     * @param \Closure(string, array<string, string>=): string $t
     * @param \Closure(): list<array{url: string, label: string}> $links
     */
    public function __construct(
        private readonly Report $report,
        private readonly Twig $twig,
        private readonly ContentRepository $pages,
        private readonly string $adminPath,
        private readonly \Closure $t,
        private readonly \Closure $links,
        private readonly array $options = [],
        private readonly LocalFormat $format = new LocalFormat(),
        private readonly ?Store $store = null,
        /** @var ?\Closure(callable): void runs a job after the response */
        private readonly ?\Closure $defer = null,
    ) {}

    public function index(Request $request, Response $response): Response
    {
        try {
            return $this->traffic($request, $response);
        } catch (\Throwable $e) {
            if ($this->store === null || $this->defer === null || !Sqlite::isCorrupt($e)) {
                throw $e;
            }
            $why = $e->getMessage();
        }
        // The report met a damaged file: repaired once this page is out.
        ($this->defer)(fn (): string => $this->store->repair($why));
        return $this->twig->render($response->withHeader('Cache-Control', 'private, no-store'), '@analytics/damaged.twig', [
            'activeNav' => 'plugin-analytics',
            'health'    => $this->store->health(),
        ]);
    }

    private function traffic(Request $request, Response $response): Response
    {
        $q       = $request->getQueryParams();
        $range   = $this->rangeOf($q);
        $filters = Report::cleanFilters($q);
        $scope   = Plugin::scopeOf((string) ($this->options['collect'] ?? 'server'));
        $allViews = ($q['views'] ?? '') === 'all';
        $scoped  = $this->report->scoped($scope);
        $report  = $allViews ? $this->report->scoped('') : $scoped;
        $data    = $report->run($range, $filters, array_keys(self::TABLES), 10);
        $all  = $allViews ? $data['totals'] : $this->report->scoped('')->totals($range['from'], $range['to'], $filters);
        $kept = $allViews ? $scoped->totals($range['from'], $range['to'], $filters) : $data['totals'];
        $n = max(0, $all['pageviews'] - $kept['pageviews']);
        // Shown when something was left out (or to switch back), and always
        // with the beacon, where "confirmed only" changes what is counted.
        $unconfirmed = $n > 0 || $allViews || $scope === 'h' ? [
            'scope' => $scope, 'pageviews' => $n,
            'share' => $all['pageviews'] > 0 ? (int) round(100 * $n / $all['pageviews']) : 0,
        ] : null;
        $unsplit = $allViews ? null : $scoped->unsplitBefore($range['prevFrom'], $range['to']);

        $tables = [];
        foreach (self::TABLES as $dim => $title) {
            $rows = $data['dims'][$dim] ?? [];
            $max  = max(1, ...array_column($rows, 'visitors') ?: [0]);
            $tables[$dim] = [
                'dim'    => $dim,
                'title'  => $title,
                'filter' => Report::FILTER_OF[$dim],
                'rows'   => array_map(fn (array $r) => $r + [
                    'label' => $this->label($dim, $r['value']),
                    'edit'  => in_array($dim, ['page', 'entry', 'exit'], true) ? $this->editUrl($r['value']) : null,
                    'share' => round(100 * $r['visitors'] / $max, 1),
                ], $rows),
            ];
        }

        $metric = in_array($q['metric'] ?? null, self::METRICS, true) ? $q['metric'] : self::METRICS[0];
        $keep   = ($metric === self::METRICS[0] ? [] : ['metric' => $metric]) + ($allViews ? ['views' => 'all'] : []);
        $base   = ['period' => $range['period']] + ($range['period'] === 'custom' ? ['from' => $range['from'], 'to' => $range['to']] : []) + $keep;
        return $this->twig->render($response->withHeader('Cache-Control', 'private, no-store'), '@analytics/traffic.twig', [
            'activeNav' => 'plugin-analytics',
            'range'     => $range,
            'periods'   => Report::PERIODS,
            'base'      => $base,
            'filters'   => $filters,
            'filterLabels' => array_map(fn ($k, $v) => ['key' => $k, 'value' => $v, 'label' => $this->label($k === 'page' ? 'page' : $k, $v)],
                array_keys($filters), $filters),
            'totals'    => $data['totals'],
            'previous'  => $data['previous'],
            'delta'     => $data['delta'],
            'chart'     => $this->chart($data['series'], $range, $metric),
            'metric'    => $metric,
            'metrics'   => self::METRICS,
            'keep'      => $keep,
            'tables'    => $tables,
            'coverage'  => $data['coverage'],
            'comparable' => $data['comparable'],
            'now'       => $this->report->realtime(),
            'beacon'    => ($this->options['collect'] ?? 'server') !== 'server',
            'scope'     => $scope,
            'allViews'  => $allViews,
            'unconfirmed' => $unconfirmed,
            'unsplit'   => $unsplit,
            'proxy'     => $this->report->proxyNotice(),
            'health'    => $this->store?->health(),
            'links'     => ($this->links)(),
        ]);
    }

    /** CSV: the daily totals of the period (no filter) or every table of the filtered report. */
    public function export(Request $request, Response $response): Response
    {
        $q       = $request->getQueryParams();
        $range   = $this->rangeOf($q);
        $filters = Report::cleanFilters($q);
        $report  = $this->report->scoped(($q['views'] ?? '') === 'all' ? '' : Plugin::scopeOf((string) ($this->options['collect'] ?? 'server')));
        $rows    = $filters === [] && ($q['what'] ?? '') !== 'tables'
            ? self::dailyRows($report, $range)
            : self::tableRows($report->run($range, $filters, array_keys(self::TABLES), 1000)['dims']);
        return Csv::response($response, 'traffic-' . $range['from'] . '-' . $range['to'] . '.csv', $rows);
    }

    /** The daily totals of $range (Report::range()) as CSV rows — also `console analytics:export`. */
    public static function dailyRows(Report $report, array $range): iterable
    {
        yield ['day', 'visitors', 'visits', 'pageviews', 'bounces', 'engaged_ms_avg'];
        foreach ($report->days($range['from'], $range['to']) as $d) {
            yield [$d['day'], $d['visitors'], $d['visits'], $d['pageviews'], $d['bounces'], $d['engagedAvg'] ?? ''];
        }
    }

    /** @param array<string, list<array<string, mixed>>> $dims */
    private static function tableRows(array $dims): iterable
    {
        yield ['table', 'value', 'visitors', 'visits', 'pageviews', 'bounces'];
        foreach ($dims as $dim => $rows) {
            foreach ($rows as $r) {
                yield [$dim, $r['value'], $r['visitors'], $r['visits'], $r['pageviews'], $r['bounces']];
            }
        }
    }

    private function rangeOf(array $q): array
    {
        return $this->report->range(
            is_string($q['period'] ?? null) ? $q['period'] : '30d',
            is_string($q['from'] ?? null) ? $q['from'] : '',
            is_string($q['to'] ?? null) ? $q['to'] : '',
        );
    }

    /** Chart metrics (`?metric=`), the first is the default. */
    public const METRICS = ['visitors', 'per_visit', 'bounce'];

    private function chart(array $series, array $range, string $metric = 'visitors'): string
    {
        $t = $this->t;
        if ($metric !== 'visitors') {
            return $this->rateChart($series, $range, $metric);
        }
        $points = [];
        foreach ($series as $p) {
            $label = $this->bucketLabel($p['key'], $range['bucket']);
            $points[] = [
                'label' => $label,
                'value' => $p['visitors'],
                'prev'  => $p['prevVisitors'],
                'tip'   => $label . ' — ' . ($p['prevVisitors'] === null
                    ? $t('analytics_tip_now', ['{visitors}' => $this->format->number($p['visitors']), '{pageviews}' => $this->format->number($p['pageviews'])])
                    : $t('analytics_tip', ['{visitors}' => $this->format->number($p['visitors']),
                        '{pageviews}' => $this->format->number($p['pageviews']), '{prev}' => $this->format->number($p['prevVisitors'])])),
            ];
        }
        return Charts::bars($points, $t('analytics_chart_aria'), 760, 170, 'an-chart', format: $this->format);
    }

    /** Views per visit or bounce rate per bucket; a bucket without visits has no bar. */
    private function rateChart(array $series, array $range, string $metric): string
    {
        $t = $this->t;
        [$key, $prevKey, $unit, $decimals] = $metric === 'bounce'
            ? ['bounceRate', 'prevBounceRate', ' %', 0]
            : ['viewsPerVisit', 'prevViewsPerVisit', '', 1];
        $fmt = fn (?float $v): string => $v === null ? '–' : $this->format->number($v, $decimals) . $unit;
        $points = [];
        foreach ($series as $p) {
            $label = $this->bucketLabel($p['key'], $range['bucket']);
            $tip = $p[$key] === null ? $t('analytics_tip_no_visits')
                : $t('analytics_tip_' . $metric, ['{value}' => $fmt($p[$key]), '{visits}' => $this->format->number($p['visits'])]);
            if ($p['prevVisitors'] !== null) {
                $tip .= ' ' . $t('analytics_tip_prev', ['{prev}' => $fmt($p[$prevKey])]);
            }
            $points[] = [
                'label' => $label,
                'value' => $p[$key] ?? 0,
                'prev'  => $p[$prevKey],
                'tip'   => $label . ' — ' . $tip,
            ];
        }
        return Charts::bars($points, $t('analytics_chart_aria_' . $metric), 760, 170, 'an-chart', $unit === '' ? '' : '%', $this->format);
    }

    private function bucketLabel(string $key, string $bucket): string
    {
        return match ($bucket) {
            'hour'  => $key . ':00',
            'month' => date('n/Y', (int) strtotime($key . '-01')),
            default => Charts::dayLabel($key, ($this->t)('chart_day')),
        };
    }

    private function label(string $dim, string $value): string
    {
        $t = $this->t;
        return match ($dim) {
            'page', 'entry', 'exit' => $this->title($value),
            'channel' => $t('analytics_channel_' . $value),
            'device'  => $t('analytics_device_' . $value),
            'lang'    => strtoupper($value),
            default   => $value,
        };
    }

    /** @var array<string, string> */
    private array $titles = [];

    private function title(string $path): string
    {
        if (!isset($this->titles[$path])) {
            try {
                $page = $this->pages->in('')->find($path);
            } catch (\Throwable) {
                $page = null;
            }
            $this->titles[$path] = $page?->title ?? '';
        }
        return $this->titles[$path];
    }

    private function editUrl(string $path): ?string
    {
        if ($this->title($path) === '') {
            return null;
        }
        $segment = $path === '/' ? '~' : implode('/', array_map('rawurlencode', explode('/', ltrim($path, '/'))));
        return $this->adminPath . '/pages/' . $segment . '/edit';
    }
}
