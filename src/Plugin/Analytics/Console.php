<?php

declare(strict_types=1);

namespace Station0\Plugin\Analytics;

use Station0\Plugin\Registrar;
use Station0\Support\Csv;
use Station0\Support\SqliteOnHold;
use Station0\Support\SqliteRepair;

/** `php vendor/bin/console analytics:*` commands. */
final class Console
{
    public static function register(Registrar $r): void
    {
        $r->command('analytics:rollup', function () use ($r): int {
            $store  = $r->get(Store::class);
            try {
                $result = $store->guard(static fn (): array => $store->maintain());
            } catch (SqliteOnHold $e) {
                echo 'Not rolled up: ' . $e->getMessage() . "\n";
                return 1;
            }
            echo 'Rolled up: ' . ($result['rolled'] === [] ? 'nothing' : implode(', ', $result['rolled']))
                . '; raw hits pruned: ' . $result['pruned'] . "\n";
            // No visitor and no size limit here: a file too large for the daily check gets it from cron.
            $repair = $store->checkDaily(force: true);
            if ($repair !== null) {
                echo "Database damaged: {$repair} (details in app.log)\n";
                return SqliteRepair::usable($repair) ? 0 : 1;
            }
            return 0;
        }, 'Roll up finished days, rotate the salt, prune old data, check the file');

        $r->command('analytics:purge', function (array $args) use ($r): int {
            $before = self::option($args, 'before');
            if ($before === null && !in_array('--all', $args, true)) {
                fwrite(STDERR, "Usage: console analytics:purge --all | --before=YYYY-MM-DD\n");
                return 1;
            }
            if ($before !== null && !Report::isDay($before)) {
                fwrite(STDERR, "--before must be a date (YYYY-MM-DD).\n");
                return 1;
            }
            $n = $r->get(Store::class)->purge($before);
            echo "Deleted {$n} rows.\n";
            return 0;
        }, 'Delete statistics: --all, or --before=YYYY-MM-DD');

        $r->command('analytics:export', function (array $args) use ($r): int {
            $report = $r->get(Report::class);
            $range  = self::range($report, $args);
            Csv::write(fopen('php://output', 'w'), AdminController::dailyRows($report, $range));
            return 0;
        }, 'Daily totals as CSV: [--period=30d|…] [--from=… --to=…]');

        $r->command('analytics:stats', function (array $args) use ($r): int {
            $report = $r->get(Report::class);
            $range  = self::range($report, $args);
            $data   = $report->run($range, [], ['page', 'source'], 10);
            $t      = $data['totals'];
            echo "{$range['from']} – {$range['to']}\n";
            printf("Visitors %d · visits %d · page views %d · views/visit %s · bounce rate %s\n",
                $t['visitors'], $t['visits'], $t['pageviews'], $t['viewsPerVisit'],
                $t['bounceRate'] === null ? '–' : $t['bounceRate'] . ' %');
            foreach (['page' => 'Top pages', 'source' => 'Top sources'] as $dim => $title) {
                echo "\n{$title}:\n";
                foreach ($data['dims'][$dim] as $row) {
                    printf("  %6d  %s\n", $row['visitors'], $row['value']);
                }
            }
            return 0;
        }, 'Totals and top pages: [--period=30d|…] [--from=… --to=…]');
    }

    private static function range(Report $report, array $args): array
    {
        $from = self::option($args, 'from') ?? '';
        $to   = self::option($args, 'to') ?? '';
        return $report->range($from !== '' && $to !== '' ? 'custom' : (self::option($args, 'period') ?? '30d'), $from, $to);
    }

    private static function option(array $args, string $name): ?string
    {
        foreach ($args as $arg) {
            if (str_starts_with($arg, '--' . $name . '=')) {
                return substr($arg, strlen($name) + 3);
            }
        }
        return null;
    }
}
