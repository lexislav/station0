<?php

declare(strict_types=1);

namespace Station0\Plugin\Analytics;

use Monolog\Logger;
use Psr\Container\ContainerInterface;
use Slim\Views\Twig;
use Station0\Plugin\BasePlugin;
use Station0\Plugin\Plugins;
use Station0\Plugin\Registrar;
use Station0\Service\ContentRepository;
use Station0\Service\Languages;
use Station0\Service\Page;
use Station0\Service\Visitor;
use Station0\Support\AfterResponse;
use Station0\Support\Charts;
use Station0\Support\Deprecation;
use Station0\Support\LocalFormat;

/**
 * Cookieless visitor statistics — bundled plugin `analytics`
 * (docs/analytics.md).
 *
 *   'plugins' => ['analytics' => []],                       // server-side counting
 *   'plugins' => ['analytics' => ['collect' => 'both']],    // + a beacon for engagement time
 *
 * No cookies, no storage APIs, no IP stored; visitors are told apart by a
 * hash with a salt that changes every day and is deleted afterwards.
 */
final class Plugin extends BasePlugin
{
    public const COLLECT = ['server', 'beacon', 'both'];

    public function name(): string
    {
        return 'analytics';
    }

    protected function defaults(): array
    {
        return [
            'collect'         => 'server',   // server | beacon | both
            'countStaff'      => false,      // count signed-in admins / editors
            'respectGpc'      => true,       // skip Sec-GPC: 1 / DNT: 1
            'excludePaths'    => '',         // globs, one per line (or a list in config)
            'rawDays'         => 30,         // days of raw hits (filters reach this far)
            'retentionMonths' => 25,         // months of daily rollups
            'geoip'           => '',         // path to a local GeoLite2-Country .mmdb (needs maxmind-db/reader)
            'countryHeader'   => '',         // trusted proxy header with a country code, e.g. CF-IPCountry
            'ipHeader'        => '',         // deprecated (0.37), removed in the next minor release: core `proxy` config; first value of this header, trusted blindly
            'badges'          => false,      // page views in the page tree / stream records
            'db'              => '',         // database file (default: writable/analytics.sqlite)
        ];
    }

    protected function configure(array $config): array
    {
        $config['collect'] = strtolower(trim((string) $config['collect']));
        if (!in_array($config['collect'], self::COLLECT, true)) {
            throw new \InvalidArgumentException('collect must be one of: ' . implode(', ', self::COLLECT));
        }
        foreach (['countStaff', 'respectGpc', 'badges'] as $key) {
            $config[$key] = (bool) $config[$key];
        }
        $exclude = $config['excludePaths'];
        if (is_array($exclude)) {
            $exclude = implode("\n", array_map('strval', $exclude));
        }
        if (!is_string($exclude)) {
            throw new \InvalidArgumentException('excludePaths must be a list of glob patterns');
        }
        $config['excludePaths'] = implode("\n", self::globs($exclude));
        $config['rawDays']         = max(1, min(400, (int) $config['rawDays']));
        $config['retentionMonths'] = max(1, min(120, (int) $config['retentionMonths']));
        foreach (['geoip', 'countryHeader', 'ipHeader', 'db'] as $key) {
            $config[$key] = trim((string) $config[$key]);
        }
        foreach (['countryHeader', 'ipHeader'] as $key) {
            if ($config[$key] !== '' && !preg_match('/^[A-Za-z0-9-]+$/', $config[$key])) {
                throw new \InvalidArgumentException($key . ' must be an HTTP header name');
            }
        }
        return $config;
    }

    /** @return list<string> globs from a newline / comma separated string */
    public static function globs(string $value): array
    {
        $out = [];
        foreach (preg_split('/[\r\n,]+/', $value) ?: [] as $glob) {
            $glob = trim($glob);
            if ($glob !== '') {
                $out[] = str_starts_with($glob, '/') || str_starts_with($glob, '*') ? $glob : '/' . $glob;
            }
        }
        return array_values(array_unique($out));
    }

    public function register(Registrar $r): void
    {
        $options = $this->config();

        // ── Admin settings (Site Settings → Plugins → analytics) ──────────
        $r->settings([
            'collect'         => ['type' => 'select', 'label' => 'analytics_setting_collect', 'help' => 'analytics_setting_collect_help',
                'options' => [
                    ['value' => 'server', 'label' => 'analytics_collect_server'],
                    ['value' => 'beacon', 'label' => 'analytics_collect_beacon'],
                    ['value' => 'both', 'label' => 'analytics_collect_both'],
                ], 'default' => 'server'],
            'respectGpc'      => ['type' => 'boolean', 'label' => 'analytics_setting_gpc', 'help' => 'analytics_setting_gpc_help', 'default' => true],
            'countStaff'      => ['type' => 'boolean', 'label' => 'analytics_setting_staff', 'default' => false],
            'excludePaths'    => ['type' => 'textarea', 'label' => 'analytics_setting_exclude', 'help' => 'analytics_setting_exclude_help'],
            'rawDays'         => ['type' => 'number', 'label' => 'analytics_setting_raw', 'help' => 'analytics_setting_raw_help', 'min' => 1, 'max' => 400, 'default' => 30],
            'retentionMonths' => ['type' => 'number', 'label' => 'analytics_setting_retention', 'help' => 'analytics_setting_retention_help', 'min' => 1, 'max' => 120, 'default' => 25],
            'badges'          => ['type' => 'boolean', 'label' => 'analytics_setting_badges', 'default' => false],
            'geoip'           => ['type' => 'text', 'label' => 'analytics_setting_geoip', 'help' => 'analytics_setting_geoip_help'],
        ], 'admin', 'analytics_settings_title');

        // ── Services ──────────────────────────────────────────────────────
        $r->service(Store::class, function (ContainerInterface $c) use ($options) {
            $file = $options['db'] !== '' ? $options['db'] : self::defaultDb($c->get('config'));
            return new Store($file, $options['rawDays'], $options['retentionMonths'],
                sqlite: \Station0\Support\Sqlite::options($c->get('config')), logger: $c->get(Logger::class));
        });
        $r->service(Report::class, function (ContainerInterface $c): Report {
            $store = $c->get(Store::class);
            try {
                $store->forgetPastSalts();   // a quiet day must not keep yesterday's salt
            } catch (\Throwable) {
                // busy / read-only: the next counted hit or the cron rollup does it
            }
            return new Report($store);
        });
        $r->service(Collector::class, fn (ContainerInterface $c) => new Collector(
            fn () => $c->get(Store::class),
            $c->get(ContentRepository::class),
            $c->has(Languages::class) ? $c->get(Languages::class) : null,
            [
                'collect'       => $options['collect'],
                'countStaff'    => $options['countStaff'],
                'respectGpc'    => $options['respectGpc'],
                'exclude'       => self::globs($options['excludePaths']),
                'countryHeader' => $options['countryHeader'],
                'ipHeader'      => $options['ipHeader'],
            ],
            self::skipPaths($c),
            function () use ($c): bool {
                try {
                    return (bool) ($c->get(Visitor::class)->current()['staff'] ?? false);
                } catch (\Throwable) {
                    return false;
                }
            },
            fn (callable $job) => $c->get(AfterResponse::class)->defer($job),
            $c->get(Logger::class),
            self::geo($options['geoip'], $c->get(Logger::class)),
            $options['ipHeader'] === '' ? null : fn () => Deprecation::warn(
                $c->get(Logger::class),
                $c->get('config')['paths']['cache'],
                'analytics-ip-header',
                "the analytics option 'ipHeader' will be ignored from the next minor release on: "
                    . "remove it and set the core 'proxy' config (docs/routing.md, \"Behind a proxy\").",
            ),
        ));
        $r->service(MostRead::class, fn (ContainerInterface $c) => new MostRead(
            $c->get(Report::class),
            $c->get(ContentRepository::class),
            $c->get(\Station0\Service\NavGroups::class),
            $c->get(\Station0\Service\PageMoves::class),
            $c->get('config')['adminPath'],
        ));
        $r->service(AdminController::class, fn (ContainerInterface $c) => new AdminController(
            $c->get(Report::class),
            $c->get(Twig::class),
            $c->get(ContentRepository::class),
            $c->get('config')['adminPath'],
            fn (string $key, array $params = []): string => strtr((string) ($c->get('lang')[$key] ?? $key), $params),
            fn (): array => self::links($c),
            $options,
            $c->get(LocalFormat::class),
            $c->get(Store::class),
            fn (callable $job) => $c->get(AfterResponse::class)->defer($job),
        ));

        // ── Public side ───────────────────────────────────────────────────
        $r->middleware(Collector::class);
        $r->reservePaths(Collector::BEACON_PATH);
        $r->publicRoutes(function ($app) use ($r) {
            $app->get(Collector::BEACON_PATH, fn ($request, $response) => $r->get(Collector::class)->beacon($request, $response));
        });
        if ($options['collect'] !== 'server') {
            $mode = $options['collect'];
            $r->head(function (array $context) use ($r, $mode): ?string {
                $page = $context['page'] ?? null;
                if (!$page instanceof Page || ($context['status'] ?? 200) !== 200 || !empty($context['preview'])) {
                    return null;
                }
                $pv = $mode === 'both' ? $r->get(Collector::class)->pv() : null;
                return Beacon::script($page->urlPath, (string) ($context['lang'] ?? ''), $pv);
            });
        }

        // ── Admin ─────────────────────────────────────────────────────────
        $r->templates('analytics', __DIR__ . '/templates');
        $r->translations(['en' => require __DIR__ . '/lang/en.php', 'cs' => require __DIR__ . '/lang/cs.php']);
        $r->adminNav('analytics_nav', null, 'editor', '📈');
        $r->adminRoutes(function ($group) {
            $group->get('', [AdminController::class, 'index']);
            $group->get('/export', [AdminController::class, 'export']);
        }, 'editor');

        // Probable bots left out (docs/analytics.md): `both` counts views the
        // script confirmed, the other modes leave out Bots' suspect visits.
        $scope = self::scopeOf($options['collect']);
        $r->dashboardWidget('traffic', 'analytics_widget_title', '@analytics/widget.twig',
            fn (array $user): array => self::widget($r->get(Report::class)->scoped($scope)), 'editor', lazy: true);

        // Only where somebody adds it (once per stream they care about): the
        // Traffic widget already lists the pages of the whole site.
        $r->dashboardWidget('most-read', 'analytics_most_read', '@analytics/most-read.twig',
            fn (array $user, array $set): array => ['pages' => $r->get(MostRead::class)->pages($set['stream'], $set['period'], (int) $set['count'], $scope)],
            'editor', lazy: true, optional: true, settings: [
                'stream' => ['type' => 'select', 'label' => 'analytics_most_read_stream', 'options_from' => 'streams', 'placeholder' => 'analytics_most_read_all'],
                'period' => ['type' => 'select', 'label' => 'analytics_most_read_period', 'default' => '30d',
                    'options' => array_map(static fn (string $p): array => ['value' => $p, 'label' => 'analytics_period_' . $p], MostRead::PERIODS)],
                'count'  => ['type' => 'number', 'label' => 'analytics_most_read_count', 'default' => 5, 'min' => 1, 'max' => 20, 'step' => 1],
            ]);

        $r->contentPanel('page', 'traffic', 'analytics_panel', '@analytics/panel.twig',
            function (?Page $page) use ($r, $scope): ?array {
                if ($page === null) {
                    return null;
                }
                $report = $r->get(Report::class)->scoped($scope);
                $range  = $report->range('30d');
                $data   = $report->run($range, ['page' => $page->urlPath], ['source', 'channel'], 5);
                return [
                    'path'   => $page->urlPath,
                    'totals' => $data['totals'],
                    'delta'  => $data['delta'],
                    'spark'  => Charts::spark(array_column($data['series'], 'pageviews'), '', 280, 40, 'an-spark'),
                    'sources' => $data['dims']['source'],
                    'channels' => $data['dims']['channel'],
                    'coverage' => $data['coverage'],
                ];
            }, 'editor');

        if ($options['badges']) {
            $views = null;
            $r->contentBadge('page', function (Page $page) use ($r, $scope, &$views): ?array {
                $views ??= $r->get(Report::class)->scoped($scope)->pageViews(30);
                $n = $views[$page->urlPath] ?? 0;
                return $n > 0 ? ['label' => '👁 ' . self::short($n, $r->get(LocalFormat::class)), 'title' => $r->get(LocalFormat::class)->number($n) . ' views / 30 days'] : null;
            }, 'editor');
        }

        Console::register($r);
    }

    /** The report scope of a collect mode: `both` = confirmed views, else without probable bots (Report::SCOPES). */
    public static function scopeOf(string $collect): string
    {
        return $collect === 'both' ? 'h' : 'b';
    }

    /** writable/analytics.sqlite: next to the cache dir, outside it. */
    public static function defaultDb(array $config): string
    {
        return dirname((string) $config['paths']['cache']) . '/analytics.sqlite';
    }

    /** Data for the dashboard widget: today, last 7 days vs the 7 before, top pages. */
    public static function widget(Report $report): array
    {
        $week  = $report->range('7d');
        $today = $report->range('today');
        $data  = $report->run($week, [], ['page'], 5);
        return [
            'today'    => $report->totals($today['from'], $today['to']),
            'week'     => $data['totals'],
            'delta'    => $data['delta'],
            'now'      => $report->realtime(),
            'spark'    => Charts::spark(array_column($data['series'], 'visitors'), '', 280, 44, 'an-spark'),
            'pages'    => $data['dims']['page'],
            'confirmed' => $report->isConfirmed(),
            'bots'     => $report->scope() === 'b'
                ? max(0, $report->scoped('')->totals($week['from'], $week['to'])['pageviews'] - $data['totals']['pageviews'])
                : 0,
            'proxy'    => $report->proxyNotice(),
        ];
    }

    public static function short(int $n, LocalFormat $format = new LocalFormat()): string
    {
        return $n >= 10000 ? $format->number(round($n / 1000)) . 'k'
            : ($n >= 1000 ? $format->number(round($n / 1000, 1)) . 'k' : (string) $n);
    }

    /** Paths never counted: the admin, media, thumbnails, the beacon, sign-in, site actions, plugin files. */
    private static function skipPaths(ContainerInterface $c): \Closure
    {
        $fixed = null;
        return function (string $path) use ($c, &$fixed): bool {
            $fixed ??= [...Plugins::systemPaths($c), '/media', '/_s0'];
            foreach ($fixed as $reserved) {
                if (Plugins::isReserved($path, $reserved)) {
                    return true;
                }
            }
            return false;
        };
    }

    /** Country lookup in a local .mmdb (MaxMind reader), or null. Never an online lookup. */
    private static function geo(string $file, Logger $logger): ?\Closure
    {
        if ($file === '') {
            return null;
        }
        if (!class_exists(\MaxMind\Db\Reader::class) || !is_file($file)) {
            return function () use ($logger, $file): string {
                static $warned = false;
                if (!$warned) {
                    $warned = true;
                    $logger->warning('analytics: geoip ' . $file . ' unusable (file missing or maxmind-db/reader not installed)');
                }
                return '';
            };
        }
        $reader = null;
        return function (string $ip) use (&$reader, $file): string {
            $reader ??= new \MaxMind\Db\Reader($file);
            $row = $reader->get($ip);
            return is_array($row) ? (string) ($row['country']['iso_code'] ?? '') : '';
        };
    }

    /** Links to related admin pages of other enabled plugins / features. */
    private static function links(ContainerInterface $c): array
    {
        $admin = (string) ($c->get('config')['adminPath'] ?? '/admin');
        $out = [];
        try {
            $plugins = $c->get(Plugins::class);
            if ($plugins->get('redirects') !== null) {
                $out[] = ['url' => $admin . '/redirects/404', 'label' => 'analytics_link_404'];
            }
        } catch (\Throwable) {
        }
        if (!empty($c->get('config')['search']['log'])) {
            $out[] = ['url' => $admin . '/search-log', 'label' => 'analytics_link_search'];
        }
        return $out;
    }
}
