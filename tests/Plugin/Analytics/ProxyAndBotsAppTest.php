<?php

declare(strict_types=1);

namespace Station0\Tests\Plugin\Analytics;

use Delight\Auth\Role;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Station0\Plugin\Analytics\Collector;
use Station0\Plugin\Analytics\Report;
use Station0\Plugin\Analytics\Store;

/**
 * A site behind a proxy (unconfigured: the admin notice; configured: the
 * core `proxy` setting tells visitors apart) and bots posing as browsers
 * (`collect: both`: confirmed views by default, the rest as one line).
 */
final class ProxyAndBotsAppTest extends TestCase
{
    use BootsAnalytics;

    private const PROXY = '10.1.2.3';

    /** $n page views through the proxy, each from another client address. */
    private function throughProxy(\Slim\App $app, int $n, array $extra = []): void
    {
        for ($i = 1; $i <= $n; $i++) {
            $this->visit($app, '/about', $extra + ['X-Forwarded-For' => '6.6.6.6, 198.51.' . $i . '.7'], self::PROXY);
        }
        $this->flush();
    }

    public function testUnconfiguredProxyMergesVisitorsAndShowsTheFix(): void
    {
        $app = $this->boot();
        $this->throughProxy($app, 24);
        $report = $this->container->get(Report::class);
        $totals = $report->totals(date('Y-m-d'), date('Y-m-d'));
        self::assertSame(1, $totals['visitors'], 'every visitor has the proxy address');
        $notice = $report->proxyNotice();
        self::assertSame(['header' => 'X-Forwarded-For', 'share' => 100, 'private' => true, 'hits' => 24], $notice);

        $app  = $this->reboot(Role::EDITOR);
        $html = (string) $this->visit($app, '/admin/analytics')->getBody();
        self::assertStringContainsString('id="an-proxy"', $html);
        self::assertStringContainsString('The site seems to be behind a proxy.', $html);
        self::assertStringContainsString("'proxy' => ['trusted' => 'auto', 'ipHeader' => 'X-Forwarded-For'],", $html);
        $dash = (string) $this->visit($app, '/admin/dashboard/box/analytics/traffic')->getBody();
        self::assertStringContainsString('/admin/analytics#an-proxy', $dash);
    }

    public function testFewOrDirectHitsGiveNoNotice(): void
    {
        $app = $this->boot();
        $this->throughProxy($app, 5);   // too few to tell
        self::assertNull($this->container->get(Report::class)->proxyNotice());

        // Public addresses with a forwarding header on some hits: visitors' own proxies.
        for ($i = 1; $i <= 30; $i++) {
            $this->visit($app, '/', $i % 3 === 0 ? ['X-Forwarded-For' => '192.168.0.5'] : [], '203.0.113.' . $i);
        }
        $this->flush();
        self::assertNull($this->container->get(Report::class)->proxyNotice());
    }

    /** Forpsi: X-Real-IP repeats a public REMOTE_ADDR (the host rewrote it) — no proxy, no notice. */
    public function testHeaderThatRepeatsTheConnectingAddressIsNoProxy(): void
    {
        $app = $this->boot();
        for ($i = 1; $i <= 25; $i++) {
            $ip = '198.51.' . $i . '.7';
            $this->visit($app, '/about', ['X-Real-IP' => $ip, 'X-Forwarded-For' => '10.0.0.' . $i . ', ' . $ip], $ip);
        }
        $this->flush();
        $report = $this->container->get(Report::class);
        self::assertSame(['hits' => 25, 'forwarded' => 0], array_intersect_key(
            $this->container->get(Store::class)->proxyCheck(), ['hits' => 1, 'forwarded' => 1]));
        self::assertNull($report->proxyNotice());
        self::assertSame(25, $report->totals(date('Y-m-d'), date('Y-m-d'))['visitors']);
        $html = (string) $this->visit($this->reboot(Role::EDITOR), '/admin/analytics')->getBody();
        self::assertStringNotContainsString('id="an-proxy"', $html);

        // A different address behind a public peer is still a proxy.
        self::assertSame('X-Real-IP', Collector::proxySignal(
            (new ServerRequestFactory())->createServerRequest('GET', '/')->withHeader('X-Real-IP', '203.0.113.9'), '198.51.100.1', '198.51.100.1'));
        self::assertSame('', Collector::proxySignal(
            (new ServerRequestFactory())->createServerRequest('GET', '/')->withHeader('Forwarded', 'for="[2001:DB8::1]:443"'), '2001:db8::1', '2001:db8::1'));
    }

    public function testConfiguredProxyTellsVisitorsApart(): void
    {
        $app = $this->boot([], null, fn ($site) => $site->configure(['proxy' => ['trusted' => 'auto']]));
        $this->throughProxy($app, 24);
        $report = $this->container->get(Report::class);
        self::assertSame(24, $report->totals(date('Y-m-d'), date('Y-m-d'))['visitors']);
        self::assertNull($report->proxyNotice());
        $row = (new \PDO('sqlite:' . $this->dbFile()))->query('SELECT * FROM proxy_check')->fetch(\PDO::FETCH_ASSOC);
        self::assertSame([24, 0], [(int) $row['hits'], (int) $row['forwarded']]);
    }

    public function testDeprecatedIpHeaderStillWorks(): void
    {
        $app = $this->boot(['ipHeader' => 'X-Forwarded-For']);
        $this->visit($app, '/about', ['X-Forwarded-For' => '198.51.100.1'], self::PROXY);
        $this->visit($app, '/about', ['X-Forwarded-For' => '198.51.101.2'], self::PROXY);
        $this->flush();
        self::assertSame(2, $this->container->get(Report::class)->totals(date('Y-m-d'), date('Y-m-d'))['visitors']);
        self::assertNull($this->container->get(Report::class)->proxyNotice());
    }

    public function testDeprecatedIpHeaderIsLoggedOnceADay(): void
    {
        $lines = fn (): array => array_values(array_filter(
            array_map(fn ($r) => $r->message, $this->log->getRecords()),
            fn (string $m) => str_contains($m, 'ipHeader'),
        ));
        $app = $this->boot(['ipHeader' => 'X-Forwarded-For']);
        self::assertSame([], $lines(), 'nothing on boot');
        $this->visit($app, '/about');
        $this->visit($app, '/blog');
        self::assertCount(1, $lines());
        self::assertStringContainsString("'proxy'", $lines()[0]);
        self::assertTrue($this->log->hasWarningThatContains('Deprecated: '));

        $this->visit($this->reboot(), '/about');   // the next request
        self::assertSame([], $lines());

        touch($this->site->dir . '/writable/cache/.deprecated-analytics-ip-header', time() - 86401);
        $this->visit($this->reboot(), '/about');
        self::assertCount(1, $lines());

        $this->visit($this->boot(), '/about');     // option not set
        self::assertSame([], $lines());
    }

    public function testBothModeShowsConfirmedViewsByDefault(): void
    {
        $layout = '<html><head>{{ head_tags() }}</head><body>{{ content|raw }}</body></html>';
        $app = $this->boot(['collect' => 'both'], null, fn ($site) => $site->write('site/templates/page.twig', $layout));
        // A person: the page's script confirms the view.
        $html = (string) $this->visit($app, '/about', [], '198.51.100.1')->getBody();
        preg_match('#"v":"([0-9a-f]{16})"#', $html, $m);
        $this->flush();
        // Bots posing as browsers: never run the script.
        foreach (['/', '/blog', '/blog/post'] as $i => $path) {
            $this->visit($this->reboot(), $path, [], '203.0.113.' . $i);
            $this->flush();
        }
        $app = $this->reboot();
        $this->visit($app, '/_s0/a?t=p&v=' . $m[1] . '&p=/about', ['Sec-Fetch-Site' => 'same-origin']);
        $this->flush();

        $app  = $this->reboot(Role::EDITOR);
        $html = (string) $this->visit($app, '/admin/analytics?period=7d')->getBody();
        self::assertMatchesRegularExpression('#Page views</span><strong>1</strong>#', $html);
        self::assertStringContainsString('id="an-bots"', $html);
        self::assertStringContainsString('3 page views (75 %)', $html);
        self::assertStringContainsString('href="/admin/analytics?period=7d&amp;views=all">Include them</a>', $html);
        self::assertStringNotContainsString('/blog/post</span>', $html);

        $html = (string) $this->visit($app, '/admin/analytics?period=7d&views=all')->getBody();
        self::assertMatchesRegularExpression('#Page views</span><strong>4</strong>#', $html);
        self::assertStringContainsString('Confirmed only</a>', $html);
        // Period links keep the choice.
        self::assertStringContainsString('href="/admin/analytics?period=30d&amp;views=all"', $html);

        $dash = (string) $this->visit($app, '/admin/dashboard/box/analytics/traffic')->getBody();
        self::assertStringContainsString('Confirmed views (bots left out).', $dash);
    }

    public function testServerModeHasNoBotsLine(): void
    {
        $app = $this->boot();
        $this->visit($app, '/about');
        $this->flush();
        $html = (string) $this->visit($this->reboot(Role::EDITOR), '/admin/analytics')->getBody();
        self::assertStringNotContainsString('id="an-bots"', $html);
        self::assertStringNotContainsString('id="an-proxy"', $html);
    }

    /** 0.38 → 0.38.1: the old proxy counts (with false alarms) are dropped; rollups stay. */
    public function testUpgradeFromFormat3EmptiesTheProxyCheck(): void
    {
        $dir = sys_get_temp_dir() . '/s0-an-' . bin2hex(random_bytes(4));
        mkdir($dir);
        try {
            $s = new Store($dir . '/a.sqlite', 30, 25, fn () => (int) strtotime('2026-12-09 10:00:00'));
            $s->record(['path' => '/a', 'fingerprint' => 'p', 'proxy' => 'X-Real-IP']);
            $s->pdo()->exec("INSERT INTO daily_b (day, visitors, visits, pageviews, bounces) VALUES ('2026-12-01', 3, 3, 9, 1); PRAGMA user_version = 3");
            $s = new Store($dir . '/a.sqlite', 30, 25, fn () => (int) strtotime('2026-12-09 10:05:00'));
            self::assertSame(0, $s->proxyCheck()['hits']);
            self::assertSame(1, (int) $s->pdo()->query('SELECT COUNT(*) FROM daily_b')->fetchColumn());
            self::assertSame(1, (int) $s->pdo()->query('SELECT COUNT(*) FROM hits')->fetchColumn());
        } finally {
            exec('rm -rf ' . escapeshellarg($dir));
        }
    }

    public function testConfirmedRollupAndUpgradeFromFormat1(): void
    {
        $dir = sys_get_temp_dir() . '/s0-an-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $now = (int) strtotime('2026-12-09 10:00:00');
        $clock = function () use (&$now): int {
            return $now;
        };
        $store = fn () => new Store($dir . '/a.sqlite', 30, 25, $clock);
        try {
            $s = $store();
            $s->record(['path' => '/a', 'fingerprint' => 'p', 'human' => 1, 'pv' => 'x']);
            $s->record(['path' => '/b', 'fingerprint' => 'bot1']);
            $s->record(['path' => '/b', 'fingerprint' => 'bot2']);
            $now += 86400;
            $s->record(['path' => '/a', 'fingerprint' => 'p', 'human' => 1]);   // rolls up 12-09

            $r = new Report($s);
            self::assertSame(3, $r->totals('2026-12-09', '2026-12-09')['pageviews']);
            self::assertSame(1, $r->confirmed()->totals('2026-12-09', '2026-12-09')['pageviews']);
            self::assertSame(2, $r->confirmed()->totals('2026-12-09', '2026-12-10')['pageviews'], 'rollup + today raw');
            self::assertSame(['/a'], array_column($r->confirmed()->dimension('page', '2026-12-09', '2026-12-10'), 'value'));
            self::assertSame(['/a' => 2], $r->confirmed()->pageViews(7));
            self::assertNull($r->confirmed()->unsplitBefore('2026-12-01', '2026-12-10'));

            // A database of 0.36: no split tables. The upgrade splits days whose raw hits remain.
            $pdo = $s->pdo();
            $pdo->exec('DROP TABLE daily_h; DROP TABLE daily_dim_h; DROP TABLE proxy_check; DROP TABLE daily_b; DROP TABLE daily_dim_b; ALTER TABLE hits DROP COLUMN bot; PRAGMA user_version = 1');
            $pdo->exec("INSERT INTO daily (day, visitors, visits, pageviews, bounces) VALUES ('2026-11-01', 5, 5, 9, 1)");
            unset($s, $r, $pdo);
            $s = $store();
            $r = (new Report($s))->confirmed();
            self::assertSame(1, $r->totals('2026-12-09', '2026-12-09')['pageviews']);
            // 2026-11-01 has no raw hits left: it counts every view, and the report says so.
            self::assertSame(9, $r->totals('2026-11-01', '2026-11-01')['pageviews']);
            self::assertSame('2026-12-09', $r->unsplitBefore('2026-11-01', '2026-12-10'));
            // A split period is not compared with an unsplit one.
            $run = $r->run(['from' => '2026-12-09', 'to' => '2026-12-10', 'days' => 2, 'bucket' => 'day',
                'prevFrom' => '2026-11-01', 'prevTo' => '2026-11-02', 'period' => 'custom'], [], ['page']);
            self::assertFalse($run['comparable']);
            self::assertNull($run['delta']['pageviews']);
            self::assertNull($run['series'][0]['prevPageviews']);
            self::assertSame(Store::FORMAT, (int) $s->pdo()->query('PRAGMA user_version')->fetchColumn());
            self::assertContains('bot', $s->pdo()->query('PRAGMA table_info(hits)')->fetchAll(\PDO::FETCH_COLUMN, 1));
        } finally {
            exec('rm -rf ' . escapeshellarg($dir));
        }
    }
}
