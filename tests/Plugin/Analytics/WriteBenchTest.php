<?php

declare(strict_types=1);

namespace Station0\Tests\Plugin\Analytics;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Station0\Plugin\Analytics\Report;
use Station0\Plugin\Analytics\Store;

/**
 * Cost of one hit write (after the response) and of the reports over a
 * month of raw hits. `vendor/bin/phpunit --group bench`.
 */
#[Group('bench')]
final class WriteBenchTest extends TestCase
{
    public function testWriteAndReportCost(): void
    {
        $dir = sys_get_temp_dir() . '/s0-analytics-bench-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $now = (int) strtotime('2026-11-10 08:00');
        $store = new Store($dir . '/a.sqlite', 30, 25, function () use (&$now) { return $now; });
        $paths = array_map(fn ($i) => '/page-' . $i, range(1, 200));
        try {
            $n = 0;
            $start = hrtime(true);
            for ($day = 0; $day < 30; $day++) {
                for ($i = 0; $i < 1000; $i++) {
                    $now = (int) strtotime('2026-11-10 08:00') + $day * 86400 + $i * 40;
                    $store->record([
                        'path' => $paths[($i * 7) % 200], 'fingerprint' => 'v' . ($i % 400), 'channel' => ['direct', 'search', 'social'][$i % 3],
                        'source' => $i % 3 === 1 ? 'google.com' : '', 'device' => 'desktop', 'browser' => 'Firefox', 'os' => 'Linux',
                    ]);
                    $n++;
                }
            }
            $perHit = (hrtime(true) - $start) / 1e6 / $n;

            $report = new Report($store);
            $t = hrtime(true);
            $report->run($report->range('30d'));
            $unfiltered = (hrtime(true) - $t) / 1e6;
            $t = hrtime(true);
            $report->run($report->range('30d'), ['source' => 'google.com']);
            $filtered = (hrtime(true) - $t) / 1e6;

            fwrite(STDERR, sprintf("\nanalytics: %d hits, %.3f ms / hit (incl. daily rollups); report 30d %.1f ms, filtered %.1f ms\n",
                $n, $perHit, $unfiltered, $filtered));
            self::assertLessThan(5.0, $perHit);
        } finally {
            exec('rm -rf ' . escapeshellarg($dir));
        }
    }
}
