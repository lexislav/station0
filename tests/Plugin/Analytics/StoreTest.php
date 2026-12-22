<?php

declare(strict_types=1);

namespace Station0\Tests\Plugin\Analytics;

use PHPUnit\Framework\TestCase;
use Station0\Plugin\Analytics\Report;
use Station0\Plugin\Analytics\Store;

/** Salt rotation, rollups, retention, and report numbers over rollups + raw hits. */
final class StoreTest extends TestCase
{
    private string $dir;
    private int $now;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/s0-analytics-' . bin2hex(random_bytes(5));
        mkdir($this->dir);
        $this->now = (int) strtotime('2026-12-09 10:00:00');
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    private function store(int $rawDays = 30, int $months = 25): Store
    {
        return new Store($this->dir . '/a.sqlite', $rawDays, $months, fn () => $this->now);
    }

    private function hit(Store $s, string $path, string $who = 'a', array $extra = []): void
    {
        $s->record($extra + ['path' => $path, 'fingerprint' => $who, 'channel' => 'direct', 'device' => 'desktop', 'browser' => 'Firefox', 'os' => 'Linux']);
    }

    public function testPastSaltIsDeletedAfterTheRollup(): void
    {
        $s = $this->store();
        $this->hit($s, '/a');
        $pdo = $s->pdo();
        self::assertSame(['2026-12-09'], $pdo->query('SELECT day FROM salt')->fetchAll(\PDO::FETCH_COLUMN));
        $yesterdaySalt = $pdo->query('SELECT value FROM salt')->fetchColumn();
        $hashYesterday = $pdo->query('SELECT visitor FROM hits')->fetchColumn();

        $this->now += 86400;
        $this->hit($s, '/a');
        self::assertSame(['2026-12-10'], $pdo->query('SELECT day FROM salt')->fetchAll(\PDO::FETCH_COLUMN));
        self::assertNotSame($yesterdaySalt, $pdo->query('SELECT value FROM salt')->fetchColumn());
        self::assertSame(['2026-12-09'], $pdo->query('SELECT day FROM daily')->fetchAll(\PDO::FETCH_COLUMN));
        // Same browser, new day: a different, unlinkable visitor id.
        $hashes = $pdo->query('SELECT visitor FROM hits ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN);
        self::assertSame($hashYesterday, $hashes[0]);
        self::assertNotSame($hashes[0], $hashes[1]);
    }

    public function testPastSaltGoesWithoutANewHit(): void
    {
        // A quiet next day: nothing counted, yet the salt must not stay (0.60.4).
        $s = $this->store();
        $this->hit($s, '/a');
        $this->now += 86400;
        $s->forgetPastSalts();
        self::assertSame([], $s->pdo()->query('SELECT day FROM salt')->fetchAll(\PDO::FETCH_COLUMN));
        self::assertSame(1, (int) $s->pdo()->query('SELECT COUNT(*) FROM hits')->fetchColumn(), 'the hits stay (rollup later)');
    }

    public function testRollupMatchesRawAndOldDataIsPruned(): void
    {
        $s = $this->store(2, 1);
        $this->now = (int) strtotime('2026-10-01 12:00');
        $this->hit($s, '/old');
        $this->now = (int) strtotime('2026-12-07 09:00');
        $this->hit($s, '/', 'a', ['source' => 'google.com', 'channel' => 'search']);
        $this->now += 60;
        $this->hit($s, '/about', 'a');
        $this->now += 60;
        $this->hit($s, '/about', 'b');
        $report = new Report($s);
        $raw = $report->totals('2026-12-07', '2026-12-07', ['channel' => 'search'] ) ;
        self::assertSame(1, $raw['visitors']);

        $this->now = (int) strtotime('2026-12-09 08:00');
        $result = $s->maintain();
        // 10-01 was rolled up by the first hit of 12-07 (a new day), 12-07 now.
        self::assertSame(['2026-12-07'], $result['rolled']);
        $pdo = $s->pdo();
        // Raw hits older than rawDays (2) are gone, rollups older than 1 month too.
        self::assertSame('0', (string) $pdo->query("SELECT COUNT(*) FROM hits WHERE day < '2026-12-07'")->fetchColumn());
        self::assertSame(['2026-12-07'], $pdo->query('SELECT day FROM daily')->fetchAll(\PDO::FETCH_COLUMN));

        $t = $report->totals('2026-12-01', '2026-12-09');
        self::assertSame(['visitors' => 2, 'visits' => 2, 'pageviews' => 3, 'bounces' => 1], array_intersect_key($t, array_flip(['visitors', 'visits', 'pageviews', 'bounces'])));
        $pages = $report->dimension('page', '2026-12-01', '2026-12-09');
        self::assertSame(['/about', '/'], array_column($pages, 'value'));
        self::assertSame([2, 1], array_column($pages, 'visitors'));
        self::assertSame(['search', 'direct'], array_column($report->dimension('channel', '2026-12-01', '2026-12-09'), 'value'));

        // Rolled day + today's raw hits add up.
        $this->hit($s, '/about', 'c');
        self::assertSame(4, $report->totals('2026-12-01', '2026-12-09')['pageviews']);
        self::assertEquals(['/about' => 3, '/' => 1], $report->pageViews(30));
    }

    public function testFiltersAndPeriodComparison(): void
    {
        $s = $this->store();
        $report = new Report($s);
        // Previous 7 days: 2 visitors; current 7 days: 3 visitors, 2 from twitter.
        $this->now = (int) strtotime('2026-11-30 10:00');
        $this->hit($s, '/a', 'p1');
        $this->hit($s, '/a', 'p2');
        $this->now = (int) strtotime('2026-12-08 10:00');
        $this->hit($s, '/a', 'x', ['source' => 't.co', 'channel' => 'social']);
        $this->now += 30;
        $this->hit($s, '/b', 'x');
        $this->hit($s, '/b', 'y', ['source' => 't.co', 'channel' => 'social']);
        $this->now = (int) strtotime('2026-12-09 10:00');
        $this->hit($s, '/b', 'z');

        $range = $report->range('7d');
        self::assertSame(['2026-12-03', '2026-12-09', '2026-11-26', '2026-12-02'], [$range['from'], $range['to'], $range['prevFrom'], $range['prevTo']]);
        $data = $report->run($range);
        self::assertSame(3, $data['totals']['visitors']);
        self::assertSame(2, $data['previous']['visitors']);
        self::assertSame(50.0, $data['delta']['visitors']);
        self::assertCount(7, $data['series']);
        self::assertSame(2, $data['series'][5]['visitors']);
        self::assertSame(2, $data['series'][4]['prevVisitors']);   // 11-30 is day 5 of the previous week
        // Rates per bucket: 12-08 = x (2 views, one visit) + y (bounce).
        self::assertSame([2, 1, 1.5, 50.0], [$data['series'][5]['visits'], $data['series'][5]['bounces'],
            $data['series'][5]['viewsPerVisit'], $data['series'][5]['bounceRate']]);
        self::assertSame(100.0, $data['series'][4]['prevBounceRate']);
        self::assertNull($data['series'][0]['bounceRate']);          // no visits that day
        self::assertNull($data['series'][0]['prevViewsPerVisit']);
        // Bounce rate 66.7 % vs 100 %: the change is in percentage points.
        self::assertSame(66.7, $data['totals']['bounceRate']);
        self::assertSame(-33.3, $data['delta']['bounceRate']);

        $social = $report->run($range, ['source' => 't.co', 'bogus' => 'x']);
        self::assertSame(['source' => 't.co'], $social['filters']);
        self::assertSame(2, $social['totals']['visitors']);
        self::assertSame(3, $social['totals']['pageviews']);       // the visit keeps its source on /b
        self::assertSame(['/b', '/a'], array_column($social['dims']['page'], 'value'));
        self::assertNull($social['coverage']);

        $page = $report->run($range, ['page' => '/b']);
        self::assertSame(3, $page['totals']['visitors']);
        self::assertSame(['t.co'], array_column($page['dims']['source'], 'value'));

        $month = $report->range('12m');
        $long = $report->run($month, ['page' => '/b']);
        // No data before 11-30 at all: nothing is missing.
        self::assertNull($long['coverage']);
        self::assertTrue($long['comparable']);
        // A rolled-up day whose raw hits are gone (pruned).
        $s->pdo()->exec("INSERT INTO daily (day, visitors, visits, pageviews, bounces) VALUES ('2026-06-01', 5, 5, 5, 0)");
        $long = $report->run($month, ['page' => '/b']);
        self::assertSame('2026-11-30', $long['coverage']);
        // Raw hits don't reach the previous period: no comparison.
        self::assertFalse($long['comparable']);
        self::assertNull($long['delta']['visitors']);
        self::assertNull($long['series'][0]['prevVisitors']);
        self::assertNull($long['series'][0]['prevBounceRate']);
        self::assertNull($long['delta']['bounceRate']);
        self::assertTrue($social['comparable']);
        self::assertSame('month', $month['bucket']);
        self::assertSame('2026-01-01', $month['from']);
        self::assertCount(12, $long['series']);

        self::assertSame('hour', $report->range('today')['bucket']);
        $custom = $report->range('custom', '2026-12-09', '2026-12-01');
        self::assertSame(['2026-12-01', '2026-12-09', 9], [$custom['from'], $custom['to'], $custom['days']]);
        self::assertSame('30d', $report->range('nonsense')['period']);
    }

    public function testCustomPeriodIsCutToTheKeptDaysAndAMaximumLength(): void
    {
        $range = (new Report($this->store()))->range('custom', '1970-01-01', '2026-12-09');
        self::assertSame(['2024-11-09', '2026-12-09'], [$range['from'], $range['to']], 'retentionMonths 25');

        $long = (new Report($this->store(30, 120)))->range('custom', '1970-01-01', '2026-11-30');
        self::assertSame([Report::MAX_DAYS, '2026-11-30'], [$long['days'], $long['to']]);

        $before = (new Report($this->store()))->range('custom', '1970-01-01', '1971-01-01');
        self::assertSame(['2024-11-09', '2024-11-09', 1], [$before['from'], $before['to'], $before['days']]);
        $future = (new Report($this->store()))->range('custom', '2030-01-01', '2031-01-01');
        self::assertSame(['2026-12-09', '2026-12-09'], [$future['from'], $future['to']]);
    }

    /** A database as 0.37 left it: yesterday rolled up, no `bot` column. */
    private function oldDatabase(int $version): \PDO
    {
        $s = $this->store();
        $this->hit($s, '/a');
        $this->now += 86400;
        $this->hit($s, '/b');
        $s->pdo()->exec("ALTER TABLE hits DROP COLUMN bot; DELETE FROM daily_b; DELETE FROM daily_dim_b; PRAGMA user_version = {$version}");
        return $s->pdo();
    }

    public function testAFailedUpgradeLeavesTheOldVersionAndIsRetried(): void
    {
        $raw = $this->oldDatabase(2);
        $raw->exec("CREATE TRIGGER fail BEFORE DELETE ON daily BEGIN SELECT RAISE(ABORT, 'disk trouble'); END");

        $s = $this->store();
        for ($try = 0; $try < 2; $try++) {
            try {
                $s->pdo();
                self::fail('the upgrade must fail');
            } catch (\PDOException $e) {
                self::assertStringContainsString('disk trouble', $e->getMessage());
            }
        }
        self::assertSame(2, (int) $raw->query('PRAGMA user_version')->fetchColumn());
        self::assertNotContains('bot', $raw->query('PRAGMA table_info(hits)')->fetchAll(\PDO::FETCH_COLUMN, 1), 'nothing half done');

        $raw->exec('DROP TRIGGER fail');
        $this->hit($s, '/c');   // the same store recovers on its next use
        self::assertSame(Store::FORMAT, (int) $raw->query('PRAGMA user_version')->fetchColumn());
        self::assertSame(['2026-12-09'], $raw->query('SELECT day FROM daily_b')->fetchAll(\PDO::FETCH_COLUMN));
        self::assertSame(3, (int) $raw->query('SELECT COUNT(*) FROM hits')->fetchColumn());
    }

    public function testAHalfUpgradedDatabaseOfAnEarlierReleaseIsRepaired(): void
    {
        $raw = $this->oldDatabase(6);   // current version of 0.41–0.60, the column never came
        $this->now += 86400;
        $this->hit($this->store(), '/c');
        self::assertSame(3, (int) $raw->query('SELECT COUNT(*) FROM hits WHERE bot = 0')->fetchColumn());
        self::assertSame(['2026-12-09', '2026-12-10'], $raw->query('SELECT day FROM daily_b ORDER BY day')->fetchAll(\PDO::FETCH_COLUMN));
    }

    public function testVisitsSplitAfterThirtyMinutesAndBeaconUpdates(): void
    {
        $s = $this->store();
        $this->hit($s, '/a', 'a', ['pv' => '0123456789abcdef']);
        $this->now += 1700;
        $this->hit($s, '/b', 'a');
        $this->now += 1900;
        $this->hit($s, '/c', 'a');
        $rows = $s->pdo()->query('SELECT entry, vstart FROM hits ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC);
        self::assertSame([1, 0, 1], array_map('intval', array_column($rows, 'entry')));
        self::assertSame($rows[0]['vstart'], $rows[1]['vstart']);

        self::assertTrue($s->confirm('0123456789abcdef'));
        $s->engage('0123456789abcdef', 4500);
        $s->engage('0123456789abcdef', 1500);
        $hit = $s->pdo()->query("SELECT human, engaged FROM hits WHERE pv = '0123456789abcdef'")->fetch(\PDO::FETCH_ASSOC);
        self::assertSame(['human' => 1, 'engaged' => 6000], array_map('intval', $hit));
        self::assertSame(6000, (new Report($s))->totals('2026-12-09', '2026-12-09')['engagedAvg']);
        self::assertFalse($s->confirm('ffffffffffffffff'));
    }

    public function testPurge(): void
    {
        $s = $this->store();
        $this->hit($s, '/a');
        self::assertTrue($s->markBotsToday());
        self::assertGreaterThan(0, $s->purge());
        self::assertSame('0', (string) $s->pdo()->query('SELECT COUNT(*) FROM hits')->fetchColumn());
        self::assertSame('0', (string) $s->pdo()->query('SELECT COUNT(*) FROM marks')->fetchColumn(), 'the marker of the deleted hits goes too');
    }
}
