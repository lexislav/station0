<?php

declare(strict_types=1);

namespace Station0\Tests\Plugin\Analytics;

use PHPUnit\Framework\TestCase;
use Station0\Plugin\Analytics\Store;

/** The beacon's flood guard: per network and minute, beacon views per day; server mode untouched. */
final class BeaconLimitAppTest extends TestCase
{
    use BootsAnalytics;

    private function beacon(\Slim\App $app, int $i, string $ip, string $type = 'p'): void
    {
        $pv = sprintf('%016x', $i);
        $q = $type === 'p' ? '/_s0/a?t=p&v=' . $pv . '&p=/about' : '/_s0/a?t=e&e=1500&v=' . $pv;
        $res = $this->visit($app, $q, ['Sec-Fetch-Site' => 'same-origin'], $ip);
        self::assertSame(204, $res->getStatusCode(), 'always a 204, also over the limit');
    }

    public function testBurstFromOneNetworkIsCappedOthersAreNot(): void
    {
        $this->now = (int) strtotime('2026-12-09 10:00:05');
        $app = $this->boot(['collect' => 'beacon']);
        $over = Store::BEACON_PER_MINUTE + 15;
        for ($i = 1; $i <= $over; $i++) {
            $this->beacon($app, $i, '198.51.100.' . (1 + $i % 200));   // one /24, rotating hosts
        }
        $this->beacon($app, 9999, '203.0.113.42');                      // another network
        $this->flush();
        $hits = $this->hits();
        self::assertCount(Store::BEACON_PER_MINUTE + 1, $hits);
        self::assertSame(1, count(array_filter($this->log->getRecords(), fn ($r) => str_contains($r->message, 'beacon limit'))),
            'logged once per network and window');

        // The next minute the network may send again.
        $this->now += 60;
        $app = $this->reboot();
        $this->beacon($app, 50000, '198.51.100.7');
        $this->flush();
        self::assertCount(Store::BEACON_PER_MINUTE + 2, $this->hits());
        // Nothing about the network is stored in the clear.
        $keys = (new \PDO('sqlite:' . $this->dbFile()))->query('SELECT k FROM beacon_limit')->fetchAll(\PDO::FETCH_COLUMN);
        self::assertCount(2, $keys);
        self::assertStringNotContainsString('198.51', implode(',', $keys));
    }

    public function testBeaconViewsPerDayAndOtherRequestsPerMinute(): void
    {
        $dir = sys_get_temp_dir() . '/s0-bl-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $now = (int) strtotime('2026-12-09 08:00:00');
        try {
            $s = new Store($dir . '/a.sqlite', 30, 25, function () use (&$now): int { return $now; });
            $allowed = 0;
            for ($i = 0; $i < Store::BEACON_VIEWS_PER_DAY + 10; $i++) {
                $now += 2;   // 30 a minute: never the per-minute limit
                $allowed += $s->beaconAllowed('198.51.100.0', true) === 0 ? 1 : 0;
            }
            self::assertSame(Store::BEACON_VIEWS_PER_DAY, $allowed);
            self::assertSame(0, $s->beaconAllowed('198.51.100.0', false), 'engagement / confirmation still pass');
            $now = (int) strtotime('2026-12-10 08:00:00');
            self::assertSame(0, $s->beaconAllowed('198.51.100.0', true), 'a new day starts over');
        } finally {
            exec('rm -rf ' . escapeshellarg($dir));
        }
    }

    public function testServerModeNeverTouchesTheDatabase(): void
    {
        $app = $this->boot();
        for ($i = 1; $i <= 5; $i++) {
            $this->beacon($app, $i, '198.51.100.7');
            $this->beacon($app, $i, '198.51.100.7', 'e');
        }
        self::assertSame(0, $this->container->get(\Station0\Plugin\Analytics\Collector::class)->pending());
        self::assertFileDoesNotExist($this->dbFile());
    }

    public function testUpgradeFromFormat4KeepsTheProxyCheck(): void
    {
        $dir = sys_get_temp_dir() . '/s0-bl-' . bin2hex(random_bytes(4));
        mkdir($dir);
        try {
            $s = new Store($dir . '/a.sqlite', 30, 25, fn () => (int) strtotime('2026-12-09 10:00:00'));
            $s->record(['path' => '/a', 'fingerprint' => 'p', 'proxy' => 'X-Forwarded-For']);
            $s->pdo()->exec('DROP TABLE beacon_limit; PRAGMA user_version = 4');
            $s = new Store($dir . '/a.sqlite', 30, 25, fn () => (int) strtotime('2026-12-09 10:05:00'));
            self::assertSame(1, $s->proxyCheck()['forwarded']);
            self::assertSame(0, $s->beaconAllowed('203.0.113.0'));
        } finally {
            exec('rm -rf ' . escapeshellarg($dir));
        }
    }
}
